<?php

namespace App\Services\Enquiries;

use App\Models\Employee;
use App\Models\Enquiry;
use App\Models\EnquiryDeal;
use App\Models\EnquiryEvent;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What each person did with their enquiries in a period. enquiries.manage sees
 * the people in the user's data scope; everyone else sees only themselves.
 */
class EnquiryPerformance
{
    /** Events that mean someone worked the enquiry. */
    private const WORK = ['updated', 'note'];

    public function __construct(private readonly EnquiryDesk $desk) {}

    /**
     * won/lost/sales: closed in the period, for whoever holds the enquiry. followed_up: different
     * customers they updated. response: enquiries added in the period, see responses().
     */
    public function build(User $user, ?Employee $me, string $from, string $to, ?int $branchId): Collection
    {
        $zone = $this->desk->zone();
        $period = [
            CarbonImmutable::parse($from, $zone)->startOfDay()->setTimezone(config('app.timezone')),
            CarbonImmutable::parse($to, $zone)->endOfDay()->setTimezone(config('app.timezone')),
        ];
        $people = Employee::query()->when($branchId, fn ($q) => $q->where('employees.branch_id', $branchId))
            ->when($user->can('enquiries.manage'), fn ($q) => $q->visibleTo($user), fn ($q) => $q->whereKey($me?->id ?? 0))
            ->with('branch:id,name')->get(['employees.id', 'employees.branch_id', 'employees.user_id', 'employees.first_name', 'employees.last_name'])->keyBy('id');
        $logins = User::whereIn('employee_id', $people->keys())->pluck('employee_id', 'id')->all() + $people->whereNotNull('user_id')->pluck('id', 'user_id')->all();

        $closed = $this->held($people)->whereIn('status', ['won', 'lost'])->whereBetween('closed_at', $period)->toBase()
            ->selectRaw("assigned_to, SUM(status = 'won') as won, SUM(status = 'lost') as lost")->groupBy('assigned_to')->get()->keyBy('assigned_to');
        $now = $this->held($people)->open()->toBase()
            ->selectRaw('assigned_to, COUNT(*) as open, SUM(next_follow_up_on < ?) as overdue', [$this->desk->today()])->groupBy('assigned_to')->get()->keyBy('assigned_to');
        $sales = EnquiryDeal::query()->where('stage', 'won')->whereBetween('enquiry_deals.closed_at', $period)
            ->joinSub($this->held($people)->toBase()->select('id', 'assigned_to'), 'e', 'e.id', '=', 'enquiry_deals.enquiry_id')
            ->toBase()->selectRaw('e.assigned_to, SUM(enquiry_deals.value) as value')->groupBy('e.assigned_to')->pluck('value', 'assigned_to');
        $followedUp = EnquiryEvent::whereIn('user_id', array_keys($logins))->whereIn('type', self::WORK)->whereBetween('created_at', $period)->toBase()
            ->selectRaw('user_id, COUNT(DISTINCT enquiry_id) as n')->groupBy('user_id')->pluck('n', 'user_id')
            ->groupBy(fn ($n, $userId) => $logins[$userId])->map->sum();
        $responses = $this->responses($period, $zone, $logins);

        return $people->map(function (Employee $e) use ($closed, $now, $sales, $followedUp, $responses) {
            $won = (int) ($closed[$e->id]->won ?? 0);
            $lost = (int) ($closed[$e->id]->lost ?? 0);

            return [
                'id' => $e->id,
                'name' => $e->full_name,
                'branch' => $e->branch?->name,
                'won' => $won,
                'lost' => $lost,
                'win_rate' => $won + $lost ? round($won * 100 / ($won + $lost), 1) : null,
                'sales' => (float) ($sales[$e->id] ?? 0),
                'followed_up' => (int) ($followedUp[$e->id] ?? 0),
                'same_day_rate' => $responses[$e->id]['same_day_rate'] ?? null,
                'response_minutes' => $responses[$e->id]['minutes'] ?? null,
                'open' => (int) ($now[$e->id]->open ?? 0),
                'overdue' => (int) ($now[$e->id]->overdue ?? 0),
            ];
        })->filter(fn ($r) => $r['won'] || $r['lost'] || $r['sales'] || $r['followed_up'] || $r['open'] || $r['same_day_rate'] !== null)
            ->sortBy([['won', 'desc'], ['sales', 'desc'], ['followed_up', 'desc'], ['name', 'asc']])->values();
    }

    /** The people already follow the user's branches, so their enquiries need no second branch filter. */
    private function held(Collection $people): Builder
    {
        return Enquiry::withoutGlobalScope(BranchScope::class)->whereIn('assigned_to', $people->keys());
    }

    /**
     * How soon enquiries added in the period were first worked, credited to whoever did it
     * (or to the holder while nobody has). Left out: enquiries handed over before anyone
     * replied, which would blame the wrong person, and today's that still have time.
     *
     * @param  array<int, int>  $logins  user id => employee id
     * @return array<int, array{same_day_rate: float, minutes: ?int}>
     */
    private function responses(array $period, string $zone, array $logins): array
    {
        $added = Enquiry::withoutGlobalScope(BranchScope::class)->whereBetween('created_at', $period);
        $first = EnquiryEvent::whereIn('id', EnquiryEvent::whereIn('enquiry_id', (clone $added)->select('id'))->where('type', '!=', 'created')
            ->selectRaw('MIN(id)')->groupBy('enquiry_id'))->get(['enquiry_id', 'user_id', 'type', 'created_at'])->keyBy('enquiry_id');

        return $added->get(['id', 'assigned_to', 'created_at'])->map(function (Enquiry $e) use ($first, $zone, $logins) {
            $event = $first->get($e->id);
            $day = $e->created_at->setTimezone($zone)->toDateString();
            if ($event ? ! in_array($event->type, self::WORK, true) : $day === $this->desk->today()) {
                return null;
            }

            return [
                'employee_id' => $event ? $logins[$event->user_id] ?? null : $e->assigned_to,
                'same_day' => $event && $event->created_at->setTimezone($zone)->toDateString() === $day,
                'minutes' => $event ? ($event->created_at->getTimestamp() - $e->created_at->getTimestamp()) / 60 : null,
            ];
        })->whereNotNull('employee_id')->groupBy('employee_id')->map(fn (Collection $mine) => [
            'same_day_rate' => round($mine->where('same_day', true)->count() * 100 / $mine->count(), 1),
            'minutes' => ($average = $mine->avg('minutes')) === null ? null : (int) round($average),
        ])->all();
    }
}
