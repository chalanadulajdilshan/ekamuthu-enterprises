<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $ret->return_no }}</title>
    <style>
        @page { size: 80mm auto; margin: 3mm; }
        * { box-sizing: border-box; }
        body { font-family: "Courier New", ui-monospace, monospace; font-size: 12px; color: #000; width: 74mm; margin: 0 auto; padding: 6px 0; }
        h1 { font-size: 17px; margin: 0; text-align: center; }
        .c { text-align: center; }
        .r { text-align: right; }
        hr { border: 0; border-top: 1px dashed #000; margin: 6px 0; }
        table { width: 100%; border-collapse: collapse; }
        td { padding: 1px 0; vertical-align: top; }
        .title { border: 2px solid #000; text-align: center; font-weight: bold; font-size: 16px; margin: 6px 0; padding: 2px; }
        .grand td { font-size: 16px; font-weight: bold; padding-top: 4px; }
        .ok { font-family: sans-serif; background: #e8f7ee; border: 1px solid #9bd3ae; padding: 8px; margin-bottom: 10px; font-size: 13px; }
        .toolbar { text-align: center; margin: 14px 0; font-family: sans-serif; display: flex; gap: 8px; justify-content: center; flex-wrap: wrap; }
        .toolbar a, .toolbar button { padding: 8px 14px; font-size: 14px; cursor: pointer; border: 1px solid #999; background: #fff; color: #000; text-decoration: none; border-radius: 4px; }
        @media print { .toolbar, .ok { display: none; } }
    </style>
</head>
<body>
    @if (session('ok'))<div class="ok">{{ session('ok') }}</div>@endif
    <h1>{{ $settings['store_name'] }}</h1>
    <div class="c">{{ $ret->branch->name }}</div>
    @if ($settings['store_phone'])<div class="c">Tel: {{ $settings['store_phone'] }}</div>@endif
    <div class="title">SALES RETURN</div>
    <table>
        <tr><td>Return No</td><td class="r"><b>{{ $ret->return_no }}</b></td></tr>
        <tr><td>Date</td><td class="r">{{ $ret->created_at->format('Y-m-d h:i A') }}</td></tr>
        <tr><td>Bill No</td><td class="r">{{ $ret->sale->bill_no }}</td></tr>
        <tr><td>Bill date</td><td class="r">{{ $ret->sale->created_at->format('Y-m-d') }}</td></tr>
        <tr><td>By</td><td class="r">{{ $ret->user->name }}</td></tr>
        <tr><td>Customer</td><td class="r">{{ $ret->customer->name ?? 'Walk-in Customer' }}</td></tr>
    </table>
    <hr>
    <table>
        @foreach ($ret->items as $i => $it)
            <tr><td colspan="2">{{ $i + 1 }}. {{ $it->name }}</td></tr>
            <tr><td>&nbsp;&nbsp;{{ qty($it->qty, 3) }}{{ $it->unit && $it->unit !== 'pcs' ? ' '.$it->unit : '' }} x {{ number_format($it->unit_price, 2) }}</td><td class="r">{{ number_format($it->line_total, 2) }}</td></tr>
        @endforeach
    </table>
    <hr>
    <table>
        <tr><td>Items value</td><td class="r">{{ number_format($ret->subtotal, 2) }}</td></tr>
        @if (abs($ret->total - $ret->subtotal) >= 0.01)
            <tr><td>Bill discount / tax</td><td class="r">{{ number_format($ret->total - $ret->subtotal, 2) }}</td></tr>
        @endif
        <tr class="grand"><td>REFUND {{ $settings['currency'] }}</td><td class="r">{{ number_format($ret->total, 2) }}</td></tr>
        <tr><td>Refunded as</td><td class="r">{{ $ret->refund_method === 'cash' ? 'Cash' : 'Customer account' }}</td></tr>
    </table>
    @if ($ret->reason)<hr><div>Reason: {{ $ret->reason }}</div>@endif
    <hr>
    <div style="margin-top:24px">Customer signature: ..................</div>
    <div class="c" style="font-size:10px;margin-top:8px">Powered by Source Code</div>

    <div class="toolbar">
        <button onclick="window.print()">Print</button>
        <a href="{{ route('returns.create') }}">New return</a>
        <a href="{{ route('pos') }}">Back to POS</a>
    </div>
    @if ($print)
        <script>window.addEventListener('load', () => setTimeout(() => window.print(), 50));</script>
    @endif
</body>
</html>
