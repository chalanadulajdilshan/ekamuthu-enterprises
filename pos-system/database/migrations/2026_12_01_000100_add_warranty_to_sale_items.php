<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Warranty per bill line: the cashier ticks "Warranty" on a cart line and gives the
 * period (from - to). NULL = no warranty. Printed on the receipt under the item.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sale_items', 'warranty_from')) {
            Schema::table('sale_items', function (Blueprint $t) {
                $t->date('warranty_from')->nullable()->after('line_total');
                $t->date('warranty_to')->nullable()->after('warranty_from');
            });
        }
    }

    public function down(): void
    {
        Schema::table('sale_items', fn (Blueprint $t) => $t->dropColumn(['warranty_from', 'warranty_to']));
    }
};
