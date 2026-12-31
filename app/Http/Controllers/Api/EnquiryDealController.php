<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Enquiry;
use App\Models\EnquiryDeal;
use App\Services\Enquiries\EnquiryDesk;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** The deals pipeline. A deal is visible to whoever can see its enquiry, and an open deal always has an open enquiry. */
class EnquiryDealController extends Controller
{
    private const BOARD_LIMIT = 500;

    private const CLOSED_DAYS = 30;

    public function __construct(private readonly EnquiryDesk $desk) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['assigned_to' => ['nullable', 'integer']]);
        $enquiries = $this->desk->filtered($request->user(), $request->only('assigned_to'), $this->requestedBranchId())->reorder()->select('enquiries.id');
        $deals = EnquiryDeal::whereIn('enquiry_id', $enquiries)
            ->where(fn ($q) => $q->open()->orWhere('closed_at', '>=', now()->subDays(self::CLOSED_DAYS)))
            ->with('enquiry.assignee:id,first_name,last_name')->latest('updated_at')->limit(self::BOARD_LIMIT + 1)->get();

        return response()->json([
            'data' => $deals->take(self::BOARD_LIMIT)->map(fn (EnquiryDeal $d) => $d->toCard() + [
                'customer_name' => $d->enquiry->customer_name,
                'assignee' => $d->enquiry->assignee?->full_name,
            ]),
            'meta' => ['truncated' => $deals->count() > self::BOARD_LIMIT],
        ]);
    }

    public function store(Request $request, int $enquiry): JsonResponse
    {
        $v = $request->validate($this->rules());

        $deal = DB::transaction(function () use ($v, $enquiry) {
            $enquiry = $this->openEnquiry($enquiry);
            $deal = $enquiry->deals()->create(['value' => 0, ...array_filter($v, fn ($x) => $x !== null)]);
            $this->desk->log($enquiry, 'updated', "Deal added: {$deal->title}");

            return $deal;
        });

        return response()->json(['data' => $deal->toCard(), 'message' => 'Deal added.'], 201);
    }

    /** Details and stage. Won and lost close the deal; moving it back reopens it. */
    public function update(Request $request, int $deal): JsonResponse
    {
        $v = $request->validate(collect($this->rules())->map(fn ($r) => ['sometimes', ...$r])->all() + [
            'stage' => ['sometimes', Rule::in(array_keys(EnquiryDeal::STAGES))],
            'lost_reason' => ['nullable', 'required_if:stage,lost', 'string', 'max:191'],
        ]);

        $deal = DB::transaction(function () use ($deal, $v, $request) {
            $deal = EnquiryDeal::whereIn('enquiry_id', Enquiry::query()->visibleTo($request->user())->select('id'))->lockForUpdate()->findOrFail($deal);
            $deal->fill(collect($v)->except('lost_reason')->all());
            $deal->value ??= 0;

            if ($deal->isDirty('stage')) {
                $closed = in_array($deal->stage, EnquiryDeal::CLOSED, true);
                $enquiry = $closed ? $deal->enquiry : $this->openEnquiry($deal->enquiry_id);
                $deal->fill(['closed_at' => $closed ? now() : null, 'lost_reason' => $deal->stage === 'lost' ? $v['lost_reason'] : null]);
                $this->desk->log($enquiry, 'updated', "Deal {$deal->title}: " . EnquiryDeal::STAGES[$deal->stage] . ($deal->lost_reason ? " ({$deal->lost_reason})" : ''));
            }
            $deal->save();

            return $deal;
        });

        return response()->json(['data' => $deal->toCard(), 'message' => 'Deal saved.']);
    }

    private function openEnquiry(int $id): Enquiry
    {
        $enquiry = Enquiry::query()->visibleTo($this->actor())->lockForUpdate()->findOrFail($id);
        abort_unless(in_array($enquiry->status, Enquiry::OPEN, true), 422, 'This enquiry is closed. Reopen it first.');

        return $enquiry;
    }

    private function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:191'],
            'value' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'expected_close_on' => ['nullable', 'date_format:Y-m-d'],
        ];
    }
}
