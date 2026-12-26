<?php


namespace App\Http\Controllers;

use Barryvdh\DomPDF\Facade\Pdf as PDF;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

use App\Models\Order;
use Illuminate\Http\Request;
use App\Models\AccountUser;
use App\Models\Warehouse;
use App\Models\Pickup;
use App\Models\Carrier;
use App\Models\Collector;
use App\Support\Orders\OrderOwnership;
use App\Support\Orders\OrderPayment;
use App\Support\Orders\OrderStatus;
use App\Models\OrderComment;
use App\Models\WarehousePva;
use App\Models\DefaultCarrier;
use App\Services\AfraShippingClient;
use App\Services\StockMovementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class PickupController extends Controller
{
    private function computePickupAnalytics($orders): array
    {
        $inProgress = 0;
        $delivered = 0;
        $returnedOrIssue = 0;

        foreach ($orders as $order) {
            $statusId = (int) $order->order_status_id;
            if (in_array($statusId, [OrderStatus::IN_PREPARATION, OrderStatus::IN_DELIVERY], true)) {
                $inProgress++;
            } elseif (in_array($statusId, [OrderStatus::DELIVERED, OrderStatus::PAID], true)) {
                $delivered++;
            } elseif (in_array($statusId, [OrderStatus::CANCELLED, OrderStatus::IN_TROUBLE, OrderStatus::RETURNED], true)) {
                $returnedOrIssue++;
            }
        }

        $total = $orders->count();
        $closed = $delivered + $returnedOrIssue;

        return [
            'in_progress' => $inProgress,
            'delivered' => $delivered,
            'returned_or_issue' => $returnedOrIssue,
            'total' => $total,
            'closed' => $closed,
            'delivery_rate' => $closed > 0 ? round(($delivered / $closed) * 100, 1) : null,
            'progress_pct' => $total > 0 ? round(($closed / $total) * 100, 1) : 0,
            // Corrected legacy alias keys
            'shipped' => $inProgress,
            'delivred' => $delivered,
            'canceled' => $returnedOrIssue,
        ];
    }
    public function index(Request $request)
    {
        $searchIds = [];
        $request = collect($request->query())->toArray();
        if (isset($request['carriers']) && array_filter($request['carriers'], function ($value) {
            return $value !== null;
        })) {
            foreach ($request['carriers'] as $carrier) {
                if (Carrier::find($carrier))
                    $searchIds = array_merge($searchIds, Carrier::find($carrier)->pickups->pluck('id')->unique()->toArray());
            }
            $request['whereArray'] = ['column' => 'id', 'values' => $searchIds];
        }
        if (isset($request['warehouses']) && array_filter($request['warehouses'], function ($value) {
            return $value !== null;
        })) {
            foreach ($request['warehouses'] as $warehouseId) {
                if (Warehouse::find($warehouseId))
                    $searchIds = array_merge($searchIds, Warehouse::find($warehouseId)->pickups->pluck('id')->unique()->toArray());
            }
            $request['whereArray'] = ['column' => 'id', 'values' => $searchIds];
        } 
        $associated = [];
        $model = 'App\\Models\\Pickup';
        $request['inAccountUser'] = ['account_user_id', getAccountUser()->account_id];
        $datas = FilterController::searchs(new Request($request), $model, ['id', 'code'], true, $associated);
        $datas['data'] = collect($datas['data'])->map(function ($pickup) {
            $pickupData = $pickup;
            $pickup->carrier->images;
            $pickupData['user'] = [
                "id" => $pickup->accountUser->id,
                "firstname" => $pickup->accountUser->user->firstname,
                "lastname" => $pickup->accountUser->user->lastname,
                "images" => $pickup->accountUser->user->images,
            ];
            $total = 0;
            $shipping = 0;
            $syncedCount = 0;
            $pickup->orders->map(function ($order) use (&$total, &$shipping, &$syncedCount) {
                if (!empty($order->shipping_code)) {
                    $syncedCount++;
                }
                $shipping += $order->carrier_price;
                $order->orderPvas->whereNotIn('order_status_id', [2, 3])->map(function ($orderPva) use (&$total) {
                    $total += ($orderPva->quantity * $orderPva->price);
                });
            });
            $analytics = $this->computePickupAnalytics($pickup->orders);
            $ordersCount = $pickup->orders->count();
            $pickupData['carrier'] = $pickup->carrier;
            $pickupData['warehouse'] = ($pickup->warehouse) ? $pickup->warehouse->only('id', 'title') : "null";
            $pickupData['collector'] = ($pickup->collector_id) ? $pickup->collector->only('id', 'name') : null;
            $pickupData['count'] = $ordersCount;
            $pickupData['orders_count'] = $ordersCount;
            $pickupData['synced_count'] = $syncedCount;
            $pickupData['unsynced_count'] = max(0, $ordersCount - $syncedCount);
            $pickupData['total'] = $total;
            $pickupData['shipping'] = $shipping; 
            $pickupData['analytics'] = $analytics;
            return $pickupData; 
        });
        return $datas;
    }

    public function generateTickets($id)
    {
        $accountId = getAccountUser()->account_id;
        $accountUserIds = AccountUser::where(['account_id' => $accountId, 'statut' => 1])->pluck('id')->toArray();
        $pickup = Pickup::whereIn('account_user_id', $accountUserIds)->find($id);
        if (!$pickup) {
            return response()->json(['statut' => 0, 'data' => 'not exist'], 404);
        }

        $orders = Order::with([
            'paymentMethod',
            'brandSource.brand',
            'customer.addresses.city',
            'customer.activeAddresses.city',
            'customer.activePhones',
            'phones',
            'activePhones',
            'addresses.city',
            'activeAddresses.city',
            'city',
            'activePvas.product',
            'activePvas.variationAttribute.childVariationAttributes.attribute',
        ])->where('pickup_id', $pickup->id)->where('account_id', $accountId)->get();

        $qrDir = public_path('qrcodes');
        File::ensureDirectoryExists($qrDir);
        $qrFiles = [];
        $datas = ['datas' => []];

        try {
            $token = Str::random(10);
            foreach ($orders as $order) {
                $qrFilename = "ticket_{$pickup->id}_{$order->id}_{$token}.png";
                $qrPath = $qrDir . DIRECTORY_SEPARATOR . $qrFilename;
                QrCode::size(100)->generate((string) $order->code, $qrPath);
                $qrFiles[] = $qrPath;

                $total = 0;
                $order->activePvas->map(function ($activePva) use (&$total) {
                    $total += $activePva->pivot->quantity * $activePva->pivot->price;
                });

                $isPrepaid = OrderPayment::isPrepaid($order);
                $realTotal = max(0, $total - $order->discount);

                $address = $order->activeAddresses->sortByDesc('id')->first()
                    ?: $order->addresses->sortByDesc('id')->first()
                    ?: $order->customer?->activeAddresses->sortByDesc('id')->first()
                    ?: $order->customer?->addresses->sortByDesc('id')->first();
                $cityTitle = $address?->city?->title ?: $order->city?->title;
                $formattedAddress = implode(' - ', array_filter([$address?->title, $cityTitle]));

                $phones = $order->activePhones->isNotEmpty()
                    ? $order->activePhones
                    : ($order->phones->isNotEmpty() ? $order->phones : ($order->customer?->activePhones ?? collect()));

                $datas['datas'][] = [
                    "code" => $order->code,
                    "sender" => $order->brandSource?->brand?->title ?? '',
                    "sender_mail" => $order->brandSource?->brand?->email ?? '',
                    "sender_phone" => $order->brandSource?->brand,
                    "customer" => $order->customer?->name ?? '',
                    "address" => $formattedAddress,
                    "phones" => $phones->map(fn ($phone) => $phone->title)->filter()->values(),
                    "products" => $order->activePvas->map(function ($activePva) {
                        $variations = $activePva->variationAttribute?->childVariationAttributes
                            ?->map(fn ($childVa) => $childVa->attribute?->title)
                            ->filter()
                            ->values()
                            ->toArray() ?? [];
                        $productTitle = $activePva->product?->title ?? 'Produit';
                        return $activePva->pivot->quantity . " x " . $productTitle . ($variations ? ' : ' . implode(", ", $variations) : '');
                    }),
                    "total" => $isPrepaid ? '0 DH' : ($realTotal . ' DH'),
                    "real_total" => $realTotal . ' DH',
                    "is_prepaid" => $isPrepaid,
                    "payment_method_title" => $order->paymentMethod?->title,
                    "discount" => $order->discount,
                    'qr_code' => $qrFilename,
                ];
            }

            $html = view('pdf.tickets', $datas)->render();

            $mpdf = new \Mpdf\Mpdf([
                'mode' => 'utf-8',
                'format' => [100, 100], // 100mm x 100mm
                'orientation' => 'P', // Portrait
                'margin_left' => 0,
                'margin_right' => 0,
                'margin_top' => 0,
                'margin_bottom' => 0,
                'autoScriptToLang' => true,
                'autoLangToFont' => true,
            ]);

            $mpdf->WriteHTML($html);

            $pdfContent = $mpdf->Output('', 'S'); // Output as a string
        } finally {
            foreach ($qrFiles as $qrFile) {
                if (File::exists($qrFile)) {
                    @unlink($qrFile);
                }
            }
        }

        // Encode PDF to Base64
        $base64Pdf = base64_encode($pdfContent);

        // Return JSON response with Base64 PDF
        return response()->json([
            'statut' => 1,
            'data' => $base64Pdf,
        ]);
    }
    public function generatePdf($id)
    {
        $accountId = getAccountUser()->account_id;
        $accountUserIds = AccountUser::where(['account_id' => $accountId, 'statut' => 1])->pluck('id')->toArray();
        $pickup = Pickup::with(['carrier', 'accountUser.user', 'accountUser.account'])
            ->whereIn('account_user_id', $accountUserIds)
            ->find($id);
        if (!$pickup) {
            return response()->json(['statut' => 0, 'data' => 'not exist'], 404);
        }

        $orders = Order::with([
            'customer.activeAddresses.city',
            'customer.addresses.city',
            'customer.activePhones',
            'phones',
            'activePhones',
            'addresses.city',
            'activeAddresses.city',
            'city',
            'activePvas.product',
            'activePvas.variationAttribute.childVariationAttributes.attribute',
        ])->where('pickup_id', $pickup->id)->where('account_id', $accountId)->get();

        $datas = ['datas' => []];
        $pickUpTotal = 0;
        foreach ($orders as $order) {
            $total = 0;
            $order->activePvas->map(function ($activePva) use (&$total) {
                $total += $activePva->pivot->quantity * $activePva->pivot->price;
            });

            $address = $order->activeAddresses->sortByDesc('id')->first()
                ?: $order->addresses->sortByDesc('id')->first()
                ?: $order->customer?->activeAddresses->sortByDesc('id')->first()
                ?: $order->customer?->addresses->sortByDesc('id')->first();
            $cityTitle = $address?->city?->title ?: $order->city?->title ?? '';
            $formattedAddress = implode('-', array_filter([$address?->title, $cityTitle]));

            $phones = $order->activePhones->isNotEmpty()
                ? $order->activePhones
                : ($order->phones->isNotEmpty() ? $order->phones : ($order->customer?->activePhones ?? collect()));

            $datas['datas'][] = [
                "code" => $order->code,
                "comment" => $order->note,
                "customer" => $order->customer?->name ?? '',
                "address" => $formattedAddress,
                "city" => $cityTitle,
                "phones" => $phones->map(fn ($phone) => $phone->title)->filter()->values(),
                "products" => $order->activePvas->map(function ($activePva) {
                    $variations = $activePva->variationAttribute?->childVariationAttributes
                        ?->map(fn ($childVa) => $childVa->attribute?->title)
                        ->filter()
                        ->values()
                        ->toArray() ?? [];
                    $productTitle = $activePva->product?->title ?? 'Produit';
                    return $activePva->pivot->quantity . " x " . $productTitle . ($variations ? ' : ' . implode(", ", $variations) : '');
                }),
                "total" => ($total - $order->discount) . ' DH ',
                "discount" => $order->discount,
            ];
            $pickUpTotal += ($total - $order->discount);
        }
        $datas['shippedBy'] = $pickup->carrier_id
            ? ($pickup->carrier?->title ?? '')
            : trim(($pickup->accountUser?->user?->firstname ?? '') . ' ' . ($pickup->accountUser?->user?->lastname ?? ''));
        $datas['account'] = $pickup->accountUser?->account?->name ?? '';
        $datas['code'] = $pickup->code;
        $datas['total'] = $pickUpTotal;
        $datas['countOrders'] = $orders->count();
        $html = view('pdf.pickup', $datas)->render();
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


    public function create(Request $request)
    {
        $request = collect($request->query())->toArray();
        $data = [];
        $accountId = (int) getAccountUser()->account_id;
        $inactiveParams = (isset($request['orders']['inactive']) && is_array($request['orders']['inactive']))
            ? $request['orders']['inactive']
            : [];
        $rawWarehouseId = $inactiveParams['warehouse'] ?? ($request['warehouse_id'] ?? null);
        $fromWarehouseId = null;
        if ($rawWarehouseId && Warehouse::where('id', (int) $rawWarehouseId)->where('account_id', $accountId)->exists()) {
            $fromWarehouseId = app(StockMovementService::class)->resolveOperationalWarehouseId((int) $rawWarehouseId, $accountId, 1);
        }

        $model = 'App\\Models\\Order';
        $inactiveParams['where'] = ['column' => 'pickup_id', 'value' => null];
        $inactiveParams['whereArray'] = ['column' => 'order_status_id', 'values' => [4]];
        $inactiveParams['inAccount'] = ['account_id', $accountId];
        $datas = FilterController::searchs(new Request($inactiveParams), $model, ['id', 'code','shipping_code'], true, []);
        $datas['data'] = collect($datas['data'])->map(function ($data) use ($fromWarehouseId) {
            $orderData = $data->only('id', 'code', 'comment', 'order_id', 'pickup_id', 'order_status_id', 'created_at');
            /*$orderData['carriers'] = $data->city->activeCarriers->map(function ($carrier) {
                return $carrier->only('id', 'title');
            });*/
            // history rows can point to an agent that no longer exists (or the system): no crash for them
            $orderData['user'] = $data->userCreated->map(function ($user) {
                return [
                    "id" => $user->id,
                    "firstname" => $user->user?->firstname,
                    "lastname" => $user->user?->lastname,
                    "images" => $user->user?->images,
                ];
            });
            $orderData['comments'] = $data->lastOrderComments->map(function ($comment) {
                return [
                    "id" => $comment->id,
                    "title" => $comment->title,
                    "user" => $comment->accountUser?->user,
                    "status" => $comment->orderStatus,
                ];
            });
            $orderData['customer'] = $data->customer->only('id', 'name', 'images');
            $orderData['customer']['phones'] = $data->phones->map(function ($phone) {
                return $phone->only('id', 'title');
            });
            $orderData['customer']['address'] = $data->addresses->sortByDesc('id')->values()->map(function ($address) {
                return $address->only('id', 'title', 'city');
            });
            $total = 0;
            $hasOutOfStock = false;
            $orderData['products'] = $data->productVariationAttributes->map(function ($pva) use (&$total, &$hasOutOfStock, $fromWarehouseId) {
                $total += $pva->pivot->price * $pva->pivot->quantity;
                $productInfo = [
                    'id' => $pva->id,
                    'price' => $pva->pivot->price,
                    'quantity' => $pva->pivot->quantity,
                    'images' => $pva->product->images,
                    'productType' => $pva->product->productType,
                    'product' => $pva->product->title,
                    'reference' => $pva->product->reference,
                    'attributes' => $pva->variationAttribute->childVariationAttributes->map(function ($child) {
                        return [
                            "id" => $child->attribute->id,
                            "title" => $child->attribute->title,
                            "typeAttribute" => $child->attribute->typeAttribute->title,
                        ];
                    })
                ];
                if ($fromWarehouseId !== null) {
                    $currentStock = (float) (WarehousePva::where([
                        'warehouse_id' => $fromWarehouseId,
                        'product_variation_attribute_id' => $pva->id,
                    ])->value('quantity') ?? 0);
                    $isDeficit = (float) $pva->pivot->quantity > $currentStock;
                    if ($isDeficit) {
                        $hasOutOfStock = true;
                    }
                    $productInfo['stock'] = $currentStock;
                    $productInfo['is_out_of_stock'] = $isDeficit;
                }
                return $productInfo;
            });
            if ($fromWarehouseId !== null) {
                $orderData['has_out_of_stock'] = $hasOutOfStock;
            }
            $orderData['total'] = $total;
            $orderData['discount'] = 0;
            $orderData['brand'] = $data->brandSource->brand->only('id', 'title', 'images');
            $orderData['source'] = $data->brandSource->source->only('id', 'title', 'images');

            return $orderData;
        });
        // Add pagination fields at the root level as well as inside meta
        if (isset($datas['meta'])) {
            $datas['total'] = $datas['meta']['total'] ?? null;
            $datas['per_page'] = $datas['meta']['per_page'] ?? null;
            $datas['current_page'] = $datas['meta']['current_page'] ?? null;
        }
        $data['orders']['inactive'] = $datas;

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }

    /**
     * Account-scoped lookup by exact order code or shipping code for pickup scanning.
     */
    public function lookupOrder(Request $request)
    {
        $validated = $request->validate([
            'code'         => 'required|string|max:100',
            'warehouse_id' => 'nullable|integer|min:1',
            'carrier_id'   => 'nullable|integer|min:1',
        ]);

        $accountId = (int) getAccountUser()->account_id;
        $code = trim($validated['code']);

        $order = Order::with([
            'customer.activePhones',
            'customer.activeAddresses.city',
            'activePhones',
            'activeAddresses.city',
            'city',
            'activePvas.product.images',
            'activePvas.variationAttribute.childVariationAttributes.attribute.typeAttribute',
        ])
            ->where('account_id', $accountId)
            ->where(fn ($q) => $q->where('code', $code)->orWhere('shipping_code', $code))
            ->first();

        if (!$order) {
            return response()->json([
                'statut' => 1,
                'data'   => [
                    'found'   => false,
                    'message' => 'Aucune commande trouvée avec ce code.',
                ],
            ]);
        }

        if ($order->pickup_id !== null) {
            return response()->json([
                'statut' => 1,
                'data'   => [
                    'found'   => false,
                    'message' => 'La commande '.$order->code.' est déjà rattachée à un ramassage.',
                ],
            ]);
        }

        if ((int) $order->order_status_id !== OrderStatus::CONFIRMED) {
            return response()->json([
                'statut' => 1,
                'data'   => [
                    'found'   => false,
                    'message' => 'La commande '.$order->code.' n’est pas confirmée (statut #'.$order->order_status_id.').',
                ],
            ]);
        }

        $warnings = [];
        $phone = $order->activePhones->sortByDesc('id')->first()
            ?: $order->customer?->activePhones->sortByDesc('id')->first();
        $address = $order->activeAddresses->sortByDesc('id')->first()
            ?: $order->customer?->activeAddresses->sortByDesc('id')->first();
        $cityId = $address?->city_id ?: $order->city_id;

        if (!$phone || trim((string) $phone->title) === '') {
            $warnings[] = 'missing_phone';
        }
        if (!$address || trim((string) $address->title) === '') {
            $warnings[] = 'missing_address';
        }

        $carrierId = isset($validated['carrier_id']) ? (int) $validated['carrier_id'] : null;
        if ($carrierId && !$this->isCityMappedForCarrier($accountId, $carrierId, $cityId ? (int) $cityId : null)) {
            $warnings[] = 'unmapped_city';
        }

        $fromWarehouseId = null;
        if (!empty($validated['warehouse_id']) && Warehouse::where('id', (int) $validated['warehouse_id'])->where('account_id', $accountId)->exists()) {
            $fromWarehouseId = app(StockMovementService::class)->resolveOperationalWarehouseId((int) $validated['warehouse_id'], $accountId, 1);
        }

        $total = 0;
        $hasOutOfStock = false;
        $products = $order->activePvas->map(function ($pva) use (&$total, &$hasOutOfStock, $fromWarehouseId) {
            $qty = (float) $pva->pivot->quantity;
            $price = (float) $pva->pivot->price;
            $total += $qty * $price;
            $line = [
                'id'         => $pva->id,
                'price'      => $price,
                'quantity'   => $qty,
                'images'     => $pva->product?->images,
                'product'    => $pva->product?->title,
                'reference'  => $pva->product?->reference,
                'attributes' => $pva->variationAttribute?->childVariationAttributes?->map(fn ($child) => [
                    'id'            => $child->attribute?->id,
                    'title'         => $child->attribute?->title,
                    'typeAttribute' => $child->attribute?->typeAttribute?->title,
                ])->values() ?? [],
            ];
            if ($fromWarehouseId !== null) {
                $stock = (float) (WarehousePva::where([
                    'warehouse_id' => $fromWarehouseId,
                    'product_variation_attribute_id' => $pva->id,
                ])->value('quantity') ?? 0);
                $isDeficit = $qty > $stock;
                if ($isDeficit) {
                    $hasOutOfStock = true;
                }
                $line['stock'] = $stock;
                $line['is_out_of_stock'] = $isDeficit;
            }

            return $line;
        })->values();

        if ($hasOutOfStock) {
            $warnings[] = 'out_of_stock';
        }

        return response()->json([
            'statut' => 1,
            'data'   => [
                'found'    => true,
                'warnings' => $warnings,
                'order'    => [
                    'id'               => (int) $order->id,
                    'code'             => $order->code,
                    'shipping_code'    => $order->shipping_code,
                    'order_status_id'  => (int) $order->order_status_id,
                    'pickup_id'        => $order->pickup_id,
                    'city_id'          => $cityId ? (int) $cityId : null,
                    'city'             => $address?->city?->title ?: $order->city?->title,
                    'total'            => round($total, 2),
                    'discount'         => (float) $order->discount,
                    'has_out_of_stock' => $hasOutOfStock,
                    'customer'         => [
                        'id'      => $order->customer?->id,
                        'name'    => $order->customer?->name,
                        'phones'  => $phone ? [['id' => $phone->id, 'title' => $phone->title]] : [],
                        'address' => $address ? [['id' => $address->id, 'title' => $address->title, 'city' => $address->city ?: $order->city]] : [],
                    ],
                    'products'         => $products,
                ],
            ],
        ]);
    }

    /**
     * Validates carrier city mappings, contact completeness, and net aggregated stock
     * for a set of orders before creating or updating a pickup.
     */
    public function preflight(Request $request)
    {
        $validated = $request->validate([
            'carrier_id'   => 'required|integer|min:1',
            'warehouse_id' => 'required|integer|min:1',
            'pickup_id'    => 'nullable|integer|min:1',
            'order_ids'    => 'required|array|min:1',
            'order_ids.*'  => 'integer|min:1',
        ]);

        $accountId = (int) getAccountUser()->account_id;
        $carrierId = (int) $validated['carrier_id'];
        $warehouseId = (int) $validated['warehouse_id'];
        $pickupId = isset($validated['pickup_id']) ? (int) $validated['pickup_id'] : null;
        $orderIds = array_values(array_unique(array_map('intval', $validated['order_ids'])));

        if (!Carrier::whereKey($carrierId)->exists()) {
            return response()->json(['statut' => 0, 'message' => 'Transporteur introuvable.'], 404);
        }
        if (!Warehouse::where('id', $warehouseId)->where('account_id', $accountId)->exists()) {
            return response()->json(['statut' => 0, 'message' => 'Entrepôt introuvable pour ce compte.'], 404);
        }

        $existingPickupOrderIds = [];
        if ($pickupId) {
            $accountUserIds = AccountUser::where('account_id', $accountId)->pluck('id')->all();
            $pickup = Pickup::whereIn('account_user_id', $accountUserIds)->with('orders')->find($pickupId);
            if (!$pickup) {
                return response()->json(['statut' => 0, 'message' => 'Ramassage introuvable pour ce compte.'], 404);
            }
            if ((int) $pickup->warehouse_id === $warehouseId) {
                $existingPickupOrderIds = $pickup->orders->pluck('id')->map(fn ($id) => (int) $id)->all();
            }
        }

        $orders = Order::with([
            'customer.activePhones',
            'customer.activeAddresses.city',
            'activePhones',
            'activeAddresses.city',
            'city',
            'activePvas.product',
            'activePvas.variationAttribute.childVariationAttributes.attribute',
        ])
            ->where('account_id', $accountId)
            ->whereIn('id', $orderIds)
            ->get();

        if ($orders->count() !== count($orderIds)) {
            return response()->json(['statut' => 0, 'message' => 'Certaines commandes sont introuvables pour ce compte.'], 422);
        }

        $isAfra = $carrierId === AfraShippingClient::carrierId();
        $fromWarehouseId = app(StockMovementService::class)->resolveOperationalWarehouseId($warehouseId, $accountId, 1);

        $unmappedCities = [];
        $incompleteContacts = [];
        $requiredByPva = [];
        $pvaMeta = [];

        foreach ($orders as $order) {
            $phone = $order->activePhones->sortByDesc('id')->first()
                ?: $order->customer?->activePhones->sortByDesc('id')->first();
            $address = $order->activeAddresses->sortByDesc('id')->first()
                ?: $order->customer?->activeAddresses->sortByDesc('id')->first();
            $cityId = $address?->city_id ?: $order->city_id;
            $cityTitle = $address?->city?->title ?: $order->city?->title;

            if (!$this->isCityMappedForCarrier($accountId, $carrierId, $cityId ? (int) $cityId : null)) {
                $unmappedCities[] = [
                    'order_id' => (int) $order->id,
                    'code'     => $order->code,
                    'city_id'  => $cityId ? (int) $cityId : null,
                    'city'     => $cityTitle,
                ];
            }

            $missing = [];
            if (!$phone || trim((string) $phone->title) === '') {
                $missing[] = 'phone';
            }
            if (!$address || trim((string) $address->title) === '') {
                $missing[] = 'address';
            }
            if ($missing) {
                $incompleteContacts[] = [
                    'order_id' => (int) $order->id,
                    'code'     => $order->code,
                    'customer' => $order->customer?->name,
                    'missing'  => $missing,
                ];
            }

            // Exclude already-attached orders in edit mode so we check net additional stock.
            $isAlreadyAttached = in_array((int) $order->id, $existingPickupOrderIds, true);
            foreach ($order->activePvas as $pva) {
                $qty = (float) $pva->pivot->quantity;
                if (!$isAlreadyAttached) {
                    $requiredByPva[$pva->id] = ($requiredByPva[$pva->id] ?? 0.0) + $qty;
                }
                if (!isset($pvaMeta[$pva->id])) {
                    $attrs = $pva->variationAttribute?->childVariationAttributes
                        ?->map(fn ($child) => $child->attribute?->title)
                        ->filter()
                        ->values()
                        ->implode(' ') ?? '';
                    $pvaMeta[$pva->id] = [
                        'pva_id'    => (int) $pva->id,
                        'product'   => trim(($pva->product?->title ?? 'Produit').' '.$attrs),
                        'reference' => $pva->product?->reference,
                    ];
                }
            }
        }

        $outOfStock = [];
        if (!empty($requiredByPva)) {
            $stocks = WarehousePva::where('warehouse_id', $fromWarehouseId)
                ->whereIn('product_variation_attribute_id', array_keys($requiredByPva))
                ->pluck('quantity', 'product_variation_attribute_id');

            foreach ($requiredByPva as $pvaId => $needed) {
                $available = (float) ($stocks->get($pvaId) ?? 0);
                if ($needed > $available) {
                    $outOfStock[] = $pvaMeta[$pvaId] + [
                        'required'  => $needed,
                        'available' => $available,
                        'deficit'   => round($needed - $available, 2),
                    ];
                }
            }
        }

        $summary = [
            'total_orders'             => $orders->count(),
            'unmapped_city_count'      => count($unmappedCities),
            'incomplete_contact_count' => count($incompleteContacts),
            'out_of_stock_count'       => count($outOfStock),
        ];

        $ok = $summary['unmapped_city_count'] === 0
            && $summary['incomplete_contact_count'] === 0
            && $summary['out_of_stock_count'] === 0;

        return response()->json([
            'statut' => 1,
            'data'   => [
                'ok'      => $ok,
                'is_afra' => $isAfra,
                'summary' => $summary,
                'issues'  => [
                    'unmapped_cities'     => $unmappedCities,
                    'incomplete_contacts' => $incompleteContacts,
                    'out_of_stock'        => $outOfStock,
                ],
            ],
        ]);
    }

    /**
     * Strictly allows forward pickup status transitions: 0 -> 1 and 1 -> 2.
     */
    public function updateStatus(Request $request, $id)
    {
        $validated = $request->validate([
            'statut' => 'required|integer',
        ]);

        $accountId = (int) getAccountUser()->account_id;
        $accountUserIds = AccountUser::where('account_id', $accountId)->pluck('id')->all();
        $pickup = Pickup::with('orders')->whereIn('account_user_id', $accountUserIds)->find($id);

        if (!$pickup) {
            return response()->json(['statut' => 0, 'message' => 'Ramassage introuvable.'], 404);
        }

        $current = (int) $pickup->statut;
        $target = (int) $validated['statut'];

        $allowed = ($current === 0 && $target === 1) || ($current === 1 && $target === 2);
        if (!$allowed) {
            return response()->json([
                'statut'  => 0,
                'message' => "Transition de statut non autorisée ({$current} -> {$target}).",
            ], 422);
        }

        DB::transaction(function () use ($pickup, $current, $target) {
            $pickup->statut = $target;
            $pickup->save();

            if ($current === 0 && $target === 1 && $pickup->orders->isNotEmpty()) {
                self::validatePickup(new Request($pickup->orders->pluck('id')->all()), $pickup);
            }
        });

        return response()->json([
            'statut' => 1,
            'data'   => $pickup->fresh(),
        ]);
    }

    private function isCityMappedForCarrier(int $accountId, int $carrierId, ?int $cityId): bool
    {
        if (!$cityId) {
            return false;
        }

        if ($carrierId === AfraShippingClient::carrierId()) {
            return DefaultCarrier::where('carrier_id', $carrierId)
                ->where('city_id', $cityId)
                ->whereNull('deleted_at')
                ->whereNotNull('city_id_carrier')
                ->exists();
        }

        $hasAccountOverride = DB::table('account_carrier_city as acc')
            ->join('account_carrier as ac', 'ac.id', '=', 'acc.account_carrier_id')
            ->where('ac.account_id', $accountId)
            ->where('ac.carrier_id', $carrierId)
            ->whereNull('ac.deleted_at')
            ->where('acc.city_id', $cityId)
            ->where('acc.statut', 1)
            ->exists();

        if ($hasAccountOverride) {
            return true;
        }

        return DefaultCarrier::where('carrier_id', $carrierId)
            ->where('city_id', $cityId)
            ->whereNull('deleted_at')
            ->exists();
    }
    public static function validatePickup(Request $request, $pickup, $canceled = 0)
    {
        $comment = ($pickup->statut == 0) ? ['id' => 48, "title" => "En préparation"] : ['id' => 81, "title" => "En cours"];
        $pickupId = $pickup->id;
        $afraCodes = [];
        if ($canceled == 1) {
            // read before the update: once out of the pickup, the order is no longer linked to Afra
            $afraCodes = \App\Services\AfraShippingService::afraCodes(array_values($request->toArray()));
            $comment = collect($request)->map(function ($orderId) {
                $order = Order::find($orderId);
                $lastComment = $order->orderComments()->whereNotIn('order_status_id', [5, 6, 7, 8, 9, 10, 11])->orderByDesc('created_at')->first();
                if ($lastComment) {
                return ['id' => $lastComment->comment_id, "title" => "Retirer d'un bon de sortie"];
                }
                return ['id' => 1, "title" => "Commande en attente"];
            })->first();
            $pickupId = null;
        }
        $datas = array_values(array_map(function ($value) use ($pickupId, $comment) {
            return [
                'id' => $value,
                'pickup_id' => $pickupId,
                'comment' => $comment
            ];
        }, $request->toArray(), array_keys($request->toArray())));
        $orders = OrderController::update(new Request($datas), $local = 1);
        if ($afraCodes) {
            app(\App\Services\AfraShippingService::class)->cancelRemovedOrders($afraCodes, getAccountUser()->id);
        }
        return $orders;
    }
    public static function store(Request $requests)
    {
        $warehouse = Warehouse::where(['account_id' => getAccountUser()->account_id,'warehouse_type_id'=>1,'statut'=>1])->whereNull(['warehouse_nature_id','warehouse_id'])->first();
        $validator = Validator::make($requests->except('_method'), [
            '*.carrier_id' => [ // Validate title field
                'required', // Title is required
                function ($attribute, $value, $fail) { // Custom validation rule
                    $titleModel = Carrier::where(['id' => $value])->first();
                    if (!$titleModel) {
                        $fail("not exist");
                    }
                },
            ],
            '*.collector_id' => [ // Validate title field
                function ($attribute, $value, $fail) { // Custom validation rule
                    $titleModel = Collector::where(['id' => $value])->first();
                    if (!$titleModel) {
                        $fail("not exist");
                    }
                },
            ],
            '*.orders.*' => [
                'required',
                'int',
                // an order of another account must never be put in this account's pickup
                fn ($attribute, $value, $fail) => OrderOwnership::ownsOrder($value) ?: $fail('not exist'),
            ],
            '*.warehouse_id' => [
                'int',
                function ($attribute, $value, $fail) use (&$warehouse) {
                    $account = getAccountUser()->account_id;
                    $warehouse = Warehouse::where(['id' => $value, 'account_id' => $account])->first();
                    if (!$warehouse) {
                        $fail("not exist " . $account);
                    }
                },
            ],
        ]);
        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'data' => $validator->errors(),
            ], 422);
        };
        // Pickup, order statuses, exit slip and stock move together or not at all.
        $pickups = DB::transaction(fn () => collect($requests->except('_method'))->map(function ($request) {
            $request["account_user_id"] = getAccountUser()->id;
            $account_id = getAccountUser()->account_id;
            $request['code'] = (isset($request['code'])) ? $request['code'] : DefaultCodeController::getAccountCode('Pickup', $account_id);
            $pickup_only = collect($request)->only('code', 'title', 'warehouse_id', 'comment', 'carrier_id', 'collector_id', 'statut', 'account_user_id', 'created_at', 'updated_at');
            $pickup = Pickup::create($pickup_only->all());
            if (isset($request['orders'])) {
                self::validatePickup(new Request($request['orders']), $pickup);
                app(\App\Services\StockMovementService::class)->syncPickupExitMovement($pickup, [
                    'force_negative_stock' => !empty($request['force_negative_stock']),
                    'override_reason' => $request['override_reason'] ?? null,
                    'account_user' => getAccountUser(),
                ]);
            }
            return $pickup->fresh();
        }));
        return response()->json([
            'statut' => 1,
            'data' => $pickups,
        ]);
    }

    public function show($id)
    {
        $account_id = getAccountUser()->account_id;
        $accountUserIds = AccountUser::where(['account_id' => $account_id, 'statut' => 1])->pluck('id')->toArray();

        $pickup = Pickup::with([
            'carrier.images',
            'carrier.phones.PhoneTypes',
            'warehouse',
            'collector',
            'accountUser.user.images',
            'orders.orderPvas',
            'orders.customer:id,name',
            'orders.city:id,title',
            'orders.orderStatus:id,title',
            'orders.shipment:id,code,shipment_id,shipment_type_id',
        ])->whereIn('account_user_id', $accountUserIds)->find($id);

        if (!$pickup) {
            return response()->json(['statut' => 0, 'data' => 'not exist'], 404);
        }

        $total = 0;
        $shipping = 0;
        $pickup->orders->each(function ($order) use (&$total, &$shipping) {
            $shipping += $order->carrier_price;
            $order->orderPvas->whereNotIn('order_status_id', [2, 3])->each(function ($orderPva) use (&$total) {
                $total += $orderPva->quantity * $orderPva->price;
            });
        });
        $analytics = $this->computePickupAnalytics($pickup->orders);

        $data = $pickup->toArray();
        $data['user'] = [
            'id'        => $pickup->accountUser->id,
            'firstname' => $pickup->accountUser->user->firstname,
            'lastname'  => $pickup->accountUser->user->lastname,
            'images'    => $pickup->accountUser->user->images,
        ];
        $data['warehouse'] = $pickup->warehouse ? $pickup->warehouse->only('id', 'title') : null;
        $data['collector'] = $pickup->collector ? $pickup->collector->only('id', 'name') : null;
        $data['count']     = $pickup->orders->count();
        $data['total']     = $total;
        $data['shipping']  = $shipping;
        $data['analytics'] = $analytics;

        return response()->json(['statut' => 1, 'data' => $data]);
    }

    public function edit(Request $request, $id)
    {
        $request = collect($request->query())->toArray();
        $data = [];
        $pickup = Pickup::with(['warehouse', 'carrier.phones.PhoneTypes', 'collector', 'accountUser.user'])->find($id);
        if (!$pickup)
            return response()->json([
                'statut' => 0,
                'data' => 'not exist'
            ], 404);
        if (isset($request['pickupInfo'])) {
            $data["pickupInfo"]['data'] = $pickup;
            // Add the list of orders in the same structure as active orders
            $data["pickupInfo"]['orders'] = $pickup->orders->map(function ($order) use ($pickup) {
                $orderData = $order->only('id', 'code', 'pickup_id', 'comment', 'order_id', 'order_status_id', 'created_at');
                $orderData['carriers'] = $order->city->activeCarriers->map(function ($carrier) {
                    return $carrier->only('id', 'title');
                });
                $orderData['user'] = $order->userCreated->map(function ($user) {
                    return [
                        "id" => $user->id,
                        "firstname" => $user->user->firstname,
                        "lastname" => $user->user->lastname,
                        "images" => $user->user->images,
                    ];
                });
                $orderData['comments'] = $order->lastOrderComments->map(function ($comment) {
                    return [
                        "id" => $comment->id,
                        "title" => $comment->title,
                        "user" => $comment->accountUser?->user,
                        "status" => $comment->orderStatus,
                    ];
                });
                $orderData['customer'] = $order->customer->only('id', 'name', 'images');
                $orderData['customer']['phones'] = $order->phones->map(function ($phone) {
                    return $phone->only('id', 'title');
                });
                $orderData['customer']['address'] = $order->addresses->sortByDesc('id')->values()->map(function ($address) {
                    return $address->only('id', 'title', 'city');
                });
                $warehouse = Warehouse::find($pickup->warehouse_id);
                $fromWarehouseParent = $warehouse ? $warehouse->childWarehouses()->where('warehouse_type_id', 2)->first() : null;
                $from_warehouse = $fromWarehouseParent ? $fromWarehouseParent->childWarehouses()->where(['warehouse_nature_id' => 1, 'warehouse_type_id' => 3])->first() : null;
                $from_warehouse_id = $from_warehouse ? $from_warehouse->id : null;

                $total = 0;
                $hasOutOfStock = false;
                $orderData['products'] = $order->productVariationAttributes->map(function ($pva) use (&$total, &$hasOutOfStock, $from_warehouse_id) {
                    $total += $pva->pivot->price * $pva->pivot->quantity;
                    $currentStock = $from_warehouse_id
                        ? (float) (WarehousePva::where(['warehouse_id' => $from_warehouse_id, 'product_variation_attribute_id' => $pva->id])->value('quantity') ?? 0)
                        : (float) (WarehousePva::where('product_variation_attribute_id', $pva->id)->sum('quantity') ?? 0);
                    $isDeficit = $pva->pivot->quantity > $currentStock;
                    if ($isDeficit) {
                        $hasOutOfStock = true;
                    }
                    $productInfo = [
                        'id' => $pva->id,
                        'price' => $pva->pivot->price,
                        'quantity' => $pva->pivot->quantity,
                        'stock' => $currentStock,
                        'is_out_of_stock' => $isDeficit,
                        'images' => $pva->product->images,
                        'productType' => $pva->product->productType,
                        'product' => $pva->product->title,
                        'reference' => $pva->product->reference,
                        'attributes' => $pva->variationAttribute->childVariationAttributes->map(function ($child) {
                            return [
                                "id" => $child->attribute->id,
                                "title" => $child->attribute->title,
                                "typeAttribute" => $child->attribute->typeAttribute->title,
                            ];
                        })
                    ];
                    return $productInfo;
                });
                $orderData['has_out_of_stock'] = $hasOutOfStock;
                $orderData['total'] = $total;
                $orderData['discount'] = $order->discount;
                $orderData['brand'] = $order->brandSource->brand->only('id', 'title', 'images');
                $orderData['source'] = $order->brandSource->source->only('id', 'title', 'images');
                return $orderData;
            });
        }
        if (isset($request['orders']['all'])) {
            $model = 'App\\Models\\Order';
            //permet de récupérer la liste des regions all filtrés
            $request['orders']['all']['inAccount'] = ["account_id", getAccountUser()->account_id];
            $orders = FilterController::searchs(new Request($request['orders']['all']), $model, ['id', 'code'], true, []);
            $orders['data'] = collect($orders['data'])->map(function ($data) {
                $orderData = $data->only('id', 'code', 'pickup_id', 'comment', 'order_id', 'order_status_id', 'created_at');
                $orderData['carriers'] = $data->city->activeCarriers->map(function ($carrier) {
                    return $carrier->only('id', 'title');
                });
                $orderData['user'] = $data->userCreated->map(function ($user) {
                    return [
                        "id" => $user->id,
                        "firstname" => $user->user->firstname,
                        "lastname" => $user->user->lastname,
                        "images" => $user->user->images,
                    ];
                });
                $orderData['comments'] = $data->lastOrderComments->map(function ($comment) {
                    return [
                        "id" => $comment->id,
                        "title" => $comment->title,
                        "user" => $comment->accountUser?->user,
                        "status" => $comment->orderStatus,
                    ];
                });
                $orderData['customer'] = $data->customer->only('id', 'name', 'images');
                $orderData['customer']['phones'] = $data->phones->map(function ($phone) {
                    return $phone->only('id', 'title');
                });
                $orderData['customer']['address'] = $data->addresses->sortByDesc('id')->values()->map(function ($address) {
                    return $address->only('id', 'title', 'city');
                });
                $total = 0;
                $orderData['products'] = $data->productVariationAttributes->map(function ($pva) use (&$total) {
                    $total += $pva->pivot->price * $pva->pivot->quantity;
                    $productInfo = [
                        'id' => $pva->id,
                        'price' => $pva->pivot->price,
                        'quantity' => $pva->pivot->quantity,
                        'images' => $pva->product->images,
                        'productType' => $pva->product->productType,
                        'product' => $pva->product->title,
                        'reference' => $pva->product->reference,
                        'attributes' => $pva->variationAttribute->childVariationAttributes->map(function ($child) {
                            return [
                                "id" => $child->attribute->id,
                                "title" => $child->attribute->title,
                                "typeAttribute" => $child->attribute->typeAttribute->title,
                            ];
                        })
                    ];
                    return $productInfo;
                });
                $orderData['total'] = $total;
                $orderData['discount'] = $data->discount;
                $orderData['brand'] = $data->brandSource->brand->only('id', 'title', 'images');
                $orderData['source'] = $data->brandSource->source->only('id', 'title', 'images');

                return $orderData;
            });
            if (isset($orders['meta'])) {
                $orders['total'] = $orders['meta']['total'] ?? null;
                $orders['per_page'] = $orders['meta']['per_page'] ?? null;
                $orders['current_page'] = $orders['meta']['current_page'] ?? null;
            }
            $data['orders']['all'] =  $orders;
        }
        if (isset($request['orders']['active'])) {
            $model = 'App\\Models\\Order';
            //permet de récupérer la liste des regions active filtrés
            $request['orders']['active']['where'] = ["column" => 'pickup_id', "value" => $pickup->id];
            $request['orders']['active']['inAccount'] = ["account_id", getAccountUser()->account_id];
            $orders = FilterController::searchs(new Request($request['orders']['active']), $model, ['id', 'code'], true, []);
            $orders['data'] = collect($orders['data'])->map(function ($data) {
                $orderData = $data->only('id', 'code', 'pickup_id', 'comment', 'order_id', 'order_status_id', 'created_at');
                $orderData['carriers'] = $data->city->activeCarriers->map(function ($carrier) {
                    return $carrier->only('id', 'title');
                });
                $orderData['user'] = $data->userCreated->map(function ($user) {
                    return [
                        "id" => $user->id,
                        "firstname" => $user->user->firstname,
                        "lastname" => $user->user->lastname,
                        "images" => $user->user->images,
                    ];
                });
                $orderData['comments'] = $data->lastOrderComments->map(function ($comment) {
                    return [
                        "id" => $comment->id,
                        "title" => $comment->title,
                        "user" => $comment->accountUser?->user,
                        "status" => $comment->orderStatus,
                    ];
                });
                $orderData['customer'] = $data->customer->only('id', 'name', 'images');
                $orderData['customer']['phones'] = $data->phones->map(function ($phone) {
                    return $phone->only('id', 'title');
                });
                $orderData['customer']['address'] = $data->addresses->sortByDesc('id')->values()->map(function ($address) {
                    return $address->only('id', 'title', 'city');
                });
                $total = 0;
                $orderData['products'] = $data->productVariationAttributes->map(function ($pva) use (&$total) {
                    $total += $pva->pivot->price * $pva->pivot->quantity;
                    $productInfo = [
                        'id' => $pva->id,
                        'price' => $pva->pivot->price,
                        'quantity' => $pva->pivot->quantity,
                        'images' => $pva->product->images,
                        'productType' => $pva->product->productType,
                        'product' => $pva->product->title,
                        'reference' => $pva->product->reference,
                        'attributes' => $pva->variationAttribute->childVariationAttributes->map(function ($child) {
                            return [
                                "id" => $child->attribute->id,
                                "title" => $child->attribute->title,
                                "typeAttribute" => $child->attribute->typeAttribute->title,
                            ];
                        })
                    ];
                    return $productInfo;
                });
                $orderData['total'] = $total;
                $orderData['discount'] = $data->discount;
                $orderData['brand'] = $data->brandSource->brand->only('id', 'title', 'images');
                $orderData['source'] = $data->brandSource->source->only('id', 'title', 'images');

                return $orderData;
            });
            $data['orders']['active'] =  $orders;
        }
        if (isset($request['orders']['inactive'])) {
            $request['orders']['inactive'] = (isset($request['orders']['inactive']) && is_array($request['orders']['inactive']))
                ? $request['orders']['inactive']
                : [];
            $model = 'App\\Models\\Order';
            //permet de récupérer la liste des regions inactive filtrés
            $request['orders']['inactive']['inAccount'] = ['account_id', getAccountUser()->account_id];
            $request['orders']['inactive']['where'] = ["column" => 'pickup_id', "value" => null];
            $request['orders']['inactive']['whereArray'] = ["column" => 'order_status_id', "values" => [4]];
            $orders = FilterController::searchs(new Request($request['orders']['inactive']), $model, ['id', 'code'], true, []);
            $warehouse = Warehouse::find($pickup->warehouse_id);
            $fromWarehouseParent = $warehouse ? $warehouse->childWarehouses()->where('warehouse_type_id', 2)->first() : null;
            $from_warehouse = $fromWarehouseParent ? $fromWarehouseParent->childWarehouses()->where(['warehouse_nature_id' => 1, 'warehouse_type_id' => 3])->first() : null;
            $from_warehouse_id = $from_warehouse ? $from_warehouse->id : null;

            $orders['data'] = collect($orders['data'])->map(function ($data) use ($from_warehouse_id) {
                $orderData = $data->only('id', 'code', 'comment', 'pickup_id', 'order_id', 'order_status_id', 'created_at');
                $orderData['carriers'] = $data->city->activeCarriers->map(function ($carrier) {
                    return $carrier->only('id', 'title');
                });
                $orderData['user'] = $data->userCreated->map(function ($user) {
                    return [
                        "id" => $user->id,
                        "firstname" => $user->user->firstname,
                        "lastname" => $user->user->lastname,
                        "images" => $user->user->images,
                    ];
                });
                $orderData['comments'] = $data->lastOrderComments->map(function ($comment) {
                    return [
                        "id" => $comment->id,
                        "title" => $comment->title,
                        "user" => $comment->accountUser?->user,
                        "status" => $comment->orderStatus,
                    ];
                });
                $orderData['customer'] = $data->customer->only('id', 'name', 'images');
                $orderData['customer']['phones'] = $data->phones->map(function ($phone) {
                    return $phone->only('id', 'title');
                });
                $orderData['customer']['address'] = $data->addresses->sortByDesc('id')->values()->map(function ($address) {
                    return $address->only('id', 'title', 'city');
                });
                $total = 0;
                $hasOutOfStock = false;
                $orderData['products'] = $data->productVariationAttributes->map(function ($pva) use (&$total, &$hasOutOfStock, $from_warehouse_id) {
                    $total += $pva->pivot->price * $pva->pivot->quantity;
                    $currentStock = $from_warehouse_id
                        ? (float) (WarehousePva::where(['warehouse_id' => $from_warehouse_id, 'product_variation_attribute_id' => $pva->id])->value('quantity') ?? 0)
                        : (float) (WarehousePva::where('product_variation_attribute_id', $pva->id)->sum('quantity') ?? 0);
                    $isDeficit = $pva->pivot->quantity > $currentStock;
                    if ($isDeficit) {
                        $hasOutOfStock = true;
                    }
                    $productInfo = [
                        'id' => $pva->id,
                        'price' => $pva->pivot->price,
                        'quantity' => $pva->pivot->quantity,
                        'stock' => $currentStock,
                        'is_out_of_stock' => $isDeficit,
                        'images' => $pva->product->images,
                        'productType' => $pva->product->productType,
                        'product' => $pva->product->title,
                        'reference' => $pva->product->reference,
                        'attributes' => $pva->variationAttribute->childVariationAttributes->map(function ($child) {
                            return [
                                "id" => $child->attribute->id,
                                "title" => $child->attribute->title,
                                "typeAttribute" => $child->attribute->typeAttribute->title,
                            ];
                        })
                    ];
                    return $productInfo;
                });
                $orderData['has_out_of_stock'] = $hasOutOfStock;
                $orderData['total'] = $total;
                $orderData['discount'] = $data->discount;
                $orderData['brand'] = $data->brandSource->brand->only('id', 'title', 'images');
                $orderData['source'] = $data->brandSource->source->only('id', 'title', 'images');

                return $orderData;
            });
            $data['orders']['inactive'] =  $orders;
        }

        return response()->json([
            'statut' => 1,
            'data' => $data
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
                    $titleModel = Pickup::where(['id' => $value])->whereIn('account_user_id', $accountUsers)->first();
                    if (!$titleModel) {
                        $fail("not exist");
                    } elseif ($titleModel->statut == 2) {
                        $fail("not authorized");
                    }
                },
            ],
            '*.ordersToActive.*' => [
                'required',
                'int',
                function ($attribute, $value, $fail) {
                    $account = getAccountUser()->account_id;
                    $phone = Order::where(['id' => $value, 'account_id' => $account])->first();
                    if (!$phone) {
                        $fail("not exist");
                    }
                },
            ],
            '*.ordersToInactive.*' => [
                'required',
                'int',
                function ($attribute, $value, $fail) {
                    $account = getAccountUser()->account_id;
                    $phone = Order::where(['id' => $value, 'account_id' => $account])->first();
                    if (!$phone) {
                        $fail("not exist");
                    }
                },
            ],
        ]);
        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'data' => $validator->errors(),
            ], 422);
        };
        $pickups = collect($requests->except('_method'))->map(function ($request) {
            return DB::transaction(function () use ($request) {
                $pickup_only = collect($request)->only('id', 'collector_id', 'title', 'comment', 'statut', 'warehouse_id', 'carrier_id');
                $pickup = Pickup::find($pickup_only['id']);
                $pickup->update($pickup_only->all());
                $this->validatePickup(new Request($pickup->orders->pluck('id')->toArray()), $pickup);

                if (isset($request['ordersToInactive']) && !empty($request['ordersToInactive'])) {
                    $this->validatePickup(new Request($request['ordersToInactive']), $pickup, $canceled = 1);
                }

                if (isset($request['ordersToActive']) && !empty($request['ordersToActive'])) {
                    $this->validatePickup(new Request($request['ordersToActive']), $pickup);
                }

                // Always keep the pickup's exit movement synchronized with its active orders and warehouse
                if (isset($request['ordersToInactive']) || isset($request['ordersToActive']) || isset($request['warehouse_id']) || !$pickup->mouvement_id) {
                    app(\App\Services\StockMovementService::class)->syncPickupExitMovement($pickup, [
                        'force_negative_stock' => !empty($request['force_negative_stock']),
                        'override_reason' => $request['override_reason'] ?? null,
                        'account_user' => getAccountUser(),
                    ]);
                }

                return Pickup::with('orders')->find($pickup->id);
            });
        });
        return response()->json([
            'statut' => 1,
            'data' => $pickups,
        ]);
    }


    public function destroy($id)
    {
        $pickup = Pickup::find($id);
        if (!$pickup) {
            return response()->json([
                'statut' => 0,
                'data' => 'not exist',
            ], 404);
        }

        $orderIds = $pickup->orders()->pluck('id')->all();
        $afraCodes = \App\Services\AfraShippingService::afraCodes($orderIds);

        DB::transaction(function () use ($pickup, $orderIds) {
            if (!empty($orderIds)) {
                self::validatePickup(new Request($orderIds), $pickup, $canceled = 1);
                Order::whereIn('id', $orderIds)->update(['pickup_id' => null]);
            }

            if ($pickup->mouvement_id) {
                app(\App\Services\StockMovementService::class)->reverseAndDeleteMovement((int) $pickup->mouvement_id);
            }

            $pickup->delete();
        });

        if ($afraCodes) {
            app(\App\Services\AfraShippingService::class)->cancelRemovedOrders($afraCodes, getAccountUser()->id);
        }

        return response()->json([
            'statut' => 1,
            'data' => $pickup,
        ]);
    }

}

