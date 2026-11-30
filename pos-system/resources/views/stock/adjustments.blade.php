@extends('layouts.app')
@section('title', 'Stock Adjustments')

@section('content')
<div class="page-head">
    <h2>Stock Adjustments · {{ $currentBranch->name }}</h2>
    <div class="spacer"></div>
    <a class="btn btn-primary" href="{{ route('inventory.index') }}"><i class="fa-solid fa-sliders"></i> New adjustment (Inventory)</a>
</div>

@component('reports._range', ['range' => $range])
    <input class="input" name="q" value="{{ request('q') }}" placeholder="Item / reason...">
@endcomponent

<div class="stats">
    <div class="stat"><small>Adjustments</small><b>{{ number_format($sum->n) }}</b></div>
    <div class="stat"><small>Added (at cost)</small><b style="color:var(--green-600)">+{{ money($sum->plus) }}</b></div>
    <div class="stat"><small>Removed (at cost)</small><b style="color:var(--red-600)">-{{ money($sum->minus) }}</b></div>
    <div class="stat"><small>Net</small><b>{{ money($sum->plus - $sum->minus) }}</b></div>
</div>

<div class="card">
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Date</th><th>Item</th><th>Reason</th><th class="num">Change</th><th class="num">Balance after</th><th class="num">Value (cost)</th><th>By</th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr>
                    <td>{{ \Carbon\Carbon::parse($r->created_at)->format('Y-m-d H:i') }}</td>
                    <td><a href="{{ route('inventory.movements', $r->product_id) }}"><b>{{ $r->code }}</b> {{ $r->name }}</a></td>
                    <td>{{ $r->note }}</td>
                    <td class="num"><span class="badge badge-{{ $r->qty >= 0 ? 'green' : 'red' }}">{{ $r->qty >= 0 ? '+' : '' }}{{ qty($r->qty) }} {{ $r->unit }}</span></td>
                    <td class="num">{{ qty($r->balance_after) }}</td>
                    <td class="num">{{ money($r->qty * $r->cost_price) }}</td>
                    <td class="muted">{{ $r->user_name }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="empty">No adjustments in this period.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $rows->links() }}
</div>
@endsection
