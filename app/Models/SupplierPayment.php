<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SupplierPaymentMethod;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A payment to a supplier. It is never edited or deleted; a mistake is corrected by voiding it.
 */
class SupplierPayment extends Model
{
    use BelongsToBranch;

    protected $fillable = [
        'payment_number',
        'supplier_id',
        'branch_id',
        'payment_date',
        'method',
        'amount',
        'allocated_amount',
        'reference',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'payment_date' => 'date',
            'method' => SupplierPaymentMethod::class,
            'amount' => 'decimal:2',
            'allocated_amount' => 'decimal:2',
            'voided_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (SupplierPayment $payment): void {
            $allowed = ['allocated_amount', 'journal_entry_id', 'voided_at', 'voided_by', 'void_reason', 'updated_at'];

            if (array_diff(array_keys($payment->getDirty()), $allowed) !== []) {
                throw new LogicException('A supplier payment cannot be changed; void it instead.');
            }
        });

        static::deleting(static function (): never {
            throw new LogicException('Supplier payments are never deleted; void them instead.');
        });
    }

    public static function allowsSharedBranchRecords(): bool
    {
        return true;
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(SupplierPaymentAllocation::class)->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class)->withoutGlobalScopes();
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    /**
     * The part of the payment not yet assigned to a receipt (an advance).
     */
    public function unallocatedAmount(): string
    {
        return bcsub((string) $this->amount, (string) $this->allocated_amount, 2);
    }
}
