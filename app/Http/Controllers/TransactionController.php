<?php

namespace App\Http\Controllers;

use App\Models\AccountUser;
use App\Models\Carrier;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\Shipment;
use App\Models\Supplier;
use App\Models\Transaction;
use App\Services\AccessPermissionService;
use Illuminate\Http\Request;

class TransactionController extends Controller
{
    public function index(Request $request)
    {
        $accountUserIds = app(AccessPermissionService::class)->accountUserIdsFor(getAccountUser(), 'payments');
        $query = Transaction::query()
            ->whereIn('account_user_id', $accountUserIds)
            ->with(['transactionType', 'accountUser.user']);

        if (!$request->boolean('include_legacy')) {
            $query->where(function ($query) {
                $query->whereNull('category')->orWhereNotIn('category', ['legacy_duplicate']);
            });
        }
        if ($request->filled('category')) {
            $query->where('category', $request->string('category')->toString());
        }
        if ($request->filled('direction')) {
            $query->where('direction', $request->string('direction')->toString());
        }
        if ($request->filled('statut')) {
            $query->where('statut', (int) $request->input('statut'));
        }

        $paginator = $query->latest('id')->paginate(
            (int) $request->input('per_page', $request->input('pagination.per_page', 25)),
            ['*'],
            'page',
            $request->has('page')
                ? max(1, (int) $request->input('page'))
                : max(1, (int) $request->input('pagination.current_page', 0) + 1)
        );
        $paginator->through(fn (Transaction $transaction) => $this->format($transaction));

        return response()->json(['statut' => 1, 'data' => $paginator]);
    }

    public function create(Request $request)
    {
        return response()->json(['statut' => 1, 'data' => []]);
    }

    /**
     * Legacy callers (shipments and older integrations) still enter here.
     * Payment settlements use PaymentLedgerService directly, so a retry cannot
     * create a second movement for the same settlement.
     */
    public static function store(Request $requests)
    {
        $actor = getAccountUser();
        if (!$actor) {
            return response()->json(['statut' => 0, 'data' => ['account' => ['No active account context.']]], 422);
        }

        $items = $requests->except('_method');
        if (!array_is_list($items)) {
            $items = [$items];
        }

        $transactions = collect($items)->map(function (array $data) use ($actor) {
            $type = strtolower((string) ($data['type'] ?? 'shipment'));
            $sourceType = $data['transaction_type'] ?? match ($type) {
                'payment', 'commission' => Payment::class,
                'expense' => Expense::class,
                'supplier' => Supplier::class,
                'carrier' => Carrier::class,
                default => Shipment::class,
            };
            $sourceId = isset($data['transaction_id']) ? (int) $data['transaction_id'] : null;
            $amount = round((float) ($data['amount'] ?? 0), 2);
            $transactionTypeId = (int) ($data['transaction_type_id'] ?? 2);
            $statut = (int) ($data['statut'] ?? 1);

            if ($sourceId && $sourceType === Payment::class) {
                $existing = Transaction::where('transaction_type', Payment::class)
                    ->where('transaction_id', $sourceId)
                    ->where('amount', $amount)
                    ->where('transaction_type_id', $transactionTypeId)
                    ->where('statut', 1)
                    ->first();
                if ($existing) {
                    return $existing;
                }
            }

            $direction = $data['direction'] ?? ($transactionTypeId === 1 ? 'in' : ($transactionTypeId === 2 ? 'out' : null));
            $category = $data['category'] ?? match ($type) {
                'payment', 'commission' => 'payment',
                'expense' => 'expense',
                'supplier' => 'supplier',
                'carrier' => 'carrier',
                'shipment' => 'shipment',
                default => 'legacy',
            };

            return Transaction::create([
                'code' => $data['code'] ?? DefaultCodeController::getAccountCode('Transaction', $actor->account_id) ?? ('TRX-' . strtoupper(bin2hex(random_bytes(4)))),
                'title' => $data['title'] ?? null,
                'account_user_id' => $actor->id,
                'transaction_type' => $sourceType,
                'transaction_id' => $sourceId,
                'amount' => $amount,
                'direction' => $direction,
                'category' => $category,
                'supplier_id' => $data['supplier_id'] ?? null,
                'carrier_id' => $data['carrier_id'] ?? null,
                'transaction_type_id' => $transactionTypeId,
                'statut' => $statut,
            ]);
        });

        return response()->json(['statut' => 1, 'data' => $transactions]);
    }

    public function edit(Request $request, $id)
    {
        $transaction = $this->accountTransaction($id);
        return response()->json(['statut' => 1, 'data' => $this->format($transaction)]);
    }

    /** Transactions are ledger records; corrections go through payment reversal. */
    public function update(Request $requests, $id)
    {
        return response()->json([
            'statut' => 0,
            'data' => ['transaction' => ['Transactions are read-only; use the payment reversal action.']],
        ], 422);
    }

    public function destroy($id)
    {
        return response()->json([
            'statut' => 0,
            'data' => ['transaction' => ['Transactions are read-only; use the payment reversal action.']],
        ], 422);
    }

    protected function accountTransaction(int|string $id): Transaction
    {
        $accountUserIds = app(AccessPermissionService::class)->accountUserIdsFor(getAccountUser(), 'payments');
        return Transaction::whereIn('account_user_id', $accountUserIds)->findOrFail($id);
    }

    protected function format(Transaction $transaction): array
    {
        $source = null;
        try {
            $source = $transaction->source;
        } catch (\Throwable) {
            // Deleted shipment/order references remain visible as legacy history.
        }

        return [
            'id' => $transaction->id,
            'code' => $transaction->code,
            'title' => $transaction->title,
            'amount' => (float) $transaction->amount,
            'direction' => $transaction->direction,
            'category' => $transaction->category,
            'statut' => (int) $transaction->statut,
            'transaction_type' => $transaction->transaction_type,
            'transaction_id' => $transaction->transaction_id,
            'model' => $transaction->transaction_type ? class_basename($transaction->transaction_type) : null,
            'about' => $source?->code,
            'transaction_type_info' => $transaction->transactionType?->only(['id', 'code', 'title']),
            'user' => $transaction->accountUser?->user ? [
                'id' => $transaction->accountUser->id,
                'firstname' => $transaction->accountUser->user->firstname,
                'lastname' => $transaction->accountUser->user->lastname,
                'images' => $transaction->accountUser->user->images,
            ] : null,
            'created_at' => optional($transaction->created_at)->toISOString(),
        ];
    }
}
