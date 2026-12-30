import { describe, expect, it } from 'vitest';
import base from '../fixtures/invoice-scanner/vision-invoice.json';
import accuracy from '../fixtures/invoice-scanner/vision-accuracy.json';
import { classifyInvoiceHeading, normalizeInvoiceCurrency, normalizeInvoiceUnit, resolveInvoiceUnit, supplierDocumentHold, verifiedPurchaseRateForUnit } from '../../resources/js/invoice-semantics.js';
import { calculateNetPurchaseUnitCost, supportsNativeArnCost, inspectInvoiceFinancialFields, inspectPrintedLineTotals, sumPrintedAmounts } from '../../resources/js/invoice-totals.js';
import { normalizeVisionInvoice } from '../../resources/js/invoice-vision.js';

describe('supplier invoice semantics', () => {
    it('rounds the final net line once and preserves genuine source discrepancies', () => {
        const items = [
            [3, '2767.50', '3735.13'], [4, 2250, '4050.00'], [2, 3150, '2835.00'],
            [3, 2835, '3827.25'], [2, '2542.50', '3434.38'], [1, '3082.50', '1387.13'],
            [2, '1912.50', '1721.25'], [20, 171, '2223.00'],
        ].map(([quantity, grossUnitPrice, netLineTotal], i) =>
            ({ quantity, grossUnitPrice, netLineTotal, discountPercentage: i === 7 ? 35 : 55 }));
        const audit = inspectInvoiceFinancialFields({ items, lineDiscountSummary: '28341.50', grandTotal: '23213.14' });
        expect(audit).toMatchObject({ expectedNetSubtotal: '22068.01', printedLineDifference: '1145.13' });
        expect(audit.issues.filter(i => i.field === 'netLineTotal').map(i => i.expected)).toEqual(['3736.13', '2288.25']);
        expect(audit.issues).toContainEqual(expect.objectContaining({ field: 'invoiceLineDiscountSummary', expected: '25451.99' }));
        expect(items[0].netLineTotal).toBe('3735.13');
        expect(calculateNetPurchaseUnitCost(items[5])).toMatchObject({ supported: true, unitCost: '1387.125' });
        expect(calculateNetPurchaseUnitCost(items[6])).toMatchObject({ supported: true, unitCost: '860.625' });
        expect(calculateNetPurchaseUnitCost({ ...items[5], netLineTotal: '1387.12' }).supported).toBe(false);
        const corrected = items.map((item, i) => ({ ...item, netLineTotal: audit.calculatedLines[i].expectedNet }));
        expect(inspectInvoiceFinancialFields({ items: corrected, lineDiscountSummary: '25451.99', grandTotal: '22068.01' }).issues).toEqual([]);
    });

    it('rejects native ARN net unit rates that native decimal fields cannot represent', () => {
        for (const unitCost of ['1245.375', '1144.125', '1387.125', '860.625']) {
            const cost = calculateNetPurchaseUnitCost({ quantity: 2, grossUnitPrice: unitCost });
            expect(cost.supported).toBe(true);
            expect(supportsNativeArnCost(cost)).toBe(false);
        }
    });

    it('allows exact two-decimal ARN costs only when the printed total agrees', () => {
        const row = { quantity: 2, grossUnitPrice: '100.50', discountPercentage: 10 };
        expect(supportsNativeArnCost(calculateNetPurchaseUnitCost({ ...row, netLineTotal: '180.90' }))).toBe(true);
        expect(supportsNativeArnCost(calculateNetPurchaseUnitCost({ ...row, netLineTotal: '180.91' }))).toBe(false);
    });

    it('does not accept row 5 at the stale 2282.25 amount', () => {
        const row = { quantity: 2, grossUnitPrice: 2542.50, netLineTotal: '2288.25', discountPercentage: 55 };
        const audit = inspectInvoiceFinancialFields({ items: [row], lineDiscountSummary: '2796.75', grandTotal: '2288.25' });
        expect(audit.issues).toEqual([]);
        expect(calculateNetPurchaseUnitCost(row)).toMatchObject({ supported: true, unitCost: '1144.125', netLineTotal: '2288.25' });

        const stale = { ...row, netLineTotal: '2282.25' };
        const staleAudit = inspectInvoiceFinancialFields({ items: [stale], lineDiscountSummary: '2796.75', grandTotal: '2288.25' });
        expect(staleAudit.issues.some(issue => issue.field === 'netLineTotal')).toBe(true);
    });

    it('classifies cash and credit invoices while retaining delivery-note and catalogue holds', () => {
        expect(classifyInvoiceHeading(['CASH INVOICE', 'Supplier name'])).toEqual({ type: 'cash_invoice', title: 'CASH INVOICE' });
        expect(classifyInvoiceHeading(['CREDIT INVOICE', 'Supplier name'])).toEqual({ type: 'credit_invoice', title: 'CREDIT INVOICE' });
        expect(supplierDocumentHold({ type: 'cash_invoice' })).toBeNull();
        expect(supplierDocumentHold({ type: 'credit_invoice' })).toBeNull();
        expect(supplierDocumentHold({ type: 'delivery_note' })).toContain('delivery note');
        expect(classifyInvoiceHeading(['This Document is not an invoice']).type).toBe('unknown');
    });

    it('normalizes Sri Lankan rupee markers when the configured currency is LKR and preserves conflicts', () => {
        for (const raw of ['Rs', 'Rs.', 'RS', 'Rs. Cts.', 'Rupees', 'LKR', 'රුපියල්']) {
            expect(normalizeInvoiceCurrency({ raw, baseCurrency: 'LKR' }).code).toBe('LKR');
        }
        expect(normalizeInvoiceCurrency({ raw: 'Rs. Cts.', code: 'LKR', baseCurrency: 'LKR' }))
            .toEqual({ raw: 'Rs. Cts.', code: 'LKR' });
        expect(normalizeInvoiceCurrency({ raw: 'රුපියල්', baseCurrency: 'LKR' }).code).toBe('LKR');
        expect(normalizeInvoiceCurrency({ raw: 'Rs.', code: 'LKR' })).toEqual({ raw: 'Rs.', code: '' });
        expect(normalizeInvoiceCurrency({ raw: 'Rs.', code: 'LKR', baseCurrency: 'LKR' }).code).toBe('LKR');
        expect(normalizeInvoiceCurrency({ raw: 'Rs', supplierPhone: '+94 00 000 0000' })).toEqual({
            raw: 'Rs', code: '', suggestedCode: 'LKR',
        });

        expect(normalizeInvoiceCurrency({ raw: 'LKR' }).code).toBe('LKR');
        expect(normalizeInvoiceCurrency({ raw: 'Rs.', code: 'PKR', supplierAddress: 'Colombo' }).code).toBe('');
        expect(normalizeInvoiceCurrency({ raw: 'Rs.', code: 'USD', baseCurrency: 'LKR' }).code).toBe('');
        expect(normalizeInvoiceCurrency({ raw: 'Sri Lankan rupees' }).code).toBe('LKR');
    });

    it('converts only verified purchase rates to the selected POS unit', () => {
        const product = {
            cost_price: 54,
            last_cost: 54,
            po_item: { unit_cost: 1125, unit_factor: 50 },
            units: [{ id: 8, name: 'Packet', factor: 50 }],
        };
        expect(verifiedPurchaseRateForUnit(product, '8')).toBe(1125);
        expect(verifiedPurchaseRateForUnit({ last_cost: 54, units: product.units }, '8')).toBe(2700);
        expect(verifiedPurchaseRateForUnit({ cost_price: 54, units: product.units }, '8')).toBeNull();
        expect(verifiedPurchaseRateForUnit({ last_cost: null, units: product.units }, '8')).toBeNull();
        expect(verifiedPurchaseRateForUnit(product, 'missing')).toBeNull();
    });

    it('calculates discounted GRN cost in decimal-safe cents and rejects unreconciled lines', () => {
        expect(calculateNetPurchaseUnitCost({
            quantity: 2, grossUnitPrice: 2500, discountPercentage: 55, lineTotal: 2250,
        })).toMatchObject({
            supported: true, unitCost: '1125.00', grossLineTotal: '5000.00',
            discountAmount: '2750.00', netLineTotal: '2250.00',
        });
        expect(calculateNetPurchaseUnitCost({
            quantity: 2, grossUnitPrice: 2500, discount: 2750, lineTotal: 2250,
        }).supported).toBe(true);
        expect(calculateNetPurchaseUnitCost({
            quantity: 2, grossUnitPrice: 2500, discountPercentage: 55, lineTotal: 2253,
        }).supported).toBe(false);
    });

    it('keeps the nine-row payment-note fixture intact and exposes its line discrepancy', async () => {
        const fixture = (await import('../fixtures/invoice-scanner/vision-nine-row-reconciliation.json')).default;
        const data = structuredClone(base);
        data.invoice.currency = null;
        data.invoice.currency_raw = 'Rs. Cts.';
        data.items = fixture.items.map((row, index) => ({
            ...structuredClone(base.items[0]),
            row_number: index + 1,
            product_code: row.product_code,
            description: row.description,
            quantity: row.quantity,
            unit_price: row.unit_price,
            gross_unit_price: row.gross_unit_price,
            discount_percentage: row.discount_percentage,
            discount_amount: row.discount_amount,
            line_total: row.line_total,
            gross_line_total: row.gross_unit_price,
        }));
        data.financials = {
            ...data.financials,
            subtotal: fixture.financials.gross_subtotal,
            subtotal_label: 'Gross subtotal',
            discount: null,
            total_discount: fixture.financials.total_discount,
            total_discount_label: 'Total discount',
            grand_total: fixture.financials.grand_total,
        };
        data.document = {
            type: 'supplier_invoice',
            tables: [{ source_page: 1, row_count: 9, headings: ['Product code', 'Description', 'Qty', 'Rate', 'Discount %', 'Amount'] }],
            annotations: [{ kind: 'handwritten', field: 'payment_note', raw: fixture.payment_note, source_page: 1 }],
            field_evidence: [],
        };
        data.payment = { method: null, amount_paid: null, outstanding_balance: null, credit_days: null };
        const normalized = normalizeVisionInvoice({ invoice: data, baseCurrency: 'LKR' });
        const audit = inspectInvoiceFinancialFields({
            items: normalized.items.map((row) => ({
                quantity: row.quantity,
                grossUnitPrice: row.grossUnitPrice,
                unitPrice: row.grossUnitPrice,
                discountPercentage: row.discountPercentage,
                discount: row.discount,
                lineTotal: row.lineTotal,
            })),
            subtotal: normalized.totals.subtotal,
            subtotalBasis: 'gross',
            lineDiscountSummary: normalized.totals.calculatedLineDiscount,
            grandTotal: normalized.totals.grandTotal,
        });
        expect(fixture.items).toHaveLength(9);
        expect(normalized.items).toHaveLength(9);
        expect(normalized.currency).toBe('LKR');
        expect(normalized.currencyRaw).toBe('Rs. Cts.');
        expect(normalized.paymentNotes).toEqual([]);
        expect(normalized.requiresPaymentVerification).toBe(false);
        expect(normalized.amendment).toBeNull();
        expect(normalized.unsupported).not.toContain('Document markings or proposed amendments require separate document review');
        expect(audit.expectedNetSubtotal).toBe('2405.75');
        expect(audit.printedLineSubtotal).toBe('2406.05');
        expect(audit.printedLineDifference).toBe('0.30');
        expect(audit.expectedNetGrandDifference).toBe('0.00');
        expect(audit.issues).toContainEqual(expect.objectContaining({
            index: 0, field: 'lineTotal', expected: '247.50',
        }));
    });

    it('matches supplier unit aliases without converting a packet to one piece', () => {
        expect(['PKT', 'PACK', 'PACKET', 'NOS', 'NO', 'PIECES', 'BX', 'BAGS', 'KGS', 'MTR', 'LTR', 'DOS']
            .map(normalizeInvoiceUnit)).toEqual(['pack', 'pack', 'pack', 'pcs', 'pcs', 'pcs', 'box', 'bag', 'kg', 'm', 'l', 'dozen']);
        const line = { quantity: 2, unit: 'PKT', packageSize: '50 pcs per packet' };
        expect(resolveInvoiceUnit(line, { unit: 'pcs' })).toBeNull();
        expect(resolveInvoiceUnit(line, { unit: 'pcs', units: [{ id: 1, name: 'pack', factor: 25 }] })).toBeNull();
        expect(resolveInvoiceUnit(line, { unit: 'pcs', units: [{ id: 2, name: 'pack', factor: 50 }] })).toBe('2');
        expect(resolveInvoiceUnit({ unit: 'NO' }, { unit: 'pcs' })).toBe('');
        expect(resolveInvoiceUnit({ unit: 'BOX' }, {
            unit: 'pcs', units: [{ id: 1, name: 'box', factor: 8 }, { id: 2, name: 'BX', factor: 12 }],
        })).toBeNull();
    });

    it('normalizes supplier-unit aliases without treating tins as cans', () => {
        expect(['Pcs', 'Pieces', 'Lengths', 'Rolls', 'Tins'].map(normalizeInvoiceUnit))
            .toEqual(['pcs', 'pcs', 'length', 'roll', 'tin']);
        expect(resolveInvoiceUnit({ unit: 'Tins' }, { unit: 'Tin' })).toBe('');
        expect(resolveInvoiceUnit({ unit: 'Tins' }, { unit: 'Can' })).toBeNull();
    });

    it('keeps printed and handwritten evidence and never reassigns a mislabeled subtotal to a discount', () => {
        const data = {
            ...base,
            supplier: { ...base.supplier, ...accuracy.supplier },
            invoice: { ...base.invoice, ...accuracy.invoice },
            financials: { ...base.financials, ...accuracy.financials },
            items: accuracy.items.map((row) => ({ ...base.items[0], ...row })),
            processed_pages: accuracy.processed_pages,
        };
        const result = normalizeVisionInvoice({ invoice: data, diagnostics: { provider: 'groq' } });
        expect(result.supplierName).toBe('');
        expect(result.currency).toBe('');
        expect(result.currencyRaw).toBe('Rs.');
        expect(result.items.map((row) => [row.code, row.sourcePage, row.unitPrice, row.lineTotal]))
            .toEqual([['SYN-ACCURACY-01', 1, 10, 18], ['SYN-ACCURACY-02', 2, 145, 9]]);
        expect(result.items[0]).toMatchObject({ grossUnitPrice: 10, grossLineTotal: 20, discountPercentage: 10, discount: 2 });
        expect(result.totals.discount).toBeNull();
        expect(result.totals.grandTotal).toBe(27);
        expect(result.requiresHandwrittenVerification).toBe(false);
        expect(result.unsupported).not.toContain('gross-to-net line adjustments');
        expect(JSON.parse(result.rawText).financials).toMatchObject({ discount: 29, handwritten_total: 26.98 });
    });

    it('reports signed differences and detects price/total confusion with decimal arithmetic', () => {
        const audit = inspectPrintedLineTotals({
            rows: ['10.10', '20.20'], subtotal: '30.30', discount: 0, grandTotal: '30.50', tax: 0, charges: 0,
            rowAmounts: [{ quantity: '2.000', price: '10.10', total: '10.10', discount: null, tax: null }],
        });
        expect(audit.blocks).toBe(true);
        expect(audit.messages.join(' ')).toMatch(/20\.20.*-0\.20/);
        expect(sumPrintedAmounts(null, null)).toBeNull();
        expect(sumPrintedAmounts('0.105', '0.205')).toBe(0.32);
    });

    it('does not compare an overall gross discount against the smaller printed net line total', () => {
        const audit = inspectPrintedLineTotals({
            rows: ['2405.75'], subtotal: '5135.00', discount: '2729.25', grandTotal: '2405.75',
            tax: null, charges: null,
            rowAmounts: [{
                quantity: '1', price: '2405.75', grossPrice: '5135.00', total: '2405.75',
                discount: '2729.25', tax: null,
            }],
        });
        expect(audit.blocks).toBe(false);
        expect(audit.messages).not.toContain('Check the reported discount: it equals or exceeds the calculated gross line amounts.');
        expect(audit.messages.join(' ')).not.toContain('sum of the printed line totals');
    });

    it('keeps a line-discount heading out of the editable invoice discount', () => {
        const data = structuredClone(base);
        data.financials.discount = 20;
        data.financials.discount_label = 'Total line discount';
        data.financials.subtotal_label = 'Subtotal before line discounts';
        const result = normalizeVisionInvoice({ invoice: data });
        expect(result.totals.discount).toBeNull();
        expect(result.totals.subtotal).toBe(870);
        expect(JSON.parse(result.rawText).financials.discount).toBe(20);
    });
});
