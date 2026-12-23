<?php

namespace App\Services;

use App\Models\BiometricConfig;
use App\Models\BiometricSyncLog;
use App\Models\Branch;
use App\Models\User;
use App\Services\Attendance\AttendanceProcessor;
use App\Services\Attendance\PunchRecorder;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Polls a branch's biometric provider and feeds the punch pipeline:
 *
 *   provider  --fetch-->  raw_punches (idempotent)  --process-->  attendance_daily
 *
 * Contract (the provider's "fetch-punches" API):
 *   POST {api_url}  Authorization: Bearer {api_token}
 *   body: { start_date, end_date, ins_code }
 *   response: [{ id, emp_code, punch_date_time, punch_date, punch_time }, ...]
 *
 * Punches carry the device's own emp_code, mapped to employees through
 * Employee::biometric_emp_code. Unmapped codes are stored anyway and
 * reported; once mapped, their punches are linked and processed without
 * fetching again.
 */
class BiometricAttendanceService
{
    public function __construct(
        private readonly PunchRecorder $recorder,
        private readonly AttendanceProcessor $processor,
    ) {
    }

    public function sync(Branch $branch, string $dateFrom, string $dateTo, ?User $triggeredBy = null): BiometricSyncLog
    {
        $config = BiometricConfig::where('branch_id', $branch->id)->first();

        if (! $config) {
            throw new RuntimeException('Biometric integration is not configured for this branch.');
        }

        if (! $config->enabled) {
            throw new RuntimeException('Biometric integration is disabled for this branch. Enable it first.');
        }

        try {
            $punches = $this->fetch($config->api_url, (string) $config->api_token, $config->ins_code, $dateFrom, $dateTo);
        } catch (RuntimeException $e) {
            return $this->logFailure($branch, $dateFrom, $dateTo, $triggeredBy, $config, $e->getMessage());
        }

        $result = $this->recorder->recordFromDevice($branch, $punches, $config->id);
        $this->processor->processAffected($result['affected']);

        $daysProcessed = array_sum(array_map('count', $result['affected']));

        $config->update([
            'last_synced_at' => now(),
            'last_sync_status' => 'success',
            'last_sync_message' => "{$result['stored']} new punch(es), {$daysProcessed} employee-day(s) processed, "
                . count($result['unmatched_codes']) . ' unmatched code(s).',
        ]);

        return BiometricSyncLog::create([
            'branch_id' => $branch->id,
            'triggered_by' => $triggeredBy?->id,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'total_fetched' => count($punches),
            'matched_count' => $daysProcessed,
            'unmatched_count' => count($result['unmatched_codes']),
            'unmatched_codes' => $result['unmatched_codes'],
            'status' => 'success',
        ]);
    }

    /**
     * Ask the provider for punches without storing anything. Throws a RuntimeException with a
     * message an admin can act on (wrong URL, token refused, institution code unknown...).
     *
     * @return list<array<string, mixed>>
     */
    public function fetch(string $url, string $token, string $insCode, string $dateFrom, string $dateTo): array
    {
        $curl = $this->pinnedPublicHost($url);

        try {
            $response = Http::withToken($token)
                ->withOptions(['allow_redirects' => false, 'curl' => $curl])
                ->timeout(30)
                ->retry(2, 1000, throw: false)
                ->acceptJson()
                ->post($url, ['start_date' => $dateFrom, 'end_date' => $dateTo, 'ins_code' => $insCode]);
        } catch (\Throwable $e) {
            $raw = $e->getMessage();
            throw new RuntimeException(match (true) {
                str_contains($raw, 'cURL error 60:') || str_contains($raw, 'SSL certificate') =>
                    'This server couldn’t verify the provider’s security (SSL) certificate. Ask your hosting provider to update the server’s CA certificates.',
                str_contains($raw, 'cURL error 28:') =>
                    'The provider didn’t answer within 30 seconds. Try again later, or a shorter date range.',
                str_contains($raw, 'cURL error 6:') =>
                    'The provider’s address couldn’t be found. Check the API URL.',
                default => 'Could not reach the biometric provider. Check the API URL and the server’s internet access.',
            });
        }

        if ($response->status() === 401 || $response->status() === 403) {
            throw new RuntimeException('The provider refused the token (HTTP ' . $response->status() . '). Check the bearer token from the activation letter.');
        }
        if ($response->status() === 404) {
            throw new RuntimeException('The provider says this address doesn’t exist (HTTP 404). Check the API URL.');
        }
        if ($response->failed()) {
            throw new RuntimeException("Provider returned HTTP {$response->status()}.");
        }

        $punches = $response->json();
        if (! is_array($punches)) {
            throw new RuntimeException('Unexpected response format from the biometric provider.');
        }

        return array_values($punches);
    }

    /**
     * SSRF guard (also for URLs saved before validation existed): https only, public IPs only,
     * and the connection is pinned to the checked IPs so DNS can't be re-pointed in between.
     */
    private function pinnedPublicHost(string $url): array
    {
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            throw new RuntimeException('The API URL must start with https://.');
        }
        try {
            $ips = \App\Support\Net\PublicHost::resolve($parts['host']);
        } catch (\InvalidArgumentException) {
            throw new RuntimeException('The API URL must be an address on the public internet.');
        }

        $host = trim($parts['host'], '[]');
        if ($ips === null || filter_var($host, FILTER_VALIDATE_IP)) {
            return [];
        }

        return [CURLOPT_RESOLVE => [$host . ':' . ($parts['port'] ?? 443) . ':' . implode(',', array_map(fn ($ip) => str_contains($ip, ':') ? "[{$ip}]" : $ip, $ips))]];
    }

    private function logFailure(Branch $branch, string $dateFrom, string $dateTo, ?User $triggeredBy, BiometricConfig $config, string $message): never
    {
        $config->update([
            'last_synced_at' => now(),
            'last_sync_status' => 'failed',
            'last_sync_message' => $message,
        ]);

        BiometricSyncLog::create([
            'branch_id' => $branch->id,
            'triggered_by' => $triggeredBy?->id,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'status' => 'failed',
            'error_message' => $message,
        ]);

        throw new RuntimeException($message);
    }
}
