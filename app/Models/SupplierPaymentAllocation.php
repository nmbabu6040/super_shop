<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SupplierPaymentAllocation extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'supplier_payment_id',
        'goods_receipt_id',
        'amount',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Payment allocations cannot be changed.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Payment allocations cannot be deleted.');
        });
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SupplierPayment::class, 'supplier_payment_id')->withoutGlobalScopes();
    }

    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class)->withoutGlobalScopes();
    }
}
