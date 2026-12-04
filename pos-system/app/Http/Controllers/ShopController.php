<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Services\ProductSearch;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Public product catalogue ("online shop" look, display only).
 * No login, no cart, no checkout: visitors browse the active items entered in the POS.
 * Stock is shown only as In stock / Out of stock (summed over all branches); quantities,
 * cost prices and branch details are never exposed.
 */
class ShopController extends Controller
{
    private const PER_PAGE = 24;

    private const SORTS = ['name', 'price_asc', 'price_desc', 'new'];

    public function index(Request $request)
    {
        $categoryId = $request->integer('category') ?: null;
        $subId = $request->integer('sub') ?: null;
        $brandId = $request->integer('brand') ?: null;
        $sort = in_array($request->input('sort'), self::SORTS, true) ? $request->input('sort') : 'name';
        $inStockOnly = $request->boolean('stock');
        $term = trim((string) $request->input('q', ''));

        $q = $this->baseQuery();
        if ($categoryId) {
            $q->where('products.category_id', $categoryId);
        }
        if ($subId) {
            $q->where('products.sub_category_id', $subId);
        }
        if ($brandId) {
            $q->where('products.brand_id', $brandId);
        }
        if ($inStockOnly) {
            $q->whereRaw($this->inStockSql());
        }
        ProductSearch::apply($q, $term);

        match ($sort) {
            'price_asc' => $q->orderBy('products.sell_price')->orderBy('products.name'),
            'price_desc' => $q->orderByDesc('products.sell_price')->orderBy('products.name'),
            'new' => $q->orderByDesc('products.id'),
            default => $q->orderBy('products.name'),
        };

        $items = $q->paginate(self::PER_PAGE)->withQueryString();

        $categories = $this->categoriesWithCounts();
        $current = $categoryId ? $categories->firstWhere('id', $categoryId) : null;

        $subs = $categoryId
            ? DB::table('sub_categories')->where('category_id', $categoryId)->where('is_active', true)
                ->orderBy('name')->get(['id', 'name'])
            : collect();

        $brands = DB::table('brands')->where('is_active', true)
            ->whereExists(fn ($e) => $e->selectRaw('1')->from('products as bp')
                ->whereColumn('bp.brand_id', 'brands.id')->where('bp.is_active', true))
            ->orderBy('name')->get(['id', 'name']);

        return view('shop.index', [
            'items' => $items,
            'categories' => $categories,
            'current' => $current,
            'subs' => $subs,
            'brands' => $brands,
            'filters' => compact('categoryId', 'subId', 'brandId', 'sort', 'inStockOnly', 'term'),
        ]);
    }

    public function show(int $id)
    {
        $item = $this->baseQuery()->where('products.id', $id)->first();
        abort_unless($item, 404);

        // Extra selling units (box, dozen...): NULL price means base price x factor.
        $units = DB::table('product_units')->where('product_id', $id)->orderBy('factor')
            ->get(['name', 'factor', 'sell_price'])
            ->map(fn ($u) => (object) [
                'name' => $u->name,
                'factor' => (float) $u->factor,
                'price' => $u->sell_price !== null ? (float) $u->sell_price : (float) $item->sell_price * (float) $u->factor,
            ]);

        $related = $this->baseQuery()
            ->where('products.category_id', $item->category_id)
            ->where('products.id', '<>', $id)
            ->orderByRaw($this->inStockSql().' DESC')
            ->orderBy('products.name')
            ->limit(8)->get();

        return view('shop.show', [
            'item' => $item,
            'units' => $units,
            'related' => $related,
            'categories' => $this->categoriesWithCounts(),
        ]);
    }

    /** Active products with their labels and an in_stock flag. */
    private function baseQuery(): Builder
    {
        return DB::table('products')
            ->join('categories as c', 'c.id', '=', 'products.category_id')
            ->leftJoin('sub_categories as sc', 'sc.id', '=', 'products.sub_category_id')
            ->leftJoin('brands as b', 'b.id', '=', 'products.brand_id')
            ->where('products.is_active', true)
            ->where('c.is_active', true)
            ->select('products.id', 'products.code', 'products.name', 'products.unit', 'products.sell_price',
                'products.image', 'products.category_id', 'products.sub_category_id', 'products.brand_id',
                'c.name as category', 'sc.name as sub_category', 'b.name as brand',
                DB::raw($this->inStockSql().' AS in_stock'));
    }

    /** True when any branch holds a positive quantity (FK index on product_stocks.product_id). */
    private function inStockSql(): string
    {
        return 'EXISTS (SELECT 1 FROM '.px('product_stocks').' AS ps WHERE ps.product_id = '.px('products').'.id AND ps.qty > 0)';
    }

    /** Active categories with the number of active items in each (cached briefly). */
    private function categoriesWithCounts()
    {
        $counts = Cache::remember('shop.category_counts.'.Cache::get('products.count.v', 0), 300, fn () => DB::table('products')
            ->where('is_active', true)->groupBy('category_id')
            ->selectRaw('category_id, COUNT(*) AS n')->pluck('n', 'category_id')->all());

        return Category::activeCached()
            ->map(fn ($c) => (object) ['id' => $c->id, 'name' => $c->name, 'icon' => $c->icon, 'count' => (int) ($counts[$c->id] ?? 0)])
            ->filter(fn ($c) => $c->count > 0)
            ->values();
    }
}
