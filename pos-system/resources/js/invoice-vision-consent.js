export function bindInvoiceVisionConsent({ trigger, dialog, checkbox, confirm, cancel, onConfirm }) {
    trigger.addEventListener('click', (event) => {
        event.preventDefault();
        if (dialog.open) return;
        checkbox.checked = false;
        confirm.disabled = true;
        dialog.showModal();
    });

    checkbox.addEventListener('change', () => {
        confirm.disabled = !checkbox.checked;
    });
    cancel.addEventListener('click', () => dialog.close());
    // Escape should dismiss consent, without reaching the POS's global modal handler.
    dialog.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') event.stopPropagation();
    });
    confirm.addEventListener('click', () => {
        if (!dialog.open || !checkbox.checked) return;
        dialog.close();
        onConfirm();
    });
}
