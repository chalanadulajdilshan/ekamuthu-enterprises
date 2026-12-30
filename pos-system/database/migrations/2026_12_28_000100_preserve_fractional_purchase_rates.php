<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Preserve all ten integer digits and allow fractional cents on the purchase rate.
        if (DB::getDriverName() === 'mysql') {
            Schema::table('purchase_items', function (Blueprint $table) {
                $table->decimal('unit_cost', 14, 4)->change();
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            if (DB::table('purchase_items')->whereRaw('unit_cost <> ROUND(unit_cost, 2)')->exists()) {
                throw new RuntimeException('Cannot narrow purchase rates while fractional cents are stored.');
            }
            Schema::table('purchase_items', function (Blueprint $table) {
                $table->decimal('unit_cost', 12, 2)->change();
            });
        }
    }
};
