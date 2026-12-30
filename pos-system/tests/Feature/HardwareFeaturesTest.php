<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\SubCategory;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Events\QueryExecuted;
use RuntimeException;
use Tests\TestCase;

/**
 * End-to-end checks of units, purchasing, payments and accounts.
 * Needs a MIGRATED MySQL test database (never the real one):
 *   DB_CONNECTION=mysql DB_DATABASE=ekamuthu_pos_test php artisan test --filter=HardwareFeaturesTest
 */
class HardwareFeaturesTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private Branch $branch;
    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'mysql' || ! str_ends_with(DB::connection()->getDatabaseName(), '_test')) {
            $this->markTestSkipped('Run against a MySQL database whose name ends in _test.');
        }
        Setting::store(['cost_from_sell_pct' => '40', 'allow_negative_stock' => '0', 'tax_rate' => '0']);
        $this->branch = Branch::where('is_active', true)->orderBy('id')->firstOrFail();
        $this->admin = User::where('role', 'admin')->firstOrFail();
        $this->supplier = Supplier::create(['name' => 'Test Supplier', 'is_active' => true]);
        $this->actingAs($this->admin);
    }

    private function product(string $name, string $unit, float $sell, array $units = []): Product
    {
        $cat = Category::firstOrCreate(['name' => 'Testcat'], ['code' => 'TC', 'icon' => 'fa-box', 'is_active' => true]);
        $sub = SubCategory::firstOrCreate(['category_id' => $cat->id, 'name' => 'Testsub'], ['code' => 'TS', 'is_active' => true]);
        $brand = Brand::firstOrCreate(['name' => 'Testbrand'], ['code' => 'TB', 'is_active' => true]);

        $this->post(route('products.store'), [
            'auto_code' => 1, 'name' => $name, 'category_id' => $cat->id, 'sub_category_id' => $sub->id, 'brand_id' => $brand->id,
            'unit' => $unit, 'price_mode' => 'percent', 'markup_value' => 0, 'sell_price' => $sell, 'cost_price' => 1,
            'reorder_level' => 5, 'is_active' => 1, 'units' => $units,
        ])->assertSessionHasNoErrors()->assertRedirect();

        return Product::where('name', $name)->latest('id')->firstOrFail();
    }

    private function stock(Product $p): float
    {
        return (float) DB::table('product_stocks')->where('branch_id', $this->branch->id)->where('product_id', $p->id)->value('qty');
    }

    public function test_failed_grn_rolls_back_stock_cost_supplier_balance_and_document_number(): void
    {
        Setting::store(['cost_from_sell_pct' => '']);
        $product = $this->product('Rollback fixture', 'pcs', 450);
        $before = $this->purchaseState($product);
        $failure = new RuntimeException('Synthetic failure after writing supplier balance');
        $raised = false;
        DB::listen(function (QueryExecuted $query) use (&$raised, $failure): void {
            $table = preg_quote($query->connection->getTablePrefix().'suppliers', '/');
            if (! $raised && preg_match('/^update\s+`?'.$table.'`?\s+set\s+`?balance/i', $query->sql)) {
                $raised = true;
                throw $failure;
            }
        });

        $this->withoutExceptionHandling();
        $data = [
            'supplier_id' => $this->supplier->id,
            'invoice_no' => 'QA-ROLLBACK',
            'purchase_date' => now()->toDateString(),
            'payment_method' => 'credit',
            'paid' => 0,
            'items' => [['product_id' => $product->id, 'qty' => 2, 'unit_cost' => 25]],
        ];
        try {
            $this->post(route('purchases.store'), $data);
            $this->fail('Expected the synthetic failure after the supplier write.');
        } catch (RuntimeException $actual) {
            $this->assertSame($failure, $actual);
        }

        $this->assertSame($before, $this->purchaseState($product));
        $this->post(route('purchases.store'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertEquals(2, $this->stock($product));
        $this->assertEquals(50, (float) $this->supplier->fresh()->balance);
        $this->assertSame($before['number'] + 1, $this->purchaseState($product)['number']);
    }

    public function test_supplier_scoped_invoice_duplicate_checks_guard_real_mysql_purchase_writes(): void
    {
        $product = $this->product('Supplier duplicate fixture', 'pcs', 450);
        $other = Supplier::create(['name' => 'Other test supplier', 'is_active' => true]);
        $data = [
            'supplier_id' => $this->supplier->id, 'invoice_no' => 'QA-DUP-SCOPED',
            'purchase_date' => now()->toDateString(), 'payment_method' => 'credit', 'total' => 25,
            'items' => [['product_id' => $product->id, 'unit' => 'pcs', 'unit_factor' => 1, 'qty' => 1, 'unit_cost' => 25]],
        ];
        $before = $this->purchaseState($product);
        $this->post(route('purchases.store'), $data + ['invoice_transfer' => 'test'])
            ->assertSessionHasErrors(['invoice_payment_verified']);
        $this->assertSame($before, $this->purchaseState($product));
        $review = $data + ['invoice_transfer' => 'test', 'invoice_payment_verified' => '1'];
        $reviewResponse = $this->postJson(route('purchases.invoice-scan.transfer'), $review)->assertOk();
        $review['invoice_transfer'] = $reviewResponse->json('token');
        $changed = $review;
        $changed['items'][0]['qty'] = 2;
        $changed['items'][0]['unit_cost'] = 12.5;
        $this->postJson(route('purchases.store'), $changed)->assertJsonValidationErrors('items');
        unset($changed['items'][0]['unit_cost']);
        $this->postJson(route('purchases.store'), $changed)->assertJsonValidationErrors('items.0.unit_cost');
        $this->assertSame($before, $this->purchaseState($product));
        $this->post(route('purchases.store'), $review)
            ->assertSessionHasNoErrors()->assertRedirect();
        $before = $this->purchaseState($product);
        $data['invoice_no'] = ' qa-dup-scoped ';
        $this->post(route('purchases.store'), $data)->assertSessionHasErrors(['invoice_no']);
        $this->assertSame($before, $this->purchaseState($product));
        $data['supplier_id'] = $other->id;
        $this->post(route('purchases.store'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertEquals(2, $this->stock($product));
        $this->assertEquals(25, (float) $other->fresh()->balance);
    }

    public function test_failure_during_purchase_items_rolls_back_grn_inventory_and_supplier_balance(): void
    {
        $product = $this->product('Purchase items rollback fixture', 'pcs', 450);
        $before = $this->purchaseState($product);
        $failure = new RuntimeException('Synthetic purchase-item failure');
        $raised = false;
        DB::listen(function (QueryExecuted $query) use (&$raised, $failure): void {
            if (! $raised && str_starts_with(strtolower(ltrim($query->sql)), 'insert into `purchase_items`')) {
                $raised = true;
                throw $failure;
            }
        });
        $this->withoutExceptionHandling();

        try {
            $this->post(route('purchases.store'), [
                'supplier_id' => $this->supplier->id,
                'invoice_no' => 'QA-ITEM-ROLLBACK',
                'purchase_date' => now()->toDateString(),
                'payment_method' => 'credit',
                'paid' => 0,
                'items' => [['product_id' => $product->id, 'qty' => 2, 'unit_cost' => 25]],
            ]);
            $this->fail('Expected synthetic purchase-item failure.');
        } catch (RuntimeException $actual) {
            $this->assertSame($failure, $actual);
        }

        $this->assertSame($before, $this->purchaseState($product));
        $this->assertSame(0.0, (float) $this->supplier->fresh()->balance);
    }

    public function test_failure_during_inventory_update_rolls_back_grn_header_items_and_supplier_balance(): void
    {
        $product = $this->product('Inventory rollback fixture', 'pcs', 450);
        $before = $this->purchaseState($product);
        $failure = new RuntimeException('Synthetic inventory update failure');
        $raised = false;
        DB::listen(function (QueryExecuted $query) use (&$raised, $failure): void {
            if (! $raised && str_starts_with(strtolower(ltrim($query->sql)), 'update `products`')) {
                $raised = true;
                throw $failure;
            }
        });
        $this->withoutExceptionHandling();

        try {
            $this->post(route('purchases.store'), [
                'supplier_id' => $this->supplier->id,
                'invoice_no' => 'QA-INVENTORY-ROLLBACK',
                'purchase_date' => now()->toDateString(),
                'payment_method' => 'credit',
                'paid' => 0,
                'items' => [['product_id' => $product->id, 'qty' => 2, 'unit_cost' => 25]],
            ]);
            $this->fail('Expected synthetic inventory failure.');
        } catch (RuntimeException $actual) {
            $this->assertSame($failure, $actual);
        }

        $this->assertSame($before, $this->purchaseState($product));
        $this->assertSame(0.0, (float) $this->supplier->fresh()->balance);
    }

    public function test_failure_during_grn_payment_record_rolls_back_all_writes(): void
    {
        $product = $this->product('Payment rollback fixture', 'pcs', 450);
        $before = $this->purchaseState($product);
        $failure = new RuntimeException('Synthetic purchase payment record failure');
        $raised = false;
        DB::listen(function (QueryExecuted $query) use (&$raised, $failure): void {
            if (! $raised && str_starts_with(strtolower(ltrim($query->sql)), 'insert into `purchases`')) {
                $raised = true;
                throw $failure;
            }
        });
        $this->withoutExceptionHandling();

        try {
            $this->post(route('purchases.store'), [
                'supplier_id' => $this->supplier->id,
                'invoice_no' => 'QA-PAYMENT-ROLLBACK',
                'purchase_date' => now()->toDateString(),
                'payment_method' => 'cash',
                'paid' => 25,
                'items' => [['product_id' => $product->id, 'qty' => 2, 'unit_cost' => 25]],
            ]);
            $this->fail('Expected synthetic payment-record failure.');
        } catch (RuntimeException $actual) {
            $this->assertSame($failure, $actual);
        }

        $this->assertSame($before, $this->purchaseState($product));
        $this->assertSame(0.0, (float) $this->supplier->fresh()->balance);
    }

    public function test_repeated_duplicate_grn_submission_does_not_create_or_stock_twice(): void
    {
        $product = $this->product('Repeated duplicate fixture', 'pcs', 450);
        $data = [
            'supplier_id' => $this->supplier->id,
            'invoice_no' => 'QA-REPEAT-DUPLICATE',
            'purchase_date' => now()->toDateString(),
            'payment_method' => 'credit',
            'paid' => 0,
            'items' => [['product_id' => $product->id, 'qty' => 2, 'unit_cost' => 25]],
        ];

        $this->post(route('purchases.store'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $before = $this->purchaseState($product);
        $this->post(route('purchases.store'), $data)->assertSessionHasErrors(['invoice_no']);

        $this->assertSame($before, $this->purchaseState($product));
        $this->assertEquals(2, $this->stock($product));
        $this->assertEquals(50, (float) $this->supplier->fresh()->balance);
    }

    public function test_scanner_payments_are_verified_before_posting(): void
    {
        $product = $this->product('Scanner payment fixture', 'pcs', 450);
        $data = [
            'supplier_id' => $this->supplier->id, 'invoice_no' => 'QA-PAY-VALIDATION',
            'purchase_date' => '2026-12-01', 'total' => 100,
            'due_date' => '2026-12-31', 'invoice_transfer' => 'offline',
            'invoice_payment_verified' => '1', 'note' => 'Reference QA-22',
            'items' => [['product_id' => $product->id, 'unit' => 'pcs', 'unit_factor' => 1, 'qty' => 1.25, 'unit_cost' => 80]],
        ];
        $before = $this->purchaseState($product);
        $reviewResponse = $this->postJson(route('purchases.invoice-scan.transfer'), $data)->assertOk();
        $data['invoice_transfer'] = $reviewResponse->json('token');
        foreach ([['cash', 101], ['credit', 1], ['card', null]] as [$method, $paid]) {
            $this->post(route('purchases.store'), $data + ['payment_method' => $method, 'paid' => $paid])
                ->assertSessionHasErrors('paid');
            $this->assertSame($before, $this->purchaseState($product));
        }
        $balance = 0;
        foreach ([['cash', 100], ['credit', 0], ['cash', 40], ['bank', 40], ['cheque', 40], ['card', 40]] as $i => [$method, $paid]) {
            $payment = $data;
            $payment['invoice_no'] = 'QA-PAY-'.$i;
            $reviewResponse = $this->postJson(route('purchases.invoice-scan.transfer'), $payment)->assertOk();
            $payment['invoice_transfer'] = $reviewResponse->json('token');
            $this->post(route('purchases.store'), $payment + [
                'payment_method' => $method, 'paid' => $paid,
            ])->assertSessionHasNoErrors()->assertRedirect();
            $this->assertDatabaseHas('purchases', [
                'invoice_no' => 'QA-PAY-'.$i, 'payment_method' => $method, 'paid' => $paid,
                'total' => 100, 'settled' => $paid, 'due_date' => $data['due_date'], 'note' => $data['note'],
            ]);
            $balance += 100 - $paid;
            $this->assertEquals($balance, $this->supplier->fresh()->balance);
            $this->assertEquals(($i + 1) * 1.25, $this->stock($product));
        }
    }

    private function purchaseState(Product $product): array
    {
        return [
            'purchases' => DB::table('purchases')->count(),
            'items' => DB::table('purchase_items')->count(),
            'movements' => DB::table('stock_movements')->count(),
            'stock' => $this->stock($product),
            'cost' => $product->fresh()->cost_price,
            'balance' => $this->supplier->fresh()->balance,
            'number' => (int) DB::table('doc_sequences')->where('key', 'purchase:'.$this->branch->id)->value('last_no'),
        ];
    }

    public function test_reviewed_fractional_rates_are_extended_before_rounding(): void
    {
        $product = $this->product('Fractional purchase', 'pcs', 1800);
        $review = [
            'invoice_transfer' => 'fractional', 'invoice_payment_verified' => '1',
            'supplier_id' => $this->supplier->id, 'purchase_date' => '2026-12-28', 'total' => 5457.38,
            'payment_method' => 'credit', 'paid' => 0, 'invoice_no' => 'QA-ROUND-'.$product->id,
            'items' => [
                ['product_id' => $product->id, 'unit' => 'pcs', 'unit_factor' => 1, 'qty' => 3, 'unit_cost' => '1245.375'],
                ['product_id' => $product->id, 'unit' => 'pcs', 'unit_factor' => 1, 'qty' => 2, 'unit_cost' => '860.625'],
            ],
        ];
        $reviewResponse = $this->postJson(route('purchases.invoice-scan.transfer'), $review)->assertOk();
        $review['invoice_transfer'] = $reviewResponse->json('token');
        $changed = $review;
        $changed['items'][1]['unit_cost'] = '860.626';
        $this->postJson(route('purchases.store'), $changed)->assertJsonValidationErrors('items');
        $this->post(route('purchases.store'), $review)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('purchase_items', ['product_id' => $product->id, 'unit_cost' => '1245.375', 'line_total' => '3736.13']);
        $this->assertDatabaseHas('purchase_items', ['product_id' => $product->id, 'unit_cost' => '860.625', 'line_total' => '1721.25']);
        $this->assertEquals(5457.38, $this->supplier->fresh()->balance);
        $this->assertDatabaseHas('product_stocks', ['product_id' => $product->id, 'qty' => 5, 'unit_cost' => '1091.4760']);
    }

    public function test_grn_rejects_quantity_that_rounds_to_zero(): void
    {
        $product = $this->product('Quantity precision fixture', 'pcs', 450);
        $before = $this->purchaseState($product);

        $this->post(route('purchases.store'), [
            'supplier_id' => $this->supplier->id,
            'purchase_date' => now()->toDateString(),
            'invoice_no' => 'QA-ZERO-PRECISION',
            'payment_method' => 'credit',
            'items' => [['product_id' => $product->id, 'qty' => '0.0004', 'unit_cost' => 25]],
        ])->assertSessionHasErrors(['items']);

        $this->assertSame($before, $this->purchaseState($product));
    }

    public function test_full_hardware_flow(): void
    {
        // ---- Item with a Bundle unit; cost = selling price - 40% ----
        $pipe = $this->product('Pvc pipe test', 'pcs', 450, [['name' => 'Bundle', 'factor' => 20, 'sell_price' => 8000]]);
        $this->assertEquals(270.00, (float) $pipe->cost_price);
        $bundle = DB::table('product_units')->where('product_id', $pipe->id)->first();
        $this->assertEquals(20, (float) $bundle->factor);

        // ---- Purchase order 3 bundles, receive 1 then 2 (partial receiving) ----
        $this->post(route('purchase-orders.store'), [
            'supplier_id' => $this->supplier->id, 'po_date' => now()->toDateString(),
            'items' => [['product_id' => $pipe->id, 'unit_id' => $bundle->id, 'qty' => 3, 'unit_cost' => 7000]],
        ])->assertSessionHasNoErrors();
        $po = DB::table('purchase_orders')->latest('id')->first();
        $poi = DB::table('purchase_order_items')->where('purchase_order_id', $po->id)->first();
        $this->get(route('purchases.create', ['po' => $po->id]))->assertOk()->assertSee($po->po_no);

        $grn = fn ($qty, $paid = 0, $extra = []) => $this->post(route('purchases.store'), $extra + [
            'supplier_id' => $this->supplier->id, 'purchase_order_id' => $po->id, 'purchase_date' => now()->toDateString(),
            'invoice_no' => 'INV-'.$qty, 'due_date' => now()->addDays(30)->toDateString(), 'paid' => $paid, 'payment_method' => 'cash',
            'items' => [['product_id' => $pipe->id, 'unit_id' => $bundle->id, 'purchase_order_item_id' => $poi->id, 'qty' => $qty, 'unit_cost' => 7000]],
        ])->assertSessionHasNoErrors();

        $grn(1, 7000);
        $this->assertEquals(20, $this->stock($pipe));
        $this->assertSame('partial', DB::table('purchase_orders')->where('id', $po->id)->value('status'));
        $grn(2);
        $this->assertEquals(60, $this->stock($pipe));
        $this->assertSame('received', DB::table('purchase_orders')->where('id', $po->id)->value('status'));
        $this->assertEquals(14000, (float) $this->supplier->fresh()->balance);
        $this->assertEquals(270.00, (float) $pipe->fresh()->cost_price, 'cost stays sell - 40% after a GRN');

        // ---- POS: 1 Bundle + 3 pcs, split card 5000 + cash 5000 ----
        $res = $this->postJson(route('pos.checkout'), [
            'items' => [['product_id' => $pipe->id, 'qty' => 1, 'unit_id' => $bundle->id], ['product_id' => $pipe->id, 'qty' => 3]],
            'discount_type' => 'amount', 'discount_value' => 0, 'payment_method' => 'split',
            'card_amount' => 5000, 'bank_amount' => 0, 'paid_amount' => 5000,
        ])->assertOk()->json();
        $sale = Sale::findOrFail($res['sale_id']);
        $this->assertEquals(9350, (float) $sale->total);
        $this->assertEquals(650, (float) $sale->change_amount);
        $this->assertEquals(4350, (float) $sale->cash_amount);
        $this->assertEquals(5000, (float) $sale->card_amount);
        $this->assertEquals(4800 + (3 * 270), (float) $sale->cost_total); // Configured cost-from-sell rule per sold unit
        $this->assertEquals(37, $this->stock($pipe));
        $this->get(route('pos.receipt', $sale))->assertOk()->assertSee('Bundle')->assertSee('Paid (Card)');

        // Short split payment without a customer is refused.
        $this->postJson(route('pos.checkout'), [
            'items' => [['product_id' => $pipe->id, 'qty' => 1]], 'discount_type' => 'amount',
            'payment_method' => 'split', 'card_amount' => 100, 'paid_amount' => 0,
        ])->assertStatus(422);

        // Selling more bundles than stock (37 pcs < 2 bundles = 40) is refused.
        $this->postJson(route('pos.checkout'), [
            'items' => [['product_id' => $pipe->id, 'qty' => 2, 'unit_id' => $bundle->id]], 'discount_type' => 'amount',
            'payment_method' => 'card',
        ])->assertStatus(422);

        // ---- Sales return of the bundle line puts 20 pcs back ----
        $bundleLine = DB::table('sale_items')->where('sale_id', $sale->id)->where('unit', 'Bundle')->first();
        $this->post(route('returns.store'), ['sale_id' => $sale->id, 'qty' => [$bundleLine->id => 1], 'refund_method' => 'cash'])->assertSessionHasNoErrors();
        $this->assertEquals(57, $this->stock($pipe));

        // ---- Measured sale: 12.5 m of wire, and 10 ft of the same wire ----
        $wire = $this->product('Wire test', 'm', 100, [['name' => 'ft', 'factor' => 0.3048, 'sell_price' => '']]);
        DB::transaction(fn () => \App\Services\StockService::apply($this->branch->id, [$wire->id => 100], 'opening'));
        $ft = DB::table('product_units')->where('product_id', $wire->id)->first();
        $res = $this->postJson(route('pos.checkout'), [
            'items' => [['product_id' => $wire->id, 'qty' => 12.5], ['product_id' => $wire->id, 'qty' => 10, 'unit_id' => $ft->id]],
            'discount_type' => 'amount', 'payment_method' => 'cash', 'paid_amount' => 2000,
        ])->assertOk()->json();
        $this->assertEquals(1250 + 304.8, round((float) Sale::find($res['sale_id'])->total, 2) + 0.0); // ft price = 100 * 0.3048 = 30.48
        $this->assertEquals(round(100 - 12.5 - 3.048, 3), $this->stock($wire));

        // Void restores base qty.
        $this->post(route('reports.void', $res['sale_id']))->assertSessionHasNoErrors();
        $this->assertEquals(100, $this->stock($wire));

        // ---- Purchase return 5 pcs on credit, supplier payment on an invoice ----
        $grnId = DB::table('purchases')->where('purchase_order_id', $po->id)->orderByDesc('id')->value('id');
        $this->post(route('purchase-returns.store'), [
            'supplier_id' => $this->supplier->id, 'purchase_id' => $grnId, 'return_date' => now()->toDateString(), 'refund_method' => 'credit',
            'items' => [['product_id' => $pipe->id, 'qty' => 5, 'unit_cost' => 350]],
        ])->assertSessionHasNoErrors();
        $this->assertEquals(52, $this->stock($pipe));
        $this->assertEquals(14000 - 1750, (float) $this->supplier->fresh()->balance);
        $this->assertEquals(1750, (float) DB::table('purchases')->where('id', $grnId)->value('settled'));

        $this->post(route('suppliers.payment', $this->supplier), ['amount' => 2250, 'method' => 'cheque', 'ref_no' => 'CHQ1', 'purchase_id' => $grnId])->assertSessionHasNoErrors();
        $this->assertEquals(4000, (float) DB::table('purchases')->where('id', $grnId)->value('settled'));
        $this->assertEquals(10000, (float) $this->supplier->fresh()->balance);

        // ---- Damaged stock ----
        $damagePrefix = 'DMG-'.$this->branch->code.'-';
        $damageSequenceKey = 'damage:'.$this->branch->id;
        $lastDamageReference = (int) DB::table('damages')->where('ref_no', 'like', $damagePrefix.'%')
            ->selectRaw('COALESCE(MAX(CAST(SUBSTRING(ref_no, ?) AS UNSIGNED)), 0) AS last_no', [strlen($damagePrefix) + 1])
            ->value('last_no');
        $lastDamageSequence = (int) (DB::table('doc_sequences')->where('key', $damageSequenceKey)->value('last_no') ?? 0);
        DB::table('doc_sequences')->updateOrInsert(
            ['key' => $damageSequenceKey],
            ['last_no' => max($lastDamageReference, $lastDamageSequence)],
        );
        $this->post(route('stock.damages.store'), ['product_id' => $pipe->id, 'qty' => 2, 'reason' => 'broken', 'damage_date' => now()->toDateString()])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertEquals(50, $this->stock($pipe));
        $this->assertEquals(540, (float) DB::table('damages')->latest('id')->value('total_cost'));

        // ---- Expenses + bank + drawer ----
        $this->post(route('bank.accounts.store'), ['name' => 'Test bank', 'opening_balance' => 1000, 'is_default' => 1, 'is_active' => 1])->assertSessionHasNoErrors();
        $this->post(route('expenses.store'), ['entry_date' => now()->toDateString(), 'category' => 'Electricity', 'amount' => 500, 'method' => 'bank'])->assertSessionHasNoErrors();
        $this->post(route('expenses.store'), ['entry_date' => now()->toDateString(), 'category' => 'Transport', 'amount' => 300, 'method' => 'cash'])->assertSessionHasNoErrors();

        $this->travel(2)->minutes(); // drawer only counts what happens after it is opened
        $this->post(route('drawer.open'), ['opening_float' => 2000])->assertSessionHasNoErrors();
        $drawer = DB::table('cash_drawers')->where('user_id', $this->admin->id)->where('status', 'open')->first();
        $this->postJson(route('pos.checkout'), [
            'items' => [['product_id' => $pipe->id, 'qty' => 2]], 'discount_type' => 'amount', 'payment_method' => 'cash', 'paid_amount' => 1000,
        ])->assertOk();
        $this->post(route('expenses.store'), ['entry_date' => now()->toDateString(), 'category' => 'Transport', 'amount' => 100, 'method' => 'cash'])->assertSessionHasNoErrors();
        // expected = 2000 + 900 - 100 = 2800; count 2750 -> short 50
        $this->post(route('drawer.close', $drawer->id), ['counted' => 2750])->assertSessionHasNoErrors();
        $closed = DB::table('cash_drawers')->where('id', $drawer->id)->first();
        $this->assertEquals(2800, (float) $closed->expected);
        $this->assertEquals(-50, (float) $closed->difference);
        $this->assertTrue(DB::table('cash_entries')->where('type', 'drawer_short')->where('amount', 50)->exists());

        // ---- Every page renders ----
        foreach ([
            route('pos'), route('drawer.index'), route('expenses.index'), route('cash-book.index'), route('bank.index'),
            route('inventory.index'), route('stock.adjustments'), route('stock.damages'), route('stock.valuation'), route('stock.valuation', ['branch' => 'all']),
            route('purchase-orders.index'), route('purchase-orders.create'), route('purchase-orders.show', $po->id),
            route('purchases.index'), route('purchases.create'), route('purchases.show', $grnId), route('purchases.invoices', ['status' => 'all']),
            route('purchase-returns.index'), route('purchase-returns.create', ['purchase' => $grnId]),
            route('suppliers.show', $this->supplier), route('products.edit', $pipe), route('products.create'),
            route('reports.profit'), route('reports.supplier-outstanding'), route('reports.price-history'), route('reports.price-history', ['product' => $pipe->id]),
            route('reports.supplier-payments'), route('reports.customer-collections'), route('reports.sales'), route('reports.products'),
            route('reports.out-of-stock', ['show' => 'low']), route('reports.item-movement'), route('reports.stock-movement'),
            route('reports.bill', $sale->id), route('returns.create', ['bill' => $sale->bill_no]), route('settings'),
        ] as $url) {
            $this->get($url)->assertOk();
        }
        // Cash book: today's bills = cash kept on each bill (split bill counts 4,350 cash, not its 9,350 total).
        $this->assertEquals((float) DB::table('sales')->where('sale_date', now()->toDateString())->sum('cash_amount'),
            4350 + 1554.8 + 900);
        $this->get(route('bank.index'))->assertSee('5,000.00');     // card part of the split bill
        $this->get(route('stock.valuation', ['export' => 'csv']))->assertOk();
        $this->getJson(route('pos.products', ['q' => 'Pvc pipe test']))->assertOk()->assertJsonPath('data.0.units.0.name', 'Bundle');
    }
}
