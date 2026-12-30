import { expect, it } from 'vitest';
import fixture from '../fixtures/invoice-scanner/layout-response.json';
import truth from '../fixtures/invoice-scanner/layout-truth.json';
import { normalizeVisionInvoice, pendingSourceReview } from '../../resources/js/invoice-vision.js';
import { classifyInvoiceHeading, supplierDocumentHold } from '../../resources/js/invoice-semantics.js';
import { parseInvoiceOcr, rasterWords } from '../../resources/js/invoice-parser.js';
import { createCanvas } from '@napi-rs/canvas';
import { inspectCropTone } from '../../resources/js/invoice-evidence-image.js';

it('reads labelled rows with missing quantities without borrowing a neighbour', () => {
    const text = [
        'PURCHASE INVOICE', 'Invoice number: TEST-9',
        'QTY: UNIT: PCS CODE: 0028', 'DESCRIPTION: Bolt UNIT PRICE: 17.00 LINE TOTAL: 34.00',
        'QTY: 4 UNIT: PCS CODE: 0029', 'DESCRIPTION: Nut UNIT PRICE: 15.00 LINE TOTAL: 60.00',
    ].join('\n');
    const result = parseInvoiceOcr({ text });
    expect(result.items[0]).toMatchObject({ code: '0028', quantity: null, needsReview: true });
    expect(result.items[1]).toMatchObject({ code: '0029', quantity: 4 });
    expect(result.supplierName).toBe('');
});

it('reads positioned OCR words with the code after the description', () => {
    const lines = [
        ['DESCRIPTION', 'CODE', 'QTY', 'UOM', 'RATE', 'DISC AMT', 'AMOUNT'],
        ['Pin', '0061', '2', 'NOS', '15.00', '4.00', '26.00'],
    ].map((cells, i) => ({ bbox: { y0: i * 40 }, words: cells.map((text, j) => ({
        text, bbox: { x0: j * 120, x1: j * 120 + 60 }, confidence: 88,
    })) }));
    const words = rasterWords([{ paragraphs: [{ lines }] }]);
    const text = lines.map((line) => line.words.map((w) => w.text).join(' ')).join('\n');
    const result = parseInvoiceOcr({ text, documentPages: [{ text, number: 1, words }] });
    expect(result.items[0]).toMatchObject({ code: '0061', description: 'Pin', discount: 4, unit: 'NOS', lineTotal: 26 });
});

it.each(['smooth', 'sharp', 'gray'])('keeps faint strokes on a low-resolution comparison with a binder ring (%s)', (mode) => {
    const canvas = createCanvas(220, 100);
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, 220, 100);
    ctx.fillStyle = '#bbb';
    ctx.fillText('CODE  0048   NUT   20   2.50', 8, 42);
    ctx.fillRect(0, 48, 200, 1);
    ctx.lineWidth = 6;
    ctx.strokeStyle = '#555';
    ctx.beginPath();
    ctx.arc(35, 35, 12, 0, Math.PI * 2);
    ctx.stroke();
    ctx.fillStyle = '#183590';
    ctx.fillRect(130, 55, 30, 4);
    inspectCropTone(canvas, mode);
    expect(ctx.getImageData(90, 48, 1, 1).data[0]).toBeLessThan(240);
    const [red, , blue] = ctx.getImageData(135, 56, 1, 1).data;
    expect(mode === 'gray' ? red === blue : red < blue).toBe(true);
});

const read = (invoice) => normalizeVisionInvoice({ invoice });

it('keeps 51 simulated readings including repeated provenance and distinct Sinhala notes', () => {
    const invoice = structuredClone(fixture);
    const doc = invoice.document;
    doc.annotations.push(...['මුදල් දීමට තිබේ.', 'ණයට'].map(raw => ({
        ...doc.annotations[0], field: 'payment_note', raw, candidate: null,
    })));
    doc.field_evidence = Array.from({ length: 46 }, () => ({ ...doc.field_evidence[2] }));
    for (const field of ['invoice.handwritten_delivery_date', 'payment status']) {
        doc.field_evidence.push({ field, source_page: 1, status: 'uncertain', raw: null });
    }
    const result = read(invoice);
    expect(result.sourceReview.length).toBeGreaterThan(0);
    expect(result.sourceReview.map(e => e.raw)).not.toContain('මුදල් දීමට තිබේ.');
    expect(result.sourceReview.map(e => e.raw)).not.toContain('ණයට');
    expect(result.totals).toMatchObject({ tax: null, additionalCharges: null });
    expect(result.amendment).toBeNull();
    expect(pendingSourceReview(result)).toBe(false);
    expect(result.unsupported.join()).not.toContain('Uncertain purchase');
    expect(result.unsupported).toContain('line discounts');
    expect(result.totals.subtotal).toBeNull();
});

it('identifies the purchase field on hold even with payment wording', () => {
    const invoice = structuredClone(fixture);
    invoice.document.field_evidence.push({ source_page: 1, row: 4, field: 'items.unit_price',
        status: 'uncertain', reason: 'faded', raw: 'payment due' });
    const result = read(invoice);
    expect(result.unsupported.join()).toMatch(/Uncertain purchase.*page 1.*line 4.*items.unit_price.*faded/);
    expect(result.sourceReview.at(-1).purchaseHold).toBe(true);
    expect(pendingSourceReview(result)).toBe(true);
});

it('keeps optional uncertain header evidence reviewable without blocking transfer', () => {
    const invoice = structuredClone(fixture);
    invoice.document = { type: 'supplier_invoice', annotations: [], field_evidence: [
        { field: 'document.title', source_page: 1, status: 'unreadable', raw: null },
        { field: 'printed delivery_date', source_page: 1, status: 'unreadable', raw: null },
        { field: 'extra_reference', source_page: 1, status: 'ambiguous', raw: 'SYN-REF-04' },
        { field: 'extra_identifier', source_page: 1, status: 'ambiguous', raw: 'SYN-REF-99' },
        { field: 'table.headings', source_page: 1, status: 'uncertain', raw: 'CODE' },
    ] };

    const result = read(invoice);

    expect(result.sourceReview.map(entry => entry.reviewClassification)).toEqual([
        'needs_review', 'informational', 'needs_review', 'needs_review', 'needs_review',
    ]);
    expect(result.sourceReview[1].field).toBe('printed delivery_date');
    expect(result.sourceReview[1].purchaseHold).toBe(false);
    expect(pendingSourceReview(result)).toBe(false);
    expect(result.unsupported.join(' ')).not.toContain('Uncertain purchase evidence');
});

it('continues to block an unreadable product identifier until its source is checked', () => {
    const invoice = structuredClone(fixture);
    invoice.document = { type: 'supplier_invoice', annotations: [], field_evidence: [
        { field: 'product_code', row: 1, source_page: 1, status: 'unreadable', raw: '03', reason: 'Obscured by a binder ring.' },
    ] };

    const result = read(invoice);

    expect(result.sourceReview[0]).toMatchObject({ reviewClassification: 'blocking', purchaseHold: true });
    expect(pendingSourceReview(result)).toBe(true);
    expect(result.unsupported.join(' ')).toContain('line 1 · product_code · unreadable');
});

it('reconciles the nine-row transcription without an extra discount or implied tax', () => {
    const result = normalizeVisionInvoice({ invoice: fixture, baseCurrency: 'LKR' });
    expect(result.items.map((r) => [r.code, r.description, r.unit, r.quantity, r.grossUnitPrice,
        r.discountPercentage, r.calculated.expectedDiscount, r.netLineTotal])).toEqual(truth.rows);
    expect(result).toMatchObject({ invoiceNumber: truth.invoice, invoiceDate: truth.date, salesOrderNumber: truth.order,
        customerName: truth.customer, customerAddress: truth.address, currencyRaw: truth.currency,
        currencySuggested: '', currency: 'LKR', amendment: null });
    expect(result.document.field_evidence.slice(0, 2).map((e) => e.raw)).toEqual(truth.references);
    expect(result.sourceReview.some((entry) => entry.raw === 'SYN-REF-01')).toBe(true);
    expect(result.items[0].attributes).toMatchObject({ packageQuantity: '50', sizeMm: '20mm', nominal_inches: '1/2"' });
    expect(result.items[8].attributes.weight).toBe('25Gm');
    expect(result.totals).toMatchObject({ printedQuantity: truth.quantity, calculatedQuantity: '41',
        calculatedGrossSubtotal: truth.gross, reportedOverallDiscount: truth.discount,
        calculatedLineDiscount: Number(truth.discount), calculatedNetFromDiscounts: truth.net,
        grandTotal: truth.net, expectedNetGrandDifference: truth.difference, discountScope: 'lines',
        discount: null, tax: truth.vat, additionalCharges: truth.charges });
    expect(result.unsupported).toContain('line discounts');
    expect(pendingSourceReview(result)).toBe(false);
});

it.each(['මුදල් දීමට තිබේ', 'මුදල් ගෙවීමට ඇත', 'මුදල් දී ඇත', 'මුදල් ගෙවා ඇත', 'ණයට', 'මුදල්'])('preserves %s as wording only', (raw) => {
    const invoice = structuredClone(fixture);
    invoice.document.annotations.push({ field: null, raw, kind: 'handwritten', source_page: 1 });
    const result = read(invoice);
    expect(result.paymentInterpretations[0]).toMatchObject({ raw, interpretation: expect.any(String) });
    expect(result.totals.amountPaid).toBeNull();
    expect(result.totals.outstandingBalance).toBeNull();
    expect(result.amendment).toBeNull();
    expect(pendingSourceReview(result)).toBe(false);
});

it('checks reordered tables per page and holds count, leading zero and column conflicts', () => {
    const invoice = structuredClone(fixture);
    invoice.document.tables[0].row_count = 4;
    invoice.document.tables.push({ source_page: 2, row_count: 5, headings: ['RATE', 'UOM', 'DIS%', 'ITEM CODE', 'QTY', 'VALUE'] });
    invoice.processed_pages.push(2);
    invoice.items.slice(4).forEach((r) => { r.source_page = 2; });
    expect(read(invoice).layoutIssues).toEqual([]);
    invoice.document.tables[1].row_count = 6;
    invoice.items[0].product_code = '1';
    invoice.items[5].discount_percentage = null;
    invoice.items[5].discount_amount = '55';
    invoice.financials.total_quantity = '40';
    const result = read(invoice);
    expect(result.layoutIssues).toHaveLength(4);
    expect(result.totals.discountScope).toBe('unresolved');
    expect(result.items[0].layoutConflict).toBe(true);
});

it('keeps an ambiguous footer separate and refuses to use a conflicting printed total as proof', () => {
    const invoice = structuredClone(fixture);
    invoice.financials.amount_candidate = '12.35';
    invoice.financials.grand_total = null;
    expect(read(invoice).totals).toMatchObject({ grandTotal: null, amountCandidate: '12.35', discountScope: 'lines' });
    invoice.financials.grand_total = '2405.05';
    expect(read(invoice).totals).toMatchObject({ expectedNetGrandDifference: '0.70', discountScope: 'lines' });
});

it.each(['Delivery note', 'Goods delivery', 'Purchase return', 'Credit note'])('holds %s', (name) => {
    expect(supplierDocumentHold(classifyInvoiceHeading([name]))).toBeTruthy();
});
