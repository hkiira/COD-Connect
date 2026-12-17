<?php

namespace Tests\Unit;

use App\Support\DateRangeNormalizer;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\TestCase;

class DateRangeNormalizerTest extends TestCase
{
    public function test_legacy_dates_use_full_business_days_and_are_returned_in_utc(): void
    {
        [$start, $end] = DateRangeNormalizer::normalize('2026-01-15', '2026-01-15');

        $this->assertSame('UTC', $start->getTimezone()->getName());
        $this->assertSame('2026-01-14 23:00:00', $start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-01-15 22:59:59', $end->format('Y-m-d H:i:s'));
    }

    public function test_iso_datetimes_preserve_the_supplied_instants_and_equal_ranges_are_valid(): void
    {
        [$start, $end] = DateRangeNormalizer::normalize(
            '2026-01-15T10:15:30.123456Z',
            '2026-01-15T10:15:30.123456Z',
        );

        $this->assertSame('2026-01-15 10:15:30', $start->format('Y-m-d H:i:s'));
        $this->assertSame('123456', $start->format('u'));
        $this->assertTrue($start->equalTo($end));
    }

    public function test_invalid_and_reversed_ranges_are_validation_errors(): void
    {
        $this->expectException(ValidationException::class);
        DateRangeNormalizer::normalize('2026-01-16', '2026-01-15');
    }

    public function test_invalid_value_is_a_validation_error(): void
    {
        $this->expectException(ValidationException::class);
        DateRangeNormalizer::normalize('not-a-date', '2026-01-15');
    }
}
