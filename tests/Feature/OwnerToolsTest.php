<?php

namespace Tests\Feature;

use App\Models\AttendanceDigest;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\KioskDevice;
use App\Models\NotificationLog;
use App\Models\NotificationSetting;
use App\Models\PayrollRun;
use App\Models\RawPunch;
use App\Models\SalaryComponent;
use App\Models\SalaryStructure;
use App\Models\User;
use App\Services\Payroll\PayrollRunService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Small-business owner tools: salary advance requests, the shop punch device
 * with PINs, the daily attendance summary, and payslips sent with a PDF link.
 */
class OwnerToolsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Branch $other;

    private User $owner;

    private User $staff;

    private Employee $staffEmployee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-09-15 06:00:00', 'UTC')); // a Tuesday, 11:30 in India

        $company = $this->makeCompany('Owner Motors');
        $company->update(['timezone' => 'Asia/Kolkata']);
        $this->branch = $this->makeBranch($company, 'Showroom');
        $this->branch->update(['timezone' => 'Asia/Kolkata']);
        $this->other = $this->makeBranch($company, 'Workshop');

        $this->owner = $this->makeUser('tenant_admin', $this->branch, false)['user'];
        ['user' => $this->staff, 'employee' => $this->staffEmployee] = $this->makeUser('employee', $this->branch, true,
            ['first_name' => 'Anu', 'last_name' => 'Joseph', 'employee_code' => 'S001', 'phone' => '9876543210', 'date_of_joining' => '2025-01-01']);
    }

    // ── Salary advances ─────────────────────────────────────────────────

    public function test_an_employee_asks_for_an_advance_and_the_owner_approves_it_into_payroll_recovery(): void
    {
        $this->actingAs($this->staff, 'sanctum')->postJson('/api/salary-advances', ['amount' => 6000, 'recover_months' => 3, 'reason' => 'School fees'])
            ->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.emi', 2000);
        // One waiting request at a time.
        $this->actingAs($this->staff, 'sanctum')->postJson('/api/salary-advances', ['amount' => 1000, 'recover_months' => 1])->assertStatus(422);

        // The owner is told, even though owners hold no stored permission.
        $this->assertSame('advance.submitted', $this->owner->fresh()->notifications()->first()?->data['event']);

        $id = $this->actingAs($this->owner, 'sanctum')->getJson('/api/salary-advances?status=pending')->assertOk()
            ->assertJsonPath('pending', 1)->json('data.0.id');

        // An employee can't approve.
        $this->actingAs($this->staff, 'sanctum')->postJson("/api/salary-advances/{$id}/approve")->assertForbidden();

        $this->actingAs($this->owner, 'sanctum')->postJson("/api/salary-advances/{$id}/approve", ['recover_months' => 2])
            ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.recover_months', 2);

        $loan = EmployeeLoan::sole();
        $this->assertSame('advance', $loan->type);
        $this->assertSame('3000.00', $loan->emi);
        $this->assertSame([9, 2026], [$loan->start_month, $loan->start_year]);
        $this->assertSame('advance.decided', $this->staff->fresh()->notifications()->first()?->data['event']);

        $mine = $this->actingAs($this->staff, 'sanctum')->getJson('/api/salary-advances')->assertOk();
        $this->assertEquals(6000, $mine->json('mine.outstanding'));
        $this->assertEquals(3000, $mine->json('mine.next_deduction'));

        $this->actingAs($this->owner, 'sanctum')->postJson("/api/salary-advances/{$id}/reject")->assertStatus(422); // already decided
    }

    public function test_a_request_can_be_cancelled_or_rejected_with_a_note(): void
    {
        $id = $this->actingAs($this->staff, 'sanctum')->postJson('/api/salary-advances', ['amount' => 2000, 'recover_months' => 1])->json('data.id');
        $this->actingAs($this->staff, 'sanctum')->postJson("/api/salary-advances/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

        $id = $this->actingAs($this->staff, 'sanctum')->postJson('/api/salary-advances', ['amount' => 2000, 'recover_months' => 1])->json('data.id');
        $this->actingAs($this->owner, 'sanctum')->postJson("/api/salary-advances/{$id}/reject", ['note' => 'Maybe next month'])
            ->assertOk()->assertJsonPath('data.decision_note', 'Maybe next month');
        $this->assertSame(0, EmployeeLoan::count());
    }

    // ── Shop punch device ───────────────────────────────────────────────

    private function pairedDevice(): string
    {
        $code = $this->actingAs($this->owner, 'sanctum')->postJson('/api/kiosk-devices', ['branch_id' => $this->branch->id, 'name' => 'Counter tablet'])
            ->assertCreated()->json('data.pairing_code');
        $this->assertSame(8, strlen($code));

        return $this->postJson('/api/kiosk/pair', ['code' => strtolower($code)])->assertCreated()
            ->assertJsonPath('data.branch.name', 'Showroom')->json('data.token');
    }

    public function test_staff_punch_on_the_shop_device_with_code_and_pin(): void
    {
        $token = $this->pairedDevice();
        $device = fn () => ['Authorization' => "Kiosk {$token}"];

        $this->getJson('/api/kiosk/status', $device())->assertOk()->assertJsonPath('data.company.name', 'Owner Motors');
        $this->getJson('/api/kiosk/status')->assertUnauthorized();

        // No PIN yet, then the employee sets one in the app.
        $this->postJson('/api/kiosk/punch', ['employee_code' => 's001', 'pin' => '123456'], $device())->assertStatus(422)->assertJsonFragment(['message' => 'You have no punch PIN yet. Set one in the PeopleNex app (Me → Punch PIN) or ask your admin.']);
        $this->actingAs($this->staff, 'sanctum')->putJson('/api/me/kiosk-pin', ['pin' => '123456', 'pin_confirmation' => '123456'])->assertOk();
        $this->assertArrayNotHasKey('kiosk_pin', $this->staffEmployee->fresh()->toArray());

        $this->postJson('/api/kiosk/punch', ['employee_code' => 'S001', 'pin' => '123456'], $device())
            ->assertOk()->assertJsonPath('data.direction', 'in');
        $this->assertSame('kiosk', RawPunch::sole()->source);
        $this->postJson('/api/kiosk/punch', ['employee_code' => 'S001', 'pin' => '123456'], $device())->assertStatus(422); // double tap

        $this->travel(4)->hours();
        $this->postJson('/api/kiosk/punch', ['employee_code' => 'S001', 'pin' => '123456'], $device())->assertOk()->assertJsonPath('data.direction', 'out');
        $this->postJson('/api/kiosk/punch', ['employee_code' => 'S001', 'pin' => '123456'], $device())->assertStatus(422);

        // Someone from another branch can't punch on this branch's device.
        ['employee' => $far] = $this->makeUser('employee', $this->other, true, ['employee_code' => 'W001']);
        $far->forceFill(['kiosk_pin' => bcrypt('111111')])->save();
        $this->postJson('/api/kiosk/punch', ['employee_code' => 'W001', 'pin' => '111111'], $device())->assertStatus(422);

        // Removing the device stops it at once.
        $this->actingAs($this->owner, 'sanctum')->deleteJson('/api/kiosk-devices/' . KioskDevice::sole()->id)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/kiosk/status', $device())->assertUnauthorized()->assertJsonPath('code', 'KIOSK_REVOKED');
    }

    public function test_wrong_pins_lock_the_employee_for_a_while(): void
    {
        $token = $this->pairedDevice();
        $this->actingAs($this->owner, 'sanctum')->putJson("/api/employees/{$this->staffEmployee->id}/kiosk-pin", ['pin' => '432100'])->assertOk();
        $this->app['auth']->forgetGuards();

        foreach (range(1, 5) as $_) {
            $this->postJson('/api/kiosk/punch', ['employee_code' => 'S001', 'pin' => '000000'], ['Authorization' => "Kiosk {$token}"])->assertStatus(422);
        }
        $this->postJson('/api/kiosk/punch', ['employee_code' => 'S001', 'pin' => '432100'], ['Authorization' => "Kiosk {$token}"])->assertStatus(429);

        $this->travel(16)->minutes();
        $this->postJson('/api/kiosk/punch', ['employee_code' => 'S001', 'pin' => '432100'], ['Authorization' => "Kiosk {$token}"])->assertOk();
    }

    public function test_a_pairing_code_works_once_and_expires(): void
    {
        $code = $this->actingAs($this->owner, 'sanctum')->postJson('/api/kiosk-devices', ['branch_id' => $this->branch->id, 'name' => 'Gate'])->json('data.pairing_code');
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/kiosk/pair', ['code' => $code])->assertCreated();
        $this->postJson('/api/kiosk/pair', ['code' => $code])->assertStatus(422);

        $device = KioskDevice::sole();
        $fresh = $this->actingAs($this->owner, 'sanctum')->postJson("/api/kiosk-devices/{$device->id}/code")->json('data.pairing_code');
        $this->app['auth']->forgetGuards();
        $this->travel(25)->hours();
        $this->postJson('/api/kiosk/pair', ['code' => $fresh])->assertStatus(422);

        $this->actingAs($this->staff, 'sanctum')->postJson('/api/kiosk-devices', ['branch_id' => $this->branch->id, 'name' => 'X'])->assertForbidden();
    }

    // ── Daily summary ───────────────────────────────────────────────────

    public function test_owners_get_the_daily_summary_once_at_their_time(): void
    {
        $branchAdmin = $this->makeUser('branch_admin', $this->other, false)['user'];
        $this->makeUser('employee', $this->branch, true, ['first_name' => 'Ravi', 'date_of_joining' => '2025-01-01']);
        $this->actingAs($this->staff, 'sanctum')->postJson('/api/attendance/check-in', ['source' => 'mobile'])->assertOk();
        $this->app['auth']->forgetGuards();

        // 11:30 in India is after the default 10:30.
        $this->artisan('attendance:daily-summary')->assertSuccessful();
        $note = $this->owner->fresh()->notifications()->first();
        $this->assertSame('attendance.daily_summary', $note->data['event']);
        $this->assertStringContainsString('1/2 in', $note->data['body']);
        $this->assertStringContainsString('not in: Ravi', $note->data['body']);
        $this->assertSame(0, $branchAdmin->fresh()->notifications()->count()); // their branch has nobody scheduled

        $this->artisan('attendance:daily-summary')->assertSuccessful();
        $this->assertSame(1, $this->owner->fresh()->notifications()->count());
        $this->assertSame(1, AttendanceDigest::count());

        // A later time, or switched off: nothing before then.
        AttendanceDigest::query()->delete();
        $this->owner->notifications()->delete();
        $this->actingAs($this->owner, 'sanctum')->putJson('/api/notification-settings/daily-summary', ['enabled' => true, 'time' => '18:00'])->assertOk();
        $this->artisan('attendance:daily-summary')->assertSuccessful();
        $this->assertSame(0, $this->owner->fresh()->notifications()->count());

        $this->actingAs($this->owner, 'sanctum')->postJson('/api/notification-settings/daily-summary/send')->assertOk()->assertJsonPath('data.recipients', 1);
        $this->assertSame(1, $this->owner->fresh()->notifications()->count());
    }

    public function test_an_organisation_left_on_utc_uses_its_branches_timezone(): void
    {
        $company = $this->branch->company;
        $company->update(['timezone' => 'UTC']);
        $this->assertSame('Asia/Kolkata', \App\Support\Tenancy\OrgTime::zone($company->fresh()));

        // 23:30 UTC on the 15th is already the 16th in India: "today" follows the branches.
        $this->travelTo(CarbonImmutable::parse('2026-09-15 23:30:00', 'UTC'));
        $this->actingAs($this->owner, 'sanctum')->getJson('/api/team/today?summary=1')->assertJsonPath('data.date', '2026-09-16');

        $company->update(['timezone' => 'Asia/Dubai']); // set on purpose: kept
        $this->assertSame('Asia/Dubai', \App\Support\Tenancy\OrgTime::zone($company->fresh()));
    }

    public function test_loans_list_names_the_employee(): void
    {
        $id = $this->actingAs($this->staff, 'sanctum')->postJson('/api/salary-advances', ['amount' => 3000, 'recover_months' => 1])->json('data.id');
        $this->actingAs($this->owner, 'sanctum')->postJson("/api/salary-advances/{$id}/approve")->assertOk();
        $this->actingAs($this->owner, 'sanctum')->getJson('/api/loans')->assertJsonPath('data.0.employee.name', 'Anu Joseph');
    }

    // ── Payslips by WhatsApp ────────────────────────────────────────────

    public function test_payslips_go_out_with_a_signed_pdf_link_even_to_staff_without_a_login(): void
    {
        app(\App\Support\Tenancy\TenantContext::class)->runAs($this->branch->company_id, fn () => NotificationSetting::create([
            'whatsapp_enabled' => true, 'whatsapp_provider' => 'log',
            'events' => ['payslip.published' => ['channels' => ['in_app', 'whatsapp']]],
        ]));
        $basic = SalaryComponent::create(['branch_id' => $this->branch->id, 'name' => 'Basic', 'code' => 'BASIC', 'type' => 'earning', 'calculation_type' => 'fixed', 'is_basic' => true]);
        ['employee' => $noLogin] = $this->makeUser('employee', $this->branch, true, ['first_name' => 'Mani', 'phone' => '9876500000', 'date_of_joining' => '2025-01-01']);
        User::where('employee_id', $noLogin->id)->delete();
        $noLogin->update(['user_id' => null]);
        foreach ([$this->staffEmployee, $noLogin] as $e) {
            SalaryStructure::create(['employee_id' => $e->id, 'component_id' => $basic->id, 'amount' => 15000, 'effective_from' => '2025-01-01']);
        }

        $service = app(PayrollRunService::class);
        $run = PayrollRun::create(['branch_id' => $this->branch->id, 'month' => 8, 'year' => 2026]);
        $service->process($run, $this->owner);
        $service->finalize($run->fresh(), $this->owner);

        $logs = NotificationLog::where('event', 'payslip.published')->where('channel', 'whatsapp')->get();
        $this->assertCount(2, $logs);
        $this->assertTrue($logs->contains('recipient', '+919876500000'));
        $link = collect($logs->firstWhere('recipient', '+919876500000')->variables['params'])->last();
        $this->assertStringContainsString('/api/payslips/', $link);

        // The link works without signing in; tampered or expired, it doesn't.
        $this->get($link)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(preg_replace('/signature=[^&]+/', 'signature=bad', $link))->assertForbidden();
        $this->travel(16)->days();
        $this->get($link)->assertForbidden();

        // Send again to one person.
        $this->actingAs($this->owner, 'sanctum')->postJson("/api/payroll-runs/{$run->id}/send-payslips", ['employee_id' => $noLogin->id])
            ->assertOk()->assertJsonPath('data.sent', 1);
    }
}
