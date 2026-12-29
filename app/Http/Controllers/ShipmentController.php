<?php


namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderPva;
use Illuminate\Http\Request;
use App\Models\AccountUser;
use App\Models\Warehouse;
use App\Models\Pickup;
use App\Models\Shipment;
use App\Models\Carrier;
use App\Models\ShipmentType;
use App\Services\AfraShippingClient;
use App\Services\AfraShippingService;
use App\Support\DateRangeNormalizer;
use App\Support\Orders\OrderStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class ShipmentController extends Controller
{
    private function accountShipmentsQuery()
    {
        $accountUserIds = AccountUser::where('account_id', getAccountUser()->account_id)->pluck('id')->toArray();

        return Shipment::whereIn('account_user_id', $accountUserIds);
    }

    /**
     * Compute order totals for a collection of orders, excluding cancelled order lines (order_status_id IN (2, 3)).
     *
     * @return array{gross: float, discount: float, shipping: float}
     */
    private function computeShipmentOrderTotals($orders): array
    {
        $ordersGross = (float) $orders->flatMap(fn ($order) => $order->orderPvas)
            ->filter(fn ($orderPva) => !in_array((int) $orderPva->order_status_id, [2, 3], true))
            ->reduce(fn ($carry, $orderPva) => $carry + ((float) $orderPva->quantity * (float) $orderPva->price), 0.0);
        $ordersDiscount = (float) $orders->sum(fn ($order) => (float) ($order->discount ?? 0));
        $ordersShipping = (float) $orders->sum(fn ($order) => (float) ($order->real_carrier_price ?? 0));

        return [
            'gross' => round($ordersGross, 2),
            'discount' => round($ordersDiscount, 2),
            'shipping' => round($ordersShipping, 2),
        ];
    }

    /**
     * Batch-compute carrier tariff variance for formatted order arrays (zero N+1).
     *
     * @param \Illuminate\Support\Collection<int, array<string, mixed>> $orderRows
     * @param \Illuminate\Support\Collection<int, Order> $orderModels
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    private function attachTariffVariance($orderRows, $orderModels, int $accountId, int $carrierId)
    {
        if ($orderRows->isEmpty() || $orderModels->isEmpty()) {
            return $orderRows;
        }

        $modelsById = $orderModels->keyBy('id');

        $cityIds = $orderModels->pluck('city_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $carrierIds = $carrierId > 0
            ? [$carrierId]
            : $orderModels->map(fn ($o) => (int) ($o->pickup?->carrier_id ?? 0))->filter()->unique()->values()->all();

        $cityTitles = $cityIds
            ? DB::table('cities')->whereIn('id', $cityIds)->pluck('title', 'id')->all()
            : [];

        $accountCarrierIdsByCarrier = [];
        $accountTariffs = [];
        $defaultTariffs = [];

        if ($carrierIds && $cityIds) {
            $accountCarrierIdsByCarrier = DB::table('account_carrier')
                ->where('account_id', $accountId)
                ->whereIn('carrier_id', $carrierIds)
                ->whereNull('deleted_at')
                ->pluck('id', 'carrier_id')
                ->all();

            $acIds = array_values($accountCarrierIdsByCarrier);
            if ($acIds) {
                $accRows = DB::table('account_carrier_city')
                    ->whereIn('account_carrier_id', $acIds)
                    ->whereIn('city_id', $cityIds)
                    ->orderBy('id')
                    ->get();
                foreach ($accRows as $row) {
                    $accountTariffs[(int) $row->account_carrier_id . ':' . (int) $row->city_id] = $row;
                }
            }

            $dcRows = DB::table('default_carriers')
                ->whereIn('carrier_id', $carrierIds)
                ->whereIn('city_id', $cityIds)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->get();
            foreach ($dcRows as $row) {
                $defaultTariffs[(int) $row->carrier_id . ':' . (int) $row->city_id] = $row;
            }
        }

        return $orderRows->map(function ($row) use ($modelsById, $carrierId, $cityTitles, $accountCarrierIdsByCarrier, $accountTariffs, $defaultTariffs) {
            $order = $modelsById->get((int) ($row['id'] ?? 0));
            if (!$order) {
                return $row;
            }

            $orderCityId = $order->city_id !== null ? (int) $order->city_id : null;
            $effectiveCarrierId = $carrierId > 0 ? $carrierId : (int) ($order->pickup?->carrier_id ?? 0);
            $isReturn = (int) $order->order_status_id === OrderStatus::RETURNED;
            $tariffField = $isReturn ? 'return' : 'price';

            $expected = null;
            $source = null;

            if ($orderCityId && $effectiveCarrierId > 0) {
                $acId = $accountCarrierIdsByCarrier[$effectiveCarrierId] ?? null;
                $accRow = $acId ? ($accountTariffs[(int) $acId . ':' . $orderCityId] ?? null) : null;
                if ($accRow && $accRow->{$tariffField} !== null) {
                    $expected = round((float) $accRow->{$tariffField}, 2);
                    $source = 'account';
                } else {
                    $dcRow = $defaultTariffs[$effectiveCarrierId . ':' . $orderCityId] ?? null;
                    if ($dcRow && $dcRow->{$tariffField} !== null) {
                        $expected = round((float) $dcRow->{$tariffField}, 2);
                        $source = 'default';
                    }
                }
            }

            $billed = (float) ($order->real_carrier_price ?? $order->carrier_price ?? 0);
            if ($expected === null) {
                $variance = null;
                $status = 'no_tariff';
            } else {
                $variance = round($billed - $expected, 2);
                $status = abs($variance) < 0.5 ? 'ok' : ($variance >= 0.5 ? 'over' : 'under');
            }

            $row['expected_tariff'] = $expected;
            $row['tariff_variance'] = $variance;
            $row['tariff_status'] = $status;
            $row['tariff_source'] = $source;
            $row['city_id'] = $orderCityId;
            $row['city_title'] = $orderCityId ? ($cityTitles[$orderCityId] ?? null) : null;

            return $row;
        });
    }

    /**
     * Compute consistent shipment cash_received vs net_paid vs remaining_balance over active Shipment transactions.
     *
     * @return array{
     *     inflows: float,
     *     withdrawals_total: float,
     *     carrier_fee_outflows: float,
     *     non_fee_outflows: float,
     *     cash_received: float,
     *     net_paid: float,
     *     adjustment_amount: float,
     *     adjustment_reason: string|null,
     *     orders_net_expected: float,
     *     remaining_balance: float
     * }
     */
    private function computeShipmentPaymentSummary(Shipment $shipment, float $ordersGross, float $ordersDiscount, float $ordersShipping): array
    {
        $transactions = $shipment->transactions()
            ->where('transaction_type', Shipment::class)
            ->where('statut', 1)
            ->whereNull('deleted_at')
            ->get(['amount', 'direction', 'category', 'transaction_type_id']);

        $inflowRows = $transactions->filter(
            fn ($t) => $t->direction === 'in' || ($t->direction === null && (int) $t->transaction_type_id === 1)
        );
        $outflowRows = $transactions->filter(
            fn ($t) => $t->direction === 'out' || ($t->direction === null && (int) $t->transaction_type_id === 2)
        );

        $inflows = (float) $inflowRows->sum('amount');
        $allOutflows = (float) $outflowRows->sum('amount');

        $hasExplicitCarrierFee = $outflowRows->contains(fn ($t) => $t->category === 'carrier_fee');
        if ($hasExplicitCarrierFee) {
            $carrierFeeOutflows = (float) $outflowRows->where('category', 'carrier_fee')->sum('amount');
        } else {
            $legacyFeeOutflows = (float) $outflowRows->where('category', 'shipment')->sum('amount');
            $carrierFeeOutflows = $ordersShipping > 0 ? min($legacyFeeOutflows, $ordersShipping) : $legacyFeeOutflows;
        }

        $nonFeeOutflows = max(0.0, $allOutflows - $carrierFeeOutflows);
        $cashReceived = round($inflows - $nonFeeOutflows, 2);
        $netPaid = round($inflows - $allOutflows, 2);
        $adjustmentAmount = round((float) ($shipment->adjustment_amount ?? 0), 2);
        $ordersNetExpected = round($ordersGross - $ordersDiscount - $ordersShipping + $adjustmentAmount, 2);
        $remainingBalance = round($ordersNetExpected - $cashReceived, 2);

        return [
            'inflows' => round($inflows, 2),
            'withdrawals_total' => round($allOutflows, 2),
            'carrier_fee_outflows' => round($carrierFeeOutflows, 2),
            'non_fee_outflows' => round($nonFeeOutflows, 2),
            'cash_received' => $cashReceived,
            'net_paid' => $netPaid,
            'adjustment_amount' => $adjustmentAmount,
            'adjustment_reason' => $shipment->adjustment_reason,
            'orders_net_expected' => $ordersNetExpected,
            'remaining_balance' => $remainingBalance,
        ];
    }

    public function index(Request $request)
    {
        // Clean, Eloquent-based index for Shipments, similar to OrderController
        $params = $request->all();
        $limit = isset($params['pagination']['per_page']) ? (int)$params['pagination']['per_page'] : 10;
        $page = isset($params['pagination']['current_page']) ? (int)$params['pagination']['current_page'] : 0;
        $sortBy = isset($params['sort']['column']) ? $params['sort']['column'] : 'created_at';
        $sortOrder = isset($params['sort']['order']) ? $params['sort']['order'] : 'desc';

        $query = $this->accountShipmentsQuery()->whereHas('childShipments');

        // Filtering
        if (!empty($params['warehouses'])) {
            $query->whereIn('warehouse_id', $params['warehouses']);
        }
        if (!empty($params['carrier_id'])) {
            $query->where('carrier_id', $params['carrier_id']);
        }
        if (!empty($params['shipment_type_id'])) {
            $query->where('shipment_type_id', $params['shipment_type_id']);
        }
        if (!empty($params['status'])) {
            $query->whereIn('statut', $params['status']);
        }
        // Add startDate and endDate filters for created_at
        [$startDate, $endDate] = DateRangeNormalizer::normalize(
            $params['startDate'] ?? null,
            $params['endDate'] ?? null,
            'startDate',
            'endDate',
        );
        if ($startDate) {
            $query->where('created_at', '>=', $startDate);
        }
        if ($endDate) {
            $query->where('created_at', '<=', $endDate);
        }
        if (!empty($params['search'])) {
            $search = $params['search'];
            $query->where(function($q) use ($search) {
                $q->where('code', 'like', "%$search%")
                  ->orWhere('title', 'like', "%$search%")
                  ->orWhereHas('carrier', function($c) use ($search) {
                      $c->where('title', 'like', "%$search%") ;
                  })
                  ->orWhereHas('warehouse', function($w) use ($search) {
                      $w->where('title', 'like', "%$search%") ;
                  });
            });
        }

        $total = $query->count();
        $shipments = $query->orderBy($sortBy, $sortOrder)
            ->skip($page * $limit)
            ->take($limit)
            ->with([
                'carrier',
                'warehouse',
                'accountUser.user',
                'shipmentType',
                'childShipments.orders.orderPvas',
                'transactions' => fn ($q) => $q->where('transaction_type', Shipment::class)->where('statut', 1),
            ])
            ->get();

        $data = $shipments->map(function ($shipment) {
            $orders = $shipment->childShipments->flatMap(function ($child) {
                return $child->orders;
            });
            $orderTotals = $this->computeShipmentOrderTotals($orders);
            $summary = $this->computeShipmentPaymentSummary(
                $shipment,
                $orderTotals['gross'],
                $orderTotals['discount'],
                $orderTotals['shipping']
            );

            return [
                'id' => $shipment->id,
                'code' => $shipment->code,
                'title' => $shipment->title,
                'statut' => $shipment->statut,
                'document_path' => $shipment->document_path,
                'has_document' => !empty($shipment->document_path),
                'created_at' => $shipment->created_at,
                'user' => [
                    'id' => $shipment->accountUser->id,
                    'firstname' => $shipment->accountUser->user->firstname,
                    'lastname' => $shipment->accountUser->user->lastname,
                    'images' => $shipment->accountUser->user->images,
                ],
                'shipment_type' => [
                    'id' => $shipment->shipmentType->id,
                    'title' => $shipment->shipmentType->title,
                ],
                'carrier' => $shipment->carrier,
                'warehouse' => $shipment->warehouse ? $shipment->warehouse->only('id', 'title') : null,
                'count' => $orders->count(),
                'total' => $orderTotals['gross'],
                'shipping' => $orderTotals['shipping'],
                'adjustment_amount' => $summary['adjustment_amount'],
                'adjustment_reason' => $summary['adjustment_reason'],
                'paid' => $summary['cash_received'],
                'net_paid' => $summary['net_paid'],
                'remaining_balance' => $summary['remaining_balance'],
                'transactions' => $shipment->transactions,
            ];
        });

        return response()->json([
            'statut' => 1,
            'total' => $total,
            'data' => $data,
        ]);
    }
    public function create(Request $request)
    {
        $request = collect($request->query())->toArray();
        $data = [];
        if (isset($request['orders']['inactive'])) {
            $requestOrders = $request['orders']['inactive'];
            $filter=[];
            if (isset($requestOrders['pagination']) ) {
                $filter['limit']=isset($requestOrders['pagination']['per_page'])?$requestOrders['pagination']['per_page']:10;
                $filter['page']=isset($requestOrders['pagination']['current_page'])?$requestOrders['pagination']['current_page']:0;
                $filter['sort']['by']=isset($requestOrders['sort'][0]['column'])?$requestOrders['sort'][0]['column']:'created_at';
                $filter['sort']['order']=isset($requestOrders['sort'][0]['order'])?$requestOrders['sort'][0]['order']:'desc';
            }

            if(!isset($filter['limit'])) $filter['limit']=10;
            if(!isset($filter['page'])) $filter['page']=0;
            if(!isset($filter['sort']['by'])) $filter['sort']['by']='created_at';
            if(!isset($filter['sort']['order'])) $filter['sort']['order']='desc';
            
            $ordersQuery = Order::orderBy($filter['sort']['by'], $filter['sort']['order'])->where('account_id', getAccountUser()->account_id);


            // Add search filter for code, customer name, customer phone, and address title
            if (!empty($requestOrders['search']) && is_string($requestOrders['search'])) {
                $search = $requestOrders['search'];
                $ordersQuery = $ordersQuery->where(function ($query) use ($search) {
                    $query->where('code', 'like', "%$search%")
                        ->orWhere('shipping_code', 'like', "%$search%")
                        ->orWhereHas('customer', function ($q2) use ($search) {
                            $q2->where('name', 'like', "%$search%")
                                ->orWhereHas('phones', function ($q3) use ($search) {
                                    $q3->where('title', 'like', "%$search%");
                                })
                                ->orWhereHas('addresses', function ($q4) use ($search) {
                                    $q4->where('title', 'like', "%$search%");
                                });
                        });
                });
            }
            $shipmentTypeId = isset($requestOrders['shipment_type_id'])
                ? (int) $requestOrders['shipment_type_id']
                : (isset($request['shipment_type_id']) ? (int) $request['shipment_type_id'] : null);
            $includeInDelivery = filter_var(
                $requestOrders['include_in_delivery'] ?? ($request['include_in_delivery'] ?? false),
                FILTER_VALIDATE_BOOLEAN
            );
            $rawOrderIds = $requestOrders['order_ids'] ?? ($request['order_ids'] ?? null);
            $orderIdsFilter = $this->parseOrderIds($rawOrderIds);

            if (!empty($orderIdsFilter)) {
                $ordersQuery = $ordersQuery->whereIn('orders.id', $orderIdsFilter);
            }

            if (isset($requestOrders['carrier'])) {
                $carrierId = (int) $requestOrders['carrier'];
                $ordersQuery = $ordersQuery->whereNull('orders.shipment_id');
                if ($carrierId === AfraShippingClient::carrierId()) {
                    AfraShippingService::scopeAfraLinked($ordersQuery);
                } else {
                    $pickupIds = Pickup::where('carrier_id', $carrierId)->pluck('id')->toArray();
                    $ordersQuery = $ordersQuery->whereIn('orders.pickup_id', $pickupIds);
                }
                $this->applyCandidateStatusFilter($ordersQuery, $shipmentTypeId, $includeInDelivery);
            } else {
                $ordersQuery = $ordersQuery->whereNull('orders.shipment_id')->whereHas('pickup');
                if ($shipmentTypeId === 1 || $shipmentTypeId === 2) {
                    $this->applyCandidateStatusFilter($ordersQuery, $shipmentTypeId, $includeInDelivery);
                } else {
                    $ordersQuery = $ordersQuery->where('orders.order_status_id', OrderStatus::IN_TROUBLE);
                }
            }
            $total = $ordersQuery->count();
            $orders = $ordersQuery
                ->skip($filter['page'] * $filter['limit'])
                ->take($filter['limit'])
                ->get();

            $orderDatas = $orders->map(function ($data) {
                $orderData = $data->only('id', 'code','shipping_code', 'comment', 'pickup', 'order_id', 'real_carrier_price', 'created_at');
                if (!$orderData['shipping_code'])
                    $orderData['shipping_code'] = "";
                $orderData['can_change'] = in_array($data->order_status_id, [1, 2, 3, 4, 5]) ? true : false;
                $orderData['user'] = $data->userCreated->map(function ($user) {
                    return [
                        "id" => $user->id,
                        "firstname" => $user->user->firstname,
                        "lastname" => $user->user->lastname,
                        "images" => $user->user->images,
                    ];
                });
                $orderData['comments'] = $data->lastOrderComments()->where('type', 'comment')->get()->map(function ($comment) {
                    return [
                        "id" => $comment->id,
                        "title" => $comment->title,
                        "user" => $comment->accountUser->user,
                        "status" => $comment->orderStatus,
                    ];
                });
                $orderData['status'] = optional($data->orderStatus)->only('id', 'title');
                $orderData['customer'] = optional($data->customer)->only('id', 'name', 'images');
                if ($orderData['customer']) {
                    $orderData['customer']['phones'] = $data->customer->activePhones->map(function ($phone) {
                        return $phone->only('id', 'title');
                    });
                    $orderData['customer']['address'] = $data->customer->activeAddresses->map(function ($address) {
                        return $address->only('id', 'title', 'city');
                    });
                }
                $totalOrder = 0;
                $orderData['products'] = ($data->order_status_id==2 ? $data->inactiveOrderPvas : $data->activeOrderPvas)->map(function ($actfOrderPva) use (&$totalOrder) {
                    $totalOrder += $actfOrderPva->price * $actfOrderPva->quantity;
                    $attributes = $actfOrderPva->ProductVariationAttribute->variationAttribute->childVariationAttributes->map(function ($child) {
                        return $child->attribute->code;
                    })->toArray();
                    $productInfo = [
                        'id' => $actfOrderPva->productVariationAttribute->product->id,
                        'order_pva' => $actfOrderPva->id,
                        'price' => $actfOrderPva->price,
                        'quantity' => $actfOrderPva->quantity,
                        'damaged_quantity' => (float) ($actfOrderPva->damaged_quantity ?? 0),
                        'images' => $actfOrderPva->productVariationAttribute->product->images->sortByDesc('created_at')->values(),
                        'productType' => $actfOrderPva->productVariationAttribute->product->productType,
                        'product' => $actfOrderPva->productVariationAttribute->product->title . " " . implode('-', $attributes),
                        'reference' => $actfOrderPva->productVariationAttribute->product->reference,
                        'attributes' => $actfOrderPva->productVariationAttribute->variationAttribute->childVariationAttributes->map(function ($child) {
                            return [
                                "id" => $child->attribute->id,
                                "title" => $child->attribute->title,
                                "typeAttribute" => $child->attribute->typeAttribute->title,
                            ];
                        }),
                    ];
                    return $productInfo;
                });
                $orderData['total'] = $totalOrder;
                $orderData['discount'] = $data->discount;
                $orderData['carrier_price'] = $data->carrier_price;
                $orderData['real_carrier_price'] = $data->real_carrier_price;
                $orderData['brand'] = optional(optional($data->brandSource)->brand)->only('id', 'title', 'images');
                
                $orderData['source'] = optional(optional($data->brandSource)->source)->only('id', 'title', 'images');
                return $orderData;
            });
            $orderDatas = $this->attachTariffVariance(
                $orderDatas,
                $orders,
                (int) getAccountUser()->account_id,
                isset($requestOrders['carrier']) ? (int) $requestOrders['carrier'] : 0
            );
            $inactiveOrders = [
                'statut' => 1,
                'data' => $orderDatas,
                'per_page' => (string)($filter['limit'] ?? 10),
                'current_page' => (int)($filter['page'] ?? 0) + 1,
                'total' => $total,
            ];
            $inactiveOrders['meta'] = [
                'total' => $inactiveOrders['total'],
                'per_page' => $inactiveOrders['per_page'],
                'current_page' => $inactiveOrders['current_page'],
            ];
            $data['orders']['inactive'] = $inactiveOrders;
        }
       
        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }
    public static function validateShip(Request $request, $shipment, $canceled = 0, $isRetour = 0)
    {
        $comment = ($isRetour == 1) ? ($shipment->statut == 0 ? ['id' => 53, "title" => "en attente de Validation"] : ['id' => 53, "title" => "Validée"]) : ($shipment->statut == 0 ? ['id' => 51, "title" => "en attente de Validation"] : ['id' => 51, "title" => "Validée"]);
        $shipmentId = $shipment->id;
        
        $datas = collect($request)->map(function ($order) use ($shipmentId, $comment,$canceled) {
            $orderModel = Order::find($order['id']);
            if ($canceled == 1) {
                $lastComment = $orderModel->orderComments()->whereNotIn('order_status_id', [5, 6, 7, 8, 9, 10, 11])->orderByDesc('created_at')->first();
                $comment=($lastComment) ? ['id' => $lastComment->comment_id, "title" => "Retirer d'un bon de sortie"] : ['id' => 29, "title" => 'En cours'];
            }
            return [
                'id' => $orderModel->id,
                'shipment_id' => $canceled==1 ? null : $shipmentId,
                'real_carrier_price' => isset($order['carrier_price']) ? $order['carrier_price'] : 0,
                'discount' => isset($order['discount']) ? $order['discount'] : $orderModel->discount,
                'comment' => $comment
            ];
        })->values()->all();

        $orders = OrderController::update(new Request($datas), $local = 1);
        return $orders;
    }

    private static function persistReturnDamagedQuantities(array $ordersPayload): void
    {
        foreach ($ordersPayload as $orderData) {
            if (!is_array($orderData)) {
                continue;
            }
            $orderId = $orderData['id'] ?? null;
            $products = $orderData['products'] ?? null;
            if (!$orderId || !is_array($products)) {
                continue;
            }

            foreach ($products as $product) {
                if (!is_array($product) || !array_key_exists('damaged_quantity', $product)) {
                    continue;
                }

                $orderPva = null;
                if (!empty($product['order_pva'])) {
                    $orderPva = OrderPva::where('order_id', (int) $orderId)
                        ->where('id', (int) $product['order_pva'])
                        ->first();
                } elseif (!empty($product['product_variation_attribute_id'])) {
                    $orderPva = OrderPva::where('order_id', (int) $orderId)
                        ->where('product_variation_attribute_id', (int) $product['product_variation_attribute_id'])
                        ->first();
                } elseif (!empty($product['id'])) {
                    $orderPva = OrderPva::where('order_id', (int) $orderId)
                        ->where('product_variation_attribute_id', (int) $product['id'])
                        ->first();
                    if (!$orderPva) {
                        $orderPva = OrderPva::where('order_id', (int) $orderId)
                            ->whereHas('productVariationAttribute', fn ($q) => $q->where('product_id', (int) $product['id']))
                            ->first();
                    }
                }

                if (!$orderPva) {
                    continue;
                }

                $qty = (float) $orderPva->quantity;
                $damaged = min($qty, max(0.0, (float) $product['damaged_quantity']));
                $orderPva->update(['damaged_quantity' => $damaged]);
            }
        }
    }

    public static function store(Request $requests)
    {
        $warehouse = Warehouse::find(0);
        $validator = Validator::make($requests->except('_method'), [
            '*.carrier_id' => [ // Validate title field
                function ($attribute, $value, $fail) { // Custom validation rule
                    $titleModel = Carrier::where(['id' => $value])->first();
                    if (!$titleModel) {
                        $fail("not exist");
                    }
                },
            ],
            '*.shipment_type_id' => [ // Validate title field
                function ($attribute, $value, $fail) use ($requests) { // Custom validation rule
                    $index = str_replace(['*', '.shipment_type_id'], '', $attribute);
                    $carrierId = $requests->input("{$index}.carrier_id");
                    $isCarrier = 0;
                    if ($carrierId) {
                        $isCarrier = 1;
                    }
                    $idModel = ShipmentType::where(['id' => $value, 'is_carrier' => $isCarrier])->first();
                    if (!$idModel) {
                        $fail("not exist");
                    }
                },
            ],
            '*.warehouse_id' => [
                'required',
                'int',
                function ($attribute, $value, $fail) use (&$warehouse) {
                    $account = getAccountUser()->account_id;
                    $warehouse = Warehouse::where(['id' => $value, 'account_id' => $account])->first();
                    if (!$warehouse) {
                        $fail("not exist");
                    }
                },
            ],
            '*.adjustment_amount' => 'nullable|numeric|min:-999999.99|max:999999.99',
            '*.adjustment_reason' => 'nullable|string|max:255',
            '*.orders.*.id' => [
                'required',
                'int',
                /*function ($attribute, $value, $fail) use ($requests) {
                    //récupérer l'id dial carrier bach n verifie les commandes dialo
                    $index = str_replace(['*', '.orders'], '-', $attribute);
                    $requestIndex = explode("-", $index);
                    $carrierId = $requests->input("{$requestIndex[0]}.carrier_id");
                    $account = getAccountUser()->account_id;
                    $order = Order::where(['id' => $value, 'account_id' => $account, 'shipment_id' => null])->whereIn('pickup_id', Pickup::where('carrier_id', $carrierId)->get()->pluck('id')->toArray())->first();

                    if (!$order) {
                        $fail("not exist");
                    }
                },*/
            ],
        ]);
        $storeItems = $requests->except('_method');
        $validator->after(function ($v) use ($storeItems) {
            foreach ($storeItems as $index => $item) {
                if (!is_array($item)) {
                    continue;
                }
                $adj = (float) ($item['adjustment_amount'] ?? 0);
                if (abs($adj) > 0 && trim((string) ($item['adjustment_reason'] ?? '')) === '') {
                    $v->errors()->add("{$index}.adjustment_reason", 'An adjustment reason is required when adjustment_amount is non-zero.');
                }
            }
        });
        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'data' => $validator->errors(),
            ], 422);
        };
        $shipments = collect($requests->except('_method'))->map(function ($request) {
                $request["account_user_id"] = getAccountUser()->id;
                $account_id = getAccountUser()->account_id;
                $request['code'] = DefaultCodeController::getAccountCode('Shipment', $account_id);
                $shipment_only = collect($request)->only('code', 'title', 'warehouse_id', 'comment', 'adjustment_amount', 'adjustment_reason', 'document_path', 'carrier_id', 'statut', 'account_user_id', 'shipment_type_id', 'created_at', 'updated_at')->all();
                $shipment_only['adjustment_amount'] = round((float) ($shipment_only['adjustment_amount'] ?? 0), 2);
                $shipment_only['adjustment_reason'] = abs($shipment_only['adjustment_amount']) > 0
                    ? trim((string) ($shipment_only['adjustment_reason'] ?? ''))
                    : null;
                $shipment = Shipment::create($shipment_only);
                $shipmentType = ShipmentType::find($request['shipment_type_id']);
                $shipmentChild = Shipment::create([
                    'code' => $shipment->code . $shipmentType->code,
                    'shipment_type_id' => $shipmentType->id,
                    'warehouse_id' => $shipment->warehouse_id,
                    'carrier_id' => $shipment->carrier_id,
                    'statut' => $shipment->statut,
                    'account_user_id' => $shipment->account_user_id,
                    'shipment_id' => $shipment->id,
                    'created_at' => $shipment->created_at,
                    'updated_at' => $shipment->updated_at,
                    'is_return' => ($shipmentType->id == 2) ? 1 : 0,
                ]);
                if (isset($request['orders'])) {
                    self::validateShip(new Request($request['orders']), $shipmentChild, $canceled = 0, $isRetour = ($shipmentType->id == 2) ? 1 : 0);
                    if ($shipment->shipment_type_id == 2) {
                        self::persistReturnDamagedQuantities($request['orders']);
                        app(\App\Services\StockMovementService::class)->syncReturnShipmentMovement($shipmentChild, (int) $shipment->warehouse_id);
                    }
                    if ($shipment->shipment_type_id == 1) {
                        $carrierTotal = 0;
                        $total = 0;
                        foreach ($request['orders'] as $orderData) {
                            $order=Order::find($orderData['id']);
                            $carrierTotal += $order->real_carrier_price;
                            $order->activeOrderPvas->map(function ($pva) use (&$total) {
                                $total += $pva->price * $pva->quantity;
                            });
                            $total-=$order->discount;
                        }
                        
                        $transactionData[] = [
                            "type" => "shipment",
                            "category" => "carrier_fee",
                            "amount" => $carrierTotal,
                            "transaction_type_id" => 2,
                            "transaction_id" => $shipment->id
                        ];
                        if (isset($request['given_amount']))
                            if ($request['given_amount'] != 0)
                                $transactionData[] = [
                                    "type" => "shipment",
                                    "amount" => $request['given_amount'],
                                    "transaction_type_id" => 1,
                                    "transaction_id" => $shipment->id
                                ];
                        TransactionController::store(new Request($transactionData));
                    }
                }
                $shipment = Shipment::with('childShipments.orders')->find($shipment->id);
                return $shipment;
        });
        return response()->json([
            'statut' => 1,
            'data' => $shipments,
        ]);
    }

    public function edit(Request $request, $id)
    {
        $request = collect($request->query())->toArray();
                
        $data = [];
        $shipment = $this->accountShipmentsQuery()->with(['warehouse', 'carrier', 'accountUser.user'])->find($id);
        if (!$shipment)
            return response()->json([
                'statut' => 0,
                'data' => 'not exist'
            ], 404);
        if (isset($request['shipmentInfo'])) {
            $shipmentOrderModels = $shipment->childShipments->flatMap(fn ($childShipment) => $childShipment->orders);
            $formattedShipmentOrders = $shipmentOrderModels->map(function ($order) {
                    $orderData = $order->only('id', 'code', 'pickup_id', 'comment', 'order_id', 'created_at');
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
                        "user" => $comment->accountUser->user,
                        "status" => $comment->orderStatus,
                    ];
                });
                $orderData['customer'] = $order->customer->only('id', 'name', 'images');
                $orderData['customer']['phones'] = $order->activePhones->map(function ($phone) {
                    return $phone->only('id', 'title');
                });
                $orderData['customer']['address'] = $order->activeAddresses->map(function ($address) {
                    return $address->only('id', 'title', 'city');
                });
                $total = 0;
                $orderData['products'] = $order->activePvas->map(function ($pva) use (&$total) {
                    $total += $pva->pivot->price * $pva->pivot->quantity;
                    $productInfo = [
                        'id' => $pva->id,
                        'price' => $pva->pivot->price,
                        'quantity' => $pva->pivot->quantity,
                        'damaged_quantity' => (float) ($pva->pivot->damaged_quantity ?? 0),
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
                $orderData['discount'] = $order->discount;
                $orderData['real_carrier_price'] = $order->real_carrier_price;
                $orderData['brand'] = $order->brandSource->brand->only('id', 'title', 'images');
                $orderData['source'] = $order->brandSource->source->only('id', 'title', 'images');
                return $orderData;
            });
            $shipment['orders'] = $this->attachTariffVariance(
                $formattedShipmentOrders,
                $shipmentOrderModels,
                (int) getAccountUser()->account_id,
                (int) ($shipment->carrier_id ?? 0)
            );
            $data["shipmentInfo"]['data']  = $shipment;
        }
        // Add transaction.active to response if present in request
        if (isset($request['transactions']['active'])) {
            $txReq = is_array($request['transactions']['active']) ? $request['transactions']['active'] : [];
            $txPerPage = isset($txReq['pagination']['per_page'])
                ? (int) $txReq['pagination']['per_page']
                : (isset($txReq['per_page']) ? (int) $txReq['per_page'] : 10);
            $txPerPage = max(1, min(200, $txPerPage));
            $txPage = isset($txReq['pagination']['current_page'])
                ? (int) $txReq['pagination']['current_page']
                : (isset($txReq['current_page']) ? (int) $txReq['current_page'] : 0);
            $txPage = max(0, $txPage);
            $txSortOrder = strtolower((string) ($txReq['sort'][0]['order'] ?? $txReq['sort']['order'] ?? 'desc')) === 'asc'
                ? 'asc'
                : 'desc';

            $txQuery = $shipment->transactions()
                ->where('transaction_type', Shipment::class)
                ->where('statut', 1);
            $txTotal = (clone $txQuery)->count();

            $activeTransactions = $txQuery
                ->with('transactionType')
                ->orderBy('created_at', $txSortOrder)
                ->orderBy('id', $txSortOrder)
                ->skip($txPage * $txPerPage)
                ->take($txPerPage)
                ->get()
                ->map(function ($transaction) {
                    return [
                        'id' => $transaction->id,
                        'code' => $transaction->code,
                        'amount' => $transaction->amount !== null ? (float) $transaction->amount : null,
                        'direction' => $transaction->direction,
                        'category' => $transaction->category,
                        'transaction_type_id' => $transaction->transaction_type_id,
                        'transaction_type' => $transaction->transactionType ? $transaction->transactionType->only('id', 'title') : null,
                        'statut' => $transaction->statut,
                        'created_at' => $transaction->created_at,
                        'updated_at' => $transaction->updated_at,
                    ];
                });

            $shipment->loadMissing('childShipments.orders.orderPvas');
            $ordersForSummary = $shipment->childShipments->flatMap(fn ($child) => $child->orders);
            $orderTotals = $this->computeShipmentOrderTotals($ordersForSummary);
            $summary = $this->computeShipmentPaymentSummary(
                $shipment,
                $orderTotals['gross'],
                $orderTotals['discount'],
                $orderTotals['shipping']
            );

            $data['transactions']['active'] = [
                'statut' => 1,
                'data' => $activeTransactions,
                'total' => $txTotal,
                'per_page' => $txPerPage,
                'current_page' => $txPage + 1,
                'summary' => [
                    'net_paid' => $summary['net_paid'],
                    'cash_received' => $summary['cash_received'],
                    'withdrawals_total' => $summary['withdrawals_total'],
                    'adjustment_amount' => $summary['adjustment_amount'],
                    'adjustment_reason' => $summary['adjustment_reason'],
                    'orders_net_expected' => $summary['orders_net_expected'],
                    'remaining_balance' => $summary['remaining_balance'],
                ],
            ];
        }
        if (isset($request['orders']['all'])) {
            $requestOrders = $request['orders']['all'];
            $filter = [];
            if (isset($requestOrders['pagination'])) {
                $filter['limit'] = isset($requestOrders['pagination']['per_page']) ? $requestOrders['pagination']['per_page'] : 10;
                $filter['page'] = isset($requestOrders['pagination']['current_page']) ? $requestOrders['pagination']['current_page'] : 0;
                $filter['sort']['by'] = isset($requestOrders['sort'][0]['column']) ? $requestOrders['sort'][0]['column'] : 'created_at';
                $filter['sort']['order'] = isset($requestOrders['sort'][0]['order']) ? $requestOrders['sort'][0]['order'] : 'desc';
            }

            if (!isset($filter['limit'])) $filter['limit'] = 10;
            if (!isset($filter['page'])) $filter['page'] = 0;
            if (!isset($filter['sort']['by'])) $filter['sort']['by'] = 'created_at';
            if (!isset($filter['sort']['order'])) $filter['sort']['order'] = 'desc';

            $ordersQuery = Order::orderBy($filter['sort']['by'], $filter['sort']['order'])
                ->where('account_id', getAccountUser()->account_id);

            if (!empty($requestOrders['search']) && is_string($requestOrders['search'])) {
                $search = $requestOrders['search'];
                $ordersQuery = $ordersQuery->where(function ($query) use ($search) {
                    $query->where('code', 'like', "%$search%")
                        ->orWhere('shipping_code', 'like', "%$search%")
                        ->orWhereHas('customer', function ($q2) use ($search) {
                            $q2->where('name', 'like', "%$search%")
                                ->orWhereHas('phones', function ($q3) use ($search) {
                                    $q3->where('title', 'like', "%$search%");
                                })
                                ->orWhereHas('addresses', function ($q4) use ($search) {
                                    $q4->where('title', 'like', "%$search%");
                                });
                        });
                });
            }
            $includeInDelivery = filter_var(
                $requestOrders['include_in_delivery'] ?? ($request['include_in_delivery'] ?? false),
                FILTER_VALIDATE_BOOLEAN
            );
            $orderIdsFilter = $this->parseOrderIds($requestOrders['order_ids'] ?? ($request['order_ids'] ?? null));
            if (!empty($orderIdsFilter)) {
                $ordersQuery = $ordersQuery->whereIn('orders.id', $orderIdsFilter);
            }
            $ordersQuery = $ordersQuery->whereNull('orders.shipment_id');
            if ((int) $shipment->carrier_id === AfraShippingClient::carrierId()) {
                AfraShippingService::scopeAfraLinked($ordersQuery);
            } else {
                $pickupIds = Pickup::where('carrier_id', $shipment->carrier_id)->pluck('id')->toArray();
                $ordersQuery = $ordersQuery->whereIn('orders.pickup_id', $pickupIds);
            }
            $this->applyCandidateStatusFilter($ordersQuery, (int) $shipment->shipment_type_id, $includeInDelivery);

            $total = $ordersQuery->count();
            $orders = $ordersQuery
                ->skip($filter['page'] * $filter['limit'])
                ->take($filter['limit'])
                ->get();

            $orderDatas = $orders->map(function ($data) {
                $orderData = $data->only('id', 'code', 'shipping_code', 'comment', 'pickup', 'order_id', 'real_carrier_price', 'created_at');
                if (!$orderData['shipping_code'])
                    $orderData['shipping_code'] = "";
                $orderData['can_change'] = in_array($data->order_status_id, [1, 2, 3, 4, 5]) ? true : false;
                $orderData['user'] = $data->userCreated->map(function ($user) {
                    return [
                        "id" => $user->id,
                        "firstname" => $user->user->firstname,
                        "lastname" => $user->user->lastname,
                        "images" => $user->user->images,
                    ];
                });
                $orderData['comments'] = $data->lastOrderComments()->where('type', 'comment')->get()->map(function ($comment) {
                    return [
                        "id" => $comment->id,
                        "title" => $comment->title,
                        "user" => $comment->accountUser->user,
                        "status" => $comment->orderStatus,
                    ];
                });
                $orderData['status'] = $data->orderStatus->only('id', 'title');
                $orderData['customer'] = $data->customer->only('id', 'name', 'images');
                $orderData['customer']['phones'] = $data->customer->activePhones->map(function ($phone) {
                    return $phone->only('id', 'title');
                });
                $orderData['customer']['address'] = $data->customer->activeAddresses->map(function ($address) {
                    return $address->only('id', 'title', 'city');
                });
                $totalOrder = 0;
                $orderData['products'] = (in_array($data->order_status_id, [2, 3]) ? $data->inactiveOrderPvas : $data->activeOrderPvas)->map(function ($actfOrderPva) use (&$totalOrder) {
                    $totalOrder += $actfOrderPva->price * $actfOrderPva->quantity;
                    $attributes = $actfOrderPva->ProductVariationAttribute->variationAttribute->childVariationAttributes->map(function ($child) {
                        return $child->attribute->code;
                    })->toArray();
                    $productInfo = [
                        'id' => $actfOrderPva->productVariationAttribute->product->id,
                        'order_pva' => $actfOrderPva->id,
                        'price' => $actfOrderPva->price,
                        'quantity' => $actfOrderPva->quantity,
                        'damaged_quantity' => (float) ($actfOrderPva->damaged_quantity ?? 0),
                        'images' => $actfOrderPva->productVariationAttribute->product->images->sortByDesc('created_at')->values(),
                        'productType' => $actfOrderPva->productVariationAttribute->product->productType,
                        'product' => $actfOrderPva->productVariationAttribute->product->title . " " . implode('-', $attributes),
                        'reference' => $actfOrderPva->productVariationAttribute->product->reference,
                        'attributes' => $actfOrderPva->productVariationAttribute->variationAttribute->childVariationAttributes->map(function ($child) {
                            return [
                                "id" => $child->attribute->id,
                                "title" => $child->attribute->title,
                                "typeAttribute" => $child->attribute->typeAttribute->title,
                            ];
                        }),
                    ];
                    return $productInfo;
                });
                $orderData['total'] = $totalOrder;
                $orderData['discount'] = $data->discount;
                $orderData['carrier_price'] = $data->carrier_price;
                $orderData['real_carrier_price'] = $data->real_carrier_price;
                $orderData['brand'] = $data->brandSource->brand->only('id', 'title', 'images');
                $orderData['source'] = $data->brandSource->source->only('id', 'title', 'images');
                return $orderData;
            });
            $orderDatas = $this->attachTariffVariance(
                $orderDatas,
                $orders,
                (int) getAccountUser()->account_id,
                (int) ($shipment->carrier_id ?? 0)
            );

            $ordersAll = [
                'statut' => 1,
                'data' => $orderDatas,
                'per_page' => (string)($filter['limit'] ?? 10),
                'current_page' => (int)($filter['page'] ?? 0) + 1,
                'total' => $total,
            ];
            $ordersAll['meta'] = [
                'total' => $ordersAll['total'],
                'per_page' => $ordersAll['per_page'],
                'current_page' => $ordersAll['current_page'],
            ];

            $data['orders']['all'] = $ordersAll;
        }
        if (isset($request['orders']['active'])) {
            $requestOrders = $request['orders']['active'];
            $filter=[];
            if (isset($requestOrders['pagination']) ) {
                $filter['limit']=isset($requestOrders['pagination']['per_page'])?$requestOrders['pagination']['per_page']:10;
                $filter['page']=isset($requestOrders['pagination']['current_page'])?$requestOrders['pagination']['current_page']:0;
                $filter['sort']['by']=isset($requestOrders['sort'][0]['column'])?$requestOrders['sort'][0]['column']:'created_at';
                $filter['sort']['order']=isset($requestOrders['sort'][0]['order'])?$requestOrders['sort'][0]['order']:'desc';
            }

            if(!isset($filter['limit'])) $filter['limit']=10;
            if(!isset($filter['page'])) $filter['page']=0;
            if(!isset($filter['sort']['by'])) $filter['sort']['by']='created_at';
            if(!isset($filter['sort']['order'])) $filter['sort']['order']='desc';
            $ordersQuery = Order::orderBy($filter['sort']['by'], $filter['sort']['order'])->where('account_id', getAccountUser()->account_id);


            // Add search filter for code, customer name, customer phone, and address title
            if (!empty($requestOrders['search']) && is_string($requestOrders['search'])) {
                $search = $requestOrders['search'];
                $ordersQuery = $ordersQuery->where(function ($query) use ($search) {
                    $query->where('code', 'like', "%$search%")
                        ->orWhere('shipping_code', 'like', "%$search%")
                        ->orWhereHas('customer', function ($q2) use ($search) {
                            $q2->where('name', 'like', "%$search%")
                                ->orWhereHas('phones', function ($q3) use ($search) {
                                    $q3->where('title', 'like', "%$search%");
                                })
                                ->orWhereHas('addresses', function ($q4) use ($search) {
                                    $q4->where('title', 'like', "%$search%");
                                });
                        });
                });
            }
            // Keep all orders already attached to this shipment visible regardless of status.
            if (isset($requestOrders['carrier'])) {
                $carrierId = (int) $requestOrders['carrier'];
                if ($carrierId === AfraShippingClient::carrierId()) {
                    AfraShippingService::scopeAfraLinked($ordersQuery);
                } else {
                    $ordersQuery = $ordersQuery->whereHas('pickup', function ($q) use ($carrierId) {
                        $q->where('carrier_id', $carrierId);
                    });
                }
            }
            $ordersQuery = $ordersQuery->whereIn('shipment_id', $shipment->childShipments->pluck('id')->toArray());
            $total = $ordersQuery->count();
            $orders = $ordersQuery
                ->skip($filter['page'] * $filter['limit'])
                ->take($filter['limit'])
                ->get();

            $orderDatas = $orders->map(function ($data) {
                $orderData = $data->only('id', 'code','shipping_code', 'comment', 'pickup', 'order_id', 'real_carrier_price', 'created_at');
                if (!$orderData['shipping_code'])
                    $orderData['shipping_code'] = "";
                $orderData['can_change'] = in_array($data->order_status_id, [1, 2, 3, 4, 5]) ? true : false;
                $orderData['user'] = $data->userCreated->map(function ($user) {
                    return [
                        "id" => $user->id,
                        "firstname" => $user->user->firstname,
                        "lastname" => $user->user->lastname,
                        "images" => $user->user->images,
                    ];
                });
                $orderData['comments'] = $data->lastOrderComments()->where('type', 'comment')->get()->map(function ($comment) {
                    return [
                        "id" => $comment->id,
                        "title" => $comment->title,
                        "user" => $comment->accountUser->user,
                        "status" => $comment->orderStatus,
                    ];
                });
                $orderData['customer'] = $data->customer->only('id', 'name', 'images');
                $orderData['customer']['phones'] = $data->customer->phones->map(function ($phone) {
                    return $phone->only('id', 'title');
                });
                $orderData['customer']['address'] = $data->customer->addresses->map(function ($address) {
                    return $address->only('id', 'title', 'city');
                });
                $totalOrder = 0;
                $orderData['products'] = ($data->order_status_id==2 ? $data->inactiveOrderPvas : $data->activeOrderPvas)->map(function ($actfOrderPva) use (&$totalOrder) {
                    $totalOrder += $actfOrderPva->price * $actfOrderPva->quantity;
                    $attributes = $actfOrderPva->ProductVariationAttribute->variationAttribute->childVariationAttributes->map(function ($child) {
                        return $child->attribute->code;
                    })->toArray();
                    $productInfo = [
                        'id' => $actfOrderPva->productVariationAttribute->product->id,
                        'order_pva' => $actfOrderPva->id,
                        'price' => $actfOrderPva->price,
                        'quantity' => $actfOrderPva->quantity,
                        'damaged_quantity' => (float) ($actfOrderPva->damaged_quantity ?? 0),
                        'images' => $actfOrderPva->productVariationAttribute->product->images->sortByDesc('created_at')->values(),
                        'productType' => $actfOrderPva->productVariationAttribute->product->productType,
                        'product' => $actfOrderPva->productVariationAttribute->product->title . " " . implode('-', $attributes),
                        'reference' => $actfOrderPva->productVariationAttribute->product->reference,
                        'attributes' => $actfOrderPva->productVariationAttribute->variationAttribute->childVariationAttributes->map(function ($child) {
                            return [
                                "id" => $child->attribute->id,
                                "title" => $child->attribute->title,
                                "typeAttribute" => $child->attribute->typeAttribute->title,
                            ];
                        }),
                    ];
                    return $productInfo;
                });
                $orderData['total'] = $totalOrder;
                $orderData['discount'] = $data->discount;
                $orderData['carrier_price'] = $data->carrier_price;
                $orderData['brand'] = $data->brandSource->brand->only('id', 'title', 'images');
                
                $orderData['source'] = $data->brandSource->source->only('id', 'title', 'images');
                return $orderData;
            });
            $orderDatas = $this->attachTariffVariance(
                $orderDatas,
                $orders,
                (int) getAccountUser()->account_id,
                (int) ($shipment->carrier_id ?? 0)
            );
            $data['orders']['active'] =  [
                'statut' => 1,
                'data' => $orderDatas,
                'per_page' => (string)($filter['limit'] ?? 10),
                'current_page' => (int)($filter['page'] ?? 0) + 1,
                'total' => $total,
            ];
        }
        if (isset($request['orders']['inactive'])) {
            $requestOrders = $request['orders']['inactive'];
            $filter=[];
            if (isset($requestOrders['pagination']) ) {
                $filter['limit']=isset($requestOrders['pagination']['per_page'])?$requestOrders['pagination']['per_page']:10;
                $filter['page']=isset($requestOrders['pagination']['current_page'])?$requestOrders['pagination']['current_page']:0;
                $filter['sort']['by']=isset($requestOrders['sort'][0]['column'])?$requestOrders['sort'][0]['column']:'created_at';
                $filter['sort']['order']=isset($requestOrders['sort'][0]['order'])?$requestOrders['sort'][0]['order']:'desc';
            }

            if(!isset($filter['limit'])) $filter['limit']=10;
            if(!isset($filter['page'])) $filter['page']=0;
            if(!isset($filter['sort']['by'])) $filter['sort']['by']='created_at';
            if(!isset($filter['sort']['order'])) $filter['sort']['order']='desc';
            $ordersQuery = Order::orderBy($filter['sort']['by'], $filter['sort']['order'])->where('account_id', getAccountUser()->account_id);

            // Add search filter for code, customer name, customer phone, and address title
            if (!empty($requestOrders['search']) && is_string($requestOrders['search'])) {
                $search = $requestOrders['search'];
                $ordersQuery = $ordersQuery->where(function ($query) use ($search) {
                    $query->where('code', 'like', "%$search%")
                        ->orWhere('shipping_code', 'like', "%$search%")
                        ->orWhereHas('customer', function ($q2) use ($search) {
                            $q2->where('name', 'like', "%$search%")
                                ->orWhereHas('phones', function ($q3) use ($search) {
                                    $q3->where('title', 'like', "%$search%");
                                })
                                ->orWhereHas('addresses', function ($q4) use ($search) {
                                    $q4->where('title', 'like', "%$search%");
                                });
                        });
                });
            }
            $includeInDelivery = filter_var(
                $requestOrders['include_in_delivery'] ?? ($request['include_in_delivery'] ?? false),
                FILTER_VALIDATE_BOOLEAN
            );
            $orderIdsFilter = $this->parseOrderIds($requestOrders['order_ids'] ?? ($request['order_ids'] ?? null));
            if (!empty($orderIdsFilter)) {
                $ordersQuery = $ordersQuery->whereIn('orders.id', $orderIdsFilter);
            }
            if (isset($requestOrders['carrier'])) {
                $carrierId = (int) $requestOrders['carrier'];
                if ($carrierId === AfraShippingClient::carrierId()) {
                    AfraShippingService::scopeAfraLinked($ordersQuery);
                } else {
                    $ordersQuery = $ordersQuery->whereHas('pickup', function ($q) use ($carrierId) {
                        $q->where('carrier_id', $carrierId);
                    });
                }
            } else {
                $carrierId = (int) $shipment->carrier_id;
                if ($carrierId === AfraShippingClient::carrierId()) {
                    AfraShippingService::scopeAfraLinked($ordersQuery);
                } else {
                    $ordersQuery = $ordersQuery->whereHas('pickup');
                }
            }
            $ordersQuery = $ordersQuery->whereNull('orders.shipment_id');
            $this->applyCandidateStatusFilter($ordersQuery, (int) $shipment->shipment_type_id, $includeInDelivery);
            $total = $ordersQuery->count();
            $orders = $ordersQuery
                ->skip($filter['page'] * $filter['limit'])
                ->take($filter['limit'])
                ->get();

            $orderDatas = $orders->map(function ($data) {
                $orderData = $data->only('id', 'code','shipping_code', 'comment', 'pickup', 'order_id', 'real_carrier_price', 'created_at');
                if (!$orderData['shipping_code'])
                    $orderData['shipping_code'] = "";
                $orderData['can_change'] = in_array($data->order_status_id, [1, 2, 3, 4, 5]) ? true : false;
                $orderData['user'] = $data->userCreated->map(function ($user) {
                    return [
                        "id" => $user->id,
                        "firstname" => $user->user->firstname,
                        "lastname" => $user->user->lastname,
                        "images" => $user->user->images,
                    ];
                });
                $orderData['comments'] = $data->lastOrderComments()->where('type', 'comment')->get()->map(function ($comment) {
                    return [
                        "id" => $comment->id,
                        "title" => $comment->title,
                        "user" => $comment->accountUser->user,
                        "status" => $comment->orderStatus,
                    ];
                });
                $orderData['customer'] = $data->customer->only('id', 'name', 'images');
                $orderData['customer']['phones'] = $data->customer->phones->map(function ($phone) {
                    return $phone->only('id', 'title');
                });
                $orderData['customer']['address'] = $data->customer->addresses->map(function ($address) {
                    return $address->only('id', 'title', 'city');
                });
                $totalOrder = 0;
                $orderData['products'] = ($data->order_status_id==2 ? $data->inactiveOrderPvas : $data->activeOrderPvas)->map(function ($actfOrderPva) use (&$totalOrder) {
                    $totalOrder += $actfOrderPva->price * $actfOrderPva->quantity;
                    $attributes = $actfOrderPva->ProductVariationAttribute->variationAttribute->childVariationAttributes->map(function ($child) {
                        return $child->attribute->code;
                    })->toArray();
                    $productInfo = [
                        'id' => $actfOrderPva->productVariationAttribute->product->id,
                        'order_pva' => $actfOrderPva->id,
                        'price' => $actfOrderPva->price,
                        'quantity' => $actfOrderPva->quantity,
                        'damaged_quantity' => (float) ($actfOrderPva->damaged_quantity ?? 0),
                        'images' => $actfOrderPva->productVariationAttribute->product->images->sortByDesc('created_at')->values(),
                        'productType' => $actfOrderPva->productVariationAttribute->product->productType,
                        'product' => $actfOrderPva->productVariationAttribute->product->title . " " . implode('-', $attributes),
                        'reference' => $actfOrderPva->productVariationAttribute->product->reference,
                        'attributes' => $actfOrderPva->productVariationAttribute->variationAttribute->childVariationAttributes->map(function ($child) {
                            return [
                                "id" => $child->attribute->id,
                                "title" => $child->attribute->title,
                                "typeAttribute" => $child->attribute->typeAttribute->title,
                            ];
                        }),
                    ];
                    return $productInfo;
                });
                $orderData['total'] = $totalOrder;
                $orderData['discount'] = $data->discount;
                $orderData['carrier_price'] = $data->carrier_price;
                $orderData['brand'] = $data->brandSource->brand->only('id', 'title', 'images');
                
                $orderData['source'] = $data->brandSource->source->only('id', 'title', 'images');
                return $orderData;
            });
            $orderDatas = $this->attachTariffVariance(
                $orderDatas,
                $orders,
                (int) getAccountUser()->account_id,
                (int) ($requestOrders['carrier'] ?? $shipment->carrier_id ?? 0)
            );
            $data['orders']['inactive'] =  [
                'statut' => 1,
                'data' => $orderDatas,
                'per_page' => (string)($filter['limit'] ?? 10),
                'current_page' => (int)($filter['page'] ?? 0) + 1,
                'total' => $total,
            ];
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
                    $account_id = getAccountUser()->account_id;
                    $accountUsers = AccountUser::where(['account_id' => $account_id, 'statut' => 1])->get()->pluck('id')->toArray();
                    $titleModel = Shipment::where(['id' => $value])->whereIn('account_user_id', $accountUsers)->first();
                    if (!$titleModel) {
                        $fail("not exist");
                    } elseif ($titleModel->statut == 2) {
                        $fail("not authorized");
                    }
                },
            ],
            '*.carrier_id' => [
                function ($attribute, $value, $fail) {
                    $account_id = getAccountUser()->account_id;
                    $titleModel = Carrier::where(['id' => $value])->where('account_id', $account_id)->first();
                    if (!$titleModel) {
                        $fail("not exist");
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
                        $fail("not exist");
                    }
                },
            ],
            '*.adjustment_amount' => 'nullable|numeric|min:-999999.99|max:999999.99',
            '*.adjustment_reason' => 'nullable|string|max:255',
            '*.ordersToActive.*' => [
                /*function ($attribute, $value, $fail) use ($requests) {
                    $index = str_replace(['*', '.orders'], '-', $attribute);
                    $requestIndex = explode("-", $index);
                    $carrierId = $requests->input("{$requestIndex[0]}.carrier_id");
                    $id = $requests->input("{$requestIndex[0]}.id");
                    $ship = Shipment::find($id);
                    $account = getAccountUser()->account_id;
                    $order = Order::where(['id' => $value, 'account_id' => $account, 'shipment_id' => null])->orWhereIn('shipment_id', $ship->childShipments->pluck('id')->toArray())->whereNot('shipment_id', null)->first();
                    if (!$order) {
                        $fail("not exist" . $id);
                    } else {
                        if ($order->shipment->carrier_id !== $carrierId)
                            $fail("not exist");
                    }
                },*/
            ],
            '*.ordersToUpdate.*' => [
                function ($attribute, $value, $fail) use ($requests) {
                    $index = str_replace(['*', '.orders'], '-', $attribute);
                    $requestIndex = explode("-", $index);
                    $carrierId = $requests->input("{$requestIndex[0]}.carrier_id");
                    $id = $requests->input("{$requestIndex[0]}.id");
                    $ship = Shipment::find($id);
                    $orderId = is_array($value) ? ($value['id'] ?? null) : $value;
                    $account = getAccountUser()->account_id;
                    $order = Order::where('id', $orderId)
                        ->where('account_id', $account)
                        ->where(function ($q) use ($ship) {
                            $q->whereNull('shipment_id');
                            if ($ship) {
                                $q->orWhereIn('shipment_id', $ship->childShipments->pluck('id')->toArray());
                            }
                        })
                        ->first();
                    if (!$order) {
                        $fail("not exist" . $id);
                    } elseif ($carrierId && $order->shipment && (int) $order->shipment->carrier_id !== (int) $carrierId) {
                        $fail("not exist");
                    }
                },
            ],
            '*.ordersToInactive.*' => [
                'int',
                function ($attribute, $value, $fail) use ($requests) {
                    $index = str_replace(['*', '.orders'], '-', $attribute);
                    $requestIndex = explode("-", $index);
                    $carrierId = $requests->input("{$requestIndex[0]}.carrier_id");
                    $id = $requests->input("{$requestIndex[0]}.id");
                    $ship = Shipment::find($id);
                    $account = getAccountUser()->account_id;
                    $order = Order::where(['id' => $value, 'account_id' => $account])->whereIn('shipment_id', $ship->childShipments->pluck('id')->toArray())->whereNot('shipment_id', null)->first();
                    if (!$order) {
                        $fail("not exist");
                    } else {
                        if ($order->shipment->carrier_id !== $carrierId)
                            $fail("not exist");
                    }
                },
            ],
        ]);
        $updateItems = $requests->except('_method');
        $validator->after(function ($v) use ($updateItems) {
            foreach ($updateItems as $index => $item) {
                if (!is_array($item) || !array_key_exists('adjustment_amount', $item)) {
                    continue;
                }
                $adj = (float) ($item['adjustment_amount'] ?? 0);
                if (abs($adj) > 0 && trim((string) ($item['adjustment_reason'] ?? '')) === '') {
                    $v->errors()->add("{$index}.adjustment_reason", 'An adjustment reason is required when adjustment_amount is non-zero.');
                }
            }
        });
        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'data' => $validator->errors(),
            ], 422);
        };

        $shipments = collect($requests->except('_method'))->map(function ($request) {
            $shipment_only = collect($request)->only('warehouse_id', 'carrier_id', 'title', 'comment', 'adjustment_amount', 'adjustment_reason', 'statut')->all();
            if (array_key_exists('adjustment_amount', $shipment_only)) {
                $shipment_only['adjustment_amount'] = round((float) ($shipment_only['adjustment_amount'] ?? 0), 2);
                if (abs($shipment_only['adjustment_amount']) > 0) {
                    $shipment_only['adjustment_reason'] = trim((string) ($shipment_only['adjustment_reason'] ?? ''));
                } else {
                    $shipment_only['adjustment_reason'] = null;
                }
            }
            $shipment = $this->accountShipmentsQuery()->findOrFail($request['id']);
            $shipment->update($shipment_only);
            $shipmentChild = $shipment->childShipments->first();

            // --- Handle type 1 (delivery) shipment order changes ---
            if ($shipmentChild && $shipmentChild->statut == 1 && $shipment->shipment_type_id == 1) {
                $carrierTotal = 0;
                $total = 0;
                $transactionData = [];
                
                if(isset($request['ordersToActive'])){
                    // one call for the whole list: validateShip already loops over every order
                    $this->validateShip(new Request($request['ordersToActive']), $shipmentChild, $isRetour = 0);
                    foreach ($request['ordersToActive'] as $orderData) {
                        $order=Order::find($orderData['id']);
                        $carrierTotal += $order->real_carrier_price;
                        $order->activeOrderPvas->map(function ($pva) use (&$total) {
                            $total += $pva->price * $pva->quantity;
                        });
                        $total-=$order->discount;
                    }
                }
                if(isset($request['ordersToUpdate'])){
                    foreach ($request['ordersToUpdate'] as $orderData) {
                        $order=Order::find($orderData['id']);
                        $carrierTotal += $orderData['carrier_price']-$order->real_carrier_price;
                    }
                    $this->validateShip(new Request($request['ordersToUpdate']), $shipmentChild, $isRetour = 0);
                }
                if(isset($request['ordersToInactive'])){
                    $ordersToInactive=[];
                    foreach ($request['ordersToInactive'] as $orderId) {
                        $order=Order::find($orderId);
                        $ordersToInactive[]=["id"=>$order->id];
                        $carrierTotal -= $order->real_carrier_price;
                        $totalOrder=0;
                        $order->activeOrderPvas->map(function ($pva) use (&$totalOrder) {
                            $totalOrder -= $pva->price * $pva->quantity;
                        });
                        $totalOrder-=$order->discount;
                        $total -= $totalOrder;
                    }
                    $this->validateShip(new Request($ordersToInactive), $shipmentChild, $canceled = 1, $isRetour = 0);
                }
                if($carrierTotal!=0){
                    $transactionData[] = [
                        "type" => "shipment",
                        "category" => "carrier_fee",
                        "amount" => $carrierTotal,
                        "transaction_type_id" =>2,
                        "transaction_id" => $shipment->id
                    ];
                }
                if (isset($request['given_amount']))
                    if ($request['given_amount'] != 0)
                        $transactionData[] = [
                            "type" => "shipment",
                            "amount" => $request['given_amount'],
                            "transaction_type_id" => 1,
                            "transaction_id" => $shipment->id
                        ];
                if (!empty($transactionData)) {
                    TransactionController::store(new Request($transactionData));
                }
            }

            // --- Handle type 2 (return) shipment: persist damaged quantities & sync normal/quarantine stock ---
            if ($shipmentChild && $shipment->shipment_type_id == 2 && (isset($request['ordersToInactive']) || isset($request['ordersToActive']) || isset($request['ordersToUpdate']) || isset($request['warehouse_id']))) {

                // Remove inactive orders from shipment child and reset damaged_quantity.
                if (!empty($request['ordersToInactive'])) {
                    OrderPva::whereIn('order_id', $request['ordersToInactive'])->update(['damaged_quantity' => 0]);
                    $ordersToInactiveFormatted = array_map(fn($id) => ['id' => $id], $request['ordersToInactive']);
                    $this->validateShip(new Request($ordersToInactiveFormatted), $shipmentChild, $canceled = 1, $isRetour = 1);
                }

                // Add new active orders to shipment child and persist line-level damaged quantities.
                if (!empty($request['ordersToActive'])) {
                    $this->validateShip(new Request($request['ordersToActive']), $shipmentChild, $canceled = 0, $isRetour = 1);
                    self::persistReturnDamagedQuantities($request['ordersToActive']);
                }

                // Update line-level damaged quantities on existing orders in this return shipment.
                if (!empty($request['ordersToUpdate'])) {
                    self::persistReturnDamagedQuantities($request['ordersToUpdate']);
                }

                app(\App\Services\StockMovementService::class)->syncReturnShipmentMovement($shipmentChild, (int) ($request['warehouse_id'] ?? $shipment->warehouse_id));
            }

            if ($shipmentChild) {
                $childUpdates = collect($request)->only('warehouse_id', 'carrier_id', 'statut')->all();
                if (!empty($childUpdates)) {
                    $shipmentChild->update($childUpdates);
                }
            }

            $shipment = $this->accountShipmentsQuery()->with('childShipments.orders')->find($shipment->id);
            return $shipment;
        });
        return response()->json([
            'statut' => 1,
            'data' => $shipments,
        ]);
    }

    public function printShipment($id)
    {
        $shipment = $this->accountShipmentsQuery()->with([
            'carrier',
            'transactions' => fn ($q) => $q->where('transaction_type', Shipment::class)->where('statut', 1)->with('transactionType'),
            'childShipments.orders.customer',
            'childShipments.orders.orderPvas'
        ])->find($id);

        if (!$shipment) {
            return response()->json([
                'statut' => 0,
                'data' => 'not exist'
            ], 404);
        }

        $orders = $shipment->childShipments->flatMap(function ($childShipment) {
            return $childShipment->orders;
        })->values();

        $ordersData = $orders->map(function ($order) {
            $orderTotal = (float) $order->orderPvas
                ->filter(fn ($pva) => !in_array((int) $pva->order_status_id, [2, 3], true))
                ->sum(function ($pva) {
                    return (float) $pva->price * (float) $pva->quantity;
                });
            $discount = (float) ($order->discount ?? 0);
            $carrierPrice = (float) ($order->real_carrier_price ?? 0);

            return [
                'id' => $order->id,
                'code' => $order->code,
                'shipping_code' => $order->shipping_code,
                'customer' => $order->customer ? $order->customer->only('id', 'name') : null,
                'total' => round($orderTotal, 2),
                'discount' => round($discount, 2),
                'carrier_price' => round($carrierPrice, 2),
                'net' => round($orderTotal - $discount - $carrierPrice, 2),
            ];
        })->values();

        $transactionsData = $shipment->transactions->map(function ($transaction) {
            return [
                'id' => $transaction->id,
                'amount' => (float) $transaction->amount,
                'direction' => $transaction->direction,
                'category' => $transaction->category,
                'transaction_type_id' => $transaction->transaction_type_id,
                'transaction_type' => $transaction->transactionType ? $transaction->transactionType->only('id', 'title') : null,
                'created_at' => $transaction->created_at,
            ];
        })->values();

        $orderTotals = $this->computeShipmentOrderTotals($orders);
        $summary = $this->computeShipmentPaymentSummary(
            $shipment,
            $orderTotals['gross'],
            $orderTotals['discount'],
            $orderTotals['shipping']
        );

        return response()->json([
            'statut' => 1,
            'data' => [
                'shipment' => $shipment->only('id', 'code', 'title', 'created_at', 'statut', 'adjustment_amount', 'adjustment_reason'),
                'carrier' => $shipment->carrier,
                'orders' => $ordersData,
                'transactions' => $transactionsData,
                'totals' => [
                    'orders_gross_total' => $orderTotals['gross'],
                    'orders_discount_total' => $orderTotals['discount'],
                    'orders_shipping_total' => $orderTotals['shipping'],
                    'adjustment_amount' => $summary['adjustment_amount'],
                    'adjustment_reason' => $summary['adjustment_reason'],
                    'orders_net_total' => $summary['orders_net_expected'],
                    'cash_received' => $summary['cash_received'],
                    'net_paid' => $summary['net_paid'],
                    'transactions_impact' => $summary['cash_received'],
                    'total_amount' => $summary['remaining_balance'],
                ],
            ],
        ]);
    }

    public function printShipmentPdf($id)
    {
        $shipment = $this->accountShipmentsQuery()->with([
            'carrier',
            'transactions' => fn ($q) => $q->where('transaction_type', Shipment::class)->where('statut', 1)->with('transactionType'),
            'childShipments.orders.customer',
            'childShipments.orders.orderPvas'
        ])->find($id);

        if (!$shipment) {
            return response()->json([
                'statut' => 0,
                'data' => 'not exist'
            ], 404);
        }

        $orders = $shipment->childShipments->flatMap(function ($childShipment) {
            return $childShipment->orders;
        })->values();

        $ordersData = $orders->map(function ($order) {
            $orderTotal = (float) $order->orderPvas
                ->filter(fn ($pva) => !in_array((int) $pva->order_status_id, [2, 3], true))
                ->sum(function ($pva) {
                    return (float) $pva->price * (float) $pva->quantity;
                });
            $discount = (float) ($order->discount ?? 0);
            $carrierPrice = (float) ($order->real_carrier_price ?? 0);

            return [
                'id' => $order->id,
                'code' => $order->code,
                'shipping_code' => $order->shipping_code,
                'customer' => $order->customer ? $order->customer->name : '-',
                'total' => round($orderTotal, 2),
                'discount' => round($discount, 2),
                'carrier_price' => round($carrierPrice, 2),
                'net' => round($orderTotal - $discount - $carrierPrice, 2),
            ];
        })->values();

        $transactionsData = $shipment->transactions->map(function ($transaction) {
            return [
                'id' => $transaction->id,
                'amount' => (float) $transaction->amount,
                'transaction_type_id' => $transaction->transaction_type_id,
                'transaction_type' => $transaction->transactionType ? $transaction->transactionType->title : '-',
                'created_at' => $transaction->created_at,
            ];
        })->values();

        $orderTotals = $this->computeShipmentOrderTotals($orders);
        $summary = $this->computeShipmentPaymentSummary(
            $shipment,
            $orderTotals['gross'],
            $orderTotals['discount'],
            $orderTotals['shipping']
        );

        $ordersNetTotal = $summary['orders_net_expected'];
        $transactionsImpact = $summary['cash_received'];
        $totalAmount = $summary['remaining_balance'];

        $carrierTitle = $shipment->carrier ? htmlspecialchars($shipment->carrier->title) : 'N/A';
        $shipmentCode = htmlspecialchars((string) $shipment->code);
        $shipmentTitle = htmlspecialchars((string) ($shipment->title ?? ''));

        $ordersRows = '';
        foreach ($ordersData as $order) {
            $ordersRows .= '<tr>'
                . '<td>' . htmlspecialchars((string) $order['id']) . '</td>'
                . '<td>' . htmlspecialchars((string) $order['code']) . '</td>'
                . '<td>' . htmlspecialchars((string) ($order['shipping_code'] ?? '')) . '</td>'
                . '<td>' . htmlspecialchars((string) $order['customer']) . '</td>'
                . '<td style="text-align:right;">' . number_format((float) $order['total'], 2, '.', ' ') . '</td>'
                . '<td style="text-align:right;">' . number_format((float) $order['discount'], 2, '.', ' ') . '</td>'
                . '<td style="text-align:right;">' . number_format((float) $order['net'], 2, '.', ' ') . '</td>'
                . '</tr>';
        }

        $transactionsRows = '';
        foreach ($transactionsData as $transaction) {
            $transactionsRows .= '<tr>'
                . '<td>' . htmlspecialchars((string) $transaction['id']) . '</td>'
                . '<td>' . htmlspecialchars((string) $transaction['transaction_type']) . '</td>'
                . '<td style="text-align:right;">' . number_format((float) $transaction['amount'], 2, '.', ' ') . '</td>'
                . '<td>' . htmlspecialchars((string) $transaction['created_at']) . '</td>'
                . '</tr>';
        }

        $adjustmentRow = $summary['adjustment_amount'] != 0.0
            ? '<p><strong>Adjustment:</strong> ' . number_format((float) $summary['adjustment_amount'], 2, '.', ' ')
                . ($summary['adjustment_reason'] ? ' (' . htmlspecialchars((string) $summary['adjustment_reason']) . ')' : '')
                . '</p>'
            : '';

        $html = '
            <h2>Shipment Print</h2>
            <p><strong>Code:</strong> ' . $shipmentCode . '</p>
            <p><strong>Title:</strong> ' . $shipmentTitle . '</p>
            <p><strong>Carrier:</strong> ' . $carrierTitle . '</p>

            <h3>Orders</h3>
            <table width="100%" border="1" cellspacing="0" cellpadding="6">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Code</th>
                        <th>Shipping Code</th>
                        <th>Customer</th>
                        <th>Total</th>
                        <th>Discount</th>
                        <th>Net</th>
                    </tr>
                </thead>
                <tbody>' . $ordersRows . '</tbody>
            </table>

            <h3 style="margin-top:16px;">Transactions</h3>
            <table width="100%" border="1" cellspacing="0" cellpadding="6">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Type</th>
                        <th>Amount</th>
                        <th>Date</th>
                    </tr>
                </thead>
                <tbody>' . $transactionsRows . '</tbody>
            </table>

            <h3 style="margin-top:16px;">Totals</h3>
            ' . $adjustmentRow . '
            <p><strong>Orders Net Total:</strong> ' . number_format((float) $ordersNetTotal, 2, '.', ' ') . '</p>
            <p><strong>Transactions Impact:</strong> ' . number_format((float) $transactionsImpact, 2, '.', ' ') . '</p>
            <p><strong>Total Amount:</strong> ' . number_format((float) $totalAmount, 2, '.', ' ') . '</p>
        ';

        $mpdf = new \Mpdf\Mpdf([
            'mode' => 'utf-8',
            'orientation' => 'P',
            'margin_left' => 10,
            'margin_right' => 10,
            'margin_top' => 10,
            'margin_bottom' => 10,
        ]);

        $mpdf->WriteHTML($html);
        $pdfContent = $mpdf->Output('', 'S');

        return response()->json([
            'statut' => 1,
            'data' => base64_encode($pdfContent),
            'filename' => 'shipment-' . $shipment->id . '.pdf',
        ]);
    }


    public function downloadDocument($id)
    {
        $shipment = $this->accountShipmentsQuery()->where('id', $id)->first();
        if (!$shipment) {
            return response()->json([
                'statut' => 0,
                'message' => 'Règlement non trouvé'
            ], 404);
        }

        if (!$shipment->document_path || !Storage::disk('public')->exists($shipment->document_path)) {
            return response()->json([
                'statut' => 0,
                'message' => 'Aucune facture originale rattachée à ce règlement.'
            ], 404);
        }

        $filename = 'Facture-' . ($shipment->code ?: $shipment->id) . '.pdf';
        return Storage::disk('public')->response($shipment->document_path, $filename, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    /**
     * Uploads or replaces the PDF document attached to an account-owned shipment.
     */
    public function uploadDocument(Request $request, $id)
    {
        $shipment = $this->accountShipmentsQuery()->find($id);
        if (!$shipment) {
            return response()->json([
                'statut'  => 0,
                'message' => 'Bon introuvable.',
            ], 404);
        }

        $request->validate([
            'file' => 'required|file|mimes:pdf|max:10240',
        ]);

        if ($shipment->document_path && Storage::disk('public')->exists($shipment->document_path)) {
            Storage::disk('public')->delete($shipment->document_path);
        }

        $path = $request->file('file')->store('shipments/returns', 'public');
        $shipment->document_path = $path;
        $shipment->save();

        return response()->json([
            'statut' => 1,
            'data'   => [
                'document_path' => $path,
                'has_document'  => true,
            ],
        ]);
    }

    /**
     * Generic carrier- and account-scoped lookup for scanning returned parcels.
     */
    public function lookupReturn(Request $request)
    {
        $validated = $request->validate([
            'carrier_id'          => 'required|integer|min:1',
            'code'                => 'required|string|max:64',
            'include_in_delivery' => 'sometimes|boolean',
        ]);

        $accountId = (int) getAccountUser()->account_id;
        $carrierId = (int) $validated['carrier_id'];
        $code = trim($validated['code']);

        $query = Order::with([
            'customer.activePhones',
            'customer.activeAddresses.city',
            'city',
            'orderStatus',
            'pickup',
            'activeOrderPvas.productVariationAttribute.product.images',
            'activeOrderPvas.productVariationAttribute.variationAttribute.childVariationAttributes.attribute.typeAttribute',
        ])
            ->where('orders.account_id', $accountId)
            ->where(fn ($q) => $q->where('orders.code', $code)->orWhere('orders.shipping_code', $code));

        if ($carrierId === AfraShippingClient::carrierId()) {
            AfraShippingService::scopeAfraLinked($query);
        } else {
            $query->whereHas('pickup', fn ($q) => $q->where('carrier_id', $carrierId));
        }

        $order = $query->first();
        if (!$order) {
            return response()->json([
                'statut' => 1,
                'data'   => [
                    'found'   => false,
                    'message' => 'Aucune commande trouvée pour ce transporteur avec ce code.',
                ],
            ]);
        }

        if ($order->shipment_id !== null || in_array((int) $order->order_status_id, [OrderStatus::DELIVERED, OrderStatus::PAID], true)) {
            return response()->json([
                'statut' => 1,
                'data'   => [
                    'found'   => false,
                    'message' => 'La commande '.$order->code.' est déjà livrée, payée ou rattachée à un bon.',
                ],
            ]);
        }

        $isInDelivery = (int) $order->order_status_id === OrderStatus::IN_DELIVERY;
        $warning = $isInDelivery
            ? 'Attention : cette commande est encore « En cours » (livraison non clôturée).'
            : null;

        $totalOrder = 0.0;
        $products = $order->activeOrderPvas->map(function ($actfOrderPva) use (&$totalOrder) {
            $totalOrder += (float) $actfOrderPva->price * (float) $actfOrderPva->quantity;
            $pva = $actfOrderPva->productVariationAttribute;
            $codes = $pva?->variationAttribute?->childVariationAttributes
                ?->map(fn ($child) => $child->attribute?->code)
                ->filter()
                ->toArray() ?? [];

            return [
                'id'               => $pva?->product?->id,
                'order_pva'        => $actfOrderPva->id,
                'price'            => $actfOrderPva->price,
                'quantity'         => $actfOrderPva->quantity,
                'damaged_quantity' => (float) ($actfOrderPva->damaged_quantity ?? 0),
                'images'           => $pva?->product?->images?->sortByDesc('created_at')->values() ?? [],
                'product'          => trim(($pva?->product?->title ?? 'Produit').($codes ? ' '.implode('-', $codes) : '')),
                'reference'        => $pva?->product?->reference,
                'attributes'       => $pva?->variationAttribute?->childVariationAttributes?->map(fn ($child) => [
                    'id'            => $child->attribute?->id,
                    'title'         => $child->attribute?->title,
                    'typeAttribute' => $child->attribute?->typeAttribute?->title,
                ])->values() ?? [],
            ];
        })->values();

        return response()->json([
            'statut' => 1,
            'data'   => [
                'found'          => true,
                'warning'        => $warning,
                'is_in_delivery' => $isInDelivery,
                'order'          => [
                    'id'                 => (int) $order->id,
                    'code'               => $order->code,
                    'shipping_code'      => $order->shipping_code ?: '',
                    'status_id'          => (int) $order->order_status_id,
                    'status'             => $order->orderStatus?->only('id', 'title'),
                    'city'               => $order->city?->title,
                    'pickup'             => $order->pickup?->only('id', 'code', 'carrier_id'),
                    'total'              => round($totalOrder, 2),
                    'discount'           => (float) $order->discount,
                    'carrier_price'      => (float) $order->carrier_price,
                    'real_carrier_price' => (float) $order->real_carrier_price,
                    'customer'           => $order->customer ? [
                        'id'      => $order->customer->id,
                        'name'    => $order->customer->name,
                        'phones'  => $order->customer->activePhones->map(fn ($p) => $p->only('id', 'title'))->values(),
                        'address' => $order->customer->activeAddresses->map(fn ($a) => $a->only('id', 'title', 'city'))->values(),
                    ] : null,
                    'products'           => $products,
                ],
            ],
        ]);
    }

    private function applyCandidateStatusFilter($query, ?int $shipmentTypeId, bool $includeInDelivery): void
    {
        if ($shipmentTypeId === 1) {
            $query->where('orders.order_status_id', OrderStatus::DELIVERED);
        } elseif ($shipmentTypeId === 2) {
            $statuses = $includeInDelivery
                ? [OrderStatus::IN_DELIVERY, OrderStatus::IN_TROUBLE, OrderStatus::RETURNED]
                : [OrderStatus::IN_TROUBLE, OrderStatus::RETURNED];
            $query->whereIn('orders.order_status_id', $statuses);
        }
    }

    private function parseOrderIds(mixed $raw): array
    {
        if (is_array($raw)) {
            return array_values(array_unique(array_filter(array_map('intval', $raw), fn ($id) => $id > 0)));
        }
        if (is_string($raw) && trim($raw) !== '') {
            return array_values(array_unique(array_filter(
                array_map('intval', explode(',', $raw)),
                fn ($id) => $id > 0
            )));
        }

        return [];
    }

    public function destroy($id)
    {
        $shipment = $this->accountShipmentsQuery()->with('childShipments')->find($id);
        if (!$shipment) {
            return response()->json([
                'statut' => 0,
                'data' => 'not exist',
            ], 404);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($shipment) {
            foreach ($shipment->childShipments as $child) {
                Order::where('shipment_id', $child->id)->update(['shipment_id' => null]);
                if ($child->mouvement_id) {
                    app(\App\Services\StockMovementService::class)->reverseAndDeleteMovement((int) $child->mouvement_id);
                }
                if ($child->damaged_mouvement_id) {
                    app(\App\Services\StockMovementService::class)->reverseAndDeleteMovement((int) $child->damaged_mouvement_id);
                }
                $child->delete();
            }

            Order::where('shipment_id', $shipment->id)->update(['shipment_id' => null]);
            if ($shipment->mouvement_id) {
                app(\App\Services\StockMovementService::class)->reverseAndDeleteMovement((int) $shipment->mouvement_id);
            }
            if ($shipment->damaged_mouvement_id) {
                app(\App\Services\StockMovementService::class)->reverseAndDeleteMovement((int) $shipment->damaged_mouvement_id);
            }
            $shipment->delete();
        });

        return response()->json([
            'statut' => 1,
            'data' => $shipment,
        ]);
    }
}
