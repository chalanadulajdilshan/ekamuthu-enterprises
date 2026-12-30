import { describe, expect, it, vi } from 'vitest';
import fixture from '../fixtures/invoice-scanner/visual-invoice-transcription.json';
import { interpretInvoiceTranscription } from '../../resources/js/invoice-transcription.js';
import { cropInvoiceEvidence } from '../../resources/js/invoice-evidence-image.js';

describe('visual invoice transcription', () => {
    it('maps headings to exact printed cells and keeps leading zeros and percentage evidence', () => {
        const result = interpretInvoiceTranscription(fixture);
        expect(result.table[0].code).toEqual({ value: '0007', raw: '0007', row: 1, column: 1, heading: 'Code' });
        expect(result.table[2].grossUnit.value).toBe('18.00');
        expect(result.table[2].discountPercent).toMatchObject({ value: '35', raw: '35%', column: 7 });
        expect(result.table[2].netLine.value).toBe('292.50');
        expect(result.summary.lineDiscount).toMatchObject({ value: '377.50', entry: 2 });
        expect(result.summary.grandTotal).toMatchObject({ value: '472.50', entry: 6 });
        expect(result.warnings).toEqual([]);
    });

    it('reports a conflicting printed net amount without recalculating that field', () => {
        const input = structuredClone(fixture);
        input.rows[2][9] = '308.75';
        const result = interpretInvoiceTranscription(input);
        expect(result.table[2].netLine.value).toBe('308.75');
        expect(result.warnings.join(' ')).toContain('printed 308.75, calculated 292.50');
        expect(result.warnings.join(' ')).toContain('Difference from the printed grand total: 16.25');
    });

    it('does not infer an unlabeled discount, resolve duplicate price headings or use a handwritten total', () => {
        const result = interpretInvoiceTranscription({
            headings: ['Qty', 'Unit Price', 'Unit Price', 'Discount', 'Line Total'],
            rows: [['2', '10', '11', '55', null]],
            summary: [{ label: 'Grand Total', amount: '20.00', handwritten: true }],
            warnings: [],
        });
        expect(result.table[0]).toHaveProperty('quantity');
        expect(result.table[0]).not.toHaveProperty('unitPrice');
        expect(result.table[0]).not.toHaveProperty('discountPercent');
        expect(result.table[0]).not.toHaveProperty('lineTotal');
        expect(result.summary).toEqual({});
    });

    it('crops exactly the chosen region at its original pixel resolution', () => {
        const drawImage = vi.fn();
        const image = { width: 1000, height: 800 };
        const factory = (width, height) => ({ width, height, getContext: () => ({ drawImage }) });
        const cropped = cropInvoiceEvidence(image, factory, { left: 20, top: 50, right: 80, bottom: 75 });
        expect(cropped).toMatchObject({ width: 600, height: 200 });
        expect(drawImage).toHaveBeenCalledWith(image, 200, 400, 600, 200, 0, 0, 600, 200);
        expect(() => cropInvoiceEvidence(image, factory, { left: 60, top: 50, right: 60, bottom: 75 })).toThrow();
    });
});
