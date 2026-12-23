<?php

namespace App\Services\Payroll;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Incentive;
use App\Models\OvertimeRequest;
use App\Models\OvertimeRule;
use App\Models\PayrollRun;
use App\Models\PayrollRunAdjustment;
use App\Models\Payslip;
use App\Models\SalaryComponent;
use App\Models\SalaryStructure;
use App\Models\Scopes\BranchScope;
use App\Models\StatutoryRule;
use App\Services\OvertimeCalculationService;
use App\Support\Payroll\StatutoryDefaults;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Computes one employee's pay for one payroll run.
 *
 *   earnings     structure lines (fixed, % of basic, % of gross), pro-rated
 *                by payable days where the component is attendance-linked;
 *                plus approved overtime and one-off adjustments
 *   statutory    PF, ESI, professional tax, TDS -- per the branch's rules
 *   employer     PF (EPF + EPS), EDLI, admin, ESI -> cost to company
 *
 * Output is plain data (payslip columns + a versioned breakdown), so the same
 * computation serves preview, processing and tests.
 */
class PayrollEngine
{
    /** Structure deduction names / codes that are a statutory deduction ("VPF" and "Voluntary PF" are not). */
    private const STATUTORY_LINES = [
        'PF' => ["/^(employee'?s?\s+)?(e?pf|provident\s*fund)\b/i", 'PF'],
        'ESI' => ["/^(employee'?s?\s+)?esic?\b/i", 'ESI'],
        'PT' => ['/^(pt|professional\s*tax)\b/i', 'Professional tax'],
        'TAX' => ['/^(tds|income\s*tax)\b/i', 'Income tax (TDS)'],
    ];

    public function __construct(
        private readonly AttendanceSummarizer $attendance,
        private readonly StatutoryCalculator $statutory,
        private readonly OvertimeCalculationService $overtime,
        private readonly LoanService $loans,
    ) {
    }

    /** Rules and settings shared by every employee of a run. */
    public function contextFor(PayrollRun $run): array
    {
        $rules = StatutoryRule::withoutGlobalScope(BranchScope::class)
            ->where('branch_id', $run->branch_id)
            ->where('is_active', true)
            ->get()
            ->keyBy('rule_type');

        // Tenant scope resolves the run's own company in request, support-mode and console contexts alike.
        $company = Company::find($run->company_id);
        $branch = Branch::withoutGlobalScope(BranchScope::class)->find($run->branch_id);

        return [
            'rules' => $rules,
            'ot_rule' => OvertimeRule::withoutGlobalScope(BranchScope::class)->where('branch_id', $run->branch_id)->first(),
            'fy_start_month' => (int) ($company?->fiscal_year_start_month ?: 4),
            'setup_warnings' => $this->setupWarnings($rules, trim((string) ($branch?->state ?: $company?->state))),
        ];
    }

    /** Statutory set-up gaps that would otherwise leave payslips silently without PF / ESI / PT. */
    private function setupWarnings(Collection $rules, string $state): array
    {
        return match (true) {
            ! $rules->hasAny(['PF', 'ESI', 'PT']) => ['No PF / ESI / PT rules are set up for this branch, so no statutory deductions were made.'],
            $rules->has('PT') => [],
            $state === '' => ['The branch has no state set, so professional tax was not worked out. Set the state and its PT rule.'],
            StatutoryDefaults::ptFor($state) !== null => ["{$state} levies professional tax, but this branch has no PT rule, so none was deducted."],
            default => [],
        };
    }

    /**
     * A salary-structure deduction that repeats one the branch's statutory rules already make
     * (a "PF" or "PF Employee" line next to the PF rule would take PF twice). Returns its label.
     */
    private function duplicatesStatutory(SalaryComponent $component, Collection $rules, Employee $employee): ?string
    {
        foreach (self::STATUTORY_LINES as $type => [$pattern, $label]) {
            $applies = $rules->has($type) && ! ($type === 'PF' && $employee->pf_opted_out) && ! ($type === 'PT' && $employee->pt_exempt);
            if ($applies && (preg_match($pattern, (string) $component->code) || preg_match($pattern, trim((string) $component->name)))) {
                return $label;
            }
        }

        return null;
    }

    public function compute(Employee $employee, PayrollRun $run, ?array $context = null): array
    {
        $context ??= $this->contextFor($run);
        $start = CarbonImmutable::create($run->year, $run->month, 1)->startOfDay();
        $end = $start->endOfMonth()->startOfDay();
        $branch = $employee->branch;
        $warnings = $context['setup_warnings'] ?? [];
        $rules = $context['rules'];

        $att = $this->attendance->summarize($employee, $branch, $start, $end);
        $proration = $att['proration'];
        if (($att['missing_days'] ?? 0) > 0) {
            $warnings[] = "{$att['missing_days']} working day(s) with no attendance record counted as loss of pay.";
        }
        // Share of the month the person was employed (joined / left mid-month). Days outside employment
        // are not loss of pay: pro-rated earnings show at this share of their monthly rate.
        $employedShare = $att['basis_days'] > 0 ? min(1.0, ($att['employed_basis_days'] ?? $att['basis_days']) / $att['basis_days']) : 0.0;
        if ($employedShare < 1 && $att['employed_days'] > 0) {
            $warnings[] = "Employed {$att['employed_days']} of {$att['calendar_days']} days this month: earnings are pro-rated to "
                . rtrim(rtrim(number_format($att['employed_basis_days'], 2), '0'), '.') . " of {$att['basis_days']} pay days.";
        }

        // ── Structure lines in effect (latest per component) ─────────────
        $inEffect = SalaryStructure::with('component')
            ->where('employee_id', $employee->id)
            ->where('effective_from', '<=', $end->toDateString())
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $start->toDateString()))
            ->orderByDesc('effective_from')
            ->get()
            ->filter(fn ($s) => $s->component && $s->component->is_active !== false);
        $lines = $inEffect
            ->unique('component_id')
            ->sortBy(fn ($s) => [$s->component->display_order ?? 100, $s->component->id])
            ->values();
        if ($revised = $this->blendRevisions($lines, $inEffect, $employee, $start, $end)) {
            $warnings[] = 'Salary revised this month: ' . implode(', ', $revised) . ' paid by effective date.';
        }

        if ($lines->isEmpty()) {
            $warnings[] = 'No salary structure in effect for this period.';
        }

        $earningLines = $lines->where('component.type', 'earning');
        $basicMonthly = $this->basicMonthly($earningLines);

        // ── Earnings ─────────────────────────────────────────────────────
        $earnings = [];
        $monthlyGrossBase = 0.0;
        foreach ($earningLines->reject(fn ($s) => $this->isPercentOfGross($s)) as $line) {
            $monthly = $this->monthlyAmount($line, $basicMonthly, 0.0);
            $monthlyGrossBase += $monthly;
            $earnings[] = $this->earningEntry($line, $monthly, $proration, $employedShare);
        }
        foreach ($earningLines->filter(fn ($s) => $this->isPercentOfGross($s)) as $line) {
            $earnings[] = $this->earningEntry($line, $this->monthlyAmount($line, $basicMonthly, $monthlyGrossBase), $proration, $employedShare);
        }

        // Approved overtime.
        $otPay = 0.0;
        if ($context['ot_rule'] && $att['ot_hours_approved'] > 0) {
            $otPay = $this->overtime->calculateOtPay($employee, $att['ot_hours_approved'], $context['ot_rule']);
            if ($otPay > 0) {
                $earnings[] = ['code' => 'OT', 'name' => 'Overtime', 'monthly' => null, 'earned' => $otPay, 'kind' => 'overtime',
                    'pf' => false, 'esi' => true, 'taxable' => true, 'note' => "{$att['ot_hours_approved']} h approved"];
            }
        }

        // One-off adjustments for this run.
        $deductions = [];
        $adjustments = PayrollRunAdjustment::with('component')
            ->where('payroll_run_id', $run->id)
            ->where('employee_id', $employee->id)
            ->get();
        foreach ($adjustments as $adj) {
            if (! $adj->component) {
                continue;
            }
            $entry = ['code' => $adj->component->code, 'name' => $adj->component->name, 'amount' => round((float) $adj->amount, 2), 'kind' => 'adjustment', 'note' => $adj->note];
            if ($adj->component->type === 'earning') {
                $earnings[] = $entry + ['monthly' => null, 'earned' => $entry['amount'], 'pf' => (bool) $adj->component->pf_applicable,
                    'esi' => (bool) $adj->component->esi_applicable, 'taxable' => (bool) $adj->component->taxable,
                    'pf_arrear' => $adj->meta['pf_arrear'] ?? null, 'pt_exempt' => ! empty($adj->meta['pt_exempt'])];
            } elseif (! empty($adj->meta['loan_id'])) {
                // A loan recovered in full at exit (F&F): recorded on the loan ledger like an EMI.
                $deductions[] = ['kind' => 'loan', 'loan_id' => (int) $adj->meta['loan_id']] + $entry;
            } else {
                $deductions[] = $entry;
            }
        }
        $recoveredLoans = array_column(array_filter($deductions, fn ($d) => ($d['kind'] ?? '') === 'loan'), 'loan_id');

        // Approved incentives for the month (entered on the Incentives page, through the approval flow).
        $incentives = Incentive::with('component')
            ->where('employee_id', $employee->id)
            ->where('year', $run->year)->where('month', $run->month)
            ->where('status', 'approved')
            ->get();
        foreach ($incentives as $inc) {
            $c = $inc->component;
            $earnings[] = ['code' => $c?->code ?? 'INC', 'name' => $c?->name ?? 'Incentive', 'amount' => round((float) $inc->amount, 2),
                'kind' => 'incentive', 'note' => $inc->note, 'monthly' => null, 'earned' => round((float) $inc->amount, 2),
                'pf' => (bool) $c?->pf_applicable, 'esi' => (bool) $c?->esi_applicable, 'taxable' => (bool) ($c?->taxable ?? true)];
        }

        // Structure deductions (fixed recoveries set on the salary).
        foreach ($lines->where('component.type', 'deduction') as $line) {
            if ($statutory = $this->duplicatesStatutory($line->component, $rules, $employee)) {
                $warnings[] = "Salary line \"{$line->component->name}\" was not deducted: {$statutory} is worked out by the branch's statutory rule. Remove the line from the salary.";

                continue;
            }
            $monthly = $this->monthlyAmount($line, $basicMonthly, $monthlyGrossBase);
            $amount = $line->component->prorate ? round($monthly * $proration, 2) : round($monthly, 2);
            if ($amount > 0) {
                $deductions[] = ['code' => $line->component->code, 'name' => $line->component->name, 'amount' => $amount, 'kind' => 'structure'];
            }
        }

        // Loan EMIs and salary-advance recoveries due this month.
        foreach ($this->loans->deductionsFor($employee, $run) as $line) {
            if (! in_array($line['loan_id'] ?? null, $recoveredLoans, true)) { // no EMI on a loan the F&F recovers in full
                $deductions[] = $line;
            }
        }

        $gross = round(array_sum(array_column($earnings, 'earned')), 2);

        // Loss of pay, for the payslip: what absences took off the salary for the employed period (rate =
        // monthly x employed share). Earnings are stored as earned, so gross and statutory wages are
        // unaffected; the payslip shows each earning at its rate with this as a deduction line.
        $lopAmount = round(array_sum(array_map(fn ($e) => ($e['kind'] ?? '') === 'structure' && ! empty($e['prorated']) && $e['monthly'] !== null
            ? max(0, (float) $e['rate'] - (float) $e['earned']) : 0, $earnings)), 2);

        // ── Statutory ────────────────────────────────────────────────────
        $stat = ['pf' => null, 'esi' => null, 'pt' => null, 'lwf' => null, 'tds' => null];

        if ($rules->has('PF') && ! $employee->pf_opted_out) {
            // Arrears carry their own PF wage (held to the ceiling of the months they belong to),
            // so they're kept out of this month's wage and its ceiling.
            $arrears = array_values(array_filter($earnings, fn ($e) => ! empty($e['pf_arrear'])));
            $pfWage = array_sum(array_map(fn ($e) => $e['pf'] && empty($e['pf_arrear']) ? $e['earned'] : 0, $earnings));
            if ($pfWage <= 0 && $basicMonthly > 0) {
                $pfWage = $basicMonthly * $proration; // no component flagged: basic
            }
            $stat['pf'] = $this->statutory->pf($pfWage, $rules['PF']->config_json ?? []);
            if ($stat['pf']['employee'] > 0) {
                $deductions[] = ['code' => 'PF', 'name' => 'Provident Fund', 'amount' => $stat['pf']['employee'], 'kind' => 'statutory'];
            }
            if ($arrears) {
                $arrear = $this->statutory->pfOnArrears(
                    array_sum(array_map(fn ($e) => (float) ($e['pf_arrear']['pf_wage'] ?? 0), $arrears)),
                    array_sum(array_map(fn ($e) => (float) ($e['pf_arrear']['eps_wage'] ?? 0), $arrears)),
                    $rules['PF']->config_json ?? [],
                );
                if ($arrear['employee'] > 0) {
                    $deductions[] = ['code' => 'PF_ARR', 'name' => 'Provident Fund on arrears', 'amount' => $arrear['employee'], 'kind' => 'statutory'];
                }
                $stat['pf']['arrears'] = $arrear;
                foreach (['employee', 'employer_epf', 'employer_eps', 'edli', 'admin'] as $k) {
                    $stat['pf'][$k] += $arrear[$k];
                }
            }
        }

        if ($rules->has('ESI')) {
            $fixedEsiWage = array_sum(array_map(fn ($e) => $e['esi'] && ($e['kind'] ?? '') === 'structure' && empty($e['variable']) ? (float) $e['monthly'] : 0, $earnings));
            $earnedEsiWage = array_sum(array_map(fn ($e) => $e['esi'] ? $e['earned'] : 0, $earnings));
            $stat['esi'] = $this->statutory->esi($fixedEsiWage, $earnedEsiWage, $rules['ESI']->config_json ?? [], $this->esiCoveredThisPeriod($employee, $run));
            if ($stat['esi']['employee'] > 0) {
                $deductions[] = ['code' => 'ESI', 'name' => 'ESI', 'amount' => $stat['esi']['employee'], 'kind' => 'statutory'];
            }
        }

        if ($rules->has('PT') && ! $employee->pt_exempt) {
            // Gratuity (F&F) is not income for professional tax.
            $ptGross = round($gross - array_sum(array_map(fn ($e) => ! empty($e['pt_exempt']) ? $e['earned'] : 0, $earnings)), 2);
            $pt = $this->statutory->professionalTax($ptGross, $run->month, $rules['PT']->config_json ?? [], $employee->gender,
                $this->leaverHalfYearIncome($employee, $run, $rules['PT']->config_json ?? [], $ptGross, $start, $end));
            $stat['pt'] = ['amount' => $pt, 'state' => $rules['PT']->config_json['state'] ?? null];
            if ($pt > 0) {
                $deductions[] = ['code' => 'PT', 'name' => 'Professional Tax', 'amount' => $pt, 'kind' => 'statutory'];
            }
        }

        if ($rules->has('LWF')) {
            $lwf = $rules['LWF']->config_json ?? [];
            $amount = (float) ($lwf['employee_amount'] ?? 0);
            if ($amount > 0 && in_array($run->month, array_map('intval', $lwf['months'] ?? [6, 12]), true)) {
                $stat['lwf'] = ['employee' => $amount, 'employer' => (float) ($lwf['employer_amount'] ?? 0)];
                $deductions[] = ['code' => 'LWF', 'name' => 'Labour Welfare Fund', 'amount' => $amount, 'kind' => 'statutory'];
            }
        }

        $taxableGross = round(array_sum(array_map(fn ($e) => $e['taxable'] ? $e['earned'] : 0, $earnings)), 2);

        if ($rules->has('TAX')) {
            $stat['tds'] = $this->tds($employee, $run, $rules['TAX']->config_json ?? [], $taxableGross, $earnings, $context['fy_start_month']);
            if ($stat['tds']['amount'] > 0) {
                $deductions[] = ['code' => 'TDS', 'name' => 'Income Tax (TDS)', 'amount' => $stat['tds']['amount'], 'kind' => 'statutory'];
            }
        }

        $totalDeductions = round(array_sum(array_column($deductions, 'amount')), 2);
        $net = round($gross - $totalDeductions, 2);

        // Loan / advance instalments never take net pay below zero: the shortfall stays on the
        // loan (the ledger records only what was deducted) and is recovered next month.
        if ($net < 0) {
            foreach (array_reverse(array_keys($deductions)) as $i) {
                if ($net >= 0 || ($deductions[$i]['kind'] ?? '') !== 'loan') {
                    continue;
                }
                $cut = round(min((float) $deductions[$i]['amount'], -$net), 2);
                $deductions[$i]['amount'] = round((float) $deductions[$i]['amount'] - $cut, 2);
                $deductions[$i]['note'] = trim(($deductions[$i]['note'] ?? '') . ' · ' . number_format($cut, 2) . ' carried to next month (net pay can’t go below zero)');
                $net = round($net + $cut, 2);
            }
            $totalDeductions = round(array_sum(array_column($deductions, 'amount')), 2);
            $net = round($gross - $totalDeductions, 2);
        }
        if ($net < 0) {
            $warnings[] = 'Deductions exceed earnings: net pay is negative.';
        }

        $employer = [];
        if ($stat['pf']) {
            $employer[] = ['name' => 'PF — EPF (employer)', 'amount' => $stat['pf']['employer_epf']];
            $employer[] = ['name' => 'PF — EPS (employer)', 'amount' => $stat['pf']['employer_eps']];
            $employer[] = ['name' => 'EDLI', 'amount' => $stat['pf']['edli']];
            $employer[] = ['name' => 'PF admin charges', 'amount' => $stat['pf']['admin']];
        }
        if ($stat['esi'] && $stat['esi']['employer'] > 0) {
            $employer[] = ['name' => 'ESI (employer)', 'amount' => $stat['esi']['employer']];
        }
        if ($stat['lwf'] && $stat['lwf']['employer'] > 0) {
            $employer[] = ['name' => 'Labour Welfare Fund (employer)', 'amount' => $stat['lwf']['employer']];
        }
        $employerCost = round($gross + array_sum(array_column($employer, 'amount')), 2);

        return [
            'gross_pay' => $gross,
            'total_deductions' => $totalDeductions,
            'net_pay' => $net,
            'currency_code' => $branch?->currency_code ?? 'INR',
            'days_in_period' => $att['basis_days'],
            'payable_days' => $att['payable_days'],
            'lop_days' => $att['lop_days'],
            'taxable_gross' => $taxableGross,
            'pf_wage' => $stat['pf']['wage'] ?? 0, // this month's; PF on arrears is in breakdown_json.statutory.pf.arrears
            'pf_employee' => $stat['pf']['employee'] ?? 0,
            'pf_employer' => $stat['pf']['employer_epf'] ?? 0,
            'eps_employer' => $stat['pf']['employer_eps'] ?? 0,
            'esi_wage' => $stat['esi']['wage'] ?? 0,
            'esi_employee' => $stat['esi']['employee'] ?? 0,
            'esi_employer' => $stat['esi']['employer'] ?? 0,
            'professional_tax' => $stat['pt']['amount'] ?? 0,
            'tds' => $stat['tds']['amount'] ?? 0,
            'employer_cost' => $employerCost,
            'breakdown_json' => [
                'version' => 2,
                'attendance' => $att,
                'earnings' => array_map(fn ($e) => array_intersect_key($e, array_flip(['code', 'name', 'monthly', 'rate', 'earned', 'kind', 'note', 'prorated'])), $earnings),
                'deductions' => $deductions,
                'statutory' => $stat,
                'employer_contributions' => $employer,
                'totals' => ['gross' => $gross, 'deductions' => $totalDeductions, 'net' => $net, 'employer_cost' => $employerCost,
                    'lop' => $lopAmount, 'gross_rate' => round($gross + $lopAmount, 2)],
                'warnings' => $warnings,
                // v1 keys, for anything still reading the old shape
                'ot_pay' => $otPay,
                'lop' => ['days' => $att['lop_days'], 'per_day_rate' => null, 'amount' => $lopAmount],
            ],
            'warnings' => $warnings,
        ];
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * A component revised within the month (two or more lines in effect) is paid by effective
     * date: the monthly amount is each line's amount weighted by the employed days it covers.
     * Sets the blended amount on the line in memory only. Returns the revised component names.
     */
    private function blendRevisions(Collection $lines, Collection $inEffect, Employee $employee, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $day = fn ($d) => CarbonImmutable::parse($d)->startOfDay();
        $from = $employee->date_of_joining ? max($start, $day($employee->date_of_joining)) : $start;
        $to = $employee->date_of_leaving ? min($end, $day($employee->date_of_leaving)) : $end;
        if ($from->gt($to)) {
            return [];
        }
        $employed = (int) round($from->diffInDays($to)) + 1;

        $revised = [];
        foreach ($lines as $line) {
            $versions = $inEffect->where('component_id', $line->component_id)->sortBy(fn ($v) => $day($v->effective_from)->timestamp)->values();
            if ($versions->count() < 2) {
                continue;
            }
            $sum = 0.0;
            foreach ($versions as $i => $v) {
                // The first salary also covers employed days before its date (entered after joining), as a lone line does.
                $vFrom = $i === 0 ? $from : max($from, $day($v->effective_from));
                $vTo = $v->effective_to ? min($to, $day($v->effective_to)) : $to;
                if ($next = $versions->get($i + 1)) {
                    $vTo = min($vTo, $day($next->effective_from)->subDay()); // an open-ended old line ends where the next starts
                }
                if ($vFrom->lte($vTo)) {
                    $sum += (float) $v->amount * ((int) round($vFrom->diffInDays($vTo)) + 1);
                }
            }
            $line->amount = round($sum / $employed, 2);
            $revised[] = $line->component->name;
        }

        return $revised;
    }

    /** Payslips of this employee from earlier runs since month key $fromKey (yyyymm), this run's month excluded. */
    private function earlierPayslips(Employee $employee, PayrollRun $run, int $fromKey)
    {
        return Payslip::query()
            ->join('payroll_runs', 'payroll_runs.id', '=', 'payslips.payroll_run_id')
            ->where('payslips.employee_id', $employee->id)
            ->where('payslips.payroll_run_id', '!=', $run->id)
            ->whereIn('payroll_runs.status', ['processed', 'finalized', 'paid'])
            ->whereRaw('(payroll_runs.year * 100 + payroll_runs.month) >= ?', [$fromKey])
            ->whereRaw('(payroll_runs.year * 100 + payroll_runs.month) < ?', [$run->year * 100 + $run->month]);
    }

    /** First month (yyyymm) of the Apr-Sep / Oct-Mar half-year the run falls in (ESI and half-yearly PT). */
    private function halfYearStartKey(PayrollRun $run): int
    {
        return match (true) {
            $run->month >= 10 => $run->year * 100 + 10,
            $run->month <= 3 => ($run->year - 1) * 100 + 10,
            default => $run->year * 100 + 4,
        };
    }

    /** ESI was deducted earlier in this contribution period, so coverage continues to its end. */
    private function esiCoveredThisPeriod(Employee $employee, PayrollRun $run): bool
    {
        return $this->earlierPayslips($employee, $run, $this->halfYearStartKey($run))->where('payslips.esi_employee', '>', 0)->exists();
    }

    /**
     * Half-yearly PT (Kerala): someone leaving this month before the half-year's PT month pays
     * PT now, on what they actually earned in the half-year. Null = the normal monthly rule.
     */
    private function leaverHalfYearIncome(Employee $employee, PayrollRun $run, array $config, float $gross, CarbonImmutable $start, CarbonImmutable $end): ?float
    {
        $basis = $config['basis'] ?? config('statutory.pt.' . ($config['state'] ?? '') . '.basis', 'monthly');
        $left = $employee->date_of_leaving ? CarbonImmutable::parse($employee->date_of_leaving)->startOfDay() : null;
        if ($basis !== 'half_yearly' || ! $left || $left->lt($start) || $left->gt($end)) {
            return null;
        }

        $earlier = $this->earlierPayslips($employee, $run, $this->halfYearStartKey($run));
        if ((clone $earlier)->where('payslips.professional_tax', '>', 0)->exists()) {
            return null; // already charged this half-year
        }

        return round((float) $earlier->sum('payslips.gross_pay') + $gross, 2);
    }

    private function basicMonthly(Collection $earningLines): float
    {
        $basic = $earningLines->first(fn ($s) => $s->component->is_basic && $s->component->calculation_type === 'fixed')
            ?? $earningLines->first(fn ($s) => str_starts_with(strtolower($s->component->name), 'basic') && $s->component->calculation_type === 'fixed')
            ?? $earningLines->first(fn ($s) => $s->component->calculation_type === 'fixed');

        return $basic ? (float) $basic->amount : 0.0;
    }

    private function isPercentOfGross(SalaryStructure $line): bool
    {
        return $line->component->calculation_type === 'percentage' && $line->component->percentage_of === 'gross';
    }

    private function monthlyAmount(SalaryStructure $line, float $basicMonthly, float $grossBase): float
    {
        if ($line->component->calculation_type !== 'percentage') {
            return (float) $line->amount;
        }

        $base = $line->component->percentage_of === 'gross' ? $grossBase : $basicMonthly;

        return round($base * (float) $line->amount / 100, 2);
    }

    private function earningEntry(SalaryStructure $line, float $monthly, float $proration, float $employedShare): array
    {
        $c = $line->component;
        $earned = $c->prorate ? round($monthly * $proration, 2) : round($monthly, 2);

        return [
            'code' => $c->code,
            'name' => $c->name,
            'monthly' => round($monthly, 2),
            'rate' => $c->prorate ? round($monthly * $employedShare, 2) : round($monthly, 2), // for the employed days
            'earned' => $earned,
            'kind' => 'structure',
            'prorated' => (bool) $c->prorate,
            'variable' => (bool) $c->is_variable,
            'pf' => (bool) $c->pf_applicable,
            'esi' => (bool) $c->esi_applicable,
            'taxable' => (bool) $c->taxable,
        ];
    }

    private function tds(Employee $employee, PayrollRun $run, array $config, float $taxableGross, array $earnings, int $fyStartMonth): array
    {
        // Rules configured before the income-tax engine carry custom slabs:
        // keep computing them exactly as they always were.
        if (! empty($config['slabs']) && ($config['mode'] ?? 'custom_slabs') === 'custom_slabs') {
            return ['mode' => 'custom_slabs', 'amount' => $this->legacySlabTax($taxableGross, $config['slabs'])];
        }

        $fyStartYear = $run->month >= $fyStartMonth ? $run->year : $run->year - 1;
        $monthsRemaining = (($fyStartMonth + 12 - $run->month - 1) % 12) + 1;
        // Leaving by this month's end: no salary after it to project, so the year's tax settles now.
        if ($employee->date_of_leaving && CarbonImmutable::parse($employee->date_of_leaving)->lte(CarbonImmutable::create($run->year, $run->month, 1)->endOfMonth())) {
            $monthsRemaining = 1;
        }
        $fyStartKey = $fyStartYear * 100 + $fyStartMonth;
        $runKey = $run->year * 100 + $run->month;

        $ytd = Payslip::query()
            ->join('payroll_runs', 'payroll_runs.id', '=', 'payslips.payroll_run_id')
            ->where('payslips.employee_id', $employee->id)
            ->where('payslips.payroll_run_id', '!=', $run->id)
            ->whereIn('payroll_runs.status', ['processed', 'finalized', 'paid'])
            ->whereRaw('(payroll_runs.year * 100 + payroll_runs.month) >= ?', [$fyStartKey])
            ->whereRaw('(payroll_runs.year * 100 + payroll_runs.month) < ?', [$runKey])
            ->selectRaw('COALESCE(SUM(payslips.taxable_gross), 0) as taxable, COALESCE(SUM(payslips.tds), 0) as tds')
            ->first();

        $monthlyFixed = array_sum(array_map(
            fn ($e) => ($e['kind'] ?? '') === 'structure' && $e['taxable'] && empty($e['variable']) ? (float) $e['monthly'] : 0,
            $earnings
        ));

        return ['mode' => 'income_tax'] + $this->statutory->monthlyTds([
            'regime' => $employee->tax_regime ?: 'new',
            'ytd_taxable' => (float) $ytd->taxable,
            'ytd_tds' => (float) $ytd->tds,
            'current_taxable' => $taxableGross,
            'monthly_taxable_fixed' => $monthlyFixed,
            'months_remaining' => $monthsRemaining,
            'declared_deductions' => (float) $employee->declared_deductions,
        ], $config);
    }

    /** The original annualised-slab method (no deductions, rebate or cess). */
    private function legacySlabTax(float $monthlyGross, array $slabs): float
    {
        $annual = $monthlyGross * 12;
        $tax = 0.0;
        $previous = 0.0;

        foreach ($slabs as $slab) {
            $upTo = (float) ($slab['up_to'] ?? 0);
            $rate = (float) ($slab['rate'] ?? 0) / 100;
            if ($annual <= $upTo) {
                $tax += ($annual - $previous) * $rate;
                break;
            }
            $tax += ($upTo - $previous) * $rate;
            $previous = $upTo;
        }

        if ($slabs) {
            $last = end($slabs);
            if ($annual > (float) ($last['up_to'] ?? 0)) {
                $tax += ($annual - (float) $last['up_to']) * ((float) ($last['rate'] ?? 0) / 100);
            }
        }

        return round($tax / 12, 2);
    }
}
