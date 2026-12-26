<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientStockException;
use App\Models\MouvementType;
use App\Services\WarehouseTransferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeplacementController extends Controller
{
    public function __construct(
        private readonly WarehouseTransferService $transferService
    ) {
    }

    private function accountId(): int
    {
        return (int) getAccountUser()->account_id;
    }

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

    public function generatePdf($id): JsonResponse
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
            'meta' => $result['meta'],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $payloads = $request->except('_method');
        $accountId = $this->accountId();
        $actor = getAccountUser();

        if (!array_is_list($payloads) && (isset($payloads['from_warehouse_id']) || isset($payloads['from_warehouse']))) {
            $payloads['mouvement_type_id'] = MouvementType::MOVE;
            $payloads['code_controller'] = 'Deplacement';
            if (isset($payloads['statut']) && (int) $payloads['statut'] === 1 && empty($payloads['dispatch_now']) && empty($payloads['complete_now'])) {
                $payloads['complete_now'] = true;
            }
            try {
                $data = $this->transferService->create($accountId, $actor, $payloads);
            } catch (InsufficientStockException $e) {
                throw $e;
            }

            return response()->json(['statut' => 1, 'data' => $data], 201);
        }

        $created = [];
        foreach ($payloads as $item) {
            if (!is_array($item)) {
                continue;
            }
            $item['mouvement_type_id'] = MouvementType::MOVE;
            $item['code_controller'] = 'Deplacement';
            if (isset($item['statut']) && (int) $item['statut'] === 1 && empty($item['dispatch_now']) && empty($item['complete_now'])) {
                $item['complete_now'] = true;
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

    public function edit(Request $request, $id): JsonResponse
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

            if (isset($item['statut']) && (int) $item['statut'] === 1) {
                try {
                    $result = $this->transferService->dispatch($transferId, $accountId, $actor, [
                        'force_negative_stock' => !empty($item['force_negative_stock']),
                        'override_reason' => $item['override_reason'] ?? null,
                    ]);
                    $result = $this->transferService->receive($transferId, $accountId, $actor, []);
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
