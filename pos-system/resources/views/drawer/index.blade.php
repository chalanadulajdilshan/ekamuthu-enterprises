@extends('layouts.app')
@section('title', 'Cash Drawer')

@section('content')
<div class="page-head"><h2>Cash Drawer · {{ auth()->user()->name }} · {{ $currentBranch->name }}</h2></div>

@if (! $open)
    <div class="card card-pad" style="max-width:560px;margin-bottom:16px">
        <h3 style="margin-top:0"><i class="fa-solid fa-lock-open"></i> Open drawer</h3>
        <p class="muted" style="margin-top:0">Count the cash already in the drawer (the float for change) before the first sale.</p>
        <form method="post" action="{{ route('drawer.open') }}">
            @csrf
            @include('drawer._count', ['name' => 'opening_float', 'notes' => $notes])
            <button class="btn btn-success" style="width:100%;height:44px"><i class="fa-solid fa-cash-register"></i> Open Drawer</button>
        </form>
    </div>
@else
    <div class="grid-2" style="gap:16px;align-items:start;margin-bottom:16px">
        <div class="card">
            <div class="card-pad" style="padding-bottom:0">
                <h3 style="margin:0">Drawer open since {{ $open->opened_at->format('d M h:i A') }}</h3>
                <p class="muted" style="margin:4px 0 10px">{{ $summary['bills'] }} bill(s) · card {{ money($summary['card']) }} · bank {{ money($summary['bank']) }} (not in the drawer)</p>
            </div>
            <table class="table">
                <tbody>
                @foreach ($summary['lines'] as $l)
                    @if ($l['amount'] != 0 || $loop->first)
                        <tr><td>{{ $l['label'] }}</td><td class="num" style="color:{{ $l['amount'] < 0 ? 'var(--red-600)' : 'inherit' }}">{{ money($l['amount']) }}</td></tr>
                    @endif
                @endforeach
                </tbody>
                <tfoot><tr><th>Expected cash in drawer</th><th class="num" style="font-size:18px">{{ $settings['currency'] }} {{ money($summary['expected']) }}</th></tr></tfoot>
            </table>
        </div>
        <div class="card card-pad">
            <h3 style="margin-top:0"><i class="fa-solid fa-lock"></i> Close drawer</h3>
            <form method="post" action="{{ route('drawer.close', $open) }}" data-confirm="Close the drawer with this count?">
                @csrf
                @include('drawer._count', ['name' => 'counted', 'notes' => $notes, 'expected' => $summary['expected']])
                <div class="field"><input class="input" name="note" maxlength="200" placeholder="Note (optional)"></div>
                <button class="btn btn-danger" style="width:100%;height:44px"><i class="fa-solid fa-lock"></i> Close Drawer</button>
            </form>
        </div>
    </div>
@endif

@if ($othersOpen->count())
    <div class="alert alert-ok" style="background:var(--amber-50);color:var(--amber-600)"><i class="fa-solid fa-circle-info"></i>
        Still open: @foreach ($othersOpen as $o){{ $o->user->name }} (since {{ $o->opened_at->format('d M h:i A') }})@if (! $loop->last), @endif @endforeach
    </div>
@endif

<div class="card">
    <div class="card-pad" style="padding-bottom:0"><h3 style="margin:0 0 10px">Drawer history</h3></div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Cashier</th><th>Opened</th><th>Closed</th><th class="num">Float</th><th class="num">Expected</th><th class="num">Counted</th><th class="num">Over / short</th><th></th></tr></thead>
            <tbody>
            @forelse ($history as $h)
                <tr>
                    <td>{{ $h->user->name }}</td>
                    <td>{{ $h->opened_at->format('Y-m-d h:i A') }}</td>
                    <td>{{ $h->closed_at?->format('Y-m-d h:i A') ?? '' }}@if ($h->status === 'open')<span class="badge badge-green">Open</span>@endif</td>
                    <td class="num">{{ money($h->opening_float) }}</td>
                    <td class="num">{{ $h->expected !== null ? money($h->expected) : '' }}</td>
                    <td class="num">{{ $h->counted !== null ? money($h->counted) : '' }}</td>
                    <td class="num">@if ($h->difference !== null)<span class="badge {{ $h->difference == 0 ? 'badge-green' : ($h->difference > 0 ? 'badge-blue' : 'badge-red') }}">{{ $h->difference > 0 ? '+' : '' }}{{ money($h->difference) }}</span>@endif</td>
                    <td>
                        @if ($h->status === 'open' && auth()->user()->isAdmin() && $h->user_id !== auth()->id())
                            <button class="btn btn-sm" data-edit="mCloseOther" data-action="{{ route('drawer.close', $h) }}" data-json="{{ json_encode(['who' => $h->user->name]) }}">Close</button>
                        @elseif ($h->summary)
                            <details><summary class="muted" style="cursor:pointer">Details</summary>
                                @foreach ($h->summary as $l)@if ($l['amount'] != 0)<div style="display:flex;gap:10px;justify-content:space-between;font-size:12.5px"><span>{{ $l['label'] }}</span><span>{{ money($l['amount']) }}</span></div>@endif @endforeach
                                @if ($h->note)<div class="muted" style="font-size:12.5px">{{ $h->note }}</div>@endif
                            </details>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="empty">No drawer sessions yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $history->links() }}
</div>

@if (auth()->user()->isAdmin())
<div class="modal-bg" id="mCloseOther">
    <div class="modal">
        <form method="post" action="">
            @csrf
            <div class="modal-head"><h3>Close another cashier's drawer</h3><button type="button" class="x" data-close>&times;</button></div>
            <div class="modal-body">
                <div class="field"><label class="lbl">Cashier</label><input class="input" name="who" readonly></div>
                <div class="field"><label class="lbl">Counted cash *</label><input class="input" type="number" step="0.01" min="0" name="counted" required></div>
                <div class="field"><input class="input" name="note" maxlength="200" placeholder="Note"></div>
            </div>
            <div class="modal-foot"><button type="button" class="btn" data-close>Cancel</button><button class="btn btn-danger">Close Drawer</button></div>
        </form>
    </div>
</div>
@endif
@endsection
