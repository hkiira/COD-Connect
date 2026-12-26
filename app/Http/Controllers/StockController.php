<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Product;
use App\Models\AccountUser;
use App\Http\Resources\ProductInventoryResource;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Services\AccessPermissionService;
use App\Services\InventorySettingsService;

class StockController extends Controller
{
    public function index(Request $request)
    {
        $query = Product::with([
            'accountProducts.taxonomies',
            'images',
            'productVariationAttributes.variationAttribute.childVariationAttributes.attribute.typeAttribute',
            'productVariationAttributes.activeWarehouses',
            'productVariationAttributes.orderPvas.order.orderStatus',
            'productVariationAttributes.supplierOrderPvas.supplierOrder'
        ]);

        // When authenticated, scope to the caller's account only.
        // This prevents cross-account data exposure and enables
        // account-specific pricing / stock data in the response.
        if (Auth::check()) {
            $actor = getAccountUser();
            $access = app(AccessPermissionService::class);
            $accountUserIds = $access->accountUserIdsFor($actor, 'inventory');
            $query->whereIn('account_user_id', $accountUserIds)->where('statut', 1);
            $scope = $access->scopeFor($actor, 'inventory');
            if ($scope['scope_type'] === 'warehouses') {
                $warehouseIds = $access->warehouseIdsFor($actor, 'inventory');
                $query->whereHas('productVariationAttributes.activeWarehouses', fn ($warehouseQuery) => $warehouseQuery->whereIn('warehouses.id', $warehouseIds));
            }
        }

        // Search Filter
        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('title', 'LIKE', "%{$search}%")
                  ->orWhere('code', 'LIKE', "%{$search}%")
                  ->orWhere('reference', 'LIKE', "%{$search}%");
            });
        }

        // Status Filter
        if ($request->filled('status') && $request->input('status') !== 'All') {
            $status = $request->input('status');
            $accountId = Auth::check() ? (int) getAccountUser()->account_id : 0;
            $defaultThreshold = $accountId > 0
                ? app(InventorySettingsService::class)->forAccount($accountId)['default_low_stock_threshold']
                : (int) config('inventory.default_low_stock_threshold', 10);

            $query->whereHas('productVariationAttributes', function ($q) use ($status, $defaultThreshold) {
                $sumSql = '(SELECT COALESCE(SUM(quantity), 0) FROM warehouse_pva WHERE warehouse_pva.product_variation_attribute_id = product_variation_attribute.id AND warehouse_pva.statut = 1)';
                $thresholdSql = 'COALESCE(NULLIF(product_variation_attribute.low_stock_threshold, 0), NULLIF(products.low_stock_threshold, 0), ?)';

                if ($status === 'Negative Stock') {
                    $q->whereRaw("{$sumSql} < 0");
                } elseif ($status === 'Out of Stock') {
                    $q->whereRaw("{$sumSql} <= 0");
                } elseif ($status === 'Low Stock') {
                    $q->whereRaw("{$sumSql} > 0 AND {$sumSql} <= {$thresholdSql}", [$defaultThreshold]);
                } elseif ($status === 'In Stock') {
                    $q->whereRaw("{$sumSql} > {$thresholdSql}", [$defaultThreshold]);
                }
            });
        }

        $products = $query->paginate(15);

        return ProductInventoryResource::collection($products);
    }
}
