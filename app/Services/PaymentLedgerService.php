<?php

namespace App\Services;

use App\Http\Controllers\DefaultCodeController;
use App\Models\AccountCarrier;
use App\Models\AccountUser;
use App\Models\AccountUserOrderStatus;
use App\Models\Order;
use App\Models\OrderComment;
use App\Models\Carrier;
use App\Models\AccountCompensation;
use App\Models\Compensationable;
use App\Models\CompensationType;
use App\Models\Compensation;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\Paymentable;
use App\Models\PaymentMethod;
use App\Models\Supplier;
use App\Models\Transaction;
use App\Services\AccessPermissionService;
use App\Support\DateRangeNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;

/**
 * Payment documents, payable lines, settlements and their ledger movements.
 *
 * This service deliberately uses the existing payments/paymentables/transactions
 * tables. It is the single place where a payment becomes a financial movement.
 */
class PaymentLedgerService
{
    public const STATUS_DRAFT = 0;
    public const STATUS_APPROVED = 1;
    public const STATUS_PAID = 2;
    public const STATUS_PARTIAL = 3;
    public const STATUS_CANCELLED = 4;

    public function actor(): AccountUser
    {
        $actor = getAccountUser();

        if (!$actor) {
            throw ValidationException::withMessages(['account' => 'No active account context.']);
        }

        return $actor;
    }

    public function accountId(): int
    {
        return (int) $this->actor()->account_id;
    }

    public function assertAccountUserForController(int $accountUserId): void
    {
        $this->assertAccountUserId($accountUserId);
    }

    /** @return array<int, int> */
    public function accountUserIds(string $module = 'payments'): array
    {
        return app(AccessPermissionService::class)->accountUserIdsFor($this->actor(), $module);
    }

    public function scopeForAccount(Builder $query): Builder
    {
        return $query->whereIn('account_user_id', $this->accountUserIds());
    }

    public function findDocument(int|string $id, bool $lock = false): Payment
    {
        $query = Payment::query()->whereNull('payment_id');

        if ($lock) {
            $query->lockForUpdate();
        }

        $payment = $this->scopeForAccount($query)->find($id);

        if (!$payment) {
            throw ValidationException::withMessages(['payment' => 'Payment not found in the current account.']);
        }

        return $payment;
    }

    public function createDocument(array $data): Payment
    {
        return DB::transaction(function () use ($data) {
            $actor = $this->actor();
            $payeeType = $this->normalisePayeeType($data['payee_type'] ?? null, $data['payment_type'] ?? 'manual');
            $payeeId = isset($data['payee_id']) ? (int) $data['payee_id'] : null;
            $this->assertPayeeBelongsToAccount($payeeType, $payeeId);

            $beneficiaryAccountUserId = $payeeType === AccountUser::class && $payeeId
                ? $payeeId
                : (int) ($data['account_user_id'] ?? $actor->id);

            $this->assertAccountUserId($beneficiaryAccountUserId);

            $payment = Payment::create([
                'code' => $data['code'] ?? DefaultCodeController::getAccountCode('Payment', $this->accountId()),
                'description' => $data['description'] ?? null,
                'payment_id' => null,
                'date_debut' => $data['date_debut'] ?? $data['start_date'] ?? now()->toDateString(),
                'date_end' => $data['date_end'] ?? $data['end_date'] ?? now()->toDateString(),
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'account_user_id' => $beneficiaryAccountUserId,
                'statut' => (int) ($data['statut'] ?? self::STATUS_DRAFT),
                'payment_type' => $data['payment_type'] ?? 'manual',
                'payee_type' => $payeeType,
                'payee_id' => $payeeId,
                'batch_code' => $data['batch_code'] ?? null,
                'event_type' => 'created',
            ]);

            $this->appendAudit($payment, 'created', 'Payment document created.');

            return $payment->fresh(['paymentables', 'settlements', 'auditEvents', 'payee']);
        });
    }

    public function updateDocument(Payment $payment, array $data): Payment
    {
        $this->assertRootDocument($payment);
        $this->assertEditable($payment);

        if (in_array((int) $payment->statut, [self::STATUS_PAID, self::STATUS_CANCELLED], true)) {
            throw ValidationException::withMessages(['payment' => 'A paid or cancelled payment can only be corrected by reversal.']);
        }

        return DB::transaction(function () use ($payment, $data) {
            $payment->update(array_filter([
                'description' => $data['description'] ?? null,
                'date_debut' => $data['date_debut'] ?? $data['start_date'] ?? null,
                'date_end' => $data['date_end'] ?? $data['end_date'] ?? null,
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'batch_code' => $data['batch_code'] ?? null,
                'event_type' => 'updated',
            ], static fn ($value) => $value !== null));

            if (isset($data['line_ids'])) {
                $this->attachLines($payment, (array) $data['line_ids']);
            }

            $this->appendAudit($payment, 'updated', 'Payment document updated.');

            return $payment->fresh(['paymentables', 'settlements', 'auditEvents', 'payee']);
        });
    }

    public function addLine(Payment $payment, array $line): Paymentable
    {
        $this->assertRootDocument($payment);
        $this->assertEditable($payment);

        $lineType = $this->normaliseLineType($line['line_type'] ?? $line['type'] ?? null);
        $sourceType = $line['paymentable_type'] ?? null;
        $sourceId = isset($line['paymentable_id']) ? (int) $line['paymentable_id'] : null;

        if (!$sourceType || !$sourceId) {
            $sourceType = $payment->payee_type ?: AccountUser::class;
            $sourceId = (int) ($payment->payee_id ?: $payment->account_user_id);
        }

        if ($lineType === 'commission' && $sourceType !== AccountUser::class && ($this->sourceIsAttachedToPayment($sourceType, $sourceId, $payment->id)
            || $this->sourceIsAlreadyPaid($sourceType, $sourceId, $payment->id))) {
            throw ValidationException::withMessages([
                'line' => 'This commission source is already attached to another payment.',
            ]);
        }

        $amount = $this->decimal($line['amount'] ?? $line['line_amount'] ?? 0);
        $lineAmount = $this->decimal($line['line_amount'] ?? $line['commission'] ?? $amount);

        if ($lineType === 'deduction' && $lineAmount > 0) {
            $lineAmount *= -1;
        }

        $isManualOverride = array_key_exists('is_manual_override', $line)
            ? (bool) $line['is_manual_override']
            : ($lineType === 'salary' && empty($line['compensationable_id']));
        $baseAmount = array_key_exists('base_amount', $line) && $line['base_amount'] !== null
            ? $this->decimal($line['base_amount'])
            : ($lineType === 'salary' && $amount > 0 ? $amount : null);

        $this->assertAccountUserId((int) ($line['account_user_id'] ?? $payment->account_user_id));
        return Paymentable::create([
            'account_user_id' => (int) ($line['account_user_id'] ?? $payment->account_user_id),
            'paymentable_id' => $sourceId,
            'paymentable_type' => $sourceType,
            'payment_id' => $payment->id,
            'amount' => $amount,
            'base_amount' => $baseAmount,
            'is_manual_override' => $isManualOverride,
            'commission' => $lineAmount,
            'compensationable_id' => $line['compensationable_id'] ?? null,
            'statut' => (int) ($line['statut'] ?? 1),
            'line_type' => $lineType,
        ]);
    }

    public function ensureSalaryLine(Payment $payment, int $accountUserId, ?float $amount = null): Paymentable
    {
        $this->assertAccountUserId($accountUserId);

        $existing = $payment->paymentables()->where('line_type', 'salary')->first();
        if ($existing) {
            return $existing;
        }

        $accountUser = AccountUser::findOrFail($accountUserId);
        $salaryTypeIds = CompensationType::where(function ($query) {
            $query->where('code', 'SAL')->orWhere('code', 'LIKE', '%SAL%');
        })->pluck('id');
        $salaryCompensationIds = Compensation::whereIn('compensation_type_id', $salaryTypeIds)->pluck('id');
        $ruleIds = AccountCompensation::whereIn('compensation_id', $salaryCompensationIds)
            ->where('statut', 1)->whereIn('account_user_id', $this->accountUserIds())->pluck('id');
        $date = Carbon::parse($payment->date_end)->toDateString();
        $candidates = Compensationable::whereIn('account_compensation_id', $ruleIds)->where('statut', 1)
            ->where(fn ($q) => $q->whereNull('effective_date')->orWhere('effective_date', '<=', $date))
            ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', Carbon::parse($payment->date_debut)->toDateString()))
            ->latest('effective_date')->latest('id')->get();
        $roleIds = $accountUser->roles()->pluck('id')->all();
        $compensationable = $candidates->first(fn ($c) => $c->compensationable_type === AccountUser::class && (int) $c->compensationable_id === $accountUserId)
            ?? $candidates->first(fn ($c) => $c->compensationable_type === 'App\\Models\\Role' && in_array($c->compensationable_id, $roleIds))
            ?? $candidates->first(function ($c) use ($candidates) {
                return !$c->compensationable_type && !$candidates->contains(fn ($target) => $target->account_compensation_id === $c->account_compensation_id
                    && in_array($target->compensationable_type, [AccountUser::class, 'App\\Models\\Role'], true));
            });

        $lineAmount = $amount !== null ? $this->decimal($amount) : $this->decimal($compensationable?->amount);

        return $this->addLine($payment, [
            'line_type' => 'salary',
            'paymentable_type' => AccountUser::class,
            'paymentable_id' => $accountUserId,
            'account_user_id' => $accountUserId,
            'compensationable_id' => $amount === null ? $compensationable?->id : null,
            'amount' => $lineAmount,
            'base_amount' => $lineAmount,
            'is_manual_override' => $amount !== null,
            'line_amount' => $lineAmount,
        ]);
    }

    /**
     * Attach existing, unallocated legacy/source lines to a payment.
     * @param array<int, int|string> $lineIds
     */
    public function attachLines(Payment $payment, array $lineIds): Payment
    {
        $this->assertRootDocument($payment);
        $this->assertEditable($payment);
        $ids = collect($lineIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return $payment;
        }

        $lines = Paymentable::whereIn('id', $ids)
            ->whereIn('account_user_id', $this->accountUserIds())
            ->lockForUpdate()->get();

        if ($lines->count() !== $ids->count()) {
            throw ValidationException::withMessages(['line_ids' => 'One or more payment lines are outside the current account.']);
        }

        foreach ($lines as $line) {
            if ($payment->payee_type === AccountUser::class && (int) $line->account_user_id !== (int) $payment->payee_id) {
                throw ValidationException::withMessages(['line_ids' => 'Cette ligne appartient à un autre bénéficiaire.']);
            }
            if ($line->payment_id && (int) $line->payment_id !== (int) $payment->id) {
                throw ValidationException::withMessages(['line_ids' => "Payment line {$line->id} is already allocated."]);
            }
            if (($line->line_type ?: $this->inferLineTypeFromPaymentable($line)) === 'commission'
                && ($this->sourceIsAttachedToPayment($line->paymentable_type, $line->paymentable_id, $payment->id, $line->id)
                    || $this->sourceIsAlreadyPaid($line->paymentable_type, $line->paymentable_id, $payment->id, $line->id))) {
                throw ValidationException::withMessages(['line_ids' => "Commission line {$line->id} is already paid."]);
            }
            $line->update([
                'payment_id' => $payment->id,
                'statut' => $payment->statut ?: 1,
                'line_type' => $line->line_type ?: $this->inferLineTypeFromPaymentable($line),
            ]);
        }

        return $payment->fresh('paymentables');
    }

    public function calculate(Payment $payment): Payment
    {
        $this->assertRootDocument($payment);
        $this->assertEditable($payment);

        return DB::transaction(function () use ($payment) {
            $payment->load(['paymentables.compensationable.accountCompensation.compensation.compensationType', 'paymentables.compensationable.accountCompensation.defaultCompensations.comparisonOperator']);

            $beneficiaryId = ($payment->payee_type === AccountUser::class && $payment->payee_id)
                ? (int) $payment->payee_id
                : (int) $payment->account_user_id;

            $commissionCompIds = $payment->paymentables
                ->filter(fn (Paymentable $line) => ($line->line_type ?: $this->inferLineTypeFromPaymentable($line)) === 'commission' && $line->compensationable_id)
                ->pluck('compensationable_id')
                ->unique()
                ->values()
                ->all();

            $periodGroupCounts = [];
            if ($commissionCompIds !== []) {
                $periodStart = Carbon::parse($payment->date_debut)->toDateString();
                $periodEnd = Carbon::parse($payment->date_end)->toDateString();

                $periodGroupCounts = DB::table('paymentables as pl')
                    ->join('payments as p', 'p.id', '=', 'pl.payment_id')
                    ->whereIn('pl.compensationable_id', $commissionCompIds)
                    ->whereNull('pl.deleted_at')
                    ->where(fn ($q) => $q->where('pl.line_type', 'commission')->orWhereNull('pl.line_type'))
                    ->whereNull('p.payment_id')
                    ->whereNull('p.deleted_at')
                    ->where(fn ($q) => $q->whereNull('p.statut')->orWhere('p.statut', '!=', self::STATUS_CANCELLED))
                    ->where(function ($q) use ($beneficiaryId) {
                        $q->where(fn ($sub) => $sub->where('p.payee_type', AccountUser::class)->where('p.payee_id', $beneficiaryId))
                            ->orWhere(fn ($sub) => $sub->whereNull('p.payee_id')->where('p.account_user_id', $beneficiaryId));
                    })
                    ->where(function ($q) use ($payment, $periodStart, $periodEnd) {
                        $q->where('p.id', $payment->id)
                            ->orWhere(fn ($ov) => $ov->whereDate('p.date_debut', '<=', $periodEnd)->whereDate('p.date_end', '>=', $periodStart));
                    })
                    ->groupBy('pl.compensationable_id')
                    ->selectRaw('pl.compensationable_id, COUNT(DISTINCT pl.id) as cnt')
                    ->pluck('cnt', 'compensationable_id')
                    ->all();
            }

            $accountUsersCache = [];

            foreach ($payment->paymentables as $line) {
                $type = $line->line_type ?: $this->inferLineTypeFromPaymentable($line);
                $amount = $this->decimal($line->amount);
                $lineAmount = $this->decimal($line->commission);
                $compensationable = $line->compensationable;
                $updates = [
                    'line_type' => $type,
                ];

                if ($type === 'salary') {
                    if (!(bool) $line->is_manual_override) {
                        $baseSalary = $this->decimal($line->base_amount) > 0
                            ? $this->decimal($line->base_amount)
                            : ($this->decimal($compensationable?->amount) > 0
                                ? $this->decimal($compensationable?->amount)
                                : ($lineAmount != 0.0 ? $lineAmount : $amount));

                        if ($line->base_amount === null && $baseSalary > 0) {
                            $updates['base_amount'] = $baseSalary;
                        }

                        $salaryBeneficiaryId = ($payment->payee_type === AccountUser::class && $payment->payee_id)
                            ? (int) $payment->payee_id
                            : (int) $line->account_user_id;

                        if (!array_key_exists($salaryBeneficiaryId, $accountUsersCache)) {
                            $accountUsersCache[$salaryBeneficiaryId] = AccountUser::find($salaryBeneficiaryId);
                        }
                        $salaryUser = $accountUsersCache[$salaryBeneficiaryId];

                        $effectiveStart = Carbon::parse($payment->date_debut)->startOfDay();
                        $effectiveEnd = Carbon::parse($payment->date_end)->startOfDay();

                        if ($salaryUser?->hired_at) {
                            $hiredAt = Carbon::parse($salaryUser->hired_at)->startOfDay();
                            if ($hiredAt->gt($effectiveStart)) {
                                $effectiveStart = $hiredAt;
                            }
                        }
                        if ($salaryUser?->terminated_at) {
                            $terminatedAt = Carbon::parse($salaryUser->terminated_at)->startOfDay();
                            if ($terminatedAt->lt($effectiveEnd)) {
                                $effectiveEnd = $terminatedAt;
                            }
                        }

                        if ($effectiveStart->gt($effectiveEnd)) {
                            $lineAmount = 0.00;
                        } else {
                            $lineAmount = $baseSalary > 0
                                ? $this->prorateSalary($baseSalary, $effectiveStart, $effectiveEnd)
                                : 0.00;
                        }
                    }
                } elseif ($type === 'commission') {
                    $tierCount = $line->compensationable_id
                        ? (int) ($periodGroupCounts[$line->compensationable_id] ?? 1)
                        : 1;
                    $ruleAmount = $this->commissionFromRule($compensationable, $tierCount);
                    if ($ruleAmount !== null) {
                        $lineAmount = $ruleAmount;
                    }
                } elseif ($type === 'deduction') {
                    $lineAmount = $lineAmount > 0 ? -$lineAmount : $lineAmount;
                } elseif ($lineAmount == 0.0 && $amount != 0.0) {
                    $lineAmount = $amount;
                }

                $updates['commission'] = $lineAmount;
                $line->update($updates);
            }

            $payment->update([
                'event_type' => 'calculated',
                'statut' => $payment->statut === self::STATUS_DRAFT ? self::STATUS_DRAFT : $payment->statut,
            ]);
            $this->appendAudit($payment, 'calculated', 'Payment lines calculated from compensation rules.');

            return $payment->fresh(['paymentables.compensationable.accountCompensation.compensation.compensationType', 'settlements', 'auditEvents', 'payee']);
        });
    }

    public function approve(Payment $payment): Payment
    {
        $this->assertRootDocument($payment);

        if ((int) $payment->statut === self::STATUS_CANCELLED) {
            throw ValidationException::withMessages(['payment' => 'A cancelled payment cannot be approved.']);
        }

        if ($this->paidAmount($payment) > 0) {
            return $payment->fresh();
        }
        if ($this->totalAmount($payment) <= 0) {
            throw ValidationException::withMessages(['payment' => 'Le montant à valider doit être positif.']);
        }
        $payment->update(['statut' => self::STATUS_APPROVED, 'event_type' => 'approved']);
        $this->appendAudit($payment, 'approved', 'Payment approved for settlement.');

        return $payment->fresh(['paymentables', 'settlements', 'auditEvents', 'payee']);
    }

    public function settle(Payment $payment, array $data): Payment
    {
        $this->assertRootDocument($payment);

        return DB::transaction(function () use ($payment, $data) {
            $payment = $this->findDocument($payment->id, true);
            $reference = trim((string) ($data['settlement_reference'] ?? $data['reference'] ?? ''));
            $amount = $this->decimal($data['settlement_amount'] ?? $data['amount'] ?? 0);

            if ($reference === '') {
                throw ValidationException::withMessages(['settlement_reference' => 'A unique settlement reference is required.']);
            }

            $existing = Payment::where('settlement_reference', $reference)->first();
            if ($existing) {
                if ((int) $existing->payment_id !== (int) $payment->id) {
                    throw ValidationException::withMessages(['settlement_reference' => 'This settlement reference belongs to another payment.']);
                }

                return $payment->fresh(['paymentables', 'settlements', 'auditEvents', 'payee']);
            }

            if ((int) $payment->statut === self::STATUS_CANCELLED) {
                throw ValidationException::withMessages(['payment' => 'A cancelled payment cannot be settled.']);
            }

            if (!in_array((int) $payment->statut, [self::STATUS_APPROVED, self::STATUS_PARTIAL, self::STATUS_PAID], true)) {
                throw ValidationException::withMessages(['payment' => 'Validez le document avant de payer.']);
            }
            if (!PaymentMethod::whereKey($data['payment_method_id'] ?? 0)->exists()) {
                throw ValidationException::withMessages(['payment_method_id' => 'Sélectionnez un moyen de paiement valide.']);
            }

            $total = $this->totalAmount($payment);
            $paid = $this->paidAmount($payment);
            $remaining = round($total - $paid, 2);

            if (!isset($data['settlement_amount']) && !isset($data['amount'])) {
                $amount = $remaining;
            }
            if ($amount <= 0 || $amount > $remaining) {
                throw ValidationException::withMessages(['settlement_amount' => 'Settlement amount must be greater than zero and not exceed the remaining balance.']);
            }
            if (empty($data['payment_method_id'])) {
                throw ValidationException::withMessages(['payment_method_id' => 'A payment method is required.']);
            }

            $actor = $this->actor();
            $settlement = Payment::create([
                'code' => $payment->code . '-SET-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8)),
                'description' => $data['description'] ?? "Settlement of {$payment->code}",
                'payment_id' => $payment->id,
                'date_debut' => $payment->date_debut,
                'date_end' => $payment->date_end,
                'payment_method_id' => (int) $data['payment_method_id'],
                'account_user_id' => $actor->id,
                'statut' => self::STATUS_APPROVED,
                'payment_type' => 'settlement',
                'payee_type' => $payment->payee_type,
                'payee_id' => $payment->payee_id,
                'batch_code' => $payment->batch_code,
                'settlement_amount' => $amount,
                'settlement_reference' => $reference,
                'event_type' => 'settled',
            ]);

            $transaction = Transaction::where('transaction_type', Payment::class)
                ->where('transaction_id', $settlement->id)
                ->where('statut', 1)
                ->first();

            if (!$transaction) {
                $transaction = Transaction::create([
                    'code' => DefaultCodeController::getAccountCode('Transaction', $this->accountId()),
                    'title' => $settlement->description,
                    'account_user_id' => $actor->id,
                    'transaction_type' => Payment::class,
                    'transaction_id' => $settlement->id,
                    'amount' => $amount,
                    'direction' => 'out',
                    'category' => $payment->payment_type ?: 'payment',
                    'transaction_type_id' => 2,
                    'supplier_id' => $payment->payee_type === Supplier::class ? $payment->payee_id : null,
                    'carrier_id' => $this->carrierId($payment),
                    'statut' => 1,
                ]);
            }

            $newPaid = round($paid + $amount, 2);
            $newStatus = $newPaid >= $total ? self::STATUS_PAID : self::STATUS_PARTIAL;
            $payment->update([
                'statut' => $newStatus,
                'event_type' => 'settled',
            ]);
            $this->appendAudit($payment, 'settled', "Settlement {$settlement->code} posted for {$amount}.");

            return $payment->fresh(['paymentables', 'settlements', 'auditEvents', 'payee']);
        });
    }

    public function reverse(Payment $payment, array $data = []): Payment
    {
        $this->assertRootDocument($payment);

        return DB::transaction(function () use ($payment, $data) {
            $payment = $this->findDocument($payment->id, true);
            $settlementId = isset($data['settlement_id']) ? (int) $data['settlement_id'] : null;
            $settlement = $payment->settlements()->where('statut', '!=', 0)
                ->when($settlementId, fn ($query) => $query->whereKey($settlementId))
                ->orderByDesc('id')->first();

            if (!$settlement) {
                throw ValidationException::withMessages(['settlement' => 'No active settlement is available for reversal.']);
            }

            if (str_starts_with((string) $settlement->settlement_reference, 'LEGACY-EXPENSE-')) {
                throw ValidationException::withMessages([
                    'settlement' => 'Historical carry-over settlements from legacy expense transactions cannot be reversed here.',
                ]);
            }

            $reference = 'REVERSAL:' . $settlement->id;
            if (Payment::where('settlement_reference', $reference)->exists()) {
                return $payment->fresh(['paymentables', 'settlements', 'auditEvents', 'payee']);
            }

            $actor = $this->actor();
            $reversal = Payment::create([
                'code' => $payment->code . '-REV-' . $settlement->id,
                'description' => $data['description'] ?? "Reversal of {$settlement->code}",
                'payment_id' => $payment->id,
                'date_debut' => $payment->date_debut,
                'date_end' => $payment->date_end,
                'payment_method_id' => $settlement->payment_method_id,
                'account_user_id' => $actor->id,
                'statut' => self::STATUS_APPROVED,
                'payment_type' => 'audit',
                'payee_type' => $payment->payee_type,
                'payee_id' => $payment->payee_id,
                'batch_code' => $payment->batch_code,
                'settlement_amount' => -$this->decimal($settlement->settlement_amount),
                'settlement_reference' => $reference,
                'event_type' => 'reversed',
            ]);

            Transaction::create([
                'code' => DefaultCodeController::getAccountCode('Transaction', $this->accountId()),
                'title' => $reversal->description,
                'account_user_id' => $actor->id,
                'transaction_type' => Payment::class,
                'transaction_id' => $reversal->id,
                'amount' => $this->decimal($settlement->settlement_amount),
                'direction' => 'in',
                'category' => 'reversal',
                'transaction_type_id' => 1,
                'supplier_id' => $payment->payee_type === Supplier::class ? $payment->payee_id : null,
                'carrier_id' => $this->carrierId($payment),
                'statut' => 1,
            ]);

            $paid = $this->paidAmount($payment->fresh());
            $payment->update([
                'statut' => $paid <= 0 ? self::STATUS_APPROVED : self::STATUS_PARTIAL,
                'event_type' => 'reversed',
            ]);
            $this->appendAudit($payment, 'reversed', "Settlement {$settlement->code} reversed.");

            return $payment->fresh(['paymentables', 'settlements', 'auditEvents', 'payee']);
        });
    }

    public function totalAmount(Payment $payment): float
    {
        $payment->loadMissing('paymentables');
        return round((float) $payment->paymentables->sum('commission'), 2);
    }

    public function paidAmount(Payment $payment): float
    {
        $payment->loadMissing(['settlements', 'auditEvents', 'ledgerTransactions']);
        $settled = (float) $payment->settlements->where('statut', '!=', 0)->sum('settlement_amount');
        $reversed = (float) $payment->auditEvents->where('event_type', 'reversed')->where('statut', '!=', 0)->sum('settlement_amount');
        $legacy = $payment->ledgerTransactions->where('statut', 1)->where('category', '!=', 'legacy_duplicate')
            ->sum(fn ($movement) => $movement->direction === 'in' ? -(float) $movement->amount : (float) $movement->amount);
        return round($settled + $reversed + $legacy, 2);
    }

    public function format(Payment $payment): array
    {
        $payment->loadMissing(['paymentables.paymentable', 'paymentables.compensationable.accountCompensation.compensation.compensationType', 'settlements.paymentMethod', 'auditEvents', 'payee']);
        $total = $this->totalAmount($payment);
        $paid = $this->paidAmount($payment);

        return [
            'id' => $payment->id,
            'code' => $payment->code,
            'description' => $payment->description,
            'payment_type' => $payment->payment_type ?: 'legacy',
            'payee_type' => $payment->payee_type,
            'payee_id' => $payment->payee_id,
            'payee' => $this->formatPayee($payment->payee, $payment->payee_type),
            'batch_code' => $payment->batch_code,
            'date_debut' => optional($payment->date_debut)->format('Y-m-d'),
            'date_end' => optional($payment->date_end)->format('Y-m-d'),
            'payment_method_id' => $payment->payment_method_id,
            'statut' => (int) $payment->statut === self::STATUS_CANCELLED ? self::STATUS_CANCELLED
                : ($paid > 0 ? ($paid >= $total ? self::STATUS_PAID : self::STATUS_PARTIAL) : (int) $payment->statut),
            'created_at' => optional($payment->created_at)->toISOString(),
            'event_type' => $payment->event_type ?: 'created',
            'total_amount' => $total,
            'paid_amount' => $paid,
            'remaining_amount' => round($total - $paid, 2),
            'amount' => $total,
            'commission_calculation' => OrderCommissionService::snapshot($payment),
            'paymentables' => $payment->paymentables->map(fn (Paymentable $line) => [
                'id' => $line->id,
                'line_type' => $line->line_type ?: $this->inferLineTypeFromPaymentable($line),
                'amount' => $this->decimal($line->amount),
                'line_amount' => $this->decimal($line->commission),
                'commission' => $this->decimal($line->commission),
                'paymentable_id' => $line->paymentable_id,
                'paymentable_type' => $line->paymentable_type,
                'compensationable_id' => $line->compensationable_id,
                'statut' => (int) $line->statut,
                'order' => $this->formatOrderSource($line),
            ])->values()->all(),
            'settlements' => $payment->settlements->map(fn (Payment $settlement) => [
                'id' => $settlement->id,
                'code' => $settlement->code,
                'amount' => $this->decimal($settlement->settlement_amount),
                'reference' => $settlement->settlement_reference,
                'payment_method_id' => $settlement->payment_method_id,
                'payment_method_title' => $settlement->paymentMethod?->title,
                'is_legacy_carryover' => str_starts_with((string) $settlement->settlement_reference, 'LEGACY-EXPENSE-'),
                'created_at' => optional($settlement->created_at)->toISOString(),
                'statut' => (int) $settlement->statut,
                'reversed' => $payment->auditEvents->contains('settlement_reference', 'REVERSAL:' . $settlement->id),
            ])->values()->all(),
        ];
    }

    public function history(Payment $payment): array
    {
        $this->assertRootDocument($payment);
        return $payment->childPayments()->orderBy('id')->get()->map(fn (Payment $event) => [
            'id' => $event->id,
            'code' => $event->code,
            'payment_type' => $event->payment_type,
            'event_type' => $event->event_type,
            'description' => $this->auditDescription($event),
            'settlement_amount' => $this->decimal($event->settlement_amount),
            'settlement_reference' => $event->settlement_reference,
            'payment_method_id' => $event->payment_method_id,
            'statut' => (int) $event->statut,
            'created_at' => optional($event->created_at)->toISOString(),
        ])->all();
    }

    public function movementsQuery(Request $request): Builder
    {
        $query = Transaction::query()
            ->whereIn('account_user_id', $this->accountUserIds())
            ->with(['transactionType', 'accountUser.user']);
        if ($request->filled('search')) {
            $query->where(fn ($q) => $q->where('code', 'like', '%' . $request->input('search') . '%')
                ->orWhere('title', 'like', '%' . $request->input('search') . '%'));
        }
        [$startDate, $endDate] = DateRangeNormalizer::normalize(
            $request->input('start_date'),
            $request->input('end_date'),
        );
        if ($startDate) $query->where('created_at', '>=', $startDate);
        if ($endDate) $query->where('created_at', '<=', $endDate);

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

        return $query;
    }

    public function movements(Request $request): array
    {
        $query = $this->movementsQuery($request);

        return $query->latest('id')->paginate(
            (int) $request->input('per_page', $request->input('pagination.per_page', 25)),
            ['*'],
            'page',
            $request->has('page')
                ? max(1, (int) $request->input('page'))
                : max(1, (int) $request->input('pagination.current_page', 0) + 1)
        )->through(function (Transaction $transaction) {
            $source = null;
            try {
                $source = $transaction->source;
            } catch (\Throwable) {
                // Legacy polymorphic rows can reference deleted models.
            }

            return [
                'id' => $transaction->id,
                'code' => $transaction->code,
                'title' => $transaction->title,
                'amount' => $this->decimal($transaction->amount),
                'direction' => $transaction->direction,
                'category' => $transaction->category,
                'statut' => (int) $transaction->statut,
                'transaction_type' => $transaction->transaction_type,
                'transaction_id' => $transaction->transaction_id,
                'source_code' => $source?->code,
                'created_at' => optional($transaction->created_at)->toISOString(),
            ];
        })->toArray();
    }

    public function appendAudit(Payment $payment, string $eventType, string $description): Payment
    {
        $actor = $this->actor();

        return Payment::create([
            'code' => $payment->code . '-AUD-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)),
            'description' => $description,
            'payment_id' => $payment->id,
            'date_debut' => $payment->date_debut,
            'date_end' => $payment->date_end,
            'payment_method_id' => $payment->payment_method_id,
            'account_user_id' => $actor->id,
            'statut' => $payment->statut,
            'payment_type' => 'audit',
            'payee_type' => $payment->payee_type,
            'payee_id' => $payment->payee_id,
            'batch_code' => $payment->batch_code,
            'event_type' => $eventType,
        ]);
    }

    private function auditDescription(Payment $event): ?string
    {
        $snapshot = json_decode($event->description ?? '', true);
        if (!is_array($snapshot) || ($snapshot['kind'] ?? null) !== 'order_commission') return $event->description;
        return 'Commission par commande ' . ($snapshot['basis'] === 'delivered' ? 'livrée' : 'confirmée')
            . ' · ' . $snapshot['rate'] . ' DH · du ' . $snapshot['from'] . ' au ' . $snapshot['to'];
    }

    protected function assertRootDocument(Payment $payment): void
    {
        if ($payment->payment_id !== null) {
            throw ValidationException::withMessages(['payment' => 'This operation requires a root payment document.']);
        }

        if (!in_array((int) $payment->account_user_id, $this->accountUserIds(), true)) {
            throw ValidationException::withMessages(['payment' => 'Payment is outside the current account.']);
        }
    }

    public function assertEditable(Payment $payment): void
    {
        if ((int) $payment->statut === self::STATUS_CANCELLED || $this->paidAmount($payment) > 0) {
            throw ValidationException::withMessages(['payment' => 'Un document déjà réglé est figé. Utilisez une annulation de règlement.']);
        }
    }

    private function carrierId(Payment $payment): ?int
    {
        return $payment->payee_type === AccountCarrier::class
            ? AccountCarrier::whereKey($payment->payee_id)->value('carrier_id')
            : ($payment->payee_type === Carrier::class ? (int) $payment->payee_id : null);
    }

    protected function assertAccountUserId(int $accountUserId): void
    {
        if (!in_array($accountUserId, $this->accountUserIds(), true)) {
            throw ValidationException::withMessages(['payee_id' => 'Beneficiary is outside the current account.']);
        }
    }

    protected function assertPayeeBelongsToAccount(?string $type, ?int $id): void
    {
        if (!$type || !$id) {
            return;
        }

        $valid = match ($type) {
            AccountUser::class => AccountUser::where('id', $id)->where('account_id', $this->accountId())->exists(),
            Supplier::class => Supplier::where('id', $id)->where('account_id', $this->accountId())->exists(),
            Carrier::class => Carrier::where('id', $id)->where('account_id', $this->accountId())->exists(),
            AccountCarrier::class => AccountCarrier::where('id', $id)->where('account_id', $this->accountId())->exists(),
            default => false,
        };

        if (!$valid) {
            throw ValidationException::withMessages(['payee_id' => 'Payee is outside the current account or does not exist.']);
        }
    }

    protected function normalisePayeeType(?string $type, string $paymentType): ?string
    {
        if (!$type) {
            return $paymentType === 'payroll' ? AccountUser::class : null;
        }

        return match (strtolower($type)) {
            'user', 'accountuser', 'account_user' => AccountUser::class,
            'supplier' => Supplier::class,
            'carrier' => Carrier::class,
            'accountcarrier', 'account_carrier' => AccountCarrier::class,
            default => str_contains($type, '\\') ? $type : null,
        };
    }

    protected function normaliseLineType(?string $type): string
    {
        $type = strtolower((string) $type);
        return in_array($type, ['salary', 'commission', 'bonus', 'deduction', 'expense', 'supplier', 'carrier', 'adjustment'], true)
            ? $type
            : 'adjustment';
    }

    protected function inferLineTypeFromPaymentable(Paymentable $line): string
    {
        if ($line->paymentable_type === Expense::class) {
            return 'expense';
        }
        if ($line->paymentable_type === Supplier::class) {
            return 'supplier';
        }
        if (in_array($line->paymentable_type, [Carrier::class, AccountCarrier::class], true)) {
            return 'carrier';
        }
        $code = strtoupper((string) optional($line->compensationable?->accountCompensation?->compensation?->compensationType)->code);
        return match (true) {
            str_contains($code, 'SAL') => 'salary',
            str_contains($code, 'COM') => 'commission',
            str_contains($code, 'PRM'), str_contains($code, 'BON') => 'bonus',
            default => 'adjustment',
        };
    }

    protected function sourceIsAlreadyPaid(?string $sourceType, ?int $sourceId, int $exceptPaymentId, ?int $exceptLineId = null): bool
    {
        if (!$sourceType || !$sourceId) {
            return false;
        }

        if ($orderId = OrderCommissionService::sourceOrderId($sourceType, $sourceId)) {
            return (bool) OrderCommissionService::reservations([$orderId], $this->accountId(), $exceptPaymentId, null, $exceptLineId);
        }

        return Paymentable::where('paymentable_type', $sourceType)
            ->where('paymentable_id', $sourceId)
            ->where('line_type', 'commission')
            ->when($exceptLineId, fn ($query) => $query->where('id', '!=', $exceptLineId))
            ->whereNotNull('payment_id')
            ->whereHas('payment', fn ($query) => $query->whereNull('payment_id')->where('statut', '!=', self::STATUS_CANCELLED)->where('id', '!=', $exceptPaymentId))
            ->exists();
    }

    protected function sourceIsAttachedToPayment(?string $sourceType, ?int $sourceId, int $paymentId, ?int $exceptLineId = null): bool
    {
        if (!$sourceType || !$sourceId) {
            return false;
        }

        if ($orderId = OrderCommissionService::sourceOrderId($sourceType, $sourceId)) {
            return (bool) OrderCommissionService::reservations([$orderId], $this->accountId(), null, $paymentId, $exceptLineId);
        }

        return Paymentable::where('paymentable_type', $sourceType)
            ->where('paymentable_id', $sourceId)
            ->where('line_type', 'commission')
            ->where('payment_id', $paymentId)
            ->when($exceptLineId, fn ($query) => $query->where('id', '!=', $exceptLineId))
            ->exists();
    }

    protected function formatOrderSource(Paymentable $line): ?array
    {
        if (!in_array($line->paymentable_type, [Order::class, OrderComment::class, AccountUserOrderStatus::class], true)) return null;
        $source = $line->paymentable;
        $order = $source instanceof Order ? $source : $source?->order;
        if (!$order) return null;
        return [
            'id' => $order->id, 'code' => $order->code,
            'eligible_at' => $source instanceof Order ? null : $source?->created_at?->toISOString(),
        ];
    }

    protected function commissionFromRule(?Compensationable $compensationable, int $sourceCount): ?float
    {
        if (!$compensationable?->accountCompensation) {
            return null;
        }

        $rules = $compensationable->accountCompensation->defaultCompensations;
        if ($rules->isEmpty()) {
            return $this->decimal($compensationable->commission) ?: null;
        }

        $exactRules = $rules->filter(fn ($rule) => in_array($rule->comparisonOperator?->symbol, ['=', '=='], true));
        foreach ($exactRules as $rule) {
            if ($this->compareValues($sourceCount, $rule->comparisonOperator->symbol, $this->decimal($rule->amount))) {
                return $this->decimal($rule->commission);
            }
        }

        $greaterRules = $rules
            ->filter(fn ($rule) => in_array($rule->comparisonOperator?->symbol, ['>', '>='], true))
            ->sortByDesc(fn ($rule) => $this->decimal($rule->amount));
        foreach ($greaterRules as $rule) {
            if ($this->compareValues($sourceCount, $rule->comparisonOperator->symbol, $this->decimal($rule->amount))) {
                return $this->decimal($rule->commission);
            }
        }

        $lessRules = $rules
            ->filter(fn ($rule) => in_array($rule->comparisonOperator?->symbol, ['<', '<='], true))
            ->sortBy(fn ($rule) => $this->decimal($rule->amount));
        foreach ($lessRules as $rule) {
            if ($this->compareValues($sourceCount, $rule->comparisonOperator->symbol, $this->decimal($rule->amount))) {
                return $this->decimal($rule->commission);
            }
        }

        $otherRules = $rules->filter(fn ($rule) => !in_array($rule->comparisonOperator?->symbol, ['=', '==', '>', '>=', '<', '<='], true));
        foreach ($otherRules as $rule) {
            $operator = $rule->comparisonOperator?->symbol;
            if (!$operator || $this->compareValues($sourceCount, $operator, $this->decimal($rule->amount))) {
                return $this->decimal($rule->commission);
            }
        }

        return $this->decimal($compensationable->commission) ?: null;
    }

    protected function compareValues(float|int $left, string $operator, float|int $right): bool
    {
        return match ($operator) {
            '>' => $left > $right,
            '>=' => $left >= $right,
            '<' => $left < $right,
            '<=' => $left <= $right,
            '=', '==' => $left == $right,
            '!=' => $left != $right,
            default => false,
        };
    }

    protected function prorateSalary(float $monthlySalary, mixed $start, mixed $end): float
    {
        if (!$start || !$end) {
            return round($monthlySalary, 2);
        }

        $startDate = Carbon::parse($start)->startOfDay();
        $endDate = Carbon::parse($end)->startOfDay();
        if ($endDate->lt($startDate)) {
            return 0.00;
        }

        $total = 0.0;
        $month = $startDate->copy()->startOfMonth();
        while ($month->lte($endDate)) {
            $monthStart = $month->copy()->startOfMonth();
            $monthEnd = $month->copy()->endOfMonth();
            $activeStart = $startDate->greaterThan($monthStart) ? $startDate : $monthStart;
            $activeEnd = $endDate->lessThan($monthEnd) ? $endDate : $monthEnd;
            if ($activeEnd->gte($activeStart)) {
                $days = max(0, $activeStart->diffInDays($activeEnd) + 1);
                $total += $monthlySalary * ($days / $month->daysInMonth);
            }
            $month->addMonth()->startOfMonth();
        }

        return round($total, 2);
    }

    protected function formatPayee(?Model $payee, ?string $type): ?array
    {
        if (!$payee) {
            return null;
        }

        if ($payee instanceof AccountUser) {
            return [
                'id' => $payee->id,
                'type' => $type,
                'firstname' => $payee->user?->firstname,
                'lastname' => $payee->user?->lastname,
            ];
        }

        return [
            'id' => $payee->id,
            'type' => $type,
            'title' => $payee instanceof AccountCarrier ? $payee->carrier?->title : ($payee->title ?? $payee->name ?? $payee->code ?? null),
        ];
    }

    protected function decimal(mixed $value): float
    {
        return round((float) ($value ?? 0), 2);
    }
}
