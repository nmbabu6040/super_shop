<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class PurchaseOrderLine extends Model
{
    protected $fillable = [
        'purchase_order_id',
        'variant_id',
        'line_number',
        'quantity',
        'unit_cost',
        'gross_amount',
        'discount_amount',
        'tax_rate',
        'tax_amount',
        'line_total',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'unit_cost' => 'decimal:4',
            'gross_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'line_total' => 'decimal:2',
            'received_quantity' => 'decimal:4',
        ];
    }

    protected static function booted(): void
    {
        // Only the received quantity moves (when goods arrive).
        static::updating(static function (PurchaseOrderLine $line): void {
            if (array_diff(array_keys($line->getDirty()), ['received_quantity', 'updated_at']) !== []) {
                throw new LogicException('The lines of a purchase order cannot be changed.');
            }
        });

        static::deleting(static function (): never {
            throw new LogicException('The lines of a purchase order cannot be deleted.');
        });
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class)->withoutGlobalScopes();
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id')->withTrashed();
    }
}
