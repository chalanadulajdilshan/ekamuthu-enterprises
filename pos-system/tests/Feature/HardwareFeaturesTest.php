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
        $this->assertEquals(5610, (float) $sale->cost_total); // 8000*.6 + 3*270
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
