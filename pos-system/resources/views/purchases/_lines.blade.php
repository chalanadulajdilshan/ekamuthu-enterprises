{{--
    Editable item lines shared by Purchase Order, GRN and Purchase Return forms.
    $mode    : 'po' | 'grn' | 'return'
    $initial : lines to start with (GRN from a PO, return from a GRN):
               [ product: {id, code, name, unit, units, cost_price, sell_price, last_cost}, unit_id, qty, unit_cost,
                 po_item_id?, ordered?, received? ]
    Field names: items[i][product_id|unit_id|qty|unit_cost|sell_price|purchase_order_item_id]
--}}
@php $initial = $initial ?? []; @endphp
<div class="card card-pad invoice-grn-lines" style="margin-bottom:16px">
    @if ($scannerImport ?? false)
        <h3 class="invoice-grn-heading"><i class="fa-solid fa-boxes-stacked" aria-hidden="true"></i> Received Items</h3>
    @endif
    <div class="field" style="position:relative;max-width:520px">
        <label class="lbl">Add item</label>
        <input class="input" id="pSearch" placeholder="Search name / code / scan barcode..." autocomplete="off">
    </div>
    <div class="table-wrap">
        <table class="table" id="linesTable">
            <thead><tr>
                <th>#</th><th>Item</th>
                @if ($mode === 'grn')<th class="num">Ordered / received</th>@endif
                <th style="width:150px">Unit</th>
                <th class="num" style="width:110px">Qty</th>
                <th class="num" style="width:130px">Cost / unit</th>
                @if ($mode === 'grn')<th class="num" style="width:130px">New selling price <small>(base)</small></th>@endif
                <th class="num">Line total</th><th></th>
            </tr></thead>
            <tbody id="lines"><tr id="noLines"><td colspan="9" class="empty">Search above to add items</td></tr></tbody>
        </table>
    </div>
    <p class="muted" style="font-size:12.5px;margin:8px 0 0">Buying in a bigger unit (Bundle, Box)? Pick it in <b>Unit</b> – stock is added in the item's base unit automatically.</p>
    @if ($scannerImport ?? false)
        <p class="muted invoice-grn-price-note">The New selling price placeholder shows the current Item Master price. Review handwritten price candidates against the source invoice.</p>
    @endif
</div>

@push('scripts')
<script>
(function () {
    const mode = @json($mode);
    const lines = document.getElementById('lines');
    let n = 0;

    // Base cost per base unit: last GRN cost if known, else the item's cost price.
    const baseCost = (p) => Number(p.last_cost ?? p.cost_price ?? 0);
    const factorOf = (tr) => Number(tr.querySelector('.u').selectedOptions[0]?.dataset.factor || 1);

    window.addLine = function (p, opt = {}) {
        if (!opt.po_item_id && !opt.no_merge) {
            const ex = [...lines.querySelectorAll('tr[data-pid]')].find((tr) => tr.dataset.pid == p.id && !tr.dataset.poi && tr.querySelector('.u').value === String(opt.unit_id ?? ''));
            if (ex) { const q = ex.querySelector('.q'); q.value = (+q.value || 0) + 1; calc(); q.select(); return; }
        }
        document.getElementById('noLines')?.remove();
        const i = n++;
        const tr = document.createElement('tr');
        tr.dataset.pid = p.id;
        tr.dataset.base = baseCost(p);
        if (opt.invoice_item_index !== undefined) tr.dataset.invoiceItemIndex = opt.invoice_item_index;
        if (opt.po_item_id) tr.dataset.poi = opt.po_item_id;
        const qty = opt.qty ?? 1;
        tr.innerHTML = `
            <td class="idx"></td>
            <td><b>${esc(p.code)}</b> ${esc(p.name)}<input type="hidden" name="items[${i}][product_id]" value="${p.id}">
                ${opt.po_item_id ? `<input type="hidden" name="items[${i}][purchase_order_item_id]" value="${opt.po_item_id}">` : ''}</td>
            ${mode === 'grn' ? `<td class="num muted">${opt.po_item_id ? `${+opt.ordered} / ${+opt.received}` : '—'}</td>` : ''}
            <td><select class="input u" name="items[${i}][unit_id]" ${opt.po_item_id ? 'data-locked="1"' : ''}>${unitOptions(p, opt.unit_id)}</select></td>
            <td><input class="input q num" type="number" step="0.001" min="0.001" name="items[${i}][qty]" value="${qty}" required></td>
            <td><input class="input c num" type="number" step="{{ $mode === 'grn' ? '0.0001' : '0.01' }}" min="0" name="items[${i}][unit_cost]" required></td>
            ${mode === 'grn' ? `<td><input class="input num" type="number" step="0.01" min="0" name="items[${i}][sell_price]" placeholder="${money(p.sell_price)}"></td>` : ''}
            <td class="num lt">0.00</td>
            <td><button type="button" class="del" title="Remove"><i class="fa-regular fa-trash-can"></i></button></td>`;
        lines.appendChild(tr);
        tr.querySelector('.c').value = Number(opt.unit_cost ?? (baseCost(p) * factorOf(tr))).toFixed(mode === 'grn' ? 4 : 2);
        if (opt.po_item_id) tr.querySelector('.u').style.pointerEvents = 'none';
        window.stackTables?.(lines.closest('table').parentElement);
        calc();
        if (!opt.silent) tr.querySelector('.q').select();
    };

    window.calcLines = calc;
    function calc() {
        let sub = 0;
        lines.querySelectorAll('tr[data-pid]').forEach((tr, i) => {
            tr.querySelector('.idx').textContent = i + 1;
            const qty = Number(tr.querySelector('.q').value);
            const cost = Number(tr.querySelector('.c').value);
            const lt = mode === 'grn' && Number.isSafeInteger(Math.round(qty * 1000)) && Number.isSafeInteger(Math.round(cost * 10000))
                ? Number((BigInt(Math.round(qty * 1000)) * BigInt(Math.round(cost * 10000)) + 50000n) / 100000n) / 100
                : qty * cost;
            tr.querySelector('.lt').textContent = money(lt);
            sub += lt;
        });
        document.dispatchEvent(new CustomEvent('lines:total', { detail: sub }));
    }

    productPicker(document.getElementById('pSearch'), @json(route('products.search')), (p) => addLine(p));
    lines.addEventListener('input', calc);
    lines.addEventListener('change', (e) => {
        if (!e.target.classList.contains('u')) return;
        const tr = e.target.closest('tr');
        tr.querySelector('.c').value = (+tr.dataset.base * factorOf(tr)).toFixed(2); // cost follows the unit
        calc();
    });
    lines.addEventListener('click', (e) => { if (e.target.closest('.del')) { e.target.closest('tr').remove(); calc(); } });
    lines.closest('form').addEventListener('submit', (e) => {
        if (!lines.querySelector('tr[data-pid]')) { e.preventDefault(); toast('Add at least one item', 'err'); }
    });

    @json($initial).forEach((l) => addLine(l.product, Object.assign({ silent: true }, l)));
})();
</script>
@endpush
