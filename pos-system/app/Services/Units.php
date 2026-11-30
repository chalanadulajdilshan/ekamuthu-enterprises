<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Product units. Stock is always kept in the product's BASE unit (products.unit);
 * a product may also be sold / bought in other units (product_units), each with a
 * factor = how many base units one of it holds:
 *
 *   PVC pipe, base "pcs", unit "Bundle" factor 20   -> 1 bundle = 20 pcs of stock
 *   Wire,     base "m",   unit "ft"     factor 0.3048 -> 12.5 ft = 3.81 m of stock
 */
class Units
{
    /** Base units offered in the item master. */
    public const BASE = ['pcs', 'm', 'ft', 'inch', 'kg', 'g', 'l', 'ml', 'sqft', 'cuft', 'bundle', 'box', 'bag', 'roll', 'set', 'can', 'cube', 'pair', 'sheet', 'length'];

    /** Measured units: the POS asks for the quantity straight away (12.5 m). */
    public const MEASURED = ['m', 'cm', 'mm', 'ft', 'inch', 'in', 'kg', 'g', 'l', 'ml', 'sqft', 'sqm', 'cuft', 'cube'];

    /** Standard conversions offered when a product is set up: base => [unit => factor]. */
    public const PRESETS = [
        'm' => ['ft' => 0.3048, 'inch' => 0.0254, 'cm' => 0.01],
        'ft' => ['m' => 3.2808, 'inch' => 0.0833],
        'inch' => ['ft' => 12, 'm' => 39.3701],
        'kg' => ['g' => 0.001],
        'g' => ['kg' => 1000],
        'l' => ['ml' => 0.001],
        'ml' => ['l' => 1000],
        'sqft' => ['sqm' => 10.7639],
        'cuft' => ['cube' => 100],
    ];

    /**
     * Units of several products: product_id => [ [id, name, factor, price], ... ].
     * price is the unit's own price, or base price x factor.
     *
     * @param  array<int, float>  $basePrices  product_id => base selling price
     */
    public static function forProducts(array $basePrices): array
    {
        if (! $basePrices) {
            return [];
        }
        $out = [];
        $rows = DB::table('product_units')->whereIn('product_id', array_keys($basePrices))
            ->orderBy('product_id')->orderBy('factor')->get(['id', 'product_id', 'name', 'factor', 'sell_price']);
        foreach ($rows as $u) {
            $out[$u->product_id][] = [
                'id' => $u->id,
                'name' => $u->name,
                'factor' => (float) $u->factor,
                'price' => $u->sell_price !== null ? (float) $u->sell_price : round($basePrices[$u->product_id] * (float) $u->factor, 2),
            ];
        }

        return $out;
    }

    /**
     * Resolve the unit of a line. NULL / 0 unit id = base unit.
     *
     * @return array{unit: string, factor: float, sell_price: ?float}
     */
    public static function resolve(object $product, ?int $unitId, array $unitsById): array
    {
        if (! $unitId) {
            return ['unit' => $product->unit, 'factor' => 1.0, 'sell_price' => null];
        }
        $u = $unitsById[$unitId] ?? null;
        if (! $u || (int) $u->product_id !== (int) $product->id) {
            throw ValidationException::withMessages(['items' => "Unit not found for {$product->name}."]);
        }

        return ['unit' => $u->name, 'factor' => (float) $u->factor, 'sell_price' => $u->sell_price !== null ? (float) $u->sell_price : null];
    }

    /** product_units rows keyed by id, for the given unit ids. */
    public static function load(array $unitIds): array
    {
        $unitIds = array_values(array_filter(array_unique(array_map('intval', $unitIds))));

        return $unitIds ? DB::table('product_units')->whereIn('id', $unitIds)->get()->keyBy('id')->all() : [];
    }
}
