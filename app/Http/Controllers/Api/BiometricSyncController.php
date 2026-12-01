<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BiometricSyncLog;
use App\Models\Branch;
use App\Services\BiometricAttendanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BiometricSyncController extends Controller
{
    private function assertCanManage(Request $request, Branch $branch): void
    {
        // attendance.manage / settings.manage is enforced on the route.
        $this->authorizeBranch($branch->id, 'You are not allowed to sync attendance for this branch.');
    }

    public function sync(Request $request, Branch $branch, BiometricAttendanceService $service): JsonResponse
    {
        $this->assertCanManage($request, $branch);

        $validated = $request->validate([
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);
        // A month at a time keeps the provider call and the reprocessing inside a request's time limit.
        $from = \Carbon\CarbonImmutable::parse($validated['date_from']);
        $to = \Carbon\CarbonImmutable::parse($validated['date_to']);
        abort_if($from->diffInDays($to) > 31, 422, 'Sync at most 31 days at a time.');
        abort_if($validated['date_to'] > \Carbon\CarbonImmutable::now($branch->timezone ?: 'UTC')->toDateString(), 422, 'The end date can’t be in the future.');

        try {
            $log = $service->sync($branch, $validated['date_from'], $validated['date_to'], $request->user());
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => $log,
            'message' => "Synced {$log->matched_count} day(s) of attendance." .
                ($log->unmatched_count > 0 ? " {$log->unmatched_count} device code(s) could not be matched to an employee." : ''),
        ]);
    }

    public function logs(Request $request, Branch $branch): JsonResponse
    {
        $this->assertCanManage($request, $branch);

        $logs = BiometricSyncLog::where('branch_id', $branch->id)
            ->with('triggeredBy:id,name')
            ->orderByDesc('created_at')
            ->limit(20)
            ->get();

        return response()->json(['data' => $logs]);
    }
}
