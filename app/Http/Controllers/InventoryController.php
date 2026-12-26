<?php

namespace App\Http\Controllers;

use App\Models\AccountUser;
use App\Models\Inventory;
use App\Models\InventoryPva;
use App\Models\Warehouse;
use App\Models\WarehousePva;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class InventoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $accountId = (int) getAccountUser()->account_id;
        $accountUserIds = AccountUser::where('account_id', $accountId)->pluck('id')->all();
        $accountWarehouseIds = Warehouse::where('account_id', $accountId)->pluck('id')->all();

        $query = Inventory::with([
            'warehouse:id,title',
            'inventoryType:id,title',
            'accountUser.user',
            'inventoryPvas.productVariationAttribute.product:id,title,reference',
        ])->where(function ($q) use ($accountUserIds, $accountWarehouseIds) {
            if ($accountUserIds !== []) {
                $q->whereIn('account_user_id', $accountUserIds);
            }
            if ($accountWarehouseIds !== []) {
                $q->orWhereIn('warehouse_id', $accountWarehouseIds);
            }
        });

        if ($request->filled('warehouse_id')) {
            $query->where('warehouse_id', (int) $request->query('warehouse_id'));
        }

        if ($request->filled('search')) {
            $s = trim((string) $request->query('search'));
            if ($s !== '') {
                $query->where('code', 'LIKE', "%{$s}%");
            }
        }

        $perPage = max(1, min(100, (int) $request->query('per_page', 20)));
        $page = max(1, (int) $request->query('page', 1));
        $total = (clone $query)->count();

        $items = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get()
            ->map(function (Inventory $inventory) {
                $user = $inventory->accountUser?->user;
                $totalQty = (float) $inventory->inventoryPvas->sum('quantity');

                return [
                    'id' => (int) $inventory->id,
                    'code' => $inventory->code,
                    'statut' => (int) $inventory->statut,
                    'created_at' => $inventory->created_at?->toISOString(),
                    'mouvement_id' => $inventory->mouvement_id ? (int) $inventory->mouvement_id : null,
                    'inventory_type' => $inventory->inventoryType?->only(['id', 'title']),
                    'warehouse' => $inventory->warehouse?->only(['id', 'title']),
                    'user' => $user ? [
                        'id' => (int) $user->id,
                        'firstname' => $user->firstname,
                        'lastname' => $user->lastname,
                    ] : null,
                    'lines_count' => $inventory->inventoryPvas->count(),
                    'total_quantity' => round($totalQty, 2),
                ];
            })
            ->values();

        return response()->json([
            'statut' => 1,
            'data' => $items,
            'meta' => [
                'total' => $total,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ]);
    }

    public function show($id): JsonResponse
    {
        $accountId = (int) getAccountUser()->account_id;
        $accountWarehouseIds = Warehouse::where('account_id', $accountId)->pluck('id')->all();

        $inventory = Inventory::with([
            'warehouse:id,title',
            'inventoryType:id,title',
            'accountUser.user',
            'inventoryPvas.productVariationAttribute.product:id,title,reference',
        ])
            ->where('id', (int) $id)
            ->whereIn('warehouse_id', $accountWarehouseIds)
            ->first();

        if (!$inventory) {
            return response()->json([
                'statut' => 0,
                'message' => 'Inventaire introuvable pour ce compte.',
            ], 404);
        }

        return response()->json([
            'statut' => 1,
            'data' => [
                'id' => (int) $inventory->id,
                'code' => $inventory->code,
                'statut' => (int) $inventory->statut,
                'warehouse' => $inventory->warehouse?->only(['id', 'title']),
                'inventory_type' => $inventory->inventoryType?->only(['id', 'title']),
                'mouvement_id' => $inventory->mouvement_id ? (int) $inventory->mouvement_id : null,
                'created_at' => $inventory->created_at?->toISOString(),
                'lines' => $inventory->inventoryPvas->map(fn (InventoryPva $line) => [
                    'id' => (int) $line->id,
                    'pva_id' => (int) $line->product_variation_attribute_id,
                    'product_title' => $line->productVariationAttribute?->product?->title,
                    'product_reference' => $line->productVariationAttribute?->product?->reference,
                    'quantity' => (float) $line->quantity,
                ])->values(),
            ],
        ]);
    }

    public static function store(Request $requests)
    {
        $accountUser = getAccountUser();
        $accountId = (int) $accountUser->account_id;

        $validator = Validator::make($requests->except('_method'), [
            '*.warehouse_id' => [
                'required',
                'int',
                function ($attribute, $value, $fail) use ($accountId) {
                    if (!Warehouse::where(['id' => $value, 'account_id' => $accountId])->exists()) {
                        $fail('not exist');
                    }
                },
            ],
            '*.productVariationAttributes.*' => ['required', 'int'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'data' => $validator->errors(),
            ], 422);
        }

        $inventories = collect($requests->except('_method'))->map(function ($request) use ($accountUser, $accountId) {
            $request['account_user_id'] = $accountUser->id;
            $request['code'] = DefaultCodeController::getAccountCode('Inventory', $accountId)
                ?? ('INV-' . $accountId . '-' . now()->format('YmdHis') . '-' . strtoupper(substr(uniqid(), -4)));
            $inventoryData = collect($request)->only('code', 'inventory_type_id', 'warehouse_id', 'mouvement_id', 'statut', 'account_user_id');
            $inventory = Inventory::create($inventoryData->all());

            if (!empty($request['productVariationAttributes']) && is_array($request['productVariationAttributes'])) {
                foreach ($request['productVariationAttributes'] as $pvaId) {
                    $warehousePva = WarehousePva::where([
                        'product_variation_attribute_id' => (int) $pvaId,
                        'warehouse_id' => (int) $inventory->warehouse_id,
                    ])->first();

                    InventoryPva::create([
                        'product_variation_attribute_id' => (int) $pvaId,
                        'inventory_id' => $inventory->id,
                        'quantity' => $warehousePva ? (float) $warehousePva->quantity : 0,
                        'statut' => 1,
                        'account_user_id' => $accountUser->id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            return Inventory::with('inventoryPvas')->find($inventory->id);
        });

        return response()->json([
            'statut' => 1,
            'data' => $inventories,
        ]);
    }
}
