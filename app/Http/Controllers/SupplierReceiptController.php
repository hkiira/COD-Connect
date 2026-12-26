<?php

namespace App\Http\Controllers;

use App\Models\AccountUser;
use App\Models\Mouvement;
use App\Models\MouvementPva;
use App\Models\Product;
use App\Models\ProductVariationAttribute;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderPva;
use App\Models\SupplierPva;
use App\Models\SupplierPvaPriceHistory;
use App\Models\SupplierReceipt;
use App\Models\Warehouse;
use App\Services\SupplierProcurementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class SupplierReceiptController extends Controller
{
    private function findOwnedReceipt($id): ?SupplierReceipt
    {
        $accountId = (int) getAccountUser()->account_id;

        return SupplierReceipt::where('id', $id)
            ->whereHas('accountUser', fn ($q) => $q->where('account_id', $accountId))
            ->first();
    }

    public function index(Request $request)
    {
        $requestData = collect($request->query())->toArray();
        $searchIds = null;

        if (isset($requestData['suppliers']) && array_filter($requestData['suppliers'], fn ($value) => $value !== null)) {
            $supplierIds = array_values(array_filter($requestData['suppliers'], fn ($v) => $v !== null));
            $ids = SupplierReceipt::whereIn('supplier_id', $supplierIds)->pluck('id')->toArray();
            $searchIds = $searchIds === null ? $ids : array_values(array_intersect($searchIds, $ids));
        }

        if (isset($requestData['warehouses']) && array_filter($requestData['warehouses'], fn ($value) => $value !== null)) {
            $warehouseIds = array_values(array_filter($requestData['warehouses'], fn ($v) => $v !== null));
            $ids = SupplierReceipt::whereIn('warehouse_id', $warehouseIds)->pluck('id')->toArray();
            $searchIds = $searchIds === null ? $ids : array_values(array_intersect($searchIds, $ids));
        }

        if ($searchIds !== null) {
            $requestData['whereArray'] = ['column' => 'id', 'values' => $searchIds];
        }

        $associated = [];
        $filters = HelperFunctions::filterColumns($requestData, ['id', 'code']);
        $model = 'App\\Models\\SupplierReceipt';
        $requestData['inAccountUser'] = ['account_user_id', getAccountUser()->account_id];

        $datas = FilterController::searchs(new Request($requestData), $model, ['id', 'code'], false, $associated);

        $datas = $datas->map(function (SupplierReceipt $supplierReceipt) {
            $productData = $supplierReceipt->only(
                'id',
                'code',
                'supplier_id',
                'warehouse_id',
                'mouvement_id',
                'damaged_mouvement_id',
                'target_supplier_order_id',
                'created_at',
                'updated_at',
                'statut'
            );
            $productData['target_supplier_order_code'] = $supplierReceipt->targetSupplierOrder?->code;
            $productData['user'] = $supplierReceipt->accountUser && $supplierReceipt->accountUser->user ? [
                'id' => $supplierReceipt->accountUser->user->id,
                'firstname' => $supplierReceipt->accountUser->user->firstname,
                'lastname' => $supplierReceipt->accountUser->user->lastname,
                'images' => $supplierReceipt->accountUser->user->images,
            ] : null;

            $receiptLines = $supplierReceipt->supplierReceiptPvas()
                ->whereNull('supplier_order_id')
                ->with([
                    'productVariationAttribute.product.images',
                    'productVariationAttribute.variationAttribute.childVariationAttributes.attribute.typeAttribute',
                    'receiptAllocations.supplierOrder',
                ])
                ->get();

            $total = 0;
            $quantity = 0;
            $totalAllocated = 0;
            $totalHorsCommande = 0;
            $totalDamaged = 0.0;
            $totalShortage = 0.0;
            $totalOverage = 0.0;
            $priceDriftCount = 0;
            $hasReason = false;
            $ordersMap = [];

            $productData['supplier'] = $supplierReceipt->supplier;
            if ($productData['supplier']) {
                $productData['supplier']['images'] = $supplierReceipt->supplier->images ?? [];
            }
            $productData['warehouse'] = $supplierReceipt->warehouse;

            $productData['productVariations'] = $receiptLines->map(function (SupplierOrderPva $receiptLine) use (
                &$total,
                &$quantity,
                &$totalAllocated,
                &$totalHorsCommande,
                &$totalDamaged,
                &$totalShortage,
                &$totalOverage,
                &$priceDriftCount,
                &$hasReason,
                &$ordersMap,
                $supplierReceipt
            ) {
                $pva = $receiptLine->productVariationAttribute;
                $product = $pva ? $pva->product : null;
                $firstImage = $product && $product->images ? $product->images->sortByDesc('created_at')->first() : null;
                $imagePath = $firstImage ? ($firstImage->photo_dir . $firstImage->photo) : null;

                $lineQty = max(0, (float) $receiptLine->quantity);
                $damagedQty = max(0, (float) ($receiptLine->damaged_quantity ?? 0));
                $expectedQty = $receiptLine->expected_quantity !== null ? (float) $receiptLine->expected_quantity : null;
                $totalReceived = $lineQty + $damagedQty;
                $shortageQty = $expectedQty !== null ? max(0.0, $expectedQty - $totalReceived) : 0.0;
                $overageQty = $expectedQty !== null ? max(0.0, $totalReceived - $expectedQty) : 0.0;

                $poUnitPrice = $receiptLine->po_unit_price !== null ? (float) $receiptLine->po_unit_price : null;
                $priceVariancePct = $receiptLine->price_variance_pct !== null
                    ? (float) $receiptLine->price_variance_pct
                    : (($poUnitPrice !== null && $poUnitPrice > 0) ? round((((float) $receiptLine->price - $poUnitPrice) / $poUnitPrice) * 100, 2) : null);

                if ($priceVariancePct !== null && abs($priceVariancePct) > 5.0) {
                    $priceDriftCount++;
                }
                if (!empty($receiptLine->discrepancy_reason)) {
                    $hasReason = true;
                }

                $lineAllocations = [];
                $lineAllocatedSum = 0;

                foreach ($receiptLine->receiptAllocations as $alloc) {
                    $ord = $alloc->supplierOrder;
                    $allocQty = (int) $alloc->allocated_quantity;
                    $lineAllocatedSum += $allocQty;
                    if ($ord) {
                        $lineAllocations[] = [
                            'order_id' => $ord->id,
                            'order_code' => $ord->code,
                            'order_statut' => $ord->statut,
                            'allocated_quantity' => $allocQty,
                        ];
                        if (!isset($ordersMap[$ord->id])) {
                            $ordersMap[$ord->id] = [
                                'id' => $ord->id,
                                'code' => $ord->code,
                                'statut' => $ord->statut,
                                'allocated_quantity' => 0,
                            ];
                        }
                        $ordersMap[$ord->id]['allocated_quantity'] += $allocQty;
                    }
                }

                $isValidated = (int) $supplierReceipt->statut >= SupplierReceipt::STATUS_VALIDATED;
                $lineHorsCommande = $isValidated
                    ? max(0, (int) $lineQty - $lineAllocatedSum)
                    : 0;

                // SAFEGUARD 1: billable total excludes damaged quantity
                $total += $lineQty * (float) $receiptLine->price;
                $quantity += $lineQty;
                $totalAllocated += $lineAllocatedSum;
                $totalHorsCommande += $lineHorsCommande;
                $totalDamaged += $damagedQty;
                $totalShortage += $shortageQty;
                $totalOverage += $overageQty;

                $variations = ($pva && $pva->variationAttribute && $pva->variationAttribute->childVariationAttributes)
                    ? $pva->variationAttribute->childVariationAttributes->map(function ($childVariationAttribute) {
                        if ($childVariationAttribute->attribute && $childVariationAttribute->attribute->typeAttribute) {
                            return [
                                'id' => $childVariationAttribute->id,
                                'type' => $childVariationAttribute->attribute->typeAttribute->title,
                                'value' => $childVariationAttribute->attribute->title,
                            ];
                        }
                        return null;
                    })->filter()->values()
                    : [];

                return [
                    'id' => $pva ? $pva->id : $receiptLine->id,
                    'sop_id' => $receiptLine->id,
                    'product_id' => $product ? $product->id : null,
                    'product' => $product ? $product->reference : '',
                    'product_title' => $product ? $product->title : '',
                    'title' => $product ? $product->title : '',
                    'sku' => $product ? $product->reference : '',
                    'images' => $product && $product->images ? $product->images : [],
                    'image' => $imagePath,
                    'thumbnail_url' => $imagePath,
                    'quantity' => $lineQty,
                    'expected_quantity' => $expectedQty,
                    'damaged_quantity' => $damagedQty,
                    'shortage_quantity' => $shortageQty,
                    'overage_quantity' => $overageQty,
                    'discrepancy_reason' => $receiptLine->discrepancy_reason,
                    'discrepancy_note' => $receiptLine->discrepancy_note,
                    'po_unit_price' => $poUnitPrice,
                    'price_variance_pct' => $priceVariancePct,
                    'allocated_quantity' => $lineAllocatedSum,
                    'hors_commande_quantity' => $lineHorsCommande,
                    'price' => $receiptLine->price,
                    'variations' => $variations,
                    'allocations' => $lineAllocations,
                ];
            });

            $productData['total'] = $total;
            $productData['quantity'] = $quantity;
            $productData['allocated_quantity'] = $totalAllocated;
            $productData['hors_commande_quantity'] = $totalHorsCommande;
            $productData['orders'] = array_values($ordersMap);
            $productData['discrepancy_summary'] = [
                'has_discrepancy' => ($totalDamaged > 0 || $totalShortage > 0 || $totalOverage > 0 || $priceDriftCount > 0 || $hasReason),
                'total_damaged' => $totalDamaged,
                'total_shortage' => $totalShortage,
                'total_overage' => $totalOverage,
                'price_drift_count' => $priceDriftCount,
            ];

            return $productData;
        });

        return HelperFunctions::getPagination($datas, $filters['pagination']['per_page'], $filters['pagination']['current_page']);
    }

    public function generatePdf($id)
    {
        $supplierReceipt = SupplierReceipt::find($id);
        $orderPvas = SupplierOrderPva::where('supplier_receipt_id', $id)->whereNull('supplier_order_id')->get();
        $datas = [];
        $pickUpTotal = 0;
        foreach ($orderPvas as $orderPva) {
            $variations = $orderPva->productVariationAttribute->variationAttribute->childVariationAttributes->map(function ($childVa) {
                return $childVa->attribute->title;
            });
            if ($orderPva->productVariationAttribute->product->images->sortByDesc('created_at')->first()) {
                $datas['datas'][$orderPva->productVariationAttribute->product->id]['image'] =
                    $orderPva->productVariationAttribute->product->images->sortByDesc('created_at')->first()->photo_dir .
                    $orderPva->productVariationAttribute->product->images->sortByDesc('created_at')->first()->photo;
            }
            $datas['datas'][$orderPva->productVariationAttribute->product->id]['product'] = $orderPva->productVariationAttribute->product->title;
            $datas['datas'][$orderPva->productVariationAttribute->product->id]['pvas'][] = [
                'variation' => implode(', ', $variations->toArray()),
                'quantity' => $orderPva->quantity,
                'price' => $orderPva->price,
            ];
            $pickUpTotal += $orderPva->quantity * $orderPva->price;
        }
        $datas['total'] = $pickUpTotal;
        $datas['datas'] = collect($datas['datas'] ?? [])->values()->toArray();
        $datas['orderFor'] = $supplierReceipt->supplier->title;
        $datas['account'] = $supplierReceipt->supplier->account->name;
        $datas['code'] = $supplierReceipt->code;
        $datas['countOrders'] = $orderPvas->count();
        $html = view('pdf.supplierReceipt', $datas)->render();

        $mpdf = new \Mpdf\Mpdf([
            'mode' => 'utf-8',
            'orientation' => 'P',
            'margin_left' => 10,
            'margin_right' => 10,
            'margin_top' => 10,
            'margin_bottom' => 10,
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
        ]);

        $mpdf->WriteHTML($html);
        $pdfContent = $mpdf->Output('', 'S');

        return response()->json([
            'statut' => 1,
            'data' => base64_encode($pdfContent),
        ]);
    }

    /**
     * Return all open pending items across active SupplierOrders of a supplier
     * for 1-click import into a new Bon de Réception.
     */
    public function pendingItems(Request $request)
    {
        $supplierId = (int) $request->query('supplier_id', 0);
        $warehouseId = (int) $request->query('warehouse_id', 0);

        if ($supplierId <= 0) {
            return response()->json([
                'statut' => 1,
                'data' => [],
            ]);
        }

        $openLines = SupplierOrderPva::query()
            ->select('supplier_order_pva.*')
            ->join('supplier_orders as so', 'so.id', '=', 'supplier_order_pva.supplier_order_id')
            ->whereNull('so.deleted_at')
            ->whereNull('supplier_order_pva.deleted_at')
            ->whereNull('supplier_order_pva.supplier_receipt_id')
            ->where('so.supplier_id', $supplierId)
            ->whereIn('so.statut', [SupplierOrder::STATUS_PENDING, SupplierOrder::STATUS_PARTIAL])
            ->whereRaw('(supplier_order_pva.quantity - supplier_order_pva.received_quantity - supplier_order_pva.cancelled_quantity) > 0')
            ->orderByRaw('CASE WHEN ? > 0 AND so.warehouse_id = ? THEN 0 ELSE 1 END ASC', [$warehouseId, $warehouseId])
            ->orderBy('so.created_at', 'asc')
            ->orderBy('so.id', 'asc')
            ->with([
                'supplierOrder',
                'productVariationAttribute.product.images',
                'productVariationAttribute.variationAttribute.childVariationAttributes.attribute.typeAttribute',
            ])
            ->get();

        $grouped = [];

        foreach ($openLines as $line) {
            $pva = $line->productVariationAttribute;
            if (!$pva || !$pva->product) {
                continue;
            }
            $product = $pva->product;
            $pvaId = (int) $pva->id;
            $remaining = max(0, (int) $line->quantity - (int) $line->received_quantity - (int) $line->cancelled_quantity);

            if ($remaining <= 0) {
                continue;
            }

            if (!isset($grouped[$pvaId])) {
                $firstImage = $product->images ? $product->images->sortByDesc('created_at')->first() : null;
                $imagePath = $firstImage ? ($firstImage->photo_dir . $firstImage->photo) : null;

                $variations = ($pva->variationAttribute && $pva->variationAttribute->childVariationAttributes)
                    ? $pva->variationAttribute->childVariationAttributes->map(function ($childVariationAttribute) {
                        if ($childVariationAttribute->attribute && $childVariationAttribute->attribute->typeAttribute) {
                            return [
                                'id' => $childVariationAttribute->id,
                                'type' => $childVariationAttribute->attribute->typeAttribute->title,
                                'value' => $childVariationAttribute->attribute->title,
                            ];
                        }
                        return null;
                    })->filter()->values()->toArray()
                    : [];

                $variationTitle = collect($variations)
                    ->map(fn ($v) => !empty($v['type']) ? "{$v['type']}: {$v['value']}" : ($v['value'] ?? ''))
                    ->filter()
                    ->implode(' / ');

                $grouped[$pvaId] = [
                    'id' => $pvaId,
                    'parent_id' => $product->id,
                    'product_id' => $product->id,
                    'product_title' => $product->title,
                    'variation_title' => $variationTitle,
                    'sku' => $product->reference ?? '',
                    'thumbnail_url' => $imagePath,
                    'attributes' => $variations,
                    'variations' => $variations,
                    'quantity' => 0,
                    'pending_order_qty' => 0,
                    'price' => (float) $line->price,
                    'order_codes' => [],
                ];
            }

            $grouped[$pvaId]['quantity'] += $remaining;
            $grouped[$pvaId]['pending_order_qty'] += $remaining;
            if ($line->supplierOrder && !in_array($line->supplierOrder->code, $grouped[$pvaId]['order_codes'], true)) {
                $grouped[$pvaId]['order_codes'][] = $line->supplierOrder->code;
            }
        }

        return response()->json([
            'statut' => 1,
            'data' => array_values($grouped),
        ]);
    }

    /**
     * Supplier price intelligence & history per variation.
     * GET api/supplier_receipts/price-history
     */
    public function priceHistory(Request $request, SupplierProcurementService $procurementService)
    {
        $accountId = (int) getAccountUser()->account_id;
        $supplierId = (int) $request->query('supplier_id', 0);

        $supplierExists = $supplierId > 0 && Supplier::where('id', $supplierId)
            ->where('account_id', $accountId)
            ->exists();
        if (! $supplierExists) {
            return response()->json([
                'statut' => 0,
                'message' => 'Fournisseur introuvable pour ce compte.',
            ], 422);
        }

        $pvaIds = [];
        if ($request->filled('pva_id')) {
            $pvaIds[] = (int) $request->query('pva_id');
        }
        $rawPvaIds = $request->query('pva_ids');
        if (is_array($rawPvaIds)) {
            foreach ($rawPvaIds as $pid) {
                $pvaIds[] = (int) $pid;
            }
        } elseif (is_string($rawPvaIds) && trim($rawPvaIds) !== '') {
            foreach (explode(',', $rawPvaIds) as $pid) {
                $pvaIds[] = (int) trim($pid);
            }
        }
        $pvaIds = array_values(array_unique(array_filter($pvaIds, fn (int $id) => $id > 0)));

        $targetOrderId = $request->filled('supplier_order_id') ? (int) $request->query('supplier_order_id') : null;
        $map = $procurementService->getSupplierPriceHistory($accountId, $supplierId, $pvaIds, $targetOrderId);

        return response()->json([
            'statut' => 1,
            'data' => $map,
        ]);
    }

    public function create(Request $request, SupplierProcurementService $procurementService)
    {
        $requestData = collect($request->query())->toArray();
        $data = [];

        if (isset($requestData['products']['inactive'])) {
            $accountId = (int) getAccountUser()->account_id;
            $model = 'App\\Models\\Product';
            $supplierId = (int) ($requestData['products']['inactive']['supplier'] ?? 0);
            $searchQuery = trim((string) ($requestData['products']['inactive']['search'] ?? ''));

            // 1. All variations linked to this supplier via SupplierPva
            $supplierPvaMap = SupplierPva::where('supplier_id', $supplierId)
                ->pluck('price', 'product_variation_attribute_id')
                ->toArray();

            // 2. Open order quantities & prices for this supplier
            $openOrderRows = SupplierOrderPva::query()
                ->selectRaw('supplier_order_pva.product_variation_attribute_id as pva_id,
                    SUM(GREATEST(0, supplier_order_pva.quantity - supplier_order_pva.received_quantity - supplier_order_pva.cancelled_quantity)) as pending_qty,
                    MAX(supplier_order_pva.price) as latest_price')
                ->join('supplier_orders as so', 'so.id', '=', 'supplier_order_pva.supplier_order_id')
                ->whereNull('so.deleted_at')
                ->whereNull('supplier_order_pva.deleted_at')
                ->whereNull('supplier_order_pva.supplier_receipt_id')
                ->where('so.supplier_id', $supplierId)
                ->whereIn('so.statut', [SupplierOrder::STATUS_PENDING, SupplierOrder::STATUS_PARTIAL])
                ->groupBy('supplier_order_pva.product_variation_attribute_id')
                ->get()
                ->keyBy('pva_id');

            $supplierPvaIds = array_unique(array_merge(
                array_keys($supplierPvaMap),
                $openOrderRows->keys()->toArray()
            ));

            $productIds = ProductVariationAttribute::whereIn('id', $supplierPvaIds)->pluck('product_id')->unique()->toArray();

            $filters = HelperFunctions::filterColumns($requestData['products']['inactive'], ['id', 'code']);
            $requestData['products']['inactive']['inAccountUser'] = ['account_user_id', $accountId];

            // If searching, match products by title, reference, code, pva.code, or pva.barcode (allows Hors Commande & barcode scanning)
            if ($searchQuery !== '') {
                $like = '%' . $searchQuery . '%';
                $matchedIds = DB::table('products as p')
                    ->whereNull('p.deleted_at')
                    ->whereIn('p.id', fn ($q) => $q->select('product_id')->from('account_product')->where('account_id', $accountId))
                    ->where(function ($q) use ($like) {
                        $q->where('p.title', 'like', $like)
                            ->orWhere('p.reference', 'like', $like)
                            ->orWhere('p.code', 'like', $like)
                            ->orWhereExists(function ($sub) use ($like) {
                                $sub->select(DB::raw(1))
                                    ->from('product_variation_attribute as pva')
                                    ->whereColumn('pva.product_id', 'p.id')
                                    ->whereNull('pva.deleted_at')
                                    ->where(function ($v) use ($like) {
                                        $v->where('pva.code', 'like', $like)
                                            ->orWhere('pva.barcode', 'like', $like);
                                    });
                            });
                    })
                    ->pluck('p.id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $requestData['products']['inactive']['whereArray'] = ['column' => 'id', 'values' => $matchedIds];
                unset($requestData['products']['inactive']['search']);
            } elseif (!empty($productIds)) {
                $requestData['products']['inactive']['whereArray'] = ['column' => 'id', 'values' => $productIds];
            }

            $associated = [
                [
                    'model' => 'App\\Models\\ProductVariationAttribute',
                    'title' => 'productVariationAttributes.variationAttribute.childVariationAttributes.attribute.typeAttribute',
                    'search' => false,
                ],
                [
                    'model' => 'App\\Models\\ProductVariationAttribute',
                    'title' => 'productVariationAttributes.pvaPacks.childPvaPacks.ProductVariationAttribute.Product',
                    'search' => false,
                ],
            ];

            $rawProducts = FilterController::searchs(new Request($requestData['products']['inactive']), $model, ['id', 'title'], false, $associated);

            $allPvaIdsForIntel = $rawProducts
                ->flatMap(fn ($product) => $product->productVariationAttributes->pluck('id'))
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
            $priceIntelMap = $supplierId > 0
                ? $procurementService->getSupplierPriceHistory($accountId, $supplierId, $allPvaIdsForIntel)
                : [];

            $products = $rawProducts
                ->map(function ($product) use ($supplierPvaIds, $supplierPvaMap, $openOrderRows, $searchQuery, $priceIntelMap) {
                    $productData = $product->only('id', 'title', 'reference');
                    $productData['productType'] = $product->productType;
                    $productData['images'] = $product->images ? [$product->images->sortByDesc('created_at')->first()] : [];
                    $productData['productVariations'] = $product->productVariationAttributes->map(function ($productVariationAttribute) use (
                        $product,
                        $supplierPvaIds,
                        $supplierPvaMap,
                        $openOrderRows,
                        $searchQuery,
                        $priceIntelMap
                    ) {
                        if ($product->product_type_id == 1) {
                            $pvaId = (int) $productVariationAttribute->id;
                            $isSupplierPva = in_array($pvaId, $supplierPvaIds, true);

                            // Include variation if it belongs to supplier OR if user is searching (Hors Commande)
                            if ($isSupplierPva || $searchQuery !== '') {
                                $openInfo = $openOrderRows->get($pvaId);
                                $pendingQty = $openInfo ? (int) $openInfo->pending_qty : 0;
                                $price = $openInfo && (float) $openInfo->latest_price > 0
                                    ? (float) $openInfo->latest_price
                                    : (float) ($supplierPvaMap[$pvaId] ?? 0);
                                $intel = $priceIntelMap[$pvaId] ?? [];

                                $pvaData = [
                                    'id' => $pvaId,
                                    'pva_code' => $productVariationAttribute->code ?? '',
                                    'barcode' => $productVariationAttribute->barcode ?? '',
                                    'price' => $price,
                                    'catalog_price' => $intel['catalog_price'] ?? ($supplierPvaMap[$pvaId] ?? null),
                                    'last_receipt_price' => $intel['last_receipt_price'] ?? null,
                                    'pending_order_qty' => $pendingQty,
                                    'is_hors_catalogue' => !$isSupplierPva,
                                ];
                                $pvaData['variations'] = ($productVariationAttribute->variationAttribute && $productVariationAttribute->variationAttribute->childVariationAttributes)
                                    ? $productVariationAttribute->variationAttribute->childVariationAttributes->map(function ($childVariationAttribute) {
                                        if ($childVariationAttribute->attribute && $childVariationAttribute->attribute->typeAttribute) {
                                            return [
                                                'id' => $childVariationAttribute->id,
                                                'type' => $childVariationAttribute->attribute->typeAttribute->title,
                                                'value' => $childVariationAttribute->attribute->title,
                                            ];
                                        }
                                        return null;
                                    })->filter()->values()
                                    : [];

                                return $pvaData;
                            }
                        }
                        return null;
                    })->filter()->values();

                    return $productData;
                })
                ->filter(fn ($p) => count($p['productVariations'] ?? []) > 0)
                ->values();

            $data['products']['inactive'] = HelperFunctions::getPagination($products, $filters['pagination']['per_page'], $filters['pagination']['current_page']);
        }

        if (isset($requestData['warehouses']['inactive'])) {
            $model = 'App\\Models\\Warehouse';
            $requestData['warehouses']['inactive']['inAccount'] = ['account_id', getAccountUser()->account_id];
            $requestData['warehouses']['inactive']['where'] = ['column' => 'warehouse_type_id', 'value' => 1];
            $data['warehouses']['inactive'] = FilterController::searchs(new Request($requestData['warehouses']['inactive']), $model, ['id', 'title'], true);
        }

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }

    public function store(Request $requests, SupplierProcurementService $procurementService)
    {
        $payload = $requests->except('_method');
        $validator = Validator::make($payload, [
            '*.supplier_id' => [
                'required',
                function ($attribute, $value, $fail) {
                    $account_id = getAccountUser()->account_id;
                    $titleModel = Supplier::where(['id' => $value])->where('account_id', $account_id)->first();
                    if (!$titleModel) {
                        $fail('not exist');
                    }
                },
            ],
            '*.target_supplier_order_id' => [
                'nullable',
                'int',
                function ($attribute, $value, $fail) use ($payload) {
                    if (!$value) {
                        return;
                    }
                    $accountId = (int) getAccountUser()->account_id;
                    $index = explode('.', $attribute)[0] ?? null;
                    $supplierId = $index !== null ? ($payload[$index]['supplier_id'] ?? null) : null;
                    $order = SupplierOrder::where('id', $value)
                        ->whereHas('accountUser', fn ($q) => $q->where('account_id', $accountId))
                        ->when($supplierId, fn ($q) => $q->where('supplier_id', $supplierId))
                        ->first();
                    if (!$order) {
                        $fail('target supplier order not found for this supplier');
                    }
                },
            ],
            '*.productVariationAttributes.*.id' => [
                'required',
                'int',
                function ($attribute, $value, $fail) {
                    $account = getAccountUser()->account_id;
                    $pva = ProductVariationAttribute::where(['id' => $value, 'account_id' => $account])->first();
                    if (!$pva) {
                        $fail('not exist');
                    }
                },
            ],
            '*.warehouse_id' => [
                'required',
                'int',
                function ($attribute, $value, $fail) {
                    $account = getAccountUser()->account_id;
                    $warehouse = Warehouse::where(['id' => $value, 'account_id' => $account])->first();
                    if (!$warehouse) {
                        $fail('not exist');
                    }
                },
            ],
            '*.productVariationAttributes.*.quantity' => 'required|numeric|min:0',
            '*.productVariationAttributes.*.damaged_quantity' => 'nullable|numeric|min:0',
            '*.productVariationAttributes.*.expected_quantity' => 'nullable|numeric|min:0',
            '*.productVariationAttributes.*.discrepancy_reason' => 'nullable|string|max:64',
            '*.productVariationAttributes.*.discrepancy_note' => 'nullable|string|max:255',
            '*.productVariationAttributes.*.po_unit_price' => 'nullable|numeric|min:0',
            '*.productVariationAttributes.*.price' => 'numeric|min:0',
        ]);

        $validator->after(function ($v) use ($payload) {
            foreach ($payload as $i => $row) {
                if (!is_array($row) || empty($row['productVariationAttributes']) || !is_array($row['productVariationAttributes'])) {
                    continue;
                }
                foreach ($row['productVariationAttributes'] as $j => $line) {
                    $usable = (float) ($line['quantity'] ?? 0);
                    $damaged = (float) ($line['damaged_quantity'] ?? 0);
                    if (($usable + $damaged) < 1) {
                        $v->errors()->add("{$i}.productVariationAttributes.{$j}.quantity", 'La quantité utilisable + endommagée doit être au moins 1.');
                    }
                }
            }
        });

        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'data' => $validator->errors(),
            ]);
        }

        $allActivatedDrafts = [];
        $allPriceDriftWarnings = [];

        $supplierReceipts = collect($payload)->map(function ($request) use ($procurementService, &$allActivatedDrafts, &$allPriceDriftWarnings) {
            return DB::transaction(function () use ($request, $procurementService, &$allActivatedDrafts, &$allPriceDriftWarnings) {
                $accountUser = getAccountUser();
                $accountId = $accountUser->account_id;

                $shouldValidate = !empty($request['validate']) || (isset($request['statut']) && (int) $request['statut'] >= 1);

                $supplierReceipt = SupplierReceipt::create([
                    'code' => DefaultCodeController::getAccountCode('SupplierReceipt', $accountId),
                    'warehouse_id' => $request['warehouse_id'],
                    'supplier_id' => $request['supplier_id'],
                    'target_supplier_order_id' => !empty($request['target_supplier_order_id']) ? (int) $request['target_supplier_order_id'] : null,
                    'statut' => $shouldValidate ? SupplierReceipt::STATUS_VALIDATED : SupplierReceipt::STATUS_DRAFT,
                    'account_user_id' => $accountUser->id,
                ]);

                if (isset($request['productVariationAttributes'])) {
                    foreach ($request['productVariationAttributes'] as $pvaData) {
                        $pva = SupplierPva::firstOrCreate(
                            [
                                'supplier_id' => $supplierReceipt->supplier_id,
                                'product_variation_attribute_id' => $pvaData['id'],
                            ],
                            [
                                'price' => $pvaData['price'] ?? 0,
                                'statut' => 1,
                                'account_id' => $accountId,
                            ]
                        );

                        $linePrice = isset($pvaData['price']) ? (float) $pvaData['price'] : (float) $pva->price;
                        $poUnitPrice = isset($pvaData['po_unit_price']) && $pvaData['po_unit_price'] !== ''
                            ? (float) $pvaData['po_unit_price']
                            : null;
                        $priceVariancePct = ($poUnitPrice !== null && $poUnitPrice > 0)
                            ? round((($linePrice - $poUnitPrice) / $poUnitPrice) * 100, 2)
                            : null;

                        SupplierOrderPva::create([
                            'product_variation_attribute_id' => $pva->product_variation_attribute_id,
                            'supplier_order_id' => null,
                            'supplier_receipt_id' => $supplierReceipt->id,
                            'quantity' => (float) $pvaData['quantity'],
                            'expected_quantity' => isset($pvaData['expected_quantity']) && $pvaData['expected_quantity'] !== '' ? (float) $pvaData['expected_quantity'] : null,
                            'damaged_quantity' => isset($pvaData['damaged_quantity']) && $pvaData['damaged_quantity'] !== '' ? (float) $pvaData['damaged_quantity'] : 0,
                            'discrepancy_reason' => !empty($pvaData['discrepancy_reason']) ? (string) $pvaData['discrepancy_reason'] : null,
                            'discrepancy_note' => !empty($pvaData['discrepancy_note']) ? (string) $pvaData['discrepancy_note'] : null,
                            'po_unit_price' => $poUnitPrice,
                            'price_variance_pct' => $priceVariancePct,
                            'received_quantity' => 0,
                            'cancelled_quantity' => 0,
                            'hors_commande_quantity' => 0,
                            'price' => $linePrice,
                            'account_user_id' => $accountUser->id,
                            'sop_type_id' => 1,
                            'statut' => $shouldValidate ? 2 : 1,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                }

                $activated = [];
                $warnings = [];
                if ($shouldValidate) {
                    $validated = $procurementService->validateReceipt($supplierReceipt);
                    $activated = $validated->getAttribute('activated_draft_products') ?? [];
                    $warnings = $validated->getAttribute('price_drift_warnings') ?? [];
                    $allActivatedDrafts = array_merge($allActivatedDrafts, $activated);
                    $allPriceDriftWarnings = array_merge($allPriceDriftWarnings, $warnings);
                }

                $loaded = SupplierReceipt::with(['supplier', 'warehouse', 'targetSupplierOrder'])->find($supplierReceipt->id);
                if ($shouldValidate && $loaded) {
                    $loaded->setAttribute('activated_draft_products', $activated);
                    $loaded->setAttribute('price_drift_warnings', $warnings);
                }

                return $loaded;
            });
        });

        return response()->json([
            'statut' => 1,
            'data' => $supplierReceipts,
            'activated_draft_products' => $allActivatedDrafts,
            'price_drift_warnings' => $allPriceDriftWarnings,
        ]);
    }

    public function edit(Request $request, $id)
    {
        $requestData = collect($request->query())->toArray();
        $data = [];
        $supplierReceipt = SupplierReceipt::with(['warehouse', 'targetSupplierOrder', 'supplier.addresses.city', 'supplier.warehouses', 'supplier.phones.PhoneTypes'])->find($id);
        if (!$supplierReceipt) {
            return response()->json([
                'statut' => 0,
                'data' => 'not exist',
            ]);
        }

        if (isset($requestData['supplierReceiptInfo'])) {
            $data['supplierReceiptInfo']['data'] = $supplierReceipt;
            $data['supplierReceiptInfo']['data']['target_supplier_order_code'] = $supplierReceipt->targetSupplierOrder?->code;
            $data['supplierReceiptInfo']['data']['principalImage'] = $supplierReceipt->supplier ? $supplierReceipt->supplier->images : [];
        }

        if (isset($requestData['products']['active'])) {
            $filters = HelperFunctions::filterColumns($requestData['products']['active'], ['title', 'addresse', 'phone', 'products']);
            $receiptLines = SupplierOrderPva::where('supplier_receipt_id', $supplierReceipt->id)
                ->whereNull('supplier_order_id')
                ->with([
                    'productVariationAttribute.product.images',
                    'productVariationAttribute.product.productType',
                    'productVariationAttribute.variationAttribute.childVariationAttributes.attribute.typeAttribute',
                    'receiptAllocations.supplierOrder',
                ])
                ->get();

            $pvas = [];
            $products = [];
            $totalBillable = 0.0;
            $totalDamaged = 0.0;
            $totalShortage = 0.0;
            $totalOverage = 0.0;
            $priceDriftCount = 0;
            $hasReason = false;

            foreach ($receiptLines as $line) {
                $pva = $line->productVariationAttribute;
                if (!$pva || !$pva->product) {
                    continue;
                }
                $product = $pva->product;
                $variations = ($pva->variationAttribute && $pva->variationAttribute->childVariationAttributes)
                    ? $pva->variationAttribute->childVariationAttributes->map(function ($childVariationAttribute) {
                        if ($childVariationAttribute->attribute && $childVariationAttribute->attribute->typeAttribute) {
                            return [
                                'id' => $childVariationAttribute->id,
                                'type' => $childVariationAttribute->attribute->typeAttribute->title,
                                'value' => $childVariationAttribute->attribute->title,
                            ];
                        }
                        return null;
                    })->filter()->values()
                    : [];

                $allocations = $line->receiptAllocations->map(fn ($a) => [
                    'order_id' => $a->supplier_order_id,
                    'order_code' => $a->supplierOrder?->code,
                    'allocated_quantity' => (int) $a->allocated_quantity,
                ])->values()->toArray();

                $usableQty = max(0.0, (float) $line->quantity);
                $damagedQty = max(0.0, (float) ($line->damaged_quantity ?? 0));
                $expectedQty = $line->expected_quantity !== null ? (float) $line->expected_quantity : null;
                $totalReceived = $usableQty + $damagedQty;
                $shortageQty = $expectedQty !== null ? max(0.0, $expectedQty - $totalReceived) : 0.0;
                $overageQty = $expectedQty !== null ? max(0.0, $totalReceived - $expectedQty) : 0.0;

                $poUnitPrice = $line->po_unit_price !== null ? (float) $line->po_unit_price : null;
                $priceVariancePct = $line->price_variance_pct !== null
                    ? (float) $line->price_variance_pct
                    : (($poUnitPrice !== null && $poUnitPrice > 0) ? round((((float) $line->price - $poUnitPrice) / $poUnitPrice) * 100, 2) : null);

                // SAFEGUARD 1: billable total excludes damaged units
                $totalBillable += $usableQty * (float) $line->price;
                $totalDamaged += $damagedQty;
                $totalShortage += $shortageQty;
                $totalOverage += $overageQty;
                if ($priceVariancePct !== null && abs($priceVariancePct) > 5.0) {
                    $priceDriftCount++;
                }
                if (!empty($line->discrepancy_reason)) {
                    $hasReason = true;
                }

                $pvas[$product->id][] = [
                    'id' => $pva->id,
                    'price' => $line->price,
                    'quantity' => $usableQty,
                    'expected_quantity' => $expectedQty,
                    'damaged_quantity' => $damagedQty,
                    'shortage_quantity' => $shortageQty,
                    'overage_quantity' => $overageQty,
                    'discrepancy_reason' => $line->discrepancy_reason,
                    'discrepancy_note' => $line->discrepancy_note,
                    'po_unit_price' => $poUnitPrice,
                    'price_variance_pct' => $priceVariancePct,
                    'hors_commande_quantity' => (int) $line->hors_commande_quantity,
                    'allocations' => $allocations,
                    'variations' => $variations,
                ];

                $products[$product->id] = [
                    'id' => $product->id,
                    'title' => $product->title,
                    'reference' => $product->reference,
                    'created_at' => $product->created_at,
                    'statut' => $product->statut,
                    'images' => $product->images,
                    'productType' => $product->productType,
                    'productVariations' => $pvas[$product->id],
                ];
            }

            if (isset($data['supplierReceiptInfo']['data'])) {
                $data['supplierReceiptInfo']['data']['total'] = $totalBillable;
                $data['supplierReceiptInfo']['data']['discrepancy_summary'] = [
                    'has_discrepancy' => ($totalDamaged > 0 || $totalShortage > 0 || $totalOverage > 0 || $priceDriftCount > 0 || $hasReason),
                    'total_damaged' => $totalDamaged,
                    'total_shortage' => $totalShortage,
                    'total_overage' => $totalOverage,
                    'price_drift_count' => $priceDriftCount,
                ];
            }

            $data['products']['active'] = HelperFunctions::getPagination(collect($products), $filters['pagination']['per_page'], $filters['pagination']['current_page']);
        }

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }

    public function update(Request $requests, SupplierProcurementService $procurementService)
    {
        $payload = $requests->except('_method');
        $validator = Validator::make($payload, [
            '*.id' => [
                'required',
                function ($attribute, $value, $fail) {
                    $account_id = getAccountUser()->account_id;
                    $accountUsers = AccountUser::where(['account_id' => $account_id, 'statut' => 1])->pluck('id')->toArray();
                    $titleModel = SupplierReceipt::where(['id' => $value])->whereIn('account_user_id', $accountUsers)->first();
                    if (!$titleModel) {
                        $fail('not exist');
                    }
                },
            ],
            '*.supplier_id' => [
                'required',
                function ($attribute, $value, $fail) {
                    $account_id = getAccountUser()->account_id;
                    $titleModel = Supplier::where(['id' => $value])->where('account_id', $account_id)->first();
                    if (!$titleModel) {
                        $fail('not exist');
                    }
                },
            ],
            '*.target_supplier_order_id' => [
                'nullable',
                'int',
                function ($attribute, $value, $fail) use ($payload) {
                    if (!$value) {
                        return;
                    }
                    $accountId = (int) getAccountUser()->account_id;
                    $index = explode('.', $attribute)[0] ?? null;
                    $supplierId = $index !== null ? ($payload[$index]['supplier_id'] ?? null) : null;
                    $order = SupplierOrder::where('id', $value)
                        ->whereHas('accountUser', fn ($q) => $q->where('account_id', $accountId))
                        ->when($supplierId, fn ($q) => $q->where('supplier_id', $supplierId))
                        ->first();
                    if (!$order) {
                        $fail('target supplier order not found for this supplier');
                    }
                },
            ],
            '*.warehouse_id' => [
                'required',
                'int',
                function ($attribute, $value, $fail) {
                    $account = getAccountUser()->account_id;
                    $warehouse = Warehouse::where(['id' => $value, 'account_id' => $account])->first();
                    if (!$warehouse) {
                        $fail('not exist');
                    }
                },
            ],
            '*.productVariationAttributes.*.id' => [
                'required',
                'int',
                function ($attribute, $value, $fail) {
                    $account = getAccountUser()->account_id;
                    $pva = ProductVariationAttribute::where(['id' => $value, 'account_id' => $account])->first();
                    if (!$pva) {
                        $fail('not exist');
                    }
                },
            ],
            '*.productVariationAttributes.*.quantity' => 'required|numeric|min:0',
            '*.productVariationAttributes.*.damaged_quantity' => 'nullable|numeric|min:0',
            '*.productVariationAttributes.*.expected_quantity' => 'nullable|numeric|min:0',
            '*.productVariationAttributes.*.discrepancy_reason' => 'nullable|string|max:64',
            '*.productVariationAttributes.*.discrepancy_note' => 'nullable|string|max:255',
            '*.productVariationAttributes.*.po_unit_price' => 'nullable|numeric|min:0',
            '*.productVariationAttributes.*.price' => 'numeric|min:0',
        ]);

        $validator->after(function ($v) use ($payload) {
            foreach ($payload as $i => $row) {
                if (!is_array($row) || empty($row['productVariationAttributes']) || !is_array($row['productVariationAttributes'])) {
                    continue;
                }
                foreach ($row['productVariationAttributes'] as $j => $line) {
                    $usable = (float) ($line['quantity'] ?? 0);
                    $damaged = (float) ($line['damaged_quantity'] ?? 0);
                    if (($usable + $damaged) < 1) {
                        $v->errors()->add("{$i}.productVariationAttributes.{$j}.quantity", 'La quantité utilisable + endommagée doit être au moins 1.');
                    }
                }
            }
        });

        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'data' => $validator->errors(),
            ]);
        }

        $allActivatedDrafts = [];
        $allPriceDriftWarnings = [];

        $supplierReceipts = collect($payload)->map(function ($request) use ($procurementService, &$allActivatedDrafts, &$allPriceDriftWarnings) {
            return DB::transaction(function () use ($request, $procurementService, &$allActivatedDrafts, &$allPriceDriftWarnings) {
                $supplierReceipt = SupplierReceipt::find($request['id']);
                $accountUser = getAccountUser();
                $accountId = $accountUser->account_id;

                // 1. If the receipt was previously validated, deallocate FIFO & roll back stock first
                if ((int) $supplierReceipt->statut >= SupplierReceipt::STATUS_VALIDATED) {
                    $procurementService->unvalidateReceipt($supplierReceipt, [
                        'force_negative_stock' => !empty($request['force_negative_stock']),
                        'override_reason' => $request['override_reason'] ?? null,
                        'account_user' => $accountUser,
                    ]);
                    $supplierReceipt = $supplierReceipt->fresh();
                }

                $shouldValidate = !empty($request['validate']) || (isset($request['statut']) && (int) $request['statut'] >= 1);

                $updatePayload = [
                    'warehouse_id' => $request['warehouse_id'],
                    'supplier_id' => $request['supplier_id'],
                    'statut' => $shouldValidate ? SupplierReceipt::STATUS_VALIDATED : SupplierReceipt::STATUS_DRAFT,
                ];
                if (array_key_exists('target_supplier_order_id', $request)) {
                    $updatePayload['target_supplier_order_id'] = !empty($request['target_supplier_order_id'])
                        ? (int) $request['target_supplier_order_id']
                        : null;
                }
                $supplierReceipt->update($updatePayload);

                if (isset($request['productVariationAttributes'])) {
                    $existingReceiptLines = SupplierOrderPva::where('supplier_receipt_id', $supplierReceipt->id)
                        ->whereNull('supplier_order_id')
                        ->get();

                    $incomingIds = collect($request['productVariationAttributes'])->pluck('id')->map(fn ($id) => (int) $id)->toArray();

                    foreach ($existingReceiptLines as $existingLine) {
                        if (!in_array((int) $existingLine->product_variation_attribute_id, $incomingIds, true)) {
                            $existingLine->delete();
                        }
                    }

                    foreach ($request['productVariationAttributes'] as $pvaData) {
                        $isExist = SupplierOrderPva::where([
                            'product_variation_attribute_id' => $pvaData['id'],
                            'supplier_receipt_id' => $supplierReceipt->id,
                        ])->whereNull('supplier_order_id')->first();

                        $linePrice = isset($pvaData['price'])
                            ? (float) $pvaData['price']
                            : ($isExist ? (float) $isExist->price : 0.0);
                        $poUnitPrice = array_key_exists('po_unit_price', $pvaData)
                            ? ($pvaData['po_unit_price'] !== null && $pvaData['po_unit_price'] !== '' ? (float) $pvaData['po_unit_price'] : null)
                            : ($isExist && $isExist->po_unit_price !== null ? (float) $isExist->po_unit_price : null);
                        $priceVariancePct = ($poUnitPrice !== null && $poUnitPrice > 0)
                            ? round((($linePrice - $poUnitPrice) / $poUnitPrice) * 100, 2)
                            : null;

                        if ($isExist) {
                            $isExist->update([
                                'quantity' => isset($pvaData['quantity']) ? (float) $pvaData['quantity'] : $isExist->quantity,
                                'expected_quantity' => array_key_exists('expected_quantity', $pvaData)
                                    ? ($pvaData['expected_quantity'] !== null && $pvaData['expected_quantity'] !== '' ? (float) $pvaData['expected_quantity'] : null)
                                    : $isExist->expected_quantity,
                                'damaged_quantity' => array_key_exists('damaged_quantity', $pvaData)
                                    ? ($pvaData['damaged_quantity'] !== null && $pvaData['damaged_quantity'] !== '' ? (float) $pvaData['damaged_quantity'] : 0)
                                    : $isExist->damaged_quantity,
                                'discrepancy_reason' => array_key_exists('discrepancy_reason', $pvaData)
                                    ? (!empty($pvaData['discrepancy_reason']) ? (string) $pvaData['discrepancy_reason'] : null)
                                    : $isExist->discrepancy_reason,
                                'discrepancy_note' => array_key_exists('discrepancy_note', $pvaData)
                                    ? (!empty($pvaData['discrepancy_note']) ? (string) $pvaData['discrepancy_note'] : null)
                                    : $isExist->discrepancy_note,
                                'po_unit_price' => $poUnitPrice,
                                'price_variance_pct' => $priceVariancePct,
                                'price' => $linePrice,
                                'hors_commande_quantity' => 0,
                                'statut' => $shouldValidate ? 2 : 1,
                            ]);
                        } else {
                            $pva = SupplierPva::firstOrCreate(
                                [
                                    'supplier_id' => $supplierReceipt->supplier_id,
                                    'product_variation_attribute_id' => $pvaData['id'],
                                ],
                                [
                                    'price' => $linePrice,
                                    'statut' => 1,
                                    'account_id' => $accountId,
                                ]
                            );

                            $effectivePrice = isset($pvaData['price']) ? (float) $pvaData['price'] : (float) $pva->price;
                            $effectiveVariance = ($poUnitPrice !== null && $poUnitPrice > 0)
                                ? round((($effectivePrice - $poUnitPrice) / $poUnitPrice) * 100, 2)
                                : null;

                            SupplierOrderPva::create([
                                'product_variation_attribute_id' => $pva->product_variation_attribute_id,
                                'supplier_order_id' => null,
                                'supplier_receipt_id' => $supplierReceipt->id,
                                'quantity' => (float) $pvaData['quantity'],
                                'expected_quantity' => isset($pvaData['expected_quantity']) && $pvaData['expected_quantity'] !== '' ? (float) $pvaData['expected_quantity'] : null,
                                'damaged_quantity' => isset($pvaData['damaged_quantity']) && $pvaData['damaged_quantity'] !== '' ? (float) $pvaData['damaged_quantity'] : 0,
                                'discrepancy_reason' => !empty($pvaData['discrepancy_reason']) ? (string) $pvaData['discrepancy_reason'] : null,
                                'discrepancy_note' => !empty($pvaData['discrepancy_note']) ? (string) $pvaData['discrepancy_note'] : null,
                                'po_unit_price' => $poUnitPrice,
                                'price_variance_pct' => $effectiveVariance,
                                'received_quantity' => 0,
                                'cancelled_quantity' => 0,
                                'hors_commande_quantity' => 0,
                                'price' => $effectivePrice,
                                'account_user_id' => $accountUser->id,
                                'sop_type_id' => 1,
                                'statut' => $shouldValidate ? 2 : 1,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                        }
                    }
                }

                // 2. If target status is Validated, apply stock + FIFO allocation + WAC
                $activated = [];
                $warnings = [];
                if ($shouldValidate) {
                    $validated = $procurementService->validateReceipt($supplierReceipt->fresh());
                    $activated = $validated->getAttribute('activated_draft_products') ?? [];
                    $warnings = $validated->getAttribute('price_drift_warnings') ?? [];
                    $allActivatedDrafts = array_merge($allActivatedDrafts, $activated);
                    $allPriceDriftWarnings = array_merge($allPriceDriftWarnings, $warnings);
                }

                $loaded = SupplierReceipt::with(['supplier', 'warehouse', 'targetSupplierOrder'])->find($supplierReceipt->id);
                if ($shouldValidate && $loaded) {
                    $loaded->setAttribute('activated_draft_products', $activated);
                    $loaded->setAttribute('price_drift_warnings', $warnings);
                }

                return $loaded;
            });
        });

        return response()->json([
            'statut' => 1,
            'data' => $supplierReceipts,
            'activated_draft_products' => $allActivatedDrafts,
            'price_drift_warnings' => $allPriceDriftWarnings,
        ]);
    }

    /**
     * Validate a draft SupplierReceipt (POST api/supplier_receipts/{id}/validate)
     */
    public function validateReceiptAction($id, SupplierProcurementService $procurementService)
    {
        $supplierReceipt = $this->findOwnedReceipt($id);
        if (! $supplierReceipt) {
            return response()->json([
                'statut' => 0,
                'message' => 'Bon de réception introuvable',
            ], 404);
        }

        $updated = $procurementService->validateReceipt($supplierReceipt);
        $activatedDraftProducts = $updated->getAttribute('activated_draft_products') ?? [];
        $priceDriftWarnings = $updated->getAttribute('price_drift_warnings') ?? [];

        return response()->json([
            'statut' => 1,
            'data' => $updated,
            'activated_draft_products' => $activatedDraftProducts,
            'price_drift_warnings' => $priceDriftWarnings,
            'message' => 'Bon de réception validé : stock et commandes fournisseurs mis à jour',
        ]);
    }

    /**
     * Unvalidate (Dévalider) a validated SupplierReceipt back to Draft (POST api/supplier_receipts/{id}/unvalidate)
     */
    public function unvalidateReceiptAction(Request $request, $id, SupplierProcurementService $procurementService)
    {
        $supplierReceipt = $this->findOwnedReceipt($id);
        if (! $supplierReceipt) {
            return response()->json([
                'statut' => 0,
                'message' => 'Bon de réception introuvable',
            ], 404);
        }

        $updated = $procurementService->unvalidateReceipt($supplierReceipt, [
            'force_negative_stock' => $request->boolean('force_negative_stock'),
            'override_reason' => $request->input('override_reason'),
            'account_user' => getAccountUser(),
        ]);

        return response()->json([
            'statut' => 1,
            'data' => $updated,
            'message' => 'Validation annulée : stock et commandes fournisseurs rétablis',
        ]);
    }

    public static function syncStockForReceipt(SupplierReceipt $supplierReceipt, array $incomingLines = [], ?int $targetRayonWarehouseId = null)
    {
        app(SupplierProcurementService::class)->syncStockForReceipt($supplierReceipt);
    }

    public function destroy(Request $request, $id, SupplierProcurementService $procurementService)
    {
        $supplierReceipt = $this->findOwnedReceipt($id);
        if (! $supplierReceipt) {
            return response()->json([
                'statut' => 0,
                'message' => 'Bon de réception introuvable',
            ], 404);
        }

        DB::transaction(function () use ($request, $supplierReceipt, $procurementService) {
            // SAFEGUARD 2: Unvalidate if validated (letting StockGuard InsufficientStockException propagate)
            if ((int) $supplierReceipt->statut >= SupplierReceipt::STATUS_VALIDATED) {
                $procurementService->unvalidateReceipt($supplierReceipt, [
                    'force_negative_stock' => $request->boolean('force_negative_stock'),
                    'override_reason' => $request->input('override_reason'),
                    'account_user' => getAccountUser(),
                ]);
            }

            // Ensure receipt-scoped price history is removed
            SupplierPvaPriceHistory::where('source_type', 'receipt_validation')
                ->where('source_id', $supplierReceipt->id)
                ->delete();

            // Cleanly deactivate/delete any remaining sellable & quarantine movements
            $movementIds = array_values(array_unique(array_filter([
                $supplierReceipt->mouvement_id ? (int) $supplierReceipt->mouvement_id : null,
                $supplierReceipt->damaged_mouvement_id ? (int) $supplierReceipt->damaged_mouvement_id : null,
            ])));
            if ($movementIds !== []) {
                Mouvement::whereIn('id', $movementIds)->update(['statut' => 0]);
                MouvementPva::whereIn('mouvement_id', $movementIds)->delete();
            }

            $supplierReceipt->delete();
        });

        return response()->json([
            'statut' => 1,
            'data' => $supplierReceipt,
        ]);
    }
}
