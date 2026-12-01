<?php

namespace Tests\Feature;

use App\Models\BiometricConfig;
use App\Models\Branch;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The biometric devices page: health per branch, testing a connection, safe sync ranges, mapping codes. */
class BiometricDevicesTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-09-15 06:00:00', 'UTC'));
        $this->branch = $this->makeBranch($this->makeCompany('Device Motors'));
        $this->branch->update(['timezone' => 'Asia/Kolkata']);
        $this->admin = $this->makeUser('tenant_admin', $this->branch, false)['user'];
    }

    private function configure(): void
    {
        BiometricConfig::create(['company_id' => $this->branch->company_id, 'branch_id' => $this->branch->id,
            'api_url' => 'https://bio.example/api/fetch-punches', 'ins_code' => 'INS1', 'api_token' => 'secret', 'enabled' => true]);
    }

    public function test_the_list_shows_mapping_coverage_unmatched_codes_and_the_last_punch(): void
    {
        $this->configure();
        $mapped = $this->makeUser('employee', $this->branch, true, ['biometric_emp_code' => '101'])['employee'];
        $this->makeUser('employee', $this->branch, true); // no device code yet

        Http::fake(['*' => Http::response([
            ['id' => 1, 'emp_code' => '101', 'punch_date_time' => '2026-09-15 09:31:00'],
            ['id' => 2, 'emp_code' => '777', 'punch_date_time' => '2026-09-15 09:40:00'], // nobody has 777
        ])]);
        $this->actingAs($this->admin, 'sanctum')->postJson("/api/branches/{$this->branch->id}/biometric-config/sync", ['date_from' => '2026-09-15', 'date_to' => '2026-09-15'])->assertOk();

        $row = collect($this->actingAs($this->admin, 'sanctum')->getJson('/api/biometric-configs')->assertOk()->json('data'))->firstWhere('id', $this->branch->id);
        $this->assertSame(['employees' => 2, 'mapped' => 1, 'unmatched_codes' => 1], array_intersect_key($row['device_stats'], array_flip(['employees', 'mapped', 'unmatched_codes'])));
        $this->assertSame(2, $row['device_stats']['punches_today']);
        $this->assertNotNull($row['device_stats']['last_punch_at']);
        $this->assertArrayNotHasKey('api_token', $row['biometric_config']);

        // Mapping the unknown code links its punch and processes the day.
        $other = $this->makeUser('employee', $this->branch, true)['employee'];
        $this->actingAs($this->admin, 'sanctum')->postJson("/api/employees/{$other->id}/map-device-code", ['device_emp_code' => '777'])
            ->assertOk()->assertJsonPath('data.days_linked', 1);
        $this->assertNotNull($mapped->fresh());
    }

    public function test_testing_a_connection_explains_what_is_wrong(): void
    {
        Http::fake(['https://ok.example/*' => Http::response([['id' => 1, 'emp_code' => '5', 'punch_date_time' => '2026-09-15 09:00:00']]),
            'https://refused.example/*' => Http::response(['message' => 'no'], 401)]);

        $this->actingAs($this->admin, 'sanctum')->postJson("/api/branches/{$this->branch->id}/biometric-config/test",
            ['api_url' => 'https://ok.example/api', 'ins_code' => 'INS1', 'api_token' => 't'])
            ->assertOk()->assertJsonPath('data.punches_today', 1);

        $this->actingAs($this->admin, 'sanctum')->postJson("/api/branches/{$this->branch->id}/biometric-config/test",
            ['api_url' => 'https://refused.example/api', 'ins_code' => 'INS1', 'api_token' => 't'])
            ->assertStatus(422)->assertJsonPath('data.ok', false);

        // Nothing saved by a test.
        $this->assertSame(0, BiometricConfig::count());
    }

    public function test_sync_ranges_are_capped_and_never_in_the_future(): void
    {
        $this->configure();
        Http::fake(['*' => Http::response([])]);
        $url = "/api/branches/{$this->branch->id}/biometric-config/sync";

        $this->actingAs($this->admin, 'sanctum')->postJson($url, ['date_from' => '2026-07-01', 'date_to' => '2026-09-01'])->assertStatus(422);
        $this->actingAs($this->admin, 'sanctum')->postJson($url, ['date_from' => '2026-09-15', 'date_to' => '2026-09-16'])->assertStatus(422);
        $this->actingAs($this->admin, 'sanctum')->postJson($url, ['date_from' => '2026-09-01', 'date_to' => '2026-09-15'])->assertOk();
    }
}
