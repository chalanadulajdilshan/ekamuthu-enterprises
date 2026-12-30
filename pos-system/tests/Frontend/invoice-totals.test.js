import { describe, expect, it } from 'vitest';
import { deriveEffectiveLineAmounts, inspectInvoiceFinancialFields, inspectPrintedLineTotals, reconcileInvoiceTotals, sumPrintedAmounts, zeroVarianceLineDiscrepancyNote } from '../../resources/js/invoice-totals.js';

const invoice = (overrides = {}) => ({
    subtotal: '100.00',
    headerDiscount: '10.00',
    headerTax: '9.00',
    additionalCharges: '1.00',
    grandTotal: '100.00',
    discountScope: 'invoice',
    taxTreatment: 'exclusive',
    lineDiscounts: [],
    lineTaxes: [],
    ...overrides,
});

describe('invoice total reconciliation', () => {
    it('does not describe unavailable variance as zero when printed line amounts are missing', () => {
        expect(zeroVarianceLineDiscrepancyNote(null, true)).toBe('');
        expect(zeroVarianceLineDiscrepancyNote(undefined, true)).toBe('');
        expect(zeroVarianceLineDiscrepancyNote('0.00', true))
            .toBe(' (overall variance is zero; line discrepancy remains unresolved)');
        expect(zeroVarianceLineDiscrepancyNote('1.00', true)).toBe('');
        expect(zeroVarianceLineDiscrepancyNote('0.00', false)).toBe('');
    });

    it('derives the reported 25 percent hardware invoice values without source hardcoding', () => {
        const grossRates = [3540, 995, 1875];
        const quantities = [1, 6, 3];
        const nets = [2655, 4477.5, 4218.75];
        const result = deriveEffectiveLineAmounts(quantities.map((quantity, index) => ({
            quantity, grossUnitPrice: grossRates[index], netLineTotal: nets[index],
        })));
        expect(result).toMatchObject({
            grossSubtotal: '15135.00',
            netSubtotal: '11351.25',
            effectiveLineDiscount: '3783.75',
        });
        expect(result.lines.map((line) => line.effectivePercentage)).toEqual(['25.00', '25.00', '25.00']);
    });

    it('reconciles an independently valued nine-row discounted hardware invoice', () => {
        const gross = [800, 700, 650, 600, 550, 500, 450, 400, 485];
        const discounts = [425.2, 372.1, 345.5, 319, 292.4, 265.8, 239.2, 212.6, 257.45];
        const result = deriveEffectiveLineAmounts(gross.map((grossUnitPrice, index) => ({
            quantity: 1,
            grossUnitPrice,
            netLineTotal: grossUnitPrice - discounts[index],
        })));
        expect(result).toMatchObject({
            complete: true,
            grossSubtotal: '5135.00',
            effectiveLineDiscount: '2729.25',
            netSubtotal: '2405.75',
        });
        expect(sumPrintedAmounts(result.netSubtotal, '-2405.75')).toBe(0);
    });

    it('keeps printed totals separate while recalculating the exact invoice after a row is deleted and restored', () => {
        const rates = [270, 250, 350, 315, 282.5, 307.5, 212.5, 342.5, 19];
        const quantities = [2, 2, 2, 2, 2, 2, 2, 2, 25];
        const original = rates.map((grossUnitPrice, index) => {
            const quantity = quantities[index];
            const discountPercentage = index === 8 ? 35 : 55;
            const netLineTotal = quantity * grossUnitPrice * (1 - discountPercentage / 100);
            return { quantity, grossUnitPrice, discountPercentage, netLineTotal: netLineTotal.toFixed(2) };
        });
        const printedTotal = '2405.75';

        const current = deriveEffectiveLineAmounts(original);
        const afterDelete = deriveEffectiveLineAmounts(original.slice(0, -1));
        const afterUndo = deriveEffectiveLineAmounts(original.slice(0, -1).concat(original[8]));

        expect(current).toMatchObject({
            grossSubtotal: '5135.00',
            effectiveLineDiscount: '2729.25',
            netSubtotal: printedTotal,
        });
        expect(afterDelete).toMatchObject({
            grossSubtotal: '4660.00',
            effectiveLineDiscount: '2563.00',
            netSubtotal: '2097.00',
        });
        expect(sumPrintedAmounts(afterDelete.netSubtotal, `-${printedTotal}`)).toBe(-308.75);
        expect(afterUndo.netSubtotal).toBe(printedTotal);
        expect(sumPrintedAmounts(afterUndo.netSubtotal, `-${printedTotal}`)).toBe(0);
        expect(original).toHaveLength(9);
    });

    it('keeps printed line amounts separate from calculated net and identifies a discrepant row', () => {
        const gross = [800, 700, 650, 600, 550, 500, 450, 400, 485];
        const discounts = [425.2, 372.1, 345.5, 319, 292.4, 265.8, 239.2, 212.6, 257.45];
        const items = gross.map((grossUnitPrice, index) => {
            const discount = discounts[index];
            const expected = grossUnitPrice - discount;
            return {
                quantity: 1,
                grossUnitPrice: grossUnitPrice.toFixed(2),
                discountPercentage: (discount / grossUnitPrice * 100).toFixed(4),
                discount: discount.toFixed(2),
                netLineTotal: (expected + (index === 6 ? 0.3 : 0)).toFixed(2),
            };
        });
        const originalPrintedAmounts = items.map((item) => item.netLineTotal);
        const audit = inspectInvoiceFinancialFields({
            items, grandTotal: '2405.75', subtotal: '5135.00', subtotalBasis: 'gross',
            lineDiscountSummary: '2729.25',
        });

        expect(audit.expectedNetSubtotal).toBe('2405.75');
        expect(audit.printedLineSubtotal).toBe('2406.05');
        expect(audit.printedLineDifference).toBe('0.30');
        expect(audit.expectedNetGrandDifference).toBe('0.00');
        expect(audit.calculatedLines[6]).toMatchObject({
            expectedNet: '210.80',
            printedNet: '211.10',
            expectedDiscount: '239.20',
        });
        expect(audit.issues).toContainEqual(expect.objectContaining({
            index: 6,
            field: 'netLineTotal',
            current: '211.10',
            expected: '210.80',
        }));
        expect(items.map((item) => item.netLineTotal)).toEqual(originalPrintedAmounts);
    });

    it('recalculates an archived synthetic invoice and preserves its printed discrepancy', () => {
        const rows = [
            ['3', '315', '50', '472.50'],
            ['40', '18', '35', '468.00'],
            ['5', '307.5', '55', '691.88'],
            ['4', '262.5', '55', '472.50'],
            ['5', '250', '55', '562.50'],
            ['4', '270', '55', '486.00'],
            ['1', '212.5', '50', '106.25'],
            ['2', '350', '55', '315.00'],
            ['3', '343.5', '55', '463.53'],
        ].map(([quantity, grossUnitPrice, discountPercentage, netLineTotal]) => ({
            quantity, grossUnitPrice, discountPercentage, netLineTotal,
        }));
        const report = inspectInvoiceFinancialFields({
            items: rows, subtotal: null, grandTotal: '4038.16',
        });

        expect(report).toMatchObject({
            expectedNetSubtotal: '4038.36',
            printedLineSubtotal: '4038.16',
            printedLineDifference: '-0.20',
            expectedNetGrandDifference: '0.20',
        });
        expect(report.calculatedLines[8]).toMatchObject({
            gross: '1030.50',
            expectedDiscount: '566.77',
            expectedNet: '463.73',
            printedNet: '463.53',
        });
        expect(reconcileInvoiceTotals({
            subtotal: '8525.50',
            headerDiscount: null,
            headerTax: null,
            additionalCharges: null,
            rounding: null,
            grandTotal: '4038.36',
            discountScope: 'lines',
            subtotalBasis: 'gross',
            lineDiscounts: report.calculatedLines.map((line) => line.expectedDiscount),
        })).toMatchObject({
            status: 'matched',
            computedTotal: '4038.36',
            discountUsed: '4487.14',
            difference: '0.00',
        });
    });

    it('calculates independent 25 percent effective line discounts and net subtotals', () => {
        const result = deriveEffectiveLineAmounts([
            { quantity: 1, grossUnitPrice: 120, netLineTotal: 90 },
            { quantity: 6, grossUnitPrice: 995, netLineTotal: 4477.5 },
            { quantity: 3, grossUnitPrice: 1875, netLineTotal: 4218.75 },
        ]);
        expect(result).toMatchObject({
            complete: true,
            grossSubtotal: '11715.00',
            netSubtotal: '8786.25',
            effectiveLineDiscount: '2928.75',
        });
    });
    it('reconciles an exclusive tax invoice without changing source values', () => {
        const source = invoice();
        const original = JSON.parse(JSON.stringify(source));

        const result = reconcileInvoiceTotals(source);

        expect(result).toMatchObject({
            status: 'matched',
            computedTotal: '100.00',
            invoiceTotal: '100.00',
            difference: '0.00',
            discountUsed: '10.00',
            taxUsed: '9.00',
        });
        expect(source).toEqual(original);
    });

    it('does not add tax a second time when the invoice subtotal is tax-inclusive', () => {
        const result = reconcileInvoiceTotals(invoice({
            subtotal: '100.00',
            headerDiscount: '10.00',
            headerTax: '9.00',
            additionalCharges: '1.00',
            grandTotal: '91.00',
            taxTreatment: 'inclusive',
        }));

        expect(result.status).toBe('matched');
        expect(result.computedTotal).toBe('91.00');
    });

    it('uses the selected discount scope and does not double-count line and header discounts', () => {
        const source = invoice({
            subtotal: '100.00',
            headerDiscount: '5.00',
            headerTax: '0.00',
            additionalCharges: '0.00',
            grandTotal: '95.00',
            lineDiscounts: ['5.00', '5.00'],
            lineTaxes: ['0.00', '0.00'],
        });

        const headerOnly = reconcileInvoiceTotals(source);
        const both = reconcileInvoiceTotals({ ...source, discountScope: 'both' });

        expect(headerOnly).toMatchObject({ status: 'matched', discountUsed: '5.00' });
        expect(both).toMatchObject({ status: 'mismatch', computedTotal: '85.00', discountUsed: '15.00' });
    });

    it('rounds each supplied monetary component half-up to cents', () => {
        const result = reconcileInvoiceTotals(invoice({
            subtotal: '10.005',
            headerDiscount: '0.005',
            headerTax: '0.005',
            additionalCharges: '0.00',
            grandTotal: '10.01',
        }));

        expect(result.status).toBe('matched');
        expect(result.computedTotal).toBe('10.01');
        expect(result.discountUsed).toBe('0.01');
        expect(result.taxUsed).toBe('0.01');
    });

    it('accepts a one-cent total variance as a rounding difference and reports it', () => {
        const result = reconcileInvoiceTotals(invoice({ grandTotal: '100.01' }));

        expect(result).toMatchObject({
            status: 'matched',
            computedTotal: '100.00',
            invoiceTotal: '100.01',
            difference: '-0.01',
        });
    });

    it('treats missing required amounts as unknown, not as zero', () => {
        const missing = reconcileInvoiceTotals({
            subtotal: '100.00',
            headerDiscount: null,
            headerTax: null,
            additionalCharges: null,
            grandTotal: '100.00',
            discountScope: 'unresolved',
            taxTreatment: 'unknown',
        });
        const explicitZero = reconcileInvoiceTotals(invoice({
            subtotal: '100.00',
            headerDiscount: '0.00',
            headerTax: '0.00',
            additionalCharges: '0.00',
            grandTotal: '100.00',
            taxTreatment: 'unknown',
        }));

        expect(missing.status).toBe('incomplete');
        expect(missing.computedTotal).toBeNull();
        expect(explicitZero).toMatchObject({ status: 'matched', computedTotal: '100.00' });
    });

    it('uses calculated line totals when tax and additional charges are not printed', () => {
        const result = reconcileInvoiceTotals({
            subtotal: '300.00',
            headerDiscount: null,
            headerTax: null,
            additionalCharges: null,
            grandTotal: '240.00',
            discountScope: 'lines',
            subtotalBasis: 'gross',
            lineDiscounts: ['60.00'],
            lineTaxes: [],
        });
        expect(result).toMatchObject({ status: 'matched', computedTotal: '240.00', difference: '0.00' });
        expect(result.warnings).toEqual([]);
    });

    it('reports the exact variance instead of altering values to force a match', () => {
        const source = invoice({ grandTotal: '99.98' });
        const original = JSON.parse(JSON.stringify(source));

        const result = reconcileInvoiceTotals(source);

        expect(result).toMatchObject({ status: 'mismatch', computedTotal: '100.00', invoiceTotal: '99.98', difference: '0.02' });
        expect(source).toEqual(original);
    });

    it('flags disagreement between line tax details and the invoice tax summary', () => {
        const result = reconcileInvoiceTotals(invoice({
            lineTaxes: ['4.00', '4.00'],
        }));

        expect(result.status).toBe('mismatch');
        expect(result.warnings.join(' ')).toContain('line tax amounts do not equal');
    });

    it('reports payment-summary mismatch without changing the invoice total', () => {
        const result = reconcileInvoiceTotals(invoice({
            amountPaid: '90.00',
            outstandingBalance: '9.98',
        }));

        expect(result.status).toBe('mismatch');
        expect(result.paymentStatus).toBe('mismatch');
        expect(result.computedTotal).toBe('100.00');
    });

    it('rejects a discount larger than subtotal instead of clamping it', () => {
        const result = reconcileInvoiceTotals(invoice({
            subtotal: '10.00',
            headerDiscount: '11.00',
            headerTax: '0.00',
            additionalCharges: '0.00',
            grandTotal: '0.00',
            taxTreatment: 'unknown',
        }));

        expect(result.status).toBe('incomplete');
        expect(result.computedTotal).toBeNull();
        expect(result.warnings.join(' ')).toContain('discount exceeds subtotal');
    });
});
describe('field-level invoice financial verification', () => {
    const line = {
        quantity: 2, unit: 'PKT', packageSize: '50 pcs', grossUnitPrice: 100, grossLineTotal: 200,
        netUnitPrice: 45, netLineTotal: 90, discount: 110, discountPercentage: 55,
    };

    it('reconciles eight 55 percent lines followed by a 35 percent line without sharing rates', () => {
        const items = Array.from({ length: 9 }, (_, index) => index < 8 ? { ...line } : {
            ...line, discountPercentage: 35, discount: 70, netUnitPrice: 65, netLineTotal: 130,
        });

        const result = inspectInvoiceFinancialFields({
            items, subtotal: 1800, subtotalBasis: 'gross', lineDiscountSummary: 950,
        });

        expect(result.issues).toEqual([]);
        expect(result.calculatedLines.map((row) => row.effectivePercentage))
            .toEqual([...Array(8).fill('55.00'), '35.00']);
    });

    it('finds an incorrect percentage by row while preserving mixed discounts and printed purchase units', () => {
        const wrong = { ...line, netUnitPrice: 65, netLineTotal: 130, discount: 70 };
        const fixed = { quantity: 3, unitPrice: 80, lineTotal: 210, discount: 30 };
        const input = { items: [line, wrong, fixed], subtotal: 640, subtotalBasis: 'gross', lineDiscountSummary: 210 };
        const report = inspectInvoiceFinancialFields(input);

        expect(report.issues).toContainEqual(expect.objectContaining({
            index: 1, field: 'discountPercentage', current: 55, expected: '35.00',
        }));
        expect(report.issues).toContainEqual(expect.objectContaining({
            index: 1, field: 'netLineTotal', current: 130, expected: '90.00',
        }));
        expect(report.calculatedLines.map(({ gross, effectivePercentage }) => [gross, effectivePercentage]))
            .toEqual([['200.00', '55.00'], ['200.00', '35.00'], ['240.00', '12.50']]);
        expect(wrong.discountPercentage).toBe(55);
        expect(inspectInvoiceFinancialFields({ ...input, items: [line, { ...wrong, discountPercentage: 35 }, fixed] }).issues)
            .toEqual([]);
    });

    it('detects conflicting gross amounts, line discounts, net totals and subtotals separately', () => {
        const report = inspectInvoiceFinancialFields({
            items: [{ ...line, grossLineTotal: 195, discount: 100, netLineTotal: 85 }],
            subtotal: 195, subtotalBasis: 'gross', lineDiscountSummary: 110,
        });
        expect(report.issues).toEqual(expect.arrayContaining([
            expect.objectContaining({ index: 0, field: 'grossLineTotal', expected: '200.00' }),
            expect.objectContaining({ index: 0, field: 'discount', expected: '115.00' }),
            expect.objectContaining({ index: 0, field: 'netLineTotal', expected: '90.00' }),
            expect.objectContaining({ index: null, field: 'invoiceSubtotal', expected: '200.00' }),
            expect.objectContaining({ index: null, field: 'invoiceLineDiscountSummary', expected: '100.00' }),
        ]));
    });

    it('accepts cent rounding, uses explicit line tax and keeps an ambiguous discount unresolved', () => {
        const report = inspectInvoiceFinancialFields({
            items: [
                { quantity: 3, unitPrice: '1.2345', lineTotal: 3.71 },
                { ...line, netLineTotal: 108, tax: 18 },
                { quantity: 2, unitPrice: 50, lineTotal: 90, discountUnclassified: '10' },
            ],
            taxTreatment: 'exclusive',
        });
        expect(report.calculatedLines.slice(0, 2).map(({ gross, effectivePercentage }) => [gross, effectivePercentage]))
            .toEqual([['3.70', null], ['200.00', '55.00']]);
        expect(report.issues).toEqual([expect.objectContaining({ index: 2, field: 'discountUnclassified' })]);
    });

    it('accounts for net subtotals, exclusive tax, additional charges and signed rounding', () => {
        const result = reconcileInvoiceTotals({
            subtotal: '90.00', subtotalBasis: 'net', headerDiscount: '2.00', lineDiscounts: ['110.00'],
            headerTax: '18.00', additionalCharges: '1.00', rounding: '-0.02', grandTotal: '106.98',
            discountScope: 'both', taxTreatment: 'exclusive',
        });
        expect(result).toMatchObject({ status: 'matched', computedTotal: '106.98', discountUsed: '2.00' });
    });

    it('accepts a calculated line total when rate and quantity provide exact evidence', () => {
        const report = inspectInvoiceFinancialFields({
            items: [{ quantity: 2, unitPrice: '123.455', lineTotal: null }],
        });
        expect(report.issues).toEqual([]);
        expect(report.expectedNetSubtotal).toBe('246.91');
    });
});

describe('printed totals with calculated effective reductions', () => {
    it('does not report gross-rate and net-line arithmetic as a mismatch when the effective reduction is known', () => {
        expect(inspectPrintedLineTotals({
            rows: ['90.00'],
            rowAmounts: [{ quantity: '1', price: '120.00', total: '90.00', discount: '30.00', tax: '' }],
            subtotal: null, discount: null, grandTotal: '90.00', tax: null, charges: null,
        })).toMatchObject({ messages: [], blocks: false });
    });
});
