<?php

namespace App\Services\Exits;

use App\Models\Employee;
use App\Models\EmployeeExit;
use App\Models\EmployeeLoan;
use App\Models\LeaveBalance;
use App\Models\PayrollRun;
use App\Models\SalaryStructure;
use App\Services\Leave\LeaveYear;
use App\Services\Payroll\LoanService;
use App\Services\Payroll\PayrollEngine;
use App\Services\Payroll\PayrollLock;
use Carbon\CarbonImmutable;
use DateTimeImmutable;

/**
 * The full & final worksheet for an exit.
 *
 *   leave encashment  encashable balance (capped at max_encash_days) × basic ÷ divisor (26 or 30)
 *   gratuity          15/26 × last drawn (basic + DA) × completed years; a part-year over six
 *                     months counts as a year; eligible at 5+ counted years, or on death;
 *                     capped at ₹20,00,000 (Payment of Gratuity Act)
 *   notice pay        gross ÷ days in the last month × shortfall days -- recovered, or paid in lieu
 *   recoveries        what is still owed on loans / salary advances as of the paying month
 *   final salary      shown for information: the regular payroll run pays it (leaver proration)
 *
 * Every line keeps its computed value; HR may override the amount with a reason, and add lines.
 */
class SettlementCalculator
{
    public const GRATUITY_CAP = 2000000.0;

    public const GRATUITY_MIN_YEARS = 5;

    private const DA_LINE = '/dearness|\bda\b/i';

    /** Component code, name and flags per line kind (none of them is a PF / ESI wage). */
    public const COMPONENTS = [
        'FNF_LEAVE' => ['Leave encashment', 'earning', ['taxable' => true]],
        'FNF_GRAT' => ['Gratuity', 'earning', ['taxable' => false]],
        'FNF_NOTICE' => ['Notice pay', 'earning', ['taxable' => true]],
        'FNF_BONUS' => ['Bonus / arrears (F&F)', 'earning', ['taxable' => true]],
        'FNF_OTHER' => ['Other F&F earning', 'earning', ['taxable' => true]],
        'FNF_NOTICE_REC' => ['Notice pay recovery', 'deduction', []],
        'FNF_LOAN' => ['Loan recovery (final)', 'deduction', []],
        'FNF_ADV' => ['Salary advance recovery (final)', 'deduction', []],
        'FNF_REC' => ['Other recovery (F&F)', 'deduction', []],
    ];

    public function __construct(
        private readonly PayrollEngine $engine,
        private readonly LoanService $loans,
        private readonly LeaveYear $leaveYear,
        private readonly PayrollLock $lock,
    ) {
    }

    // ── formulas (pure) ──────────────────────────────────────────────────

    /** @return array{eligible: bool, reason: string, service: string, years_counted: int, wage: float, raw: float, amount: float, capped: bool, working: string} */
    public static function gratuity(string $joined, string $lastDay, float $basicDa, string $type): array
    {
        // Service runs to the end of the last working day.
        $diff = (new DateTimeImmutable($joined))->diff((new DateTimeImmutable($lastDay))->modify('+1 day'));
        $over6Months = $diff->m > 6 || ($diff->m === 6 && $diff->d > 0);
        $years = $diff->y + ($over6Months ? 1 : 0);

        $eligible = $type === 'death' || $years >= self::GRATUITY_MIN_YEARS;
        $raw = round(15 / 26 * $basicDa * $years, 2);
        $amount = $eligible ? min($raw, self::GRATUITY_CAP) : 0.0;

        return [
            'eligible' => $eligible,
            'reason' => match (true) {
                $type === 'death' => 'Payable on death regardless of length of service.',
                $eligible => "{$years} counted years of continuous service (5 or more).",
                default => "Only {$years} counted year(s) of service; 5 are needed.",
            },
            'service' => "{$diff->y}y {$diff->m}m {$diff->d}d",
            'years_counted' => $years,
            'wage' => round($basicDa, 2),
            'raw' => $raw,
            'amount' => $amount,
            'capped' => $eligible && $raw > self::GRATUITY_CAP,
            'working' => sprintf('15/26 × ₹%s × %d yr%s', number_format($basicDa, 2), $years,
                $eligible && $raw > self::GRATUITY_CAP ? ' (capped at ₹20,00,000)' : ''),
        ];
    }

    /** @return array{days: float, amount: float} */
    public static function encashment(float $balance, ?float $maxDays, float $basic, int $divisor): array
    {
        $days = max(0.0, $maxDays !== null ? min($balance, $maxDays) : $balance);

        return ['days' => $days, 'amount' => round($days * $basic / max(1, $divisor), 2)];
    }

    /** Days served from the day after resignation to the last working day. @return array{served: int, shortfall: int} */
    public static function notice(string $resignation, string $lastDay, int $noticeDays): array
    {
        $served = max(0, (int) CarbonImmutable::parse($resignation)->diffInDays(CarbonImmutable::parse($lastDay), false));

        return ['served' => $served, 'shortfall' => max(0, $noticeDays - $served)];
    }

    public static function noticePay(float $gross, int $daysInMonth, int $days): float
    {
        return round($gross / max(1, $daysInMonth) * $days, 2);
    }

    /** @return array{earnings: float, deductions: float, net: float, final_salary_net: float, take_home: float, recoverable: float} */
    public static function totals(array $lines, float $finalSalaryNet): array
    {
        $sum = fn (string $side) => round(array_sum(array_map(fn ($l) => $l['side'] === $side ? (float) $l['amount'] : 0, $lines)), 2);
        $net = round($sum('earning') - $sum('deduction'), 2);
        $takeHome = round($finalSalaryNet + $net, 2);

        return [
            'earnings' => $sum('earning'),
            'deductions' => $sum('deduction'),
            'net' => $net,
            'final_salary_net' => round($finalSalaryNet, 2),
            'take_home' => max(0.0, $takeHome),
            'recoverable' => round(max(0.0, -$takeHome), 2),
        ];
    }

    // ── worksheet ────────────────────────────────────────────────────────

    /** First month from the last working day's whose payroll isn't finalized for this employee. */
    public function payMonth(Employee $employee, CarbonImmutable $lastDay): CarbonImmutable
    {
        $month = $lastDay->startOfMonth();
        for ($i = 0; $i < 12; $i++, $month = $month->addMonth()) {
            if (! $this->lock->lockedMonth($employee->id, $i === 0 ? $lastDay->toDateString() : $month->toDateString())) {
                return $month;
            }
        }

        return $month;
    }

    /**
     * Builds the worksheet. HR overrides (edited lines) and manual lines in $previousLines are
     * carried over; everything else is recomputed from today's data.
     */
    public function build(EmployeeExit $exit, array $previousLines = [], ?CarbonImmutable $payMonth = null): array
    {
        $employee = $exit->employee()->withoutGlobalScope(\App\Models\Scopes\BranchScope::class)->firstOrFail();
        $lastDay = CarbonImmutable::parse($exit->last_working_day)->startOfDay();
        $payMonth ??= $this->payMonth($employee, $lastDay);
        $shifted = $payMonth->format('Ym') !== $lastDay->format('Ym');
        $pay = $this->salaryAt($employee, $lastDay) + ['days_in_month' => $lastDay->daysInMonth, 'divisor' => (int) $exit->encashment_divisor];

        $lines = [];
        foreach ($this->encashableBalances($employee, $lastDay) as [$type, $balance]) {
            $max = $type->max_encash_days !== null ? (float) $type->max_encash_days : null;
            ['days' => $days, 'amount' => $amount] = self::encashment($balance, $max, $pay['basic'], $pay['divisor']);
            $d = rtrim(rtrim(number_format($days, 2, '.', ''), '0'), '.');
            $lines[] = $this->line("encash:{$type->id}", "Leave encashment – {$type->name} ({$d} days)", 'FNF_LEAVE', $amount,
                sprintf('%s days × ₹%s basic ÷ %d', $d, number_format($pay['basic'], 2), $pay['divisor'])
                . ($max !== null && $balance > $max ? " (balance {$balance}, capped at {$max})" : ''), ['days' => $days]);
        }

        $gratuity = self::gratuity((string) $employee->date_of_joining?->toDateString(), $lastDay->toDateString(), $pay['basic_da'], $exit->type);
        if (! $employee->date_of_joining) {
            $gratuity = ['eligible' => false, 'reason' => 'Date of joining is missing.', 'amount' => 0.0, 'working' => ''] + $gratuity;
        }
        $lines[] = $this->line('gratuity', 'Gratuity', 'FNF_GRAT', $gratuity['amount'], $gratuity['eligible'] ? $gratuity['working'] : $gratuity['reason'], ['pt_exempt' => true]);

        $notice = self::notice($exit->resignation_date->toDateString(), $lastDay->toDateString(), (int) $exit->notice_period_days);
        $noticeAmount = self::noticePay($pay['gross'], $pay['days_in_month'], $notice['shortfall']);
        $noticeWorking = sprintf('₹%s gross ÷ %d days × %d days short', number_format($pay['gross'], 2), $pay['days_in_month'], $notice['shortfall']);
        if ($notice['shortfall'] > 0 && $exit->notice_action === 'pay') {
            $lines[] = $this->line('notice_pay', "Notice pay in lieu ({$notice['shortfall']} days)", 'FNF_NOTICE', $noticeAmount, $noticeWorking);
        }
        $lines[] = $this->line('bonus', 'Bonus / arrears pending', 'FNF_BONUS', 0.0, 'Enter any bonus or arrears still due');
        if ($notice['shortfall'] > 0 && $exit->notice_action === 'recover') {
            $lines[] = $this->line('notice_recovery', "Notice pay recovery ({$notice['shortfall']} days)", 'FNF_NOTICE_REC', $noticeAmount, $noticeWorking);
        }

        // Owed as of the paying month: earlier months' recoveries count, that month's EMI doesn't
        // (payroll skips the EMI of a loan recovered in full here).
        $asOf = (new PayrollRun())->forceFill(['year' => $payMonth->year, 'month' => $payMonth->month]);
        foreach (EmployeeLoan::where('employee_id', $employee->id)->where('status', 'active')->orderBy('id')->get() as $loan) {
            $owed = $this->loans->outstanding($loan, $asOf);
            if ($owed > 0) {
                $advance = $loan->type === 'advance';
                $lines[] = $this->line("loan:{$loan->id}", $advance ? 'Salary advance recovery (final)' : 'Loan recovery (final)',
                    $advance ? 'FNF_ADV' : 'FNF_LOAN', $owed, 'Outstanding balance as of ' . $payMonth->format('M Y'), ['loan_id' => $loan->id]);
            }
        }

        $lines = $this->carryOver($lines, $previousLines);
        $final = $this->finalSalary($employee, $lastDay);

        return [
            'computed_at' => now()->toIso8601String(),
            'pay_month' => $payMonth->format('Y-m'),
            'pay_month_label' => $payMonth->format('F Y'),
            'shifted' => $shifted,
            'pay' => $pay,
            'notice' => $notice + ['period' => (int) $exit->notice_period_days, 'action' => $exit->notice_action, 'amount' => $noticeAmount],
            'gratuity' => $gratuity,
            'final_salary' => $final,
            'lines' => $lines,
            // The final salary only absorbs recoveries when it's paid by the same run.
            'totals' => self::totals($lines, $shifted ? 0.0 : (float) ($final['net'] ?? 0)),
            'notes' => array_values(array_filter([
                $shifted ? "Payroll for {$lastDay->format('F Y')} is already finalized: the settlement is paid in {$payMonth->format('F Y')}." : null,
                'Gratuity is exempt from PF, ESI and professional tax; leave encashment and notice pay are not PF / ESI wages.',
                'TDS: the payroll run applies income tax as usual (gratuity is not treated as taxable). Check exemptions u/s 10(10) / 10(10AA) before finalizing; nothing is recomputed here.',
            ])),
        ];
    }

    private function line(string $key, string $label, string $code, float $amount, string $working, array $meta = []): array
    {
        return [
            'key' => $key, 'label' => $label, 'side' => self::COMPONENTS[$code][1], 'code' => $code,
            'amount' => round($amount, 2), 'computed' => round($amount, 2), 'working' => $working,
            'edited' => false, 'reason' => null, 'manual' => false, 'meta' => $meta,
        ];
    }

    /** HR's overrides stay on recomputed lines; manual lines stay as entered. */
    private function carryOver(array $lines, array $previous): array
    {
        $prev = collect($previous)->keyBy('key');
        $lines = array_map(function ($line) use ($prev) {
            $old = $prev->get($line['key']);

            return $old && ! empty($old['edited'])
                ? array_merge($line, ['amount' => round((float) $old['amount'], 2), 'edited' => true, 'reason' => $old['reason'] ?? null])
                : $line;
        }, $lines);

        return array_merge($lines, $prev->filter(fn ($l) => ! empty($l['manual']))->values()->all());
    }

    /** @return array{basic: float, basic_da: float, gross: float} monthly, from the salary in effect on $day */
    public function salaryAt(Employee $employee, CarbonImmutable $day): array
    {
        $lines = SalaryStructure::with('component')
            ->where('employee_id', $employee->id)
            ->where('effective_from', '<=', $day->toDateString())
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $day->toDateString()))
            ->orderByDesc('effective_from')
            ->get()
            ->unique('component_id')
            ->filter(fn ($s) => $s->component && $s->component->type === 'earning' && $s->component->is_active !== false);

        $fixed = fn ($s) => $s->component->calculation_type === 'fixed';
        $basicLine = $lines->first(fn ($s) => $s->component->is_basic && $fixed($s))
            ?? $lines->first(fn ($s) => str_starts_with(strtolower($s->component->name), 'basic') && $fixed($s))
            ?? $lines->first($fixed);
        $basic = (float) ($basicLine?->amount ?? 0);

        $ofGross = fn ($s) => $s->component->calculation_type === 'percentage' && $s->component->percentage_of === 'gross';
        $monthly = fn ($s, float $grossBase = 0) => match (true) {
            $fixed($s) => (float) $s->amount,
            $ofGross($s) => $grossBase * (float) $s->amount / 100,
            default => $basic * (float) $s->amount / 100,
        };
        $base = $lines->reject($ofGross)->sum(fn ($s) => $monthly($s));
        $gross = $base + $lines->filter($ofGross)->sum(fn ($s) => $monthly($s, $base));
        $da = $lines->filter(fn ($s) => $s !== $basicLine && preg_match(self::DA_LINE, (string) $s->component->name))->sum(fn ($s) => $monthly($s));

        return ['basic' => round($basic, 2), 'basic_da' => round($basic + $da, 2), 'gross' => round($gross, 2)];
    }

    /** @return list<array{0: \App\Models\LeaveType, 1: float}> */
    private function encashableBalances(Employee $employee, CarbonImmutable $day): array
    {
        $year = $this->leaveYear->of((int) $employee->company_id, $day);

        return LeaveBalance::with('leaveType')
            ->where('employee_id', $employee->id)
            ->where('year', $year)
            ->get()
            ->filter(fn ($b) => $b->leaveType?->encashable && (float) $b->balance > 0)
            ->map(fn ($b) => [$b->leaveType, (float) $b->balance])
            ->values()
            ->all();
    }

    /** What the regular run should pay for the last month (estimate; loan EMIs left out -- recovered in full above). */
    private function finalSalary(Employee $employee, CarbonImmutable $lastDay): array
    {
        $run = (new PayrollRun())->forceFill([
            'branch_id' => $employee->branch_id, 'company_id' => $employee->company_id,
            'year' => $lastDay->year, 'month' => $lastDay->month,
        ]);
        $run->id = 0; // unsaved: no adjustments of its own
        $leaver = clone $employee;
        $leaver->date_of_leaving = $lastDay->toDateString();

        // Derive the month's punches first, as the payroll run does; otherwise unprocessed days count as LOP.
        $today = CarbonImmutable::now($employee->branch?->timezone ?: config('app.timezone'))->toDateString();
        $to = min($lastDay->toDateString(), $today);
        if ($to >= $lastDay->startOfMonth()->toDateString() && $employee->branch?->attendanceSetting('missing_day_policy', 'lop') !== 'paid') {
            try {
                app(\App\Services\Attendance\AttendanceProcessor::class)->processEmployees(collect([$employee]), $lastDay->startOfMonth()->toDateString(), $to);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        try {
            $result = $this->engine->compute($leaver, $run);
        } catch (\Throwable $e) {
            report($e);

            return ['available' => false, 'month' => $lastDay->format('F Y'), 'gross' => 0, 'net' => 0,
                'note' => 'Could not estimate the final month salary (check the salary structure).'];
        }
        $emi = array_sum(array_map(fn ($d) => ($d['kind'] ?? '') === 'loan' ? (float) $d['amount'] : 0, $result['breakdown_json']['deductions'] ?? []));

        return [
            'available' => true,
            'month' => $lastDay->format('F Y'),
            'gross' => $result['gross_pay'],
            'net' => round($result['net_pay'] + $emi, 2),
            'payable_days' => $result['payable_days'],
            'days_in_period' => $result['days_in_period'],
            'note' => "Paid by the regular {$lastDay->format('F Y')} payroll run, prorated to the last working day. Not added again here.",
        ];
    }
}
