<?php

namespace App\Support\Orders;

/**
 * Payment type/method IDs and WooCommerce gateway mapping helpers.
 */
final class OrderPayment
{
    public const TYPE_COD = 1;
    public const TYPE_PREPAID = 2;

    public const METHOD_CASH = 1;
    public const METHOD_CHEQUE = 2;
    public const METHOD_BANK_TRANSFER = 3;
    public const METHOD_CARD = 4;

    public static function isPrepaid(mixed $orderOrTypeId): bool
    {
        $typeId = null;

        if (is_object($orderOrTypeId)) {
            $typeId = $orderOrTypeId->payment_type_id ?? null;
        } elseif (is_array($orderOrTypeId)) {
            $typeId = $orderOrTypeId['payment_type_id'] ?? null;
        } else {
            $typeId = $orderOrTypeId;
        }

        return (int) $typeId === self::TYPE_PREPAID;
    }

    /**
     * Maps a WooCommerce order's payment_method slug to CodConnect payment_type_id & payment_method_id.
     * Explicit non-null values in $input override the derived defaults.
     *
     * @return array{payment_type_id: int, payment_method_id: int, is_prepaid: bool}
     */
    public static function fromWooCommerce(array $wcOrder, array $input = []): array
    {
        $slug = strtolower(trim((string) ($wcOrder['payment_method'] ?? '')));

        [$defaultType, $defaultMethod] = match (true) {
            $slug === '' || $slug === 'cod' => [self::TYPE_COD, self::METHOD_CASH],
            $slug === 'cheque' || $slug === 'check' => [self::TYPE_PREPAID, self::METHOD_CHEQUE],
            $slug === 'bacs' || $slug === 'bank_transfer' || $slug === 'virement' => [self::TYPE_PREPAID, self::METHOD_BANK_TRANSFER],
            default => [self::TYPE_PREPAID, self::METHOD_CARD],
        };

        $hasExplicitType = array_key_exists('payment_type_id', $input)
            && $input['payment_type_id'] !== null
            && $input['payment_type_id'] !== '';

        $hasExplicitMethod = array_key_exists('payment_method_id', $input)
            && $input['payment_method_id'] !== null
            && $input['payment_method_id'] !== '';

        $paymentTypeId = $hasExplicitType ? (int) $input['payment_type_id'] : $defaultType;
        $paymentMethodId = $hasExplicitMethod ? (int) $input['payment_method_id'] : $defaultMethod;

        return [
            'payment_type_id' => $paymentTypeId,
            'payment_method_id' => $paymentMethodId,
            'is_prepaid' => $paymentTypeId === self::TYPE_PREPAID,
        ];
    }
}
