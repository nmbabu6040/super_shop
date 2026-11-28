<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One line of what we owe a supplier. Never changed or deleted.
 */
class SupplierLedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'supplier_id',
        'entry_date',
        'entry_type',
        'source_type',
        'source_id',
        'description',
        'debit',
        'credit',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date',
            'debit' => 'decimal:2',
            'credit' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Supplier ledger entries cannot be changed.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Supplier ledger entries cannot be deleted.');
        });
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }
}
