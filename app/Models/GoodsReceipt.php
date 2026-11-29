<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Goods received against a purchase order. A receipt is final: it is never changed or deleted
 * (only the link to its accounting entry is set when it is posted). Mistakes are corrected by a purchase return.
 */
class GoodsReceipt extends Model
{
    use BelongsToBranch;

    protected $fillable = [
        'grn_number',
        'purchase_order_id',
        'supplier_id',
        'warehouse_id',
        'branch_id',
        'receipt_date',
        'supplier_invoice_number',
        'supplier_invoice_date',
        'due_date',
        'notes',
        'subtotal',
        'discount_total',
        'tax_total',
        'total',
    ];

    protected function casts(): array
    {
        return [
            'receipt_date' => 'date',
            'supplier_invoice_date' => 'date',
            'due_date' => 'date',
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (GoodsReceipt $receipt): void {
            if (array_diff(array_keys($receipt->getDirty()), ['journal_entry_id', 'updated_at']) !== []) {
                throw new LogicException('A goods receipt cannot be changed.');
            }
        });

        static::deleting(static function (): never {
            throw new LogicException('Goods receipts are never deleted.');
        });
    }

    public static function allowsSharedBranchRecords(): bool
    {
        return true;
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class)->withoutGlobalScopes();
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    public function lines(): HasMany
    {
        return $this->hasMany(GoodsReceiptLine::class)->orderBy('line_number');
    }

    public function purchaseReturns(): HasMany
    {
        return $this->hasMany(PurchaseReturn::class)->orderBy('return_date')->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class)->withoutGlobalScopes();
    }
}
