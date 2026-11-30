@extends('layouts.app')
@section('title', 'New GRN')

@section('content')
<div class="page-head">
    <a href="{{ $po ? route('purchase-orders.show', $po) : route('purchases.index') }}" class="btn btn-ghost"><i class="fa-solid fa-arrow-left"></i></a>
    <h2>Goods Received Note (GRN) · {{ $currentBranch->name }}{{ $po ? ' · against '.$po->po_no : '' }}</h2>
</div>

<form method="post" action="{{ route('purchases.store') }}" id="grnForm">
    @csrf
    @if ($po)<input type="hidden" name="purchase_order_id" value="{{ $po->id }}">@endif
    <div class="card card-pad" style="margin-bottom:16px">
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

    @include('purchases._lines', ['mode' => 'grn', 'initial' => $initial])

    <div class="card card-pad" style="max-width:560px;margin-left:auto">
        <div class="totals">
            <div class="row"><span>Subtotal</span><b id="sub">0.00</b></div>
            <div class="row"><span>Discount</span><input class="input" style="width:160px;text-align:right" type="number" step="0.01" min="0" name="discount" id="disc" value="{{ old('discount', 0) }}"></div>
            <div class="row" style="font-size:19px"><span>Invoice total</span><b id="tot">0.00</b></div>
            <div class="row"><span>Paid now</span><input class="input" style="width:160px;text-align:right" type="number" step="0.01" min="0" name="paid" id="paid" value="{{ old('paid', 0) }}"></div>
        </div>
        <div class="grid-2" id="payBox">
            <div class="field"><label class="lbl">Paid by</label>
                <select class="input" name="payment_method" id="payMethod">
                    @foreach (['cash' => 'Cash', 'bank' => 'Bank transfer', 'cheque' => 'Cheque', 'card' => 'Card'] as $k => $l)<option value="{{ $k }}" @selected(old('payment_method') === $k)>{{ $l }}</option>@endforeach
                </select></div>
            <div class="field" id="bankWrap"><label class="lbl">From bank account</label>
                <select class="input" name="bank_account_id">
                    <option value="">Default account</option>
                    @foreach ($banks as $b)<option value="{{ $b->id }}">{{ $b->label() }}</option>@endforeach
                </select></div>
        </div>
        <div class="field"><input class="input" name="note" placeholder="Note" maxlength="255" value="{{ old('note') }}"></div>
        @if ($po)
            <div class="field"><label class="check"><input type="checkbox" name="close_po" value="1"> Close {{ $po->po_no }} after this GRN (the rest will not come)</label></div>
        @endif
        <div class="field"><label class="check"><input type="checkbox" name="print_labels" value="1" @checked(old('print_labels', true))> Print barcode labels after saving</label></div>
        <button class="btn btn-success" style="width:100%;height:46px;font-size:16px"><i class="fa-solid fa-floppy-disk"></i> Save GRN & Update Stock</button>
    </div>
</form>
@endsection

@push('scripts')
<script>
(function () {
    let sub = 0;
    const disc = document.getElementById('disc');
    const method = document.getElementById('payMethod');
    const draw = () => {
        document.getElementById('sub').textContent = money(sub);
        document.getElementById('tot').textContent = money(Math.max(sub - (+disc.value || 0), 0));
    };
    document.addEventListener('lines:total', (e) => { sub = e.detail; draw(); });
    disc.addEventListener('input', draw);
    const showBank = () => document.getElementById('bankWrap').classList.toggle('hidden', method.value === 'cash');
    method.addEventListener('change', showBank);
    showBank();
    calcLines();
})();
</script>
@endpush
