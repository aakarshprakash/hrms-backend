<?php

namespace App\Models\Concerns;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * For records that belong to an employee (leave, attendance, payslip, ...):
 * `->visibleTo($user)` limits them to employees the user may see, per their
 * data scope (company / branch / team / self).
 */
trait VisibleThroughEmployee
{
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->hasCompanyWideAccess()) {
            // ?business_id= narrows company-wide users too (Employee's BranchScope applies it).
            return \App\Support\Tenancy\BusinessFilter::branchIds() === null ? $query
                : $query->whereIn($this->qualifyColumn('employee_id'), Employee::query()->select('employees.id'));
        }

        return $query->whereIn(
            $this->qualifyColumn('employee_id'),
            Employee::query()->visibleTo($user)->select('employees.id')
        );
    }
}
