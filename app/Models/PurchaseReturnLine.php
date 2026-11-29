<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class PurchaseReturnLine extends Model
{
    protected $fillable = [
        'purchase_return_id',
        'goods_receipt_line_id',
        'variant_id',
        'batch_id',
        'line_number',
        'quantity',
        'taxable_amount',
        'tax_rate',
        'tax_amount',
        'line_total',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'taxable_amount' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'line_total' => 'decimal:2',
            'stock_value' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        // The request never changes; only the result of approving it is recorded.
        static::updating(static function (PurchaseReturnLine $line): void {
            if (array_diff(array_keys($line->getDirty()), ['stock_movement_id', 'stock_value', 'updated_at']) !== []) {
                throw new LogicException('The lines of a purchase return cannot be changed.');
            }
        });

        static::deleting(static function (): never {
            throw new LogicException('The lines of a purchase return cannot be deleted.');
        });
    }

    public function purchaseReturn(): BelongsTo
    {
        return $this->belongsTo(PurchaseReturn::class)->withoutGlobalScopes();
    }

    public function goodsReceiptLine(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptLine::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id')->withTrashed();
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'batch_id');
    }
}
