<?php

declare(strict_types=1);

namespace App\Services\Purchasing;

use App\Enums\SupplierPaymentMethod;
use App\Enums\SystemAccount;
use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentAllocation;
use App\Models\User;
use App\Services\Accounting\AccountRegistry;
use App\Services\Accounting\DocumentNumberService;
use App\Services\Accounting\JournalService;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\JournalLineDraft;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Paying suppliers. In ONE transaction a payment
 *  - assigns (allocates) amounts to goods receipts of the same supplier AND the same branch, never more than
 *    what is still unpaid; whatever is not assigned stays an advance that can be assigned later;
 *  - posts the accounting entry: Accounts Payable against Cash / Bank / Mobile banking;
 *  - lowers what we owe the supplier in the supplier ledger.
 * A payment is never edited or deleted. A wrong one is voided: its entry is reversed and its receipts become unpaid again.
 */
final class SupplierPaymentService
{
    private const MONEY_PATTERN = '/^\d{1,12}(\.\d{1,2})?$/';

    public function __construct(
        private readonly SupplierPayableService $payables,
        private readonly JournalService $journalService,
        private readonly AccountRegistry $accountRegistry,
        private readonly DocumentNumberService $documentNumbers,
    ) {
    }

    /**
     * @param  array{supplier_id: int|string, payment_date: string, method: string, amount: string, branch_id?: int|string|null, reference?: string|null, notes?: string|null, allocations?: array<int|string, string>}  $data
     */
    public function create(array $data, User $actor): SupplierPayment
    {
        $supplier = Supplier::query()->find((int) ($data['supplier_id'] ?? 0))
            ?? throw BusinessRuleException::translated('payments.errors.supplier_missing');

        $method = SupplierPaymentMethod::tryFrom((string) ($data['method'] ?? ''))
            ?? throw BusinessRuleException::translated('payments.errors.invalid_method');

        $amount = $this->parseAmount((string) ($data['amount'] ?? ''));
        $paymentDate = $this->parseDate((string) ($data['payment_date'] ?? ''));

        if ($paymentDate->isAfter(CarbonImmutable::today())) {
            throw BusinessRuleException::translated('payments.errors.future_date');
        }

        $branchId = isset($data['branch_id']) && $data['branch_id'] !== '' ? (int) $data['branch_id'] : null;

        if ($branchId !== null && ! Branch::query()->whereKey($branchId)->exists()) {
            throw BusinessRuleException::translated('payments.errors.branch_missing');
        }

        $allocations = $this->normalizeAllocations((array) ($data['allocations'] ?? []));

        if (bccomp($this->sum($allocations), $amount, 2) === 1) {
            throw BusinessRuleException::translated('payments.errors.allocation_exceeds_payment');
        }

        return DB::transaction(function () use ($supplier, $method, $amount, $paymentDate, $branchId, $allocations, $data, $actor): SupplierPayment {
            $receipts = $this->lockReceipts($supplier->getKey(), $branchId, array_keys($allocations));
            $this->assertWithinOutstanding($allocations, $receipts);

            $payment = new SupplierPayment();
            $payment->fill([
                'payment_number' => $this->nextNumber($branchId, $paymentDate),
                'supplier_id' => $supplier->getKey(),
                'branch_id' => $branchId,
                'payment_date' => $paymentDate->format('Y-m-d'),
                'method' => $method,
                'amount' => $amount,
                'allocated_amount' => $this->sum($allocations),
                'reference' => $this->text($data['reference'] ?? null, 100),
                'notes' => $this->text($data['notes'] ?? null, 500),
            ]);
            $payment->forceFill(['created_by' => $actor->getKey()])->save();

            $this->storeAllocations($payment, $allocations, $actor);

            $journalEntry = $this->journalService->post(new JournalDraft(
                $paymentDate,
                __('payments.journal_description', ['number' => $payment->payment_number, 'supplier' => $supplier->name]),
                [
                    JournalLineDraft::debit($this->accountRegistry->id(SystemAccount::AccountsPayable), $amount),
                    JournalLineDraft::credit($this->accountRegistry->id($method->systemAccount()), $amount),
                ],
                $branchId,
                'supplier_payment',
                (int) $payment->getKey(),
                'paid',
            ));

            $payment->forceFill(['journal_entry_id' => $journalEntry->getKey()])->save();

            SupplierLedgerEntry::query()->create([
                'supplier_id' => $supplier->getKey(),
                'entry_date' => $paymentDate->format('Y-m-d'),
                'entry_type' => 'payment',
                'source_type' => 'supplier_payment',
                'source_id' => $payment->getKey(),
                'description' => $payment->payment_number . ($payment->reference !== null ? ' / ' . $payment->reference : ''),
                'debit' => $amount,
                'created_by' => Auth::id() ?? $actor->getKey(),
            ]);

            return $payment->load('allocations');
        });
    }

    /**
     * Assigns part of an existing advance to receipts of the same supplier and branch.
     *
     * @param  array<int|string, string>  $allocations  receipt id => amount
     */
    public function allocateAdvance(SupplierPayment $payment, array $allocations, User $actor): SupplierPayment
    {
        $allocations = $this->normalizeAllocations($allocations);

        if ($allocations === []) {
            throw BusinessRuleException::translated('payments.errors.nothing_to_allocate');
        }

        return DB::transaction(function () use ($payment, $allocations, $actor): SupplierPayment {
            $locked = SupplierPayment::withoutBranchScope()->lockForUpdate()->findOrFail($payment->getKey());

            if ($locked->isVoided()) {
                throw BusinessRuleException::translated('payments.errors.already_voided');
            }

            if (bccomp($locked->unallocatedAmount(), '0', 2) !== 1) {
                throw BusinessRuleException::translated('payments.errors.no_advance');
            }

            if (bccomp($this->sum($allocations), $locked->unallocatedAmount(), 2) === 1) {
                throw BusinessRuleException::translated('payments.errors.allocation_exceeds_advance', ['advance' => $locked->unallocatedAmount()]);
            }

            $receipts = $this->lockReceipts((int) $locked->supplier_id, $locked->branch_id === null ? null : (int) $locked->branch_id, array_keys($allocations));
            $this->assertWithinOutstanding($allocations, $receipts);

            $this->storeAllocations($locked, $allocations, $actor);

            $locked->forceFill(['allocated_amount' => bcadd((string) $locked->allocated_amount, $this->sum($allocations), 2)])->save();

            return $locked->load('allocations');
        });
    }

    /**
     * Cancels a payment: its accounting entry is reversed, the supplier's debt is restored and the
     * receipts it paid become unpaid again.
     */
    public function void(SupplierPayment $payment, User $actor, string $reason): SupplierPayment
    {
        return DB::transaction(function () use ($payment, $actor, $reason): SupplierPayment {
            $locked = SupplierPayment::withoutBranchScope()->lockForUpdate()->findOrFail($payment->getKey());

            if ($locked->isVoided()) {
                throw BusinessRuleException::translated('payments.errors.already_voided');
            }

            $entry = JournalEntry::withoutBranchScope()->find($locked->journal_entry_id)
                ?? throw BusinessRuleException::translated('payments.errors.journal_missing');

            $this->journalService->reverse($entry, $actor, __('payments.void_description', ['number' => $locked->payment_number, 'reason' => $reason]));

            $locked->forceFill([
                'voided_at' => now(),
                'voided_by' => $actor->getKey(),
                'void_reason' => mb_substr($reason, 0, 255),
            ])->save();

            SupplierLedgerEntry::query()->create([
                'supplier_id' => $locked->supplier_id,
                'entry_date' => now()->format('Y-m-d'),
                'entry_type' => 'void',
                'source_type' => 'supplier_payment',
                'source_id' => $locked->getKey(),
                'description' => $locked->payment_number . ' (' . __('payments.fields.voided') . ')',
                'credit' => $locked->amount,
                'created_by' => Auth::id() ?? $actor->getKey(),
            ]);

            return $locked;
        });
    }

    /**
     * Keeps only the amounts that were filled in: receipt id => exact amount.
     *
     * @param  array<int|string, mixed>  $rawAllocations
     * @return array<int, string>
     */
    private function normalizeAllocations(array $rawAllocations): array
    {
        $allocations = [];

        foreach ($rawAllocations as $receiptId => $amountText) {
            $amountText = trim((string) $amountText);

            if ($amountText === '' || ! is_numeric($receiptId)) {
                continue;
            }

            $allocations[(int) $receiptId] = $this->parseAmount($amountText);
        }

        return $allocations;
    }

    /**
     * Receipts must exist for the actor (branch rules), belong to this supplier and this branch.
     *
     * @param  list<int>  $receiptIds
     * @return Collection<int, GoodsReceipt>
     */
    private function lockReceipts(int $supplierId, ?int $branchId, array $receiptIds): Collection
    {
        if ($receiptIds === []) {
            return new Collection();
        }

        // Visibility first: branch-bound users cannot see (so cannot pay) receipts of other branches.
        if (GoodsReceipt::query()->whereIn('id', $receiptIds)->count() !== count($receiptIds)) {
            throw BusinessRuleException::translated('payments.errors.receipt_missing');
        }

        $receipts = GoodsReceipt::withoutBranchScope()
            ->whereIn('id', $receiptIds)
            ->where('supplier_id', $supplierId)
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        if ($receipts->count() !== count($receiptIds)) {
            throw BusinessRuleException::translated('payments.errors.receipt_missing');
        }

        foreach ($receipts as $receipt) {
            if ($receipt->branch_id !== null ? (int) $receipt->branch_id !== $branchId : $branchId !== null) {
                throw BusinessRuleException::translated('payments.errors.branch_mismatch', ['receipt' => $receipt->grn_number]);
            }
        }

        return $receipts;
    }

    /**
     * No receipt can be paid more than what is still unpaid (counted after the receipts were locked).
     *
     * @param  array<int, string>  $allocations
     * @param  Collection<int, GoodsReceipt>  $receipts
     */
    private function assertWithinOutstanding(array $allocations, Collection $receipts): void
    {
        foreach ($allocations as $receiptId => $amount) {
            $receipt = $receipts->get($receiptId);
            $outstanding = bcsub((string) $receipt->total, $this->payables->paidAmount($receiptId), 2);

            if (bccomp($amount, $outstanding, 2) === 1) {
                throw BusinessRuleException::translated('payments.errors.over_allocation', [
                    'receipt' => $receipt->grn_number,
                    'outstanding' => $outstanding,
                    'amount' => $amount,
                ]);
            }
        }
    }

    /**
     * @param  array<int, string>  $allocations
     */
    private function storeAllocations(SupplierPayment $payment, array $allocations, User $actor): void
    {
        foreach ($allocations as $receiptId => $amount) {
            SupplierPaymentAllocation::query()->create([
                'supplier_payment_id' => $payment->getKey(),
                'goods_receipt_id' => $receiptId,
                'amount' => $amount,
                'created_by' => $actor->getKey(),
            ]);
        }
    }

    /**
     * @param  array<int, string>  $allocations
     */
    private function sum(array $allocations): string
    {
        $total = '0.00';

        foreach ($allocations as $amount) {
            $total = bcadd($total, $amount, 2);
        }

        return $total;
    }

    private function parseAmount(string $amount): string
    {
        $amount = trim($amount);

        if (preg_match(self::MONEY_PATTERN, $amount) !== 1 || bccomp($amount, '0', 2) !== 1) {
            throw BusinessRuleException::translated('payments.errors.invalid_amount', ['amount' => $amount]);
        }

        return bcadd($amount, '0', 2);
    }

    private function parseDate(string $date): CarbonImmutable
    {
        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date);

        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw BusinessRuleException::translated('inventory.errors.invalid_date', ['date' => $date]);
        }

        return $parsed;
    }

    private function text(mixed $value, int $maxLength): ?string
    {
        return $value !== null && trim((string) $value) !== '' ? mb_substr(trim((string) $value), 0, $maxLength) : null;
    }

    /**
     * Numbers are per branch and year: PAY-<branch code or HO>-<year>-000001.
     */
    private function nextNumber(?int $branchId, CarbonImmutable $paymentDate): string
    {
        $branchCode = $branchId !== null
            ? (string) (Branch::withTrashed()->whereKey($branchId)->value('code') ?? 'BR' . $branchId)
            : 'HO';
        $year = $paymentDate->format('Y');

        return $this->documentNumbers->next("supplier_payment:{$branchCode}:{$year}", "PAY-{$branchCode}-{$year}-");
    }
}
