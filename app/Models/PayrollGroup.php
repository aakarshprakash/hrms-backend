<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use App\Traits\HasBranchScope;
use Illuminate\Database\Eloquent\Model;

/**
 * A set of employees in one branch who are paid together in their own payroll run
 * (e.g. "Office staff", "Workshop", "Drivers").
 */
class PayrollGroup extends Model
{
    use Audited, BelongsToCompany, HasBranchScope;

    protected string $auditLog = 'payroll';

    protected array $tenantParents = ['branch_id' => 'branches'];

    protected $fillable = ['branch_id', 'name', 'description', 'color', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function employees()
    {
        return $this->hasMany(Employee::class);
    }

    public function runs()
    {
        return $this->hasMany(PayrollRun::class);
    }
}
