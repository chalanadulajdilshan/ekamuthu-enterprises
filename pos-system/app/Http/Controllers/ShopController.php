<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Setting;
use App\Services\ProductSearch;
use App\Services\RentCatalog;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Public company website (display only): home page, product catalogue and rent equipment.
 * No login, no cart, no checkout. Products come from the POS database; rent equipment is
 * read from the main Ekamuthu system (see RentCatalog).
 * Stock is shown only as In stock / Out of stock; quantities, cost prices and branch
 * details are never exposed.
 */
class ShopController extends Controller
{
    private const PER_PAGE = 24;

    private const SORTS = ['featured', 'name', 'price_asc', 'price_desc', 'new'];

    // ------------------------------------------------------------------ home

    public function home()
    {
        // Best-looking items first: with a photo, then with a price, then in stock.
        $featured = Cache::remember('shop.home.featured.'.Cache::get('products.count.v', 0), 600, fn () => $this->baseQuery()
            ->where(fn ($q) => $q->whereNotNull('products.image')->orWhere('products.sell_price', '>', 0))
            ->orderByRaw('('.px('products').'.image IS NOT NULL) DESC')
            ->orderByRaw('('.px('products').'.sell_price > 0) DESC')
            ->orderByRaw($this->inStockSql().' DESC')->orderByDesc('products.id')
            ->limit(8)->get());

        $stats = Cache::remember('shop.home.stats.'.Cache::get('products.count.v', 0), 600, fn () => (object) [
            'products' => $this->baseQuery()->count(),
            'brands' => DB::table('brands')->where('is_active', true)->count(),
        ]);

        $brands = Cache::remember('shop.home.brands', 600, fn () => DB::table('brands as b')
            ->join('products as p', 'p.brand_id', '=', 'b.id')
            ->where('b.is_active', true)->where('p.is_active', true)
            ->groupBy('b.id', 'b.name')->orderByRaw('COUNT(*) DESC')->limit(12)
            ->get(['b.id', 'b.name']));

        return view('shop.home', [
            'categories' => $this->categoriesWithCounts(),
            'featured' => $featured,
            'stats' => $stats,
            'brands' => $brands,
            'rentItems' => Cache::remember('shop.home.rent_items', 600, fn () => RentCatalog::pick(8)),
            'rentCategories' => RentCatalog::categories(),
        ]);
    }

    // ------------------------------------------------------------------ products

    public function index(Request $request)
    {
        $f = (object) [
            'categoryId' => $request->integer('category') ?: null,
            'subId' => $request->integer('sub') ?: null,
            'brandId' => $request->integer('brand') ?: null,
            'min' => $request->filled('min') ? max(0, (float) $request->input('min')) : null,
            'max' => $request->filled('max') ? max(0, (float) $request->input('max')) : null,
            'sort' => in_array($request->input('sort'), self::SORTS, true) ? $request->input('sort') : 'featured',
            'inStockOnly' => $request->boolean('stock'),
            'term' => trim((string) $request->input('q', '')),
        ];

        $q = $this->baseQuery();
        $this->applyFilters($q, $f);
        if ($f->brandId) {
            $q->where('products.brand_id', $f->brandId);
        }

        match ($f->sort) {
            'name' => $q->orderBy('products.name'),
            'price_asc' => $q->where('products.sell_price', '>', 0)->orderBy('products.sell_price')->orderBy('products.name'),
            'price_desc' => $q->orderByDesc('products.sell_price')->orderBy('products.name'),
            'new' => $q->orderByDesc('products.id'),
            // Priced items first, then in-stock, then ones with a photo.
            default => $q->orderByRaw('('.px('products').'.sell_price > 0) DESC')
                ->orderByRaw($this->inStockSql().' DESC')
                ->orderByRaw('('.px('products').'.image IS NOT NULL) DESC')
                ->orderBy('products.name'),
        };

        $items = $q->paginate(self::PER_PAGE)->withQueryString();

        $categories = $this->categoriesWithCounts();
        $current = $f->categoryId ? $categories->firstWhere('id', $f->categoryId) : null;

        // Sub-categories of the chosen category, with counts under the other filters.
        $subs = collect();
        if ($f->categoryId) {
            $sq = DB::table('products')->join('categories as c', 'c.id', '=', 'products.category_id')
                ->join('sub_categories as s', 's.id', '=', 'products.sub_category_id')
                ->where('products.is_active', true)->where('s.is_active', true)
                ->where('products.category_id', $f->categoryId);
            $this->applyFilters($sq, (object) array_merge((array) $f, ['categoryId' => null, 'subId' => null]));
            $subs = $sq->groupBy('s.id', 's.name')->orderBy('s.name')
                ->get(['s.id', 's.name', DB::raw('COUNT(*) AS count')]);
        }

        // Brands with counts under every filter except the brand itself.
        $bq = DB::table('products')->join('categories as c', 'c.id', '=', 'products.category_id')
            ->join('brands as b', 'b.id', '=', 'products.brand_id')
            ->where('products.is_active', true)->where('c.is_active', true)->where('b.is_active', true);
        $this->applyFilters($bq, $f);
        $brands = $bq->groupBy('b.id', 'b.name')->orderBy('b.name')
            ->get(['b.id', 'b.name', DB::raw('COUNT(*) AS count')]);
        if ($f->brandId && ! $brands->contains('id', $f->brandId)) {
            $chosen = DB::table('brands')->where('id', $f->brandId)->first(['id', 'name']);
            if ($chosen) {
                $brands->prepend((object) ['id' => $chosen->id, 'name' => $chosen->name, 'count' => 0]);
            }
        }

        return view('shop.index', [
            'items' => $items,
            'categories' => $categories,
            'current' => $current,
            'currentBrand' => $f->brandId ? $brands->firstWhere('id', $f->brandId) : null,
            'subs' => $subs,
            'brands' => $brands,
            'f' => $f,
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
            ->orderByRaw('('.px('products').'.sell_price > 0) DESC')
            ->orderByRaw($this->inStockSql().' DESC')
            ->orderByRaw(px('products').'.sub_category_id <=> ? DESC', [$item->sub_category_id])
            ->orderBy('products.name')
            ->limit(8)->get();

        return view('shop.show', [
            'item' => $item,
            'units' => $units,
            'related' => $related,
            'categories' => $this->categoriesWithCounts(),
        ]);
    }

    // ------------------------------------------------------------------ rent equipment

    public function rent(Request $request)
    {
        abort_unless(RentCatalog::enabled(), 404);
        $categoryId = $request->integer('category') ?: null;
        $term = trim((string) $request->input('q', ''));
        $rentCategories = RentCatalog::categories();

        return view('shop.rent', [
            'items' => RentCatalog::paginate($categoryId, $term, self::PER_PAGE),
            'rentCategories' => $rentCategories,
            'current' => $categoryId ? $rentCategories->firstWhere('id', $categoryId) : null,
            'term' => $term,
            'categoryId' => $categoryId,
        ]);
    }

    public function rentItem(int $id)
    {
        $item = RentCatalog::find($id);
        abort_unless($item, 404);

        return view('shop.rent-item', [
            'item' => $item,
            'related' => RentCatalog::pick(4, $item->category_id ? (int) $item->category_id : null, $item->id),
        ]);
    }

    // ------------------------------------------------------------------ helpers

    /** Active products with their labels and an in_stock flag. */
    private function baseQuery(): Builder
    {
        $q = DB::table('products')
            ->join('categories as c', 'c.id', '=', 'products.category_id')
            ->leftJoin('sub_categories as sc', 'sc.id', '=', 'products.sub_category_id')
            ->leftJoin('brands as b', 'b.id', '=', 'products.brand_id')
            ->where('products.is_active', true)
            ->where('c.is_active', true)
            ->select('products.id', 'products.code', 'products.name', 'products.unit', 'products.sell_price',
                'products.image', 'products.category_id', 'products.sub_category_id', 'products.brand_id',
                'c.name as category', 'sc.name as sub_category', 'b.name as brand',
                DB::raw($this->inStockSql().' AS in_stock'));

        if (Setting::val('site_hide_unpriced') === '1') {
            $q->where('products.sell_price', '>', 0);
        }

        return $q;
    }

    /** Category / sub / search / price / stock filters (not brand), shared by the list and the facet counts. */
    private function applyFilters(Builder $q, object $f): void
    {
        if ($f->categoryId) {
            $q->where('products.category_id', $f->categoryId);
        }
        if ($f->subId) {
            $q->where('products.sub_category_id', $f->subId);
        }
        if ($f->min !== null) {
            $q->where('products.sell_price', '>=', $f->min);
        }
        if ($f->max !== null && $f->max > 0) {
            $q->where('products.sell_price', '<=', $f->max);
        }
        if ($f->inStockOnly) {
            $q->whereRaw($this->inStockSql());
        }
        if (Setting::val('site_hide_unpriced') === '1') {
            $q->where('products.sell_price', '>', 0);
        }
        ProductSearch::apply($q, $f->term);
    }

    /** True when any branch holds a positive quantity (FK index on product_stocks.product_id). */
    private function inStockSql(): string
    {
        return 'EXISTS (SELECT 1 FROM '.px('product_stocks').' AS ps WHERE ps.product_id = '.px('products').'.id AND ps.qty > 0)';
    }

    /** Active categories with the number of active items in each (cached briefly). */
    private function categoriesWithCounts()
    {
        $hide = Setting::val('site_hide_unpriced') === '1';
        $counts = Cache::remember('shop.category_counts.'.Cache::get('products.count.v', 0).'.'.(int) $hide, 300, fn () => DB::table('products')
            ->where('is_active', true)->when($hide, fn ($q) => $q->where('sell_price', '>', 0))
            ->groupBy('category_id')
            ->selectRaw('category_id, COUNT(*) AS n')->pluck('n', 'category_id')->all());

        return Category::activeCached()
            ->map(fn ($c) => (object) ['id' => $c->id, 'name' => $c->name, 'icon' => $c->icon, 'count' => (int) ($counts[$c->id] ?? 0)])
            ->filter(fn ($c) => $c->count > 0)
            ->values();
    }
}
