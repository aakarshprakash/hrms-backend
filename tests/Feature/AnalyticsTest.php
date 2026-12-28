<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Analytics endpoints: SQL aggregates, scoped to the tenant and the user's branches. */
class AnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $hr;

    private Employee $employee;

    private Employee $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-15 09:00:00', 'UTC'));

        $this->branch = $this->makeBranch($this->makeCompany());
        $this->hr = $this->makeUser('hr', $this->branch, false)['user'];
        $this->employee = $this->makeUser('employee', $this->branch, true, [
            'date_of_joining' => '2024-10-20', 'date_of_birth' => '1995-10-25', 'gender' => 'male', 'probation_end_date' => '2026-10-30',
        ])['employee'];

        // Another organisation, with records on the same days.
        $other = $this->makeBranch($this->makeCompany('Other Corp'), 'Elsewhere');
        $this->outsider = $this->makeUser('employee', $other, true, ['first_name' => 'Outsider'])['employee'];
    }

    private function record(Employee $e, string $date, string $status, array $extra = []): void
    {
        Attendance::create(array_merge([
            'employee_id' => $e->id, 'date' => $date, 'status' => $status, 'source' => 'api',
            'check_in' => "{$date} 03:30:00", 'check_out' => "{$date} 12:30:00", 'worked_minutes' => 480,
        ], $extra));
    }

    public function test_attendance_analysis_aggregates_and_ignores_other_companies(): void
    {
        $this->record($this->employee, '2026-10-01', 'present', ['overtime_minutes' => 90]);
        $this->record($this->employee, '2026-10-05', 'late', ['late_by_minutes' => 20, 'check_in' => '2026-10-05 04:00:00']);
        $this->record($this->employee, '2026-10-06', 'absent', ['check_in' => null, 'check_out' => null, 'worked_minutes' => 0]);
        $this->record($this->employee, '2026-10-07', 'half_day');
        foreach (['2026-10-01', '2026-10-06', '2026-10-07'] as $d) {
            $this->record($this->outsider, $d, 'absent', ['check_in' => null, 'check_out' => null]);
        }

        $data = $this->actingAs($this->hr, 'sanctum')->getJson('/api/analytics/attendance?from=2026-10-01&to=2026-10-31')->assertOk()->json('data');

        $this->assertSame(4, $data['kpis']['working_days']);
        $this->assertEquals(62.5, $data['kpis']['attendance_rate']);   // (2 present + ½) / 4
        $this->assertEquals(25, $data['kpis']['absent_pct']);
        $this->assertEquals(20, $data['kpis']['avg_late_minutes']);
        $this->assertEquals(1.5, $data['kpis']['overtime_hours']);
        $this->assertEquals(1.5, $data['lop']['total_days']);          // 1 absent + ½ half day
        $this->assertSame([['weekday' => 1, 'hour' => 4, 'count' => 1]], $data['late_heatmap']); // Mon, 04:00 UTC (company tz is UTC)
        $this->assertSame([$this->employee->id], array_column($data['top_absent'], 'employee_id'));
        $this->assertSame([$this->employee->id], array_column($data['top_late'], 'employee_id'));
        $this->assertCount(1, $data['by_branch']);
        $this->assertCount(15, $data['trend']);                        // up to today
    }

    public function test_attendance_analysis_rejects_long_ranges_and_users_without_permission(): void
    {
        $this->actingAs($this->hr, 'sanctum')->getJson('/api/analytics/attendance?from=2025-01-01&to=2026-06-30')->assertStatus(422);

        $staff = User::find($this->employee->user_id);
        $this->actingAs($staff, 'sanctum')->getJson('/api/analytics/attendance')->assertForbidden();
        $this->actingAs($staff, 'sanctum')->getJson('/api/analytics/employees')->assertForbidden();
    }

    public function test_employee_analysis_counts_only_own_company(): void
    {
        $left = $this->makeUser('employee', $this->branch, true, ['date_of_joining' => '2025-01-01'])['employee'];
        $left->update(['date_of_leaving' => '2026-08-31', 'status' => 'terminated']);

        $data = $this->actingAs($this->hr, 'sanctum')->getJson('/api/analytics/employees?as_of=2026-10-15')->assertOk()->json('data');

        $this->assertSame(1, $data['kpis']['headcount']);
        $this->assertSame(1, $data['kpis']['exits']);
        $this->assertCount(12, $data['trend']);
        $this->assertSame(2, collect($data['trend'])->firstWhere('month', '2026-08')['headcount']);
        $this->assertSame(1, collect($data['trend'])->firstWhere('month', '2026-09')['headcount']);
        $this->assertSame('male', $data['breakdowns']['gender'][0]['key']);
        $this->assertSame([$this->employee->id], array_column($data['upcoming']['probation'], 'employee_id'));
        $this->assertSame(2, $data['upcoming']['anniversaries'][0]['years']);
        $this->assertSame('2026-10-25', $data['upcoming']['birthdays'][0]['on_date']);
        $this->assertNotContains('Outsider', array_column($data['upcoming']['birthdays'], 'name'));
    }
}
