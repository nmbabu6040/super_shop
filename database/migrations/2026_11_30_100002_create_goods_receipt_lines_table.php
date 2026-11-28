<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('goods_receipt_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('goods_receipt_id')->constrained('goods_receipts')->restrictOnDelete();
            $table->foreignId('purchase_order_line_id')->constrained('purchase_order_lines')->restrictOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants')->restrictOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->decimal('quantity', 14, 4);
            $table->foreignId('batch_id')->nullable()->constrained('stock_batches')->restrictOnDelete();

            // The ordered price, and the amounts for the quantity received.
            $table->decimal('unit_cost', 14, 4);
            $table->decimal('gross_amount', 16, 2);
            $table->decimal('discount_amount', 16, 2)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 16, 2)->default(0);
            $table->decimal('line_total', 16, 2);

            // What the stock was valued at: (gross - discount) / quantity, and the value booked to inventory.
            $table->decimal('stock_unit_cost', 14, 4);
            $table->decimal('stock_value', 16, 2)->nullable();
            $table->foreignId('stock_movement_id')->nullable()->constrained('stock_movements')->restrictOnDelete();
            $table->timestamps();

            $table->index('variant_id');
            $table->index('purchase_order_line_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('goods_receipt_lines');
    }
};
