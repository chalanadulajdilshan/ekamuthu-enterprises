{{--
    Supplier payment modal. $id, $action, $amount; $invoices (optional list to pick from);
    $invoice = true when opened from an invoice row (data-edit fills purchase_id / amount / inv).
    Needs $banks.
--}}
<div class="modal-bg" id="{{ $id }}">
    <div class="modal">
        <form method="post" action="{{ $action }}">
            @csrf
            <div class="modal-head"><h3>Pay Supplier</h3><button type="button" class="x" data-close>&times;</button></div>
            <div class="modal-body">
                @if (! empty($invoice))
                    {{-- not type=hidden: the data-edit filler skips hidden inputs --}}
                    <input class="hidden" name="purchase_id">
                    <div class="field"><label class="lbl">Invoice</label><input class="input" name="inv" readonly tabindex="-1"></div>
                @elseif (! empty($invoices) && count($invoices))
                    <div class="field"><label class="lbl">Against invoice <small class="muted">(blank = oldest first)</small></label>
                        <select class="input" name="purchase_id">
                            <option value="">Oldest unpaid invoices first</option>
                            @foreach ($invoices as $inv)<option value="{{ $inv->id }}">{{ $inv->invoice_no ?: $inv->ref_no }} · {{ $inv->purchase_date->format('Y-m-d') }} · owed {{ money($inv->total - $inv->settled) }}</option>@endforeach
                        </select></div>
                @endif
                <div class="grid-2">
                    <div class="field"><label class="lbl">Amount *</label><input class="input" type="number" step="0.01" min="0.01" name="amount" value="{{ $amount }}" required></div>
                    <div class="field"><label class="lbl">Method *</label>
                        <select class="input pay-method" name="method">
                            <option value="cash">Cash</option><option value="bank">Bank transfer</option><option value="cheque">Cheque</option><option value="card">Card</option>
                        </select></div>
                </div>
                <div class="grid-2 pay-bank hidden">
                    <div class="field"><label class="lbl">Bank account</label>
                        <select class="input" name="bank_account_id">
                            <option value="">Default account</option>
                            @foreach ($banks as $b)<option value="{{ $b->id }}">{{ $b->label() }}</option>@endforeach
                        </select></div>
                    <div class="field"><label class="lbl">Cheque / ref no</label><input class="input" name="ref_no" maxlength="60"></div>
                </div>
                <div class="field"><label class="lbl">Note</label><input class="input" name="note" maxlength="200"></div>
            </div>
            <div class="modal-foot"><button type="button" class="btn" data-close>Cancel</button><button class="btn btn-success">Save Payment</button></div>
        </form>
    </div>
</div>
@once
@push('scripts')
<script>
    // Bank fields only for non-cash payments.
    document.addEventListener('change', (e) => {
        if (!e.target.classList.contains('pay-method')) return;
        e.target.closest('form').querySelector('.pay-bank').classList.toggle('hidden', e.target.value === 'cash');
    });
</script>
@endpush
@endonce
