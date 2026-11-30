@extends('layouts.app')
@section('title', 'New Purchase Order')

@section('content')
<div class="page-head">
    <a href="{{ route('purchase-orders.index') }}" class="btn btn-ghost"><i class="fa-solid fa-arrow-left"></i></a>
    <h2>New Purchase Order · {{ $currentBranch->name }}</h2>
</div>

<form method="post" action="{{ route('purchase-orders.store') }}">
    @csrf
    <div class="card card-pad" style="margin-bottom:16px">
        <div class="grid-3">
            <div class="field">
                <label class="lbl">Supplier *</label>
                <select class="input" name="supplier_id" required>
                    <option value="">Select supplier</option>
                    @foreach ($suppliers as $s)<option value="{{ $s->id }}" @selected(old('supplier_id', request('supplier')) == $s->id)>{{ $s->name }}</option>@endforeach
                </select>
            </div>
            <div class="field"><label class="lbl">PO date *</label><input class="input" type="date" name="po_date" value="{{ old('po_date', now()->toDateString()) }}" required></div>
            <div class="field"><label class="lbl">Expected delivery</label><input class="input" type="date" name="expected_date" value="{{ old('expected_date') }}"></div>
        </div>
    </div>

    @include('purchases._lines', ['mode' => 'po'])

    <div class="card card-pad" style="max-width:520px;margin-left:auto">
        <div class="totals"><div class="row" style="font-size:19px"><span>Order total</span><b id="tot">0.00</b></div></div>
        <div class="field"><input class="input" name="note" placeholder="Note to supplier (optional)" maxlength="255" value="{{ old('note') }}"></div>
        <button class="btn btn-primary" style="width:100%;height:46px;font-size:16px"><i class="fa-solid fa-floppy-disk"></i> Save Purchase Order</button>
    </div>
</form>
@endsection

@push('scripts')
<script>document.addEventListener('lines:total', (e) => { document.getElementById('tot').textContent = money(e.detail); });</script>
@endpush
