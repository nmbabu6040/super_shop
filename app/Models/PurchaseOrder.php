<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PurchaseOrderStatus;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A purchase order. Its contents never change after it is made; only its status moves
 * (pending -> approved/rejected -> cancelled, and later the receiving states).
 */
class PurchaseOrder extends Model
{
    use BelongsToBranch;

    protected $fillable = [
        'po_number',
        'supplier_id',
        'warehouse_id',
        'branch_id',
        'order_date',
        'expected_date',
        'notes',
        'subtotal',
        'discount_total',
        'tax_total',
        'total',
    ];

    protected function casts(): array
    {
        return [
            'order_date' => 'date',
            'expected_date' => 'date',
            'status' => PurchaseOrderStatus::class,
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'total' => 'decimal:2',
            'reviewed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (PurchaseOrder $order): void {
            $allowed = [
                'status',
                'reviewed_by',
                'reviewed_at',
                'rejection_reason',
                'cancelled_by',
                'cancelled_at',
                'cancellation_reason',
                'updated_at',
            ];

            if (array_diff(array_keys($order->getDirty()), $allowed) !== []) {
                throw new LogicException('The contents of a purchase order cannot be changed.');
            }
        });

        static::deleting(static function (): never {
            throw new LogicException('Purchase orders are never deleted; cancel them instead.');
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

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class)->orderBy('line_number');
    }

    public function goodsReceipts(): HasMany
    {
        return $this->hasMany(GoodsReceipt::class)->orderBy('receipt_date')->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
