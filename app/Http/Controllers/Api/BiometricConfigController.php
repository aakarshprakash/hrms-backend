<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BiometricConfig;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\RawPunch;
use App\Services\BiometricAttendanceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class BiometricConfigController extends Controller
{
    /**
     * Branch admins may only manage their own branch's integration; super
     * admins manage every branch.
     */
    private function assertCanManage(Request $request, Branch $branch): void
    {
        // settings.manage is enforced on the route.
        $this->authorizeBranch($branch->id, 'You are not allowed to manage biometric settings for this branch.');
    }

    /**
     * Every branch the user can see, each with its config (or null) and how its devices are
     * doing: employees with a device code, codes nobody is mapped to, the last punch received
     * and today's punches -- so a silent device or missing mappings show up at a glance.
     */
    public function index(Request $request): JsonResponse
    {
        $allowed = $request->user()->accessibleBranchIds();

        $branches = Branch::query()
            ->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed))
            ->with(['biometricConfig'])
            ->orderBy('name')
            ->get();
        $ids = $branches->pluck('id');

        $staff = Employee::query()->whereIn('branch_id', $ids)->where('status', 'active')
            ->selectRaw('branch_id, COUNT(*) as total, SUM(CASE WHEN biometric_emp_code IS NOT NULL AND biometric_emp_code != "" THEN 1 ELSE 0 END) as mapped')
            ->groupBy('branch_id')->get()->keyBy('branch_id');
        $unmatched = RawPunch::query()->whereIn('branch_id', $ids)->whereNull('employee_id')->where('source', 'biometric')
            ->selectRaw('branch_id, COUNT(DISTINCT device_emp_code) as codes')->groupBy('branch_id')->pluck('codes', 'branch_id');
        $lastPunch = RawPunch::query()->whereIn('branch_id', $ids)->where('source', 'biometric')
            ->selectRaw('branch_id, MAX(punched_at) as last_at')->groupBy('branch_id')->pluck('last_at', 'branch_id');

        $data = $branches->map(function (Branch $b) use ($staff, $unmatched, $lastPunch) {
            $today = CarbonImmutable::now($b->timezone ?: 'UTC')->toDateString();

            return $b->toArray() + ['device_stats' => [
                'employees' => (int) ($staff[$b->id]->total ?? 0),
                'mapped' => (int) ($staff[$b->id]->mapped ?? 0),
                'unmatched_codes' => (int) ($unmatched[$b->id] ?? 0),
                'last_punch_at' => isset($lastPunch[$b->id]) ? CarbonImmutable::parse($lastPunch[$b->id], 'UTC')->toIso8601String() : null,
                'punches_today' => $b->biometricConfig
                    ? RawPunch::where('branch_id', $b->id)->where('source', 'biometric')->whereDate('punched_at_local', $today)->count()
                    : 0,
            ]];
        });

        // Written every minute by the scheduler heartbeat (routes/console.php); null = cron never ran.
        return response()->json(['data' => $data, 'meta' => ['scheduler_last_run_at' => Cache::get('scheduler:last_run'),
            'web_fallback' => (bool) config('app.web_cron_fallback') && ! \App\Http\Middleware\RunOverdueJobs::schedulerAlive()]]);
    }

    public function show(Request $request, Branch $branch): JsonResponse
    {
        $this->assertCanManage($request, $branch);

        $config = BiometricConfig::where('branch_id', $branch->id)->first();

        return response()->json(['data' => $config]);
    }

    public function update(Request $request, Branch $branch): JsonResponse
    {
        $this->assertCanManage($request, $branch);

        $validated = $request->validate([
            'api_url' => ['required', 'url', 'max:255', self::publicUrlRule()],
            'ins_code' => ['required', 'string', 'max:100'],
            'api_token' => ['nullable', 'string', 'max:2000'],
            'enabled' => ['required', 'boolean'],
        ]);

        $config = BiometricConfig::firstOrNew(['branch_id' => $branch->id]);

        if ($config->exists && empty($validated['api_token'])) {
            // Keep the existing token when the admin didn't re-enter it.
            unset($validated['api_token']);
        } elseif (empty($validated['api_token'])) {
            abort(422, 'An API token is required.');
        }

        $config->fill($validated);
        $config->branch_id = $branch->id;
        $config->save();

        return response()->json([
            'data' => $config->fresh(),
            'message' => 'Biometric configuration saved.',
        ]);
    }

    /**
     * POST branches/{branch}/biometric-config/test -- try the provider with these settings (or the
     * saved ones) for today, without storing anything: "connected, 37 punches today".
     */
    public function test(Request $request, Branch $branch, BiometricAttendanceService $service): JsonResponse
    {
        $this->assertCanManage($request, $branch);
        $v = $request->validate([
            'api_url' => ['nullable', 'url', 'max:255', self::publicUrlRule()],
            'ins_code' => ['nullable', 'string', 'max:100'],
            'api_token' => ['nullable', 'string', 'max:2000'],
        ]);
        $saved = BiometricConfig::where('branch_id', $branch->id)->first();
        $url = $v['api_url'] ?? $saved?->api_url;
        $code = $v['ins_code'] ?? $saved?->ins_code;
        $token = ! empty($v['api_token']) ? $v['api_token'] : $saved?->api_token;
        abort_unless($url && $code && $token, 422, 'Enter the API URL, institution code and token first.');

        $today = CarbonImmutable::now($branch->timezone ?: 'UTC')->toDateString();
        try {
            $punches = $service->fetch($url, (string) $token, $code, $today, $today);
        } catch (\RuntimeException $e) {
            return response()->json(['data' => ['ok' => false], 'message' => $e->getMessage()], 422);
        }

        $codes = collect($punches)->pluck('emp_code')->filter()->unique()->count();

        return response()->json([
            'data' => ['ok' => true, 'punches_today' => count($punches), 'people_today' => $codes],
            'message' => 'Connected. The provider has ' . count($punches) . " punch(es) from {$codes} device code(s) today.",
        ]);
    }

    /** SSRF guard: the provider must be an https address on the public internet. */
    private static function publicUrlRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (! \App\Support\Net\PublicHost::allowedUrl((string) $value)) {
                $fail('The API URL must be an https:// address on the public internet.');
            }
        };
    }
}
