<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sales returns: items brought back after a completed bill (part or all of it).
 *
 *  - sale_returns.(branch_id, return_date)  -> reports / cash book date-range scan
 *  - sale_returns.(sale_id)                 -> returns of one bill (bill view, void check)
 *  - sale_return_items.(sale_item_id)       -> "already returned" qty per bill line
 *  - sale_return_items.(product_id, sale_return_id) -> returned qty per item in reports
 *
 * Refund is either cash (cash book OUT on the return date) or credit (taken off the
 * customer's balance). Stock comes back through StockService with type 'return'.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sale_returns')) {
            Schema::create('sale_returns', function (Blueprint $t) {
                $t->id();
                $t->string('return_no', 30)->unique();
                $t->foreignId('sale_id')->constrained('sales');
                $t->foreignId('branch_id')->constrained('branches');
                $t->foreignId('user_id')->constrained('users');
                $t->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
                $t->unsignedInteger('item_count')->default(0);
                $t->decimal('subtotal', 14, 2)->comment('Sum of qty x unit price, before bill discount / tax');
                $t->decimal('total', 14, 2)->comment('Refund amount (bill discount and tax applied pro rata)');
                $t->decimal('cost_total', 14, 2)->default(0);
                $t->string('refund_method', 10)->default('cash')->comment('cash|credit');
                $t->string('reason', 200)->nullable();
                $t->date('return_date');
                $t->timestamps();
                $t->index(['branch_id', 'return_date']);
                $t->index('sale_id');
            });
        }

        if (! Schema::hasTable('sale_return_items')) {
            Schema::create('sale_return_items', function (Blueprint $t) {
                $t->id();
                $t->foreignId('sale_return_id')->constrained('sale_returns')->cascadeOnDelete();
                $t->foreignId('sale_item_id')->constrained('sale_items');
                $t->foreignId('product_id')->constrained('products');
                $t->string('name', 150);
                $t->decimal('qty', 12, 3);
                $t->decimal('unit_price', 12, 2);
                $t->decimal('cost_price', 12, 2)->default(0);
                $t->decimal('line_total', 14, 2)->comment('qty x unit price');
                $t->index('sale_item_id');
                $t->index(['product_id', 'sale_return_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_return_items');
        Schema::dropIfExists('sale_returns');
    }
};
