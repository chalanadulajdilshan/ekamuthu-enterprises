import { describe, expect, it } from 'vitest';
import {
    createManualInvoiceReview,
    hasReliableDescriptionProductResolution,
    invoiceNumberTransferIssue,
    pendingSourceReview,
    sourceReviewImpact,
} from '../../resources/js/invoice-vision.js';

const descriptionMatch = {
    exact: true,
    exact_match_id: 12,
    match_conflict: null,
    matches: [{ id: 12, exact: true, match_method: 'exact_name' }],
};

describe('invoice source review impact', () => {
    it('starts manual entry with empty invoice values and no AI extraction claim', () => {
        const invoice = createManualInvoiceReview('LKR');

        expect(invoice.extractionMethod).toBe('Manual entry (free)');
        expect(invoice.aiStatus).toBe('No AI request was made.');
        expect(invoice.invoiceNumber).toBe('');
        expect(invoice.items).toEqual([]);
        expect(invoice.totals.grandTotal).toBeNull();
        expect(invoice.unsupported).toEqual([]);
        expect(invoice.warnings).toEqual([]);
    });

    it('blocks transfer until the invoice number is manually verified', () => {
        expect(invoiceNumberTransferIssue('')).toBe('Verify and enter the invoice number before transfer.');
        expect(invoiceNumberTransferIssue('   ')).toBe('Verify and enter the invoice number before transfer.');
        expect(invoiceNumberTransferIssue('SYN-INV-001')).toBeNull();
    });

    it('resolves an unreadable code only when one compatible exact-description match is selected', () => {
        expect(hasReliableDescriptionProductResolution({
            matchResult: descriptionMatch,
            selectedProductId: 12,
            unitCompatible: true,
        })).toBe(true);

        const code = {
            field: 'product_code',
            row: 1,
            status: 'unreadable',
            raw: '03',
            reviewClassification: 'blocking',
        };
        const context = { resolvedProductRows: new Set([1]) };
        expect(sourceReviewImpact(code, context)).toBe('resolved');
        expect(pendingSourceReview({ sourceReview: [code] }, context)).toBe(false);
    });

    it.each([
        [{ ...descriptionMatch, exact: false }, 12, true],
        [{ ...descriptionMatch, match_conflict: 'Description conflict' }, 12, true],
        [{ ...descriptionMatch, matches: [{ id: 12, exact: true, match_method: 'name_candidate' }] }, 12, true],
        [descriptionMatch, 99, true],
        [descriptionMatch, 12, false],
    ])('keeps an uncertain product identity unresolved when the match is not reliable', (matchResult, selectedProductId, unitCompatible) => {
        expect(hasReliableDescriptionProductResolution({
            matchResult,
            selectedProductId,
            unitCompatible,
        })).toBe(false);

        const code = { field: 'product_code', row: 1, status: 'unreadable', reviewClassification: 'blocking' };
        expect(pendingSourceReview({ sourceReview: [code] })).toBe(true);
    });

    it('resolves supplier identity from a selected existing supplier without replacing source evidence', () => {
        const supplier = {
            field: 'supplier.name',
            status: 'unreadable',
            raw: null,
            reviewClassification: 'needs_review',
        };
        expect(sourceReviewImpact(supplier)).toBe('unresolved_non_blocking');
        expect(sourceReviewImpact(supplier, { supplierResolved: true })).toBe('resolved');
        expect(supplier.raw).toBeNull();
    });

    it('classifies a handwritten payment note as reference only, not payment evidence', () => {
        const note = {
            kind: 'handwritten',
            field: 'payment_note',
            status: 'ambiguous',
            raw: 'මුදල් දීමට තිබේ.',
            reviewClassification: 'informational',
        };
        expect(sourceReviewImpact(note)).toBe('reference_only');
        expect(pendingSourceReview({ sourceReview: [note] })).toBe(false);
    });

    it('continues to block unresolved handwritten purchase amendments', () => {
        const amendment = {
            kind: 'handwritten',
            field: 'discount',
            status: 'ambiguous',
            raw: 'uncertain handwritten discount',
            reviewClassification: 'blocking',
        };
        expect(sourceReviewImpact(amendment)).toBe('unresolved_transaction_critical');
        expect(pendingSourceReview({ sourceReview: [amendment] })).toBe(true);
    });

    it('labels non-critical uncertain readings without requiring confirmation', () => {
        expect(sourceReviewImpact({
            field: 'extra_reference',
            status: 'ambiguous',
            reviewClassification: 'needs_review',
        })).toBe('unresolved_non_blocking');
    });

    it('keeps source evidence for a deleted invoice row without blocking the edited transaction', () => {
        const code = {
            field: 'product_code',
            row: 1,
            status: 'unreadable',
            reviewClassification: 'blocking',
        };
        const context = { deletedProductRows: new Set([1]) };

        expect(sourceReviewImpact(code, context)).toBe('unresolved_non_blocking');
        expect(pendingSourceReview({ sourceReview: [code] }, context)).toBe(false);
        expect(code.status).toBe('unreadable');
    });
});
