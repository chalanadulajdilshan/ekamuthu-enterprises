<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\Purchase;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Services\ProductSearch;
use App\Services\Pricing;
use App\Services\PurchaseService;
use App\Services\Units;
use App\Services\InvoiceVision\ReplayArchive;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PurchaseController extends Controller
{
    public function index(Request $request)
    {
        $q = DB::table('purchases as p')
            ->join('suppliers as s', 's.id', '=', 'p.supplier_id')
            ->leftJoin('purchase_orders as o', 'o.id', '=', 'p.purchase_order_id')
            ->where('p.branch_id', app('currentBranch')->id)
            ->select('p.id', 'p.ref_no', 'p.invoice_no', 'p.purchase_date', 'p.total', 'p.paid', 'p.settled', 's.name as supplier', 'o.po_no');

        if ($request->filled('from')) {
            $q->where('p.purchase_date', '>=', $request->from);
        }
        if ($request->filled('to')) {
            $q->where('p.purchase_date', '<=', $request->to);
        }
        if ($request->filled('supplier')) {
            $q->where('p.supplier_id', (int) $request->supplier);
        }
        if ($term = trim((string) $request->q)) {
            $q->where(fn ($w) => $w->where('p.ref_no', 'like', "%{$term}%")->orWhere('p.invoice_no', 'like', "{$term}%"));
        }

        $companyArn = false;
        $showReplay = $request->user()->isAdmin() && config('app.env') === 'local'
            && (! $companyArn || $request->boolean('replay'));
        $availableReplay = $showReplay
            ? app(ReplayArchive::class)->latestForUser((int) $request->user()->id)
            : null;

        $handoff = $request->session()->get('invoice_product');
        $registration = null;
        if ($handoff && $handoff['token'] === $request->query('invoice_review')
            && $handoff['user'] === $request->user()->id && $handoff['branch'] === app('currentBranch')->id
            && $handoff['expires'] >= time()) {
            $product = isset($handoff['id']) ? DB::table('products')->where('is_active', true)
                ->where('id', $handoff['id'])->first(['id', 'name', 'code']) : null;
            $registration = ['row' => $handoff['row'], 'product' => $product];
        }

        return view('purchases.index', [
            'invoiceRegistration' => $registration,
            'purchases' => $q->orderByDesc('p.id')->paginate(25)->withQueryString(),
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'purchaseCostFromSellPct' => Pricing::pct(),
            'companyArn' => $companyArn,
            'showReplay' => $showReplay,
            'replayDocumentHash' => $availableReplay['document_hash'] ?? null,
        ]);
    }

    /**
     * Read-only matching of browser-extracted invoice hints against this POS database.
     * The uploaded document and OCR text are never sent to or stored by the server.
     */
    public function matchInvoice(Request $request)
    {
        $data = $request->validate([
            'supplier_name' => 'nullable|string|max:160',
            'supplier_code' => 'nullable|string|max:64',
            'supplier_phone' => 'nullable|string|max:40',
            'supplier_email' => 'nullable|email|max:160',
            'supplier_id' => 'nullable|integer|exists:suppliers,id',
            'invoice_no' => 'nullable|string|max:60',
            'purchase_order_no' => 'nullable|string|max:60',
            'purchase_order_id' => 'nullable|integer',
            'items' => 'nullable|array|max:100',
            'items.*.name' => 'nullable|string|max:200',
            'items.*.code' => 'nullable|string|max:64',
            'items.*.barcode' => 'nullable|string|max:64',
            'items.*.brand' => 'nullable|string|max:100',
            'items.*.package_size' => 'nullable|string|max:100',
            'items.*.unit' => 'nullable|string|max:32',
            'items.*.internal_code_candidates' => 'nullable|array|max:8',
            'items.*.internal_code_candidates.*.value' => 'required|string|max:64',
            'items.*.internal_code_candidates.*.reliable' => 'required|boolean',
        ]);

        $supplierName = trim((string) ($data['supplier_name'] ?? ''));
        $supplierCode = trim((string) ($data['supplier_code'] ?? ''));
        $supplierPhone = preg_replace('/\D+/', '', (string) ($data['supplier_phone'] ?? ''));
        $supplierEmail = mb_strtolower(trim((string) ($data['supplier_email'] ?? '')));
        $supplierCodeColumn = collect(['supplier_code', 'code'])
            ->first(fn ($column) => Schema::hasColumn('suppliers', $column));
        $supplierColumns = ['id', 'name', 'contact_person', 'phone', 'email'];
        if ($supplierCodeColumn) {
            $supplierColumns[] = $supplierCodeColumn.' as supplier_code';
        }
        $supplierNameMatches = collect();
        $normalizedSupplierMatches = collect();
        $supplierCodeMatches = collect();
        $supplierContactMatches = collect();
        $supplierCandidates = collect();
        $exactSupplier = null;
        $supplierMatchMethod = 'unmatched';

        if ($supplierName !== '') {
            $supplierNameMatches = DB::table('suppliers')->where('is_active', true)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($supplierName)])
                ->orderBy('name')->limit(10)->get($supplierColumns)
                ->map(fn ($supplier) => (array) $supplier)->values();
            $normalizedSupplierName = $this->normalizeSupplierMatchText($supplierName);
            $normalizedSupplierMatches = DB::table('suppliers')->where('is_active', true)
                ->orderBy('name')->get($supplierColumns)
                ->map(fn ($supplier) => (array) $supplier)
                ->filter(fn ($supplier) => $this->normalizeSupplierMatchText($supplier['name']) === $normalizedSupplierName)
                ->values();
            $supplierCandidates = DB::table('suppliers')->where('is_active', true)
                ->where('name', 'like', '%'.addcslashes($supplierName, '%_\\').'%')
                ->orderBy('name')->limit(10)->get($supplierColumns)
                ->map(fn ($supplier) => (array) $supplier)->values();
        }
        if ($supplierCode !== '' && $supplierCodeColumn) {
            $supplierCodeMatches = DB::table('suppliers')->where('is_active', true)
                ->whereRaw('LOWER('.$supplierCodeColumn.') = ?', [mb_strtolower($supplierCode)])
                ->orderBy('name')->limit(10)->get($supplierColumns)
                ->map(fn ($supplier) => (array) $supplier)->values();
        }
        if ($supplierEmail !== '') {
            $supplierContactMatches = $supplierContactMatches->concat(
                DB::table('suppliers')->where('is_active', true)
                    ->whereRaw('LOWER(TRIM(email)) = ?', [$supplierEmail])
                    ->get($supplierColumns)->map(fn ($supplier) => (array) $supplier),
            );
        }
        if ($supplierPhone !== '') {
            $supplierContactMatches = $supplierContactMatches->concat(
                DB::table('suppliers')->where('is_active', true)->whereNotNull('phone')
                    ->orderBy('name')->get($supplierColumns)
                    ->filter(fn ($supplier) => preg_replace('/\D+/', '', (string) $supplier->phone) === $supplierPhone)
                    ->map(fn ($supplier) => (array) $supplier),
            );
        }
        $supplierContactMatches = $supplierContactMatches->unique('id')->values();
        // Only an explicitly configured, active supplier may claim an alias.
        $aliasIds = collect(config('invoice_ai.supplier_aliases', []))
            ->filter(fn ($names, $id) => $supplierName !== '' && is_array($names)
                && collect($names)->contains(fn ($alias) => is_string($alias)
                    && mb_strtolower(trim($alias)) === mb_strtolower(trim($supplierName))))
            ->keys();
        $aliasMatches = $aliasIds->isEmpty() ? collect() : DB::table('suppliers')
            ->where('is_active', true)->whereIn('id', $aliasIds)->get($supplierColumns)
            ->map(fn ($supplier) => (array) $supplier);
        $approvedMappingSupplierIds = collect();
        $approvedMappingSuppliers = collect();
        if (Schema::hasTable('invoice_match_mappings')) {
            $mappingSourceCodes = collect($data['items'] ?? [])
                ->map(fn ($line) => $this->normalizeMatchText($line['code'] ?? ''))
                ->filter()->unique()->values();
            $mappingSourceNames = collect($data['items'] ?? [])
                ->map(fn ($line) => $this->normalizeMatchText($line['name'] ?? ''))
                ->filter()->unique()->values();
            if ($mappingSourceCodes->isNotEmpty() || $mappingSourceNames->isNotEmpty()) {
                $approvedMappingSupplierIds = DB::table('invoice_match_mappings')
                    ->where('branch_id', app('currentBranch')->id)
                    ->where('is_active', true)
                    ->where(function ($where) use ($mappingSourceCodes, $mappingSourceNames) {
                        if ($mappingSourceCodes->isNotEmpty()) {
                            $where->whereIn('source_code_normalized', $mappingSourceCodes);
                            if ($mappingSourceNames->isNotEmpty()) {
                                $where->orWhereIn('source_name_normalized', $mappingSourceNames);
                            }
                        } elseif ($mappingSourceNames->isNotEmpty()) {
                            $where->whereIn('source_name_normalized', $mappingSourceNames);
                        }
                    })
                    ->pluck('supplier_id')->unique()->values();
                if ($approvedMappingSupplierIds->isNotEmpty()) {
                    $approvedMappingSuppliers = DB::table('suppliers')->where('is_active', true)
                        ->whereIn('id', $approvedMappingSupplierIds)
                        ->orderBy('name')->get($supplierColumns)
                        ->map(fn ($supplier) => (array) $supplier)->values();
                }
            }
        }

        if (! empty($data['supplier_id'])) {
            $exactSupplier = DB::table('suppliers')->where('is_active', true)
                ->where('id', (int) $data['supplier_id'])->first($supplierColumns);
            $exactSupplier = $exactSupplier ? (array) $exactSupplier : null;
            $supplierMatchMethod = $exactSupplier ? 'manual' : 'unmatched';
            $supplierCandidates = $exactSupplier ? collect([$exactSupplier]) : collect();
        } else {
            $strongMatches = collect([
                $supplierNameMatches,
                $normalizedSupplierMatches,
                $supplierCodeMatches,
                $supplierContactMatches,
                $aliasMatches,
            ])->filter(fn ($matches) => $matches->isNotEmpty());
            $identifiedSupplierIds = $strongMatches->flatten(1)->pluck('id')
                ->concat($approvedMappingSupplierIds)->unique()->values();
            if ($identifiedSupplierIds->count() > 1) {
                $supplierMatchMethod = 'ambiguous';
            } elseif ($identifiedSupplierIds->count() === 1) {
                $matchedId = (int) $identifiedSupplierIds->first();
                $exactSupplier = $supplierNameMatches->firstWhere('id', $matchedId)
                    ?? $normalizedSupplierMatches->firstWhere('id', $matchedId)
                    ?? $supplierCodeMatches->firstWhere('id', $matchedId)
                    ?? $supplierContactMatches->firstWhere('id', $matchedId)
                    ?? $aliasMatches->firstWhere('id', $matchedId)
                    ?? $approvedMappingSuppliers->firstWhere('id', $matchedId);
                $supplierMatchMethod = $supplierNameMatches->contains('id', $matchedId) ? 'exact_name'
                    : ($normalizedSupplierMatches->contains('id', $matchedId) ? 'normalized_name'
                        : ($supplierCodeMatches->contains('id', $matchedId) ? 'supplier_code' : 'supplier_contact'));
                if ($supplierMatchMethod === 'supplier_contact'
                    && ! $supplierContactMatches->contains('id', $matchedId)) {
                    $supplierMatchMethod = $aliasMatches->contains('id', $matchedId) ? 'approved_alias' : 'approved_mapping';
                }
            } elseif ($supplierNameMatches->count() > 1 || $normalizedSupplierMatches->count() > 1
                || $supplierCodeMatches->count() > 1 || $supplierContactMatches->count() > 1) {
                $supplierMatchMethod = 'ambiguous';
            }
            $supplierCandidates = $supplierNameMatches
                ->concat($normalizedSupplierMatches)
                ->concat($supplierCodeMatches)
                ->concat($supplierContactMatches)
                ->concat($aliasMatches)
                ->concat($approvedMappingSuppliers)
                ->concat($supplierCandidates)
                ->unique('id')->values();
            if ($supplierMatchMethod === 'unmatched' && $supplierCandidates->count() === 1
                && mb_strlen($this->normalizeSupplierMatchText($supplierName)) >= 3) {
                $candidate = $supplierCandidates->first();
                $candidateName = $this->normalizeSupplierMatchText((string) $candidate['name']);
                $extractedName = $this->normalizeSupplierMatchText($supplierName);
                if (str_contains($candidateName, $extractedName) || str_contains($extractedName, $candidateName)) {
                    $exactSupplier = $candidate;
                    $supplierMatchMethod = 'unique_name_candidate';
                }
            }
            if ($exactSupplier && ! $supplierCandidates->contains('id', $exactSupplier['id'])) {
                $supplierCandidates->prepend($exactSupplier);
            }
        }
        $suppliers = $supplierCandidates->take(10)->values();
        $supplierId = $exactSupplier['id'] ?? null;

        $purchaseOrders = collect();
        if (! empty($data['purchase_order_no'])) {
            $purchaseOrders = DB::table('purchase_orders')
                ->where('branch_id', app('currentBranch')->id)
                ->whereIn('status', ['open', 'partial'])
                ->where('po_no', 'like', '%'.addcslashes(trim($data['purchase_order_no']), '%_\\').'%')
                ->when($supplierId, fn ($query) => $query->where('supplier_id', $supplierId))
                ->orderByDesc('id')->limit(10)
                ->get(['id', 'po_no', 'supplier_id', 'status'])
                ->map(fn ($order) => (array) $order)
                ->values();
        }

        $selectedPo = null;
        if (! empty($data['purchase_order_id'])) {
            $selectedPo = DB::table('purchase_orders')
                ->where('id', (int) $data['purchase_order_id'])
                ->where('branch_id', app('currentBranch')->id)
                ->whereIn('status', ['open', 'partial'])
                ->when($supplierId, fn ($query) => $query->where('supplier_id', $supplierId))
                ->first(['id', 'supplier_id']);
        }

        $invoiceItems = collect($data['items'] ?? [])->values();
        $conflictingCodes = $invoiceItems->filter(fn ($line) => $this->normalizeMatchText($line['code'] ?? '') !== '')
            ->groupBy(fn ($line) => $this->normalizeMatchText($line['code']))
            ->filter(function ($rows) {
                foreach (['name', 'brand', 'package_size'] as $field) {
                    if ($rows->map(fn ($row) => $this->normalizeMatchText($row[$field] ?? ''))->filter()->unique()->count() > 1) {
                        return true;
                    }
                }

                return false;
            });
        $catalogBrandsAvailable = Schema::hasColumn('products', 'brand_id') && Schema::hasTable('brands');
        $hasCatalogBrands = $invoiceItems->contains(fn ($line) => ! empty($line['brand']))
            && $catalogBrandsAvailable;
        $items = $invoiceItems->map(function ($line, $index) use ($selectedPo, $conflictingCodes, $hasCatalogBrands, $catalogBrandsAvailable, $supplierId) {
            $code = trim((string) ($line['code'] ?? ''));
            $barcode = trim((string) ($line['barcode'] ?? ''));
            $name = trim((string) ($line['name'] ?? ''));
            $mappingProductIds = collect();
            if (Schema::hasTable('invoice_match_mappings') && $supplierId) {
                $mappingQuery = DB::table('invoice_match_mappings')
                    ->where('branch_id', app('currentBranch')->id)
                    ->where('supplier_id', (int) $supplierId)
                    ->where('is_active', true);
                $normalizedCode = $this->normalizeMatchText($code);
                $normalizedName = $this->normalizeMatchText($name);
                if ($normalizedCode !== '') {
                    $mappingQuery->where(function ($where) use ($normalizedCode, $normalizedName) {
                        $where->where('source_code_normalized', $normalizedCode);
                        if ($normalizedName !== '') {
                            $where->orWhere('source_name_normalized', $normalizedName);
                        }
                    });
                } elseif ($normalizedName !== '') {
                    $mappingQuery->where('source_name_normalized', $normalizedName);
                } else {
                    $mappingQuery->whereRaw('1 = 0');
                }
                $mappingProductIds = $mappingQuery->pluck('product_id')->unique()->values();
            }
            $query = DB::table('products')->where('is_active', true)
                ->select('id', 'code', 'barcode', 'name', 'unit', 'cost_price', 'sell_price');

            if ($code !== '' || $barcode !== '') {
                $query->where(function ($where) use ($code, $barcode) {
                    if ($code !== '') {
                        $where->where('code', $code)->orWhere('barcode', $code);
                    }
                    if ($barcode !== '' && $barcode !== $code) {
                        if ($code === '') {
                            $where->where('barcode', $barcode);
                        } else {
                            $where->orWhere('barcode', $barcode);
                        }
                    }
                });
            } elseif ($name !== '') {
                if (DB::connection()->getDriverName() === 'mysql') {
                    ProductSearch::apply($query, $name);
                } else {
                    $like = '%'.addcslashes($name, '%_\\').'%';
                    $query->where(fn ($where) => $where->where('name', 'like', $like)
                        ->orWhere('code', 'like', $like)->orWhere('barcode', 'like', $like));
                }
            } else {
                $query->whereRaw('1 = 0');
            }

            $matches = $query->orderBy('name')->limit(8)->get();
            if ($mappingProductIds->isNotEmpty()) {
                $mappedProducts = DB::table('products')->where('is_active', true)
                    ->whereIn('id', $mappingProductIds)
                    ->select('id', 'code', 'barcode', 'name', 'unit', 'cost_price', 'sell_price')
                    ->get();
                $matches = $matches->concat($mappedProducts)->unique('id')->take(24)->values();
            }
            $normalizedCode = $this->normalizeMatchText($code);
            $hasExactIdentifier = $matches->contains(fn ($product) => ($code !== '' && $code === $product->code)
                || (($barcode ?: $code) !== '' && ($barcode ?: $code) === $product->barcode));
            if ($mappingProductIds->isEmpty() && ! $hasExactIdentifier && $normalizedCode !== '') {
                $normalizedCodeSql = $this->normalizedColumnSql('code');
                $matches = DB::table('products')->where('is_active', true)
                    ->whereRaw($normalizedCodeSql.' = ?', [$normalizedCode])
                    ->select('id', 'code', 'barcode', 'name', 'unit', 'cost_price', 'sell_price')
                    ->orderBy('name')->limit(8)->get();
            }
            if (! $matches->count() && $name !== '') {
                $query = DB::table('products')->where('is_active', true)
                    ->select('id', 'code', 'barcode', 'name', 'unit', 'cost_price', 'sell_price');
                if (DB::connection()->getDriverName() === 'mysql') {
                    ProductSearch::apply($query, $name);
                } else {
                    $like = '%'.addcslashes($name, '%_\\').'%';
                    $query->where(fn ($where) => $where->where('name', 'like', $like)
                        ->orWhere('code', 'like', $like)->orWhere('barcode', 'like', $like));
                }
                $matches = $query->orderBy('name')->limit(8)->get();
            }
            $normalizedName = $this->normalizeDescriptionText($name);
            $descriptionKey = $this->descriptionKey($name);
            if ($normalizedName !== '') {
                $normalizedNameMatches = DB::table('products')->where('is_active', true)
                    ->where(fn ($query) => $query->where('name', $name)
                        ->orWhereRaw($this->normalizedColumnSql('name').' = ?', [$normalizedName]))
                    ->select('id', 'code', 'barcode', 'name', 'unit', 'cost_price', 'sell_price')
                    ->orderBy('name')->limit(8)->get();
                if ($normalizedNameMatches->isNotEmpty()) {
                    $hasIdentifierMatch = $matches->contains(function ($product) use ($code, $barcode, $normalizedCode) {
                        return ($code !== '' && strcasecmp($code, (string) $product->code) === 0)
                            || ($barcode !== '' && $product->barcode !== null && strcasecmp($barcode, (string) $product->barcode) === 0)
                            || ($code !== '' && $normalizedCode === $this->normalizeMatchText((string) $product->code));
                    });
                    $matches = ($hasIdentifierMatch
                        ? $matches->concat($normalizedNameMatches)
                        : $normalizedNameMatches->concat($matches))
                        ->unique('id')->take(8)->values();
                }
            }

            $spellingFallback = false;
            if ($matches->isEmpty() && $code === '' && $barcode === '' && empty($line['internal_code_candidates'])
                && preg_match('/\b(?:equal|equl)\b/i', $name)) {
                // Both normal search paths require every word. Check the alternate
                // spelling without dropping fractions or truncating duplicate matches.
                $spellingFallback = true;
                $tokens = $this->spellingTokens($name);
                $alternate = preg_match('/\bequal\b/i', $name) ? 'equl' : 'equal';
                $matches = DB::table('products')->where('is_active', true)
                    ->where('name', 'like', '%'.$alternate.'%')
                    ->select('id', 'code', 'barcode', 'name', 'unit', 'cost_price', 'sell_price')
                    ->get()->filter(fn ($product) => $this->spellingTokens($product->name) === $tokens)
                    ->values();
            }

            $internalCandidateEvidence = [];
            $internalCandidateResults = [];
            foreach ($line['internal_code_candidates'] ?? [] as $internalCandidate) {
                $candidateCode = trim($internalCandidate['value']);
                if ($candidateCode === '') {
                    continue;
                }
                $candidateMatches = DB::table('products')->where('is_active', true)
                    ->where('code', $candidateCode)
                    ->select('id', 'code', 'barcode', 'name', 'unit', 'cost_price', 'sell_price')
                    ->orderBy('name')->limit(8)->get();
                $candidateMethod = 'exact_code';
                if ($candidateMatches->isEmpty()) {
                    $candidateMatches = DB::table('products')->where('is_active', true)
                        ->whereRaw($this->normalizedColumnSql('code').' = ?', [$this->normalizeMatchText($candidateCode)])
                        ->select('id', 'code', 'barcode', 'name', 'unit', 'cost_price', 'sell_price')
                        ->orderBy('name')->limit(8)->get();
                    $candidateMethod = 'normalized_code';
                }
                $uniqueCandidate = $candidateMatches->count() === 1;
                $candidateProductIds = $candidateMatches->pluck('id')->map(fn ($id) => (int) $id)->all();
                $internalCandidateResults[] = [
                    'value' => $candidateCode,
                    'reliable' => (bool) $internalCandidate['reliable'],
                    'match_method' => $candidateMethod,
                    'product_ids' => $candidateProductIds,
                    'unique' => $uniqueCandidate,
                ];
                foreach ($candidateMatches as $candidateProduct) {
                    $internalCandidateEvidence[$candidateProduct->id][] = [
                        'value' => $candidateCode,
                        'reliable' => (bool) $internalCandidate['reliable'],
                        'unique' => $uniqueCandidate,
                        'candidate_method' => $candidateMethod,
                    ];
                }
            }
            if ($internalCandidateEvidence) {
                $internalProducts = DB::table('products')->where('is_active', true)
                    ->whereIn('id', array_keys($internalCandidateEvidence))
                    ->select('id', 'code', 'barcode', 'name', 'unit', 'cost_price', 'sell_price')
                    ->orderBy('name')->limit(24)->get();
                $matches = $matches->concat($internalProducts)->unique('id')->take(24)->values();
            }

            $units = Units::forProducts($matches->mapWithKeys(fn ($product) => [
                $product->id => (float) $product->sell_price,
            ])->all());
            $poItems = $selectedPo && $matches->isNotEmpty()
                ? DB::table('purchase_order_items')
                    ->where('purchase_order_id', $selectedPo->id)
                    ->whereIn('product_id', $matches->pluck('id'))
                    ->whereColumn('received_qty', '<', 'qty')
                    ->orderBy('id')->get(['id', 'product_id', 'unit', 'unit_factor', 'qty', 'received_qty', 'unit_cost'])
                    ->groupBy('product_id')
                : collect();

            $matches = $matches->map(function ($product) use ($units, $name, $code, $barcode, $normalizedCode, $normalizedName, $descriptionKey, $spellingFallback, $poItems, $internalCandidateEvidence, $mappingProductIds, $catalogBrandsAvailable) {
                $normalizedProductName = $this->normalizeDescriptionText((string) $product->name);
                $codeExact = $code !== '' && $code === $product->code;
                $barcodeExact = ($barcode ?: $code) !== '' && ($barcode ?: $code) === $product->barcode;
                $codeNormalized = $code !== ''
                    && $normalizedCode === $this->normalizeMatchText((string) $product->code);
                $nameExact = $normalizedName !== ''
                    && $normalizedName === $normalizedProductName;
                $descriptionKeyExact = $spellingFallback || ($descriptionKey !== ''
                    && $descriptionKey === $this->descriptionKey((string) $product->name)
                    && $normalizedName !== $normalizedProductName);
                $mapped = $mappingProductIds->contains((int) $product->id);
                $matchMethod = match (true) {
                    $codeExact => 'exact_code',
                    $barcodeExact => 'exact_barcode',
                    $codeNormalized => 'normalized_code',
                    $descriptionKeyExact => 'exact_description',
                    $nameExact => strcasecmp($name, $product->name) === 0 ? 'exact_name' : 'normalized_name',
                    $mapped => 'supplier_mapping',
                    default => 'name_candidate',
                };
                $matchScore = $mapped || $codeExact || $barcodeExact || $codeNormalized || $nameExact
                    ? 100
                    : $this->similarityScore($name, (string) $product->name);
                $catalogBrand = $catalogBrandsAvailable
                    ? DB::table('products')->join('brands', 'brands.id', '=', 'products.brand_id')
                        ->where('products.id', $product->id)->value('brands.name')
                    : null;
                $candidate = [
                    'id' => (int) $product->id,
                    'code' => $product->code,
                    'barcode' => $product->barcode,
                    'name' => $product->name,
                    'unit' => $product->unit,
                    'cost_price' => (float) $product->cost_price,
                    'sell_price' => (float) $product->sell_price,
                    'brand' => $catalogBrand,
                    'units' => $units[$product->id] ?? [],
                    'last_cost' => null,
                    'exact' => $mapped || $codeExact || $barcodeExact || $codeNormalized || $nameExact || $descriptionKeyExact,
                    'match_method' => $matchMethod,
                    'match_score' => $matchScore,
                    'po_item' => null,
                    'internal_code_evidence' => $internalCandidateEvidence[$product->id] ?? [],
                ];
                $poItem = $poItems[$product->id][0] ?? null;
                if ($poItem) {
                    $candidate['po_item'] = [
                        'id' => (int) $poItem->id,
                        'unit' => $poItem->unit,
                        'unit_factor' => (float) $poItem->unit_factor,
                        'qty' => (float) $poItem->qty,
                        'received_qty' => (float) $poItem->received_qty,
                        'unit_cost' => (float) $poItem->unit_cost,
                    ];
                }

                return $candidate;
            })->values();
            $matches = $matches->sortByDesc(fn ($match) => $match['exact'] ? 1000
                : ($match['match_method'] === 'supplier_mapping' ? 900
                    : ($match['match_method'] === 'exact_description' ? 800
                        : ($match['match_method'] === 'exact_name' ? 700
                            : ($match['match_method'] === 'normalized_name' ? 600
                                : (int) ($match['match_score'] ?? 0))))))->values();
            $exactMatches = collect();
            foreach ([['exact_code'], ['exact_barcode'], ['normalized_code'], ['exact_description'], ['exact_name', 'normalized_name'], ['supplier_mapping']] as $methods) {
                $exactMatches = $matches->whereIn('match_method', $methods);
                if ($exactMatches->isNotEmpty()) {
                    break;
                }
            }
            $exactMatchId = $exactMatches->count() === 1 ? $exactMatches->first()['id'] : null;
            $matchConflict = null;
            $codeExactMatch = $matches->first(fn ($match) => in_array($match['match_method'], ['exact_code', 'normalized_code'], true));
            $barcodeExactMatch = $matches->firstWhere('match_method', 'exact_barcode');
            $descriptionExactMatches = $matches->whereIn('match_method', ['exact_description', 'exact_name', 'normalized_name']);
            if ($codeExactMatch && $barcodeExactMatch && $codeExactMatch['id'] !== $barcodeExactMatch['id']) {
                $matchConflict = 'The printed product code and barcode identify different Item Master products. Verify the invoice row manually.';
            } elseif ($codeExactMatch && $descriptionExactMatches->contains(fn ($match) => $match['id'] !== $codeExactMatch['id'])) {
                $matchConflict = 'The printed description conflicts with the exact Item Master identifier. Verify the product manually.';
            } elseif ($barcodeExactMatch && $descriptionExactMatches->contains(fn ($match) => $match['id'] !== $barcodeExactMatch['id'])) {
                $matchConflict = 'The printed description conflicts with the exact Item Master identifier. Verify the product manually.';
            }
            if ($exactMatchId !== null && ($code !== '' || $barcode !== '')
                && in_array($exactMatches->first()['match_method'], ['exact_description', 'exact_name', 'normalized_name'], true)) {
                $matchConflict ??= 'The printed identifier disagrees with the description match. Verify the Item Master product manually.';
            }
            if ($hasCatalogBrands && $exactMatchId !== null && ! empty($line['brand'])) {
                $catalogBrand = $exactMatches->first()['brand'] ?? null;
                if ($this->catalogBrandIsSpecific($catalogBrand)
                    && $this->normalizeMatchText($catalogBrand) !== $this->normalizeMatchText($line['brand'])) {
                    $matchConflict ??= 'The printed brand disagrees with the matched Item Master product.';
                }
            }
            if ($exactMatchId !== null && ! empty($line['unit'])) {
                $product = $exactMatches->first();
                if (! $this->invoiceUnitIsCompatible((string) $line['unit'], (string) $product['unit'],
                    $product['units'], (string) ($line['package_size'] ?? ''))) {
                    $matchConflict ??= 'The printed unit or package conflicts with the Item Master. Verify the product and unit.';
                }
            }
            if ($code !== '' && $conflictingCodes->has($normalizedCode)) {
                $matchConflict ??= 'This printed code appears on rows with conflicting item details. Verify each product separately.';
            } elseif ($exactMatchId !== null && $this->hasConflictingSpecifications($name, $exactMatches->first()['name'])) {
                $matchConflict ??= 'The printed dimensions disagree with the matched Item Master product.';
            } elseif ($exactMatchId !== null
                && in_array($exactMatches->first()['match_method'], ['exact_code', 'normalized_code', 'exact_barcode'], true)
                && $this->hasConflictingProductDescription($name, $exactMatches->first()['name'])) {
                $matchConflict ??= 'The printed description conflicts with the exact Item Master identifier. Verify the product manually.';
            }
            $internalCodeMatches = $matches->filter(function ($match) use ($line, $hasCatalogBrands) {
                $evidence = $match['internal_code_evidence'];
                if (empty($line['name']) || $this->hasConflictingDimensions((string) $line['name'], $match['name'])
                    || $this->hasConflictingProductDescription((string) $line['name'], $match['name'])) {
                    return false;
                }
                if (! empty($line['brand'])) {
                    if (! $hasCatalogBrands) {
                        return false;
                    }
                    $catalogBrand = $match['brand'] ?? null;
                    if ($this->catalogBrandIsSpecific($catalogBrand)
                        && $this->normalizeMatchText($catalogBrand) !== $this->normalizeMatchText($line['brand'])) {
                        return false;
                    }
                }
                if (! empty($line['unit']) && ! $this->invoiceUnitIsCompatible(
                    (string) $line['unit'],
                    (string) $match['unit'],
                    $match['units'],
                    (string) ($line['package_size'] ?? ''),
                )) {
                    return false;
                }

                return collect($evidence)->contains(fn ($entry) => $entry['reliable'] && $entry['unique']);
            })->values();
            $verifiedInternalMatch = $internalCodeMatches->count() === 1 ? $internalCodeMatches->first() : null;
            if ($verifiedInternalMatch && $exactMatchId !== null && $exactMatchId !== $verifiedInternalMatch['id']) {
                $matchConflict ??= 'The handwritten internal code conflicts with another Item Master match. Verify the row manually.';
            } elseif ($verifiedInternalMatch && $exactMatchId === null && $matchConflict === null) {
                $exactMatchId = $verifiedInternalMatch['id'];
            }
            $internalCandidateSuggestions = collect($internalCandidateResults)->map(function ($candidate) use ($matches) {
                $matches = $matches->sortByDesc(fn ($match) => $match['exact'] ? 1000
                    : ($match['match_method'] === 'supplier_mapping' ? 900
                        : ($match['match_method'] === 'exact_description' ? 800
                            : ($match['match_method'] === 'exact_name' ? 700
                                : ($match['match_method'] === 'normalized_name' ? 600
                                    : (int) ($match['match_score'] ?? 0))))))->values();

                return [
                    'value' => $candidate['value'],
                    'reliable' => $candidate['reliable'],
                    'match_method' => $candidate['match_method'],
                    'unique' => $candidate['unique'],
                    'matches' => $matches->whereIn('id', $candidate['product_ids'])->values(),
                ];
            })->values();
            if ($matchConflict !== null) {
                $exactMatchId = null;
            }

            return [
                'index' => $index,
                'matches' => $matches,
                'exact' => $exactMatchId !== null,
                'exact_match_id' => $exactMatchId,
                'match_conflict' => $matchConflict,
                'internal_code_match' => $verifiedInternalMatch && $matchConflict === null ? $verifiedInternalMatch : null,
                'internal_code_suggestions' => $internalCandidateSuggestions,
            ];
        });

        $invoiceNo = trim((string) ($data['invoice_no'] ?? ''));
        $matchedSupplierId = (int) ($exactSupplier['id'] ?? 0);
        $duplicateInvoice = $matchedSupplierId > 0
            && PurchaseService::hasSupplierInvoice(app('currentBranch')->id, $matchedSupplierId, $invoiceNo);

        return response()->json([
            'suppliers' => $suppliers,
            'exact_supplier_id' => $exactSupplier['id'] ?? null,
            'supplier_match_method' => $supplierMatchMethod,
            'supplier_code_match_available' => (bool) $supplierCodeColumn,
            'purchase_orders' => $purchaseOrders,
            'items' => $items,
            'duplicate_invoice' => $duplicateInvoice,
        ]);
    }

    public function invoiceMappings(Request $request)
    {
        $branchId = (int) app('currentBranch')->id;
        $mappings = DB::table('invoice_match_mappings as m')
            ->join('suppliers as s', 's.id', '=', 'm.supplier_id')
            ->join('products as p', 'p.id', '=', 'm.product_id')
            ->where('m.branch_id', $branchId)
            ->orderByDesc('m.updated_at')
            ->get([
                'm.id', 'm.supplier_id', 's.name as supplier_name', 'm.product_id',
                'p.code as product_code', 'p.name as product_name', 'm.source_code',
                'm.source_name', 'm.is_active', 'm.approved_at',
            ]);

        return response()->json(['mappings' => $mappings]);
    }

    public function approveInvoiceMatch(Request $request)
    {
        $data = $request->validate([
            'supplier_id' => 'required|integer|exists:suppliers,id',
            'product_id' => 'required|integer|exists:products,id',
            'source_code' => 'nullable|string|max:64',
            'source_name' => 'nullable|string|max:200',
            'reason' => 'nullable|string|max:255',
        ]);
        $sourceCode = trim((string) ($data['source_code'] ?? ''));
        $sourceName = trim((string) ($data['source_name'] ?? ''));
        if ($sourceCode === '' && $sourceName === '') {
            return response()->json(['message' => 'A source code or source name is required.'], 422);
        }
        if (! Schema::hasTable('invoice_match_mappings')) {
            return response()->json(['message' => 'Invoice match mappings are not installed.'], 503);
        }
        if (! DB::table('products')->where('id', (int) $data['product_id'])->where('is_active', true)->exists()) {
            return response()->json(['message' => 'The selected POS product is inactive or unavailable.'], 422);
        }

        $branchId = (int) app('currentBranch')->id;
        $mapping = DB::transaction(function () use ($data, $sourceCode, $sourceName, $branchId, $request) {
            $normalizedCode = $sourceCode !== '' ? $this->normalizeMatchText($sourceCode) : null;
            $normalizedName = $sourceName !== '' ? $this->normalizeMatchText($sourceName) : null;
            $matching = DB::table('invoice_match_mappings')
                ->where('branch_id', $branchId)
                ->where('supplier_id', (int) $data['supplier_id'])
                ->where(function ($query) use ($normalizedCode, $normalizedName) {
                    if ($normalizedCode !== null) {
                        $query->where('source_code_normalized', $normalizedCode);
                    }
                    if ($normalizedName !== null) {
                        $query->orWhere('source_name_normalized', $normalizedName);
                    }
                })
                ->get();
            $conflicts = $matching->where('is_active', true);
            $conflict = $conflicts->first(fn ($row) => (int) $row->product_id !== (int) $data['product_id']);
            if ($conflict) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'source' => 'This source identifier conflicts with an existing approved mapping.',
                ]);
            }
            $existing = $matching->first();
            $existing = $existing ? (array) $existing : null;

            $before = $existing;
            if ($existing) {
                DB::table('invoice_match_mappings')->where('id', $existing['id'])->update([
                    'product_id' => (int) $data['product_id'],
                    'source_code' => $sourceCode !== '' ? $sourceCode : null,
                    'source_code_normalized' => $normalizedCode,
                    'source_name' => $sourceName !== '' ? $sourceName : null,
                    'source_name_normalized' => $normalizedName,
                    'is_active' => true,
                    'approved_by_id' => $request->user()->id,
                    'approved_at' => now(),
                    'updated_at' => now(),
                ]);
                $mappingId = (int) $existing['id'];
            } else {
                $mappingId = (int) DB::table('invoice_match_mappings')->insertGetId([
                    'branch_id' => $branchId,
                    'supplier_id' => (int) $data['supplier_id'],
                    'product_id' => (int) $data['product_id'],
                    'source_code' => $sourceCode !== '' ? $sourceCode : null,
                    'source_code_normalized' => $normalizedCode,
                    'source_name' => $sourceName !== '' ? $sourceName : null,
                    'source_name_normalized' => $normalizedName,
                    'is_active' => true,
                    'approved_by_id' => $request->user()->id,
                    'approved_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            $after = (array) DB::table('invoice_match_mappings')->where('id', $mappingId)->first();
            DB::table('invoice_match_mapping_audit')->insert([
                'mapping_id' => $mappingId,
                'actor_id' => $request->user()->id,
                'action' => 'approved',
                'before' => $before ? json_encode($before, JSON_THROW_ON_ERROR) : null,
                'after' => json_encode($after, JSON_THROW_ON_ERROR),
                'reason' => $data['reason'] ?? null,
                'created_at' => now(),
            ]);
            return $mappingId;
        });

        return response()->json(['mapping_id' => $mapping], 201);
    }

    public function deactivateInvoiceMatch(Request $request, int $mapping)
    {
        $request->validate(['reason' => 'nullable|string|max:255']);
        if (! Schema::hasTable('invoice_match_mappings')) {
            return response()->json(['message' => 'Invoice match mappings are not installed.'], 503);
        }
        $branchId = (int) app('currentBranch')->id;
        $row = DB::table('invoice_match_mappings')->where('id', $mapping)->where('branch_id', $branchId)->first();
        if (! $row) {
            return response()->json(['message' => 'Mapping not found.'], 404);
        }
        $before = (array) $row;
        DB::table('invoice_match_mappings')->where('id', $mapping)->update(['is_active' => false, 'updated_at' => now()]);
        $after = (array) DB::table('invoice_match_mappings')->where('id', $mapping)->first();
        DB::table('invoice_match_mapping_audit')->insert([
            'mapping_id' => $mapping,
            'actor_id' => $request->user()->id,
            'action' => 'deactivated',
            'before' => json_encode($before, JSON_THROW_ON_ERROR),
            'after' => json_encode($after, JSON_THROW_ON_ERROR),
            'reason' => $request->input('reason'),
            'created_at' => now(),
        ]);
        return response()->json(['mapping_id' => $mapping, 'is_active' => false]);
    }

    private function hasConflictingDimensions(string $printedName, string $productName): bool
    {
        $dimensions = static function (string $name): array {
            preg_match_all('/(?<!\d)(\d+(?:\.\d+)?)\s*(mm|cm)\b/i', $name, $matches, PREG_SET_ORDER);

            return array_map(static fn ($match) => (float) $match[1] * (strtolower($match[2]) === 'cm' ? 10 : 1), $matches);
        };
        $printed = $dimensions($printedName);
        $catalog = $dimensions($productName);

        return $printed !== [] && $catalog !== [] && array_intersect($printed, $catalog) === [];
    }

    private function hasConflictingSpecifications(string $printedName, string $productName): bool
    {
        $extract = static function (string $name): array {
            $specs = [];
            preg_match_all('/(?<!\d)(\d+(?:\.\d+)?)\s*(mm|cm)\b/i', $name, $mm, PREG_SET_ORDER);
            foreach ($mm as $match) {
                $specs['mm'][] = (float) $match[1] * (strtolower($match[2]) === 'cm' ? 10 : 1);
            }
            preg_match_all('/(?<!\d)(\d+(?:\.\d+)?)\s*(?:["\']|in(?:ch(?:es)?)?)\b/i', $name, $inch, PREG_SET_ORDER);
            foreach ($inch as $match) {
                $specs['inch'][] = (float) $match[1];
            }
            preg_match_all('/(?<!\d)(\d+(?:\.\d+)?)\s*(kg|g|gm|gram|grams|ml|l|ltr|litre|litres)\b/i', $name, $amount, PREG_SET_ORDER);
            foreach ($amount as $match) {
                $unit = strtolower($match[2]);
                $value = (float) $match[1];
                $canonical = in_array($unit, ['kg'], true) ? 'kg'
                    : (in_array($unit, ['g', 'gm', 'gram', 'grams'], true) ? 'g'
                        : (in_array($unit, ['ml'], true) ? 'ml' : 'l'));
                $specs[$canonical][] = $canonical === 'kg' ? $value * 1000
                    : ($canonical === 'l' ? $value * 1000 : $value);
            }

            return $specs;
        };
        $printed = $extract($printedName);
        $catalog = $extract($productName);
        foreach ($printed as $kind => $values) {
            if (isset($catalog[$kind]) && array_intersect($values, $catalog[$kind]) === []) {
                return true;
            }
        }

        return false;
    }

    private function hasConflictingProductDescription(string $printedName, string $productName): bool
    {
        $words = static function (string $name): array {
            preg_match_all('/\p{L}{2,}/u', mb_strtolower($name), $matches);

            return array_values(array_unique($matches[0]));
        };
        $printed = $words($printedName);
        $catalog = $words($productName);

        return $printed !== [] && $catalog !== [] && array_intersect($printed, $catalog) === [];
    }

    private function normalizeMatchText(string $value): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(trim($value))) ?? '';
    }

    private function normalizeDescriptionText(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = preg_replace('/\b(sol|solv)\.?(?!\p{L})/u', 'solvent', $value) ?? $value;
        $value = preg_replace('/\b(cem)\.?(?!\p{L})/u', 'cement', $value) ?? $value;
        $value = preg_replace('/\b(gm|grams?)\b/u', 'g', $value) ?? $value;
        $value = preg_replace('/\b(nos|no|pcs|pc|piece|pieces)\b/u', 'pcs', $value) ?? $value;
        $value = preg_replace('/\b(elbows)\b/u', 'elbow', $value) ?? $value;
        $value = preg_replace('/\b(sockets)\b/u', 'socket', $value) ?? $value;
        $value = preg_replace('/\b(tees)\b/u', 'tee', $value) ?? $value;
        $value = preg_replace('/\b(valves)\b/u', 'valve', $value) ?? $value;
        $value = preg_replace('/\b(cements)\b/u', 'cement', $value) ?? $value;

        return preg_replace('/[^\p{L}\p{N}]+/u', '', $value) ?? '';
    }

    private function spellingTokens(string $value): array
    {
        $value = preg_replace('/\bequl\b/u', 'equal', mb_strtolower($value));
        // Allow reordered words, but keep dimensions in their printed order.
        preg_match_all('/\d+(?:[.\/]\d+)?\s*\p{L}*|\p{L}+/u', $value, $matches);
        $words = $sizes = [];
        foreach ($matches[0] as $token) {
            if (ctype_digit($token[0])) {
                $sizes[] = trim($token);
            } else {
                $words[] = $token;
            }
        }
        sort($words, SORT_STRING);

        return [$words, $sizes];
    }

    private function descriptionKey(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = preg_replace('/\b(sol|solv)\.?(?!\p{L})/u', 'solvent', $value) ?? $value;
        $value = preg_replace('/\b(cem)\.?(?!\p{L})/u', 'cement', $value) ?? $value;
        $value = preg_replace('/\b(gm|grams?)\b/u', 'g', $value) ?? $value;
        $value = preg_replace('/\b(nos|no|pcs|pc|piece|pieces)\b/u', 'pcs', $value) ?? $value;
        $value = preg_replace('/\b(elbows)\b/u', 'elbow', $value) ?? $value;
        $value = preg_replace('/\b(sockets)\b/u', 'socket', $value) ?? $value;
        $value = preg_replace('/\b(tees)\b/u', 'tee', $value) ?? $value;
        $value = preg_replace('/\b(valves)\b/u', 'valve', $value) ?? $value;
        $value = preg_replace('/\b(cements)\b/u', 'cement', $value) ?? $value;
        preg_match_all('/\p{L}{2,}|\p{N}+(?:\.\p{N}+)?/u', $value, $matches);
        $tokens = array_values(array_unique(array_filter($matches[0], fn ($token) => strlen($token) > 1)));
        if ($tokens === []) {
            return '';
        }
        sort($tokens, SORT_STRING);

        return implode('', $tokens);
    }

    private function catalogBrandIsSpecific(?string $brand): bool
    {
        $normalized = $this->normalizeMatchText((string) $brand);

        return $normalized !== '' && $normalized !== 'otherbrand';
    }

    private function normalizeInvoiceUnitKey(string $value): string
    {
        $key = preg_replace('/[^a-z0-9]/', '', mb_strtolower($value)) ?? '';
        foreach ([
            'pack' => ['pack', 'pkt', 'pkts', 'packs', 'packet', 'packets'],
            'pcs' => ['pcs', 'pc', 'pce', 'nos', 'no', 'piece', 'pieces'],
            'box' => ['box', 'boxes', 'bx'],
            'bag' => ['bag', 'bags'],
            'ctn' => ['ctn', 'carton', 'cartons'],
            'set' => ['set', 'sets'],
            'ft' => ['ft', 'feet', 'foot'],
            'g' => ['g', 'gm', 'gram', 'grams'],
            'ml' => ['ml', 'millilitre', 'millilitres'],
            'm' => ['m', 'mtr', 'mtrs', 'meter', 'meters', 'metre', 'metres'],
            'l' => ['l', 'ltr', 'ltrs', 'litre', 'litres', 'liter', 'liters'],
            'can' => ['can', 'cans'],
            'tin' => ['tin', 'tins'],
            'length' => ['length', 'lengths'],
            'roll' => ['roll', 'rolls'],
            'bundle' => ['bundle', 'bundles'],
            'pair' => ['pair', 'pr', 'prs', 'pairs'],
            'kg' => ['kg', 'kgs', 'kilogram', 'kilograms'],
            'dozen' => ['dozen', 'doz', 'dozens', 'dos'],
        ] as $canonical => $aliases) {
            if (in_array($key, $aliases, true)) {
                return $canonical;
            }
        }

        return $key;
    }

    private function invoiceUnitIsCompatible(string $sourceUnit, string $productUnit, array $units, string $packageSize): bool
    {
        $sourceKey = $this->normalizeInvoiceUnitKey($sourceUnit);
        $choices = array_merge([['id' => '', 'name' => $productUnit, 'factor' => 1]], $units);
        $candidates = array_values(array_filter($choices, fn ($unit) =>
            $this->normalizeInvoiceUnitKey((string) $unit['name']) === $sourceKey));
        $packageUnit = in_array($sourceKey, ['pack', 'box', 'bag', 'ctn'], true);

        if ($packageSize !== '') {
            preg_match('/^\s*(?:(?:pack|packet|box|bag|ctn|carton) of\s+)?(\d+)\s*(?:pieces?|pcs?\.?|nos?\.?)?\s*(?:(?:per\s+|\/)(?:pack|packet|box|bag|ctn|carton))?\s*$/i',
                $packageSize, $count);
            if ($packageUnit && count($candidates) === 1 && $candidates[0]['id'] === ''
                && preg_match('/^\s*\d+(?:\.\d+)?\s*(?:kg|g|ml|l)\s*$/i', $packageSize)) {
                return true;
            }
            if ($packageUnit && empty($count[1])) {
                return false;
            }
            if (! empty($count[1]) && (int) $count[1] > 1) {
                if (! $packageUnit || $this->normalizeInvoiceUnitKey($productUnit) !== 'pcs') {
                    return false;
                }
                $matchingFactors = array_filter($candidates, fn ($unit) => (float) $unit['factor'] === (float) $count[1]);

                return count($matchingFactors) === 1;
            }
        }

        return count($candidates) === 1;
    }

    private function normalizeSupplierMatchText(string $value): string
    {
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(trim($value)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $suffixes = ['private', 'pvt', 'limited', 'ltd', 'company', 'co', 'incorporated', 'inc', 'plc', 'llc'];
        while ($tokens && in_array(end($tokens), $suffixes, true)) {
            array_pop($tokens);
        }

        return implode('', $tokens);
    }

    private function normalizedColumnSql(string $column): string
    {
        $expression = 'LOWER('.$column.')';
        foreach ([' ', '-', '.', '/', '!', '?', ',', ':', ';', '(', ')', '[', ']', '_', '#'] as $character) {
            $expression = "REPLACE({$expression}, '{$character}', '')";
        }

        return $expression;
    }

    private function similarityScore(string $left, string $right): int
    {
        $left = $this->normalizeMatchText($left);
        $right = $this->normalizeMatchText($right);
        if ($left === '' || $right === '') {
            return 0;
        }

        similar_text($left, $right, $percentage);

        return (int) round($percentage);
    }

    /** New GRN. ?po=ID receives against a purchase order: its outstanding lines are filled in. */
    public function create(Request $request)
    {
        $po = null;
        $initial = [];
        if ($request->filled('po')) {
            $po = PurchaseOrder::with('supplier:id,name')->where('branch_id', app('currentBranch')->id)->findOrFail((int) $request->po);
            abort_if(in_array($po->status, ['received', 'cancelled'], true), 422, "{$po->po_no} is already closed.");
            $items = DB::table('purchase_order_items as i')->join('products as p', 'p.id', '=', 'i.product_id')
                ->where('i.purchase_order_id', $po->id)->whereColumn('i.received_qty', '<', 'i.qty')
                ->get(['i.id', 'i.unit', 'i.unit_factor', 'i.qty', 'i.received_qty', 'i.unit_cost',
                    'p.id as pid', 'p.code', 'p.name', 'p.unit as base_unit', 'p.cost_price', 'p.sell_price']);
            $units = Units::forProducts($items->mapWithKeys(fn ($r) => [$r->pid => (float) $r->sell_price])->all());
            foreach ($items as $r) {
                $unitId = collect($units[$r->pid] ?? [])->firstWhere('name', $r->unit)['id'] ?? null;
                $initial[] = [
                    'product' => ['id' => $r->pid, 'code' => $r->code, 'name' => $r->name, 'unit' => $r->base_unit,
                        'units' => $units[$r->pid] ?? [], 'cost_price' => (float) $r->cost_price, 'sell_price' => (float) $r->sell_price,
                        'last_cost' => (float) $r->unit_factor > 0 ? round((float) $r->unit_cost / (float) $r->unit_factor, 4) : null],
                    'unit_id' => $unitId, 'qty' => round((float) $r->qty - (float) $r->received_qty, 3), 'unit_cost' => (float) $r->unit_cost,
                    'po_item_id' => $r->id, 'ordered' => (float) $r->qty, 'received' => (float) $r->received_qty,
                ];
            }
        }

        return view('purchases.create', [
            'po' => $po,
            'initial' => $initial,
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'banks' => BankAccount::where('is_active', true)->orderByDesc('is_default')->orderBy('name')->get(),
        ]);
    }

    private function reviewedLines(array $data): array
    {
        return [
            (int) app('currentBranch')->id, (int) auth()->id(), (int) $data['supplier_id'],
            trim($data['invoice_no'] ?? ''), $data['purchase_date'],
            round((float) ($data['discount'] ?? 0), 2),
            array_map(static fn ($line) => [
                (int) $line['product_id'], (int) ($line['unit_id'] ?? 0),
                round((float) $line['qty'], 3), round((float) $line['unit_cost'], 4),
            ], array_values($data['items'])),
        ];
    }

    public function reviewTransfer(Request $request)
    {
        $data = $request->validate([
            'invoice_no' => 'required|string|max:60',
            'purchase_date' => 'required|date_format:Y-m-d',
            'total' => 'required|numeric|min:0|decimal:0,2',
            'supplier_id' => 'required|integer|exists:suppliers,id,is_active,1',
            'discount' => 'nullable|numeric|min:0|decimal:0,2',
            'items' => 'required|array|min:1|max:100',
            'items.*.product_id' => 'required|integer|exists:products,id,is_active,1',
            'items.*.unit_id' => 'nullable|integer',
            'items.*.unit' => 'required|string|max:15',
            'items.*.unit_factor' => 'required|numeric|gt:0',
            'items.*.qty' => 'required|numeric|gt:0',
            'items.*.unit_cost' => 'required|numeric|min:0|decimal:0,4|max:9999999999.9999',
        ]);
        $token = (string) \Illuminate\Support\Str::uuid();
        $request->session()->put('purchase_review', [
            'token' => $token, 'expires' => time() + 1800,
            'identity' => $this->reviewedLines($data),
            'units' => array_map(fn ($line) => [$line['unit'], (float) $line['unit_factor']], array_values($data['items'])),
            'total_cents' => (int) round($data['total'] * 100),
        ]);

        return response()->json(['reviewed' => true, 'token' => $token]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'supplier_id' => 'required|exists:suppliers,id',
            'purchase_order_id' => 'nullable|integer',
            'close_po' => 'nullable|boolean',
            'purchase_date' => 'required|date',
            'invoice_no' => 'nullable|string|max:60',
            'due_date' => 'nullable|date|after_or_equal:purchase_date',
            'discount' => 'nullable|numeric|min:0',
            'paid' => 'nullable|numeric|min:0',
            'invoice_transfer' => 'sometimes|required|string|max:100',
            'invoice_payment_verified' => $request->has('invoice_transfer') ? 'accepted' : 'sometimes|accepted',
            'payment_method' => 'required|in:cash,bank,cheque,card,credit',
            'bank_account_id' => 'exclude_if:payment_method,credit|nullable|exists:bank_accounts,id',
            'note' => 'nullable|string|max:191',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.unit_id' => 'nullable|integer',
            'items.*.purchase_order_item_id' => 'nullable|integer',
            'items.*.qty' => 'required|numeric|gt:0',
            'items.*.unit_cost' => 'required|numeric|min:0|decimal:0,4|max:9999999999.9999',
            'items.*.sell_price' => 'nullable|numeric|min:0',
        ]);

        if (isset($data['invoice_transfer'])) {
            $this->requireTransactionalScannerGrn();
            $review = $request->session()->get('purchase_review');
            if (($review['token'] ?? null) !== $data['invoice_transfer'] || $review['expires'] < time()
                || blank($data['invoice_no'] ?? null) || $review['identity'] !== $this->reviewedLines($data)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'items' => 'The review expired, was used or changed. Return to invoice review and transfer again.',
                ]);
            }
            $data['reviewed_units'] = $review['units'];
            $data['reviewed_total_cents'] = $review['total_cents'];
        }
        $purchase = PurchaseService::create($data, $request->user(), app('currentBranch'));
        if (isset($data['invoice_transfer'])) {
            $request->session()->forget('purchase_review');
        }

        if ($request->boolean('print_labels')) {
            return redirect()->route('purchases.labels', $purchase)->with('ok', "Purchase {$purchase->ref_no} saved and stock updated.");
        }

        return redirect()->route('purchases.show', $purchase)->with('ok', "Purchase {$purchase->ref_no} saved and stock updated.");
    }

    private function requireTransactionalScannerGrn(): void
    {
        $tables = [
            'branches', 'users', 'suppliers', 'products', 'purchases', 'purchase_items',
            'product_stocks', 'stock_movements', 'supplier_payments', 'doc_sequences',
        ];
        $placeholders = implode(',', array_fill(0, count($tables), '?'));
        $rows = DB::select(
            "SELECT TABLE_NAME FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ? AND ENGINE = 'MyISAM' AND TABLE_NAME IN ({$placeholders})",
            array_merge([DB::connection()->getDatabaseName()], $tables),
        );
        if ($rows) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'invoice_transfer' => 'Scanner-driven GRN submission is blocked because the company database contains MyISAM tables. Approved InnoDB conversion and backup/rollback planning are required before stock and supplier transactions can be guaranteed atomic.',
            ]);
        }
    }

    public function show(Purchase $purchase)
    {
        $purchase->load(['supplier:id,name,phone', 'user:id,name', 'order:id,po_no', 'items.product:id,code,name,unit',
            'returns' => fn ($q) => $q->select('id', 'purchase_id', 'return_no', 'return_date', 'total', 'refund_method')]);

        return view('purchases.show', compact('purchase'));
    }

    /**
     * Supplier invoices (GRNs) with what is still owed on each.
     * status: unpaid (default, includes part-paid) | overdue | paid | all
     */
    public function invoices(Request $request)
    {
        $today = now()->toDateString();
        $q = DB::table('purchases as p')
            ->join('suppliers as s', 's.id', '=', 'p.supplier_id')
            ->where('p.branch_id', app('currentBranch')->id)
            ->select('p.id', 'p.ref_no', 'p.invoice_no', 'p.purchase_date', 'p.due_date', 'p.total', 'p.settled',
                's.id as supplier_id', 's.name as supplier', DB::raw(px('p').'.total - '.px('p').'.settled AS due'));
        $status = in_array($request->input('status'), ['overdue', 'paid', 'all'], true) ? $request->input('status') : 'unpaid';
        match ($status) {
            'unpaid' => $q->whereColumn('p.settled', '<', 'p.total'),
            'overdue' => $q->whereColumn('p.settled', '<', 'p.total')->where('p.due_date', '<', $today),
            'paid' => $q->whereColumn('p.settled', '>=', 'p.total'),
            default => null,
        };
        if ($request->filled('supplier')) {
            $q->where('p.supplier_id', (int) $request->supplier);
        }
        if ($term = trim((string) $request->q)) {
            $q->where(fn ($w) => $w->where('p.ref_no', 'like', "%{$term}%")->orWhere('p.invoice_no', 'like', "%{$term}%"));
        }

        $sumQ = clone $q;
        $sumQ->columns = null; // drop the list columns, keep the filters
        $sum = $sumQ->selectRaw(strtr('COUNT(*) AS n, COALESCE(SUM({p}.total), 0) AS total,
            COALESCE(SUM({p}.total - {p}.settled), 0) AS due,
            COALESCE(SUM(CASE WHEN {p}.due_date < ? AND {p}.settled < {p}.total THEN {p}.total - {p}.settled END), 0) AS overdue', ['{p}' => px('p')]), [$today])->first();

        return view('purchases.invoices', [
            'rows' => $q->orderByRaw('COALESCE('.px('p').'.due_date, '.px('p').'.purchase_date)')->orderBy('p.id')->paginate(30)->withQueryString(),
            'sum' => $sum,
            'status' => $status,
            'today' => $today,
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'banks' => BankAccount::where('is_active', true)->orderByDesc('is_default')->orderBy('name')->get(),
        ]);
    }

    /** Barcode labels for the items received on this GRN (one label per base unit by default). */
    public function labels(Purchase $purchase)
    {
        $purchase->load('items.product:id,code,barcode,name,unit,sell_price');

        $labels = $purchase->items->map(fn ($it) => [
            'value' => (string) ($it->product->barcode ?: $it->product->code),
            'name' => $it->product->name,
            'price' => money($it->product->sell_price),
        ])->values();

        return view('purchases.labels', compact('purchase', 'labels'));
    }
}
