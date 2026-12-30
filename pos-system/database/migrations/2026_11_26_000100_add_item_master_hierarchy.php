<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Item master hierarchy: Category -> Sub category, plus Brand.
 * Each level carries a short code; a product code is built from the three
 * codes plus a running number, e.g. EL + SW + OR -> ELSWOR-0001.
 *
 * Also stores how the selling price was set (percent / amount markup on cost)
 * so the edit form can show it again, and capitalises existing product names.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('categories', 'code')) {
            Schema::table('categories', function (Blueprint $t) {
                $t->string('code', 4)->nullable()->unique()->after('name');
            });
        }

        if (! Schema::hasTable('sub_categories')) {
            Schema::create('sub_categories', function (Blueprint $t) {
                $t->id();
                $t->foreignId('category_id')->constrained('categories')->restrictOnDelete();
                $t->string('name', 80);
                $t->string('code', 4);
                $t->boolean('is_active')->default(true);
                $t->timestamps();
                $t->unique(['category_id', 'name']);
                $t->unique(['category_id', 'code']);
            });
        }

        if (! Schema::hasTable('brands')) {
            Schema::create('brands', function (Blueprint $t) {
                $t->id();
                $t->string('name', 80)->unique();
                $t->string('code', 4)->unique();
                $t->boolean('is_active')->default(true);
                $t->timestamps();
            });
        }

        if (! Schema::hasColumn('products', 'brand_id')) {
            Schema::table('products', function (Blueprint $t) {
                $t->foreignId('sub_category_id')->nullable()->after('category_id')->constrained('sub_categories')->nullOnDelete();
                $t->foreignId('brand_id')->nullable()->after('sub_category_id')->constrained('brands')->nullOnDelete();
                $t->string('price_mode', 10)->default('amount')->after('cost_price')->comment('percent|amount markup on cost');
                $t->decimal('markup_value', 12, 2)->default(0)->after('price_mode');
            });
        }

        // Backfill category codes: first two letters, made unique if two names clash.
        $used = [];
        foreach (DB::table('categories')->orderBy('id')->get(['id', 'name', 'code']) as $c) {
            if ($c->code) {
                $used[] = $c->code;

                continue;
            }
            $code = self::uniqueCode($c->name, $used);
            $used[] = $code;
            DB::table('categories')->where('id', $c->id)->update(['code' => $code]);
        }

        // Existing markup = sell - cost, so the edit form opens with matching numbers.
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement('UPDATE '.px('products').' SET markup_value = GREATEST(sell_price - cost_price, 0) WHERE markup_value = 0');
            DB::statement('UPDATE '.px('products').' SET name = CONCAT(UPPER(LEFT(name, 1)), SUBSTRING(name, 2)) WHERE BINARY LEFT(name, 1) <> BINARY UPPER(LEFT(name, 1))');
        } else {
            DB::table('products')->where('markup_value', 0)
                ->update(['markup_value' => DB::raw('MAX(sell_price - cost_price, 0)')]);
            DB::table('products')->whereRaw('substr(name, 1, 1) <> upper(substr(name, 1, 1))')
                ->update(['name' => DB::raw('upper(substr(name, 1, 1)) || substr(name, 2)')]);
        }
    }

    private static function uniqueCode(string $name, array $used): string
    {
        $letters = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $name)) ?: 'X';
        $base = str_pad(substr($letters, 0, 2), 2, 'X');
        if (! in_array($base, $used, true)) {
            return $base;
        }
        // First letter + another letter of the name, then first letter + digit.
        foreach (array_merge(str_split(substr($letters, 2)), range(1, 9)) as $ch) {
            $try = $letters[0].$ch;
            if (! in_array($try, $used, true)) {
                return $try;
            }
        }

        return substr($letters, 0, 1).count($used);
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->dropConstrainedForeignId('brand_id');
            $t->dropConstrainedForeignId('sub_category_id');
            $t->dropColumn(['price_mode', 'markup_value']);
        });
        Schema::dropIfExists('brands');
        Schema::dropIfExists('sub_categories');
        Schema::table('categories', function (Blueprint $t) {
            $t->dropUnique(['code']);
            $t->dropColumn('code');
        });
    }
};
