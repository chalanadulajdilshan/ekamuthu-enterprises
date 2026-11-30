@extends('layouts.app')
@section('title', $title)

@php $partyField = strtolower($party); @endphp

@section('content')
<div class="page-head">
    <h2>{{ $title }} · {{ $currentBranch->name }}</h2>
    <div class="spacer"></div>
    <button class="btn btn-primary no-print" onclick="window.print()"><i class="fa-solid fa-print"></i> Print</button>
</div>

<div class="no-print">
@component('reports._range', ['range' => $range])
    <select class="input" name="method">
        <option value="">All methods</option>
        @foreach ($methods as $k => $l)<option value="{{ $k }}" @selected(request('method') === $k)>{{ $l }}</option>@endforeach
    </select>
@endcomponent
</div>
<p class="muted print-only">{{ $range[0] }} to {{ $range[1] }}</p>

<div class="stats">
    <div class="stat"><small>Total · {{ $settings['currency'] }}</small><b style="color:var(--blue-600)">{{ money($total) }}</b></div>
    @foreach ($byMethod as $m => $amt)
        <div class="stat"><small>{{ $methods[$m] ?? ucfirst($m) }}</small><b>{{ money($amt) }}</b></div>
    @endforeach
    @isset($outstanding)<div class="stat"><small>Still owed by all customers</small><b style="color:var(--amber-600)">{{ money($outstanding) }}</b></div>@endisset
</div>

<div class="card">
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Date</th><th>{{ $party }}</th><th>Type</th><th>Method</th><th>Ref</th><th>Invoice</th><th>Note</th><th>By</th><th class="num">Amount</th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr>
                    <td>{{ $r->d }}</td>
                    <td><a href="{{ route($partyRoute, $r->{$partyKey}) }}">{{ $r->{$partyField} }}</a></td>
                    <td class="muted">{{ $r->kind }}</td>
                    <td>{{ $methods[$r->method] ?? ucfirst($r->method) }}</td>
                    <td>{{ $r->ref_no }}</td>
                    <td>{{ $r->invoice }}</td>
                    <td class="muted">{{ $r->note }}</td>
                    <td class="muted">{{ $r->user_name }}</td>
                    <td class="num"><b>{{ money($r->amount) }}</b></td>
                </tr>
            @empty
                <tr><td colspan="9" class="empty">No payments in this period.</td></tr>
            @endforelse
            </tbody>
            <tfoot><tr><th colspan="8">Total</th><th class="num">{{ money($total) }}</th></tr></tfoot>
        </table>
    </div>
</div>
@endsection
