<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\BiometricConfig;
use App\Models\Branch;
use App\Models\EmployeeShift;
use App\Models\Shift;
use App\Services\Attendance\AttendanceProcessor;
use App\Services\BiometricAttendanceService;
use App\Services\Payroll\AttendanceSummarizer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Client rule: attendance is presence-based. A day with a single punch is PRESENT for pay
 * (never half-day / absent), flagged "missing_out_punch" so HR can add the out-time.
 */
class SinglePunchAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Shift $shift;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-10-15 12:00:00', 'Asia/Kolkata')); // September is over
        $this->branch = $this->makeBranch($this->makeCompany('Single Punch Motors'));
        $this->branch->update(['timezone' => 'Asia/Kolkata', 'week_off_days' => [0]]);
        // Minimum-hours rules configured: they must not catch a single punch.
        $this->shift = Shift::create([
            'branch_id' => $this->branch->id, 'name' => 'Showroom', 'start_time' => '09:30:00', 'end_time' => '18:30:00',
            'break_minutes' => 60, 'grace_minutes' => 10, 'half_day_threshold_minutes' => 300, 'absent_threshold_minutes' => 120,
        ]);
    }

    /** @return array{user: \App\Models\User, employee: \App\Models\Employee} */
    private function employee(string $code = '101'): array
    {
        $made = $this->makeUser('employee', $this->branch, true, ['biometric_emp_code' => $code, 'date_of_joining' => '2026-01-01']);
        EmployeeShift::create(['employee_id' => $made['employee']->id, 'shift_id' => $this->shift->id, 'effective_from' => '2026-01-01']);

        return $made;
    }

    private function sync(array $punches): void
    {
        BiometricConfig::firstOrCreate(['branch_id' => $this->branch->id], ['ins_code' => 'INS1', 'api_token' => 'secret', 'enabled' => true]);
        Http::fake(['*' => Http::response($punches)]);
        app(BiometricAttendanceService::class)->sync($this->branch->fresh(), '2026-09-01', '2026-09-30');
    }

    private function day($employee, string $date): ?Attendance
    {
        return Attendance::where('employee_id', $employee->id)->whereDate('date', $date)->first();
    }

    private function summary($employee): array
    {
        return app(AttendanceSummarizer::class)->summarize($employee->fresh(), $this->branch->fresh(),
            CarbonImmutable::parse('2026-09-01'), CarbonImmutable::parse('2026-09-30'));
    }

    public function test_a_single_punch_is_present_and_flagged(): void
    {
        ['employee' => $emp] = $this->employee();

        $this->sync([['id' => 1, 'emp_code' => '101', 'punch_date_time' => '2026-09-01 09:30:00']]);
        app(AttendanceProcessor::class)->processEmployee($emp, '2026-09-01', '2026-09-01');

        $day = $this->day($emp, '2026-09-01');
        $this->assertSame('present', $day->status);
        $this->assertSame(Attendance::SINGLE_PUNCH, $day->anomaly);
        $this->assertNull($day->check_out);
        $this->assertNull($day->worked_minutes);
        $this->assertSame(1, $day->punch_count);
    }

    public function test_a_double_tap_is_still_one_punch(): void
    {
        ['employee' => $emp] = $this->employee();

        $this->sync([
            ['id' => 1, 'emp_code' => '101', 'punch_date_time' => '2026-09-01 09:30:00'],
            ['id' => 2, 'emp_code' => '101', 'punch_date_time' => '2026-09-01 09:31:00'],
        ]);

        $day = $this->day($emp, '2026-09-01');
        $this->assertSame('present', $day->status);
        $this->assertSame(Attendance::SINGLE_PUNCH, $day->anomaly);
    }

    public function test_payroll_counts_a_single_punch_day_as_present_with_lop_policy(): void
    {
        ['employee' => $emp] = $this->employee();

        $this->sync([['id' => 1, 'emp_code' => '101', 'punch_date_time' => '2026-09-01 09:30:00']]);
        app(AttendanceProcessor::class)->processEmployee($emp, '2026-09-01', '2026-09-30');

        $s = $this->summary($emp);
        $this->assertSame(1, $s['present_days']);
        $this->assertSame(0, $s['half_days']);
        $this->assertNotContains('2026-09-01', $s['missing_dates']);
        // Every other working day is absent; the single-punch day adds no loss of pay.
        $this->assertEquals($s['absent_days'], $s['lop_days']);
    }

    public function test_payroll_counts_a_single_punch_day_as_present_with_paid_policy(): void
    {
        $this->branch->update(['attendance_settings' => array_merge($this->branch->attendance_settings ?? [], ['missing_day_policy' => 'paid'])]);
        ['employee' => $emp] = $this->employee();

        $this->sync([['id' => 1, 'emp_code' => '101', 'punch_date_time' => '2026-09-01 09:30:00']]);
        app(AttendanceProcessor::class)->processEmployee($emp, '2026-09-01', '2026-09-01');

        $s = $this->summary($emp);
        $this->assertSame(1, $s['present_days']);
        $this->assertSame(0, $s['half_days']);
        $this->assertEquals(0, $s['lop_days']);
    }

    public function test_regularization_adding_the_out_time_clears_the_flag(): void
    {
        ['user' => $user, 'employee' => $emp] = $this->employee();
        ['user' => $hr] = $this->makeUser('hr', $this->branch);

        $this->sync([['id' => 1, 'emp_code' => '101', 'punch_date_time' => '2026-09-02 09:30:00']]);
        app(AttendanceProcessor::class)->processEmployee($emp, '2026-09-02', '2026-09-02');
        $this->assertSame(Attendance::SINGLE_PUNCH, $this->day($emp, '2026-09-02')->anomaly);

        $regId = $this->actingAs($user, 'sanctum')->postJson('/api/attendance/regularizations', [
            'date' => '2026-09-02', 'requested_check_out' => '18:30', 'reason' => 'Forgot to punch out',
        ])->assertCreated()->json('data.id');
        $this->actingAs($hr, 'sanctum')->postJson("/api/attendance/regularizations/{$regId}/approve")->assertOk();

        $day = $this->day($emp, '2026-09-02');
        $this->assertSame('present', $day->status);
        $this->assertNotNull($day->check_out);
        $this->assertSame(480, $day->worked_minutes); // 9h minus 60m break
        $this->assertNull($day->anomaly);
    }

    public function test_hr_adding_the_out_time_by_hand_clears_the_flag(): void
    {
        ['employee' => $emp] = $this->employee();
        ['user' => $hr] = $this->makeUser('hr', $this->branch);

        $this->sync([['id' => 1, 'emp_code' => '101', 'punch_date_time' => '2026-09-03 09:30:00']]);
        app(AttendanceProcessor::class)->processEmployee($emp, '2026-09-03', '2026-09-03');
        $this->assertSame(Attendance::SINGLE_PUNCH, $this->day($emp, '2026-09-03')->anomaly);

        $this->actingAs($hr, 'sanctum')->postJson('/api/attendance/manual', [
            'employee_id' => $emp->id, 'date' => '2026-09-03', 'status' => 'present', 'check_in' => '09:30', 'check_out' => '18:30',
        ])->assertOk();

        $this->assertNull($this->day($emp, '2026-09-03')->anomaly);
    }

    public function test_exceptions_list_shows_single_punch_days(): void
    {
        ['employee' => $emp] = $this->employee();
        ['user' => $hr] = $this->makeUser('hr', $this->branch);

        $this->travelTo(CarbonImmutable::parse('2026-09-05 12:00:00', 'Asia/Kolkata'));
        $this->sync([['id' => 1, 'emp_code' => '101', 'punch_date_time' => '2026-09-02 09:30:00']]);
        app(AttendanceProcessor::class)->processEmployee($emp, '2026-09-02', '2026-09-02');

        $this->actingAs($hr, 'sanctum')->getJson('/api/attendance/exceptions?days=7')
            ->assertOk()
            ->assertJsonPath('data.missed_checkouts.0.date', '2026-09-02')
            ->assertJsonPath('data.missed_checkouts.0.status', 'present')
            ->assertJsonPath('data.missed_checkouts.0.flag', 'Single punch – out time missing');
    }
}
