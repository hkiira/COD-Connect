<?php

namespace Tests\Unit;

use App\Support\DateRangeNormalizer;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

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

    public function test_rejects_impossible_dates(): void
    {
        $this->expectException(ValidationException::class);
        DateRangeNormalizer::normalize('2026-02-31', null);
    }

    public function test_charts_produce_one_bucket_per_local_day_including_offset_changes(): void
    {
        foreach (['2026-12-11', '2026-02-12', '2026-03-19'] as $day) {
            $end = \Carbon\CarbonImmutable::parse($day)->addDays(6)->toDateString();
            [$start, $finish] = DateRangeNormalizer::normalize($day, $end);
            $labels = [];
            foreach (DateRangeNormalizer::periods($start, $finish) as $date) {
                $labels[] = $date->toDateString();
                self::assertLessThanOrEqual(7, count($labels));
            }
            self::assertSame($day, $labels[0]);
            self::assertSame($end, $labels[6]);
            self::assertSame(7, DateRangeNormalizer::days($start, $finish));
            [$priorStart, $priorEnd] = DateRangeNormalizer::previous($start, $finish);
            self::assertSame(7, DateRangeNormalizer::days($priorStart, $priorEnd));
            self::assertTrue($priorEnd->addMicrosecond()->equalTo($start));
        }
    }

    public function test_timed_comparison_and_cross_month_buckets(): void
    {
        [$start, $end] = DateRangeNormalizer::normalize('2026-01-31T23:30:00+01:00', '2026-02-01T00:30:00+01:00');
        [$from, $to] = DateRangeNormalizer::previous($start, $end);
        self::assertSame($start->diffInSeconds($end), $from->diffInSeconds($to));
        self::assertCount(2, iterator_to_array(DateRangeNormalizer::periods($start, $end, 'month')));
        self::assertCount(2, iterator_to_array(DateRangeNormalizer::periods($start, $end)));
    }
}
