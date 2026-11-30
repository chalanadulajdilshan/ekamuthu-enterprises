@extends('layouts.app')
@section('title', 'Supplier Outstanding')

@section('content')
<div class="page-head">
    <h2>Supplier Outstanding</h2>
    <div class="spacer"></div>
    <a class="btn no-print" href="{{ route('purchases.invoices') }}"><i class="fa-solid fa-file-invoice"></i> Invoices</a>
    <button class="btn btn-primary no-print" onclick="window.print()"><i class="fa-solid fa-print"></i> Print</button>
</div>

<form class="filters no-print" method="get">
    <input class="input" name="q" value="{{ request('q') }}" placeholder="Supplier name...">
    <button class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
</form>
<p class="muted print-only">As at {{ now()->format('d M Y') }}</p>

<div class="stats">
    <div class="stat"><small>Total we owe · {{ $settings['currency'] }}</small><b style="color:var(--amber-600)">{{ money($totals['balance']) }}</b></div>
    <div class="stat"><small>Overdue</small><b style="color:var(--red-600)">{{ money($totals['d30'] + $totals['d60'] + $totals['d90'] + $totals['d90p']) }}</b></div>
    <div class="stat"><small>Over 90 days</small><b style="color:var(--red-600)">{{ money($totals['d90p']) }}</b></div>
</div>

<div class="card">
    <div class="table-wrap">
        <table class="table">
            <thead><tr>
                <th>Supplier</th><th>Oldest unpaid</th>
                @foreach ($buckets as $label)<th class="num">{{ $label }}</th>@endforeach
                <th class="num" title="Advances / opening balances not tied to an invoice">Other</th>
                <th class="num">Balance</th>
            </tr></thead>
            <tbody>
            @forelse ($suppliers as $s)
                <tr>
                    <td><a href="{{ route('suppliers.show', $s->id) }}"><b>{{ $s->name }}</b></a><br><small class="muted">{{ $s->phone }}</small></td>
                    <td>{{ $s->oldest ?: '—' }}</td>
                    @foreach ($buckets as $k => $label)
                        <td class="num" style="{{ $s->aging[$k] > 0 && $k !== 'current' ? 'color:var(--red-600)' : '' }}">{{ $s->aging[$k] > 0 ? money($s->aging[$k]) : '' }}</td>
                    @endforeach
                    <td class="num muted">{{ $s->other != 0 ? money($s->other) : '' }}</td>
                    <td class="num"><b>{{ money($s->balance) }}</b></td>
                </tr>
            @empty
                <tr><td colspan="9" class="empty">Nothing owed to suppliers.</td></tr>
            @endforelse
            </tbody>
            <tfoot><tr>
                <th colspan="2">Total</th>
                @foreach ($buckets as $k => $label)<th class="num">{{ money($totals[$k]) }}</th>@endforeach
                <th class="num">{{ money($totals['other']) }}</th>
                <th class="num">{{ money($totals['balance']) }}</th>
            </tr></tfoot>
        </table>
    </div>
</div>
<p class="muted" style="font-size:12.5px">Days are counted from each invoice's due date (or its GRN date when there is none). A negative balance means the supplier owes us (advance or return credit).</p>
@endsection
