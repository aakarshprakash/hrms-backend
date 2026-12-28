<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\VisibleThroughEmployee;
use Illuminate\Database\Eloquent\Model;

/**
 * One employee's incentive for one month (quantity x rate, or a plain amount),
 * approved through the branch's "incentive" approval flow. Only approved lines
 * are paid by that month's payroll.
 */
class Incentive extends Model
{
    use Audited, BelongsToCompany, VisibleThroughEmployee;

    protected string $auditLog = 'payroll';

    protected array $tenantParents = ['employee_id' => 'employees'];

    protected $fillable = [
        'employee_id', 'component_id', 'year', 'month', 'quantity', 'rate', 'amount', 'note', 'status', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'month' => 'integer',
            'quantity' => 'decimal:2',
            'rate' => 'decimal:2',
            'amount' => 'decimal:2',
        ];
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function component()
    {
        return $this->belongsTo(SalaryComponent::class, 'component_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approvalActions()
    {
        return $this->morphMany(ApprovalAction::class, 'requestable');
    }

    /** A processed (not yet finalized) run for this month must be re-run to include it. */
    public function onApproved(): void
    {
        PayrollRun::where('year', $this->year)->where('month', $this->month)->where('status', 'processed')
            ->whereHas('payslips', fn ($q) => $q->where('employee_id', $this->employee_id))
            ->update(['status' => 'draft']);
    }
}
