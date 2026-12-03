<?php

namespace Tests\Unit\Leave;

use App\Services\Leave\PromotionProrataCalculator;
use DomainException;
use PHPUnit\Framework\TestCase;

class PromotionProrataCalculatorTest extends TestCase
{
    public function test_calendar_day_prorata_matches_the_documented_july_example(): void
    {
        $result = (new PromotionProrataCalculator)->calculate(2026, '2026-07-01', 40, 50);

        $this->assertSame(181, $result['old_days']);
        $this->assertSame(184, $result['new_days']);
        $this->assertSame(365, $result['year_days']);
        $this->assertSame(45, $result['prorated_half_day_units']);
    }

    public function test_leap_year_uses_366_calendar_days(): void
    {
        $result = (new PromotionProrataCalculator)->calculate(2024, '2024-07-01', 40, 50);

        $this->assertSame(182, $result['old_days']);
        $this->assertSame(184, $result['new_days']);
        $this->assertSame(366, $result['year_days']);
        $this->assertSame(45, $result['prorated_half_day_units']);
    }

    public function test_exact_half_unit_rounding_tie_is_rejected(): void
    {
        $this->expectException(DomainException::class);

        (new PromotionProrataCalculator)->calculate(2024, '2024-07-02', 40, 41);
    }

    public function test_invalid_or_january_first_promotion_fails_closed(): void
    {
        $calculator = new PromotionProrataCalculator;

        try {
            $calculator->calculate(2026, '2026-01-01', 40, 50);
            $this->fail('A promotion effective on January 1 has no prior-rate period.');
        } catch (DomainException) {
            $this->assertTrue(true);
        }

        try {
            $calculator->calculate(2026, '2027-07-01', 40, 50);
            $this->fail('The effective date must belong to the selected year.');
        } catch (DomainException) {
            $this->assertTrue(true);
        }
    }
}
