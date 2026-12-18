<?php

namespace App\Http\Controllers;

use App\Models\{AccountCarrier, AccountCompensation, AccountUser, Compensation, Compensationable, CompensationGoal, ComparisonOperator, Expense, ExpenseType, Payment, Paymentable, PaymentMethod, Supplier};
use App\Services\PaymentLedgerService;
use App\Services\OrderCommissionService;
use App\Services\AccessPermissionService;
use App\Support\DateRangeNormalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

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
        ] : []));
    }

    public function index(Request $request)
    {
        $accountUsers = $this->ledger->accountUserIds();
        $documents = Payment::documents()->whereIn('account_user_id', $accountUsers)
            ->with(['payee', 'paymentables.paymentable', 'paymentables.compensationable.accountCompensation.compensation.compensationType', 'settlements.paymentMethod', 'auditEvents', 'ledgerTransactions'])
            ->latest('id')->get()->map(fn ($payment) => $this->ledger->format($payment));
        // Display historical charges even when they never had a payment root.
        $linkedExpenses = Paymentable::whereIn('account_user_id', $accountUsers)->where('paymentable_type', Expense::class)
            ->whereNotNull('payment_id')->whereNull('deleted_at')->pluck('paymentable_id');
        $historicalExpenses = Expense::whereIn('account_user_id', $accountUsers)->whereNotIn('id', $linkedExpenses)
            ->with(['expenseType', 'transactions'])->get()->map(function ($expense) {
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
            });
        $documents = $documents->concat($historicalExpenses)->sortByDesc('created_at')->values();
        [$rangeStart, $rangeEnd] = DateRangeNormalizer::normalize(
            $request->input('start_date'),
            $request->input('end_date'),
        );
        $documents = $documents->filter(function ($row) use ($rangeStart, $rangeEnd) {
            if (! $rangeStart && ! $rangeEnd) return true;
            [$rowStart, $rowEnd] = DateRangeNormalizer::normalize(
                $row['date_debut'] ?? $row['date_end'] ?? $row['created_at'] ?? null,
                $row['date_end'] ?? $row['date_debut'] ?? $row['created_at'] ?? null,
                'date_debut',
                'date_end',
            );
            if ($rangeStart && $rowEnd && $rowEnd->lt($rangeStart)) return false;
            if ($rangeEnd && $rowStart && $rowStart->gt($rangeEnd)) return false;
            return true;
        })->values();
        $filtered = $documents->filter(function ($row) use ($request) {
            if ($request->filled('payment_type') && $row['payment_type'] !== $request->input('payment_type')) return false;
            if ($request->filled('statut') && (string) $row['statut'] !== (string) $request->input('statut')) return false;
            if ($request->filled('search')) {
                $haystack = $row['code'] . ' ' . $row['description'] . ' ' . implode(' ', array_values($row['payee'] ?? []));
                if (!str_contains(mb_strtolower($haystack), mb_strtolower($request->input('search')))) return false;
            }
            return true;
        })->values();
        $open = $documents->whereNotIn('statut', [2, 4])->where('remaining_amount', '>', 0);
        $rules = AccountCompensation::whereIn('account_user_id', $accountUsers)
            ->with(['compensation.compensationType', 'compensationable.comparisonOperator'])->latest('id')->get();
        $perPage = min(100, max(1, (int) $request->input('per_page', 20)));
        $page = max(1, (int) $request->input('page', 1));

        return response()->json(['statut' => 1, 'data' => [
            'summary' => [
                'remaining' => round($open->sum('remaining_amount'), 2),
                'paid' => round($documents->sum('paid_amount'), 2),
                'draft_count' => $documents->where('statut', 0)->count(),
                'pending_count' => $open->whereIn('statut', [1, 3])->count(),
                'overdue_count' => $open->filter(fn ($row) => $row['date_end'] < now()->toDateString())->count(),
                'counts' => $documents->groupBy('payment_type')->map->count(),
            ],
            'payments' => ['data' => $filtered->forPage($page, $perPage)->values(), 'total' => $filtered->count(), 'per_page' => $perPage, 'current_page' => $page],
            'options' => [
                'users' => AccountUser::with('user')->whereIn('id', $accountUsers)->get()->map(fn ($u) => ['id' => $u->id, 'title' => trim($u->user?->firstname . ' ' . $u->user?->lastname)]),
                'suppliers' => Supplier::where('account_id', $this->ledger->accountId())->get(['id', 'title']),
                'carriers' => AccountCarrier::where('account_id', $this->ledger->accountId())->with('carrier')->get()->map(fn ($c) => ['id' => $c->id, 'title' => $c->carrier?->title]),
                'payment_methods' => PaymentMethod::get(['id', 'title']),
                'expense_types' => ExpenseType::whereIn('account_user_id', $accountUsers)->get(['id', 'title']),
                'compensations' => Compensation::with('compensationType')->get()->map(fn ($c) => ['id' => $c->id, 'title' => $c->title, 'code' => $c->code, 'type' => $c->compensationType?->code]),
                'goals' => CompensationGoal::get(['id', 'title']),
                'operators' => ComparisonOperator::get(['id', 'title', 'symbol']),
            ],
            'rules' => $rules->map(fn ($r) => $this->formatRule($r)),
            'unallocated_lines' => Paymentable::whereIn('account_user_id', $accountUsers)->whereNull('payment_id')
                ->whereNull('deleted_at')->with('compensationable.accountCompensation')->get()->map(fn ($line) => [
                    'id' => $line->id, 'account_user_id' => $line->account_user_id, 'line_type' => $line->line_type ?: 'commission',
                    'amount' => (float) $line->commission, 'created_at' => $line->created_at?->toISOString(),
                    'title' => $line->compensationable?->accountCompensation?->title ?? class_basename($line->paymentable_type) . ' #' . $line->paymentable_id,
                ]),
        ]]);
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
                    $ids = Paymentable::where('account_user_id', $userId)->whereNull('payment_id')->whereNull('deleted_at')
                        ->where('created_at', '>=', $data['date_debut'] . ' 00:00:00')->where('created_at', '<=', $data['date_end'] . ' 23:59:59')
                        ->where(fn ($q) => $q->where('line_type', 'commission')->orWhereNull('line_type'))->lockForUpdate()->pluck('id')->all();
                    $this->ledger->attachLines($payment, $ids);
                }
                foreach (['bonus', 'deduction'] as $type) {
                    if (($data[$type] ?? 0) > 0) $this->ledger->addLine($payment, ['line_type' => $type, 'line_amount' => $data[$type]]);
                }
                $payment = $this->ledger->calculate($payment->fresh());
                $results[] = $this->ledger->format($payment);
            }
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
