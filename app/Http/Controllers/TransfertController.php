<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientStockException;
use App\Models\MouvementType;
use App\Services\WarehouseTransferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class TransfertController extends Controller
{
    public function __construct(
        private readonly WarehouseTransferService $transferService
    ) {
    }

    private function accountId(): int
    {
        return (int) getAccountUser()->account_id;
    }

    // ------------------------------------------------------------------
    // C-CW-3 Modern Warehouse Transfer API (/api/transfers*)
    // ------------------------------------------------------------------

    public function listTransfers(Request $request): JsonResponse
    {
        $result = $this->transferService->list($this->accountId(), $request->query());

        return response()->json([
            'statut' => 1,
            'data' => $result['data'],
            'meta' => $result['meta'],
            'counts' => $result['counts'],
        ]);
    }

    public function sourceStock(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'from_warehouse_id' => 'required|integer|min:1',
            'to_warehouse_id' => 'nullable|integer|min:1',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'status' => 'error',
                'message' => 'Paramètres invalides.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $result = $this->transferService->sourceStock(
            $this->accountId(),
            (int) $request->query('from_warehouse_id'),
            $request->filled('to_warehouse_id') ? (int) $request->query('to_warehouse_id') : null,
            $request->query()
        );

        return response()->json([
            'statut' => 1,
            'data' => $result['data'],
            'meta' => $result['meta'],
        ]);
    }

    public function showTransfer($id): JsonResponse
    {
        $data = $this->transferService->show((int) $id, $this->accountId());

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }

    public function createTransfer(Request $request): JsonResponse
    {
        $payload = $request->all();
        $payload['mouvement_type_id'] = MouvementType::TRANSFER;
        $payload['code_controller'] = 'Transfert';

        try {
            $data = $this->transferService->create($this->accountId(), getAccountUser(), $payload);
        } catch (InsufficientStockException $e) {
            throw $e;
        }

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ], 201);
    }

    public function updateTransfer(Request $request, $id): JsonResponse
    {
        $data = $this->transferService->updateDraft((int) $id, $this->accountId(), getAccountUser(), $request->all());

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }

    public function dispatchTransfer(Request $request, $id): JsonResponse
    {
        try {
            $data = $this->transferService->dispatch((int) $id, $this->accountId(), getAccountUser(), $request->only([
                'force_negative_stock',
                'override_reason',
            ]));
        } catch (InsufficientStockException $e) {
            throw $e;
        }

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }

    public function receiveTransfer(Request $request, $id): JsonResponse
    {
        $data = $this->transferService->receive((int) $id, $this->accountId(), getAccountUser(), $request->all());

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }

    public function cancelTransfer(Request $request, $id): JsonResponse
    {
        try {
            $data = $this->transferService->cancelOrReverse((int) $id, $this->accountId(), getAccountUser(), $request->only([
                'force_negative_stock',
                'override_reason',
            ]));
        } catch (InsufficientStockException $e) {
            throw $e;
        }

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }

    public function deleteTransfer($id): JsonResponse
    {
        $data = $this->transferService->delete((int) $id, $this->accountId());

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }

    public function printTransfer($id): JsonResponse
    {
        $base64Pdf = $this->transferService->generatePdf((int) $id, $this->accountId());

        return response()->json([
            'statut' => 1,
            'data' => $base64Pdf,
        ]);
    }

    public function inventoryPdf($id): JsonResponse
    {
        $base64Pdf = $this->transferService->generateInventoryPdf((int) $id, $this->accountId());

        return response()->json([
            'statut' => 1,
            'data' => $base64Pdf,
        ]);
    }

    // ------------------------------------------------------------------
    // Legacy endpoints (/api/tranferts*) hardened via WarehouseTransferService
    // ------------------------------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $result = $this->transferService->list($this->accountId(), $request->query());

        return response()->json([
            'statut' => 1,
            'data' => $result['data'],
            'meta' => $result['meta'],
            'counts' => $result['counts'],
        ]);
    }

    public function create(Request $request): JsonResponse
    {
        $warehouseId = (int) ($request->query('warehouse_id') ?? $request->query('from_warehouse_id') ?? 0);
        if ($warehouseId <= 0) {
            return response()->json([
                'statut' => 0,
                'message' => 'warehouse_id is required.',
            ], 422);
        }

        $result = $this->transferService->sourceStock(
            $this->accountId(),
            $warehouseId,
            $request->filled('to_warehouse_id') ? (int) $request->query('to_warehouse_id') : null,
            $request->query()
        );

        return response()->json([
            'statut' => 1,
            'data' => $result['data'],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $payloads = $request->except('_method');
        $accountId = $this->accountId();
        $actor = getAccountUser();

        if (!array_is_list($payloads) && (isset($payloads['from_warehouse_id']) || isset($payloads['from_warehouse']))) {
            $payloads['mouvement_type_id'] = MouvementType::TRANSFER;
            $payloads['code_controller'] = 'Transfert';
            $data = $this->transferService->create($accountId, $actor, $payloads);

            return response()->json(['statut' => 1, 'data' => $data], 201);
        }

        $created = [];
        foreach ($payloads as $item) {
            if (!is_array($item)) {
                continue;
            }
            $item['mouvement_type_id'] = MouvementType::TRANSFER;
            $item['code_controller'] = 'Transfert';
            if (isset($item['statut']) && (int) $item['statut'] === 1 && empty($item['dispatch_now'])) {
                $item['dispatch_now'] = true;
            }
            try {
                $created[] = $this->transferService->create($accountId, $actor, $item);
            } catch (InsufficientStockException $e) {
                throw $e;
            }
        }

        return response()->json([
            'statut' => 1,
            'data' => $created,
        ]);
    }

    public function edit($id): JsonResponse
    {
        $data = $this->transferService->show((int) $id, $this->accountId());

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }

    public function update(Request $request, $id = null): JsonResponse
    {
        $payloads = $request->except('_method');
        $accountId = $this->accountId();
        $actor = getAccountUser();

        if ($id !== null && !array_is_list($payloads)) {
            $data = $this->transferService->updateDraft((int) $id, $accountId, $actor, $payloads);
            return response()->json(['statut' => 1, 'data' => $data]);
        }

        $updated = [];
        foreach ($payloads as $item) {
            if (!is_array($item) || empty($item['id'])) {
                continue;
            }
            $transferId = (int) $item['id'];
            $result = $this->transferService->updateDraft($transferId, $accountId, $actor, $item);

            if (!empty($item['validate'])) {
                try {
                    $result = $this->transferService->dispatch($transferId, $accountId, $actor, [
                        'force_negative_stock' => !empty($item['force_negative_stock']),
                        'override_reason' => $item['override_reason'] ?? null,
                    ]);
                } catch (InsufficientStockException $e) {
                    throw $e;
                }
            }

            $updated[] = $result;
        }

        return response()->json([
            'statut' => 1,
            'data' => $updated,
        ]);
    }

    public function destroy($id): JsonResponse
    {
        $data = $this->transferService->delete((int) $id, $this->accountId());

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }
}
