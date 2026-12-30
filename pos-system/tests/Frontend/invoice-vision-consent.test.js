import { describe, expect, it, vi } from 'vitest';
import { bindInvoiceVisionConsent } from '../../resources/js/invoice-vision-consent.js';

function setup() {
    const trigger = new EventTarget();
    const checkbox = Object.assign(new EventTarget(), { checked: true });
    const confirm = Object.assign(new EventTarget(), { disabled: false });
    const cancel = new EventTarget();
    const dialog = Object.assign(new EventTarget(), {
        open: false,
        showModal() { this.open = true; },
        close() { this.open = false; },
    });
    const onConfirm = vi.fn();
    bindInvoiceVisionConsent({ trigger, dialog, checkbox, confirm, cancel, onConfirm });
    return { trigger, dialog, checkbox, confirm, cancel, onConfirm };
}

describe('review-stage invoice vision consent', () => {
    it('intercepts Enable Groq Vision and opens consent without starting a scan', () => {
        const { trigger, dialog, checkbox, confirm, onConfirm } = setup();
        const click = new Event('click', { cancelable: true });
        trigger.dispatchEvent(click);
        expect(click.defaultPrevented).toBe(true);
        expect(dialog.open).toBe(true);
        expect(checkbox.checked).toBe(false);
        expect(confirm.disabled).toBe(true);
        expect(onConfirm).not.toHaveBeenCalled();
    });

    it('cancels without starting a scan or retaining unconfirmed consent', () => {
        const { trigger, dialog, checkbox, confirm, cancel, onConfirm } = setup();
        trigger.dispatchEvent(new Event('click'));
        checkbox.checked = true;
        checkbox.dispatchEvent(new Event('change'));
        cancel.dispatchEvent(new Event('click'));
        confirm.dispatchEvent(new Event('click'));
        expect(onConfirm).not.toHaveBeenCalled();
        expect(dialog.open).toBe(false);
        trigger.dispatchEvent(new Event('click'));
        expect(checkbox.checked).toBe(false);
        expect(confirm.disabled).toBe(true);
    });

    it('requires consent and a separate scan confirmation before replacing the review', () => {
        const { trigger, dialog, checkbox, confirm, onConfirm } = setup();
        trigger.dispatchEvent(new Event('click'));
        confirm.dispatchEvent(new Event('click'));
        expect(dialog.open).toBe(true);
        expect(onConfirm).not.toHaveBeenCalled();
        checkbox.checked = true;
        checkbox.dispatchEvent(new Event('change'));
        expect(confirm.disabled).toBe(false);
        expect(onConfirm).not.toHaveBeenCalled();
        confirm.dispatchEvent(new Event('click'));
        confirm.dispatchEvent(new Event('click'));
        expect(dialog.open).toBe(false);
        expect(onConfirm).toHaveBeenCalledTimes(1);
    });
});
