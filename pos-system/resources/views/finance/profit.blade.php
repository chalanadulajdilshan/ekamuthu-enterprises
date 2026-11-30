@extends('layouts.app')
@section('title', 'Profit & Loss')

@section('content')
<div class="page-head">
    <h2>Profit &amp; Loss · {{ $currentBranch->name }}</h2>
    <div class="spacer"></div>
    <button class="btn btn-primary no-print" onclick="window.print()"><i class="fa-solid fa-print"></i> Print</button>
</div>
<div class="no-print">@include('reports._range')</div>
<p class="muted print-only">{{ $range[0] }} to {{ $range[1] }}</p>

<div class="stats">
    <div class="stat"><small>Net sales (ex {{ $settings['tax_label'] }})</small><b>{{ money($t->revenue) }}</b></div>
    <div class="stat"><small>Gross profit</small><b style="color:var(--green-600)">{{ money($t->gross) }}</b><small style="margin:4px 0 0">{{ $t->revenue > 0 ? round($t->gross / $t->revenue * 100, 1) : 0 }}% margin</small></div>
    <div class="stat"><small>Expenses + damages</small><b style="color:var(--red-600)">{{ money($t->expenses + $t->damages) }}</b></div>
    <div class="stat"><small>Net profit · {{ $settings['currency'] }}</small><b style="color:{{ $t->net < 0 ? 'var(--red-600)' : 'var(--blue-600)' }}">{{ money($t->net) }}</b><small style="margin:4px 0 0">{{ $t->revenue > 0 ? round($t->net / $t->revenue * 100, 1) : 0 }}% of sales</small></div>
</div>

<div class="grid-2" style="gap:16px;align-items:start;grid-template-columns:1fr 1.4fr">
    <div class="card">
        <div class="card-pad" style="padding-bottom:0"><h3 style="margin:0 0 10px">Statement</h3></div>
        <table class="table pl-table" data-no-stack>
            <tbody>
            <tr class="h"><td colspan="2">Sales</td></tr>
            <tr><td>Bills ({{ number_format($t->bills) }}) before discount</td><td class="num">{{ money($t->gross_sales) }}</td></tr>
            <tr><td>Less discounts</td><td class="num">-{{ money($t->discount) }}</td></tr>
            <tr><td>Sales (ex {{ $settings['tax_label'] }})</td><td class="num">{{ money($t->sales_revenue) }}</td></tr>
            <tr><td>Less sales returns</td><td class="num">-{{ money($t->returns) }}</td></tr>
            <tr class="total"><td>Net sales</td><td class="num">{{ money($t->revenue) }}</td></tr>
            <tr class="h"><td colspan="2">Cost of goods sold</td></tr>
            <tr><td>Cost of items sold</td><td class="num">{{ money($t->sales_cost) }}</td></tr>
            <tr><td>Less cost of returned items</td><td class="num">-{{ money($t->returns_cost) }}</td></tr>
            <tr class="total"><td>Gross profit</td><td class="num" style="color:var(--green-600)">{{ money($t->gross) }}</td></tr>
            <tr class="h"><td colspan="2">Expenses</td></tr>
            @foreach ($byCategory as $c)
                <tr><td>{{ $c->category ?: 'Uncategorised' }}</td><td class="num">{{ money($c->amt) }}</td></tr>
            @endforeach
            <tr><td>Damaged stock written off</td><td class="num">{{ money($t->damages) }}</td></tr>
            <tr><td><b>Total expenses</b></td><td class="num"><b>{{ money($t->expenses + $t->damages) }}</b></td></tr>
            <tr class="total"><td>Net profit</td><td class="num" style="color:{{ $t->net < 0 ? 'var(--red-600)' : 'var(--blue-600)' }}">{{ money($t->net) }}</td></tr>
            </tbody>
        </table>
    </div>
    <div class="card">
        <div class="card-pad" style="padding-bottom:0"><h3 style="margin:0 0 10px">Daily profit</h3></div>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Date</th><th class="num">Bills</th><th class="num">Net sales</th><th class="num">Cost</th><th class="num">Gross</th><th class="num">Exp. + dmg</th><th class="num">Net profit</th></tr></thead>
                <tbody>
                @forelse ($daily as $d)
                    <tr>
                        <td><a href="{{ route('reports.bills', ['from' => $d->d, 'to' => $d->d]) }}">{{ $d->d }}</a></td>
                        <td class="num">{{ $d->bills }}</td>
                        <td class="num">{{ money($d->revenue) }}</td>
                        <td class="num muted">{{ money($d->cost) }}</td>
                        <td class="num">{{ money($d->gross) }}</td>
                        <td class="num muted">{{ money($d->expenses + $d->damages) }}</td>
                        <td class="num"><b style="color:{{ $d->net < 0 ? 'var(--red-600)' : 'var(--green-600)' }}">{{ money($d->net) }}</b></td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="empty">No activity in this period.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
<p class="muted" style="font-size:12.5px">
    Sales are shown without {{ $settings['tax_label'] }}. Cost is the cost recorded on each bill @if ((float) $settings['cost_from_sell_pct'] > 0) (selling price − {{ qty($settings['cost_from_sell_pct'], 2) }}%)@endif.
    Expenses are the Business Expenses entries (cash, bank and card). Stock count adjustments are not included.
</p>
@endsection
