<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('purchase_order_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants')->restrictOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->decimal('quantity', 14, 4);
            // Cost per base unit, before tax and discount.
            $table->decimal('unit_cost', 14, 4);
            $table->decimal('gross_amount', 16, 2);
            $table->decimal('discount_amount', 16, 2)->default(0);
            // VAT rate (percent) as it was when the order was made.
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 16, 2)->default(0);
            $table->decimal('line_total', 16, 2);
            // Filled in when goods are received.
            $table->decimal('received_quantity', 14, 4)->default(0);
            $table->timestamps();

            $table->index('variant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_order_lines');
    }
};
