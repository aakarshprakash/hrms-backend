<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use App\Traits\HasBranchScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PayrollRun extends Model
{
    use Audited, BelongsToCompany, HasFactory, HasBranchScope;

    protected string $auditLog = 'payroll';

    public const STATUSES = ['draft', 'processing', 'processed', 'finalized', 'paid'];

    /** Who a run pays: the whole branch, one payroll group, or everyone in no group. */
    public const SCOPES = ['all', 'group', 'ungrouped'];

    /**
     * Processing happens inside the request. If PHP is killed mid-way (a hosting time limit,
     * a crash) the status stays "processing" for good; after this long it counts as interrupted
     * and the run can be processed again or deleted.
     */
    public const STUCK_AFTER_MINUTES = 10;

    protected $fillable = [
        'branch_id',
        'payroll_group_id',
        'scope',
        'scope_key',
        'month',
        'year',
        'period_start',
        'period_end',
        'status',
        'run_by',
        'run_at',
        'notes',
    ];

    protected $appends = ['scope_label', 'is_stuck'];

    public function getScopeLabelAttribute(): string
    {
        return $this->scopeLabel();
    }

    public function getIsStuckAttribute(): bool
    {
        return $this->isStuck();
    }

    protected function casts(): array
    {
        return [
            'run_at' => 'datetime',
            'period_start' => 'date',
            'period_end' => 'date',
            'processed_at' => 'datetime',
            'finalized_at' => 'datetime',
            'paid_at' => 'datetime',
            'totals' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (PayrollRun $run) {
            $start = \Carbon\CarbonImmutable::create($run->year, $run->month, 1);
            $run->period_start ??= $start->toDateString();
            $run->period_end ??= $start->endOfMonth()->toDateString();
            $run->status ??= 'draft';
            $run->scope ??= $run->payroll_group_id ? 'group' : 'all';
            $run->scope_key ??= self::scopeKey($run->scope, $run->payroll_group_id);
        });
    }

    public static function scopeKey(string $scope, ?int $groupId): string
    {
        return $scope === 'group' ? "g{$groupId}" : $scope;
    }

    /** Draft or processed -- or a run whose processing was interrupted (see STUCK_AFTER_MINUTES). */
    public function isEditable(): bool
    {
        return in_array($this->status, ['draft', 'processed'], true) || $this->isStuck();
    }

    public function isStuck(): bool
    {
        return $this->status === 'processing'
            && $this->updated_at !== null
            && $this->updated_at->lt(now()->subMinutes(self::STUCK_AFTER_MINUTES));
    }

    /** "All employees", "Workshop", "Not in a group": who the run pays, for people to read. */
    public function scopeLabel(): string
    {
        return match ($this->scope) {
            'group' => $this->group?->name ?? 'Payroll group',
            'ungrouped' => 'Not in any group',
            default => 'All employees',
        };
    }

    public function group()
    {
        return $this->belongsTo(PayrollGroup::class, 'payroll_group_id');
    }

    public function finalizedBy()
    {
        return $this->belongsTo(User::class, 'finalized_by');
    }

    public function runBy()
    {
        return $this->belongsTo(User::class, 'run_by');
    }

    public function payslips()
    {
        return $this->hasMany(Payslip::class);
    }

    public function adjustments()
    {
        return $this->hasMany(PayrollRunAdjustment::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
