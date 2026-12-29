<?php

namespace App\Services;

use App\Models\{AccountUser, AccountUserOrderStatus, Order, OrderComment, Payment};
use App\Support\Orders\OrderStatus as S;
use Carbon\Carbon;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Fixed DH per order, attributed to its first recorded confirmation agent. */
class OrderCommissionService
{
    public function __construct(private readonly PaymentLedgerService $ledger) {}

    public function preview(array $criteria, bool $lock = false): array
    {
        $basis = $criteria['basis'];
        $status = $basis === 'delivered' ? S::DELIVERED : S::CONFIRMED;
        $rate = number_format((float) $criteria['rate'], 2, '.', '');
        $timezone = 'Africa/Casablanca';
        $start = Carbon::parse($criteria['date_debut'], $timezone)->startOfDay()->setTimezone(config('app.timezone'))->toDateTimeString();
        $end = Carbon::parse($criteria['date_end'], $timezone)->endOfDay()->setTimezone(config('app.timezone'))->toDateTimeString();

        // Status comments are the current source; account_user_order_status is
        // retained as a fallback for older orders. Never substitute order.created_at.
        // Narrow by period before loading full histories. This uses the existing
        // status/order indexes without grouping the account's entire history.
        $datedOrders = DB::query()->fromSub($this->events($status, null, [$start, $end]), 'events')
            ->select('order_id')->distinct();
        $query = Order::query()->where('orders.account_id', $this->ledger->accountId())
            ->leftJoin('order_statuses as current_status', 'current_status.id', '=', 'orders.order_status_id')
            ->where(fn ($q) => $q->whereNull('orders.type')->orWhere('orders.type', 'sale'))
            ->whereIn('orders.id', $datedOrders)
            ->orderBy('orders.id')->select('orders.id', 'orders.code', 'orders.order_status_id', 'current_status.title as status_title');
        if ($lock) $query->lockForUpdate();
        $candidates = $query->get();
        $ids = $candidates->pluck('id')->all();
        $confirmations = $ids ? $this->events(S::CONFIRMED, $ids)->get()->sortBy(fn ($e) => [$e->recorded_at, $e->source, $e->source_id])->groupBy('order_id')->map->first() : collect();
        $eligibleEvents = $ids ? $this->events($status, $ids)->get()->sortBy(fn ($e) => [$e->recorded_at, $e->source, $e->source_id])->groupBy('order_id')->map->first() : collect();
        $reserved = self::reservations($ids, $this->ledger->accountId());
        $orders = [];
        $excluded = [];
        $byAgent = [];
        $missingConfirmation = 0;
        $validStatuses = $basis === 'delivered' ? [S::DELIVERED, S::PAID] : [S::CONFIRMED, S::IN_PREPARATION, S::IN_DELIVERY, S::DELIVERED, S::PAID];

        foreach ($candidates as $order) {
            $confirmation = $confirmations->get($order->id);
            $event = $eligibleEvents->get($order->id);
            // A repeated delivery/confirmation must not move an older order
            // into the requested period or remunerate it again.
            if (!$event || $event->recorded_at < $start || $event->recorded_at > $end) continue;
            if (!$confirmation) { $missingConfirmation++; continue; }
            $owner = (int) $confirmation->account_user_id;
            $byAgent[$owner] ??= ['agent_id' => $owner, 'period_count' => 0, 'eligible_count' => 0];
            $byAgent[$owner]['period_count']++;
            if (in_array((int) $order->order_status_id, $validStatuses, true) && !isset($reserved[$order->id])) $byAgent[$owner]['eligible_count']++;
            if ($owner !== (int) $criteria['agent_id']) continue;
            $row = [
                'id' => $order->id, 'code' => $order->code,
                'confirmed_at' => Carbon::parse($confirmation->recorded_at, config('app.timezone'))->setTimezone($timezone)->toIso8601String(),
                'eligible_at' => Carbon::parse($event->recorded_at, config('app.timezone'))->setTimezone($timezone)->toIso8601String(),
                'status' => (int) $order->order_status_id, 'rate' => (float) $rate, 'amount' => (float) $rate,
                'status_title' => $order->status_title,
                'source_type' => $event->source === 'comment' ? OrderComment::class : AccountUserOrderStatus::class,
                'source_id' => (int) $event->source_id,
                'confirmation_source' => $confirmation->source, 'confirmation_id' => (int) $confirmation->source_id,
            ];
            if (!in_array((int) $order->order_status_id, $validStatuses, true)) {
                $excluded[] = $row + ['reason' => 'statut_non_eligible', 'message' => 'Statut actuel non éligible (retour, annulation ou livraison non aboutie).'];
            } elseif (isset($reserved[$order->id])) {
                $excluded[] = $row + ['reason' => 'deja_affectee', 'message' => 'Déjà affectée à ' . $reserved[$order->id]['code'], 'payment_id' => $reserved[$order->id]['payment_id']];
            } else {
                $orders[] = $row;
            }
        }

        $normalised = ['agent_id' => (int) $criteria['agent_id'], 'basis' => $basis, 'rate' => $rate, 'date_debut' => $criteria['date_debut'], 'date_end' => $criteria['date_end']];
        $hash = hash('sha256', json_encode([$this->ledger->accountId(), $normalised, array_map(fn ($row) => [
            $row['id'], $row['source_type'], $row['source_id'], $row['eligible_at'], $row['confirmation_source'], $row['confirmation_id'],
        ], $orders)]));
        $clawbacks = $this->clawbacks((int) $criteria['agent_id'], false);
        return [
            'criteria' => $normalised, 'timezone' => $timezone, 'count' => count($orders),
            'rate' => (float) $rate, 'total' => count($orders) * (int) round((float) $rate * 100) / 100,
            'excluded_count' => count($excluded), 'orders' => $orders, 'excluded_orders' => $excluded, 'preview_hash' => $hash,
            'clawbacks' => $clawbacks,
            'clawback_count' => count($clawbacks),
            'clawback_total' => round(array_sum(array_column($clawbacks, 'amount')), 2),
            'diagnostics' => $lock ? null : $this->diagnostics($criteria, $orders, $excluded, $byAgent, $missingConfirmation),
        ];
    }

    /** Previously remunerated commission lines for orders that are now returned or cancelled and not yet clawed back. */
    public function clawbacks(int $agentId, bool $lock = false): array
    {
        $accountId = $this->ledger->accountId();

        $query = DB::table('paymentables as line')
            ->join('payments as p', 'p.id', '=', 'line.payment_id')
            ->join('account_user as owner', 'owner.id', '=', 'p.account_user_id')
            ->leftJoin('account_user_order_status as s', fn (JoinClause $join) => $join
                ->on('s.id', '=', 'line.paymentable_id')
                ->where('line.paymentable_type', AccountUserOrderStatus::class))
            ->leftJoin('order_comment as c', fn (JoinClause $join) => $join
                ->on('c.id', '=', 'line.paymentable_id')
                ->where('line.paymentable_type', OrderComment::class))
            ->join('orders as o', fn (JoinClause $join) => $join
                ->on('o.id', '=', DB::raw('COALESCE(s.order_id, c.order_id, line.paymentable_id)')))
            ->leftJoin('order_statuses as st', 'st.id', '=', 'o.order_status_id')
            ->where('owner.account_id', $accountId)
            ->where('o.account_id', $accountId)
            ->whereNull('o.deleted_at')
            ->whereNull('p.payment_id')
            ->whereNull('p.deleted_at')
            ->whereNull('line.deleted_at')
            ->where('line.account_user_id', $agentId)
            ->where(fn ($q) => $q->whereNull('p.statut')->orWhere('p.statut', '!=', PaymentLedgerService::STATUS_CANCELLED))
            ->where(fn ($q) => $q->where('line.line_type', 'commission')->orWhereNull('line.line_type'))
            ->whereIn('line.paymentable_type', [Order::class, OrderComment::class, AccountUserOrderStatus::class])
            ->whereIn('o.order_status_id', [S::RETURNED, S::CANCELLED])
            ->where('line.commission', '>', 0)
            ->whereNotExists(function ($sub) use ($accountId, $agentId) {
                $sub->select(DB::raw(1))
                    ->from('paymentables as ded')
                    ->join('payments as dp', 'dp.id', '=', 'ded.payment_id')
                    ->join('account_user as downer', 'downer.id', '=', 'dp.account_user_id')
                    ->where('downer.account_id', $accountId)
                    ->whereNull('dp.payment_id')
                    ->whereNull('dp.deleted_at')
                    ->whereNull('ded.deleted_at')
                    ->where(fn ($q) => $q->whereNull('dp.statut')->orWhere('dp.statut', '!=', PaymentLedgerService::STATUS_CANCELLED))
                    ->where('ded.line_type', 'deduction')
                    ->where('ded.paymentable_type', Order::class)
                    ->whereColumn('ded.paymentable_id', 'o.id')
                    ->where('ded.account_user_id', $agentId);
            })
            ->orderBy('o.id')
            ->orderByDesc('line.id')
            ->select([
                'o.id as order_id',
                'o.code',
                'o.order_status_id as status',
                'st.title as status_title',
                'p.id as original_payment_id',
                'p.code as original_payment_code',
                'p.statut as original_payment_statut',
                'line.id as original_line_id',
                'line.commission as amount',
            ]);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get()
            ->unique('order_id')
            ->map(fn ($row) => [
                'order_id' => (int) $row->order_id,
                'code' => $row->code,
                'status' => (int) $row->status,
                'status_title' => $row->status_title,
                'original_payment_id' => (int) $row->original_payment_id,
                'original_payment_code' => $row->original_payment_code,
                'original_payment_statut' => (int) $row->original_payment_statut,
                'original_line_id' => (int) $row->original_line_id,
                'amount' => round((float) $row->amount, 2),
            ])
            ->values()
            ->all();
    }

    /** Paginated historical orders of this exact confirmation account, including non-payable orders. */
    public function inspect(array $criteria, int $page = 1): array
    {
        // Ownership is enforced by the outer orders query. Keeping this union
        // independent lets MySQL use the history status indexes before ranking.
        $first = DB::query()->fromSub($this->events(S::CONFIRMED, null, null, true), 'events')->select('events.*')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY order_id ORDER BY recorded_at, source, source_id) AS seq');
        $attributed = DB::query()->fromSub($first, 'ranked')->where('seq', 1)->where('account_user_id', $criteria['agent_id']);
        $paginator = Order::query()->where('orders.account_id', $this->ledger->accountId())
            ->joinSub($attributed, 'confirmation', 'confirmation.order_id', '=', 'orders.id')
            ->leftJoin('order_statuses as status', 'status.id', '=', 'orders.order_status_id')
            ->select('orders.id', 'orders.code', 'orders.type', 'orders.order_status_id', 'status.title as status_title', 'confirmation.recorded_at as confirmed_at')
            ->orderByDesc('confirmation.recorded_at')->orderByDesc('orders.id')->paginate(20, ['*'], 'page', $page);
        $ids = $paginator->pluck('id')->all();
        $status = $criteria['basis'] === 'delivered' ? S::DELIVERED : S::CONFIRMED;
        $dates = $ids ? $this->events($status, $ids)->get()->groupBy('order_id')->map(fn ($events) => $events->min('recorded_at')) : collect();
        $reserved = self::reservations($ids, $this->ledger->accountId());
        $valid = $criteria['basis'] === 'delivered' ? [S::DELIVERED, S::PAID] : [S::CONFIRMED, S::IN_PREPARATION, S::IN_DELIVERY, S::DELIVERED, S::PAID];
        $rows = $paginator->getCollection()->map(function ($order) use ($criteria, $dates, $reserved, $valid) {
            $date = $dates->get($order->id);
            $local = $date ? Carbon::parse($date, config('app.timezone'))->setTimezone('Africa/Casablanca') : null;
            [$reason, $message] = match (true) {
                $order->type !== null && $order->type !== 'sale' => ['type_non_eligible', 'Commande de retour ou d’échange.'],
                !$local => ['historique_manquant', 'Aucune livraison datée enregistrée.'],
                $local->toDateString() < $criteria['date_debut'] || $local->toDateString() > $criteria['date_end'] => ['hors_periode', 'La première date retenue est hors de la période choisie.'],
                !in_array((int) $order->order_status_id, $valid, true) => ['statut_non_eligible', 'Statut actuel non éligible.'],
                isset($reserved[$order->id]) => ['deja_affectee', 'Déjà affectée à ' . $reserved[$order->id]['code']],
                default => ['eligible', 'Retenue dans le calcul.'],
            };
            return ['id' => $order->id, 'code' => $order->code, 'status' => (int) $order->order_status_id, 'status_title' => $order->status_title,
                'confirmed_at' => Carbon::parse($order->confirmed_at, config('app.timezone'))->setTimezone('Africa/Casablanca')->toIso8601String(),
                'eligible_at' => $local?->toIso8601String(), 'reason' => $reason, 'message' => $message,
                'payment_id' => $reserved[$order->id]['payment_id'] ?? null, 'amount' => $reason === 'eligible' ? (float) $criteria['rate'] : 0];
        });
        return ['data' => $rows->values()->all(), 'total' => $paginator->total(), 'current_page' => $paginator->currentPage(), 'per_page' => 20];
    }

    private function diagnostics(array $criteria, array $orders, array $excluded, array $byAgent, int $missing): array
    {
        $users = AccountUser::where('account_id', $this->ledger->accountId())->with('user')->get()->keyBy('id');
        $identity = fn ($id) => ['id' => (int) $id, 'user_id' => $users->get($id)?->user_id,
            'title' => $users->has($id) ? trim($users[$id]->user?->firstname . ' ' . $users[$id]->user?->lastname) : 'Compte historique #' . $id];
        $activity = DB::query()->fromSub($this->events(S::CONFIRMED), 'events')->where('account_user_id', $criteria['agent_id'])
            ->selectRaw('MIN(recorded_at) AS first_at, MAX(recorded_at) AS last_at')->first();
        $date = fn ($value) => $value ? Carbon::parse($value, config('app.timezone'))->setTimezone('Africa/Casablanca')->toIso8601String() : null;
        $reasons = [];
        if (!$orders) {
            if (!$activity->last_at) $reasons[] = 'Aucune confirmation enregistrée pour ce compte utilisateur.';
            elseif (empty($byAgent[$criteria['agent_id']]['period_count'])) $reasons[] = 'Aucune première ' . ($criteria['basis'] === 'delivered' ? 'livraison' : 'confirmation') . ' attribuée à ce compte dans la période choisie. Consultez ses commandes liées pour vérifier les dates et les historiques manquants.';
            if ($excluded) $reasons[] = 'Toutes les commandes de ce compte dans la période sont exclues. Le motif figure dans chaque ligne.';
        }
        $others = collect($byAgent)->reject(fn ($row) => $row['agent_id'] === (int) $criteria['agent_id'])
            ->sortByDesc('eligible_count')->map(fn ($row) => $row + ['agent' => $identity($row['agent_id']), 'selectable' => $users->has($row['agent_id'])])->values()->all();
        return ['agent' => $identity($criteria['agent_id']), 'first_confirmation_at' => $date($activity->first_at), 'last_confirmation_at' => $date($activity->last_at),
            'zero_reasons' => $reasons, 'exclusion_counts' => collect($excluded)->countBy('reason')->all(), 'other_agents' => $others,
            'missing_confirmation_count' => $missing];
    }

    public function create(array $data): Payment
    {
        return DB::transaction(function () use ($data) {
            // Serialise overlapping preparations for the same beneficiary.
            AccountUser::where('account_id', $this->ledger->accountId())->whereKey($data['agent_id'])->lockForUpdate()->firstOrFail();
            $existing = Payment::documents()->whereIn('account_user_id', $this->ledger->accountUserIds())
                ->where('batch_code', $data['reference'])->first();
            if ($existing) {
                $snapshot = self::snapshot($existing);
                if (!$snapshot || (int) $snapshot['agent'] !== (int) $data['agent_id'] || $snapshot['hash'] !== $data['preview_hash']
                    || $snapshot['basis'] !== $data['basis'] || $snapshot['from'] !== $data['date_debut'] || $snapshot['to'] !== $data['date_end']
                    || $snapshot['rate'] !== number_format((float) $data['rate'], 2, '.', '')) {
                    throw ValidationException::withMessages(['reference' => 'Cette référence appartient à un autre calcul.']);
                }
                return $existing;
            }

            $preview = $this->preview($data, true);
            if (!hash_equals($preview['preview_hash'], $data['preview_hash'])) {
                throw ValidationException::withMessages(['preview_hash' => 'Les commandes ont changé depuis l’aperçu. Recalculez avant de valider.']);
            }
            if (!$preview['count']) throw ValidationException::withMessages(['orders' => 'Aucune commande éligible non rémunérée sur cette période.']);

            $requestedClawbackIds = array_values(array_map('intval', $data['clawback_order_ids'] ?? []));
            $selectedClawbacks = [];
            if ($requestedClawbackIds !== []) {
                if (count($requestedClawbackIds) !== count(array_unique($requestedClawbackIds))) {
                    throw ValidationException::withMessages(['clawback_order_ids' => 'Doublon détecté dans les régularisations sélectionnées.']);
                }
                $availableClawbacks = collect($this->clawbacks((int) $data['agent_id'], true))->keyBy('order_id');
                foreach ($requestedClawbackIds as $cbOrderId) {
                    if (!$availableClawbacks->has($cbOrderId)) {
                        throw ValidationException::withMessages([
                            'clawback_order_ids' => "La commande #{$cbOrderId} n'est pas éligible à une régularisation (déjà régularisée ou statut invalide).",
                        ]);
                    }
                    $selectedClawbacks[] = $availableClawbacks->get($cbOrderId);
                }
            }

            $payment = $this->ledger->createDocument([
                'payment_type' => 'payroll', 'payee_type' => AccountUser::class, 'payee_id' => $data['agent_id'],
                'date_debut' => $data['date_debut'], 'date_end' => $data['date_end'], 'batch_code' => $data['reference'],
                'description' => 'Commission ' . ($data['basis'] === 'delivered' ? 'livraisons' : 'confirmations') . ' : ' . $preview['count'] . ' × ' . $preview['criteria']['rate'] . ' DH',
            ]);
            foreach ($preview['orders'] as $order) {
                $this->ledger->addLine($payment, [
                    'line_type' => 'commission', 'paymentable_type' => $order['source_type'], 'paymentable_id' => $order['source_id'],
                    'account_user_id' => $data['agent_id'],
                    'amount' => $preview['rate'], 'line_amount' => $preview['rate'],
                ]);
            }
            foreach ($selectedClawbacks as $cb) {
                $this->ledger->addLine($payment, [
                    'line_type' => 'deduction',
                    'paymentable_type' => Order::class,
                    'paymentable_id' => $cb['order_id'],
                    'account_user_id' => $data['agent_id'],
                    'amount' => $cb['amount'],
                    'line_amount' => -$cb['amount'],
                ]);
            }
            $payment = $this->ledger->calculate($payment->fresh());
            if ($this->ledger->totalAmount($payment->fresh()) <= 0) {
                throw ValidationException::withMessages([
                    'clawback_order_ids' => 'Le montant net après régularisation doit être strictement positif.',
                ]);
            }
            // Compact calculation snapshot fits the existing varchar(255).
            $this->ledger->appendAudit($payment, 'calculated', json_encode([
                'kind' => 'order_commission', 'agent' => (int) $data['agent_id'], 'basis' => $data['basis'],
                'rate' => $preview['criteria']['rate'], 'from' => $data['date_debut'], 'to' => $data['date_end'], 'hash' => $preview['preview_hash'],
            ], JSON_UNESCAPED_UNICODE));
            return $this->ledger->approve($payment->fresh());
        });
    }

    private function events(int $status, ?array $ids = null, ?array $period = null, bool $outerAccountScope = false)
    {
        $query = function (string $table, string $source) use ($status, $ids, $period, $outerAccountScope) {
            $history = DB::table($table . ' as h');
            if ($period === null && !$outerAccountScope) {
                $history->join('orders as scoped_order', 'scoped_order.id', '=', 'h.order_id')
                    ->where('scoped_order.account_id', $this->ledger->accountId())->whereNull('scoped_order.deleted_at');
            }
            $history
                ->where('h.order_status_id', $status)->whereNull('h.deleted_at')->whereNotNull('h.created_at')
                ->when($ids !== null, fn ($q) => $q->whereIn('h.order_id', $ids))
                ->when($period !== null, fn ($q) => $q->whereBetween('h.created_at', $period));
            // Period candidates are only IDs inside an account-scoped outer
            // orders query. Avoid a redundant account join here: MySQL otherwise
            // scans every order's history instead of using its status index.
            if ($period !== null) return $history->select('h.order_id');
            return $history->select('h.order_id', 'h.account_user_id', 'h.id as source_id', 'h.created_at as recorded_at')->selectRaw('? as source', [$source]);
        };
        return $query('order_comment', 'comment')->unionAll($query('account_user_order_status', 'status'));
    }

    /** Resolve all event-shaped commission lines to the order they remunerate. */
    public static function reservations(array $orderIds, int $accountId, ?int $exceptPaymentId = null, ?int $onlyPaymentId = null, ?int $exceptLineId = null): array
    {
        if (!$orderIds) return [];
        $rows = DB::table('paymentables as line')->join('payments as p', 'p.id', '=', 'line.payment_id')
            ->join('account_user as owner', 'owner.id', '=', 'p.account_user_id')
            ->leftJoin('account_user_order_status as s', fn (JoinClause $join) => $join->on('s.id', '=', 'line.paymentable_id')->where('line.paymentable_type', AccountUserOrderStatus::class))
            ->leftJoin('order_comment as c', fn (JoinClause $join) => $join->on('c.id', '=', 'line.paymentable_id')->where('line.paymentable_type', OrderComment::class))
            ->where('owner.account_id', $accountId)->whereNull('p.payment_id')
            ->where(fn ($q) => $q->whereNull('p.statut')->orWhere('p.statut', '!=', PaymentLedgerService::STATUS_CANCELLED))
            ->where(fn ($q) => $q->where('line.line_type', 'commission')->orWhereNull('line.line_type'))
            ->where(function ($q) use ($orderIds) {
                $q->where(fn ($q) => $q->where('line.paymentable_type', Order::class)->whereIn('line.paymentable_id', $orderIds))
                    ->orWhereIn('s.order_id', $orderIds)->orWhereIn('c.order_id', $orderIds);
            })
            ->when($exceptPaymentId !== null, fn ($q) => $q->where('p.id', '!=', $exceptPaymentId))
            ->when($onlyPaymentId !== null, fn ($q) => $q->where('p.id', $onlyPaymentId))
            ->when($exceptLineId !== null, fn ($q) => $q->where('line.id', '!=', $exceptLineId))
            ->select('p.id as payment_id', 'p.code')->selectRaw('COALESCE(s.order_id, c.order_id, line.paymentable_id) AS order_id')->get();
        return $rows->keyBy('order_id')->map(fn ($row) => ['payment_id' => (int) $row->payment_id, 'code' => $row->code])->all();
    }

    public static function sourceOrderId(?string $type, ?int $id): ?int
    {
        return match ($type) {
            Order::class => $id,
            OrderComment::class => DB::table('order_comment')->where('id', $id)->value('order_id'),
            AccountUserOrderStatus::class => DB::table('account_user_order_status')->where('id', $id)->value('order_id'),
            default => null,
        };
    }

    public static function snapshot(Payment $payment): ?array
    {
        $payment->loadMissing('auditEvents');
        foreach ($payment->auditEvents as $event) {
            $data = json_decode($event->description ?? '', true);
            if (is_array($data) && ($data['kind'] ?? null) === 'order_commission') return $data;
        }
        return null;
    }
}
