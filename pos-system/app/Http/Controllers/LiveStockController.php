<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\Category;
use App\Services\ProductSearch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Live Stock: every active item with its details and what is on hand right now.
 * Open to all users (read-only); the page re-polls itself so the numbers stay current.
 */
class LiveStockController extends Controller
{
    public function index(Request $request)
    {
        $branchId = app('currentBranch')->id;
        $branches = app('view')->shared('branches');
        $stockSql = 'COALESCE('.px('s').'.qty, 0)';
        $show = in_array($request->input('show'), ['all', 'low', 'out'], true) ? $request->input('show') : 'in';

        $base = DB::table('products')
            ->join('categories as c', 'c.id', '=', 'products.category_id')
            ->leftJoin('product_stocks as s', fn ($j) => $j->on('s.product_id', '=', 'products.id')->where('s.branch_id', '=', $branchId))
            ->where('products.is_active', true);
        if ($request->filled('category')) {
            $base->where('products.category_id', (int) $request->input('category'));
        }
        if ($request->filled('brand')) {
            $base->where('products.brand_id', (int) $request->input('brand'));
        }
        ProductSearch::apply($base, (string) $request->input('q', ''));

        // Header cards: counted before the in/low/out filter so they always show the full picture.
        $summary = (clone $base)->selectRaw(
            "COUNT(*) AS items, SUM($stockSql > 0) AS in_count,
             SUM($stockSql > 0 AND $stockSql <= ".px('products').".reorder_level) AS low_count,
             SUM($stockSql <= 0) AS out_count,
             SUM(GREATEST($stockSql, 0) * ".px('products').'.sell_price) AS retail_value'
        )->first();

        $q = (clone $base)
            ->leftJoin('sub_categories as sc', 'sc.id', '=', 'products.sub_category_id')
            ->leftJoin('brands as b', 'b.id', '=', 'products.brand_id')
            ->select('products.id', 'products.code', 'products.barcode', 'products.name', 'products.unit',
                'products.sell_price', 'products.reorder_level', 'c.name as category', 'sc.name as sub_category',
                'b.name as brand', DB::raw("$stockSql AS stock"));

        match ($show) {
            'in' => $q->whereRaw("$stockSql > 0"),
            'low' => $q->whereRaw("$stockSql > 0 AND $stockSql <= ".px('products').'.reorder_level'),
            'out' => $q->whereRaw("$stockSql <= 0"),
            default => null,
        };

        $items = $q->orderBy('products.name')->paginate(50)->appends($request->except('partial', 'page'));

        // Other branches' stock for just the rows on this page (PK lookup, no big pivot).
        $others = collect();
        if ($branches->count() > 1 && $items->isNotEmpty()) {
            $others = DB::table('product_stocks')
                ->whereIn('product_id', $items->pluck('id'))
                ->where('branch_id', '<>', $branchId)
                ->get(['product_id', 'branch_id', 'qty'])
                ->groupBy('product_id')
                ->map(fn ($rows) => $rows->pluck('qty', 'branch_id'));
        }

        $view = $request->boolean('partial') ? 'live-stock.table' : 'live-stock.index';

        return view($view, [
            'items' => $items,
            'others' => $others,
            'otherBranches' => $branches->where('id', '<>', $branchId)->values(),
            'summary' => $summary,
            'show' => $show,
            'categories' => Category::activeCached(),
            'brands' => Brand::where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }
}
