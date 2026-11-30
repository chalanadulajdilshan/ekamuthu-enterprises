@extends('layouts.app')
@section('title', 'Damaged Stock')

@section('content')
<div class="page-head">
    <h2>Damaged Stock · {{ $currentBranch->name }}</h2>
    <div class="spacer"></div>
    <button class="btn btn-danger" data-open="mDamage"><i class="fa-solid fa-heart-crack"></i> Record damaged stock</button>
</div>

@component('reports._range', ['range' => $range])
    <select class="input" name="reason"><option value="">All reasons</option>
            @foreach ($reasons as $k => $label)<option value="{{ $k }}" @selected(request('reason') === $k)>{{ $label }}</option>@endforeach
        </select>
@endcomponent

<div class="stats">
    <div class="stat"><small>Loss at cost · {{ $settings['currency'] }}</small><b style="color:var(--red-600)">{{ money($total) }}</b></div>
    @foreach ($byReason as $reason => $cost)
        <div class="stat"><small>{{ $reasons[$reason] ?? $reason }}</small><b>{{ money($cost) }}</b></div>
    @endforeach
</div>

<div class="card">
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Ref</th><th>Date</th><th>Item</th><th>Reason</th><th class="num">Qty</th><th class="num">Cost</th><th class="num">Loss</th><th>By</th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr>
                    <td><b>{{ $r->ref_no }}</b></td>
                    <td>{{ $r->damage_date }}</td>
                    <td>{{ $r->code }} · {{ $r->name }}</td>
                    <td>{{ $reasons[$r->reason] ?? $r->reason }}@if ($r->note)<br><small class="muted">{{ $r->note }}</small>@endif</td>
                    <td class="num">{{ qty($r->qty) }} {{ $r->unit }}</td>
                    <td class="num">{{ money($r->unit_cost) }}</td>
                    <td class="num"><b>{{ money($r->total_cost) }}</b></td>
                    <td class="muted">{{ $r->user_name }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="empty">No damaged stock recorded in this period.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $rows->links() }}
</div>

<div class="modal-bg" id="mDamage">
    <div class="modal">
        <form method="post" action="{{ route('stock.damages.store') }}" id="dmgForm">
            @csrf
            <input type="hidden" name="product_id" id="dmgPid">
            <div class="modal-head"><h3>Record Damaged Stock</h3><button type="button" class="x" data-close>&times;</button></div>
            <div class="modal-body">
                <div class="field" style="position:relative">
                    <label class="lbl">Item *</label>
                    <input class="input" id="dmgSearch" placeholder="Search name / code / scan barcode..." autocomplete="off">
                    <div id="dmgPicked" class="muted" style="margin-top:6px"></div>
                </div>
                <div class="grid-2">
                    <div class="field"><label class="lbl">Qty (<span id="dmgUnit">base unit</span>) *</label><input class="input" type="number" step="0.001" min="0.001" name="qty" required></div>
                    <div class="field"><label class="lbl">Date *</label><input class="input" type="date" name="damage_date" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" required></div>
                </div>
                <div class="field"><label class="lbl">Reason *</label>
                    <select class="input" name="reason">@foreach ($reasons as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach</select></div>
                <div class="field"><label class="lbl">Note</label><input class="input" name="note" maxlength="200" placeholder="e.g. Dropped while unloading"></div>
                <p class="muted" style="font-size:12.5px;margin:0">Stock is reduced and the loss is valued at the item's cost price.</p>
            </div>
            <div class="modal-foot"><button type="button" class="btn" data-close>Cancel</button><button class="btn btn-danger">Write off</button></div>
        </form>
    </div>
</div>
@endsection

@push('scripts')
<script>
    productPicker(document.getElementById('dmgSearch'), @json(route('products.search')), (p) => {
        document.getElementById('dmgPid').value = p.id;
        document.getElementById('dmgUnit').textContent = p.unit;
        document.getElementById('dmgPicked').innerHTML = `<b>${esc(p.code)}</b> ${esc(p.name)} · cost ${money(p.cost_price)} / ${esc(p.unit)}`;
    });
    document.getElementById('dmgForm').addEventListener('submit', (e) => {
        if (!document.getElementById('dmgPid').value) { e.preventDefault(); toast('Pick the damaged item first', 'err'); }
    });
</script>
@endpush
