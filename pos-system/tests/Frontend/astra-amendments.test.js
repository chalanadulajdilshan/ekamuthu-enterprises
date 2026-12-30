import { describe, expect, it } from 'vitest';
import { createCanvas } from '@napi-rs/canvas';
import base from '../fixtures/invoice-scanner/vision-invoice.json';
import { cropInvoiceEvidence } from '../../resources/js/invoice-evidence-image.js';
import { normalizeInvoiceCurrency, resolveInvoiceUnit } from '../../resources/js/invoice-semantics.js';
import { normalizeVisionInvoice, pendingSourceReview } from '../../resources/js/invoice-vision.js';

function example() {
    const invoice = structuredClone(base);
    const mark = { kind: 'handwritten', source_page: 1, association_uncertain: false, alternatives: [] };
    invoice.document = { type: 'supplier_invoice', field_evidence: [], annotations: [
        { ...mark, field: 'deduction', raw: 'less 12.55', candidate: '12.55' },
    ] };
    Object.assign(invoice.items[0], {
        quantity: '3', unit_price: '12.55', net_line_total: '37.65', line_total: '37.65',
        gross_unit_price: '12.55', net_unit_price: '12.55',
        annotations: [{ ...mark, field: 'quantity_deduction', raw: 'remove 1', candidate: '1' }],
    });
    Object.assign(invoice.financials, {
        subtotal: '37.65', grand_total: '37.65', handwritten_total: '25.10', handwritten_discount: '12.55',
    });
    return invoice;
}

describe('Astra source review', () => {
    it('keeps RS. CTS. unconfirmed even with a local supplier address', () => {
        expect(normalizeInvoiceCurrency({ raw: 'RS. CTS.', supplierAddress: 'Colombo, Sri Lanka' })).toEqual({
            code: '', suggestedCode: 'LKR', raw: 'RS. CTS.',
        });
        expect(normalizeInvoiceCurrency({ raw: 'RS. CTS.' })).toEqual({ code: '', raw: 'RS. CTS.' });
        expect(normalizeInvoiceCurrency({ raw: 'RS. CTS.', customerAddress: 'Colombo, Sri Lanka' })).toEqual({
            code: '', suggestedCode: 'LKR', raw: 'RS. CTS.',
        });
        expect(normalizeInvoiceCurrency({ raw: 'RS. CTS.', code: 'USD', supplierAddress: 'Colombo, Sri Lanka' })).toEqual({
            code: '', raw: 'RS. CTS.',
        });
    });

    it('calculates a full row cancellation separately from an invoice discount', () => {
        const invoice = structuredClone(base);
        invoice.items = [
            { ...invoice.items[0], quantity: '1', unit_price: '3540.00', gross_unit_price: '3540.00',
                gross_line_total: '3540.00', net_unit_price: '2655.00', net_line_total: '2655.00',
                discount_percentage: '25', discount_amount: '885.00', line_total: '2655.00', annotations: [] },
            { ...invoice.items[0], quantity: '6', unit_price: '746.25', gross_unit_price: '995.00',
                gross_line_total: '5970.00', net_unit_price: '746.25', net_line_total: '4477.50',
                discount_percentage: '25', discount_amount: '1492.50', line_total: '4477.50', annotations: [] },
            { ...invoice.items[0], quantity: '3', unit_price: '1875.00', gross_unit_price: '1875.00',
                gross_line_total: '5625.00', net_unit_price: '1406.25', net_line_total: '4218.75',
                discount_percentage: '25', discount_amount: '1406.25', line_total: '4218.75', annotations: [] },
        ];
        invoice.items[1].annotations = [
            { kind: 'proposed_exclusion', field: 'row', source_page: 1,
                raw: 'exclude row 2', association_uncertain: false, alternatives: [] },
            { kind: 'crossed_out', field: 'row', raw: 'row crossed out', source_page: 1,
                association_uncertain: false, alternatives: [] },
            { kind: 'handwritten', field: 'quantity_deduction', raw: 'remove six', candidate: '6', source_page: 1,
                association_uncertain: false, alternatives: [] },
            { kind: 'handwritten', field: 'deduction', raw: '4477.50', candidate: '4477.50', source_page: 1,
                association_uncertain: false, alternatives: [] },
        ];
        invoice.financials.grand_total = '11351.25';
        invoice.financials.discount = '3783.75';
        invoice.financials.total_discount = '3783.75';
        invoice.financials.subtotal = '15135.00';
        invoice.financials.handwritten_total = '6873.75';
        const result = normalizeVisionInvoice({ invoice });
        expect(result.amendment).toMatchObject({
            status: 'calculated', deduction: 4477.5, printedTotal: '11351.25', proposedTotal: 6873.75,
            originalGrossSubtotal: '15135.00', originalLineDiscounts: '3783.75',
            grossDeduction: 5970, discountDeduction: 1492.5,
            proposedGrossSubtotal: 9165, proposedLineDiscounts: 2291.25,
            handwrittenTotal: '6873.75', handwrittenDifference: 0, reviewStatus: 'matches',
        });
        expect(pendingSourceReview(result)).toBe(true);
    });
    it('counts a deduction once and never authorizes changes through confirmation', () => {
        const invoice = example();
        const result = normalizeVisionInvoice({ invoice });
        expect(result.amendment).toMatchObject({ deduction: 12.55, proposedTotal: 25.1 });
        expect(result.sourceReview[1]).toMatchObject({ proposedQuantity: '2', proposedLine: '25.10' });
        expect(result.items[0].quantity).toBe('3');
        expect(result.totals.grandTotal).toBe('37.65');
        expect(result.financialWarnings.filter((warning) => /^Handwritten (?:total|discount):/i.test(warning))).toEqual([]);
        expect(result.financialWarnings.some((warning) =>
            /^Handwritten (?:total|discount): .*printed (?:grand )?(?:total|discount)/i.test(warning))).toBe(false);
        expect(pendingSourceReview(result)).toBe(true);
        result.sourceReview.forEach((entry) => { entry.checked = true; });
        result.amendment.reviewed = true;
        expect(pendingSourceReview(result)).toBe(false);
        result.amendment.reviewed = false;
        expect(pendingSourceReview(result)).toBe(true);
        expect(result.unsupported.join()).toMatch(/separate document review/);
        expect(invoice.items[0].annotations[0]).not.toHaveProperty('deduction');
    });

    it('keeps handwritten Item Master codes and selling prices separate from printed purchase fields', () => {
        const invoice = example();
        invoice.items[0].annotations = [
            { kind: 'handwritten', field: 'internal_product_code', raw: 'POS 0042',
                candidate: '0042', alternatives: [], association_uncertain: false, source_page: 1 },
            { kind: 'handwritten', field: 'selling_price', raw: 'sell 19.95',
                candidate: '19.95', alternatives: ['19.50'], association_uncertain: false, source_page: 1 },
        ];
        invoice.document.field_evidence = [
            { field: 'internal_product_code', row: 1, raw: '0042', source_page: 1,
                status: 'visible', alternatives: [], reason: 'Handwritten internal code' },
        ];
        const result = normalizeVisionInvoice({ invoice });
        expect(result.items[0].code).toBe(invoice.items[0].product_code);
        expect(result.items[0].handwrittenInternalCodes).toMatchObject([{ candidate: '0042' }]);
        expect(result.items[0].handwrittenSellingPrices).toMatchObject([{ candidate: '19.95', alternatives: ['19.50'] }]);
        expect(result.sourceReview.find((entry) => entry.field === 'internal_product_code').printed).toBeNull();
        expect(pendingSourceReview(result)).toBe(true);
        result.sourceReview.forEach((entry) => {
            if (entry.reviewClassification === 'informational') entry.checked = false;
        });
        expect(pendingSourceReview(result)).toBe(true);
    });

    it.each([{ association_uncertain: true }, { alternatives: ['2'] }, { candidate: null },
        { candidate: '3' }, { candidate: '0.5' }])('holds ambiguous or conflicting changes %o', (patch) => {
        const invoice = example();
        Object.assign(invoice.items[0].annotations[0], patch);
        expect(normalizeVisionInvoice({ invoice }).amendment.status).toBe('unresolved');
    });

    it('preserves a competing footer instead of picking a matching quantity', () => {
        const invoice = example();
        invoice.financials.handwritten_total = '30';
        invoice.items[0].annotations[0].field = 'quantity';
        invoice.items[0].annotations[0].candidate = '2';
        const result = normalizeVisionInvoice({ invoice });
        expect(result.financialWarnings.join()).toContain('differs from');
        expect(result.amendment.proposedTotal).toBe(25.1);
    });

    it('normalizes DOZ and NOS only against existing POS units', () => {
        expect(resolveInvoiceUnit({ unit: 'DOZ' }, { unit: 'dozen' })).toBe('');
        expect(resolveInvoiceUnit({ unit: 'NOS' }, { unit: 'pcs' })).toBe('');
        expect(resolveInvoiceUnit({ unit: 'DOZ' }, { unit: 'pcs' })).toBeNull();
    });

    it('distinguishes a weight on a bag from a verified piece conversion', () => {
        const line = { unit: 'bag', packageSize: '50 kg' };
        expect(resolveInvoiceUnit(line, { unit: 'Bags' })).toBe('');
        expect(resolveInvoiceUnit(line, { unit: 'kg' })).toBeNull();
        expect(resolveInvoiceUnit(line, { unit: 'bag', units: [{ name: 'BAG', id: 8, factor: 2 }] })).toBeNull();
        expect(resolveInvoiceUnit({ unit: 'DOZ' }, { unit: 'Dozen' })).toBe('');
        expect(resolveInvoiceUnit({ unit: 'BAG', packageSize: '12 pieces' }, { unit: 'bag' })).toBeNull();
    });

    it('keeps coloured ink and the source pixels intact during optional crop processing', () => {
        const source = createCanvas(100, 80);
        const ctx = source.getContext('2d');
        ctx.fillStyle = '#999999';
        ctx.fillRect(0, 0, 100, 80);
        ctx.fillStyle = '#102090';
        ctx.fillRect(20, 20, 60, 40);
        const original = source.toBuffer('image/png');
        const region = { left: 0, right: 100, top: 0, bottom: 100 };
        const copy = cropInvoiceEvidence(source, createCanvas, region, true, true, 5);
        expect(copy.width).toBe(200);
        const [red, , blue] = copy.getContext('2d').getImageData(100, 80, 1, 1).data;
        expect(blue).toBeGreaterThan(red);
        expect(source.toBuffer('image/png')).toEqual(original);
    });
});
