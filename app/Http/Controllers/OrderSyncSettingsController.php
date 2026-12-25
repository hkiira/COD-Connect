<?php

namespace App\Http\Controllers;

use App\Services\AfraException;
use App\Services\OrderConfirmationSyncService;
use Illuminate\Http\Request;

class OrderSyncSettingsController extends Controller
{
    public function __construct(private readonly OrderConfirmationSyncService $service)
    {
    }

    public function show()
    {
        return response()->json([
            'statut' => 1,
            'data' => $this->service->pageData((int) getAccountUser()->account_id),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'carrier_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json([
            'statut' => 1,
            'data' => $this->service->save(
                (int) getAccountUser()->account_id,
                (bool) $data['enabled'],
                isset($data['carrier_id']) ? (int) $data['carrier_id'] : null,
            ),
        ]);
    }

    public function failures(Request $request)
    {
        $data = $request->validate([
            'page'     => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'search'   => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        return response()->json([
            'statut' => 1,
            'data'   => $this->service->failures((int) getAccountUser()->account_id, $data),
        ]);
    }

    public function retryFailure(int $orderId)
    {
        $accountUser = getAccountUser();

        try {
            return response()->json([
                'statut' => 1,
                'data'   => $this->service->retryFailure((int) $accountUser->account_id, $orderId, (int) $accountUser->id),
            ]);
        } catch (AfraException $e) {
            return response()->json([
                'statut' => 0,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function retryFailuresBulk(Request $request)
    {
        $data = $request->validate([
            'order_ids'   => ['sometimes', 'array', 'max:100'],
            'order_ids.*' => ['integer', 'min:1'],
        ]);

        $accountUser = getAccountUser();

        return response()->json([
            'statut' => 1,
            'data'   => $this->service->retryFailuresBulk(
                (int) $accountUser->account_id,
                (int) $accountUser->id,
                $data['order_ids'] ?? []
            ),
        ]);
    }
}
