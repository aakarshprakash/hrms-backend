<?php

namespace App\Services\Enquiries;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Enquiry;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\Attendance\TeamDayService;
use App\Services\Notifications\Notifier;
use App\Support\Notifications\NotificationMessage;
use App\Support\Phone;
use App\Support\Tenancy\OrgTime;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The rules every way into enquiries shares (screens, Excel import, reminders): who can take one, whose turn it is, and how it moves. */
class EnquiryDesk
{
    /** TeamDayService statuses that mean the person has punched in. */
    public const IN = ['present', 'late'];

    /** What TeamDayService needs to work out someone's day. */
    public const STAFF_COLUMNS = ['id', 'branch_id', 'department_id', 'designation_id', 'user_id', 'reporting_manager_id', 'employee_code', 'first_name', 'last_name', 'weekly_off_days', 'phone', 'status'];

    /** Filters shared by the list, the board and the Excel export. */
    public const FILTERS = [
        'status' => ['nullable', 'in:open,new,follow_up,won,lost'],
        'due' => ['nullable', 'boolean'],
        'assigned_to' => ['nullable', 'integer'],
        'campaign' => ['nullable', 'string', 'max:120'],
        'search' => ['nullable', 'string', 'max:191'],
    ];

    /** @var array<int, string> employee id => today's status, so an import asks once per person */
    private array $statuses = [];

    public function __construct(private readonly TeamDayService $teamDay, private readonly Notifier $notifier) {}

    public function zone(): string
    {
        return OrgTime::zone(app(TenantContext::class)->company());
    }

    public function today(): string
    {
        return CarbonImmutable::now($this->zone())->toDateString();
    }

    public function filtered(User $user, array $filters, ?int $branchId): Builder
    {
        $status = $filters['status'] ?? null;
        $term = addcslashes(trim((string) ($filters['search'] ?? '')), '%_\\'); // typed % and _ are literal
        $digits = preg_replace('/\D/', '', $term);

        return Enquiry::query()->visibleTo($user)
            ->with(['assignee:id,first_name,last_name,employee_code', 'coveredEmployee:id,first_name,last_name'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($status === 'open', fn ($q) => $q->open())
            ->when($status && $status !== 'open', fn ($q) => $q->where('status', $status))
            ->when($filters['due'] ?? false, fn ($q) => $q->open()->whereDate('next_follow_up_on', '<=', $this->today()))
            ->when($filters['assigned_to'] ?? null, fn ($q, $id) => $q->where('assigned_to', $id))
            ->when($filters['campaign'] ?? null, fn ($q, $name) => $q->where('campaign', $name))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('customer_name', 'like', "%{$term}%")
                ->orWhere('requirement', 'like', "%{$term}%")
                ->when(strlen($digits) >= 4, fn ($p) => $p->orWhere('phone', 'like', "%{$digits}%"))))
            ->orderByRaw('closed_at IS NOT NULL')->orderByRaw('next_follow_up_on IS NULL')->orderBy('next_follow_up_on')->latest('id');
    }

    /** Active staff in the user's branches who can sign in, so an enquiry never lands out of sight. */
    public function receivers(): Builder
    {
        $logins = User::where('is_active', true);

        return Employee::query()->where('status', 'active')->where(fn ($q) => $q
            ->whereIn('id', (clone $logins)->whereNotNull('employee_id')->select('employee_id'))
            ->orWhereIn('user_id', (clone $logins)->select('id')));
    }

    public function receiver(int $employeeId, string $field): Employee
    {
        return $this->receivers()->find($employeeId)
            ?? throw ValidationException::withMessages([$field => 'Choose an active colleague who can sign in.']);
    }

    /**
     * Where each person is today: present, late, not_in, on_leave or off from attendance; inactive for leavers.
     *
     * @param  Collection<int, Employee>  $employees  loaded with STAFF_COLUMNS
     * @return array<int, string>
     */
    public function statuses(Collection $employees): array
    {
        $new = $employees->reject(fn (Employee $e) => isset($this->statuses[$e->id]));
        if ($new->isNotEmpty()) {
            $days = $this->teamDay->build($new->where('status', 'active')->values(), $this->today(), false)['people'];
            foreach ($new as $e) {
                $this->statuses[$e->id] = $days[$e->id]['status'] ?? 'inactive';
            }
        }

        return $this->statuses;
    }

    /**
     * Automatic assignment: the next person in the organisation's rotation,
     * preferring those who are in, then those not in yet, over people on
     * leave or a day off. Null when nobody (in this branch) takes turns.
     */
    public function nextInTurn(?int $branchId): ?Employee
    {
        return DB::transaction(function () use ($branchId) {
            // The row lock keeps the rotation exact when two enquiries arrive together.
            $company = Company::whereKey(app(TenantContext::class)->id())->lockForUpdate()->firstOrFail();
            $pool = $this->receivers()->whereIn('id', (array) $company->setting('enquiries.round_robin_ids', []))
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->orderBy('id')->get(self::STAFF_COLUMNS);
            if ($pool->isEmpty()) {
                return null;
            }

            $statuses = $this->statuses($pool);
            $candidates = $pool->filter(fn ($e) => in_array($statuses[$e->id], self::IN, true))->whenEmpty(
                fn () => $pool->filter(fn ($e) => $statuses[$e->id] === 'not_in')->whenEmpty(fn () => $pool)
            );
            $last = (int) $company->setting('enquiries.round_robin_last', 0);
            $next = $candidates->first(fn ($e) => $e->id > $last) ?? $candidates->first();

            $settings = (array) $company->settings;
            $settings['enquiries']['round_robin_last'] = $next->id;
            $company->forceFill(['settings' => $settings])->saveQuietly(); // a pointer, not a settings change worth auditing

            return $next;
        });
    }

    public function phone(string $raw): string
    {
        return Phone::e164($raw) ?? throw ValidationException::withMessages(['phone' => 'Enter a 10-digit number, or include the country code.']);
    }

    /** The open enquiry this number already has, in any branch: two staff must not chase the same customer. */
    public function openFor(string $phone): ?Enquiry
    {
        return Enquiry::withoutGlobalScope(BranchScope::class)->open()->where('phone', $phone)->with('assignee')->latest('id')->first();
    }

    public function add(array $data, Employee $owner, User $actor, string $log): Enquiry
    {
        return DB::transaction(function () use ($data, $owner, $actor, $log) {
            $enquiry = Enquiry::create([
                ...array_intersect_key($data, array_flip(['customer_name', 'phone', 'source', 'campaign', 'requirement'])),
                'branch_id' => $owner->branch_id,
                'assigned_to' => $owner->id,
                'created_by' => $actor->id,
                'status' => 'new',
                'next_follow_up_on' => $data['next_follow_up_on'] ?? $this->today(), // same-day follow-up unless they picked a date
            ]);
            $this->log($enquiry, 'created', $log);

            return $enquiry;
        });
    }

    /**
     * Hands enquiries to $to. As $cover, each remembers who it belongs to so
     * it can be given back; otherwise it is $to's for good.
     *
     * @param  Collection<int, Enquiry>  $enquiries  with their assignee loaded
     */
    public function move(Collection $enquiries, Employee $to, bool $cover, ?string $note, User $actor): void
    {
        foreach ($enquiries as $enquiry) {
            $from = $enquiry->assignee?->full_name ?? 'nobody';
            $belongsTo = $cover ? ($enquiry->covering_for ?? $enquiry->assigned_to) : null;
            $back = $belongsTo === $to->id;
            $enquiry->update(['assigned_to' => $to->id, 'branch_id' => $to->branch_id, 'covering_for' => $back ? null : $belongsTo]);
            $this->log($enquiry, 'transferred', ($back ? "Given back to {$to->full_name} by {$from}" : "Transferred from {$from} to {$to->full_name}")
                . ($belongsTo && ! $back ? ' as cover' : '') . (filled($note) ? ": {$note}" : ''));
        }
        $this->notifyOwner($to, $actor, $enquiries, 'transferred');
    }

    public function log(Enquiry $enquiry, string $type, string $body): void
    {
        $enquiry->events()->create(['user_id' => auth()->id(), 'type' => $type, 'body' => $body]);
    }

    /** One message however many enquiries; nobody is told about what they did themselves. */
    public function notifyOwner(Employee $owner, User $actor, Collection $enquiries, string $verb = 'assigned'): void
    {
        if ($actor->employee_id === $owner->id) {
            return;
        }
        $count = $enquiries->count();
        $names = $enquiries->take(3)->pluck('customer_name')->join(', ') . ($count > 3 ? '…' : '');
        $this->notifier->sendToEmployee($owner, new NotificationMessage('enquiry.assigned',
            $count === 1 ? "Enquiry {$verb} to you" : "{$count} enquiries {$verb} to you", $names, '/enquiries',
            [$owner->full_name, (string) $count, $names]));
    }
}
