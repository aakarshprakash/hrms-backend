<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\SalaryComponent;
use App\Models\SalaryStructure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The bank salary transfer sheet and the covering request letter, in the
 * layout the bank already accepts (Serial_No, Debit_Ac, Amount, IFSC_Code,
 * Credit_Ac_No, Beneficiary_Name, Scheme_Type).
 */
class BankTransferExportTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private SalaryComponent $basic;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = $this->makeBranch($this->makeCompany('Grand Motors'), 'Chakkarakkal');
        $this->branch->update(['payroll_days_in_month' => 30, 'salary_debit_account' => '68560500000008']);
        $this->branch->update(['attendance_settings' => array_merge($this->branch->attendance_settings ?? [], ['missing_day_policy' => 'paid'])]); // not about attendance gaps: unrecorded days are paid
        $this->basic = SalaryComponent::create(['branch_id' => $this->branch->id, 'name' => 'Basic', 'code' => 'BASIC',
            'type' => 'earning', 'calculation_type' => 'fixed', 'is_basic' => true]);
    }

    private function paid(int $amount, array $attrs): void
    {
        $emp = $this->makeUser('employee', $this->branch, true, ['date_of_joining' => '2025-01-01'] + $attrs)['employee'];
        SalaryStructure::create(['employee_id' => $emp->id, 'component_id' => $this->basic->id, 'amount' => $amount, 'effective_from' => '2025-01-01']);
    }

    /** Creates, runs and finalizes June 2026; returns [run id, HR user]. */
    private function finalizedRun(): array
    {
        ['user' => $hr] = $this->makeUser('hr', $this->branch, false);
        ['user' => $admin] = $this->makeUser('branch_admin', $this->branch, false);
        $runId = $this->actingAs($hr, 'sanctum')
            ->postJson('/api/payroll-runs', ['branch_id' => $this->branch->id, 'month' => 6, 'year' => 2026])->json('data.id');
        $this->actingAs($hr, 'sanctum')->postJson("/api/payroll-runs/{$runId}/run")->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson("/api/payroll-runs/{$runId}/finalize")->assertOk();

        return [$runId, $hr];
    }

    private function sheetXml(string $xlsx): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $xlsx);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true, 'Not a valid xlsx file');
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($path);

        return (string) $xml;
    }

    public function test_excel_sheet_matches_bank_layout_and_skips_cash_staff(): void
    {
        $this->paid(12400, ['first_name' => 'Maneesh', 'last_name' => 'Kumar M', 'bank_account_number' => '14610100165232', 'bank_ifsc_code' => 'FDRL0001461', 'payment_method' => 'bank_transfer']);
        $this->paid(12660, ['first_name' => 'Hirandas', 'last_name' => 'K K', 'bank_account_number' => '20403572926', 'bank_ifsc_code' => 'SBIN0007853']);
        $this->paid(9000, ['first_name' => 'Cash', 'last_name' => 'Worker', 'payment_method' => 'cash']);
        [$runId, $hr] = $this->finalizedRun();

        $res = $this->actingAs($hr, 'sanctum')->get("/api/payroll-runs/{$runId}/bank-export?cheque_no=000112&cheque_date=2026-10-05");
        $res->assertOk();
        $this->assertStringContainsString('spreadsheetml', $res->headers->get('Content-Type'));

        $xml = $this->sheetXml($res->streamedContent());
        foreach (['GRAND MOTORS CHAKKARAKKAL', 'CH:000112 DT.05.10.2026', 'Serial_No', 'Debit_Ac', 'Scheme_Type',
            '68560500000008', '14610100165232', 'FDRL0001461', 'MANEESH KUMAR M', 'HIRANDAS K K', 'TOTAL'] as $text) {
            $this->assertStringContainsString($text, $xml);
        }
        // Account numbers are text, never numbers that Excel would turn into 1.46E+13.
        $this->assertStringContainsString('<is><t>14610100165232</t></is>', $xml);
        $this->assertStringContainsString('<v>25060</v>', $xml); // total
        $this->assertStringNotContainsString('CASH WORKER', $xml);
    }

    public function test_request_letter_is_a_pdf(): void
    {
        $this->paid(12400, ['bank_account_number' => '14610100165232', 'bank_ifsc_code' => 'FDRL0001461']);
        [$runId, $hr] = $this->finalizedRun();

        $res = $this->actingAs($hr, 'sanctum')->get("/api/payroll-runs/{$runId}/bank-export?format=pdf&cheque_no=000112&cheque_date=2026-10-05");
        $res->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
    }

    public function test_missing_bank_details_are_listed_instead_of_exported_blank(): void
    {
        $this->paid(12400, ['first_name' => 'Nijil', 'last_name' => 'A', 'bank_account_number' => null, 'bank_ifsc_code' => null]);
        [$runId, $hr] = $this->finalizedRun();

        $this->actingAs($hr, 'sanctum')->getJson("/api/payroll-runs/{$runId}/bank-export")
            ->assertStatus(422)->assertJsonFragment(['missing' => ['Nijil A']]);
    }

    public function test_branch_without_debit_account_is_refused(): void
    {
        $this->branch->update(['salary_debit_account' => null]);
        $this->paid(12400, ['bank_account_number' => '14610100165232', 'bank_ifsc_code' => 'FDRL0001461']);
        [$runId, $hr] = $this->finalizedRun();

        $this->actingAs($hr, 'sanctum')->getJson("/api/payroll-runs/{$runId}/bank-export")
            ->assertStatus(422)->assertJsonPath('message', 'Set the salary debit account for this branch or its business first (Settings → Branches / Businesses).');
    }

    public function test_branch_without_account_is_paid_from_its_business_account(): void
    {
        $business = \App\Models\Business::create(['company_id' => $this->branch->company_id, 'name' => 'Legacy Motors', 'salary_debit_account' => '11112222333344']);
        $this->branch->update(['salary_debit_account' => null, 'business_id' => $business->id]);
        $this->paid(12400, ['bank_account_number' => '14610100165232', 'bank_ifsc_code' => 'FDRL0001461']);
        [$runId, $hr] = $this->finalizedRun();

        $xml = $this->sheetXml($this->actingAs($hr, 'sanctum')->get("/api/payroll-runs/{$runId}/bank-export")->assertOk()->streamedContent());

        $this->assertStringContainsString('11112222333344', $xml);
        $this->assertStringContainsString('LEGACY MOTORS CHAKKARAKKAL', $xml); // the paying legal entity, not the group
    }

    public function test_branch_account_wins_over_business_account(): void
    {
        $business = \App\Models\Business::create(['company_id' => $this->branch->company_id, 'name' => 'Grand Motors', 'salary_debit_account' => '11112222333344']);
        $this->branch->update(['business_id' => $business->id]);
        $this->paid(12400, ['bank_account_number' => '14610100165232', 'bank_ifsc_code' => 'FDRL0001461']);
        [$runId, $hr] = $this->finalizedRun();

        $xml = $this->sheetXml($this->actingAs($hr, 'sanctum')->get("/api/payroll-runs/{$runId}/bank-export")->assertOk()->streamedContent());

        $this->assertStringContainsString('68560500000008', $xml);
        $this->assertStringNotContainsString('11112222333344', $xml);
    }
}
