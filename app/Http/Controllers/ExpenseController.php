<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Models\ExpenseType;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Paymentable;
use App\Models\Transaction;
use App\Services\OperationsOverviewService;
use App\Services\PaymentLedgerService;
use App\Support\DateRangeNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExpenseController extends Controller
{
    public function __construct(private readonly PaymentLedgerService $ledger)
    {
    }

    public function index(Request $request)
    {
        $query = $this->filteredQuery($request)->latest('expenses.id');

        $perPage = min(100, max(1, (int) $request->input('per_page', $request->input('pagination.per_page', 25))));
        $page = $request->has('page')
            ? max(1, (int) $request->input('page'))
            : max(1, (int) $request->input('pagination.current_page', 0) + 1);

        $paginator = $query->paginate($perPage, ['expenses.*'], 'page', $page);
        $paginator->through(fn (Expense $expense) => $this->format($expense));

        return response()->json(['statut' => 1, 'data' => $paginator]);
    }

    public function export(Request $request): StreamedResponse
    {
        $query = $this->filteredQuery($request)->orderBy('expenses.id', 'desc');
        $filename = 'expenses-' . now()->format('Y-m-d-His') . '.csv';

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'Code',
                'Date',
                'Type',
                'Description',
                'Amount',
                'Paid',
                'Remaining',
                'Payment Status',
                'Created At',
            ]);

            $statusLabels = [
                PaymentLedgerService::STATUS_DRAFT => 'Draft',
                PaymentLedgerService::STATUS_APPROVED => 'Pending',
                PaymentLedgerService::STATUS_PAID => 'Paid',
                PaymentLedgerService::STATUS_PARTIAL => 'Partial',
                PaymentLedgerService::STATUS_CANCELLED => 'Cancelled',
            ];

            $query->chunk(500, function ($expenses) use ($out, $statusLabels) {
                foreach ($expenses as $expense) {
                    $formatted = $this->format($expense);
                    $payment = $formatted['payment'] ?? null;
                    $paid = $payment ? (float) ($payment['paid_amount'] ?? 0) : 0.0;
                    $remaining = $payment ? (float) ($payment['remaining_amount'] ?? ($formatted['amount'] - $paid)) : (float) $formatted['amount'];
                    $paymentStatut = $payment ? (int) ($payment['statut'] ?? 0) : null;
                    $paymentStatusLabel = $paymentStatut !== null ? ($statusLabels[$paymentStatut] ?? (string) $paymentStatut) : '';

                    fputcsv($out, [
                        OperationsOverviewService::csvCell($formatted['code']),
                        OperationsOverviewService::csvCell($formatted['date']),
                        OperationsOverviewService::csvCell($formatted['expense_type']['title'] ?? ''),
                        OperationsOverviewService::csvCell($formatted['description'] ?? ''),
                        OperationsOverviewService::csvCell(number_format((float) $formatted['amount'], 2, '.', '')),
                        OperationsOverviewService::csvCell(number_format($paid, 2, '.', '')),
                        OperationsOverviewService::csvCell(number_format($remaining, 2, '.', '')),
                        OperationsOverviewService::csvCell($paymentStatusLabel),
                        OperationsOverviewService::csvCell($expense->created_at?->toISOString() ?? ''),
                    ]);
                }
            });

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    protected function filteredQuery(Request $request): Builder
    {
        $accountUserIds = $this->ledger->accountUserIds('expenses');
        $query = Expense::with(['expenseType', 'accountUser'])
            ->whereIn('expenses.account_user_id', $accountUserIds);

        if ($request->filled('expense_type_id')) {
            $query->where('expenses.expense_type_id', (int) $request->input('expense_type_id'));
        }
        if ($request->filled('statut')) {
            $query->where('expenses.statut', (int) $request->input('statut'));
        }
        if ($request->filled('payment_statut')) {
            $paymentStatut = (int) $request->input('payment_statut');
            $settledExpr = "COALESCE((SELECT SUM(s.settlement_amount) FROM payments s WHERE s.payment_id = p.id AND s.payment_type = 'settlement' AND s.statut != 0 AND s.deleted_at IS NULL), 0)";
            $reversedExpr = "COALESCE((SELECT SUM(r.settlement_amount) FROM payments r WHERE r.payment_id = p.id AND r.payment_type = 'audit' AND r.event_type = 'reversed' AND r.statut != 0 AND r.deleted_at IS NULL), 0)";
            $legacyExpr = "COALESCE((SELECT SUM(CASE WHEN t.direction = 'in' THEN -t.amount ELSE t.amount END) FROM transactions t WHERE t.transaction_type = ? AND t.transaction_id = p.id AND t.statut = 1 AND (t.category IS NULL OR t.category != 'legacy_duplicate') AND t.deleted_at IS NULL), 0)";
            $paidExpr = "ROUND(({$settledExpr}) + ({$reversedExpr}) + ({$legacyExpr}), 2)";
            $totalExpr = "ROUND(COALESCE((SELECT SUM(pl.commission) FROM paymentables pl WHERE pl.payment_id = p.id AND pl.deleted_at IS NULL), 0), 2)";

            $query->whereExists(function ($sub) use ($paymentStatut, $paidExpr, $totalExpr) {
                $sub->select(DB::raw(1))
                    ->from('paymentables as pe')
                    ->join('payments as p', 'p.id', '=', 'pe.payment_id')
                    ->whereColumn('pe.paymentable_id', 'expenses.id')
                    ->where('pe.paymentable_type', Expense::class)
                    ->whereNull('pe.deleted_at')
                    ->whereNull('p.payment_id')
                    ->whereNull('p.deleted_at');

                match ($paymentStatut) {
                    PaymentLedgerService::STATUS_CANCELLED => $sub->where('p.statut', PaymentLedgerService::STATUS_CANCELLED),
                    PaymentLedgerService::STATUS_PAID => $sub->where('p.statut', '!=', PaymentLedgerService::STATUS_CANCELLED)
                        ->whereRaw("{$paidExpr} > 0 AND {$paidExpr} >= {$totalExpr}", [Payment::class, Payment::class]),
                    PaymentLedgerService::STATUS_PARTIAL => $sub->where('p.statut', '!=', PaymentLedgerService::STATUS_CANCELLED)
                        ->whereRaw("{$paidExpr} > 0 AND {$paidExpr} < {$totalExpr}", [Payment::class, Payment::class]),
                    PaymentLedgerService::STATUS_APPROVED => $sub->where('p.statut', '!=', PaymentLedgerService::STATUS_CANCELLED)
                        ->whereRaw("{$paidExpr} <= 0", [Payment::class]),
                    default => $sub->where('p.statut', $paymentStatut),
                };
            });
        }
        [$startDate, $endDate] = DateRangeNormalizer::normalize(
            $request->input('start_date'),
            $request->input('end_date'),
        );
        if ($startDate) {
            $query->whereDate('expenses.date', '>=', $startDate->toDateString());
        }
        if ($endDate) {
            $query->whereDate('expenses.date', '<=', $endDate->toDateString());
        }
        if ($request->filled('search')) {
            $term = trim((string) $request->input('search'));
            if ($term !== '') {
                $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $term) . '%';
                $query->where(function ($sub) use ($like) {
                    $sub->where('expenses.code', 'like', $like)
                        ->orWhere('expenses.description', 'like', $like)
                        ->orWhereHas('expenseType', fn ($typeQuery) => $typeQuery->where('title', 'like', $like));
                });
            }
        }

        return $query;
    }

    protected function expenseTypesQuery(): Builder
    {
        $accountUserIds = $this->ledger->accountUserIds('expenses');

        return ExpenseType::query()
            ->where(function ($q) use ($accountUserIds) {
                $q->whereIn('account_user_id', $accountUserIds)
                    ->orWhereNull('account_user_id');
            })
            ->where(function ($q) {
                $q->whereNull('statut')->orWhere('statut', 1);
            });
    }

    public function create(Request $request)
    {
        return response()->json([
            'statut' => 1,
            'data' => [
                'expense_types' => $this->expenseTypesQuery()->get(['id', 'code', 'title']),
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
            '*.expense_type_id' => [
                'required',
                'integer',
                function ($attribute, $value, $fail) {
                    if (!$this->expenseTypesQuery()->where('id', (int) $value)->exists()) {
                        $fail('Expense type does not exist in the current account.');
                    }
                },
            ],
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
            $item = $this->items($request)[0] ?? [];
            $validator = Validator::make($item, [
                'amount' => 'nullable|numeric|min:0',
                'date' => 'nullable|date',
                'description' => 'nullable|string',
                'statut' => 'nullable|integer',
                'expense_type_id' => [
                    'nullable',
                    'integer',
                    function ($attribute, $value, $fail) {
                        if ($value !== null && !$this->expenseTypesQuery()->where('id', (int) $value)->exists()) {
                            $fail('Expense type does not exist in the current account.');
                        }
                    },
                ],
            ]);
            if ($validator->fails()) {
                return response()->json(['statut' => 0, 'data' => $validator->errors()], 422);
            }

            $expense = DB::transaction(function () use ($id, $item) {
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

                $lines = Paymentable::where('paymentable_type', Expense::class)
                    ->where('paymentable_id', $expense->id)
                    ->whereNotNull('payment_id')
                    ->get();

                $paymentIds = $lines->pluck('payment_id')->unique()->values();
                $rootPayments = $paymentIds->isEmpty()
                    ? collect()
                    : Payment::whereIn('id', $paymentIds)
                        ->whereNull('payment_id')
                        ->lockForUpdate()
                        ->get();

                foreach ($rootPayments as $payment) {
                    if ($this->ledger->paidAmount($payment) > 0) {
                        throw ValidationException::withMessages([
                            'expense' => 'A paid expense is immutable; use a payment adjustment or reversal.',
                        ]);
                    }
                    if ((int) $payment->statut === PaymentLedgerService::STATUS_CANCELLED) {
                        throw ValidationException::withMessages([
                            'expense' => 'A cancelled expense cannot be modified.',
                        ]);
                    }
                }

                $expense->update(array_filter([
                    'amount' => $item['amount'] ?? null,
                    'date' => $item['date'] ?? null,
                    'description' => $item['description'] ?? null,
                    'expense_type_id' => $item['expense_type_id'] ?? null,
                    'statut' => $item['statut'] ?? null,
                ], static fn ($value) => $value !== null));

                foreach ($rootPayments as $payment) {
                    $payment->update([
                        'date_debut' => $expense->date,
                        'date_end' => $expense->date,
                        'description' => $expense->description ?: "Expense {$expense->code}",
                        'event_type' => 'updated',
                    ]);

                    Paymentable::where('payment_id', $payment->id)
                        ->where('paymentable_type', Expense::class)
                        ->where('paymentable_id', $expense->id)
                        ->update([
                            'amount' => $expense->amount,
                            'commission' => $expense->amount,
                            'line_type' => 'expense',
                        ]);

                    $this->ledger->appendAudit($payment, 'updated', "Updated from expense {$expense->code} (amount: {$expense->amount}).");
                }

                return $expense->fresh();
            });

            return response()->json(['statut' => 1, 'data' => $this->format($expense)]);
        } catch (ValidationException $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->errors()], 422);
        }
    }

    public function destroy(Request $request, $id)
    {
        $validated = $request->validate([
            'reason' => 'nullable|string|max:255',
        ]);
        $reason = isset($validated['reason']) ? trim($validated['reason']) : null;
        if ($reason === '') {
            $reason = null;
        }

        try {
            $expense = DB::transaction(function () use ($id, $reason) {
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

                $paymentIds = Paymentable::where('paymentable_type', Expense::class)
                    ->where('paymentable_id', $expense->id)
                    ->whereNotNull('payment_id')
                    ->pluck('payment_id')
                    ->unique()
                    ->values();

                $rootPayments = $paymentIds->isEmpty()
                    ? collect()
                    : Payment::whereIn('id', $paymentIds)
                        ->whereNull('payment_id')
                        ->lockForUpdate()
                        ->get();

                foreach ($rootPayments as $payment) {
                    if ($this->ledger->paidAmount($payment) > 0) {
                        throw ValidationException::withMessages([
                            'expense' => 'A paid expense cannot be deleted; reverse its payment instead.',
                        ]);
                    }
                }

                foreach ($rootPayments as $payment) {
                    if ((int) $payment->statut !== PaymentLedgerService::STATUS_CANCELLED) {
                        $payment->update([
                            'statut' => PaymentLedgerService::STATUS_CANCELLED,
                            'event_type' => 'cancelled',
                        ]);
                        $auditMessage = $reason !== null
                            ? "Cancelled because expense {$expense->code} was deleted. Reason: {$reason}"
                            : "Cancelled because expense {$expense->code} was deleted.";
                        $this->ledger->appendAudit($payment, 'cancelled', $auditMessage);
                    }
                }

                $expense->update([
                    'statut' => 0,
                    'void_reason' => $reason,
                ]);
                $expense->delete();

                return $expense;
            });

            return response()->json(['statut' => 1, 'data' => $expense]);
        } catch (ValidationException $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->errors()], 422);
        }
    }

    public function uploadReceipt(Request $request, $id)
    {
        try {
            $expense = $this->findExpense($id);
        } catch (ValidationException $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->errors()], 404);
        }

        $request->validate([
            'file' => 'required|file|mimes:pdf,jpg,jpeg,png,webp|max:10240',
        ]);

        if ($expense->receipt_path && Storage::disk('local')->exists($expense->receipt_path)) {
            Storage::disk('local')->delete($expense->receipt_path);
        }

        $path = $request->file('file')->store('expenses/receipts/' . $this->ledger->accountId(), 'local');
        $expense->receipt_path = $path;
        $expense->save();

        return response()->json([
            'statut' => 1,
            'data' => [
                'receipt_path' => $path,
                'has_receipt' => true,
            ],
        ]);
    }

    public function downloadReceipt($id)
    {
        try {
            $expense = $this->findExpense($id);
        } catch (ValidationException $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->errors()], 404);
        }

        if (!$expense->receipt_path || !Storage::disk('local')->exists($expense->receipt_path)) {
            return response()->json([
                'statut' => 0,
                'message' => 'No receipt attached to this expense.',
            ], 404);
        }

        $ext = pathinfo($expense->receipt_path, PATHINFO_EXTENSION) ?: 'bin';
        $filename = 'Receipt-' . ($expense->code ?: $expense->id) . '.' . $ext;
        $mime = Storage::disk('local')->mimeType($expense->receipt_path) ?: 'application/octet-stream';

        return Storage::disk('local')->response($expense->receipt_path, $filename, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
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
            'receipt_path' => $expense->receipt_path,
            'has_receipt' => !empty($expense->receipt_path),
            'void_reason' => $expense->void_reason,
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
