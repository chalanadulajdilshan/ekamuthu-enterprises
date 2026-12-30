import { describe, expect, it } from 'vitest';
import {
    calculateManualPaymentBalance,
    grnTotalsForLineDiscountedInvoice,
    reconcileGrnImport,
} from '../../resources/js/invoice-grn.js';

const line = (overrides = {}) => ({
    productId: 1,
    quantity: 1,
    unitPrice: 10,
    unit: 'pcs',
    unitResolved: true,
    discount: '0.00',
    tax: '0.00',
    lineTotal: '10.00',
    ...overrides,
});

const transfer = (overrides = {}) => ({
    posCurrency: 'LKR',
    selectedSupplierId: 7,
    duplicateInvoice: false,
    invoice: {
        currency: 'LKR',
        totals: {
            subtotal: '10.00',
            discount: '0.00',
            tax: '0.00',
            additionalCharges: '0.00',
            grandTotal: '10.00',
            amountPaid: '',
            outstandingBalance: '',
        },
    },
    items: [line()],
    grnLines: [{ quantity: 1, unitPrice: 10 }],
    grnDiscount: '0.00',
    ...overrides,
});

describe('invoice-to-GRN reconciliation', () => {
    it.each(['cash', 'bank', 'card', 'cheque'])('checks manual %s payments at cent precision', method => {
        const balance = amount => calculateManualPaymentBalance({ method, amount, invoiceTotal: '2405.75' });
        expect(balance('1000')).toMatchObject({ valid: true, outstanding: '1405.75' });
        expect(balance('2405.75')).toMatchObject({ valid: true, outstanding: '0.00' });
        for (const amount of ['2405.751', '2405.76', '-1', '1e2', '']) expect(balance(amount).valid).toBe(false);
    });

    it('calculates balances only from manually selected supported payment details', () => {
        expect(calculateManualPaymentBalance({
            method: 'cash',
            amount: '500.00',
            invoiceTotal: '2405.75',
        })).toMatchObject({
            valid: true,
            paid: '500.00',
            outstanding: '1905.75',
            warnings: [],
        });
        expect(calculateManualPaymentBalance({
            method: 'credit',
            amount: '',
            invoiceTotal: '2405.75',
        })).toMatchObject({ valid: true, paid: '0.00', outstanding: '2405.75' });
        expect(calculateManualPaymentBalance({
            method: 'other',
            amount: '1.00',
            invoiceTotal: '10.00',
        }).valid).toBe(false);
        expect(calculateManualPaymentBalance({
            method: 'cash',
            amount: '11.00',
            invoiceTotal: '10.00',
        }).warnings).toContain('Amount paid exceeds the current invoice total.');
        expect(calculateManualPaymentBalance({
            method: 'cash',
            amount: '',
            invoiceTotal: '10.00',
        }).valid).toBe(false);
    });

    it('blocks a positive quantity that rounds to zero at GRN precision', () => {
        const result = reconcileGrnImport(transfer({
            items: [line({ quantity: '0.0004', lineTotal: '0.00' })],
            grnLines: [{ quantity: '0.0004', unitPrice: 10 }],
        }));
        expect(result.status).toBe('blocked');
        expect(result.warnings).toContain('Invoice item 1 quantity or unit price is invalid.');
    });
    it('blocks VAT that the existing GRN schema cannot represent and preserves the variance', () => {
        const source = transfer({
            invoice: {
                currency: 'LKR',
                totals: {
                    subtotal: '7692.50',
                    discount: '150.00',
                    tax: '1384.65',
                    additionalCharges: '0.00',
                    grandTotal: '8927.15',
                    amountPaid: '',
                    outstandingBalance: '',
                },
            },
            items: [
                line({ quantity: 20, unitPrice: 235, lineTotal: '4700.00' }),
                line({ quantity: 15, unitPrice: 78, lineTotal: '1170.00' }),
                line({ quantity: 25, unitPrice: 9.5, lineTotal: '237.50' }),
                line({ quantity: 5, unitPrice: 85, lineTotal: '425.00' }),
                line({ quantity: 8, unitPrice: 145, lineTotal: '1160.00' }),
            ],
            grnLines: [
                { quantity: 20, unitPrice: 235 },
                { quantity: 15, unitPrice: 78 },
                { quantity: 25, unitPrice: 9.5 },
                { quantity: 5, unitPrice: 85 },
                { quantity: 8, unitPrice: 145 },
            ],
            grnDiscount: '150.00',
        });
        const original = JSON.parse(JSON.stringify(source));

        const result = reconcileGrnImport(source);

        expect(result).toMatchObject({
            status: 'blocked',
            invoiceTotal: '8927.15',
            grnTotal: '7542.50',
            difference: '1384.65',
        });
        expect(result.warnings.join(' ')).toContain('tax');
        expect(source).toEqual(original);
    });

    it('allows an exactly reconciled invoice with explicit zero tax and charges', () => {
        expect(reconcileGrnImport(transfer())).toMatchObject({
            status: 'matched',
            invoiceTotal: '10.00',
            grnTotal: '10.00',
            difference: '0.00',
        });
    });

    it('reconciles an invoice discount embedded once in net unit cost while the reference-cost rule is active', () => {
        const discounted = transfer({
            invoice: {
                currency: 'LKR',
                totals: {
                    subtotal: '2250.00',
                    discount: '0.00',
                    tax: null,
                    additionalCharges: null,
                    grandTotal: '2250.00',
                },
            },
            items: [line({
                quantity: 2,
                unitPrice: 1125,
                discount: '0.00',
                sourceDiscount: '2750.00',
                discountIncludedInUnitPrice: true,
                lineTotal: '2250.00',
            })],
            grnLines: [{ quantity: 2, unitPrice: 1125 }],
            grnDiscount: '0.00',
        });

        expect(reconcileGrnImport(discounted).status).toBe('matched');
        expect(reconcileGrnImport(discounted)).toMatchObject({
            status: 'matched',
            grnTotal: '2250.00',
            difference: '0.00',
        });
    });

    it('treats a matching printed discount aggregate as line discounts only after that scope is confirmed', () => {
        const totals = {
            subtotal: '100.00',
            discount: '10.00',
            lineDiscountSummary: '10.00',
            tax: '0.00',
            additionalCharges: '0.00',
            rounding: '0.00',
            grandTotal: '90.00',
        };
        const financialAudit = {
            issues: [],
            expectedNetSubtotal: '90.00',
            printedLineDifference: '0.00',
            expectedNetGrandDifference: '0.00',
        };
        const items = [line({
            unitPrice: 90,
            discount: '0.00',
            sourceDiscount: '10.00',
            discountIncludedInUnitPrice: true,
            lineTotal: '90.00',
        })];

        expect(grnTotalsForLineDiscountedInvoice({
            items, totals, discountScope: 'lines', financialAudit,
        })).toMatchObject({ subtotal: '90.00', discount: '0.00', grandTotal: '90.00' });
        expect(grnTotalsForLineDiscountedInvoice({
            items, totals, discountScope: 'both', financialAudit,
        })).toBeNull();
        expect(grnTotalsForLineDiscountedInvoice({
            items, totals: { ...totals, discount: '11.00' }, discountScope: 'lines', financialAudit,
        })).toBeNull();
    });

    it('blocks GRN reconciliation when a printed line amount differs from the calculated net cost', () => {
        const result = reconcileGrnImport(transfer({
            invoice: {
                currency: 'LKR',
                totals: {
                    subtotal: '2250.00',
                    discount: '0.00',
                    tax: null,
                    additionalCharges: null,
                    grandTotal: '2250.00',
                },
            },
            items: [line({
                quantity: 2,
                unitPrice: 1125,
                discount: '0.00',
                discountIncludedInUnitPrice: true,
                lineTotal: '2253.00',
            })],
            grnLines: [{ quantity: 2, unitPrice: 1125 }],
            grnDiscount: '0.00',
        }));

        expect(result.status).toBe('blocked');
        expect(result.warnings.join(' ')).toContain('line total differs');
    });

    it('blocks non-zero additional charges and line adjustments instead of dropping them', () => {
        const charges = reconcileGrnImport(transfer({
            invoice: { ...transfer().invoice, totals: { ...transfer().invoice.totals, additionalCharges: '2.00', grandTotal: '12.00' } },
        }));
        const lineDiscount = reconcileGrnImport(transfer({ items: [line({ discount: '1.00' })] }));

        expect(charges.status).toBe('blocked');
        expect(charges.warnings.join(' ').toLowerCase()).toContain('additional charges');
        expect(lineDiscount.status).toBe('blocked');
        expect(lineDiscount.warnings.join(' ')).toContain('line discount');
    });

    it('does not require unprinted tax or charge fields to be supplied', () => {
        const result = reconcileGrnImport(transfer({
            invoice: { ...transfer().invoice, totals: { ...transfer().invoice.totals, tax: null, additionalCharges: null } },
        }));
        expect(result.status).toBe('matched');
        expect(result.warnings).toEqual([]);
    });

    it('blocks unmatched items, missing required totals, duplicate invoices and currency mismatch', () => {
        expect(reconcileGrnImport(transfer({ items: [line({ productId: null })] })).status).toBe('blocked');
        expect(reconcileGrnImport(transfer({
            invoice: { currency: 'LKR', totals: { ...transfer().invoice.totals, tax: null, additionalCharges: null } },
        })).status).toBe('matched');
        expect(reconcileGrnImport(transfer({ duplicateInvoice: true })).status).toBe('blocked');
        expect(reconcileGrnImport(transfer({
            invoice: { ...transfer().invoice, currency: 'USD' },
        })).status).toBe('blocked');
    });

    it('blocks changes to stock quantity even when the extended cost is unchanged', () => {
        const result = reconcileGrnImport(transfer({
            grnLines: [{ quantity: 2, unitPrice: 5 }],
        }));
        expect(result.status).toBe('blocked');
        expect(result.warnings.join(' ')).toContain('quantity or unit price');
    });

    it('blocks a missing price even on a free line', () => {
        const result = reconcileGrnImport(transfer({
            items: [line(), line({ unitPrice: 0, lineTotal: '0.00' })],
            grnLines: [line(), line({ unitPrice: null })],
        }));
        expect(result.status).toBe('blocked');
        expect(result.warnings.join(' ')).toContain('invalid quantity or unit price');
    });

    it('blocks when a transferred POS unit is changed in the GRN form', () => {
        const result = reconcileGrnImport(transfer({
            items: [line({ unitId: 3 })],
            grnLines: [{ quantity: 1, unitPrice: 10, unitId: 4 }],
        }));

        expect(result.status).toBe('blocked');
        expect(result.warnings.join(' ')).toContain('POS unit differs');
    });

    it('retains fractional cent rates through GRN reconciliation', () => {
        const payload = transfer();
        payload.invoice.totals.subtotal = payload.invoice.totals.grandTotal = '1721.25';
        payload.items = [line({ quantity: 2, unitPrice: '860.625', lineTotal: '1721.25' })];
        payload.grnLines = [{ quantity: 2, unitPrice: '860.6250' }];
        expect(reconcileGrnImport(payload).status).toBe('matched');
        payload.grnLines[0].unitPrice = '860.626';
        expect(reconcileGrnImport(payload).status).toBe('blocked');
    });

    it('uses the same per-line cent rounding as the GRN purchase service', () => {
        const result = reconcileGrnImport(transfer({
            invoice: {
                currency: 'LKR',
                totals: {
                    subtotal: '1.02',
                    discount: '0.00',
                    tax: '0.00',
                    additionalCharges: '0.00',
                    grandTotal: '1.02',
                    amountPaid: '',
                    outstandingBalance: '',
                },
            },
            items: [line({ quantity: 1.005, unitPrice: 1.01, lineTotal: '1.02' })],
            grnLines: [{ quantity: 1.005, unitPrice: 1.01 }],
        }));

        expect(result).toMatchObject({ status: 'matched', grnSubtotal: '1.02' });
    });
});
