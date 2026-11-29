<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\RawPunch;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The mobile "Team today" screen: strength, leave and where people punched, within the viewer's scope. */
class TeamTodayTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Branch $other;

    private User $branchAdmin;

    private User $staff;

    private Employee $staffEmployee;

    private Employee $onLeave;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-09-15 10:00:00', 'UTC')); // a Tuesday

        $company = $this->makeCompany('Team Motors');
        $this->branch = $this->makeBranch($company, 'Showroom');
        $this->other = $this->makeBranch($company, 'Workshop');

        $this->branchAdmin = $this->makeUser('branch_admin', $this->branch, false)['user'];
        ['user' => $this->staff, 'employee' => $this->staffEmployee] = $this->makeUser('employee', $this->branch, true, ['first_name' => 'Anu']);
        $this->onLeave = $this->makeUser('employee', $this->branch, true, ['first_name' => 'Bala'])['employee'];
        $this->makeUser('employee', $this->branch, true, ['first_name' => 'Chitra']);
        $this->makeUser('employee', $this->other, true, ['first_name' => 'Dev']);

        $type = LeaveType::create(['branch_id' => $this->branch->id, 'name' => 'Casual Leave', 'code' => 'CL', 'days_per_year' => 12, 'accrual' => 'annual', 'paid' => true]);
        Leave::create(['employee_id' => $this->onLeave->id, 'leave_type_id' => $type->id, 'start_date' => '2026-09-14',
            'end_date' => '2026-09-16', 'days' => 3, 'leave_year' => 2026, 'status' => 'approved']);
    }

    public function test_a_branch_admin_sees_strength_leave_and_punch_locations_for_their_branch(): void
    {
        $this->actingAs($this->staff, 'sanctum')->postJson('/api/attendance/check-in', ['source' => 'mobile', 'latitude' => 9.982, 'longitude' => 76.3001])->assertOk();
        RawPunch::query()->update(['payload' => json_encode(['outside_geofence' => true, 'site' => 'Showroom', 'distance_m' => 640])]);

        $res = $this->actingAs($this->branchAdmin, 'sanctum')->getJson('/api/team/today')->assertOk();

        $res->assertJsonPath('data.date', '2026-09-15')
            ->assertJsonPath('data.counts.total', 3)          // Dev works in the other branch
            ->assertJsonPath('data.counts.present', 1)
            ->assertJsonPath('data.counts.on_leave', 1)
            ->assertJsonPath('data.counts.not_in', 1)
            ->assertJsonPath('data.counts.outside', 1);

        $people = collect($res->json('data.people'))->keyBy('id');
        $anu = $people[$this->staffEmployee->id];
        $this->assertContains($anu['status'], ['present', 'late']);
        $this->assertTrue($anu['outside']);
        $this->assertSame(9.982, $anu['punches'][0]['latitude']);
        $this->assertSame('Showroom', $anu['punches'][0]['site']);
        $this->assertSame(640, $anu['punches'][0]['distance_m']);
        $this->assertSame('in', $anu['punches'][0]['direction']);

        $this->assertSame('on_leave', $people[$this->onLeave->id]['status']);
        $this->assertSame('Casual Leave', $people[$this->onLeave->id]['leave']['type']);
        $this->assertSame('2026-09-17', $people[$this->onLeave->id]['leave']['back_on']);

        $this->assertSame([['id' => $this->branch->id, 'name' => 'Showroom']], $res->json('data.branches'));
    }

    public function test_the_summary_has_counts_only_and_scope_rules_hold(): void
    {
        $this->actingAs($this->branchAdmin, 'sanctum')->getJson('/api/team/today?summary=1')
            ->assertOk()->assertJsonPath('data.people', null)->assertJsonPath('data.counts.total', 3);

        // Another branch is off limits, the future is refused, and plain employees can't see the team.
        $this->actingAs($this->branchAdmin, 'sanctum')->getJson("/api/team/today?branch_id={$this->other->id}")->assertForbidden();
        $this->actingAs($this->branchAdmin, 'sanctum')->getJson('/api/team/today?date=2026-09-16')->assertStatus(422);
        $this->actingAs($this->staff, 'sanctum')->getJson('/api/team/today')->assertForbidden();

        // The tenant admin sees every branch and can narrow to one.
        $admin = $this->makeUser('tenant_admin', $this->branch, false)['user'];
        $this->actingAs($admin, 'sanctum')->getJson('/api/team/today')->assertJsonPath('data.counts.total', 4);
        $this->actingAs($admin, 'sanctum')->getJson("/api/team/today?branch_id={$this->other->id}")->assertJsonPath('data.counts.total', 1);
    }

    public function test_a_manager_sees_only_their_reporting_team(): void
    {
        ['user' => $manager, 'employee' => $boss] = $this->makeUser('manager', $this->branch, true, ['first_name' => 'Asha']);
        $this->staffEmployee->update(['reporting_manager_id' => $boss->id]);

        $ids = collect($this->actingAs($manager, 'sanctum')->getJson('/api/team/today')->assertOk()->json('data.people'))->pluck('id')->sort()->values()->all();
        $this->assertSame(collect([$this->staffEmployee->id, $boss->id])->sort()->values()->all(), $ids); // themselves and Anu
    }
}
