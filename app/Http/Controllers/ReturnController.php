<?php


namespace App\Http\Controllers;

use App\Models\Mouvement;
use App\Models\MouvementPva;
use App\Models\WarehousePva;
use Illuminate\Http\Request;
use App\Models\AccountUser;
use App\Models\Account;
use App\Models\Warehouse;
use App\Models\User;
use App\Models\Shipment;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

class ReturnController extends Controller
{
    private function accountUserIds(): array
    {
        $accountId = (int) getAccountUser()->account_id;

        return AccountUser::where('account_id', $accountId)->pluck('id')->all();
    }

    public function index(Request $request)
    {
        $accountUserIds = $this->accountUserIds();

        $returns = Mouvement::where('mouvement_type_id', 1)
            ->whereIn('account_user_id', $accountUserIds)
            ->with('toWarehouse')
            ->latest('id')
            ->get();

        return response()->json([
            'statut' => 1,
            'data' => $returns,
        ]);
    }

    public function create(Request $request)
    {
        $accountUser = getAccountUser();
        $accountUserIds = $this->accountUserIds();
        $validator = Validator::make($request->all(), [
            'warehouse_id' => 'required|exists:warehouses,id,account_id,' . $accountUser->account_id,
        ]);
        if ($validator->fails()) {
            return response()->json([
                'Validation Error invoice', $validator->errors()
            ], 422);
        };

        $mouvements = Mouvement::where('mouvement_type_id', 1)
            ->whereIn('account_user_id', $accountUserIds)
            ->where('to_warehouse', $request->warehouse_id)
            ->with(['mouvementPvas' => function ($query) {
                $query->where('quantity', '>', 0)
                    ->with(['productVariationAttribute' => function ($query) {
                        $query->with('product.images', 'variationAttribute.childVariationAttributes.attribute');
                    }]);
            }])
            ->get();
        $mouvement_product_variationAttribute = $mouvements->map(function ($mouvement) {
            return $mouvement->mouvementPvas;
        })->collapse()->sortBy('created_at')->unique('product_variation_attribute_id')->values()->toArray();
        return response()->json([
            'statut' => 1,
            'data' => $mouvement_product_variationAttribute
        ]);
    }
    private function accountShipmentsQuery()
    {
        $accountId = (int) getAccountUser()->account_id;
        $accountUserIds = AccountUser::where('account_id', $accountId)->pluck('id')->all();

        return Shipment::whereIn('account_user_id', $accountUserIds);
    }

    public function generatePdf($id)
    {
        $shipment = $this->accountShipmentsQuery()->find($id);
        if (!$shipment) {
            return response()->json([
                'statut' => 0,
                'data' => 'shipment not found'
            ], 404);
        }

        $returnShipment = $shipment->childShipments()->where('shipment_type_id', 2)->first();
        if (!$returnShipment || !$returnShipment->mouvement) {
            return response()->json([
                'statut' => 0,
                'data' => 'return movement not found'
            ], 404);
        }

        $deplacement = $returnShipment->mouvement;
        $total = 0;
        $datas = [
            "code" => $deplacement->code,
            "user" => trim(($deplacement->accountUser?->user?->firstname ?? '') . ' ' . ($deplacement->accountUser?->user?->lastname ?? '')),
            "toWarehouse" => $deplacement->toWarehouse?->title ?? '',
            "products" => $deplacement->activePvas->map(function ($activePva) use (&$total) {
                $total += $activePva->pivot->quantity * $activePva->pivot->price;
                $variations = $activePva->variationAttribute?->childVariationAttributes
                    ?->map(fn ($childVa) => $childVa->attribute?->title)
                    ->filter()
                    ->values() ?? collect();
                return [
                    "title" => ($activePva->product?->title ?? 'Produit') . ($variations->isNotEmpty() ? ' : ' . implode(", ", $variations->toArray()) : ''),
                    "quantity" => $activePva->pivot->quantity,
                    "price" => $activePva->pivot->price,
                ];
            })->toArray(),
            "total" => $total,
        ];
        $html = view('pdf.return', $datas)->render();
        $mpdf = new \Mpdf\Mpdf([
            'mode' => 'utf-8',
            'orientation' => 'P', // P for Portrait, L for Landscape
            'margin_left' => 10,
            'margin_right' => 10,
            'margin_top' => 10,
            'margin_bottom' => 10,
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
        ]);

        $mpdf->WriteHTML($html);
        $pdfContent = $mpdf->Output('', 'S'); // Output as a string
        // Encode PDF to Base64
        $base64Pdf = base64_encode($pdfContent);

        // Return JSON response with Base64 PDF
        return response()->json([
            'statut' => 1,
            'data' => $base64Pdf,
        ]);
    }
    public function inventoryPdf($id)
    {
        $shipment = $this->accountShipmentsQuery()->find($id);
        if (!$shipment) {
            return response()->json([
                'statut' => 0,
                'data' => 'shipment not found'
            ], 404);
        }

        $returnShipment = $shipment->childShipments()->where('shipment_type_id', 2)->first();
        if (!$returnShipment || !$returnShipment->mouvement) {
            return response()->json([
                'statut' => 0,
                'data' => 'return movement not found'
            ], 404);
        }

        $deplacement = $returnShipment->mouvement;
        $inventories = $deplacement->inventories()
            ->where('warehouse_id', $deplacement->to_warehouse)
            ->with('inventoryPvas.productVariationAttribute.product', 'inventoryPvas.productVariationAttribute.variationAttribute.childVariationAttributes.attribute')
            ->get();
        if ($inventories->isEmpty()) {
            return response()->json([
                'statut' => 0,
                'data' => 'inventory not found'
            ], 404);
        }

        $firstInventory = $inventories->first();
        $lastInventory = $inventories->last();
        if (!$firstInventory || !$lastInventory || $firstInventory->inventoryPvas->isEmpty()) {
            return response()->json([
                'statut' => 0,
                'data' => 'inventory not found'
            ], 404);
        }

        $datas = [];
        $datas['code'] = $shipment->code;
        $datas['toWarehouse']['title'] = $deplacement->toWarehouse?->title ?? '';
        $datas['toWarehouse']['products'] = [];

        foreach ($firstInventory->inventoryPvas as $inventoryPva) {
            $pva = $inventoryPva->productVariationAttribute;
            $variations = $pva?->variationAttribute?->childVariationAttributes
                ?->map(fn ($childVa) => $childVa->attribute?->title)
                ->filter()
                ->values() ?? collect();
            $title = ($pva?->product?->title ?? 'Produit') . ($variations->isNotEmpty() ? ' : ' . implode(", ", $variations->toArray()) : '');
            $datas['toWarehouse']['products'][$inventoryPva->product_variation_attribute_id] = [
                "title" => $title,
                "before" => $inventoryPva->quantity,
            ];
        }
        foreach ($lastInventory->inventoryPvas as $inventoryPva) {
            $datas['toWarehouse']['products'][$inventoryPva->product_variation_attribute_id]['after'] = $inventoryPva->quantity;
        }
        foreach ($deplacement->mouvementPvas as $mouvementPva) {
            $datas['toWarehouse']['products'][$mouvementPva->product_variation_attribute_id]['quantity'] = $mouvementPva->quantity;
        }
        $html = view('pdf.returnInventory', $datas)->render();

        $mpdf = new \Mpdf\Mpdf([
            'mode' => 'utf-8',
            'orientation' => 'P', // P for Portrait, L for Landscape
            'margin_left' => 10,
            'margin_right' => 10,
            'margin_top' => 10,
            'margin_bottom' => 10,
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
        ]);

        $mpdf->WriteHTML($html);
        $pdfContent = $mpdf->Output('', 'S'); // Output as a string
        // Encode PDF to Base64
        $base64Pdf = base64_encode($pdfContent);

        // Return JSON response with Base64 PDF
        return response()->json([
            'statut' => 1,
            'data' => $base64Pdf,
        ]);
    }
    public static function store(Request $requests, $local = 0)
    {
        $validator = Validator::make($requests->except('_method'), [
            '*.to_warehouse' => [
                'required', 'int',
                function ($attribute, $value, $fail) {
                    $account = getAccountUser()->account_id;
                    $warehouse = Warehouse::where(['id' => $value, 'account_id' => $account])->first();
                    if (!$warehouse) {
                        $fail("not exist");
                    }
                },
            ],
            '*.productVariationAttributes.*.id' => [
                'required', 'numeric',
                function ($attribute, $value, $fail) use ($requests) {
                    $keys = explode('.', $attribute);
                    $firstIndex = $keys[0];
                    $warehouseId = $requests[$firstIndex]['to_warehouse'] ?? null;
                    if (!$warehouseId) {
                        $fail("Warehouse ID not found");
                    }
                },
            ],
            '*.productVariationAttributes.*.quantity' => 'required|numeric',
            '*.productVariationAttributes.*.price' => 'numeric',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'data' => $validator->errors(),
            ]);
        };
        $returns = collect($requests->except('_method'))->map(function ($request) {
            $request["account_user_id"] = getAccountUser()->id;
            $account_id = getAccountUser()->account_id;
            $rawWarehouseId = (int) $request['to_warehouse'];
            $stockService = app(\App\Services\StockMovementService::class);
            $request['code'] = DefaultCodeController::getAccountCode('return', $account_id);
            $request['mouvement_type_id'] = 1;
            $request['to_warehouse'] = $stockService->resolveOperationalWarehouseId($rawWarehouseId, (int) $account_id, 1);
            $return_only = collect($request)->only('code', 'mouvement_type_id', 'to_warehouse', 'description', 'statut', 'account_user_id');
            $return = Mouvement::create($return_only->all());
            $damagedReturn = null;
            if (isset($request['productVariationAttributes'])) {
                if ($return->statut == 1) {
                    $inventoryAfter[] = [
                        "mouvement_id" => $return->id,
                        "inventory_type_id" => 2,
                        "warehouse_id" => $return->to_warehouse,
                        "productVariationAttributes" => collect($request['productVariationAttributes'])->pluck('id')->toArray()
                    ];
                    InventoryController::store(new Request($inventoryAfter));
                }
                foreach ($request['productVariationAttributes'] as $pvaData) {
                    $qty = (float) $pvaData['quantity'];
                    $damagedQty = min($qty, max(0.0, (float) ($pvaData['damaged_quantity'] ?? 0)));
                    $usableQty = max(0.0, $qty - $damagedQty);
                    $price = (isset($pvaData['price'])) ? $pvaData['price'] : 0;

                    $orders = [];
                    if (!empty($pvaData['orders']) && is_array($pvaData['orders'])) {
                        foreach ($pvaData['orders'] as $order) {
                            $orders[$order]['created_at'] = now();
                            $orders[$order]['updated_at'] = now();
                        }
                    }

                    if ($usableQty > 0) {
                        $newSop = MouvementPva::create([
                            'product_variation_attribute_id' => $pvaData['id'],
                            'mouvement_id' => $return->id,
                            'quantity' => $usableQty,
                            'price' => $price,
                            'account_user_id' => getAccountUser()->id,
                            'created_at' => now(),
                            'sop_type_id' => 1,
                            'updated_at' => now()
                        ]);
                        if ($return->statut == 1) {
                            WarehouseController::mouve($newSop, $return);
                        }
                        if (!empty($orders)) {
                            $newSop->orderPvas()->syncWithoutDetaching($orders);
                        }
                    }

                    if ($damagedQty > 0) {
                        if (!$damagedReturn) {
                            $damagedWarehouseId = $stockService->resolveOperationalWarehouseId($rawWarehouseId, (int) $account_id, 2);
                            $damagedReturn = Mouvement::create([
                                'code' => DefaultCodeController::getAccountCode('return', $account_id),
                                'mouvement_type_id' => 1,
                                'to_warehouse' => $damagedWarehouseId,
                                'description' => 'Retour (Rebut) ' . ($return->description ?: $return->code),
                                'statut' => $return->statut,
                                'account_user_id' => getAccountUser()->id,
                            ]);
                        }

                        $damagedSop = MouvementPva::create([
                            'product_variation_attribute_id' => $pvaData['id'],
                            'mouvement_id' => $damagedReturn->id,
                            'quantity' => $damagedQty,
                            'price' => $price,
                            'account_user_id' => getAccountUser()->id,
                            'created_at' => now(),
                            'sop_type_id' => 1,
                            'updated_at' => now(),
                        ]);
                        if ($return->statut == 1) {
                            WarehouseController::mouve($damagedSop, $damagedReturn);
                        }
                        if (!empty($orders)) {
                            $damagedSop->orderPvas()->syncWithoutDetaching($orders);
                        }
                    }
                }
                if ($return->statut == 1) {
                    $inventoryBefore[] = [
                        "mouvement_id" => $return->id,
                        "inventory_type_id" => 3,
                        "warehouse_id" => $return->to_warehouse,
                        "productVariationAttributes" => collect($request['productVariationAttributes'])->pluck('id')->toArray()
                    ];
                    InventoryController::store(new Request($inventoryBefore));
                }
            }
            return $return;
        });
        if ($local == 1)
            return $returns[0];
        return response()->json([
            'statut' => 1,
            'data' => $returns,
        ]);
    }

    public function edit($id)
    {
        $accountUserIds = $this->accountUserIds();
        $mouvement = Mouvement::where('mouvement_type_id', 1)
            ->whereIn('account_user_id', $accountUserIds)
            ->with(['mouvementPvas.productVariationAttribute.product.principalImage', 'mouvementPvas.productVariationAttribute.variationAttribute.childVariationAttributes', 'toWarehouse'])
            ->find($id);
        if (!$mouvement) {
            return response()->json([
                'statut' => 0,
                'data' => 'not exist',
            ], 404);
        }
        if ($mouvement->statut == 1) {
            return response()->json([
                'statut' => 0,
                'data' => 'déja validé, vous n\'avez pas le droit'
            ]);
        }

        return response()->json([
            'statut' => 1,
            'supplier receipt' => $mouvement
        ]);
    }
    public function update(Request $requests)
    {
        $validator = Validator::make($requests->except('_method'), [
            '*.id' => [ // Validate title field
                'required', // Title is required
                function ($attribute, $value, $fail) { // Custom validation rule
                    // Call the function to rename removed records
                    $account_id = getAccountUser()->account_id;
                    $accountUsers = AccountUser::where(['account_id' => $account_id, 'statut' => 1])->get()->pluck('id')->toArray();
                    $titleModel = Mouvement::where(['id' => $value])->whereIn('account_user_id', $accountUsers)->first();
                    if (!$titleModel) {
                        $fail("not exist");
                    } elseif ($titleModel->statut == 2) {
                        $fail("not athorized");
                    }
                },
            ],
            '*.to_warehouse' => [
                'required', 'int',
                function ($attribute, $value, $fail) {
                    $account = getAccountUser()->account_id;
                    $warehouse = Warehouse::where(['id' => $value, 'account_id' => $account])->first();
                    if (!$warehouse) {
                        $fail("not exist");
                    }
                },
            ],
            '*.productVariationAttributes.*.id' => [
                'required', 'numeric',
                function ($attribute, $value, $fail) use ($requests) {
                    $keys = explode('.', $attribute);
                    $firstIndex = $keys[0];
                    $warehouseId = $requests[$firstIndex]['to_warehouse'] ?? null;
                    if (!$warehouseId) {
                        $fail("Warehouse ID not found");
                    }
                },
            ],
            '*.productVariationAttributes.*.quantity' => 'required|numeric',
            '*.productVariationAttributes.*.price' => 'numeric',
            '*.validate' => 'boolean',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'data' => $validator->errors(),
            ]);
        };
        $returns = collect($requests->except('_method'))->map(function ($request) {
            $accountId = (int) getAccountUser()->account_id;
            $rawWarehouseId = !empty($request['to_warehouse']) ? (int) $request['to_warehouse'] : null;
            $stockService = app(\App\Services\StockMovementService::class);
            if ($rawWarehouseId) {
                $request['to_warehouse'] = $stockService->resolveOperationalWarehouseId($rawWarehouseId, $accountId, 1);
            }
            if (isset($request['validate']) && $request['validate'] == 1)
                $request['statut'] = 2;
            $return_only = collect($request)->only('id', 'to_warehouse', 'description', 'statut');
            $return = Mouvement::find($return_only['id']);
            $return->update($return_only->all());
            $damagedReturn = null;
            if (isset($request['productVariationAttributes'])) {
                //récupérer les ids produits de la commandes 
                $returnProducts = MouvementPva::where('mouvement_id', $request['id'])->get();
                $returnProductIds = collect($request['productVariationAttributes'])->pluck('id')->toArray();
                //récupérer les enregistrements a supprimée
                $mouvementPvaToDeletes = $returnProducts->map(function ($returnProduct) use ($returnProductIds) {
                    if (!in_array($returnProduct->product_variation_attribute_id, $returnProductIds))
                        return $returnProduct->id;
                })->filter();
                //supprimer les produits manquant
                $mouvementPvaToDeletes->map(function ($mouvementPvaToDelete) {
                    $returnProduct = MouvementPva::find($mouvementPvaToDelete);
                    $returnProduct->delete();
                });
                $targetRawWarehouseId = $rawWarehouseId ?: (int) $return->to_warehouse;
                foreach ($request['productVariationAttributes'] as $pvaData) {
                    $qty = (float) $pvaData['quantity'];
                    $damagedQty = min($qty, max(0.0, (float) ($pvaData['damaged_quantity'] ?? 0)));
                    $usableQty = max(0.0, $qty - $damagedQty);
                    $price = (isset($pvaData['price'])) ? $pvaData['price'] : 0;

                    $isExist = MouvementPva::where(['product_variation_attribute_id' => $pvaData['id'], 'mouvement_id' => $return->id, 'statut' => 1])->first();
                    if ($isExist) {
                        $isExist->update([
                            'quantity' => (isset($pvaData['quantity'])) ? $pvaData['quantity'] : $isExist->quantity,
                            'price' => (isset($pvaData['price'])) ? $pvaData['price'] : $isExist->price,
                        ]);
                        if (isset($request['validate']) && $request['validate'] == 1 && $usableQty > 0) {
                            $restockLine = clone $isExist;
                            $restockLine->quantity = $usableQty;
                            WarehouseController::mouve($restockLine, $return);
                        }
                    } else {
                        $newSop = MouvementPva::create([
                            'product_variation_attribute_id' => $pvaData['id'],
                            'mouvement_id' => $return->id,
                            'quantity' => $pvaData["quantity"],
                            'price' => $price,
                            'account_user_id' => getAccountUser()->id,
                            'created_at' => now(),
                            'updated_at' => now()
                        ]);
                        if (isset($request['validate']) && $request['validate'] == 1 && $usableQty > 0) {
                            $restockLine = clone $newSop;
                            $restockLine->quantity = $usableQty;
                            WarehouseController::mouve($restockLine, $return);
                        }
                    }

                    if (isset($request['validate']) && $request['validate'] == 1 && $damagedQty > 0) {
                        if (!$damagedReturn) {
                            $damagedWarehouseId = $stockService->resolveOperationalWarehouseId($targetRawWarehouseId, $accountId, 2);
                            $damagedReturn = Mouvement::create([
                                'code' => DefaultCodeController::getAccountCode('return', $accountId),
                                'mouvement_type_id' => 1,
                                'to_warehouse' => $damagedWarehouseId,
                                'description' => 'Retour (Rebut) ' . ($return->description ?: $return->code),
                                'statut' => 2,
                                'account_user_id' => getAccountUser()->id,
                            ]);
                        }

                        $damagedSop = MouvementPva::create([
                            'product_variation_attribute_id' => $pvaData['id'],
                            'mouvement_id' => $damagedReturn->id,
                            'quantity' => $damagedQty,
                            'price' => $price,
                            'account_user_id' => getAccountUser()->id,
                            'sop_type_id' => 1,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                        WarehouseController::mouve($damagedSop, $damagedReturn);
                    }
                }
            }
            $return = Mouvement::find($return->id);
            return $return;
        });
        return response()->json([
            'statut' => 1,
            'data' => $returns,
        ]);
    }


    public function destroy($id)
    {
        $mouvement = Mouvement::where('mouvement_type_id', 1)
            ->whereIn('account_user_id', $this->accountUserIds())
            ->find($id);
        if (!$mouvement) {
            return response()->json([
                'statut' => 0,
                'data' => 'not exist',
            ], 404);
        }
        app(\App\Services\StockMovementService::class)->reverseAndDeleteMovement($mouvement);
        return response()->json([
            'statut' => 1,
            'data' => $mouvement,
        ]);
    }
}
