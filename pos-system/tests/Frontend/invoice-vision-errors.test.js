import { describe, expect, it } from 'vitest';
import { classifyVisionFailure, describeVisionFailure } from '../../resources/js/invoice-vision-errors.js';
import { quarantineLocalAmounts, deriveEffectiveLineAmounts, inspectInvoiceFinancialFields, calculateNetPurchaseUnitCost } from '../../resources/js/invoice-totals.js';

describe('invoice failure review', () => {
    it.each([
        [{status:409}, 'duplicate'], [{status:503,limit:{limit_type:'spending'}},'budget'],
        [{status:504},'network'], [{kind:'network'},'network'], [{status:422},'authorization'],
        [{status:403},'authorization'], [{kind:'consent'},'authorization'],
        [{limit:{limit_type:'per_minute'}},'request_limit'], [{status:502},'provider'],
    ])('shows a concise, actionable summary for %j', (failure, kind) => {
        const error = {...failure, message:'Exact server detail'};
        expect(classifyVisionFailure(error)).toBe(kind);
        expect(describeVisionFailure(error)).toContain('Scan locally');
        expect(describeVisionFailure(error,true)).toContain('Your current review is preserved.');
    });

    it('confirms that a backend-rejected cumulative request was not submitted', () => {
        const message = describeVisionFailure({
            status: 503,
            limit: {limit_type: 'normal_request_budget', external_request_submitted: false},
            message: 'The cumulative normal-mode request limit has been reached. No external request was submitted.',
        });
        expect(message).toContain('AI request limit reached.');
        expect(message).toContain('No external request was submitted.');
        expect(message).toContain('Your uploaded invoice is still available.');
        expect(message).toContain('Scan locally');
    });

    it('does not claim that a request was avoided when status is uncertain', () => {
        const message = describeVisionFailure({status: 504, message: 'Gateway timeout'});
        expect(message).toContain('The request status is unknown.');
        expect(message).not.toContain('No external request was submitted.');
    });

    const row = {quantity:26,unitPrice:218000,discountPercentage:8500,lineTotal:28};
    it.each([8500,100.00001,-1,'bad'])('never infers an effective discount from an invalid %s percent', discountPercentage => {
        const item = {...row,discountPercentage};
        const audit = inspectInvoiceFinancialFields({items:[item]});
        expect(audit.issues[0].field).toBe('discountPercentage');
        expect(audit.calculatedLines[0]).toMatchObject({effectivePercentage:null,expectedDiscount:null,
            effectiveDiscount:null,net:null,expectedNet:null,printedNet:'28.00'});
        expect(audit.expectedNetSubtotal).toBeNull();
        expect(deriveEffectiveLineAmounts([item]).complete).toBe(false);
        expect(calculateNetPurchaseUnitCost(item).supported).toBe(false);
    });
    it('preserves evidence but withholds the reported OCR row from the working amounts', () => {
        const raw = {items:[row],totals:{grandTotal:null,subtotal:5668000},rawText:'26 218000 8500% 28',warnings:[]};
        const result = quarantineLocalAmounts(raw);
        expect(result.originalRows).toEqual([row]);
        expect(result.originalTotals.subtotal).toBe(5668000);
        expect(result.totals.subtotal).toBeNull();
        const corrected = {...result.items[0],quantity:2,unitPrice:100};
        expect(calculateNetPurchaseUnitCost(corrected).supported).toBe(false);
        expect(calculateNetPurchaseUnitCost({...corrected,discountPercentage:0}).supported).toBe(true);
        expect(result.rawText).toBe(raw.rawText);
        expect(result.items[0]).toMatchObject({quantity:null,unitPrice:null,discountPercentage:null,
            lineTotal:null,verifyDiscount:true,originalValues:row});
        expect(inspectInvoiceFinancialFields({items:[{...result.items[0],quantity:2,unitPrice:100}]}).expectedNetSubtotal).toBeNull();
        expect(row.discountPercentage).toBe(8500);
    });
});
