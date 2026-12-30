@extends('layouts.app')
@section('title', 'Purchases')

@section('content')
<div class="invoice-purchases-list">
<div class="page-head">
    <h2>Purchases (GRN)</h2>
    <div class="spacer"></div>
    <button type="button" class="btn" data-open="invoiceScanner"><i class="fa-solid fa-wand-magic-sparkles"></i> AI Invoice Scanner</button>
    <a href="{{ route('purchase-orders.index') }}" class="btn"><i class="fa-solid fa-file-signature"></i> Purchase Orders</a>
    <a href="{{ route('purchases.invoices') }}" class="btn"><i class="fa-solid fa-file-invoice"></i> Supplier Invoices</a>
    <a href="{{ route('purchase-returns.index') }}" class="btn"><i class="fa-solid fa-rotate-left"></i> Purchase Returns</a>
    <a href="{{ route('purchases.create') }}" class="btn btn-primary"><i class="fa-solid fa-plus"></i> New GRN</a>
</div>

<div class="card card-pad">
    <form class="filters" method="get">
        <input class="input" name="q" value="{{ request('q') }}" placeholder="GRN / supplier invoice no">
        <select class="input" name="supplier">
            <option value="">All suppliers</option>
            @foreach ($suppliers as $s)<option value="{{ $s->id }}" @selected(request('supplier') == $s->id)>{{ $s->name }}</option>@endforeach
        </select>
        <input class="input" type="date" name="from" value="{{ request('from') }}">
        <input class="input" type="date" name="to" value="{{ request('to') }}">
        <button class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
    </form>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>GRN No</th><th>Date</th><th>Supplier</th><th>Invoice No</th><th>PO</th><th class="num">Total</th><th class="num">Paid</th><th class="num">Due</th><th></th></tr></thead>
            <tbody>
            @forelse ($purchases as $p)
                <tr>
                    <td><b>{{ $p->ref_no }}</b></td>
                    <td>{{ $p->purchase_date }}</td>
                    <td>{{ $p->supplier }}</td>
                    <td>{{ $p->invoice_no }}</td>
                    <td class="muted">{{ $p->po_no }}</td>
                    <td class="num">{{ money($p->total) }}</td>
                    <td class="num">{{ money($p->settled) }}</td>
                    <td class="num">@if ($p->total - $p->settled > 0)<span class="badge badge-amber">{{ money($p->total - $p->settled) }}</span>@else <span class="badge badge-green">Paid</span> @endif</td>
                    <td style="text-align:right"><a class="btn btn-sm" href="{{ route('purchases.show', $p->id) }}"><i class="fa-regular fa-eye"></i></a></td>
                </tr>
            @empty
                <tr><td colspan="9" class="empty">No purchases yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $purchases->links() }}
</div>

</div>

@php
    $openAiUnavailable = config('invoice_ai.provider') === 'openai' && !filled(config('invoice_ai.keys.openai'));
    $finalTestRequested = (bool) config('invoice_ai.single_request_final_test');
    $normalModeRequested = (bool) config('invoice_ai.normal_mode_enabled');
    $normalModelSupported = config('app.env') === 'testing'
        || (config('invoice_ai.provider') === 'openai'
            && in_array(config('invoice_ai.openai_model'), [
                \App\Services\InvoiceVision\OpenAi::ASTRA_MODEL,
                \App\Services\InvoiceVision\OpenAi::LEGACY_ASTRA_MODEL,
            ], true));
    $normalModeEligible = !$finalTestRequested && ($normalModeRequested || config('app.env') === 'testing')
        && $normalModelSupported;
    $finalTestEligible = $finalTestRequested && config('app.env') === 'local'
        && config('invoice_ai.provider') === 'openai'
        && config('invoice_ai.openai_model') === \App\Services\InvoiceVision\OpenAi::ASTRA_MODEL
        && !$normalModeRequested;
    $visionAvailable = config('invoice_ai.enabled') && config('invoice_ai.allow_external') && !$openAiUnavailable
        && ($finalTestEligible || $normalModeEligible);
    $finalTestToken = null;
    if ($finalTestEligible) {
        $finalTestToken = session()->get('invoice_ai.final_test_token');
        if (! is_string($finalTestToken) || ! preg_match('/\A[a-f0-9]{64}\z/D', $finalTestToken)) {
            $finalTestToken = bin2hex(random_bytes(32));
            session()->put('invoice_ai.final_test_token', $finalTestToken);
        }
    }
    $fieldVerification = $visionAvailable && !$finalTestEligible && (config('invoice_ai.provider') === 'groq'
        || (config('invoice_ai.provider') === 'openai' && config('invoice_ai.openai_targeted_verification')));
    $visualTranscription = $fieldVerification && config('invoice_ai.provider') === 'groq' && config('invoice_ai.visual_transcription');
    $visionName = match (config('invoice_ai.provider')) {
        'gemini' => 'Gemini Vision',
        'groq' => 'Groq Vision',
        'openai' => 'OpenAI Vision',
        default => 'AI Vision',
    };
    $visionModel = config('invoice_ai.provider') === 'openai'
        ? config('invoice_ai.openai_model') : (config('invoice_ai.model') ?: $visionName);
    $astraModel = config('invoice_ai.provider') === 'openai'
        && in_array(config('invoice_ai.openai_model'), [
            \App\Services\InvoiceVision\OpenAi::ASTRA_MODEL,
            \App\Services\InvoiceVision\OpenAi::LEGACY_ASTRA_MODEL,
        ], true);
@endphp
<div class="modal-bg invoice-modal-bg" id="invoiceScanner" aria-hidden="true" data-stage="upload"
     data-match-url="{{ route('purchases.invoice-scan.match') }}"
     data-registration-url="{{ route('products.invoice-handoff') }}"
     data-registration="{{ json_encode($invoiceRegistration ?? null) }}"
     data-transfer-url="{{ route('purchases.invoice-scan.transfer') }}"
     data-mapping-approve-url="{{ auth()->user()?->isAdmin() ? route('purchases.invoice-scan.mappings.approve') : '' }}"
     data-mapping-index-url="{{ auth()->user()?->isAdmin() ? route('purchases.invoice-scan.mappings.index') : '' }}"
     data-mapping-deactivate-url="{{ auth()->user()?->isAdmin() ? route('purchases.invoice-scan.mappings.deactivate', ['mapping' => '__MAPPING__']) : '' }}"
     data-can-manage-mappings="{{ auth()->user()?->isAdmin() ? 'true' : 'false' }}"
     data-vision-pages="{{ $finalTestEligible ? 1 : config('invoice_ai.max_pages') }}"
     data-single-request-final-test="{{ $finalTestEligible ? 'true' : 'false' }}"
     data-normal-mode-enabled="{{ $normalModeEligible ? 'true' : 'false' }}"
     data-final-test-configured="{{ $finalTestRequested ? 'true' : 'false' }}"
     data-final-test-token="{{ $finalTestToken }}"
     data-replay-url="{{ route('purchases.invoice-scan.replay') }}"
     data-replay-document-hash="{{ $replayDocumentHash ?? '' }}"
     @if ($visionAvailable)
         data-vision-url="{{ route('purchases.invoice-scan.vision') }}"
         data-max-verifications="{{ config('invoice_ai.max_verifications') }}"
         data-vision-name="{{ $visionName }}"
         data-vision-provider="{{ config('invoice_ai.provider') }}"
         data-vision-model="{{ $visionModel }}"
         @if ($astraModel)
             data-vision-prompt-version="astra-extraction-v5.2"
             data-vision-schema-version="supplier-document-v3"
         @endif
         data-vision-bytes="{{ config('invoice_ai.max_bytes') }}"
     @endif
     data-create-url="{{ route('purchases.create') }}"
     data-product-create-url="{{ route('products.create') }}"
     data-base-currency="{{ $settings['currency'] ?? 'LKR' }}"
     data-cost-from-sell-pct="{{ $purchaseCostFromSellPct ?? 0 }}">
    <section class="modal modal-lg invoice-scanner" data-stage="upload" role="region" aria-labelledby="invoiceScannerTitle" tabindex="-1">
        <nav class="invoice-breadcrumb" aria-label="Breadcrumb">
            <a href="{{ route('purchases.index') }}"><i class="fa-solid fa-cart-shopping" aria-hidden="true"></i> Purchases</a>
            <i class="fa-solid fa-chevron-right" aria-hidden="true"></i><span aria-current="page">AI Invoice Scanner</span>
        </nav>
        <header class="modal-head invoice-modal-head">
            <div class="invoice-scanner-mark" aria-hidden="true"><i class="fa-solid fa-file-invoice"></i></div>
            <div class="invoice-modal-title">
                <h3 id="invoiceScannerTitle">AI Invoice Scanner</h3>
                <p id="invoiceWorkspaceDocument">Convert supplier invoices to GRN — extract, match and transfer with accuracy.</p>
            </div>
            <button type="button" class="btn btn-sm invoice-preview-toggle hidden" id="invoicePreviewToggle" aria-expanded="true" aria-controls="invoicePreviewWrap">Hide preview</button>
            <button type="button" class="x invoice-close" data-close aria-label="Close invoice scanner"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
        </header>
        <ol class="invoice-stepper" aria-label="Invoice scanning progress">
            <li class="is-current" data-invoice-step="upload" aria-current="step">
                <span class="invoice-step-number"><i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i></span>
                <span class="invoice-step-copy"><b>Upload Invoice</b><small>Select or capture invoice</small></span>
            </li>
            <li data-invoice-step="review">
                <span class="invoice-step-number"><i class="fa-solid fa-list-check" aria-hidden="true"></i></span>
                <span class="invoice-step-copy"><b>Review &amp; Match</b><small>Verify extracted data and resolve items</small></span>
            </li>
            <li data-invoice-step="transfer">
                <span class="invoice-step-number"><i class="fa-solid fa-cube" aria-hidden="true"></i></span>
                <span class="invoice-step-copy"><b>{{ $companyArn ? 'Transfer to company ARN' : 'Transfer to GRN' }}</b><small>Create a receipt in the POS</small></span>
            </li>
        </ol>
        <div class="modal-body invoice-scanner-body">
            <div class="invoice-scanner-layout">
                <section class="invoice-upload" id="invoiceUploadStage" aria-labelledby="invoiceUploadHeading">
                    <div class="invoice-upload-heading">
                        <div>

                            <h4 id="invoiceUploadHeading">Upload Supplier Invoice</h4>
                        </div>
                    </div>
                <input type="file" id="invoiceFile" accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf" hidden>
                    <div class="invoice-dropzone" id="invoiceDropzone" tabindex="0" aria-label="Invoice drop area" autofocus>
                        <i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i>
                        <b>Upload Supplier Invoice</b>
                        <span>Drag and drop your invoice here or click to browse</span>
                    <button type="button" class="btn btn-primary invoice-browse-button" id="invoiceBrowse"><i class="fa-regular fa-folder-open" aria-hidden="true"></i> Choose File</button>
                    </div>
                    <ul class="invoice-upload-meta" aria-label="Supported invoice files">
                        <li><i class="fa-regular fa-image" aria-hidden="true"></i> PDF, JPG, JPEG, PNG or WebP</li>
                        <li><i class="fa-solid fa-layer-group" aria-hidden="true"></i> Max size: 15 MB</li>
                        <li><i class="fa-regular fa-file-lines" aria-hidden="true"></i> Up to 12 pages</li>
                    </ul>
                    <p class="invoice-field-error hidden" id="invoiceFileError" role="alert"></p>
                    <div id="invoiceUploadPreview"></div>
                    <div class="invoice-file hidden" id="invoiceFileInfo">
                        <div class="invoice-preview-toolbar">
                            <span class="invoice-file-type"><i id="invoiceFileIcon" class="fa-regular fa-file-pdf" aria-hidden="true"></i><span id="invoiceFileType">PDF document</span></span>
                        </div>
                        <div class="invoice-preview-controls" aria-label="Document preview controls">
                            <div id="invoiceImageTools" class="invoice-image-tools hidden">
                                <button class="btn btn-sm" type="button" data-preview-zoom="out" aria-label="Zoom out">&minus;</button>
                                <button class="btn btn-sm" type="button" data-preview-zoom="in" aria-label="Zoom in">+</button>
                                <button class="btn btn-sm" type="button" data-preview-zoom="width">Fit width</button>
                                <button class="btn btn-sm" type="button" data-preview-zoom="page">Fit page</button>
                            </div>
                            <button type="button" class="btn btn-sm" id="invoicePreviewExpand" aria-pressed="false">Expand</button>
                            <label class="invoice-preview-size" for="invoicePreviewSize">Panel width <input id="invoicePreviewSize" type="range" min="248" max="510" value="304"></label>
                        </div>
                        <div class="invoice-preview-wrap" id="invoicePreviewWrap">
                            <div class="invoice-preview-placeholder" id="invoicePreviewPlaceholder"><i class="fa-regular fa-file-lines" aria-hidden="true"></i><span>Invoice preview</span></div>
                            <img id="invoiceImagePreview" class="hidden" alt="Preview of the selected invoice image">
                            <iframe id="invoicePdfPreview" class="hidden" title="Preview of the selected PDF invoice"></iframe>
                        </div>
                        <div class="invoice-file-meta">
                            <div><b id="invoiceFileName"></b><small id="invoiceFileSize"></small></div>
                            <div class="invoice-preview-actions">
                                <button type="button" class="btn btn-sm" id="invoiceReplace"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Replace</button>
                                <button type="button" class="btn btn-sm hidden" id="invoiceRotate" title="Rotate preview"><i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Rotate</button>
                                <button type="button" class="btn btn-sm btn-danger" id="invoiceRemove"><i class="fa-regular fa-trash-can" aria-hidden="true"></i> Remove</button>
                            </div>
                        </div>
                        <details hidden id="invoiceQuality">
                            <summary id="invoiceQualitySummary" aria-live="polite">Image quality</summary>
                            <p id="invoiceQualityNotes"></p>
                            <button type="button" class="btn btn-sm" id="invoiceStopPreview" hidden>Cancel preview processing</button>
                            <label><input type="checkbox" checked id="invoiceAutoEnhance"> Improve readability locally</label>
                            <label><input type="checkbox" id="invoiceUsePrepared"> Use safe colour corrections for AI instead of the original when available</label>
                            <label>Local preview and OCR
                                <select class="input" id="invoiceLocalVariant">
                                    <option value="auto">Adaptive colour</option>
                                    <option value="D">Grayscale contrast</option>
                                    <option value="E">Binary print only</option>
                                </select>
                            </label>
                            <div class="invoice-pixel-pair">
                                <div>Original<canvas id="invoiceBefore"></canvas></div>
                                <div>Prepared<canvas id="invoiceAfter"></canvas></div>
                            </div>
                            <small>Tap either image to inspect the original area. For PDFs the last processed raster page appears here.</small>
                            <div id="invoiceCropPair" class="invoice-pixel-pair" hidden>
                                <div>Original detail<canvas id="invoiceOriginalCrop"></canvas></div>
                                <div>Prepared detail<canvas id="invoicePreparedCrop"></canvas></div>
                            </div>
                            <button type="button" class="btn btn-sm" id="invoiceCorners">Set page corners</button>
                            <button type="button" class="btn btn-sm" id="invoiceResetPixels">Reset to original</button>
                            <details><summary>Local image diagnostics</summary><pre id="invoicePixelLog"></pre></details>
                        </details>
                    </div>
                    <div class="invoice-progress hidden" id="invoiceProgress" aria-live="polite" aria-atomic="true">
                        <span class="invoice-spinner" aria-hidden="true"></span>
                        <div class="invoice-progress-copy">
                            <b id="invoiceProgressText">Preparing invoice…</b>
                            <small id="invoiceProgressPercent" class="hidden"></small>
                        </div>
                        <progress id="invoiceProgressBar" max="100" aria-label="Invoice processing progress"></progress>
                        <button type="button" id="invoiceCancelScan" class="btn btn-sm">Cancel scan</button>
                    </div>
                    <div class="invoice-scan-error hidden" id="invoiceScanError" role="alert" aria-live="assertive" tabindex="-1"></div>
                    <fieldset class="invoice-privacy invoice-extraction-methods" aria-describedby="invoiceExtractionMethodHelp">
                        <legend>Extraction method</legend>
                        <div class="invoice-method-options">
                            <label class="invoice-method-option">
                                <input type="radio" name="invoiceExtractionMethod" value="ocr" checked>
                                <span class="invoice-method-icon"><i class="fa-solid fa-display" aria-hidden="true"></i></span>
                                <span class="invoice-method-copy"><b>Local OCR / PDF Text</b><small>Free, Offline</small></span>
                            </label>
                            <label class="invoice-method-option">
                                <input type="radio" name="invoiceExtractionMethod" value="manual">
                                <span class="invoice-method-icon"><i class="fa-regular fa-keyboard" aria-hidden="true"></i></span>
                                <span class="invoice-method-copy"><b>Manual Entry</b><small>Free</small></span>
                            </label>
                            <label class="invoice-method-option">
                                <input type="radio" name="invoiceExtractionMethod" value="ai" @disabled(!$visionAvailable)>
                                <span class="invoice-method-icon"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i></span>
                                <span class="invoice-method-copy"><b>AI Vision</b><small>Paid — {{ $visionName }}</small></span>
                            </label>
                        </div>
                        <p class="muted" id="invoiceExtractionMethodHelp">
                            @if ($visionAvailable)
                                AI Vision sends the selected invoice image to {{ $visionName }} only after explicit consent.
                            @elseif ($openAiUnavailable)
                                AI Vision is unavailable because OPENAI_API_KEY is not configured in the server environment. Local OCR and manual entry remain available.
                            @elseif ($normalModeRequested && !$normalModelSupported)
                                Normal paid mode requires the configured OpenAI Astra model for request and spending safeguards. Local OCR and manual entry remain available.
                            @elseif ($finalTestRequested)
                                The historical single-request test mode is configured but unavailable. Normal AI mode remains disabled; local OCR and manual entry remain available.
                            @else
                                AI Vision is unavailable because paid extraction is disabled in the server configuration. Enable INVOICE_AI_ENABLED, INVOICE_AI_ALLOW_EXTERNAL_DOCUMENTS and INVOICE_AI_NORMAL_MODE_ENABLED; production also requires an OpenAI Astra model and OPENAI_API_KEY. Local OCR and manual entry remain available.
                            @endif
                        </p>
                    </fieldset>
                    @if ($visionAvailable)
                        <div class="invoice-privacy hidden" id="invoiceVisionConsent">
                            <p id="invoiceVisionStatus" role="status"></p>
                            @if ($finalTestEligible)
                                <p class="invoice-final-test-banner" role="status"><strong>Single-request final-test mode is active.</strong> Only one image page is accepted. An explicit consent and scan action can initiate at most one OpenAI request for this invoice. Retries, targeted AI verification and model fallback are disabled. The response is archived privately for offline replay. Review it before any GRN transfer; nothing is saved automatically.</p>
                                <label class="check"><input type="checkbox" id="invoiceAllowVision"> Allow this one-page invoice image to be sent to OpenAI Vision.</label>
                            @else
                                <label class="check"><input type="checkbox" id="invoiceAllowVision"> I authorize sending this invoice to {{ $visionName }} for extraction.</label>
                                <p class="muted">Normal paid mode uses one OpenAI request per scan. Automatic retries, secondary AI verification and paid fallback are off. Product matching runs locally.</p>
                            @endif
                            <p>The POS sends invoice images through its server only with your permission. Local OCR loads its English language data from the POS.</p>
                        </div>
                    @elseif ($finalTestRequested)
                        <p class="invoice-privacy" role="status">Single-request final-test configuration is enabled, but external extraction is disabled in this local demonstration. The archived response can be replayed offline; no AI request can be sent.</p>
                    @endif
                </section>

                <aside class="invoice-upload-aside" aria-label="Invoice guidance and recent purchases">
                    <section class="invoice-upload-guide">
                        <h4><i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                            {{ $companyArn ? 'From supplier invoice to company ARN' : 'From supplier invoice to GRN' }}
                        </h4>
                        <ul>
                            <li>Extract supplier details, quantities and prices.</li>
                            <li>{{ $companyArn ? 'Select or create products in the company Item Master.' : 'Match invoice lines against the Item Master.' }}</li>
                            <li>{{ $companyArn ? 'Review the totals before confirming the company ARN.' : 'Review the totals before confirming the GRN.' }}</li>
                        </ul>
                    </section>
                    <section class="invoice-recent">
                        <div class="invoice-recent-heading">
                            <h4><i class="fa-regular fa-clock" aria-hidden="true"></i> Recent purchases</h4>
                            <a href="{{ route('purchases.index') }}">View purchases</a>
                        </div>
                        <div class="table-wrap"><table class="table">
                            <thead><tr><th>Date</th><th>Supplier</th><th>Invoice no.</th><th class="num">Total</th></tr></thead>
                            <tbody>
                                @forelse ($purchases->take(5) as $recent)
                                    <tr><td>{{ $recent->purchase_date }}</td><td>{{ $recent->supplier }}</td>
                                        <td><a href="{{ route('purchases.show', $recent->id) }}">{{ $recent->invoice_no ?: $recent->ref_no }}</a></td>
                                        <td class="num">{{ money($recent->total) }}</td></tr>
                                @empty
                                    <tr><td colspan="4" class="empty">No purchases yet.</td></tr>
                                @endforelse
                            </tbody>
                        </table></div>
                    </section>
                    <p class="invoice-upload-tip"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> Use a clear, well-lit image or PDF. Include the full invoice, especially the totals and printed purchasing details.</p>
                </aside>

                <section class="invoice-review hidden" id="invoiceReview" aria-labelledby="invoiceReviewHeading">
                    <div class="invoice-review-heading">
                        <div>

                            <h4 id="invoiceReviewHeading" tabindex="-1">Review &amp; match</h4>
                            <details class="invoice-details invoice-field-wide">
                                <summary>Extraction diagnostics</summary>
                                <p id="invoiceExtractionMethod"></p>
                                <p id="invoiceExtractionDetail" role="status"></p>
                                <ul id="invoiceConfidenceDiagnostics"></ul>
                            </details>
                            <p id="invoiceVisionRetryError" class="invoice-scan-error hidden" role="alert"></p>
                            <p>{{ $companyArn
                                ? 'Match each row to the company Item Master here. Select the supplier and confirm receipt on the company ARN form.'
                                : 'Resolve genuine exceptions. The separate GRN form remains the final submission step.' }}</p>
                        </div>
                        <span class="badge badge-amber" id="invoiceReviewStatus">Needs review</span>
                    </div>
                    <dl class="invoice-review-metrics">
                        <div><dt>Extracted items</dt><dd id="invoiceMetricItems">0</dd></div>
                        <div><dt>{{ $companyArn ? 'Mapped products' : 'Automatically matched' }}</dt><dd id="invoiceMetricMatches">0</dd></div>
                        <div><dt>Unresolved items</dt><dd id="invoiceMetricUnresolved">0</dd></div>
                        <div class="hidden"><dt>Actionable tasks</dt><dd id="invoiceMetricActions">0</dd></div>
                        <div class="hidden"><dt>Blocking issues</dt><dd id="invoiceMetricBlockers">0</dd></div>
                    </dl>
                    <div class="invoice-review-summary hidden" id="invoiceWarnings" role="status" aria-live="polite"></div>
                    <div class="invoice-review-content">
                        <div class="invoice-review-details">
                            <section class="invoice-card" aria-labelledby="invoiceSupplierHeading">
                                <div class="invoice-card-heading"><i class="fa-solid fa-truck-field" aria-hidden="true"></i><h5 id="invoiceSupplierHeading">Supplier information</h5></div>
                                <div class="invoice-fields">
                                    <div class="field {{ $companyArn ? 'hidden' : '' }}">
                                        <label class="lbl" for="invoiceSupplierMatch">Existing POS supplier</label>
                                        <select class="input" id="invoiceSupplierMatch" aria-describedby="invoiceSupplierMatchError">
                                            <option value="">Unmatched — select manually</option>
                                            @foreach ($suppliers as $supplier)<option value="{{ $supplier->id }}">{{ $supplier->name }}</option>@endforeach
                                        </select>
                                        <small class="invoice-field-error hidden" id="invoiceSupplierMatchError"></small>
                                    </div>
                                    <details class="invoice-details invoice-field-wide">
                                        <summary>Supplier reference details</summary>
                                        <div class="invoice-fields">
                                            <div class="field"><label class="lbl" for="invoiceSupplierName">Extracted supplier name (reference)</label><input class="input" id="invoiceSupplierName" maxlength="160"></div>
                                            <div class="field"><label class="lbl" for="invoiceSupplierCode">Supplier code (invoice)</label><input class="input" id="invoiceSupplierCode" maxlength="64"></div>
                                            <div class="field"><label class="lbl" for="invoiceSupplierPhone">Supplier contact</label><input class="input" id="invoiceSupplierPhone" maxlength="40"></div>
                                            <div class="field"><label class="lbl" for="invoiceSupplierEmail">Supplier email</label><input class="input" id="invoiceSupplierEmail" maxlength="120"></div>
                                            <div class="field"><label class="lbl" for="invoiceSupplierVatNumber">Supplier VAT / tax ID</label><input class="input" id="invoiceSupplierVatNumber" maxlength="64"></div>
                                            <div class="field invoice-field-wide"><label class="lbl" for="invoiceSupplierAddress">Supplier address (invoice)</label><input class="input" id="invoiceSupplierAddress" maxlength="240"></div>
                                            <div class="field invoice-field-wide"><label class="lbl" for="invoicePaymentTerms">Payment terms</label><input class="input" id="invoicePaymentTerms" maxlength="100"></div>
                                        </div>
                                    </details>
                                </div>
                            </section>

                            <section class="invoice-card" aria-labelledby="invoiceInfoHeading">
                                <div class="invoice-card-heading"><i class="fa-solid fa-file-invoice" aria-hidden="true"></i><h5 id="invoiceInfoHeading">Invoice information</h5></div>
                                <div class="invoice-fields">
                                    <div class="field">
                                        <label class="lbl" for="invoiceNumber">Supplier invoice number</label>
                                        <input class="input" id="invoiceNumber" maxlength="60">
                                    </div>
                                    <div class="field">
                                        <label class="lbl" for="invoiceDate">Invoice date</label>
                                        <input class="input" type="date" id="invoiceDate" aria-describedby="invoiceDateHelp invoiceDateError">
                                        <small class="invoice-field-help" id="invoiceDateHelp">If the printed date is ambiguous, it is left blank rather than guessed.</small>
                                        <small class="invoice-field-error hidden" id="invoiceDateError"></small>
                                    </div>
                                    <div class="field">
                                        <label class="lbl" for="invoiceCurrency">Invoice currency</label>
                                        <input class="input" id="invoiceCurrency" maxlength="12" placeholder="Not detected">
                                    </div>
                                    <details class="invoice-details invoice-field-wide">
                                        <summary>Invoice references</summary>
                                        <div class="invoice-fields">
                                            <div class="field"><label class="lbl" for="invoiceReferenceNumber">Supplier reference number</label><input class="input" id="invoiceReferenceNumber" maxlength="60"></div>
                                            <div class="field"><label class="lbl" for="invoiceDeliveryNoteNumber">Delivery note number</label><input class="input" id="invoiceDeliveryNoteNumber" maxlength="60"></div>
                                        </div>
                                    </details>
                                </div>
                            </section>

                        </div>
                        <div class="invoice-product-workspace">
                            <aside id="invoiceReviewPreview" aria-label="Invoice document preview"></aside>
                            <section class="invoice-products-section" aria-labelledby="invoiceItemsHeading">
                                <div class="invoice-items-heading">
                                    <h5 id="invoiceItemsHeading">Invoice items</h5>
                                    <div class="invoice-item-toolbar">
                                        <button class="btn btn-sm" id="invoiceAddItem" type="button">Add item</button>
                                        <button class="btn btn-sm hidden" id="invoiceUndoDelete" type="button" disabled>Undo delete</button>
                                        <button class="btn btn-sm" id="invoiceReviewFilter" type="button" aria-pressed="false">Needs review only</button>
                                    </div>
                                </div>
                                <div class="table-wrap invoice-items-wrap">
                                    <table class="table invoice-items-table" aria-label="Invoice items and Item Master matches">
                                        <thead><tr><th>#</th><th>Product code</th><th>Description</th><th class="num">Qty</th><th>Unit</th><th class="num">Gross unit price</th><th class="num">Discount</th><th class="num">Net unit price</th><th class="num">Final line total</th><th>Match status</th><th>Actions</th></tr></thead>
                                        <tbody id="invoiceItems"><tr><td colspan="11" class="empty">Scan an invoice to review its line items.</td></tr></tbody>
                                    </table>
                                </div>
                                <div class="invoice-bulk-unit hidden" id="invoiceBulkUnit">
                                    <small>Bulk selection uses existing POS units only. Package-size conversions remain limited to verified product-specific factors.</small>
                                    <label for="invoiceBulkUnitSource">Unresolved unit requirement</label>
                                    <select class="input" id="invoiceBulkUnitSource"></select>
                                    <label for="invoiceBulkUnitChoice">Verified POS unit</label>
                                    <select class="input" id="invoiceBulkUnitChoice"></select>
                                    <button type="button" class="btn btn-sm" id="invoiceBulkUnitApply">Apply to matching rows</button>
                                </div>
                            </section>
                        </div>
                        <section class="invoice-targeted-recovery hidden" id="invoiceTargetedRecovery" aria-labelledby="invoiceTargetedRecoveryHeading">
                            <h6 id="invoiceTargetedRecoveryHeading">Missing-field recovery</h6>
                            <p>Enter a value from the printed invoice or inspect a source crop. External verification is optional and requires separate consent.</p>
                            <div id="invoiceTargetedRecoveryItems"></div>
                        </section>
                        <section class="invoice-card invoice-manual-payment" aria-labelledby="invoiceManualPaymentHeading">
                            <div class="invoice-card-heading"><i class="fa-solid fa-credit-card" aria-hidden="true"></i><h5 id="invoiceManualPaymentHeading">Payment information</h5></div>
                            <p class="muted">{{ $companyArn
                                ? 'Enter the credit or payment reference for review. Company ARN handoff does not create a supplier payment.'
                                : 'Enter the payment details to record on the GRN. Payment notes are not used to set payment status.' }}</p>
                            <div class="invoice-fields">
                                <div class="field">
                                    <label class="lbl" for="invoicePaymentMethod">Payment method</label>
                                    <select class="input" id="invoicePaymentMethod" required>
                                        <option value="">Select a POS payment method</option>
                                        <option value="cash">Cash</option>
                                        <option value="credit">Credit</option>
                                        <option value="bank">Bank transfer</option>
                                        <option value="cheque">Cheque</option>
                                        <option value="card">Card</option>
                                        <option value="other" disabled>Other (not supported by the POS)</option>
                                    </select>
                                </div>
                                <div class="field">
                                    <label class="lbl" for="invoicePaymentPaid">Amount paid now</label>
                                    <input class="input" id="invoicePaymentPaid" type="number" min="0" step="0.01" inputmode="decimal" required>
                                </div>
                                <div class="field">
                                    <label class="lbl" for="invoicePaymentOutstanding">Outstanding balance (calculated)</label>
                                    <input class="input" id="invoicePaymentOutstanding" readonly aria-live="polite">
                                </div>
                                <div class="field">
                                    <label class="lbl" for="invoiceDueDate">Due date</label>
                                    <input class="input" type="date" id="invoiceDueDate">
                                </div>
                                <div class="field invoice-field-wide">
                                    <label class="lbl" for="invoicePaymentReference">Payment reference (optional)</label>
                                    <input class="input" id="invoicePaymentReference" maxlength="100" placeholder="Cheque, bank transfer, or card reference">
                                </div>
                            </div>
                            <p class="invoice-field-error hidden" id="invoicePaymentError" role="status"></p>
                        </section>
                        <section class="invoice-card invoice-financial-card" aria-labelledby="invoiceTotalsHeading">
                            <div class="invoice-card-heading"><i class="fa-solid fa-calculator" aria-hidden="true"></i><h5 id="invoiceTotalsHeading">Financial summary</h5><span class="badge badge-green hidden" id="invoiceFinancialMatch">Financials Matched</span></div>
                            <dl class="invoice-financial-summary" aria-label="Invoice financial summary">
                                <div><dt>Gross subtotal</dt><dd id="invoiceHeadlineGrossSubtotal">Unavailable</dd></div>
                                <div><dt>Total discount</dt><dd id="invoiceHeadlineLineDiscount">Unavailable</dd></div>
                                <div><dt>Current line total</dt><dd id="invoiceHeadlineGrandTotal">Unavailable</dd></div>
                                <div><dt>Original printed total</dt><dd id="invoiceHeadlineOriginalTotal">Unavailable</dd></div>
                                <div><dt>Difference from original</dt><dd id="invoiceHeadlineGrandDifference">Unavailable</dd></div>
                            </dl>
                            <details class="invoice-details">
                                <summary>Financial calculation details</summary>
                                <dl class="invoice-financial-provenance" aria-label="Extracted and calculated financial values">
                                    <div><dt>Printed subtotal</dt><dd id="invoiceHeadlinePrintedSubtotal">Unavailable</dd></div>
                                    <div><dt>Reported aggregate discount</dt><dd id="invoiceHeadlineReportedDiscount">Unavailable</dd></div>
                                    <div><dt>Calculated net subtotal</dt><dd id="invoiceHeadlineNetSubtotal">Unavailable</dd></div>
                                    <div><dt>Printed / calculated quantity</dt><dd id="invoiceQuantityAudit"></dd></div>
                                    <div><dt>Reported minus calculated discount</dt><dd id="invoiceDiscountDifference"></dd></div>
                                </dl>
                                <p id="invoiceDiscountScopeEvidence" class="invoice-discount-scope-evidence hidden" role="status"></p>
                            </details>
                            <div class="invoice-summary">
                                <details class="invoice-details invoice-field-wide">
                                    <summary>Financial adjustments and optional values</summary>
                                    <div class="invoice-summary">
                                        <div class="field"><label class="lbl" for="invoiceSubtotal"><i class="fa-solid fa-cube" aria-hidden="true"></i> Subtotal</label><div class="invoice-money-field"><input class="input" id="invoiceSubtotal" inputmode="decimal"><span class="invoice-money-display" aria-hidden="true"></span></div></div>
                                        <div class="field"><label class="lbl" for="invoiceDiscount"><i class="fa-solid fa-tag" aria-hidden="true"></i> Invoice-level discount</label><div class="invoice-money-field"><input class="input" id="invoiceDiscount" inputmode="decimal"><span class="invoice-money-display" aria-hidden="true"></span></div></div>
                                        <div class="field"><label class="lbl" for="invoiceTax"><i class="fa-solid fa-percent" aria-hidden="true"></i> Tax / VAT</label><div class="invoice-money-field"><input class="input" id="invoiceTax" inputmode="decimal"><span class="invoice-money-display" aria-hidden="true"></span></div></div>
                                        <div class="field"><label class="lbl" for="invoiceCharges"><i class="fa-solid fa-truck" aria-hidden="true"></i> Additional charges</label><div class="invoice-money-field"><input class="input" id="invoiceCharges" inputmode="decimal"><span class="invoice-money-display" aria-hidden="true"></span></div></div>
                                        <div class="field invoice-grand-total-field"><label class="lbl" for="invoiceGrandTotal"><i class="fa-solid fa-calculator" aria-hidden="true"></i> Invoice grand total</label><div class="invoice-money-field"><input class="input" id="invoiceGrandTotal" inputmode="decimal"><span class="invoice-money-display" aria-hidden="true"></span></div></div>
                                    </div>
                                </details>
                            </div>
                            <details class="invoice-reconciliation" id="invoiceReconciliation" role="status" aria-live="polite">
                                <summary class="invoice-reconciliation-header">
                                    <strong>Reconciliation</strong>
                                    <span class="invoice-reconciliation-badge">
                                        <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                                        <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                                        <span id="invoiceReconciliationStatus"></span>
                                    </span>
                                </summary>
                                <div class="invoice-reconciliation-body">
                                <dl class="invoice-reconciliation-values">
                                    <div><dt>Invoice total under review</dt><dd id="invoiceReconciliationPrinted"></dd></div>
                                    <div><dt>Calculated invoice total</dt><dd id="invoiceReconciliationCalculated"></dd></div>
                                    <div><dt>Calculated invoice total minus printed grand total</dt><dd id="invoiceReconciliationDifference"></dd></div>
                                    <div><dt>Printed line amounts sum (extracted)</dt><dd id="invoiceReconciliationPrintedLineSubtotal">Unavailable</dd></div>
                                    <div><dt>Printed line sum minus expected net subtotal</dt><dd id="invoiceReconciliationLineAmountDifference">Unavailable</dd></div>
                                    <div><dt>Expected net subtotal minus printed grand total</dt><dd id="invoiceReconciliationNetGrandDifference">Unavailable</dd></div>
                                    <div><dt>Printed invoice-level discount (extracted)</dt><dd id="invoiceReconciliationPrintedDiscount">Unavailable</dd></div>
                                    <div><dt>Net line subtotal (calculated)</dt><dd id="invoiceReconciliationNetSubtotal">Unavailable</dd></div>
                                    <div><dt>Effective line discounts (calculated)</dt><dd id="invoiceReconciliationEffectiveDiscount">Unavailable</dd></div>
                                    <div><dt>Proposed revised payable total (unconfirmed)</dt><dd id="invoiceReconciliationProposedTotal">Unavailable</dd></div>
                                </dl>
                                <ul class="invoice-reconciliation-issues hidden" id="invoiceReconciliationIssues"></ul>
                                </div>
                            </details>
                            <section class="invoice-amendment-review hidden" id="invoiceAmendmentReview" aria-labelledby="invoiceAmendmentReviewHeading">
                                <h6 id="invoiceAmendmentReviewHeading">Purchase amendment review</h6>
                                <div id="invoiceAmendmentReviewContent"></div>
                            </section>
                            <details class="invoice-details hidden" id="invoiceReconciliationMore">
                                <summary><i class="fa-solid fa-list-check" aria-hidden="true"></i><span>Reconciliation details</span><small id="invoiceReconciliationSummary" class="invoice-disclosure-summary"></small></summary><p id="invoiceReconciliationNotes"></p>
                            </details>
                            <div class="invoice-financial-review hidden" id="invoiceFinancialReview"></div>
                            <section class="invoice-financial-review hidden" id="invoiceSourceReview" aria-label="Uncertain source readings"></section>
                            <details class="invoice-details">
                                <summary><i class="fa-solid fa-percent" aria-hidden="true"></i><span>Discount and tax treatment</span><small id="invoiceDiscountSummary" class="invoice-disclosure-summary"></small></summary>
                                <div class="invoice-financial-controls">
                                    <div class="field"><label class="lbl" for="invoiceLineDiscountSummary">Printed line discount total</label><input class="input" id="invoiceLineDiscountSummary" inputmode="decimal"></div>
                                    <div class="field"><label class="lbl" for="invoiceRounding">Printed rounding adjustment</label><input class="input" id="invoiceRounding" inputmode="decimal"></div>
                                    <div class="field">
                                        <label class="lbl" for="invoiceDiscountScope">Discount calculation scope</label>
                                        <select class="input" id="invoiceDiscountScope">
                                            <option value="unresolved">Review discount scope</option>
                                            <option value="invoice">Use invoice-level discount only</option>
                                            <option value="lines">Use item-level discounts only</option>
                                            <option value="both">Both discounts are separate</option>
                                        </select>
                                    </div>
                                    <div class="field">
                                        <label class="lbl" for="invoiceTaxTreatment">Tax treatment</label>
                                        <select class="input" id="invoiceTaxTreatment">
                                            <option value="unknown">Review whether tax is included</option>
                                            <option value="exclusive">Tax is added to subtotal</option>
                                            <option value="inclusive">Tax is included in subtotal</option>
                                        </select>
                                    </div>
                                </div>
                            </details>
                            <details class="invoice-details">
                                <summary><i class="fa-solid fa-receipt" aria-hidden="true"></i><span>Extracted payment readings (advanced; not used)</span><small id="invoicePaymentSummary" class="invoice-disclosure-summary"></small></summary>
                                <div class="invoice-fields">
                                    <div class="field"><label class="lbl" for="invoiceAmountPaid">Original extracted paid amount</label><input class="input" id="invoiceAmountPaid" inputmode="decimal" readonly></div>
                                    <div class="field"><label class="lbl" for="invoiceBalance">Original extracted balance</label><input class="input" id="invoiceBalance" inputmode="decimal" readonly></div>
                                </div>
                            </details>
                        </section>

                        <div class="invoice-review-details invoice-secondary-details">
                            <details class="invoice-details invoice-customer-reference">
                                <summary><i class="fa-solid fa-file-lines" aria-hidden="true"></i><span>Purchase order information</span><small id="invoicePurchaseOrderSummary" class="invoice-disclosure-summary"></small></summary>
                                <div class="invoice-fields">
                                    <div class="field">
                                        <label class="lbl" for="invoicePoNumber">Purchase order number (invoice)</label>
                                        <input class="input" id="invoicePoNumber" maxlength="60">
                                    </div>
                                    <div class="field">
                                        <label class="lbl" for="invoicePoMatch">Existing open POS purchase order</label>
                                        <select class="input" id="invoicePoMatch"><option value="">No PO selected</option></select>
                                    </div>
                                </div>
                            </details>

                            <details class="invoice-details invoice-customer-reference">
                                <summary><i class="fa-solid fa-users" aria-hidden="true"></i><span>Customer / bill-to details (reference only)</span><small id="invoiceCustomerSummary" class="invoice-disclosure-summary"></small></summary>
                                <p class="muted" id="invoiceCustomerReference">No customer details identified.</p>
                            </details>
                            <details class="invoice-raw">
                                <summary><i class="fa-solid fa-code" aria-hidden="true"></i><span>Extraction diagnostics and source values</span><small id="invoiceDiagnosticsSummary" class="invoice-disclosure-summary"></small></summary>
                                <div class="invoice-diagnostics">
                                    <section aria-label="Source and response">
                                        <div class="invoice-diagnostics-toolbar">
                                            <div id="invoiceDiagnosticViews" class="invoice-diagnostic-views" role="group" aria-label="Available extraction views"></div>
                                            <button type="button" class="btn btn-sm hidden" id="invoiceCopyDiagnostic"><i class="fa-regular fa-copy" aria-hidden="true"></i> Copy text</button>
                                        </div>
                                        <p class="muted" id="invoiceDiagnosticMeta"></p>
                                        <p id="invoiceCurrencyEvidence" class="muted hidden"></p>
                                        <pre id="invoiceRawText" tabindex="0"></pre>
                                        <span id="invoiceCopyDiagnosticStatus" role="status"></span>
                                    </section>
                                    <section class="invoice-parsed-values" aria-labelledby="invoiceParsedHeading">
                                        <h5 id="invoiceParsedHeading">Parsed values (original extraction)</h5>
                                        <dl id="invoiceParsedValues"></dl>
                                    </section>
                                    <p id="invoiceLayoutEvidence" class="invoice-discount-scope-evidence hidden"></p>
                                </div>
                            </details>
                            @if ($visionAvailable)
                                <details class="invoice-raw hidden" id="invoiceVisualEvidence">
                                    <summary>Crop verification and source values</summary>
                                    <pre id="invoiceVisualResult"></pre>
                                </details>
                            @endif
                        </div>
                    </div>
                    <div class="invoice-alert hidden" id="invoiceRestoredNotice" role="status"></div>
                </section>
            </div>
        </div>
        <div class="modal-foot invoice-modal-foot">
            <div class="invoice-footer-info">
                <span class="invoice-modal-hint" id="invoiceModalHint">{{ $companyArn
                    ? 'Scanning only reads the invoice. It does not create an ARN or change stock, supplier balances or payments.'
                    : 'Scanning only reads the invoice. It does not create a GRN or change stock or payments.' }}</span>
                <div class="invoice-footer-validation hidden" id="invoiceFooterValidation" aria-live="polite">
                    <span id="invoiceRequiredCount"></span>
                </div>
            </div>
            <div class="invoice-footer-actions">
                <button type="button" class="btn hidden" id="invoiceBack"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to upload</button>
                <button type="button" class="btn" data-close><i class="fa-solid fa-xmark" aria-hidden="true"></i> Cancel</button>
                @if ($showReplay)
                <button type="button" class="btn {{ ! empty($replayDocumentHash) ? 'btn-primary' : 'hidden' }}" id="invoiceReplaySaved">Replay archived invoice offline</button>
                @if ($finalTestEligible)
                    <button type="button" class="btn hidden" id="invoiceSaveOfflineReview">Save private review snapshot</button>
                @endif
                @endif
                <button type="button" class="btn btn-primary" id="invoiceScan" disabled><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> <span id="invoiceScanLabel">Scan locally</span><i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button>
                <button type="button" class="btn hidden" id="invoiceRetryVision"></button>
                @if ($visualTranscription)
                    <button type="button" class="btn hidden" id="invoiceVisualOpen">Verify printed values</button>
                @endif
                <button type="button" class="btn btn-primary hidden" id="invoiceRetryScan"><i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Retry scan</button>
                <button type="button" class="btn btn-success hidden" id="invoiceContinue"><i class="fa-solid fa-arrow-right" aria-hidden="true"></i> <span id="invoiceContinueLabel">{{ $companyArn ? 'Transfer to company ARN' : 'Transfer to GRN' }}</span></button>
            </div>
        </div>
        @if (!$companyArn && auth()->user()?->isAdmin())
            <details class="invoice-mapping-review" id="invoiceMappingReview">
                <summary>Approved supplier mappings</summary>
                <div id="invoiceMappingReviewContent" class="invoice-mapping-review-content">
                    <p class="muted">Open this section to review approved mappings.</p>
                </div>
            </details>
        @endif
        <dialog class="invoice-consent-dialog" id="invoiceReviewConsent" aria-labelledby="invoiceReviewConsentTitle">
            <h4 id="invoiceReviewConsentTitle">Use {{ $visionName }} on this invoice?</h4>
            @if ($finalTestEligible)
                <p>This is the one external request allowed for this invoice. A timeout or provider failure will not be retried, and targeted AI verification will remain disabled. A budget rejection before dispatch does not submit an external request. The current review remains available.</p>
            @else
                <p>Each confirmed retry sends the invoice again. A blocked or failed request keeps the current review. A successful extraction refreshes source values while retaining manual corrections, product choices and source checks.</p>
            @endif
            <label class="check"><input type="checkbox" id="invoiceReviewAllowVision" autofocus> I authorize sending this invoice to {{ $visionName }} for extraction.</label>
            <div class="invoice-consent-actions">
                <button type="button" class="btn" id="invoiceReviewConsentCancel">Keep current results</button>
                <button type="button" class="btn btn-primary" id="invoiceReviewConsentScan" disabled>{{ $finalTestEligible ? 'Use the one final request' : "Scan with $visionName" }}</button>
            </div>
        </dialog>
        @if ($visionAvailable)
            <dialog class="invoice-consent-dialog invoice-visual-dialog" id="invoiceVisualDialog" aria-labelledby="invoiceVisualTitle">
                <h4 id="invoiceVisualTitle">Inspect invoice evidence</h4>
                <p>Drag over the source to inspect a copy locally. Keep surrounding labels visible.</p>
                <p id="invoiceVisualTarget"></p>
                <label class="hidden" id="invoiceVisualPageField">PDF page <input class="input" type="number" id="invoiceVisualPage" min="1" step="1" value="1"></label>
                <canvas id="invoiceVisualPreview" aria-label="Invoice preview with selected crop outline"></canvas>
                <div class="grid-2">
                    <div class="field">
                        <label class="lbl" for="invoiceVisualRegion">Area to transcribe</label>
                        <select class="input" id="invoiceVisualRegion">
                            <option value="field">Disputed field crop</option>
                            @if ($visualTranscription)
                                <option value="page">Whole photo</option>
                                <option value="table">Product table crop</option>
                                <option value="summary">Financial summary crop</option>
                            @endif
                        </select>
                    </div>
                    <div class="field"><button type="button" class="btn" id="invoiceVisualRotate">Rotate preview</button></div>
                </div>
                <fieldset class="grid-2 hidden" id="invoiceVisualBounds">
                    <legend>Drag to select the field, or enter the crop edges as percentages</legend>
                    <label>Left <input class="input" type="number" id="invoiceVisualLeft" min="0" max="100" step="0.1" value="0"></label>
                    <label>Top <input class="input" type="number" id="invoiceVisualTop" min="0" max="100" step="0.1" value="0"></label>
                    <label>Right <input class="input" type="number" id="invoiceVisualRight" min="0" max="100" step="0.1" value="100"></label>
                    <label>Bottom <input class="input" type="number" id="invoiceVisualBottom" min="0" max="100" step="0.1" value="100"></label>
                </fieldset>
                <label class="check"><input type="checkbox" id="invoiceVisualContrast"> Lift shadows and enhance colour contrast on the selected copy</label>
                <label class="check"><input type="checkbox" id="invoiceVisualZoom"> Enlarge small crops up to 2x</label>
                <label>Local inspection only
                    <select id="invoiceVisualFilter">
                        <option value="colour">Original colours</option>
                        <option value="gray">Grayscale comparison</option>
                        <option value="smooth">Mild noise reduction</option>
                        <option value="sharp">Mild sharpening</option>
                    </select>
                </label>
                <label>Perspective inset % (+ top, - bottom) <input id="invoiceVisualTaper" type="number" min="-20" max="20" value="0"></label>
                <button type="button" class="btn" id="invoiceVisualInspect">Preview selected copy locally</button>
                <div style="overflow:auto;max-height:35vh"><canvas hidden id="invoiceVisualCopy"></canvas></div>
                <label @if (!$fieldVerification) hidden @endif><input type="checkbox" id="invoiceVisualConsent" @disabled(!$fieldVerification)> I authorize sending the selected image area to {{ $visionName }}.</label>
                <p role="status" id="invoiceVisualStatus"></p>
                <div class="invoice-consent-actions">
                    <button type="button" class="btn" id="invoiceVisualCancel">Cancel</button>
                    <button type="button" class="btn btn-primary" id="invoiceVisualSubmit" @if (!$fieldVerification) hidden @endif disabled>Transcribe selected area</button>
                </div>
            </dialog>
        @endif
    </section>
</div>
@endsection

@push('scripts')
    @vite(['resources/js/invoice-scanner.js'])
@endpush
