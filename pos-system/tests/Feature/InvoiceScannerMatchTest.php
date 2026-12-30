<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\InvoiceVision\ReplayArchive;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class InvoiceScannerMatchTest extends TestCase
{
    public function test_repeated_printed_code_with_conflicting_descriptions_requires_manual_selection(): void
    {
        $this->postJson(route('purchases.invoice-scan.match'), [
            'items' => [
                ['code' => 'CEM-001', 'name' => 'Elbow 20 mm'],
                ['code' => 'CEM-001', 'name' => 'Elbow 32 mm'],
                ['code' => '0042', 'name' => 'Uncatalogued fitting'],
            ],
        ])->assertOk()
            ->assertJsonCount(3, 'items')
            ->assertJsonPath('items.0.exact_match_id', null)
            ->assertJsonPath('items.1.exact_match_id', null)
            ->assertJsonPath('items.0.match_conflict', 'This printed code appears on rows with conflicting item details. Verify each product separately.')
            ->assertJsonPath('items.2.exact', false);
    }

    public function test_exact_product_code_with_conflicting_description_requires_manual_selection(): void
    {
        $this->postJson(route('purchases.invoice-scan.match'), [
            'items' => [['code' => 'CEM-001', 'name' => 'Copper Plumbing Tube']],
        ])->assertOk()
            ->assertJsonPath('items.0.matches.0.code', 'CEM-001')
            ->assertJsonPath('items.0.exact_match_id', null)
            ->assertJsonPath('items.0.match_conflict',
                'The printed description conflicts with the exact Item Master identifier. Verify the product manually.');
    }

    public function test_leading_zero_code_matches_only_when_catalog_dimensions_agree(): void
    {
        DB::table('products')->where('id', 23)->update(['code' => '0042', 'name' => 'PVC Elbow 20 mm']);

        $this->postJson(route('purchases.invoice-scan.match'), [
            'items' => [['code' => '0042', 'name' => 'PVC Elbow 63 mm']],
        ])->assertOk()
            ->assertJsonPath('items.0.matches.0.code', '0042')
            ->assertJsonPath('items.0.exact_match_id', null)
            ->assertJsonPath('items.0.match_conflict', 'The printed dimensions disagree with the matched Item Master product.');

        $this->postJson(route('purchases.invoice-scan.match'), [
            'items' => [['code' => '0042', 'name' => 'PVC Elbow 2 cm']],
        ])->assertOk()->assertJsonPath('items.0.exact_match_id', 23);
    }

    public function test_handwritten_internal_code_is_only_auto_selected_when_reliable_and_compatible(): void
    {
        $this->postJson(route('purchases.invoice-scan.match'), [
        'items' => [[
            'code' => 'UNREADABLE',
            'name' => 'Cement bag 20 mm',
            'unit' => 'BAGS',
            'internal_code_candidates' => [['value' => 'CEM-001', 'reliable' => true]],
        ]],
        ])->assertOk()
        ->assertJsonPath('items.0.exact_match_id', 23)
        ->assertJsonPath('items.0.internal_code_match.code', 'CEM-001');

        $this->postJson(route('purchases.invoice-scan.match'), [
        'items' => [[
            'code' => 'UNREADABLE',
            'name' => 'Copper tube 20 mm',
            'unit' => 'BAG',
            'internal_code_candidates' => [['value' => 'CEM-001', 'reliable' => true]],
        ]],
        ])->assertOk()
        ->assertJsonPath('items.0.exact_match_id', null)
        ->assertJsonPath('items.0.internal_code_match', null);

        $this->postJson(route('purchases.invoice-scan.match'), [
        'items' => [[
            'code' => 'UNREADABLE',
            'name' => 'Cement bag 20 mm',
            'unit' => 'DOZ',
            'internal_code_candidates' => [['value' => 'CEM-001', 'reliable' => true]],
        ]],
        ])->assertOk()
        ->assertJsonPath('items.0.exact_match_id', null)
        ->assertJsonPath('items.0.internal_code_match', null);

        $this->postJson(route('purchases.invoice-scan.match'), [
        'items' => [[
            'code' => 'UNREADABLE',
            'name' => 'Cement bag 20 mm',
            'unit' => 'BAG',
            'internal_code_candidates' => [['value' => 'CEM-001', 'reliable' => false]],
        ]],
        ])->assertOk()
        ->assertJsonPath('items.0.exact_match_id', null)
        ->assertJsonPath('items.0.internal_code_match', null)
        ->assertJsonPath('items.0.internal_code_suggestions.0.matches.0.id', 23);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('t', 32))]);
        Cache::flush();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role')->default('admin');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->text('value')->nullable();
        });
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('contact_person')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('brands', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('barcode')->nullable();
            $table->string('name');
            $table->unsignedBigInteger('brand_id')->nullable();
            $table->string('unit')->default('pcs');
            $table->decimal('cost_price', 12, 2)->default(0);
            $table->decimal('sell_price', 12, 2)->default(0);
            $table->decimal('reorder_level', 12, 3)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('invoice_match_mappings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('product_id');
            $table->string('source_code', 64)->nullable();
            $table->string('source_code_normalized', 64)->nullable();
            $table->string('source_name', 200)->nullable();
            $table->string('source_name_normalized', 200)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('approved_by_id')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });
        Schema::create('invoice_match_mapping_audit', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('mapping_id');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('action', 32);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('reason', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
        Schema::create('product_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('name');
            $table->decimal('factor', 14, 4);
            $table->decimal('sell_price', 12, 2)->nullable();
            $table->timestamps();
        });
        Schema::create('product_stocks', function (Blueprint $table) {
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('product_id');
            $table->decimal('qty', 14, 3)->default(0);
            $table->timestamp('updated_at')->nullable();
            $table->primary(['branch_id', 'product_id']);
        });
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->string('po_no');
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('status');
        });
        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('purchase_order_id');
            $table->unsignedBigInteger('product_id');
            $table->string('unit')->nullable();
            $table->decimal('unit_factor', 14, 4)->default(1);
            $table->decimal('qty', 12, 3);
            $table->decimal('received_qty', 12, 3)->default(0);
            $table->decimal('unit_cost', 12, 2);
        });
        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('purchase_order_id')->nullable();
            $table->string('ref_no');
            $table->string('invoice_no')->nullable();
            $table->date('purchase_date');
            $table->decimal('total', 14, 2)->default(0);
            $table->decimal('paid', 14, 2)->default(0);
            $table->decimal('settled', 14, 2)->default(0);
        });
        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('bank_name')->nullable();
            $table->string('account_no')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_default')->default(false);
        });

        DB::table('branches')->insert([
            'id' => 1, 'name' => 'Test Store', 'code' => 'TST', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('suppliers')->insert([
            'id' => 7, 'name' => 'Local Hardware Supply', 'contact_person' => 'Test Contact',
            'phone' => '00000000', 'email' => 'supplier@example.test', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('brands')->insert([
            'id' => 9, 'name' => 'Sample Brand',
        ]);
        DB::table('products')->insert([
            'id' => 23, 'code' => 'CEM-001', 'barcode' => '1234567890123', 'name' => 'Cement Bag',
            'brand_id' => 9, 'unit' => 'bag', 'cost_price' => 100, 'sell_price' => 150, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('product_units')->insert([
            'product_id' => 23, 'name' => 'Bundle', 'factor' => 5, 'sell_price' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('purchase_orders')->insert([
            'id' => 31, 'po_no' => 'PO-031', 'supplier_id' => 7, 'branch_id' => 1, 'status' => 'open',
        ]);
        DB::table('purchase_order_items')->insert([
            'id' => 41, 'purchase_order_id' => 31, 'product_id' => 23, 'unit' => 'Bundle',
            'unit_factor' => 5, 'qty' => 4, 'received_qty' => 1, 'unit_cost' => 500,
        ]);
        DB::table('purchases')->insert([
            'id' => 51, 'branch_id' => 1, 'supplier_id' => 7, 'ref_no' => 'GRN-TST-001',
            'invoice_no' => 'INV-DUP-1', 'purchase_date' => now()->toDateString(),
        ]);

        $this->actingAs(User::create([
            'name' => 'Local Test Admin',
            'email' => 'scanner-admin@example.test',
            'password' => 'local-test-password',
            'role' => 'admin',
            'is_active' => true,
        ]));
    }

    public function test_it_matches_existing_supplier_product_and_open_po_without_writing_grn_records(): void
    {
        $response = $this->postJson(route('purchases.invoice-scan.match'), [
            'supplier_name' => 'Local Hardware Supply',
            'invoice_no' => 'INV-NEW-8',
            'purchase_order_no' => 'PO-031',
            'purchase_order_id' => 31,
            'items' => [
                ['name' => 'Cement Bag', 'code' => 'CEM-001', 'barcode' => '1234567890123'],
                ['name' => 'Cement Bag'],
                ['name' => 'Item not in the master'],
            ],
        ])->assertOk();

        $response->assertJsonPath('exact_supplier_id', 7)
            ->assertJsonPath('purchase_orders.0.id', 31)
            ->assertJsonPath('items.0.matches.0.id', 23)
            ->assertJsonPath('items.0.matches.0.exact', true)
            ->assertJsonPath('items.0.matches.0.brand', 'Sample Brand')
            ->assertJsonPath('items.0.exact_match_id', 23)
            ->assertJsonPath('items.0.matches.0.po_item.id', 41)
            ->assertJsonPath('items.1.matches.0.id', 23)
            ->assertJsonPath('items.2.matches', [])
            ->assertJsonPath('duplicate_invoice', false)
            ->assertJsonPath('supplier_code_match_available', false);

        $this->assertSame(1, DB::table('purchases')->count());
        $this->assertSame(1, DB::table('products')->count());
        $this->assertSame(0, DB::table('product_stocks')->count());
    }

    public function test_it_matches_a_supplier_code_only_when_the_local_supplier_schema_supports_it(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->string('code')->nullable();
        });
        DB::table('suppliers')->where('id', 7)->update(['code' => 'SYN-SUP-007']);

        $this->postJson(route('purchases.invoice-scan.match'), [
            'supplier_name' => 'Unmatched OCR name',
            'supplier_code' => 'SYN-SUP-007',
            'invoice_no' => 'INV-CODE-1',
            'items' => [],
        ])->assertOk()
            ->assertJsonPath('supplier_code_match_available', true)
            ->assertJsonPath('exact_supplier_id', 7)
            ->assertJsonPath('suppliers.0.supplier_code', 'SYN-SUP-007');

        $this->assertSame(1, DB::table('purchases')->count());
        $this->assertSame(0, DB::table('product_stocks')->count());
    }

    public function test_it_matches_normalized_item_codes_without_creating_products_or_stock_movements(): void
    {
        $this->postJson(route('purchases.invoice-scan.match'), [
            'supplier_name' => 'Local Hardware Supply',
            'invoice_no' => 'INV-NORMALIZED-CODE',
            'items' => [
                ['name' => 'Different OCR description', 'code' => 'cem001'],
            ],
        ])->assertOk()
            ->assertJsonPath('items.0.matches.0.id', 23)
            ->assertJsonPath('items.0.matches.0.exact', true)
            ->assertJsonPath('items.0.matches.0.match_method', 'normalized_code');

        $this->assertSame(1, DB::table('products')->count());
        $this->assertSame(1, DB::table('purchases')->count());
        $this->assertSame(0, DB::table('product_stocks')->count());
    }

    public function test_approved_supplier_mapping_is_reused_for_matching(): void
    {
        DB::table('invoice_match_mappings')->insert([
            'branch_id' => 1,
            'supplier_id' => 7,
            'product_id' => 23,
            'source_code' => 'SYN-SUP-007',
            'source_code_normalized' => 'synsup007',
            'source_name' => null,
            'source_name_normalized' => null,
            'is_active' => true,
            'approved_by_id' => 1,
            'approved_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $response = $this->postJson(route('purchases.invoice-scan.match'), [
            'supplier_id' => 7,
            'items' => [['code' => 'SYN-SUP-007', 'name' => 'Mapped supplier item', 'unit' => 'BAG']],
        ]);
        $response->assertOk()
            ->assertJsonPath('items.0.exact', true)
            ->assertJsonPath('items.0.exact_match_id', 23);

        $this->postJson(route('purchases.invoice-scan.match'), [
            'items' => [['code' => 'SYN-SUP-007', 'name' => 'Mapped supplier item', 'unit' => 'BAG']],
        ])->assertOk()
            ->assertJsonPath('exact_supplier_id', 7)
            ->assertJsonPath('supplier_match_method', 'approved_mapping');
    }

    public function test_mapping_approval_and_deactivation_are_audited(): void
    {
        $approved = $this->postJson(route('purchases.invoice-scan.mappings.approve'), [
            'supplier_id' => 7,
            'product_id' => 23,
            'source_code' => 'SUP-NEW',
            'reason' => 'Verified from supplier invoice',
        ])->assertCreated();
        $mappingId = $approved->json('mapping_id');

        $this->assertDatabaseHas('invoice_match_mappings', [
            'id' => $mappingId,
            'branch_id' => 1,
            'supplier_id' => 7,
            'product_id' => 23,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('invoice_match_mapping_audit', [
            'mapping_id' => $mappingId,
            'action' => 'approved',
        ]);

        $this->postJson(route('purchases.invoice-scan.mappings.deactivate', $mappingId), [
            'reason' => 'Supplier catalogue changed',
        ])->assertOk()
            ->assertJsonPath('is_active', false);
        $this->assertDatabaseHas('invoice_match_mappings', [
            'id' => $mappingId,
            'is_active' => false,
        ]);
    }

    public function test_mapping_approval_is_admin_only_and_rejects_inactive_products(): void
    {
        $cashier = User::create([
            'name' => 'Cashier', 'email' => 'mapping-cashier@example.test', 'password' => bcrypt('password'),
            'role' => 'cashier', 'branch_id' => 1, 'is_active' => true,
        ]);
        $this->actingAs($cashier)->postJson(route('purchases.invoice-scan.mappings.approve'), [
            'supplier_id' => 7,
            'product_id' => 23,
            'source_code' => 'SUP-CASHIER',
        ])->assertForbidden();

        DB::table('products')->where('id', 23)->update(['is_active' => false]);
        $this->actingAs(User::where('email', 'scanner-admin@example.test')->firstOrFail());
        $this->postJson(route('purchases.invoice-scan.mappings.approve'), [
            'supplier_id' => 7,
            'product_id' => 23,
            'source_code' => 'SUP-INACTIVE',
        ])->assertUnprocessable();
    }

    public function test_exact_zero_padded_fixture_codes_retrieve_product_cost_and_unit_without_writes(): void
    {
        $codes = ['0007', '0008', '0009', '0010', '0011', '0012', '0013', '0014'];
        $items = [];
        foreach ($codes as $index => $code) {
            $id = 100 + $index;
            DB::table('products')->insert([
                'id' => $id,
                'code' => $code,
                'barcode' => null,
                'name' => "Fixture item {$code}",
                'unit' => 'pcs',
                'cost_price' => 125.50,
                'sell_price' => 200,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $items[] = ['code' => $code, 'name' => "Fixture item {$code}", 'unit' => 'NOS'];
        }
        DB::table('product_units')->insert([
            'product_id' => 100, 'name' => 'Packet', 'factor' => 12, 'sell_price' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->postJson(route('purchases.invoice-scan.match'), ['items' => $items])->assertOk();
        foreach ($codes as $index => $code) {
            $response->assertJsonPath("items.{$index}.exact_match_id", 100 + $index)
                ->assertJsonPath("items.{$index}.matches.0.code", $code)
                ->assertJsonPath("items.{$index}.matches.0.name", "Fixture item {$code}")
                ->assertJsonPath("items.{$index}.matches.0.cost_price", 125.5)
                ->assertJsonPath("items.{$index}.matches.0.unit", 'pcs');
        }
        $response->assertJsonPath('items.0.matches.0.units.0.name', 'Packet')
            ->assertJsonPath('items.0.matches.0.units.0.factor', 12);

        $this->assertSame(9, DB::table('products')->count());
        $this->assertSame(0, DB::table('product_stocks')->count());
        $this->assertSame(1, DB::table('purchases')->count());
    }

    public function test_generated_catalog_invoice_matches_supplier_products_and_purchase_units_offline(): void
    {
        $fixture = json_decode(
            file_get_contents(base_path('tests/fixtures/invoice-scanner/catalog-match-nine-products.expected.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $supplierId = 100;
        DB::table('suppliers')->insert([
            'id' => $supplierId,
            'name' => $fixture['supplier']['name'],
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $productIds = [];
        foreach ($fixture['catalog'] as $index => $product) {
            $id = 200 + $index;
            $productIds[$product['code']] = $id;
            DB::table('products')->insert([
                'id' => $id,
                'code' => $product['code'],
                'barcode' => null,
                'name' => $product['name'],
                'unit' => $product['base_unit'],
                'cost_price' => $product['cost_price'],
                'sell_price' => 0,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($product['purchase_unit'] !== $product['base_unit']) {
                DB::table('product_units')->insert([
                    'product_id' => $id,
                    'name' => $product['purchase_unit'],
                    'factor' => $product['unit_factor'],
                    'sell_price' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        $items = array_map(fn ($row) => [
            'code' => $row['product_code'],
            'name' => $row['description'],
            'unit' => $row['unit'],
            'package_size' => $row['package_size'],
        ], $fixture['rows']);
        $response = $this->postJson(route('purchases.invoice-scan.match'), [
            'supplier_name' => $fixture['supplier']['name'],
            'items' => $items,
        ])->assertOk()
            ->assertJsonPath('exact_supplier_id', $supplierId)
            ->assertJsonPath('supplier_match_method', 'exact_name')
            ->assertJsonCount(count($fixture['rows']), 'items');

        foreach ($fixture['rows'] as $index => $row) {
            $response->assertJsonPath("items.{$index}.exact_match_id", $productIds[$row['product_code']])
                ->assertJsonPath("items.{$index}.match_conflict", null);
        }
        $conflict = $this->postJson(route('purchases.invoice-scan.match'), ['items' => [[
            'code' => $fixture['catalog'][0]['code'], 'name' => $fixture['catalog'][1]['name'], 'unit' => 'PKT', 'package_size' => '5 NOS',
        ]]])->assertOk()->assertJsonPath('items.0.exact_match_id', null);
        $this->assertNotEmpty($conflict->json('items.0.match_conflict'));
        $this->assertSame(2, count(array_filter(
            $fixture['rows'],
            fn ($row) => $row['product_code'] === $fixture['reconciliation']['duplicate_codes'][0],
        )));
        $this->assertSame(0, DB::table('product_stocks')->count());
        $this->assertSame(1, DB::table('purchases')->count());
    }

    public function test_invoice_unit_aliases_match_equivalent_units_without_equating_tins_to_cans(): void
    {
        $items = [];
        foreach ([
            [150, 'PCS-001', 'Fastener Pieces', 'Pcs', 'Pieces'],
            [151, 'LEN-001', 'PVC Pipe Length', 'length', 'Lengths'],
            [152, 'ROL-001', 'Cable Roll', 'roll', 'Rolls'],
            [153, 'TIN-001', 'Paint Tin', 'tin', 'Tins'],
            [154, 'CAN-001', 'Paint Can', 'can', 'Tins'],
        ] as [$id, $code, $name, $catalogUnit, $invoiceUnit]) {
            DB::table('products')->insert([
                'id' => $id,
                'code' => $code,
                'barcode' => null,
                'name' => $name,
                'unit' => $catalogUnit,
                'cost_price' => 100,
                'sell_price' => 150,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $items[] = ['code' => $code, 'name' => $name, 'unit' => $invoiceUnit];
        }

        $this->postJson(route('purchases.invoice-scan.match'), [
            'items' => $items,
        ])->assertOk()
            ->assertJsonPath('items.0.exact_match_id', 150)
            ->assertJsonPath('items.1.exact_match_id', 151)
            ->assertJsonPath('items.2.exact_match_id', 152)
            ->assertJsonPath('items.3.exact_match_id', 153)
            ->assertJsonPath('items.4.exact_match_id', null)
            ->assertJsonPath('items.4.match_conflict',
                'The printed unit or package conflicts with the Item Master. Verify the product and unit.');
    }

    public function test_unreadable_invoice_code_matches_the_unique_exact_description_and_verified_packet_factor(): void
    {
        DB::table('products')->insert([
            'id' => 120,
            'code' => 'DEMO-UNREADABLE-ELBOW20',
            'barcode' => null,
            'name' => 'Sample elbow 20mm 1/2" (50 NOS)',
            'unit' => 'pcs',
            'cost_price' => 54,
            'sell_price' => 90,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('product_units')->insert([
            'product_id' => 120, 'name' => 'Packet', 'factor' => 50, 'sell_price' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->postJson(route('purchases.invoice-scan.match'), [
            'items' => [[
                'name' => 'Sample elbow 20mm 1/2" (50 NOS)',
                'unit' => 'PKT',
                'package_size' => '50 NOS',
            ]],
        ])->assertOk()
            ->assertJsonPath('items.0.exact_match_id', 120)
            ->assertJsonPath('items.0.matches.0.code', 'DEMO-UNREADABLE-ELBOW20')
            ->assertJsonPath('items.0.matches.0.cost_price', 54)
            ->assertJsonPath('items.0.matches.0.units.0.name', 'Packet')
            ->assertJsonPath('items.0.matches.0.units.0.factor', 50);

        $this->assertSame(2, DB::table('products')->count());
        $this->assertSame(0, DB::table('product_stocks')->count());
    }

    public function test_only_approved_supplier_aliases_resolve_to_an_active_supplier(): void
    {
        $request = ['supplier_name' => 'Example Supply Ltd.', 'items' => []];
        $url = route('purchases.invoice-scan.match');
        $this->postJson($url, $request)->assertOk()->assertJsonPath('exact_supplier_id', null);
        config(['invoice_ai.supplier_aliases' => [7 => ['Example Supply Ltd.']]]);
        $this->postJson($url, $request)->assertOk()->assertJsonPath('exact_supplier_id', 7)
            ->assertJsonPath('supplier_match_method', 'approved_alias');
        DB::table('suppliers')->where('id', 7)->update(['is_active' => false]);
        $this->postJson($url, $request)->assertOk()->assertJsonPath('exact_supplier_id', null);
    }

    public function test_it_matches_supplier_names_after_normalizing_case_and_punctuation(): void
    {
        $this->postJson(route('purchases.invoice-scan.match'), [
            'supplier_name' => 'local-hardware supply!',
            'items' => [],
        ])->assertOk()
            ->assertJsonPath('exact_supplier_id', 7)
            ->assertJsonPath('supplier_match_method', 'normalized_name');

        $this->assertSame(1, DB::table('purchases')->count());
        $this->assertSame(1, DB::table('suppliers')->count());
        $this->assertSame(0, DB::table('product_stocks')->count());
    }

    public function test_it_normalizes_recognized_supplier_company_suffixes(): void
    {
        $this->postJson(route('purchases.invoice-scan.match'), [
            'supplier_name' => 'LOCAL HARDWARE SUPPLY (Pvt.) Ltd.',
            'items' => [],
        ])->assertOk()
            ->assertJsonPath('exact_supplier_id', 7)
            ->assertJsonPath('supplier_match_method', 'normalized_name');
    }

    public function test_it_auto_selects_a_unique_supplier_name_candidate(): void
    {
        DB::table('suppliers')->where('id', 7)->update([
            'name' => '[DEMO ONLY] Example Supplier (synthetic)',
        ]);

        $this->postJson(route('purchases.invoice-scan.match'), [
            'supplier_name' => 'Example',
            'items' => [],
        ])->assertOk()
            ->assertJsonPath('exact_supplier_id', 7)
            ->assertJsonPath('supplier_match_method', 'unique_name_candidate');
    }

    public function test_it_uses_a_unique_existing_supplier_contact_match(): void
    {
        $this->postJson(route('purchases.invoice-scan.match'), [
            'supplier_name' => 'Unmatched OCR supplier',
            'supplier_phone' => '+1 (202) 555-0100',
            'supplier_email' => 'SUPPLIER@example.test',
            'items' => [],
        ])->assertOk()
            ->assertJsonPath('exact_supplier_id', 7)
            ->assertJsonPath('supplier_match_method', 'supplier_contact');
    }

    public function test_it_does_not_auto_select_when_supplier_name_and_code_identify_different_suppliers(): void
    {
        Schema::table('suppliers', fn (Blueprint $table) => $table->string('code')->nullable());
        DB::table('suppliers')->where('id', 7)->update(['code' => 'SYN-SUP-007']);
        DB::table('suppliers')->insert([
            'id' => 8, 'name' => 'Another Hardware Supplier', 'contact_person' => null, 'phone' => null,
            'email' => null, 'code' => 'SUP-008', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->postJson(route('purchases.invoice-scan.match'), [
            'supplier_name' => 'Local Hardware Supply',
            'supplier_code' => 'SUP-008',
            'items' => [],
        ])->assertOk()
            ->assertJsonPath('exact_supplier_id', null)
            ->assertJsonPath('supplier_match_method', 'ambiguous')
            ->assertJsonCount(2, 'suppliers');
    }

    public function test_it_suggests_but_does_not_select_a_description_match_with_a_conflicting_ocr_code(): void
    {
        $this->postJson(route('purchases.invoice-scan.match'), [
            'items' => [[
                'name' => ' cement-bag! ',
                'code' => 'OCR-CODE-ERROR',
            ]],
        ])->assertOk()
            ->assertJsonPath('items.0.exact_match_id', null)
            ->assertJsonPath('items.0.matches.0.id', 23)
            ->assertJsonPath('items.0.match_conflict', 'The printed identifier disagrees with the description match. Verify the Item Master product manually.')
            ->assertJsonPath('items.0.matches.0.match_method', 'normalized_name');

        $this->assertSame(1, DB::table('products')->count());
        $this->assertSame(1, DB::table('purchases')->count());
        $this->assertSame(0, DB::table('product_stocks')->count());
    }

    public function test_name_candidates_have_a_non_selecting_match_score(): void
    {
        $response = $this->postJson(route('purchases.invoice-scan.match'), [
            'items' => [['name' => 'Cement']],
        ])->assertOk();

        $candidate = $response->json('items.0.matches.0');
        $this->assertGreaterThan(0, $candidate['match_score']);
        $this->assertLessThan(100, $candidate['match_score']);
        $response->assertJsonPath('items.0.exact_match_id', null);

        $this->assertSame(1, DB::table('products')->count());
        $this->assertSame(0, DB::table('product_stocks')->count());
    }

    public function test_it_does_not_auto_select_when_normalized_product_codes_are_ambiguous(): void
    {
        DB::table('products')->insert([
            'id' => 24, 'code' => 'CEM001', 'barcode' => null, 'name' => 'Cement Bag Alternative',
            'unit' => 'bag', 'cost_price' => 100, 'sell_price' => 150, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->postJson(route('purchases.invoice-scan.match'), [
            'supplier_name' => 'Local Hardware Supply',
            'items' => [['name' => 'Cement Bag', 'code' => 'cem001']],
        ])->assertOk()
            ->assertJsonPath('items.0.exact', false)
            ->assertJsonPath('items.0.exact_match_id', null)
            ->assertJsonCount(2, 'items.0.matches');

        $this->assertSame(2, DB::table('products')->count());
        $this->assertSame(1, DB::table('purchases')->count());
        $this->assertSame(0, DB::table('product_stocks')->count());
    }

    public function test_it_blocks_conflicting_product_code_barcode_and_description_matches(): void
    {
        DB::table('products')->insert([
            'id' => 24, 'code' => 'PLY-204', 'barcode' => '9876543212345', 'name' => 'Plywood Sheet',
            'unit' => 'sheet', 'cost_price' => 100, 'sell_price' => 150, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->postJson(route('purchases.invoice-scan.match'), [
            'items' => [
                ['code' => 'CEM-001', 'barcode' => '9876543212345', 'name' => 'Plywood Sheet'],
                ['barcode' => '9876543212345', 'name' => 'Cement Bag'],
            ],
        ])->assertOk()
            ->assertJsonPath('items.0.exact_match_id', null)
            ->assertJsonPath('items.0.match_conflict',
                'The printed product code and barcode identify different Item Master products. Verify the invoice row manually.')
            ->assertJsonPath('items.1.exact_match_id', null)
            ->assertJsonPath('items.1.match_conflict',
                'The printed description conflicts with the exact Item Master identifier. Verify the product manually.');
    }

    public function test_it_auto_selects_matching_exact_codes_and_barcodes_when_details_agree(): void
    {
        DB::table('products')->insert([
            'id' => 24, 'code' => 'PLY-204', 'barcode' => '9876543212345', 'name' => 'Plywood Sheet',
            'unit' => 'sheet', 'cost_price' => 100, 'sell_price' => 150, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->postJson(route('purchases.invoice-scan.match'), [
            'items' => [
                ['code' => 'CEM-001', 'barcode' => 'not-in-catalog', 'name' => 'Cement Bag'],
                ['barcode' => '9876543212345', 'name' => 'Plywood Sheet'],
            ],
        ])->assertOk()
            ->assertJsonPath('items.0.exact_match_id', 23)
            ->assertJsonPath('items.1.exact_match_id', 24);
    }

    public function test_it_resolves_a_manually_selected_supplier_and_detects_duplicate_invoice_number(): void
    {
        $this->postJson(route('purchases.invoice-scan.match'), [
            'supplier_name' => 'Unknown OCR Supplier',
            'supplier_id' => 7,
            'invoice_no' => 'INV-DUP-1',
            'items' => [],
        ])->assertOk()
            ->assertJsonPath('exact_supplier_id', 7)
            ->assertJsonPath('suppliers.0.name', 'Local Hardware Supply')
            ->assertJsonPath('duplicate_invoice', true);

        $this->assertSame(1, DB::table('purchases')->count());
    }

    public function test_it_rejects_duplicate_invoice_submission_before_creating_a_purchase_or_stock(): void
    {
        $this->post(route('purchases.store'), [
            'supplier_id' => 7,
            'purchase_date' => now()->toDateString(),
            'invoice_no' => 'INV-DUP-1',
            'payment_method' => 'cash',
            'items' => [['product_id' => 23, 'qty' => 1, 'unit_cost' => 100]],
        ])->assertSessionHasErrors(['invoice_no']);

        $this->assertSame(1, DB::table('purchases')->count());
        $this->assertSame(0, DB::table('product_stocks')->count());
    }

    public function test_duplicate_review_is_scoped_to_the_confirmed_supplier(): void
    {
        DB::table('suppliers')->insert(['id' => 8, 'name' => 'Other Hardware Supply', 'is_active' => true]);
        foreach ([7 => true, 8 => false] as $supplier => $duplicate) {
            $this->postJson(route('purchases.invoice-scan.match'), [
                'supplier_id' => $supplier, 'invoice_no' => ' inv-dup-1 ', 'items' => [],
            ])->assertOk()->assertJsonPath('duplicate_invoice', $duplicate);
        }
    }

    public function test_layout_catalogue_precision_with_synthetic_identifiers(): void
    {
        $invoice = json_decode(file_get_contents(base_path('tests/fixtures/invoice-scanner/layout-response.json')), true, flags: JSON_THROW_ON_ERROR);
        $lines = [];
        foreach ($invoice['items'] as $i => $row) {
            DB::table('products')->insert([
                'id' => 100 + $i, 'code' => $row['product_code'], 'name' => $row['description'],
                'unit' => 'PCS', 'cost_price' => 1, 'sell_price' => 2, 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($row['unit'] === 'PKT') {
                DB::table('product_units')->insert([
                    'product_id' => 100 + $i, 'name' => 'Packet', 'factor' => [50, 50, 50, 50, 25, 25, 5, 5][$i],
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $lines[] = ['name' => $row['description'], 'code' => $row['product_code'],
                'unit' => $row['unit'], 'package_size' => $row['package_size']];
        }
        $response = $this->postJson(route('purchases.invoice-scan.match'), ['items' => $lines])->assertOk();
        foreach ($lines as $i => $line) {
            $response->assertJsonPath("items.$i.exact_match_id", 100 + $i);
        }
        $lines[2]['package_size'] = '100 PCS';
        $lines[3]['unit'] = 'kg';
        $lines[0]['name'] = $lines[1]['name'];
        $lines[1]['name'] = 'Copper sheet 300 mm';
        $this->postJson(route('purchases.invoice-scan.match'), ['items' => array_slice($lines, 0, 4)])
            ->assertOk()->assertJsonPath('items.0.exact_match_id', null)->assertJsonPath('items.1.exact_match_id', null)
            ->assertJsonPath('items.2.exact_match_id', null)->assertJsonPath('items.3.exact_match_id', null);
    }

    public function test_local_crop_inspection_remains_available_with_astra_verification_disabled(): void
    {
        config(['invoice_ai.enabled' => true, 'invoice_ai.allow_external' => true,
            'invoice_ai.provider' => 'openai', 'invoice_ai.keys.openai' => 'mock', 'invoice_ai.openai_targeted_verification' => false]);
        config(['invoice_ai.openai_model' => 'gpt-6.3-astra']);
        $page = $this->get(route('purchases.index'))->assertOk()
            ->assertSee('data-vision-prompt-version="astra-extraction-v5.2"', false)
            ->assertSee('id="invoiceVisualInspect"', false)
            ->assertSee('id="invoiceVisualConsent" disabled', false);
        if (getenv('INVOICE_LAYOUT_BROWSER') === '1') {
            file_put_contents(storage_path('app/private/layout-browser.html'), $page->getContent());
        }
    }

    public function test_free_extraction_methods_remain_available_when_normal_paid_mode_is_disabled(): void
    {
        config([
            'app.env' => 'local',
            'invoice_ai.enabled' => false,
            'invoice_ai.allow_external' => false,
            'invoice_ai.normal_mode_enabled' => false,
            'invoice_ai.single_request_final_test' => false,
            'invoice_ai.provider' => 'openai',
            'invoice_ai.openai_model' => \App\Services\InvoiceVision\OpenAi::ASTRA_MODEL,
            'invoice_ai.keys.openai' => 'test-openai',
        ]);

        $this->get(route('purchases.index'))->assertOk()
            ->assertSee('value="ocr" checked', false)
            ->assertSee('value="manual"', false)
            ->assertSee('value="ai" disabled', false)
            ->assertSee('Paid — OpenAI Vision')
            ->assertSee('AI Vision is currently unavailable. Local OCR and manual entry remain available.', false);
    }

    public function test_missing_openai_credential_keeps_paid_method_disabled_without_exposing_config_details(): void
    {
        config([
            'app.env' => 'production',
            'invoice_ai.enabled' => true,
            'invoice_ai.allow_external' => true,
            'invoice_ai.normal_mode_enabled' => true,
            'invoice_ai.single_request_final_test' => false,
            'invoice_ai.provider' => 'openai',
            'invoice_ai.openai_model' => \App\Services\InvoiceVision\OpenAi::ASTRA_MODEL,
            'invoice_ai.keys.openai' => null,
        ]);

        $this->get(route('purchases.index'))->assertOk()
            ->assertSee('Paid — OpenAI Vision')
            ->assertSee('value="ai" disabled', false)
            ->assertSee('AI Vision is currently unavailable. Local OCR and manual entry remain available.', false)
            ->assertDontSee('OPENAI_API_KEY', false);
    }

    public function test_legacy_astra_normal_mode_exposes_the_current_prompt_and_schema_versions(): void
    {
        config([
            'app.env' => 'local',
            'invoice_ai.enabled' => true,
            'invoice_ai.allow_external' => true,
            'invoice_ai.normal_mode_enabled' => true,
            'invoice_ai.single_request_final_test' => false,
            'invoice_ai.provider' => 'openai',
            'invoice_ai.openai_model' => \App\Services\InvoiceVision\OpenAi::LEGACY_ASTRA_MODEL,
            'invoice_ai.keys.openai' => 'mock',
        ]);

        $this->get(route('purchases.index'))->assertOk()
            ->assertSee('data-vision-prompt-version="astra-extraction-v5.2"', false)
            ->assertSee('data-vision-model="gpt-6.2-astra"', false);
    }

    public function test_single_request_final_test_page_is_local_only_one_page_and_explicitly_consented(): void
    {
        config([
            'app.env' => 'local',
            'invoice_ai.enabled' => true,
            'invoice_ai.allow_external' => true,
            'invoice_ai.single_request_final_test' => true,
            'invoice_ai.provider' => 'openai',
            'invoice_ai.openai_model' => 'gpt-6.3-astra',
            'invoice_ai.keys.openai' => 'mock',
            'invoice_ai.openai_targeted_verification' => true,
        ]);
        $page = $this->get(route('purchases.index'))->assertOk()
            ->assertSee('data-single-request-final-test="true"', false)
            ->assertSee('data-vision-pages="1"', false)
            ->assertSee('id="invoiceAllowVision"', false)
            ->assertSee('I authorize sending this invoice to OpenAI Vision for extraction.', false)
            ->assertDontSee('Single-request final-test mode is active.', false)
            ->assertSee('id="invoiceReplaySaved"', false)
            ->assertSee('id="invoiceSaveOfflineReview"', false);

        if (getenv('INVOICE_FINAL_TEST_BROWSER') === '1') {
            file_put_contents(storage_path('app/private/single-request-browser.html'), $page->getContent());
        }
    }

    public function test_archived_invoice_replay_is_the_primary_action_when_a_private_archive_exists(): void
    {
        $documentHash = str_repeat('a', 64);
        $archivePath = storage_path('framework/testing/invoice-replay-primary-action-'.bin2hex(random_bytes(6)));
        config([
            'invoice_ai.single_request_final_test' => true,
            'invoice_ai.replay_archive_path' => $archivePath,
            'app.env' => 'local',
        ]);
        app(ReplayArchive::class)->save((int) auth()->id(), $documentHash, [
            'provider' => 'openai',
            'model' => 'gpt-6.3-astra',
            'prompt_version' => 'astra-extraction-v5.1',
            'schema_version' => 'supplier-document-v3',
            'raw_response_base64' => base64_encode('{}'),
        ]);

        try {
            $this->get(route('purchases.index'))->assertOk()
                ->assertSee('data-replay-document-hash="'.$documentHash.'"', false)
                ->assertSee('class="btn btn-primary" id="invoiceReplaySaved"', false);
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory($archivePath);
        }
    }

    public function test_disputed_field_dialog_and_evidence_render_with_advanced_transcription_disabled(): void
    {
        config([
            'invoice_ai.enabled' => true,
            'invoice_ai.allow_external' => true,
            'invoice_ai.provider' => 'groq',
            'invoice_ai.visual_transcription' => false,
        ]);

        $this->get(route('purchases.index'))->assertOk()
            ->assertSee('id="invoiceVisualDialog"', false)
            ->assertSee('id="invoiceVisualResult"', false)
            ->assertSee('value="field"', false)
            ->assertDontSee('id="invoiceVisualOpen"', false);
    }

    public function test_existing_purchase_list_and_grn_pages_still_render_with_scanner_entry_point(): void
    {
        $this->get(route('purchases.index'))->assertOk()
            ->assertSee('AI Invoice Scanner')
            ->assertSee('Transfer to GRN')
            ->assertSee('Gross unit price')
            ->assertSee('Net unit price')
            ->assertSee('Final line total')
            ->assertSee('data-cost-from-sell-pct=', false)
            ->assertDontSee('invoiceFinalReviewConfirmed', false)
            ->assertSee('invoiceSupplierCode')
            ->assertSee('invoiceSupplierAddress')
            ->assertSee('Local Hardware Supply')
            ->assertSee('invoiceSupplierVatNumber')
            ->assertSee('invoicePaymentTerms')
            ->assertSee('invoiceDueDate')
            ->assertSee('invoiceReferenceNumber')
            ->assertSee('invoiceDeliveryNoteNumber')
            ->assertSee('invoiceCustomerReference')
            ->assertSee('Purchase Orders')
            ->assertSee('Supplier Invoices')
            ->assertSee('Purchase Returns')
            ->assertSee('New GRN');

        $this->get(route('purchases.create'))->assertOk()
            ->assertSee('Goods Received Note (GRN)')
            ->assertSee('Save GRN &amp; Update Stock', false);
    }
}
