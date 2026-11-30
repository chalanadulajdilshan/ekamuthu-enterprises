{{-- Note / coin count helper: fills the total box ($name). Optional $expected shows over / short live. --}}
<table class="table count-table" data-no-stack style="margin-bottom:10px">
    <thead><tr><th>Note / coin</th><th class="num" style="width:110px">Count</th><th class="num">Amount</th></tr></thead>
    <tbody>
    @foreach ($notes as $n)
        <tr><td>{{ number_format($n) }}</td><td><input class="input num cnt" type="number" min="0" step="1" data-v="{{ $n }}" style="margin:0;padding:5px 8px"></td><td class="num amt"></td></tr>
    @endforeach
    </tbody>
</table>
<div class="field">
    <label class="lbl">Total cash {{ $name === 'counted' ? 'counted' : 'in drawer' }} *</label>
    <input class="input count-total" type="number" step="0.01" min="0" name="{{ $name }}" required style="font-size:20px;font-weight:700" placeholder="0.00">
    @isset($expected)<div class="count-diff muted" data-expected="{{ $expected }}" style="margin-top:6px"></div>@endisset
</div>
@once
@push('scripts')
<script>
    document.querySelectorAll('.count-table').forEach((t) => {
        const form = t.closest('form');
        const total = form.querySelector('.count-total');
        const diff = form.querySelector('.count-diff');
        const showDiff = () => {
            if (!diff) return;
            const d = Math.round(((+total.value || 0) - (+diff.dataset.expected)) * 100) / 100;
            diff.innerHTML = total.value === '' ? '' : (d === 0 ? '<b style="color:var(--green-600)">Balanced</b>'
                : `<b style="color:${d > 0 ? 'var(--blue-600)' : 'var(--red-600)'}">${d > 0 ? 'Over' : 'Short'} ${money(Math.abs(d))}</b>`);
        };
        t.addEventListener('input', () => {
            let sum = 0;
            t.querySelectorAll('.cnt').forEach((i) => { const a = (+i.value || 0) * +i.dataset.v; sum += a; i.closest('tr').querySelector('.amt').textContent = a ? money(a) : ''; });
            total.value = sum.toFixed(2);
            showDiff();
        });
        total.addEventListener('input', showDiff);
    });
</script>
@endpush
@endonce
