import { invoiceDiscountColumn, normalizeInvoiceUnit, normalizeInvoiceCurrency, supplierDocumentHold } from './invoice-semantics.js';
import { sumInvoiceQuantities, deriveEffectiveLineAmounts, inspectInvoiceFinancialFields, partialInvoiceLine,
    sumPrintedAmounts, calculateNetPurchaseUnitCost } from './invoice-totals.js';

const METHODS = { cash: 'Cash', card: 'Card', bank: 'Bank transfer', cheque: 'Cheque', credit: 'Credit' };
const INFORMATIONAL_FIELDS = new Set([
    'internal_product_code', 'selling_price', 'delivery_date', 'delivery_note', 'note', 'informational_note',
    'payment_note', 'payment_status', 'sales_representative', 'sales_representative_phone',
    'customer_reference', 'product_size', 'signature', 'initials',
]);
const PURCHASE_CHANGE_FIELDS = new Set([
    'quantity', 'quantity_deduction', 'purchase_rate', 'line_amount', 'discount', 'unit',
    'row', 'product_code', 'description', 'grand_total', 'financial_footer',
]);

const PAYMENT_MEANINGS = new Map([
    ['මුදල් දීමට තිබේ', 'Money remains to be paid'],
    ['මුදල් ගෙවීමට ඇත', 'Payment is due'],
    ['මුදල් දී ඇත', 'Money has been given'],
    ['මුදල් ගෙවා ඇත', 'Payment has been made'],
    ['ණයට', 'On credit'],
    ['මුදල්', 'Money'],
]);

function paymentMeaning(raw) {
    return PAYMENT_MEANINGS.get(String(raw ?? '').normalize('NFC').trim().replace(/[.!]+$/, '').replace(/\s+/g, ' '));
}

function isClearPaymentNote(value) {
    if (paymentMeaning(value)) return true;
    if (typeof value !== 'string' || !value.trim()) return false;
    const text = value.normalize('NFKC').toLowerCase()
        .replace(/[\p{P}\p{S}\d]+/gu, ' ').replace(/\s+/g, ' ').trim();
    const hasPaymentSubject = /(?:මුදල්|ගෙව|ණය|බැර|payment|payable|balance|due)/u.test(text);
    const hasPaymentIntent = /(?:තිබේ|තිබෙනවා|දීමට|ගෙවීමට|ගෙවිය යුතු|ගෙවන්න|pending|due|to pay|outstanding|settle)/u.test(text);
    return hasPaymentSubject && hasPaymentIntent;
}

function evidenceField(entry) {
    return String(entry.field || '').trim().toLowerCase().replace(/[.\s-]+/g, '_')
        .replace(/^(?:(?:document_|invoice_|printed_)?(?:handwritten_)?)(delivery_date|delivered_on)(?:_raw)?$/, 'delivery_date')
        .replace(/^(?:document_|invoice_)?(?:handwritten_)?(payment_note|payment_status)$/, '$1');
}

function ignoredHandwritingEvidence(entry) {
    const rawField = String(entry.field || '').trim().toLowerCase().replace(/[.\s-]+/g, '_');
    const field = evidenceField(entry);
    return entry.kind === 'handwritten'
        || entry.kind === 'crossed_out'
        || ['annotation', 'informational_note', 'note', 'payment_note', 'payment_status',
            'signature', 'initials', 'stamp', 'handwritten_delivery_date'].includes(field)
        || rawField.startsWith('handwritten_')
        || field.startsWith('handwritten_')
        || isClearPaymentNote(entry.raw);
}

function evidenceClassification(entry) {
    const field = evidenceField(entry);
    if (['crossed_out', 'proposed_exclusion'].includes(entry.kind)) return 'blocking';
    if (entry.status === 'visible' && !entry.alternatives?.length && !entry.association_uncertain
        && (!entry.kind || entry.kind === 'field_evidence')) return 'informational';
    if (entry.status === 'not_present') return 'informational';
    if (PURCHASE_CHANGE_FIELDS.has(field)
        || /(?:^|_)(?:quantity|rate|amount|price|discount|total|deduction|tax|vat|charges|unit|product_code)$/.test(field)
            && !INFORMATIONAL_FIELDS.has(field)) {
        return entry.association_uncertain || entry.alternatives?.length
            || ['uncertain', 'ambiguous', 'unreadable'].includes(entry.status) ? 'blocking' : 'needs_review';
    }
    if (INFORMATIONAL_FIELDS.has(field)) return 'informational';
    if (isClearPaymentNote(entry.raw)) return 'informational';
    return 'needs_review';
}

function uncertainPurchaseField(entry) {
    return ['uncertain', 'ambiguous', 'unreadable'].includes(entry.status)
        && evidenceClassification(entry) === 'blocking';
}

export function hasReliableDescriptionProductResolution({
    matchResult,
    selectedProductId,
    unitCompatible,
    identityConflict = false,
}) {
    const selectedId = Number(selectedProductId);
    if (!Number.isInteger(selectedId) || selectedId <= 0 || !unitCompatible || identityConflict
        || matchResult?.exact !== true || matchResult?.match_conflict
        || Number(matchResult.exact_match_id) !== selectedId) return false;
    const selected = matchResult.matches?.find((match) => Number(match.id) === selectedId);
    return selected?.exact === true && ['exact_name', 'normalized_name'].includes(selected.match_method);
}

export function sourceReviewImpact(entry, {
    resolvedProductRows = new Set(),
    supplierResolved = false,
    amendmentResolved = false,
    deletedProductRows = new Set(),
} = {}) {
    if (entry.reviewGroup === 'amendment') {
        return amendmentResolved ? 'resolved' : 'unresolved_transaction_critical';
    }
    if (entry.checked) return 'resolved';
    const field = evidenceField(entry);
    if (entry.row && deletedProductRows.has(Number(entry.row))) return 'unresolved_non_blocking';
    if (supplierResolved && ['supplier', 'supplier_name'].includes(field)) return 'resolved';
    if (field === 'product_code' && resolvedProductRows.has(Number(entry.row))) return 'resolved';
    const classification = entry.reviewClassification || evidenceClassification(entry);
    if (classification === 'informational' || (classification !== 'blocking' && isClearPaymentNote(entry.raw))) {
        return 'reference_only';
    }
    if (classification === 'blocking' || (entry.kind === 'handwritten' && field === 'deduction')) {
        return 'unresolved_transaction_critical';
    }
    return 'unresolved_non_blocking';
}

export function pendingSourceReview(invoice, context = {}) {
    const amendmentEvidence = invoice?.sourceReview?.filter((entry) => entry.reviewGroup === 'amendment') || [];
    if (amendmentEvidence.length
        && (invoice.amendment?.status !== 'calculated' || !invoice.amendment?.reviewed)) return true;
    return Boolean(invoice?.sourceReview?.some((entry) => entry.reviewGroup !== 'amendment'
        && sourceReviewImpact(entry, context) === 'unresolved_transaction_critical'));
}

export function invoiceNumberTransferIssue(value) {
    return String(value ?? '').trim()
        ? null
        : 'Verify and enter the invoice number before transfer.';
}

function proposedAmendment(data, printedTotal, evidence) {
    const changes = evidence.filter(({ kind, field }) =>
        (kind === 'proposed_exclusion' && field === 'row')
        || (kind === 'crossed_out' && ['row', 'description', 'quantity'].includes(field))
        || (kind === 'handwritten' && PURCHASE_CHANGE_FIELDS.has(field)));
    const rowChanges = changes.filter((mark) => mark.field !== 'grand_total' && mark.field !== 'financial_footer');
    const hasHandwrittenTotal = data.financials.handwritten_total != null
        || evidence.some((mark) => mark.kind === 'handwritten'
            && ['grand_total', 'financial_footer'].includes(mark.field));
    if (!rowChanges.length) {
        if (hasHandwrittenTotal) {
            changes.forEach((mark) => { mark.reviewGroup = 'amendment'; });
            return { status: 'unresolved', reason: 'A handwritten revised payable total has no supported row amendment to reconcile it.', reviewed: false };
        }
        return null;
    }
    const changedRows = new Set(changes.map((mark) => Number(mark.row)).filter(Number.isInteger));
    evidence.filter((mark) => changes.includes(mark) || (changedRows.has(Number(mark.row))
        && (mark.kind === 'crossed_out' || (mark.kind === 'handwritten'
            && [...PURCHASE_CHANGE_FIELDS, 'deduction'].includes(mark.field)))))
        .forEach((mark) => { mark.reviewGroup = 'amendment'; });
    const unresolved = (reason) => ({ status: 'unresolved', reason, reviewed: false });
    const unsupportedChange = rowChanges.some((mark) => !(
        mark.kind === 'proposed_exclusion' && mark.field === 'row'
        || mark.kind === 'crossed_out' && ['row', 'description', 'quantity'].includes(mark.field)
        || mark.kind === 'handwritten' && ['quantity', 'quantity_deduction'].includes(mark.field)
    ));
    if (unsupportedChange) {
        return null;
    }
    const { financials } = data;
    const derived = deriveEffectiveLineAmounts(data.items.map((row) => ({
        quantity: row.quantity,
        grossUnitPrice: row.gross_unit_price,
        grossLineTotal: row.gross_line_total,
        unitPrice: row.unit_price,
        netLineTotal: row.net_line_total ?? row.line_total,
    })));
    if (data.unreadable_pages?.length) return unresolved('At least one invoice page is unreadable.');
    if (data.document?.field_evidence?.some(uncertainPurchaseField)) {
        return unresolved('Uncertain source evidence could affect the proposed amendment.');
    }
    if (['vat', 'other_tax', 'delivery', 'additional_charges', 'rounding'].some((key) =>
        Number(financials[key]) !== 0 && financials[key] != null)) {
        return unresolved('A nonzero tax, charge or rounding adjustment cannot be allocated to the affected product row.');
    }
    if (printedTotal == null) {
        return null;
    }
    if (!derived.complete) {
        return unresolved('A printed net line amount, gross rate, discount basis, or original grand total is missing.');
    }
    if (sumPrintedAmounts(...data.items.map((row) => row.net_line_total ?? row.line_total), `-${printedTotal}`) !== 0) {
        return unresolved('Printed net line amounts do not reconcile to the original grand total.');
    }

    const byRow = new Map();
    for (const mark of rowChanges) {
        const row = Number(mark.row);
        if (mark.association_uncertain
            && /(?:මුදල්|less\s+\d)/iu.test(mark.raw || '')) {
            return null;
        }
        if (!Number.isInteger(row) || row < 1 || row > data.items.length
            || mark.association_uncertain || mark.alternatives?.length) {
            return unresolved('A purchase amendment is not unambiguously associated with one invoice row.');
        }
        byRow.set(row, [...(byRow.get(row) || []), mark]);
    }
    const deductions = [];
    const proposalLines = [];
    for (const [rowNumber, marks] of byRow) {
        const sourceRow = data.items[rowNumber - 1];
        const rowEvidence = evidence.filter((mark) => Number(mark.row) === rowNumber);
        if (marks.some((mark) => mark.association_uncertain
            && /(?:මුදල්|less\s+\d)/iu.test(mark.raw || ''))) {
            return null;
        }
        if (rowEvidence.some((mark) => mark.association_uncertain
            && /(?:මුදල්|less\s+\d|revised|candidate)/iu.test(`${mark.raw || ''} ${mark.candidate || ''}`))) {
            return null;
        }
        const exclusions = marks.filter((mark) => mark.kind === 'proposed_exclusion');
        const quantityMarks = marks.filter((mark) => mark.kind === 'handwritten'
            && ['quantity', 'quantity_deduction'].includes(mark.field));
        const hasCrossedRow = rowEvidence.some((mark) => mark.kind === 'crossed_out'
            && ['row', 'product_code', 'description', 'quantity'].includes(mark.field));
        if (exclusions.length > 1) return unresolved(`Invoice row ${rowNumber} has conflicting exclusion readings.`);
        if (quantityMarks.some((mark) => mark.candidate == null)) {
            return unresolved(`Invoice row ${rowNumber} is missing a readable amended quantity.`);
        }
        if (quantityMarks.length > 1 && new Set(quantityMarks.map((mark) => `${mark.field}:${mark.candidate}`)).size > 1) {
            return unresolved(`Invoice row ${rowNumber} has conflicting quantity amendment readings.`);
        }
        const quantityMark = quantityMarks[0] || null;
        const originalQuantity = Number(sourceRow.quantity);
        const quantityChange = quantityMark ? Number(quantityMark.candidate) : null;
        const fullCancellation = exclusions.length > 0
            || (hasCrossedRow && quantityMark?.field === 'quantity_deduction'
                && quantityChange === originalQuantity);
        if (exclusions.length && quantityMark && quantityMark.field === 'quantity_deduction'
            && quantityChange !== originalQuantity) {
            return unresolved(`Invoice row ${rowNumber} is marked for exclusion but its deducted quantity is partial.`);
        }
        if (!fullCancellation && !quantityMark) {
            return unresolved(`Invoice row ${rowNumber} has an exclusion mark without a supported quantity change.`);
        }
        if (quantityMark?.field === 'quantity' && quantityChange === 0 && !hasCrossedRow && !exclusions.length) {
            return unresolved(`Invoice row ${rowNumber} has a zero revised quantity without explicit cancellation evidence.`);
        }
        const calculation = partialInvoiceLine(sourceRow, fullCancellation
            ? { field: 'quantity_deduction', candidate: String(sourceRow.quantity), allowFull: true }
            : quantityMark);
        if (!calculation) {
            return unresolved(`Invoice row ${rowNumber} lacks a consistent gross rate, discount basis, or net line amount.`);
        }
        if (quantityMark?.field === 'quantity_deduction' && quantityChange === originalQuantity && !fullCancellation) {
            return unresolved(`Invoice row ${rowNumber} is fully deducted without explicit whole-row cancellation evidence.`);
        }
        if (fullCancellation && quantityMark?.field === 'quantity' && quantityChange !== 0) {
            return unresolved(`Invoice row ${rowNumber} has conflicting full-cancellation and revised-quantity readings.`);
        }
        const rowDeductions = rowEvidence.filter((mark) => mark.kind === 'handwritten' && mark.field === 'deduction');
        if (rowDeductions.some((mark) => mark.association_uncertain || mark.alternatives?.length
            || mark.candidate == null || sumPrintedAmounts(mark.candidate, `-${calculation.deduction}`) !== 0)) {
            return unresolved(`Invoice row ${rowNumber} handwritten deduction amount does not match the calculated net deduction.`);
        }
        marks.forEach((mark) => Object.assign(mark, {
            proposedQuantity: calculation.proposedQuantity,
            proposedGrossLine: calculation.proposedGrossLine,
            proposedDiscount: calculation.proposedDiscount,
            proposedLine: calculation.proposedLine,
            reviewGroup: 'amendment',
        }));
        rowEvidence.filter((mark) => ['crossed_out', 'handwritten'].includes(mark.kind)
            && ['quantity', 'quantity_deduction', 'deduction', 'row', 'product_code', 'description'].includes(mark.field))
            .forEach((mark) => { mark.reviewGroup = 'amendment'; });
        deductions.push(calculation);
        proposalLines.push({
            row: rowNumber,
            code: sourceRow.product_code,
            description: sourceRow.description,
            unit: sourceRow.unit,
            originalQuantity: sourceRow.quantity,
            proposedQuantity: calculation.proposedQuantity,
            quantityDeduction: calculation.quantityDeduction,
            originalGross: derived.lines[rowNumber - 1].gross,
            grossDeduction: calculation.grossDeduction,
            originalDiscount: derived.lines[rowNumber - 1].discount,
            discountDeduction: calculation.discountDeduction,
            netDeduction: calculation.deduction,
            originalNet: derived.lines[rowNumber - 1].net,
            proposedGross: calculation.proposedGrossLine,
            proposedDiscount: calculation.proposedDiscount,
            proposedNet: calculation.proposedLine,
        });
    }

    const grossDeduction = sumPrintedAmounts(...deductions.map((line) => line.grossDeduction));
    const discountDeduction = sumPrintedAmounts(...deductions.map((line) => line.discountDeduction));
    const deduction = sumPrintedAmounts(...deductions.map((line) => line.deduction));
    const proposedGrossSubtotal = sumPrintedAmounts(derived.grossSubtotal, `-${grossDeduction}`);
    const proposedLineDiscounts = sumPrintedAmounts(derived.effectiveLineDiscount, `-${discountDeduction}`);
    const proposedTotal = sumPrintedAmounts(printedTotal, `-${deduction}`);
    if (sumPrintedAmounts(proposedGrossSubtotal, `-${proposedLineDiscounts}`) !== proposedTotal) {
        return unresolved('The proposed gross, discount and net calculations do not reconcile.');
    }

    const footerDeductions = evidence.filter((mark) => mark.kind === 'handwritten' && mark.field === 'deduction' && !mark.row);
    if (footerDeductions.length > 1 || footerDeductions.some((mark) => mark.association_uncertain
        || mark.alternatives?.length || mark.candidate == null
        || sumPrintedAmounts(mark.candidate, `-${deduction}`) !== 0)) {
        return unresolved('The handwritten footer deduction is missing, ambiguous, or differs from the row deductions.');
    }
    if (financials.handwritten_discount != null && sumPrintedAmounts(financials.handwritten_discount, `-${deduction}`) !== 0) {
        return unresolved('The handwritten discount amount conflicts with the calculated net row deduction.');
    }
    if (evidence.some((mark) => mark.kind === 'handwritten'
        && ['addition', 'purchase_rate', 'unit', 'line_amount'].includes(mark.field))) {
        return unresolved('A separate purchase-rate, unit, line-amount, or additional-charge amendment needs review.');
    }
    footerDeductions.forEach((mark) => { mark.reviewGroup = 'amendment'; });
    const handwrittenTotal = financials.handwritten_total;
    const handwrittenDifference = handwrittenTotal == null ? null
        : sumPrintedAmounts(handwrittenTotal, `-${proposedTotal}`);
    return {
        status: 'calculated',
        reviewStatus: handwrittenDifference === null ? 'unconfirmed'
            : Math.abs(handwrittenDifference) <= 0.01 ? 'matches' : 'mismatch',
        printedTotal,
        originalGrossSubtotal: derived.grossSubtotal,
        originalLineDiscounts: derived.effectiveLineDiscount,
        originalNetPayable: printedTotal,
        grossDeduction,
        discountDeduction,
        deduction,
        proposedGrossSubtotal,
        proposedLineDiscounts,
        proposedTotal,
        handwrittenTotal,
        handwrittenDifference,
        lines: proposalLines,
        unresolvedAdjustments: [
            financials.vat == null && financials.other_tax == null ? 'Tax/VAT unavailable' : '',
            financials.delivery == null && financials.additional_charges == null ? 'Additional charges unavailable' : '',
        ].filter(Boolean),
        reviewed: false,
    };
}

function productAttributes(row, evidence) {
    const text = row.description || '';
    const attributes = { brand: row.brand ?? null, packageSize: row.package_size ?? null };
    for (const entry of evidence) {
        if (entry.status === 'visible' && !entry.alternatives?.length && /^(category|product_type|model|material|diameter_mm|nominal_inches|weight|volume|dimensions|colour|grade)$/.test(entry.field)) {
            attributes[entry.field] = entry.raw;
        }
    }
    const pack = (row.package_size || text).match(/\b(\d+)\s*(?:nos|pcs|pieces)\b/i);
    attributes.packageQuantity = pack?.[1] ?? null;
    attributes.weight ??= text.match(/\b\d+(?:\.\d+)?\s*(?:gm|g|kg)\b/i)?.[0] ?? null;
    attributes.volume ??= text.match(/\b\d+(?:\.\d+)?\s*(?:ml|l)\b/i)?.[0] ?? null;
    attributes.sizeMm = text.match(/\b\d+(?:\.\d+)?\s*mm\b/i)?.[0] ?? null;
    attributes.nominal_inches ??= text.match(/\b\d+(?:\/\d+)?\s*"/)?.[0] ?? null;
    return attributes;
}

export function normalizeVisionInvoice({ invoice: data, diagnostics, baseCurrency }) {
    const { supplier, invoice, customer, financials, payment } = data;
    const currency = normalizeInvoiceCurrency({ raw: invoice.currency_raw, code: invoice.currency, baseCurrency,
        supplierAddress: supplier.address, supplierPhone: supplier.phone, customerAddress: customer.address });
    const derived = deriveEffectiveLineAmounts(data.items.map((row) => ({
        quantity: row.quantity,
        grossUnitPrice: row.gross_unit_price,
        grossLineTotal: row.gross_line_total,
        unitPrice: row.unit_price,
        netLineTotal: row.net_line_total,
        lineTotal: row.line_total,
    })));
    const printedDiscount = financials.total_discount ?? financials.discount;
    const printedDiscountMatchesLineDiscount = printedDiscount != null
        && derived.effectiveLineDiscount != null
        && sumPrintedAmounts(printedDiscount, -derived.effectiveLineDiscount) === 0;
    const subtotalLabel = financials.subtotal_label || '';
    const subtotal = /\bdisc(?:ounts?)?\b/i.test(subtotalLabel)
        && !/(?:before|after) (?:line(?:-level)? |invoice(?:-level)? )?discount/i.test(subtotalLabel)
        ? null : financials.subtotal;
    const discountLabel = financials.discount_label || '';
    const discount = /\b(?:sub[\s-]?total|line|item)\b/i.test(discountLabel)
        || (/\b(?:total|overall)\s+discount\b/i.test(discountLabel) && !/\binvoice\b/i.test(discountLabel))
        ? null : financials.discount;
    const grandTotal = /\b(?:sub[\s-]?total|discount)\b/i.test(financials.grand_total_label || '')
        && !/after discount|net of discount/i.test(financials.grand_total_label || '') ? null : financials.grand_total;
    const financialAudit = inspectInvoiceFinancialFields({
        items: data.items.map((row) => ({
            quantity: row.quantity,
            unitPrice: row.gross_unit_price ?? row.unit_price,
            grossUnitPrice: row.gross_unit_price,
            grossLineTotal: row.gross_line_total,
            netUnitPrice: row.net_unit_price,
            netLineTotal: row.net_line_total,
            lineTotal: row.line_total,
            discount: row.discount_amount,
            discountPercentage: row.discount_percentage,
            discountUnclassified: row.discount_unclassified,
            tax: row.tax_amount,
            taxPercentage: row.tax_percentage,
        })),
        subtotal,
        lineDiscountSummary: financials.line_discounts,
        grandTotal,
        taxTreatment: 'unknown',
    });
    const printedDiscountsAvailable = data.items.length > 0 && data.items.every((row) =>
        row.discount_percentage != null || row.discount_amount != null);
    const calculatedLineDiscount = printedDiscountsAvailable
        ? sumPrintedAmounts(...financialAudit.calculatedLines.map((line) => line.expectedDiscount)) : null;
    const reportedOverallDiscount = financials.total_discount ?? financials.line_discounts
        ?? (discount == null && financials.discount != null ? financials.discount : null);
    const reportedDiscountMatchesLineDiscount = reportedOverallDiscount != null && calculatedLineDiscount != null
        && sumPrintedAmounts(reportedOverallDiscount, `-${calculatedLineDiscount}`) === 0;
    const discountScopeLabel = `${discountLabel} ${financials.total_discount_label || ''}`;
    const tables = data.document?.tables || [];
    const calculatedQuantity = sumInvoiceQuantities(data.items.map((row) => row.quantity));
    const layoutIssues = [];
    const conflictingRows = new Set();
    const duplicateWarnings = [];
    const seen = new Set();
    for (const page of new Set(tables.map((table) => table.source_page))) {
        const sections = tables.filter((table) => table.source_page === page);
        const rows = data.items.filter((row) => row.source_page === page);
        if (sections.every((table) => table.row_count != null)
            && sections.reduce((sum, table) => sum + table.row_count, 0) !== rows.length) {
            layoutIssues.push(`Page ${page} row count differs from the table inspection. Check missing or repeated rows.`);
        }
    }
    if (financials.total_quantity != null && sumInvoiceQuantities([financials.total_quantity]) !== calculatedQuantity) {
        layoutIssues.push('Printed total quantity differs from the extracted quantities. Check the quantity column.');
    }
    data.items.forEach((row, index) => {
        const code = row.product_code;
        if (code && seen.has(code)) duplicateWarnings.push(`Line ${index + 1} repeats code ${code}. Check both rows.`);
        if (code) seen.add(code);
        const sections = tables.filter((table) => table.source_page === row.source_page);
        const types = sections.length === 1 ? sections[0].headings.map(invoiceDiscountColumn).filter(Boolean) : [];
        const conflict = types.length === 1 && ((types[0] === 'discountPercentage' && row.discount_amount != null && row.discount_percentage == null)
            || (types[0] === 'discount' && row.discount_percentage != null && row.discount_amount == null));
        const leading = row.source_text?.match(/^\s*(0\d+)\s/);
        const lostZero = leading && /^\d+$/.test(code) && leading[1] !== code
            && leading[1].replace(/^0+/, '') === code.replace(/^0+/, '')
            && /code/i.test(sections[0]?.headings[0] || '');
        if (conflict || lostZero) {
            conflictingRows.add(index);
            layoutIssues.push(`Line ${index + 1} has ${conflict ? 'a discount column conflict' : 'a possible lost leading zero'}. Inspect the printed row.`);
        }
    });
    const supportedSummary = reportedDiscountMatchesLineDiscount && !layoutIssues.length
        && /^total\s+discount(?:\s+amount)?[ :]*$/i.test(financials.total_discount_label || '')
        && tables.length > 0 && data.items.every((row) => tables.some((table) => table.source_page === row.source_page
            && table.headings.some((heading) => invoiceDiscountColumn(heading) === (row.discount_percentage != null ? 'discountPercentage' : 'discount'))))
        && !financialAudit.issues.length && financialAudit.expectedNetGrandDifference === '0.00'
        && financialAudit.printedLineDifference === '0.00' && !Number(financials.discount)
        && !data.unreadable_pages?.length && !data.document.field_evidence?.some((entry) =>
            /discount|amount|total|rate|quantity/.test(entry.field) && entry.status !== 'visible');
    const lineDiscountScopeDetected = printedDiscountsAvailable && tables.length > 0
        && layoutIssues.every((issue) => /^Printed total quantity differs from the extracted quantities\./.test(issue))
        && /^total\s+discount(?:\s+amount)?[ :]*$/i.test(financials.total_discount_label || '')
        && data.items.every((row) => tables.some((table) => table.source_page === row.source_page
            && table.headings.some((heading) => invoiceDiscountColumn(heading) === 'discountPercentage')));
    const discountScope = /(?:line|item)(?:[\s-]+level)?\s+discount|discounts?\s+(?:by|on)\s+(?:the\s+)?(?:line|item)/i.test(discountScopeLabel)
        || (financials.line_discounts != null && financials.total_discount == null) ? 'lines'
        : /invoice(?:[\s-]+level)?\s+discount|discount\s+(?:for|on)\s+the\s+invoice/i.test(discountScopeLabel) ? 'invoice'
            : lineDiscountScopeDetected || supportedSummary ? 'lines' : 'unresolved';
    const providerWarnings = [...data.warnings, ...duplicateWarnings].filter((warning) => !(currency.code && !invoice.currency
        && /not a standard ISO code; currency field left null/i.test(warning)));
    const warnings = [...providerWarnings, ...data.unreadable_fields.map((field) => `Unreadable: ${field}`)];
    const financialWarnings = [];
    if (subtotal !== financials.subtotal || discount !== financials.discount || grandTotal !== financials.grand_total) {
        financialWarnings.push('At least one printed summary heading conflicts with its extracted field. Check the captured values in Extraction diagnostics and enter the verified amounts.');
    }
    if (reportedOverallDiscount != null && reportedDiscountMatchesLineDiscount) {
        financialWarnings.push(discountScope === 'lines'
            ? 'Reported aggregate discount matches calculated line discounts.'
            : discountScope === 'invoice'
                ? 'Reported invoice-level discount matches calculated line discounts; verify the printed scopes are separate before transfer.'
                : 'Reported aggregate discount matches calculated line discounts. Confirm whether it summarizes line discounts or is an additional invoice-level discount.');
    } else if (reportedOverallDiscount != null) {
        financialWarnings.push('Reported aggregate discount does not match the calculated printed line discounts. Verify whether the values have different scopes before reconciliation.');
    }
    if (!invoice.date && invoice.date_raw) warnings.push('Invoice date was not identified in an unambiguous format.');
    if (!invoice.due_date && invoice.due_date_raw) warnings.push(`Verify the printed due date: ${invoice.due_date_raw}.`);

    const unsupported = layoutIssues.filter((issue) =>
        !/^Printed total quantity differs from the extracted quantities\./.test(issue));
    if (discountScope === 'lines' && !layoutIssues.some((issue) => /^Printed total quantity differs from the extracted quantities\./.test(issue))) {
        unsupported.push('line discounts');
    }
    const hold = supplierDocumentHold(data.document);
    if (hold) unsupported.push(hold);
    const documentAnnotations = (data.document?.annotations || []).map((entry) => ({ ...entry }));
    const fieldEvidence = (data.document?.field_evidence || []).map((entry) => ({ ...entry }));
    const evidence = [
        ...documentAnnotations.map((entry) => ({ ...entry })),
        ...data.items.flatMap((row, index) => (row.annotations || [])
            .map((annotation) => ({ ...annotation, row: index + 1 }))),
    ];
    const printedData = {
        ...data,
        document: data.document ? {
            ...data.document,
            annotations: documentAnnotations,
            field_evidence: fieldEvidence,
        } : data.document,
        items: data.items.map((row) => ({
            ...row,
            annotations: [...(row.annotations || [])],
        })),
        financials: { ...financials },
    };
    const amendment = proposedAmendment(printedData, grandTotal, evidence);
    if (amendment?.status === 'calculated') {
        financialWarnings.push(`Printed total ${grandTotal} | Proposed net deduction ${amendment.deduction} | Proposed total ${amendment.proposedTotal}`);
        if (financials.handwritten_total != null && amendment.reviewStatus === 'mismatch') {
            financialWarnings.push(`Handwritten total ${financials.handwritten_total} differs from the calculated proposal by ${amendment.handwrittenDifference}.`);
        }
    } else if (amendment) {
        financialWarnings.push(`Amendment unresolved: ${amendment.reason}`);
    }
    if (amendment) {
        unsupported.push('Document markings or proposed amendments require separate document review');
    }
    for (const annotation of evidence) {
        if (ignoredHandwritingEvidence(annotation) && !['quantity', 'quantity_deduction', 'deduction',
            'purchase_rate', 'line_amount', 'grand_total', 'financial_footer'].includes(evidenceField(annotation))) continue;
        if (evidenceClassification(annotation) === 'informational') continue;
        financialWarnings.push(`Page ${annotation.source_page}${annotation.row ? `, row ${annotation.row}` : ''} — ${annotation.kind.replaceAll('_', ' ')}${annotation.field ? ` (${annotation.field})` : ''}: ${annotation.raw}`);
    }
    const purchaseHolds = fieldEvidence.filter(uncertainPurchaseField);
    if (purchaseHolds.length) {
        const sources = purchaseHolds.map((entry) => [
            entry.source_page && `page ${entry.source_page}`, entry.row && `line ${entry.row}`,
            entry.field, entry.status, entry.reason,
        ].filter(Boolean).join(' · '));
        unsupported.push('Uncertain purchase evidence requires separate document review — ' + sources.join(' | '));
    }
    const originalField = ({ row, field }) => {
        const source = row ? data.items[row - 1] : null;
        if (!source) return field === 'grand_total' ? financials.grand_total : null;
        return ({
            product_code: source.product_code,
            internal_product_code: null,
            row: source.source_text, description: source.description, unit: source.unit,
            quantity_deduction: source.quantity, quantity: source.quantity,
            purchase_rate: source.gross_unit_price ?? source.unit_price,
            line_amount: source.net_line_total ?? source.line_total,
            deduction: source.net_line_total ?? source.line_total,
            selling_price: null,
        })[field] ?? null;
    };
    const paymentNotes = [...evidence, ...fieldEvidence].filter((entry) => !ignoredHandwritingEvidence(entry)
        && (isClearPaymentNote(entry.raw)
            || ['payment_note', 'payment_status'].includes(evidenceField(entry))))
        .map((entry) => entry.raw).filter((value, index, entries) => entries.indexOf(value) === index);
    const hasAdjustment = (...fields) => fields.some((field) => Number(financials[field]) !== 0 && financials[field] != null
        || data.batch_conflicts?.includes(`financials.${field}`));
    if (hasAdjustment('vat', 'other_tax')) unsupported.push('invoice tax');
    if (hasAdjustment('delivery', 'additional_charges')) unsupported.push('delivery or additional charges');
    if (hasAdjustment('rounding')) unsupported.push('rounding adjustment');
    if (data.items.some((row) => Number(row.tax_amount ?? 0) || Number(row.tax_percentage ?? 0))) unsupported.push('line tax');

    const paymentSuggestion = payment.method ? METHODS[payment.method] : '';
    if (paymentSuggestion || payment.credit_days !== null) {
        warnings.push(`Invoice payment suggestion: ${[paymentSuggestion, payment.credit_days !== null && `${payment.credit_days} credit days`].filter(Boolean).join(' · ')}. Verify the payment method on the GRN.`);
    }
    return {
        extractionMethod: ({
            gemini: 'Gemini Vision extraction',
            groq: 'Groq Vision extraction',
            openai: 'OpenAI Vision extraction',
        })[diagnostics?.provider] || 'AI Vision extraction',
        diagnostics,
        document: data.document ?? null,
        tables,
        layoutIssues,
        handwrittenDeliveryDates: evidence.filter((entry) => entry.kind === 'handwritten'
            && evidenceField(entry) === 'delivery_date'),
        paymentInterpretations: evidence.filter((entry) => (isClearPaymentNote(entry.raw)
            || ['payment_note', 'payment_status'].includes(evidenceField(entry)))
            && !entry.alternatives?.length && !entry.association_uncertain)
            .map((entry) => ({ raw: entry.raw, interpretation: paymentMeaning(entry.raw) ?? entry.candidate }))
            .filter((entry) => entry.interpretation),
        sourceReview: [
            ...evidence.filter((entry) => {
                const field = evidenceField(entry);
                return !ignoredHandwritingEvidence(entry)
                    || ['internal_product_code', 'selling_price', 'quantity', 'quantity_deduction',
                        'purchase_rate', 'line_amount', 'deduction', 'grand_total', 'financial_footer',
                        'row', 'product_code', 'description'].includes(field);
            }).map((entry) => ({ ...entry, reviewClassification: evidenceClassification(entry),
                printed: originalField(entry), originalLine: entry.row ? data.items[entry.row - 1].net_line_total : null })),
            ...fieldEvidence.filter((entry) => !ignoredHandwritingEvidence(entry)
                || uncertainPurchaseField(entry)).map((entry) => ({ ...entry, kind: 'field_evidence',
                purchaseHold: uncertainPurchaseField(entry),
                reviewClassification: evidenceClassification(entry) })),
        ],
        amendment,
        handwrittenTotal: null,
        supplierName: supplier.name || '',
        supplierCode: supplier.code || '',
        supplierAddress: supplier.address || '',
        supplierPhone: supplier.phone || '',
        supplierEmail: supplier.email || '',
        supplierVatNumber: supplier.vat_number || '',
        supplierTaxId: supplier.tax_id || '',
        supplierWebsite: supplier.website || '',
        supplierRegistrationNumber: supplier.registration_number || '',
        customerName: customer.name || '',
        customerCode: customer.code || '',
        customerAddress: customer.address || '',
        customerPhone: customer.phone || '',
        customerEmail: customer.email || '',
        customerVatNumber: customer.vat_number || '',
        invoiceNumber: invoice.number || '',
        invoiceDate: invoice.date || '',
        invoiceDateRaw: invoice.date_raw || '',
        dueDate: invoice.due_date || '',
        dueDateRaw: invoice.due_date_raw || '',
        referenceNumber: invoice.reference_number || '',
        customerReference: invoice.customer_reference || '',
        salesOrderNumber: invoice.sales_order_number || '',
        purchaseOrderNumber: invoice.purchase_order_number || '',
        deliveryNoteNumber: invoice.delivery_note_number || '',
        deliveryDate: invoice.delivery_date || '',
        deliveryDateRaw: invoice.delivery_date_raw || '',
        salesRepresentative: invoice.sales_representative || '',
        salesRepresentativePhone: invoice.sales_representative_phone || '',
        paymentTerms: invoice.payment_terms || '',
        currency: currency.code,
        currencyRaw: currency.raw,
        currencySuggested: currency.suggestedCode || '',
        paymentSuggestion,
        paymentNotes,
        creditDays: payment.credit_days,
        requiresPaymentVerification: Boolean(payment.method || payment.amount_paid != null
            || payment.outstanding_balance != null),
        unreadablePages: data.unreadable_pages,
        unsupported: [...new Set(unsupported)],
        financialWarnings,
        requiresHandwrittenVerification: false,
        items: data.items.map((row, index) => {
            const purchaseCost = calculateNetPurchaseUnitCost({
                quantity: row.quantity,
                grossUnitPrice: row.gross_unit_price ?? row.unit_price,
                netUnitPrice: row.net_unit_price,
                discount: row.discount_amount,
                discountPercentage: row.discount_percentage,
                netLineTotal: row.net_line_total ?? row.line_total,
            });
            const printedLineTotal = row.net_line_total ?? row.line_total ?? row.gross_line_total;
            const rowEvidence = [
                ...(row.annotations || []),
                ...(data.document?.field_evidence || []).filter((entry) => Number(entry.row) === index + 1),
            ];
            return {
                evidenceId: `${row.source_page}:${index + 1}`,
                name: row.description || '',
                description: row.description || '',
                normalizedDescription: row.description?.trim().replace(/\s+/g, ' ') || '',
                code: row.product_code,
                layoutConflict: conflictingRows.has(index),
                normalizedUnit: normalizeInvoiceUnit(row.unit) || null,
                calculated: financialAudit.calculatedLines[index],
                attributes: productAttributes(row, rowEvidence),
                barcode: row.barcode,
                unit: row.unit,
                brand: row.brand,
                packageSize: row.package_size,
                quantity: row.quantity,
                unitPrice: row.gross_unit_price ?? row.unit_price ?? purchaseCost.unitCost,
                grossUnitPrice: row.gross_unit_price ?? row.unit_price,
                netUnitPrice: row.net_unit_price ?? purchaseCost.unitCost,
                discount: row.discount_amount,
                discountPercentage: row.discount_percentage,
                discountUnclassified: row.discount_unclassified,
                tax: row.tax_amount,
                taxPercentage: row.tax_percentage,
                lineTotal: printedLineTotal,
                calculatedLineTotal: printedLineTotal == null ? purchaseCost.netLineTotal : null,
                purchaseCostReconciled: purchaseCost.supported,
                grossLineTotal: row.gross_line_total,
                netLineTotal: row.net_line_total,
                rowNumber: row.row_number,
                sourcePage: row.source_page,
                raw: row.source_text,
                sourceEvidence: rowEvidence.map((entry) => ({ ...entry })),
                handwrittenInternalCodes: (row.annotations || []).filter((entry) => entry.field === 'internal_product_code')
                    .map((entry) => ({ candidate: entry.candidate, raw: entry.raw, alternatives: [...(entry.alternatives || [])],
                        associationUncertain: Boolean(entry.association_uncertain), sourcePage: entry.source_page }))
                    .concat(row.annotations?.some((entry) => entry.field === 'internal_product_code') ? [] : rowEvidence
                        .filter((entry) => entry.field === 'internal_product_code')
                        .map((entry) => ({ candidate: null, raw: entry.raw, alternatives: [...(entry.alternatives || [])],
                            associationUncertain: true, sourcePage: entry.source_page, sourceOnly: true }))),
                handwrittenSellingPrices: (row.annotations || []).filter((entry) => entry.field === 'selling_price')
                    .map((entry) => ({ candidate: entry.candidate, raw: entry.raw, alternatives: [...(entry.alternatives || [])],
                        associationUncertain: Boolean(entry.association_uncertain), sourcePage: entry.source_page }))
                    .concat(row.annotations?.some((entry) => entry.field === 'selling_price') ? [] : rowEvidence
                        .filter((entry) => entry.field === 'selling_price')
                        .map((entry) => ({ candidate: null, raw: entry.raw, alternatives: [...(entry.alternatives || [])],
                            associationUncertain: true, sourcePage: entry.source_page, sourceOnly: true }))),
                proposedAmendment: amendment?.lines?.find((line) => line.row === index + 1) || null,
                confidence: null,
                needsReview: row.requires_review || [row.description, row.quantity].some((value) => value == null)
                    || ((row.unit_price ?? row.net_unit_price ?? row.gross_unit_price) == null && !purchaseCost.supported)
                    || (printedLineTotal == null && !purchaseCost.supported),
            };
        }),
        totals: {
            subtotal,
            printedQuantity: financials.total_quantity ?? null,
            calculatedQuantity,
            amountCandidate: financials.amount_candidate ?? null,
            discountDifference: reportedOverallDiscount == null || calculatedLineDiscount == null ? null
                : sumPrintedAmounts(reportedOverallDiscount, -calculatedLineDiscount),
            discountScopeEvidence: supportedSummary && discountScope === 'lines' ? financials.total_discount_label : null,
            calculatedGrossSubtotal: derived.grossSubtotal,
            calculatedNetLineSubtotal: derived.netSubtotal,
            calculatedNetFromDiscounts: financialAudit.expectedNetSubtotal,
            calculatedEffectiveLineDiscount: derived.effectiveLineDiscount,
            calculatedLineDiscount,
            reportedOverallDiscount,
            reportedDiscountMatchesLineDiscount,
            discountScope,
            printedLineSubtotal: financialAudit.printedLineSubtotal,
            printedLineDifference: financialAudit.printedLineDifference,
            expectedNetGrandDifference: financialAudit.expectedNetGrandDifference,
            subtotalBasis: /\b(?:gross|before line(?:-level)? discount)/i.test(subtotalLabel) ? 'gross'
                : /\bafter line(?:-level)? discount/i.test(subtotalLabel) ? 'net' : null,
            grossSubtotal: derived.grossSubtotal,
            effectiveLineDiscount: derived.effectiveLineDiscount,
            netLineSubtotal: derived.netSubtotal,
            printedDiscountMatchesLineDiscount,
            lineDiscountSummary: financials.line_discounts,
            rounding: financials.rounding,
            discount,
            tax: sumPrintedAmounts(financials.vat, financials.other_tax),
            additionalCharges: sumPrintedAmounts(financials.delivery, financials.additional_charges),
            grandTotal,
            amountPaid: payment.amount_paid,
            outstandingBalance: payment.outstanding_balance,
        },
        confidence: {},
        warnings,
        rawText: JSON.stringify(data, null, 2),
    };
}

export function createManualInvoiceReview(baseCurrency) {
    const empty = {
        supplier: {
            name: null, code: null, address: null, phone: null, email: null,
            vat_number: null, tax_id: null, website: null, registration_number: null,
        },
        invoice: {
            number: null, date: null, date_raw: null, due_date: null, due_date_raw: null,
            reference_number: null, customer_reference: null, sales_order_number: null,
            purchase_order_number: null, delivery_note_number: null, delivery_date: null,
            delivery_date_raw: null, sales_representative: null, sales_representative_phone: null,
            payment_terms: null, currency: null, currency_raw: null,
        },
        customer: { name: null, code: null, address: null, phone: null, email: null, vat_number: null },
        financials: {
            subtotal: null, subtotal_label: '', total_discount: null, total_discount_label: '',
            discount: null, discount_label: '', line_discounts: null, vat: null, other_tax: null,
            delivery: null, additional_charges: null, rounding: null, total_quantity: null,
            amount_candidate: null, grand_total: null, grand_total_label: '',
            handwritten_total: null, handwritten_discount: null,
        },
        payment: { method: null, credit_days: null, amount_paid: null, outstanding_balance: null },
        items: [],
        document: { type: 'supplier_invoice', tables: [], annotations: [], field_evidence: [] },
        warnings: [],
        unreadable_fields: [],
        unreadable_pages: [],
        batch_conflicts: [],
    };
    return {
        ...normalizeVisionInvoice({ invoice: empty, diagnostics: null, baseCurrency }),
        extractionMethod: 'Manual entry (free)',
        aiStatus: 'No AI request was made.',
        warnings: [],
        requiresPaymentVerification: true,
    };
}

