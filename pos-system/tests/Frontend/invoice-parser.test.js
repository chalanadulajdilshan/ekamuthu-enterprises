import { describe, expect, it } from 'vitest';
import { parseInvoiceOcr, toAmount } from '../../resources/js/invoice-parser.js';

const layoutItem = (text, x, y, width = text.length * 4) => ({
    text,
    x,
    y,
    width,
});

describe('invoice OCR parser', () => {
    it('holds a delivery note or printed non-invoice disclaimer for separate review', () => {
        for (const title of ['DELIVERY NOTE', 'TAX INVOICE\nNOT AN INVOICE']) {
            const parsed = parseInvoiceOcr({ text: `${title}\nSupplier: Synthetic Hardware\nGrand Total LKR 100.00` });
            expect(parsed.unsupported.join(' ')).toContain('cannot transfer as a supplier invoice');
        }
    });
    it.each(['Additional charges', 'Additional shipping charges'])('captures the total tax and %s summary', (chargeLabel) => {
        const invoice = parseInvoiceOcr({ text: [
            'Tax registration number 123456789',
            'Subtotal: LKR 290.00',
            'VAT: LKR 7.00',
            'Total tax: LKR 43.50',
            `${chargeLabel}: LKR 5.00`,
            'Grand total: LKR 338.50',
        ].join('\n') });
        expect(invoice.totals).toMatchObject({
            subtotal: 290, tax: 43.5, additionalCharges: 5, additionalChargesExplicit: true, grandTotal: 338.5,
        });
    });
    it('keeps unlisted additional charges unavailable rather than assuming zero', () => {
        const invoice = parseInvoiceOcr({ text: [
            'Supplier: Synthetic Hardware',
            'Invoice No: SYN-42',
            'Subtotal: LKR 100.00',
            'Grand total: LKR 100.00',
        ].join('\n') });
        expect(invoice.totals).toMatchObject({ additionalCharges: null, additionalChargesExplicit: false });
        expect(invoice.warnings.join(' ')).toContain('leave unavailable');
        expect(invoice.warnings.join(' ')).not.toContain('treating them as zero');
    });
    it.each(['DIS%', 'DISC%', 'DISCOUNT%', 'Disc Pct'])('reads %s independently from a monetary discount column', (heading) => {
        const parsed = parseInvoiceOcr({ text: [
            `Code | Description | Qty | Price | ${heading} | DISC AMT | Total`,
            'ELE-01 | Elbow | 2 | 100.00 | 55 | 110.00 | 90.00',
            'ELE-02 | Elbow large | 2 | 100.00 | 35% | 70.00 | 130.00',
        ].join('\n') });
        expect(parsed.items.map(({ discountPercentage, discount, lineTotal }) => [discountPercentage, discount, lineTotal]))
            .toEqual([[55, 110, 90], [35, 70, 130]]);
    });

    it('keeps a bare discount value unresolved when money and percentage both fit the line', () => {
        const parsed = parseInvoiceOcr({ text: [
            'Code Description Qty Price DIS Total',
            'ELE-01 Elbow 1 100.00 5.00 95.00',
            'ELE-02 Elbow 2 100.00 35% 130.00',
            'ELE-03 Elbow 2 100.00 35.00 165.00',
        ].join('\n') });
        expect(parsed.items.map(({ discountPercentage, discount, discountUnclassified }) => [discountPercentage, discount, discountUnclassified]))
            .toEqual([[null, null, 5], [35, null, null], [null, 35, null]]);
    });
    it('preserves page order and repeated items when PDF text contains a whole table line per layout item', () => {
        const header = 'Code Description Qty Price Discount Tax Total';
        const first = [header, 'CEM-001 Cement Bag 2 100.25 0.00 0.00 200.50'];
        const second = [header, 'CEM-001 Cement Bag 3 100.25 0.00 0.00 300.75', 'Subtotal 501.25'];
        const layouts = [first, second].map((lines, index) => lines.map((line, row) => ({
            ...layoutItem(line, 48, 720 - row * 30), pageNumber: index + 1,
        })));
        const result = parseInvoiceOcr({
            text: [...first, ...second].join('\n'),
            layoutItems: layouts.flat(),
            documentPages: [first, second].map((lines, index) => ({
                number: index + 1, text: lines.join('\n'), layout: layouts[index],
            })),
        });

        expect(result.items.map(({ code, description, quantity, sourcePage }) => [code, description, quantity, sourcePage]))
            .toEqual([['CEM-001', 'Cement Bag', 2, 1], ['CEM-001', 'Cement Bag', 3, 2]]);
    });

    it('parses labels, totals and a line item without inventing IDs', () => {
        const parsed = parseInvoiceOcr({
            text: [
                'ABC Hardware Suppliers',
                'Supplier: ABC Hardware Suppliers',
                'Invoice Number: INV-2026-004',
                'Invoice Date: 2026-12-09',
                'Purchase Order: PO-100',
                'ABC123 Cement Bag 10 bag 1250.00 12500.00',
                'Subtotal 12500.00',
                'Discount 500.00',
                'Tax 1200.00',
                'Grand Total 13200.00',
                'Amount Paid 3000.00',
                'Balance 10200.00',
            ].join('\n'),
            words: [],
        });

        expect(parsed.supplierName).toBe('ABC Hardware Suppliers');
        expect(parsed.invoiceNumber).toBe('INV-2026-004');
        expect(parsed.invoiceDate).toBe('2026-12-09');
        expect(parsed.purchaseOrderNumber).toBe('PO-100');
        expect(parsed.totals.subtotal).toBe(12500);
        expect(parsed.totals.grandTotal).toBe(13200);
        expect(parsed.items.length).toBe(1);
        expect(parsed.items[0].code).toBe('ABC123');
        expect(parsed.items[0].quantity).toBe(10);
        expect(parsed.items[0].unitPrice).toBe(1250);
    });

    it('normalizes European and US decimal amounts', () => {
        expect(toAmount('1,250.50')).toBe(1250.5);
        expect(toAmount('1.250,50')).toBe(1250.5);
        expect(toAmount('not available')).toBeNull();
    });

    it('preserves raw monetary values when summary labels have no punctuation', () => {
        const parsed = parseInvoiceOcr({
            text: [
                'Subtotal 2752.00',
                'Discount 5.00',
                'Tax 2.00',
                'Grand Total LKR 2749.00',
                'Amount Paid 1000.00',
                'Outstanding Balance 1749.00',
            ].join('\n'),
            words: [],
        });

        expect(parsed.totals.raw).toMatchObject({
            subtotal: '2752.00',
            discount: '5.00',
            tax: '2.00',
            grandTotal: 'LKR 2749.00',
            amountPaid: '1000.00',
            outstandingBalance: '1749.00',
        });
    });

    it('extracts due dates and reference numbers separately from the invoice date and PO', () => {
        const parsed = parseInvoiceOcr({
            text: [
                'Invoice Number: INV-2026-004',
                'Invoice Date: 2026-12-09',
                'Due Date: 2026-12-31',
                'Supplier Reference No: REF-778',
                'Purchase Order No: PO-100',
                'Code | Description | Qty | Unit | Price | Total',
                'ABC123 | Cement Bag | 10 | Bags | 1,250.00 | 12,500.00',
                'Subtotal: 12,500.00',
            ].join('\n'),
            words: [],
        });

        expect(parsed.invoiceDate).toBe('2026-12-09');
        expect(parsed.dueDate).toBe('2026-12-31');
        expect(parsed.dueDateRaw).toBe('2026-12-31');
        expect(parsed.referenceNumber).toBe('REF-778');
        expect(parsed.purchaseOrderNumber).toBe('PO-100');
        expect(parsed.items).toHaveLength(1);
        expect(parsed.confidence.dueDate).toBeNull();
        expect(parsed.confidence.referenceNumber).toBeNull();
    });

    it('uses token confidences from OCR words that contain punctuation', () => {
        const parsed = parseInvoiceOcr({
            text: 'Supplier: Local Test Hardware Supply\nPhone: 00000000 Email: supplier@example.test\nInvoice Number: INV-LOCAL-1001',
            words: [
                { text: 'Local', confidence: 98 },
                { text: 'Test', confidence: 96 },
                { text: 'Hardware', confidence: 90 },
                { text: 'Supply', confidence: 96 },
                { text: 'INV-LOCAL-1001', confidence: 80 },
            ],
        });

        expect(parsed.confidence.supplier).toBe(95);
        expect(parsed.confidence.invoiceNumber).toBe(80);
        expect(parsed.supplierPhone).toBe('00000000');
        expect(parsed.supplierEmail).toBe('supplier@example.test');
    });

    it('flags header values below the review threshold instead of treating moderate confidence as verified', () => {
        const parsed = parseInvoiceOcr({
            text: 'Invoice Date: 2026-12-08',
            words: [{ text: '2026-12-08', confidence: 84 }],
        });

        expect(parsed.confidence.invoiceDate).toBe(84);
        expect(parsed.warnings.join(' ')).toContain('header fields have low OCR confidence');
    });

    it('keeps multiple duplicate lines separate and maps explicit discount and tax columns', () => {
        const parsed = parseInvoiceOcr({
            text: [
                'Code Description Qty Unit Price Discount Tax Total',
                'CEM-001 Cement Bag 2 100.25 5.00 2.00 197.45',
                'CEM-001 Cement Bag 2 100.25 5.00 2.00 197.45',
                'Subtotal 394.90',
                'Grand Total 394.90',
            ].join('\n'),
            words: [],
        });

        expect(parsed.items).toHaveLength(2);
        expect(parsed.items.map((item) => item.quantity)).toEqual([2, 2]);
        expect(parsed.items.map((item) => item.unitPrice)).toEqual([100.25, 100.25]);
        expect(parsed.items.map((item) => item.discount)).toEqual([5, 5]);
        expect(parsed.items.map((item) => item.tax)).toEqual([2, 2]);
        expect(parsed.items.map((item) => item.lineTotal)).toEqual([197.45, 197.45]);
        expect(parsed.items.some((item) => item.needsReview)).toBe(false);
    });

    it('flags ambiguous numeric columns instead of silently shifting quantity and price', () => {
        const parsed = parseInvoiceOcr({
            text: 'CEM-001 Cement Bag 2 100.25 5.00 197.45',
            words: [],
        });

        expect(parsed.items[0].quantity).toBe(2);
        expect(parsed.items[0].unitPrice).toBe(100.25);
        expect(parsed.items[0].lineTotal).toBe(197.45);
        expect(parsed.items[0].needsReview).toBe(true);
        expect(parsed.warnings.join(' ')).toContain('extra numeric columns');
    });

    it('flags blurry OCR that corrupts an item code or produces unreconciled amounts', () => {
        const parsed = parseInvoiceOcr({
            text: [
                'Code Description Qty Price Discount Tax Total',
                'CEM-@@1 Cement Bag 2 108.25 0.008 90.068 200.50',
                'PLY-284 Plywood Sheet 3 850.50 8.00 9.80 2551.50',
                'Sublets 2752 00',
                'Grand Total LKR 2749.00',
            ].join('\n'),
            words: [],
        });

        expect(parsed.items).toHaveLength(2);
        expect(parsed.items[0].name).toBe('Cement Bag');
        expect(parsed.items[0].code).toBeNull();
        expect(parsed.items[0].quantity).toBe(2);
        expect(parsed.items[0].unitPrice).toBe(108.25);
        expect(parsed.items.every((item) => item.needsReview)).toBe(true);
        expect(parsed.warnings.join(' ')).toContain('do not reconcile');
        expect(parsed.warnings.join(' ')).toContain('Subtotal was not identified');
    });

    it('parses the synthetic supplier transcription without shifting numeric dimensions into item columns', () => {
        const parsed = parseInvoiceOcr({
            text: [
                'Example Construction Supplies',
                'Supplier code: SYN-SUP-007',
                'Invoice number: SYN-INV-0148',
                'Invoice date: 15 January 2025',
                'Purchase order: SYN-PO-0092',
                'Currency: LKR',
                'Code | Description | Quantity | Unit | Unit Price | Line Total',
                'SYN-CEM-050 | Synthetic cement 50 kg | 20 | Bags | 235.00 | 4,700.00',
                'SYN-PIPE-020 | Sample pressure pipe 20 mm (4 m length) | 15 | Lengths | 78.00 | 1,170.00',
                'SYN-ELB-020 | Synthetic elbow 20 mm | 25 | Pieces | 9.50 | 237.50',
                'SYN-NAIL-002 | Sample wire nails 2 inch | 5 | kg | 85.00 | 425.00',
                'SYN-PAINT-001 | Synthetic white emulsion paint 1 L | 8 | Cans | 145.00 | 1,160.00',
                'Subtotal: 7,692.50',
                'VAT: 1,384.65',
                'Discount: 150.00',
                'Grand total: 8,927.15',
            ].join('\n'),
            words: [],
        });

        expect(parsed.supplierName).toBe('Example Construction Supplies');
        expect(parsed.supplierCode).toBe('SYN-SUP-007');
        expect(parsed.invoiceNumber).toBe('SYN-INV-0148');
        expect(parsed.invoiceDate).toBe('2025-01-15');
        expect(parsed.purchaseOrderNumber).toBe('SYN-PO-0092');
        expect(parsed.currency).toBe('LKR');
        expect(parsed.items.map(({ code, name, quantity, unit, unitPrice, lineTotal }) =>
            ({ code, name, quantity, unit, unitPrice, lineTotal }))).toEqual([
            {
                code: 'SYN-CEM-050',
                name: 'Synthetic cement 50 kg',
                quantity: 20,
                unit: 'Bags',
                unitPrice: 235,
                lineTotal: 4700,
            },
            {
                code: 'SYN-PIPE-020',
                name: 'Sample pressure pipe 20 mm (4 m length)',
                quantity: 15,
                unit: 'Lengths',
                unitPrice: 78,
                lineTotal: 1170,
            },
            {
                code: 'SYN-ELB-020',
                name: 'Synthetic elbow 20 mm',
                quantity: 25,
                unit: 'Pieces',
                unitPrice: 9.5,
                lineTotal: 237.5,
            },
            {
                code: 'SYN-NAIL-002',
                name: 'Sample wire nails 2 inch',
                quantity: 5,
                unit: 'kg',
                unitPrice: 85,
                lineTotal: 425,
            },
            {
                code: 'SYN-PAINT-001',
                name: 'Synthetic white emulsion paint 1 L',
                quantity: 8,
                unit: 'Cans',
                unitPrice: 145,
                lineTotal: 1160,
            },
        ]);
        expect(parsed.totals).toMatchObject({
            subtotal: 7692.5,
            discount: 150,
            tax: 1384.65,
            grandTotal: 8927.15,
            raw: {
                subtotal: '7,692.50',
                discount: '150.00',
                tax: '1,384.65',
                grandTotal: '8,927.15',
            },
        });
        expect(parsed.warnings).toContain(
            'Supplier name was inferred from the invoice heading. Verify it against the POS supplier list.',
        );
    });

    it('extracts labeled supplier and customer details without treating them as item rows', () => {
        const parsed = parseInvoiceOcr({
            text: [
                'Supplier Name: Example Building Supplies',
                'Supplier Code: SUP-EXAMPLE',
                'Phone: +1 202 555 0142',
                'Address: 10 Example Road, Example City',
                'Bill To: Example Hardware Store',
                'Customer Phone: +1 202 555 0167',
                'Customer Address: 12 Sample Street',
                'Invoice Number: EX-100',
                'Code | Description | Qty | Unit | Price | Total',
                'PIPE-20 | PVC pipe 20 mm | 3 | Lengths | 780.00 | 2,340.00',
                'Grand Total: 2,340.00',
            ].join('\n'),
            words: [],
        });

        expect(parsed.supplierName).toBe('Example Building Supplies');
        expect(parsed.supplierCode).toBe('SUP-EXAMPLE');
        expect(parsed.supplierAddress).toBe('10 Example Road, Example City');
        expect(parsed.supplierPhone).toBe('+1 202 555 0142');
        expect(parsed.customerName).toBe('Example Hardware Store');
        expect(parsed.customerAddress).toBe('12 Sample Street');
        expect(parsed.customerPhone).toBe('+1 202 555 0167');
        expect(parsed.items).toHaveLength(1);
        expect(parsed.items[0].code).toBe('PIPE-20');
        expect(parsed.items[0].quantity).toBe(3);
    });

    it('does not interpret supplier/customer contact details as items when OCR omits the table header', () => {
        const parsed = parseInvoiceOcr({
            text: [
                'Example Construction Supplies',
                'Supplier Code: SYN-SUP-007',
                'Tel: +1 202 555 0142',
                '10 Example Road, Sample City',
                'Invoice No: SYN-INV-0148',
                'Bill To: Example Hardware Store',
                'Customer Phone: +1 202 555 0167',
                '12 Sample Street, Example City',
                '1 SYN-CEM-050 Synthetic cement 50 kg 20 Bags 235.00 4,700.00',
                '2 SYN-PIPE-020 Sample pressure pipe 20 mm (4 m length) 15 Lengths 78.00 1,170.00',
                'Subtotal: 5,870.00',
                'VAT Registration No: SYN-VAT-12345',
                'VAT: 1,056.60',
                'Grand Total: 6,926.60',
            ].join('\n'),
            words: [],
        });

        expect(parsed.supplierPhone).toBe('+1 202 555 0142');
        expect(parsed.customerPhone).toBe('+1 202 555 0167');
        expect(parsed.items).toHaveLength(2);
        expect(parsed.items.map((item) => item.quantity)).toEqual([20, 15]);
        expect(parsed.items.map((item) => item.unitPrice)).toEqual([235, 78]);
        expect(parsed.totals.tax).toBe(1056.6);
        expect(parsed.totals.raw.tax).toBe('1,056.60');
    });

    it('extracts item rows from each text-bearing PDF page without merging duplicate descriptions', () => {
        const layoutItems = [
            ...[
                ['Item Code', 80, 513], ['Description', 150, 513], ['Qty', 305, 513],
                ['Unit', 340, 513], ['Unit Price', 388, 513], ['Amount', 467, 513],
                ['1', 56, 488], ['CEM-01', 80, 488], ['Cement Bag', 150, 488],
                ['2', 305, 488], ['Bags', 340, 488], ['100.00', 388, 488], ['200.00', 467, 488],
            ].map(([text, x, y]) => ({ text, x, y, pageNumber: 1 })),
            ...[
                ['Item Code', 80, 513], ['Description', 150, 513], ['Qty', 305, 513],
                ['Unit', 340, 513], ['Unit Price', 388, 513], ['Amount', 467, 513],
                ['1', 56, 488], ['CEM-01', 80, 488], ['Cement Bag', 150, 488],
                ['3', 305, 488], ['Bags', 340, 488], ['100.00', 388, 488], ['300.00', 467, 488],
            ].map(([text, x, y]) => ({ text, x, y, pageNumber: 2 })),
        ];
        const parsed = parseInvoiceOcr({ layoutItems });

        expect(parsed.items).toHaveLength(2);
        expect(parsed.items.map((item) => item.quantity)).toEqual([2, 3]);
        expect(parsed.items.map((item) => item.lineTotal)).toEqual([200, 300]);
    });

    it('parses PDF text-layer columns, supplier sections, wrapped rows and signed financial values', () => {
        const layoutItems = [
            layoutItem('EXAMPLE CONSTRUCTION SUPPLIES', 57, 769),
            layoutItem('Tel: +1 202 555 0142', 57, 742),
            layoutItem('Email: sales@example.test', 147, 742),
            layoutItem('VAT Registration No: SYN-VAT-12345', 57, 730),
            layoutItem('SUPPLIER INVOICE', 57, 688),
            layoutItem('INVOICE NO:', 398, 695),
            layoutItem('SYN-INV-0148', 457, 695),
            layoutItem('INVOICE DATE:', 392, 682),
            layoutItem('15 January 2025', 462, 682),
            layoutItem('DUE DATE:', 410, 669),
            layoutItem('29 January 2025', 462, 669),
            layoutItem('BILL TO', 59, 635),
            layoutItem('SUPPLIER DETAILS', 305, 635),
            layoutItem('Example Hardware Store', 59, 610),
            layoutItem('Example Construction Supplies', 305, 610),
            layoutItem('Hardware Store', 59, 599),
            layoutItem('Supplier Code: SYN-SUP-007', 305, 599),
            layoutItem('12 Sample Street, Example City', 59, 588),
            layoutItem('10 Example Road, Sample City', 305, 588),
            layoutItem('Customer Code: SYN-CUST-001', 59, 577),
            layoutItem('Payment Terms: 14 days', 305, 577),
            layoutItem('Purchase Reference: SYN-PO-0092', 57, 559),
            layoutItem('Delivery Note: SYN-DN-0316', 207, 559),
            ...[
                ['Item Code', 81.5], ['Description', 149.6], ['Qty', 305.5],
                ['Unit', 339.5], ['Unit Price (LKR)', 387.7], ['Amount (LKR)', 467],
            ].map(([text, x]) => layoutItem(text, x, 513)),
            ...[
                ['1', 56, 488.5], ['SYN-CEM-050', 81.5, 488.5], ['Synthetic cement 50 kg', 149.6, 488.5],
                ['20', 305.5, 488.5], ['Bags', 339.5, 488.5], ['235.00', 387.7, 488.5], ['4,700.00', 467, 488.5],
                ['2', 56, 458], ['SYN-PIPE-020', 81.5, 458], ['Sample pressure pipe 20 mm (4 m', 149.6, 463.5],
                ['length)', 149.6, 452.5], ['15', 305.5, 458], ['Lengths', 339.5, 458], ['78.00', 387.7, 458], ['1,170.00', 467, 458],
                ['3', 56, 427.5], ['SYN-ELB-020', 81.5, 427.5], ['Synthetic elbow 20 mm', 149.6, 427.5],
                ['25', 305.5, 427.5], ['Pieces', 339.5, 427.5], ['9.50', 387.7, 427.5], ['237.50', 467, 427.5],
                ['4', 56, 402.5], ['SYN-NAIL-002', 81.5, 402.5], ['Sample wire nails 2 inch', 149.6, 402.5],
                ['5', 305.5, 402.5], ['kg', 339.5, 402.5], ['85.00', 387.7, 402.5], ['425.00', 467, 402.5],
                ['5', 56, 377.5], ['SYN-PAINT-001', 81.5, 377.5], ['Synthetic white emulsion paint 1 L', 149.6, 377.5],
                ['8', 305.5, 377.5], ['Cans', 339.5, 377.5], ['145.00', 387.7, 377.5], ['1,160.00', 467, 377.5],
            ].map(([text, x, y]) => layoutItem(text, x, y)),
            layoutItem('Subtotal', 371.7, 344),
            layoutItem('LKR 7,692.50', 472.2, 344),
            layoutItem('VAT (18%)', 360.7, 322),
            layoutItem('LKR 1,384.65', 472.2, 322),
            layoutItem('Discount', 369.7, 300),
            layoutItem('- LKR 150.00', 471.7, 300),
            layoutItem('TOTAL DUE', 353.2, 278),
            layoutItem('LKR 8,927.15', 471.2, 278),
        ];
        const parsed = parseInvoiceOcr({ layoutItems });

        expect(parsed.supplierName).toBe('Example Construction Supplies');
        expect(parsed.supplierCode).toBe('SYN-SUP-007');
        expect(parsed.supplierPhone).toBe('+1 202 555 0142');
        expect(parsed.supplierEmail).toBe('sales@example.test');
        expect(parsed.supplierVatNumber).toBe('SYN-VAT-12345');
        expect(parsed.customerName).toBe('Example Hardware Store');
        expect(parsed.customerCode).toBe('SYN-CUST-001');
        expect(parsed.customerAddress).toBe('12 Sample Street, Example City');
        expect(parsed.paymentTerms).toBe('14 days');
        expect(parsed.invoiceNumber).toBe('SYN-INV-0148');
        expect(parsed.invoiceDate).toBe('2025-01-15');
        expect(parsed.dueDate).toBe('2025-01-29');
        expect(parsed.purchaseOrderNumber).toBe('SYN-PO-0092');
        expect(parsed.deliveryNoteNumber).toBe('SYN-DN-0316');
        expect(parsed.items).toHaveLength(5);
        expect(parsed.items[1]).toMatchObject({
            code: 'SYN-PIPE-020',
            name: 'Sample pressure pipe 20 mm (4 m length)',
            quantity: 15,
            unit: 'Lengths',
            unitPrice: 78,
            lineTotal: 1170,
        });
        expect(parsed.totals).toMatchObject({
            subtotal: 7692.5,
            discount: 150,
            discountSourceSign: -1,
            tax: 1384.65,
            additionalCharges: null,
            additionalChargesExplicit: false,
            grandTotal: 8927.15,
            raw: {
                discount: '- LKR 150.00',
                tax: 'LKR 1,384.65',
                additionalCharges: null,
            },
        });
        expect(parsed.confidence.grandTotal).toBeNull();
        expect(parsed.warnings.join(' ')).toContain('leave unavailable');
    });

    it('does not parse VAT registration IDs as VAT amounts and supports reference labels in OCR text', () => {
        const parsed = parseInvoiceOcr({
            text: [
                'Supplier: Example Building Supplies',
                'Supplier Code: SYN-SUP-007',
                'VAT Registration No: SYN-VAT-12345',
                'Invoice No: SYN-INV-100',
                'Invoice Date: 15 January 2025',
                'Due Date: 29 January 2025',
                'Purchase Reference: SYN-PO-0092',
                'Delivery Note: SYN-DN-0316',
                'Payment Terms: 14 days',
                'Code | Description | Qty | Unit | Unit Price | Amount',
                'SYN-CEM-050 | Synthetic cement 50 kg | 20 | Bags | 235.00 | 4,700.00',
                'Subtotal: 7,692.50',
                'VAT (18%) LKR 1,384.65',
                'Discount - LKR 150.00',
                'Total Due: LKR 8,927.15',
            ].join('\n'),
            words: [],
        });

        expect(parsed.invoiceNumber).toBe('SYN-INV-100');
        expect(parsed.purchaseOrderNumber).toBe('SYN-PO-0092');
        expect(parsed.deliveryNoteNumber).toBe('SYN-DN-0316');
        expect(parsed.paymentTerms).toBe('14 days');
        expect(parsed.supplierVatNumber).toBe('SYN-VAT-12345');
        expect(parsed.items).toHaveLength(1);
        expect(parsed.totals).toMatchObject({
            discount: 150,
            discountSourceSign: -1,
            tax: 1384.65,
            additionalCharges: null,
            additionalChargesExplicit: false,
            grandTotal: 8927.15,
        });
    });
});
