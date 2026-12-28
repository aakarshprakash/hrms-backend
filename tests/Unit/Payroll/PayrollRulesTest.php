<?php

namespace Tests\Unit\Payroll;

use App\Services\Payroll\PayrollRunService;
use App\Services\Payroll\StatutoryCalculator;
use Tests\TestCase;

class PayrollRulesTest extends TestCase
{
    public function test_pt_slab_lookup_rounds_gross_with_paise_to_whole_rupees(): void
    {
        $config = ['basis' => 'monthly', 'slabs' => [[0, 7500, 0], [7501, 10000, 175], [10001, null, 200]]];
        $calc = new StatutoryCalculator();

        $this->assertEquals(175, $calc->professionalTax(7500.50, 6, $config)); // used to fall between slabs and give 0
        $this->assertEquals(0, $calc->professionalTax(7500.49, 6, $config));
        $this->assertEquals(200, $calc->professionalTax(10000.60, 6, $config));
    }

    public function test_half_yearly_pt_for_a_leaver_uses_actual_half_year_income_in_any_month(): void
    {
        $kerala = ['basis' => 'half_yearly', 'months' => [8, 2], 'slabs' => [[0, 11999, 0], [12000, 17999, 320], [18000, 29999, 450]]];
        $calc = new StatutoryCalculator();

        $this->assertEquals(0, $calc->professionalTax(13000, 6, $kerala));          // June, not a PT month
        $this->assertEquals(320, $calc->professionalTax(13000, 6, $kerala, null, 13000)); // leaver: charged now
    }

    public function test_esi_continues_to_period_end_once_covered(): void
    {
        $calc = new StatutoryCalculator();
        $config = ['wage_ceiling' => 21000, 'employee_rate' => 0.75, 'employer_rate' => 3.25];

        $this->assertFalse($calc->esi(23000, 23000, $config)['eligible']);
        $covered = $calc->esi(23000, 23000, $config, true);
        $this->assertTrue($covered['eligible']);
        $this->assertEquals(173, $covered['employee']); // ceil(23,000 x 0.75%)
    }

    public function test_employee_code_is_made_safe_for_file_names_and_headers(): void
    {
        $this->assertSame('GM-001', PayrollRunService::safeCode('GM-001'));
        $this->assertSame('etc-passwd', PayrollRunService::safeCode('../../etc/passwd'));
        $this->assertSame('a-b', PayrollRunService::safeCode("a\"\r\nb"));
        $this->assertSame('employee', PayrollRunService::safeCode(null));
    }
}
