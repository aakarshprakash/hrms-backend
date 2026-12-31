<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Scopes\BranchScope;
use App\Support\Access\Roles;
use App\Traits\HasBranchScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A customer enquiry. It belongs to an employee (not a login) so attendance and leave can tell when it needs cover. */
class Enquiry extends Model
{
    use Audited, BelongsToCompany, HasBranchScope;

    protected string $auditLog = 'enquiries';

    protected array $tenantParents = ['assigned_to' => 'employees', 'covering_for' => 'employees', 'branch_id' => 'branches'];

    public const OPEN = ['new', 'follow_up'];

    public const STATUSES = ['new', 'follow_up', 'won', 'lost'];

    public const LABELS = ['new' => 'New', 'follow_up' => 'Following up', 'won' => 'Won', 'lost' => 'Lost'];

    public const SOURCES = ['walk_in' => 'Walk-in', 'telecall' => 'Phone call', 'digital' => 'Online', 'referral' => 'Referral', 'other' => 'Other'];

    protected $fillable = [
        'branch_id', 'assigned_to', 'covering_for', 'created_by', 'customer_name', 'phone', 'source', 'campaign', 'requirement',
        'status', 'next_follow_up_on', 'lost_reason', 'closed_at',
    ];

    protected function casts(): array
    {
        return ['next_follow_up_on' => 'date:Y-m-d', 'closed_at' => 'datetime'];
    }

    public function assignee()
    {
        return $this->belongsTo(Employee::class, 'assigned_to')->withoutGlobalScope(BranchScope::class);
    }

    /** Whose enquiry this is while the assignee only covers for them. */
    public function coveredEmployee()
    {
        return $this->belongsTo(Employee::class, 'covering_for')->withoutGlobalScope(BranchScope::class);
    }

    public function deals()
    {
        return $this->hasMany(EnquiryDeal::class);
    }

    public function events()
    {
        return $this->hasMany(EnquiryEvent::class);
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN);
    }

    /** Everyone sees their own; enquiries.manage adds the rest of the user's data scope (BranchScope already confines branches). */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $scope = $user->can('enquiries.manage') ? $user->dataScope() : Roles::SCOPE_SELF;

        return match ($scope) {
            Roles::SCOPE_COMPANY, Roles::SCOPE_BRANCH => $query,
            // Also what someone outside the team is covering, so the manager can give it back.
            Roles::SCOPE_TEAM => $query->where(fn ($q) => $q->whereIn('assigned_to', $user->teamEmployeeIds() ?: [0])
                ->orWhereIn('covering_for', $user->teamEmployeeIds() ?: [0])),
            default => $query->where('assigned_to', $user->employee_id ?? 0),
        };
    }
}
