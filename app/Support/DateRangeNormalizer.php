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

    private static function parseBoundary(mixed $value, bool $start, string $key): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = (string) $value;

        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, self::BUSINESS_TIMEZONE);

                if ($date === false) {
                    throw new \InvalidArgumentException('Invalid date.');
                }

                return ($start ? $date->startOfDay() : $date->endOfDay())->setTimezone('UTC');
            }

            return CarbonImmutable::parse($value, self::BUSINESS_TIMEZONE)->setTimezone('UTC');
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                $key => ['The date range value must be a valid YYYY-MM-DD date or ISO datetime.'],
            ]);
        }
    }
}
