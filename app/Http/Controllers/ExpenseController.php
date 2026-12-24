<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Models\ExpenseType;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Paymentable;
use App\Models\Transaction;
use App\Services\PaymentLedgerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ExpenseController extends Controller
{
    public function __construct(private readonly PaymentLedgerService $ledger)
    {
    }

    public function index(Request $request)
    {
        $query = Expense::with(['expenseType', 'accountUser'])
            ->whereIn('account_user_id', $this->ledger->accountUserIds('expenses'))
            ->latest('id');

        if ($request->filled('expense_type_id')) {
            $query->where('expense_type_id', (int) $request->input('expense_type_id'));
        }
        if ($request->filled('statut')) {
            $query->where('statut', (int) $request->input('statut'));
        }
        if ($request->filled('search')) {
            $term = trim((string) $request->input('search'));
            if ($term !== '') {
                $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $term) . '%';
                $query->where(function ($sub) use ($like) {
                    $sub->where('code', 'like', $like)
                        ->orWhere('description', 'like', $like)
                        ->orWhereHas('expenseType', fn ($typeQuery) => $typeQuery->where('title', 'like', $like));
                });
            }
        }

        $perPage = min(100, max(1, (int) $request->input('per_page', $request->input('pagination.per_page', 25))));
        $page = $request->has('page')
            ? max(1, (int) $request->input('page'))
            : max(1, (int) $request->input('pagination.current_page', 0) + 1);

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $paginator->through(fn (Expense $expense) => $this->format($expense));

        return response()->json(['statut' => 1, 'data' => $paginator]);
    }

    public function create(Request $request)
    {
        return response()->json([
            'statut' => 1,
            'data' => [
                'expense_types' => ExpenseType::query()->get(['id', 'code', 'title']),
                'payment_methods' => PaymentMethod::query()->get(['id', 'code', 'title']),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $items = $this->items($request);
        $validator = Validator::make($items, [
            '*.amount' => 'required|numeric|min:0',
            '*.statut' => 'nullable|integer',
            '*.date' => 'nullable|date',
            '*.expense_type_id' => 'required|exists:expense_types,id',
            '*.payment_method_id' => 'nullable|exists:payment_methods,id',
        ]);
        if ($validator->fails()) {
            return response()->json(['statut' => 0, 'data' => $validator->errors()], 422);
        }

        try {
            $expenses = collect($items)->map(fn (array $item) => $this->createOne($item))->values();
            return response()->json(['statut' => 1, 'data' => $expenses]);
        } catch (ValidationException $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->errors()], 422);
        }
    }

    public function show($id)
    {
        try {
            $expense = $this->findExpense($id);
            return response()->json(['statut' => 1, 'data' => $this->format($expense)]);
        } catch (ValidationException $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->errors()], 404);
        }
    }

    public function edit(Request $request, $id)
    {
        return $this->show($id);
    }

    public function update(Request $request, $id)
    {
        try {
            $expense = $this->findExpense($id);
            $posted = Transaction::where('transaction_type', Expense::class)
                ->where('transaction_id', $expense->id)
                ->where('statut', 1)
                ->exists();

            if ($posted) {
                throw ValidationException::withMessages([
                    'expense' => 'A paid expense is immutable; use a payment adjustment or reversal.',
                ]);
            }

            $item = $this->items($request)[0] ?? [];
            $expense->update(array_filter([
                'amount' => $item['amount'] ?? null,
                'date' => $item['date'] ?? null,
                'description' => $item['description'] ?? null,
                'expense_type_id' => $item['expense_type_id'] ?? null,
                'statut' => $item['statut'] ?? null,
            ], static fn ($value) => $value !== null));

            $line = Paymentable::where('paymentable_type', Expense::class)
                ->where('paymentable_id', $expense->id)
                ->whereHas('payment', fn ($query) => $query->whereNull('payment_id'))
                ->first();
            if ($line) {
                $line->update([
                    'amount' => $expense->amount,
                    'commission' => $expense->amount,
                    'line_type' => 'expense',
                ]);
            }

            return response()->json(['statut' => 1, 'data' => $this->format($expense->fresh())]);
        } catch (ValidationException $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->errors()], 422);
        }
    }

    public function destroy($id)
    {
        try {
            $expense = $this->findExpense($id);
            $posted = Transaction::where('transaction_type', Expense::class)
                ->where('transaction_id', $expense->id)
                ->where('statut', 1)
                ->exists();
            if ($posted) {
                throw ValidationException::withMessages([
                    'expense' => 'A paid expense cannot be deleted; reverse its payment instead.',
                ]);
            }

            $expense->update(['statut' => 0]);
            $expense->delete();
            return response()->json(['statut' => 1, 'data' => $expense]);
        } catch (ValidationException $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->errors()], 422);
        }
    }

    protected function createOne(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $actor = $this->ledger->actor();
            $expense = Expense::create([
                'code' => DefaultCodeController::getAccountCode('Expense', $this->ledger->accountId()),
                'description' => $data['description'] ?? null,
                'date' => $data['date'] ?? now()->toDateString(),
                'amount' => $data['amount'],
                'account_user_id' => $actor->id,
                'expense_type_id' => $data['expense_type_id'],
                'statut' => (int) ($data['statut'] ?? 1),
            ]);

            $payment = $this->ledger->createDocument([
                'payment_type' => 'expense',
                'description' => $expense->description ?: "Expense {$expense->code}",
                'date_debut' => $expense->date,
                'date_end' => $expense->date,
                'account_user_id' => $actor->id,
                'statut' => PaymentLedgerService::STATUS_APPROVED,
            ]);
            $this->ledger->addLine($payment, [
                'line_type' => 'expense',
                'paymentable_id' => $expense->id,
                'paymentable_type' => Expense::class,
                'amount' => $expense->amount,
                'line_amount' => $expense->amount,
            ]);
            $payment = $this->ledger->calculate($payment);
            $paidNow = filter_var($data['paid_now'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($paidNow) {
                if (empty($data['settlement_reference']) && empty($data['reference'])) {
                    throw ValidationException::withMessages(['settlement_reference' => 'A unique settlement reference is required when paying immediately.']);
                }
                $payment = $this->ledger->settle($payment, [
                    'payment_method_id' => $data['payment_method_id'] ?? null,
                    'settlement_amount' => $data['settlement_amount'] ?? $expense->amount,
                    'settlement_reference' => $data['settlement_reference'] ?? $data['reference'] ?? null,
                ]);
            }

            return $this->format($expense->fresh(), $payment);
        });
    }

    protected function findExpense(int|string $id): Expense
    {
        $expense = Expense::whereIn('account_user_id', $this->ledger->accountUserIds('expenses'))->find($id);
        if (!$expense) {
            throw ValidationException::withMessages(['expense' => 'Expense not found in the current account.']);
        }
        return $expense;
    }

    protected function format(Expense $expense, ?Payment $payment = null): array
    {
        if (!$payment) {
            $line = Paymentable::where('paymentable_type', Expense::class)
                ->where('paymentable_id', $expense->id)
                ->whereHas('payment', fn ($query) => $query->whereNull('payment_id'))
                ->with('payment')
                ->first();
            $payment = $line?->payment;
        }

        return [
            'id' => $expense->id,
            'code' => $expense->code,
            'description' => $expense->description,
            'date' => $expense->date,
            'amount' => (float) $expense->amount,
            'statut' => (int) $expense->statut,
            'expense_type' => $expense->expenseType?->only(['id', 'code', 'title']),
            'payment' => $payment ? $this->ledger->format($payment) : null,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    protected function items(Request $request): array
    {
        $input = $request->except('_method');
        if (array_is_list($input)) {
            return array_values(array_filter($input, 'is_array')) ?: [[]];
        }
        $nested = array_values(array_filter($input, 'is_array'));
        return $nested && !isset($input['amount']) ? $nested : [$input];
    }
}
