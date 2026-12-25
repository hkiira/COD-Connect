<?php

namespace App\Support;

/**
 * Shared delivery and return rate calculations.
 *
 * All delivery/return rates use strictly resolved outcomes:
 *   resolved = delivered + returned
 * Parcels still in transit or in trouble are excluded from the denominator.
 */
final class DeliveryMetrics
{
    public static function resolved(int|float $delivered, int|float $returned): int|float
    {
        $sum = max(0, $delivered) + max(0, $returned);

        return is_int($delivered) && is_int($returned) ? (int) $sum : $sum;
    }

    public static function deliveryRate(int|float $delivered, int|float $returned, int $precision = 1): ?float
    {
        $resolved = self::resolved($delivered, $returned);

        return $resolved > 0 ? round(($delivered / $resolved) * 100, $precision) : null;
    }

    public static function deliveryRatio(int|float $delivered, int|float $returned, int $precision = 4): ?float
    {
        $resolved = self::resolved($delivered, $returned);

        return $resolved > 0 ? round($delivered / $resolved, $precision) : null;
    }

    public static function returnRate(int|float $delivered, int|float $returned, int $precision = 1): ?float
    {
        $resolved = self::resolved($delivered, $returned);

        return $resolved > 0 ? round(($returned / $resolved) * 100, $precision) : null;
    }

    /**
     * @return array{
     *     delivered: int|float,
     *     returned: int|float,
     *     in_trouble: int|float,
     *     in_transit: int|float,
     *     resolved: int|float,
     *     delivery_rate: float|null,
     *     return_rate: float|null
     * }
     */
    public static function summary(
        int|float $delivered,
        int|float $returned,
        int|float $inTrouble = 0,
        int|float $inTransit = 0,
        int $precision = 1,
    ): array {
        $resolved = self::resolved($delivered, $returned);

        return [
            'delivered'     => $delivered,
            'returned'      => $returned,
            'in_trouble'    => $inTrouble,
            'in_transit'    => $inTransit,
            'resolved'      => $resolved,
            'delivery_rate' => self::deliveryRate($delivered, $returned, $precision),
            'return_rate'   => self::returnRate($delivered, $returned, $precision),
        ];
    }
}
