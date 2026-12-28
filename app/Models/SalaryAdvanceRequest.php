<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\VisibleThroughEmployee;
use Illuminate\Database\Eloquent\Model;

/**
 * An employee asking for part of their salary early. Approving it records a
 * salary advance (EmployeeLoan, type "advance") that payroll recovers in
 * `recover_months` instalments.
 */
class SalaryAdvanceRequest extends Model
{
    use BelongsToCompany, VisibleThroughEmployee;

    public const STATUSES = ['pending', 'approved', 'rejected', 'cancelled'];

    protected array $tenantParents = ['employee_id' => 'employees', 'employee_loan_id' => 'employee_loans'];

    protected $fillable = [
        'employee_id', 'amount', 'recover_months', 'start_month', 'start_year', 'reason', 'status',
        'decided_by', 'decided_at', 'decision_note', 'employee_loan_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'recover_months' => 'integer',
            'decided_at' => 'datetime',
        ];
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function loan()
    {
        return $this->belongsTo(EmployeeLoan::class, 'employee_loan_id');
    }

    /** Steps of the branch's "salary_advance" approval flow. */
    public function approvalActions()
    {
        return $this->morphMany(ApprovalAction::class, 'requestable');
    }
}
