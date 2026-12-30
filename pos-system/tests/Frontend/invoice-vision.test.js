import { describe, expect, it } from 'vitest';
import fixture from '../fixtures/invoice-scanner/vision-invoice.json';
import { normalizeVisionInvoice, pendingSourceReview } from '../../resources/js/invoice-vision.js';
import { compareIndependentReading } from '../../resources/js/invoice-visual-review.js';
import { inspectInvoiceFinancialFields } from '../../resources/js/invoice-totals.js';

function nineRowDiscountInvoice() {
    const invoice = structuredClone(fixture);
    invoice.document = { type: 'supplier_invoice', annotations: [], field_evidence: [] };
    invoice.items = Array.from({ length: 9 }, (_, index) => {
        const gross = index < 8 ? '500.00' : '400.00';
        const rate = index < 8 ? '55' : '35';
        const discount = Number(gross) * Number(rate) / 100;
        const net = Number(gross) - discount;
        return {
            ...fixture.items[0],
            row_number: index + 1,
            product_code: `SYN-${String(index + 1).padStart(2, '0')}`,
            description: `Synthetic hardware item ${index + 1}`,
            source_text: `Synthetic hardware item ${index + 1} ${gross} ${rate}% ${net.toFixed(2)}`,
            quantity: '1',
            unit_price: gross,
            gross_unit_price: gross,
            gross_line_total: gross,
            discount_percentage: rate,
            discount_amount: null,
            line_total: net.toFixed(2),
            net_line_total: net.toFixed(2),
            annotations: [],
        };
    });
    invoice.financials.subtotal = null;
    invoice.financials.discount = null;
    invoice.financials.total_discount = '2340.00';
    invoice.financials.line_discounts = null;
    invoice.financials.grand_total = null;
    invoice.financials.discount_label = 'Total discount';
    invoice.financials.subtotal_label = null;
    invoice.financials.grand_total_label = null;
    return invoice;
}

function archivedSyntheticInvoice() {
    const invoice = structuredClone(fixture);
    const rows = [
        ['SYN-DUP-001', 'Sample faucet socket 20mm 1/2" 50 NOS', 'PKT', '50 NOS', '3', '315', '50', '472.50'],
        ['SYN-ITEM-002', 'Sample adhesive 25Gm', 'NOS', '25Gm', '40', '18', '35', '468.00'],
        ['SYN-ITEM-003', 'Sample elbow 32mm 1" 25 NOS', 'PKT', '25 NOS', '5', '307.5', '55', '691.88'],
        ['SYN-ITEM-004', 'Sample socket 32mm 1" 25 NOS', 'PKT', '25 NOS', '4', '262.5', '55', '472.50'],
        ['SYN-ITEM-005', 'Sample socket 20mm 1/2" 50 NOS', 'PKT', '50 NOS', '5', '250', '55', '562.50'],
        ['SYN-ITEM-006', 'Sample elbow 20mm 1/2" 50 NOS', 'PKT', '50 NOS', '4', '270', '55', '486.00'],
        ['SYN-ITEM-007', 'Sample socket 63mm 2" 15 NOS', 'PKT', '15 NOS', '1', '212.5', '50', '106.25'],
        ['SYN-DUP-001', 'Sample valve socket 20mm 1/2" 50 NOS', 'PKT', '50 NOS', '2', '350', '55', '315.00'],
        ['SYN-ITEM-009', 'Sample elbow 63mm 2" 15 NOS', 'PKT', '15 NOS', '3', '343.5', '55', '463.53'],
    ];
    invoice.supplier.name = 'Example Hardware Supply';
    invoice.invoice.number = 'SYN-INV-ARCHIVE-01';
    invoice.document = {
        type: 'supplier_invoice',
        annotations: [],
        field_evidence: [],
        tables: [{
            source_page: 1,
            headings: ['CODE', 'DESCRIPTION', 'UNIT', 'QUANTITY', 'RATE', 'DIS%', 'AMOUNT'],
            row_count: 9,
        }],
    };
    invoice.items = rows.map(([code, description, unit, packageSize, quantity, grossUnitPrice, discountPercentage, netLineTotal], index) => ({
        ...fixture.items[0],
        row_number: index + 1,
        source_page: 1,
        product_code: code,
        barcode: null,
        description,
        brand: 'Sample Brand',
        unit,
        package_size: packageSize,
        source_text: `${code} ${description} ${unit} ${quantity} ${grossUnitPrice} ${discountPercentage} ${netLineTotal}`,
        quantity,
        unit_price: null,
        gross_unit_price: grossUnitPrice,
        net_unit_price: null,
        gross_line_total: null,
        net_line_total: netLineTotal,
        line_total: null,
        discount_percentage: discountPercentage,
        discount_amount: null,
        tax_percentage: null,
        tax_amount: null,
        annotations: [],
        requires_review: index === 0 || index === 7 || index === 8,
    }));
    invoice.financials = {
        subtotal: null,
        discount: null,
        total_discount: '4905.75',
        line_discounts: null,
        vat: null,
        other_tax: null,
        delivery: null,
        additional_charges: null,
        rounding: null,
        grand_total: '4038.16',
        handwritten_total: null,
        handwritten_discount: null,
        total_quantity: '27.00',
        total_discount_label: 'Total Discount Amount:',
        subtotal_label: null,
        discount_label: null,
        grand_total_label: null,
    };
    invoice.payment = { method: null, amount_paid: null, outstanding_balance: null, credit_days: null };
    invoice.warnings = [
        'Product code SYN-DUP-001 appears on rows 1 and 8 with different descriptions.',
        'Printed total quantity 27.00 matches the PKT quantities only; the document also contains 40.00 NOS.',
        'Row 9 printed amount 463.53 differs from 463.73 calculated using the printed quantity, rate and discount percentage.',
    ];
    invoice.unreadable_pages = [];
    invoice.unreadable_fields = [];
    return invoice;
}

describe('AI invoice normalization', () => {
    it('reconciles the archived synthetic invoice without making its line discount or quantity discrepancy a blocker', () => {
        const result = normalizeVisionInvoice({ invoice: archivedSyntheticInvoice() });

        expect(result.items).toHaveLength(9);
        expect(result.totals).toMatchObject({
            calculatedGrossSubtotal: '8525.50',
            calculatedLineDiscount: 4487.14,
            calculatedNetFromDiscounts: '4038.36',
            printedLineSubtotal: '4038.16',
            printedLineDifference: '-0.20',
            expectedNetGrandDifference: '0.20',
            discountScope: 'lines',
        });
        expect(result.items[8].calculated).toMatchObject({
            gross: '1030.50',
            expectedDiscount: '566.77',
            expectedNet: '463.73',
            printedNet: '463.53',
        });
        expect(result.layoutIssues).toContain('Printed total quantity differs from the extracted quantities. Check the quantity column.');
        expect(result.unsupported.join(' ')).not.toMatch(/line discounts|gross-to-net|printed total quantity/i);
    });
    it('preserves universal supplier and transaction header evidence', () => {
        const invoice = structuredClone(fixture);
        invoice.supplier.website = 'https://example.test';
        invoice.supplier.registration_number = 'SYN-REG-12345';
        invoice.customer.vat_number = 'SYN-VAT-001';
        invoice.invoice.customer_reference = 'SYN-CUSTOMER-REF-01';
        invoice.invoice.sales_order_number = 'SYN-SO-001';
        invoice.invoice.delivery_date = '2026-12-20';
        invoice.invoice.delivery_date_raw = '20/12/2026';
        invoice.invoice.sales_representative = 'Alex Example';
        invoice.invoice.sales_representative_phone = '+1 555 010 1234';
        const result = normalizeVisionInvoice({ invoice });
        expect(result).toMatchObject({
            supplierWebsite: 'https://example.test',
            supplierRegistrationNumber: 'SYN-REG-12345',
            customerVatNumber: 'SYN-VAT-001',
            customerReference: 'SYN-CUSTOMER-REF-01',
            salesOrderNumber: 'SYN-SO-001',
            deliveryDate: '2026-12-20',
            deliveryDateRaw: '20/12/2026',
            salesRepresentative: 'Alex Example',
            salesRepresentativePhone: '+1 555 010 1234',
        });
    });
    it('ignores selling-price handwriting and retains competing crop readings', () => {
        const invoice = structuredClone(fixture);
        invoice.items[0].annotations = [{ kind: 'handwritten', field: 'selling_price', raw: '999.00', source_page: 1 }];
        const result = normalizeVisionInvoice({ invoice });
        expect(result.items[0].unitPrice).toBe(invoice.items[0].unit_price);
        expect(result.unsupported.join(' ')).not.toMatch(/Document markings/);
        expect(result.sourceReview.map((entry) => entry.field)).toEqual(['selling_price']);
        const crop = { status: 'visible', sufficient_context: true, human_review_required: false, value: '2,787.50' };
        expect(compareIndependentReading('2,767.50', crop)).toMatch(/disagree/);
        expect(compareIndependentReading('2,767.50', { ...crop, human_review_required: true })).toMatch(/disagree/);
        expect(compareIndependentReading('2,787.50', crop)).toMatch(/confirmation still required/);
        expect(compareIndependentReading('2,787.50', { ...crop, sufficient_context: false })).toMatch(/human review/);
        expect(compareIndependentReading('0042', { ...crop, value: '042' })).toMatch(/disagree/);
    });
    it('ignores harmless handwriting without requiring per-reading confirmation', () => {
        const invoice = structuredClone(fixture);
        invoice.document = { type: 'supplier_invoice', annotations: [], field_evidence: [] };
        invoice.document.annotations = [
            { kind: 'handwritten', field: 'delivery_date', raw: 'Next Tuesday', source_page: 1 },
            { kind: 'handwritten', field: 'note', raw: 'Call before delivery', source_page: 1 },
        ];
        invoice.document.field_evidence = [
            { field: 'handwritten_delivery_date', status: 'uncertain', raw: '30/11',
                source_page: 1, alternatives: [], reason: 'Handwritten date' },
        ];
        invoice.items[0].annotations = [
            { kind: 'handwritten', field: 'internal_product_code', raw: 'INT-01', source_page: 1 },
            { kind: 'handwritten', field: 'selling_price', raw: '250.00', source_page: 1 },
        ];
        const result = normalizeVisionInvoice({ invoice });
        expect(result.sourceReview.map((entry) => entry.field)).toEqual(['internal_product_code', 'selling_price']);
        expect(pendingSourceReview(result)).toBe(false);
        expect(result.unsupported).not.toContain('Document markings or proposed amendments require separate document review');
        expect(result.financialWarnings).toEqual([]);
        expect(result.items[0].unitPrice).toBe(fixture.items[0].unit_price);
    });
    it('ignores Sinhala payment notes', () => {
        const invoice = structuredClone(fixture);
        invoice.document = { type: 'supplier_invoice', annotations: [
            { kind: 'handwritten', field: 'payment_note', raw: 'මුදල් දීමට තිබේ', source_page: 1 },
        ], field_evidence: [] };
        const result = normalizeVisionInvoice({ invoice });
        expect(result.paymentNotes).toEqual([]);
        expect(result.sourceReview).toEqual([]);
        expect(pendingSourceReview(result)).toBe(false);
    });
    it.each([
        { kind: 'handwritten', field: null, raw: 'මුදල් දීමට තිබේ.' },
        { kind: 'handwritten', field: 'note', raw: 'මුදල් ගෙවීමට තිබෙනවා!' },
        { kind: 'handwritten', field: 'informational_note', raw: 'Payment is due; settle later.' },
    ])('ignores clear payment wording without inventing payment facts: %o', (annotation) => {
        const invoice = structuredClone(fixture);
        invoice.document = { type: 'supplier_invoice', annotations: [ { ...annotation, source_page: 1 } ], field_evidence: [] };
        const result = normalizeVisionInvoice({ invoice });
        expect(result.paymentNotes).toEqual([]);
        expect(result.amendment).toBeNull();
        expect(result.unsupported).not.toContain('Document markings or proposed amendments require separate document review');
        expect(result.paymentSuggestion).toBe('Credit');
        expect(result.totals.amountPaid).toBe(fixture.payment.amount_paid);
        expect(result.totals.outstandingBalance).toBe(fixture.payment.outstanding_balance);
        expect(pendingSourceReview(result)).toBe(false);
    });
    it('ignores payment notes in document field evidence and item annotations', () => {
        const fromField = structuredClone(fixture);
        fromField.document = { type: 'supplier_invoice', annotations: [], field_evidence: [
            { field: 'annotation', status: 'ambiguous', raw: 'මුදල් දීමට තිබේ !', source_page: 1 },
        ] };
        const fromItem = structuredClone(fixture);
        fromItem.items[0].annotations = [{
            kind: 'handwritten', field: null, raw: 'මුදල් ගෙවීමට තිබෙනවා; later', source_page: 1,
        }];
        for (const invoice of [fromField, fromItem]) {
            const result = normalizeVisionInvoice({ invoice });
            expect(result.paymentNotes).toEqual([]);
            expect(result.amendment).toBeNull();
            expect(pendingSourceReview(result)).toBe(false);
            expect(result.unsupported).not.toContain('Uncertain purchase evidence requires separate document review');
        }
    });
    it('ignores handwriting that appears to change a purchase', () => {
        const invoice = structuredClone(fixture);
        invoice.items[0].annotations = [{
            kind: 'handwritten', field: 'quantity_deduction', candidate: '1', raw: 'මුදල් one less',
            source_page: 1, association_uncertain: true, alternatives: ['1', '2'],
        }];
        const result = normalizeVisionInvoice({ invoice });
        expect(result.amendment).toBeNull();
        expect(result.unsupported).not.toContain('Document markings or proposed amendments require separate document review');
    });
    it('calculates nine printed percentage discounts and keeps a missing grand total unresolved', () => {
        const invoice = nineRowDiscountInvoice();
        invoice.document.annotations = [
            { kind: 'handwritten', field: null, raw: 'මුදල් දීමට තිබේ.', source_page: 1 },
        ];
        invoice.items[0].product_code = null;
        const result = normalizeVisionInvoice({ invoice });
        expect(result.items).toHaveLength(9);
        expect(result.items[0].code).toBeNull();
        expect(result.items.map((row) => row.quantity)).toEqual(Array(9).fill('1'));
        expect(result.totals).toMatchObject({
            subtotal: null,
            calculatedGrossSubtotal: '4400.00',
            reportedOverallDiscount: '2340.00',
            calculatedLineDiscount: 2340,
            calculatedNetFromDiscounts: '2060.00',
            calculatedNetLineSubtotal: '2060.00',
            grandTotal: null,
            reportedDiscountMatchesLineDiscount: true,
            discountScope: 'unresolved',
        });
        expect(result.totals.grandTotal).toBeNull();
        expect(result.amendment).toBeNull();
        expect(result.unsupported).not.toContain('line discounts');
        expect(result.unsupported).not.toContain('Document markings or proposed amendments require separate document review');
        expect(result.paymentNotes).toEqual([]);
        expect(result.financialWarnings).toContain('Reported aggregate discount matches calculated line discounts. Confirm whether it summarizes line discounts or is an additional invoice-level discount.');
    });
    it('keeps printed line sums distinct from the rate-and-discount net and flags a three-unit discrepancy', () => {
        const invoice = nineRowDiscountInvoice();
        invoice.financials.grand_total = '2060.00';
        invoice.items[0].line_total = '225.30';
        invoice.items[0].net_line_total = '225.30';
        const normalized = normalizeVisionInvoice({ invoice });
        const audit = inspectInvoiceFinancialFields({
            items: normalized.items,
            grandTotal: normalized.totals.grandTotal,
            taxTreatment: 'unknown',
        });
        expect(audit.expectedNetSubtotal).toBe('2060.00');
        expect(audit.printedLineSubtotal).toBe('2060.30');
        expect(audit.printedLineDifference).toBe('0.30');
        expect(audit.expectedNetGrandDifference).toBe('0.00');
        expect(audit.issues.some((issue) => issue.index === 0 && issue.field === 'netLineTotal')).toBe(true);
    });
    it('resolves an explicitly printed line-discount scope without a duplicate invoice discount', () => {
        const invoice = nineRowDiscountInvoice();
        invoice.financials.discount_label = 'Total line discounts';
        const result = normalizeVisionInvoice({ invoice });
        expect(result.totals.discountScope).toBe('lines');
        expect(result.financialWarnings).toContain('Reported aggregate discount matches calculated line discounts.');
        expect(result.financialWarnings).not.toContain('Reported aggregate discount matches calculated line discounts. Confirm whether it summarizes line discounts or is an additional invoice-level discount.');
    });
    it.each([
        { kind: 'crossed_out', field: 'row', raw: 'row crossed out' },
        { kind: 'handwritten', field: 'purchase_rate', raw: 'new rate', candidate: '90.00' },
        { kind: 'handwritten', field: 'line_amount', raw: 'revised amount', candidate: '80.00' },
    ])('ignores handwritten purchase amendments without calculating unsupported changes: %o', (mark) => {
        const invoice = structuredClone(fixture);
        invoice.financials.grand_total = null;
        invoice.items[0].annotations = [{ ...mark, source_page: 1, association_uncertain: false, alternatives: [] }];
        const result = normalizeVisionInvoice({ invoice });
        expect(result.amendment).toBeNull();
        expect(result.unsupported).not.toContain('Document markings or proposed amendments require separate document review');
    });
    it('does not infer a cancellation from ambiguous handwriting or a missing original footer', () => {
        const invoice = structuredClone(fixture);
        invoice.financials.grand_total = null;
        invoice.items[0].annotations = [{
            kind: 'handwritten', field: 'quantity_deduction', candidate: '1', raw: 'less 1 or 7',
            source_page: 1, association_uncertain: true, alternatives: ['1', '7'],
        }];
        const result = normalizeVisionInvoice({ invoice });
        expect(result.amendment).toBeNull();
        expect(result.items[0].quantity).toBe(fixture.items[0].quantity);
        expect(result.totals.grandTotal).toBeNull();
    });
    it('ignores ambiguous writing and keeps printed purchase evidence separate', () => {
        const invoice = structuredClone(fixture);
        invoice.document = { type: 'supplier_invoice', annotations: [], field_evidence: [
            { field: 'quantity', status: 'ambiguous', alternatives: ['1', '7'], raw: '1/7', reason: 'between rows', source_page: 1 },
        ] };
        invoice.items[0].annotations = ['internal_product_code', 'quantity', 'purchase_rate'].map((field) =>
            ({ field, kind: 'handwritten', raw: '0017', source_page: 1 }));
        invoice.financials.handwritten_total = '99.00';
        invoice.financials.handwritten_discount = '11.00';
        const result = normalizeVisionInvoice({ invoice });
        expect(result.items[0]).toMatchObject({ code: fixture.items[0].product_code, quantity: fixture.items[0].quantity,
            unitPrice: fixture.items[0].unit_price });
        expect(result.totals.grandTotal).toBe(fixture.financials.grand_total);
        expect(result.requiresHandwrittenVerification).toBe(false);
        expect(result.unsupported.join(' ')).toContain('Uncertain purchase evidence');
        expect(result.sourceReview.at(-1).alternatives).toEqual(['1', '7']);
    });
    it('holds delivery notes and marked invoice rows without changing printed values', () => {
        const invoice = structuredClone(fixture);
        invoice.document = { type: 'delivery_note', title: 'Delivery note', annotations: [] };
        invoice.items[0].annotations = [{ kind: 'crossed_out', field: 'product_code', raw: '0042', source_page: 1 }];
        const result = normalizeVisionInvoice({ invoice });
        expect(result.unsupported.join(' ')).toMatch(/separate review.*delivery note/);
        expect(result.items[0].code).toBe(invoice.items[0].product_code);
        expect(result.financialWarnings.join(' ')).not.toContain('0042');
        expect(result.amendment).toBeNull();
    });

    it('calculates a separate proposed exclusion only on a reconciled net basis', () => {
        const invoice = structuredClone(fixture);
        invoice.financials = { ...invoice.financials, discount: null, vat: null, other_tax: null,
            delivery: null, additional_charges: null, rounding: null, grand_total: '100.00' };
        invoice.items = [
            { ...invoice.items[0], quantity: '1', unit_price: '100.00', gross_unit_price: '100.00',
                gross_line_total: '100.00', net_unit_price: '65.00', net_line_total: '65.00', line_total: '65.00',
                annotations: [{ kind: 'proposed_exclusion', field: 'row', raw: 'Cancel this row', source_page: 1 }] },
            { ...invoice.items[0], quantity: '1', unit_price: '100.00', gross_unit_price: '100.00',
                gross_line_total: '100.00', net_unit_price: '35.00', net_line_total: '35.00', line_total: '35.00' },
        ];
        const result = normalizeVisionInvoice({ invoice });
        expect(result.amendment).toMatchObject({
            status: 'calculated', deduction: 65, printedTotal: '100.00', proposedTotal: 35,
        });
        expect(result.totals.grandTotal).toBe('100.00');
        expect(result.items).toHaveLength(2);
        expect(result.unsupported.join(' ')).toContain('separate document review');
        invoice.financials.vat = 5;
        expect(normalizeVisionInvoice({ invoice }).amendment).toMatchObject({ status: 'unresolved' });
    });
    it('labels Groq separately and preserves conflicting unsupported VAT as blocking evidence', () => {
        const invoice = structuredClone(fixture);
        invoice.batch_conflicts = ['financials.vat'];
        invoice.financials.vat = null;
        const result = normalizeVisionInvoice({ invoice, diagnostics: { provider: 'groq' } });
        expect(result.extractionMethod).toBe('Groq Vision extraction');
        expect(result.unsupported).toContain('invoice tax');
    });

    it('labels a validated Gemini result with the actual extraction provider', () => {
        const result = normalizeVisionInvoice({ invoice: fixture, diagnostics: { provider: 'gemini' } });
        expect(result.extractionMethod).toBe('Gemini Vision extraction');
    });

    it('keeps unprinted values null and payment details as suggestions', () => {
        const invoice = structuredClone(fixture);
        invoice.financials.vat = null;
        invoice.financials.discount = null;
        invoice.items[0].quantity = null;
        const result = normalizeVisionInvoice({ invoice, diagnostics: { pages: 1 } });
        expect(result.totals.tax).toBeNull();
        expect(result.totals.discount).toBeNull();
        expect(result.items[0]).toMatchObject({ code: 'SYN-VISION-01', quantity: null, needsReview: true, confidence: null });
        expect(result).toMatchObject({ paymentSuggestion: 'Credit', creditDays: 30, requiresPaymentVerification: true });
    });

    it('retains evidence of unsupported values even when printed amounts cancel out', () => {
        const invoice = structuredClone(fixture);
        invoice.financials.vat = 30;
        invoice.financials.other_tax = -30;
        invoice.financials.rounding = -0.01;
        invoice.items[0].tax_percentage = 18;
        const { totals, unsupported } = normalizeVisionInvoice({ invoice });
        expect(totals.tax).toBe(0);
        expect(unsupported).toEqual(['invoice tax', 'rounding adjustment', 'line tax']);
    });

    it('retains the ambiguous source cell separately from percentage and currency fields', () => {
        const invoice = structuredClone(fixture);
        Object.assign(invoice.items[0], {
            discount_unclassified: '05.00', discount_percentage: null, discount_amount: null, requires_review: true,
        });
        const result = normalizeVisionInvoice({ invoice });
        expect(result.items[0]).toMatchObject({
            discountUnclassified: '05.00', discountPercentage: null, discount: null, needsReview: true,
        });
        expect(JSON.parse(result.rawText).items[0].discount_unclassified).toBe('05.00');
    });
});
