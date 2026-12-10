<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Rent equipment from the MAIN Ekamuthu system (connection "rent"), read-only, for the
 * public website. Every call is guarded: if that database cannot be reached the site
 * simply shows no rent items instead of an error page.
 *
 * Availability follows the rent system's own rules (ajax/php/equipment-master.php):
 *  - no_sub_items = 1 : SUM(sub_equipment.qty) minus quantity still out on rent bills
 *  - otherwise        : sub-items whose rental_status is 'available' or 'returned'
 */
class RentCatalog
{
    public static function enabled(): bool
    {
        return Cache::remember('shop.rent.enabled', 300, function () {
            try {
                DB::connection('rent')->table('equipment')->limit(1)->exists();

                return true;
            } catch (Throwable $e) {
                Log::warning('Website: rent database not reachable: '.$e->getMessage());

                return false;
            }
        });
    }

    /** Rent categories with item counts, for filters and the home page. */
    public static function categories(): Collection
    {
        if (! self::enabled()) {
            return collect();
        }

        return Cache::remember('shop.rent.categories', 300, fn () => self::guard(fn () => DB::connection('rent')
            ->table('equipment as e')
            ->join('equipment_category as ec', 'ec.id', '=', 'e.category')
            ->where('ec.is_active', 1)
            ->groupBy('ec.id', 'ec.name')
            ->orderBy('ec.name')
            ->get(['ec.id', 'ec.name', DB::raw('COUNT(*) AS count')]), collect()));
    }

    public static function count(): int
    {
        return (int) self::categories()->sum('count');
    }

    public static function paginate(?int $categoryId, string $term, int $perPage = 24): LengthAwarePaginator
    {
        $empty = new LengthAwarePaginator([], 0, $perPage);
        if (! self::enabled()) {
            return $empty;
        }

        return self::guard(function () use ($categoryId, $term, $perPage) {
            $q = self::base();
            if ($categoryId) {
                $q->where('e.category', $categoryId);
            }
            if ($term !== '') {
                foreach (preg_split('/\s+/u', $term) as $w) {
                    $like = '%'.addcslashes($w, '%_\\').'%';
                    $q->where(fn ($q) => $q->where('e.item_name', 'like', $like)->orWhere('e.code', 'like', $like));
                }
            }
            $page = $q->orderBy('e.item_name')->paginate($perPage)->withQueryString();
            self::attachAvailability($page->getCollection());

            return $page;
        }, $empty);
    }

    public static function find(int $id): ?object
    {
        if (! self::enabled()) {
            return null;
        }

        return self::guard(function () use ($id) {
            $row = self::base()->where('e.id', $id)->first();
            if ($row) {
                self::attachAvailability(collect([$row]));
            }

            return $row;
        });
    }

    /** A few items for the home page / "more like this", ones with a photo first. */
    public static function pick(int $limit, ?int $categoryId = null, ?int $exceptId = null): Collection
    {
        if (! self::enabled()) {
            return collect();
        }

        return self::guard(function () use ($limit, $categoryId, $exceptId) {
            $q = self::base();
            if ($categoryId) {
                $q->where('e.category', $categoryId);
            }
            if ($exceptId) {
                $q->where('e.id', '<>', $exceptId);
            }
            $rows = $q->orderByRaw("(e.image_name IS NOT NULL AND e.image_name <> '') DESC")
                ->orderByRaw('(e.rent_one_day > 0 OR e.rent_one_month > 0) DESC')
                ->orderBy('e.item_name')->limit($limit)->get();
            self::attachAvailability($rows);

            return $rows;
        }, collect());
    }

    /** "Scaffolding - පලංචි" -> ['Scaffolding', 'පලංචි'] (Sinhala part may be empty). */
    public static function splitName(string $name): array
    {
        $parts = array_map('trim', explode(' - ', $name, 2));

        return [$parts[0], $parts[1] ?? ''];
    }

    /** Font Awesome icon for an equipment type, picked from its English name. */
    public static function icon(string $name): string
    {
        $n = strtolower($name);
        foreach ([
            'scaffold' => 'fa-building', 'column' => 'fa-cubes-stacked', 'compressor' => 'fa-wind',
            'generator' => 'fa-bolt', 'pump' => 'fa-faucet-drip', 'mixer' => 'fa-trowel-bricks',
            'ladder' => 'fa-stairs', 'drill' => 'fa-screwdriver-wrench', 'breaker' => 'fa-person-digging',
            'rammer' => 'fa-person-digging', 'compactor' => 'fa-road-barrier', 'vibrator' => 'fa-wave-square',
            'grinder' => 'fa-gear', 'cutter' => 'fa-scissors', 'chain block' => 'fa-link', 'chain saw' => 'fa-tree',
            'jack' => 'fa-arrows-up-to-line', 'pallet' => 'fa-dolly', 'palet' => 'fa-dolly', 'pipe' => 'fa-grip-lines',
            'plate' => 'fa-square', 'weld' => 'fa-fire-flame-curved', 'cool plant' => 'fa-fire-flame-curved',
            'oil' => 'fa-oil-can', 'pressor' => 'fa-water', 'pressure' => 'fa-water', 'vacum' => 'fa-broom',
            'vacuum' => 'fa-broom', 'polish' => 'fa-spray-can-sparkles', 'gun' => 'fa-gun', 'flasher' => 'fa-lightbulb',
            'light' => 'fa-lightbulb', 'machin' => 'fa-gears',
        ] as $key => $icon) {
            if (str_contains($n, $key)) {
                return $icon;
            }
        }

        return 'fa-toolbox';
    }

    /** Public URL of an equipment photo (stored by the main site in /uploads/equipment). */
    public static function imageUrl(?string $file): ?string
    {
        if (! $file) {
            return null;
        }
        return main_site_url().'/uploads/equipment/'.rawurlencode($file);
    }

    private static function base(): Builder
    {
        return DB::connection('rent')->table('equipment as e')
            ->leftJoin('equipment_category as ec', 'ec.id', '=', 'e.category')
            ->where(fn ($q) => $q->where('ec.is_active', 1)->orWhereNull('ec.id'))
            ->select('e.id', 'e.code', 'e.item_name as name', 'e.size', 'e.rent_one_day', 'e.rent_one_month',
                'e.deposit_one_day', 'e.is_fixed_rate', 'e.image_name', 'e.no_sub_items',
                'e.category as category_id', 'ec.name as category');
    }

    /** Sets ->available (units ready to rent now) on each row, with 3 grouped queries per page. */
    private static function attachAvailability(Collection $rows): void
    {
        if ($rows->isEmpty()) {
            return;
        }
        $db = DB::connection('rent');
        $ids = $rows->pluck('id')->all();
        $noSub = $rows->where('no_sub_items', 1)->pluck('id')->all();

        $subAvail = $db->table('sub_equipment')->whereIn('equipment_id', $ids)
            ->groupBy('equipment_id')
            ->selectRaw("equipment_id, SUM(rental_status IN ('available', 'returned')) AS avail, SUM(qty) AS total_qty")
            ->get()->keyBy('equipment_id');

        $outOnRent = collect();
        if ($noSub) {
            $returns = $db->table('equipment_rent_returns')->groupBy('rent_item_id')
                ->selectRaw('rent_item_id, SUM(return_qty) AS ret');
            $outOnRent = $db->table('equipment_rent_items as eri')
                ->leftJoinSub($returns, 'r', 'r.rent_item_id', '=', 'eri.id')
                ->whereIn('eri.equipment_id', $noSub)
                ->where('eri.status', 'rented')
                ->where(fn ($q) => $q->whereNull('eri.sub_equipment_id')->orWhere('eri.sub_equipment_id', 0))
                ->groupBy('eri.equipment_id')
                ->selectRaw('eri.equipment_id, SUM(eri.quantity - COALESCE(r.ret, 0)) AS out_qty')
                ->pluck('out_qty', 'equipment_id');
        }

        foreach ($rows as $row) {
            $s = $subAvail->get($row->id);
            $row->available = (int) $row->no_sub_items === 1
                ? max(0, (float) ($s->total_qty ?? 0) - (float) ($outOnRent[$row->id] ?? 0))
                : (int) ($s->avail ?? 0);
            $row->image_url = self::imageUrl($row->image_name);
        }
    }

    private static function guard(callable $fn, $fallback = null)
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            Log::warning('Website: rent query failed: '.$e->getMessage());

            return $fallback;
        }
    }
}
