<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class InsufficientStockException extends RuntimeException
{
    /**
     * @param array<int, array{warehouse_id: int, pva_id: int, available: float, requested: float, deficit: float}> $shortages
     */
    public function __construct(
        public readonly array $shortages,
        public readonly bool $canOverride = false,
        string $message = 'Insufficient stock to complete this operation.'
    ) {
        parent::__construct($message);
    }

    public function render($request): JsonResponse
    {
        return response()->json([
            'statut' => 0,
            'status' => 'error',
            'code' => 'INSUFFICIENT_STOCK',
            'message' => $this->getMessage(),
            'can_override' => $this->canOverride,
            'shortages' => $this->shortages,
        ], 422);
    }
}
