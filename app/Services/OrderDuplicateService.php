<?php

namespace App\Services;

use App\Http\Controllers\CompensationableController;
use App\Http\Controllers\OrderController;
use App\Models\Customer;
use App\Models\DuplicateGroupDismissal;
use App\Models\Order;
use App\Models\OrderComment;
use App\Models\OrderPva;
use App\Models\Scopes\AccountScope;
use App\Support\DateRangeNormalizer;
use App\Support\Orders\OrderStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class OrderDuplicateService
{
    /**
     * Eligible statuses for soft deletion of duplicates.
     * Orders that never left the warehouse/courier.
     */
    public const DELETABLE_STATUSES = [
        OrderStatus::PENDING,      // 1
        OrderStatus::ABANDONED,    // 2
        OrderStatus::OUT_OF_STOCK, // 3
        OrderStatus::CANCELLED,    // 8
    ];

    /**
     * Eligible statuses for merging duplicate orders into a kept order.
     */
    public const MERGEABLE_STATUSES = [
        OrderStatus::PENDING,      // 1
        OrderStatus::ABANDONED,    // 2
        OrderStatus::OUT_OF_STOCK, // 3
        OrderStatus::CONFIRMED,    // 4
    ];

    /**
     * Final/terminal statuses excluded when status_scope === 'active'
     * (only when ALL orders in a cluster are terminal).
     */
    public const TERMINAL_STATUSES = [
        OrderStatus::DELIVERED, // 7
        OrderStatus::PAID,      // 10
        OrderStatus::RETURNED,  // 11
        OrderStatus::CANCELLED, // 8
    ];

    /**
     * Priority rank for deciding which order to keep (lower number = higher priority).
     * Confirmed, delivered, paid orders must always be preserved.
     */
    private const STATUS_KEEP_PRIORITY = [
        OrderStatus::PAID           => 1,
        OrderStatus::DELIVERED      => 2,
        OrderStatus::IN_DELIVERY    => 3,
        OrderStatus::IN_TROUBLE     => 4,
        OrderStatus::IN_PREPARATION => 5,
        OrderStatus::CONFIRMED      => 6,
        OrderStatus::PENDING        => 7,
        OrderStatus::OUT_OF_STOCK   => 8,
        OrderStatus::ABANDONED      => 9,
        OrderStatus::CANCELLED      => 10,
        OrderStatus::RETURNED       => 11,
    ];

    private const MAX_CANDIDATE_KEYS = 5000;
    private const MAX_CANDIDATE_PAIRS = 10000;

    /**
     * Get paginated duplicate order groups for an account.
     */
    public function getDuplicates(int $accountId, array $filters = []): array
    {
        $windowHours = $filters['window_hours'] ?? 48;
        $isSameDay = $windowHours === 'same_day';
        $windowHoursInt = is_numeric($windowHours) ? max(1, min(8760, (int) $windowHours)) : 48;

        [$startDate, $endDate] = DateRangeNormalizer::normalize(
            $filters['start_date'] ?? null,
            $filters['end_date'] ?? null,
        );
        $search = trim((string) ($filters['search'] ?? ''));
        $statusScope = ($filters['status_scope'] ?? 'active') === 'all' ? 'all' : 'active';

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 10)));

        // Compute extended date bounds so cross-boundary pairs within the window are found
        $queryStart = $startDate
            ? ($isSameDay ? $startDate->startOfDay() : $startDate->subHours($windowHoursInt))
            : null;
        $queryEnd = $endDate
            ? ($isSameDay ? $endDate->endOfDay() : $endDate->addHours($windowHoursInt))
            : null;

        // 1. Find candidate duplicate order IDs in SQL (never loading full orders history)
        $candidateIds = $this->findCandidateOrderIds(
            $accountId,
            $isSameDay,
            $windowHoursInt,
            $queryStart,
            $queryEnd,
            $search
        );

        if (empty($candidateIds)) {
            return $this->emptyResponse($page, $perPage);
        }

        // 2. Load lightweight metadata + phones for candidate orders only
        $candidateMeta = $this->loadCandidateMeta($accountId, $candidateIds);
        if (count($candidateMeta) < 2) {
            return $this->emptyResponse($page, $perPage);
        }

        // 3. Cluster candidate orders into connected components sharing a normalized phone (len >= 8)
        //    or customer_id, where every order is within window_hours / same_day of another in the component.
        $clusters = $this->buildClusters($candidateMeta, $isSameDay, $windowHoursInt);
        if (empty($clusters)) {
            return $this->emptyResponse($page, $perPage);
        }

        // 4. Load dismissed signatures for this account
        $signatures = array_map(fn (array $cluster) => $cluster['signature'], $clusters);
        $dismissedSignatures = DuplicateGroupDismissal::withoutGlobalScope(AccountScope::class)
            ->where('account_id', $accountId)
            ->whereIn('order_signature', $signatures)
            ->pluck('order_signature')
            ->flip()
            ->all();

        // 5. Filter by dismissals, status_scope, requested date range, and search
        $filteredClusters = [];
        foreach ($clusters as $cluster) {
            if (isset($dismissedSignatures[$cluster['signature']])) {
                continue;
            }

            $metaOrders = $cluster['orders'];

            if ($statusScope === 'active') {
                $allTerminal = true;
                foreach ($metaOrders as $m) {
                    if (! in_array($m['order_status_id'], self::TERMINAL_STATUSES, true)) {
                        $allTerminal = false;
                        break;
                    }
                }
                if ($allTerminal) {
                    continue;
                }
            }

            if ($startDate || $endDate) {
                $hasInRange = false;
                foreach ($metaOrders as $m) {
                    $ts = $m['created_at_ts'];
                    $afterStart = !$startDate || $ts >= $startDate->timestamp;
                    $beforeEnd = !$endDate || $ts <= $endDate->timestamp;
                    if ($afterStart && $beforeEnd) {
                        $hasInRange = true;
                        break;
                    }
                }
                if (! $hasInRange) {
                    continue;
                }
            }

            if ($search !== '' && ! $this->clusterMatchesSearch($metaOrders, $search)) {
                continue;
            }

            $filteredClusters[] = $cluster;
        }

        if (empty($filteredClusters)) {
            return $this->emptyResponse($page, $perPage);
        }

        // Sort clusters deterministically by most recent order timestamp DESC, then highest order ID DESC
        usort($filteredClusters, function (array $a, array $b) {
            if ($a['latest_ts'] !== $b['latest_ts']) {
                return $b['latest_ts'] <=> $a['latest_ts'];
            }
            return $b['max_id'] <=> $a['max_id'];
        });

        $totalGroups = count($filteredClusters);
        $totalPages = (int) ceil($totalGroups / $perPage);
        $page = min($page, max(1, $totalPages));

        $pageClusters = array_slice($filteredClusters, ($page - 1) * $perPage, $perPage);

        // 6. Hydrate Eloquent Order models ONLY for the current page's matched cluster orders
        $pageOrderIds = [];
        foreach ($pageClusters as $cluster) {
            foreach ($cluster['order_ids'] as $oid) {
                $pageOrderIds[] = $oid;
            }
        }

        $hydratedOrders = Order::withoutGlobalScope(AccountScope::class)
            ->where('account_id', $accountId)
            ->whereIn('id', $pageOrderIds)
            ->whereNull('deleted_at')
            ->with([
                'customer.phones',
                'phones',
                'orderStatus',
                'city',
                'brandSource.brand',
                'brandSource.source',
                'woocommerceOrderLink.store',
                'orderPvas.productVariationAttribute.product',
                'orderPvas.productVariationAttribute.variationAttribute.childVariationAttributes.attribute',
            ])
            ->get()
            ->keyBy('id');

        // 7. Format output groups
        $groups = [];
        $totalDuplicateOrdersCount = 0;
        $totalDeletableCount = 0;

        foreach ($pageClusters as $cluster) {
            $clusteredOrders = collect($cluster['order_ids'])
                ->map(fn (int $id) => $hydratedOrders->get($id))
                ->filter()
                ->sortBy(fn (Order $o) => sprintf('%012d-%08d', $o->created_at ? $o->created_at->timestamp : 0, $o->id))
                ->values();

            if ($clusteredOrders->count() < 2) {
                continue;
            }

            // Recommended order to keep: lowest priority number wins; tie-breaker = earliest created_at, lowest id
            $bestOrder = $clusteredOrders->sortBy(function (Order $order) {
                $priority = self::STATUS_KEEP_PRIORITY[(int) $order->order_status_id] ?? 99;
                $timestamp = $order->created_at ? Carbon::parse($order->created_at)->timestamp : 0;
                return sprintf('%03d-%012d-%08d', $priority, $timestamp, $order->id);
            })->first();

            $recommendedKeepId = $bestOrder ? $bestOrder->id : $clusteredOrders->first()->id;

            $customerIds = $clusteredOrders
                ->pluck('customer_id')
                ->filter(fn ($id) => $id !== null)
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();

            $customerNamesMap = [];
            foreach ($clusteredOrders as $ord) {
                if ($ord->customer_id !== null && ! isset($customerNamesMap[$ord->customer_id])) {
                    $customerNamesMap[$ord->customer_id] = $ord->customer?->name ?? ('Client #' . $ord->customer_id);
                }
            }
            $customerNames = array_values($customerNamesMap);

            $matchType = count($customerIds) > 1 ? 'cross_customer_phone' : 'same_customer';
            $primarySharedPhone = $cluster['shared_phone'] ?: null;

            $primaryCustomerId = $bestOrder?->customer_id ?? ($customerIds[0] ?? null);
            $primaryCustomerName = $bestOrder?->customer?->name
                ?? ($primaryCustomerId !== null ? ($customerNamesMap[$primaryCustomerId] ?? 'Client #' . $primaryCustomerId) : 'Client');

            if ($matchType === 'cross_customer_phone' && $primarySharedPhone) {
                $groupKey = 'phone:' . $primarySharedPhone;
            } elseif ($primaryCustomerId !== null) {
                $groupKey = 'customer:' . $primaryCustomerId;
            } elseif ($primarySharedPhone) {
                $groupKey = 'phone:' . $primarySharedPhone;
            } else {
                $groupKey = 'group:' . $cluster['order_ids'][0];
            }

            $displayPhone = $primarySharedPhone
                ?? $this->extractDisplayPhone($bestOrder)
                ?? $this->extractDisplayPhone($clusteredOrders->first())
                ?? 'aucun';

            $canMergeAnySibling = false;
            $keepCanMerge = $bestOrder ? $this->canMerge($bestOrder) : false;

            $formattedOrders = [];
            foreach ($clusteredOrders as $order) {
                $isRecommendedKeep = ($order->id === $recommendedKeepId);
                $canDelete = $this->canDelete($order);
                $canMerge = $this->canMerge($order);

                if (! $isRecommendedKeep && $canMerge) {
                    $canMergeAnySibling = true;
                }

                $recommendedAction = $isRecommendedKeep ? 'keep' : ($canDelete ? 'delete' : 'keep_protected');

                $totalAmount = 0.0;
                $items = [];
                foreach ($order->orderPvas as $pva) {
                    $totalAmount += ((float) $pva->price * (int) $pva->quantity);
                    $product = $pva->productVariationAttribute?->product;
                    $variation = $pva->productVariationAttribute;

                    $variantDesc = '';
                    if ($variation && $variation->variationAttribute) {
                        $variantDesc = collect($variation->variationAttribute->childVariationAttributes ?? [])
                            ->map(fn ($c) => $c->attribute?->title)
                            ->filter()
                            ->implode(' / ');
                    }

                    $items[] = [
                        'id' => $pva->id,
                        'product_name' => $product?->title ?? $product?->name ?? 'Produit',
                        'variation' => $variantDesc,
                        'quantity' => (int) $pva->quantity,
                        'price' => (float) $pva->price,
                    ];
                }

                if ($canDelete && ! $isRecommendedKeep) {
                    $totalDeletableCount++;
                }
                $totalDuplicateOrdersCount++;

                $brand = $order->brandSource?->brand;
                $source = $order->brandSource?->source;
                $woocommerce = (class_exists(OrderController::class) && method_exists(OrderController::class, 'formatWooCommerce'))
                    ? OrderController::formatWooCommerce($order)
                    : null;

                $formattedOrders[] = [
                    'id' => $order->id,
                    'code' => $order->code,
                    'customer_id' => $order->customer_id,
                    'customer_name' => $order->customer?->name ?? ($order->customer_id ? 'Client #' . $order->customer_id : 'Client'),
                    'phone' => $this->extractDisplayPhone($order),
                    'brand' => $brand ? ['id' => $brand->id, 'title' => $brand->title] : null,
                    'source' => $source ? ['id' => $source->id, 'title' => $source->title] : null,
                    'woocommerce' => $woocommerce,
                    'created_at' => $order->created_at?->toIso8601String(),
                    'created_at_formatted' => $order->created_at?->format('d/m/Y H:i'),
                    'order_status_id' => $order->order_status_id,
                    'status_title' => $order->orderStatus?->title ?? 'Inconnu',
                    'status_color' => $this->getStatusColor($order->order_status_id),
                    'total' => $totalAmount,
                    'carrier_price' => (float) ($order->carrier_price ?? 0),
                    'city_name' => $order->city?->name ?? null,
                    'items' => $items,
                    'items_count' => count($items),
                    'can_delete' => $canDelete,
                    'can_merge' => $canMerge,
                    'is_recommended_keep' => $isRecommendedKeep,
                    'recommended_action' => $recommendedAction,
                    'protection_reason' => $this->getProtectionReason($order, $canDelete),
                ];
            }

            $sortedIds = $clusteredOrders->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();

            $groups[] = [
                'group_key' => $groupKey,
                'order_signature' => sha1(implode(',', $sortedIds)),
                'match_type' => $matchType,
                'customer_id' => $primaryCustomerId,
                'customer_ids' => $customerIds,
                'customer_name' => $primaryCustomerName,
                'customer_names' => $customerNames,
                'phone' => $displayPhone,
                'orders_count' => count($formattedOrders),
                'recommended_keep_id' => $recommendedKeepId,
                'can_merge_into_keep' => $keepCanMerge && $canMergeAnySibling,
                'orders' => $formattedOrders,
            ];
        }

        return [
            'groups' => $groups,
            'pagination' => [
                'total_groups' => $totalGroups,
                'total_pages' => $totalPages,
                'current_page' => $page,
                'per_page' => $perPage,
            ],
            'summary' => [
                'total_groups' => $totalGroups,
                'page_duplicate_orders' => $totalDuplicateOrdersCount,
                'page_deletable_orders' => $totalDeletableCount,
            ],
        ];
    }

    /**
     * Dismiss a duplicate group so it stops appearing until its order composition changes.
     */
    public function dismissGroup(
        int $accountId,
        int $actorId,
        string $groupKey,
        array $orderIds,
        ?string $reason = null
    ): array {
        $normalizedIds = array_values(array_unique(array_filter(array_map('intval', $orderIds), fn (int $id) => $id > 0)));
        sort($normalizedIds);

        if (count($normalizedIds) < 2) {
            throw new InvalidArgumentException('Au moins 2 commandes sont requises pour ignorer un groupe de doublons.');
        }

        $ownedCount = Order::withoutGlobalScope(AccountScope::class)
            ->where('account_id', $accountId)
            ->whereIn('id', $normalizedIds)
            ->whereNull('deleted_at')
            ->count();

        if ($ownedCount !== count($normalizedIds)) {
            throw new InvalidArgumentException('Une ou plusieurs commandes sont introuvables ou n\'appartiennent pas à ce compte.');
        }

        $signature = sha1(implode(',', $normalizedIds));
        $cleanGroupKey = mb_substr(trim($groupKey), 0, 191);
        $cleanReason = ($reason !== null && trim($reason) !== '') ? mb_substr(trim($reason), 0, 255) : null;

        $dismissal = DuplicateGroupDismissal::withoutGlobalScope(AccountScope::class)->updateOrCreate(
            [
                'account_id' => $accountId,
                'order_signature' => $signature,
            ],
            [
                'group_key' => $cleanGroupKey !== '' ? $cleanGroupKey : ('group:' . $normalizedIds[0]),
                'order_ids' => $normalizedIds,
                'reason' => $cleanReason,
                'dismissed_by' => $actorId > 0 ? $actorId : null,
                'dismissed_at' => now(),
            ]
        );

        return [
            'id' => $dismissal->id,
            'group_key' => $dismissal->group_key,
            'order_signature' => $dismissal->order_signature,
            'order_ids' => $dismissal->order_ids,
            'reason' => $dismissal->reason,
            'dismissed_by' => $dismissal->dismissed_by,
            'dismissed_at' => $dismissal->dismissed_at?->toIso8601String(),
        ];
    }

    /**
     * Merge one or more unshipped duplicate orders into a kept order inside a transaction.
     */
    public function mergeIntoKeptOrder(
        int $accountId,
        int $actorId,
        int $keepOrderId,
        array $mergeOrderIds
    ): array {
        $filteredMergeIds = array_values(array_unique(array_filter(
            array_map('intval', $mergeOrderIds),
            fn (int $id) => $id > 0 && $id !== $keepOrderId
        )));

        if ($keepOrderId <= 0) {
            throw new InvalidArgumentException('Identifiant de commande à conserver invalide.');
        }

        if (empty($filteredMergeIds)) {
            throw new InvalidArgumentException('Aucune commande distincte à fusionner n\'a été fournie.');
        }

        $result = DB::transaction(function () use ($accountId, $actorId, $keepOrderId, $filteredMergeIds) {
            $keepOrder = Order::withoutGlobalScope(AccountScope::class)
                ->where('account_id', $accountId)
                ->where('id', $keepOrderId)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();

            if (! $keepOrder) {
                throw new InvalidArgumentException('La commande à conserver est introuvable ou n\'appartient pas à ce compte.');
            }

            $mergeOrders = Order::withoutGlobalScope(AccountScope::class)
                ->where('account_id', $accountId)
                ->whereIn('id', $filteredMergeIds)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($mergeOrders->count() !== count($filteredMergeIds)) {
                throw new InvalidArgumentException('Une ou plusieurs commandes à fusionner sont introuvables ou n\'appartiennent pas à ce compte.');
            }

            if (! $this->canMerge($keepOrder)) {
                throw new InvalidArgumentException("La commande conservée {$keepOrder->code} ne peut pas recevoir de fusion (expédiée, ramassée ou statut clôturé).");
            }

            foreach ($mergeOrders as $child) {
                if (! $this->canMerge($child)) {
                    throw new InvalidArgumentException("La commande {$child->code} ne peut pas être fusionnée (expédiée, ramassée ou statut clôturé).");
                }
            }

            // Lock active order_pva lines on the kept order
            $keepActivePvas = OrderPva::where('order_id', $keepOrder->id)
                ->whereNotIn('order_status_id', [OrderStatus::ABANDONED, OrderStatus::OUT_OF_STOCK])
                ->lockForUpdate()
                ->get();

            $itemsMerged = 0;
            $itemsAdded = 0;
            $mergedIds = [];
            $mergedCodes = [];
            $keepNote = trim((string) ($keepOrder->note ?? ''));
            $noteChanged = false;

            $auditCommentId = DB::table('comments')
                ->where('id', 45)
                ->whereNull('deleted_at')
                ->value('id')
                ?? DB::table('comments')->whereNull('deleted_at')->orderBy('id')->value('id');

            foreach ($mergeOrders as $child) {
                $mergedIds[] = $child->id;
                $mergedCodes[] = (string) $child->code;

                $childActivePvas = OrderPva::where('order_id', $child->id)
                    ->whereNotIn('order_status_id', [OrderStatus::ABANDONED, OrderStatus::OUT_OF_STOCK])
                    ->lockForUpdate()
                    ->get();

                foreach ($childActivePvas as $pva) {
                    $existing = $keepActivePvas->first(function (OrderPva $k) use ($pva) {
                        return (int) $k->product_variation_attribute_id === (int) $pva->product_variation_attribute_id
                            && (float) $k->price === (float) $pva->price;
                    });

                    if ($existing) {
                        $existing->quantity = (int) $existing->quantity + (int) $pva->quantity;
                        $existing->save();
                        $itemsMerged++;
                    } else {
                        $newPva = OrderPva::create([
                            'order_id' => $keepOrder->id,
                            'product_variation_attribute_id' => $pva->product_variation_attribute_id,
                            'offerable_variation_id' => $pva->offerable_variation_id,
                            'source_order_pva_id' => $pva->id,
                            'price' => $pva->price,
                            'realprice' => $pva->realprice,
                            'discount' => $pva->discount,
                            'initial_price' => $pva->initial_price,
                            'shipping_price' => $pva->shipping_price ?? 0,
                            'principale' => $pva->principale ?? 0,
                            'quantity' => $pva->quantity,
                            'order_status_id' => $keepOrder->order_status_id,
                            'account_user_id' => $actorId,
                        ]);
                        $keepActivePvas->push($newPva);
                        $itemsAdded++;
                    }
                }

                // Preserve distinct non-empty child note tagged with child order code
                $childNote = trim((string) ($child->note ?? ''));
                if ($childNote !== '' && ! str_contains($keepNote, $childNote)) {
                    $taggedNote = "[{$child->code}] {$childNote}";
                    $keepNote = $keepNote !== '' ? ($keepNote . "\n" . $taggedNote) : $taggedNote;
                    $noteChanged = true;
                }

                // Audit comment on merged child order
                $childCommentPayload = [
                    'order_id' => $child->id,
                    'account_user_id' => $actorId,
                    'order_status_id' => $child->order_status_id,
                    'title' => mb_substr("Fusionnée dans la commande {$keepOrder->code}", 0, 255),
                ];
                if ($auditCommentId !== null) {
                    $childCommentPayload['comment_id'] = $auditCommentId;
                }
                OrderComment::create($childCommentPayload);

                // Soft-delete merged child lines and order
                $child->orderPvas()->delete();
                $child->delete();
            }

            if ($noteChanged) {
                $keepOrder->note = $keepNote;
                $keepOrder->save();
            }

            // Audit comment on kept order
            $keepAuditTitle = sprintf(
                'Fusion doublons (%s) : %d ligne(s) cumulée(s), %d ligne(s) ajoutée(s)',
                implode(', ', $mergedCodes),
                $itemsMerged,
                $itemsAdded
            );
            $keepCommentPayload = [
                'order_id' => $keepOrder->id,
                'account_user_id' => $actorId,
                'order_status_id' => $keepOrder->order_status_id,
                'title' => mb_substr($keepAuditTitle, 0, 255),
            ];
            if ($auditCommentId !== null) {
                $keepCommentPayload['comment_id'] = $auditCommentId;
            }
            OrderComment::create($keepCommentPayload);

            return [
                'keep_order_id' => $keepOrder->id,
                'keep_order_code' => $keepOrder->code,
                'merged_order_ids' => $mergedIds,
                'merged_codes' => $mergedCodes,
                'items_merged' => $itemsMerged,
                'items_added' => $itemsAdded,
            ];
        });

        // Recalculate commissions safely outside the lock
        if (
            class_exists(CompensationableController::class)
            && method_exists(CompensationableController::class, 'edit')
            && function_exists('getAccountUser')
            && getAccountUser() !== null
        ) {
            try {
                CompensationableController::edit($result['keep_order_id']);
            } catch (\Throwable $e) {
                // Non-blocking: merge already succeeded and committed
            }
        }

        return $result;
    }

    /**
     * Safely bulk soft-delete duplicate orders.
     */
    public function bulkDelete(int $accountId, array $orderIds): array
    {
        $orderIds = array_unique(array_filter(array_map('intval', $orderIds)));

        if (empty($orderIds)) {
            return [
                'deleted_count' => 0,
                'failed_count' => 0,
                'errors' => [],
            ];
        }

        $orders = Order::withoutGlobalScope(AccountScope::class)
            ->where('account_id', $accountId)
            ->whereIn('id', $orderIds)
            ->whereNull('deleted_at')
            ->get();

        $deletedCount = 0;
        $failedCount = 0;
        $errors = [];

        foreach ($orders as $order) {
            if (! in_array((int) $order->order_status_id, self::DELETABLE_STATUSES, true)) {
                $failedCount++;
                $errors[] = [
                    'order_id' => $order->id,
                    'code' => $order->code,
                    'reason' => "Le statut de la commande ({$order->order_status_id}) ne permet pas la suppression.",
                ];
                continue;
            }

            if (! $this->canDelete($order)) {
                $failedCount++;
                $errors[] = [
                    'order_id' => $order->id,
                    'code' => $order->code,
                    'reason' => 'La commande a une expédition ou un ramassage rattaché et son statut ne permet pas cette suppression.',
                ];
                continue;
            }

            try {
                DB::transaction(function () use ($order) {
                    $order->orderPvas()->delete();
                    $order->delete();
                });
                $deletedCount++;
            } catch (\Throwable $e) {
                $failedCount++;
                $errors[] = [
                    'order_id' => $order->id,
                    'code' => $order->code,
                    'reason' => 'Erreur technique lors de la suppression : ' . $e->getMessage(),
                ];
            }
        }

        return [
            'deleted_count' => $deletedCount,
            'failed_count' => $failedCount,
            'errors' => $errors,
        ];
    }

    /**
     * Find candidate order IDs that belong to at least one same-customer OR same-phone pair
     * within the configured time window, using bounded SQL queries.
     *
     * @return array<int>
     */
    private function findCandidateOrderIds(
        int $accountId,
        bool $isSameDay,
        int $windowHoursInt,
        ?\DateTimeInterface $queryStart,
        ?\DateTimeInterface $queryEnd,
        string $search
    ): array {
        $candidateIds = [];
        $driver = DB::connection()->getDriverName();
        $lenFunc = $driver === 'sqlite' ? 'LENGTH' : 'CHAR_LENGTH';
        $cleanSql = $this->sqlCleanPhoneExpr('ph.title');
        $phoneKeySql = $this->sqlPhoneKeyExpr('ph.title');
        $windowSql = $this->sqlWindowCondition('o1.created_at', 'o2.created_at', $isSameDay, $windowHoursInt);

        $searchMatchedOrderIds = null;
        $searchPhoneKeys = null;
        if ($search !== '') {
            $searchMatchedOrderIds = $this->findSearchMatchedOrderIds($accountId, $search, $queryStart, $queryEnd);
            if (empty($searchMatchedOrderIds)) {
                return [];
            }

            // Collect phone keys for the search-matched orders so cross-customer siblings are also pulled in
            $searchPhoneKeys = $this->collectPhoneKeysForOrders($accountId, $searchMatchedOrderIds, $lenFunc, $cleanSql, $phoneKeySql);
        }

        // A. Same-customer duplicate pairs within the time window in SQL
        $sameCustomerQuery = DB::table('orders as o1')
            ->join('orders as o2', function ($join) use ($windowSql) {
                $join->on('o1.account_id', '=', 'o2.account_id')
                    ->on('o1.customer_id', '=', 'o2.customer_id')
                    ->whereColumn('o1.id', '<>', 'o2.id')
                    ->whereRaw('(o2.created_at > o1.created_at OR (o2.created_at = o1.created_at AND o2.id > o1.id))')
                    ->whereRaw($windowSql);
            })
            ->where('o1.account_id', $accountId)
            ->whereNotNull('o1.customer_id')
            ->whereNull('o1.deleted_at')
            ->whereNull('o2.deleted_at');

        if ($queryStart) {
            $sameCustomerQuery->where('o1.created_at', '>=', $queryStart)
                ->where('o2.created_at', '>=', $queryStart);
        }
        if ($queryEnd) {
            $sameCustomerQuery->where('o1.created_at', '<=', $queryEnd)
                ->where('o2.created_at', '<=', $queryEnd);
        }

        if ($searchMatchedOrderIds !== null) {
            $sameCustomerQuery->where(function ($q) use ($searchMatchedOrderIds) {
                $q->whereIn('o1.id', $searchMatchedOrderIds)
                    ->orWhereIn('o2.id', $searchMatchedOrderIds);
            });
        }

        $sameCustomerPairs = $sameCustomerQuery
            ->select('o1.id as id1', 'o2.id as id2')
            ->orderByDesc('o2.created_at')
            ->orderByDesc('o2.id')
            ->limit(self::MAX_CANDIDATE_PAIRS)
            ->get();

        foreach ($sameCustomerPairs as $pair) {
            $candidateIds[(int) $pair->id1] = true;
            $candidateIds[(int) $pair->id2] = true;
        }

        // B. Same-phone duplicate order IDs across BOTH Order and Customer phoneables
        $orderPhoneBase = DB::table('orders as o')
            ->join('phoneables as p', function ($join) {
                $join->on('p.phoneable_id', '=', 'o.id')
                    ->where('p.phoneable_type', '=', Order::class);
            })
            ->join('phones as ph', function ($join) {
                $join->on('ph.id', '=', 'p.phone_id')
                    ->whereNull('ph.deleted_at');
            })
            ->where('o.account_id', $accountId)
            ->whereNull('o.deleted_at')
            ->whereRaw("{$lenFunc}({$cleanSql}) >= 8");

        $customerPhoneBase = DB::table('orders as o')
            ->join('phoneables as p', function ($join) {
                $join->on('p.phoneable_id', '=', 'o.customer_id')
                    ->where('p.phoneable_type', '=', Customer::class);
            })
            ->join('phones as ph', function ($join) {
                $join->on('ph.id', '=', 'p.phone_id')
                    ->whereNull('ph.deleted_at');
            })
            ->where('o.account_id', $accountId)
            ->whereNull('o.deleted_at')
            ->whereNotNull('o.customer_id')
            ->whereRaw("{$lenFunc}({$cleanSql}) >= 8");

        if ($queryStart) {
            $orderPhoneBase->where('o.created_at', '>=', $queryStart);
            $customerPhoneBase->where('o.created_at', '>=', $queryStart);
        }
        if ($queryEnd) {
            $orderPhoneBase->where('o.created_at', '<=', $queryEnd);
            $customerPhoneBase->where('o.created_at', '<=', $queryEnd);
        }

        if ($searchPhoneKeys !== null) {
            if (empty($searchPhoneKeys)) {
                return array_keys($candidateIds);
            }
            $orderPhoneBase->whereIn(DB::raw($phoneKeySql), $searchPhoneKeys);
            $customerPhoneBase->whereIn(DB::raw($phoneKeySql), $searchPhoneKeys);
        }

        $phoneUnion = (clone $orderPhoneBase)
            ->selectRaw("o.id as order_id, o.created_at as created_at, {$phoneKeySql} as phone_key")
            ->union(
                (clone $customerPhoneBase)
                    ->selectRaw("o.id as order_id, o.created_at as created_at, {$phoneKeySql} as phone_key")
            );

        // First find only phone keys that appear on 2+ distinct active orders
        $dupPhoneKeys = DB::query()
            ->fromSub($phoneUnion, 'op')
            ->select('op.phone_key')
            ->groupBy('op.phone_key')
            ->havingRaw('COUNT(DISTINCT op.order_id) >= 2')
            ->orderByRaw('MAX(op.created_at) DESC')
            ->limit(self::MAX_CANDIDATE_KEYS)
            ->pluck('phone_key')
            ->all();

        if (! empty($dupPhoneKeys)) {
            foreach (array_chunk($dupPhoneKeys, 500) as $keyChunk) {
                $chunkUnion = (clone $orderPhoneBase)
                    ->whereIn(DB::raw($phoneKeySql), $keyChunk)
                    ->selectRaw("o.id as order_id, o.created_at as created_at, {$phoneKeySql} as phone_key")
                    ->union(
                        (clone $customerPhoneBase)
                            ->whereIn(DB::raw($phoneKeySql), $keyChunk)
                            ->selectRaw("o.id as order_id, o.created_at as created_at, {$phoneKeySql} as phone_key")
                    );

                $rows = DB::query()
                    ->fromSub($chunkUnion, 'op')
                    ->orderBy('op.phone_key')
                    ->orderBy('op.created_at')
                    ->orderBy('op.order_id')
                    ->get();

                // Window-check lightweight rows per phone_key before hydrating any Eloquent model
                $byKey = [];
                foreach ($rows as $row) {
                    $byKey[$row->phone_key][] = [
                        'id' => (int) $row->order_id,
                        'ts' => Carbon::parse($row->created_at)->timestamp,
                        'day' => substr((string) $row->created_at, 0, 10),
                    ];
                }

                $windowSeconds = $windowHoursInt * 3600;
                foreach ($byKey as $list) {
                    $n = count($list);
                    for ($i = 0; $i < $n; $i++) {
                        for ($j = $i + 1; $j < $n; $j++) {
                            if ($list[$i]['id'] === $list[$j]['id']) {
                                continue;
                            }
                            $inWindow = $isSameDay
                                ? ($list[$i]['day'] === $list[$j]['day'])
                                : (abs($list[$j]['ts'] - $list[$i]['ts']) <= $windowSeconds);
                            if ($inWindow) {
                                $candidateIds[$list[$i]['id']] = true;
                                $candidateIds[$list[$j]['id']] = true;
                            } elseif (! $isSameDay && ($list[$j]['ts'] - $list[$i]['ts']) > $windowSeconds) {
                                // Sorted by timestamp ascending, so no later $j can match $i
                                break;
                            }
                        }
                    }
                }
            }
        }

        // If search was provided and phone matching brought in cross-customer siblings,
        // also check same-customer siblings for those newly discovered IDs within the window
        if ($searchMatchedOrderIds !== null && ! empty($candidateIds)) {
            $allIds = array_keys($candidateIds);
            $customerIdsOfCandidates = DB::table('orders')
                ->where('account_id', $accountId)
                ->whereIn('id', $allIds)
                ->whereNotNull('customer_id')
                ->whereNull('deleted_at')
                ->distinct()
                ->pluck('customer_id')
                ->all();

            if (! empty($customerIdsOfCandidates)) {
                $extraPairs = DB::table('orders as o1')
                    ->join('orders as o2', function ($join) use ($windowSql) {
                        $join->on('o1.account_id', '=', 'o2.account_id')
                            ->on('o1.customer_id', '=', 'o2.customer_id')
                            ->whereColumn('o1.id', '<>', 'o2.id')
                            ->whereRaw('(o2.created_at > o1.created_at OR (o2.created_at = o1.created_at AND o2.id > o1.id))')
                            ->whereRaw($windowSql);
                    })
                    ->where('o1.account_id', $accountId)
                    ->whereIn('o1.customer_id', $customerIdsOfCandidates)
                    ->whereNull('o1.deleted_at')
                    ->whereNull('o2.deleted_at');

                if ($queryStart) {
                    $extraPairs->where('o1.created_at', '>=', $queryStart)
                        ->where('o2.created_at', '>=', $queryStart);
                }
                if ($queryEnd) {
                    $extraPairs->where('o1.created_at', '<=', $queryEnd)
                        ->where('o2.created_at', '<=', $queryEnd);
                }

                foreach ($extraPairs->select('o1.id as id1', 'o2.id as id2')->limit(self::MAX_CANDIDATE_PAIRS)->get() as $pair) {
                    $candidateIds[(int) $pair->id1] = true;
                    $candidateIds[(int) $pair->id2] = true;
                }
            }
        }

        return array_keys($candidateIds);
    }

    /**
     * Find order IDs matching search text (customer name, order code, raw/normalized phones
     * across BOTH Order and Customer phoneables) in SQL.
     *
     * @return array<int>
     */
    private function findSearchMatchedOrderIds(
        int $accountId,
        string $search,
        ?\DateTimeInterface $queryStart,
        ?\DateTimeInterface $queryEnd
    ): array {
        $like = '%' . $search . '%';
        $normSearch = CustomerIdentityService::normalizePhone($search);
        $searchDigits = preg_replace('/[^0-9]/', '', $search) ?? '';
        $searchPhoneKey = strlen($searchDigits) >= 9 ? substr($searchDigits, -9) : '';
        $cleanSql = $this->sqlCleanPhoneExpr('ph.title');
        $phoneKeySql = $this->sqlPhoneKeyExpr('ph.title');

        $query = DB::table('orders as o')
            ->leftJoin('customers as c', 'c.id', '=', 'o.customer_id')
            ->where('o.account_id', $accountId)
            ->whereNull('o.deleted_at');

        if ($queryStart) {
            $query->where('o.created_at', '>=', $queryStart);
        }
        if ($queryEnd) {
            $query->where('o.created_at', '<=', $queryEnd);
        }

        $query->where(function ($q) use ($like, $normSearch, $searchDigits, $searchPhoneKey, $cleanSql, $phoneKeySql) {
            $q->where('o.code', 'like', $like)
                ->orWhere('c.name', 'like', $like)
                ->orWhereExists(function ($sub) use ($like, $normSearch, $searchDigits, $searchPhoneKey, $cleanSql, $phoneKeySql) {
                    $sub->select(DB::raw(1))
                        ->from('phoneables as p')
                        ->join('phones as ph', function ($join) {
                            $join->on('ph.id', '=', 'p.phone_id')->whereNull('ph.deleted_at');
                        })
                        ->where('p.phoneable_type', '=', Order::class)
                        ->whereColumn('p.phoneable_id', 'o.id')
                        ->where(function ($pq) use ($like, $normSearch, $searchDigits, $searchPhoneKey, $cleanSql, $phoneKeySql) {
                            $pq->where('ph.title', 'like', $like);
                            if ($normSearch !== '' && '%' . $normSearch . '%' !== $like) {
                                $pq->orWhere('ph.title', 'like', '%' . $normSearch . '%');
                            }
                            if (strlen($searchDigits) >= 4) {
                                $pq->orWhereRaw("{$cleanSql} LIKE ?", ['%' . $searchDigits . '%']);
                            }
                            if ($searchPhoneKey !== '') {
                                $pq->orWhereRaw("{$phoneKeySql} = ?", [$searchPhoneKey]);
                            }
                        });
                })
                ->orWhereExists(function ($sub) use ($like, $normSearch, $searchDigits, $searchPhoneKey, $cleanSql, $phoneKeySql) {
                    $sub->select(DB::raw(1))
                        ->from('phoneables as p')
                        ->join('phones as ph', function ($join) {
                            $join->on('ph.id', '=', 'p.phone_id')->whereNull('ph.deleted_at');
                        })
                        ->where('p.phoneable_type', '=', Customer::class)
                        ->whereColumn('p.phoneable_id', 'o.customer_id')
                        ->where(function ($pq) use ($like, $normSearch, $searchDigits, $searchPhoneKey, $cleanSql, $phoneKeySql) {
                            $pq->where('ph.title', 'like', $like);
                            if ($normSearch !== '' && '%' . $normSearch . '%' !== $like) {
                                $pq->orWhere('ph.title', 'like', '%' . $normSearch . '%');
                            }
                            if (strlen($searchDigits) >= 4) {
                                $pq->orWhereRaw("{$cleanSql} LIKE ?", ['%' . $searchDigits . '%']);
                            }
                            if ($searchPhoneKey !== '') {
                                $pq->orWhereRaw("{$phoneKeySql} = ?", [$searchPhoneKey]);
                            }
                        });
                });
        });

        return $query
            ->orderByDesc('o.created_at')
            ->limit(self::MAX_CANDIDATE_KEYS)
            ->pluck('o.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Collect normalized SQL phone keys linked to the given order IDs across Order and Customer phoneables.
     *
     * @param array<int> $orderIds
     * @return array<string>
     */
    private function collectPhoneKeysForOrders(
        int $accountId,
        array $orderIds,
        string $lenFunc,
        string $cleanSql,
        string $phoneKeySql
    ): array {
        $keys = [];

        foreach (array_chunk($orderIds, 500) as $idChunk) {
            $orderKeys = DB::table('orders as o')
                ->join('phoneables as p', function ($join) {
                    $join->on('p.phoneable_id', '=', 'o.id')
                        ->where('p.phoneable_type', '=', Order::class);
                })
                ->join('phones as ph', function ($join) {
                    $join->on('ph.id', '=', 'p.phone_id')->whereNull('ph.deleted_at');
                })
                ->where('o.account_id', $accountId)
                ->whereIn('o.id', $idChunk)
                ->whereRaw("{$lenFunc}({$cleanSql}) >= 8")
                ->selectRaw("DISTINCT {$phoneKeySql} as phone_key")
                ->pluck('phone_key')
                ->all();

            $customerKeys = DB::table('orders as o')
                ->join('phoneables as p', function ($join) {
                    $join->on('p.phoneable_id', '=', 'o.customer_id')
                        ->where('p.phoneable_type', '=', Customer::class);
                })
                ->join('phones as ph', function ($join) {
                    $join->on('ph.id', '=', 'p.phone_id')->whereNull('ph.deleted_at');
                })
                ->where('o.account_id', $accountId)
                ->whereIn('o.id', $idChunk)
                ->whereNotNull('o.customer_id')
                ->whereRaw("{$lenFunc}({$cleanSql}) >= 8")
                ->selectRaw("DISTINCT {$phoneKeySql} as phone_key")
                ->pluck('phone_key')
                ->all();

            foreach (array_merge($orderKeys, $customerKeys) as $k) {
                if ($k !== null && $k !== '') {
                    $keys[(string) $k] = true;
                }
            }
        }

        return array_keys($keys);
    }

    /**
     * Load lightweight metadata and raw/normalized phones for candidate order IDs only.
     *
     * @param array<int> $candidateIds
     * @return array<int, array<string, mixed>>
     */
    private function loadCandidateMeta(int $accountId, array $candidateIds): array
    {
        $meta = [];
        $customerToOrders = [];

        foreach (array_chunk($candidateIds, 500) as $idChunk) {
            $rows = DB::table('orders as o')
                ->leftJoin('customers as c', 'c.id', '=', 'o.customer_id')
                ->where('o.account_id', $accountId)
                ->whereIn('o.id', $idChunk)
                ->whereNull('o.deleted_at')
                ->select(
                    'o.id',
                    'o.code',
                    'o.customer_id',
                    'c.name as customer_name',
                    'o.order_status_id',
                    'o.created_at'
                )
                ->get();

            foreach ($rows as $row) {
                $oid = (int) $row->id;
                $dt = Carbon::parse($row->created_at);
                $meta[$oid] = [
                    'id' => $oid,
                    'code' => (string) ($row->code ?? ''),
                    'customer_id' => $row->customer_id !== null ? (int) $row->customer_id : null,
                    'customer_name' => (string) ($row->customer_name ?? ''),
                    'order_status_id' => (int) $row->order_status_id,
                    'created_at_ts' => $dt->timestamp,
                    'created_at_day' => $dt->format('Y-m-d'),
                    'raw_phones' => [],
                    'norm_phones' => [],
                ];

                if ($row->customer_id !== null) {
                    $customerToOrders[(int) $row->customer_id][] = $oid;
                }
            }

            // Order phoneables
            $orderPhones = DB::table('phoneables as p')
                ->join('phones as ph', function ($join) {
                    $join->on('ph.id', '=', 'p.phone_id')->whereNull('ph.deleted_at');
                })
                ->where('p.phoneable_type', '=', Order::class)
                ->whereIn('p.phoneable_id', $idChunk)
                ->select('p.phoneable_id as order_id', 'ph.title')
                ->get();

            foreach ($orderPhones as $op) {
                $oid = (int) $op->order_id;
                if (! isset($meta[$oid])) {
                    continue;
                }
                $raw = (string) ($op->title ?? '');
                $meta[$oid]['raw_phones'][] = $raw;
                $norm = CustomerIdentityService::normalizePhone($raw);
                if (strlen($norm) >= 8) {
                    $meta[$oid]['norm_phones'][$norm] = true;
                }
            }
        }

        // Customer phoneables
        $customerIds = array_keys($customerToOrders);
        foreach (array_chunk($customerIds, 500) as $cChunk) {
            $custPhones = DB::table('phoneables as p')
                ->join('phones as ph', function ($join) {
                    $join->on('ph.id', '=', 'p.phone_id')->whereNull('ph.deleted_at');
                })
                ->where('p.phoneable_type', '=', Customer::class)
                ->whereIn('p.phoneable_id', $cChunk)
                ->select('p.phoneable_id as customer_id', 'ph.title')
                ->get();

            foreach ($custPhones as $cp) {
                $cid = (int) $cp->customer_id;
                $raw = (string) ($cp->title ?? '');
                $norm = CustomerIdentityService::normalizePhone($raw);
                foreach ($customerToOrders[$cid] ?? [] as $oid) {
                    if (! isset($meta[$oid])) {
                        continue;
                    }
                    $meta[$oid]['raw_phones'][] = $raw;
                    if (strlen($norm) >= 8) {
                        $meta[$oid]['norm_phones'][$norm] = true;
                    }
                }
            }
        }

        return $meta;
    }

    /**
     * Cluster candidate orders into connected components sharing a normalized phone (len >= 8)
     * or customer_id, keeping only edges within window_hours / same_day.
     *
     * @param array<int, array<string, mixed>> $meta
     * @return array<int, array{order_ids: array<int>, orders: array<int, array<string, mixed>>, signature: string, shared_phone: string|null, latest_ts: int, max_id: int}>
     */
    private function buildClusters(array $meta, bool $isSameDay, int $windowHoursInt): array
    {
        $parent = [];
        foreach (array_keys($meta) as $oid) {
            $parent[$oid] = $oid;
        }

        $find = function (int $x) use (&$parent): int {
            while ($parent[$x] !== $x) {
                $parent[$x] = $parent[$parent[$x]];
                $x = $parent[$x];
            }
            return $x;
        };

        $union = function (int $a, int $b) use (&$parent, $find): void {
            $ra = $find($a);
            $rb = $find($b);
            if ($ra !== $rb) {
                if ($ra < $rb) {
                    $parent[$rb] = $ra;
                } else {
                    $parent[$ra] = $rb;
                }
            }
        };

        $byCustomer = [];
        $byPhone = [];
        foreach ($meta as $oid => $m) {
            if ($m['customer_id'] !== null) {
                $byCustomer[$m['customer_id']][] = $oid;
            }
            foreach (array_keys($m['norm_phones']) as $normPhone) {
                $byPhone[$normPhone][] = $oid;
            }
        }

        $windowSeconds = $windowHoursInt * 3600;
        $connectBucket = function (array $orderIds) use (&$meta, $union, $isSameDay, $windowSeconds): void {
            $n = count($orderIds);
            if ($n < 2) {
                return;
            }
            usort($orderIds, function (int $a, int $b) use (&$meta) {
                if ($meta[$a]['created_at_ts'] !== $meta[$b]['created_at_ts']) {
                    return $meta[$a]['created_at_ts'] <=> $meta[$b]['created_at_ts'];
                }
                return $a <=> $b;
            });

            for ($i = 0; $i < $n; $i++) {
                $a = $orderIds[$i];
                for ($j = $i + 1; $j < $n; $j++) {
                    $b = $orderIds[$j];
                    if ($isSameDay) {
                        if ($meta[$a]['created_at_day'] === $meta[$b]['created_at_day']) {
                            $union($a, $b);
                        }
                    } else {
                        $diff = $meta[$b]['created_at_ts'] - $meta[$a]['created_at_ts'];
                        if ($diff <= $windowSeconds) {
                            $union($a, $b);
                        } else {
                            break;
                        }
                    }
                }
            }
        };

        foreach ($byCustomer as $bucket) {
            $connectBucket($bucket);
        }
        foreach ($byPhone as $bucket) {
            $connectBucket($bucket);
        }

        $components = [];
        foreach (array_keys($meta) as $oid) {
            $components[$find($oid)][] = $oid;
        }

        $clusters = [];
        foreach ($components as $ids) {
            if (count($ids) < 2) {
                continue;
            }
            sort($ids);

            $orders = [];
            $phoneCounts = [];
            $latestTs = 0;
            $maxId = 0;

            foreach ($ids as $oid) {
                $m = $meta[$oid];
                $orders[] = $m;
                if ($m['created_at_ts'] > $latestTs) {
                    $latestTs = $m['created_at_ts'];
                }
                if ($oid > $maxId) {
                    $maxId = $oid;
                }
                foreach (array_keys($m['norm_phones']) as $normPhone) {
                    $phoneCounts[$normPhone] = ($phoneCounts[$normPhone] ?? 0) + 1;
                }
            }

            $sharedPhone = null;
            if (! empty($phoneCounts)) {
                arsort($phoneCounts);
                foreach ($phoneCounts as $phone => $count) {
                    if ($count >= 2) {
                        $sharedPhone = (string) $phone;
                        break;
                    }
                }
                if ($sharedPhone === null) {
                    $sharedPhone = (string) array_key_first($phoneCounts);
                }
            }

            $clusters[] = [
                'order_ids' => $ids,
                'orders' => $orders,
                'signature' => sha1(implode(',', $ids)),
                'shared_phone' => $sharedPhone,
                'latest_ts' => $latestTs,
                'max_id' => $maxId,
            ];
        }

        return $clusters;
    }

    /**
     * Check whether any order in a cluster matches the search string (name, code, or raw/normalized phone).
     *
     * @param array<int, array<string, mixed>> $metaOrders
     */
    private function clusterMatchesSearch(array $metaOrders, string $search): bool
    {
        $needle = mb_strtolower($search);
        $normSearch = CustomerIdentityService::normalizePhone($search);
        $searchDigits = preg_replace('/[^0-9]/', '', $search) ?? '';

        foreach ($metaOrders as $m) {
            if ($m['code'] !== '' && str_contains(mb_strtolower($m['code']), $needle)) {
                return true;
            }
            if ($m['customer_name'] !== '' && str_contains(mb_strtolower($m['customer_name']), $needle)) {
                return true;
            }
            foreach ($m['raw_phones'] as $raw) {
                if (str_contains(mb_strtolower($raw), $needle)) {
                    return true;
                }
                if (strlen($searchDigits) >= 4) {
                    $rawDigits = preg_replace('/[^0-9]/', '', $raw) ?? '';
                    if ($rawDigits !== '' && str_contains($rawDigits, $searchDigits)) {
                        return true;
                    }
                }
            }
            if ($normSearch !== '') {
                foreach (array_keys($m['norm_phones']) as $norm) {
                    if (str_contains($norm, $normSearch) || str_contains($normSearch, $norm)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function extractDisplayPhone(?Order $order): ?string
    {
        if (! $order) {
            return null;
        }
        $raw = $order->phones->first()?->title
            ?? $order->customer?->phones->first()?->title
            ?? null;
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $norm = CustomerIdentityService::normalizePhone($raw);
        return $norm !== '' ? $norm : trim($raw);
    }

    private function sqlCleanPhoneExpr(string $column): string
    {
        $expr = $column;
        foreach ([' ', '-', '+', '.', '(', ')', '/', "\t", "\r", "\n"] as $char) {
            $expr = "REPLACE({$expr}, '{$char}', '')";
        }
        return $expr;
    }

    private function sqlPhoneKeyExpr(string $column): string
    {
        $clean = $this->sqlCleanPhoneExpr($column);
        if (DB::connection()->getDriverName() === 'sqlite') {
            return "SUBSTR({$clean}, -9)";
        }
        return "RIGHT({$clean}, 9)";
    }

    private function sqlWindowCondition(string $col1, string $col2, bool $isSameDay, int $windowHoursInt): string
    {
        if ($isSameDay) {
            return "DATE({$col2}) = DATE({$col1})";
        }
        if (DB::connection()->getDriverName() === 'sqlite') {
            return "{$col2} <= datetime({$col1}, '+{$windowHoursInt} hours')";
        }
        return "{$col2} <= DATE_ADD({$col1}, INTERVAL {$windowHoursInt} HOUR)";
    }

    private function emptyResponse(int $page, int $perPage): array
    {
        return [
            'groups' => [],
            'pagination' => [
                'total_groups' => 0,
                'total_pages' => 0,
                'current_page' => $page,
                'per_page' => $perPage,
            ],
            'summary' => [
                'total_groups' => 0,
                'page_duplicate_orders' => 0,
                'page_deletable_orders' => 0,
            ],
        ];
    }

    private function getStatusColor(?int $statusId): string
    {
        return match ($statusId) {
            OrderStatus::PENDING => 'warning',
            OrderStatus::CONFIRMED => 'info',
            OrderStatus::IN_PREPARATION => 'primary',
            OrderStatus::IN_DELIVERY => 'secondary',
            OrderStatus::IN_TROUBLE => 'error',
            OrderStatus::DELIVERED => 'success',
            OrderStatus::PAID => 'success',
            OrderStatus::CANCELLED => 'error',
            OrderStatus::ABANDONED => 'default',
            OrderStatus::OUT_OF_STOCK => 'error',
            OrderStatus::RETURNED => 'error',
            default => 'default',
        };
    }

    private function getProtectionReason(Order $order, bool $canDelete): ?string
    {
        if ($canDelete) {
            return null;
        }

        $statusId = (int) $order->order_status_id;

        if (! empty($order->shipment_id)) {
            return 'Expédition associée';
        }
        if (! empty($order->pickup_id)) {
            return 'Bon de ramassage associé';
        }
        if (in_array($statusId, [OrderStatus::PAID, OrderStatus::DELIVERED, OrderStatus::RETURNED], true)) {
            return 'Commande finalisée/réglée (' . ($order->orderStatus?->title ?? 'Clôturée') . ')';
        }
        if (! in_array($statusId, self::DELETABLE_STATUSES, true)) {
            return 'Statut protégé (' . ($order->orderStatus?->title ?? 'Avancé') . ')';
        }

        return 'Commande protégée';
    }

    private function canDelete(Order $order): bool
    {
        $statusId = (int) $order->order_status_id;

        return in_array($statusId, self::DELETABLE_STATUSES, true)
            && empty($order->pickup_id)
            && empty($order->shipment_id);
    }

    private function canMerge(Order $order): bool
    {
        $statusId = (int) $order->order_status_id;

        return in_array($statusId, self::MERGEABLE_STATUSES, true)
            && empty($order->pickup_id)
            && empty($order->shipment_id);
    }
}
