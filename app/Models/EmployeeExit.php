<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\VisibleThroughEmployee;
use App\Services\Exits\ExitWorkflow;
use Illuminate\Database\Eloquent\Model;

/**
 * An employee's exit and its full & final settlement.
 *
 *   initiated → draft → pending (approval flow "exit") → approved → closed
 *   rejected goes back to HR to edit and resubmit; cancelled before approval.
 *
 * `settlement` is the worksheet snapshot (see SettlementCalculator). Approval
 * posts it as payroll adjustments; the exit closes when that run is finalized.
 */
class EmployeeExit extends Model
{
    use Audited, BelongsToCompany, VisibleThroughEmployee;

    /** Reasons offered for a new exit; 'absconding' is shown as "Stopped coming". */
    public const LABELS = [
        'resignation' => 'Resigned', 'termination' => 'Terminated', 'contract_ended' => 'Contract ended',
        'absconding' => 'Stopped coming', 'other' => 'Other',
        // No longer offered, kept so older exits still load (death also makes gratuity payable).
        'retirement' => 'Retired', 'death' => 'Death',
    ];

    public const TYPES = ['resignation', 'termination', 'contract_ended', 'absconding', 'other', 'retirement', 'death'];

    public static function typeLabel(?string $type): string
    {
        return self::LABELS[$type] ?? ucfirst(str_replace('_', ' ', (string) $type));
    }

    public const NOTICE_ACTIONS = ['waive', 'recover', 'pay'];

    /** Statuses in which HR may still edit the worksheet or cancel. */
    public const EDITABLE = ['initiated', 'draft', 'rejected'];

    protected string $auditLog = 'exit';

    protected array $tenantParents = ['employee_id' => 'employees'];

    protected $fillable = [
        'employee_id', 'type', 'resignation_date', 'last_working_day', 'reason', 'notice_period_days', 'notice_action',
        'encashment_divisor', 'status', 'settlement', 'net_settlement', 'recoverable_amount', 'payroll_run_id',
        'previous_date_of_leaving', 'prepared_by', 'approved_by', 'approved_at', 'login_disabled_at', 'closed_at',
        'closed_via', 'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'resignation_date' => 'date:Y-m-d',
            'last_working_day' => 'date:Y-m-d',
            'previous_date_of_leaving' => 'date:Y-m-d',
            'notice_period_days' => 'integer',
            'encashment_divisor' => 'integer',
            'settlement' => 'array',
            'net_settlement' => 'decimal:2',
            'recoverable_amount' => 'decimal:2',
            'approved_at' => 'datetime',
            'login_disabled_at' => 'datetime',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function payrollRun()
    {
        return $this->belongsTo(PayrollRun::class);
    }

    public function preparer()
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** Steps of the branch's "exit" approval flow. */
    public function approvalActions()
    {
        return $this->morphMany(ApprovalAction::class, 'requestable');
    }

    public function isEditable(): bool
    {
        return in_array($this->status, self::EDITABLE, true);
    }

    /** Last approval step done (here or from the approvals inbox): pay it through payroll. */
    public function onApproved(): void
    {
        app(ExitWorkflow::class)->postToPayroll($this, auth()->user());
    }
}
