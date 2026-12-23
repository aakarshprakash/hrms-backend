<?php

namespace Tests\Feature\Security;

use App\Models\Branch;
use App\Models\SalaryComponent;
use App\Models\SalaryStructure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Every file that leaves the system leaves a `data_export` entry on the security log. */
class ExportAuditTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = $this->makeBranch($this->makeCompany('Grand Motors'), 'Chakkarakkal');
        $this->branch->update(['payroll_days_in_month' => 30, 'salary_debit_account' => '68560500000008']);
        $this->branch->update(['attendance_settings' => array_merge($this->branch->attendance_settings ?? [], ['missing_day_policy' => 'paid'])]);
    }

    private function exports(): array
    {
        return DB::table('activity_log')->where('log_name', 'security')->where('event', 'data_export')->orderBy('id')->get()
            ->map(fn ($row) => ['causer_id' => (int) $row->causer_id] + json_decode($row->properties, true))->all();
    }

    public function test_bank_export_writes_an_audit_row_with_who_what_and_row_count(): void
    {
        $basic = SalaryComponent::create(['branch_id' => $this->branch->id, 'name' => 'Basic', 'code' => 'BASIC',
            'type' => 'earning', 'calculation_type' => 'fixed', 'is_basic' => true]);
        $emp = $this->makeUser('employee', $this->branch, true, ['date_of_joining' => '2025-01-01',
            'bank_account_number' => '14610100165232', 'bank_ifsc_code' => 'FDRL0001461', 'payment_method' => 'bank_transfer'])['employee'];
        SalaryStructure::create(['employee_id' => $emp->id, 'component_id' => $basic->id, 'amount' => 12400, 'effective_from' => '2025-01-01']);

        ['user' => $hr] = $this->makeUser('hr', $this->branch, false);
        ['user' => $admin] = $this->makeUser('branch_admin', $this->branch, false);
        $runId = $this->actingAs($hr, 'sanctum')
            ->postJson('/api/payroll-runs', ['branch_id' => $this->branch->id, 'month' => 6, 'year' => 2026])->json('data.id');
        $this->actingAs($hr, 'sanctum')->postJson("/api/payroll-runs/{$runId}/run")->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson("/api/payroll-runs/{$runId}/finalize")->assertOk();

        $this->actingAs($hr, 'sanctum')->get("/api/payroll-runs/{$runId}/bank-export")->assertOk();

        $rows = $this->exports();
        $this->assertCount(1, $rows);
        $this->assertSame($hr->id, $rows[0]['causer_id']);
        $this->assertSame('bank transfer sheet', $rows[0]['export']);
        $this->assertSame(1, $rows[0]['rows']);
        $this->assertSame($runId, $rows[0]['filters']['payroll_run_id']);
        $this->assertStringNotContainsString('14610100165232', json_encode($rows[0]), 'account numbers are never audited');
    }

    public function test_leave_register_export_is_audited_with_filters(): void
    {
        ['user' => $hr] = $this->makeUser('hr', $this->branch, false);

        $this->actingAs($hr, 'sanctum')->get('/api/leaves/export?from=2026-01-01&to=2026-01-31')->assertOk();

        $rows = $this->exports();
        $this->assertCount(1, $rows);
        $this->assertSame('leave register', $rows[0]['export']);
        $this->assertSame('2026-01-01', $rows[0]['filters']['from']);
        $this->assertSame(0, $rows[0]['rows']);
    }
}
