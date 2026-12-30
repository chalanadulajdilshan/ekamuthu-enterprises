<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('product_stocks', 'unit_cost')) {
            Schema::table('product_stocks', function (Blueprint $table): void {
                $table->decimal('unit_cost', 12, 4)->nullable();
            });
        }

        $stocks = px('product_stocks');
        $products = px('products');
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("UPDATE {$stocks} AS s JOIN {$products} AS p ON p.id = s.product_id
                SET s.unit_cost = p.cost_price WHERE s.unit_cost IS NULL");
        } else {
            DB::statement("UPDATE {$stocks} AS s SET unit_cost = (
                SELECT p.cost_price FROM {$products} AS p WHERE p.id = s.product_id
            ) WHERE s.unit_cost IS NULL");
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('product_stocks', 'unit_cost')) {
            Schema::table('product_stocks', function (Blueprint $table): void {
                $table->dropColumn('unit_cost');
            });
        }
    }
};
