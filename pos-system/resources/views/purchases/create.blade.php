@extends('layouts.app')
@section('title', 'New GRN')

@php $scannerImport = request()->filled('invoice_transfer'); @endphp
@section('content')
@if ($scannerImport)
    <nav class="invoice-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('purchases.index') }}">Purchases</a><i class="fa-solid fa-chevron-right" aria-hidden="true"></i><span>AI Invoice Scanner</span><i class="fa-solid fa-chevron-right" aria-hidden="true"></i><span aria-current="page">Confirm GRN</span></nav>
@endif
<div @class(['page-head', 'invoice-grn-page-head' => $scannerImport])>
    <a href="{{ $po ? route('purchase-orders.show', $po) : route('purchases.index') }}" class="btn btn-ghost"><i class="fa-solid fa-arrow-left"></i></a>
    <h2>@if ($scannerImport)<i class="fa-solid fa-clipboard-check" aria-hidden="true"></i> @endif Goods Received Note (GRN) · {{ $currentBranch->name }}{{ $po ? ' · against '.$po->po_no : '' }}</h2>
    @if ($scannerImport)
        <div class="spacer"></div>
        <a class="btn" id="invoiceReturnToReview" href="{{ route('purchases.index', ['invoice_review' => request('invoice_transfer')]) }}">
            <i class="fa-solid fa-arrow-left"></i> Return to invoice review
        </a>
    @endif
</div>
@if ($scannerImport)
    <ol class="invoice-stepper invoice-grn-stepper" aria-label="Invoice scanning progress">
        <li class="is-complete"><span class="invoice-step-number">1</span>Upload Invoice</li>
        <li class="is-complete"><span class="invoice-step-number">2</span>Review &amp; Match</li>
        <li class="is-current" aria-current="step"><span class="invoice-step-number">3</span>Confirm GRN</li>
    </ol>
@endif

<div class="alert alert-err hidden" id="invoiceImportNotice" role="status" aria-live="polite" style="white-space:pre-line"></div>

<form method="post" action="{{ route('purchases.store') }}" id="grnForm" @class(['invoice-import-grn' => $scannerImport]) data-pos-currency="{{ $settings['currency'] ?? 'LKR' }}">
    @csrf
    @if ($scannerImport)
        <input type="hidden" name="invoice_transfer" id="invoiceScanTransferRequested" value="{{ request('invoice_transfer') }}">
    @endif
    @if ($po)<input type="hidden" name="purchase_order_id" value="{{ $po->id }}">@endif
    <div class="card card-pad invoice-grn-details" style="margin-bottom:16px">
        @if ($scannerImport)
            <h3 class="invoice-grn-heading"><i class="fa-regular fa-file-lines" aria-hidden="true"></i> Supplier &amp; Invoice Details</h3>
            <aside class="invoice-grn-source-summary hidden" id="invoiceGrnSourceSummary" aria-label="Invoice summary">
                <h4>Invoice Summary</h4>
                <dl><div><dt>Items</dt><dd id="invoiceGrnItemCount"></dd></div><div><dt>Invoice total</dt><dd id="invoiceGrnPrintedTotal"></dd></div><div><dt>Payment terms</dt><dd id="invoiceGrnTerms"></dd></div></dl>
            </aside>
        @endif
        <div class="grid-3">
            <div class="field">
                <label class="lbl">Supplier *</label>
                @if ($po)
                    <input type="hidden" name="supplier_id" value="{{ $po->supplier_id }}">
                    <input class="input" value="{{ $po->supplier->name }}" readonly>
                @else
                    <select class="input" name="supplier_id" required>
                        <option value="">Select supplier</option>
                        @foreach ($suppliers as $s)<option value="{{ $s->id }}" @selected(old('supplier_id') == $s->id)>{{ $s->name }}</option>@endforeach
                    </select>
                @endif
            </div>
            <div class="field"><label class="lbl">GRN date *</label><input class="input" type="date" name="purchase_date" value="{{ old('purchase_date', now()->toDateString()) }}" required></div>
            <div class="field"><label class="lbl">Supplier invoice no</label><input class="input" name="invoice_no" value="{{ old('invoice_no') }}" maxlength="60"></div>
        </div>
        <div class="grid-3">
            <div class="field"><label class="lbl">Invoice due date <small class="muted">(credit period)</small></label><input class="input" type="date" name="due_date" value="{{ old('due_date') }}"></div>
        </div>
        @if ($po)
            <p class="muted" style="margin:0;font-size:12.5px">Outstanding lines of {{ $po->po_no }} are filled in. Change the qty to what actually arrived (partial receiving) – remove lines that did not come.</p>
        @endif
    </div>

    @include('purchases._lines', ['mode' => 'grn', 'initial' => $initial, 'scannerImport' => $scannerImport])

    <div class="card card-pad invoice-grn-financial" @if (!$scannerImport) style="max-width:560px;margin-left:auto" @endif>
        @if ($scannerImport)
            <h3 class="invoice-grn-heading"><i class="fa-solid fa-calculator" aria-hidden="true"></i> Financial Summary</h3>
        @endif
        <div class="totals">
            <div class="row"><span>Subtotal</span><b id="sub">0.00</b></div>
            <div class="row"><span>Discount</span><input class="input" style="width:160px;text-align:right" type="number" step="0.01" min="0" name="discount" id="disc" value="{{ old('discount', 0) }}"></div>
            <div class="row" style="font-size:19px"><span>Invoice total</span><b id="tot">0.00</b></div>
            <div class="row"><label for="paid">Paid now</label><input class="input" style="width:160px;text-align:right" type="number" step="0.01" min="0" name="paid" id="paid" value="{{ old('payment_method') === 'credit' ? 0 : old('paid', 0) }}" @readonly(old('payment_method') === 'credit')></div>
        </div>
        <div class="grid-2" id="payBox">
            <div class="field"><label class="lbl" for="payMethod">Payment method</label>
                <select class="input" name="payment_method" id="payMethod" required>
                    @foreach (['cash' => 'Cash', 'bank' => 'Bank transfer', 'cheque' => 'Cheque', 'card' => 'Card', 'credit' => 'Credit'] as $k => $l)<option value="{{ $k }}" @selected(old('payment_method') === $k)>{{ $l }}</option>@endforeach
                </select></div>
            <div class="field" id="bankWrap"><label class="lbl">From bank account</label>
                <select class="input" name="bank_account_id">
                    <option value="">Default account</option>
                    @foreach ($banks as $b)<option value="{{ $b->id }}">{{ $b->label() }}</option>@endforeach
                </select></div>
        </div>
        @if ($scannerImport)
            <div class="field hidden" id="invoiceVerifyPayment">
                <label class="check"><input type="checkbox" name="invoice_payment_verified" value="1" id="invoicePaymentVerified"> I verified the payment method and amount to record on this GRN.</label>
            </div>
        @endif
        <div class="field"><input class="input" name="note" placeholder="Note" maxlength="191" value="{{ old('note') }}"></div>
        @if ($po)
            <div class="field"><label class="check"><input type="checkbox" name="close_po" value="1"> Close {{ $po->po_no }} after this GRN (the rest will not come)</label></div>
        @endif
        <div class="field"><label class="check"><input type="checkbox" name="print_labels" value="1" @checked(old('print_labels', true))> Print barcode labels after saving</label></div>
        @unless ($scannerImport)
        <button class="btn btn-success" id="grnSubmit" style="width:100%;height:46px;font-size:16px" @disabled($scannerImport)>
            <i class="fa-solid fa-floppy-disk"></i> <span id="grnSubmitLabel">{{ $scannerImport ? 'Reviewing imported invoice…' : 'Save GRN & Update Stock' }}</span>
        </button>
        @endunless
    </div>
    @if ($scannerImport)
        <div class="invoice-grn-actions">
            <a class="btn" href="{{ route('purchases.index', ['invoice_review' => request('invoice_transfer')]) }}"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to Review</a>
            <button class="btn btn-success" id="grnSubmit" disabled><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i> <span id="grnSubmitLabel">Reviewing imported invoice&hellip;</span></button>
        </div>
    @endif
</form>
@endsection

@push('scripts')
    @vite(['resources/js/grn-invoice-import.js'])
@endpush
