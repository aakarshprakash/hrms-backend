<?php

namespace App\Services\Payroll;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\Notifications\NotificationMessages;
use App\Services\Notifications\Notifier;
use App\Services\Attendance\AttendanceProcessor;
use App\Support\Tenancy\TenantStorage;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Payroll run lifecycle:
 *
 *   draft ──process──▶ processed ──finalize──▶ finalized ──mark paid──▶ paid
 *     ▲                   │  ▲                     │
 *     └──(edit inputs)────┘  └──────reopen─────────┘
 *
 * processed  payslips computed and reviewable; employees can't see them yet;
 *            re-processing replaces them.
 * finalized  the period's attendance is locked (reprocessing and manual edits
 *            skip it) and payslips are published to employees.
 * paid       salaries disbursed; the run is closed.
 */
class PayrollRunService
{
    public const EDITABLE = ['draft', 'processed'];

    public function __construct(
        private readonly PayrollEngine $engine,
        private readonly PayslipPresenter $presenter,
    ) {
    }

    /**
     * Everyone the run pays: employed at the branch at any point in the month and in the run's
     * scope (all, one payroll group, or nobody's group) -- minus anyone another run of the same
     * branch and month already has a payslip for, so moving someone between groups mid-month
     * can never pay them twice.
     */
    public function employeesFor(PayrollRun $run): Collection
    {
        [$start, $end] = $this->period($run);

        return Employee::withoutGlobalScope(BranchScope::class)
            ->with('branch')
            ->where('branch_id', $run->branch_id)
            ->when($run->scope === 'group', fn ($q) => $q->where('payroll_group_id', $run->payroll_group_id))
            ->when($run->scope === 'ungrouped', fn ($q) => $q->whereNull('payroll_group_id'))
            ->whereNotIn('id', $this->paidElsewhere($run))
            ->where(fn ($q) => $q->whereNull('date_of_joining')->orWhere('date_of_joining', '<=', $end))
            ->where(fn ($q) => $q->where(fn ($a) => $a->where('status', 'active')->where(fn ($l) => $l->whereNull('date_of_leaving')->orWhere('date_of_leaving', '>=', $start)))
                ->orWhere(fn ($t) => $t->whereNotNull('date_of_leaving')->where('date_of_leaving', '>=', $start))
                // A leaver whose F&F settlement this run pays (their own last month was already finalized).
                ->orWhereIn('id', \App\Models\PayrollRunAdjustment::where('payroll_run_id', $run->id)->whereNotNull('meta->exit_id')->select('employee_id')))
            ->orderBy('first_name')
            ->get();
    }

    /**
     * Employees with a payslip in another run of the same month: any run of the same branch, or a
     * processed / finalized / paid run of another branch (someone transferred mid-month is paid
     * once, by the branch that ran first).
     */
    public function paidElsewhere(PayrollRun $run): Collection
    {
        return Payslip::query()
            ->join('payroll_runs', 'payroll_runs.id', '=', 'payslips.payroll_run_id')
            ->where('payroll_runs.month', $run->month)->where('payroll_runs.year', $run->year)
            ->where('payroll_runs.id', '!=', $run->id)
            ->where(fn ($q) => $q->where('payroll_runs.branch_id', $run->branch_id)
                ->orWhereIn('payroll_runs.status', ['processed', 'finalized', 'paid']))
            ->pluck('payslips.employee_id');
    }

    /** Compute everyone without saving anything. */
    public function preview(PayrollRun $run): array
    {
        $context = $this->engine->contextFor($run);

        $rows = $this->employeesFor($run)->map(fn (Employee $e) => ['employee' => $e] + $this->engine->compute($e, $run, $context));

        return ['rows' => $rows, 'totals' => $this->totals($rows)];
    }

    public function process(PayrollRun $run, User $by): PayrollRun
    {
        abort_if($run->status === 'processing' && ! $run->isStuck(), 409,
            'This payroll run is being processed right now. Wait a minute and refresh.');
        $this->assertStatus($run, [...self::EDITABLE, 'processing'], 'Only a draft or processed run can be (re)processed.');

        // An interrupted run (stuck in "processing") restarts from draft.
        $previous = $run->status === 'processing' ? 'draft' : $run->status;
        $claimed = PayrollRun::whereKey($run->id)
            ->where(fn ($q) => $q->whereIn('status', self::EDITABLE)
                ->orWhere(fn ($s) => $s->where('status', 'processing')->where('updated_at', '<', now()->subMinutes(PayrollRun::STUCK_AFTER_MINUTES))))
            ->update(['status' => 'processing', 'updated_at' => now()]);
        abort_if($claimed === 0, 409, 'This payroll run is already being processed.');
        // Keep the model in step with the claim, so "processed" below is saved even when re-processing a processed run.
        $run->forceFill(['status' => 'processing'])->syncOriginalAttribute('status');

        // Big runs take longer than a typical 30-second request limit; don't let PHP stop half-way.
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }

        try {
            $context = $this->engine->contextFor($run);
            $employees = $this->employeesFor($run);
            $this->refreshAttendance($run, $employees);
            $rows = collect();
            // Collected before recomputing: the upserts below clear pdf_path.
            $stalePdfs = Payslip::where('payroll_run_id', $run->id)->whereNotNull('pdf_path')->pluck('pdf_path');

            DB::transaction(function () use ($run, $employees, $context, &$rows) {
                foreach ($employees as $employee) {
                    $result = $this->engine->compute($employee, $run, $context);
                    $rows->push($result);

                    Payslip::updateOrCreate(
                        ['payroll_run_id' => $run->id, 'employee_id' => $employee->id],
                        array_merge(array_diff_key($result, ['warnings' => true]), ['pdf_path' => null, 'published_at' => null])
                    );
                }

                // A re-run after someone left the period removes their stale payslip.
                Payslip::where('payroll_run_id', $run->id)->whereNotIn('employee_id', $employees->pluck('id'))->delete();

                // The loan ledger mirrors what these payslips deducted.
                app(LoanService::class)->syncRun($run, $rows);
            });

            foreach ($stalePdfs as $path) {
                Storage::delete($path);
            }

            $run->forceFill([
                'status' => 'processed',
                'run_by' => $by->id,
                'run_at' => now(),
                'processed_at' => now(),
                'totals' => $this->totals($rows),
            ])->save();
        } catch (\Throwable $e) {
            PayrollRun::whereKey($run->id)->update(['status' => $previous]);
            throw $e;
        }

        return $run->fresh();
    }

    public function finalize(PayrollRun $run, User $by): PayrollRun
    {
        // A run whose inputs changed after processing is back in draft (see PayrollLock::markStale).
        $this->assertStatus($run, ['processed'], $run->status === 'draft' && $run->processed_at
            ? 'Something changed after this run was processed (leave, attendance, overtime, salary...). Process it again before finalizing.'
            : 'Process the payroll run before finalizing it.');
        abort_if(Payslip::where('payroll_run_id', $run->id)->doesntExist(), 422, 'This run has no payslips.');

        [$start, $end] = $this->period($run);
        $this->assertFinalizable($run, $by, $start, $end);

        DB::transaction(function () use ($run, $by, $start, $end) {
            Attendance::whereIn('employee_id', Payslip::where('payroll_run_id', $run->id)->select('employee_id'))
                ->whereBetween('date', [$start, $end])
                ->update(['locked_at' => now()]);

            Payslip::where('payroll_run_id', $run->id)->update(['published_at' => now()]);

            $run->forceFill(['status' => 'finalized', 'finalized_at' => now(), 'finalized_by' => $by->id])->save();
        });

        activity('payroll')->performedOn($run)->causedBy($by)->event('finalized')
            ->withProperties(['attributes' => ['status' => 'finalized'] + ($run->totals ?? [])])->log('Payroll finalized');

        $this->notifyPayslips($run);

        return $run->fresh();
    }

    /**
     * "Your payslip is ready" to everyone in a finalized run (or one employee, to send it again):
     * in the app for people who sign in, and by WhatsApp / SMS with a PDF link for everyone with
     * a phone, when the organisation has those switched on. Returns how many were sent.
     */
    public function notifyPayslips(PayrollRun $run, ?int $employeeId = null): int
    {
        $sent = 0;
        try {
            $payslips = Payslip::with('employee:id,company_id,user_id,first_name,last_name,email,phone')
                ->where('payroll_run_id', $run->id)
                ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))
                ->get();
            $messages = app(NotificationMessages::class);
            $notifier = app(Notifier::class);

            foreach ($payslips as $payslip) {
                if ($payslip->employee) {
                    $notifier->sendToEmployee($payslip->employee, $messages->payslipPublished($payslip, $run, $payslip->employee));
                    $sent++;
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return $sent;
    }

    /** Back to processed for corrections -- only before salaries are paid. */
    public function reopen(PayrollRun $run, User $by, ?string $reason = null): PayrollRun
    {
        $this->assertStatus($run, ['finalized'], 'Only a finalized (unpaid) run can be reopened.');
        $exported = $this->bankExported($run);
        if ($exported && trim((string) $reason) === '') {
            abort(response()->json([
                'message' => 'The bank file for this run has already been exported. Give a reason to reopen it, and tell the bank if amounts change.',
                'code' => 'BANK_FILE_EXPORTED',
            ], 422));
        }
        [$start, $end] = $this->period($run);

        DB::transaction(function () use ($run, $start, $end) {
            Attendance::whereIn('employee_id', Payslip::where('payroll_run_id', $run->id)->select('employee_id'))
                ->whereBetween('date', [$start, $end])
                ->update(['locked_at' => null]);

            Payslip::where('payroll_run_id', $run->id)->update(['published_at' => null]);

            $run->forceFill(['status' => 'processed', 'finalized_at' => null, 'finalized_by' => null])->save();
        });

        activity('payroll')->performedOn($run)->causedBy($by)->event('reopened')
            ->withProperties(['reason' => $reason, 'bank_file_exported' => $exported])->log('Payroll reopened');

        return $run->fresh();
    }

    public function markPaid(PayrollRun $run, User $by, ?string $reference, ?string $paidOn): PayrollRun
    {
        $this->assertStatus($run, ['finalized'], 'Finalize the run before marking it paid.');

        $run->forceFill([
            'status' => 'paid',
            'paid_at' => $paidOn ? CarbonImmutable::parse($paidOn) : now(),
            'payment_reference' => $reference,
        ])->save();

        activity('payroll')->performedOn($run)->causedBy($by)->event('paid')
            ->withProperties(['attributes' => ['payment_reference' => $reference]])->log('Payroll marked paid');

        return $run->fresh();
    }

    /** Generate (or reuse) a payslip's PDF; returns the storage path. */
    public function pdfPath(Payslip $payslip): string
    {
        if ($payslip->pdf_path && Storage::exists($payslip->pdf_path)) {
            return $payslip->pdf_path;
        }

        $run = $payslip->payrollRun;
        $pdf = Pdf::loadView('payslip', ['p' => $this->presenter->present($payslip)])->setPaper('a4');
        $path = TenantStorage::path($payslip->company_id,
            "payslips/{$run->year}/" . str_pad((string) $run->month, 2, '0', STR_PAD_LEFT) . '/payslip_' . self::safeCode($payslip->employee?->employee_code) . "_{$payslip->id}.pdf");

        Storage::put($path, $pdf->output());
        $payslip->forceFill(['pdf_path' => $path])->saveQuietly();

        return $path;
    }

    public function totals(Collection $rows): array
    {
        $sum = fn (string $key) => round((float) $rows->sum($key), 2);

        return [
            'employees' => $rows->count(),
            'gross' => $sum('gross_pay'),
            'deductions' => $sum('total_deductions'),
            'net' => $sum('net_pay'),
            'employer_cost' => $sum('employer_cost'),
            'pf_employee' => $sum('pf_employee'),
            'pf_employer' => round($sum('pf_employer') + $sum('eps_employer'), 2),
            'esi_employee' => $sum('esi_employee'),
            'esi_employer' => $sum('esi_employer'),
            'professional_tax' => $sum('professional_tax'),
            'tds' => $sum('tds'),
            'lop_days' => $sum('lop_days'),
            'lop_amount' => round((float) $rows->sum(fn ($r) => (float) data_get($r, 'breakdown_json.totals.lop', 0)), 2),
            'warnings' => $rows->sum(fn ($r) => count($r['warnings'] ?? [])),
        ];
    }

    /** @return array{0: string, 1: string} */
    public function period(PayrollRun $run): array
    {
        $start = CarbonImmutable::create($run->year, $run->month, 1);

        return [$start->toDateString(), $start->endOfMonth()->toDateString()];
    }

    /** An employee code made safe for file names and headers (it is free text). */
    public static function safeCode(?string $code): string
    {
        return trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $code), '-') ?: 'employee';
    }

    /**
     * Re-derive the month's attendance from punches before paying it, so days the nightly job or
     * a device sync missed are evaluated (absent days become absent rows). Locked and manually
     * entered days are left alone by the processor; days not over yet are skipped.
     */
    private function refreshAttendance(PayrollRun $run, Collection $employees): void
    {
        [$start, $end] = $this->period($run);
        $to = min($end, now()->toDateString());
        // missing_day_policy = "paid": the branch pays unrecorded days, so nothing to derive.
        if ($employees->isEmpty() || $to < $start || $run->branch?->attendanceSetting('missing_day_policy', 'lop') === 'paid') {
            return;
        }

        try {
            app(AttendanceProcessor::class)->processEmployees($employees, $start, $to);
        } catch (\Throwable $e) {
            // Payroll still runs on the stored rows; missing days count as LOP in the summarizer.
            report($e);
        }
    }

    /** Checks before payslips go out: separation of duties, nothing pending, no negative net pay. */
    private function assertFinalizable(PayrollRun $run, User $by, string $start, string $end): void
    {
        // Maker / checker: whoever processed the run doesn't publish it -- unless nobody else can.
        // The Owner (tenant admin) is exempt: GRAND-MOTORS-FINE-TUNING-PLAN.md line 63.
        $selfFinalize = $run->run_by && (int) $run->run_by === (int) $by->id;
        if ($selfFinalize && $by->isTenantAdmin()) {
            activity('payroll')->performedOn($run)->causedBy($by)->event('self_finalized_owner')
                ->log('Payroll finalized by the Owner who also processed it (Owner is exempt from maker / checker)');
        } elseif ($selfFinalize) {
            $otherCheckers = User::withoutGlobalScope(BranchScope::class)
                ->where('company_id', $run->company_id)->where('is_active', true)->whereKeyNot($by->id)
                ->get()->filter(fn (User $u) => ! $u->isPlatformAdmin() && $u->can('payroll.finalize'))->count();
            abort_if($otherCheckers > 0, 422, 'You processed this payroll run, so someone else has to finalize it (maker / checker).');
            activity('payroll')->performedOn($run)->causedBy($by)->event('self_finalized')
                ->log('Payroll finalized by the same user who processed it (only one user can finalize)');
        }

        $pending = app(PayrollLock::class)->pendingRequests($run, $start, $end);
        if ($pending) {
            abort(response()->json([
                'message' => count($pending) . ' leave / overtime / punch-correction request(s) for this month are still pending. Approve or reject them, process again, then finalize.',
                'code' => 'PENDING_REQUESTS',
                'pending' => $this->withNames($pending),
            ], 422));
        }

        $negative = Payslip::where('payroll_run_id', $run->id)->where('net_pay', '<', 0)->get(['employee_id', 'net_pay'])
            ->map(fn ($p) => ['employee_id' => $p->employee_id, 'net_pay' => (float) $p->net_pay])->all();
        if ($negative) {
            abort(response()->json([
                'message' => count($negative) . ' employee(s) have negative net pay. Fix the deductions or adjustments, process again, then finalize.',
                'code' => 'NEGATIVE_NET_PAY',
                'employees' => $this->withNames($negative),
            ], 422));
        }
    }

    private function withNames(array $rows): array
    {
        $names = Employee::withoutGlobalScope(BranchScope::class)->whereIn('id', array_column($rows, 'employee_id'))
            ->get(['id', 'first_name', 'last_name', 'employee_code'])->keyBy('id');

        return array_map(fn ($r) => $r + [
            'employee_name' => $names->get($r['employee_id'])?->full_name,
            'employee_code' => $names->get($r['employee_id'])?->employee_code,
        ], $rows);
    }

    /** Whether a bank sheet or letter has been exported for this run (logged by bankExport). */
    public function bankExported(PayrollRun $run): bool
    {
        return \Spatie\Activitylog\Models\Activity::where('subject_type', $run->getMorphClass())
            ->where('subject_id', $run->id)->where('event', 'bank_export')->exists();
    }

    private function assertStatus(PayrollRun $run, array $allowed, string $message): void
    {
        if (! in_array($run->status, $allowed, true)) {
            throw new HttpException(422, $message);
        }
    }

}
