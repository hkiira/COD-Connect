<?php

namespace App\Http\Controllers;

use App\Services\NavBadgeService;

use App\Models\AccountCarrier;
use App\Models\AccountUser;
use App\Models\Carrier;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Paymentable;
use App\Models\Supplier;
use App\Services\OperationsOverviewService;
use App\Services\PaymentLedgerService;
use App\Support\Products\ProductFilter;
use App\Support\DateRangeNormalizer;
use Barryvdh\DomPDF\Facade\Pdf as FacadePdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PaymentController extends Controller
{
    public function __construct(private readonly PaymentLedgerService $ledger)
    {
    }

    public function index(Request $request)
    {
        $query = Payment::query()->whereNull('payment_id')->whereIn('account_user_id', $this->ledger->accountUserIds());

        if ($request->filled('payment_type')) {
            $query->where('payment_type', $request->string('payment_type')->toString());
        }
        if ($request->filled('statut')) {
            $query->where('statut', (int) $request->input('statut'));
        }
        if ($request->filled('search')) {
            $search = '%' . $request->string('search')->toString() . '%';
            $query->where(fn ($query) => $query->where('code', 'like', $search)->orWhere('description', 'like', $search));
        }
        if ($request->filled('users')) {
            $ids = collect($request->input('users'))->map(fn ($id) => (int) $id)->filter()->all();
            if ($ids) {
                $query->where(function ($query) use ($ids) {
                    $query->whereIn('account_user_id', $ids)->orWhere(function ($query) use ($ids) {
                        $query->where('payee_type', AccountUser::class)->whereIn('payee_id', $ids);
                    });
                });
            }
        }

        [$start, $end] = DateRangeNormalizer::fromRequest($request);
        if ($start) {
            $query->where('payments.created_at', '>=', $start);
        }
        if ($end) {
            $query->where('payments.created_at', '<=', $end);
        }

        $productFilters = ProductFilter::fromInput($request->query());
        if ($productFilters !== []) {
            $query->whereHas('orders', function ($orderQuery) use ($productFilters): void {
                ProductFilter::applyToLineRelation(
                    $orderQuery,
                    'orderPvas',
                    'productVariationAttribute',
                    $productFilters
                );
            });
        } elseif ($request->filled('products')) {
            $productIds = collect((array) $request->input('products'))
                ->map(fn ($id) => (int) $id)
                ->filter()
                ->values()
                ->all();

            if ($productIds !== []) {
                $query->whereHas('orders.orderPvas.productVariationAttribute', function ($pvaQuery) use ($productIds): void {
                    $pvaQuery->whereIn('product_id', $productIds);
                });
            }
        }

        $paginator = $query->with(['payee', 'paymentables', 'settlements', 'auditEvents'])
            ->latest('id')
            ->paginate(
                (int) $request->input('per_page', $request->input('pagination.per_page', 25)),
                ['*'],
                'page',
                $request->has('page')
                    ? max(1, (int) $request->input('page'))
                    : max(1, (int) $request->input('pagination.current_page', 0) + 1)
            );

        $paginator->through(fn (Payment $payment) => $this->ledger->format($payment));

        return response()->json([
            'statut' => 1,
            'data' => $paginator,
        ]);
    }

    public function create(Request $request)
    {
        $accountUserIds = $this->ledger->accountUserIds();

        return response()->json([
            'statut' => 1,
            'data' => [
                'payment_methods' => PaymentMethod::query()->get(['id', 'code', 'title']),
                'users' => AccountUser::with('user')->whereIn('id', $accountUserIds)->get()->map(fn (AccountUser $user) => [
                    'id' => $user->id,
                    'user_id' => $user->user_id,
                    'firstname' => $user->user?->firstname,
                    'lastname' => $user->user?->lastname,
                ]),
                'suppliers' => Supplier::where('account_id', $this->ledger->accountId())->get(['id', 'code', 'title']),
                'carriers' => Carrier::where('account_id', $this->ledger->accountId())->get(['id', 'code', 'title']),
                'account_carriers' => AccountCarrier::where('account_id', $this->ledger->accountId())->with('carrier:id,code,title')->get(),
                'unallocated_lines' => Paymentable::whereIn('account_user_id', $accountUserIds)
                    ->whereNull('payment_id')
                    ->latest('id')
                    ->get()
                    ->map(fn (Paymentable $line) => [
                        'id' => $line->id,
                        'account_user_id' => $line->account_user_id,
                        'line_type' => $line->line_type,
                        'amount' => (float) $line->amount,
                        'line_amount' => (float) $line->commission,
                        'paymentable_id' => $line->paymentable_id,
                        'paymentable_type' => $line->paymentable_type,
                        'compensationable_id' => $line->compensationable_id,
                    ]),
            ],
        ]);
    }

    /** Compatibility helper for the old payment form. */
    public function getSalaryId($accountUserId)
    {
        $accountUserId = (int) $accountUserId;
        $this->ledger->assertAccountUserForController($accountUserId);
        $line = Paymentable::where('account_user_id', $accountUserId)
            ->whereNull('payment_id')
            ->where('line_type', 'salary')
            ->latest('id')
            ->first();

        if (!$line) {
            $line = Paymentable::create([
                'account_user_id' => $accountUserId,
                'paymentable_id' => $accountUserId,
                'paymentable_type' => AccountUser::class,
                'amount' => 0,
                'commission' => 0,
                'statut' => 0,
                'line_type' => 'salary',
            ]);
        }

        return $line->id;
    }

    public function store(Request $request)
    {
        $items = $this->items($request);
        $validator = Validator::make($items, [
            '*.date_debut' => 'nullable|date',
            '*.date_end' => 'nullable|date',
            '*.payment_method_id' => 'nullable|exists:payment_methods,id',
            '*.payee_id' => 'nullable|integer',
            '*.user_id' => 'nullable|integer',
            '*.amount' => 'nullable|numeric',
        ]);

        if ($validator->fails()) {
            return response()->json(['statut' => 0, 'data' => $validator->errors()], 422);
        }

        try {
            $payments = DB::transaction(fn () => collect($items)->map(fn (array $item) => $this->createOne($item))->values());

            NavBadgeService::forget($this->ledger->accountId(), 'pending_payments');
            return response()->json(['statut' => 1, 'data' => $payments]);
        } catch (ValidationException $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->errors()], 422);
        }
    }

    public function show($id)
    {
        try {
            return response()->json(['statut' => 1, 'data' => $this->ledger->format($this->ledger->findDocument($id))]);
        } catch (ValidationException $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->errors()], 404);
        }
    }

    public function edit(Request $request, $id)
    {
        try {
            $payment = $this->ledger->findDocument($id);
            $formatted = $this->ledger->format($payment);

            // Preserve the old edit contract while exposing the complete document.
            if ($request->has('paymentInfo') || $request->has('payments')) {
                return response()->json([
                    'statut' => 1,
                    'data' => [
                        'paymentInfo' => ['statut' => 1, 'data' => $formatted],
                        'payment' => $formatted,
                    ],
                ]);
            }

            return response()->json(['statut' => 1, 'data' => $formatted]);
        } catch (ValidationException $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->errors()], 404);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            $payment = $this->ledger->findDocument($id);
            $item = $this->items($request)[0] ?? [];
            $item['id'] = $id;
            $item['line_ids'] = $item['line_ids'] ?? $item['paymentstoActive'] ?? $item['paymentsToActive'] ?? [];

            $updated = $this->ledger->updateDocument($payment, $this->normalise($item));
            if (!empty($item['line_ids'])) {
                $updated = $this->ledger->attachLines($updated, (array) $item['line_ids']);
            }

            foreach ((array) ($item['paymentstoInactive'] ?? $item['paymentsToInactive'] ?? []) as $lineId) {
                Paymentable::whereKey((int) $lineId)
                    ->whereIn('account_user_id', $this->ledger->accountUserIds())
                    ->where('payment_id', $updated->id)
                    ->update(['payment_id' => null, 'commission' => 0, 'statut' => 0]);
            }

            $updated = $this->ledger->calculate($updated);
            $status = $this->status($item['statut'] ?? null);
            if ($status === PaymentLedgerService::STATUS_APPROVED) {
                $updated = $this->ledger->approve($updated);
            }
            if (!empty($item['settle_now'])) {
                $updated = $this->ledger->approve($updated);
                $updated = $this->ledger->settle($updated, $this->settlementData($item));
            }

            NavBadgeService::forget($this->ledger->accountId(), 'pending_payments');
            return response()->json(['statut' => 1, 'data' => [$this->ledger->format($updated)]]);
        } catch (ValidationException $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->errors()], 422);
        }
    }

    public function calculate($id)
    {
        try {
            $payment = $this->ledger->calculate($this->ledger->findDocument($id));
            NavBadgeService::forget($this->ledger->accountId(), 'pending_payments');
            return response()->json(['statut' => 1, 'data' => $this->ledger->format($payment)]);
        } catch (ValidationException $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->errors()], 422);
        }
    }

    public function approve($id)
    {
        try {
            $payment = $this->ledger->approve($this->ledger->findDocument($id));
            NavBadgeService::forget($this->ledger->accountId(), 'pending_payments');
            return response()->json(['statut' => 1, 'data' => $this->ledger->format($payment)]);
        } catch (ValidationException $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->errors()], 422);
        }
    }

    public function settlements(Request $request, $id)
    {
        try {
            $payment = $this->ledger->settle($this->ledger->findDocument($id), $request->all());
            NavBadgeService::forget($this->ledger->accountId(), 'pending_payments');
            return response()->json(['statut' => 1, 'data' => $this->ledger->format($payment)]);
        } catch (ValidationException $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->errors()], 422);
        }
    }

    public function reverse(Request $request, $id)
    {
        try {
            $payment = $this->ledger->reverse($this->ledger->findDocument($id), $request->all());
            NavBadgeService::forget($this->ledger->accountId(), 'pending_payments');
            return response()->json(['statut' => 1, 'data' => $this->ledger->format($payment)]);
        } catch (ValidationException $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->errors()], 422);
        }
    }

    public function history($id)
    {
        try {
            $payment = $this->ledger->findDocument($id);
            return response()->json(['statut' => 1, 'data' => $this->ledger->history($payment)]);
        } catch (ValidationException $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->errors()], 404);
        }
    }

    public function movements(Request $request)
    {
        return response()->json(['statut' => 1, 'data' => $this->ledger->movements($request)]);
    }

    public function exportMovements(Request $request): StreamedResponse
    {
        $query = $this->ledger->movementsQuery($request)->orderBy('id', 'desc');
        $filename = 'payment-movements-' . now()->format('Y-m-d-His') . '.csv';

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'Code',
                'Title',
                'Category',
                'Direction',
                'Amount',
                'Status',
                'Source Type',
                'Source Code',
                'User',
                'Created At',
            ]);

            $query->chunk(500, function ($transactions) use ($out) {
                foreach ($transactions as $transaction) {
                    $source = null;
                    try {
                        $source = $transaction->source;
                    } catch (\Throwable) {
                        // Legacy polymorphic rows can reference deleted models.
                    }
                    $user = $transaction->accountUser?->user;
                    $userName = $user ? trim(($user->firstname ?? '') . ' ' . ($user->lastname ?? '')) : '';

                    fputcsv($out, [
                        OperationsOverviewService::csvCell($transaction->code),
                        OperationsOverviewService::csvCell($transaction->title),
                        OperationsOverviewService::csvCell($transaction->category),
                        OperationsOverviewService::csvCell($transaction->direction),
                        OperationsOverviewService::csvCell(number_format((float) $transaction->amount, 2, '.', '')),
                        OperationsOverviewService::csvCell((int) $transaction->statut),
                        OperationsOverviewService::csvCell($transaction->transaction_type ? class_basename($transaction->transaction_type) : ''),
                        OperationsOverviewService::csvCell($source?->code ?? ''),
                        OperationsOverviewService::csvCell($userName),
                        OperationsOverviewService::csvCell(optional($transaction->created_at)->toISOString() ?? ''),
                    ]);
                }
            });

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function beneficiaries()
    {
        return $this->create(request());
    }

    public function print($id)
    {
        $numericId = filter_var($id, FILTER_VALIDATE_INT);
        if ($numericId === false || $numericId <= 0) {
            return response()->json(['statut' => 0, 'message' => 'Payment not found.'], 404);
        }

        try {
            $payment = $this->ledger->findDocument($numericId);
        } catch (ValidationException) {
            return response()->json(['statut' => 0, 'message' => 'Payment not found.'], 404);
        }

        $payment->load([
            'payee',
            'accountUser.account',
            'paymentables.paymentable',
            'paymentables.compensationable.accountCompensation.compensation.compensationType',
            'settlements.paymentMethod',
            'auditEvents',
            'ledgerTransactions',
        ]);

        $expenses = $payment->paymentables
            ->filter(fn (Paymentable $line) => $line->paymentable_type === Expense::class && $line->paymentable instanceof Expense)
            ->map(fn (Paymentable $line) => $line->paymentable)
            ->values();
        if ($expenses->isNotEmpty()) {
            (new \Illuminate\Database\Eloquent\Collection($expenses->all()))->loadMissing('expenseType');
        }

        $formatted = $this->ledger->format($payment);

        $lineTypes = collect($formatted['paymentables'] ?? [])->pluck('line_type')->filter();
        $isAllCommissions = $lineTypes->isNotEmpty() && $lineTypes->every(fn ($type) => $type === 'commission');
        $paymentType = (string) ($formatted['payment_type'] ?? '');

        [$voucherKind, $voucherTitle] = match (true) {
            $paymentType === 'payroll' && (!empty($formatted['commission_calculation']) || $isAllCommissions) => ['commission_statement', 'Commission Statement'],
            $paymentType === 'payroll' => ['payroll_slip', 'Payroll Slip'],
            $paymentType === 'expense' => ['expense_voucher', 'Expense Voucher'],
            $paymentType === 'supplier' => ['supplier_receipt', 'Supplier Payment Receipt'],
            $paymentType === 'carrier' => ['carrier_receipt', 'Carrier Payment Receipt'],
            default => ['payment_voucher', 'Payment Voucher'],
        };

        $statusLabels = [
            PaymentLedgerService::STATUS_DRAFT => 'Draft',
            PaymentLedgerService::STATUS_APPROVED => 'Approved',
            PaymentLedgerService::STATUS_PAID => 'Paid',
            PaymentLedgerService::STATUS_PARTIAL => 'Partial',
            PaymentLedgerService::STATUS_CANCELLED => 'Cancelled',
        ];
        $lineTypeLabels = [
            'salary' => 'Salaire',
            'commission' => 'Commission',
            'bonus' => 'Prime',
            'deduction' => 'Déduction',
            'expense' => 'Charge',
            'supplier' => 'Fournisseur',
            'carrier' => 'Livreur / Transporteur',
            'adjustment' => 'Ajustement',
        ];

        $paymentableModels = $payment->paymentables->keyBy('id');
        $lines = collect($formatted['paymentables'] ?? [])->map(function (array $line) use ($paymentableModels, $lineTypeLabels) {
            $model = $paymentableModels->get($line['id']);
            $expense = ($model && $model->paymentable_type === Expense::class && $model->paymentable instanceof Expense)
                ? $model->paymentable
                : null;
            $lineType = (string) ($line['line_type'] ?? 'adjustment');
            $label = $expense
                ? ($expense->description ?: ($expense->expenseType?->title ?: 'Charge ' . $expense->code))
                : ($model?->compensationable?->accountCompensation?->title
                    ?: ($line['order']['code'] ?? ($lineTypeLabels[$lineType] ?? ucfirst($lineType))));

            return array_merge($line, [
                'line_type_label' => $lineTypeLabels[$lineType] ?? ucfirst($lineType),
                'label' => $label,
                'expense_code' => $expense?->code,
                'expense_type' => $expense?->expenseType?->title,
                'expense_date' => $expense?->date ? (string) $expense->date : null,
            ]);
        })->values()->all();

        $payee = $formatted['payee'] ?? null;
        $payeeName = is_array($payee)
            ? (trim(($payee['firstname'] ?? '') . ' ' . ($payee['lastname'] ?? '')) ?: ($payee['title'] ?? ''))
            : '';

        $actor = $this->ledger->actor();
        $actor->loadMissing('user:id,name,firstname,lastname');
        $generatedBy = trim(($actor->user?->firstname ?? '') . ' ' . ($actor->user?->lastname ?? ''))
            ?: (string) ($actor->user?->name ?? '');

        $account = $payment->accountUser?->account;
        $viewData = [
            'payment' => $formatted,
            'voucher_kind' => $voucherKind,
            'voucher_title' => $voucherTitle,
            'status_label' => $statusLabels[(int) ($formatted['statut'] ?? 0)] ?? 'Unknown',
            'account' => [
                'name' => $account?->name ?? '',
                'code' => $account?->code ?? '',
            ],
            'payee_name' => $payeeName,
            'lines' => $lines,
            'settlements' => $formatted['settlements'] ?? [],
            'generated_at' => now()->setTimezone('Africa/Casablanca')->format('Y-m-d H:i'),
            'generated_by' => $generatedBy,
        ];

        $safeCode = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) ($payment->code ?: 'payment-' . $payment->id));
        $safeCode = trim((string) $safeCode, '-') ?: ('payment-' . $payment->id);

        $pdf = FacadePdf::loadView('pdf.payment-voucher', $viewData);
        return $pdf->stream("payment-voucher-{$safeCode}.pdf");
    }

    /** Compatibility alias for old callers. */
    public function validatePayment($payment)
    {
        $payment = $payment instanceof Payment ? $payment : $this->ledger->findDocument($payment);
        $payment = $this->ledger->approve($payment);
        return $this->ledger->settle($payment, [
            'payment_method_id' => $payment->payment_method_id,
            'settlement_amount' => $this->ledger->totalAmount($payment),
            'settlement_reference' => 'LEGACY-SETTLEMENT-' . $payment->id,
        ]);
    }

    /** Compatibility alias for old callers. */
    public function calculatePayment($payment)
    {
        return $this->ledger->calculate($payment instanceof Payment ? $payment : $this->ledger->findDocument($payment));
    }

    public function destroy($id)
    {
        try {
            $payment = $this->ledger->findDocument($id);
            if (in_array((int) $payment->statut, [PaymentLedgerService::STATUS_PAID, PaymentLedgerService::STATUS_PARTIAL], true)) {
                throw ValidationException::withMessages(['payment' => 'Paid payments must be corrected with the reverse action.']);
            }

            $payment->update(['statut' => PaymentLedgerService::STATUS_CANCELLED, 'event_type' => 'cancelled']);
            $this->ledger->appendAudit($payment, 'cancelled', 'Payment document cancelled.');

            NavBadgeService::forget($this->ledger->accountId(), 'pending_payments');
            return response()->json(['statut' => 1, 'data' => $this->ledger->format($payment)]);
        } catch (ValidationException $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->errors()], 422);
        }
    }

    protected function createOne(array $raw): array
    {
        $data = $this->normalise($raw);
        $payment = $this->ledger->createDocument($data);

        $lineIds = (array) ($data['line_ids'] ?? []);
        if ($lineIds) {
            $payment = $this->ledger->attachLines($payment, $lineIds);
        }

        foreach ((array) ($data['lines'] ?? []) as $line) {
            $this->ledger->addLine($payment, (array) $line);
        }

        if (($data['payment_type'] ?? 'manual') === 'payroll'
            && ($data['include_salary'] ?? true)
            && !$payment->paymentables()->where('line_type', 'salary')->exists()) {
            $this->ledger->ensureSalaryLine($payment, (int) $payment->payee_id, isset($data['salary_amount']) ? (float) $data['salary_amount'] : null);
        }

        $payment = $this->ledger->calculate($payment);
        if ($this->status($data['statut'] ?? null) === PaymentLedgerService::STATUS_APPROVED) {
            $payment = $this->ledger->approve($payment);
        }
        if (!empty($data['settle_now'])) {
            $payment = $this->ledger->approve($payment);
            $payment = $this->ledger->settle($payment, $this->settlementData($data));
        }

        return $this->ledger->format($payment);
    }

    /** @return array<int, array<string, mixed>> */
    protected function items(Request $request): array
    {
        $input = $request->except('_method');
        if (array_is_list($input)) {
            return array_values(array_filter($input, 'is_array')) ?: [[]];
        }

        return [$input];
    }

    protected function normalise(array $item): array
    {
        $user = $item['user'] ?? [];
        $paymentMethod = $item['payment_method'] ?? [];
        $paymentType = $item['payment_type'] ?? 'payroll';
        $payeeType = $item['payee_type'] ?? ($paymentType === 'payroll' ? AccountUser::class : null);
        $payeeId = $item['payee_id'] ?? ($item['user_id'] ?? ($user['id'] ?? null));

        return array_merge($item, [
            'payment_type' => $paymentType,
            'payee_type' => $payeeType,
            'payee_id' => $payeeId ? (int) $payeeId : null,
            'account_user_id' => $item['account_user_id'] ?? ($payeeType === AccountUser::class ? $payeeId : null),
            'date_debut' => $item['date_debut'] ?? $item['startDate'] ?? now()->toDateString(),
            'date_end' => $item['date_end'] ?? $item['endDate'] ?? now()->toDateString(),
            'payment_method_id' => $item['payment_method_id'] ?? ($paymentMethod['id'] ?? null),
            'description' => $item['description'] ?? null,
            'statut' => $this->status($item['statut'] ?? null),
            'line_ids' => $item['line_ids'] ?? $item['payments'] ?? [],
            'lines' => $item['lines'] ?? $item['paymentables'] ?? [],
        ]);
    }

    protected function status(mixed $status): int
    {
        if (is_numeric($status)) {
            return (int) $status;
        }

        return match (strtolower((string) $status)) {
            'valid', 'approved', 'approve' => PaymentLedgerService::STATUS_APPROVED,
            'paid', 'success' => PaymentLedgerService::STATUS_PAID,
            'partial', 'partially_paid' => PaymentLedgerService::STATUS_PARTIAL,
            'cancelled', 'canceled' => PaymentLedgerService::STATUS_CANCELLED,
            default => PaymentLedgerService::STATUS_DRAFT,
        };
    }

    protected function settlementData(array $data): array
    {
        return [
            'payment_method_id' => $data['payment_method_id'] ?? null,
            'settlement_amount' => $data['settlement_amount'] ?? $data['amount'] ?? null,
            'settlement_reference' => $data['settlement_reference'] ?? $data['reference'] ?? null,
            'description' => $data['description'] ?? null,
        ];
    }
}
