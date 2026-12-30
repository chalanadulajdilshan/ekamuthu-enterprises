<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\SubCategory;
use App\Services\ItemCode;
use App\Services\Pricing;
use App\Services\Units;
use App\Services\ProductSearch;
use App\Services\StockService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $branchId = app('currentBranch')->id;

        // Filters on products only -> index-only COUNT, then a deferred join for
        // the 25 rows shown (same technique as the POS grid; see PosController::products).
        $base = DB::table('products');
        if ($request->filled('category')) {
            $base->where('products.category_id', (int) $request->category);
        }
        if ($request->input('status') === 'inactive') {
            $base->where('products.is_active', false);
        } elseif ($request->input('status') !== 'all') {
            $base->where('products.is_active', true);
        }
        ProductSearch::apply($base, (string) $request->input('q', ''));

        $perPage = 25;
        $total = (clone $base)->count();
        $page = min(max((int) $request->input('page', 1), 1), max((int) ceil($total / $perPage), 1));
        $ids = (clone $base)->orderBy('products.name')->orderBy('products.id')
            ->forPage($page, $perPage)->pluck('products.id')->all();

        $rows = $ids ? DB::table('products')
            ->join('categories as c', 'c.id', '=', 'products.category_id')
            ->leftJoin('sub_categories as sc', 'sc.id', '=', 'products.sub_category_id')
            ->leftJoin('brands as b', 'b.id', '=', 'products.brand_id')
            ->leftJoin('product_stocks as s', fn ($j) => $j->on('s.product_id', '=', 'products.id')->where('s.branch_id', '=', $branchId))
            ->whereIn('products.id', $ids)
            ->get(['products.id', 'products.code', 'products.barcode', 'products.name', 'products.unit',
                'products.cost_price', 'products.sell_price', 'products.reorder_level', 'products.is_active', 'products.image',
                'c.name as category', 'sc.name as sub_category', 'b.name as brand', DB::raw('COALESCE('.px('s').'.qty, 0) AS stock')])
            ->keyBy('id') : collect();

        $items = collect($ids)->filter(fn ($id) => isset($rows[$id]))->map(fn ($id) => $rows[$id])->values();
        $products = (new LengthAwarePaginator($items, $total, $perPage, $page, [
            'path' => $request->url(), 'pageName' => 'page',
        ]))->withQueryString();

        return view('products.index', [
            'products' => $products,
            'categories' => Category::orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function beginInvoiceProduct(Request $request)
    {
        $data = $request->validate([
            'row' => 'required|integer|min:0|max:199',
            'name' => 'nullable|string|max:200',
            'unit' => 'nullable|string|max:32',
            'barcode' => 'nullable|string|max:64',
            'cost' => 'nullable|numeric|min:0',
        ]);
        $token = (string) \Illuminate\Support\Str::uuid();
        $request->session()->put('invoice_product', [
            'token' => $token, 'user' => $request->user()->id, 'branch' => app('currentBranch')->id,
            'expires' => time() + 1800, 'row' => (int) $data['row'],
            'prefill' => [
                'invoice_name' => mb_substr($data['name'] ?? '', 0, 150),
                'invoice_unit' => mb_substr($data['unit'] ?? '', 0, 15),
                'invoice_barcode' => $data['barcode'] ?? null,
                'invoice_cost' => $data['cost'] ?? null,
            ],
        ]);

        return response()->json(['token' => $token]);
    }

    private function registrationContext(Request $request): ?array
    {
        if (! $request->hasAny(['invoice_handoff_token', 'invoice_row_index']) && ! $request->routeIs('products.invoice-store')) {
            return null;
        }
        $context = $request->session()->get('invoice_product');
        abort_unless($context && ! isset($context['id']) && $context['expires'] >= time()
            && $context['token'] === $request->input('invoice_handoff_token')
            && $context['user'] === $request->user()->id && $context['branch'] === app('currentBranch')->id
            && (! $request->isMethod('post') || ($request->routeIs('products.invoice-store')
                && (string) $context['row'] === $request->input('invoice_row_index'))),
            409, 'This Item Master handoff has expired or was already used. Return to the invoice.');

        return $context;
    }

    public function create(Request $request)
    {
        $context = $this->registrationContext($request);
        $prefill = $context['prefill'] ?? $request->validate([
            'invoice_name' => 'nullable|string|max:150',
            'invoice_unit' => 'nullable|string|max:15',
            'invoice_cost' => 'nullable|numeric|min:0',
            'invoice_sell' => 'nullable|numeric|min:0',
            'invoice_barcode' => 'nullable|string|max:64',
        ]);
        $product = new Product([
            'is_active' => true,
            'unit' => ($prefill['invoice_unit'] ?? '') ?: 'pcs',
            'price_mode' => 'percent',
            'barcode' => $prefill['invoice_barcode'] ?? null,
            'name' => $prefill['invoice_name'] ?? null,
            'cost_price' => $prefill['invoice_cost'] ?? null,
            'sell_price' => $prefill['invoice_sell'] ?? null,
        ]);

        return view('products.form', $this->formData($product) + [
            'invoiceHandoffToken' => $context['token'] ?? null,
            'invoiceRowIndex' => $context['row'] ?? null,
        ]);
    }

    public function store(Request $request)
    {
        $context = $this->registrationContext($request);
        if ($context) {
            $request->merge(['opening_stock' => 0, 'auto_code' => 1, 'code' => null]);
        }
        $data = $this->validated($request);
        $units = $this->validatedUnits($request, $data['unit']);
        $opening = (float) $request->input('opening_stock', 0);
        $product = null;
        DB::transaction(function () use (&$data, &$units, &$opening, &$request, &$product, $context) {
            if ($context) {
                // Serialize scanner registrations sharing a generated code prefix.
                Category::whereKey($data['category_id'])->lockForUpdate()->firstOrFail();
                if (Product::where(collect($data)->only(['name', 'sub_category_id', 'brand_id', 'unit'])->all())->exists()) {
                    throw ValidationException::withMessages(['name' => 'This item already exists. Return to the invoice and select it.']);
                }
            }
            if ($request->boolean('auto_code')) {
                $data['code'] = $this->generateCode($data);
            }
            $product = Product::create($data);
            $this->saveUnits($product, $units);
            if ($opening != 0) {
                StockService::apply(app('currentBranch')->id, [$product->id => $opening], 'opening', 'product', $product->id, $request->user()->id, 'Opening stock');
            }
        });

        if ($context) {
            $request->session()->put('invoice_product.id', $product->id);
            return redirect()->route('purchases.index', [
                'scanner' => 1,
                'invoice_review' => $context['token'],
            ])->with('ok', 'Item created. Returning to invoice review.');
        }

        return redirect()->route('products.index', [
            'invoice_product_created' => $product->code,
            'invoice_product_created_name' => $product->name,
        ])->with('ok', 'Item created.');
    }

    public function edit(Product $product)
    {
        return view('products.form', $this->formData($product));
    }

    public function update(Request $request, Product $product)
    {
        $data = $this->validated($request, $product);
        $units = $this->validatedUnits($request, $data['unit']);
        if ($request->boolean('auto_code')) {
            $data['code'] = $this->generateCode($data, $product->id);
        }
        if ($request->hasFile('image') && $product->image) {
            Storage::disk('public')->delete($product->image);
        }
        DB::transaction(function () use ($product, $data, $units) {
            $product->update($data);
            $this->saveUnits($product, $units);
        });

        return redirect()->route('products.index')->with('ok', 'Item updated.');
    }

    public function destroy(Product $product)
    {
        $used = DB::table('sale_items')->where('product_id', $product->id)->exists()
            || DB::table('purchase_items')->where('product_id', $product->id)->exists();

        if ($used) {
            $product->update(['is_active' => false]);

            return back()->with('ok', 'Item has history, so it was deactivated instead of deleted.');
        }

        DB::transaction(function () use ($product) {
            DB::table('stock_movements')->where('product_id', $product->id)->delete();
            $product->delete();
        });
        if ($product->image) {
            Storage::disk('public')->delete($product->image);
        }

        return back()->with('ok', 'Item deleted.');
    }

    /**
     * Lightweight JSON search used by the purchase / PO / return forms.
     * last_cost = last GRN cost per base unit (what the supplier really charged).
     */
    public function search(Request $request)
    {
        $q = DB::table('products')->where('is_active', true)
            ->select('id', 'code', 'name', 'unit', 'cost_price', 'sell_price');
        ProductSearch::apply($q, (string) $request->input('q', ''));
        $rows = $q->orderBy('name')->limit(15)->get();

        $ids = $rows->pluck('id')->all();
        $units = Units::forProducts($rows->mapWithKeys(fn ($p) => [$p->id => (float) $p->sell_price])->all());
        $last = $ids ? DB::table('purchase_items as pi')
            ->joinSub(DB::table('purchase_items')->whereIn('product_id', $ids)->groupBy('product_id')->selectRaw('MAX(id) AS id'), 'x', 'x.id', '=', 'pi.id')
            ->pluck(DB::raw('ROUND('.px('pi').'.unit_cost / '.px('pi').'.unit_factor, 2)'), 'pi.product_id') : collect();

        return response()->json($rows->map(fn ($p) => (array) $p + [
            'units' => $units[$p->id] ?? [],
            'last_cost' => isset($last[$p->id]) ? (float) $last[$p->id] : null,
        ]));
    }

    /** Preview of the code the selected category / sub category / brand will get. */
    public function nextCode(Request $request)
    {
        $data = $request->validate([
            'category_id' => 'required|integer',
            'sub_category_id' => 'required|integer',
            'brand_id' => 'required|integer',
            'product_id' => 'nullable|integer',
        ]);

        return response()->json(['code' => $this->generateCode($data, $data['product_id'] ?? null)]);
    }

    private function generateCode(array $data, ?int $ignoreId = null): string
    {
        $cat = Category::findOrFail($data['category_id']);
        $sub = SubCategory::findOrFail($data['sub_category_id']);
        $brand = Brand::findOrFail($data['brand_id']);

        return ItemCode::nextProductCode($cat->code.$sub->code.$brand->code, $ignoreId);
    }

    private function formData(Product $product): array
    {
        return [
            'product' => $product,
            'units' => $product->exists ? $product->units()->get(['id', 'name', 'factor', 'sell_price']) : collect(),
            'costPct' => Pricing::pct(),
            'categories' => Category::orderBy('name')->get(['id', 'name', 'code']),
            'subCategories' => SubCategory::where('is_active', true)->orderBy('name')->get(['id', 'category_id', 'name', 'code']),
            'brands' => Brand::where('is_active', true)->orderBy('name')->get(['id', 'name', 'code']),
        ];
    }

    /**
     * Extra units: units[i][name], units[i][factor] (base qty in one), units[i][sell_price] (blank = base x factor).
     *
     * @return array<int, array{name: string, factor: float, sell_price: ?float}>
     */
    private function validatedUnits(Request $request, string $baseUnit): array
    {
        $request->validate([
            'units' => 'nullable|array|max:10',
            'units.*.name' => 'nullable|string|max:15',
            'units.*.factor' => 'nullable|numeric|gt:0|max:9999999',
            'units.*.sell_price' => 'nullable|numeric|min:0',
        ], ['units.*.factor.gt' => 'Each unit needs how many base units it holds (more than 0).']);

        $out = [];
        foreach ((array) $request->input('units', []) as $u) {
            $name = trim((string) ($u['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            if (strcasecmp($name, $baseUnit) === 0 || isset($out[mb_strtolower($name)])) {
                throw \Illuminate\Validation\ValidationException::withMessages(['units' => "Unit \"{$name}\" is listed twice (or is the base unit)."]);
            }
            if (empty($u['factor'])) {
                throw \Illuminate\Validation\ValidationException::withMessages(['units' => "Enter how many {$baseUnit} are in one {$name}."]);
            }
            $out[mb_strtolower($name)] = [
                'name' => $name,
                'factor' => round((float) $u['factor'], 4),
                'sell_price' => isset($u['sell_price']) && $u['sell_price'] !== '' ? round((float) $u['sell_price'], 2) : null,
            ];
        }

        return array_values($out);
    }

    /** Replace a product's extra units, keeping ids of units that stay (held bills point at them). */
    private function saveUnits(Product $product, array $units): void
    {
        $existing = DB::table('product_units')->where('product_id', $product->id)->get(['id', 'name'])
            ->keyBy(fn ($u) => mb_strtolower($u->name));
        $keep = [];
        $now = now();
        foreach ($units as $u) {
            $row = $u + ['updated_at' => $now];
            if ($e = $existing[mb_strtolower($u['name'])] ?? null) {
                DB::table('product_units')->where('id', $e->id)->update($row);
                $keep[] = $e->id;
            } else {
                $keep[] = DB::table('product_units')->insertGetId($row + ['product_id' => $product->id, 'created_at' => $now]);
            }
        }
        DB::table('product_units')->where('product_id', $product->id)->whereNotIn('id', $keep ?: [0])->delete();
    }

    private function validated(Request $request, ?Product $product = null): array
    {
        $request->merge(['name' => ItemCode::capitalise($request->input('name'))]);
        $auto = $request->boolean('auto_code');
        $data = $request->validate([
            'code' => [$auto ? 'nullable' : 'required', 'string', 'max:40', Rule::unique('products')->ignore($product)],
            'barcode' => ['nullable', 'string', 'max:64', Rule::unique('products')->ignore($product)],
            'name' => 'required|string|max:150',
            'category_id' => 'required|exists:categories,id',
            'sub_category_id' => ['required', Rule::exists('sub_categories', 'id')->where('category_id', (int) $request->input('category_id'))],
            'brand_id' => 'required|exists:brands,id',
            'price_mode' => 'required|in:percent,amount',
            'markup_value' => 'nullable|numeric|min:0',
            'unit' => 'required|string|max:15',
            'cost_price' => 'nullable|numeric|min:0',
            'sell_price' => 'required|numeric|min:0',
            'reorder_level' => 'nullable|numeric|min:0',
            'image' => 'nullable|image|max:2048',
            'opening_stock' => 'nullable|numeric',
        ], [
            'sub_category_id.required' => 'Select a sub category.',
            'sub_category_id.exists' => 'The sub category does not belong to the selected category.',
            'brand_id.required' => 'Select a brand.',
        ]);
        unset($data['opening_stock']);
        $data['markup_value'] = $data['markup_value'] ?? 0;
        $data['cost_price'] = Pricing::active() ? Pricing::costFromSell((float) $data['sell_price']) : (float) ($data['cost_price'] ?? 0);
        $data['is_active'] = $request->boolean('is_active');
        $data['reorder_level'] = $data['reorder_level'] ?? 0;
        $data['barcode'] = ($data['barcode'] ?? null) ?: null;

        if ($request->hasFile('image')) {
            $data['image'] = $request->file('image')->store('products', 'public');
        } else {
            unset($data['image']);
        }

        return $data;
    }
}
