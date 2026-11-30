@extends('layouts.app')
@section('title', 'Purchase Return')

@section('content')
<div class="page-head">
    <a href="{{ $purchase ? route('purchases.show', $purchase) : route('purchase-returns.index') }}" class="btn btn-ghost"><i class="fa-solid fa-arrow-left"></i></a>
    <h2>Return Goods to Supplier{{ $purchase ? ' · '.$purchase->ref_no : '' }}</h2>
</div>

<form method="post" action="{{ route('purchase-returns.store') }}">
    @csrf
    @if ($purchase)<input type="hidden" name="purchase_id" value="{{ $purchase->id }}">@endif
    <div class="card card-pad" style="margin-bottom:16px">
        <div class="grid-3">
            <div class="field">
                <label class="lbl">Supplier *</label>
                @if ($purchase)
                    <input type="hidden" name="supplier_id" value="{{ $purchase->supplier_id }}">
                    <input class="input" value="{{ $purchase->supplier->name }}" readonly>
                @else
                    <select class="input" name="supplier_id" required>
                        <option value="">Select supplier</option>
                        @foreach ($suppliers as $s)<option value="{{ $s->id }}" @selected(old('supplier_id', request('supplier')) == $s->id)>{{ $s->name }}</option>@endforeach
                    </select>
                @endif
            </div>
            <div class="field"><label class="lbl">Return date *</label><input class="input" type="date" name="return_date" value="{{ old('return_date', now()->toDateString()) }}" max="{{ now()->toDateString() }}" required></div>
            <div class="field"><label class="lbl">Refund *</label>
                <select class="input" name="refund_method">
                    <option value="credit">Credit – reduce what we owe the supplier</option>
                    <option value="cash" @selected(old('refund_method') === 'cash')>Cash – supplier paid us back</option>
                </select></div>
        </div>
        @if ($purchase)<p class="muted" style="margin:0;font-size:12.5px">The GRN's items are listed – set the qty going back and remove the rest.</p>@endif
    </div>

    @include('purchases._lines', ['mode' => 'return', 'initial' => $initial])

    <div class="card card-pad" style="max-width:520px;margin-left:auto">
        <div class="totals"><div class="row" style="font-size:19px"><span>Return value</span><b id="tot">0.00</b></div></div>
        <div class="field"><input class="input" name="reason" placeholder="Reason (e.g. damaged on arrival, wrong size)" maxlength="200" value="{{ old('reason') }}"></div>
        <button class="btn btn-danger" style="width:100%;height:46px;font-size:16px"><i class="fa-solid fa-rotate-left"></i> Save Return & Reduce Stock</button>
    </div>
</form>
@endsection

@push('scripts')
<script>document.addEventListener('lines:total', (e) => { document.getElementById('tot').textContent = money(e.detail); }); calcLines();</script>
@endpush
