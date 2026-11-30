<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hardware-store features:
 *
 *  Units      product_units: extra selling / buying units of a product (Bundle = 20 pcs,
 *             ft = 0.3048 m ...). Stock is ALWAYS kept in the product's base unit;
 *             sale / purchase lines store the unit used and its factor (base qty per unit).
 *  Payments   sales.cash_amount / card_amount / bank_amount - how a bill was paid
 *             (split payments). Cash book and bank book read these columns.
 *  Purchasing purchase_orders (+items, received qty for partial GRNs), purchase_returns
 *             (+items), purchases.settled (paid at GRN + later payments / return credits
 *             allocated to the invoice), due date and how the GRN was paid.
 *  Stock      damages (damaged stock written off, valued at cost).
 *  Accounts   cash_drawers (opening float / closing count per cashier), bank_accounts,
 *             bank_transactions, expense_categories, cash_entries.method/category.
 *  Pricing    cost = selling price - 40% (setting cost_from_sell_pct).
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---------------------------------------------------------------- units
        if (! Schema::hasTable('product_units')) {
            Schema::create('product_units', function (Blueprint $t) {
                $t->id();
                $t->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $t->string('name', 15);
                $t->decimal('factor', 14, 4)->comment('Base units in ONE of this unit');
                $t->decimal('sell_price', 12, 2)->nullable()->comment('NULL = base price x factor');
                $t->timestamps();
                $t->unique(['product_id', 'name']);
            });
        }

        foreach (['sale_items', 'sale_return_items', 'purchase_items'] as $table) {
            if (! Schema::hasColumn($table, 'unit_factor')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->string('unit', 15)->nullable()->after('product_id');
                    $t->decimal('unit_factor', 14, 4)->default(1)->after('unit')->comment('Base qty per 1 of unit');
                });
            }
        }

        // ---------------------------------------------------------------- sale payments
        if (! Schema::hasColumn('sales', 'cash_amount')) {
            Schema::table('sales', function (Blueprint $t) {
                $t->decimal('cash_amount', 14, 2)->default(0)->after('change_amount')->comment('Cash kept (after change)');
                $t->decimal('card_amount', 14, 2)->default(0)->after('cash_amount');
                $t->decimal('bank_amount', 14, 2)->default(0)->after('card_amount');
            });
            DB::statement('UPDATE '.px('sales')." SET
                cash_amount = CASE payment_method WHEN 'cash' THEN total WHEN 'credit' THEN paid_amount ELSE 0 END,
                card_amount = CASE payment_method WHEN 'card' THEN total ELSE 0 END,
                bank_amount = CASE payment_method WHEN 'bank' THEN total ELSE 0 END");
        }

        // ---------------------------------------------------------------- banks
        if (! Schema::hasTable('bank_accounts')) {
            Schema::create('bank_accounts', function (Blueprint $t) {
                $t->id();
                $t->string('name', 80);
                $t->string('bank_name', 80)->nullable();
                $t->string('account_no', 40)->nullable();
                $t->decimal('opening_balance', 14, 2)->default(0);
                $t->date('opening_date')->nullable();
                $t->boolean('is_default')->default(false)->comment('Card / bank sales are banked here');
                $t->boolean('is_active')->default(true);
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('bank_transactions')) {
            Schema::create('bank_transactions', function (Blueprint $t) {
                $t->id();
                $t->foreignId('bank_account_id')->constrained('bank_accounts');
                $t->foreignId('branch_id')->constrained('branches');
                $t->foreignId('user_id')->constrained('users');
                $t->date('txn_date');
                $t->string('direction', 3)->comment('in|out');
                $t->string('type', 20)->comment('charge|interest|transfer|cheque|other');
                $t->decimal('amount', 14, 2);
                $t->string('ref_no', 60)->nullable();
                $t->string('note', 200)->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->index(['bank_account_id', 'txn_date']);
            });
        }

        // ---------------------------------------------------------------- cash entries / expenses
        if (! Schema::hasColumn('cash_entries', 'method')) {
            Schema::table('cash_entries', function (Blueprint $t) {
                $t->string('method', 10)->default('cash')->after('amount')->comment('cash|bank|card - only cash is in the cash book');
                $t->string('category', 60)->nullable()->after('type')->comment('Expense category');
                $t->foreignId('bank_account_id')->nullable()->after('method')->constrained('bank_accounts')->nullOnDelete();
            });
        }
        if (! Schema::hasIndex('cash_entries', ['branch_id', 'type', 'entry_date'])) {
            Schema::table('cash_entries', fn (Blueprint $t) => $t->index(['branch_id', 'type', 'entry_date']));
        }

        if (! Schema::hasTable('expense_categories')) {
            Schema::create('expense_categories', function (Blueprint $t) {
                $t->id();
                $t->string('name', 60)->unique();
                $t->boolean('is_active')->default(true);
                $t->timestamps();
            });
            $now = now();
            DB::table('expense_categories')->insert(array_map(fn ($n) => ['name' => $n, 'created_at' => $now, 'updated_at' => $now], [
                'Electricity', 'Water', 'Rent', 'Salaries & wages', 'Transport', 'Telephone & internet',
                'Repairs & maintenance', 'Stationery', 'Tea & refreshments', 'Bank charges', 'Other',
            ]));
        }

        // ---------------------------------------------------------------- cash drawer
        if (! Schema::hasTable('cash_drawers')) {
            Schema::create('cash_drawers', function (Blueprint $t) {
                $t->id();
                $t->foreignId('branch_id')->constrained('branches');
                $t->foreignId('user_id')->constrained('users');
                $t->string('status', 8)->default('open')->comment('open|closed');
                $t->timestamp('opened_at')->useCurrent();
                $t->decimal('opening_float', 14, 2)->default(0);
                $t->timestamp('closed_at')->nullable();
                $t->decimal('expected', 14, 2)->nullable();
                $t->decimal('counted', 14, 2)->nullable();
                $t->decimal('difference', 14, 2)->nullable()->comment('counted - expected');
                $t->json('summary')->nullable()->comment('Breakdown at closing');
                $t->string('note', 200)->nullable();
                $t->index(['branch_id', 'user_id', 'status']);
                $t->index(['branch_id', 'opened_at']);
            });
        }

        // ---------------------------------------------------------------- purchasing
        if (! Schema::hasTable('purchase_orders')) {
            Schema::create('purchase_orders', function (Blueprint $t) {
                $t->id();
                $t->string('po_no', 30)->unique();
                $t->foreignId('supplier_id')->constrained('suppliers');
                $t->foreignId('branch_id')->constrained('branches');
                $t->foreignId('user_id')->constrained('users');
                $t->date('po_date');
                $t->date('expected_date')->nullable();
                $t->string('status', 10)->default('open')->comment('open|partial|received|cancelled');
                $t->decimal('total', 14, 2)->default(0);
                $t->string('note', 255)->nullable();
                $t->timestamps();
                $t->index(['branch_id', 'status', 'id']);
                $t->index(['supplier_id', 'id']);
            });
        }

        if (! Schema::hasTable('purchase_order_items')) {
            Schema::create('purchase_order_items', function (Blueprint $t) {
                $t->id();
                $t->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
                $t->foreignId('product_id')->constrained('products');
                $t->string('unit', 15)->nullable();
                $t->decimal('unit_factor', 14, 4)->default(1);
                $t->decimal('qty', 12, 3)->comment('Ordered, in unit');
                $t->decimal('received_qty', 12, 3)->default(0)->comment('Received so far, in unit');
                $t->decimal('unit_cost', 12, 2)->comment('Per unit');
                $t->decimal('line_total', 14, 2);
            });
        }

        if (! Schema::hasColumn('purchases', 'settled')) {
            Schema::table('purchases', function (Blueprint $t) {
                $t->foreignId('purchase_order_id')->nullable()->after('user_id')->constrained('purchase_orders')->nullOnDelete();
                $t->date('due_date')->nullable()->after('invoice_no');
                $t->string('payment_method', 10)->default('cash')->after('paid')->comment('How "paid" was paid at the GRN');
                $t->foreignId('bank_account_id')->nullable()->after('payment_method')->constrained('bank_accounts')->nullOnDelete();
                $t->decimal('settled', 14, 2)->default(0)->after('bank_account_id')->comment('paid + later payments / return credits allocated');
            });
            DB::statement('UPDATE '.px('purchases').' SET settled = paid');
        }

        if (! Schema::hasColumn('purchase_items', 'purchase_order_item_id')) {
            Schema::table('purchase_items', function (Blueprint $t) {
                $t->unsignedBigInteger('purchase_order_item_id')->nullable()->after('purchase_id');
            });
        }

        if (! Schema::hasTable('purchase_returns')) {
            Schema::create('purchase_returns', function (Blueprint $t) {
                $t->id();
                $t->string('return_no', 30)->unique();
                $t->foreignId('supplier_id')->constrained('suppliers');
                $t->foreignId('purchase_id')->nullable()->constrained('purchases')->nullOnDelete();
                $t->foreignId('branch_id')->constrained('branches');
                $t->foreignId('user_id')->constrained('users');
                $t->date('return_date');
                $t->decimal('total', 14, 2);
                $t->string('refund_method', 10)->default('credit')->comment('credit (less we owe) | cash');
                $t->string('reason', 200)->nullable();
                $t->timestamps();
                $t->index(['branch_id', 'return_date']);
                $t->index(['supplier_id', 'id']);
            });
        }

        if (! Schema::hasTable('purchase_return_items')) {
            Schema::create('purchase_return_items', function (Blueprint $t) {
                $t->id();
                $t->foreignId('purchase_return_id')->constrained('purchase_returns')->cascadeOnDelete();
                $t->foreignId('product_id')->constrained('products');
                $t->string('unit', 15)->nullable();
                $t->decimal('unit_factor', 14, 4)->default(1);
                $t->decimal('qty', 12, 3);
                $t->decimal('unit_cost', 12, 2);
                $t->decimal('line_total', 14, 2);
                $t->index('product_id');
            });
        }

        foreach (['supplier_payments', 'customer_payments'] as $table) {
            if (! Schema::hasColumn($table, 'ref_no')) {
                Schema::table($table, function (Blueprint $t) use ($table) {
                    if ($table === 'supplier_payments') {
                        $t->foreignId('purchase_id')->nullable()->after('supplier_id')->constrained('purchases')->nullOnDelete();
                    }
                    $t->string('ref_no', 60)->nullable()->after('method')->comment('Cheque / slip / card ref');
                    $t->foreignId('bank_account_id')->nullable()->after('ref_no')->constrained('bank_accounts')->nullOnDelete();
                });
            }
            if (! Schema::hasIndex($table, ['branch_id', 'created_at'])) {
                Schema::table($table, fn (Blueprint $t) => $t->index(['branch_id', 'created_at']));
            }
        }

        // ---------------------------------------------------------------- damaged stock
        if (! Schema::hasTable('damages')) {
            Schema::create('damages', function (Blueprint $t) {
                $t->id();
                $t->string('ref_no', 30)->unique();
                $t->foreignId('branch_id')->constrained('branches');
                $t->foreignId('product_id')->constrained('products');
                $t->foreignId('user_id')->constrained('users');
                $t->date('damage_date');
                $t->decimal('qty', 12, 3)->comment('Base unit');
                $t->decimal('unit_cost', 12, 2);
                $t->decimal('total_cost', 14, 2);
                $t->string('reason', 30)->comment('broken|expired|rusted|water|missing|other');
                $t->string('note', 200)->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->index(['branch_id', 'damage_date']);
            });
        }

        // Existing supplier payments -> settle that supplier's oldest invoices first.
        $this->allocateOldSupplierPayments();

        // ---------------------------------------------------------------- cost = selling price - 40%
        if (! DB::table('settings')->where('key', 'cost_from_sell_pct')->exists()) {
            DB::table('settings')->insert(['key' => 'cost_from_sell_pct', 'value' => '40']);
            DB::statement('UPDATE '.px('products').' SET cost_price = ROUND(sell_price * 0.6, 2), price_mode = \'percent\',
                markup_value = CASE WHEN sell_price > 0 THEN ROUND((sell_price - ROUND(sell_price * 0.6, 2)) / ROUND(sell_price * 0.6, 2) * 100, 2) ELSE 0 END');
        }
        cache()->forget('settings.all');
    }

    private function allocateOldSupplierPayments(): void
    {
        $paid = DB::table('supplier_payments')->groupBy('supplier_id')->selectRaw('supplier_id, SUM(amount) AS amt')->pluck('amt', 'supplier_id');
        foreach ($paid as $supplierId => $amount) {
            $left = (float) $amount;
            $rows = DB::table('purchases')->where('supplier_id', $supplierId)->whereColumn('settled', '<', 'total')
                ->orderBy('purchase_date')->orderBy('id')->get(['id', 'total', 'settled']);
            foreach ($rows as $p) {
                if ($left <= 0) {
                    break;
                }
                $take = min($left, round((float) $p->total - (float) $p->settled, 2));
                DB::table('purchases')->where('id', $p->id)->update(['settled' => round((float) $p->settled + $take, 2)]);
                $left = round($left - $take, 2);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('damages');
        foreach (['supplier_payments', 'customer_payments'] as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                if ($table === 'supplier_payments') {
                    $t->dropConstrainedForeignId('purchase_id');
                }
                $t->dropConstrainedForeignId('bank_account_id');
                $t->dropColumn('ref_no');
                // (branch_id, created_at) index stays: MySQL now uses it for the branch_id foreign key.
            });
        }
        Schema::dropIfExists('purchase_return_items');
        Schema::dropIfExists('purchase_returns');
        Schema::table('purchase_items', fn (Blueprint $t) => $t->dropColumn('purchase_order_item_id'));
        Schema::table('purchases', function (Blueprint $t) {
            $t->dropConstrainedForeignId('purchase_order_id');
            $t->dropConstrainedForeignId('bank_account_id');
            $t->dropColumn(['due_date', 'payment_method', 'settled']);
        });
        Schema::dropIfExists('purchase_order_items');
        Schema::dropIfExists('purchase_orders');
        Schema::dropIfExists('cash_drawers');
        Schema::dropIfExists('expense_categories');
        Schema::table('cash_entries', function (Blueprint $t) {
            $t->dropConstrainedForeignId('bank_account_id');
            $t->dropColumn(['method', 'category']);
        });
        Schema::dropIfExists('bank_transactions');
        Schema::dropIfExists('bank_accounts');
        Schema::table('sales', fn (Blueprint $t) => $t->dropColumn(['cash_amount', 'card_amount', 'bank_amount']));
        foreach (['sale_items', 'sale_return_items', 'purchase_items'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['unit', 'unit_factor']));
        }
        Schema::dropIfExists('product_units');
        DB::table('settings')->where('key', 'cost_from_sell_pct')->delete();
    }
};
