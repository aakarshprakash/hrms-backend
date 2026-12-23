<?php

namespace Tests\Unit;

use App\Services\Exits\SettlementCalculator as Calc;
use PHPUnit\Framework\TestCase;

/** Full & final formulas: gratuity (Payment of Gratuity Act), encashment, notice pay, totals. */
class SettlementFormulaTest extends TestCase
{
    public function test_four_years_seven_months_rounds_up_to_five_and_is_eligible(): void
    {
        $g = Calc::gratuity('2022-01-01', '2026-07-31', 26000, 'resignation'); // 4y 7m 0d

        $this->assertSame(5, $g['years_counted']);
        $this->assertTrue($g['eligible']);
        $this->assertEquals(75000.0, $g['amount']); // 15/26 × 26,000 × 5
        $this->assertSame('4y 7m 0d', $g['service']);
    }

    public function test_four_years_five_months_is_not_eligible(): void
    {
        $g = Calc::gratuity('2022-01-01', '2026-05-31', 26000, 'resignation'); // 4y 5m

        $this->assertSame(4, $g['years_counted']);
        $this->assertFalse($g['eligible']);
        $this->assertEquals(0.0, $g['amount']);
    }

    public function test_exactly_six_months_over_does_not_round_up(): void
    {
        $g = Calc::gratuity('2020-01-01', '2026-06-30', 26000, 'resignation'); // 6y 6m 0d

        $this->assertSame(6, $g['years_counted']);
    }

    public function test_gratuity_is_capped_at_twenty_lakh(): void
    {
        $g = Calc::gratuity('1996-01-01', '2026-12-31', 500000, 'retirement'); // 31 years

        $this->assertTrue($g['capped']);
        $this->assertEquals(2000000.0, $g['amount']);
        $this->assertGreaterThan(2000000, $g['raw']);
    }

    public function test_gratuity_is_payable_on_death_with_short_service(): void
    {
        $g = Calc::gratuity('2024-01-01', '2026-03-31', 26000, 'death'); // 2y 3m

        $this->assertTrue($g['eligible']);
        $this->assertEquals(30000.0, $g['amount']); // 15/26 × 26,000 × 2
    }

    public function test_leave_encashment_is_basic_over_divisor(): void
    {
        $this->assertEquals(['days' => 12.0, 'amount' => 12000.0], Calc::encashment(12, null, 26000, 26));
        $this->assertEquals(10400.0, Calc::encashment(12, null, 26000, 30)['amount']);
        $this->assertEquals(['days' => 10.0, 'amount' => 10000.0], Calc::encashment(12, 10, 26000, 26)); // capped at max_encash_days
    }

    public function test_notice_shortfall_and_pay(): void
    {
        $this->assertSame(['served' => 15, 'shortfall' => 15], Calc::notice('2026-10-16', '2026-10-31', 30));
        $this->assertSame(['served' => 45, 'shortfall' => 0], Calc::notice('2026-09-16', '2026-10-31', 30));
        $this->assertEquals(8709.68, Calc::noticePay(18000, 31, 15));
    }

    public function test_negative_settlement_shows_amount_recoverable(): void
    {
        $lines = [
            ['side' => 'earning', 'amount' => 5000],
            ['side' => 'deduction', 'amount' => 30000],
        ];
        $t = Calc::totals($lines, 10000);

        $this->assertEquals(-25000.0, $t['net']);
        $this->assertEquals(0.0, $t['take_home']);
        $this->assertEquals(15000.0, $t['recoverable']);
    }
}
