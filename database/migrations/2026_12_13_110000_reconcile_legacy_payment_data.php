<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('payments', 'payment_type')) {
            return;
        }

        DB::transaction(function (): void {
            DB::table('payments')
                ->whereNull('payment_id')
                ->whereNull('payment_type')
                ->update([
                    'payment_type' => 'legacy',
                    'payee_type' => 'App\\Models\\AccountUser',
                    'payee_id' => DB::raw('account_user_id'),
                    'event_type' => 'created',
                ]);

            DB::table('payments')
                ->whereNotNull('payment_id')
                ->whereNull('payment_type')
                ->orderBy('id')
                ->eachById(function (object $payment): void {
                    $event = str_ends_with((string) $payment->code, 'UP')
                        ? 'updated'
                        : (str_ends_with((string) $payment->code, 'CR') ? 'created' : 'legacy');

                    DB::table('payments')->where('id', $payment->id)->update([
                        'payment_type' => 'audit',
                        'event_type' => $event,
                    ]);
                });

            DB::table('paymentables as pb')
                ->leftJoin('compensationables as cb', 'cb.id', '=', 'pb.compensationable_id')
                ->leftJoin('account_compensation as ac', 'ac.id', '=', 'cb.account_compensation_id')
                ->leftJoin('compensations as c', 'c.id', '=', 'ac.compensation_id')
                ->leftJoin('compensation_types as ct', 'ct.id', '=', 'c.compensation_type_id')
                ->select('pb.id', 'pb.paymentable_type', 'ct.code as type_code')
                ->orderBy('pb.id')
                ->each(function (object $line): void {
                    $type = match (true) {
                        str_contains((string) $line->paymentable_type, 'AccountUserOrderStatus') => 'commission',
                        $line->paymentable_type === 'App\\Models\\Expense' => 'expense',
                        $line->type_code === 'SAL' => 'salary',
                        $line->type_code === 'PRM' => 'bonus',
                        $line->type_code === 'COM' => 'commission',
                        default => 'legacy',
                    };

                    DB::table('paymentables')->where('id', $line->id)->update(['line_type' => $type]);
                });

            DB::table('transactions')
                ->whereNull('direction')
                ->update([
                    'direction' => DB::raw("CASE WHEN transaction_type_id = 1 THEN 'in' WHEN transaction_type_id = 2 THEN 'out' ELSE NULL END"),
                ]);

            DB::table('transactions')
                ->orderBy('id')
                ->eachById(function (object $transaction): void {
                    $category = match ($transaction->transaction_type) {
                        'App\\Models\\Payment' => 'payment',
                        'App\\Models\\Expense' => 'expense',
                        'App\\Models\\Supplier' => 'supplier',
                        'App\\Models\\Shipment' => DB::table('shipments')->where('id', $transaction->transaction_id)->exists()
                            ? 'shipment'
                            : 'legacy_orphan',
                        'App\\Models\\CashDrawerSession' => 'legacy_cash',
                        default => 'legacy',
                    };

                    if (empty($transaction->category)) {
                        DB::table('transactions')->where('id', $transaction->id)->update(['category' => $category]);
                    }
                });

            $duplicateGroups = DB::table('transactions')
                ->select('transaction_type', 'transaction_id', 'transaction_type_id', 'amount')
                ->where('transaction_type', 'App\\Models\\Payment')
                ->where('statut', 1)
                ->groupBy('transaction_type', 'transaction_id', 'transaction_type_id', 'amount')
                ->havingRaw('COUNT(*) > 1')
                ->get();

            foreach ($duplicateGroups as $group) {
                $duplicateIds = DB::table('transactions')
                    ->where('transaction_type', $group->transaction_type)
                    ->where('transaction_id', $group->transaction_id)
                    ->where('transaction_type_id', $group->transaction_type_id)
                    ->where('amount', $group->amount)
                    ->where('statut', 1)
                    ->orderBy('id')
                    ->pluck('id');

                foreach ($duplicateIds->slice(1) as $duplicateId) {
                    DB::table('transactions')->where('id', $duplicateId)->update([
                        'statut' => 0,
                        'category' => 'legacy_duplicate',
                    ]);
                }
            }

            $legacyExpenses = DB::table('expenses as e')
                ->whereNotExists(function ($query): void {
                    $query->select(DB::raw(1))
                        ->from('transactions as t')
                        ->whereColumn('t.transaction_id', 'e.id')
                        ->where('t.transaction_type', 'App\\Models\\Expense')
                        ->where('t.statut', 1);
                })
                ->get(['e.id', 'e.code', 'e.description', 'e.date', 'e.amount', 'e.account_user_id']);

            foreach ($legacyExpenses as $expense) {
                $paymentId = DB::table('payments')->insertGetId([
                    'code' => 'LEGACY-' . $expense->code,
                    'description' => $expense->description,
                    'payment_id' => null,
                    'date_debut' => $expense->date,
                    'date_end' => $expense->date,
                    'payment_method_id' => null,
                    'account_user_id' => $expense->account_user_id,
                    'statut' => 1,
                    'payment_type' => 'expense',
                    'payee_type' => null,
                    'payee_id' => null,
                    'batch_code' => 'LEGACY-EXPENSES',
                    'settlement_amount' => null,
                    'settlement_reference' => null,
                    'event_type' => 'created',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('paymentables')->insert([
                    'account_user_id' => $expense->account_user_id,
                    'paymentable_id' => $expense->id,
                    'paymentable_type' => 'App\\Models\\Expense',
                    'payment_id' => $paymentId,
                    'amount' => $expense->amount,
                    'commission' => $expense->amount,
                    'compensationable_id' => null,
                    'line_type' => 'expense',
                    'statut' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        // Reconciliation is intentionally not reversible: it preserves data
        // and only classifies legacy rows or creates a pending expense record.
    }
};
