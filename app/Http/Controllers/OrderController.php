<?php

namespace App\Http\Controllers;

use Barryvdh\DomPDF\Facade\Pdf as PDF;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use App\Models\Customer;
use App\Support\Orders\OrderOwnership;
use App\Support\Orders\DuplicateOrderGuard;
use App\Support\Orders\OrderAge;
use App\Support\Orders\OrderListFilters;
use App\Support\Orders\OrderPayment;
use App\Support\Orders\OrderQueues;
use App\Support\Orders\OrderReasons;
use App\Support\Orders\ReturnRules;
use App\Support\Orders\OrderStatus as OrderStatusId;
use App\Support\Orders\StatusTransitions;
use App\Services\OrderConfirmationSettingsService;
use App\Models\OrderComment;
use Illuminate\Validation\ValidationException;
use App\Models\Source;
use App\Models\CustomerType;
use App\Models\City;
use App\Models\Pickup;
use App\Models\Region;
use App\Models\Comment;
use App\Models\Country;
use App\Models\Sector;
use App\Models\ProductVariationAttribute;
use App\Models\OrderPva;
use App\Models\Offer;
use App\Models\Warehouse;
use App\Models\WarehousePva;
use App\Models\SupplierOrderPva;
use Illuminate\Http\Request;
use App\Models\Supplier;
use App\Models\Brand;
use App\Models\Taxonomy;
use App\Models\Phone;
use App\Models\Order;
use App\Models\Product;
use App\Models\Account;
use App\Services\GoogleSheetsService;
use App\Services\AfraShippingService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{

    public function index(Request $request)
    {

        $request = collect($request->query())->toArray();
        // a page is at most 100 rows, whatever the client asks for
        $filter = [
            'limit' => max(1, min(100, (int) ($request['pagination']['per_page'] ?? 10))),
            'page' => max(0, (int) ($request['pagination']['current_page'] ?? 0)),
        ];

        // the sort column goes into SQL: only these are accepted
        $sortable = ['id', 'code', 'shipping_code', 'created_at', 'updated_at', 'order_status_id', 'carrier_price', 'discount', 'total', 'callback_at', 'status_age'];
        $sortBy = in_array($request['sort'][0]['column'] ?? null, $sortable, true) ? $request['sort'][0]['column'] : 'created_at';
        $sortOrder = strtolower((string) ($request['sort'][0]['order'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        // a workspace queue (confirmation.new, tracking.stuck...): an unknown one is an error, not "all orders"
        $queue = $request['queue'] ?? null;
        if ($queue !== null && ! OrderQueues::exists($queue)) {
            return response()->json(['statut' => 0, 'message' => 'Unknown queue.'], 422);
        }

        // filters shared with the workspace counters (OrderWorkspaceController::queueCounts)
        $ordersQuery = OrderListFilters::query($request);

        if ($queue !== null) {
            OrderQueues::apply($ordersQuery, $queue, OrderListFilters::ageOptions($request));
        }

        if ($sortBy === 'total') {
            $totalSubquery = OrderPva::selectRaw('SUM(price * quantity)')
                ->whereColumn('order_pva.order_id', 'orders.id')
                ->whereNotIn('order_pva.order_status_id', [2, 3]);

            $ordersQuery->select('orders.*')
                ->selectSub($totalSubquery, 'total_value')
                ->orderBy('total_value', $sortOrder);
        } elseif ($sortBy === 'status_age') {
            $ordersQuery->orderByRaw(OrderAge::daysSql() . ' ' . $sortOrder);
        } else {
            $ordersQuery->orderBy('orders.' . $sortBy, $sortOrder);
        }

        $total = $ordersQuery->count();
        $orders = $ordersQuery
            ->withAvg([
                'reviewAnswers as review_score' => function ($query) {
                    $query->whereHas('question', function ($q) {
                        $q->where('type', 'stars');
                    });
                }
            ], 'answer_value')
            ->with([
                'parentOrder.orderStatus',
                'parentOrder.pickup',
                'parentOrder.shipment.shipmentType',
                'childOrders.orderStatus',
                'childOrders.pickup',
                'childOrders.shipment.shipmentType',
                'pickup.carrier.images',
                'shipment.shipmentType',
                'orderStatus',
                'review.answers.question',
                'review.user',
                // everything the rows below read is loaded here, once for the whole page
                'userCreated.user.images',
                'lastOrderComments' => fn ($q) => $q->where('type', 'comment')->with(['accountUser.user', 'orderStatus']),
                'customer.images',
                'customer.phones',
                'customer.addresses.city',
                'brandSource.brand.images',
                'brandSource.source.images',
                'paymentType',
                'paymentMethod',
                'assignee.user',
                'claimer.user',
                'afraOperation',
                'woocommerceOrderLink.store',
                ...self::orderPvaPaths('activeOrderPvas'),
                ...self::orderPvaPaths('inactiveOrderPvas'),
            ])
            ->skip($filter['page'] * $filter['limit'])
            ->take($filter['limit'])
            ->get();

        if (!function_exists('calculateTotalOrderScores')) {
            require_once app_path('Helpers/OrderScoreHelper.php');
        }
        $scores = calculateTotalOrderScores($orders->pluck('id')->all());

        // days in the current status and unanswered calls (from the history), for the page only:
        // one query, not a subquery per filtered row
        $history = $orders->isEmpty() ? collect() : Order::whereIn('orders.id', $orders->pluck('id'))
            ->selectRaw('orders.id, ' . OrderAge::daysSql() . ' as days, ' . OrderReasons::attemptsSql() . ' as attempts')
            ->get()->keyBy('id');

        $allPvaIds = $orders->flatMap(function ($order) {
            $pvas = in_array((int) $order->order_status_id, [2, 3], true)
                ? ($order->inactiveOrderPvas->isNotEmpty() ? $order->inactiveOrderPvas : $order->activeOrderPvas)
                : $order->activeOrderPvas;
            return $pvas->pluck('product_variation_attribute_id');
        })->filter()->unique()->values()->all();

        $accountId = getAccountUser()?->account_id;
        $confirmationSettings = app(OrderConfirmationSettingsService::class)->forAccount((int) $accountId);
        $pagePvaStocks = self::pvaStockAndTrouble($allPvaIds, $accountId);
        $pageCustomerMetrics = \App\Services\CustomerIdentityService::batchCustomerMetrics(
            $orders->pluck('customer_id')->filter()->unique()->values()->all()
        );

        $datas = $orders->map(function ($data) use ($scores, $history, $pagePvaStocks, $pageCustomerMetrics, $confirmationSettings) {
            $orderData = $data->only('id', 'code', 'shipping_code', 'note', 'order_id', 'type', 'created_at', 'updated_at', 'pickup_id', 'shipment_id');
            $orderData['reference'] = $data->code;

            // Include parent and child basic relationship info to map the lineage using eager loading
            if ($data->parentOrder) {
                $orderData['parent_order'] = $data->parentOrder->only('id', 'code', 'type', 'pickup_id', 'shipment_id');
                $orderData['parent_order']['status'] = $data->parentOrder->orderStatus ? $data->parentOrder->orderStatus->only('id', 'title') : null;
                $orderData['parent_order']['pickup'] = $data->parentOrder->pickup ? $data->parentOrder->pickup->only('id', 'code', 'title') : null;
                if ($data->parentOrder->shipment) {
                    $orderData['parent_order']['shipment'] = $data->parentOrder->shipment->only('id', 'code', 'title');
                    $orderData['parent_order']['shipment']['type'] = $data->parentOrder->shipment->shipmentType ? $data->parentOrder->shipment->shipmentType->only('id', 'code', 'title') : null;
                } else {
                    $orderData['parent_order']['shipment'] = null;
                }
            } else {
                $orderData['parent_order'] = null;
            }

            // Find any child orders that were created from this order (e.g. returns/exchanges)
            $orderData['child_orders'] = $data->childOrders->map(function ($child) {
                $childData = $child->only('id', 'code', 'type', 'pickup_id', 'shipment_id');
                $childData['status'] = $child->orderStatus ? $child->orderStatus->only('id', 'title') : null;
                $childData['pickup'] = $child->pickup ? $child->pickup->only('id', 'code', 'title') : null;
                if ($child->shipment) {
                    $childData['shipment'] = $child->shipment->only('id', 'code', 'title');
                    $childData['shipment']['type'] = $child->shipment->shipmentType ? $child->shipment->shipmentType->only('id', 'code', 'title') : null;
                } else {
                    $childData['shipment'] = null;
                }
                return $childData;
            });

            // Calculate score dynamically from account_user_order_status and order_comment tables
            $orderData['score'] = $scores[$data->id] ?? 0;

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
            $orderData['comments'] = $data->lastOrderComments->map(function ($comment) {
                $data = [
                    "id" => $comment->id,
                    "comment" => $comment->comment_id,
                    "title" => $comment->title,
                    "created_at" => $comment->created_at,
                    "user" => $comment->accountUser?->user,
                    "status" => $comment->orderStatus?->only('id', 'title', 'statut'),
                ];
                $data["status"]['created_at'] = $comment->created_at;
                return $data;
            });
            if ($data->customer) {
                $cm = $pageCustomerMetrics[$data->customer->id] ?? [
                    'delivered_count' => 0,
                    'returned_count' => 0,
                    'pending_count' => 0,
                    'cancelled_count' => 0,
                    'total_orders' => 0,
                    'lifetime_value' => 0.0,
                    'delivery_rate' => null,
                    'return_rate' => 0.0,
                    'tier' => 'Regular',
                    'is_high_value_risky' => false,
                    'trust_level' => 'new',
                ];
                $orderData['customer'] = $data->customer->only('id', 'name', 'note');
                $orderData['customer']['is_blacklisted'] = (bool) $data->customer->is_blacklisted;
                $orderData['customer']['tier'] = $cm['tier'];
                $orderData['customer']['is_high_value_risky'] = $cm['is_high_value_risky'];
                $orderData['customer']['trust_level'] = $cm['trust_level'];
                $orderData['customer']['delivered_count'] = $cm['delivered_count'];
                $orderData['customer']['returned_count'] = $cm['returned_count'];
                $orderData['customer']['pending_count'] = $cm['pending_count'];
                $orderData['customer']['cancelled_count'] = $cm['cancelled_count'];
                $orderData['customer']['total_orders'] = $cm['total_orders'];
                $orderData['customer']['lifetime_value'] = $cm['lifetime_value'];
                $orderData['customer']['delivery_rate'] = $cm['delivery_rate'];
                $names = explode(' ', $data->customer->name, 2);
                $orderData['customer']['first_name'] = $names[0] ?? '';
                $orderData['customer']['last_name'] = $names[1] ?? '';
                $orderData['customer']['images'] = $data->customer->images;
                $orderData['customer']['phones'] = $data->customer->phones->map(function ($phone) {
                    return $phone->only('id', 'title');
                });
                $orderData['customer']['address'] = $data->customer->addresses->map(function ($address) {
                    return $address->only('id', 'title', 'city');
                });
            } else {
                $orderData['customer'] = ['id' => null, 'name' => null, 'note' => null, 'is_blacklisted' => false, 'tier' => 'Regular', 'is_high_value_risky' => false, 'trust_level' => 'new', 'delivered_count' => 0, 'returned_count' => 0, 'pending_count' => 0, 'cancelled_count' => 0, 'total_orders' => 0, 'lifetime_value' => 0, 'delivery_rate' => null, 'first_name' => '', 'last_name' => '', 'images' => [], 'phones' => [], 'address' => []];
            }
            $totalOrder = 0;
            $orderData['products'] = (in_array($data->order_status_id, [2, 3]) ? $data->inactiveOrderPvas : $data->activeOrderPvas)->map(function ($actfOrderPva) use (&$totalOrder, $pagePvaStocks) {
                $totalOrder += $actfOrderPva->price * $actfOrderPva->quantity;
                $pvaId = $actfOrderPva->product_variation_attribute_id;
                $pvaStockInfo = $pagePvaStocks[$pvaId] ?? [
                    'available_stock' => 0,
                    'real_stock' => 0,
                    'souffrance_quantity' => 0,
                    'souffrance' => 0,
                    'arriving_stock' => 0,
                    'incoming_stock' => 0,
                ];
                $pva = $actfOrderPva->productVariationAttribute;
                $variationAttribute = $pva?->variationAttribute;
                $product = $pva?->product;

                $attributes = $variationAttribute?->childVariationAttributes ? $variationAttribute->childVariationAttributes->map(function ($child) {
                    return $child->attribute?->code;
                })->filter()->toArray() : [];

                $productTitle = $product?->title ?? 'Produit supprimé';
                $productFullName = !empty($attributes) ? $productTitle . " " . implode('-', $attributes) : $productTitle;

                $productInfo = [
                    'id' => $product?->id,
                    'order_pva' => $actfOrderPva->id,
                    'product_variation_attribute_id' => $pvaId,
                    'price' => $actfOrderPva->price,
                    'quantity' => $actfOrderPva->quantity,
                    'available_stock' => $pvaStockInfo['available_stock'],
                    'real_stock' => $pvaStockInfo['real_stock'],
                    'souffrance_quantity' => $pvaStockInfo['souffrance_quantity'],
                    'souffrance' => $pvaStockInfo['souffrance'],
                    'arriving_stock' => $pvaStockInfo['arriving_stock'],
                    'incoming_stock' => $pvaStockInfo['incoming_stock'],
                    'images' => $product?->images ? $product->images->sortByDesc('created_at')->values() : collect(),
                    'productType' => $product?->productType,
                    'product' => $productFullName,
                    'name' => $productFullName,
                    'reference' => $product?->reference ?? '',
                    'productsize' => $variationAttribute?->id,
                    'attributes' => $variationAttribute?->childVariationAttributes ? $variationAttribute->childVariationAttributes->map(function ($child) {
                        return [
                            "id" => $child->attribute?->id,
                            "title" => $child->attribute?->title,
                            "typeAttribute" => $child->attribute?->typeAttribute?->title,
                        ];
                    }) : collect(),
                ];
                return $productInfo;
            });
            $orderData['total'] = $totalOrder + (float) $data->carrier_price - (float) $data->discount;
            $orderData['sync'] = $data->sync != 0 ? true : false;
            $orderData['discount'] = $data->discount;
            $orderData['carrier_price'] = $data->carrier_price;
            $orderData['status'] = $data->orderStatus ? $data->orderStatus->only('id', 'title') : null;
            $orderData['pickup'] = $data->pickup ? $data->pickup->only('id', 'code', 'title') : null;
            if ($data->shipment) {
                $orderData['shipment'] = $data->shipment->only('id', 'code', 'title');
                $orderData['shipment']['type'] = $data->shipment->shipmentType ? $data->shipment->shipmentType->only('id', 'code', 'title') : null;
            } elseif ($data->parentOrder && $data->parentOrder->shipment) {
                $orderData['shipment'] = $data->parentOrder->shipment->only('id', 'code', 'title');
                $orderData['shipment']['type'] = $data->parentOrder->shipment->shipmentType ? $data->parentOrder->shipment->shipmentType->only('id', 'code', 'title') : null;
            } else {
                $orderData['shipment'] = null;
            }
            $orderData['brand'] = $data->brandSource && $data->brandSource->brand ? $data->brandSource->brand->only('id', 'title', 'images') : null;
            $orderData['carrier'] = ($data->pickup) ? $data->pickup->carrier->only('id', 'title', 'images') : null;
            $source = $data->brandSource->source;
            $sourceArr = $source->only('id', 'title', 'images');
            if (isset($source->images) && $source->images instanceof \Illuminate\Support\Collection) {
                $sourceArr['images'] = $source->images->sortByDesc('created_at')->values();
            }
            $orderData['source'] = $sourceArr;
            $orderData['review_score'] = isset($data->review_score) ? (float) round($data->review_score, 2) : null;

            // workspace fields: owner, callback, focus-mode claim, carrier status, time in status, unanswered calls
            $attempts = isset($history[$data->id]) ? (int) $history[$data->id]->attempts : 0;
            $orderData = array_merge(
                $orderData,
                self::workspaceFields($data),
                self::paymentFields($data),
                self::confirmationFlagFields($data, $attempts, $confirmationSettings),
            );
            $orderData['status_age_days'] = isset($history[$data->id]) ? (int) $history[$data->id]->days : null;
            $orderData['attempts'] = $attempts;

            // Format reviews
            $orderData['reviews'] = [];
            if ($data->review && $data->review->answers) {
                $orderData['reviews'] = $data->review->answers->map(function ($answer) use ($data) {
                    return [
                        'id' => $answer->id,
                        'question_id' => $answer->review_question_id,
                        'question' => $answer->question ? $answer->question->only('id', 'text', 'type') : null,
                        'answer' => $answer->answer_value,
                        'created_at' => $data->review->created_at,
                        'user' => $data->review->user ? $data->review->user->only('id', 'name', 'firstname', 'lastname') : null,
                    ];
                });
            }
            $orderData['woocommerce'] = self::formatWooCommerce($data);
            return $orderData;
        });

        return [
            'statut' => 1,
            'data' => $datas,
            'per_page' => (int) ($filter['limit'] ?? 10),
            'current_page' => (int) ($filter['page'] ?? 0) + 1,
            'total' => $total,
            'score' => 30
        ];
    }

    public function countByPhones(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'phones' => 'required|array',
            'phones.*' => 'string'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'message' => 'Validation error',
                'errors' => $validator->errors()
            ], 422);
        }

        $phones = collect($request->input('phones', []))
            ->filter(function ($phone) {
                return is_string($phone) && trim($phone) !== '';
            })
            ->map(function ($phone) {
                return trim($phone);
            })
            ->unique()
            ->values()
            ->all();

        $result = [];
        foreach ($phones as $phone) {
            $result[$phone] = 0;
        }

        if (empty($phones)) {
            return $result;
        }

        // Extract last 8 digits from each phone number (ignoring all non-digit characters)
        $phoneLast8Map = [];
        foreach ($phones as $phone) {
            // Remove all non-digit characters
            $digitsOnly = preg_replace('/\D/', '', $phone);
            // Get last 8 digits
            $last8 = substr($digitsOnly, -8);
            // Only process if we have exactly 8 digits
            if (strlen($last8) === 8) {
                $phoneLast8Map[$last8] = $phone;
            }
        }

        if (empty($phoneLast8Map)) {
            return $result;
        }

        // Build a LIKE query that matches the last 8 digits in any format
        // Pattern: %d%i%g%i%t%1%...%digit8% matches digits in sequence with any chars between
        $phoneCounts = Phone::where(function ($query) use ($phoneLast8Map) {
            foreach (array_keys($phoneLast8Map) as $last8) {
                // Split into individual digits and join with % wildcard
                // This will match "44001015", "44-00-10-15", "44 00 10 15", etc.
                $pattern = '%' . implode('%', str_split($last8)) . '%';
                $query->orWhere('title', 'like', $pattern);
            }
        })
            ->withCount([
                'orders as orders_count' => function ($query) {
                    $query->where('account_id', getAccountUser()->account_id);
                }
            ])
            ->get(['id', 'title']);

        // Map results back to original phone numbers by comparing last 8 digits
        foreach ($phoneCounts as $phoneModel) {
            // Extract digits from database phone and get last 8
            $dbPhoneDigits = preg_replace('/\D/', '', $phoneModel->title);
            $dbLast8 = substr($dbPhoneDigits, -8);

            // If this matches one of our searched phones, add the count
            if (isset($phoneLast8Map[$dbLast8])) {
                $originalPhone = $phoneLast8Map[$dbLast8];
                $result[$originalPhone] += (int) $phoneModel->orders_count;
            }
        }

        return $result;
    }

    public function customerTrust(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'phones' => 'required|array',
            'phones.*' => 'string'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'message' => 'Validation error',
                'errors' => $validator->errors()
            ], 422);
        }

        $phones = collect($request->input('phones', []))
            ->filter(function ($phone) {
                return is_string($phone) && trim($phone) !== '';
            })
            ->map(function ($phone) {
                return trim($phone);
            })
            ->unique()
            ->values()
            ->all();

        if (empty($phones)) {
            return response()->json([
                'statut' => 1,
                'data' => [
                    'total_orders' => 0,
                    'unique_orders' => 0,
                    'delivered' => 0,
                    'returned' => 0,
                    'delivery_rate' => null
                ]
            ]);
        }

        // Extract last 8 digits from each phone number (ignoring all non-digit characters)
        $phoneLast8Map = [];
        foreach ($phones as $phone) {
            $digitsOnly = preg_replace('/\D/', '', $phone);
            $last8 = substr($digitsOnly, -8);
            if (strlen($last8) === 8) {
                $phoneLast8Map[$last8] = $phone;
            }
        }

        if (empty($phoneLast8Map)) {
            return response()->json([
                'statut' => 1,
                'data' => [
                    'total_orders' => 0,
                    'unique_orders' => 0,
                    'delivered' => 0,
                    'returned' => 0,
                    'delivery_rate' => null
                ]
            ]);
        }

        $phoneIds = Phone::where(function ($query) use ($phoneLast8Map) {
            foreach (array_keys($phoneLast8Map) as $last8) {
                $pattern = '%' . implode('%', str_split($last8)) . '%';
                $query->orWhere('title', 'like', $pattern);
            }
        })->pluck('id');

        if ($phoneIds->isEmpty()) {
            return response()->json([
                'statut' => 1,
                'data' => [
                    'total_orders' => 0,
                    'unique_orders' => 0,
                    'delivered' => 0,
                    'returned' => 0,
                    'delivery_rate' => null
                ]
            ]);
        }

        $orders = Order::where('account_id', getAccountUser()->account_id)
            ->where(function ($q) use ($phoneIds) {
                $q->whereHas('phones', function ($q2) use ($phoneIds) {
                    $q2->whereIn('phones.id', $phoneIds);
                })
                ->orWhereHas('customer.phones', function ($q2) use ($phoneIds) {
                    $q2->whereIn('phones.id', $phoneIds);
                });
            })
            ->with('activePvas:id')
            ->get(['id', 'code', 'order_status_id', 'type']);

        $filteredOrders = $orders->filter(function ($order) {
            return $order->type !== 'return';
        });

        $totalOrders = $filteredOrders->count();
        
        $uniqueOrders = $filteredOrders->unique(function ($order) {
            $productIds = $order->activePvas->pluck('id')->sort()->implode(',');
            return $productIds ?: $order->id; // fallback to ID if no products
        })->count();

        $delivered = $filteredOrders->whereIn('order_status_id', [7, 10])->count();
        $returned = $filteredOrders->where('order_status_id', 11)->count();
        
        $deliveryRate = null;
        if (($delivered + $returned) > 0) {
            $deliveryRate = round($delivered / ($delivered + $returned), 4);
        }

        return response()->json([
            'statut' => 1,
            'data' => [
                'total_orders' => $totalOrders,
                'unique_orders' => $uniqueOrders,
                'delivered' => $delivered,
                'returned' => $returned,
                'delivery_rate' => $deliveryRate
            ]
        ]);
    }

    /** Relations the list reads for every order line, loaded once per page. */
    private static function orderPvaPaths(string $relation): array
    {
        return [
            "{$relation}.productVariationAttribute.variationAttribute.childVariationAttributes.attribute.typeAttribute",
            "{$relation}.productVariationAttribute.product.images",
            "{$relation}.productVariationAttribute.product.productType",
        ];
    }

    /**
     * Compute available stock and en souffrance quantity for an array of PVA IDs.
     *
     * @param array<int> $pvaIds
     * @param int|null $accountId
     * @return array<int, array{available_stock: int, real_stock: int, souffrance_quantity: int, souffrance: int}>
     */
    public static function pvaStockAndTrouble(array $pvaIds, ?int $accountId = null): array
    {
        if (empty($pvaIds)) {
            return [];
        }

        $pvaIds = array_values(array_unique(array_filter(array_map('intval', $pvaIds))));
        if (empty($pvaIds)) {
            return [];
        }

        // 1. Physical stock in active warehouses (statut = 1)
        $warehouseStocks = WarehousePva::whereIn('product_variation_attribute_id', $pvaIds)
            ->where('statut', 1)
            ->groupBy('product_variation_attribute_id')
            ->selectRaw('product_variation_attribute_id, COALESCE(SUM(quantity), 0) as physical_stock')
            ->pluck('physical_stock', 'product_variation_attribute_id');

        // 2. Confirmed products reserving real stock virtually before delivery/pickup (statuses 4: Confirmed, 5: In preparation)
        $confirmedQuery = OrderPva::whereIn('product_variation_attribute_id', $pvaIds)
            ->whereNull('deleted_at')
            ->where(function ($q) {
                $q->whereIn('order_status_id', [4, 5])
                  ->orWhere(function ($sub) {
                      $sub->whereNull('order_status_id')
                          ->whereHas('order', fn ($oq) => $oq->whereIn('order_status_id', [4, 5]));
                  })
                  ->orWhereHas('order', function ($oq) {
                      $oq->whereIn('order_status_id', [4, 5])
                         ->whereNotIn('order_pva.order_status_id', [2, 3, 8]);
                  });
            })
            ->whereHas('order', function ($oq) {
                $oq->whereNull('pickup_id')->whereNull('shipment_id');
            });
        if ($accountId) {
            $confirmedQuery->whereHas('order', fn ($oq) => $oq->where('account_id', $accountId));
        }
        $confirmedStocks = $confirmedQuery->groupBy('product_variation_attribute_id')
            ->selectRaw('product_variation_attribute_id, COALESCE(SUM(quantity), 0) as confirmed_qty')
            ->pluck('confirmed_qty', 'product_variation_attribute_id');

        // 3. Open orders reserving stock before delivery (statuses 1: Pending, 4: Confirmed, 5: In preparation)
        $pendingQuery = OrderPva::whereIn('product_variation_attribute_id', $pvaIds)
            ->whereNull('deleted_at')
            ->where(function ($q) {
                $q->whereIn('order_status_id', [1, 4, 5])
                  ->orWhere(function ($sub) {
                      $sub->whereNull('order_status_id')
                          ->whereHas('order', fn ($oq) => $oq->whereIn('order_status_id', [1, 4, 5]));
                  })
                  ->orWhereHas('order', function ($oq) {
                      $oq->whereIn('order_status_id', [1, 4, 5])
                         ->whereNotIn('order_pva.order_status_id', [2, 3, 8]);
                  });
            })
            ->whereHas('order', function ($oq) {
                $oq->whereNull('pickup_id')->whereNull('shipment_id');
            });
        if ($accountId) {
            $pendingQuery->whereHas('order', fn ($oq) => $oq->where('account_id', $accountId));
        }
        $pendingStocks = $pendingQuery->groupBy('product_variation_attribute_id')
            ->selectRaw('product_variation_attribute_id, COALESCE(SUM(quantity), 0) as pending_qty')
            ->pluck('pending_qty', 'product_variation_attribute_id');

        // 4. En souffrance (trouble / delayed delivery: status 8 or 9)
        $troubleQuery = OrderPva::whereIn('product_variation_attribute_id', $pvaIds)
            ->whereNull('deleted_at')
            ->where(function ($q) {
                $q->whereIn('order_status_id', [8, 9])
                  ->orWhereHas('order', function ($oq) {
                      $oq->whereIn('order_status_id', [8, 9]);
                  });
            });
        if ($accountId) {
            $troubleQuery->whereHas('order', fn ($oq) => $oq->where('account_id', $accountId));
        }
        $troubleStocks = $troubleQuery->groupBy('product_variation_attribute_id')
            ->selectRaw('product_variation_attribute_id, COALESCE(SUM(quantity), 0) as trouble_qty')
            ->pluck('trouble_qty', 'product_variation_attribute_id');

        // 5. En attente d'arrivage men les supplier orders (supplier_order_pva where supplier_receipt_id is null)
        $arrivingQuery = SupplierOrderPva::whereIn('product_variation_attribute_id', $pvaIds)
            ->whereNull('deleted_at')
            ->whereNull('supplier_receipt_id')
            ->whereHas('supplierOrder', function ($q) use ($accountId) {
                $q->whereNull('deleted_at')->where('statut', '!=', 3);
                if ($accountId) {
                    $q->where(function ($sq) use ($accountId) {
                        $sq->whereHas('supplier', fn ($sup) => $sup->where('account_id', $accountId))
                           ->orWhereHas('warehouse', fn ($wh) => $wh->where('account_id', $accountId))
                           ->orWhereHas('accountUser', fn ($au) => $au->where('account_id', $accountId));
                    });
                }
            });
        $arrivingStocks = $arrivingQuery->groupBy('product_variation_attribute_id')
            ->selectRaw('product_variation_attribute_id, COALESCE(SUM(quantity), 0) as arriving_qty')
            ->pluck('arriving_qty', 'product_variation_attribute_id');

        $result = [];
        foreach ($pvaIds as $id) {
            $physical = (int) ($warehouseStocks[$id] ?? 0);
            $confirmed = (int) ($confirmedStocks[$id] ?? 0);
            $pending = (int) ($pendingStocks[$id] ?? 0);
            $trouble = (int) ($troubleStocks[$id] ?? 0);
            $arriving = (int) ($arrivingStocks[$id] ?? 0);

            // Virtually decrement confirmed orders from real stock: real = physical - confirmed
            $real = $physical - $confirmed;
            $available = $physical - $pending;

            $result[$id] = [
                'physical_stock' => $physical,
                'confirmed_stock' => $confirmed,
                'available_stock' => $available,
                'real_stock' => $real,
                'souffrance_quantity' => $trouble,
                'souffrance' => $trouble,
                'arriving_stock' => $arriving,
                'incoming_stock' => $arriving,
            ];
        }

        return $result;
    }

    /** An agent (account_user) as the order screens show it. */
    public static function agentSummary($accountUser): ?array
    {
        if (! $accountUser) {
            return null;
        }
        $user = $accountUser->user;
        $name = trim(($user->firstname ?? '') . ' ' . ($user->lastname ?? ''));

        return [
            'id' => $accountUser->id,
            'firstname' => $user->firstname ?? null,
            'lastname' => $user->lastname ?? null,
            'name' => $name !== '' ? $name : ($user->name ?? null),
        ];
    }

    /** What the order workspaces show on an order: owner, callback ("Reporté" date), focus-mode claim, carrier status. */
    public static function workspaceFields(Order $order): array
    {
        $claimed = $order->claimed_by && $order->claimed_until && $order->claimed_until->isFuture();

        return [
            'assignee' => self::agentSummary($order->assignee),
            'assigned_at' => $order->assigned_at,
            'callback_at' => $order->callback_at,
            'claim' => $claimed ? ['agent' => self::agentSummary($order->claimer), 'until' => $order->claimed_until] : null,
            'carrier_status' => $order->afraOperation?->remote_status
                ? ['status' => $order->afraOperation->remote_status, 'at' => $order->afraOperation->remote_status_at]
                : null,
        ];
    }

    /** Payment summary exposed across order list, details, and shipping labels. */
    private static function paymentFields(Order $order): array
    {
        $paymentType = $order->paymentType ? $order->paymentType->only('id', 'title') : null;
        $paymentMethod = $order->paymentMethod ? $order->paymentMethod->only('id', 'title') : null;

        return [
            'payment_type' => $paymentType,
            'payment_method' => $paymentMethod,
            'payment_method_title' => $paymentMethod['title'] ?? null,
            'is_prepaid' => OrderPayment::isPrepaid($order),
        ];
    }

    /** Confirmation workflow flags exposed across order list, details, and shipping labels. */
    private static function confirmationFlagFields(Order $order, int $attempts, array $settings): array
    {
        $maxAttempts = max(1, (int) ($settings['max_no_answer_attempts'] ?? 4));
        $exhaustedAt = $order->exhausted_at;
        $restockedAt = $order->restocked_at;

        return [
            'max_attempts' => $maxAttempts,
            'is_final_attempt' => $attempts >= max(0, $maxAttempts - 1),
            'exhausted_at' => $exhaustedAt,
            'exhausted_action' => (string) ($settings['exhausted_action'] ?? 'auto_archive'),
            'restocked_at' => $restockedAt,
            'is_restocked' => $restockedAt !== null,
        ];
    }

    /** Stamp exhausted_at when a no-answer attempt reaches the account's max_no_answer_attempts threshold. */
    private static function maybeStampExhausted(Order $order, int $commentId): void
    {
        if (!in_array($commentId, OrderReasons::noAnswer(), true)) {
            return;
        }
        if ($order->exhausted_at !== null) {
            return;
        }

        $settings = app(OrderConfirmationSettingsService::class)->forAccount((int) $order->account_id);
        $maxAttempts = max(1, (int) ($settings['max_no_answer_attempts'] ?? 4));
        $attempts = (int) Order::withoutGlobalScopes()
            ->whereKey($order->id)
            ->selectRaw(OrderReasons::attemptsSql() . ' as attempts')
            ->value('attempts');

        if ($attempts >= $maxAttempts) {
            $order->exhausted_at = now();
        }
    }

    public function counts(Request $request)
    {
        $accountId = getAccountUser()->account_id;
        $filterParams = collect($request->query())->toArray();
        $baseQuery = $filterParams === []
            ? Order::where('account_id', $accountId)
            : OrderListFilters::query($filterParams);

        $counts = (clone $baseQuery)
            ->select('order_status_id', DB::raw('count(*) as count'))
            ->groupBy('order_status_id')
            ->pluck('count', 'order_status_id')
            ->all();

        $allCount = (clone $baseQuery)->count();

        $pendingConfirmation = $counts[1] ?? 0;
        $confirmed = ($counts[4] ?? 0) + ($counts[5] ?? 0);
        $inTransit = $counts[6] ?? 0;
        $pendingPayments = $counts[7] ?? 0;
        $pendingReturns = ($counts[8] ?? 0) + ($counts[9] ?? 0);

        // the workspace badges of the menu: what needs someone now
        $queueCount = fn (string $queue) => OrderQueues::apply(OrderListFilters::query([]), $queue)->count();

        return response()->json([
            'statut' => 1,
            'data' => [
                'all' => $allCount,
                'pending_confirmation' => $pendingConfirmation,
                'confirmed' => $confirmed,
                'in_transit' => $inTransit,
                'In transit' => $inTransit,
                'pending_payments' => $pendingPayments,
                'pending_returns' => $pendingReturns,
                'to_confirm' => $queueCount('confirmation.new') + $queueCount('confirmation.callbacks_due'),
                'stuck' => $queueCount('tracking.stuck'),
                'unpaid' => $queueCount('recovery.unpaid'),
                'waiting_reviews' => OrderListFilters::query(['has_reviews' => false])->where('order_status_id', 7)->count(),
            ]
        ]);
    }

    public function create(Request $request)
    {
        $request = collect($request->query())->toArray();
        $data = [];
        if (isset($request['products']['inactive'])) {
            $model = 'App\\Models\\Product';
            //permet de récupérer la liste des regions inactive filtrés
            $request['products']['inactive']['inAccountUser'] = ['account_user_id', getAccountUser()->account_id];
            $associated[] = [
                'model' => 'App\\Models\\ProductVariationAttribute',
                'title' => 'productVariationAttributes.variationAttribute.childVariationAttributes.attribute.typeAttribute',
                'search' => false
            ];
            $associated[] = [
                'model' => 'App\\Models\\ProductVariationAttribute',
                'title' => 'productVariationAttributes.pvaPacks.childPvaPacks.ProductVariationAttribute.Product',
                'search' => false
            ];

            $products = FilterController::searchs(new Request($request['products']['inactive']), $model, ['id', 'title'], false, $associated)->map(function ($product) {
                $productData = $product->only('id', 'title');
                $productData['productType'] = $product->productType;
                $productData['images'] = $product->images;
                $productData['productVariations'] = $product->productVariationAttributes->map(function ($productVariationAttribute) use ($product) {
                    if ($product->product_type_id == 1) {
                        $pvaData = ["id" => $productVariationAttribute->id];
                        $pvaData['variations'] = $productVariationAttribute->variationAttribute->childVariationAttributes->map(function ($childVariationAttribute) {
                            if ($childVariationAttribute->attribute->typeAttribute)
                                return [
                                    "id" => $childVariationAttribute->id,
                                    "type" => $childVariationAttribute->attribute->typeAttribute->title,
                                    "value" => $childVariationAttribute->attribute->title
                                ];
                        })->filter();
                        return $pvaData;
                    } else {
                        $pvaData = ["id" => $productVariationAttribute->id];
                        $pvaData['variations'] = $productVariationAttribute->pvaPacks->first()->childPvaPacks->map(function ($childPvaPack) {
                            return ["id" => $childPvaPack->id, "type" => "product", "value" => $childPvaPack->productVariationAttribute->product->title];
                        })->values();
                        return $pvaData;
                    }
                });
                return $productData;
            });
            $data['products']['inactive'] = HelperFunctions::getPagination($products, $request['products']['inactive']['pagination']['per_page'], $request['products']['inactive']['pagination']['current_page']);
        }

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }


    public static function store(Request $requests, $isImport = 0)
    {
        $rootForceCreate = $requests->boolean('force_create')
            || $requests->boolean('force')
            || in_array($requests->input('force_create'), ['1', 'true', true], true)
            || in_array($requests->input('force'), ['1', 'true', true], true);

        // Normalize incoming payload (array of orders) and remove method spoofing key & non-order params.
        $ordersPayload = collect($requests->except(['_method', 'force_create', 'force']))
            ->filter(fn ($item) => is_array($item))
            ->values();

        // Cache account context once to avoid repeated helper calls.
        $accountUser = getAccountUser();
        $accountId = $accountUser?->account_id
            ?? ($ordersPayload->first()['account_id'] ?? null)
            ?? (class_exists(\App\Support\AccountContext::class) ? \App\Support\AccountContext::id() : null);

        if (!$accountUser && $accountId) {
            $accountUser = \App\Models\AccountUser::where('account_id', $accountId)->where('statut', 1)->first()
                ?? \App\Models\AccountUser::where('account_id', $accountId)->first();
        }

        if (!$accountId) {
            return response()->json([
                'statut' => 0,
                'data' => 'Compte introuvable pour cette commande (account_id manquant).',
            ], 422);
        }

        // This array stores the resolved PVA rows per order index.
        $resolvedPvas = [];

        // Generate order code and append brand/source initials when available.
        $generateOrderCode = function (array $orderData) use ($accountId) {
            $suffix = '';
            if (!empty($orderData['brand_source_id'])) {
                $brandSource = \App\Models\BrandSource::with(['brand', 'source'])->find($orderData['brand_source_id']);
                if ($brandSource && $brandSource->brand && $brandSource->source) {
                    $suffix = strtoupper(substr($brandSource->brand->title, 0, 1)) . strtoupper(substr($brandSource->source->title, 0, 1));
                }
            }

            // A code supplied by the caller (imports) is kept as is.
            if (isset($orderData['code']) && trim((string) $orderData['code']) !== '') {
                return $orderData['code'] . $suffix;
            }

            // Generated codes: the counter is atomic, but the final code (counter + 2 random letters +
            // brand/source initials) is still checked so a collision never reaches the database.
            for ($attempt = 0; $attempt < 5; $attempt++) {
                $code = DefaultCodeController::getAccountCode('Order', $accountId) . $suffix;

                if (!DB::table('orders')->where('account_id', $accountId)->where('code', $code)->exists()) {
                    return $code;
                }
            }

            return $code;
        };

        // Validate payload and resolve product variations when request is not import mode.
        if ($isImport == 0) {
            $phoneableType = Customer::class;
            $validator = Validator::make($ordersPayload->toArray(), [
                '*.warehouse_id' => [
                    'nullable',
                    'int',
                    function ($attribute, $value, $fail) use ($accountId) {
                        if ($value === null) {
                            return;
                        }
                        $warehouse = Warehouse::where(['id' => $value, 'account_id' => $accountId])->first();
                        if (!$warehouse) {
                            $fail('not exist');
                        }
                    },
                ],
                '*.payment_type_id' => 'nullable|exists:payment_types,id|max:255',
                '*.payment_method_id' => 'nullable|exists:payment_methods,id|max:255',
                '*.customer.id' => [
                    'nullable',
                    function ($attribute, $value, $fail) use ($accountId) {
                        if ($value === null) {
                            return;
                        }
                        $customer = Customer::where('id', $value)->where('account_id', $accountId)->first();
                        if (!$customer) {
                            $fail('not exist');
                        }
                    },
                ],
                '*.customer.name' => 'nullable|max:255',
                '*.customer.phones.*.title' => [
                    'nullable',
                    'string',
                ],
                '*.customer.phones.*.phoneTypes' => 'nullable|array',
                '*.customer.phones.*.phoneTypes.*' => 'exists:phone_types,id|max:255',
                '*.customer.customer_type_id' => 'nullable|exists:customer_types,id|max:255',
                '*.customer.addresses.*.title' => 'nullable|max:255',
                '*.customer.addresses.*.city_id' => 'nullable|exists:cities,id|max:255',
                '*.sector_id' => 'nullable|exists:sectors,id|max:255',
                '*.order_status_id' => 'nullable|exists:order_statuses,id|max:255',
                '*.brand_source_id' => ['nullable', 'exists:brand_source,id', fn ($attribute, $value, $fail) => OrderOwnership::ownsBrandSource($value) ?: $fail('not exist')],
                '*.products' => 'required|array|min:1',
                '*.products.*.offers' => 'nullable|array',
                '*.products.*.offers.*' => 'exists:offers,id|max:255',
                '*.products.*.attributes' => 'required|array|min:1',
                '*.products.*.attributes.*' => 'exists:attributes,id|max:255',
                '*.products.*.quantity' => 'required|numeric|min:1',
                '*.products.*.price' => 'nullable|numeric',
                '*.products.*.discount' => 'nullable|numeric',
                '*.products.*.id' => 'required|int',
                '*.discount' => 'nullable|numeric',
                '*.carrier_price' => 'nullable|numeric',
                '*.scarrier_price' => 'nullable|numeric',
            ]);

            // Stop early when request shape is invalid.
            if ($validator->fails()) {
                return response()->json([
                    'statut' => 0,
                    'data' => $validator->errors(),
                ], 422);
            }

            // Build the list of account users allowed to own products.
            $accountUsers = Account::find($accountId)?->accountUsers->pluck('id')->toArray() ?? [];

            // Resolve each product to its matching variation based on selected attributes.
            foreach ($ordersPayload as $orderIndex => $orderData) {
                $resolvedPvas[$orderIndex] = [];

                foreach (($orderData['products'] ?? []) as $productData) {
                    $selectedAttributes = collect($productData['attributes'] ?? [])->map(function ($id) {
                        return (int) $id;
                    })->sort()->values()->all();

                    $product = Product::with('productVariationAttributes.variationAttribute.childVariationAttributes')
                        ->where('id', $productData['id'])
                        ->whereIn('account_user_id', $accountUsers)
                        ->first();

                    if (!$product) {
                        return response()->json([
                            'statut' => 0,
                            'data' => ["$orderIndex.products" => ['not exist']],
                        ], 422);
                    }

                    $matchedPva = null;
                    foreach ($product->productVariationAttributes as $pva) {
                        $pvaAttributes = $pva->variationAttribute->childVariationAttributes
                            ->pluck('attribute_id')
                            ->map(function ($id) {
                                return (int) $id;
                            })
                            ->sort()
                            ->values()
                            ->all();

                        if ($pvaAttributes === $selectedAttributes) {
                            $matchedPva = $pva;
                            break;
                        }
                    }

                    if (!$matchedPva) {
                        return response()->json([
                            'statut' => 0,
                            'data' => ["$orderIndex.products" => ['not Exists']],
                        ], 422);
                    }

                    $resolvedPvas[$orderIndex][] = [
                        'id' => $matchedPva->id,
                        'price' => $productData['price'] ?? null,
                        'discount' => $productData['discount'] ?? 0,
                        'offerables' => self::resolveOfferablePivotIds((int) $accountId, (array) ($productData['offers'] ?? [])),
                        'quantity' => $productData['quantity'],
                    ];
                }
            }
        }

        $duplicateGuard = new DuplicateOrderGuard();

        try {
            // Create all orders in a single transaction to keep data consistent.
            $orderIds = DB::transaction(function () use ($ordersPayload, $resolvedPvas, $isImport, $accountUser, $accountId, $generateOrderCode, $duplicateGuard, $rootForceCreate) {
                return $ordersPayload->map(function ($request, $index) use ($resolvedPvas, $isImport, $accountUser, $accountId, $generateOrderCode, $duplicateGuard, $rootForceCreate) {
                    $forceCreate = $rootForceCreate
                        || !empty($request['force_create']) || !empty($request['force'])
                        || in_array(($request['force_create'] ?? null), ['1', 'true', true], true)
                        || in_array(($request['force'] ?? null), ['1', 'true', true], true);

                    // Duplicate guard (non-import creation only): same phone, same products and quantities
                    // within a few minutes. If force_create is requested, skip duplicate check and locks entirely.
                    if ($isImport == 0 && !$forceCreate && isset($request['customer']['phones']) && count($request['customer']['phones']) > 0) {
                        $phoneTitles = DuplicateOrderGuard::normalizePhones(collect($request['customer']['phones'])->pluck('title')->all());

                        if (count($phoneTitles) > 0) {
                            if (!$duplicateGuard->acquire($accountId, $phoneTitles)) {
                                throw new \Exception('Another order for this phone number is being created. Try again in a moment.');
                            }
                            // kept until the transaction ends, so a concurrent request sees our order
                            $duplicateGuard->releaseAfterTransaction();

                            $duplicate = $duplicateGuard->findDuplicate($accountId, $phoneTitles, $resolvedPvas[$index] ?? [], (int) config('orders.duplicate_window_minutes', 5));
                            if ($duplicate) {
                                throw new \Exception('Duplicate order detected for phone number(s): ' . implode(', ', $phoneTitles) . ' (order ' . $duplicate->code . ')');
                            }
                        }
                    }

                    // Resolve or create the customer linked to the order.
                    $customer = null;
                    if (isset($request['customer']['id'])) {
                        $customer = Customer::where('id', $request['customer']['id'])->where('account_id', $accountId)->first();
                        if ($customer) {
                            $updateResult = CustomerController::update(new Request([$request['customer']]), $customer->id, $isOrder = 1);
                            if ($updateResult instanceof \Illuminate\Http\JsonResponse) {
                                $payload = $updateResult->getData(true);
                                $message = isset($payload[1]) ? json_encode($payload[1]) : 'Customer update failed.';
                                throw new \Exception($message);
                            }
                            $customer->load('addresses', 'phones');
                        }
                    } elseif (isset($request['customer']['phones'])) {
                        $request['customer']['customer_type_id'] = $request['customer']['customer_type_id'] ?? 1;
                        $request['customer']['name'] = (isset($request['customer']['name']) && trim($request['customer']['name']) !== '') ? $request['customer']['name'] : 'client';

                        // Reuse an existing customer when one of the provided phones already exists.
                        $phoneTitles = collect($request['customer']['phones'])
                            ->pluck('title')
                            ->filter()
                            ->map(function ($title) {
                                return formatPhoneNumber($title);
                            })
                            ->values()
                            ->all();

                        $phoneWithCustomer = null;
                        if (!empty($phoneTitles)) {
                            $phoneWithCustomer = Phone::with('customers')
                                ->where('account_id', $accountId)
                                ->whereIn('title', $phoneTitles)
                                ->whereHas('customers')
                                ->orderBy('created_at', 'DESC')
                                ->first();
                        }

                        if ($phoneWithCustomer && $phoneWithCustomer->customers->first()) {
                            $customer = $phoneWithCustomer->customers->first();
                            $request['customer']['id'] = $customer->id;

                            $updateResult = CustomerController::update(new Request([$request['customer']]), $customer->id, $isOrder = 1);
                            if ($updateResult instanceof \Illuminate\Http\JsonResponse) {
                                $payload = $updateResult->getData(true);
                                $message = isset($payload[1]) ? json_encode($payload[1]) : 'Customer update failed.';
                                throw new \Exception($message);
                            }
                            $customer->load('addresses', 'phones');
                        } else {
                            $customerPayload = $request['customer'];
                            if (!isset($customerPayload['account_id'])) {
                                $customerPayload['account_id'] = $accountId;
                            }
                            $customerData = new Request([$customerPayload]);
                            $customerResult = CustomerController::store($customerData, 1);
                            // CustomerController::store returns a JsonResponse on validation failure even in local mode.
                            // Unwrap the collection or surface the validation message as an exception.
                            if ($customerResult instanceof \Illuminate\Http\JsonResponse) {
                                $payload = $customerResult->getData(true);
                                $message = isset($payload[1]) ? json_encode($payload[1]) : 'Customer validation failed.';
                                throw new \Exception($message);
                            }

                            $customer = $customerResult->first();
                            $customer?->load('addresses', 'phones');
                        }
                    }

                    // Ensure customer exists when a customer id is required.
                    if (!$customer) {
                        throw new \Exception('Customer is required to create order.');
                    }

                    if ($isImport == 0 && (bool) ($customer->is_blacklisted ?? false) && !$forceCreate) {
                        throw new \Exception('BLACKLISTED_CUSTOMER: Ce client est sur liste noire. Veuillez confirmer explicitement la création de la commande.');
                    }

                    // Fill required order ownership fields.
                    $request['account_id'] = $accountId;
                    $request['customer_id'] = $customer->id;
                    $request['order_status_id'] = 1;

                    // Keep a code supplied by an external import, but use the same account
                    // code generator as the regular order flow whenever the payload has no
                    // usable code. This is important for imports such as TikTok rows, whose
                    // source data does not contain a CodConnect order code.
                    if (!isset($request['code']) || trim((string) $request['code']) === '') {
                        $request['code'] = $generateOrderCode($request);
                    }

                    // Fallback to first account warehouse when none was sent.
                    if (!isset($request['warehouse_id'])) {
                        $warehouse = Warehouse::where('account_id', $accountId)->first();
                        if (!$warehouse) {
                            throw new \Exception('No warehouse found for account.');
                        }
                        $request['warehouse_id'] = $warehouse->id;
                    }

                    // Persist the order row. A client-built order must not set fields the system owns
                    // (carrier links, billing, timestamps, sync flags); imports are trusted and keep them.
                    $orderData = $isImport == 0
                        ? \Illuminate\Support\Arr::except($request, ['pickup_id', 'shipment_id', 'invoice_id', 'shipping_code', 'real_carrier_price', 'created_at', 'updated_at', 'sync', 'type', 'force_create', 'force'])
                        : $request;
                    $order = Order::create($orderData);

                    // For import mode, attach first customer phone/address and use provided order_pva.
                    if ($isImport == 1 || $isImport == 2) {
                        $requestPvas = $request['order_pva'] ?? [];

                        if ($order->customer && $order->customer->addresses->first()) {
                            $address = $order->customer->addresses->first();
                            $order->addresses()->syncWithoutDetaching([$address->id => ['statut' => 1, 'created_at' => now(), 'updated_at' => now()]]);
                        }

                        if ($order->customer && $order->customer->phones->first()) {
                            $phone = $order->customer->phones->first();
                            $order->phones()->syncWithoutDetaching([$phone->id => ['statut' => 1, 'created_at' => now(), 'updated_at' => now()]]);
                        }
                    } else {
                        $requestPvas = $resolvedPvas[$index] ?? [];

                        // Attach customer addresses to the order and set city from matched address.
                        foreach (($request['customer']['addresses'] ?? []) as $addressData) {
                            $targetTitle = trim($addressData['title'] ?? '');
                            $customerAddress = $customer->addresses->first(function ($addr) use ($targetTitle, $addressData) {
                                if (trim($addr->title) !== $targetTitle) {
                                    return false;
                                }
                                if (isset($addressData['city_id']) && $addr->city_id != $addressData['city_id']) {
                                    return false;
                                }
                                return true;
                            }) ?? $customer->addresses->where('title', $addressData['title'] ?? null)->first();

                            if ($customerAddress) {
                                $order->update(['city_id' => $customerAddress->city_id]);
                                $order->addresses()->syncWithoutDetaching([$customerAddress->id => ['statut' => 1, 'created_at' => now(), 'updated_at' => now()]]);
                            }
                        }

                        // Attach customer phones to the order.
                        foreach (($request['customer']['phones'] ?? []) as $phoneData) {
                            $customerPhone = $customer->phones->where('title', $phoneData['title'] ?? null)->first();
                            if ($customerPhone) {
                                $order->phones()->syncWithoutDetaching([$customerPhone->id => ['statut' => 1, 'created_at' => now(), 'updated_at' => now()]]);
                            }
                        }
                    }

                    // Attach each resolved product variation to order with computed pricing fields.
                    foreach ($requestPvas as $pvaData) {
                        $productVariationAttribute = ProductVariationAttribute::find($pvaData['id']);
                        if (!$productVariationAttribute) {
                            continue;
                        }

                        $product = Product::find($productVariationAttribute->product_id);

                        // price() is morphToMany → always a Collection, but may be empty.
                        $initialPrice = $product?->price->first()?->price ?? 0;

                        $productPrice = isset($pvaData['price']) ? $pvaData['price'] : $initialPrice;
                        $discount = isset($pvaData['discount']) ? $pvaData['discount'] : 0;

                        // orderPvas is not defined on Product, so the property is null.
                        // Use optional() so ->first() on null returns null safely instead of throwing.
                        $realPrice = optional($product?->orderPvas)->first()?->price ?? 0;

                        $createdOrderPva = OrderPva::create([
                            'order_id' => $order->id,
                            'product_variation_attribute_id' => $productVariationAttribute->id,
                            'quantity' => $pvaData['quantity'],
                            'price' => $productPrice,
                            'realprice' => $realPrice,
                            'initial_price' => $initialPrice,
                            'discount' => $discount,
                            'order_status_id' => 1,
                            'account_user_id' => $accountUser?->id,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);

                        // Persist offer variation links idempotently when provided.
                        if (!empty($pvaData['offerables'])) {
                            self::attachOfferablesIdempotent($createdOrderPva, (array) $pvaData['offerables'], (int) $accountId);
                        }
                    }

                    // Sync order creation status to Google Sheets (if enabled).
                    $syncRequested = isset($request['sync_google_sheet']) ? filter_var($request['sync_google_sheet'], FILTER_VALIDATE_BOOLEAN) : true;
                    if (config('google-sheets.enabled') && $syncRequested) {
                        try {
                            app(GoogleSheetsService::class)->appendOrderStatusRow(
                                $order,
                                null,
                                $accountUser,
                                'Nouvelle commande créée'
                            );

                            $order->comments()->syncWithoutDetaching([
                                44 => [
                                    'title' => 'Sync with Google Sheets',
                                    'order_status_id' => 1,
                                    'account_user_id' => $accountUser?->id,
                                    'score' => 0,
                                    'created_at' => now(),
                                    'updated_at' => now(),
                                ]
                            ]);

                            $order->sync = true;
                            $order->save();
                        } catch (\Throwable $e) {
                            $order->sync = false;
                            $order->save();
                            Log::warning('Google Sheets sync failed for order ' . $order->id . ': ' . $e->getMessage());
                        }
                    }

                    // Return only created order id to preserve endpoint response contract.
                    return $order->id;
                });
            });

            // Return success payload with all created order ids.
            return response()->json([
                'statut' => 1,
                'data' => $orderIds,
            ]);
        } catch (\Throwable $e) {
            $duplicateGuard->release();
            // Return a safe error payload and log details for debugging.
            Log::error('Order store failed: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'statut' => 0,
                'data' => $e->getMessage(),
            ], 422);
        }
    }
    public function generatePdf($id)
    {
        $accountId = (int) getAccountUser()->account_id;
        $orderQuery = Order::where('account_id', $accountId)->with(['paymentType', 'paymentMethod']);
        OrderListFilters::applyVisibility($orderQuery);
        $order = $orderQuery->findOrFail($id);
        $confirmationSettings = app(OrderConfirmationSettingsService::class)->forAccount($accountId);
        $attempts = (int) Order::whereKey($order->id)->selectRaw(OrderReasons::attemptsSql() . ' as attempts')->value('attempts');
        QrCode::size(100)->generate($order->code, public_path('qrcodes/' . $order->code . '.png'));
        $total = 0;
        $order->activePvas->map(function ($activePva) use (&$total) {
            $total += $activePva->pivot->quantity * $activePva->pivot->price;
        });
        $datas['datas'][] = array_merge([
            "code" => $order->code,
            "sender" => $order->brandSource->brand->title,
            "sender_mail" => $order->brandSource->brand->email,
            "sender_phone" => $order->brandSource->brand,
            "customer" => $order->customer->name,
            "address" => ($order->addresses->first()?->title ?? '') . "-" . ($order->city?->title ?? ''),
            "phones" => $order->phones->map(function ($phone) {
                return $phone->title;
            }),
            "products" => $order->activePvas->map(function ($activePva) {
                $variations = $activePva->variationAttribute->childVariationAttributes->map(function ($childVa) {
                    return $childVa->attribute->title;
                });
                return $activePva->pivot->quantity . " x " . $activePva->product->title . ' : ' . implode(", ", $variations->toArray());
            }),
            "discount" => (float) ($order->discount ?? 0),
            "total" => $total . ' DH ',
            'qr_code' => "{$order->code}.png" // QR code for the tracking number
        ], self::paymentFields($order), self::confirmationFlagFields($order, $attempts, $confirmationSettings));
        $html = view('pdf.tickets', $datas)->render();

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

    public function show($id)
    {
        //
    }

    public function edit(Request $request, $id)
    {
        $request = collect($request->query())->toArray();
        $data = [];
        $orderQuery = Order::where('account_id', getAccountUser()->account_id);
        OrderListFilters::applyVisibility($orderQuery);
        $with = [];
        if (isset($request['orderInfo'])) {
            $with = [
                'parentOrder.orderStatus',
                'parentOrder.pickup',
                'parentOrder.shipment.shipmentType',
                'parentOrder.addresses',
                'parentOrder.phones.phoneTypes',
                'childOrders.orderStatus',
                'childOrders.pickup',
                'childOrders.shipment.shipmentType',
                'customer.addresses.city',
                'customer.phones.phoneTypes',
                'warehouse',
                'paymentType',
                'paymentMethod',
                'pickup.carrier',
                'shipment.shipmentType',
                'brandSource.source',
                'brandSource.brand',
                'orderStatus',
                'addresses',
                'city',
                'phones.phoneTypes',
                'assignee.user',
                'claimer.user',
                'afraOperation',
                'woocommerceOrderLink.store',
                'review.answers.question',
            ];
        }
        if (isset($request['products']['active'])) {
            $with[] = 'activeOrderPvas';
        }
        $order = $orderQuery->with($with)->find($id);
        if (!$order)
            return response()->json([
                'statut' => 0,
                'data' => 'not exist'
            ], 404);
        if (isset($request['orderInfo'])) {
            $data['orderInfo'] = $order->only(['id', 'code', 'type', 'carrier_price', 'shipping_code', 'discount', 'created_at', 'updated_at', 'pickup_id', 'shipment_id']);

            // Parent order logic
            if ($order->order_id) {
                $parentOrder = $order->parentOrder;
                if ($parentOrder) {
                    $data['orderInfo']['parent_order'] = $parentOrder->only('id', 'code', 'type', 'pickup_id', 'shipment_id');
                    $data['orderInfo']['parent_order']['status'] = $parentOrder->orderStatus ? $parentOrder->orderStatus->only('id', 'title') : null;
                    $data['orderInfo']['parent_order']['pickup'] = $parentOrder->pickup ? $parentOrder->pickup->only('id', 'code', 'title') : null;
                    if ($parentOrder->shipment) {
                        $data['orderInfo']['parent_order']['shipment'] = $parentOrder->shipment->only('id', 'code', 'title');
                        $data['orderInfo']['parent_order']['shipment']['type'] = $parentOrder->shipment->shipmentType ? $parentOrder->shipment->shipmentType->only('id', 'code', 'title') : null;
                    } else {
                        $data['orderInfo']['parent_order']['shipment'] = null;
                    }
                } else {
                    $data['orderInfo']['parent_order'] = null;
                }
            } else {
                $data['orderInfo']['parent_order'] = null;
            }

            // Child orders logic
            $childOrders = $order->childOrders;
            $data['orderInfo']['child_orders'] = $childOrders->map(function ($child) {
                $childData = $child->only('id', 'code', 'type', 'pickup_id', 'shipment_id');
                $childData['status'] = $child->orderStatus ? $child->orderStatus->only('id', 'title') : null;
                $childData['pickup'] = $child->pickup ? $child->pickup->only('id', 'code', 'title') : null;
                if ($child->shipment) {
                    $childData['shipment'] = $child->shipment->only('id', 'code', 'title');
                    $childData['shipment']['type'] = $child->shipment->shipmentType ? $child->shipment->shipmentType->only('id', 'code', 'title') : null;
                } else {
                    $childData['shipment'] = null;
                }
                return $childData;
            });

            $orderCustomer = $order->customer;
            $customerMetrics = $orderCustomer
                ? (\App\Services\CustomerIdentityService::batchCustomerMetrics([$orderCustomer->id])[$orderCustomer->id] ?? null)
                : null;
            $data['orderInfo']['customer'] = $orderCustomer
                ? array_merge($orderCustomer->only('id', 'name', 'note'), [
                    'is_blacklisted' => (bool) $orderCustomer->is_blacklisted,
                    'tier' => $customerMetrics['tier'] ?? 'Regular',
                    'is_high_value_risky' => $customerMetrics['is_high_value_risky'] ?? false,
                    'trust_level' => $customerMetrics['trust_level'] ?? 'new',
                    'delivered_count' => $customerMetrics['delivered_count'] ?? 0,
                    'returned_count' => $customerMetrics['returned_count'] ?? 0,
                    'pending_count' => $customerMetrics['pending_count'] ?? 0,
                    'cancelled_count' => $customerMetrics['cancelled_count'] ?? 0,
                    'total_orders' => $customerMetrics['total_orders'] ?? 0,
                    'lifetime_value' => $customerMetrics['lifetime_value'] ?? 0.0,
                    'delivery_rate' => $customerMetrics['delivery_rate'] ?? null,
                    'return_rate' => $customerMetrics['return_rate'] ?? 0.0,
                ])
                : [
                    'id' => null,
                    'name' => null,
                    'note' => null,
                    'is_blacklisted' => false,
                    'tier' => 'Regular',
                    'is_high_value_risky' => false,
                    'trust_level' => 'new',
                    'delivered_count' => 0,
                    'returned_count' => 0,
                    'pending_count' => 0,
                    'cancelled_count' => 0,
                    'total_orders' => 0,
                    'lifetime_value' => 0.0,
                    'delivery_rate' => null,
                    'return_rate' => 0.0,
                ];
            $data['orderInfo']['customer']['addresses'] = $orderCustomer
                ? $orderCustomer->addresses->map(function ($address) {
                    $addressData = $address->only('id', 'title');
                    $addressData['city_id'] = $address->city_id;
                    $addressData['city'] = $address->city ? $address->city->only('id', 'title') : null;
                    return $addressData;
                })
                : [];
            $data['orderInfo']['customer']['phones'] = $orderCustomer
                ? $orderCustomer->phones->map(function ($phone) {
                    $phoneData = $phone->only('id', 'title');
                    $phoneData['phoneTypes'] = $phone->phoneTypes->map(function ($phoneType) {
                        return $phoneType->only('id', 'title');
                    });
                    return $phoneData;
                })
                : [];
            $data['orderInfo']['warehouse'] = $order->warehouse;
            $data['orderInfo']['payment_type'] = $order->paymentType ? $order->paymentType->only('id', 'title') : null;

            $data['orderInfo']['pickup'] = $order->pickup ? $order->pickup->only('id', 'code', 'title', 'carrier_id') : null;
            $data['orderInfo']['carrier'] = $order->pickup?->carrier?->only('id', 'title');
            $afraOperation = AfraShippingService::isAfraOrder($order) ? $order->afraOperation : null;
            $data['orderInfo']['afra_return_state'] = (int) $order->order_status_id === AfraShippingService::RETURN_STATUS
                ? $afraOperation?->return_state : null;
            // failed / uncertain → the order page offers "Renvoyer à Afra"
            $data['orderInfo']['afra_create_state'] = $order->shipping_code ? null : $afraOperation?->create_state;
            $data['orderInfo']['afra_last_error'] = $afraOperation?->last_error;
            $data['orderInfo']['afra_status'] = $afraOperation?->remote_status;
            $data['orderInfo']['afra_status_at'] = $afraOperation?->remote_status_at;
            $data['orderInfo']['is_afra'] = (bool) $afraOperation || AfraShippingService::isAfraOrder($order);

            // workspace fields; unanswered calls are counted from the history (the "no answer" reasons)
            $confirmationSettings = app(OrderConfirmationSettingsService::class)->forAccount((int) $order->account_id);
            $attempts = (int) Order::whereKey($order->id)->selectRaw(OrderReasons::attemptsSql() . ' as attempts')->value('attempts');
            $data['orderInfo'] = array_merge(
                $data['orderInfo'],
                self::workspaceFields($order),
                self::paymentFields($order),
                self::confirmationFlagFields($order, $attempts, $confirmationSettings),
            );
            $data['orderInfo']['attempts'] = $attempts;
            $data['orderInfo']['woocommerce'] = self::formatWooCommerce($order);

            if ($order->shipment) {
                $data['orderInfo']['shipment'] = $order->shipment->only('id', 'code', 'title');
                $data['orderInfo']['shipment']['type'] = $order->shipment->shipmentType ? $order->shipment->shipmentType->only('id', 'code', 'title') : null;
            } elseif ($order->parentOrder && $order->parentOrder->shipment) {
                $data['orderInfo']['shipment'] = $order->parentOrder->shipment->only('id', 'code', 'title');
                $data['orderInfo']['shipment']['type'] = $order->parentOrder->shipment->shipmentType ? $order->parentOrder->shipment->shipmentType->only('id', 'code', 'title') : null;
            } else {
                $data['orderInfo']['shipment'] = null;
            }

            $data['orderInfo']['payment_method'] = $order->paymentMethod ? $order->paymentMethod->only('id', 'title') : null;
            $data['orderInfo']['source'] = ["id" => $order->brandSource['id'], "title" => $order->brandSource->source['title']];
            $data['orderInfo']['brand'] = $order->brandSource->brand->only('id', 'title');
            $data['orderInfo']['order_status'] = $order->orderStatus->only('id', 'title');
            $data['orderInfo']['address'] = (count($order->addresses) > 0)
                ? $order->addresses->first()->only('id', 'title')
                : ($order->parentOrder && count($order->parentOrder->addresses) > 0
                    ? $order->parentOrder->addresses->first()->only('id', 'title')
                    : null);
            $data['orderInfo']['city'] = $order->city?->only('id', 'title');
            $data['orderInfo']['phone'] = (count($order->phones) > 0)
                ? $order->phones->first()->phoneTypes->map(function ($phoneType) {
                    return $phoneType->only('id', 'title');
                })
                : ($order->parentOrder && count($order->parentOrder->phones) > 0
                    ? $order->parentOrder->phones->first()->phoneTypes->map(function ($phoneType) {
                        return $phoneType->only('id', 'title');
                    })
                    : []);

            // Format reviews and review score
            $review = $order->review;
            $reviewsList = [];
            $starAnswers = [];
            if ($review && $review->answers) {
                foreach ($review->answers as $answer) {
                    $question = $answer->question;
                    if ($question) {
                        $reviewsList[] = [
                            'id' => $answer->id,
                            'answer' => $answer->answer_value,
                            'question' => [
                                'id' => $question->id,
                                'text' => $question->text,
                                'type' => $question->type,
                            ],
                        ];
                        if ($question->type === 'stars') {
                            $starAnswers[] = (float) $answer->answer_value;
                        }
                    }
                }
            }
            $data['orderInfo']['reviews'] = $reviewsList;
            $data['orderInfo']['review_score'] = count($starAnswers) > 0 ? (float) round(array_sum($starAnswers) / count($starAnswers), 2) : null;

            $orderOfferLines = $order->relationLoaded('activeOrderPvas')
                ? $order->activeOrderPvas
                : $order->orderPvas()->whereNotIn('order_status_id', [2, 3])->get(['id', 'order_id', 'offerable_variation_id']);
            $orderAppliedMap = self::resolveAppliedOfferIdsByOrderPva($orderOfferLines);
            $data['orderInfo']['applied_offer_ids'] = collect($orderAppliedMap)
                ->flatten()
                ->map(fn ($oid) => (int) $oid)
                ->filter(fn (int $oid) => $oid > 0)
                ->unique()
                ->values()
                ->all();
        }
        if (isset($request['products']['active'])) {
            // Récupérer les produits du fournisseur avec leurs attributs de variation et types d'attributs
            $filters = HelperFunctions::filterColumns($request['products']['active'], ['title', 'addresse', 'phone', 'products']);
            $orderDataProducts = [];
            // what each line can still give back (return / exchange dialog)
            $returnLines = ReturnRules::lines($order);
            if (in_array((int) $order->order_status_id, [2, 3], true)) {
                $order->loadMissing('inactiveOrderPvas');
                if ($order->inactiveOrderPvas->isNotEmpty()) {
                    $orderPvasList = $order->activeOrderPvas->isNotEmpty()
                        ? $order->inactiveOrderPvas->concat($order->activeOrderPvas)
                        : $order->inactiveOrderPvas;
                } elseif ($order->activeOrderPvas->isNotEmpty()) {
                    $orderPvasList = $order->activeOrderPvas;
                } else {
                    $order->loadMissing('orderPvas');
                    $orderPvasList = $order->orderPvas;
                }
            } else {
                $orderPvasList = $order->activeOrderPvas;
            }

            $orderPvasList->loadMissing([
                'orderStatus',
                'offerableVariation.childOfferableVariations.offerable.offer',
                'productVariationAttribute.product.principalImage',
                'productVariationAttribute.product.productType',
                'productVariationAttribute.variationAttribute.childVariationAttributes.attribute.typeAttribute',
                'productVariationAttribute.product.productVariationAttributes.variationAttribute.childVariationAttributes.attribute.typeAttribute',
            ]);

            $pvaIds = $orderPvasList->pluck('product_variation_attribute_id')->filter()->unique()->values()->all();
            $pvaStocks = self::pvaStockAndTrouble($pvaIds, $order->account_id);

            $orderPvaIds = $orderPvasList->pluck('id')->filter()->unique()->values()->all();
            $appliedOfferIdsByPva = self::resolveAppliedOfferIdsByOrderPva($orderPvasList);
            $offersByOrderPvaId = !empty($orderPvaIds)
                ? \App\Models\Offer::select(['id', 'title'])
                    ->whereIn('id', $orderPvaIds)
                    ->where('account_id', $order->account_id)
                    ->where('statut', 1)
                    ->get()
                    ->groupBy('id')
                    ->map(fn ($group) => $group->values()->toArray())
                    ->all()
                : [];
            $productAttributesCache = [];

            $orderPvasList->map(function ($orderPva) use (&$orderDataProducts, &$productAttributesCache, $returnLines, $pvaStocks, $offersByOrderPvaId, $appliedOfferIdsByPva) {
                // Créer un tableau avec les données de base du produit
                if (!$orderPva->productVariationAttribute || !$orderPva->productVariationAttribute->product) {
                    return;
                }

                $pvaId = $orderPva->product_variation_attribute_id;
                $pvaStockInfo = $pvaStocks[$pvaId] ?? [
                    'available_stock' => 0,
                    'real_stock' => 0,
                    'souffrance_quantity' => 0,
                    'souffrance' => 0,
                    'arriving_stock' => 0,
                    'incoming_stock' => 0,
                ];

                $pva = $orderPva->productVariationAttribute;
                $variationAttribute = $pva?->variationAttribute;
                $product = $pva?->product;

                if (!isset($orderDataProducts[$orderPva->id]))
                    $orderDataProducts[$orderPva->id] = [
                        "id" => $product?->id,
                        "title" => $product?->title ?? 'Produit supprimé',
                        "reference" => $product?->reference ?? '',
                        "created_at" => $orderPva->created_at,
                        "principalImage" => $product?->principalImage,
                        "productType" => $product?->productType ? $product->productType->only(['id', 'title']) : null,
                        "available_stock" => $pvaStockInfo['available_stock'],
                        "real_stock" => $pvaStockInfo['real_stock'],
                        "souffrance_quantity" => $pvaStockInfo['souffrance_quantity'],
                        "souffrance" => $pvaStockInfo['souffrance'],
                        "arriving_stock" => $pvaStockInfo['arriving_stock'],
                        "incoming_stock" => $pvaStockInfo['incoming_stock'],
                        "applied_offer_ids" => $appliedOfferIdsByPva[$orderPva->id] ?? [],
                    ];
                $orderDataProducts[$orderPva->id]['productVariations'][$orderPva->id] = [
                    "id" => $orderPva->id,
                    "product_variation_attribute_id" => $pvaId,
                    "price" => $orderPva->price,
                    "discount" => $orderPva->discount,
                    "quantity" => $orderPva->quantity,
                    "order_status_id" => $orderPva->orderStatus ? $orderPva->orderStatus->only('id', 'title') : null,
                    "returned_quantity" => $returnLines[$orderPva->id]['returned_quantity'] ?? 0,
                    "returnable_quantity" => $returnLines[$orderPva->id]['returnable_quantity'] ?? 0,
                    "refund_unit_price" => $returnLines[$orderPva->id]['refund_unit_price'] ?? (float) $orderPva->price,
                    "available_stock" => $pvaStockInfo['available_stock'],
                    "real_stock" => $pvaStockInfo['real_stock'],
                    "souffrance_quantity" => $pvaStockInfo['souffrance_quantity'],
                    "souffrance" => $pvaStockInfo['souffrance'],
                    "arriving_stock" => $pvaStockInfo['arriving_stock'],
                    "incoming_stock" => $pvaStockInfo['incoming_stock'],
                    "applied_offer_ids" => $appliedOfferIdsByPva[$orderPva->id] ?? [],
                ];
                $orderDataProducts[$orderPva->id]['productVariations'][$orderPva->id]['offers'] = $offersByOrderPvaId[$orderPva->id] ?? [];
                $orderDataProducts[$orderPva->id]['productVariations'][$orderPva->id]['selectedOffer'] = null;
                $firstOffer = $orderPva->offerable_variation_id
                    ? ($orderPva->offerableVariation?->childOfferableVariations?->first()?->offerable?->offer
                        ?? $orderPva->offerableVariation?->offerable?->offer)
                    : null;
                if ($firstOffer) {
                    $orderDataProducts[$orderPva->id]['productVariations'][$orderPva->id]['selectedOffer'] = [
                        "id" => $firstOffer->id,
                        "title" => $firstOffer->title,
                    ];
                }
                $orderDataProducts[$orderPva->id]['productVariations'][$orderPva->id]['selectedAttributes'] = $variationAttribute?->childVariationAttributes ? $variationAttribute->childVariationAttributes->map(function ($childVariationAttribute) {
                    // Vérifier si l'attribut a un type
                    if ($childVariationAttribute->attribute && $childVariationAttribute->attribute->typeAttribute) {
                        // Retourner les données formatées pour chaque attribut de variation
                        return [
                            "id" => $childVariationAttribute->id,
                            "attribute_type" => $childVariationAttribute->attribute->typeAttribute->title,
                            "title" => $childVariationAttribute->attribute->title
                        ];
                    }
                })->filter() : collect();
                // Récupérer les variations d'attributs pour chaque produit
                if ($product) {
                    if (!array_key_exists($product->id, $productAttributesCache)) {
                        $productAttributesCache[$product->id] = $product->productVariationAttributes ? $product->productVariationAttributes->flatMap(function ($productVariationAttribute) {
                            return $productVariationAttribute->variationAttribute?->childVariationAttributes ? $productVariationAttribute->variationAttribute->childVariationAttributes->map(function ($childVariationAttribute) {
                                // Vérifier si l'attribut a un type
                                if ($childVariationAttribute->attribute && $childVariationAttribute->attribute->typeAttribute) {
                                    // Retourner les données formatées pour chaque attribut de variation
                                    return [
                                        "id" => $childVariationAttribute->attribute->id,
                                        "attribute_type" => $childVariationAttribute->attribute->typeAttribute->title,
                                        "title" => $childVariationAttribute->attribute->title
                                    ];
                                }
                            }) : [];
                        })->unique()->values() : collect();
                    }
                    $orderDataProducts[$orderPva->id]['attributes'] = $productAttributesCache[$product->id];
                } else {
                    $orderDataProducts[$orderPva->id]['attributes'] = collect();
                }
            });
            $productDatas = collect($orderDataProducts)->map(function ($orderDataProduct) {
                $orderDataProduct["productVariations"] = collect($orderDataProduct["productVariations"])->values();
                return $orderDataProduct;
            })->values();
            $data['products']['active'] = HelperFunctions::getPagination(collect($productDatas), $filters['pagination']['per_page'], $filters['pagination']['current_page']);
        }

        if (isset($request['comments']['active'])) {
            $model = 'App\\Models\\OrderComment';
            $request['comments']['active']['where'] = ['column' => 'order_id', 'value' => $order->id];
            $comments = FilterController::searchs(
                new Request($request['comments']['active']),
                $model,
                ['id', 'title'],
                false,
                [],
                \App\Models\OrderComment::with(['comment', 'accountUser.user.images'])
            )->map(function ($activeComment) {
                return [
                    "id" => $activeComment->id,
                    "title" => $activeComment->comment?->title ?? 'AfraDelivery',
                    "note" => $activeComment->title,
                    "created_at" => $activeComment->created_at,
                    "postpone" => $activeComment->postpone,
                    "statut" => $activeComment->order_status_id,
                    "employee" => [
                        "id" => $activeComment->accountUser?->id,
                        "name" => trim(($activeComment->accountUser?->user?->firstname ?? '') . " " . ($activeComment->accountUser?->user?->lastname ?? '')),
                        "images" => $activeComment->accountUser?->user?->images
                    ]
                ];
            });
            $filters = HelperFunctions::filterColumns($request['comments']['active'], ['title']);
            $data['comments']['active'] = HelperFunctions::getPagination(collect($comments), $filters['pagination']['per_page'], $filters['pagination']['current_page']);
        }
        return response()->json([
            'statut' => 1,
            'data' => $data
        ]);
    }


    public static function changeStatus(Request $request, $order = null)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|exists:comments,id|max:255',
            'postponed' => 'nullable|date',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'data' => $validator->errors(),
            ], 422);
        }
        $comment = Comment::find($request['id']);

        // Calculate comment score based on timing, considering postponed periods
        if (!function_exists('calculateDayBasedScore')) {
            require_once app_path('Helpers/OrderScoreHelper.php');
        }

        $commentScore = calculateDayBasedScore($order->created_at, now(), $order->id);
        $orderStatut = $comment->statut == 2 ? $order->order_status_id : ($comment->new_statut ? $comment->new_statut : $comment->parentComment->current_statut);
        \App\Support\Orders\StatusTransitions::guard($order, $orderStatut ? (int) $orderStatut : null, [
            'comment_id' => $comment->id,
            'source' => 'OrderController::changeStatus',
        ]);

        // the date a "postponed" reason asks for: kept on the history row and returned so update() sets the callback
        $postponed = $comment->postponed && ! empty($request['postponed'])
            ? \Carbon\Carbon::parse($request['postponed'])->setTimezone(config('app.timezone'))
            : null;

        $comment->orders()->attach($order->id, [
            'title' => ($request['title']) ? $request['title'] : $comment->title,
            'order_status_id' => $orderStatut,
            'account_user_id' => getAccountUser()->id,
            'score' => $commentScore,
            'postpone' => $postponed?->toDateTimeString(),
            'created_at' => now(),
            'updated_at' => now()
        ]);

        // Recalculate total order score
        // Note: No longer updating orders table score since we removed the column
        // Score is now calculated on-demand from account_user_order_status and order_comment tables

        return ['statut' => $orderStatut, 'is_change' => 0, 'postponed' => $postponed];
    }

    public static function update(Request $requests, $local = 0)
    {
        // The resource route passes the `{order}` URL parameter as the second
        // argument. This method also uses that argument as an internal mode flag
        // (0 = HTTP update, 1/2 = internal callers), so normalize the resource
        // route before the status-transition logic below.
        $route = function_exists('request') ? request()->route() : null;
        if ($route?->getName() === 'orders.update') {
            $local = 0;
        }

        $productsToActive = [];
        $afraSync = [];
        $validator = Validator::make($requests->except('_method'), [
            // an order can only be changed by the account that owns it (the model scope hides the others)
            '*.id' => ['required', fn ($attribute, $value, $fail) => OrderOwnership::ownsOrder($value) ?: $fail('not exist')],
            '*.comment.id' => 'exists:comments,id|max:255',
            '*.comment.carrier_price' => 'numeric|max:255',
            '*.comment.postponed' => 'date',
            '*.customer_id' => [fn ($attribute, $value, $fail) => OrderOwnership::ownsCustomer($value) ?: $fail('not exist')],
            '*.pickup_id' => ['nullable', fn ($attribute, $value, $fail) => OrderOwnership::ownsPickup($value) ?: $fail('not exist')],
            '*.shipment_id' => ['nullable', fn ($attribute, $value, $fail) => OrderOwnership::ownsShipment($value) ?: $fail('not exist')],
            '*.brand_source_id' => ['nullable', fn ($attribute, $value, $fail) => OrderOwnership::ownsBrandSource($value) ?: $fail('not exist')],
            '*.warehouse_id' => [
                'exists:warehouses,id',
                function ($attribute, $value, $fail) {
                    $account = getAccountUser()->account_id;
                    $warehouse = Warehouse::where(['id' => $value, 'account_id' => $account])->first();
                    if (!$warehouse) {
                        $fail("not exist");
                    }
                },
            ],
            '*.productsToInactive.*' => [
                'required',
                fn ($attribute, $value, $fail) => OrderOwnership::lineBelongsToOrder($value, $requests->input(explode('.', $attribute)[0] . '.id')) ?: $fail('not exist'),
            ],
            '*.productsToUpdate.*.id' => [
                'required',
                fn ($attribute, $value, $fail) => OrderOwnership::lineBelongsToOrder($value, $requests->input(explode('.', $attribute)[0] . '.id')) ?: $fail('not exist'),
            ],
            '*.productsToUpdate.*.quantity' => 'required|numeric',
            '*.productsToUpdate.*.offers' => 'nullable|array',
            '*.productsToUpdate.*.offers.*' => 'exists:offers,id',
            '*.productsToActive.*.offers' => 'nullable|array',
            '*.productsToActive.*.offers.*' => 'exists:offers,id',
            '*.productsToActive.*.attributes' => 'required|exists:attributes,id|max:255',
            '*.productsToActive.*.quantity' => 'required|numeric',
            '*.productsToActive.*.price' => 'numeric',
            '*.productsToActive.*.id' => [
                'required',
                'int',
                function ($attribute, $value, $fail) use ($requests, &$productsToActive) {
                    $account = (int) getAccountUser()->account_id;
                    // Extract index from attribute name
                    $index = str_replace(['*', '.id'], '', $attribute);
                    // Get the ID and title from the request
                    $dataProduct = [
                        'attributes' => (array) ($requests->input("{$index}.attributes") ?? []),
                        'offers' => (array) ($requests->input("{$index}.offers") ?? []),
                        'quantity' => $requests->input("{$index}.quantity"),
                        'price' => $requests->input("{$index}.price"),
                        'discount' => $requests->input("{$index}.discount"),
                    ]; // Get ID from request
                    $accountUsers = Account::find($account)?->accountUsers->pluck('id')->toArray() ?? [];
                    $productAttributes = Product::with([
                        'productVariationAttributes.variationAttribute.childVariationAttributes' => function ($vattributes) use ($dataProduct) {
                            $vattributes->whereIn('attribute_id', $dataProduct['attributes']);
                        }
                    ])->where(['id' => $value])->whereIn("account_user_id", $accountUsers)->first();

                    if (!$productAttributes) {
                        $fail("not exist");
                        return;
                    }

                    $productAttributes->productVariationAttributes->map(function ($pva) use (&$productsToActive, $dataProduct, $index, $account) {
                        $childs = $pva->variationAttribute->childVariationAttributes->map(function ($child) {
                            return $child->attribute_id;
                        });
                        $childPvas = $childs->toArray();
                        sort($childPvas);
                        $expectedAttrs = $dataProduct['attributes'];
                        sort($expectedAttrs);
                        if ($childPvas == $expectedAttrs) {
                            $offerIds = self::resolveOfferablePivotIds($account, $dataProduct['offers']);
                            $productsToActive[$index] = ['id' => $pva->id, 'discount' => $dataProduct['discount'], 'price' => $dataProduct['price'], 'offerables' => $offerIds, 'quantity' => $dataProduct['quantity']];
                        }
                    })->toArray();

                    if (!isset($productsToActive[$index])) {
                        $fail("not Exists");
                    }
                },
            ],

        ]);
        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'data' => $validator->errors(),
            ], 422);
        }
        // Calls to the Afra API are collected here and run once the transaction is committed:
        // an external call must not hold database locks, and must not happen for a change that rolls back.
        $afterCommit = [];

        // One transaction for the whole batch: a failure halfway must not leave an order half updated.
        $actorId = getAccountUser()?->id;
        $orders = \App\Services\Notifications\OrderNotificationContext::batch(
            fn () => DB::transaction(fn () => collect($requests->except('_method'))->map(function ($request, $orderIndex) use ($productsToActive, $local, &$afraSync, &$afterCommit) {
            $comment = null;
            //récupérer la commande a modifier
            $order = Order::find($request['id']);
            $afraService = app(AfraShippingService::class);
            $afraEligible = $local === 0 && (int) $order->account_id === (int) getAccountUser()->account_id
                && AfraShippingService::isAfraOrder($order) && (bool) $order->shipping_code;
            $previousStatus = (int) $order->order_status_id;
            // kept before the update: taking an order out of its pickup may clear its shipping code
            $previousAfraCode = (string) $order->shipping_code;
            $previousFingerprint = $afraEligible ? $afraService->fingerprint($order) : null;
            //vérifier si y a un changement des informations du client
            if (isset($request['customer'])) {
                $request['customer']['id'] = $order->customer_id;
                $customerUpdate = CustomerController::update(new Request([$request['customer']]), $order->customer_id, $isOrder = 1);
                if ($customerUpdate->first()['addresses']) {
                    $order->addresses()->detach();
                    $addresses = collect($customerUpdate->first()['addresses'])->pluck('id');
                    $order->addresses()->attach($addresses);
                }
                if ($customerUpdate->first()['phones']) {
                    $order->phones()->detach();
                    $phones = collect($customerUpdate->first()['phones'])->pluck('id');
                    $order->phones()->attach($phones);
                }
                if ($order->comments->first()) {
                    $commentData = [
                        'id' => $order->comments->first()->id,
                        'title' => "changement d'information du client",
                    ];
                    $comment = OrderController::changeStatus(new Request($commentData), $order);
                }
            }
            if (isset($request['comment'])) {
                $comment = OrderController::changeStatus(new Request(collect($request['comment'])->toArray()), $order);
                // saved with the order below; any other status change clears it (Order::booted)
                if (! empty($comment['postponed'])) {
                    $order->callback_at = $comment['postponed'];
                }
                if (isset($request['comment']['id'])) {
                    self::maybeStampExhausted($order, (int) $request['comment']['id']);
                }
                if ($comment['statut'] == 2) {
                    $request['shipping_code'] = null;
                    $request['pickup_id'] = null;
                } elseif ($comment['statut'] == 3) {
                    $request['pickup_id'] = null;
                }
            }
            //vérifier si le dépôt est changé
            if (isset($request['warehouse_id']) && $request['warehouse_id'] !== $order->warehouse_id) {
                if ($order->comments->first()) {
                    $commentData = [
                        'id' => $order->comments->first()->id,
                        'title' => "changement du dépôt principale",
                    ];
                    $comment = OrderController::changeStatus(new Request($commentData), $order);
                }
            }
            //verifier si y a un changement au niveau des produits avant l'envoi
            if ((isset($request['productsToUpdate']) && isset($request['productsToActive']) && isset($request['productsToInactive'])) && in_array($order->order_status_id, [1, 4])) {
                $commentParent = Comment::where(['current_statut' => $order->order_status_id])->first();
                if ($commentParent) {
                    $commentUpdate = $commentParent->childComments->where('is_change', 3)->first();
                    if ($commentUpdate) {
                        $commentData = [
                            'id' => $commentUpdate->id,
                            'title' => $commentUpdate->title,
                        ];
                        $comment = OrderController::changeStatus(new Request($commentData), $order);
                    }
                }
            }
            $request['note'] = isset($request['note']) ? $request['note'] : null;
            if ($comment !== null) {
                $request['order_status_id'] = $comment['statut'];
            } else {
                $request['order_status_id'] = $order->order_status_id;
            }
            $order_only = collect($request)->only('warehouse_id', 'discount', 'order_status_id', 'city_id', 'brand_source_id', 'payment_type_id', 'payment_method_id', 'pickup_id', 'real_carrier_price', 'shipment_id', 'shipping_code', 'note', 'meta', 'carrier_price', 'sync');

            $order->update($order_only->all());
            if ($comment !== null) {
                $order->orderPvas()->where('order_status_id', $previousStatus)->update(['order_status_id' => $comment['statut']]);
            }

            // Note: The legacy logic that created "PR" or "CH" specific orders has been removed
            // since returns and exchanges are now handled by createExchange()

            // Note: The legacy logic that created "PR" or "CH" specific orders has been removed
            // since returns and exchanges are now handled by createExchange()

            if (isset($request['productsToInactive'])) {
                foreach ($request['productsToInactive'] as $pvaData) {
                    $orderPva = OrderPva::find($pvaData);
                    $orderPva->update(['order_status_id' => 2]);
                }
            }
            if (isset($request['productsToActive'])) {
                // $productsToActive is keyed "<order index>.productsToActive.<n>": keep this order's lines only
                $ownProducts = array_filter(
                    $productsToActive,
                    fn ($key) => str_starts_with((string) $key, $orderIndex . '.productsToActive.'),
                    ARRAY_FILTER_USE_KEY
                );
                foreach ($ownProducts as $pvaData) {
                    $productVariationAttribute = ProductVariationAttribute::find($pvaData['id']);
                    $product = Product::find($productVariationAttribute->product_id);
                    $initial_price = $product?->price?->first()?->price ?? 0;
                    $productPrice = isset($pvaData['price']) ? $pvaData['price'] : $initial_price;
                    $discount = isset($pvaData['discount']) ? $pvaData['discount'] : 0;
                    $realPrice = $product?->orderPvas?->first()?->price ?? 0;
                    $createdOrderPva = OrderPva::create([
                        'order_id' => $order->id,
                        'product_variation_attribute_id' => $productVariationAttribute->id,
                        'quantity' => $pvaData['quantity'],
                        'price' => $productPrice,
                        'realprice' => $realPrice,
                        'initial_price' => $initial_price,
                        'discount' => $discount,
                        'order_status_id' => $order->order_status_id,
                        'account_user_id' => getAccountUser()->id,
                        'created_at' => now(),
                        'updated_at' => now()
                    ]);
                    if (!empty($pvaData['offerables'])) {
                        self::attachOfferablesIdempotent($createdOrderPva, (array) $pvaData['offerables'], (int) $order->account_id);
                    }
                }
            }
            if (isset($request['productsToUpdate'])) {
                foreach ($request['productsToUpdate'] as $pvaData) {
                    $orderPva = OrderPva::find($pvaData['id']);
                    if ($pvaData['quantity'] >= $orderPva->quantity) {
                        $orderPva->update([
                            'quantity' => $pvaData['quantity'],
                            'price' => isset($pvaData['price']) ? $pvaData['price'] : $orderPva->price,
                            'discount' => isset($pvaData['discount']) ? $pvaData['discount'] : $orderPva->discount,
                            'account_user_id' => getAccountUser()->id,
                        ]);
                    } else {
                        $productVariationAttribute = ProductVariationAttribute::find($orderPva->product_variation_attribute_id);
                        $CanceledQty = $orderPva->quantity - $pvaData['quantity'];
                        $orderPva->update([
                            'quantity' => $pvaData['quantity'],
                            'price' => isset($pvaData['price']) ? $pvaData['price'] : $orderPva->price,
                            'realprice' => isset($pvaData['realprice']) ? $pvaData['realprice'] : $orderPva->realprice,
                            'discount' => isset($pvaData['discount']) ? $pvaData['discount'] : $orderPva->discount,
                            'account_user_id' => getAccountUser()->id,
                        ]);
                        $productVariationAttribute->orders()->attach(
                            $order->id,
                            [
                                'quantity' => $CanceledQty,
                                'price' => $orderPva->price,
                                'realprice' => $orderPva->realprice,
                                'initial_price' => $orderPva->initial_price,
                                'discount' => $orderPva->discount,
                                'order_status_id' => 2,
                                'account_user_id' => getAccountUser()->id,
                                'created_at' => now(),
                                'updated_at' => now()
                            ]
                        );
                    }
                    if (!empty($pvaData['offers']) && is_array($pvaData['offers'])) {
                        $resolvedOfferables = self::resolveOfferablePivotIds((int) $order->account_id, $pvaData['offers']);
                        if (!empty($resolvedOfferables)) {
                            self::attachOfferablesIdempotent($orderPva, $resolvedOfferables, (int) $order->account_id);
                        }
                    } elseif (!empty($pvaData['offerables']) && is_array($pvaData['offerables'])) {
                        self::attachOfferablesIdempotent($orderPva, $pvaData['offerables'], (int) $order->account_id);
                    }
                }
            }
            // Note: No longer updating order score in orders table since we removed the column
            // Score is now calculated on-demand from account_user_order_status and order_comment tables

            CompensationableController::edit($order->id);
            if ($afraEligible) {
                $accountUserId = getAccountUser()->id;
                $afterCommit[] = function () use ($order, $afraService, $previousStatus, $previousAfraCode, $previousFingerprint, $accountUserId, &$afraSync) {
                    $updatedOrder = Order::find($order->id);
                    $leftAfraPickup = !AfraShippingService::isAfraOrder($updatedOrder);
                    $cancelled = $previousStatus !== AfraShippingService::CANCELLED_STATUS
                        && (int) $updatedOrder->order_status_id === AfraShippingService::CANCELLED_STATUS;
                    if ($leftAfraPickup || $cancelled) {
                        $afraSync[$order->id]['delete'] = $afraService->cancelAtAfra($updatedOrder, $previousAfraCode, $accountUserId);
                    } elseif ($updatedOrder->shipping_code) {
                        if ($previousFingerprint !== $afraService->fingerprint($updatedOrder)) {
                            $afraSync[$order->id]['update'] = $afraService->update($updatedOrder, $accountUserId);
                        }
                        if ($previousStatus !== AfraShippingService::RETURN_STATUS && (int) $updatedOrder->order_status_id === AfraShippingService::RETURN_STATUS) {
                            $afraSync[$order->id]['return'] = $afraService->requestReturn($updatedOrder, $accountUserId);
                        }
                    }
                };
            }

            // If enabled for this account, confirmation creates a preparation pickup. The
            // remote carrier call is dispatched only after the surrounding transaction commits.
            if ($local === 0
                && $previousStatus !== OrderStatusId::CONFIRMED
                && (int) $order->order_status_id === OrderStatusId::CONFIRMED) {
                $actorId = (int) (getAccountUser()?->id ?? 0);
                $syncTarget = app(\App\Services\OrderConfirmationSyncService::class)
                    ->prepareConfirmation($order, $actorId);
                if ($syncTarget) {
                    $accountId = (int) $order->account_id;
                    $pickupId = $syncTarget['pickup_id'];
                    $orderId = $syncTarget['order_id'];
                    $afterCommit[] = function () use ($accountId, $pickupId, $actorId, $orderId) {
                        \App\Jobs\SyncOrderConfirmationJob::dispatch($accountId, $pickupId, $actorId, $orderId);
                    };
                }
            }
            if ($local == 1)
                return $order->activeOrderPvas;
            if ($local == 2)
                return $order;
            return $order;
        })),
            excludeActorId: $actorId ? (int) $actorId : null,
            external: false,
        );

        // Run the Afra calls after the outermost transaction commits. When update() is itself part of
        // a bigger transaction (pickups, shipments) they wait for that commit, and their outcome
        // is then not part of this response.
        $runAfterCommit = function () use (&$afterCommit) {
            foreach ($afterCommit as $callback) {
                $callback();
            }
        };
        if (DB::transactionLevel() === 0) {
            $runAfterCommit();
        } elseif ($afterCommit !== []) {
            DB::afterCommit($runAfterCommit);
        }

        if ($local == 1 || $local == 2)
            return $orders;
        return response()->json([
            'statut' => 1,
            'data' => $orders,
            'afra_sync' => $afraSync,
        ]);
    }

    public function destroy($id)
    {
        $order = Order::find($id);

        if (!$order) {
            return response()->json([
                'statut' => 0,
                'data' => 'not exist'
            ], 404);
        }

        // Only orders that never left the shop can be deleted: pending, abandoned or out of stock.
        // Anything else has stock, pickups, payments or a carrier attached and must follow its status flow.
        if (!in_array((int) $order->order_status_id, [1, 2, 3], true)) {
            return response()->json([
                'statut' => 0,
                'data' => 'Only pending, abandoned or out-of-stock orders can be deleted.',
            ], 422);
        }

        DB::transaction(function () use ($order) {
            $order->orderPvas()->delete();
            $order->delete();
        });

        return response()->json([
            'statut' => 1,
            'data' => $order,
        ]);
    }

    /**
     * The variation of a product made of exactly these attributes (same matching as order creation);
     * without attributes, the only variation of a product that has no options.
     */
    private function resolveVariationId($productId, array $attributeIds): ?int
    {
        $wanted = collect($attributeIds)->map(fn ($id) => (int) $id)->sort()->values()->all();
        if (! $productId) {
            return null;
        }

        $variations = ProductVariationAttribute::with('variationAttribute.childVariationAttributes')
            ->where('product_id', $productId)->get();

        foreach ($variations as $variation) {
            $have = collect($variation->variationAttribute?->childVariationAttributes)->pluck('attribute_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            if ($have === $wanted) {
                return $variation->id;
            }
        }

        return ! $wanted && $variations->count() === 1 ? $variations->first()->id : null;
    }

    /** The code as is when free for the account, otherwise with -2, -3 ... appended. */
    private function uniqueOrderCode(int $accountId, string $code): string
    {
        $candidate = $code;
        $suffix = 2;
        while (Order::withoutGlobalScopes()->where('account_id', $accountId)->where('code', $candidate)->exists()) {
            $candidate = $code . '-' . $suffix++;
        }

        return $candidate;
    }

    /**
     * A customer sends products back: a return order (type "return", the pieces coming back) and, for an
     * exchange, a new sale with what goes out. One original sale per request, of the same customer, that the
     * customer has (in delivery, delivered, paid), and never more pieces than sold less those already on a return.
     *
     * Money: a returned piece is worth what the customer paid for it (its price less its share of the order
     * discount; shipping is not refunded). The exchange sale carries its products at their price, the value of
     * what comes back as its discount and the shipping charged: the courier collects the difference plus the
     * shipping, and what the returned pieces are worth above the new ones is a refund due to the customer.
     */
    public function createExchange(Request $request)
    {
        $validator = Validator::make($request->all(), [
            // everything referenced must belong to the account of the user
            'customer_id' => ['required', fn ($attribute, $value, $fail) => OrderOwnership::ownsCustomer($value) ?: $fail('not exist')],
            'resolution_type' => 'required|in:refund,exchange',
            // shipping charged to the customer for the exchange parcel
            'carrier_price' => 'nullable|numeric|min:0',

            // Validate the items being returned
            'items_to_return' => 'required|array|min:1',
            'items_to_return.*.source_order_pva_id' => ['required', fn ($attribute, $value, $fail) => OrderOwnership::ownsOrderLine($value) ?: $fail('not exist')],
            'items_to_return.*.quantity' => 'required|integer|min:1',

            // Validate the new items for an exchange
            'items_to_exchange' => 'required_if:resolution_type,exchange|array|min:1',
            // an exchange item is a variation id, or a product with the attributes the customer picked
            'items_to_exchange.*.pva_id' => ['required_without:items_to_exchange.*.product_id', 'nullable', fn ($attribute, $value, $fail) => $value === null || OrderOwnership::ownsProductVariation($value) ?: $fail('not exist')],
            'items_to_exchange.*.product_id' => ['required_without:items_to_exchange.*.pva_id', 'nullable', fn ($attribute, $value, $fail) => $value === null || \App\Support\ProductOwnership::owns($value) ?: $fail('not exist')],
            // empty for a product without options (its only variation)
            'items_to_exchange.*.attributes' => 'nullable|array',
            'items_to_exchange.*.attributes.*' => 'integer|exists:attributes,id',
            'items_to_exchange.*.quantity' => 'required|integer|min:1',
            // the unit price agreed with the customer, otherwise the product price
            'items_to_exchange.*.price' => 'nullable|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json(['statut' => 0, 'data' => $validator->errors()], 422);
        }

        $exchangeItems = [];
        if ($request->resolution_type === 'exchange') {
            foreach ((array) $request->input('items_to_exchange', []) as $index => $item) {
                $pvaId = $item['pva_id'] ?? $this->resolveVariationId($item['product_id'] ?? null, $item['attributes'] ?? []);
                if (! $pvaId) {
                    return response()->json(['statut' => 0, 'data' => ["items_to_exchange.{$index}.attributes" => ['no variation matches these attributes']]], 422);
                }
                $price = $item['price'] ?? null;
                $exchangeItems[] = ['pva_id' => (int) $pvaId, 'quantity' => (int) $item['quantity'], 'price' => $price === null || $price === '' ? null : (float) $price];
            }
        }

        // pieces asked per original line: a line sent twice counts once, with both quantities
        $asked = [];
        foreach ((array) $request->input('items_to_return') as $index => $item) {
            $lineId = (int) $item['source_order_pva_id'];
            $asked[$lineId] = [
                'index' => $asked[$lineId]['index'] ?? $index,
                'quantity' => ($asked[$lineId]['quantity'] ?? 0) + (int) $item['quantity'],
            ];
        }

        $originalIds = OrderPva::whereIn('id', array_keys($asked))->distinct()->pluck('order_id');
        if ($originalIds->count() !== 1) {
            return response()->json(['statut' => 0, 'data' => ['items_to_return' => ['Return the products of one order at a time.']]], 422);
        }

        try {
            $actorId = getAccountUser()?->id;
            $result = \App\Services\Notifications\OrderNotificationContext::batch(
                fn () => DB::transaction(function () use ($request, $asked, $exchangeItems, $originalIds) {
                $accountUser = getAccountUser();
                $accountId = $accountUser->account_id;

                // locked: two agents returning the same pieces at the same time cannot both pass the checks
                $original = Order::lockForUpdate()->find($originalIds->first());
                if (! $original || (int) $original->customer_id !== (int) $request->customer_id) {
                    throw ValidationException::withMessages(['customer_id' => ['This order belongs to another customer.']]);
                }
                if (! ReturnRules::isReturnable($original)) {
                    $status = $original->orderStatus?->title ?? $original->order_status_id;
                    throw ValidationException::withMessages(['items_to_return' => ["Order {$original->code} cannot be returned ({$status}): only a sale in delivery, delivered or paid can."]]);
                }

                $lines = ReturnRules::lines($original);
                $returnedValue = 0.0;
                foreach ($asked as $lineId => $item) {
                    $line = $lines[$lineId] ?? null;
                    if (! $line) {
                        throw ValidationException::withMessages(["items_to_return.{$item['index']}.source_order_pva_id" => ['This product is no longer on the order.']]);
                    }
                    if ($item['quantity'] > $line['returnable_quantity']) {
                        throw ValidationException::withMessages(["items_to_return.{$item['index']}.quantity" => [
                            $line['returnable_quantity'] > 0
                                ? "Only {$line['returnable_quantity']} piece(s) of this product can still be returned."
                                : 'This product has already been returned.',
                        ]]);
                    }
                    $returnedValue += $line['refund_unit_price'] * $item['quantity'];
                }
                $returnedValue = round($returnedValue, 2);

                // the exchange products at the agreed price, otherwise the product price
                $outgoing = [];
                foreach ($exchangeItems as $item) {
                    $variation = ProductVariationAttribute::find($item['pva_id']);
                    $catalogPrice = (float) (Product::find($variation->product_id)?->price->first()?->price ?? 0);
                    $outgoing[] = $item + ['catalog_price' => $catalogPrice, 'unit_price' => $item['price'] ?? $catalogPrice];
                }
                $exchangedValue = round(array_sum(array_map(fn ($item) => $item['unit_price'] * $item['quantity'], $outgoing)), 2);
                $isExchange = $request->resolution_type === 'exchange';
                $shipping = $isExchange ? round((float) ($request->carrier_price ?? 0), 2) : 0.0;
                $credit = $isExchange ? min($returnedValue, $exchangedValue) : 0.0;
                $toCollect = round($exchangedValue - $credit + $shipping, 2);
                $refundDue = round($returnedValue - $credit, 2);

                // the customer has the parcel: an order still in delivery is delivered (the usual "Livrée" reason)
                if ((int) $original->order_status_id === \App\Support\Orders\OrderStatus::IN_DELIVERY) {
                    $delivered = Comment::where('new_statut', \App\Support\Orders\OrderStatus::DELIVERED)->where('statut', 1)->first();
                    if ($delivered) {
                        self::update(new Request([['id' => $original->id, 'comment' => ['id' => $delivered->id, 'title' => 'Livrée (retour / échange à la porte)']]]), 1);
                    } else {
                        $oldStatus = $original->order_status_id;
                        $original->update(['order_status_id' => \App\Support\Orders\OrderStatus::DELIVERED]);
                        $original->orderPvas()->where('order_status_id', $oldStatus)->update(['order_status_id' => \App\Support\Orders\OrderStatus::DELIVERED]);
                    }
                    $original->refresh();
                }

                $baseCode = $original->code ?: DefaultCodeController::getAccountCode('return', $accountId);
                $copied = [
                    'account_id' => $accountId,
                    'customer_id' => $original->customer_id,
                    'order_id' => $original->id,
                    'warehouse_id' => $original->warehouse_id,
                    'payment_type_id' => $original->payment_type_id ?? 1,
                    'payment_method_id' => $original->payment_method_id ?? 1,
                    'brand_source_id' => $original->brand_source_id,
                    'adresse' => $original->adresse,
                    'city_id' => $original->city_id,
                ];

                // the phones and addresses of the original order (those of the customer when it has none):
                // the courier, Afra and the work screens read them on the order
                $phoneIds = $original->activePhones()->pluck('phones.id');
                if ($phoneIds->isEmpty() && $original->customer) {
                    $phoneIds = $original->customer->activePhones()->pluck('phones.id');
                }
                $addressIds = $original->activeAddresses()->pluck('addresses.id');
                if ($addressIds->isEmpty() && $original->customer) {
                    $addressIds = $original->customer->activeAddresses()->pluck('addresses.id');
                }
                $pivot = ['statut' => 1, 'created_at' => now(), 'updated_at' => now()];
                $attachContact = function (Order $order) use ($phoneIds, $addressIds, $pivot) {
                    $order->phones()->syncWithoutDetaching($phoneIds->mapWithKeys(fn ($id) => [$id => $pivot])->all());
                    $order->addresses()->syncWithoutDetaching($addressIds->mapWithKeys(fn ($id) => [$id => $pivot])->all());
                };

                $money = fn (float $amount) => number_format($amount, 2, ',', ' ') . ' DH';
                $pieces = array_sum(array_column($asked, 'quantity'));

                // 1. The return: the pieces travel back to the warehouse (in delivery), nothing to collect.
                $returnOrder = Order::create($copied + [
                    'order_status_id' => \App\Support\Orders\OrderStatus::IN_DELIVERY,
                    'type' => 'return',
                    'code' => $this->uniqueOrderCode($accountId, $baseCode . '-RT'),
                    'note' => $refundDue > 0 ? 'Remboursement dû au client : ' . $money($refundDue) : null,
                ]);
                foreach ($asked as $lineId => $item) {
                    $source = OrderPva::find($lineId);
                    OrderPva::create([
                        'order_id' => $returnOrder->id,
                        'product_variation_attribute_id' => $source->product_variation_attribute_id,
                        'source_order_pva_id' => $lineId,
                        'quantity' => $item['quantity'],
                        'price' => 0,
                        'order_status_id' => \App\Support\Orders\OrderStatus::IN_DELIVERY,
                        'account_user_id' => $accountUser->id,
                    ]);
                }
                $attachContact($returnOrder);

                // 2. The exchange: a new sale, to confirm and ship like any other order.
                $exchangeOrder = null;
                if ($isExchange) {
                    $exchangeOrder = Order::create($copied + [
                        'order_status_id' => \App\Support\Orders\OrderStatus::PENDING,
                        'type' => 'sale',
                        'code' => $this->uniqueOrderCode($accountId, $baseCode . '-EX'),
                        'carrier_price' => $shipping,
                        'discount' => $credit,
                        // printed on the parcel note: the courier takes the old products back
                        'note' => mb_substr("Échange de {$original->code} : reprendre {$pieces} article(s) chez le client.", 0, 255),
                    ]);
                    foreach ($outgoing as $item) {
                        OrderPva::create([
                            'order_id' => $exchangeOrder->id,
                            'product_variation_attribute_id' => $item['pva_id'],
                            'quantity' => $item['quantity'],
                            'price' => $item['unit_price'],
                            'initial_price' => $item['catalog_price'],
                            'discount' => 0,
                            'order_status_id' => \App\Support\Orders\OrderStatus::PENDING,
                            'account_user_id' => $accountUser->id,
                        ]);
                    }
                    $attachContact($exchangeOrder);
                }

                // 3. The history of the three orders says what happened (notes: no status changes).
                $summary = "Retour {$returnOrder->code} : {$pieces} article(s)"
                    . ($exchangeOrder ? " · échange {$exchangeOrder->code}, à encaisser {$money($toCollect)}" : '')
                    . ($refundDue > 0 ? " · remboursement dû {$money($refundDue)}" : '');
                $exchangeComment = (int) config('orders.exchange_comment');
                $returnComment = (int) config('orders.return_comment');
                self::historyNote($original, $exchangeOrder ? $exchangeComment : $returnComment, $summary, $accountUser->id);
                self::historyNote($returnOrder, $returnComment, "Retour de {$original->code}" . ($refundDue > 0 ? " · remboursement dû {$money($refundDue)}" : ''), $accountUser->id);
                if ($exchangeOrder) {
                    self::historyNote($exchangeOrder, $exchangeComment, "Échange de {$original->code} (retour {$returnOrder->code}) · à encaisser {$money($toCollect)}", $accountUser->id);
                }

                return [
                    'original_order_id' => $original->id,
                    'original_order_code' => $original->code,
                    'original_status_id' => (int) $original->order_status_id,
                    'return_order_id' => $returnOrder->id,
                    'return_order_code' => $returnOrder->code,
                    'exchange_order_id' => $exchangeOrder?->id,
                    'exchange_order_code' => $exchangeOrder?->code,
                    'returned_value' => $returnedValue,
                    'exchanged_value' => $exchangedValue,
                    'shipping' => $shipping,
                    'to_collect' => $toCollect,
                    'refund_due' => $refundDue,
                ];
            }),
                excludeActorId: $actorId ? (int) $actorId : null,
                external: false,
            );

            return response()->json([
                'statut' => 1,
                'data' => $result,
                'message' => 'Return/exchange processed successfully.'
            ]);
        } catch (ValidationException $e) {
            return response()->json(['statut' => 0, 'data' => $e->errors()], 422);
        } catch (\Throwable $e) {
            Log::error('Return/Exchange creation failed: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json(['statut' => 0, 'data' => $e->getMessage()], 500);
        }
    }

    /** A line in the order history that keeps the status: information, not a reason. */
    private static function historyNote(Order $order, int $commentId, string $title, int $accountUserId): void
    {
        OrderComment::create([
            'order_id' => $order->id,
            'comment_id' => $commentId > 0 && Comment::whereKey($commentId)->exists() ? $commentId : null,
            'title' => mb_substr($title, 0, 255),
            'order_status_id' => $order->order_status_id,
            'account_user_id' => $accountUserId,
        ]);
    }

    /**
     * The parcels (in delivery / in trouble, with a pickup) this order can take over: same city and exactly
     * the same products. The carrier can redirect such a parcel to another customer of the city.
     */
    public function swapCandidates($id)
    {
        $order = Order::where('account_id', getAccountUser()->account_id)
            ->with(['activeOrderPvas', 'customer.addresses'])
            ->find($id);
        if (!$order) {
            return response()->json(['statut' => 0, 'data' => 'Order not found'], 404);
        }

        $empty = response()->json(['statut' => 1, 'data' => [], 'city' => null]);

        // only an order that has not left the shop can receive a parcel
        if (!in_array((int) $order->order_status_id, [OrderStatusId::PENDING, OrderStatusId::CONFIRMED], true) || $order->pickup_id) {
            return $empty;
        }

        $cityId = $order->city_id ?? $order->customer?->addresses->first()?->city_id;
        $signature = self::productSignature($order->activeOrderPvas);
        if (!$cityId || $signature === '') {
            return $empty;
        }

        $candidates = Order::where('account_id', $order->account_id)
            ->whereIn('order_status_id', [OrderStatusId::IN_DELIVERY, OrderStatusId::IN_TROUBLE])
            ->whereNotNull('pickup_id')
            ->where('id', '!=', $order->id)
            ->where(function ($q) use ($cityId) {
                $q->where('city_id', $cityId)
                    ->orWhere(fn ($q2) => $q2->whereNull('city_id')
                        ->whereHas('customer.addresses', fn ($a) => $a->where('city_id', $cityId)));
            })
            // narrows in SQL, the exact content is compared below
            ->whereHas('activeOrderPvas', fn ($q) => $q->whereIn(
                'product_variation_attribute_id',
                $order->activeOrderPvas->pluck('product_variation_attribute_id')
            ))
            ->with([
                'activeOrderPvas.productVariationAttribute.product',
                'activeOrderPvas.productVariationAttribute.variationAttribute.childVariationAttributes.attribute',
                'customer.addresses',
                'customer.phones',
                'pickup.carrier',
                'orderStatus',
            ])
            ->orderByDesc('order_status_id') // in trouble first
            ->orderBy('updated_at')          // the longest stuck first
            ->limit(50)
            ->get()
            ->filter(fn ($candidate) => self::productSignature($candidate->activeOrderPvas) === $signature)
            ->values()
            ->map(fn ($candidate) => [
                'id' => $candidate->id,
                'code' => $candidate->code,
                'shipping_code' => $candidate->shipping_code,
                'status' => [
                    'id' => (int) $candidate->order_status_id,
                    'title' => $candidate->orderStatus?->title,
                ],
                'customer' => [
                    'name' => $candidate->customer?->name,
                    'phone' => $candidate->customer?->phones->first()?->title,
                ],
                'address' => $candidate->customer?->addresses->first()?->title,
                'carrier' => $candidate->pickup?->carrier ? $candidate->pickup->carrier->only('id', 'title') : null,
                'products' => $candidate->activeOrderPvas->map(function ($line) {
                    $pva = $line->productVariationAttribute;
                    $attributes = $pva?->variationAttribute?->childVariationAttributes
                        ? $pva->variationAttribute->childVariationAttributes->map(fn ($child) => $child->attribute?->code)->filter()->toArray()
                        : [];
                    $title = $pva?->product?->title ?? 'Produit supprimé';

                    return [
                        'title' => $attributes ? $title . ' ' . implode('-', $attributes) : $title,
                        'quantity' => (int) $line->quantity,
                    ];
                })->values(),
                'updated_at' => $candidate->updated_at,
            ]);

        return response()->json([
            'statut' => 1,
            'data' => $candidates,
            'city' => City::find($cityId)?->only('id', 'title'),
        ]);
    }

    /** "pvaId:quantity" pairs, sorted: two orders hold the same parcel content when their signatures are equal. */
    private static function productSignature($lines): string
    {
        return collect($lines)
            ->groupBy('product_variation_attribute_id')
            ->map(fn ($group, $pvaId) => $pvaId . ':' . $group->sum('quantity'))
            ->sort()
            ->implode('|');
    }

    /**
     * Swaps the delivery details from an in-transit order to a new confirmed order.
     * This is used when a customer cancels an order that is already out for delivery (or in trouble),
     * and a new customer order for the same item, in the same city, can take its place.
     *
     * @param int $inTransitOrderId The ID of the order whose parcel is with the carrier (status 6 or 9).
     * @param int $newOrderId The ID of the order that takes over the parcel (status 1 or 4; confirmed by the swap).
     * @return \Illuminate\Http\JsonResponse
     */
    public function swapDelivery($inTransitOrderId, $newOrderId)
    {
        // Basic validation to ensure we have two different, valid IDs.
        if ($inTransitOrderId == $newOrderId) {
            return response()->json(['statut' => 0, 'data' => 'The two order IDs must be different.'], 400);
        }

        try {
            $actorId = getAccountUser()?->id;
            $response = \App\Services\Notifications\OrderNotificationContext::batch(
                fn () => DB::transaction(function () use ($inTransitOrderId, $newOrderId) {
                // Lock the two order records to prevent any other processes from changing them during the swap.
                // Only the account's own orders can be swapped.
                $accountId = getAccountUser()->account_id;
                $inTransitOrder = Order::where('account_id', $accountId)->lockForUpdate()->find($inTransitOrderId);
                $newOrder = Order::where('account_id', $accountId)->lockForUpdate()->find($newOrderId);

                if (!$inTransitOrder || !$newOrder) {
                    throw new \Exception('One or both orders could not be found.');
                }

                // --- Business Logic Validations ---
                // 1. The original order MUST be with the carrier (in delivery or in trouble) and have a pickup_id.
                if (!in_array((int) $inTransitOrder->order_status_id, [OrderStatusId::IN_DELIVERY, OrderStatusId::IN_TROUBLE], true)) {
                    throw new \Exception("The first order ({$inTransitOrder->code}) is not in delivery or in trouble.");
                }
                if (is_null($inTransitOrder->pickup_id)) {
                    throw new \Exception("The first order ({$inTransitOrder->code}) does not have a pickup ID and cannot be swapped.");
                }

                // 2. The new order must not have left the shop: pending (confirmed by the swap) or confirmed.
                if (!in_array((int) $newOrder->order_status_id, [OrderStatusId::PENDING, OrderStatusId::CONFIRMED], true)) {
                    throw new \Exception("The new order ({$newOrder->code}) is not pending or confirmed.");
                }
                if (!is_null($newOrder->pickup_id)) {
                    throw new \Exception("The new order ({$newOrder->code}) already has a pickup assigned and cannot be swapped.");
                }

                // --- Execute the Swap ---
                // 1. Copy delivery details to the new order.
                $deliveryDetails = [
                    'pickup_id' => $inTransitOrder->pickup_id,
                    'shipping_code' => $inTransitOrder->shipping_code,
                    'carrier_price' => $inTransitOrder->carrier_price,
                    'real_carrier_price' => $inTransitOrder->real_carrier_price,
                    // Copy any other relevant delivery/carrier fields here.
                ];
                $newOrder->update($deliveryDetails);

                // 2. Clear delivery details from the old order.
                $inTransitOrder->update([
                    'pickup_id' => null,
                    'shipping_code' => null,
                    // Set other delivery fields to null as needed.
                ]);

                // 3. Link the new order to the original one for tracking.
                $newOrder->update(['order_id' => $inTransitOrder->id]);

                // 4. Add notes for historical tracking (appended: the existing notes are kept).
                $inTransitOrder->update(['note' => trim("Delivery swapped to order {$newOrder->code}.\n" . ($inTransitOrder->note ?? ''))]);
                $newOrder->update(['note' => trim("Took over delivery from canceled order {$inTransitOrder->code}.\n" . ($newOrder->note ?? ''))]);


                // 5. Swap the statuses.
                StatusTransitions::guard($newOrder, OrderStatusId::IN_DELIVERY, ['source' => 'OrderController::swapDelivery']);
                StatusTransitions::guard($inTransitOrder, OrderStatusId::CANCELLED, ['source' => 'OrderController::swapDelivery']);
                $newOrder->update(['order_status_id' => OrderStatusId::IN_DELIVERY]); // New order is now "in delivery"
                $inTransitOrder->update(['order_status_id' => OrderStatusId::CANCELLED]); // Old order is now "Canceled"

                return [
                    'statut' => 1,
                    'data' => [
                        'original_order' => $inTransitOrder->id,
                        'new_order' => $newOrder->id,
                    ],
                    'message' => 'Delivery has been successfully swapped.'
                ];
            }),
                excludeActorId: $actorId ? (int) $actorId : null,
                external: false,
            );

            // The Afra parcel now carries the new order: send Afra its products and amount.
            $swapped = Order::find($newOrderId);
            if ($swapped?->shipping_code && AfraShippingService::isAfraOrder($swapped)) {
                $response['afra_sync'][$swapped->id]['update'] = app(AfraShippingService::class)->update($swapped, getAccountUser()->id);
            }

            return response()->json($response);

        } catch (\Throwable $e) {
            Log::error('Order delivery swap failed: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'statut' => 0,
                'data' => $e->getMessage(),
            ], 422);
        }
    }

    public function syncSheet(Request $request, $id)
    {
        $order = Order::where('account_id', getAccountUser()->account_id)->find($id);
        if (!$order) {
            return response()->json([
                'statut' => 0,
                'message' => 'Order not found'
            ], 404);
        }

        try {
            $accountUser = getAccountUser();
            app(GoogleSheetsService::class)->appendOrderStatusRow(
                $order,
                null,
                $accountUser,
                'Nouvelle commande créée'
            );

            $order->comments()->syncWithoutDetaching([
                44 => [
                    'title' => 'Sync with Google Sheets',
                    'order_status_id' => $order->order_status_id,
                    'account_user_id' => $accountUser->id,
                    'score' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            ]);

            $order->sync = true;
            $order->save();

            return response()->json([
                'statut' => 1,
                'message' => 'Order synced successfully to Google Sheet',
                'data' => [
                    'sync' => true
                ]
            ]);
        } catch (\Throwable $e) {
            $order->sync = false;
            $order->save();
            Log::warning('Google Sheets sync failed for order ' . $order->id . ': ' . $e->getMessage());

            return response()->json([
                'statut' => 0,
                'message' => 'Google Sheets sync failed: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Resolve account-scoped offerable pivot IDs for the given offer IDs.
     *
     * @param  int  $accountId
     * @param  array<int|string>  $offerIds
     * @return array<int>
     */
    private static function resolveOfferablePivotIds(int $accountId, array $offerIds): array
    {
        $cleanIds = array_values(array_unique(array_filter(
            array_map('intval', $offerIds),
            fn (int $id) => $id > 0
        )));

        if (empty($cleanIds)) {
            return [];
        }

        $relations = [
            'productVariationAttributes',
            'products',
            'taxonomies',
            'sources',
            'brands',
            'brandSources',
            'customers',
            'customerTypes',
            'cities',
            'countries',
            'regions',
            'sectors',
        ];

        $offers = Offer::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('account_id', $accountId)
            ->whereIn('id', $cleanIds)
            ->with(array_merge($relations, ['offerable']))
            ->get()
            ->keyBy('id');

        $pivotIds = [];
        foreach ($cleanIds as $offerId) {
            $offer = $offers->get($offerId);
            if (!$offer) {
                continue;
            }

            $matchedPivotId = null;
            foreach ($relations as $relation) {
                $first = $offer->{$relation}->first();
                if ($first && isset($first->pivot->id)) {
                    $matchedPivotId = (int) $first->pivot->id;
                    break;
                }
            }

            if ($matchedPivotId === null) {
                $fallback = $offer->offerable->firstWhere('statut', 1) ?? $offer->offerable->first();
                $matchedPivotId = $fallback ? (int) $fallback->id : null;
            }

            if ($matchedPivotId) {
                $pivotIds[] = $matchedPivotId;
            }
        }

        return array_values(array_unique($pivotIds));
    }

    /**
     * Idempotently attach offerable pivot IDs to an OrderPva row.
     * Skips attaching if order_pva.offerable_variation_id already points to the same offer.
     *
     * @param  array<int|string>  $offerableIds
     */
    private static function attachOfferablesIdempotent(OrderPva $orderPva, array $offerableIds, int $accountId): void
    {
        $cleanOfferableIds = array_values(array_unique(array_filter(
            array_map('intval', $offerableIds),
            fn (int $id) => $id > 0
        )));

        if (empty($cleanOfferableIds)) {
            return;
        }

        $targetOffersByOfferable = DB::table('offerables')
            ->whereIn('id', $cleanOfferableIds)
            ->whereNull('deleted_at')
            ->pluck('offer_id', 'id')
            ->all();

        $existingOfferIds = [];
        if ($orderPva->offerable_variation_id) {
            $existingOfferIds = self::resolveAppliedOfferIdsByOrderPva(collect([$orderPva]))[$orderPva->id] ?? [];
        }

        foreach ($cleanOfferableIds as $offerableId) {
            $targetOfferId = isset($targetOffersByOfferable[$offerableId])
                ? (int) $targetOffersByOfferable[$offerableId]
                : null;

            if ($targetOfferId && in_array($targetOfferId, $existingOfferIds, true)) {
                continue;
            }

            $existingVariation = \App\Models\OfferableVariation::where('offerable_id', $offerableId)
                ->where('account_id', $accountId)
                ->where('statut', 1)
                ->first();

            if ($existingVariation) {
                $variationId = $existingVariation->offerable_variation_id ?: $existingVariation->id;
            } else {
                $parent = \App\Models\OfferableVariation::create([
                    'account_id' => $accountId,
                    'statut' => 1,
                ]);
                \App\Models\OfferableVariation::create([
                    'offerable_id' => $offerableId,
                    'offerable_variation_id' => $parent->id,
                    'account_id' => $accountId,
                    'statut' => 1,
                ]);
                $variationId = $parent->id;
            }

            $orderPva->update(['offerable_variation_id' => $variationId]);
            if ($targetOfferId) {
                $existingOfferIds[] = $targetOfferId;
            }
        }
    }

    /**
     * Resolve applied offer IDs per order_pva.id from:
     * order_pva.offerable_variation_id -> offerable_variations -> offerables.offer_id
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\OrderPva>  $orderPvas
     * @return array<int, array<int>>
     */
    private static function resolveAppliedOfferIdsByOrderPva($orderPvas): array
    {
        $variationIds = collect($orderPvas)
            ->pluck('offerable_variation_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if (empty($variationIds)) {
            return [];
        }

        $rows = DB::table('offerable_variations as ov')
            ->leftJoin('offerable_variations as child', function ($join) {
                $join->on('child.offerable_variation_id', '=', 'ov.id')
                    ->whereNull('child.deleted_at');
            })
            ->join('offerables as o', function ($join) {
                $join->on('o.id', '=', DB::raw('COALESCE(child.offerable_id, ov.offerable_id)'))
                    ->whereNull('o.deleted_at');
            })
            ->whereIn('ov.id', $variationIds)
            ->whereNull('ov.deleted_at')
            ->select('ov.id as variation_id', 'o.offer_id')
            ->get();

        $offersByVariation = [];
        foreach ($rows as $row) {
            if ($row->offer_id) {
                $offersByVariation[(int) $row->variation_id][] = (int) $row->offer_id;
            }
        }

        $result = [];
        foreach ($orderPvas as $orderPva) {
            $vid = $orderPva->offerable_variation_id ? (int) $orderPva->offerable_variation_id : null;
            $result[(int) $orderPva->id] = $vid && isset($offersByVariation[$vid])
                ? array_values(array_unique($offersByVariation[$vid]))
                : [];
        }

        return $result;
    }

    private static function escapeCsvCell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        $str = (string) $value;
        if ($str === '') {
            return '';
        }
        $dangerous = ['=', '+', '-', '@', "\t", "\r"];
        $trimmed = ltrim($str);
        if (in_array($str[0], $dangerous, true) || ($trimmed !== '' && in_array($trimmed[0], $dangerous, true))) {
            return "'" . $str;
        }
        return $str;
    }

    /**
     * Bulk update status for multiple orders in isolated per-order transactions,
     * wrapped in a single OrderNotificationContext batch so teammates receive 1 summary alert.
     */
    public function bulkStatus(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'order_ids' => 'required|array|min:1|max:200',
            'order_ids.*' => 'integer',
            'comment_id' => 'required|exists:comments,id',
            'title' => 'nullable|string|max:500',
            'postponed' => 'nullable|date',
            'carrier_price' => 'nullable|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'data' => $validator->errors(),
            ], 422);
        }

        $accountUser = getAccountUser();
        $accountId = (int) $accountUser->account_id;
        $actorId = (int) $accountUser->id;

        $orderIds = array_values(array_unique(array_map('intval', $request->input('order_ids', []))));
        $commentId = (int) $request->input('comment_id');
        $title = $request->input('title');
        $postponed = $request->input('postponed');
        $hasCarrierPrice = $request->has('carrier_price') && $request->input('carrier_price') !== null && $request->input('carrier_price') !== '';
        $carrierPrice = $hasCarrierPrice ? (float) $request->input('carrier_price') : null;
        $hasDiscount = $request->has('discount') && $request->input('discount') !== null && $request->input('discount') !== '';
        $discount = $hasDiscount ? (float) $request->input('discount') : null;

        $succeeded = [];
        $failed = [];
        $afterCommit = [];

        \App\Services\Notifications\OrderNotificationContext::batch(
            function () use (
                $orderIds,
                $accountId,
                $accountUser,
                $actorId,
                $commentId,
                $title,
                $postponed,
                $hasCarrierPrice,
                $carrierPrice,
                $hasDiscount,
                $discount,
                &$succeeded,
                &$failed,
                &$afterCommit
            ) {
                $afraService = app(AfraShippingService::class);

                foreach ($orderIds as $orderId) {
                    $orderCode = null;
                    try {
                        $result = DB::transaction(function () use (
                            $orderId,
                            $accountId,
                            $accountUser,
                            $actorId,
                            $commentId,
                            $title,
                            $postponed,
                            $hasCarrierPrice,
                            $carrierPrice,
                            $hasDiscount,
                            $discount,
                            $afraService,
                            &$orderCode,
                            &$afterCommit
                        ) {
                            $orderQuery = Order::where('orders.account_id', $accountId);
                            OrderListFilters::applyVisibility($orderQuery, $accountUser);
                            $order = $orderQuery->lockForUpdate()->find($orderId);

                            if (!$order) {
                                throw new \RuntimeException('Order not found or access denied.');
                            }

                            $orderCode = $order->code;
                            $previousStatus = (int) $order->order_status_id;
                            $afraEligible = AfraShippingService::isAfraOrder($order) && (bool) $order->shipping_code;
                            $previousAfraCode = (string) $order->shipping_code;
                            $previousFingerprint = $afraEligible ? $afraService->fingerprint($order) : null;

                            $commentResult = self::changeStatus(new Request([
                                'id' => $commentId,
                                'title' => $title,
                                'postponed' => $postponed,
                            ]), $order);

                            if ($commentResult instanceof \Illuminate\Http\JsonResponse) {
                                $errPayload = $commentResult->getData(true);
                                throw new \RuntimeException(is_string($errPayload['data'] ?? null) ? $errPayload['data'] : json_encode($errPayload['data'] ?? 'Status change rejected.'));
                            }

                            $newStatusId = (int) $commentResult['statut'];
                            $updates = [
                                'order_status_id' => $newStatusId,
                            ];

                            if (!empty($commentResult['postponed'])) {
                                $order->callback_at = $commentResult['postponed'];
                            }
                            self::maybeStampExhausted($order, $commentId);
                            if ($newStatusId === 2) {
                                $updates['shipping_code'] = null;
                                $updates['pickup_id'] = null;
                            } elseif ($newStatusId === 3) {
                                $updates['pickup_id'] = null;
                            }
                            if ($hasCarrierPrice) {
                                $updates['carrier_price'] = $carrierPrice;
                            }
                            if ($hasDiscount) {
                                $updates['discount'] = $discount;
                            }

                            $order->update($updates);
                            $order->orderPvas()
                                ->where('order_status_id', $previousStatus)
                                ->update(['order_status_id' => $newStatusId]);

                            CompensationableController::edit($order->id);

                            if ($afraEligible) {
                                $afterCommit[] = function () use ($order, $afraService, $previousStatus, $previousAfraCode, $previousFingerprint, $actorId) {
                                    $updatedOrder = Order::find($order->id);
                                    if (!$updatedOrder) {
                                        return;
                                    }
                                    $leftAfraPickup = !AfraShippingService::isAfraOrder($updatedOrder);
                                    $cancelled = $previousStatus !== AfraShippingService::CANCELLED_STATUS
                                        && (int) $updatedOrder->order_status_id === AfraShippingService::CANCELLED_STATUS;
                                    if ($leftAfraPickup || $cancelled) {
                                        $afraService->cancelAtAfra($updatedOrder, $previousAfraCode, $actorId);
                                    } elseif ($updatedOrder->shipping_code) {
                                        if ($previousFingerprint !== $afraService->fingerprint($updatedOrder)) {
                                            $afraService->update($updatedOrder, $actorId);
                                        }
                                        if ($previousStatus !== AfraShippingService::RETURN_STATUS
                                            && (int) $updatedOrder->order_status_id === AfraShippingService::RETURN_STATUS) {
                                            $afraService->requestReturn($updatedOrder, $actorId);
                                        }
                                    }
                                };
                            }

                            if ($previousStatus !== OrderStatusId::CONFIRMED && $newStatusId === OrderStatusId::CONFIRMED) {
                                $syncTarget = app(\App\Services\OrderConfirmationSyncService::class)
                                    ->prepareConfirmation($order, $actorId);
                                if ($syncTarget) {
                                    $pickupId = $syncTarget['pickup_id'];
                                    $syncOrderId = $syncTarget['order_id'];
                                    $afterCommit[] = function () use ($accountId, $pickupId, $actorId, $syncOrderId) {
                                        \App\Jobs\SyncOrderConfirmationJob::dispatch($accountId, $pickupId, $actorId, $syncOrderId);
                                    };
                                }
                            }

                            return [
                                'order_id' => (int) $order->id,
                                'code' => $order->code,
                                'status_id' => $newStatusId,
                            ];
                        });

                        $succeeded[] = $result;
                    } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
                        $payload = json_decode((string) $e->getResponse()->getContent(), true);
                        $message = $payload['data']['status'][0]
                            ?? $payload['message']
                            ?? (is_string($payload['data'] ?? null) ? $payload['data'] : 'Transition not allowed.');
                        $failed[] = [
                            'order_id' => $orderId,
                            'code' => $orderCode,
                            'message' => $message,
                        ];
                    } catch (\Throwable $e) {
                        $failed[] = [
                            'order_id' => $orderId,
                            'code' => $orderCode,
                            'message' => $e->getMessage(),
                        ];
                    }
                }
            },
            excludeActorId: $actorId > 0 ? $actorId : null,
            external: false,
        );

        foreach ($afterCommit as $callback) {
            try {
                $callback();
            } catch (\Throwable $e) {
                Log::warning('Bulk status afterCommit callback failed: ' . $e->getMessage());
            }
        }

        return response()->json([
            'statut' => 1,
            'data' => [
                'succeeded' => $succeeded,
                'failed' => $failed,
            ],
        ]);
    }

    /**
     * Render a multi-order shipping label PDF via mPDF and return Base64-encoded content.
     */
    public function generateBulkPdf(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'order_ids' => 'required|array|min:1|max:100',
            'order_ids.*' => 'integer',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'data' => $validator->errors(),
            ], 422);
        }

        $orderIds = array_values(array_unique(array_map('intval', $request->input('order_ids', []))));
        $accountUser = getAccountUser();

        $orderQuery = Order::where('orders.account_id', $accountUser->account_id)
            ->whereIn('orders.id', $orderIds)
            ->with([
                'activePvas.variationAttribute.childVariationAttributes.attribute',
                'activePvas.product',
                'brandSource.brand',
                'customer',
                'addresses',
                'city',
                'phones',
                'paymentType',
                'paymentMethod',
            ]);
        OrderListFilters::applyVisibility($orderQuery, $accountUser);

        $ordersById = $orderQuery->get()->keyBy('id');
        $orders = collect($orderIds)
            ->map(fn (int $id) => $ordersById->get($id))
            ->filter()
            ->values();

        if ($orders->isEmpty()) {
            return response()->json([
                'statut' => 0,
                'message' => 'No accessible orders found.',
            ], 404);
        }

        $confirmationSettings = app(OrderConfirmationSettingsService::class)->forAccount((int) $accountUser->account_id);
        $attemptsByOrder = Order::whereIn('orders.id', $orders->pluck('id')->all())
            ->selectRaw('orders.id, ' . OrderReasons::attemptsSql() . ' as attempts')
            ->pluck('attempts', 'id');

        $qrDir = public_path('qrcodes');
        if (!is_dir($qrDir)) {
            mkdir($qrDir, 0755, true);
        }

        $tempFiles = [];

        try {
            $datas = ['datas' => []];

            foreach ($orders as $order) {
                $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) ($order->code ?: $order->id));
                $qrFileName = $safeCode . '-' . $order->id . '.png';
                $qrPath = $qrDir . DIRECTORY_SEPARATOR . $qrFileName;
                QrCode::size(100)->generate((string) ($order->code ?: $order->id), $qrPath);
                $tempFiles[] = $qrPath;

                $total = 0.0;
                $products = $order->activePvas->map(function ($activePva) use (&$total) {
                    $qty = (float) ($activePva->pivot->quantity ?? 0);
                    $price = (float) ($activePva->pivot->price ?? 0);
                    $total += $qty * $price;

                    $variations = $activePva->variationAttribute?->childVariationAttributes
                        ? $activePva->variationAttribute->childVariationAttributes
                            ->map(fn ($childVa) => $childVa->attribute?->title)
                            ->filter()
                            ->toArray()
                        : [];

                    $title = $activePva->product?->title ?? 'Produit';
                    return $qty . ' x ' . $title . (!empty($variations) ? ' : ' . implode(', ', $variations) : '');
                })->values();

                $addressTitle = $order->addresses->first()?->title ?? '';
                $cityTitle = $order->city?->title ?? '';
                $fullAddress = trim($addressTitle . ($addressTitle !== '' && $cityTitle !== '' ? ' - ' : '') . $cityTitle);

                $attempts = (int) ($attemptsByOrder[$order->id] ?? 0);
                $datas['datas'][] = array_merge([
                    'code' => $order->code ?? (string) $order->id,
                    'sender' => $order->brandSource?->brand?->title ?? '',
                    'sender_mail' => $order->brandSource?->brand?->email ?? '',
                    'sender_phone' => $order->brandSource?->brand,
                    'customer' => $order->customer?->name ?? '',
                    'address' => $fullAddress,
                    'phones' => $order->phones->map(fn ($phone) => $phone->title)->filter()->values(),
                    'products' => $products,
                    'discount' => (float) ($order->discount ?? 0),
                    'total' => $total . ' DH ',
                    'qr_code' => $qrFileName,
                ], self::paymentFields($order), self::confirmationFlagFields($order, $attempts, $confirmationSettings));
            }

            $html = view('pdf.tickets', $datas)->render();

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
        } finally {
            foreach ($tempFiles as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
    }

    /**
     * Stream filtered orders as UTF-8 BOM CSV with formula-injection protection.
     */
    public function export(Request $request)
    {
        $queryParams = collect($request->query())->toArray();

        $queue = $queryParams['queue'] ?? null;
        if ($queue !== null && $queue !== '' && !OrderQueues::exists($queue)) {
            return response()->json(['statut' => 0, 'message' => 'Unknown queue.'], 422);
        }

        $ordersQuery = OrderListFilters::query($queryParams);

        if ($queue !== null && $queue !== '') {
            OrderQueues::apply($ordersQuery, $queue, OrderListFilters::ageOptions($queryParams));
        }

        $rawIds = $request->query('ids');
        if ($rawIds !== null && $rawIds !== '') {
            $ids = is_string($rawIds) ? explode(',', $rawIds) : (is_array($rawIds) ? $rawIds : []);
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id) => $id > 0)));
            if (!empty($ids)) {
                $ordersQuery->whereIn('orders.id', $ids);
            }
        }

        $ordersQuery->with([
            'customer.phones',
            'customer.addresses.city',
            'city',
            'orderStatus',
            'brandSource.brand',
            'brandSource.source',
            'pickup.carrier',
            'assignee.user',
            'activeOrderPvas',
        ]);

        $filename = 'orders-' . now()->format('Ymd-Hi') . '.csv';

        return response()->streamDownload(function () use ($ordersQuery) {
            $handle = fopen('php://output', 'w');
            // UTF-8 BOM so Excel opens accented/Arabic characters cleanly.
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, [
                'ID',
                'Code',
                'Code suivi',
                'Statut',
                'Type',
                'Client',
                'Téléphone',
                'Ville',
                'Adresse',
                'Marque',
                'Source',
                'Transporteur',
                'Agent',
                'Sous-total (DH)',
                'Livraison (DH)',
                'Remise (DH)',
                'Total (DH)',
                'Rappel',
                'Créée le',
                'Note',
            ]);

            $ordersQuery->chunkById(250, function ($orders) use ($handle) {
                foreach ($orders as $order) {
                    $subtotal = (float) $order->activeOrderPvas->sum(
                        fn ($line) => (float) $line->price * (float) $line->quantity
                    );
                    $carrierPrice = (float) ($order->carrier_price ?? 0);
                    $discount = (float) ($order->discount ?? 0);
                    $total = $subtotal + $carrierPrice - $discount;

                    $primaryAddress = $order->customer?->addresses?->first();
                    $cityTitle = $order->city?->title ?? $primaryAddress?->city?->title ?? '';
                    $agentName = $order->assignee?->user
                        ? trim(($order->assignee->user->firstname ?? '') . ' ' . ($order->assignee->user->lastname ?? ''))
                        : '';

                    $row = [
                        $order->id,
                        $order->code ?? '',
                        $order->shipping_code ?? '',
                        $order->orderStatus?->title ?? '',
                        $order->type ?? 'sale',
                        $order->customer?->name ?? '',
                        $order->customer?->phones?->first()?->title ?? '',
                        $cityTitle,
                        $primaryAddress?->title ?? '',
                        $order->brandSource?->brand?->title ?? '',
                        $order->brandSource?->source?->title ?? '',
                        $order->pickup?->carrier?->title ?? '',
                        $agentName,
                        number_format($subtotal, 2, '.', ''),
                        number_format($carrierPrice, 2, '.', ''),
                        number_format($discount, 2, '.', ''),
                        number_format($total, 2, '.', ''),
                        $order->callback_at?->format('Y-m-d H:i') ?? '',
                        $order->created_at?->format('Y-m-d H:i') ?? '',
                        $order->note ?? '',
                    ];

                    fputcsv($handle, array_map([self::class, 'escapeCsvCell'], $row));
                }
            }, 'orders.id', 'id');

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public static function formatWooCommerce(Order $order): ?array
    {
        $link = $order->relationLoaded('woocommerceOrderLink')
            ? $order->woocommerceOrderLink
            : $order->woocommerceOrderLink()->with('store')->first();

        $wcOrderId = $link?->wc_order_id ?? (is_numeric($order->meta) ? (int) $order->meta : null);

        if (! $wcOrderId) {
            return null;
        }

        $store = $link?->store;
        if (! $store && $order->account_id) {
            $store = \App\Models\WooCommerce\Store::where('account_id', $order->account_id)->first();
        }

        $siteUrl = null;
        $editUrl = null;
        if ($store && ! empty($store->base_url)) {
            $siteUrl = preg_replace('#/wp-json.*$#i', '', rtrim((string) $store->base_url, '/'));
            $editUrl = "{$siteUrl}/wp-admin/post.php?post={$wcOrderId}&action=edit";
        }

        return [
            'wc_order_id' => $wcOrderId,
            'store_id' => $store?->id,
            'store_name' => $store?->name ?? 'WooCommerce',
            'store_url' => $siteUrl,
            'edit_url' => $editUrl,
            'last_wc_status' => $link?->last_wc_status,
            'last_pushed_status' => $link?->last_pushed_status,
            'last_pushed_at' => $link?->last_pushed_at?->toIso8601String(),
            'imported_at' => $link?->imported_at?->toIso8601String(),
        ];
    }
}
