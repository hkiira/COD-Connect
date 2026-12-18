<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class DateRangeNormalizer
{
    public const BUSINESS_TIMEZONE = 'Africa/Casablanca';

    /**
     * Normalize a pair of request values to UTC query boundaries.
     *
     * YYYY-MM-DD remains a legacy date-only input: the start is the beginning
     * of that day and the end is the end of that day in the business timezone.
     * ISO datetime values retain their supplied instant and timezone offset.
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    public static function normalize(
        mixed $start,
        mixed $end,
        string $startKey = 'start_date',
        string $endKey = 'end_date',
    ): array {
        $from = self::parseBoundary($start, true, $startKey);
        $to = self::parseBoundary($end, false, $endKey);

        if ($from && $to && $to->lt($from)) {
            throw ValidationException::withMessages([
                $endKey => ['The end of the date range must be on or after its start.'],
            ]);
        }

        return [$from, $to];
    }

    /**
     * Normalize a request using the first present key from each key list.
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    public static function fromRequest(
        array|object $request,
        array $startKeys = ['startDate', 'start_date', 'date_from'],
        array $endKeys = ['endDate', 'end_date', 'date_to'],
    ): array {
        $get = static function (string $key) use ($request): mixed {
            if (is_array($request)) {
                return $request[$key] ?? null;
            }

            return method_exists($request, 'input') ? $request->input($key) : null;
        };

        $startKey = collect($startKeys)->first(fn (string $key) => filled($get($key)));
        $endKey = collect($endKeys)->first(fn (string $key) => filled($get($key)));

        return self::normalize(
            $startKey ? $get($startKey) : null,
            $endKey ? $get($endKey) : null,
            $startKey ?? $startKeys[0],
            $endKey ?? $endKeys[0],
        );
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::today(self::BUSINESS_TIMEZONE);
    }

    public static function days(CarbonImmutable $start, CarbonImmutable $end): int
    {
        $first = $start->setTimezone(self::BUSINESS_TIMEZONE)->startOfDay();
        $last = $end->setTimezone(self::BUSINESS_TIMEZONE)->startOfDay();

        return (int) $first->diffInDays($last) + 1;
    }

    /** Compare whole local days with whole days, timed selections with the preceding interval. */
    public static function previous(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $first = $start->setTimezone(self::BUSINESS_TIMEZONE);
        $last = $end->setTimezone(self::BUSINESS_TIMEZONE);
        $previousEnd = $start->subMicrosecond();

        if ($first->isStartOfDay(true) && $last->isEndOfDay()) {
            return [$first->subDays(self::days($start, $end))->utc(), $previousEnd];
        }

        return [$previousEnd->subMicroseconds((int) $start->diffInMicroseconds($end)), $previousEnd];
    }

    /** Iterate immutable local dates, including empty chart buckets. */
    public static function periods(CarbonImmutable $start, CarbonImmutable $end, string $unit = 'day'): \Generator
    {
        $cursor = $start->setTimezone(self::BUSINESS_TIMEZONE)->startOf($unit);
        while ($cursor->lte($end)) {
            yield $cursor;
            $cursor = $cursor->addUnit($unit);
        }
    }

    /**
     * Localize UTC chart buckets even on MySQL hosts without named time-zone tables.
     * The column is a caller-supplied SQL identifier, never request data.
     */
    public static function localSql(string $column, ?\DateTimeInterface $start, ?\DateTimeInterface $end): string
    {
        if (! preg_match('/^[a-z_]+(?:\.[a-z_]+)?$/iD', $column)) {
            throw new \InvalidArgumentException('Invalid timestamp column.');
        }
        $zone = new \DateTimeZone(self::BUSINESS_TIMEZONE);
        $from = $start?->getTimestamp() ?? min(0, $end?->getTimestamp() ?? 0);
        $until = $end?->getTimestamp() ?? max(time(), $from);
        $changes = $zone->getTransitions($from, $until + 1);
        $offset = array_shift($changes)['offset'];
        $cases = '';
        foreach ($changes as $change) {
            $boundary = gmdate('Y-m-d H:i:s', $change['ts']);
            $cases .= " WHEN $column < '$boundary' THEN $offset";
            $offset = $change['offset'];
        }
        $seconds = $cases === '' ? (string) $offset : "(CASE $cases ELSE $offset END)";

        return "TIMESTAMPADD(SECOND, $seconds, $column)";
    }

    private static function parseBoundary(mixed $value, bool $start, string $key): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc();
        }

        // Reject relative expressions and impossible dates before PHP can roll them forward.
        $pattern = '/^(\d{4})-(\d\d)-(\d\d)(?:[T ](?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d{1,6})?)?(?:Z|[+-](?:[01]\d|2[0-3]):?[0-5]\d)?)?$/D';
        if (is_string($value) && preg_match($pattern, $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $date = CarbonImmutable::parse($value, self::BUSINESS_TIMEZONE);
            if (strlen($value) === 10) {
                return ($start ? $date->startOfDay() : $date->endOfDay())->utc();
            }
            if (preg_match('/(?:Z|[+-]\d\d:?\d\d)$/D', $value)
                || $date->format('Y-m-d H:i') === str_replace('T', ' ', substr($value, 0, 16))) {
                return $date->utc();
            }
        }

        throw ValidationException::withMessages([
            $key => ['The date range value must be a valid YYYY-MM-DD date or ISO datetime.'],
        ]);
    }
}
