@extends('layouts.app')
@section('title', 'Supplier Invoices')

@section('content')
<div class="page-head">
    <h2>Supplier Invoices · {{ $currentBranch->name }}</h2>
    <div class="spacer"></div>
    <a class="btn" href="{{ route('reports.supplier-outstanding') }}"><i class="fa-solid fa-hourglass-half"></i> Supplier Outstanding</a>
</div>

<div class="tabs-row">
    @foreach (['unpaid' => 'Unpaid / part paid', 'overdue' => 'Overdue', 'paid' => 'Paid', 'all' => 'All'] as $k => $l)
        <a href="{{ request()->fullUrlWithQuery(['status' => $k, 'page' => null]) }}" class="{{ $status === $k ? 'on' : '' }}">{{ $l }}</a>
    @endforeach
</div>

<div class="stats">
    <div class="stat"><small>Invoices</small><b>{{ number_format($sum->n) }}</b></div>
    <div class="stat"><small>Invoice total</small><b>{{ money($sum->total) }}</b></div>
    <div class="stat"><small>Still owed · {{ $settings['currency'] }}</small><b style="color:var(--amber-600)">{{ money($sum->due) }}</b></div>
    <div class="stat"><small>Overdue</small><b style="color:var(--red-600)">{{ money($sum->overdue) }}</b></div>
</div>

<div class="card card-pad">
    <form class="filters" method="get">
        <input type="hidden" name="status" value="{{ $status }}">
        <input class="input" name="q" value="{{ request('q') }}" placeholder="GRN / invoice no">
        <select class="input" name="supplier">
            <option value="">All suppliers</option>
            @foreach ($suppliers as $s)<option value="{{ $s->id }}" @selected(request('supplier') == $s->id)>{{ $s->name }}</option>@endforeach
        </select>
        <button class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
    </form>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Invoice no</th><th>GRN</th><th>Supplier</th><th>Date</th><th>Due</th><th class="num">Total</th><th class="num">Paid</th><th class="num">Balance</th><th></th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                @php $late = $r->due > 0 && $r->due_date && $r->due_date < $today; @endphp
                <tr>
                    <td><b>{{ $r->invoice_no ?: '—' }}</b></td>
                    <td><a href="{{ route('purchases.show', $r->id) }}">{{ $r->ref_no }}</a></td>
                    <td><a href="{{ route('suppliers.show', $r->supplier_id) }}">{{ $r->supplier }}</a></td>
                    <td>{{ $r->purchase_date }}</td>
                    <td>{{ $r->due_date ?: '—' }}@if ($late) <span class="badge badge-red">{{ \Carbon\Carbon::parse($r->due_date)->diffInDays(now()->startOfDay()) }}d late</span>@endif</td>
                    <td class="num">{{ money($r->total) }}</td>
                    <td class="num">{{ money($r->settled) }}</td>
                    <td class="num">@if ($r->due > 0)<b style="color:var(--amber-600)">{{ money($r->due) }}</b>@else<span class="badge badge-green">Paid</span>@endif</td>
                    <td style="text-align:right">
                        @if ($r->due > 0)
                            <button class="btn btn-sm btn-success" data-edit="mPayInv" data-action="{{ route('suppliers.payment', $r->supplier_id) }}"
                                    data-json="{{ json_encode(['purchase_id' => $r->id, 'amount' => round($r->due, 2), 'inv' => ($r->invoice_no ?: $r->ref_no).' · '.$r->supplier]) }}"><i class="fa-solid fa-money-bill-transfer"></i> Pay</button>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="9" class="empty">No invoices.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $rows->links() }}
</div>

@include('suppliers._pay', ['id' => 'mPayInv', 'action' => '', 'amount' => '', 'invoice' => true])
@endsection
