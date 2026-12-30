import { reconcileGrnImport } from './invoice-grn.js';

const form = document.getElementById('grnForm');
if (form) {
    let subtotal = 0;
    let importedInvoice = null;
    let submitting = false;
    const discount = document.getElementById('disc');
    const paymentMethod = document.getElementById('payMethod');
    const paid = document.getElementById('paid');
    const bankWrap = document.getElementById('bankWrap');
    const bankAccount = bankWrap.querySelector('select');
    const submitButton = document.getElementById('grnSubmit');
    const submitLabel = document.getElementById('grnSubmitLabel');
    const notice = document.getElementById('invoiceImportNotice');
    const verifyPayment = document.getElementById('invoiceVerifyPayment');
    const paymentVerified = document.getElementById('invoicePaymentVerified');
    const storageKey = 'pos.invoiceScan.v2';

    const drawTotals = () => {
        document.getElementById('sub').textContent = money(subtotal);
        document.getElementById('tot').textContent = money(Math.max(subtotal - (Number(discount.value) || 0), 0));
    };
    document.addEventListener('lines:total', (event) => {
        subtotal = event.detail;
        drawTotals();
    });
    discount.addEventListener('input', drawTotals);

    const syncPaymentFields = () => {
        const isCredit = paymentMethod.value === 'credit';
        const usesBank = ['bank', 'cheque', 'card'].includes(paymentMethod.value);
        paid.readOnly = isCredit;
        if (isCredit) paid.value = '0';
        bankWrap.classList.toggle('hidden', !usesBank);
        bankAccount.disabled = !usesBank;
    };
    syncPaymentFields();
    calcLines();

    const numberOrNull = (value) => {
        if (value === null || value === undefined || String(value).trim() === '') return null;
        const number = Number(value);
        return Number.isFinite(number) ? number : null;
    };

    const displayValue = (value) => value === null || value === undefined || value === '' ? 'not provided' : String(value);

    const updateNotice = (result, payload) => {
        const invoice = payload.invoice || {};
        const totals = invoice.totals || {};
        const notes = [
            `Invoice total: ${displayValue(invoice.currency)} ${displayValue(totals.grandTotal)}.`,
            `Existing GRN total: ${displayValue(invoice.currency)} ${displayValue(result.grnTotal)}.`,
            `Difference (invoice minus GRN): ${displayValue(invoice.currency)} ${displayValue(result.difference)}.`,
        ];
        if (numberOrNull(totals.tax) > 0) notes.push(`Tax ${totals.tax} is not represented in the existing GRN schema.`);
        if (numberOrNull(totals.additionalCharges) > 0) notes.push(`Additional charges ${totals.additionalCharges} are not represented in the existing GRN schema.`);
        if (invoice.supplierCode || invoice.supplierPhone || invoice.supplierEmail || invoice.supplierAddress) {
            notes.push(`Extracted supplier details for reference only: ${[
                invoice.supplierCode && `code ${invoice.supplierCode}`,
                invoice.supplierPhone && `phone ${invoice.supplierPhone}`,
                invoice.supplierEmail && `email ${invoice.supplierEmail}`,
                invoice.supplierAddress && `address ${invoice.supplierAddress}`,
            ].filter(Boolean).join(', ')}.`);
        }
        if (payload.customerReference) notes.push(`Customer / bill-to data is reference only: ${payload.customerReference}.`);
        if (invoice.paymentTerms) notes.push(`Printed payment terms (reference): ${invoice.paymentTerms}.`);
        if (invoice.requiresPaymentVerification) {
            if (invoice.paymentSuggestion) notes.push(`Invoice payment suggestion: ${invoice.paymentSuggestion}.`);
            if (invoice.creditDays !== null && invoice.creditDays !== undefined) notes.push(`Printed credit period: ${invoice.creditDays} days.`);
            if (invoice.manualPayment) notes.push('Review the payment transferred from the scanner before confirming.');
            if (!paymentVerified.checked || !paymentMethod.value) notes.push('Choose and verify the payment method and amount before saving.');
        } else if (totals.amountPaid !== null && totals.amountPaid !== undefined && String(totals.amountPaid).trim() !== '') {
            notes.push(`Amount paid ${totals.amountPaid} was placed in the existing “Paid now” field; confirm it is appropriate to record with this GRN.`);
        }
        if (totals.outstandingBalance !== null && totals.outstandingBalance !== undefined && String(totals.outstandingBalance).trim() !== '') {
            notes.push(`Invoice-reported outstanding balance: ${totals.outstandingBalance}; the POS will derive the balance from the GRN total and “Paid now”.`);
        }
        if (invoice.referenceNumber) notes.push(`Supplier reference: ${invoice.referenceNumber}.`);
        if (invoice.deliveryNoteNumber) notes.push(`Delivery note reference: ${invoice.deliveryNoteNumber}.`);
        if (invoice.purchaseOrderNumber && !payload.purchaseOrderId) notes.push(`Invoice PO reference ${invoice.purchaseOrderNumber} did not match a selected open POS purchase order.`);

        const sourceSummary = document.getElementById('invoiceGrnSourceSummary');
        if (sourceSummary) {
            document.getElementById('invoiceGrnItemCount').textContent = payload.items.length;
            document.getElementById('invoiceGrnPrintedTotal').textContent = `${displayValue(invoice.currency)} ${displayValue(totals.grandTotal)}`;
            document.getElementById('invoiceGrnTerms').textContent = invoice.paymentTerms || invoice.paymentSuggestion || 'Not identified';
            sourceSummary.classList.remove('hidden');
        }
        notice.classList.toggle('alert-ok', result.status === 'matched');
        notice.classList.toggle('alert-err', result.status !== 'matched');
        const title = document.createElement('strong');
        title.textContent = result.status === 'matched' ? 'Invoice totals match' : 'Invoice requires review';
        const summary = document.createElement('div');
        summary.textContent = notes.slice(0, 3).join('  |  ');
        const blockers = document.createElement('div');
        blockers.textContent = result.warnings.map((warning) => `Blocked: ${warning}`).join('\n');
        blockers.hidden = !result.warnings.length;
        const details = document.createElement('details');
        details.open = notice.querySelector('details')?.open ?? false;
        const heading = document.createElement('summary');
        heading.textContent = 'Validation and invoice references';
        const content = document.createElement('div');
        content.textContent = notes.slice(3).join('\n');
        details.append(heading, content);
        notice.replaceChildren(title, summary, blockers, details);
        notice.classList.remove('hidden');
        const needsPaymentReview = invoice.requiresPaymentVerification && (!paymentVerified.checked || !paymentMethod.value);
        submitButton.disabled = result.status !== 'matched' || needsPaymentReview;
        submitLabel.textContent = result.status === 'matched'
            ? needsPaymentReview ? 'Verify payment to continue' : 'Confirm and Create GRN'
            : 'Resolve reconciliation to continue';
    };

    const refreshImportedReconciliation = () => {
        if (!importedInvoice) return;
        const grnLines = [...document.querySelectorAll('#lines tr[data-pid]')].map((row) => ({
            invoiceItemIndex: row.dataset.invoiceItemIndex === undefined ? undefined : Number(row.dataset.invoiceItemIndex),
            productId: Number(row.dataset.pid),
            quantity: numberOrNull(row.querySelector('.q')?.value),
            unitPrice: numberOrNull(row.querySelector('.c')?.value),
            unitId: row.querySelector('.u')?.value || '',
        }));
        const supplierId = form.querySelector('[name="supplier_id"]')?.value || '';
        const result = reconcileGrnImport({
            posCurrency: form.dataset.posCurrency || '',
            selectedSupplierId: supplierId,
            duplicateInvoice: importedInvoice.duplicateInvoice,
            invoice: {
                ...importedInvoice.invoice,
                totals: importedInvoice.invoice.grnTotals || importedInvoice.invoice.totals,
            },
            items: (importedInvoice.items || []).map((item) => ({
                productId: item.productId,
                unitId: item.unitId,
                quantity: item.quantity,
                unitPrice: item.unitPrice,
                unitResolved: item.unitResolved,
                discount: item.discount,
                tax: item.tax,
                lineTotal: item.lineTotal,
            })),
            grnLines,
            grnDiscount: discount.value,
            grnPaid: paid.value,
            paymentMethod: paymentMethod.value,
            requireManualPayment: Boolean(importedInvoice.invoice.requiresPaymentVerification),
        });
        updateNotice(result, importedInvoice);
        return result;
    };

    const transferToken = document.getElementById('invoiceScanTransferRequested')?.value;
    if (transferToken) {
        let payload = null;
        try {
            payload = JSON.parse(sessionStorage.getItem(storageKey) || 'null');
        } catch (error) {
            notice.textContent = `The saved invoice review could not be read: ${error.message}`;
            notice.classList.remove('hidden');
        }
        const currentPo = form.querySelector('[name="purchase_order_id"]')?.value || '';
        if (!payload || payload.version !== 2 || payload.transferToken !== transferToken
            || Date.now() - payload.createdAt > 30 * 60 * 1000) {
            notice.textContent = 'The invoice transfer is missing or expired. Return to Purchases and scan the invoice again. No GRN has been created.';
            notice.classList.remove('hidden');
            submitButton.disabled = true;
        } else if (String(payload.purchaseOrderId || '') !== String(currentPo)) {
            notice.textContent = 'The selected purchase order does not match the reviewed invoice transfer. Return to invoice review and choose the correct PO.';
            notice.classList.remove('hidden');
            submitButton.disabled = true;
        } else if (!Array.isArray(payload.items) || !payload.items.length
            || payload.items.some((item) => !item.product?.id || !item.productId || !item.unitResolved)) {
            notice.textContent = 'Every invoice line must have an existing Item Master product and a resolved POS unit. No line was omitted; return to invoice review to resolve all items.';
            notice.classList.remove('hidden');
            submitButton.disabled = true;
        } else {
            const supplierInput = form.querySelector('[name="supplier_id"]');
            if (supplierInput?.type === 'hidden' && String(supplierInput.value) !== String(payload.supplierId)) {
                notice.textContent = 'The selected PO belongs to a different supplier than the reviewed invoice. No GRN has been created.';
                notice.classList.remove('hidden');
                submitButton.disabled = true;
            } else {
                if (supplierInput && supplierInput.type !== 'hidden') supplierInput.value = String(payload.supplierId || '');
                const invoice = payload.invoice || {};
                const grnTotals = invoice.grnTotals || invoice.totals || {};
                if (invoice.invoiceNumber) form.querySelector('[name="invoice_no"]').value = invoice.invoiceNumber;
                if (invoice.invoiceDate) form.querySelector('[name="purchase_date"]').value = invoice.invoiceDate;
                if (invoice.dueDate) form.querySelector('[name="due_date"]').value = invoice.dueDate;
                if (grnTotals.discount !== undefined && grnTotals.discount !== '') discount.value = grnTotals.discount;
                if (invoice.requiresPaymentVerification) {
                    paymentMethod.prepend(new Option('Select verified payment method', '', true, true));
                    paymentMethod.value = invoice.manualPayment?.method || '';
                    paid.value = invoice.manualPayment?.paid ?? '';
                    syncPaymentFields();
                    verifyPayment.classList.remove('hidden');
                    paymentVerified.checked = false;
                    paymentVerified.addEventListener('change', refreshImportedReconciliation);
                }

                const note = form.querySelector('[name="note"]');
                const references = [
                    invoice.manualPayment?.reference && `Payment reference: ${invoice.manualPayment.reference}`,
                    invoice.referenceNumber && `Supplier reference: ${invoice.referenceNumber}`,
                    invoice.deliveryNoteNumber && `Delivery note: ${invoice.deliveryNoteNumber}`,
                    invoice.purchaseOrderNumber && !payload.purchaseOrderId && `Invoice PO reference: ${invoice.purchaseOrderNumber}`,
                ].filter(Boolean);
                if (references.length) {
                    const text = [note.value.trim(), ...references].filter(Boolean).join(' | ');
                    note.value = Array.from(text).slice(0, note.maxLength).join('');
                }

                const existingRows = [...document.querySelectorAll('#lines tr[data-pid]')];
                existingRows.forEach((row) => row.remove());
                payload.items.forEach((line, index) => {
                    const product = line.product;
                    const unit = product.units?.find((option) => String(option.id) === String(line.unitId || ''));
                    const poItem = product.po_item;
                    window.addLine(product, {
                        unit_id: unit?.id || '',
                        qty: line.quantity,
                        unit_cost: line.unitPrice,
                        po_item_id: currentPo && poItem ? poItem.id : null,
                        ordered: poItem?.qty,
                        received: poItem?.received_qty,
                        invoice_item_index: index,
                        no_merge: true,
                        silent: true,
                    });
                });
                calcLines();
                importedInvoice = payload;
                refreshImportedReconciliation();

                const lines = document.getElementById('lines');
                lines.addEventListener('input', refreshImportedReconciliation);
                lines.addEventListener('change', refreshImportedReconciliation);
                lines.addEventListener('click', (event) => {
                    if (event.target.closest('.del')) setTimeout(refreshImportedReconciliation, 0);
                });
                document.getElementById('disc').addEventListener('input', refreshImportedReconciliation);
                form.querySelector('[name="supplier_id"]')?.addEventListener('change', refreshImportedReconciliation);
                paid.addEventListener('input', () => {
                    if (paymentVerified) paymentVerified.checked = false;
                    refreshImportedReconciliation();
                });
            }
        }
    }

    paymentMethod.addEventListener('change', () => {
        syncPaymentFields();
        if (paymentVerified) paymentVerified.checked = false;
        refreshImportedReconciliation();
    });

    let confirmedSubmit = false;
    form.addEventListener('submit', (event) => {
        if (event.defaultPrevented) return;
        if (submitting) {
            event.preventDefault();
            return;
        }
        if (importedInvoice) {
            const { invoiceNumber, invoiceDate } = importedInvoice.invoice;
            if (form.elements.invoice_no.value.trim() !== invoiceNumber || form.elements.purchase_date.value !== invoiceDate) {
                event.preventDefault();
                notice.textContent = 'The invoice number or date changed. Use Back to Review to correct it and transfer again.';
                notice.classList.remove('hidden');
                notice.scrollIntoView({ behavior: 'smooth', block: 'center' });
                return;
            }
            const result = refreshImportedReconciliation();
            if (result?.status !== 'matched'
                || (importedInvoice.invoice.requiresPaymentVerification && (!paymentVerified.checked || !paymentMethod.value))) {
                event.preventDefault();
                notice.scrollIntoView({ behavior: 'smooth', block: 'center' });
                return;
            }
            if (!confirmedSubmit && !window.confirm('Create this GRN using the reviewed invoice details? Saving will update stock and supplier balances through the normal POS workflow.')) {
                event.preventDefault();
                return;
            }
            confirmedSubmit = true;
        }
        submitting = true;
        submitButton.disabled = true;
        submitLabel.textContent = 'Saving GRN…';
    });
}
