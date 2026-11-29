<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\JournalEntryStatus;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Goods sent back to a supplier. It is pending until a second person approves it; approving takes the
 * stock out, posts the accounting entry and lowers what we owe the supplier. A posted or rejected
 * return is never changed or deleted.
 */
class PurchaseReturn extends Model
{
    use BelongsToBranch;

    protected $fillable = [
        'return_number',
        'goods_receipt_id',
        'supplier_id',
        'warehouse_id',
        'branch_id',
        'return_date',
        'reason',
        'notes',
        'subtotal',
        'tax_total',
        'total',
    ];

    protected function casts(): array
    {
        return [
            'return_date' => 'date',
            'status' => JournalEntryStatus::class,
            'subtotal' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'total' => 'decimal:2',
            'reviewed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (PurchaseReturn $return): void {
            if ($return->getRawOriginal('status') === JournalEntryStatus::Pending->value) {
                return;
            }

            if (array_diff(array_keys($return->getDirty()), ['updated_at']) !== []) {
                throw new LogicException('A posted or rejected purchase return cannot be changed.');
            }
        });

        static::deleting(static function (): never {
            throw new LogicException('Purchase returns are never deleted.');
        });
    }

    public static function allowsSharedBranchRecords(): bool
    {
        return true;
    }

    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class)->withoutGlobalScopes();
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
        return $this->hasMany(PurchaseReturnLine::class)->orderBy('line_number');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class)->withoutGlobalScopes();
    }
}
