<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\PayrollGroup;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Services\Payroll\PayrollRunService;
use App\Support\Csv;
use App\Support\Xlsx;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Payroll runs (one per branch per month) and their lifecycle; see
 * PayrollRunService for the state machine.
 */
class PayrollRunController extends Controller
{
    public function __construct(private readonly PayrollRunService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $branchId = $this->requestedBranchId();

        $runs = PayrollRun::with(['branch:id,name', 'group:id,name,color'])
            ->withCount('payslips')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->filled('year'), fn ($q) => $q->where('year', $request->integer('year')))
            ->when($request->filled('month'), fn ($q) => $q->where('month', $request->integer('month')))
            ->when($request->filled('status'), fn ($q) => $q->whereIn('status', explode(',', (string) $request->input('status'))))
            ->orderByDesc('year')->orderByDesc('month')->orderBy('branch_id')
            ->get();

        return response()->json(['data' => $runs]);
    }

    /**
     * POST /payroll-runs -- {branch_id, month, year}, or {all_branches: true,
     * month, year} to open the month for every branch the user manages.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required_without:all_branches', 'nullable', 'integer', 'exists:branches,id'],
            'all_branches' => ['sometimes', 'boolean'],
            'month' => ['required', 'integer', 'between:1,12'],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'notes' => ['nullable', 'string', 'max:1000'],
            // Who the run pays: everyone (default), one payroll group, or everyone in no group.
            'scope' => ['sometimes', 'in:all,group,ungrouped'],
            'payroll_group_id' => ['required_if:scope,group', 'nullable', 'integer', 'exists:payroll_groups,id'],
        ]);
        $scope = $validated['scope'] ?? 'all';
        $groupId = $scope === 'group' ? (int) $validated['payroll_group_id'] : null;
        abort_if($scope !== 'all' && ! empty($validated['all_branches']), 422, 'Pick one branch to run payroll for a group.');
        if ($groupId) {
            $group = PayrollGroup::findOrFail($groupId);
            abort_unless($group->branch_id === (int) $validated['branch_id'], 422, 'That payroll group belongs to another branch.');
            abort_unless($group->is_active, 422, 'That payroll group is archived.');
        }

        $period = CarbonImmutable::create($validated['year'], $validated['month'], 1);
        // Next month by the organisation's calendar (on 1 Nov at 01:30 IST the UTC clock still says October).
        $next = CarbonImmutable::now(\App\Support\Tenancy\OrgTime::zone(app(\App\Support\Tenancy\TenantContext::class)->company()))->startOfMonth()->addMonth();
        abort_if($period->format('Ym') > $next->format('Ym'), 422, 'Payroll can only be opened up to next month.');

        $allowed = $request->user()->accessibleBranchIds();
        $branchIds = ! empty($validated['all_branches'])
            ? Branch::when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed))->pluck('id')->all()
            : [(int) $validated['branch_id']];

        $created = [];
        foreach ($branchIds as $branchId) {
            $this->authorizeBranch($branchId, 'You are not allowed to manage payroll for this branch.');

            // One run per branch, month and scope; and "all employees" can't sit next to group runs
            // (both would pay the same people).
            $existing = PayrollRun::with('group:id,name')->where('branch_id', $branchId)
                ->where('month', $validated['month'])->where('year', $validated['year'])->get();
            $clash = match (true) {
                $existing->isEmpty() => null,
                $scope === 'all' => $existing->contains('scope', 'all')
                    ? 'A payroll run for this branch and month already exists.'
                    : 'This month is already being paid by group: ' . $existing->map->scopeLabel()->implode(', ') . '. Add a run for the remaining group(s) instead.',
                $existing->contains('scope', 'all') => 'This month already has a run for all employees of the branch. Delete it first to pay by group.',
                $existing->contains('scope_key', PayrollRun::scopeKey($scope, $groupId)) => 'A payroll run for this group and month already exists.',
                default => null,
            };

            if ($clash) {
                if (empty($validated['all_branches'])) {
                    return response()->json(['message' => $clash], 422);
                }
                continue;
            }

            $created[] = PayrollRun::create([
                'branch_id' => $branchId,
                'payroll_group_id' => $groupId,
                'scope' => $scope,
                'scope_key' => PayrollRun::scopeKey($scope, $groupId),
                'month' => $validated['month'],
                'year' => $validated['year'],
                'status' => 'draft',
                'notes' => $validated['notes'] ?? null,
            ]);
        }

        abort_if(empty($created), 422, 'Payroll for this month already exists for every branch.');

        return response()->json([
            'data' => count($created) === 1 ? $created[0] : $created,
            'message' => count($created) === 1 ? 'Payroll run created.' : count($created) . ' payroll runs created.',
        ], 201);
    }

    public function show(PayrollRun $run): JsonResponse
    {
        $run->load(['branch:id,name,payroll_days_in_month,salary_debit_account','group:id,name,color', 'runBy:id,name', 'finalizedBy:id,name'])->loadCount('payslips');

        // Which statutory deductions the branch has switched on, so the page can say when none are.
        $statutory = \App\Models\StatutoryRule::where('branch_id', $run->branch_id)->where('is_active', true)->pluck('rule_type')->unique()->values();

        return response()->json(['data' => $run->toArray() + ['statutory_rules' => $statutory]]);
    }

    public function destroy(PayrollRun $run): JsonResponse
    {
        $this->authorizeRun($run);
        abort_if($run->status === 'processing' && ! $run->isStuck(), 409,
            'This payroll run is being processed right now. Wait a minute, then try again.');
        abort_if($run->status === 'paid', 422, 'A paid payroll run can’t be deleted: salaries have gone out.');
        abort_if($run->status === 'finalized', 422, 'A finalized payroll run can’t be deleted. Reopen it first, then delete it.');

        foreach (Payslip::where('payroll_run_id', $run->id)->whereNotNull('pdf_path')->pluck('pdf_path') as $path) {
            Storage::delete($path);
        }
        $run->delete();

        return response()->json(['message' => 'Payroll run deleted.']);
    }

    /** POST /payroll-runs/{run}/run -- compute (or recompute) every payslip. */
    public function run(Request $request, PayrollRun $run): JsonResponse
    {
        $this->authorizeRun($run);
        $run = $this->service->process($run, $request->user());

        $warnings = $run->totals['warnings'] ?? 0;

        return response()->json([
            'data' => $run,
            'message' => "Payroll processed for {$run->totals['employees']} employee(s)."
                . ($warnings ? " {$warnings} warning(s) to review." : ' Review it, then finalize to publish payslips.'),
        ]);
    }

    /** Live, read-only computation -- nothing is saved. */
    public function preview(PayrollRun $run): JsonResponse
    {
        $this->authorizeRun($run);
        abort_unless($run->isEditable(), 422, 'Only a draft or processed run can be previewed.');

        $result = $this->service->preview($run);

        return response()->json(['data' => [
            'rows' => $result['rows']->map(fn ($r) => [
                'employee' => [
                    'id' => $r['employee']->id,
                    'employee_code' => $r['employee']->employee_code,
                    'name' => $r['employee']->full_name,
                ],
                'gross_pay' => $r['gross_pay'],
                'total_deductions' => $r['total_deductions'],
                'net_pay' => $r['net_pay'],
                'payable_days' => $r['payable_days'],
                'lop_days' => $r['lop_days'],
                'employer_cost' => $r['employer_cost'],
                'breakdown_json' => $r['breakdown_json'],
                'warnings' => $r['warnings'],
            ])->values(),
            'totals' => array_merge($result['totals'], [
                // legacy keys
                'employee_count' => $result['totals']['employees'],
                'total_gross' => $result['totals']['gross'],
                'total_deductions' => $result['totals']['deductions'],
                'total_net' => $result['totals']['net'],
            ]),
        ]]);
    }

    public function finalize(Request $request, PayrollRun $run): JsonResponse
    {
        $this->authorizeRun($run);

        return response()->json([
            'data' => $this->service->finalize($run, $request->user()),
            'message' => 'Payroll finalized. Payslips are now visible to employees and the month\'s attendance is locked.',
        ]);
    }

    public function reopen(Request $request, PayrollRun $run): JsonResponse
    {
        $this->authorizeRun($run);

        return response()->json([
            'data' => $this->service->reopen($run, $request->user(), $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null),
            'message' => 'Payroll reopened. Payslips are hidden from employees until you finalize again.',
        ]);
    }

    public function markPaid(Request $request, PayrollRun $run): JsonResponse
    {
        $this->authorizeRun($run);
        $validated = $request->validate([
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'paid_on' => ['nullable', 'date', 'before_or_equal:today'],
        ]);

        return response()->json([
            'data' => $this->service->markPaid($run, $request->user(), $validated['payment_reference'] ?? null, $validated['paid_on'] ?? null),
            'message' => 'Payroll marked as paid.',
        ]);
    }

    /**
     * Send published payslips again -- everyone in the run, or one employee (lost the message,
     * changed phone). Goes on the channels chosen for "Payslip published", with a fresh PDF link.
     */
    public function sendPayslips(Request $request, PayrollRun $run): JsonResponse
    {
        $this->authorizeRun($run);
        abort_unless(in_array($run->status, ['finalized', 'paid'], true), 422, 'Payslips go out once the run is finalized.');
        $v = $request->validate(['employee_id' => ['nullable', 'integer']]);
        if (! empty($v['employee_id'])) {
            $this->authorizeEmployeeVisible((int) $v['employee_id']);
        }

        $sent = $this->service->notifyPayslips($run, $v['employee_id'] ?? null);
        $channels = \App\Models\NotificationSetting::for($run->company_id)->channelsFor('payslip.published');
        $labels = ['in_app' => 'the app', 'email' => 'email', 'sms' => 'SMS', 'whatsapp' => 'WhatsApp'];

        return response()->json([
            'data' => ['sent' => $sent, 'channels' => $channels],
            'message' => $sent
                ? "Sent {$sent} payslip(s) by " . implode(', ', array_map(fn ($c) => $labels[$c] ?? $c, $channels)) . '.'
                    . (in_array('whatsapp', $channels, true) ? '' : ' Turn on WhatsApp for “Payslip published” in Settings → Notifications to send them on WhatsApp.')
                : 'No payslips to send.',
        ]);
    }

    public function status(PayrollRun $run): JsonResponse
    {
        $run->loadCount('payslips');

        return response()->json(['data' => [
            'id' => $run->id,
            'status' => $run->status,
            'payslips_count' => $run->payslips_count,
            'run_at' => $run->run_at,
            'totals' => $run->totals,
        ]]);
    }

    /**
     * GET /payroll-runs/{run}/bank-export?format=xlsx|pdf&cheque_no=&cheque_date=
     * The bulk salary sheet in the layout the bank accepts (Serial_No, Debit_Ac,
     * Amount, IFSC_Code, Credit_Ac_No, Beneficiary_Name, Scheme_Type), or the
     * request letter (pdf) that is signed and handed over with it.
     */
    public function bankExport(Request $request, PayrollRun $run): StreamedResponse
    {
        $this->authorizeRun($run);
        // Every decrypted account number of the run is in this file.
        abort_unless($request->user()->can('employees.sensitive') || $request->user()->can('payroll.export'), 403,
            'Exporting the bank file needs the "payroll.export" or "employees.sensitive" permission.');
        abort_unless(in_array($run->status, ['finalized', 'paid'], true), 422, 'Finalize the payroll run before exporting the bank file.');
        $params = $request->validate([
            'format' => ['nullable', 'in:xlsx,pdf'],
            'cheque_no' => ['nullable', 'string', 'max:30'],
            'cheque_date' => ['nullable', 'date'],
        ]);

        $run->loadMissing('branch.company');
        // The paying legal entity: the branch's own salary account, else its business's.
        $employer = \App\Models\Business::identityFor($run->branch, $run->branch?->company);
        $debitAccount = $run->branch?->salary_debit_account ?: $employer->salary_debit_account;
        abort_unless($debitAccount, 422, 'Set the salary debit account for this branch or its business first (Settings → Branches / Businesses).');

        // Cash and cheque staff are paid outside the bank file.
        $payslips = Payslip::with('employee')->where('payroll_run_id', $run->id)->get()
            ->filter(fn ($slip) => ! in_array($slip->employee?->payment_method, ['cash', 'cheque'], true))
            ->sortBy(fn ($slip) => $slip->employee?->employee_code)->values();

        // Nobody silently drops out of the bank file: negative net pay refuses the export (finalize
        // already blocks it); zero net pay is left out but logged and named in X-Excluded-Employees.
        $unpaid = $payslips->filter(fn ($slip) => (float) $slip->net_pay <= 0)
            ->map(fn ($slip) => ['name' => $slip->employee?->full_name, 'employee_code' => $slip->employee?->employee_code, 'net_pay' => (float) $slip->net_pay])
            ->values()->all();
        $negative = array_values(array_filter($unpaid, fn ($u) => $u['net_pay'] < 0));
        if ($negative) {
            abort(response()->json([
                'message' => 'These employees have negative net pay. Reopen the run, fix their deductions, then export.',
                'code' => 'NEGATIVE_NET_PAY',
                'employees' => $negative,
            ], 422));
        }
        $payslips = $payslips->filter(fn ($slip) => (float) $slip->net_pay > 0)->values();
        $excludedHeader = ! $unpaid ? [] : ['X-Excluded-Employees' => implode(',', array_map(fn ($u) => PayrollRunService::safeCode($u['employee_code']), $unpaid))];

        $missing = $payslips->filter(fn ($slip) => ! $slip->employee?->bank_account_number || ! $slip->employee?->bank_ifsc_code)
            ->map(fn ($slip) => $slip->employee?->full_name)->values()->all();
        if ($missing) {
            abort(response()->json(['message' => 'Add bank account and IFSC for these employees before exporting.', 'missing' => $missing], 422));
        }

        $rows = $payslips->map(fn ($slip, $i) => [
            'serial' => (string) ($i + 1),
            'amount' => round((float) $slip->net_pay, 2),
            'ifsc' => strtoupper(trim((string) $slip->employee->bank_ifsc_code)),
            'account' => preg_replace('/\s+/', '', (string) $slip->employee->bank_account_number),
            'name' => strtoupper(trim($slip->employee->full_name)),
        ])->all();
        $total = round(array_sum(array_column($rows, 'amount')), 2);

        $chequeDate = CarbonImmutable::parse($params['cheque_date'] ?? now());
        $chequeLine = 'CH:' . ($params['cheque_no'] ?? $run->payment_reference ?? '') . ' DT.' . $chequeDate->format('d.m.Y');
        $title = strtoupper(trim(($employer->name ?? '') . ' ' . $run->branch->name));
        $stem = 'bulk-salary-' . str_replace(' ', '-', strtolower($run->branch->name)) . "-{$run->year}-" . str_pad((string) $run->month, 2, '0', STR_PAD_LEFT)
            . ($run->scope_key !== 'all' ? "-{$run->scope_key}" : '');

        $pdf = ($params['format'] ?? 'xlsx') === 'pdf';
        activity('payroll')->performedOn($run)->event('bank_export')
            ->withProperties(['format' => $pdf ? 'pdf' : 'xlsx', 'cheque_no' => $params['cheque_no'] ?? null, 'employees' => count($rows), 'total' => $total, 'left_out_zero_net' => $unpaid])
            ->log($pdf ? 'Bank request letter exported' : 'Bank transfer sheet exported');
        \App\Support\Auth\SecurityAudit::export($request, $pdf ? 'bank request letter' : 'bank transfer sheet', ['payroll_run_id' => $run->id, 'year' => $run->year, 'month' => $run->month, 'branch_id' => $run->branch_id], count($rows), $run);

        if ($pdf) {
            $company = $employer;
            $bytes = \Barryvdh\DomPDF\Facade\Pdf::loadView('bank_letter', [
                'company' => $company,
                'logo' => $company?->logo_path ? storage_path('app/public/' . ltrim($company->logo_path, '/')) : null,
                'title' => $title,
                'chequeLine' => $chequeLine,
                'debitAccount' => $debitAccount,
                'rows' => $rows,
                'total' => $total,
            ])->setPaper('a4')->output();

            return response()->streamDownload(fn () => print($bytes), "{$stem}-letter.pdf", ['Content-Type' => 'application/pdf'] + $excludedHeader);
        }

        $sheet = [[$title], [$chequeLine], ['Serial_No', 'Debit_Ac', 'Amount', 'IFSC_Code', 'Credit_Ac_No', 'Beneficiary_Name', 'Scheme_Type']];
        foreach ($rows as $r) {
            $sheet[] = [$r['serial'], (string) $debitAccount, $r['amount'], $r['ifsc'], $r['account'], $r['name'], 'SB'];
        }
        $sheet[] = [];
        $sheet[] = ['', 'TOTAL', $total];
        $bytes = Xlsx::build($sheet, [10, 18, 12, 14, 20, 28, 12], [0, 1, 2, count($sheet) - 1],
            CarbonImmutable::create($run->year, $run->month, 1)->format('M y'));

        return response()->streamDownload(fn () => print($bytes), "{$stem}.xlsx",
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'] + $excludedHeader);
    }

    /** GET /payroll/summary -- cost dashboard from processed and finalized runs. */
    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();
        $allowedBranches = $user->accessibleBranchIds();
        $year = $request->integer('year', (int) date('Y'));
        $branchId = $this->requestedBranchId();

        $base = Payslip::query()
            ->join('payroll_runs', 'payroll_runs.id', '=', 'payslips.payroll_run_id')
            ->where('payroll_runs.year', $year)
            ->whereIn('payroll_runs.status', ['processed', 'finalized', 'paid'])
            ->when($branchId, fn ($q) => $q->where('payroll_runs.branch_id', $branchId))
            ->when(! $branchId && $allowedBranches !== null, fn ($q) => $q->whereIn('payroll_runs.branch_id', $allowedBranches));

        $totals = (clone $base)->selectRaw('
            COALESCE(SUM(payslips.gross_pay),0) gross, COALESCE(SUM(payslips.net_pay),0) net,
            COALESCE(SUM(payslips.total_deductions),0) deductions, COALESCE(SUM(payslips.employer_cost),0) employer_cost,
            COALESCE(SUM(payslips.pf_employee + payslips.pf_employer + payslips.eps_employer),0) pf,
            COALESCE(SUM(payslips.esi_employee + payslips.esi_employer),0) esi,
            COALESCE(SUM(payslips.tds),0) tds, COALESCE(SUM(payslips.professional_tax),0) pt,
            COUNT(DISTINCT payslips.employee_id) employees')->first();

        $monthly = (clone $base)
            ->selectRaw('payroll_runs.month, SUM(payslips.gross_pay) gross_pay, SUM(payslips.net_pay) net_pay, SUM(payslips.total_deductions) total_deductions, SUM(payslips.employer_cost) employer_cost, COUNT(*) headcount')
            ->groupBy('payroll_runs.month')->orderBy('payroll_runs.month')
            ->get()
            ->map(fn ($r) => [
                'month' => (int) $r->month,
                'gross_pay' => (float) $r->gross_pay,
                'net_pay' => (float) $r->net_pay,
                'total_deductions' => (float) $r->total_deductions,
                'employer_cost' => (float) $r->employer_cost,
                'headcount' => (int) $r->headcount,
            ])->values();

        $byDepartment = (clone $base)
            ->join('employees', 'payslips.employee_id', '=', 'employees.id')
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->selectRaw("COALESCE(departments.name, 'Unassigned') as name, COUNT(DISTINCT payslips.employee_id) as employee_count, SUM(payslips.gross_pay) as total_gross")
            ->groupBy(DB::raw("COALESCE(departments.name, 'Unassigned')"))
            ->orderByDesc('total_gross')
            ->get()
            ->map(fn ($r) => ['name' => $r->name, 'employee_count' => (int) $r->employee_count, 'total_gross' => (float) $r->total_gross])
            ->values();

        return response()->json(['data' => [
            'total_gross' => (float) $totals->gross,
            'total_net' => (float) $totals->net,
            'total_deductions' => (float) $totals->deductions,
            'employer_cost' => (float) $totals->employer_cost,
            'statutory' => ['pf' => (float) $totals->pf, 'esi' => (float) $totals->esi, 'tds' => (float) $totals->tds, 'pt' => (float) $totals->pt],
            'employees_paid' => (int) $totals->employees,
            'monthly' => $monthly,
            'by_department' => $byDepartment,
        ]]);
    }

    /**
     * GET payroll-runs/{run}/register -- the salary register for the accountant (and Tally):
     * one row per employee, every earning and deduction in its own column, loss of pay shown
     * against the full rate as on the payslip.
     */
    public function register(PayrollRun $run): StreamedResponse
    {
        $this->authorizeRun($run);
        abort_unless(in_array($run->status, ['processed', 'finalized', 'paid'], true), 422, 'Process the payroll run first.');

        $payslips = Payslip::with(['employee:id,employee_code,first_name,last_name,department_id,designation_id,uan',
            'employee.department:id,name', 'employee.designation:id,title'])
            ->where('payroll_run_id', $run->id)->get()
            ->sortBy(fn ($p) => $p->employee?->employee_code)->values();

        // Columns: every earning and deduction name that appears in this run, in first-seen order.
        $earnings = [];
        $deductions = [];
        $lines = $payslips->mapWithKeys(function (Payslip $p) use (&$earnings, &$deductions) {
            $b = $p->breakdown_json ?? [];
            $v2 = ($b['version'] ?? 1) >= 2;
            $e = [];
            foreach ($b['earnings'] ?? [] as $line) {
                $amount = $v2 && ($line['kind'] ?? null) === 'structure' && ! empty($line['prorated']) && isset($line['monthly'])
                    ? (float) ($line['rate'] ?? $line['monthly']) : (float) ($line['earned'] ?? $line['amount'] ?? 0);
                $e[$line['name']] = ($e[$line['name']] ?? 0) + $amount;
                $earnings[$line['name']] = true;
            }
            $d = [];
            $lop = (float) ($b['totals']['lop'] ?? $b['lop']['amount'] ?? 0);
            if ($v2 && $lop > 0) {
                $d['Loss of pay'] = $lop;
                $deductions['Loss of pay'] = true;
            }
            foreach ($b['deductions'] ?? [] as $line) {
                $d[$line['name']] = ($d[$line['name']] ?? 0) + (float) ($line['amount'] ?? 0);
                $deductions[$line['name']] = true;
            }

            return [$p->id => ['e' => $e, 'd' => $d, 'lop' => $v2 ? $lop : 0]];
        });
        $earnings = array_keys($earnings);
        $deductions = array_keys($deductions);

        $period = CarbonImmutable::create($run->year, $run->month, 1)->format('M Y');
        $filename = "salary_register_{$run->year}_" . str_pad((string) $run->month, 2, '0', STR_PAD_LEFT) . "_branch{$run->branch_id}"
            . ($run->scope_key !== 'all' ? "_{$run->scope_key}" : '') . '.csv';
        \App\Support\Auth\SecurityAudit::export(request(), 'salary register', ['payroll_run_id' => $run->id, 'year' => $run->year, 'month' => $run->month, 'branch_id' => $run->branch_id], $payslips->count(), $run);

        return response()->streamDownload(function () use ($payslips, $lines, $earnings, $deductions, $period) {
            $out = fopen('php://output', 'w');
            $money = fn ($v) => number_format((float) $v, 2, '.', '');
            Csv::put($out, ['Period', 'Employee Code', 'Name', 'Department', 'Designation', 'UAN', 'Pay days', 'Payable days', 'LOP days',
                ...$earnings, 'Gross', ...$deductions, 'Total deductions', 'Net pay', 'Employer cost']);
            foreach ($payslips as $p) {
                $l = $lines[$p->id];
                $e = $p->employee;
                Csv::put($out, [
                    $period, $e?->employee_code, $e?->full_name, $e?->department?->name, $e?->designation?->title, $e?->uan,
                    $p->days_in_period, $p->payable_days, $p->lop_days,
                    ...array_map(fn ($n) => $money($l['e'][$n] ?? 0), $earnings),
                    $money((float) $p->gross_pay + $l['lop']),
                    ...array_map(fn ($n) => $money($l['d'][$n] ?? 0), $deductions),
                    $money((float) $p->total_deductions + $l['lop']),
                    $money($p->net_pay),
                    $money($p->employer_cost),
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * GET payroll-runs/{run}/variance -- each employee's net pay last month, to spot what changed
     * before finalizing (new joiners, leavers, big LOP, a missed allowance).
     */
    public function variance(PayrollRun $run): JsonResponse
    {
        $this->authorizeRun($run);
        $prev = CarbonImmutable::create($run->year, $run->month, 1)->subMonth();

        $previous = Payslip::query()
            ->join('payroll_runs', 'payroll_runs.id', '=', 'payslips.payroll_run_id')
            ->where('payroll_runs.branch_id', $run->branch_id)
            ->where('payroll_runs.month', $prev->month)->where('payroll_runs.year', $prev->year)
            ->whereIn('payroll_runs.status', ['processed', 'finalized', 'paid'])
            ->get(['payslips.employee_id', 'payslips.net_pay', 'payslips.gross_pay', 'payslips.lop_days'])
            ->keyBy('employee_id')
            ->map(fn ($p) => ['net' => (float) $p->net_pay, 'gross' => (float) $p->gross_pay, 'lop_days' => (float) $p->lop_days]);

        return response()->json(['data' => [
            'previous_period' => ['month' => $prev->month, 'year' => $prev->year],
            'employees' => $previous,
        ]]);
    }

    private function authorizeRun(PayrollRun $run): void
    {
        // payroll.manage / payroll.finalize is enforced on the route.
        $this->authorizeBranch($run->branch_id, 'You are not allowed to manage payroll for this branch.');
    }
}
