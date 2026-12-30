function amountCents(value) {
    if (value === null || value === undefined || String(value).trim() === '') return null;
    const parts = String(value).trim().match(/^\+?(\d+)(?:\.(\d+))?$/);
    if (!parts) return null;
    const fraction = (parts[2] || '').padEnd(3, '0');
    const cents = Number(parts[1]) * 100 + Number(fraction.slice(0, 2)) + Number(fraction[2] >= '5');
    return Number.isSafeInteger(cents) ? cents : null;
}

function formatCents(cents) {
    return (cents / 100).toFixed(2);
}

export function invoiceQuantityMilli(value) {
    const quantity = Number(value);
    const milli = Math.round(quantity * 1000);
    return Number.isFinite(quantity) && milli > 0 ? milli : null;
}

export function grnTotalsForLineDiscountedInvoice({ items, totals, discountScope, financialAudit }) {
    if (!Array.isArray(items) || !items.length || discountScope !== 'lines'
        || !financialAudit || !Array.isArray(financialAudit.issues)
        || financialAudit.issues.length || financialAudit.printedLineDifference !== '0.00'
        || financialAudit.expectedNetGrandDifference !== '0.00'
        || amountCents(financialAudit.expectedNetSubtotal) === null) {
        return null;
    }

    const headerDiscount = amountCents(totals?.discount);
    const lineDiscountSummary = amountCents(totals?.lineDiscountSummary);
    const hasHeaderDiscount = totals?.discount !== null && totals?.discount !== undefined
        && String(totals.discount).trim() !== '';
    const headerDiscountIsLineSummary = headerDiscount !== null && headerDiscount > 0
        && headerDiscount === lineDiscountSummary;
    const discountScopeIsResolved = !hasHeaderDiscount || headerDiscount === 0 || headerDiscountIsLineSummary;
    const discountsAreEmbedded = items.some((item) => item.discountIncludedInUnitPrice)
        && items.every((item) => !Number(item.sourceDiscount) || item.discountIncludedInUnitPrice);

    if (!discountScopeIsResolved || !discountsAreEmbedded || Number(totals?.tax)
        || Number(totals?.additionalCharges) || Number(totals?.rounding)) {
        return null;
    }

    return {
        ...totals,
        subtotal: financialAudit.expectedNetSubtotal,
        discount: '0.00',
    };
}

function purchaseLineCents(line) {
    const quantityMilli = invoiceQuantityMilli(line.quantity);
    if (line.unitPrice == null || String(line.unitPrice).trim() === '') return null;
    const unitPrice = Number(line.unitPrice);
    if (quantityMilli === null || !Number.isFinite(unitPrice) || unitPrice < 0) return null;

    const rate = Math.round(unitPrice * 10000);
    if (!Number.isSafeInteger(rate) || !Number.isSafeInteger(quantityMilli) || rate / 10000 !== unitPrice) return null;
    return Number((BigInt(quantityMilli) * BigInt(rate) + 50000n) / 100000n);
}

export function calculateManualPaymentBalance({ method, amount, invoiceTotal }) {
    const warnings = [];
    const supportedMethods = new Set(['cash', 'bank', 'cheque', 'card', 'credit']);
    const total = amountCents(invoiceTotal);
    const paid = method === 'credit' ? 0
        : /^\d+(?:\.\d{1,2})?$/.test(String(amount).trim()) ? amountCents(amount) : null;

    if (!supportedMethods.has(method)) warnings.push('Choose a payment method supported by the POS.');
    if (total === null) warnings.push('The current invoice total is missing or invalid.');
    if (method !== 'credit' && paid === null) warnings.push('Enter the manually verified amount paid.');
    if (paid !== null && total !== null && paid > total) {
        warnings.push('Amount paid exceeds the current invoice total.');
    }

    return {
        valid: warnings.length === 0,
        paid: paid === null ? null : formatCents(paid),
        outstanding: paid === null || total === null || paid > total
            ? null : formatCents(total - paid),
        warnings,
    };
}

export function reconcileGrnImport({
    posCurrency,
    selectedSupplierId,
    duplicateInvoice,
    invoice,
    items = [],
    grnLines = [],
    grnDiscount,
    grnPaid,
    paymentMethod,
    requireManualPayment = false,
}) {
    const warnings = [];
    const totals = invoice?.totals || {};
    const invoiceSubtotal = amountCents(totals.subtotal);
    const invoiceDiscount = amountCents(totals.discount);
    const invoiceTax = amountCents(totals.tax);
    const additionalCharges = amountCents(totals.additionalCharges);
    const invoiceTotal = amountCents(totals.grandTotal);
    const paid = amountCents(grnPaid);
    const appliedDiscount = amountCents(grnDiscount);
    const lineCents = grnLines.map(purchaseLineCents);
    const grnSubtotal = lineCents.every((value) => value !== null)
        ? lineCents.reduce((sum, value) => sum + value, 0)
        : null;

    if (!selectedSupplierId) warnings.push('Select an existing supplier before transferring the invoice.');
    if (duplicateInvoice) warnings.push('This invoice number already exists in this branch; verify it before creating another GRN.');
    if (invoice?.currency && posCurrency && invoice.currency.trim().toUpperCase() !== posCurrency.trim().toUpperCase()) {
        warnings.push(`Invoice currency ${invoice.currency} cannot be represented by the POS currency ${posCurrency}.`);
    } else if (!invoice?.currency || !posCurrency) {
        warnings.push('Invoice and POS currencies must both be verified before posting.');
    }

    if (items.length === 0) warnings.push('No invoice lines are available to transfer.');
    if (grnLines.length !== items.length) warnings.push('The current GRN has a different number of lines than the reviewed invoice.');
    items.forEach((item, index) => {
        if (!item.productId) warnings.push(`Invoice item ${index + 1} has no selected Item Master product.`);
        if (!item.unitResolved) warnings.push(`Invoice item ${index + 1} unit has not been matched to a POS unit.`);
        if (purchaseLineCents(item) === null) warnings.push(`Invoice item ${index + 1} quantity or unit price is invalid.`);
        const discount = amountCents(item.discount);
        const tax = amountCents(item.tax);
        if (discount !== null && discount > 0 && !item.discountIncludedInUnitPrice) {
            warnings.push(`Invoice item ${index + 1} line discount is not supported by the GRN schema.`);
        }
        if (tax !== null && tax > 0) warnings.push(`Invoice item ${index + 1} tax is not supported by the GRN schema.`);
        const extractedLineTotal = amountCents(item.lineTotal);
        const calculatedLineTotal = purchaseLineCents(item);
        if (extractedLineTotal !== null && calculatedLineTotal !== null && extractedLineTotal !== calculatedLineTotal) {
            warnings.push(`Invoice item ${index + 1} line total differs from its quantity and unit price.`);
        }
        const grnLine = grnLines.find((line) => Number(line.invoiceItemIndex) === index)
            || (grnLines[index]?.invoiceItemIndex === undefined ? grnLines[index] : null);
        if (!grnLine) {
            warnings.push(`Invoice item ${index + 1} is missing from the current GRN.`);
            return;
        }
        const grnLineCents = purchaseLineCents(grnLine);
        if (grnLineCents === null || grnLineCents !== calculatedLineTotal
            || invoiceQuantityMilli(item.quantity) !== invoiceQuantityMilli(grnLine.quantity)
            || Number(item.unitPrice) !== Number(grnLine.unitPrice)) {
            warnings.push(`Invoice item ${index + 1} differs from its current GRN quantity or unit price.`);
        }
        if (item.productId && grnLine.productId !== undefined && Number(item.productId) !== Number(grnLine.productId)) {
            warnings.push(`Invoice item ${index + 1} product selection differs from the reviewed Item Master match.`);
        }
        if (item.unitId !== undefined && String(item.unitId || '') !== String(grnLine.unitId || '')) {
            warnings.push(`Invoice item ${index + 1} POS unit differs from the reviewed unit selection.`);
        }
    });
    if (invoiceSubtotal === null) warnings.push('Invoice subtotal is missing or invalid.');
    if (invoiceDiscount === null) warnings.push('Invoice discount is missing or invalid; enter an explicit zero if none.');
    if (invoiceTotal === null) warnings.push('Invoice grand total is missing or invalid.');
    if (invoiceTax > 0) warnings.push(`Invoice tax (${formatCents(invoiceTax)}) cannot be stored by the existing GRN workflow.`);
    if (additionalCharges > 0) warnings.push(`Additional charges (${formatCents(additionalCharges)}) cannot be stored by the existing GRN workflow.`);
    if (appliedDiscount === null) warnings.push('GRN discount is missing or invalid.');
    if (paid !== null && invoiceTotal !== null && paid > invoiceTotal) warnings.push('Amount paid exceeds the invoice total and would be changed by the existing purchase logic.');
    if (requireManualPayment) {
        const payment = calculateManualPaymentBalance({
            method: paymentMethod,
            amount: grnPaid,
            invoiceTotal,
        });
        warnings.push(...payment.warnings);
    }

    if (grnSubtotal === null) warnings.push('The current GRN lines contain an invalid quantity or unit price.');
    else if (invoiceSubtotal !== null && grnSubtotal !== invoiceSubtotal) {
        warnings.push(`GRN subtotal (${formatCents(grnSubtotal)}) differs from the invoice subtotal (${formatCents(invoiceSubtotal)}).`);
    }
    if (appliedDiscount !== null && invoiceDiscount !== null && appliedDiscount !== invoiceDiscount) {
        warnings.push(`GRN discount (${formatCents(appliedDiscount)}) differs from the extracted invoice discount (${formatCents(invoiceDiscount)}).`);
    }
    if (appliedDiscount !== null && grnSubtotal !== null && appliedDiscount > grnSubtotal) {
        warnings.push('GRN discount exceeds the subtotal and would be clamped by the existing purchase logic.');
    }

    const grnTotal = grnSubtotal === null || appliedDiscount === null
        ? null
        : grnSubtotal - Math.min(appliedDiscount, grnSubtotal);
    const difference = invoiceTotal === null || grnTotal === null ? null : invoiceTotal - grnTotal;
    if (difference !== null && difference !== 0) {
        warnings.push(`Invoice total and existing GRN total differ by ${formatCents(Math.abs(difference))}.`);
    }

    return {
        status: warnings.length === 0 ? 'matched' : 'blocked',
        invoiceTotal: invoiceTotal === null ? null : formatCents(invoiceTotal),
        grnSubtotal: grnSubtotal === null ? null : formatCents(grnSubtotal),
        grnDiscount: appliedDiscount === null ? null : formatCents(appliedDiscount),
        grnTotal: grnTotal === null ? null : formatCents(grnTotal),
        difference: difference === null ? null : `${difference < 0 ? '-' : ''}${formatCents(Math.abs(difference))}`,
        warnings,
    };
}
