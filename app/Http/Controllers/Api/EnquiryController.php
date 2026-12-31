<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Enquiry;
use App\Models\Scopes\BranchScope;
use App\Services\Enquiries\EnquiryDesk;
use App\Support\Billing\Features;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Customer enquiries. Staff work their own and may hand them to a colleague;
 * enquiries.manage covers everyone in the user's data scope, including moving
 * all of an absent person's open enquiries at once.
 */
class EnquiryController extends Controller
{
    private const BOARD_LIMIT = 500;

    private const BOARD_CLOSED_DAYS = 30;

    private const CAMPAIGN_LIMIT = 200;

    public function __construct(private readonly EnquiryDesk $desk) {}

    public function settings(): JsonResponse
    {
        $company = app(TenantContext::class)->company();

        return response()->json(['data' => [
            'in_plan' => in_array('enquiries', Features::inPlan($company), true),
            'enabled' => Features::has($company, 'enquiries'),
            // Who takes turns on automatic assignment; nobody picked = off.
            'round_robin_ids' => array_map('intval', (array) $company->setting('enquiries.round_robin_ids', [])),
            'staff' => $this->desk->receivers()->with('branch:id,name')->orderBy('first_name')->get(['id', 'branch_id', 'first_name', 'last_name'])
                ->map(fn (Employee $e) => ['id' => $e->id, 'name' => $e->full_name, 'branch' => $e->branch?->name]),
        ]]);
    }

    /** Switches the module on or off for the organisation. Off hides it; the enquiries are kept. */
    public function updateSettings(Request $request): JsonResponse
    {
        $v = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'round_robin_ids' => ['sometimes', 'array', 'max:500'],
            'round_robin_ids.*' => ['integer', 'distinct'],
        ]);
        $company = app(TenantContext::class)->company();
        abort_if(($v['enabled'] ?? false) && ! in_array('enquiries', Features::inPlan($company), true), 422, 'Enquiries is not included in your plan.');
        if (isset($v['round_robin_ids'])) {
            // A branch admin picks from their own branches; people picked elsewhere stay picked.
            $mine = $this->desk->receivers()->pluck('id')->all();
            $elsewhere = Employee::withoutGlobalScope(BranchScope::class)->whereNotIn('id', $mine)
                ->whereIn('id', (array) $company->setting('enquiries.round_robin_ids', []))->pluck('id')->all();
            $v['round_robin_ids'] = array_values(array_unique([...array_intersect($v['round_robin_ids'], $mine), ...$elsewhere]));
        }

        $company->update(['settings' => array_merge((array) $company->settings, ['enquiries' => array_merge((array) $company->setting('enquiries', []), $v)])]);

        return $this->settings();
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(EnquiryDesk::FILTERS + ['view' => ['nullable', 'in:board']]);
        $branchId = $this->requestedBranchId();
        $list = $this->desk->filtered($request->user(), $filters, $branchId);

        // Board: everything open, plus what closed in the last month.
        if (($filters['view'] ?? null) === 'board') {
            $rows = $list->where(fn ($q) => $q->open()->orWhere('closed_at', '>=', now()->subDays(self::BOARD_CLOSED_DAYS)))->limit(self::BOARD_LIMIT + 1)->get();

            return response()->json(['data' => $rows->take(self::BOARD_LIMIT)->map(fn ($e) => $this->present($e)), 'meta' => ['truncated' => $rows->count() > self::BOARD_LIMIT]]);
        }

        $page = $list->paginate(25);
        $base = fn () => $this->desk->filtered($request->user(), ['status' => 'open'], $branchId)->reorder();

        return response()->json([
            'data' => collect($page->items())->map(fn ($e) => $this->present($e)),
            'meta' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
                'open' => $base()->count(),
                'due' => $base()->whereDate('next_follow_up_on', '<=', $this->desk->today())->count(),
            ],
        ]);
    }

    /** Campaign names already used, newest first, for the filter and suggestions. */
    public function campaigns(): JsonResponse
    {
        return response()->json(['data' => $this->visible()->whereNotNull('campaign')
            ->groupBy('campaign')->orderByRaw('MAX(id) DESC')->limit(self::CAMPAIGN_LIMIT)->pluck('campaign')]);
    }

    /**
     * Who can take an enquiry, whether they are in today, and (for people the
     * user manages) how many open enquiries they hold. Owners who can no
     * longer receive any, such as leavers, are listed while they still hold some.
     */
    public function staff(Request $request): JsonResponse
    {
        $user = $request->user();
        $open = Enquiry::query()->visibleTo($user)->open()->whereNotNull('assigned_to')
            ->selectRaw('assigned_to, COUNT(*) as n')->groupBy('assigned_to')->pluck('n', 'assigned_to');

        // Open enquiries a colleague is covering, by the person they belong to.
        $covered = Enquiry::query()->visibleTo($user)->open()->whereNotNull('covering_for')
            ->selectRaw('covering_for, COUNT(*) as n')->groupBy('covering_for')->pluck('n', 'covering_for');

        $receivers = $this->desk->receivers()->with('branch:id,name')->get(EnquiryDesk::STAFF_COLUMNS);
        $others = Employee::withoutGlobalScope(BranchScope::class)->with('branch:id,name')
            ->whereIn('id', $open->keys()->diff($receivers->pluck('id')))->get(EnquiryDesk::STAFF_COLUMNS);

        $people = $receivers->concat($others);
        $statuses = $this->desk->statuses($people);
        // Why someone is away is only for those who may see that person's attendance.
        $detailed = Employee::query()->visibleTo($user)->whereIn('employees.id', $people->pluck('id'))->pluck('employees.id')->flip();

        return response()->json(['data' => $people->map(function (Employee $e) use ($statuses, $open, $covered, $receivers, $detailed) {
            $status = $statuses[$e->id];
            $in = in_array($status, EnquiryDesk::IN, true);

            return [
                'id' => $e->id,
                'name' => $e->full_name,
                'employee_code' => $e->employee_code,
                'branch' => $e->branch?->name,
                'in_today' => $in,
                'status' => $in ? 'in' : ($detailed->has($e->id) ? $status : 'away'),
                'open' => (int) ($open[$e->id] ?? 0),
                'covered' => (int) ($covered[$e->id] ?? 0),
                'can_receive' => $receivers->contains('id', $e->id),
            ];
        })->sortBy([['in_today', 'desc'], ['name', 'asc']])->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $v = $request->validate($this->rules() + [
            'assigned_to' => ['nullable', 'integer'],
            'auto' => ['sometimes', 'boolean'],              // next in turn
            'branch_id' => ['nullable', 'integer'],          // whose turn: this branch's
            'allow_duplicate' => ['sometimes', 'boolean'],
        ]);
        $v['phone'] = $this->desk->phone($v['phone']);
        $me = $this->actorEmployee();
        $auto = $v['auto'] ?? false;
        $ownerId = $v['assigned_to'] ?? $me?->id;
        abort_if(($auto || ($ownerId && $ownerId !== $me?->id)) && ! $user->can('enquiries.manage'), 403, 'You can only add enquiries for yourself.');

        if (! ($v['allow_duplicate'] ?? false) && $open = $this->desk->openFor($v['phone'])) {
            return response()->json([
                'code' => 'DUPLICATE_ENQUIRY',
                'message' => 'This number already has an open enquiry with ' . ($open->assignee?->full_name ?? 'nobody') . ', added ' . $open->created_at->setTimezone($this->desk->zone())->format('j M Y') . '.',
            ], 409);
        }

        $owner = $auto ? $this->desk->nextInTurn($this->requestedBranchId())
            : ($ownerId === null ? null : ($ownerId === $me?->id ? $me : $this->desk->receiver($ownerId, 'assigned_to')));
        if (! $owner) {
            throw ValidationException::withMessages(['assigned_to' => $auto
                ? 'Nobody in this branch is set up to take turns. Choose who will handle it.' : 'Choose who will handle this enquiry.']);
        }

        $enquiry = $this->desk->add($v, $owner, $user, "Enquiry added for {$owner->full_name}" . ($auto ? ' (next in turn)' : ''));
        $this->desk->notifyOwner($owner, $user, collect([$enquiry]));

        return response()->json(['data' => $this->detail($enquiry), 'message' => "Enquiry added for {$owner->full_name}."], 201);
    }

    public function show(int $enquiry): JsonResponse
    {
        return response()->json(['data' => $this->detail($this->visible()->findOrFail($enquiry))]);
    }

    /** Details, status, next follow-up and an optional note, in one save. */
    public function update(Request $request, int $enquiry): JsonResponse
    {
        $v = $request->validate(collect($this->rules())->map(fn ($r) => ['sometimes', ...$r])->all() + [
            'status' => ['sometimes', Rule::in(Enquiry::STATUSES)],
            'lost_reason' => ['nullable', 'required_if:status,lost', 'string', 'max:191'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        if (isset($v['phone'])) {
            $v['phone'] = $this->desk->phone($v['phone']);
        }

        $enquiry = DB::transaction(function () use ($enquiry, $v) {
            $enquiry = $this->visible()->lockForUpdate()->findOrFail($enquiry);
            $enquiry->fill(collect($v)->except(['note', 'lost_reason'])->all());

            if ($enquiry->isDirty('status')) {
                $closed = ! in_array($enquiry->status, Enquiry::OPEN, true);
                $enquiry->fill(['closed_at' => $closed ? now() : null, 'lost_reason' => $enquiry->status === 'lost' ? $v['lost_reason'] : null]);
                if ($closed) {
                    // Keeps every open deal on an open enquiry, so a transfer always takes it along.
                    abort_if($enquiry->deals()->open()->exists(), 422, 'This enquiry has an open deal. Mark the deal won or lost first.');
                    $enquiry->next_follow_up_on = null;
                }
                $this->desk->log($enquiry, 'updated', 'Status: ' . Enquiry::LABELS[$enquiry->status] . ($enquiry->lost_reason ? " ({$enquiry->lost_reason})" : ''));
            } elseif ($enquiry->isDirty('next_follow_up_on') && $enquiry->next_follow_up_on) {
                $this->desk->log($enquiry, 'updated', 'Next follow-up: ' . $enquiry->next_follow_up_on->format('j M Y'));
            }
            $enquiry->save();

            if (filled($v['note'] ?? null)) {
                $this->desk->log($enquiry, 'note', $v['note']);
            }

            return $enquiry;
        });

        return response()->json(['data' => $this->detail($enquiry), 'message' => 'Enquiry saved.']);
    }

    /** Hands one enquiry, or every open enquiry of one person, to a colleague. */
    public function transfer(Request $request): JsonResponse
    {
        $v = $request->validate([
            'enquiry_id' => ['required_without:from_employee_id', 'prohibits:from_employee_id', 'integer'],
            'from_employee_id' => ['required_without:enquiry_id', 'integer', 'different:to_employee_id'],
            'to_employee_id' => ['required', 'integer'],
            'cover' => ['sometimes', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $to = $this->desk->receiver($v['to_employee_id'], 'to_employee_id');

        $moved = DB::transaction(function () use ($v, $to) {
            $enquiries = $this->visible()->open()->with('assignee')
                ->where(fn ($q) => $q->whereNull('assigned_to')->orWhere('assigned_to', '!=', $to->id))
                ->when($v['enquiry_id'] ?? null, fn ($q, $id) => $q->whereKey($id))
                ->when($v['from_employee_id'] ?? null, fn ($q, $id) => $q->where('assigned_to', $id))
                ->lockForUpdate()->get();
            abort_if($enquiries->isEmpty(), 422, 'There is no open enquiry to transfer. It may be closed or already moved.');

            $this->desk->move($enquiries, $to, $v['cover'] ?? false, $v['note'] ?? null, $this->actor());

            return $enquiries;
        });

        $count = $moved->count();

        return response()->json(['data' => ['moved' => $count], 'message' => ($count === 1 ? '1 enquiry' : "{$count} enquiries") . " transferred to {$to->full_name}."]);
    }

    /** Someone is back: every open enquiry colleagues are covering for them returns to them. */
    public function giveBack(Request $request): JsonResponse
    {
        $v = $request->validate(['employee_id' => ['required', 'integer']]);
        $owner = $this->desk->receiver($v['employee_id'], 'employee_id');

        $count = DB::transaction(function () use ($owner) {
            $enquiries = $this->visible()->open()->with('assignee')->where('covering_for', $owner->id)->lockForUpdate()->get();
            abort_if($enquiries->isEmpty(), 422, 'Nobody is covering an open enquiry for this person any more.');
            $this->desk->move($enquiries, $owner, true, null, $this->actor());

            return $enquiries->count();
        });

        return response()->json(['data' => ['moved' => $count], 'message' => ($count === 1 ? '1 enquiry' : "{$count} enquiries") . " given back to {$owner->full_name}."]);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function rules(): array
    {
        return [
            'customer_name' => ['required', 'string', 'max:191'],
            'phone' => ['required', 'string', 'max:30'],
            'source' => ['required', Rule::in(array_keys(Enquiry::SOURCES))],
            'campaign' => ['nullable', 'string', 'max:120'],
            'requirement' => ['required', 'string', 'max:5000'],
            'next_follow_up_on' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    private function visible(): Builder
    {
        return Enquiry::query()->visibleTo($this->actor());
    }

    private function present(Enquiry $e): array
    {
        return $e->only(['id', 'customer_name', 'phone', 'source', 'campaign', 'requirement', 'status', 'lost_reason']) + [
            'next_follow_up_on' => $e->next_follow_up_on?->toDateString(),
            'overdue' => $e->next_follow_up_on !== null && $e->next_follow_up_on->toDateString() < $this->desk->today(),
            'assignee' => $e->assignee ? ['id' => $e->assignee->id, 'name' => $e->assignee->full_name] : null,
            'covering_for' => $e->coveredEmployee?->full_name,
            'created_at' => $e->created_at?->toIso8601String(),
        ];
    }

    private function detail(Enquiry $enquiry): array
    {
        return $this->present($enquiry->load('assignee', 'coveredEmployee')) + [
            'deals' => $enquiry->deals()->latest('id')->get()->map(fn ($d) => $d->toCard()),
            'events' => $enquiry->events()->with('user:id,name')->latest('id')->get()->map(fn ($ev) => [
                'id' => $ev->id, 'type' => $ev->type, 'body' => $ev->body,
                'author' => $ev->user?->name ?? 'System', 'created_at' => $ev->created_at?->toIso8601String(),
            ]),
        ];
    }
}
