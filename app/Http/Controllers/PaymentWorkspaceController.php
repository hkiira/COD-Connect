<?php

namespace App\Http\Controllers;

use App\Services\NavBadgeService;

use App\Http\Controllers\DefaultCodeController;
use App\Models\{AccountCarrier, AccountCompensation, AccountUser, Carrier, Compensation, Compensationable, CompensationGoal, ComparisonOperator, Expense, ExpenseType, Payment, Paymentable, PaymentMethod, Supplier, Transaction};
use App\Services\OperationsOverviewService;
use App\Services\PaymentLedgerService;
use App\Services\OrderCommissionService;
use App\Services\AccessPermissionService;
use App\Support\DateRangeNormalizer;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Read model and atomic commands for the single payment workspace. No schema changes. */
class PaymentWorkspaceController extends Controller
{
    public function __construct(private readonly PaymentLedgerService $ledger) {}

    public function previewOrderCommission(Request $request, OrderCommissionService $commissions)
    {
        return response()->json(['statut' => 1, 'data' => $commissions->preview($this->commissionCriteria($request))]);
    }

    public function createOrderCommission(Request $request, OrderCommissionService $commissions)
    {
        $data = $this->commissionCriteria($request, true);
        return response()->json(['statut' => 1, 'data' => $this->ledger->format($commissions->create($data))]);
    }

    public function inspectOrderCommission(Request $request, OrderCommissionService $commissions)
    {
        $data = $this->commissionCriteria($request);
        $request->validate(['page' => 'nullable|integer|min:1']);
        return response()->json(['statut' => 1, 'data' => $commissions->inspect($data, (int) $request->input('page', 1))]);
    }

    private function commissionCriteria(Request $request, bool $creating = false): array
    {
        return $request->validate([
            'agent_id' => ['required', 'integer', Rule::in($this->ledger->accountUserIds())],
            'basis' => ['required', Rule::in(['delivered', 'confirmed'])],
            'date_debut' => 'required|date_format:Y-m-d',
            'date_end' => 'required|date_format:Y-m-d|after_or_equal:date_debut',
            'rate' => 'required|numeric|decimal:0,2|min:0.01|max:999999.99',
        ] + ($creating ? [
            'preview_hash' => 'required|string|regex:/^[a-f0-9]{64}$/',
            'reference' => 'required|string|max:100',
            'clawback_order_ids' => 'nullable|array',
            'clawback_order_ids.*' => 'integer|distinct',
        ] : []));
    }

    private function buildWorkspaceDocsQuery(Request $request, array $accountUsers): QueryBuilder
    {
        $placeholders = implode(',', array_fill(0, count($accountUsers), '?'));

        $paymentTotalsSub = DB::table('paymentables')
            ->selectRaw('payment_id, COALESCE(SUM(commission), 0) as total_amount')
            ->whereNotNull('payment_id')
            ->groupBy('payment_id');

        $paymentSettlementsSub = DB::table('payments')
            ->selectRaw('payment_id, COALESCE(SUM(settlement_amount), 0) as settled_amount')
            ->where('payment_type', 'settlement')
            ->where('statut', '!=', 0)
            ->whereNull('deleted_at')
            ->whereNotNull('payment_id')
            ->groupBy('payment_id');

        $paymentReversalsSub = DB::table('payments')
            ->selectRaw('payment_id, COALESCE(SUM(settlement_amount), 0) as reversed_amount')
            ->where('payment_type', 'audit')
            ->where('event_type', 'reversed')
            ->where('statut', '!=', 0)
            ->whereNull('deleted_at')
            ->whereNotNull('payment_id')
            ->groupBy('payment_id');

        $paymentLegacySub = DB::table('transactions')
            ->selectRaw("transaction_id as payment_id, COALESCE(SUM(CASE WHEN direction = 'in' THEN -amount ELSE amount END), 0) as legacy_paid")
            ->where('transaction_type', Payment::class)
            ->where('statut', 1)
            ->where(fn ($q) => $q->whereNull('category')->orWhere('category', '!=', 'legacy_duplicate'))
            ->whereNull('deleted_at')
            ->groupBy('transaction_id');

        $expensePaidSub = DB::table('transactions')
            ->selectRaw("transaction_id as expense_id, COALESCE(SUM(CASE WHEN direction = 'in' THEN -amount ELSE amount END), 0) as paid_amount")
            ->where('transaction_type', Expense::class)
            ->where('statut', 1)
            ->whereNull('deleted_at')
            ->groupBy('transaction_id');

        $paymentsArm = DB::table('payments as p')
            ->leftJoinSub($paymentTotalsSub, 'pt', 'pt.payment_id', '=', 'p.id')
            ->leftJoinSub($paymentSettlementsSub, 'ps', 'ps.payment_id', '=', 'p.id')
            ->leftJoinSub($paymentReversalsSub, 'pr', 'pr.payment_id', '=', 'p.id')
            ->leftJoinSub($paymentLegacySub, 'pl', 'pl.payment_id', '=', 'p.id')
            ->leftJoin('account_user as p_au', function ($join) {
                $join->on('p.payee_id', '=', 'p_au.id')
                    ->where('p.payee_type', '=', AccountUser::class);
            })
            ->leftJoin('users as p_u', 'p_au.user_id', '=', 'p_u.id')
            ->leftJoin('suppliers as p_s', function ($join) {
                $join->on('p.payee_id', '=', 'p_s.id')
                    ->where('p.payee_type', '=', Supplier::class);
            })
            ->leftJoin('account_carrier as p_ac', function ($join) {
                $join->on('p.payee_id', '=', 'p_ac.id')
                    ->where('p.payee_type', '=', AccountCarrier::class);
            })
            ->leftJoin('carriers as p_c', 'p_ac.carrier_id', '=', 'p_c.id')
            ->leftJoin('carriers as p_c2', function ($join) {
                $join->on('p.payee_id', '=', 'p_c2.id')
                    ->where('p.payee_type', '=', Carrier::class);
            })
            ->whereNull('p.payment_id')
            ->whereNull('p.deleted_at')
            ->where(fn ($q) => $q->whereNull('p.payment_type')->orWhereNotIn('p.payment_type', ['settlement', 'audit']))
            ->whereIn('p.account_user_id', $accountUsers)
            ->selectRaw("
                CONVERT('payment' USING utf8mb4) COLLATE utf8mb4_unicode_ci as source,
                p.id as raw_id,
                p.id as doc_id,
                CONVERT(COALESCE(p.code, '') USING utf8mb4) COLLATE utf8mb4_unicode_ci as code,
                CONVERT(COALESCE(p.description, '') USING utf8mb4) COLLATE utf8mb4_unicode_ci as description,
                CONVERT(COALESCE(NULLIF(p.payment_type, ''), 'legacy') USING utf8mb4) COLLATE utf8mb4_unicode_ci as payment_type,
                CONVERT(CASE
                    WHEN p.payee_type = ? THEN CONCAT_WS(' ', p_au.id, p.payee_type, p_u.firstname, p_u.lastname)
                    WHEN p.payee_type = ? THEN CONCAT_WS(' ', p_s.id, p.payee_type, p_s.title)
                    WHEN p.payee_type = ? THEN CONCAT_WS(' ', p_ac.id, p.payee_type, p_c.title)
                    WHEN p.payee_type = ? THEN CONCAT_WS(' ', p_c2.id, p.payee_type, p_c2.title)
                    ELSE ''
                END USING utf8mb4) COLLATE utf8mb4_unicode_ci as payee_text,
                ROUND(COALESCE(pt.total_amount, 0), 2) as total_amount,
                ROUND(COALESCE(ps.settled_amount, 0) + COALESCE(pr.reversed_amount, 0) + COALESCE(pl.legacy_paid, 0), 2) as paid_amount,
                ROUND(ROUND(COALESCE(pt.total_amount, 0), 2) - ROUND(COALESCE(ps.settled_amount, 0) + COALESCE(pr.reversed_amount, 0) + COALESCE(pl.legacy_paid, 0), 2), 2) as remaining_amount,
                CASE
                    WHEN p.statut = 4 THEN 4
                    WHEN ROUND(COALESCE(ps.settled_amount, 0) + COALESCE(pr.reversed_amount, 0) + COALESCE(pl.legacy_paid, 0), 2) > 0 THEN
                        CASE WHEN ROUND(COALESCE(ps.settled_amount, 0) + COALESCE(pr.reversed_amount, 0) + COALESCE(pl.legacy_paid, 0), 2) >= ROUND(COALESCE(pt.total_amount, 0), 2) THEN 2 ELSE 3 END
                    ELSE p.statut
                END as statut,
                p.date_debut as date_debut,
                p.date_end as date_end,
                p.created_at as created_at
            ", [AccountUser::class, Supplier::class, AccountCarrier::class, Carrier::class]);

        // Historical charges that never had a root payment document.
        $expensesArm = DB::table('expenses as e')
            ->leftJoinSub($expensePaidSub, 'ep', 'ep.expense_id', '=', 'e.id')
            ->leftJoin('expense_types as et', 'e.expense_type_id', '=', 'et.id')
            ->whereIn('e.account_user_id', $accountUsers)
            ->whereNull('e.deleted_at')
            ->whereRaw(
                "NOT EXISTS (
                    SELECT 1 FROM paymentables pe
                    WHERE pe.account_user_id IN ({$placeholders})
                      AND pe.paymentable_type = ?
                      AND pe.paymentable_id = e.id
                      AND pe.payment_id IS NOT NULL
                      AND pe.deleted_at IS NULL
                )",
                array_merge($accountUsers, [Expense::class])
            )
            ->selectRaw("
                CONVERT('expense' USING utf8mb4) COLLATE utf8mb4_unicode_ci as source,
                e.id as raw_id,
                -e.id as doc_id,
                CONVERT(COALESCE(e.code, '') USING utf8mb4) COLLATE utf8mb4_unicode_ci as code,
                CONVERT(COALESCE(e.description, '') USING utf8mb4) COLLATE utf8mb4_unicode_ci as description,
                CONVERT('expense' USING utf8mb4) COLLATE utf8mb4_unicode_ci as payment_type,
                CONVERT(CONCAT_WS(' ', e.id, COALESCE(NULLIF(et.title, ''), 'Charge')) USING utf8mb4) COLLATE utf8mb4_unicode_ci as payee_text,
                ROUND(COALESCE(e.amount, 0), 2) as total_amount,
                ROUND(COALESCE(ep.paid_amount, 0), 2) as paid_amount,
                ROUND(COALESCE(e.amount, 0) - COALESCE(ep.paid_amount, 0), 2) as remaining_amount,
                CASE
                    WHEN COALESCE(ep.paid_amount, 0) >= COALESCE(e.amount, 0) THEN 2
                    WHEN COALESCE(ep.paid_amount, 0) > 0 THEN 3
                    ELSE 1
                END as statut,
                e.date as date_debut,
                e.date as date_end,
                e.created_at as created_at
            ");

        $unionQuery = $paymentsArm->unionAll($expensesArm);
        $docsQuery = DB::query()->fromSub($unionQuery, 'docs');

        [$rangeStart, $rangeEnd] = DateRangeNormalizer::normalize(
            $request->input('start_date'),
            $request->input('end_date'),
        );
        if ($rangeStart) {
            $docsQuery->whereRaw('COALESCE(date_end, date_debut, DATE(created_at)) >= ?', [$rangeStart->toDateString()]);
        }
        if ($rangeEnd) {
            $docsQuery->whereRaw('COALESCE(date_debut, date_end, DATE(created_at)) <= ?', [$rangeEnd->toDateString()]);
        }

        return $docsQuery;
    }

    public function export(Request $request): StreamedResponse
    {
        $accountUsers = $this->ledger->accountUserIds();
        $filename = 'payments-workspace-' . now()->format('Y-m-d-His') . '.csv';

        return response()->streamDownload(function () use ($request, $accountUsers) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'Source',
                'Code',
                'Type',
                'Payee',
                'Description',
                'Date Start',
                'Date End',
                'Total',
                'Paid',
                'Remaining',
                'Status',
                'Created At',
            ]);

            if ($accountUsers === []) {
                fclose($out);
                return;
            }

            $statusLabels = [
                PaymentLedgerService::STATUS_DRAFT => 'Draft',
                PaymentLedgerService::STATUS_APPROVED => 'Pending',
                PaymentLedgerService::STATUS_PAID => 'Paid',
                PaymentLedgerService::STATUS_PARTIAL => 'Partial',
                PaymentLedgerService::STATUS_CANCELLED => 'Cancelled',
            ];

            $filteredQuery = $this->buildWorkspaceDocsQuery($request, $accountUsers);
            if ($request->filled('payment_type')) {
                $filteredQuery->where('payment_type', (string) $request->input('payment_type'));
            }
            if ($request->filled('statut')) {
                $filteredQuery->where('statut', (int) $request->input('statut'));
            }
            if ($request->filled('search')) {
                $term = '%' . mb_strtolower((string) $request->input('search')) . '%';
                $filteredQuery->whereRaw(
                    "LOWER(CONCAT_WS(' ', code, description, payee_text)) LIKE ?",
                    [$term]
                );
            }

            $chunkSize = 500;
            $page = 1;
            while (true) {
                $rows = (clone $filteredQuery)
                    ->orderByDesc('created_at')
                    ->orderByDesc('doc_id')
                    ->forPage($page, $chunkSize)
                    ->get();

                if ($rows->isEmpty()) {
                    break;
                }

                foreach ($rows as $row) {
                    $statusLabel = $statusLabels[(int) $row->statut] ?? (string) $row->statut;
                    fputcsv($out, [
                        OperationsOverviewService::csvCell($row->source),
                        OperationsOverviewService::csvCell($row->code),
                        OperationsOverviewService::csvCell($row->payment_type),
                        OperationsOverviewService::csvCell($row->payee_text),
                        OperationsOverviewService::csvCell($row->description),
                        OperationsOverviewService::csvCell($row->date_debut),
                        OperationsOverviewService::csvCell($row->date_end),
                        OperationsOverviewService::csvCell(number_format((float) $row->total_amount, 2, '.', '')),
                        OperationsOverviewService::csvCell(number_format((float) $row->paid_amount, 2, '.', '')),
                        OperationsOverviewService::csvCell(number_format((float) $row->remaining_amount, 2, '.', '')),
                        OperationsOverviewService::csvCell($statusLabel),
                        OperationsOverviewService::csvCell($row->created_at),
                    ]);
                }

                if ($rows->count() < $chunkSize) {
                    break;
                }
                $page++;
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function buildWorkspaceMeta(array $accountUsers): array
    {
        $options = [
            'users' => $accountUsers === [] ? [] : AccountUser::with('user')->whereIn('id', $accountUsers)->get()->map(fn ($u) => ['id' => $u->id, 'title' => trim($u->user?->firstname . ' ' . $u->user?->lastname)]),
            'suppliers' => Supplier::where('account_id', $this->ledger->accountId())->get(['id', 'title']),
            'carriers' => AccountCarrier::where('account_id', $this->ledger->accountId())->with('carrier')->get()->map(fn ($c) => ['id' => $c->id, 'title' => $c->carrier?->title]),
            'payment_methods' => PaymentMethod::get(['id', 'title']),
            'expense_types' => $accountUsers === [] ? [] : ExpenseType::whereIn('account_user_id', $accountUsers)->get(['id', 'title']),
            'compensations' => Compensation::with('compensationType')->get()->map(fn ($c) => ['id' => $c->id, 'title' => $c->title, 'code' => $c->code, 'type' => $c->compensationType?->code]),
            'goals' => CompensationGoal::get(['id', 'title']),
            'operators' => ComparisonOperator::get(['id', 'title', 'symbol']),
        ];

        if ($accountUsers === []) {
            return [
                'options' => $options,
                'rules' => [],
                'unallocated_lines' => [],
            ];
        }

        $rules = AccountCompensation::whereIn('account_user_id', $accountUsers)
            ->with(['compensation.compensationType', 'compensationable.comparisonOperator'])
            ->latest('id')
            ->get();

        $unallocatedLines = Paymentable::whereIn('account_user_id', $accountUsers)
            ->whereNull('payment_id')
            ->whereNull('deleted_at')
            ->with('compensationable.accountCompensation')
            ->get()
            ->map(fn ($line) => [
                'id' => $line->id,
                'account_user_id' => $line->account_user_id,
                'line_type' => $line->line_type ?: 'commission',
                'amount' => (float) $line->commission,
                'created_at' => $line->created_at?->toISOString(),
                'title' => $line->compensationable?->accountCompensation?->title ?? class_basename($line->paymentable_type) . ' #' . $line->paymentable_id,
            ]);

        return [
            'options' => $options,
            'rules' => $rules->map(fn ($r) => $this->formatRule($r)),
            'unallocated_lines' => $unallocatedLines,
        ];
    }

    public function meta(Request $request)
    {
        $accountUsers = $this->ledger->accountUserIds();

        return response()->json([
            'statut' => 1,
            'data' => $this->buildWorkspaceMeta($accountUsers),
        ]);
    }

    public function index(Request $request)
    {
        $accountUsers = $this->ledger->accountUserIds();
        $perPage = min(100, max(1, (int) $request->input('per_page', 20)));
        $page = max(1, (int) $request->input('page', 1));
        $today = now()->toDateString();
        $includeMeta = !$request->has('include_meta') || $request->boolean('include_meta');

        if ($accountUsers === []) {
            $payload = [
                'summary' => [
                    'remaining' => 0.0,
                    'paid' => 0.0,
                    'draft_count' => 0,
                    'pending_count' => 0,
                    'overdue_count' => 0,
                    'counts' => (object) [],
                ],
                'payments' => ['data' => [], 'total' => 0, 'per_page' => $perPage, 'current_page' => $page],
            ];
            if ($includeMeta) {
                $payload = array_merge($payload, $this->buildWorkspaceMeta($accountUsers));
            }
            return response()->json(['statut' => 1, 'data' => $payload]);
        }

        $docsQuery = $this->buildWorkspaceDocsQuery($request, $accountUsers);

        $summaryRow = (clone $docsQuery)->selectRaw("
            COALESCE(SUM(CASE WHEN statut NOT IN (2, 4) AND remaining_amount > 0 THEN remaining_amount ELSE 0 END), 0) as remaining,
            COALESCE(SUM(paid_amount), 0) as paid,
            COALESCE(SUM(CASE WHEN statut = 0 THEN 1 ELSE 0 END), 0) as draft_count,
            COALESCE(SUM(CASE WHEN statut IN (1, 3) AND remaining_amount > 0 THEN 1 ELSE 0 END), 0) as pending_count,
            COALESCE(SUM(CASE WHEN statut NOT IN (2, 4) AND remaining_amount > 0 AND date_end < ? THEN 1 ELSE 0 END), 0) as overdue_count
        ", [$today])->first();

        $typeCounts = (clone $docsQuery)
            ->selectRaw('payment_type, COUNT(*) as cnt')
            ->groupBy('payment_type')
            ->pluck('cnt', 'payment_type')
            ->map(fn ($cnt) => (int) $cnt);

        $filteredQuery = clone $docsQuery;
        if ($request->filled('payment_type')) {
            $filteredQuery->where('payment_type', (string) $request->input('payment_type'));
        }
        if ($request->filled('statut')) {
            $filteredQuery->where('statut', (int) $request->input('statut'));
        }
        if ($request->filled('search')) {
            $term = '%' . mb_strtolower((string) $request->input('search')) . '%';
            $filteredQuery->whereRaw(
                "LOWER(CONCAT_WS(' ', code, description, payee_text)) LIKE ?",
                [$term]
            );
        }

        $total = (clone $filteredQuery)->count();
        $pageRefs = $filteredQuery
            ->orderByDesc('created_at')
            ->orderByDesc('doc_id')
            ->forPage($page, $perPage)
            ->get(['source', 'raw_id']);

        $paymentIds = $pageRefs->where('source', 'payment')->pluck('raw_id')->map(fn ($id) => (int) $id)->all();
        $expenseIds = $pageRefs->where('source', 'expense')->pluck('raw_id')->map(fn ($id) => (int) $id)->all();

        $paymentsById = $paymentIds === []
            ? collect()
            : Payment::whereIn('id', $paymentIds)
                ->with(['payee', 'paymentables.paymentable', 'paymentables.compensationable.accountCompensation.compensation.compensationType', 'settlements.paymentMethod', 'auditEvents', 'ledgerTransactions'])
                ->get()
                ->keyBy('id');

        $expensesById = $expenseIds === []
            ? collect()
            : Expense::whereIn('id', $expenseIds)
                ->with(['expenseType', 'transactions'])
                ->get()
                ->keyBy('id');

        $pageRows = $pageRefs->map(function ($ref) use ($paymentsById, $expensesById) {
            if ($ref->source === 'payment') {
                $payment = $paymentsById->get((int) $ref->raw_id);
                return $payment ? $this->ledger->format($payment) : null;
            }
            $expense = $expensesById->get((int) $ref->raw_id);
            return $expense ? $this->formatHistoricalExpense($expense) : null;
        })->filter()->values();

        $payload = [
            'summary' => [
                'remaining' => round((float) ($summaryRow->remaining ?? 0), 2),
                'paid' => round((float) ($summaryRow->paid ?? 0), 2),
                'draft_count' => (int) ($summaryRow->draft_count ?? 0),
                'pending_count' => (int) ($summaryRow->pending_count ?? 0),
                'overdue_count' => (int) ($summaryRow->overdue_count ?? 0),
                'counts' => $typeCounts,
            ],
            'payments' => ['data' => $pageRows, 'total' => $total, 'per_page' => $perPage, 'current_page' => $page],
        ];

        if ($includeMeta) {
            $payload = array_merge($payload, $this->buildWorkspaceMeta($accountUsers));
        }

        return response()->json(['statut' => 1, 'data' => $payload]);
    }

    public function linkHistoricalExpense(Request $request, int $id)
    {
        if ($id <= 0) {
            return response()->json(['statut' => 0, 'message' => 'Expense not found.'], 404);
        }

        return DB::transaction(function () use ($id) {
            $expense = Expense::whereIn('account_user_id', $this->ledger->accountUserIds('expenses'))
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->find($id);

            if (!$expense) {
                return response()->json(['statut' => 0, 'message' => 'Expense not found.'], 404);
            }

            $existingLink = Paymentable::where('paymentable_type', Expense::class)
                ->where('paymentable_id', $expense->id)
                ->whereNotNull('payment_id')
                ->whereNull('deleted_at')
                ->whereHas('payment', fn ($q) => $q->whereNull('payment_id')->whereNull('deleted_at'))
                ->orderByDesc('id')
                ->first();

            if ($existingLink) {
                $existingRoot = Payment::whereNull('payment_id')
                    ->whereNull('deleted_at')
                    ->find($existingLink->payment_id);
                if ($existingRoot) {
                    return response()->json([
                        'statut' => 1,
                        'data' => $this->ledger->format($existingRoot),
                    ]);
                }
            }

            $legacyPaid = round((float) DB::table('transactions')
                ->where('transaction_type', Expense::class)
                ->where('transaction_id', $expense->id)
                ->where('statut', 1)
                ->whereNull('deleted_at')
                ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'in' THEN -amount ELSE amount END), 0) as paid")
                ->value('paid'), 2);

            $expenseAmount = round((float) $expense->amount, 2);
            $payment = Payment::create([
                'code' => DefaultCodeController::getAccountCode('Payment', $this->ledger->accountId()),
                'description' => $expense->description ?: "Expense {$expense->code}",
                'payment_id' => null,
                'date_debut' => $expense->date,
                'date_end' => $expense->date,
                'payment_method_id' => null,
                'account_user_id' => (int) $expense->account_user_id,
                'statut' => PaymentLedgerService::STATUS_APPROVED,
                'payment_type' => 'expense',
                'payee_type' => null,
                'payee_id' => null,
                'batch_code' => null,
                'event_type' => 'created',
            ]);

            Paymentable::create([
                'account_user_id' => (int) $expense->account_user_id,
                'paymentable_id' => $expense->id,
                'paymentable_type' => Expense::class,
                'payment_id' => $payment->id,
                'amount' => $expenseAmount,
                'commission' => $expenseAmount,
                'statut' => 1,
                'line_type' => 'expense',
            ]);

            if ($legacyPaid > 0 && $expenseAmount > 0) {
                $carryOverAmount = round(min($legacyPaid, $expenseAmount), 2);
                Payment::create([
                    'code' => $payment->code . '-LEG-' . $expense->id,
                    'description' => "Historical carry-over settlement for expense {$expense->code}",
                    'payment_id' => $payment->id,
                    'date_debut' => $expense->date,
                    'date_end' => $expense->date,
                    'payment_method_id' => null,
                    'account_user_id' => (int) $expense->account_user_id,
                    'statut' => PaymentLedgerService::STATUS_APPROVED,
                    'payment_type' => 'settlement',
                    'payee_type' => null,
                    'payee_id' => null,
                    'batch_code' => null,
                    'settlement_amount' => $carryOverAmount,
                    'settlement_reference' => 'LEGACY-EXPENSE-' . $expense->id,
                    'event_type' => 'settled',
                ]);

                $payment->update([
                    'statut' => $legacyPaid >= $expenseAmount
                        ? PaymentLedgerService::STATUS_PAID
                        : PaymentLedgerService::STATUS_PARTIAL,
                    'event_type' => 'settled',
                ]);

                $this->ledger->appendAudit(
                    $payment,
                    'linked',
                    "Linked historical expense {$expense->code} with carry-over settlement of {$carryOverAmount}."
                );
            } else {
                $this->ledger->appendAudit(
                    $payment,
                    'linked',
                    "Linked historical expense {$expense->code} to payment workspace."
                );
            }

            NavBadgeService::forget($this->ledger->accountId(), 'pending_payments');
            return response()->json([
                'statut' => 1,
                'data' => $this->ledger->format($payment->fresh()),
            ]);
        });
    }

    private function formatHistoricalExpense(Expense $expense): array
    {
        $paid = (float) $expense->transactions->where('statut', 1)->sum(fn ($t) => $t->direction === 'in' ? -(float) $t->amount : (float) $t->amount);
        return [
            'id' => -$expense->id, 'code' => $expense->code, 'description' => $expense->description, 'payment_type' => 'expense',
            'statut' => $paid >= (float) $expense->amount ? 2 : ($paid > 0 ? 3 : 1),
            'payee' => ['id' => $expense->id, 'title' => $expense->expenseType?->title ?: 'Charge'],
            'date_debut' => $expense->date, 'date_end' => $expense->date, 'created_at' => $expense->created_at?->toISOString(),
            'total_amount' => (float) $expense->amount, 'paid_amount' => $paid, 'remaining_amount' => round((float) $expense->amount - $paid, 2),
            'payment_method_id' => null, 'batch_code' => null, 'read_only' => true,
            'paymentables' => [['id' => $expense->id, 'line_type' => 'expense', 'line_amount' => (float) $expense->amount, 'amount' => (float) $expense->amount]],
            'settlements' => [], 'history' => $expense->transactions->map(fn ($t) => [
                'id' => $t->id, 'description' => $t->code . ' · ' . $t->amount . ' DH', 'created_at' => $t->created_at?->toISOString(),
            ])->values()->all(),
        ];
    }

    public function prepare(Request $request)
    {
        $data = $request->validate([
            'user_ids' => 'required|array|min:1|max:100', 'user_ids.*' => ['required', 'integer', Rule::in($this->ledger->accountUserIds())],
            'date_debut' => 'required|date', 'date_end' => 'required|date|after_or_equal:date_debut',
            'batch_code' => 'required|string|max:100', 'include_salary' => 'required|boolean', 'include_commissions' => 'required|boolean',
            'bonus' => 'nullable|numeric|min:0', 'deduction' => 'nullable|numeric|min:0', 'salary_amount' => 'nullable|numeric|min:0',
        ]);
        return DB::transaction(function () use ($data) {
            $results = [];
            foreach (array_unique($data['user_ids']) as $userId) {
                $existing = Payment::documents()->whereIn('account_user_id', $this->ledger->accountUserIds())
                    ->where('batch_code', $data['batch_code'])->where('payee_type', AccountUser::class)->where('payee_id', $userId)->first();
                if ($existing) {
                    $results[] = $this->ledger->format($existing);
                    continue;
                }
                $payment = $this->ledger->createDocument([
                    'payment_type' => 'payroll', 'payee_type' => AccountUser::class, 'payee_id' => $userId,
                    'date_debut' => $data['date_debut'], 'date_end' => $data['date_end'], 'batch_code' => $data['batch_code'],
                    'description' => 'Paie ' . $data['date_debut'] . ' → ' . $data['date_end'],
                ]);
                if ($data['include_salary']) $this->ledger->ensureSalaryLine($payment, (int) $userId, isset($data['salary_amount']) ? (float) $data['salary_amount'] : null);
                if ($data['include_commissions']) {
                    [$rangeStart, $rangeEnd] = DateRangeNormalizer::normalize(
                        $data['date_debut'],
                        $data['date_end'],
                        'date_debut',
                        'date_end',
                    );
                    $appTz = config('app.timezone');
                    $ids = Paymentable::where('account_user_id', $userId)->whereNull('payment_id')->whereNull('deleted_at')
                        ->where('created_at', '>=', $rangeStart->setTimezone($appTz)->toDateTimeString())
                        ->where('created_at', '<=', $rangeEnd->setTimezone($appTz)->toDateTimeString())
                        ->where(fn ($q) => $q->where('line_type', 'commission')->orWhereNull('line_type'))->lockForUpdate()->pluck('id')->all();
                    $this->ledger->attachLines($payment, $ids);
                }
                foreach (['bonus', 'deduction'] as $type) {
                    if (($data[$type] ?? 0) > 0) $this->ledger->addLine($payment, ['line_type' => $type, 'line_amount' => $data[$type]]);
                }
                $payment = $this->ledger->calculate($payment->fresh());
                $results[] = $this->ledger->format($payment);
            }
            NavBadgeService::forget($this->ledger->accountId(), 'pending_payments');
            return response()->json(['statut' => 1, 'data' => $results]);
        });
    }

    public function bulk(Request $request)
    {
        $data = $request->validate([
            'action' => 'required|in:approve,settle', 'payment_ids' => 'required|array|min:1|max:100', 'payment_ids.*' => 'required|integer|distinct',
            'payment_method_id' => 'required_if:action,settle|nullable|exists:payment_methods,id',
            'reference' => 'required_if:action,settle|nullable|string|max:100',
        ]);
        $this->requirePermission($data['action'] === 'approve' ? 'payments.approve' : 'payments.settle');
        return DB::transaction(function () use ($data) {
            $result = [];
            sort($data['payment_ids']);
            foreach ($data['payment_ids'] as $id) {
                $payment = $this->ledger->findDocument($id, true);
                $payment = $data['action'] === 'approve' ? $this->ledger->approve($payment) : $this->ledger->settle($payment, [
                    'payment_method_id' => $data['payment_method_id'], 'settlement_reference' => $data['reference'] . ':' . $id,
                ]);
                $result[] = $this->ledger->format($payment);
            }
            NavBadgeService::forget($this->ledger->accountId(), 'pending_payments');
            return response()->json(['statut' => 1, 'data' => $result]);
        });
    }

    public function addLine(Request $request, int $id)
    {
        $data = $request->validate(['line_type' => 'required|in:bonus,deduction,adjustment,commission,salary', 'line_amount' => 'required|numeric', 'line_ids' => 'nullable|array']);
        return DB::transaction(function () use ($data, $id) {
            $payment = $this->ledger->findDocument($id, true);
            $this->ledger->addLine($payment, $data);
            $payment = $this->ledger->calculate($payment->fresh());
            $this->ledger->appendAudit($payment, 'updated', 'Ligne ' . $data['line_type'] . ' ajoutée : ' . $data['line_amount']);
            NavBadgeService::forget($this->ledger->accountId(), 'pending_payments');
            return response()->json(['statut' => 1, 'data' => $this->ledger->format($payment)]);
        });
    }

    public function saveRule(Request $request, ?int $id = null)
    {
        $data = $request->validate([
            'title' => 'required|string|max:200', 'compensation_id' => 'required|exists:compensations,id', 'amount' => 'required|numeric|min:0',
            'commission' => 'nullable|numeric|min:0', 'statut' => 'required|integer|in:0,1', 'effective_date' => 'required|date',
            'compensation_goal_id' => 'nullable|exists:compensation_goals,id', 'comparison_operator_id' => 'nullable|exists:comparison_operators,id',
            'user_ids' => 'nullable|array', 'user_ids.*' => ['integer', Rule::in($this->ledger->accountUserIds())],
            'preserve_defaults' => 'nullable|boolean',
        ]);
        return DB::transaction(function () use ($data, $id) {
            if ($id) {
                $rule = AccountCompensation::whereIn('account_user_id', $this->ledger->accountUserIds())->lockForUpdate()->findOrFail($id);
                // Preserve source targeting and historical calculations when changing the default.
                $rule->update(['title' => $data['title'], 'statut' => $data['statut'], 'compensation_goal_id' => $data['compensation_goal_id'] ?? $rule->compensation_goal_id]);
                if (empty($data['preserve_defaults'])) $rule->compensationable()->whereNull('compensationable_type')->where('statut', 1)->update(['statut' => 0]);
            } else {
                $rule = AccountCompensation::create([
                    'title' => $data['title'], 'statut' => $data['statut'], 'compensation_id' => $data['compensation_id'],
                    'compensation_goal_id' => $data['compensation_goal_id'] ?? null, 'account_user_id' => $this->ledger->actor()->id,
                    'code' => 'RULE-' . strtoupper(bin2hex(random_bytes(5))),
                ]);
            }
            if (empty($data['preserve_defaults']) || !$id) Compensationable::create([
                'account_compensation_id' => $rule->id, 'account_user_id' => $this->ledger->actor()->id,
                'amount' => $data['amount'], 'commission' => $data['commission'] ?? 0, 'effective_date' => $data['effective_date'],
                'start_date' => $data['effective_date'], 'statut' => $data['statut'], 'comparison_operator_id' => $data['comparison_operator_id'] ?? null,
            ]);
            if (array_key_exists('user_ids', $data)) {
                $rule->compensationable()->where('compensationable_type', AccountUser::class)->where('statut', 1)->update(['statut' => 0]);
                foreach ($data['user_ids'] as $userId) Compensationable::create([
                    'account_compensation_id' => $rule->id, 'account_user_id' => $this->ledger->actor()->id,
                    'compensationable_type' => AccountUser::class, 'compensationable_id' => $userId,
                    'amount' => $data['amount'], 'commission' => $data['commission'] ?? 0,
                    'effective_date' => $data['effective_date'], 'statut' => $data['statut'],
                ]);
            }
            return response()->json(['statut' => 1, 'data' => $this->formatRule($rule->fresh(['compensation.compensationType', 'compensationable.comparisonOperator']))]);
        });
    }

    private function formatRule(AccountCompensation $rule): array
    {
        $defaults = $rule->compensationable->whereNull('compensationable_type')->where('statut', 1)->values();
        if ($defaults->isEmpty()) $defaults = $rule->compensationable->whereNull('compensationable_type')->sortByDesc('id')->take(1)->values();
        return [
            'id' => $rule->id, 'code' => $rule->code, 'title' => $rule->title, 'statut' => (int) $rule->statut,
            'compensation_id' => $rule->compensation_id, 'compensation_title' => $rule->compensation?->title,
            'type' => $rule->compensation?->compensationType?->code, 'compensation_goal_id' => $rule->compensation_goal_id,
            'defaults' => $defaults->map(fn ($d) => ['amount' => (float) $d->amount, 'commission' => (float) $d->commission, 'effective_date' => $d->effective_date, 'comparison_operator_id' => $d->comparison_operator_id, 'operator' => $d->comparisonOperator?->symbol]),
            'user_ids' => $rule->compensationable->where('compensationable_type', AccountUser::class)->where('statut', 1)->pluck('compensationable_id')->values(),
        ];
    }

    private function requirePermission(string $permission): void
    {
        abort_unless(
            app(AccessPermissionService::class)->can($this->ledger->actor(), $permission),
            403,
            'You do not have permission to perform this payment action.'
        );
    }
}
