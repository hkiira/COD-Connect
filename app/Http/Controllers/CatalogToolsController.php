<?php

namespace App\Http\Controllers;

use App\Models\ProductVariationAttribute;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderPva;
use App\Models\SupplierPva;
use App\Models\Warehouse;
use App\Http\Controllers\DefaultCodeController;
use App\Services\CatalogImportExportService;
use App\Services\CatalogStockService;
use App\Services\InventorySettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Stock monitoring (alerts, reconciliation, adjustment) and catalog CSV tools
 * (export, import preview/commit, bulk edit). Everything is limited to the
 * authenticated user's account.
 */
class CatalogToolsController extends Controller
{
    public function __construct(
        private readonly CatalogStockService $stock,
        private readonly CatalogImportExportService $files,
        private readonly InventorySettingsService $inventorySettings,
    ) {
    }

    private function accountId(): int
    {
        return (int) getAccountUser()->account_id;
    }

    // region settings

    public function inventorySettings(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => $this->inventorySettings->forAccount($this->accountId()),
        ]);
    }

    public function updateInventorySettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'block_negative_stock' => ['sometimes', 'nullable', 'boolean'],
            'allow_negative_stock_override' => ['sometimes', 'boolean'],
            'default_low_stock_threshold' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:65535'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->inventorySettings->update($this->accountId(), $data),
        ]);
    }

    // endregion

    // region stock

    public function stockAlerts(Request $request): JsonResponse
    {
        $window = $request->filled('window') ? (int) $request->input('window') : null;
        $coverDays = $request->filled('cover_days') ? (int) $request->input('cover_days') : null;
        $limit = (int) $request->input('limit', 200);
        $warehouseId = $request->filled('warehouse_id') ? (int) $request->input('warehouse_id') : null;

        return response()->json([
            'status' => 'success',
            'data' => $this->stock->alerts($this->accountId(), $limit, $window, $coverDays, $warehouseId),
        ]);
    }

    public function generateSupplierOrder(Request $request): JsonResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer'],
            'warehouse_id' => ['nullable', 'integer'],
            'merge_open_order' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.pva_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:1'],
            'items.*.price' => ['nullable', 'numeric'],
        ]);

        $accountId = $this->accountId();
        $accountUserId = getAccountUser()->id;

        // Validate supplier belongs to this account
        $supplierExists = Supplier::where('id', $data['supplier_id'])
            ->where('account_id', $accountId)
            ->whereNull('deleted_at')
            ->exists();
        if (! $supplierExists) {
            return response()->json([
                'status' => 'error',
                'message' => 'Supplier not found for this account.',
                'errors' => ['supplier_id' => ['Supplier not found for this account.']],
            ], 422);
        }

        // Validate warehouse (no silent fallback on invalid warehouse_id)
        if ($request->filled('warehouse_id')) {
            $warehouseId = (int) $data['warehouse_id'];
            $warehouseExists = Warehouse::where('id', $warehouseId)
                ->where('account_id', $accountId)
                ->whereNull('deleted_at')
                ->exists();
            if (! $warehouseExists) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Warehouse not found for this account.',
                    'errors' => ['warehouse_id' => ['Warehouse not found for this account.']],
                ], 422);
            }
        } else {
            $warehouseId = Warehouse::where(['account_id' => $accountId, 'warehouse_type_id' => 1, 'statut' => 1])
                ->whereNull('deleted_at')
                ->value('id');
            if (! $warehouseId) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No active root warehouse found for this account.',
                    'errors' => ['warehouse_id' => ['No active root warehouse found for this account.']],
                ], 422);
            }
            $warehouseId = (int) $warehouseId;
        }

        // Validate every pva_id belongs to this account
        $itemPvaIds = array_values(array_unique(array_map(fn ($item) => (int) $item['pva_id'], $data['items'])));
        $ownedPvaIds = ProductVariationAttribute::whereIn('id', $itemPvaIds)
            ->whereNull('deleted_at')
            ->where(function ($q) use ($accountId) {
                $q->where('account_id', $accountId)
                    ->orWhereIn('product_id', fn ($sub) => $sub->select('product_id')->from('account_product')->where('account_id', $accountId));
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $invalidPvaIds = array_values(array_diff($itemPvaIds, $ownedPvaIds));
        if ($invalidPvaIds !== []) {
            return response()->json([
                'status' => 'error',
                'message' => 'One or more variations do not belong to this account.',
                'errors' => ['items' => ['Invalid variation IDs: ' . implode(', ', $invalidPvaIds)]],
            ], 422);
        }

        $warnings = [];
        $wasMerged = false;

        $order = DB::transaction(function () use ($data, $accountId, $accountUserId, $warehouseId, &$warnings, &$wasMerged) {
            $order = null;
            if (! empty($data['merge_open_order'])) {
                $order = SupplierOrder::where('supplier_id', $data['supplier_id'])
                    ->where('warehouse_id', $warehouseId)
                    ->whereIn('statut', [SupplierOrder::STATUS_PENDING, SupplierOrder::STATUS_PARTIAL])
                    ->whereNull('deleted_at')
                    ->orderByDesc('id')
                    ->first();
                $wasMerged = $order !== null;
            }

            if (! $order) {
                $order = SupplierOrder::create([
                    'code' => DefaultCodeController::getAccountCode('SupplierOrder', $accountId),
                    'supplier_id' => $data['supplier_id'],
                    'account_user_id' => $accountUserId,
                    'warehouse_id' => $warehouseId,
                    'statut' => SupplierOrder::STATUS_PENDING,
                ]);
            }

            foreach ($data['items'] as $item) {
                $pvaId = (int) $item['pva_id'];
                $incomingPrice = isset($item['price']) ? (float) $item['price'] : 0.0;

                $catalogPrice = (float) (SupplierPva::where('supplier_id', $data['supplier_id'])
                    ->where('product_variation_attribute_id', $pvaId)
                    ->where('statut', 1)
                    ->value('price') ?? 0);

                if ($incomingPrice > 0 && $catalogPrice > 0 && abs($incomingPrice - $catalogPrice) >= 0.01) {
                    $warnings[] = [
                        'pva_id' => $pvaId,
                        'existing_price' => $catalogPrice,
                        'incoming_price' => $incomingPrice,
                        'source' => 'supplier_catalog',
                        'message' => "Price mismatch vs supplier catalog ({$catalogPrice} vs {$incomingPrice}) for variation #{$pvaId}.",
                    ];
                }

                $existingLine = SupplierOrderPva::where('supplier_order_id', $order->id)
                    ->where('product_variation_attribute_id', $pvaId)
                    ->whereNull('supplier_receipt_id')
                    ->whereNull('deleted_at')
                    ->first();

                if ($existingLine) {
                    $existingPrice = (float) $existingLine->price;
                    if ($incomingPrice > 0 && $existingPrice > 0 && abs($incomingPrice - $existingPrice) >= 0.01) {
                        $warnings[] = [
                            'pva_id' => $pvaId,
                            'existing_price' => $existingPrice,
                            'incoming_price' => $incomingPrice,
                            'source' => 'order_line',
                            'message' => "Price mismatch vs existing order line ({$existingPrice} vs {$incomingPrice}) for variation #{$pvaId}.",
                        ];
                    }

                    $existingLine->update([
                        'quantity' => (float) $existingLine->quantity + (float) $item['quantity'],
                        'price' => $incomingPrice > 0 ? $incomingPrice : $existingLine->price,
                    ]);
                } else {
                    SupplierOrderPva::create([
                        'supplier_order_id' => $order->id,
                        'supplier_receipt_id' => null,
                        'product_variation_attribute_id' => $pvaId,
                        'quantity' => $item['quantity'],
                        'received_quantity' => 0,
                        'cancelled_quantity' => 0,
                        'hors_commande_quantity' => 0,
                        'price' => $incomingPrice,
                        'sop_type_id' => 1,
                        'statut' => 1,
                        'account_user_id' => $accountUserId,
                    ]);
                }
            }

            return $order;
        });

        return response()->json([
            'status' => 'success',
            'data' => $order->load('supplier'),
            'merged' => $wasMerged,
            'warnings' => $warnings,
            'message' => 'Supplier order generated successfully',
        ]);
    }

    public function stockReconciliation(): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => $this->stock->reconciliation($this->accountId())]);
    }

    public function stockAdjust(Request $request): JsonResponse
    {
        $data = $request->validate([
            'warehouse_pva_id'     => ['required', 'integer'],
            'quantity'             => ['required', 'numeric'],
            'reason'               => ['required', 'string', 'min:3', 'max:255'],
            'force_negative_stock' => ['sometimes', 'boolean'],
            'override_reason'      => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $result = $this->stock->adjust(
            $this->accountId(),
            (int) $data['warehouse_pva_id'],
            (float) $data['quantity'],
            $data['reason'],
            getAccountUser()->id,
            [
                'force_negative_stock' => (bool) ($data['force_negative_stock'] ?? false),
                'override_reason'      => $data['override_reason'] ?? null,
                'account_user'         => getAccountUser(),
            ]
        );

        return response()->json(['status' => 'success', 'data' => $result]);
    }

    // endregion

    // region files

    public function export(): StreamedResponse
    {
        $accountId = $this->accountId();
        $filename = 'catalog-' . now()->format('Ymd-His') . '.csv';

        return response()->streamDownload(function () use ($accountId) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel reads accents correctly
            foreach ($this->files->export($accountId) as $row) {
                fputcsv($out, $row, CatalogImportExportService::DELIMITER);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Dry run by default; send commit=1 to write the changes. */
    public function import(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:5120', 'mimes:csv,txt']]);

        $result = $this->files->preview($this->accountId(), $request->file('file')->getRealPath());

        return $this->respond($request, $result);
    }

    public function bulkUpdate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids'                      => ['required', 'array', 'min:1', 'max:500'],
            'ids.*'                    => ['integer'],
            'fields'                   => ['required', 'array', 'min:1'],
            'fields.status'            => ['sometimes'],
            'fields.cost_price'        => ['sometimes'],
            'fields.low_stock_threshold' => ['sometimes'],
        ]);

        $result = $this->files->previewBulk($this->accountId(), $data['ids'], $data['fields']);

        return $this->respond($request, $result);
    }

    private function respond(Request $request, array $result): JsonResponse
    {
        $committed = false;
        $updated = 0;

        if ($request->boolean('commit')) {
            if ($result['errors'] !== []) {
                return response()->json(['status' => 'error', 'message' => 'Fix the errors before confirming.', 'data' => $result + ['committed' => false]], 422);
            }
            $updated = $this->files->apply($this->accountId(), $result['changes']);
            $committed = true;
        }

        return response()->json(['status' => 'success', 'data' => $result + ['committed' => $committed, 'updated_products' => $updated]]);
    }

    // endregion
}
