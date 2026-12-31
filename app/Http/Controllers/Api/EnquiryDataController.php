<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Enquiry;
use App\Models\EnquiryDeal;
use App\Models\Scopes\BranchScope;
use App\Services\Enquiries\EnquiryDesk;
use App\Services\Enquiries\EnquiryImporter;
use App\Services\Enquiries\EnquiryPerformance;
use App\Support\Auth\SecurityAudit;
use App\Support\Xlsx;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/** Enquiries in bulk: the report, Excel out and Excel in (all enquiries.manage), and performance, where staff see themselves. */
class EnquiryDataController extends Controller
{
    private const PERIOD = ['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']];

    private const EXPORT_LIMIT = 10000;

    public function __construct(private readonly EnquiryDesk $desk) {}

    /** Enquiries added in the period and how they stand now, by staff, source and campaign. Conversion = won ÷ added. */
    public function report(Request $request): JsonResponse
    {
        $v = $request->validate(self::PERIOD);
        $zone = $this->desk->zone();
        $added = $this->desk->filtered($request->user(), [], $this->requestedBranchId())->reorder()->whereBetween('enquiries.created_at', [
            CarbonImmutable::parse($v['from'], $zone)->startOfDay()->setTimezone(config('app.timezone')),
            CarbonImmutable::parse($v['to'], $zone)->endOfDay()->setTimezone(config('app.timezone')),
        ]);

        $rows = (clone $added)->toBase()->selectRaw('assigned_to, source, campaign, status, COUNT(*) as n')->groupBy('assigned_to', 'source', 'campaign', 'status')->get();
        $sales = EnquiryDeal::query()->where('stage', 'won')->joinSub((clone $added)->toBase()->select('id', 'assigned_to', 'source', 'campaign'), 'e', 'e.id', '=', 'enquiry_deals.enquiry_id')
            ->toBase()->selectRaw('e.assigned_to, e.source, e.campaign, SUM(enquiry_deals.value) as value')->groupBy('e.assigned_to', 'e.source', 'e.campaign')->get();
        $names = Employee::withoutGlobalScope(BranchScope::class)->whereIn('id', $rows->pluck('assigned_to')->filter()->unique())->get(['id', 'first_name', 'last_name'])->keyBy('id');

        $by = fn (string $column, callable $label) => $rows->groupBy($column)
            ->map(fn (Collection $group, $key) => ['name' => $label($key)] + $this->totals($group, $sales->where($column, $key === '' ? null : $key)))
            ->sortByDesc('total')->values();

        return response()->json(['data' => [
            'totals' => $this->totals($rows, $sales),
            'by_staff' => $by('assigned_to', fn ($id) => $names->get($id)?->full_name ?? 'Nobody'),
            'by_source' => $by('source', fn ($key) => Enquiry::SOURCES[$key] ?? $key),
            'by_campaign' => $by('campaign', fn ($name) => $name === '' ? 'No campaign' : $name),
        ]]);
    }

    /** Each person's results in the period. Staff see only their own. */
    public function performance(Request $request, EnquiryPerformance $performance): JsonResponse
    {
        $v = $request->validate(self::PERIOD);

        return response()->json(['data' => $performance->build($request->user(), $this->actorEmployee(), $v['from'], $v['to'], $this->requestedBranchId())]);
    }

    /** The list as filtered on screen. */
    public function export(Request $request): Response
    {
        $filters = $request->validate(EnquiryDesk::FILTERS);
        $enquiries = $this->desk->filtered($request->user(), $filters, $this->requestedBranchId())->limit(self::EXPORT_LIMIT + 1)->get();
        abort_if($enquiries->count() > self::EXPORT_LIMIT, 422, 'That is more than ' . number_format(self::EXPORT_LIMIT) . ' enquiries. Narrow the filters and export in parts.');
        SecurityAudit::export($request, 'enquiries', $filters, $enquiries->count());

        $zone = $this->desk->zone();
        $rows = $enquiries->map(fn (Enquiry $e) => [
            $e->customer_name, $e->phone, Enquiry::SOURCES[$e->source] ?? $e->source, $e->campaign, $e->requirement, Enquiry::LABELS[$e->status],
            $e->next_follow_up_on?->toDateString(), $e->assignee?->full_name, $e->assignee?->employee_code, $e->coveredEmployee?->full_name, $e->lost_reason,
            $e->created_at->setTimezone($zone)->format('Y-m-d H:i'), $e->closed_at?->setTimezone($zone)->format('Y-m-d H:i'),
        ])->all();

        // The first columns use the import's headings, so an exported file can be uploaded again.
        return response(Xlsx::build([
            ['Name', 'Phone', 'Source', 'Campaign', 'Requirement', 'Status', 'Next follow-up', 'With', 'Employee code', 'Covering for', 'Lost reason', 'Added', 'Closed'], ...$rows,
        ], [24, 16, 12, 18, 40, 14, 14, 22, 14, 22, 22, 17, 17], [0], 'Enquiries'), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="enquiries.xlsx"',
        ]);
    }

    public function import(Request $request, EnquiryImporter $importer): JsonResponse
    {
        // EnquiryFile checks what the file really is; old .xls gets through so it can say how to convert it.
        $v = $request->validate([
            'file' => ['required', 'file', 'extensions:xlsx,xls,csv,txt', 'max:5120'],
            'source' => ['nullable', Rule::in(array_keys(Enquiry::SOURCES))],
            'campaign' => ['nullable', 'string', 'max:120'],
        ], ['file.extensions' => 'Choose an Excel (.xlsx) or CSV file.', 'file.max' => 'This file is over 5 MB. Split it into smaller files.']);
        set_time_limit(300); // 2,000 rows take longer than PHP's usual 30 seconds

        return response()->json(['data' => $importer->import($v['file'], $request->user(), $this->actorEmployee(), [
            'source' => $v['source'] ?? null, 'campaign' => $v['campaign'] ?? null, 'branch_id' => $this->requestedBranchId(),
        ])]);
    }

    /** @return array{total: int, open: int, won: int, lost: int, conversion: float, sales: float} */
    private function totals(Collection $rows, Collection $sales): array
    {
        $total = (int) $rows->sum('n');
        $won = (int) $rows->where('status', 'won')->sum('n');

        return [
            'total' => $total,
            'open' => (int) $rows->whereIn('status', Enquiry::OPEN)->sum('n'),
            'won' => $won,
            'lost' => (int) $rows->where('status', 'lost')->sum('n'),
            'conversion' => $total ? round($won * 100 / $total, 1) : 0.0,
            'sales' => (float) $sales->sum('value'),
        ];
    }
}
