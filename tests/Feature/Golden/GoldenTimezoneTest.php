<?php

namespace Tests\Feature\Golden;

use App\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Timezone pass (docs/qa/PAYROLL-GOLDEN-SCENARIO.md section 6): at 01:30 IST it is still the previous
 * day in UTC. Business dates must follow the branch / company clock, not the server's.
 */
class GoldenTimezoneTest extends TestCase
{
    use GoldenSetup;
    use RefreshDatabase;

    public function test_regularization_for_today_ist_is_accepted_at_0130(): void
    {
        $this->setUpGoldenCompany();
        [, $user] = $this->hire($this->x, 'Tia', '2026-09-01', ['reporting_manager_id' => $this->m->employee_id]);
        $this->at('2026-10-10 01:30'); // 9 Oct 20:00 UTC
        $this->actingAs($user, 'sanctum')->postJson('/api/attendance/regularizations', [
            'date' => '2026-10-10', 'reason' => 'Device down', 'requested_check_in' => '09:30'])->assertCreated();
    }

    public function test_next_month_payroll_can_be_opened_at_0130_on_the_first(): void
    {
        $this->setUpGoldenCompany();
        $this->at('2026-11-01 01:30'); // still 31 Oct in UTC: "next month" must be December
        $this->actingAs($this->hr, 'sanctum')->postJson('/api/payroll-runs', ['branch_id' => $this->x->id, 'month' => 12, 'year' => 2026])->assertCreated();
    }

    public function test_terminate_at_0130_records_the_ist_date(): void
    {
        $this->setUpGoldenCompany();
        [$emp] = $this->hire($this->x, 'Uma', '2026-09-01');
        $this->at('2026-10-15 01:30');
        $this->actingAs($this->owner, 'sanctum')->deleteJson("/api/employees/{$emp->id}")->assertSuccessful();
        $this->assertSame('2026-10-15', Employee::withoutGlobalScopes()->findOrFail($emp->id)->date_of_leaving?->toDateString());
    }
}
