import { createWorker } from 'tesseract.js';
import workerUrl from 'tesseract.js/dist/worker.min.js?url';
import coreUrl from 'tesseract.js-core/tesseract-core-lstm.wasm.js?url';
import englishDataUrl from '@tesseract.js-data/eng/4.0.0_best_int/eng.traineddata.gz?url';
import { OCR_REVIEW_THRESHOLD, parseInvoiceOcr, pdfTextFromLayout, rasterWords, candidateRegions } from './invoice-parser.js';
import { quarantineLocalAmounts, calculateNetPurchaseUnitCost, supportsNativeArnCost, inspectInvoiceFinancialFields, inspectPrintedLineTotals, reconcileInvoiceTotals, sumPrintedAmounts, zeroVarianceLineDiscrepancyNote } from './invoice-totals.js';
import { normalizeInvoiceCurrency, normalizeInvoiceUnit, resolveInvoiceUnit, verifiedPurchaseRateForUnit } from './invoice-semantics.js';
import {
    createManualInvoiceReview, hasReliableDescriptionProductResolution, invoiceNumberTransferIssue, pendingSourceReview,
    sourceReviewImpact, normalizeVisionInvoice,
} from './invoice-vision.js';
import { mountPreprocessing } from './invoice-preprocessing.js';
import { reusableVisionResult } from './invoice-vision-cache.js';
import { bindInvoiceVisionConsent } from './invoice-vision-consent.js';
import { classifyVisionFailure, describeVisionFailure } from './invoice-vision-errors.js';
import {
    calculateManualPaymentBalance,
    grnTotalsForLineDiscountedInvoice,
    invoiceQuantityMilli,
} from './invoice-grn.js';
import { mountInvoiceVisualReview } from './invoice-visual-review.js';

const modal = document.getElementById('invoiceScanner');
if (modal) {
    const storageKey = 'pos.invoiceScan.v2';
    const companyArnMode = modal.dataset.companyArnEnabled === 'true';
    const dialog = modal.querySelector('.invoice-scanner');
    const fileInput = document.getElementById('invoiceFile');
    const dropzone = document.getElementById('invoiceDropzone');
    const browse = document.getElementById('invoiceBrowse');
    const fileInfo = document.getElementById('invoiceFileInfo');
    const imagePreview = document.getElementById('invoiceImagePreview');
    const pdfPreview = document.getElementById('invoicePdfPreview');
    const placeholder = document.getElementById('invoicePreviewPlaceholder');
    const fileName = document.getElementById('invoiceFileName');
    const fileSize = document.getElementById('invoiceFileSize');
    const scanButton = document.getElementById('invoiceScan');
    const retryButton = document.getElementById('invoiceRetryScan');
    const backButton = document.getElementById('invoiceBack');
    const rotateButton = document.getElementById('invoiceRotate');
    const removeButton = document.getElementById('invoiceRemove');
    const replaceButton = document.getElementById('invoiceReplace');
    const viewInvoiceButton = document.getElementById('invoiceViewDocument');
    const invoiceDocumentDialog = document.getElementById('invoiceDocumentDialog');
    const invoiceDocumentImage = document.getElementById('invoiceDocumentImage');
    const invoiceDocumentPdf = document.getElementById('invoiceDocumentPdf');
    const progress = document.getElementById('invoiceProgress');
    const progressText = document.getElementById('invoiceProgressText');
    const progressPercent = document.getElementById('invoiceProgressPercent');
    const progressBar = document.getElementById('invoiceProgressBar');
    const progressFile = document.getElementById('invoiceProgressFile');
    const progressMethod = document.getElementById('invoiceProgressMethod');
    const progressAuthorization = document.getElementById('invoiceProgressAuthorization');
    const progressElapsed = document.getElementById('invoiceProgressElapsed');
    const scanError = document.getElementById('invoiceScanError');
    const fileError = document.getElementById('invoiceFileError');
    const review = document.getElementById('invoiceReview');
    const warnings = document.getElementById('invoiceWarnings');
    const continueButton = document.getElementById('invoiceContinue');
    const footerValidation = document.getElementById('invoiceFooterValidation');
    const requiredCount = document.getElementById('invoiceRequiredCount');
    const invoiceReconciliation = document.getElementById('invoiceReconciliation');
    const financialMatch = document.getElementById('invoiceFinancialMatch');
    const bulkUnit = document.getElementById('invoiceBulkUnit');
    const bulkUnitSource = document.getElementById('invoiceBulkUnitSource');
    const bulkUnitChoice = document.getElementById('invoiceBulkUnitChoice');
    const bulkUnitApply = document.getElementById('invoiceBulkUnitApply');
    const addInvoiceItemButton = document.getElementById('invoiceAddItem');
    const undoDeleteButton = document.getElementById('invoiceUndoDelete');
    const paymentMethodInput = document.getElementById('invoicePaymentMethod');
    const paymentPaidInput = document.getElementById('invoicePaymentPaid');
    const paymentOutstandingInput = document.getElementById('invoicePaymentOutstanding');
    const paymentReferenceInput = document.getElementById('invoicePaymentReference');
    const paymentError = document.getElementById('invoicePaymentError');
    const currencyEvidence = document.getElementById('invoiceCurrencyEvidence');
    const invoiceDiscountScope = document.getElementById('invoiceDiscountScope');
    const invoiceTaxTreatment = document.getElementById('invoiceTaxTreatment');
    const targetedRecovery = document.getElementById('invoiceTargetedRecovery');
    const targetedRecoveryItems = document.getElementById('invoiceTargetedRecoveryItems');
    const imageTools = document.getElementById('invoiceImageTools');
    const reviewFilter = document.getElementById('invoiceReviewFilter');
    const workspaceDocument = document.getElementById('invoiceWorkspaceDocument');
    let previewZoom = 1;
    let previewFit = 'page';
    let scanStartedAt = null;
    let elapsedTimer = null;
    let scanAuthorized = false;

    const itemsBody = document.getElementById('invoiceItems');
    const catalog = null;
    const productCreateUrl = modal.dataset.productCreateUrl;
    const openHandoffDb = () => new Promise((resolve, reject) => {
        const request = indexedDB.open('pos-invoice-review', 1);
        request.onupgradeneeded = () => request.result.createObjectStore('files');
        request.onerror = () => reject(request.error);
        request.onsuccess = () => resolve(request.result);
    });
    const saveHandoffFile = async (token, file) => {
        if (!file) return;
        const db = await openHandoffDb();
        await new Promise((resolve, reject) => {
            const transaction = db.transaction('files', 'readwrite');
            transaction.objectStore('files').put(file, token);
            transaction.oncomplete = resolve;
            transaction.onerror = () => reject(transaction.error);
        });
        db.close();
    };
    const loadHandoffFile = async (token) => {
        const db = await openHandoffDb();
        const file = await new Promise((resolve, reject) => {
            const request = db.transaction('files', 'readonly').objectStore('files').get(token);
            request.onerror = () => reject(request.error);
            request.onsuccess = () => resolve(request.result);
        });
        db.close();
        return file instanceof Blob ? file : null;
    };
    const rawText = document.getElementById('invoiceRawText');
    const supplierSelect = document.getElementById('invoiceSupplierMatch');
    const restoredNotice = document.getElementById('invoiceRestoredNotice');
    const allowVision = document.getElementById('invoiceAllowVision');
    const extractionMethodOptions = [...document.querySelectorAll('input[name="invoiceExtractionMethod"]')];
    const selectedExtractionMode = () => document.querySelector('input[name="invoiceExtractionMethod"]:checked')?.value || 'ocr';
    const cancelScan = document.getElementById('invoiceCancelScan');
    const extractionMethod = document.getElementById('invoiceExtractionMethod');
    const extractionDetail = document.getElementById('invoiceExtractionDetail');
    const retryVision = document.getElementById('invoiceRetryVision');
    const reviewConsent = document.getElementById('invoiceReviewConsent');
    const reviewVisionError = document.getElementById('invoiceVisionRetryError');
    const replaySavedButton = document.getElementById('invoiceReplaySaved');
    const saveOfflineReviewButton = document.getElementById('invoiceSaveOfflineReview');
    const singleRequestMode = modal.dataset.singleRequestFinalTest === 'true';
    const canManageMappings = modal.dataset.canManageMappings === 'true';
    const mappingApproveUrl = modal.dataset.mappingApproveUrl;
    const mappingIndexUrl = modal.dataset.mappingIndexUrl;
    const mappingDeactivateUrl = modal.dataset.mappingDeactivateUrl;
    const serverReplayAvailable = () => /^[a-f0-9]{64}$/.test(modal.dataset.replayDocumentHash || '');
    const mappingReview = document.getElementById('invoiceMappingReview');
    const mappingReviewContent = document.getElementById('invoiceMappingReviewContent');
    const renderVisionFailure = (container, error, reviewing = false) => {
        container.replaceChildren();
        const description = describeVisionFailure(error, reviewing);
        const headingEnd = description.indexOf('.');
        const heading = document.createElement('strong');
        heading.textContent = headingEnd === -1 ? description : description.slice(0, headingEnd + 1);
        container.append(heading);
        if (headingEnd !== -1 && description.slice(headingEnd + 1).trim()) {
            const message = document.createElement('p');
            message.textContent = description.slice(headingEnd + 1).trim();
            container.append(message);
        }
        const diagnostics = [
            error?.message,
            error?.status ? `HTTP ${error.status}` : '',
            error?.limit ? JSON.stringify(error.limit) : '',
        ].filter(Boolean);
        if (diagnostics.length) {
            const details = document.createElement('details');
            const summary = document.createElement('summary');
            summary.textContent = 'Technical details';
            const text = document.createElement('pre');
            text.textContent = diagnostics.join('\n');
            details.append(summary, text);
            container.append(details);
        }
    };
    const renderMappings = (mappings) => {
        if (!mappingReviewContent) return;
        if (!mappings.length) {
            mappingReviewContent.innerHTML = '<p class="muted">No approved mappings.</p>';
            return;
        }
        mappingReviewContent.innerHTML = `<div class="table-wrap"><table class="table invoice-mapping-table"><thead><tr><th>Supplier</th><th>Source</th><th>POS product</th><th>Status</th><th></th></tr></thead><tbody>${mappings.map((mapping) => `
            <tr><td>${esc(mapping.supplier_name)}</td><td>${esc(mapping.source_code || mapping.source_name || '—')}</td>
            <td>${esc(`${mapping.product_code || ''} · ${mapping.product_name || ''}`)}</td>
            <td>${Number(mapping.is_active) ? 'Active' : 'Inactive'}</td>
            <td>${Number(mapping.is_active) ? `<button type="button" class="btn btn-sm invoice-deactivate-mapping" data-mapping-id="${mapping.id}">Deactivate</button>` : '—'}</td></tr>`).join('')}</tbody></table></div>`;
    };
    const loadMappings = async () => {
        if (!mappingIndexUrl || !mappingReviewContent) return;
        mappingReviewContent.innerHTML = '<p class="muted">Loading mappings…</p>';
        const response = await fetch(mappingIndexUrl, { headers: { Accept: 'application/json' } });
        const body = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(body.message || 'Could not load mappings.');
        renderMappings(body.mappings || []);
    };
    mappingReview?.addEventListener('toggle', () => {
        if (mappingReview.open) loadMappings().catch((error) => {
            mappingReviewContent.innerHTML = `<p class="invoice-source-error">${esc(error.message)}</p>`;
        });
    });
    mappingReviewContent?.addEventListener('click', async (event) => {
        const button = event.target.closest('.invoice-deactivate-mapping');
        if (!button) return;
        button.disabled = true;
        const url = mappingDeactivateUrl.replace('__MAPPING__', encodeURIComponent(button.dataset.mappingId));
        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                body: JSON.stringify({ reason: 'Deactivated from scanner review' }),
            });
            const body = await response.json().catch(() => ({}));
            if (!response.ok) throw new Error(body.message || 'Could not deactivate mapping.');
            await loadMappings();
            toast('Approved mapping deactivated.');
        } catch (error) {
            button.disabled = false;
            toast(error.message, 'err');
        }
    });
    const visionName = modal.dataset.visionName;
    let selectedFile = null;
    let previewUrl = null;
    let rotation = 0;
    let extracted = null;
    let matching = null;
    let matchRequestVersion = 0;
    let supplierSelectionIsManual = false;
    let originalHeaderValues = {};
    let currentPayableTotal = null;
    let deletedItemIds = new Set();
    let deletedItemUndoStack = [];
    let headerConfidence = {};
    let editedHeaderFields = new Set();
    let duplicateInvoice = false;
    let duplicateCheckPending = false;
    let duplicateCheckFailed = false;
    let scanWarnings = [];
    let reconciliationActionMessages = [];
    let scanInProgress = false;
    let scanController = null;
    let cachedVision = null;
    let finalTestAttempted = false;
    let visualReview = null;
    const targetedReadings = new Map();
    let returnFocus = null;
    let modalWasOpen = false;

    const itemReviewId = (line, index) => {
        line.reviewId ||= line.evidenceId || `invoice-row-${index}`;
        return line.reviewId;
    };
    const isItemDeleted = (line, index) => deletedItemIds.has(itemReviewId(line, index));
    const activeInvoiceItems = () => (extracted?.items || [])
        .filter((line, index) => !isItemDeleted(line, index));
    const updateUndoDeleteButton = () => {
        undoDeleteButton.disabled = deletedItemUndoStack.length === 0;
        undoDeleteButton.classList.toggle('hidden', deletedItemUndoStack.length === 0);
    };
    const normalizeForReview = (data) => {
        const invoice = structuredClone(data.invoice);
        const printed = (entry) => entry.kind !== 'handwritten' && !['payment_note', 'payment_status'].includes(entry.field);
        for (const source of [invoice.document, ...invoice.items]) {
            if (source?.annotations) source.annotations = source.annotations.filter(printed);
            if (source?.field_evidence) source.field_evidence = source.field_evidence.filter(printed);
        }
        invoice.financials.handwritten_total = invoice.financials.handwritten_discount = null;
        invoice.warnings = (invoice.warnings || []).filter(message =>
            !/handwritten (?:delivery date|payment)|(?:Sinhala|English) payment note/i.test(message)
            || /obscur|unreadable|illegible/i.test(message));
        invoice.payment.method = null;
        invoice.payment.credit_days = null;
        const result = normalizeVisionInvoice({ ...data, invoice, baseCurrency: modal.dataset.baseCurrency });
        for (const line of result.items) {
            line.handwrittenInternalCodes = [];
            line.handwrittenSellingPrices = [];
        }
        result.rawText = JSON.stringify(data.invoice, null, 2);
        return result;
    };
    const manualPaymentBalance = () => calculateManualPaymentBalance({
        method: paymentMethodInput.value,
        amount: paymentPaidInput.value,
        invoiceTotal: currentPayableTotal,
    });
    const refreshPaymentBalance = () => {
        const isCredit = paymentMethodInput.value === 'credit';
        paymentPaidInput.readOnly = isCredit;
        if (isCredit) paymentPaidInput.value = '0.00';
        const payment = manualPaymentBalance();
        paymentOutstandingInput.value = payment.outstanding ?? '';
        paymentError.textContent = payment.warnings.join(' ');
        paymentError.classList.toggle('hidden', payment.valid);
        paymentError.classList.toggle('invoice-payment-warning', !payment.valid);
        return payment;
    };
    const recalculateEditedLine = (line, row, editedDiscountField = '') => {
        const quantity = row.querySelector('.invoice-item-qty').value;
        const grossUnitPrice = row.querySelector('.invoice-item-price').value;
        const amountInput = row.querySelector('.invoice-item-discount');
        const percentageInput = row.querySelector('.invoice-item-discount-percent');
        line.quantity = quantity === '' ? null : Number(quantity);
        line.unitPrice = grossUnitPrice === '' ? null : Number(grossUnitPrice);
        line.grossUnitPrice = line.unitPrice;

        if (editedDiscountField === 'percentage') {
            line.discount = null;
            line.discountPercentage = percentageInput.value === '' ? null : Number(percentageInput.value);
        } else if (editedDiscountField === 'amount') {
            line.discountPercentage = null;
            line.discount = amountInput.value === '' ? null : Number(amountInput.value);
        } else if (line.discountPercentage !== null && line.discountPercentage !== undefined) {
            line.discount = null;
        } else if (line.discount !== null && line.discount !== undefined) {
            line.discountPercentage = null;
        }

        const calculation = calculateNetPurchaseUnitCost({
            verifyDiscount: line.verifyDiscount,
            quantity,
            grossUnitPrice,
            discount: line.discount,
            discountPercentage: line.discountPercentage,
        });
        line.calculatedDiscountAmount = calculation.supported ? calculation.discountAmount : null;
        line.calculatedDiscountPercentage = calculation.supported && Number(calculation.grossLineTotal) > 0
            ? (Number(calculation.discountAmount) / Number(calculation.grossLineTotal) * 100).toFixed(4)
            : null;
        line.lineTotal = calculation.supported ? calculation.netLineTotal : null;
        line.netLineTotal = calculation.supported ? calculation.netLineTotal : null;
        line.grossLineTotal = calculation.supported ? calculation.grossLineTotal : null;
        line.netUnitPrice = calculation.supported ? Number(calculation.unitCost) : null;
        row.querySelector('.invoice-item-total').value = line.lineTotal ?? '';
        if (editedDiscountField !== 'amount') amountInput.value = line.discount ?? line.calculatedDiscountAmount ?? '';
        if (editedDiscountField !== 'percentage') percentageInput.value = line.discountPercentage ?? line.calculatedDiscountPercentage ?? '';
        return calculation;
    };

    const updateOfflineReplayAvailability = () => {
        const available = serverReplayAvailable() || (singleRequestMode && Boolean(selectedFile));
        replaySavedButton?.classList.toggle('hidden', !available);
        replaySavedButton?.classList.toggle('btn-primary', serverReplayAvailable());
        scanButton.classList.toggle('btn-primary', !serverReplayAvailable());
        if (replaySavedButton) replaySavedButton.disabled = scanInProgress || !available;
    };

    const updateVisionChoice = () => {
        const method = selectedExtractionMode();
        const aiOption = extractionMethodOptions.find((option) => option.value === 'ai');
        const canUseVision = Boolean(modal.dataset.visionUrl);
        document.getElementById('invoiceVisionConsent')?.classList.toggle('hidden',
            method !== 'ai' || modal.dataset.stage !== 'upload');
        aiOption.disabled = !canUseVision || (singleRequestMode && finalTestAttempted);
        if (singleRequestMode && finalTestAttempted) {
            if (allowVision) {
                allowVision.checked = false;
                allowVision.disabled = true;
            }
            document.getElementById('invoiceVisionConsent')?.classList.add('hidden');
            if (aiOption.checked) {
                document.querySelector('input[name="invoiceExtractionMethod"][value="ocr"]').checked = true;
            }
            document.getElementById('invoiceScanLabel').textContent = 'Scan locally';
            scanButton.disabled = scanInProgress || (selectedExtractionMode() !== 'manual' && !selectedFile);
            return;
        }
        if (allowVision) allowVision.disabled = false;
        if (method !== 'ai' && allowVision?.checked) allowVision.checked = false;
        document.getElementById('invoiceScanLabel').textContent = method === 'ai'
            ? 'Scan invoice' : method === 'manual' ? 'Start manual entry' : 'Scan locally';
        scanButton.disabled = scanInProgress
            || (method !== 'manual' && !selectedFile)
            || (method === 'ai' && (!canUseVision || !allowVision?.checked));
    };
    allowVision?.addEventListener('change', updateVisionChoice);
    extractionMethodOptions.forEach((option) => option.addEventListener('change', () => {
        if (option.value !== 'ai' && allowVision) allowVision.checked = false;
        updateVisionChoice();
    }));
    updateVisionChoice();

    const setStage = (stage) => {
        workspaceDocument.textContent = stage === 'review'
            ? extracted?.extractionMethod === 'Manual entry (free)' ? 'Manual invoice entry'
                : selectedFile?.name || (serverReplayAvailable() ? 'Archived invoice response' : fileName.textContent || 'Restored invoice review')
            : 'Upload an invoice to review it against the Item Master.';
        modal.dataset.stage = stage;
        dialog.dataset.stage = stage;
        review.classList.toggle('hidden', stage !== 'review');
        dialog.querySelector('.invoice-scanner-body').scrollTop = 0;
        scanButton.classList.toggle('hidden', stage !== 'upload');
        retryButton.classList.toggle('hidden', stage !== 'error');
        backButton.classList.toggle('hidden', stage !== 'review');
        continueButton.classList.toggle('hidden', stage !== 'review');
        dialog.querySelectorAll('[data-close]').forEach((button) => {
            button.classList.toggle('hidden', stage === 'scanning');
        });
        footerValidation.classList.toggle('hidden', stage !== 'review');
        progress.classList.toggle('hidden', stage !== 'scanning');
        scanError.classList.toggle('hidden', stage !== 'error');
        viewInvoiceButton.classList.toggle('hidden', stage !== 'review' || !selectedFile);
        visualReview?.setAvailable(stage === 'review' && /\.(?:jpe?g|png|webp)$/i.test(selectedFile?.name || ''));
        const canRetryVision = (stage === 'review' || stage === 'error') && modal.dataset.visionUrl && selectedFile
            && !(singleRequestMode && finalTestAttempted);
        retryVision.classList.toggle('hidden', !canRetryVision);
        retryVision.textContent = allowVision?.checked ? 'Retry AI Extraction' : `Enable ${visionName}`;
        updateOfflineReplayAvailability();
        saveOfflineReviewButton?.classList.toggle('hidden', stage !== 'review' || !singleRequestMode
            || !extracted?.diagnostics?.replay_archive_id);
        if (saveOfflineReviewButton) saveOfflineReviewButton.disabled = scanInProgress;
        updateVisionChoice();
        document.querySelectorAll('#invoiceScanner [data-invoice-step]').forEach((step) => {
            const stepName = step.dataset.invoiceStep;
            const activeStep = stage === 'review' ? 'review' : stage === 'transfer' ? 'transfer' : 'upload';
            const order = { upload: 1, review: 2, transfer: 3 };
            const state = order[stepName] < order[activeStep] ? 'complete'
                : stepName === activeStep ? 'current' : 'upcoming';
            step.dataset.state = state;
            step.classList.toggle('is-current', state === 'current');
            step.classList.toggle('is-complete', state === 'complete');
            if (state === 'current') step.setAttribute('aria-current', 'step');
            else step.removeAttribute('aria-current');
        });
        scanButton.disabled = scanInProgress
            || (selectedExtractionMode() !== 'manual' && !selectedFile)
            || (selectedExtractionMode() === 'ai' && (!modal.dataset.visionUrl || !allowVision?.checked));
        document.getElementById('invoiceModalHint').textContent = stage === 'review'
            ? (companyArnMode
                ? 'Item Master registrations save immediately. Stock and supplier outstanding change only after ARN confirmation.'
                : 'Transfer opens the existing GRN form for verification. Nothing is saved until you submit that form.')
            : (companyArnMode
                ? 'Scanning only reads the invoice. It does not create an ARN or change stock, supplier balances or payments.'
                : 'Scanning only reads the invoice. It does not create a GRN or change stock or payments.');
    };

    const focusInitial = () => {
        if (!modal.classList.contains('open')) return;
        const target = modal.dataset.stage === 'review' ? document.getElementById('invoiceReviewHeading')
            : modal.dataset.stage === 'error' ? retryButton
                : modal.dataset.stage === 'scanning' ? cancelScan
                : selectedFile ? scanButton : dropzone;
        target?.focus();
    };

    document.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-open="invoiceScanner"]');
        if (trigger) returnFocus = trigger;
    });

    const modalObserver = new MutationObserver(() => {
        const isOpen = modal.classList.contains('open');
        if (isOpen === modalWasOpen) return;
        modalWasOpen = isOpen;
        modal.setAttribute('aria-hidden', isOpen ? 'false' : 'true');
        if (isOpen) window.requestAnimationFrame(focusInitial);
        else {
            if (reviewConsent.open) reviewConsent.close();
            if (visualReview?.dialog.open) visualReview.dialog.close();
            scanController?.abort();
            pixels.stop();
            if (returnFocus?.isConnected) returnFocus.focus();
        }
    });
    modalObserver.observe(modal, { attributes: true, attributeFilter: ['class'] });

    document.addEventListener('keydown', (event) => {
        if (document.querySelector('.company-catalog-dialog[open]')) return;
        if (!modal.classList.contains('open') || dialog.getAttribute('role') !== 'dialog'
            || event.key !== 'Tab' || reviewConsent.open || visualReview?.dialog.open) return;
        const focusable = [...modal.querySelectorAll(
            'a[href], button:not([disabled]), input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex="0"]'
        )].filter((element) => !element.closest('.hidden') && element.getClientRects().length);
        if (!focusable.length) {
            event.preventDefault();
            modal.querySelector('.modal')?.focus();
            return;
        }
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && (document.activeElement === first || !modal.contains(document.activeElement))) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && (document.activeElement === last || !modal.contains(document.activeElement))) {
            event.preventDefault();
            first.focus();
        }
    });

    const fieldIds = [
        'invoiceSupplierName', 'invoiceSupplierCode', 'invoiceSupplierPhone', 'invoiceSupplierEmail',
        'invoiceSupplierAddress', 'invoiceSupplierVatNumber', 'invoicePaymentTerms', 'invoiceNumber',
        'invoiceDate', 'invoiceDueDate', 'invoiceReferenceNumber', 'invoiceDeliveryNoteNumber',
        'invoicePoNumber', 'invoiceCurrency', 'invoiceSubtotal', 'invoiceDiscount', 'invoiceTax',
        'invoiceCharges', 'invoiceGrandTotal', 'invoiceAmountPaid', 'invoiceBalance',
        'invoiceLineDiscountSummary', 'invoiceRounding',
    ];

    const captureHeaderValues = () => {
        originalHeaderValues = Object.fromEntries(fieldIds.map((id) => [id, document.getElementById(id).value]));
        editedHeaderFields = new Set();
    };

    const updateElapsedIndicator = () => {
        if (!scanStartedAt) return;
        const elapsedSeconds = Math.max(0, Math.floor((Date.now() - scanStartedAt) / 1000));
        const minutes = Math.floor(elapsedSeconds / 60);
        const seconds = String(elapsedSeconds % 60).padStart(2, '0');
        progressElapsed.textContent = `Elapsed ${minutes}:${seconds}`;
    };

    const setProgress = (label, actualProgress = null) => {
        progress.classList.remove('hidden');
        progressText.textContent = label;
        const method = selectedExtractionMode();
        progressFile.textContent = selectedFile
            ? `${selectedFile.name} · ${fileSize.textContent}` : 'Manual invoice entry';
        progressMethod.textContent = method === 'ai' ? 'OpenAI Vision'
            : method === 'manual' ? 'Manual entry' : 'Local OCR / PDF Text';
        progressAuthorization.textContent = method === 'ai' && scanAuthorized
            ? 'Authorized for this scan' : '';
        if (Number.isFinite(actualProgress)) {
            const percent = Math.max(0, Math.min(100, actualProgress * 100));
            progressBar.value = percent;
            progressPercent.textContent = `Current page ${Math.round(percent)}%`;
            progressPercent.classList.remove('hidden');
        } else {
            progressBar.removeAttribute('value');
            progressPercent.classList.add('hidden');
            updateElapsedIndicator();
        }
        updateElapsedIndicator();
    };

    const clearPreview = () => {
        pixels.clear();
        if (invoiceDocumentDialog.open) invoiceDocumentDialog.close();
        invoiceDocumentImage.removeAttribute('src');
        invoiceDocumentPdf.removeAttribute('src');
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        previewUrl = null;
        imagePreview.src = '';
        pdfPreview.src = '';
        imagePreview.classList.add('hidden');
        pdfPreview.classList.add('hidden');
        placeholder.classList.remove('hidden');
    };

    const displayExtraction = () => {
        if (!extracted) return;
        extractionMethod.textContent = extracted.extractionMethod || 'Local extraction';
        extractionDetail.textContent = [extracted.aiStatus,
            extracted.document && `Document type: ${extracted.document.type.replaceAll('_', ' ')}`,
        ].filter(Boolean).join(' · ');
        renderSourceReview();
        renderDiagnostics();
    };

    const diagnosticViews = document.getElementById('invoiceDiagnosticViews');
    const copyDiagnostic = document.getElementById('invoiceCopyDiagnostic');
    const copyStatus = document.getElementById('invoiceCopyDiagnosticStatus');

    const renderDiagnostics = () => {
        const details = extracted.diagnostics;
        const meta = document.getElementById('invoiceDiagnosticMeta');
        meta.textContent = details ? [
            [details.provider, details.model].filter(Boolean).join(' / '),
            details.prompt_version,
            details.preprocessing && details.preprocessing + ' · sent ' + details.variants.join(' / '),
            details.reasoning_tokens != null && `${details.reasoning_tokens} reasoning (included)`,
            details.estimated_usd != null && `Estimated USD ${details.estimated_usd.toFixed(4)} / cumulative ${details.cumulative_usd.toFixed(4)}`,
            details.pages != null && `${details.pages} page(s)`,
            details.elapsed_ms != null && `${details.elapsed_ms} ms`,
            details.usage_unknown && 'Usage unavailable. Local budget reservation retained.',
            !details.usage_unknown && details.input_tokens != null && details.output_tokens != null && `${details.input_tokens} input / ${details.output_tokens} output tokens`,
        ].filter(Boolean).join(' \u00b7 ') : '';
        const views = [];
        const source = extracted.rawText?.trim();
        if (source && details) {
            try {
                const data = JSON.parse(source);
                const fields = ['supplier', 'invoice', 'customer', 'items', 'financials', 'payment', 'document', 'warnings', 'unreadable_fields'];
                const documentData = Object.fromEntries(fields.filter((field) => Object.hasOwn(data, field)).map((field) => [field, data[field]]));
                const lines = documentData.items?.map((item) => item.source_text).filter(Boolean) || [];
                if (lines.length) views.push(['Extracted source text', lines.join('\n')]);
                if (Object.keys(documentData).length) views.push(['Structured response', JSON.stringify(documentData, null, 2)]);
            } catch {
                // A non-JSON vision response is not a document diagnostics view.
            }
        } else if (source) {
            views.push([/^Local OCR/.test(extracted.extractionMethod) ? 'Raw OCR (Tesseract)' : 'Extracted source text', source]);
        }
        diagnosticViews.replaceChildren();
        const selectView = (button, value) => {
            rawText.textContent = value;
            copyStatus.textContent = '';
            for (const option of diagnosticViews.children) option.setAttribute('aria-pressed', String(option === button));
        };
        for (const [label, value] of views) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-sm';
            button.textContent = label;
            button.addEventListener('click', () => selectView(button, value));
            diagnosticViews.append(button);
            if (diagnosticViews.childElementCount === 1) selectView(button, value);
        }
        copyDiagnostic.classList.toggle('hidden', !views.length);
        if (!views.length) rawText.textContent = 'No extraction text returned.';
        document.getElementById('invoiceDiagnosticsSummary').textContent = extracted.extractionMethod || '';
        const money = (amount) => presentInvoiceMoney(amount, extracted.currency);
        const totals = extracted.totals || {};
        const fields = [
            ['Supplier', extracted.supplierName],
            ...[
                ['Supplier code', extracted.supplierCode], ['Supplier address', extracted.supplierAddress],
                    ['Supplier tax ID', extracted.supplierTaxId],
                    ['Supplier website', extracted.supplierWebsite],
                    ['Supplier registration', extracted.supplierRegistrationNumber],
            ].filter(([, value]) => value),
            ['Invoice reference', extracted.invoiceNumber], ['Customer reference', extracted.customerReference],
                ['Sales order', extracted.salesOrderNumber], ['Delivery date', extracted.deliveryDate || extracted.deliveryDateRaw],
                ['Sales representative', extracted.salesRepresentative],
                ['Sales representative phone', extracted.salesRepresentativePhone],
                ['Currency (normalized)', extracted.currency],
            ['Subtotal', money(totals.subtotal)], ['Discount', money(totals.discount)],
            ['Tax / VAT', money(totals.tax)], ['Additional charges', money(totals.additionalCharges)],
            ['Grand total', money(totals.grandTotal)], ['Payment method (reference)', extracted.paymentSuggestion],
            ['Amount paid (reference)', money(totals.amountPaid)], ['Outstanding (reference)', money(totals.outstandingBalance)],
        ];
        document.getElementById('invoiceParsedValues').replaceChildren(...fields.map(([label, value]) => {
            const row = document.createElement('div');
            const term = document.createElement('dt');
            term.textContent = label;
            const reading = document.createElement('dd');
            reading.textContent = value || 'Unavailable';
            row.append(term, reading);
            return row;
        }));
    };

    copyDiagnostic.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(rawText.textContent);
            copyStatus.textContent = 'Copied.';
        } catch {
            copyStatus.textContent = 'Copy unavailable. Select the text to copy it manually.';
            rawText.focus();
        }
    });

    const setFile = (file) => {
        if (!file || scanInProgress) return;
        const extension = file.name.split('.').pop()?.toLowerCase();
        const allowed = ['jpg', 'jpeg', 'png', 'webp', 'pdf'].includes(extension)
            && ['image/jpeg', 'image/png', 'image/webp', 'application/pdf', ''].includes(file.type);
        if (!allowed) {
            fileError.textContent = `Unsupported format. Choose a PDF, JPEG, PNG or WebP invoice.${selectedFile ? ' The previously selected file remains unchanged.' : ''}`;
            fileError.classList.remove('hidden');
            fileInput.value = '';
            return;
        }
        if (file.size > 15 * 1024 * 1024) {
            fileError.textContent = `This invoice is larger than 15 MB. Choose a smaller file.${selectedFile ? ' The previously selected file remains unchanged.' : ''}`;
            fileError.classList.remove('hidden');
            fileInput.value = '';
            return;
        }
        fileError.textContent = '';
        fileError.classList.add('hidden');
        scanError.replaceChildren();
        scanError.classList.add('hidden');
        modal.classList.remove('has-file');
        dialog.classList.remove('has-file');
        clearPreview();
        previewZoom = 1;
        previewFit = 'page';
        updatePreviewZoom();
        selectedFile = file;
        finalTestAttempted = false;
        targetedReadings.clear();
        cachedVision = null;
        visualReview?.clear();
        if (allowVision) allowVision.checked = false;
        extracted = null;
        matching = null;
        sessionStorage.removeItem(storageKey);
        supplierSelectionIsManual = false;
        originalHeaderValues = {};
        headerConfidence = {};
        editedHeaderFields = new Set();
        duplicateInvoice = false;
        duplicateCheckPending = false;
        duplicateCheckFailed = false;
        scanWarnings = [];
        updateVisionChoice();
        updateOfflineReplayAvailability();
        saveOfflineReviewButton?.classList.add('hidden');
        invoiceReconciliation.dataset.status = '';
        rotation = 0;
        invoiceDiscountScope.value = 'unresolved';
        invoiceTaxTreatment.value = 'unknown';
        invoiceReconciliation.classList.add('hidden');
        invoiceReconciliation.dataset.status = '';
        restoredNotice.classList.add('hidden');
        continueButton.disabled = true;
        previewUrl = URL.createObjectURL(file);
        fileName.textContent = file.name;
        fileSize.textContent = file.size >= 1024 * 1024
            ? `${(file.size / (1024 * 1024)).toFixed(2)} MB`
            : `${(file.size / 1024).toFixed(1)} KB`;
        const fileIcon = document.getElementById('invoiceFileIcon');
        const fileType = document.getElementById('invoiceFileType');
        const isPdf = extension === 'pdf';
        fileIcon.className = isPdf ? 'fa-regular fa-file-pdf' : 'fa-regular fa-file-image';
        fileType.textContent = isPdf ? 'PDF document' : `${extension.toUpperCase()} image`;
        fileInfo.classList.remove('hidden');
        modal.classList.add('has-file');
        dialog.classList.add('has-file');
        review.classList.add('hidden');
        continueButton.classList.add('hidden');
        scanButton.disabled = false;
        imageTools.classList.toggle('hidden', isPdf);
        if (isPdf) {
            pdfPreview.src = `${previewUrl}#view=FitH`;
            pdfPreview.classList.remove('hidden');
            placeholder.classList.add('hidden');
            rotateButton.classList.add('hidden');
        } else {
            imagePreview.src = previewUrl;
            imagePreview.style.transform = 'none';
            imagePreview.classList.remove('hidden');
            placeholder.classList.add('hidden');
            rotateButton.classList.remove('hidden');
        }
        setStage('upload');
        setProgress('Ready to scan');
        pixels.select(file);
        progress.classList.add('hidden');
    };

    browse.addEventListener('click', () => fileInput.click());
    replaceButton.addEventListener('click', () => {
        fileInput.value = '';
        fileInput.click();
    });
    dropzone.addEventListener('click', (event) => {
        fileInput.click();
    });
    dropzone.addEventListener('keydown', (event) => {
        if (event.target !== dropzone) return;
        if (event.key === 'Enter' || event.key === ' ') fileInput.click();
    });
    fileInput.addEventListener('change', () => setFile(fileInput.files?.[0]));
    ['dragenter', 'dragover'].forEach((type) => dropzone.addEventListener(type, (event) => {
        event.preventDefault();
        dropzone.classList.add('dragover');
    }));
    ['dragleave', 'drop'].forEach((type) => dropzone.addEventListener(type, (event) => {
        event.preventDefault();
        dropzone.classList.remove('dragover');
    }));
    dropzone.addEventListener('drop', (event) => setFile(event.dataTransfer?.files?.[0]));
    rotateButton.addEventListener('click', () => {
        if (scanController) return;
        rotation = (rotation + 90) % 360;
        imagePreview.style.transform = `rotate(${rotation}deg)`;
        pixels.rotated();
    });
    const updatePreviewZoom = () => {
        imagePreview.style.setProperty('--invoice-image-zoom', previewZoom);
        imagePreview.dataset.fit = previewFit;
        imagePreview.dataset.zoomed = String(previewZoom > 1);
    };
    viewInvoiceButton.addEventListener('click', () => {
        if (!selectedFile || !previewUrl) return;
        const isPdf = selectedFile.type === 'application/pdf' || /\.pdf$/i.test(selectedFile.name);
        invoiceDocumentImage.classList.toggle('hidden', isPdf);
        invoiceDocumentPdf.classList.toggle('hidden', !isPdf);
        if (isPdf) invoiceDocumentPdf.src = `${previewUrl}#view=FitH`;
        else invoiceDocumentImage.src = previewUrl;
        invoiceDocumentDialog.showModal();
    });
    document.getElementById('invoiceDocumentClose').addEventListener('click', () => invoiceDocumentDialog.close());
    invoiceDocumentDialog.addEventListener('click', (event) => {
        if (event.target === invoiceDocumentDialog) invoiceDocumentDialog.close();
    });
    imageTools.addEventListener('click', (event) => {
        const mode = event.target.closest('[data-preview-zoom]')?.dataset.previewZoom;
        if (!mode) return;
        if (mode === 'in' || mode === 'out') {
            previewZoom = Math.min(3, Math.max(0.5, previewZoom + (mode === 'in' ? 0.25 : -0.25)));
        } else {
            previewFit = mode;
            previewZoom = 1;
        }
        updatePreviewZoom();
    });
    reviewFilter.addEventListener('click', () => {
        const enabled = reviewFilter.getAttribute('aria-pressed') !== 'true';
        reviewFilter.setAttribute('aria-pressed', String(enabled));
        itemsBody.classList.toggle('invoice-filter-review', enabled);
    });
    removeButton.addEventListener('click', () => {
        selectedFile = null;
        cachedVision = null;
        visualReview?.clear();
        if (allowVision) allowVision.checked = false;
        fileInput.value = '';
        sessionStorage.removeItem(storageKey);
        clearPreview();
        fileInfo.classList.add('hidden');
        modal.classList.remove('has-file');
        dialog.classList.remove('has-file');
        review.classList.add('hidden');
        continueButton.classList.add('hidden');
        invoiceReconciliation.classList.add('hidden');
        restoredNotice.classList.add('hidden');
        extracted = null;
        targetedReadings.clear();
        matching = null;
        duplicateInvoice = false;
        duplicateCheckPending = false;
        duplicateCheckFailed = false;
        supplierSelectionIsManual = false;
        invoiceDiscountScope.value = 'unresolved';
        invoiceTaxTreatment.value = 'unknown';
        scanButton.disabled = true;
        progress.classList.add('hidden');
        scanError.textContent = '';
        scanError.classList.add('hidden');
        fileError.textContent = '';
        fileError.classList.add('hidden');
        setStage('upload');
    });

    const loadPdfJs = async () => {
        const pdfjs = await import('pdfjs-dist');
        const workerUrl = (await import('pdfjs-dist/build/pdf.worker.min.mjs?url')).default;
        pdfjs.GlobalWorkerOptions.workerSrc = workerUrl;
        return pdfjs;
    };

    const renderPdfPage = async (pdf, pageNumber, signal) => {
        const page = await waitForScan(pdf.getPage(pageNumber), signal);
        const scale = 1.8;
        const viewport = page.getViewport({ scale });
        if (viewport.width * viewport.height > 40000000) throw new Error('PDF page resolution exceeds 40 megapixels.');
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(viewport.width);
        canvas.height = Math.round(viewport.height);
        const render = page.render({ canvas, viewport });
        const cancel = () => render.cancel();
        signal.addEventListener('abort', cancel, { once: true });
        try {
            await render.promise;
        } finally {
            signal.removeEventListener('abort', cancel);
        }
        return canvas;
    };

    const imageToCanvas = async (file) => {
        const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
        if (bitmap.width * bitmap.height > 40000000) {
            bitmap.close();
            throw new Error('Invoice image resolution exceeds 40 megapixels.');
        }
        const canvas = document.createElement('canvas');
        canvas.width = bitmap.width;
        canvas.height = bitmap.height;
        try {
            canvas.getContext('2d').drawImage(bitmap, 0, 0);
        } finally {
            bitmap.close();
        }
        return canvas;
    };

    const rotateCanvas = (canvas, degrees) => {
        if (!degrees) return canvas;
        const output = document.createElement('canvas');
        const clockwise = ((degrees % 360) + 360) % 360;
        if (clockwise === 90 || clockwise === 270) {
            output.width = canvas.height;
            output.height = canvas.width;
        } else {
            output.width = canvas.width;
            output.height = canvas.height;
        }
        const context = output.getContext('2d');
        context.translate(output.width / 2, output.height / 2);
        context.rotate(clockwise * Math.PI / 180);
        context.drawImage(canvas, -canvas.width / 2, -canvas.height / 2);
        return output;
    };

    const pixels = mountPreprocessing({
        decode: imageToCanvas, rotate: rotateCanvas, rotation: () => rotation,
        busy: () => Boolean(scanController),
        resetRotation: () => { rotation = 0; imagePreview.style.transform = 'none'; },
    });

    const runOcr = async (file, degrees, isPdf, signal, textOnly = false) => {
        let pdfTask = null;
        let pageCount = 1;
        const pageTexts = [];
        const ocrPageTexts = [];
        const words = [];
        const layoutItems = [];
        const documentPages = [];
        const unreadablePages = [];
        let rasterPages = 0;
        let pageNumber = 1;
        let worker = null;
        const createOcrWorker = async () => {
            setProgress('Loading local English OCR assets');
            const startupSignal = AbortSignal.any([signal, AbortSignal.timeout(30000)]);
            startupSignal.throwIfAborted();
            let rejectStartup;
            const startupError = new Promise((resolve, reject) => { rejectStartup = reject; });
            const startup = createWorker('eng', 1, {
                workerPath: workerUrl,
                corePath: coreUrl,
                langPath: new URL('.', new URL(englishDataUrl, location.href)).href,
                workerBlobURL: false,
                cacheMethod: 'none',
                errorHandler: (error) => rejectStartup(new Error(String(error))),
                logger: (event) => {
                    if (signal.aborted || (startupSignal.aborted && event.status !== 'recognizing text')) return;
                    if (event.status === 'recognizing text') {
                        setProgress(`Recognizing PDF/image page ${pageNumber} of ${pageCount}`, event.progress);
                    } else if (event.status === 'initializing api') {
                        setProgress('Initializing local OCR');
                    }
                },
            });
            try {
                return await waitForScan(Promise.race([startup, startupError]), startupSignal);
            } catch (error) {
                startup.then((lateWorker) => lateWorker.terminate()).catch(() => {});
                throw error;
            }
        };
        try {
            if (isPdf) {
                const pdfjs = await loadPdfJs();
                pdfTask = pdfjs.getDocument({ data: new Uint8Array(await file.arrayBuffer()) });
            }
            const pdf = pdfTask ? await waitForScan(pdfTask.promise, signal) : null;
            pageCount = pdf?.numPages ?? 1;
            if (pdf && pageCount > Number(modal.dataset.visionPages)) {
                throw new Error(`The PDF exceeds the ${modal.dataset.visionPages}-page invoice scan limit.`);
            }

            for (pageNumber = 1; pageNumber <= pageCount; pageNumber++) {
                signal.throwIfAborted();
                let canvas;
                if (pdf) {
                    setProgress(`Reading PDF page ${pageNumber} of ${pageCount} · checking for embedded text`);
                    const page = await waitForScan(pdf.getPage(pageNumber), signal);
                    const textContent = await waitForScan(page.getTextContent(), signal);
                    const pageLayout = textContent.items
                        .filter((item) => typeof item.str === 'string' && item.str.trim())
                        .map((item) => ({
                            text: item.str,
                            x: item.transform?.[4],
                            y: item.transform?.[5],
                            width: item.width,
                            pageNumber,
                        }));
                    const textLayer = pdfTextFromLayout(pageLayout);
                    const textTokens = textLayer.match(/[\p{L}\p{N}]+/gu) || [];
                    const hasUsableTextLayer = textLayer.length >= 30 && textTokens.length >= 5
                        && !/[\u0000\uFFFD]/u.test(textLayer)
                        && pageLayout.every(item => Number.isFinite(item.x) && Number.isFinite(item.y));
                    if (hasUsableTextLayer) {
                        const viewport = page.getViewport({scale:1});
                        const positioned = pageLayout.map(item=>{
                            const [x,y]=viewport.convertToViewportPoint(item.x,item.y);
                            return {...item,x,y:-y};
                        });
                        pixels.digital(pageNumber,viewport.width,viewport.height,candidateRegions(positioned),viewport.rotation);
                        layoutItems.push(...pageLayout);
                        pageTexts.push(textLayer);
                        documentPages.push({ number: pageNumber, text: textLayer, layout: pageLayout });
                        continue;
                    }
                    if (textOnly) {
                        unreadablePages.push(pageNumber);
                        continue;
                    }
                    canvas = await renderPdfPage(pdf, pageNumber, signal);
                } else {
                    canvas = rotateCanvas(await imageToCanvas(file), degrees);
                }
                canvas = await pixels.prepare(canvas,pageNumber,signal,'ocr');
                if (!worker) worker = await createOcrWorker();
                signal.throwIfAborted();
                const result = await waitForScan(worker.recognize(canvas, {}, { blocks: true }),
                    AbortSignal.any([signal, AbortSignal.timeout(60000)]));
                rasterPages++;
                if (!result.data.text.trim()) unreadablePages.push(pageNumber);
                pageTexts.push(result.data.text);
                ocrPageTexts.push(result.data.text);
                const pageWords = rasterWords(result.data.blocks);
                pixels.regions(pageNumber,candidateRegions(pageWords));
                words.push(...pageWords);
                documentPages.push({ number: pageNumber, text: result.data.text, words: pageWords });
                if (!pixels.retained(canvas)) canvas.width = 0;
            }
            return {
                text: pageTexts.join('\n'),
                ocrText: ocrPageTexts.join('\n'),
                words,
                pageCount,
                layoutItems,
                documentPages,
                unreadablePages,
                rasterPages,
            };
        } finally {
            await Promise.allSettled([worker?.terminate(), pdfTask?.destroy()]);
        }
    };

    const waitForScan = async (operation, signal) => {
        let onAbort;
        try {
            return await Promise.race([
                operation,
                new Promise((resolve, reject) => {
                    onAbort = () => reject(signal.reason);
                    if (signal.aborted) onAbort();
                    else signal.addEventListener('abort', onAbort, { once: true });
                }),
            ]);
        } finally {
            signal.removeEventListener('abort', onAbort);
        }
    };

    const validateFileSignature = async (file) => {
        const bytes = new Uint8Array(await file.slice(0, 12).arrayBuffer());
        const extension = file.name.split('.').pop().toLowerCase();
        const pdf = bytes.slice(0, 5).join() === '37,80,68,70,45';
        const jpeg = bytes.slice(0, 3).join() === '255,216,255';
        const png = bytes.slice(0, 8).join() === '137,80,78,71,13,10,26,10';
        const webp = bytes.slice(0, 4).join() === '82,73,70,70' && bytes.slice(8, 12).join() === '87,69,66,80';
        if (!((extension === 'pdf' && pdf) || (extension === 'png' && png)
            || (extension === 'webp' && webp) || (['jpg', 'jpeg'].includes(extension) && jpeg))) {
            throw new Error('The file content does not match a supported PDF, JPEG, PNG or WebP.');
        }
        return pdf;
    };

    const encodePage = (canvas, type = 'image/png') => new Promise((resolve, reject) => {
        canvas.toBlob((blob) => blob ? resolve(blob) : reject(new Error('Could not prepare an invoice image.')), type, 0.93);
    });

    const compactVisionImage = async (image, maxBytes) => {
        const scale = Math.min(1, 2560 / Math.max(image.width, image.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(scale * image.width));
        canvas.height = Math.max(1, Math.round(scale * image.height));
        canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height);
        const blob = await encodePage(canvas, 'image/jpeg');
        if (blob.size > maxBytes) throw new Error('An image exceeds the external scan size limit even after resizing.');
        return blob;
    };

    const requestVision = async (body, signal, documentHash) => {
        signal.throwIfAborted();
        if (visionName === 'OpenAI Vision') {
            body.append('document_hash', documentHash);
            if (singleRequestMode) {
                body.append('final_test_token', modal.dataset.finalTestToken || '');
            }
            signal.throwIfAborted();
        }
        let response;
        try {
            response = await fetch(modal.dataset.visionUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                body,
                signal: AbortSignal.any([signal, AbortSignal.timeout(390000)]),
            });
        } catch {
            if (singleRequestMode) {
                finalTestAttempted = true;
                updateVisionChoice();
            }
            signal.throwIfAborted();
            const error = new Error(`${visionName || 'AI provider'} network failure. The request may have reached the provider; usage is unknown.`);
            error.kind = 'network';
            throw error;
        }
        if (singleRequestMode) {
            finalTestAttempted = true;
            updateVisionChoice();
        }
        const data = await response.json().catch(() => null);
        signal.throwIfAborted();
        if (!response.ok || !data) {
            if (singleRequestMode) {
                finalTestAttempted = response.ok || data?.final_test_attempted === true
                    || Number(data?.external_request_count) > 0
                    || (!data && response.status >= 500);
                updateVisionChoice();
            }
            const error = new Error(data?.message || `External scan failed (HTTP ${response.status}).`);
            if (data?.limit) error.limit = data.limit;
            error.status = response.status;
            error.kind = classifyVisionFailure(error);
            throw error;
        }
        if (singleRequestMode) {
            finalTestAttempted = Number(data.diagnostics?.external_request_count) > 0;
            updateVisionChoice();
        }
        return data;
    };

    visualReview = mountInvoiceVisualReview({
        onCrop: pixels.recordCrop,
        getPhoto: async (page, signal) => {
            const file = selectedFile;
            const angle = rotation;
            if (!file) throw new Error('Select an invoice document to transcribe.');
            if (await validateFileSignature(file)) {
                const pdfjs = await loadPdfJs();
                signal.throwIfAborted();
                const task = pdfjs.getDocument({ data: new Uint8Array(await file.arrayBuffer()) });
                try {
                    const pdf = await waitForScan(task.promise, signal);
                    if (!Number.isInteger(page) || page < 1 || page > pdf.numPages) {
                        throw new Error(`Choose a PDF page from 1 to ${pdf.numPages}.`);
                    }
                    return { file, page, pageCount: pdf.numPages, rotation: 0, canvas: await renderPdfPage(pdf, page, signal) };
                } finally {
                    await task.destroy();
                }
            }
            return { file, rotation: angle, canvas: rotateCanvas(await imageToCanvas(file), angle) };
        },
        rotateCanvas,
        encodePage,
        onVerification: (reading) => {
            if (!extracted) return;
            if (reading.recoveryTarget) {
                const target = activeRecoveryTargets.get(reading.recoveryTarget);
                if (target) targetedReadings.set(reading.recoveryTarget, { target, reading });
            } else {
                extracted.sourceReview ||= [];
                extracted.sourceReview.push(reading);
            }
            renderSourceReview();
            refreshWarnings();
        },
        request: requestVision,
        provider: visionName,
        maxRequests: visionName === 'OpenAI Vision' ? Number(modal.dataset.maxVerifications) : Infinity,
        maxBytes: Number(modal.dataset.visionBytes),
    });

    const runVision = async (file, isPdf, digitalPages, signal, forceRequest, preventNewRequest) => {
        const documentHash = await pixels.hash();
        if (!documentHash) throw new Error('Cannot verify original document fingerprint. Select the file again.');
        const identity = {
            fingerprint: documentHash,
            processing: pixels.identity(),
            provider: modal.dataset.visionProvider || visionName,
            model: modal.dataset.visionModel || visionName,
            promptVersion: modal.dataset.visionPromptVersion || '',
            schemaVersion: modal.dataset.visionSchemaVersion || '',
            rotation,
        };
        const body = new FormData();
        body.append('consent', '1');
        const maxBytes = Number(modal.dataset.visionBytes);
        const compactWarnings = [];
        const isGroq = visionName === 'Groq Vision';
        let bytes = 0;
        const append = (page, number) => {
            bytes += page.size;
            if (bytes > maxBytes) throw new Error('The images exceed the external scan size limit.');
            body.append('pages[]', page, `page-${number}.${page.type === 'image/jpeg' ? 'jpg' : 'png'}`);
        };
        if (isPdf) {
            const pdfjs = await loadPdfJs();
            const task = pdfjs.getDocument({ data: new Uint8Array(await file.arrayBuffer()) });
            try {
                const pdf = await waitForScan(task.promise, signal);
                if (pdf.numPages > Number(modal.dataset.visionPages)) {
                    throw new Error('The PDF exceeds the external scan page limit.');
                }
                for (let page = 1; page <= pdf.numPages; page++) {
                    signal.throwIfAborted();
                    setProgress(`Preparing PDF page ${page} of ${pdf.numPages} for AI Vision`);
                    const source = await renderPdfPage(pdf, page, signal);
                    let canvas = await pixels.prepare(source,page,signal,'vision',digitalPages.has(page));
                    const budget = Math.floor((maxBytes - bytes) / (pdf.numPages - page + 1));
                    let blob = await encodePage(canvas).catch(error => {
                        if (canvas === source) throw error;
                        return null;
                    });
                    if (canvas !== source && (!blob || blob.size > budget)) {
                        pixels.original(page,'Prepared page exceeded encoding limits. Original used.');
                        canvas = source;
                        blob = await encodePage(source);
                    }
                    if (isGroq && blob.size > budget) {
                        blob = await compactVisionImage(canvas, budget);
                        compactWarnings.push(`Page ${page} was resized or converted to JPEG for the external size limit. Verify small print against the original.`);
                    }
                    append(blob, page);
                }
            } finally {
                await task.destroy();
            }
        } else {
            const original = file.type ? file : new Blob([file], {
                type: file.name.toLowerCase().endsWith('.png') ? 'image/png' : 'image/jpeg',
            });
            const source = rotateCanvas(await imageToCanvas(file), rotation);
            let canvas = await pixels.prepare(source,1,signal,'vision');
            let blob = canvas !== source ? await encodePage(canvas).catch(() => null) : null;
            if (!blob || blob.size > maxBytes) {
                if (canvas !== source) pixels.original(1,'Prepared page exceeded encoding limits. Original used.');
                canvas = source;
                blob = rotation || /\.webp$/i.test(file.name) ? await encodePage(source) : original;
            }
            if (isGroq && blob.size > maxBytes) {
                blob = await compactVisionImage(canvas, maxBytes);
                compactWarnings.push('A smaller JPEG copy was used for extraction. Verify small print against the original.');
            }
            append(blob, 1);
        }
        signal.throwIfAborted();
        // Encoding limits or worker failure can change the actual page after preview.
        const variants = pixels.variants();
        const pageHashes = [];
        for (const page of body.getAll('pages[]')) {
            const digest = await crypto.subtle.digest('SHA-256',await page.arrayBuffer());
            pageHashes.push(Array.from(new Uint8Array(digest), b=>b.toString(16).padStart(2,'0')).join(''));
            signal.throwIfAborted();
        }
        identity.processing = JSON.stringify([identity.processing, variants, pageHashes]);
        if (singleRequestMode) {
            if (pageHashes.length !== 1) throw new Error('Final-test mode accepts exactly one selected image page.');
            body.append('selected_image_hash', pageHashes[0]);
        }
        if (!forceRequest) {
            const reusable = reusableVisionResult(cachedVision, identity);
            if (reusable) return reusable;
        }
        if (preventNewRequest) {
            throw new Error('No compatible successful in-memory Astra result is available. Confirm Retry AI Extraction before submitting another request.');
        }
        setProgress(`Extracting invoice information with ${visionName}`);
        const data = await requestVision(body, signal, documentHash);
        if (!data.invoice) throw new Error('The external service did not return invoice details.');
        setProgress('Validating extracted invoice data');
        const result = normalizeForReview(data);
        if (result.diagnostics) Object.assign(result.diagnostics,{preprocessing:pixels.version,variants});
        if (result.diagnostics?.single_request_final_test) {
            finalTestAttempted = Number(result.diagnostics.external_request_count) > 0;
            updateVisionChoice();
        }
        result.warnings.push(...compactWarnings);
        if (!result.items.length || result.unreadablePages.length) {
            throw new Error('AI Vision could not read all pages or identify invoice rows.');
        }
        cachedVision = { identity, result };
        return result;
    };

    const extractInvoice = async (file, signal, requireVision, preserveExistingAiReview = false, forceVisionRequest = false) => {
        const isPdf = await validateFileSignature(file);
        signal.throwIfAborted();
        const digitalPages = new Set();
        const aiSelected = selectedExtractionMode() === 'ai';
        const useVision = Boolean(aiSelected && allowVision?.checked && modal.dataset.visionUrl);
        if ((requireVision || aiSelected) && !useVision) {
            throw Object.assign(new Error('External extraction requires an enabled provider and consent for this invoice.'), {kind:'consent'});
        }
        if (preserveExistingAiReview && !useVision && !requireVision) {
            throw new Error('The successful AI review is preserved. Select another document to begin a separate local review.');
        }
        let pdfText = null;
        if (isPdf) {
            pdfText = await runOcr(file, 0, true, signal, true);
            pdfText.documentPages.forEach(page => digitalPages.add(page.number));
            const parsed = parseInvoiceOcr(pdfText);
            const complete = !pdfText.unreadablePages.length && parsed.supplierName && parsed.invoiceNumber
                && parsed.invoiceDate && parsed.currency && parsed.items.length && parsed.items.every((line) => !line.needsReview)
                && parsed.totals.subtotal !== null && parsed.totals.grandTotal !== null
                && parsed.warnings.every((warning) => warning.startsWith('Additional charges were not detected'));
            if (complete && !requireVision && !preserveExistingAiReview) {
                const currency = normalizeInvoiceCurrency({ raw: parsed.currency, supplierAddress: parsed.supplierAddress, supplierPhone: parsed.supplierPhone });
                return { ...parsed, currency: currency.code, currencyRaw: currency.raw, extractionMethod: 'PDF text extraction', pageCount: pdfText.pageCount };
            }
        }
        if (useVision) {
            // An external failure must never start a second extraction or replace a review.
            const result = await runVision(file, isPdf, digitalPages, signal, forceVisionRequest,
                preserveExistingAiReview && !requireVision);
            return { ...structuredClone(result), pageCount: result.diagnostics.pages, warnings: [...result.warnings, ...pixels.warnings()] };
        }
        const result = pdfText && !pdfText.unreadablePages.length
            ? pdfText : await runOcr(file, rotation, isPdf, signal);
        const parsed = quarantineLocalAmounts(parseInvoiceOcr(result));
        const localMethod = result.rasterPages ? 'Local OCR' : 'PDF text';
        const currency = normalizeInvoiceCurrency({ raw: parsed.currency, supplierAddress: parsed.supplierAddress, supplierPhone: parsed.supplierPhone });
        return {
            ...parsed,
            currency: currency.code,
            currencyRaw: currency.raw,
            extractionMethod: parsed.unverifiedOcr ? 'Unverified local OCR' : localMethod + ' extraction',
            aiStatus: visionName ? 'Local processing selected.' : 'External processing disabled.',
            pageCount: result.pageCount,
            unreadablePages: result.unreadablePages,
            warnings: [...parsed.warnings, ...pixels.warnings()],
        };
    };

    const invoiceMoney = new Intl.NumberFormat(document.documentElement.lang || 'en', {
        minimumFractionDigits: 2, maximumFractionDigits: 2,
    });
    const presentInvoiceMoney = (amount, currency) => {
        if (amount == null || String(amount).trim() === '' || !Number.isFinite(Number(amount))) return '';
        return [currency, invoiceMoney.format(Number(amount))].filter(Boolean).join(' ');
    };

    const refreshDisclosureSummaries = () => {
        const po = document.getElementById('invoicePoMatch');
        document.getElementById('invoicePurchaseOrderSummary').textContent = [
            document.getElementById('invoicePoNumber').value.trim(), po.value && po.selectedOptions[0]?.textContent,
        ].filter(Boolean).join(' \u00b7 ');
        document.getElementById('invoiceCustomerSummary').textContent = extracted?.customerName
            || document.getElementById('invoiceCustomerReference').textContent.match(/^Name: (.*?)(?: ? |$)/)?.[1] || '';
    };

    const displayRate = (rate) => /[.]\d{3,}$/.test(rate)
        ? [extracted?.currency, Number(rate).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 4 })].filter(Boolean).join(' ')
        : presentInvoiceMoney(rate, extracted?.currency) || rate;

    const setAmount = (id, value) => {
        const input = document.getElementById(id);
        input.value = value === null || value === undefined ? '' : Number(value).toFixed(2);
    };

    const inferDiscountScope = () => {
        if (['invoice', 'lines', 'both'].includes(extracted.totals.discountScope)) {
            invoiceDiscountScope.value = extracted.totals.discountScope;
            return;
        }
        const headerDiscount = document.getElementById('invoiceDiscount').value.trim();
        const lines = extracted.items;
        const hasLineDiscount = lines.some(({ discount, discountPercentage }) => Number(discount) || Number(discountPercentage));
        const hasHeaderDiscount = headerDiscount !== '' && Number(headerDiscount) !== 0;

        if (hasHeaderDiscount && !hasLineDiscount) invoiceDiscountScope.value = 'invoice';
        else if (!hasHeaderDiscount && lines.length
            && lines.every(({ discount, discountPercentage }) => discount != null || discountPercentage != null)) {
            invoiceDiscountScope.value = 'lines';
        } else if (headerDiscount !== '' && Number(headerDiscount) === 0 && !hasLineDiscount) {
            invoiceDiscountScope.value = 'invoice';
        } else if (hasHeaderDiscount && hasLineDiscount) invoiceDiscountScope.value = 'unresolved';
        else invoiceDiscountScope.value = 'unresolved';
    };

    const financialReview = document.getElementById('invoiceFinancialReview');
    const sourceReview = document.getElementById('invoiceSourceReview');
    const amendmentPanel = document.getElementById('invoiceAmendmentReview');
    const amendmentContent = document.getElementById('invoiceAmendmentReviewContent');
    const sourceCropFields = {
        unit: 'unit', row: 'crossed_out_row', quantity_deduction: 'quantity', discount: 'discount', financial_footer: 'financial_footer',
        product_code: 'product_code', internal_product_code: 'internal_product_code', quantity: 'quantity',
        purchase_rate: 'purchase_rate', selling_price: 'selling_price', line_amount: 'line_amount',
        invoice_number: 'invoice_number', invoice_date: 'invoice_date', delivery_date: 'delivery_date',
        supplier: 'supplier', supplier_phone: 'supplier_phone', sales_representative: 'sales_representative',
        customer_reference: 'customer_reference',
        grand_total: 'grand_total', 'financials.grand_total': 'grand_total', 'invoice.number': 'invoice_number',
        'supplier.name': 'supplier',
    };
    let activeRecoveryTargets = new Map();
    const sourceReviewContext = () => {
        const resolvedProductRows = new Set();
        const deletedProductRows = new Set();
        extracted?.items.forEach((line, index) => {
            if (isItemDeleted(line, index)) deletedProductRows.add(index + 1);
        });
        itemsBody.querySelectorAll('tr[data-item-index]').forEach((row) => {
            const index = Number(row.dataset.itemIndex);
            const line = extracted?.items[index];
            const selectedProductId = row.querySelector('.invoice-item-match')?.value;
            const matchResult = matching?.items?.find((item) => item.index === index);
            if (hasReliableDescriptionProductResolution({
                matchResult,
                selectedProductId,
                unitCompatible: row.dataset.unitResolved === 'true',
                identityConflict: Boolean(line?.layoutConflict),
            })) resolvedProductRows.add(index + 1);
        });
        return {
            resolvedProductRows,
            deletedProductRows,
            supplierResolved: Boolean(supplierSelect.value),
            amendmentResolved: extracted?.amendment?.status === 'calculated' && Boolean(extracted.amendment.reviewed),
        };
    };
    const renderTargetedRecovery = () => {
        activeRecoveryTargets = new Map();
        const targets = [];
        const reviewContext = sourceReviewContext();
        const seenControls = new Set();
        const addTarget = (target, allowFilled = false) => {
            if (!target.control || (target.control.value.trim() && !allowFilled)) return;
            const controlKey = target.controlId ? `id:${target.controlId}`
                : target.controlSelector ? `selector:${target.controlSelector}` : `key:${target.key}`;
            if (seenControls.has(controlKey)) return;
            seenControls.add(controlKey);
            activeRecoveryTargets.set(target.key, target);
            targets.push(target);
        };
        const pageCount = Number(extracted?.diagnostics?.pages) || 1;
        if (!document.getElementById('invoiceGrandTotal').value.trim()) {
            addTarget({ key: 'invoiceGrandTotal', label: 'Printed invoice grand total', field: 'grand_total',
                page: pageCount, controlId: 'invoiceGrandTotal', control: document.getElementById('invoiceGrandTotal') });
        }
        const ambiguousDate = scanWarnings.some((message) => /invoice date was not identified in an unambiguous format/i.test(message));
        if (!document.getElementById('invoiceDate').value.trim() && ambiguousDate) {
            addTarget({ key: 'invoiceDate', label: 'Invoice date', field: 'invoice_date',
                page: 1, controlId: 'invoiceDate', control: document.getElementById('invoiceDate') });
        }
        if (!supplierSelect.value && !document.getElementById('invoiceSupplierName').value.trim()) {
            addTarget({ key: 'invoiceSupplierName', label: 'Supplier identity', field: 'supplier',
                page: 1, controlId: 'invoiceSupplierMatch', control: supplierSelect });
        }
        extracted?.items.forEach((line, index) => {
            if (isItemDeleted(line, index)) return;
            if (line.code || reviewContext.resolvedProductRows.has(index + 1)) return;
            const row = itemsBody.querySelector(`tr[data-item-index="${index}"]`);
            addTarget({ key: `productCode-${index}`, label: `Line ${index + 1} product code`,
                field: 'product_code', page: line.sourcePage || 1,
                controlSelector: `tr[data-item-index="${index}"] .invoice-item-code`,
                control: row?.querySelector('.invoice-item-code') });
        });
        (extracted?.sourceReview || []).forEach((entry, index) => {
            const ambiguous = entry.association_uncertain || entry.alternatives?.length
                || ['uncertain', 'ambiguous', 'unreadable'].includes(entry.status);
            if (!ambiguous || sourceReviewImpact(entry, reviewContext) !== 'unresolved_transaction_critical'
                || entry.recoveryTarget) return;
            const itemRow = entry.row ? itemsBody.querySelector(`tr[data-item-index="${Number(entry.row) - 1}"]`) : null;
            const headerControl = ({
                grand_total: 'invoiceGrandTotal', 'financials.grand_total': 'invoiceGrandTotal',
                invoice_number: 'invoiceNumber', 'invoice.number': 'invoiceNumber',
                invoice_date: 'invoiceDate', 'invoice.date': 'invoiceDate',
                supplier: 'invoiceSupplierMatch', 'supplier.name': 'invoiceSupplierMatch',
            })[entry.field];
            const itemControlSelector = entry.field === 'product_code' ? '.invoice-item-code'
                : entry.field === 'purchase_rate' ? '.invoice-item-price'
                    : entry.field === 'line_amount' ? '.invoice-item-total'
                        : ['quantity', 'quantity_deduction'].includes(entry.field) ? '.invoice-item-qty' : '';
            const controlSelector = itemRow && itemControlSelector
                ? `tr[data-item-index="${Number(entry.row) - 1}"] ${itemControlSelector}` : null;
            const control = headerControl ? document.getElementById(headerControl)
                : controlSelector ? itemsBody.querySelector(controlSelector) : null;
            addTarget({ key: `evidence-${index}`, label: `${entry.row ? `Line ${entry.row} · ` : ''}${String(entry.field || 'ambiguous source value').replaceAll('_', ' ')}`,
                field: sourceCropFields[entry.field] || 'other', page: entry.source_page || 1,
                controlId: headerControl, controlSelector, control, primary: entry.raw, replaceExisting: true }, true);
        });
        for (const [key, record] of targetedReadings) {
            if (!record.reading.usedForRecovery) continue;
            const target = { ...record.target };
            target.control = target.controlSelector ? itemsBody.querySelector(target.controlSelector)
                : document.getElementById(target.controlId);
            addTarget(target, true);
        }
        targetedRecoveryItems.replaceChildren();
        targetedRecovery.classList.toggle('hidden', targets.length === 0);
        targets.forEach((target) => {
            const card = document.createElement('div');
            card.className = 'invoice-recovery-item';
            const title = document.createElement('strong');
            title.textContent = target.label;
            const actions = document.createElement('div');
            actions.className = 'invoice-recovery-actions';
            const focus = document.createElement('button');
            focus.type = 'button';
            focus.className = 'btn btn-sm';
            focus.dataset.recoveryAction = 'focus';
            focus.dataset.recoveryTarget = target.key;
            focus.textContent = 'Enter manually';
            actions.append(focus);
            if (visualReview && selectedFile) {
                const crop = document.createElement('button');
                crop.type = 'button';
                crop.className = 'btn btn-sm';
                crop.dataset.recoveryAction = 'crop';
                crop.dataset.recoveryTarget = target.key;
                crop.textContent = 'Inspect source crop';
                actions.append(crop);
            }
            const reading = targetedReadings.get(target.key)?.reading;
            if (reading?.candidate != null) {
                const candidate = document.createElement('p');
                candidate.className = 'invoice-recovery-reading';
                candidate.textContent = `Independent reading · page ${reading.source_page || target.page} · ${reading.status}: ${String(reading.candidate)}${reading.alternatives?.length
                    ? ` · Alternatives: ${reading.alternatives.join(' / ')}` : ''}${reading.usedForRecovery
                    ? ' · explicitly applied; original extraction remains unchanged in evidence' : ' · not applied'}`;
                card.append(title, candidate);
                const usable = reading.status === 'visible' && !reading.human_review_required
                    && reading.sufficient_context && !reading.alternatives?.length;
                if (usable) {
                    const apply = document.createElement('button');
                    apply.type = 'button';
                    apply.className = 'btn btn-sm';
                    apply.dataset.recoveryAction = 'apply';
                    apply.dataset.recoveryTarget = target.key;
                    apply.textContent = 'Use verified reading';
                    actions.append(apply);
                }
            } else {
                card.append(title);
            }
            card.append(actions);
            targetedRecoveryItems.append(card);
        });
    };
    targetedRecovery.addEventListener('click', (event) => {
        const button = event.target.closest('[data-recovery-action]');
        if (!button) return;
        const target = activeRecoveryTargets.get(button.dataset.recoveryTarget);
        if (!target) return;
        if (button.dataset.recoveryAction === 'focus') {
            target.control.closest('tr[data-item-index]:not(.is-editing)')?.querySelector('.invoice-row-edit')?.click();
            for (let parent = target.control.parentElement; parent; parent = parent.parentElement) {
                if (parent.tagName === 'DETAILS') parent.open = true;
            }
            target.control.focus();
            return;
        }
        if (button.dataset.recoveryAction === 'crop') {
            visualReview?.open({ label: target.label, field: target.field, page: target.page,
                pdf: /\.pdf$/i.test(selectedFile?.name || ''), primary: (target.primary ?? target.control.value) || null,
                recovery: target.key });
            return;
        }
        const reading = targetedReadings.get(target.key)?.reading;
        if (!reading) return;
        const value = String(reading.candidate ?? '').trim();
        const valid = target.control.type === 'date' ? /^\d{4}-\d{2}-\d{2}$/.test(value)
            : target.control.id === 'invoiceGrandTotal' ? /^\d+(?:\.\d{1,4})?$/.test(value)
                : Boolean(value);
        if (!valid) {
            toast('This reading needs manual formatting or review before it can be entered.', 'err');
            target.control.focus();
            return;
        }
        if (target.replaceExisting && target.control.value.trim() && target.control.value.trim() !== value
            && !window.confirm(`Replace the current ${target.label} with the independent reading? The original extraction is retained in source evidence.`)) return;
        target.control.value = value;
        reading.usedForRecovery = true;
        target.control.dispatchEvent(new Event('input', { bubbles: true }));
        target.control.dispatchEvent(new Event('change', { bubbles: true }));
        target.control.focus();
        refreshWarnings();
        refreshInvoiceReconciliation();
    });
    const renderAmendmentReview = () => {
        const proposal = extracted?.amendment;
        amendmentPanel.classList.toggle('hidden', !proposal);
        if (!proposal) {
            amendmentContent.replaceChildren();
            return;
        }
        const evidenceLinks = (extracted.sourceReview || [])
            .map((entry, index) => ({ entry, index }))
            .filter(({ entry }) => entry.reviewGroup === 'amendment')
            .map(({ entry, index }) => `<button type="button" class="btn btn-sm" data-amendment-evidence="${index}">${esc(String(entry.field || entry.kind || 'Source evidence').replaceAll('_', ' '))} · line ${esc(entry.row || 'unassigned')}</button>`)
            .join('');
        if (proposal.status !== 'calculated') {
            amendmentContent.innerHTML = `<p>${esc(proposal.reason || 'The source evidence is insufficient to calculate a purchase amendment.')}</p>
                <p>Original invoice rows and values remain unchanged. Review the grouped evidence below.</p>
                <div class="invoice-amendment-evidence">${evidenceLinks}</div>`;
            return;
        }
        const money = (value) => value == null
            ? 'Unavailable'
            : presentInvoiceMoney(value, extracted.currency) || String(value);
        const lines = proposal.lines.map((line) => `<li>
            <strong>Line ${line.row} · ${esc(line.code || 'No printed supplier code')} · ${esc(line.description || 'Unnamed product')}</strong>:
            deduct ${esc(line.quantityDeduction)} ${esc(line.unit || 'units')} (${money(line.grossDeduction)} gross,
            ${money(line.discountDeduction)} associated line discount, ${money(line.netDeduction)} net).
            Quantity ${esc(line.originalQuantity)} → ${esc(line.proposedQuantity)}.
        </li>`).join('');
        const adjustments = proposal.unresolvedAdjustments?.length
            ? `<p class="muted">Still unavailable: ${proposal.unresolvedAdjustments.map(esc).join('; ')}. These are not treated as zero.</p>` : '';
        const mismatch = proposal.reviewStatus === 'mismatch'
            ? `<p class="invoice-financial-issue">Handwritten revised payable differs from the calculation by ${money(proposal.handwrittenDifference)}.</p>` : '';
        amendmentContent.innerHTML = `<dl class="invoice-amendment-values">
            <div><dt>Original gross subtotal · calculated</dt><dd>${money(proposal.originalGrossSubtotal)}</dd></div>
            <div><dt>Original line discounts · calculated</dt><dd>${money(proposal.originalLineDiscounts)}</dd></div>
            <div><dt>Original net payable · printed</dt><dd>${money(proposal.originalNetPayable)}</dd></div>
            <div><dt>Proposed gross deduction · calculated</dt><dd>${money(proposal.grossDeduction)}</dd></div>
            <div><dt>Associated discount deduction · calculated</dt><dd>${money(proposal.discountDeduction)}</dd></div>
            <div><dt>Proposed net deduction · calculated</dt><dd>${money(proposal.deduction)}</dd></div>
            <div><dt>Revised gross subtotal · calculated</dt><dd>${money(proposal.proposedGrossSubtotal)}</dd></div>
            <div><dt>Revised line discounts · calculated</dt><dd>${money(proposal.proposedLineDiscounts)}</dd></div>
            <div><dt>Proposed revised payable · unconfirmed</dt><dd>${money(proposal.proposedTotal)}</dd></div>
            <div><dt>Handwritten revised payable</dt><dd>${money(proposal.handwrittenTotal)}</dd></div>
            <div><dt>Calculated minus handwritten payable</dt><dd>${money(proposal.handwrittenDifference)}</dd></div>
        </dl><ul class="invoice-amendment-lines">${lines}</ul>${mismatch}${adjustments}
        <div class="invoice-amendment-evidence">${evidenceLinks}</div>
        <label class="check invoice-amendment-confirm"><input type="checkbox" id="invoiceAmendmentConfirmed" ${proposal.reviewed ? 'checked' : ''}>
            I reviewed this proposed amendment against the source. It has not been applied to the invoice or GRN.
        </label>
        <p class="muted">The current GRN cannot preserve this line-level discount or amendment; transfer remains blocked.</p>`;
    };
    const renderSourceReview = () => {
        const entries = extracted?.sourceReview || [];
        sourceReview.classList.toggle('hidden', !entries.length);
        renderAmendmentReview();
        const wasOpen = Boolean(sourceReview.querySelector('details')?.open);
        const handwritten = entries.filter(entry => entry.kind === 'handwritten').length;
        const fields = entries.filter(entry => entry.kind === 'field_evidence').length;
        const holds = entries.filter(entry => entry.purchaseHold).length;
        const reviewContext = sourceReviewContext();
        sourceReview.innerHTML = entries.length ? `<details><summary>Check flagged invoice details (${entries.length})</summary>` + entries.map((entry, index) => {
            const impact = sourceReviewImpact(entry, reviewContext);
            const impactLabel = {
                resolved: 'Reviewed',
                reference_only: 'Reference only',
                unresolved_non_blocking: 'Optional check',
                unresolved_transaction_critical: 'Required before transfer',
            }[impact];
            const keepCheckAvailable = entry.reviewGroup !== 'amendment'
                && (impact === 'unresolved_transaction_critical'
                    || (entry.checked && entry.reviewClassification === 'blocking'));
            return `
            <section class="invoice-financial-issue" id="invoiceSourceEntry${index}" tabindex="-1">
                ${entry.purchaseHold ? '<strong>Purchase evidence hold</strong>' : ''}
                ${entry.kind === 'field_evidence' ? `<span>Field evidence · ${esc(entry.status)}</span>` : ''}
                <strong><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> ${esc(String(entry.field || 'Unclassified annotation').replaceAll('_', ' '))}</strong>
                <div>${esc(entry.kind || entry.status)} · ${entry.source_page ? `Page ${esc(entry.source_page)}` : 'Page unknown'}${entry.row ? ` · Line ${esc(entry.row)}` : ''}</div>
                ${entry.printed != null ? `<div>${entry.field === 'internal_product_code' ? 'Printed supplier code' : entry.field === 'purchase_rate' ? 'Printed purchase rate' : 'Printed value'}: ${esc(entry.printed)}</div>` : ''}
                <div>${/handwritten|amend/i.test(entry.kind || entry.status || '') ? 'Handwritten candidate' : 'Captured reading'}: ${esc(entry.raw ?? 'Unreadable')}${entry.reason ? ` · ${esc(entry.reason)}` : ''}</div>
                ${entry.nearby_field ? `<div>Near ${esc(entry.nearby_field)}</div>` : ''}
                ${entry.association_uncertain ? '<strong>Association uncertain</strong>' : ''}
                ${entry.candidate != null ? `<div>Candidate: ${esc(entry.candidate)}</div>` : ''}
                ${entry.proposedQuantity ? `<div>Proposed quantity: ${esc(entry.proposedQuantity)}</div>` : ''}
                ${entry.proposedLine && extracted.amendment?.status === 'calculated' ? `<div>Printed line: ${esc(entry.originalLine)} | Proposed line: ${esc(entry.proposedLine)}</div>` : ''}
                ${entry.alternatives?.length ? `<div>Alternatives: ${esc(entry.alternatives.join(' / '))}</div>` : ''}
                ${entry.reviewGroup === 'amendment'
                    ? `<span class="badge badge-gray">${impactLabel} · grouped in purchase amendment review</span>`
                    : `<span class="badge badge-gray">${impactLabel}</span>`}
                ${keepCheckAvailable
                    ? `<label><input type="checkbox" data-evidence-index="${index}" ${entry.checked ? 'checked' : ''}> I checked this transaction-critical reading against the source</label>` : ''}
                ${visualReview && selectedFile ? `<button type="button" class="btn" data-evidence-crop="${index}">Inspect source crop</button>` : ''}
            </section>`;
        }).join('') + '</details>' : '';
        const details = sourceReview.querySelector('details');
        if (details) details.open = wasOpen;
    };
    amendmentPanel.addEventListener('change', (event) => {
        if (event.target.id !== 'invoiceAmendmentConfirmed' || !extracted?.amendment) return;
        extracted.amendment.reviewed = event.target.checked;
        refreshWarnings();
    });
    amendmentPanel.addEventListener('click', (event) => {
        const button = event.target.closest('[data-amendment-evidence]');
        if (!button) return;
        const index = Number(button.dataset.amendmentEvidence);
        if (!extracted?.sourceReview?.[index]) return;
        const details = sourceReview.querySelector('details');
        if (details) details.open = true;
        document.getElementById(`invoiceSourceEntry${index}`)?.focus();
    });
    const invalidateAmendmentReview = () => {
        if (!extracted?.amendment || extracted.amendment.status !== 'calculated') return;
        extracted.amendment.reviewed = false;
        extracted.amendment.status = 'stale';
        extracted.amendment.reason = 'Invoice values or product selection changed after calculation. The proposal must be recalculated from the verified source before review.';
        renderAmendmentReview();
    };
    sourceReview.addEventListener('change', (event) => {
        if (event.target.dataset.evidenceIndex !== undefined) {
            extracted.sourceReview[Number(event.target.dataset.evidenceIndex)].checked = event.target.checked;
            refreshWarnings();
        }
    });
    sourceReview.addEventListener('click', (event) => {
        const button = event.target.closest('[data-evidence-crop]');
        if (!button) return;
        const entry = extracted.sourceReview[Number(button.dataset.evidenceCrop)];
        const label = (entry.field || 'source annotation').replaceAll('_', ' ');
        visualReview?.open({ label: entry.row ? `Line ${entry.row} · ${label}` : label,
            field: Object.hasOwn(sourceCropFields, entry.field) ? sourceCropFields[entry.field] : 'annotation',
            primary: entry.raw, page: entry.source_page || 1, pdf: /\.pdf$/i.test(selectedFile?.name) });
    });
    const financialFieldLabels = {
        discount: 'Discount amount', discountPercentage: 'Discount percentage', discountUnclassified: 'Discount type', tax: 'Line tax',
        grossUnitPrice: 'Gross unit rate', netUnitPrice: 'Net unit rate', grossLineTotal: 'Gross line total',
        netLineTotal: 'Printed net line amount', lineTotal: 'Printed line amount', invoiceSubtotal: 'Subtotal',
        invoiceGrandTotal: 'Grand total', invoiceLineDiscountSummary: 'Printed line discount total',
    };
    const financialFieldTitle = (index, field) => index === null ? financialFieldLabels[field]
        : `Line ${index + 1} · ${financialFieldLabels[field]}`;
    const sourceDiscrepancy = (message) => /^(?:Row \d+.*printed amount.*does not reconcile|The printed Total Discount Amount.*does not reconcile|Reported aggregate discount does not match)/i.test(message);
    const renderFinancialReview = ({ issues }) => {
        const corrections = new Map();
        const affectedRows = new Set();
        const fieldControls = {
            grossUnitPrice: '.invoice-item-price', netUnitPrice: '.invoice-item-price',
            grossLineTotal: '.invoice-item-total', netLineTotal: '.invoice-item-total', lineTotal: '.invoice-item-total',
            discount: '.invoice-item-discount', discountPercentage: '.invoice-item-discount-percent', tax: '.invoice-item-tax',
        };
        for (const issue of issues) {
            if (issue.index !== null) affectedRows.add(issue.index);
            const key = `${issue.index}:${issue.field}`;
            // A reverse-calculated percentage is an alternative reading of the same discrepancy.
            if (issue.field === 'discountPercentage' && issue.reason.startsWith('Effective percentage')
                && issues.some(other => other.index === issue.index && ['lineTotal', 'netLineTotal'].includes(other.field))) continue;
            if (!corrections.has(key)) corrections.set(key, { ...issue, comparisons: [] });
            const comparisons = corrections.get(key).comparisons;
            if (!comparisons.some(entry => entry.expected === issue.expected)) comparisons.push(issue);
        }
        itemsBody.querySelectorAll('tr[data-item-index]').forEach((row) => {
            row.classList.toggle('invoice-financial-mismatch', affectedRows.has(Number(row.dataset.itemIndex)));
            row.querySelectorAll('.invoice-financial-field-mismatch').forEach((cell) =>
                cell.classList.remove('invoice-financial-field-mismatch'));
        });
        issues.forEach(({ index, field }) => {
            if (index === null || !fieldControls[field]) return;
            itemsBody.querySelector(`tr[data-item-index="${index}"] ${fieldControls[field]}`)
                ?.closest('td')?.classList.add('invoice-financial-field-mismatch');
        });
        const sourceNotes = [...new Set([...scanWarnings, ...(extracted.financialWarnings || [])].filter(sourceDiscrepancy))];
        financialReview.classList.toggle('hidden', !corrections.size && !sourceNotes.length);
        financialReview.innerHTML = [
            corrections.size ? '<p>Compare each reading with the source. Confirm any printed error with the supplier before entering a verified correction. To change a quantity, rate or percentage, edit the item row.</p>' : '',
            ...Array.from(corrections.values(), ({ index, field, current, comparisons }) => {
                const original = index === null ? originalHeaderValues[field] : extracted.items[index].originalValues?.[field];
                const title = financialFieldTitle(index, field);
                const canCrop = visualReview && selectedFile;
                return `<section class="invoice-financial-issue" data-field="${field}" data-row="${index ?? ''}">
                    <strong>${esc(title)}</strong>
                    <div>Original extraction: ${esc(original === '' || original == null ? 'Unreadable' : original)} · Under review: ${esc(current === '' ? 'Missing' : current)}</div>
                    ${comparisons.map(({ expected, reason }) => `<div>${expected === null ? '' : `Calculated: ${esc(expected)}${field === 'discountPercentage' ? '%' : ''}. `}${esc(reason)}</div>`).join('')}
                    <div class="invoice-financial-field-actions">
                        ${field === 'discountUnclassified' ? '<select class="input" data-discount-type aria-label="Verified discount unit" required><option value="">Choose printed unit</option><option value="discountPercentage">Percentage</option><option value="discount">Currency amount</option></select>' : ''}
                        <input class="input" type="number" step="any" min="0" required data-financial-value aria-label="${esc(title)} verified value" placeholder="Verified value">
                        <button type="button" class="btn" data-financial-action="correct">Use verified value</button>
                        ${canCrop ? `<button type="button" class="btn" data-financial-action="crop">Inspect source crop</button>` : ''}
                    </div>
                </section>`;
            }),
            sourceNotes.length ? `<details><summary>Original discrepancy notes</summary>
                ${sourceNotes.map(note => `<div>${esc(note)}</div>`).join('')}</details>` : '',
        ].join('');
    };
    const setLineFinancialValue = (item, field, value) => {
        const update = (key, next) => {
            item[key] = next;
            const fields = new Set(item.manualFields);
            if (String(next ?? '') === String(item.originalValues?.[key] ?? '')) fields.delete(key);
            else fields.add(key);
            item.manualFields = [...fields];
        };
        const preferred = item.netUnitPrice != null ? 'netUnitPrice' : 'grossUnitPrice';
        if (field === preferred && !item.manualFields?.includes('unitPrice') && item.unitPrice === item[field]) update('unitPrice', value);
        const preferredTotal = item.netLineTotal != null ? 'netLineTotal' : 'grossLineTotal';
        if (field === preferredTotal && !item.manualFields?.includes('lineTotal') && item.lineTotal === item[field]) update('lineTotal', value);
        update(field, value);
    };
    financialReview.addEventListener('click', (event) => {
        const action = event.target.closest('[data-financial-action]')?.dataset.financialAction;
        if (!action) return;
        const section = event.target.closest('[data-field]');
        const index = section.dataset.row === '' ? null : Number(section.dataset.row);
        let field = section.dataset.field;
        if (action === 'crop') {
            const cropField = ({
                discount: 'discount', discountPercentage: 'discount', discountUnclassified: 'discount',
                grossUnitPrice: 'purchase_rate', netUnitPrice: 'purchase_rate', lineTotal: 'line_amount',
                grossLineTotal: 'line_amount', netLineTotal: 'line_amount',
                invoiceSubtotal: 'subtotal', invoiceGrandTotal: 'grand_total', invoiceLineDiscountSummary: 'discount',
            })[field] || 'other';
            visualReview?.open({ label: financialFieldTitle(index, field),
                field: cropField, primary: index === null ? originalHeaderValues[field] : extracted.items[index]?.originalValues?.[field],
                page: extracted.items[index]?.sourcePage || 1, pdf: /\.pdf$/i.test(selectedFile?.name) });
            return;
        }
        const type = section.querySelector('[data-discount-type]');
        if (type && !type.reportValidity()) return;
        const input = section.querySelector('[data-financial-value]');
        if (!input.reportValidity() || !Number.isFinite(input.valueAsNumber)) return;
        if (index === null) {
            const control = document.getElementById(field);
            control.value = input.value;
            control.dispatchEvent(new Event('input', { bubbles: true }));
            control.focus();
            return;
        }
        const item = extracted.items[index];
        if (type) {
            setLineFinancialValue(item, 'discountUnclassified', null);
            field = type.value;
        }
        setLineFinancialValue(item, field, input.valueAsNumber);
        if (['netLineTotal', 'lineTotal'].includes(field)) {
            const row = itemsBody.querySelector(`tr[data-item-index="${index}"]`);
            if (row) {
                recalculateEditedLine(item, row, '');
            }
        }
        renderItems(extracted.items);
        refreshInvoiceReconciliation();
        itemsBody.querySelector(`tr[data-item-index="${index}"] .invoice-item-price`)?.focus();
    });

    const refreshInvoiceReconciliation = () => {
        if (!extracted || invoiceReconciliation.classList.contains('hidden')) {
            reconciliationActionMessages = [];
            return;
        }
        const value = (id) => document.getElementById(id).value.trim() || null;
        const auditInput = {
            items: activeInvoiceItems(),
            subtotal: value('invoiceSubtotal'),
            subtotalBasis: extracted.totals.subtotalBasis,
            lineDiscountSummary: value('invoiceLineDiscountSummary'),
            grandTotal: value('invoiceGrandTotal'),
            taxTreatment: invoiceTaxTreatment.value,
        };
        const audited = inspectInvoiceFinancialFields(auditInput);
        if (originalHeaderValues.invoiceLineDiscountSummary && auditInput.lineDiscountSummary === null
            && invoiceDiscountScope.value === 'lines') {
            audited.issues.push({ index: null, field: 'invoiceLineDiscountSummary', current: '',
                expected: null, reason: 'Enter the verified line discount total. Clearing a printed amount cannot resolve a discrepancy.' });
        }
        const sumLines = (field) => audited.calculatedLines.length && audited.calculatedLines.every(line => line[field] != null)
            ? sumPrintedAmounts(...audited.calculatedLines.map(line => line[field]))?.toFixed(2)
            : null;
        const gross = sumLines('gross');
        const lineDiscount = sumLines('discount');
        const lineScope = invoiceDiscountScope.value === 'lines';
        const reconciliationInput = {
            subtotal: lineScope ? gross : value('invoiceSubtotal'),
            headerDiscount: value('invoiceDiscount'),
            headerTax: value('invoiceTax'),
            additionalCharges: value('invoiceCharges'),
            rounding: value('invoiceRounding'),
            grandTotal: value('invoiceGrandTotal'),
            lineDiscounts: audited.calculatedLines.map((line, index) => {
                const item = auditInput.items[index];
                return item.discount ?? (item.discountPercentage != null ? line.discount
                    : invoiceDiscountScope.value === 'lines' ? line.effectiveDiscount : null);
            }),
            lineTaxes: [...itemsBody.querySelectorAll('.invoice-item-tax')].map((input) => input.value.trim() || null),
            discountScope: invoiceDiscountScope.value,
            subtotalBasis: lineScope ? 'gross' : auditInput.subtotalBasis,
            taxTreatment: invoiceTaxTreatment.value,
        };
        const result = reconcileInvoiceTotals(reconciliationInput);
        // Keep the header comparison independent of the current payable after a row edit.
        const currentResult = lineScope ? result : reconcileInvoiceTotals({
            ...reconciliationInput,
            subtotal: auditInput.subtotalBasis === 'net' ? audited.expectedNetSubtotal : gross,
        });
        const invoiceCurrency = value('invoiceCurrency')?.toUpperCase() || '';
        const baseCurrency = String(modal.dataset.baseCurrency || '').trim().toUpperCase();
        const currencyMatches = Boolean(invoiceCurrency && baseCurrency && invoiceCurrency === baseCurrency);
        const unsupported = (extracted?.unsupported || []).filter((reason) =>
            !['line discounts', 'gross-to-net line adjustments'].includes(reason)
            && !reason.startsWith('Uncertain purchase evidence requires separate document review')
            && (!reason.startsWith('Document markings or proposed amendments require separate document review')
                || Boolean(extracted?.amendment)));
        if (Number(value('invoiceRounding')) && !unsupported.includes('rounding adjustment')) unsupported.push('rounding adjustment');
        const hasLineDiscounts = Number(value('invoiceLineDiscountSummary')) > 0
            || auditInput.items.some((line) => Number(line.discount) > 0 || Number(line.discountPercentage) > 0
                || (line.grossUnitPrice != null && line.netUnitPrice != null
                    && Number(line.grossUnitPrice) !== Number(line.netUnitPrice))
                || (line.grossLineTotal != null && line.netLineTotal != null
                    && Number(line.grossLineTotal) !== Number(line.netLineTotal)));
        const lineDiscountsSupported = extracted.items.every((line, index) => {
            if (isItemDeleted(line, index)) return true;
            const row = itemsBody.querySelector(`tr[data-item-index="${index}"]`);
            const hasDiscount = Number(line.discount) > 0 || Number(line.discountPercentage) > 0
                || (line.grossUnitPrice != null && line.netUnitPrice != null
                    && Number(line.grossUnitPrice) !== Number(line.netUnitPrice));
            if (!hasDiscount) return true;
            return calculateNetPurchaseUnitCost({
                quantity: row?.querySelector('.invoice-item-qty')?.value,
                grossUnitPrice: row?.querySelector('.invoice-item-price')?.value,
                netUnitPrice: line.netUnitPrice,
                discount: row?.querySelector('.invoice-item-discount')?.value,
                discountPercentage: line.discountPercentage,
                lineTotal: row?.querySelector('.invoice-item-total')?.value || undefined,
            }).supported;
        });
        if (!companyArnMode && hasLineDiscounts && (invoiceDiscountScope.value !== 'lines'
            || (!lineDiscountsSupported && !audited.issues.length))) {
            unsupported.push('line discounts or gross-to-net line adjustments');
        }
        extracted.activeUnsupported = unsupported;
        if (result.computedTotal !== null && result.difference != null && Number(result.difference) !== 0) {
            audited.issues.push({ index: null, field: 'invoiceGrandTotal', current: auditInput.grandTotal,
                expected: result.computedTotal, reason: 'Subtotal plus applicable tax and charges, less discounts, with rounding.' });
        }
        const activeIndices = extracted.items.flatMap((line, index) => isItemDeleted(line, index) ? [] : [index]);
        audited.issues.forEach(issue => {
            if (issue.index != null) issue.index = activeIndices[issue.index];
        });
        currentPayableTotal = audited.expectedNetSubtotal == null ? null : currentResult.computedTotal;
        const original = extracted.totals.grandTotal;
        const difference = original == null || currentPayableTotal == null ? null
            : sumPrintedAmounts(original, `-${currentPayableTotal}`)?.toFixed(2);
        // Keep the original comparison visible even after an explicit, reconciled correction.
        if (difference != null && Number(difference) !== 0 && Number(auditInput.grandTotal) === Number(original)
            && !audited.issues.some(issue => issue.field === 'invoiceGrandTotal')) {
            audited.issues.push({ index: null, field: 'invoiceGrandTotal', current: original,
                expected: currentPayableTotal, reason: 'Verify the printed total against the calculated payable.' });
        }
        renderFinancialReview(audited);
        const printedLines = inspectPrintedLineTotals({
            rows: [...itemsBody.querySelectorAll('.invoice-item-total')].map((input) => input.value.trim()),
            rowAmounts: [...itemsBody.querySelectorAll('tr[data-item-index]')].map((row, index) => ({
                quantity: row.querySelector('.invoice-item-qty').value,
                price: row.querySelector('.invoice-item-price').value,
                grossPrice: extracted.items[Number(row.dataset.itemIndex)].grossUnitPrice,
                total: row.querySelector('.invoice-item-total').value,
                discount: row.querySelector('.invoice-item-discount').value
                    || extracted.items[Number(row.dataset.itemIndex)].discountPercentage
                    || audited.calculatedLines[index]?.effectiveDiscount,
                tax: row.querySelector('.invoice-item-tax').value,
            })),
            subtotal: value('invoiceSubtotal'),
            discount: result.discountUsed,
            grandTotal: value('invoiceGrandTotal'),
            tax: value('invoiceTax'),
            charges: value('invoiceCharges'),
        });
        const mathStatus = printedLines.blocks || audited.issues.length
            || (audited.printedLineDifference != null && Number(audited.printedLineDifference) !== 0)
            || (audited.expectedNetGrandDifference != null && Number(audited.expectedNetGrandDifference) !== 0)
            ? 'mismatch' : result.status;
        const status = mathStatus === 'mismatch' ? 'mismatch'
            : !currencyMatches ? 'incomplete' : mathStatus;
        const currencyWarning = !invoiceCurrency
            ? extracted.currencyRaw
                ? `Confirm the currency for the captured marker “${extracted.currencyRaw}” and enter its ISO code.`
                : 'Invoice currency is missing; enter and verify it before continuing.'
            : !baseCurrency
                ? 'POS currency could not be determined; invoice currency must be verified manually.'
                : !currencyMatches
                    ? `Invoice currency (${invoiceCurrency}) does not match POS currency (${baseCurrency}). This GRN form cannot preserve a different currency.`
                    : '';
        const formatTotal = (amount) => presentInvoiceMoney(amount, invoiceCurrency) || 'Not available';
        const headlineValue = (id, amount) => {
            document.getElementById(id).textContent = formatTotal(amount);
        };
        headlineValue('invoiceHeadlinePrintedSubtotal', extracted.totals.subtotal);
        document.getElementById('invoiceHeadlinePrintedSubtotal').parentElement.classList.toggle('hidden', extracted.totals.subtotal == null);
        headlineValue('invoiceHeadlineGrossSubtotal', gross);
        headlineValue('invoiceHeadlineReportedDiscount', extracted.totals.reportedOverallDiscount);
        headlineValue('invoiceHeadlineLineDiscount', lineDiscount);
        headlineValue('invoiceHeadlineInvoiceDiscount', value('invoiceDiscount'));
        headlineValue('invoiceHeadlineTax', value('invoiceTax'));
        headlineValue('invoiceHeadlineCharges', value('invoiceCharges'));
        headlineValue('invoiceHeadlineNetSubtotal', audited.expectedNetSubtotal);
        headlineValue('invoiceHeadlineGrandTotal', currentPayableTotal);
        headlineValue('invoiceHeadlineOriginalTotal', original);
        headlineValue('invoiceHeadlineGrandDifference', difference);
        const totals = extracted.totals;
        const quantities = auditInput.items.map(line => invoiceQuantityMilli(line.quantity));
        const currentQuantity = quantities.every(quantity => quantity != null)
            ? quantities.reduce((total, quantity) => total + quantity, 0) / 1000 : null;
        document.getElementById('invoiceQuantityAudit').textContent =
            [totals.printedQuantity, currentQuantity].map((v) => v ?? 'Unavailable').join(' / ');
        headlineValue('invoiceDiscountDifference', totals.discountDifference);
        const layout = document.getElementById('invoiceLayoutEvidence');
        layout.textContent = [
            extracted.salesOrderNumber && 'Sales order ' + extracted.salesOrderNumber,
            extracted.customerAddress && 'Bill to ' + extracted.customerAddress,
            extracted.referenceNumber && 'Reference ' + extracted.referenceNumber,
            ...(extracted.document?.field_evidence || []).filter((entry) =>
                entry.field === 'additional_reference' && entry.status === 'visible').map((entry) => 'Reference ' + entry.raw),
            ...(extracted.tables || []).map((table) => 'Page ' + table.source_page + ' | ' + table.headings.join(' / ')),
            totals.discountScopeEvidence && 'Printed ' + totals.discountScopeEvidence + ' agrees with item discounts and net amounts.',
            totals.amountCandidate != null && 'Unconfirmed footer amount ' + totals.amountCandidate + '. Inspect the original.',
        ].filter(Boolean).join(' | ');
        layout.classList.toggle('hidden', !layout.textContent);
        const discountScopeEvidence = document.getElementById('invoiceDiscountScopeEvidence');
        const discountMatches = extracted.totals.reportedDiscountMatchesLineDiscount;
        const scopeMessage = extracted.totals.reportedOverallDiscount != null && !discountMatches
            && invoiceDiscountScope.value === 'lines' ? '' : discountMatches
            ? invoiceDiscountScope.value === 'lines'
                ? 'Reported aggregate discount matches calculated line discounts. Scope: line-level.'
                : invoiceDiscountScope.value === 'invoice'
                    ? 'Reported invoice-level discount matches calculated line discounts; confirm the printed scopes are separate.'
                    : 'Reported aggregate discount matches calculated line discounts; confirm whether it summarizes line discounts or is additional.'
            : extracted.totals.reportedOverallDiscount != null
                ? 'Reported aggregate discount does not match calculated printed line discounts.'
                : '';
        discountScopeEvidence.textContent = scopeMessage;
        discountScopeEvidence.classList.toggle('hidden', !scopeMessage);
        for (const input of document.querySelectorAll('.invoice-money-field .input')) {
            input.nextElementSibling.textContent = formatTotal(input.value);
        }
        document.getElementById('invoiceReconciliationSummary').textContent =
            status === 'matched' ? 'Totals matched' : status === 'mismatch' ? 'Review discrepancy' : 'Values missing or unverified';
        document.getElementById('invoiceDiscountSummary').textContent = [
            ['Discount', value('invoiceDiscount')], ['Tax / VAT', value('invoiceTax')],
        ].filter(([, amount]) => amount != null).map(([label, amount]) => `${label}: ${formatTotal(amount)}`).join(' \u00b7 ');
        document.getElementById('invoicePaymentSummary').textContent = [
            value('invoiceAmountPaid') != null && `Paid: ${formatTotal(value('invoiceAmountPaid'))}`,
            value('invoiceBalance') != null && `Outstanding: ${formatTotal(value('invoiceBalance'))}`,
        ].filter(Boolean).join(' \u00b7 ');
        const paymentStatus = result.paymentStatus ? `Payment summary: ${result.paymentStatus}.` : '';
        const rawCurrency = extracted.currencyRaw;
        currencyEvidence.classList.toggle('hidden', !rawCurrency);
        currencyEvidence.textContent = rawCurrency
            ? `Captured currency: “${rawCurrency}”${invoiceCurrency && invoiceCurrency !== rawCurrency.toUpperCase()
                ? ` · ${extracted.currencySuggested ? 'Suggested (unconfirmed)' : editedHeaderFields.has('invoiceCurrency') || invoiceCurrency !== extracted.currency ? 'Manually entered' : 'Normalized'}: ${invoiceCurrency}` : ''}`
            + (extracted.currencySuggested && !invoiceCurrency ? ` · Suggested: ${extracted.currencySuggested}; confirmation required` : '')
            : '';

        invoiceReconciliation.dataset.status = status;
        document.getElementById('invoiceReconciliationStatus').textContent = {
            matched: 'Matched', mismatch: 'Discrepancy', incomplete: 'Incomplete',
        }[status];
        document.getElementById('invoiceReconciliationPrinted').textContent = formatTotal(value('invoiceGrandTotal'));
        const partialLineDifference = audited.expectedNetSubtotal != null && value('invoiceGrandTotal') != null
            ? sumPrintedAmounts(audited.expectedNetSubtotal, `-${value('invoiceGrandTotal')}`)
            : null;
        document.getElementById('invoiceReconciliationCalculated').textContent =
            formatTotal(result.computedTotal ?? audited.expectedNetSubtotal)
            + (result.status === 'incomplete' && result.computedTotal != null ? ' (partial; adjustments unresolved)'
                : result.computedTotal == null && audited.expectedNetSubtotal != null
                    ? ' (net lines; adjustments unresolved)' : '');
        const overallDifference = document.getElementById('invoiceReconciliationDifference');
        overallDifference.textContent = formatTotal(result.difference ?? partialLineDifference)
            + (zeroVarianceLineDiscrepancyNote(result.difference ?? partialLineDifference, audited.issues.length > 0)
                || (result.difference == null && partialLineDifference != null ? ' (net lines vs printed total)' : ''));
        overallDifference.classList.toggle('is-financial-difference', status === 'mismatch');
        document.getElementById('invoiceReconciliationPrintedLineSubtotal').textContent =
            formatTotal(audited.printedLineSubtotal);
        const lineAmountDifference = document.getElementById('invoiceReconciliationLineAmountDifference');
        lineAmountDifference.textContent = audited.printedLineDifference != null
            ? `${formatTotal(audited.printedLineDifference)} (Printed lines minus expected net)` : 'Unavailable';
        lineAmountDifference.classList.toggle('is-financial-difference',
            audited.printedLineDifference != null && Number(audited.printedLineDifference) !== 0);
        const netGrandDifference = document.getElementById('invoiceReconciliationNetGrandDifference');
        netGrandDifference.textContent = audited.expectedNetGrandDifference != null
            ? `${formatTotal(audited.expectedNetGrandDifference)} (Expected net minus printed grand total)` : 'Unavailable';
        netGrandDifference.classList.toggle('is-financial-difference',
            audited.expectedNetGrandDifference != null && Number(audited.expectedNetGrandDifference) !== 0);
        document.getElementById('invoiceReconciliationPrintedDiscount').textContent =
            formatTotal(totals.discount);
        document.getElementById('invoiceReconciliationPrintedDiscount').parentElement.classList.toggle('hidden', totals.discount == null);
        document.getElementById('invoiceReconciliationNetSubtotal').textContent =
            formatTotal(audited.expectedNetSubtotal) + (audited.expectedNetSubtotal ? ' (Calculated from rows)' : '');
        document.getElementById('invoiceReconciliationEffectiveDiscount').textContent =
            formatTotal(sumLines('effectiveDiscount'))
            + (sumLines('effectiveDiscount') != null ? ' (Effective, calculated from gross and net lines)' : '');
        document.getElementById('invoiceReconciliationProposedTotal').textContent =
            extracted.amendment?.status === 'calculated'
                ? `${formatTotal(extracted.amendment.proposedTotal)} (Calculated, unconfirmed)`
                : extracted.amendment || extracted.requiresHandwrittenVerification ? 'Unavailable or unresolved' : 'Not applicable';
        const issues = document.getElementById('invoiceReconciliationIssues');
        const messages = [
            unsupported.length
                ? `${companyArnMode ? 'ARN' : 'GRN'} transfer blocked by unsupported adjustments: ${unsupported.join(', ')}.`
                : '',
            ...(status === 'matched' ? [] : [...result.warnings, ...printedLines.messages]),
        ];
        issues.replaceChildren(...[...new Set(messages.filter(Boolean))].map((message) => {
            const item = document.createElement('li');
            item.textContent = message;
            return item;
        }));
        issues.classList.toggle('hidden', !issues.childElementCount);
        const reconciliationNotes = [...new Set([
            paymentStatus,
            ...(status === 'matched' ? [...result.warnings, ...printedLines.messages, currencyWarning] : []),
        ].filter(Boolean))];
        document.getElementById('invoiceReconciliationNotes').textContent = reconciliationNotes.join('\n');
        document.getElementById('invoiceReconciliationMore').classList.toggle('hidden', !reconciliationNotes.length);
        const affectedRows = new Set(audited.issues.filter(issue => issue.index !== null)
            .map(issue => activeIndices.indexOf(issue.index)));
        reconciliationActionMessages = [
            ...(affectedRows.size ? [`Check the quantities, rates, discounts and printed amounts on rows ${[...affectedRows].map(i => i + 1).join(', ')}.`] : []),
            ...(audited.issues.some((issue) => issue.index === null)
                ? [`Verify ${[...new Set(audited.issues.filter(issue => issue.index === null)
                    .map(issue => financialFieldLabels[issue.field] || issue.field))].join(' and ')} against the line calculations.`] : []),
        ];
        continueButton.disabled = status !== 'matched' || unsupported.length > 0;
        continueButton.title = unsupported.length
            ? `Resolve or separately approve unsupported invoice adjustments before continuing to the ${companyArnMode ? 'company ARN' : 'GRN'} form.`
            : status === 'matched' ? '' : `Resolve the total or currency review before continuing to the ${companyArnMode ? 'company ARN' : 'GRN'} form.`;
        if (companyArnMode) {
            document.getElementById('invoiceContinueLabel').textContent = 'Transfer to company ARN';
        }
        refreshWarnings();
    };

    const showConfidence = (id, confidence) => {
        const label = document.querySelector(`label[for="${id}"]`);
        if (!label) return;
        headerConfidence[id] = confidence;
        const badge = label.querySelector('.invoice-confidence');
        if (badge) badge.remove();
        const confidenceText = extracted?.requiresPaymentVerification ? 'AI-extracted · verify'
            : confidence === null || confidence === undefined ? 'OCR confidence unavailable'
            : `${confidence}% OCR confidence${confidence < OCR_REVIEW_THRESHOLD ? ' · verify' : ''}`;
        const diagnostics = document.getElementById('invoiceConfidenceDiagnostics');
        const existing = [...diagnostics.children].find((item) => item.dataset.field === id);
        const indicator = existing || document.createElement('li');
        indicator.dataset.field = id;
        indicator.textContent = `${label.textContent.trim()}: ${editedHeaderFields.has(id)
            ? 'Manually corrected · verify'
            : confidenceText}`;
        if (!existing) diagnostics.append(indicator);
        document.getElementById(id)?.classList.toggle('invoice-low-confidence', confidence !== null && confidence < OCR_REVIEW_THRESHOLD);
        document.getElementById(id)?.classList.toggle('invoice-manually-edited', editedHeaderFields.has(id));
    };

    const confidenceBadge = (confidence, needsReview) => {
        if (needsReview) return '<span class="badge badge-amber">Verify values</span>';
        if (extracted?.requiresPaymentVerification) return '<span class="badge badge-gray">AI-extracted</span>';
        if (confidence === null || confidence === undefined) return '<span class="badge badge-gray">No confidence</span>';
        if (confidence >= OCR_REVIEW_THRESHOLD) return `<span class="badge badge-green">${confidence}% OCR</span>`;
        return `<span class="badge badge-amber">${confidence}% OCR</span>`;
    };

    const renderWarningGroups = (groups) => {
        const seen = new Set();
        groups = groups.map((group) => ({ ...group, messages: group.messages.filter((message) => {
            if (!message || seen.has(message)) return false;
            seen.add(message);
            return true;
        }) }));
        const previouslyOpen = new Set([...warnings.querySelectorAll('details[open]')].map((detail) => detail.dataset.warningGroup));
        warnings.replaceChildren();
        groups.filter((group) => group.messages.length).forEach((group) => {
            const section = document.createElement('section');
            section.className = `invoice-warning-group ${group.className}`;
            const heading = document.createElement('h6');
            heading.textContent = `${group.title} (${group.messages.length})`;
            const list = document.createElement('ul');
            group.messages.forEach((message) => {
                const item = document.createElement('li');
                const lineNumber = message.match(/^(?:Invoice item|Line|Row) (\d+)\b/i)?.[1]
                    || (group.title === 'Product conflicts and unmatched items' || group.title === 'Unit matching'
                        ? message.match(/\brows?\s+(\d+)\b/i)?.[1] : null);
                const row = lineNumber && itemsBody.querySelectorAll('tr[data-item-index]')[Number(lineNumber) - 1];
                if (row) {
                    const link = document.createElement('button');
                    link.type = 'button';
                    link.className = 'invoice-warning-link';
                    link.textContent = message;
                    link.addEventListener('click', () => {
                        const editButton = row.querySelector('.invoice-row-edit');
                        if (!row.classList.contains('is-editing')) editButton.click();
                        editButton.focus();
                    });
                    item.append(link);
                } else if (group.title === 'Supplier matching' || message.startsWith('Confirm the ambiguous invoice date')) {
                    const target = group.title === 'Supplier matching' ? supplierSelect : document.getElementById('invoiceDate');
                    const link = document.createElement('button');
                    link.type = 'button';
                    link.className = 'invoice-warning-link';
                    link.textContent = message;
                    link.addEventListener('click', () => target.focus());
                    item.append(link);
                } else {
                    item.textContent = message;
                }
                list.append(item);
            });
            const visibleCount = group.className === 'is-information' ? 0 : 2;
            const extra = [...list.children].slice(visibleCount);
            if (visibleCount) section.append(heading, list);
            if (extra.length) {
                const details = document.createElement('details');
                details.dataset.warningGroup = group.title;
                details.open = previouslyOpen.has(group.title);
                const summary = document.createElement('summary');
                summary.textContent = visibleCount ? `View ${extra.length} more` : heading.textContent;
                const additional = document.createElement('ul');
                additional.append(...extra);
                details.append(summary, additional);
                section.append(details);
            }
            warnings.append(section);
        });
        warnings.classList.toggle('hidden', !warnings.childElementCount);
    };

    const updateRowValidation = (row) => {
        const quantity = Number(row.querySelector('.invoice-item-qty')?.value);
        const priceValue = row.querySelector('.invoice-item-price')?.value;
        const unitPrice = priceValue === '' ? NaN : Number(priceValue);
        const line = extracted.items[Number(row.dataset.itemIndex)];
        const productMissing = companyArnMode ? !catalog.get(line) : !row.querySelector('.invoice-item-match')?.value;
        const unitMissing = companyArnMode ? !line.unit : row.dataset.unitResolved !== 'true'
            || row.querySelector('.invoice-item-unit')?.value === '__unresolved__';
        const quantityInvalid = invoiceQuantityMilli(quantity) === null;
        const priceInvalid = !Number.isFinite(unitPrice) || unitPrice < 0;
        const discountCalculation = calculateNetPurchaseUnitCost({
            quantity: row.querySelector('.invoice-item-qty')?.value,
            grossUnitPrice: priceValue,
            discount: line?.discount,
            discountPercentage: line?.discountPercentage,
        });
        const discountInvalid = Boolean(line?.verifyDiscount && line.discount == null && line.discountPercentage == null)
            || (!discountCalculation.supported
                && (line?.discount != null || line?.discountPercentage != null)
                && !quantityInvalid && !priceInvalid);
        const validationByField = {
            product: productMissing,
            unit: unitMissing,
            quantity: quantityInvalid,
            price: priceInvalid,
            discount: discountInvalid,
        };
        [
            ...Object.entries(validationByField),
        ].forEach(([name, invalid]) => {
            const message = row.querySelector(`[data-validation="${name}"]`);
            if (message) {
                message.classList.toggle('hidden', !invalid);
                message.closest('td')?.classList.toggle('invoice-cell-invalid', invalid);
            }
        });
        const sourceReviewBindings = {
            code: { fields: ['code', 'barcode'], input: '.invoice-item-code' },
            description: { fields: ['name', 'description'], input: '.invoice-item-name' },
            quantity: { fields: ['quantity'], input: '.invoice-item-qty', validation: 'quantity' },
            unit: { fields: ['unit'], input: '.invoice-item-source-unit', validation: 'unit' },
            price: { fields: ['unitPrice'], input: '.invoice-item-price', validation: 'price' },
            discount: { fields: ['discount', 'discountPercentage'], input: '.invoice-item-discount, .invoice-item-discount-percent', validation: 'discount' },
        };
        row.querySelectorAll('[data-source-review-field]').forEach((note) => {
            const field = note.dataset.sourceReviewField;
            const binding = sourceReviewBindings[field];
            const manualField = binding?.fields.find((name) => line?.manualFields?.includes(name));
            const manualInputSelector = {
                code: '.invoice-item-code',
                barcode: '.invoice-item-barcode',
                name: '.invoice-item-name',
                description: '.invoice-item-name',
                quantity: '.invoice-item-qty',
                unit: '.invoice-item-source-unit',
                unitPrice: '.invoice-item-price',
                discount: '.invoice-item-discount',
                discountPercentage: '.invoice-item-discount-percent',
            }[manualField];
            const input = row.querySelector(manualInputSelector || binding?.input);
            const resolvedBySelection = field === 'unit' ? !unitMissing
                : ['code', 'description'].includes(field) ? !productMissing : false;
            const corrected = Boolean(binding && (resolvedBySelection
                || (manualField && Boolean(input?.value.trim()) && !validationByField[binding.validation])));
            note.classList.toggle('hidden', corrected);
            note.closest('td')?.classList.toggle('invoice-cell-review', !corrected);
        });
        row.querySelectorAll('input, select').forEach((input) => {
            const validation = input.classList.contains('invoice-item-match') ? productMissing
                : input.classList.contains('invoice-item-unit') ? unitMissing
                    : input.classList.contains('invoice-item-qty') ? quantityInvalid
                        : input.classList.contains('invoice-item-price') ? priceInvalid
                            : input.classList.contains('invoice-item-discount')
                                || input.classList.contains('invoice-item-discount-percent') ? discountInvalid : false;
            input.setAttribute('aria-invalid', validation ? 'true' : 'false');
        });
    };

    const refreshWarnings = () => {
        refreshDisclosureSummaries();
        renderSourceReview();
        renderTargetedRecovery();
        const requiredActions = [];
        const blockingChecks = [];
        const financialIssues = [];
        const currencyIssues = [];
        const handwrittenIssues = [];
        const supplierIssues = [];
        const productIssues = [];
        const unitIssues = [];
        const informational = [];
        const currencyValue = document.getElementById('invoiceCurrency').value.trim().toUpperCase();
        const baseCurrency = String(modal.dataset.baseCurrency || '').trim().toUpperCase();
        if (!currencyValue && extracted?.currencyRaw) {
            currencyIssues.push(`Confirm the currency for the captured marker “${extracted.currencyRaw}”${extracted.currencySuggested ? `; LKR is only a suggestion (${extracted.currencySuggested}).` : '.'}`);
        } else if (currencyValue && baseCurrency && currencyValue !== baseCurrency) {
            currencyIssues.push(`Invoice currency (${currencyValue}) does not match POS currency (${baseCurrency}).`);
        } else if (currencyValue && !baseCurrency) {
            currencyIssues.push('POS currency could not be determined; verify the invoice currency manually.');
        }
        for (const message of extracted?.financialWarnings || []) {
            if (sourceDiscrepancy(message)) continue;
            if (message === 'Reported aggregate discount matches calculated line discounts.'
                && invoiceDiscountScope.value === 'lines') continue;
            if (message.startsWith('Reported aggregate discount matches calculated line discounts. Confirm whether')
                && invoiceDiscountScope.value !== 'unresolved') continue;
            if (/handwritten|proposed (?:total|deduction)|amendment basis|page \d+.*(?:row|proposed)/i.test(message)) {
                handwrittenIssues.push(message);
            } else {
                financialIssues.push(message);
            }
        }
        reconciliationActionMessages.forEach((message) => {
            if (!financialIssues.includes(message)) financialIssues.push(message);
        });
        const dateInput = document.getElementById('invoiceDate');
        const dateError = document.getElementById('invoiceDateError');
        const supplierError = document.getElementById('invoiceSupplierMatchError');
        const ambiguousDate = scanWarnings.find((message) => /invoice date was not identified in an unambiguous format/i.test(message));
        const dueDate = document.getElementById('invoiceDueDate').value;
        if (!dateInput.value && !ambiguousDate) {
            requiredActions.push('Enter the invoice date before transfer.');
            blockingChecks.push('Missing invoice date.');
        }
        if (dueDate && dateInput.value && dueDate < dateInput.value) {
            requiredActions.push('The due date cannot precede the invoice date.');
            blockingChecks.push('Invalid due date.');
        }
        const reviewContext = sourceReviewContext();
        if (pendingSourceReview(extracted, reviewContext)) {
            const message = 'Check flagged source readings against the document. Checks never apply amendments.';
            requiredActions.push(message);
            blockingChecks.push(message);
        }
        if (extracted?.unreadablePages?.length) {
            const text = `Pages ${extracted.unreadablePages.join(', ')} were unreadable or unprocessed. Rescan the complete invoice before transferring.`;
            requiredActions.push(text);
            blockingChecks.push(text);
        }
        if (ambiguousDate && !dateInput.value) {
            dateError.textContent = 'The printed date is ambiguous and was not guessed. Confirm it against the invoice before saving the GRN.';
            dateError.classList.remove('hidden');
            dateInput.setAttribute('aria-invalid', 'true');
            requiredActions.push('Confirm the ambiguous invoice date manually before saving the GRN.');
            blockingChecks.push('The invoice date is ambiguous and must be confirmed.');
        } else {
            dateError.textContent = '';
            dateError.classList.add('hidden');
            dateInput.setAttribute('aria-invalid', 'false');
        }

        if (!companyArnMode && !supplierSelect.value) {
            const message = 'Select an existing POS supplier before transferring.';
            supplierIssues.push(message);
            blockingChecks.push(message);
            supplierError.textContent = 'Select an existing supplier from the POS list.';
            supplierError.classList.remove('hidden');
            supplierSelect.setAttribute('aria-invalid', 'true');
        } else {
            supplierError.textContent = '';
            supplierError.classList.add('hidden');
            supplierSelect.setAttribute('aria-invalid', 'false');
        }
        if (!companyArnMode && !supplierSelect.value && matching?.supplier_match_method === 'ambiguous') {
            const message = 'Several suppliers match this invoice. Choose the correct existing supplier.';
            supplierIssues.push(message);
            blockingChecks.push(message);
        }
        if (!companyArnMode && duplicateInvoice) {
            const message = 'This invoice number already exists in the current branch.';
            requiredActions.push(message);
            blockingChecks.push(message);
        }
        if (!companyArnMode && duplicateCheckPending) {
            const message = 'Checking whether this invoice number already exists in the current branch.';
            requiredActions.push(message);
            blockingChecks.push(message);
        }
        if (!companyArnMode && duplicateCheckFailed) {
            const message = 'Could not verify whether this invoice is a duplicate. Check it manually before continuing.';
            requiredActions.push(message);
            blockingChecks.push(message);
        }
        const rows = [...itemsBody.querySelectorAll('tr[data-item-index]')];
        const invoiceNumberIssue = invoiceNumberTransferIssue(document.getElementById('invoiceNumber').value);
        if (invoiceNumberIssue) {
            const message = invoiceNumberIssue;
            requiredActions.push(message);
            blockingChecks.push(message);
        }
        if (extracted.unverifiedOcr && !document.getElementById('invoiceGrandTotal').value.trim()) {
            const message = 'Verify and enter the printed grand total before transfer.';
            requiredActions.push(message);
            blockingChecks.push(message);
        }
        const paymentState = refreshPaymentBalance();
        const paymentIssues = paymentState.valid ? [] : !paymentMethodInput.value
            ? ['Select the payment method and verify the amount paid.'] : paymentState.warnings;
        if (companyArnMode && (paymentMethodInput.value !== 'credit' || Number(paymentPaidInput.value || 0) > 0)) {
            paymentIssues.push('Company ARN handoff does not post supplier payments. Select Credit and leave the paid amount at zero.');
        }
        // Payment warnings have their own group in the review summary.
        blockingChecks.push(...paymentIssues);
        const unresolvedProductRows = [];
        const unresolvedUnitRows = [];
        if (!rows.length) {
            const message = 'No invoice line items are available to transfer.';
            requiredActions.push(message);
            blockingChecks.push(message);
        }
        rows.forEach((row, index) => {
            const issueCount = blockingChecks.length;
            const itemIndex = Number(row.dataset.itemIndex);
            const line = extracted.items[itemIndex];
            if (line.verifyDiscount && line.discount == null && line.discountPercentage == null) {
                const message = 'Line ' + (index + 1) + ' needs a verified discount. Enter zero only if confirmed.';
                requiredActions.push(message);
                blockingChecks.push(message);
            }
            const productId = row.querySelector('.invoice-item-match')?.value;
            const quantity = Number(row.querySelector('.invoice-item-qty')?.value);
            const priceValue = row.querySelector('.invoice-item-price')?.value;
            const unitPrice = priceValue === '' ? NaN : Number(priceValue);
            updateRowValidation(row);
            if (companyArnMode) {
                const product = catalog.get(line);
                if (!product) {
                    unresolvedProductRows.push({ index });
                    blockingChecks.push('Select or register a company product for line ' + (index + 1));
                }
                const units = product?.units;
                const unit = line.unit?.trim().toLowerCase();
                const factor = !units || unit === units.stockUnit.toLowerCase() ? 1
                    : unit === units.invoiceUnit.toLowerCase() ? units.factor : 0;
                if (!unit || !factor || quantity * factor > 2147483647) {
                    const message = 'Check invoice unit and stock quantity on line ' + (index + 1);
                    blockingChecks.push(message);
                    requiredActions.push(message);
                } else if (factor > 1) {
                    const cost = calculateNetPurchaseUnitCost({ ...line, quantity, grossUnitPrice: priceValue });
                    if ([unitPrice, cost.unitCost].some(price => Math.round(Number(price) * 100) % factor)) {
                        const message = 'Line ' + (index + 1) + ' requires more than two decimals per stock unit.';
                        blockingChecks.push(message);
                        requiredActions.push(message);
                    }
                }
            }
            if (!companyArnMode && !productId) {
                const conflict = matching?.items?.find((item) => item.index === itemIndex)?.match_conflict;
                unresolvedProductRows.push({ index, conflict });
                blockingChecks.push(conflict
                    ? `Invoice item ${index + 1}: ${conflict}`
                    : `Invoice item ${index + 1} needs an existing Item Master selection.`);
            }
            if (companyArnMode ? (!Number.isSafeInteger(quantity) || quantity <= 0) : invoiceQuantityMilli(quantity) === null) {
                const message = `Invoice item ${index + 1} needs a quantity that remains positive when rounded to three decimals.`;
                requiredActions.push(message);
                blockingChecks.push(message);
            }
            if (!Number.isFinite(unitPrice) || unitPrice < 0) {
                const message = `Invoice item ${index + 1} needs a valid unit price.`;
                requiredActions.push(message);
                blockingChecks.push(message);
            }
            const discountCalculation = calculateNetPurchaseUnitCost({
                quantity: row.querySelector('.invoice-item-qty')?.value,
                grossUnitPrice: priceValue,
                discount: line?.discount,
                discountPercentage: line?.discountPercentage,
            });
            if (companyArnMode && discountCalculation.supported
                && !supportsNativeArnCost(discountCalculation)) {
                const message = `Invoice item ${index + 1} has net unit cost ${discountCalculation.unitCost}. Native ARN decimal fields support only two decimal places; resolve the invoice line without changing its total.`;
                requiredActions.push(message);
                blockingChecks.push(message);
            }
            if (!discountCalculation.supported && (line?.discount != null || line?.discountPercentage != null)
                && invoiceQuantityMilli(quantity) !== null && Number.isFinite(unitPrice) && unitPrice >= 0) {
                const message = `Invoice item ${index + 1} needs a valid discount amount or percentage.`;
                requiredActions.push(message);
                blockingChecks.push(message);
            }
            if (!companyArnMode && (row.dataset.unitResolved !== 'true' || row.querySelector('.invoice-item-unit')?.value === '__unresolved__')) {
                unresolvedUnitRows.push({ index, unit: line?.unit || 'unverified unit' });
                const message = `Invoice item ${index + 1} unit needs a POS unit selection.`;
                blockingChecks.push(message);
            }
            row.classList.toggle('invoice-row-needs-action', blockingChecks.length > issueCount);
            syncRowDisplay(row);
        });
        if (unresolvedProductRows.length) {
            for (const { index, conflict } of unresolvedProductRows) {
                const code = activeInvoiceItems()[index]?.code;
                if (companyArnMode) {
                    productIssues.push('Row ' + (index + 1) + ' needs a company product. Select an existing item or create one.');
                    continue;
                }
                productIssues.push(`Row ${index + 1}${code ? ' (' + code + ')' : ''}. ${conflict
                    ? conflict + ' Confirm the product and pack size before selecting a POS unit.'
                    : 'Select an existing Item Master product or use Create in Item Master for this missing product.'}`);
            }
        }
        const unitOnlyRows = unresolvedUnitRows.filter(row => !unresolvedProductRows.some(product => product.index === row.index));
        if (unitOnlyRows.length) {
            const requirements = new Map();
            unitOnlyRows.forEach(({ index, unit }) => {
                const label = String(unit);
                requirements.set(label, [...(requirements.get(label) || []), index + 1]);
            });
            unitIssues.push(`${unitOnlyRows.length} invoice item${unitOnlyRows.length === 1 ? ' needs' : 's need'} a verified POS unit (`
                + [...requirements].map(([unit, indexes]) => `${unit}: rows ${indexes.join(', ')}`).join('; ') + ').');
        }
        if (extracted?.activeUnsupported?.length) {
            blockingChecks.push(companyArnMode
                ? `The company ARN cannot preserve: ${extracted.activeUnsupported.join(', ')}.`
                : `The current GRN cannot preserve: ${extracted.activeUnsupported.join(', ')}.`);
        }
        scanWarnings.forEach((message) => {
            if (message === ambiguousDate) return;
            if (sourceDiscrepancy(message)) return;
            if (/supplier name was inferred/i.test(message)) {
                if (!supplierSelect.value) requiredActions.push(message);
            }
            else informational.push(message);
        });
        const rowActions = requiredActions.filter((message) => /^Invoice item \d+ needs /.test(message));
        const summarizedRequiredActions = requiredActions.filter((message) => !rowActions.includes(message));
        if (rowActions.length) {
            const rowsNeedingReview = [...new Set(rowActions.map((message) => Number(message.match(/^Invoice item (\d+)/)[1])))];
            summarizedRequiredActions.push(`${rowsNeedingReview.length} invoice row${rowsNeedingReview.length === 1 ? '' : 's'} need quantity, price, or source verification (rows ${rowsNeedingReview.join(', ')}).`);
        }
        blockingChecks.splice(0, blockingChecks.length, ...new Set(blockingChecks));
        const taskCount = [
            summarizedRequiredActions, paymentIssues, supplierIssues, productIssues, unitIssues, financialIssues, currencyIssues,
            handwrittenIssues, extracted?.activeUnsupported || extracted?.unsupported || [],
        ].filter((messages) => messages.length > 0).length;
        renderWarningGroups([
            { title: 'Required actions', className: 'is-required', messages: summarizedRequiredActions },

            { title: 'Printed invoice discrepancies', className: 'is-financial', messages: [...new Set(financialIssues)] },
            { title: 'Currency confirmation', className: 'is-required', messages: currencyIssues },
            { title: 'Supplier matching', className: 'is-required', messages: supplierIssues },
            { title: 'Product conflicts and unmatched items', className: 'is-required', messages: productIssues },
            { title: 'Unit matching', className: 'is-required', messages: unitIssues },
            { title: 'Handwritten amendments', className: 'is-financial', messages: handwrittenIssues },
            { title: companyArnMode ? 'Unsupported ARN adjustments' : 'Unsupported GRN adjustments', className: 'is-financial', messages: extracted?.activeUnsupported || extracted?.unsupported || [] },
            { title: 'Extraction and image checks', className: 'is-information', messages: [...new Set(informational)] },
            { title: 'Payment selection', className: 'is-required', messages: paymentIssues },
        ]);
        const reconciliationReady = invoiceReconciliation.dataset.status === 'matched';
        const metrics = {
            Items: rows.length,
            Matches: rows.filter((row) => companyArnMode ? catalog.get(extracted.items[Number(row.dataset.itemIndex)]) : row.querySelector('.invoice-item-match')?.value
                && !extracted.items[Number(row.dataset.itemIndex)]?.matchSelectionIsManual).length,
            Unresolved: new Set([
                ...unresolvedProductRows.map(({ index }) => index),
                ...unresolvedUnitRows.map(({ index }) => index),
            ]).size,
            Actions: taskCount,
            Blockers: blockingChecks.length + Number(!reconciliationReady),
        };
        for (const [label, value] of Object.entries(metrics)) {
            document.getElementById(`invoiceMetric${label}`).textContent = value;
        }
        const reviewStatus = blockingChecks.length || !reconciliationReady ? 'Needs attention'
            : requiredActions.length ? 'Review recommended' : 'Ready to transfer';
        document.getElementById('invoiceReviewStatus').textContent = reviewStatus;
        document.getElementById('invoiceReviewStatus').className = requiredActions.length || blockingChecks.length || !reconciliationReady
            ? 'badge badge-amber' : 'badge badge-green';
        financialMatch.classList.toggle('hidden', !reconciliationReady);
        const itemsReady = rows.length > 0 && rows.length === activeInvoiceItems().length && rows.every((row) => {
            const line = extracted.items[Number(row.dataset.itemIndex)];
            const quantity = Number(row.querySelector('.invoice-item-qty')?.value);
            const priceValue = row.querySelector('.invoice-item-price')?.value;
            const unitPrice = priceValue === '' ? NaN : Number(priceValue);
            const discount = calculateNetPurchaseUnitCost({
                quantity: row.querySelector('.invoice-item-qty')?.value,
                grossUnitPrice: priceValue,
                discount: line?.discount,
                discountPercentage: line?.discountPercentage,
            });
            const arnPrecisionSupported = !companyArnMode
                || supportsNativeArnCost(discount);
            return arnPrecisionSupported
                && (companyArnMode || (Boolean(row.querySelector('.invoice-item-match')?.value)
                && row.dataset.unitResolved === 'true'
                && row.querySelector('.invoice-item-unit')?.value !== '__unresolved__'))
                && (companyArnMode ? Number.isSafeInteger(quantity) && quantity > 0 : invoiceQuantityMilli(quantity) !== null)
                && Number.isFinite(unitPrice) && unitPrice >= 0
                && discount.supported;
        });
        continueButton.disabled = !extracted || (!companyArnMode && !matching) || blockingChecks.length > 0
            || (!companyArnMode && !supplierSelect.value)
            || (!companyArnMode && (duplicateInvoice || duplicateCheckPending || duplicateCheckFailed))
            || !itemsReady || !reconciliationReady
            || !paymentState.valid
            || Boolean(extracted?.activeUnsupported?.length);
        continueButton.title = continueButton.disabled
            ? (companyArnMode
                ? 'Resolve invoice, quantity, payment-mode, and financial checks before transferring.'
                : 'Resolve supplier, item, unit, duplicate, and invoice-total checks before transferring.')
            : '';
        requiredCount.textContent = `Actionable tasks: ${taskCount}; unresolved items: ${metrics.Unresolved}; blocking checks: ${blockingChecks.length + Number(!reconciliationReady)}`;
    };

    const checkDuplicateInvoice = async (signal) => {
        const source = extracted;
        const invoiceNumber = document.getElementById('invoiceNumber').value.trim();
        const supplierId = supplierSelect.value;
        const isCurrent = () => extracted === source && supplierSelect.value === supplierId
            && document.getElementById('invoiceNumber').value.trim() === invoiceNumber;
        duplicateInvoice = false;
        duplicateCheckFailed = false;
        duplicateCheckPending = Boolean(invoiceNumber && supplierId);
        refreshWarnings();
        if (duplicateCheckPending) {
            try {
                const duplicate = await api(modal.dataset.matchUrl, {
                    method: 'POST',
                    body: { invoice_no: invoiceNumber, supplier_id: supplierId, items: [] },
                    signal,
                });
                if (isCurrent()) duplicateInvoice = Boolean(duplicate.duplicate_invoice);
            } catch (error) {
                signal?.throwIfAborted();
                if (!isCurrent()) return;
                duplicateCheckFailed = true;
                toast(`Could not check duplicate invoice number: ${error.message}`, 'err');
            } finally {
                if (isCurrent()) duplicateCheckPending = false;
            }
        }
        refreshWarnings();
    };

    const syncRowDisplay = (row) => {
        const detailRow = row.nextElementSibling;
        const index = Number(row.dataset.itemIndex);
        const line = extracted?.items[index];
        const selectedProductId = row.querySelector('.invoice-item-match')?.value;
        const selectedProduct = matching?.items?.find((item) => item.index === index)?.matches
            ?.find((item) => Number(item.id) === Number(selectedProductId));
        [...row.querySelectorAll('[data-display-value]'), ...detailRow.querySelectorAll('[data-display-value]')].forEach((display) => {
            const input = row.querySelector(`.${display.dataset.displayValue}`);
            if (companyArnMode && display.dataset.displayValue === 'invoice-item-unit') {
                display.textContent = line.unit || 'Missing unit';
                return;
            }
            if (display.dataset.displayValue === 'invoice-item-code') {
                display.textContent = selectedProduct?.code || input.value || '\u2014';
                return;
            }
            if (display.dataset.displayValue === 'invoice-item-name') {
                display.textContent = selectedProduct?.name || input.value || '\u2014';
                return;
            }
            if (display.classList.contains('invoice-catalog-product') && !input.value) {
                display.textContent = '';
                return;
            }
            if (display.hasAttribute('data-money') && input.value.trim() && Number.isFinite(Number(input.value))) {
                display.textContent = invoiceMoney.format(Number(input.value));
                return;
            }
            display.textContent = input.tagName === 'SELECT'
                ? (!display.hasAttribute('data-full-option') && input.selectedOptions[0]?.dataset.unitName) || input.selectedOptions[0]?.textContent || '\u2014'
                : input.value || '\u2014';
        });
        if (!line) return;
        const calculated = calculateNetPurchaseUnitCost({
            quantity: row.querySelector('.invoice-item-qty')?.value,
            grossUnitPrice: row.querySelector('.invoice-item-price')?.value,
            netUnitPrice: line.netUnitPrice,
            discount: row.querySelector('.invoice-item-discount')?.value,
            discountPercentage: line.discountPercentage,
        });
        const netUnitText = calculated.supported
            ? displayRate(calculated.unitCost)
            : 'Unavailable';
        const grossDisplay = detailRow.querySelector('.invoice-gross-amount');
        grossDisplay.textContent = calculated.supported ? presentInvoiceMoney(calculated.grossLineTotal, extracted.currency) : 'Unavailable';
        row.querySelector('.invoice-item-discount-primary').textContent = line.discountPercentage != null
            ? `${line.discountPercentage}%` : presentInvoiceMoney(line.discount, extracted.currency) || '\u2014';
        const netUnitDisplay = row.querySelector('.invoice-item-net-unit-price');
        if (netUnitDisplay) netUnitDisplay.textContent = netUnitText;
        const netUnitDetail = detailRow.querySelector('.invoice-item-net-unit-price-details');
        if (netUnitDetail) netUnitDetail.textContent = netUnitText;
        const calculatedTotal = detailRow.querySelector('.invoice-item-line-total-calculated');
        if (calculatedTotal) calculatedTotal.textContent = calculated.supported
            ? presentInvoiceMoney(calculated.netLineTotal, extracted.currency) || calculated.netLineTotal
            : 'Unavailable';
    };
    const closeRowActionMenus = (except = null) => {
        itemsBody.querySelectorAll('.invoice-action-menu:not([hidden])').forEach((menu) => {
            if (menu === except) return;
            menu.hidden = true;
            document.querySelector(`[aria-controls="${menu.id}"]`)?.setAttribute('aria-expanded', 'false');
        });
    };
    const positionRowActionMenu = (toggle, menu) => {
        const anchor = toggle.getBoundingClientRect();
        menu.hidden = false;
        const bounds = menu.getBoundingClientRect();
        const left = Math.max(8, Math.min(anchor.left, window.innerWidth - bounds.width - 8));
        const top = anchor.bottom + bounds.height <= window.innerHeight - 8 || anchor.top < bounds.height
            ? Math.min(anchor.bottom, window.innerHeight - bounds.height - 8)
            : anchor.top - bounds.height;
        menu.style.left = `${left}px`;
        menu.style.top = `${Math.max(8, top)}px`;
    };
    itemsBody.addEventListener('click', (event) => {
        const actionToggle = event.target.closest('.invoice-action-menu-toggle');
        if (actionToggle) {
            const menu = document.getElementById(actionToggle.getAttribute('aria-controls'));
            if (!menu) return;
            if (!menu.hidden) {
                menu.hidden = true;
                actionToggle.setAttribute('aria-expanded', 'false');
                return;
            }
            closeRowActionMenus(menu);
            positionRowActionMenu(actionToggle, menu);
            actionToggle.setAttribute('aria-expanded', 'true');
            if (event.detail === 0) menu.querySelector('[role="menuitem"]')?.focus();
            return;
        }
        const rememberButton = event.target.closest('.invoice-remember-match');
        if (rememberButton) {
            const index = Number(rememberButton.dataset.index);
            const line = extracted.items[index];
            const selectedProduct = matching?.items?.find((item) => item.index === index)?.matches
                ?.find((item) => item.id === Number(line.selectedProductId));
            if (!selectedProduct || !line.matchSelectionIsManual || !supplierSelect.value || !mappingApproveUrl) {
                toast('Verify manual selection and supplier before remembering this match.', 'err');
                return;
            }
            rememberButton.disabled = true;
            fetch(mappingApproveUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                body: JSON.stringify({
                    supplier_id: Number(supplierSelect.value),
                    product_id: selectedProduct.id,
                    source_code: line.code || null,
                    source_name: line.description || line.name || null,
                    reason: 'Approved from invoice review',
                }),
            }).then(async (response) => {
                const body = await response.json().catch(() => ({}));
                if (!response.ok) throw new Error(body.message || 'Could not save approved mapping.');
                rememberButton.textContent = 'Approved match saved';
                toast('Approved supplier mapping saved.');
            }).catch((error) => {
                rememberButton.disabled = false;
                toast(error.message, 'err');
            });
            return;
        }
        const sourceLink = event.target.closest('[data-invoice-source-entry]');
        if (sourceLink) {
            const panel = sourceReview.querySelector('details');
            if (panel) panel.open = true;
            document.getElementById(sourceLink.dataset.invoiceSourceEntry)?.focus();
            return;
        }
        const deleteButton = event.target.closest('.invoice-row-delete');
        if (deleteButton) {
            const row = deleteButton.closest('tr[data-item-index]');
            const index = Number(row.dataset.itemIndex);
            const id = itemReviewId(extracted.items[index], index);
            if (!deletedItemIds.has(id)) {
                deletedItemIds.add(id);
                deletedItemUndoStack.push(id);
                invalidateAmendmentReview();
                renderItems(extracted.items);
                refreshInvoiceReconciliation();
            }
            return;
        }
        const detailsButton = event.target.closest('.invoice-row-details');
        if (detailsButton) {
            const detail = document.getElementById(detailsButton.getAttribute('aria-controls'));
            detail.hidden = !detail.hidden;
            detailsButton.setAttribute('aria-expanded', String(!detail.hidden));
            const menu = detailsButton.closest('.invoice-action-menu');
            if (menu) {
                menu.hidden = true;
                menu.closest('.invoice-action-cell').querySelector('.invoice-action-menu-toggle')
                    ?.setAttribute('aria-expanded', 'false');
            }
            return;
        }
        const button = event.target.closest('.invoice-row-edit');
        if (!button) return;
        const row = button.closest('tr');
        const editing = row.classList.toggle('is-editing');
        button.textContent = editing ? 'Done' : 'Edit';
        button.setAttribute('aria-expanded', String(editing));
    });
    itemsBody.addEventListener('keydown', (event) => {
        const item = event.target.closest('[role="menuitem"]');
        const menu = item?.closest('.invoice-action-menu');
        if (menu && ['ArrowDown', 'ArrowUp'].includes(event.key)) {
            event.preventDefault();
            const items = [...menu.querySelectorAll('[role="menuitem"]')];
            const index = items.indexOf(item);
            items[(index + (event.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length]?.focus();
            return;
        }
        if (event.key === 'Escape' && menu) {
            event.preventDefault();
            const toggle = menu.closest('.invoice-action-cell').querySelector('.invoice-action-menu-toggle');
            menu.hidden = true;
            toggle.setAttribute('aria-expanded', 'false');
            toggle.focus();
            return;
        }
        if (event.key === 'ArrowDown' && event.target.matches('.invoice-action-menu-toggle')) {
            event.preventDefault();
            event.target.click();
            return;
        }
        if (event.key === 'Escape') closeRowActionMenus();
    });
    document.addEventListener('click', (event) => {
        if (!event.target.closest('.invoice-action-cell')) closeRowActionMenus();
    });
    document.addEventListener('scroll', () => closeRowActionMenus(), true);
    window.addEventListener('resize', () => closeRowActionMenus());

    const renderItems = (invoiceItems) => {
        const visibleItems = invoiceItems.map((line, index) => ({ line, index }))
            .filter(({ line, index }) => !isItemDeleted(line, index));
        updateUndoDeleteButton();
        if (!visibleItems.length) {
            itemsBody.innerHTML = '<tr><td colspan="11" class="empty">No invoice lines were extracted. The scanner cannot transfer an empty GRN.</td></tr>';
            return;
        }
        const calculatedItemLines = inspectInvoiceFinancialFields({ items: invoiceItems }).calculatedLines;
        itemsBody.innerHTML = visibleItems.map(({ line, index }, visibleIndex) => {
            itemReviewId(line, index);
            line.originalValues = {
                code: line.code || '',
                barcode: line.barcode || '',
                name: line.description || line.name || '',
                quantity: line.quantity ?? '',
                unitPrice: line.unitPrice ?? '',
                discount: line.discount ?? '',
                discountPercentage: line.discountPercentage ?? '',
                discountUnclassified: line.discountUnclassified ?? '',
                grossUnitPrice: line.grossUnitPrice ?? '',
                netUnitPrice: line.netUnitPrice ?? '',
                grossLineTotal: line.grossLineTotal ?? '',
                netLineTotal: line.netLineTotal ?? '',
                tax: line.tax ?? '',
                lineTotal: line.lineTotal ?? '',
                ...line.originalValues,
            };
            line.manualFields ||= [];
            const result = companyArnMode ? null : matching?.items?.find((row) => row.index === index);
            const matches = result?.matches || [];
            const first = matches[0] || null;
            const exact = result?.exact && !line.layoutConflict && matches.find((item) => item.id === Number(result.exact_match_id));
            const compatible = exact && (!line.unit || resolveInvoiceUnit(line, exact) !== null);
            const selected = (line.matchSelectionIsManual && matches.find((item) => item.id === Number(line.selectedProductId)))
                || (compatible ? exact : null);
            const selectedId = selected?.id || '';
            line.selectedProductId = selectedId ? String(selectedId) : '';
            line.selectedUnitId = line.selectedUnitId || '';
            line.selectedPoItemId = selected?.po_item?.id || '';
            const selectedProduct = selected || first;
            const units = selectedProduct?.units || [];
            const manualUnit = line.unitSelectionIsManual && selected && (line.selectedUnitId === ''
                || units.some((unit) => String(unit.id) === line.selectedUnitId));
            const resolvedUnitId = manualUnit ? line.selectedUnitId : resolveInvoiceUnit(line, selected);
            const unitResolved = resolvedUnitId !== null;
            line.selectedUnitId = resolvedUnitId ?? '';
            line.unitResolved = unitResolved;
            const verifiedPurchaseRate = selected && unitResolved
                ? verifiedPurchaseRateForUnit(selected, line.selectedUnitId) : null;
            if (!line.unverifiedOcr && selected && line.unitPrice == null && verifiedPurchaseRate !== null) {
                const historicalCost = calculateNetPurchaseUnitCost({
                    quantity: line.quantity,
                    grossUnitPrice: verifiedPurchaseRate,
                    discount: line.discount,
                    discountPercentage: line.discountPercentage,
                    lineTotal: line.lineTotal,
                });
                if (historicalCost.supported) {
                    line.unitPrice = verifiedPurchaseRate;
                    line.grossUnitPrice ??= verifiedPurchaseRate;
                    line.netUnitPrice ??= Number(historicalCost.unitCost);
                    line.purchasePriceSource = 'verified POS purchase rate, converted to the selected unit and reconciled to invoice evidence';
                }
            }
            const historicalPriceWarning = selected && line.unitPrice != null && verifiedPurchaseRate !== null
                && sumPrintedAmounts(line.unitPrice, `-${verifiedPurchaseRate}`) !== 0
                ? `Verified POS purchase rate ${presentInvoiceMoney(verifiedPurchaseRate, extracted?.currency) || verifiedPurchaseRate} differs; invoice gross rate ${presentInvoiceMoney(line.unitPrice, extracted?.currency) || line.unitPrice} is used.`
                : '';
            const options = matches.map((item) => {
                const method = item.match_method?.replace(/_/g, ' ');
                const evidence = item.match_method === 'name_candidate'
                    ? ' · ranked description candidate'
                    : '';
                return `<option value="${item.id}" ${item.id === Number(selectedId) ? 'selected' : ''}>${esc(item.code)} · ${esc(item.name)}${method ? ` (${esc(method)}${evidence})` : ''}</option>`;
            }).join('');
            const unitOptions = [
                ...(!unitResolved ? [`<option value="__unresolved__" selected>Choose POS unit for ${esc(line.unit || 'unverified unit')}</option>`] : []),
                `<option value="" data-unit-name="${esc(selectedProduct?.unit || '')}" ${unitResolved && !line.selectedUnitId ? 'selected' : ''}>${esc(selectedProduct?.unit || 'Base unit')}</option>`,
                ...units.map((unit) => `<option value="${unit.id}" data-unit-name="${esc(unit.name)}" ${String(unit.id) === String(line.selectedUnitId) ? 'selected' : ''}>${esc(unit.name)} (= ${+unit.factor} ${esc(selectedProduct?.unit || '')})</option>`),
            ].join('');
            const unmatched = !selectedId;
            const createProductUrl = !companyArnMode && unmatched && productCreateUrl ? productCreateUrl : '';
            const edited = line.manualFields.length > 0;
            const matchStatusClass = unmatched ? 'is-unmatched' : line.matchSelectionIsManual ? 'is-manual' : 'is-matched';
            const matchMethodLabel = selectedProduct?.match_method === 'supplier_mapping' ? 'Approved supplier mapping'
                : selectedProduct?.match_method === 'exact_code' ? 'Exact product code'
                    : selectedProduct?.match_method === 'exact_barcode' ? 'Barcode'
                        : line.matchSelectionIsManual ? 'Manual selection'
                            : selectedProduct?.match_method?.includes('name') ? 'Product name' : 'Matched';
            const lineLabel = `Invoice line ${visibleIndex + 1}`;
            const sourceRowNumber = Number(line.rowNumber) || index + 1;
            const sourceEntries = (extracted?.sourceReview || [])
                .map((entry, entryIndex) => ({ entry, entryIndex }))
                .filter(({ entry }) => Number(entry.row) === sourceRowNumber);
            const codeEvidenceUnreadable = sourceEntries.some(({ entry }) =>
                entry.field === 'product_code' && ['unreadable', 'ambiguous', 'uncertain'].includes(entry.status));
            const productIdentityResolved = hasReliableDescriptionProductResolution({
                matchResult: result,
                selectedProductId: selectedId,
                unitCompatible: unitResolved,
                identityConflict: Boolean(line.layoutConflict),
            });
            const reviewImpactContext = {
                resolvedProductRows: productIdentityResolved ? new Set([sourceRowNumber]) : new Set(),
            };
            const sourceReviewFields = new Set();
            sourceEntries.forEach(({ entry }) => {
                const uncertain = entry.association_uncertain || entry.alternatives?.length
                    || entry.reviewClassification === 'needs_review'
                    || ['unreadable', 'ambiguous', 'uncertain'].includes(entry.status);
                if (!uncertain || entry.checked
                    || ['resolved', 'reference_only'].includes(sourceReviewImpact(entry, reviewImpactContext))) return;
                const field = String(entry.field || '').trim().toLowerCase().replace(/[.\\s-]+/g, '_');
                const reviewField = /product_code|barcode/.test(field) ? 'code'
                    : /product_(?:name|description)|(?:^|_)description$|item_name/.test(field) ? 'description'
                        : /quantity/.test(field) ? 'quantity'
                            : /(?:^|_)unit(?:_|$)/.test(field) ? 'unit'
                                : /discount/.test(field) ? 'discount'
                                    : /price|rate|purchase_cost|line_amount/.test(field) ? 'price' : null;
                if (reviewField) sourceReviewFields.add(reviewField);
            });
            if (codeEvidenceUnreadable && !productIdentityResolved) sourceReviewFields.add('code');
            const sourceReviewNote = (field, label) => sourceReviewFields.has(field)
                ? `<small class="invoice-cell-review-note hidden" data-source-review-field="${field}">Verify ${label}.</small>`
                : '';
            const secondaryEvidence = sourceEntries.map(({ entry, entryIndex }) =>
                `<button type="button" class="invoice-warning-link" data-invoice-source-entry="invoiceSourceEntry${entryIndex}">${esc(String(entry.field || 'Source reading').replaceAll('_', ' '))}</button>`).join('');
            const internalCodeEvidence = (line.handwrittenInternalCodes || []).map((entry) => [
                entry.candidate != null ? String(entry.candidate) : '',
                ...(entry.alternatives || []).map(String),
                entry.raw && entry.candidate == null ? `Reading: ${entry.raw}` : '',
            ].filter(Boolean).join(' / ')).filter(Boolean);
            const sellingPriceEvidence = (line.handwrittenSellingPrices || []).map((entry) => [
                entry.candidate != null ? String(entry.candidate) : '',
                ...(entry.alternatives || []).map(String),
                entry.raw && entry.candidate == null ? `Reading: ${entry.raw}` : '',
            ].filter(Boolean).join(' / ')).filter(Boolean);
            const internalCodeMatch = matching?.items?.find((item) => item.index === index)?.internal_code_match;
            const evidenceControls = ['grossUnitPrice', 'netUnitPrice', 'grossLineTotal', 'netLineTotal', 'discountPercentage']
                .filter((field) => line[field] != null).map((field) => `<label><small>${financialFieldLabels[field]}</small>
                    <input class="input num" type="number" step="any" min="0" data-financial-evidence="${field}"
                        aria-label="${lineLabel}: ${financialFieldLabels[field]}" value="${esc(line[field])}">
                    <small class="muted">Original: ${esc(String(line.originalValues[field] ?? '') || '—')}</small></label>`).join('');
            const financialLine = calculatedItemLines[index];
            const calculatedRate = calculateNetPurchaseUnitCost({
                verifyDiscount: line.verifyDiscount,
                quantity: line.quantity,
                grossUnitPrice: line.grossUnitPrice ?? line.unitPrice,
                netUnitPrice: line.netUnitPrice,
                discount: line.discount,
                discountPercentage: line.discountPercentage,
            });
            const discountDisplay = line.discountPercentage != null
                ? `${esc(String(line.discountPercentage))}%`
                : line.discount != null
                    ? esc(presentInvoiceMoney(line.discount, extracted?.currency) || String(line.discount))
                    : '—';
            const lineTotal = line.lineTotal ?? line.calculatedLineTotal ?? '';
            return `<tr class="${unmatched ? 'invoice-item-unmatched' : ''} ${line.needsReview ? 'invoice-item-review' : ''} ${edited ? 'invoice-manually-edited' : ''}" data-item-index="${index}" data-uncertain-code="${sourceReviewFields.has('code') && !line.manualFields.includes('code')}" data-unit-resolved="${unitResolved ? 'true' : 'false'}">
                <td>${visibleIndex + 1}</td>
                <td><span class="invoice-cell-value" data-display-value="invoice-item-code"></span>${sourceReviewNote('code', 'code')}<input class="input invoice-item-code" aria-label="${lineLabel}: original invoice product code" value="${esc(line.code || '')}" data-original-value="${esc(line.originalValues.code)}" maxlength="64"><input class="input invoice-item-barcode" aria-label="${lineLabel}: barcode" value="${esc(line.barcode || '')}" data-original-value="${esc(line.originalValues.barcode)}" maxlength="64" placeholder="Barcode"></td>
                <td><span class="invoice-cell-value" data-display-value="invoice-item-name"></span>${sourceReviewNote('description', 'description')}<input class="input invoice-item-name" aria-label="${lineLabel}: description" value="${esc(line.description || line.name || '')}" data-original-value="${esc(line.originalValues.name)}" maxlength="200"></td>
                <td class="num"><span class="invoice-cell-value" data-display-value="invoice-item-qty"></span>${sourceReviewNote('quantity', 'quantity')}<input class="input invoice-item-qty num" aria-label="${lineLabel}: quantity" inputmode="decimal" value="${line.quantity ?? ''}" data-original-value="${esc(line.originalValues.quantity)}"><small class="invoice-row-error hidden" data-validation="quantity">Enter a positive quantity.</small></td>
                <td><span class="invoice-cell-value" data-display-value="invoice-item-unit"></span>${sourceReviewNote('unit', 'unit')}<input class="input invoice-item-source-unit" aria-label="${lineLabel}: invoice unit" value="${esc(line.unit || '')}" maxlength="32" placeholder="Invoice unit"><select class="input invoice-item-unit" aria-label="${lineLabel}: POS purchase unit">${unitOptions}</select><small class="invoice-row-error hidden" data-validation="unit">${companyArnMode ? 'Enter invoice unit.' : 'Choose POS unit.'}</small></td>
                <td class="num"><span class="invoice-cell-value" data-money data-display-value="invoice-item-price"></span>${sourceReviewNote('price', 'price')}<input class="input invoice-item-price num" aria-label="${lineLabel}: gross unit price" inputmode="decimal" value="${line.unitPrice ?? ''}" data-original-value="${esc(line.originalValues.unitPrice)}">${evidenceControls ? `<details><summary>Printed price and discount</summary>${evidenceControls}</details>` : ''}<small class="invoice-row-error hidden" data-validation="price">Enter a valid price.</small></td>
                <td class="num"><span class="invoice-cell-value invoice-item-discount-primary">${discountDisplay}</span>${sourceReviewNote('discount', 'discount')}<input class="input invoice-item-discount-percent num" aria-label="${lineLabel}: discount percentage" type="number" step="0.01" min="0" max="100" value="${line.discountPercentage ?? line.calculatedDiscountPercentage ?? ''}" data-original-value="${esc(line.originalValues.discountPercentage)}" placeholder="Discount %"><input class="input invoice-item-discount num" aria-label="${lineLabel}: discount amount" inputmode="decimal" value="${line.discount ?? line.calculatedDiscountAmount ?? ''}" data-original-value="${esc(line.originalValues.discount)}" placeholder="Discount amount"><details class="invoice-row-extra"><summary>Tax</summary><input class="input invoice-item-tax num" aria-label="${lineLabel}: tax" inputmode="decimal" value="${line.tax ?? ''}" data-original-value="${esc(line.originalValues.tax)}"></details><small class="invoice-row-error hidden" data-validation="discount">Check discount.</small></td>
                <td class="num"><span class="invoice-item-net-unit-price">${calculatedRate.supported ? esc(displayRate(calculatedRate.unitCost)) : 'Unavailable'}</span></td>
                <td class="num"><span class="invoice-cell-value" data-money data-display-value="invoice-item-total"></span><input class="input invoice-item-total num" aria-label="${lineLabel}: calculated final line total" value="${lineTotal}" readonly></td>
                <td class="invoice-match-cell">
                    <span class="invoice-match-status ${matchStatusClass}">${unmatched ? 'Unmatched' : esc(matchMethodLabel)}</span>
                    <small class="invoice-row-financial-flag">Check amounts</small>
                    ${edited ? '<span class="badge badge-blue invoice-manual-badge">Manually corrected</span>' : ''}
                    ${companyArnMode ? `<div class="company-product"></div>
                        <button type="button" class="btn btn-sm" data-catalog="search">Select existing product</button>
                        <button type="button" class="btn btn-sm" data-catalog="create">Create in Item Master</button>` : ''}
                    ${createProductUrl ? `<button type="button" class="btn btn-sm" data-invoice-create-product="${index}">Create in Item Master</button>` : ''}
                    <select class="input invoice-item-match" aria-label="${lineLabel}: existing Item Master product" data-index="${index}">
                        <option value="">Unmatched — choose existing item</option>${options}
                    </select>
                    ${canManageMappings && line.matchSelectionIsManual && selectedId && supplierSelect.value
                        ? `<button type="button" class="btn btn-sm invoice-remember-match" data-index="${index}">Remember approved match</button>`
                        : ''}
                    <small class="invoice-row-error hidden" data-validation="product">${companyArnMode ? 'Choose company product.' : 'Choose Item Master product.'}</small>
                </td>
                <td class="invoice-action-cell">
                    <div class="invoice-row-actions">
                    <button type="button" class="btn btn-sm invoice-row-edit" aria-label="Edit ${lineLabel.toLowerCase()}" aria-expanded="false">Edit</button>
                    <button type="button" class="btn btn-sm invoice-action-menu-toggle" aria-label="More actions for ${lineLabel.toLowerCase()}" title="More actions" aria-haspopup="menu" aria-expanded="false" aria-controls="invoiceRowMenu${index}"><i class="fa-solid fa-ellipsis" aria-hidden="true"></i></button>
                    </div>
                    <div class="invoice-action-menu" id="invoiceRowMenu${index}" role="menu" aria-label="Actions for ${lineLabel.toLowerCase()}" hidden>
                        <button type="button" class="btn invoice-row-details" role="menuitem" aria-label="Details for ${lineLabel.toLowerCase()}" aria-controls="invoiceRowDetails${index}" aria-expanded="false"><i class="fa-regular fa-file-lines" aria-hidden="true"></i> View details</button>
                        <button type="button" class="btn invoice-row-delete" role="menuitem" aria-label="Delete ${lineLabel.toLowerCase()}"><i class="fa-regular fa-trash-can" aria-hidden="true"></i> Delete</button>
                    </div>
                </td>
            </tr>
            <tr class="invoice-detail-row" id="invoiceRowDetails${index}" hidden><td colspan="11">
                <div class="invoice-detail-content">
                    <div><strong>Item Master</strong><div class="invoice-catalog-product" data-display-value="invoice-item-match"></div>
                        ${selectedProduct ? `<div>Matched POS product ID: ${esc(String(selectedProduct.id))} · Code: ${esc(selectedProduct.code || 'Unavailable')}</div>` : ''}
                        ${selectedProduct ? `<div>Reference cost (Item Master policy): ${esc(String(selectedProduct.cost_price ?? 'Unavailable'))} · Unit: ${esc(selectedProduct.unit || 'Unavailable')} · not used as invoice transaction cost</div>
                            <div>Verified POS purchase rate: ${verifiedPurchaseRate == null
                                ? 'Unavailable' : esc(presentInvoiceMoney(verifiedPurchaseRate, extracted?.currency) || verifiedPurchaseRate)}</div>` : ''}
                        ${line.purchasePriceSource ? `<div>${esc(line.purchasePriceSource)}</div>` : ''}
                        ${historicalPriceWarning ? `<div class="muted">${esc(historicalPriceWarning)}</div>` : ''}
                        ${line.brand ? `<div>Brand: ${esc(line.brand)}</div>` : ''}</div>
                    <div><strong>Source</strong><div>${line.sourcePage ? `Page ${esc(line.sourcePage)}` : 'Page unavailable'} ${confidenceBadge(line.confidence, line.needsReview)}</div>
                        <div>Original invoice code: ${codeEvidenceUnreadable ? `Unreadable / uncertain${line.originalValues.code ? ` · captured extraction ${esc(line.originalValues.code)}` : ''}` : esc(line.originalValues.code || 'Unreadable / not printed')}</div>
                        <div>Barcode: ${esc(line.originalValues.barcode || 'None printed')}</div>
                        <div>Printed unit / package: ${esc([line.unit, line.packageSize].filter(Boolean).join(' / ') || 'Unavailable')}</div>
                        ${companyArnMode ? '<div class="company-detail"></div>'
                            : '<div>POS conversion: <span data-display-value="invoice-item-unit" data-full-option></span></div>'}
                        ${internalCodeEvidence.length ? `<div>Handwritten internal-code candidate(s) — unconfirmed: ${internalCodeEvidence.map(esc).join('; ')}</div>` : ''}
                        ${internalCodeMatch ? `<div class="invoice-source-verified">Verified Item Master identifier: ${esc(internalCodeMatch.code)} · ${esc(internalCodeMatch.name)}</div>` : ''}
                        ${sellingPriceEvidence.length ? `<div>Selling-price candidate(s) — informational only: ${sellingPriceEvidence.map(esc).join('; ')}</div>` : ''}
                    </div>
                    <div><strong>Original extracted values</strong>
                        <div>${Object.entries(line.originalValues).filter(([, value]) => value !== '' && value != null)
                            .map(([key, value]) => `${esc(financialFieldLabels[key] || key)}: ${esc(value)}`).join(' &middot; ')}</div>
                        ${secondaryEvidence ? `<div class="invoice-source-links">Source verification: ${secondaryEvidence}</div>` : ''}
                    </div>
                    <div><strong>Calculation provenance</strong>
                        <div>Gross line amount <span class="invoice-gross-amount"></span></div>
                        <div>Calculated net unit cost: <span class="invoice-item-net-unit-price-details">${calculatedRate.supported
                            ? esc(displayRate(calculatedRate.unitCost)) : 'Unavailable'}</span></div>
                        <div>Calculated final line total: <span class="invoice-item-line-total-calculated">${financialLine?.expectedNet != null
                            ? esc(presentInvoiceMoney(financialLine.expectedNet, extracted?.currency) || financialLine.expectedNet) : 'Unavailable'}</span></div>
                    </div>
                </div>
            </td></tr>`;
        }).join('');
        itemsBody.querySelectorAll('tr[data-item-index]').forEach(syncRowDisplay);
        catalog?.refresh();
        refreshBulkUnitChoices();
        stackTables?.(itemsBody.closest('.table-wrap'));
    };

    addInvoiceItemButton.addEventListener('click', () => {
        if (!extracted) return;
        const id = window.crypto?.randomUUID?.() || `manual-${Date.now()}-${Math.random().toString(36).slice(2)}`;
        extracted.items.push({
            evidenceId: id,
            reviewId: id,
            isManuallyAdded: true,
            name: '',
            description: '',
            code: '',
            barcode: '',
            quantity: null,
            unit: '',
            unitPrice: null,
            grossUnitPrice: null,
            discount: null,
            discountPercentage: null,
            tax: null,
            lineTotal: null,
            originalValues: {},
            manualFields: [],
        });
        renderItems(extracted.items);
        refreshInvoiceReconciliation();
        const index = extracted.items.length - 1;
        const row = itemsBody.querySelector(`tr[data-item-index="${index}"]`);
        row?.querySelector('.invoice-row-edit')?.click();
        row?.querySelector('.invoice-item-name')?.focus();
    });

    undoDeleteButton.addEventListener('click', () => {
        const id = deletedItemUndoStack.pop();
        if (!id) return;
        deletedItemIds.delete(id);
        renderItems(extracted.items);
        refreshInvoiceReconciliation();
    });

    const refreshBulkUnitChoices = () => {
        const unresolvedBySourceUnit = new Map();
        for (const row of itemsBody.querySelectorAll('tr[data-item-index]')) {
            if (row.dataset.unitResolved === 'true') continue;
            const index = Number(row.dataset.itemIndex);
            const line = extracted?.items[index];
            const productId = row.querySelector('.invoice-item-match')?.value;
            const sourceUnit = normalizeInvoiceUnit(line?.unit);
            if (!line || !productId || !sourceUnit) continue;
            const group = unresolvedBySourceUnit.get(sourceUnit) || { label: line.unit, rows: [] };
            group.rows.push(index);
            unresolvedBySourceUnit.set(sourceUnit, group);
        }
        const sourceValue = bulkUnitSource.value;
        bulkUnitSource.replaceChildren(...[...unresolvedBySourceUnit.entries()].map(([key, group]) => {
            const option = document.createElement('option');
            option.value = key;
            option.textContent = `${group.label} (${group.rows.length} unresolved)`;
            return option;
        }));
        bulkUnit.classList.toggle('hidden', unresolvedBySourceUnit.size === 0);
        if (!unresolvedBySourceUnit.size) {
            bulkUnitChoice.replaceChildren();
            return;
        }
        if (unresolvedBySourceUnit.has(sourceValue)) bulkUnitSource.value = sourceValue;
        const group = unresolvedBySourceUnit.get(bulkUnitSource.value);
        const perRowChoices = group.rows.map((index) => {
            const row = itemsBody.querySelector(`tr[data-item-index="${index}"]`);
            const productId = Number(row.querySelector('.invoice-item-match').value);
            const product = matching?.items?.find((item) => item.index === index)?.matches
                ?.find((item) => item.id === productId);
            if (!product) return [];
            const choices = [{ id: '', name: product.unit }, ...(product.units || [])];
            const counts = new Map();
            choices.forEach((unit) => {
                const normalized = normalizeInvoiceUnit(unit.name);
                if (normalized) counts.set(normalized, (counts.get(normalized) || 0) + 1);
            });
            return choices.filter((unit) => {
                const normalized = normalizeInvoiceUnit(unit.name);
                if (!normalized || counts.get(normalized) !== 1) return false;
                const line = extracted.items[index];
                return !line.packageSize || resolveInvoiceUnit(line, product) === String(unit.id || '');
            });
        });
        const candidates = perRowChoices.length
            ? perRowChoices[0].filter((unit) => perRowChoices.every((choices) =>
                choices.some((candidate) => normalizeInvoiceUnit(candidate.name) === normalizeInvoiceUnit(unit.name))))
            : [];
        bulkUnitChoice.replaceChildren(...candidates.map((unit) => {
            const option = document.createElement('option');
            option.value = normalizeInvoiceUnit(unit.name);
            option.textContent = unit.name;
            return option;
        }));
        bulkUnitApply.disabled = !candidates.length;
    };

    bulkUnitSource.addEventListener('change', refreshBulkUnitChoices);
    bulkUnitApply.addEventListener('click', () => {
        const group = [...itemsBody.querySelectorAll('tr[data-item-index]')].filter((row) => {
            const line = extracted?.items[Number(row.dataset.itemIndex)];
            return row.dataset.unitResolved !== 'true'
                && normalizeInvoiceUnit(line?.unit) === bulkUnitSource.value
                && row.querySelector('.invoice-item-match')?.value;
        });
        let applied = 0;
        for (const row of group) {
            const index = Number(row.dataset.itemIndex);
            const line = extracted.items[index];
            const productId = Number(row.querySelector('.invoice-item-match').value);
            const product = matching?.items?.find((item) => item.index === index)?.matches
                ?.find((item) => item.id === productId);
            if (!product) continue;
            const choices = [{ id: '', name: product.unit }, ...(product.units || [])]
                .filter((unit) => normalizeInvoiceUnit(unit.name) === bulkUnitChoice.value);
            if (choices.length !== 1) continue;
            const unit = choices[0];
            if (line.packageSize && resolveInvoiceUnit(line, product) !== String(unit.id || '')) continue;
            line.selectedUnitId = unit.id ? String(unit.id) : '';
            line.unitSelectionIsManual = true;
            line.unitResolved = true;
            row.dataset.unitResolved = 'true';
            row.querySelector('.invoice-item-unit').value = line.selectedUnitId;
            syncRowDisplay(row);
            applied++;
        }
        if (applied) refreshWarnings();
        refreshBulkUnitChoices();
    });

    const requestMatches = (invoice, supplierId, purchaseOrderId, signal) => {
        // Company products are resolved separately, using the signed-in native company session.
        if (companyArnMode) return { suppliers: [], items: [], purchase_orders: [] };
        const matchText = (value, length) => value && [...value].length <= length ? value : null;
        const items = (invoice.items || []).map((item) => {
            const candidates = (item.handwrittenInternalCodes || []).filter((candidate) => !candidate.sourceOnly);
            const primary = candidates.filter((candidate) => candidate.candidate != null);
            const reliable = primary.length === 1 && candidates.length === 1
                && !primary[0].associationUncertain && !(primary[0].alternatives || []).length;
            return {
                name: matchText(item.description || item.name, 200),
                code: matchText(item.code, 64),
                barcode: matchText(item.barcode, 64),
                brand: matchText(item.brand, 100),
                package_size: matchText(item.packageSize, 100),
                unit: matchText(item.unit, 32),
                internal_code_candidates: candidates.flatMap((candidate) => [
                    ...(candidate.candidate == null ? [] : [{
                        value: matchText(String(candidate.candidate), 64),
                        reliable: reliable && candidate === primary[0],
                    }]),
                    ...(candidate.alternatives || []).map((value) => ({ value: matchText(String(value), 64), reliable: false })),
                ]).filter((candidate) => candidate.value),
            };
        });
        return api(modal.dataset.matchUrl, {
            method: 'POST',
            signal,
            body: {
                supplier_name: matchText(invoice.supplierName?.trim(), 160),
                supplier_code: matchText(invoice.supplierCode?.trim(), 64),
                supplier_phone: matchText(invoice.supplierPhone?.trim(), 40),
                supplier_email: matchText(invoice.supplierEmail?.trim(), 160),
                supplier_id: supplierId || null,
                invoice_no: matchText(invoice.invoiceNumber?.trim(), 60),
                purchase_order_no: matchText(invoice.purchaseOrderNumber?.trim(), 60),
                purchase_order_id: purchaseOrderId || null,
                items,
            },
        });
    };

    const applyMatches = (response, supplierId, previousPurchaseOrderId) => {
        // A newly registered internal code can differ from the original supplier code.
        for (const row of response.items || []) {
            const line = extracted.items[row.index];
            if (!line?.matchSelectionIsManual || !line.registeredId || Number(line.selectedProductId) !== line.registeredId) continue;
            const previous = matching?.items?.find(item => item.index === row.index)
                ?.matches?.find(item => item.id === line.registeredId);
            if (previous && !row.matches.some(item => item.id === previous.id)) row.matches.push(previous);
        }
        matching = response;
        const supplierOptions = new Map([...supplierSelect.options]
            .filter((option) => option.value)
            .map((option) => [String(option.value), option.textContent]));
        matching.suppliers.forEach((supplier) => {
            supplierOptions.set(String(supplier.id), `${supplier.supplier_code ? `${supplier.supplier_code} · ` : ''}${supplier.name}`);
        });
        const selectedSupplierId = supplierSelectionIsManual
            ? supplierId
            : (matching.exact_supplier_id ? String(matching.exact_supplier_id) : '');
        supplierSelect.innerHTML = '<option value="">Unmatched — select manually</option>'
            + [...supplierOptions.entries()]
                .sort((left, right) => left[1].localeCompare(right[1]))
                .map(([id, name]) => `<option value="${esc(id)}">${esc(name)}</option>`).join('');
        supplierSelect.value = selectedSupplierId;
        duplicateInvoice = Boolean(response.duplicate_invoice);
        const poSelect = document.getElementById('invoicePoMatch');
        poSelect.innerHTML = '<option value="">No PO selected</option>'
            + matching.purchase_orders.map((order) => `<option value="${order.id}" ${String(order.id) === String(previousPurchaseOrderId) ? 'selected' : ''}>${esc(order.po_no)}</option>`).join('');
        const editing = itemsBody.querySelector('tr.is-editing')?.dataset.itemIndex;
        renderItems(extracted.items || []);
        if (editing != null) itemsBody.querySelector(`[data-item-index="${editing}"] .invoice-row-edit`)?.click();
        if (invoiceReconciliation.classList.contains('hidden')) refreshWarnings();
        else refreshInvoiceReconciliation();
        return matching;
    };

    const fetchMatches = async (signal) => {
        const version = ++matchRequestVersion;
        const source = extracted;
        const supplierId = supplierSelectionIsManual ? supplierSelect.value : '';
        const purchaseOrderId = document.getElementById('invoicePoMatch').value;
        const requestItems = (source.items || []).map((line, index) => ({ line, index }))
            .filter(({ line, index }) => !isItemDeleted(line, index)
                && Boolean(String(line.code || '').trim() || String(line.description || line.name || '').trim()));
        const response = await requestMatches({
            ...invoiceSnapshot(), items: requestItems.map(({ line }) => line),
        }, supplierId, purchaseOrderId, signal);
        response.items = (response.items || []).map((item) => ({
            ...item,
            index: requestItems[item.index]?.index ?? item.index,
        }));
        signal?.throwIfAborted();
        if (version !== matchRequestVersion || extracted !== source || (scanInProgress && !signal)) return;
        return applyMatches(response, supplierId, purchaseOrderId);
    };

    itemsBody.addEventListener('click', async (event) => {
        const link = event.target.closest('button[data-invoice-create-product]');
        if (!link || !extracted) return;
        event.preventDefault();
        const rowIndex = Number(link.dataset.invoiceCreateProduct);
        const line = extracted.items[rowIndex];
        if (!line || line.selectedProductId || link.dataset.pending) return;
        link.dataset.pending = 'true';
        const invoice = invoiceSnapshot();
        const payload = {
            version: 2,
            registrationRow: rowIndex,
            createdAt: Date.now(),
            fileName: selectedFile?.name || fileName.textContent,
            supplierId: supplierSelect.value ? Number(supplierSelect.value) : null,
            supplierSelectionIsManual,
            purchaseOrderId: document.getElementById('invoicePoMatch').value ? Number(document.getElementById('invoicePoMatch').value) : null,
            duplicateInvoice,
            discountScope: invoiceDiscountScope.value,
            taxTreatment: invoiceTaxTreatment.value,
            originalHeaderValues,
            editedHeaderFields: [...editedHeaderFields],
            recoveryProvenance: [...targetedReadings.values()].filter(({ reading }) => reading.usedForRecovery)
                .map(({ target, reading }) => ({ field: target.field, sourcePage: reading.source_page || target.page, status: reading.status })),
            invoice,
            customerReference: document.getElementById('invoiceCustomerReference').textContent,
            deletedRows: [...deletedItemUndoStack],
            extraction: JSON.parse(JSON.stringify(extracted)),
            matching: JSON.parse(JSON.stringify(matching)),
            items: [],
        };
        try {
            const { token } = await api(modal.dataset.registrationUrl, {
                method: 'POST',
                body: { row: rowIndex, name: line.description || line.name, unit: line.unit,
                    cost: line.unitPrice || null, barcode: line.barcode || null },
            });
            payload.transferToken = token;
            await saveHandoffFile(token, selectedFile);
            sessionStorage.setItem(storageKey, JSON.stringify(payload));
            const url = new URL(productCreateUrl, window.location.origin);
            url.searchParams.set('invoice_handoff_token', token);
            window.location.assign(url);
        } catch (error) {
            delete link.dataset.pending;
            toast(`Could not preserve the invoice review before opening Item Master: ${error.message}`, 'err');
        }
    });

    window.addEventListener('storage', (event) => {
        if (event.key !== 'pos.invoiceScan.createdProduct' || !extracted) return;
        fetchMatches().catch((error) => toast(error.message, 'err'));
    });

    const captureReviewForRetry = () => ({
        headerValues: Object.fromEntries(fieldIds.map((id) => [id, document.getElementById(id).value])),
        editedHeaderFields: [...editedHeaderFields],
        items: structuredClone(extracted?.items || []),
        sourceReview: structuredClone(extracted?.sourceReview || []),
        financialWarnings: [...(extracted?.financialWarnings || [])],
        warnings: [...(extracted?.warnings || [])],
        unsupported: [...(extracted?.unsupported || [])],
        supplierId: supplierSelect.value,
        supplierSelectionIsManual,
        purchaseOrderId: document.getElementById('invoicePoMatch').value,
        discountScope: invoiceDiscountScope.value,
        taxTreatment: invoiceTaxTreatment.value,
    });

    const preserveReviewOnSuccess = (candidate, previous, candidateMatches) => {
        const previousItems = new Map(previous.items.map((line) => [line.evidenceId, line]));
        candidate.items.forEach((line, index) => {
            const old = previousItems.get(line.evidenceId);
            if (!old) return;
            for (const field of old.manualFields || []) {
                if (Object.hasOwn(old, field)) line[field] = old[field];
            }
            line.manualFields = [...(old.manualFields || [])];
            line.originalValues = { ...(old.originalValues || {}) };
            line.confirmedSourceValues = old.confirmedSourceValues;
            line.unitSelectionIsManual = Boolean(old.unitSelectionIsManual);
            line.selectedUnitId = old.selectedUnitId || '';
            if (old.matchSelectionIsManual && old.selectedProductId) {
                const match = candidateMatches?.items?.find((item) => item.index === index);
                const oldProduct = old.product || null;
                if (oldProduct && match) {
                    if (!match.matches.some((product) => product.id === oldProduct.id)) match.matches.push(oldProduct);
                    line.matchSelectionIsManual = true;
                    line.selectedProductId = String(old.selectedProductId);
                    line.product = oldProduct;
                    line.selectedPoItemId = old.selectedPoItemId || '';
                }
            }
        });
        const sourceKey = (entry) => JSON.stringify([
            entry.kind, entry.field, entry.source_page, entry.row, entry.raw, entry.candidate,
        ]);
        const sourceEntries = new Map((candidate.sourceReview || []).map((entry) => [sourceKey(entry), entry]));
        for (const entry of previous.sourceReview) {
            const current = sourceEntries.get(sourceKey(entry));
            if (current) current.checked = Boolean(entry.checked);
            else {
                const copy = structuredClone(entry);
                candidate.sourceReview.push(copy);
                sourceEntries.set(sourceKey(copy), copy);
            }
        }
        candidate.financialWarnings = [...new Set([...(candidate.financialWarnings || []), ...previous.financialWarnings])];
        candidate.warnings = [...new Set([...(candidate.warnings || []), ...previous.warnings])];
        candidate.unsupported = [...new Set([...(candidate.unsupported || []), ...previous.unsupported])];
    };

    const restoreManualHeaderEdits = (candidate, previous) => {
        const bindings = {
            invoiceSupplierName: ['supplierName'], invoiceSupplierCode: ['supplierCode'],
            invoiceSupplierPhone: ['supplierPhone'], invoiceSupplierEmail: ['supplierEmail'],
            invoiceSupplierAddress: ['supplierAddress'], invoiceSupplierVatNumber: ['supplierVatNumber'],
            invoicePaymentTerms: ['paymentTerms'], invoiceNumber: ['invoiceNumber'],
            invoiceDate: ['invoiceDate'], invoiceDueDate: ['dueDate'],
            invoiceReferenceNumber: ['referenceNumber'], invoiceDeliveryNoteNumber: ['deliveryNoteNumber'],
            invoicePoNumber: ['purchaseOrderNumber'], invoiceCurrency: ['currency'],
            invoiceSubtotal: ['totals', 'subtotal'], invoiceDiscount: ['totals', 'discount'],
            invoiceTax: ['totals', 'tax'], invoiceCharges: ['totals', 'additionalCharges'],
            invoiceGrandTotal: ['totals', 'grandTotal'], invoiceAmountPaid: ['totals', 'amountPaid'],
            invoiceBalance: ['totals', 'outstandingBalance'],
            invoiceLineDiscountSummary: ['totals', 'lineDiscountSummary'], invoiceRounding: ['totals', 'rounding'],
        };
        for (const id of previous.editedHeaderFields) {
            const value = previous.headerValues[id] ?? '';
            document.getElementById(id).value = value;
            editedHeaderFields.add(id);
            const [root, child] = bindings[id] || [];
            if (root && !child) candidate[root] = value;
            showConfidence(id, headerConfidence[id]);
        }
        invoiceDiscountScope.value = previous.discountScope;
        invoiceTaxTreatment.value = previous.taxTreatment;
    };

    const replaySavedInvoice = async (signal) => {
        const archiveHash = modal.dataset.replayDocumentHash || '';
        const selectedHash = selectedFile ? await pixels.hash() : '';
        if (archiveHash && selectedFile && selectedHash !== archiveHash) {
            throw new Error('The archived response belongs to a different invoice. Clear the selected file before replaying the archived invoice.');
        }
        const documentHash = archiveHash || selectedHash;
        if (!documentHash) throw new Error('Select the original invoice file before replaying its saved response.');
        const body = new FormData();
        body.append('document_hash', documentHash);
        const response = await fetch(modal.dataset.replayUrl, {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
            body,
            signal,
        });
        const data = await response.json().catch(() => null);
        signal.throwIfAborted();
        if (!response.ok || !data?.invoice) {
            throw new Error(data?.message || `Offline response replay failed (HTTP ${response.status}).`);
        }
        finalTestAttempted = true;
        updateVisionChoice();
        const result = normalizeForReview(data);
        result.extractionMethod = 'OpenAI response replay (offline)';
        result.pageCount = result.diagnostics?.pages || 1;
        return result;
    };

    const scanInvoice = async ({ requireVision = false, forceVisionRequest = false, replaySaved = false } = {}) => {
        const manualEntry = !replaySaved && selectedExtractionMode() === 'manual';
        if ((!selectedFile && !(replaySaved && serverReplayAvailable()) && !manualEntry) || scanInProgress) return;
        const aiSelected = selectedExtractionMode() === 'ai';
        const preserveReview = Boolean(extracted && ((aiSelected && extracted.diagnostics)
            || requireVision || replaySaved || (aiSelected && allowVision?.checked)));
        const preserveExistingAiReview = Boolean(aiSelected && extracted?.diagnostics);
        const previousReview = preserveReview ? captureReviewForRetry() : null;
        if (!preserveReview) extracted = null;
        scanInProgress = true;
        scanAuthorized = aiSelected && Boolean(allowVision?.checked);
        scanStartedAt = Date.now();
        progressElapsed.textContent = 'Elapsed 0:00';
        elapsedTimer = window.setInterval(updateElapsedIndicator, 1000);
        updateElapsedIndicator();
        scanController = new AbortController();
        const { signal } = scanController;
        cancelScan.disabled = false;
        scanError.textContent = '';
        reviewVisionError.textContent = '';
        reviewVisionError.classList.add('hidden');
        setStage('scanning');
        if (selectedFile) pixels.begin();
        focusInitial();
        try {
            setProgress('Preparing document');
            const candidate = replaySaved
                ? await replaySavedInvoice(signal)
                : manualEntry
                    ? createManualInvoiceReview(modal.dataset.baseCurrency)
                    : await extractInvoice(selectedFile, signal, requireVision, preserveExistingAiReview, forceVisionRequest);
            signal.throwIfAborted();
            if (candidate.diagnostics && allowVision) allowVision.checked = false;
            let candidateMatches;
            if (preserveReview) {
                setProgress('Matching supplier and products against the POS');
                candidateMatches = await requestMatches(candidate, previousReview.supplierId,
                    previousReview.purchaseOrderId, signal);
                signal.throwIfAborted();
                duplicateInvoice = Boolean(candidateMatches.duplicate_invoice);
                duplicateCheckPending = false;
                duplicateCheckFailed = false;
            }
            candidate.originalRows ??= structuredClone(candidate.items);
            if (previousReview) preserveReviewOnSuccess(candidate, previousReview, candidateMatches);
            if (!previousReview) {
                paymentMethodInput.value = paymentPaidInput.value = paymentReferenceInput.value = '';
                deletedItemIds.clear();
                deletedItemUndoStack.length = 0;
            }
            extracted = candidate;
            scanWarnings = [...extracted.warnings];
            editedHeaderFields = new Set();
            headerConfidence = {};
            displayExtraction();
            document.getElementById('invoiceSupplierName').value = extracted.supplierName || '';
            document.getElementById('invoiceSupplierCode').value = extracted.supplierCode || '';
            document.getElementById('invoiceSupplierPhone').value = extracted.supplierPhone || '';
            document.getElementById('invoiceSupplierEmail').value = extracted.supplierEmail || '';
            document.getElementById('invoiceSupplierAddress').value = extracted.supplierAddress || '';
            document.getElementById('invoiceSupplierVatNumber').value = extracted.supplierVatNumber || '';
            document.getElementById('invoicePaymentTerms').value = extracted.paymentTerms || '';
            const customerReference = [
                extracted.customerName && `Name: ${extracted.customerName}`,
                extracted.customerCode && `Code: ${extracted.customerCode}`,
                extracted.customerAddress && `Address: ${extracted.customerAddress}`,
                extracted.customerPhone && `Phone: ${extracted.customerPhone}`,
                extracted.customerEmail && `Email: ${extracted.customerEmail}`,
            ].filter(Boolean);
            const customerConfidence = extracted.confidence.customer;
            if (customerConfidence !== null && customerConfidence !== undefined) {
                customerReference.push(`${customerConfidence}% OCR confidence${customerConfidence < OCR_REVIEW_THRESHOLD ? ' — verify' : ''}`);
            }
            document.getElementById('invoiceCustomerReference').textContent =
                customerReference.join(' · ') || 'No customer details identified.';
            document.getElementById('invoiceNumber').value = extracted.invoiceNumber || '';
            document.getElementById('invoiceDate').value = extracted.invoiceDate || '';
            document.getElementById('invoiceDueDate').value = extracted.dueDate || '';
            document.getElementById('invoiceReferenceNumber').value = extracted.referenceNumber || '';
            document.getElementById('invoiceDeliveryNoteNumber').value = extracted.deliveryNoteNumber || '';
            document.getElementById('invoicePoNumber').value = extracted.purchaseOrderNumber || '';
            document.getElementById('invoiceCurrency').value = extracted.currency || '';
            showConfidence('invoiceSupplierName', extracted.confidence.supplier);
            showConfidence('invoiceSupplierCode', extracted.confidence.supplierCode);
            showConfidence('invoiceSupplierAddress', extracted.confidence.supplierAddress);
            showConfidence('invoiceSupplierVatNumber', extracted.confidence.supplierVatNumber);
            showConfidence('invoicePaymentTerms', extracted.confidence.paymentTerms);
            showConfidence('invoiceNumber', extracted.confidence.invoiceNumber);
            showConfidence('invoiceDate', extracted.confidence.invoiceDate);
            showConfidence('invoiceDueDate', extracted.confidence.dueDate);
            showConfidence('invoiceReferenceNumber', extracted.confidence.referenceNumber);
            showConfidence('invoicePoNumber', extracted.confidence.purchaseOrderNumber);
            showConfidence('invoiceDeliveryNoteNumber', extracted.confidence.deliveryNoteNumber);
            showConfidence('invoiceGrandTotal', extracted.confidence.grandTotal);
            setAmount('invoiceSubtotal', extracted.totals.subtotal);
            setAmount('invoiceDiscount', extracted.totals.discount);
            setAmount('invoiceLineDiscountSummary', extracted.totals.lineDiscountSummary
                ?? (extracted.totals.discountScope === 'unresolved' && extracted.totals.discount == null
                    && extracted.items.some(item => Number(item.discountPercentage) > 0)
                    ? extracted.totals.reportedOverallDiscount : null));
            setAmount('invoiceTax', extracted.totals.tax);
            setAmount('invoiceCharges', extracted.totals.additionalCharges);
            setAmount('invoiceRounding', extracted.totals.rounding);
            setAmount('invoiceGrandTotal', extracted.totals.grandTotal);
            setAmount('invoiceAmountPaid', extracted.totals.amountPaid);
            setAmount('invoiceBalance', extracted.totals.outstandingBalance);
            captureHeaderValues();
            if (previousReview) restoreManualHeaderEdits(extracted, previousReview);
            setProgress(companyArnMode ? 'Checking company Item Master' : 'Matching supplier and products against the POS');
            if (candidateMatches) {
                supplierSelectionIsManual = previousReview?.supplierSelectionIsManual || false;
                applyMatches(candidateMatches, previousReview?.supplierId || '', previousReview?.purchaseOrderId || '');
            }
            else await fetchMatches(signal);
            signal.throwIfAborted();
            setProgress('Reconciling financial totals');
            if (!previousReview) inferDiscountScope();
            invoiceReconciliation.classList.remove('hidden');
            refreshInvoiceReconciliation();
            if (extracted.supplierCode && matching?.supplier_code_match_available === false) {
                scanWarnings.push('The current POS supplier table has no supplier-code field. Supplier matching used the name only; verify the supplier manually.');
            }
            if (!candidateMatches) await checkDuplicateInvoice(signal);
            signal.throwIfAborted();
            setStage('review');
            refreshWarnings();
        } catch (error) {
            if (preserveReview) {
                if (!signal.aborted) {
                    if (allowVision) allowVision.checked = false;
                    updateVisionChoice();
                    renderVisionFailure(reviewVisionError, error, true);
                    reviewVisionError.classList.remove('hidden');
                }
                setStage('review');
                refreshWarnings();
                return;
            }
            if (signal.aborted) {
                setStage('upload');
                return;
            }
            if (allowVision) allowVision.checked = false;
            updateVisionChoice();
            const detail = describeVisionFailure(error);
            toast(detail, 'err');
            renderVisionFailure(scanError, error);
            setStage('error');
        } finally {
            window.clearInterval(elapsedTimer);
            elapsedTimer = null;
            scanStartedAt = null;
            scanInProgress = false;
            scanAuthorized = false;
            scanController = null;
            setStage(modal.dataset.stage);
            window.requestAnimationFrame(focusInitial);
        }
    };

    const saveOfflineReview = async () => {
        if (!singleRequestMode || !selectedFile || !extracted?.diagnostics?.replay_archive_id
            || !saveOfflineReviewButton || saveOfflineReviewButton.disabled) return;
        const sourceFile = selectedFile;
        saveOfflineReviewButton.disabled = true;
        try {
            const documentHash = await pixels.hash();
            if (selectedFile !== sourceFile || !documentHash) {
                throw new Error('The selected invoice changed. Select it again before saving this review.');
            }
            const counts = (requiredCount.textContent.match(/\d+/g) || []).map(Number);
            const financialValues = Object.fromEntries([
                ['printed_subtotal', 'invoiceSubtotal'],
                ['reported_discount', 'invoiceDiscount'],
                ['line_discount', 'invoiceLineDiscountSummary'],
                ['tax', 'invoiceTax'],
                ['additional_charges', 'invoiceCharges'],
                ['rounding', 'invoiceRounding'],
                ['printed_grand_total', 'invoiceGrandTotal'],
                ['amount_paid', 'invoiceAmountPaid'],
                ['outstanding_balance', 'invoiceBalance'],
            ].map(([key, id]) => [key, document.getElementById(id)?.value ?? '']));
            const body = new FormData();
            body.append('document_hash', documentHash);
            body.append('review[selected_image_sha256]', extracted.diagnostics.selected_image_sha256 || '');
            body.append('review[reconciliation_status]', invoiceReconciliation.dataset.status || 'unknown');
            for (const [key, value] of Object.entries(financialValues)) {
                body.append(`review[financial_values][${key}]`, value);
            }
            body.append('review[actionable_tasks]', String(counts[0] || 0));
            body.append('review[unresolved_items]', String(counts[1] || 0));
            body.append('review[blocking_checks]', String(counts[2] || 0));
            body.append('review[transfer_ready]', String(!continueButton.disabled));
            body.append('review[extraction_method]', extracted.extractionMethod || 'OpenAI Vision');
            const response = await fetch(`${modal.dataset.replayUrl}/review`, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                body,
            });
            const result = await response.json().catch(() => null);
            if (!response.ok || result?.saved !== true) {
                throw new Error(result?.message || `Private review snapshot failed (HTTP ${response.status}).`);
            }
            saveOfflineReviewButton.textContent = 'Save another private snapshot';
            toast('Private review snapshot saved for offline replay.', 'ok');
        } catch (error) {
            toast(error.message || 'Private review snapshot could not be saved.', 'err');
        } finally {
            saveOfflineReviewButton.disabled = false;
        }
    };

    scanButton.addEventListener('click', () => scanInvoice({
        requireVision: selectedExtractionMode() === 'ai',
    }));
    replaySavedButton?.addEventListener('click', () => scanInvoice({ replaySaved: true }));
    saveOfflineReviewButton?.addEventListener('click', saveOfflineReview);
    bindInvoiceVisionConsent({
        trigger: retryVision,
        dialog: reviewConsent,
        checkbox: document.getElementById('invoiceReviewAllowVision'),
        confirm: document.getElementById('invoiceReviewConsentScan'),
        cancel: document.getElementById('invoiceReviewConsentCancel'),
        onConfirm: () => {
            if (!allowVision || !selectedFile) return;
            allowVision.checked = true;
            document.querySelector('input[name="invoiceExtractionMethod"][value="ai"]').checked = true;
            scanInvoice({ requireVision: true, forceVisionRequest: true });
        },
    });
    cancelScan.addEventListener('click', () => {
        cancelScan.disabled = true;
        scanController?.abort();
        setProgress('Cancelling scan');
    });
    retryButton.textContent = 'Scan locally';
    retryButton.addEventListener('click', () => {
        if (allowVision) allowVision.checked = false;
        document.querySelector('input[name="invoiceExtractionMethod"][value="ocr"]').checked = true;
        updateVisionChoice();
        scanInvoice();
    });
    backButton.addEventListener('click', () => {
        setStage('upload');
        window.requestAnimationFrame(focusInitial);
    });

    document.getElementById('invoiceSupplierName').addEventListener('change', () => fetchMatches().catch((error) => toast(error.message, 'err')));
    document.getElementById('invoiceSupplierCode').addEventListener('change', () => fetchMatches().catch((error) => toast(error.message, 'err')));
    document.getElementById('invoiceDate').addEventListener('input', refreshWarnings);
    document.getElementById('invoiceDueDate').addEventListener('input', refreshWarnings);
    document.getElementById('invoiceNumber').addEventListener('change', () => {
        if (extracted) checkDuplicateInvoice();
    });
    supplierSelect.addEventListener('change', () => {
        supplierSelectionIsManual = Boolean(supplierSelect.value);
        checkDuplicateInvoice();
        fetchMatches().catch((error) => toast(error.message, 'err'));
    });
    document.getElementById('invoicePoNumber').addEventListener('change', () => fetchMatches().catch((error) => toast(error.message, 'err')));
    document.getElementById('invoicePoNumber').addEventListener('input', refreshDisclosureSummaries);
    document.getElementById('invoicePoMatch').addEventListener('change', () => fetchMatches().catch((error) => toast(error.message, 'err')));
    const amendmentHeaderFields = new Set([
        'invoiceSubtotal', 'invoiceDiscount', 'invoiceTax', 'invoiceCharges',
        'invoiceGrandTotal', 'invoiceLineDiscountSummary', 'invoiceRounding',
    ]);
    [
        'invoiceSubtotal', 'invoiceDiscount', 'invoiceTax', 'invoiceCharges',
        'invoiceGrandTotal', 'invoiceAmountPaid', 'invoiceBalance', 'invoiceCurrency', 'invoiceLineDiscountSummary', 'invoiceRounding',
    ].forEach((id) => document.getElementById(id).addEventListener('input', () => {
        if (amendmentHeaderFields.has(id)) invalidateAmendmentReview();
        refreshInvoiceReconciliation();
    }));
    invoiceDiscountScope.addEventListener('change', () => {
        invalidateAmendmentReview();
        refreshInvoiceReconciliation();
    });
    invoiceTaxTreatment.addEventListener('change', () => {
        invalidateAmendmentReview();
        refreshInvoiceReconciliation();
    });
    fieldIds.forEach((id) => document.getElementById(id).addEventListener('input', () => {
        const edited = document.getElementById(id).value !== String(originalHeaderValues[id] ?? '');
        if (edited) editedHeaderFields.add(id);
        else editedHeaderFields.delete(id);
        document.getElementById(id).classList.toggle('invoice-manually-edited', edited);
        showConfidence(id, headerConfidence[id]);
    }));
    itemsBody.addEventListener('input', (event) => {
        const row = event.target.closest('tr[data-item-index]');
        if (!row) return;
        const line = extracted.items[Number(row.dataset.itemIndex)];
        const fieldMap = {
            'invoice-item-code': 'code',
            'invoice-item-barcode': 'barcode',
            'invoice-item-name': 'name',
            'invoice-item-qty': 'quantity',
            'invoice-item-source-unit': 'unit',
            'invoice-item-price': 'unitPrice',
            'invoice-item-discount': 'discount',
            'invoice-item-discount-percent': 'discountPercentage',
            'invoice-item-tax': 'tax',
        };
        let changedField = null;
        let changedDiscountField = '';
        for (const [className, field] of Object.entries(fieldMap)) {
            if (!event.target.classList.contains(className)) continue;
            if (['quantity', 'unitPrice', 'discount', 'discountPercentage', 'tax'].includes(field)) {
                line[field] = event.target.value === '' ? null : Number(event.target.value);
            } else {
                line[field] = event.target.value;
            }
            if (field === 'name') {
                line.description = event.target.value;
                line.name = event.target.value;
            }
            if (field === 'unit') line.normalizedUnit = normalizeInvoiceUnit(event.target.value) || null;
            if (field === 'discount') changedDiscountField = 'amount';
            if (field === 'discountPercentage') changedDiscountField = 'percentage';
            changedField = field;
            break;
        }
        if (changedField) {
            invalidateAmendmentReview();
            if (['code', 'barcode', 'name', 'unit'].includes(changedField)) {
                catalog?.invalidate(line);
                // A previous response cannot authorize transfer while a new identity is being entered.
                matchRequestVersion++;
                line.matchSelectionIsManual = line.unitSelectionIsManual = false;
                const index = Number(row.dataset.itemIndex);
                if (matching) matching.items = matching.items.filter(match => match.index !== index);
                row.querySelector('.invoice-item-match').replaceChildren(new Option('Refresh Item Master matches', ''));
                row.dataset.unitResolved = 'false';
            }
            if (['quantity', 'unitPrice', 'discount', 'discountPercentage'].includes(changedField)) {
                recalculateEditedLine(line, row, changedDiscountField);
            }
            const original = String(line.originalValues?.[changedField] ?? '');
            const manualFields = new Set(line.manualFields || []);
            if (event.target.value === original) manualFields.delete(changedField);
            else manualFields.add(changedField);
            if (changedField === 'name' && event.target.value === String(line.originalValues?.name ?? '')) {
                manualFields.delete('description');
            } else if (changedField === 'name') {
                manualFields.add('description');
            }
            line.manualFields = [...manualFields];
            row.classList.toggle('invoice-manually-edited', line.manualFields.length > 0);
            const cell = row.querySelector('.invoice-match-cell');
            let badge = cell.querySelector('.invoice-manual-badge');
            if (line.manualFields.length && !badge) {
                badge = document.createElement('span');
                badge.className = 'badge badge-blue invoice-manual-badge';
                badge.textContent = 'Manually corrected';
                cell.insertBefore(badge, cell.querySelector('.invoice-item-match'));
            } else if (!line.manualFields.length && badge) {
                badge.remove();
            }
        }
        refreshInvoiceReconciliation();
    });
    itemsBody.addEventListener('change', (event) => {
        const financialField = event.target.dataset.financialEvidence;
        if (financialField) {
            const row = event.target.closest('tr[data-item-index]');
            const item = extracted.items[Number(row.dataset.itemIndex)];
            if (event.target.value === '' || !event.target.reportValidity() || !Number.isFinite(event.target.valueAsNumber)) {
                event.target.value = item[financialField];
                return;
            }
            setLineFinancialValue(item, financialField, event.target.valueAsNumber);
            invalidateAmendmentReview();
            row.querySelector('.invoice-item-price').value = item.unitPrice ?? '';
            row.querySelector('.invoice-item-total').value = item.lineTotal ?? '';
            refreshInvoiceReconciliation();
            return;
        }
        if (event.target.classList.contains('invoice-item-unit')) {
            const line = extracted.items[Number(event.target.closest('tr').dataset.itemIndex)];
            if (event.target.value === '__unresolved__') {
                line.unitSelectionIsManual = false;
                line.unitResolved = false;
                event.target.closest('tr').dataset.unitResolved = 'false';
                refreshWarnings();
                return;
            }
            invalidateAmendmentReview();
            line.selectedUnitId = event.target.value;
            line.unitSelectionIsManual = true;
            line.unitResolved = true;
            event.target.closest('tr').dataset.unitResolved = 'true';
            refreshWarnings();
            return;
        }
        if (['invoice-item-code', 'invoice-item-barcode', 'invoice-item-name', 'invoice-item-source-unit']
            .some((name) => event.target.classList.contains(name))) {
            const line = extracted.items[Number(event.target.closest('tr').dataset.itemIndex)];
            invalidateAmendmentReview();
            line.matchSelectionIsManual = false;
            line.unitSelectionIsManual = false;
            fetchMatches().catch((error) => toast(error.message, 'err'));
            return;
        }
        if (!event.target.classList.contains('invoice-item-match')) return;
        const index = Number(event.target.dataset.index);
        const result = matching?.items?.find((item) => item.index === index);
        const product = result?.matches?.find((item) => item.id === Number(event.target.value));
        if (!product) {
            event.target.closest('tr').dataset.unitResolved = 'false';
            refreshWarnings();
            return;
        }
        const line = extracted.items[index];
        invalidateAmendmentReview();
        line.selectedProductId = String(product.id);
        line.matchSelectionIsManual = true;
        line.unitSelectionIsManual = false;
        line.selectedUnitId = '';
        line.selectedPoItemId = product.po_item?.id || '';
        line.product = product;
        renderItems(extracted.items);
        refreshInvoiceReconciliation();
    });

    paymentMethodInput.addEventListener('change', () => {
        if (paymentPaidInput.readOnly && paymentMethodInput.value !== 'credit') paymentPaidInput.value = '';
        refreshWarnings();
    });
    paymentPaidInput.addEventListener('input', refreshWarnings);

    const invoiceSnapshot = () => ({
        supplierName: document.getElementById('invoiceSupplierName').value,
        supplierCode: document.getElementById('invoiceSupplierCode').value,
        supplierPhone: document.getElementById('invoiceSupplierPhone').value,
        supplierEmail: document.getElementById('invoiceSupplierEmail').value,
        supplierAddress: document.getElementById('invoiceSupplierAddress').value,
        supplierVatNumber: document.getElementById('invoiceSupplierVatNumber').value,
        paymentTerms: document.getElementById('invoicePaymentTerms').value,
        manualPayment: { method: paymentMethodInput.value, reference: paymentReferenceInput.value.trim(), ...manualPaymentBalance() },
        creditDays: extracted?.creditDays ?? null,
        requiresPaymentVerification: true,
        invoiceNumber: document.getElementById('invoiceNumber').value.trim(),
        invoiceDate: document.getElementById('invoiceDate').value,
        dueDate: document.getElementById('invoiceDueDate').value,
        referenceNumber: document.getElementById('invoiceReferenceNumber').value.trim(),
        deliveryNoteNumber: document.getElementById('invoiceDeliveryNoteNumber').value.trim(),
        purchaseOrderNumber: document.getElementById('invoicePoNumber').value.trim(),
        currency: document.getElementById('invoiceCurrency').value.trim(),
        totals: {
            subtotal: document.getElementById('invoiceSubtotal').value,
            discount: document.getElementById('invoiceDiscount').value,
            tax: document.getElementById('invoiceTax').value,
            additionalCharges: document.getElementById('invoiceCharges').value,
            lineDiscountSummary: document.getElementById('invoiceLineDiscountSummary').value,
            rounding: document.getElementById('invoiceRounding').value,
            grandTotal: document.getElementById('invoiceGrandTotal').value,
            amountPaid: manualPaymentBalance().paid,
            outstandingBalance: manualPaymentBalance().outstanding,
        },
    });

    continueButton.addEventListener('click', async () => {
        if (extracted) refreshInvoiceReconciliation();
        if (!extracted || continueButton.disabled || pendingSourceReview(extracted, sourceReviewContext())) return;
        const poId = document.getElementById('invoicePoMatch').value;
        const items = [...itemsBody.querySelectorAll('tr[data-item-index]')].map((row) => {
            const index = Number(row.dataset.itemIndex);
            const result = matching?.items?.find((item) => item.index === index);
            const productId = row.querySelector('.invoice-item-match').value;
            const product = result?.matches?.find((item) => item.id === Number(productId)) || null;
            const unitSelect = row.querySelector('.invoice-item-unit');
            const unitId = unitSelect.value === '__unresolved__' ? '' : unitSelect.value;
            const line = extracted.items[index];
            const quantity = Number(row.querySelector('.invoice-item-qty').value);
            const price = row.querySelector('.invoice-item-price').value.trim();
            const grossUnitPrice = price === '' ? NaN : Number(price);
            const discount = row.querySelector('.invoice-item-discount').value;
            const printedLineTotal = row.querySelector('.invoice-item-total').value;
            const hasLineDiscount = Number(line.discount) > 0 || Number(line.discountPercentage) > 0;
            const netCost = calculateNetPurchaseUnitCost({
                quantity,
                grossUnitPrice,
                netUnitPrice: line.netUnitPrice,
                discount,
                discountPercentage: line.discountPercentage,
                lineTotal: printedLineTotal || undefined,
            });
            const discountIncludedInUnitPrice = hasLineDiscount && netCost.supported;
            return {
                product,
                productId: product ? Number(product.id) : null,
                quantity,
                unit: line.unit || product?.unit || '',
                unitName: unitSelect.selectedOptions[0]?.dataset.unitName || product?.unit || '',
                unitResolved: row.dataset.unitResolved === 'true' && unitSelect.value !== '__unresolved__',
                unitId,
                unitPrice: discountIncludedInUnitPrice ? Number(netCost.unitCost) : grossUnitPrice,
                grossUnitPrice,
                discount: discountIncludedInUnitPrice ? '0.00' : discount,
                sourceDiscount: discount,
                sourceDiscountPercentage: row.querySelector('.invoice-item-discount-percent').value,
                discountIncludedInUnitPrice,
                tax: row.querySelector('.invoice-item-tax').value,
                lineTotal: printedLineTotal,
                sourceIndex: index,
                confidence: line.confidence ?? null,
                needsReview: Boolean(line.needsReview),
                manualFields: line.manualFields || [],
            };
        });
        if (items.length !== activeInvoiceItems().length || items.some((item) =>
            (!companyArnMode && (!item.productId || !item.unitResolved))
            || !Number.isFinite(item.grossUnitPrice))) {
            refreshWarnings();
            return;
        }

        const transferToken = window.crypto?.randomUUID?.()
            || `${Date.now()}-${Math.random().toString(36).slice(2)}`;
        const invoice = invoiceSnapshot();
        const financialAudit = inspectInvoiceFinancialFields({
            items: activeInvoiceItems(),
            subtotal: document.getElementById('invoiceSubtotal').value.trim() || null,
            subtotalBasis: extracted.totals.subtotalBasis,
            lineDiscountSummary: document.getElementById('invoiceLineDiscountSummary').value.trim() || null,
            grandTotal: document.getElementById('invoiceGrandTotal').value.trim() || null,
            taxTreatment: invoiceTaxTreatment.value,
        });
        const grnTotals = grnTotalsForLineDiscountedInvoice({
            items,
            totals: invoice.totals,
            discountScope: invoiceDiscountScope.value,
            financialAudit,
        });
        if (grnTotals) invoice.grnTotals = grnTotals;
        const payload = {
            version: 2,
            transferToken,
            createdAt: Date.now(),
            fileName: selectedFile?.name || fileName.textContent,
            supplierId: supplierSelect.value ? Number(supplierSelect.value) : null,
            supplierSelectionIsManual,
            purchaseOrderId: poId ? Number(poId) : null,
            duplicateInvoice,
            discountScope: invoiceDiscountScope.value,
            taxTreatment: invoiceTaxTreatment.value,
            originalHeaderValues,
            editedHeaderFields: [...editedHeaderFields],
            recoveryProvenance: [...targetedReadings.values()].filter(({ reading }) => reading.usedForRecovery)
                .map(({ target, reading }) => ({
                    field: target.field, sourcePage: reading.source_page || target.page, status: reading.status,
                })),
            invoice,
            customerReference: document.getElementById('invoiceCustomerReference').textContent,
            deletedRows: [...deletedItemUndoStack],
            extraction: JSON.parse(JSON.stringify(extracted)),
            matching: JSON.parse(JSON.stringify(matching)),
            items,
        };
        try {
            continueButton.disabled = true;
            if (companyArnMode) {
                const handoffResponse = await fetch(modal.dataset.companyArnHandoffUrl, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    },
                    body: JSON.stringify({
                        transferToken,
                        invoice: {
                            invoiceNumber: invoice.invoiceNumber,
                            invoiceDate: invoice.invoiceDate,
                            currency: invoice.currency,
                            supplierName: invoice.supplierName,
                            supplierCode: invoice.supplierCode,
                            supplierAddress: invoice.supplierAddress,
                            totals: invoice.totals,
                        },
                        items: items.map((item) => {
                            const sourceLine = extracted.items[item.sourceIndex];
                            return {
                                companyItemId: catalog.get(sourceLine)?.id,
                                sourceCode: sourceLine?.code || sourceLine?.productCode || '',
                                description: sourceLine?.description || '',
                                unit: sourceLine?.unit || '',
                                quantity: item.quantity,
                                unitPrice: item.unitPrice,
                                grossUnitPrice: item.grossUnitPrice,
                                sourceDiscount: item.sourceDiscount,
                                discountPercentage: item.sourceDiscountPercentage,
                                tax: item.tax,
                                lineTotal: item.lineTotal,
                            };
                        }),
                    }),
                });
                const handoff = await handoffResponse.json();
                if (!handoffResponse.ok || !handoff?.targetUrl || !handoff?.payload || !handoff?.signature) {
                    const validationMessage = Object.values(handoff?.errors || {}).flat()[0];
                    throw new Error(validationMessage || handoff?.message || 'Company ARN handoff could not be signed.');
                }

                const target = new URL(handoff.targetUrl, window.location.href);
                if (!['http:', 'https:'].includes(target.protocol) || target.username || target.password) {
                    throw new Error('The configured company ARN destination is invalid.');
                }
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = target.toString();
                for (const [name, value] of Object.entries({
                    scanner_handoff: handoff.payload,
                    scanner_signature: handoff.signature,
                })) {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = name;
                    input.value = value;
                    form.append(input);
                }
                document.body.append(form);
                form.submit();
                return;
            }

            const response = await fetch(modal.dataset.transferUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                body: JSON.stringify({
                    supplier_id: payload.supplierId, invoice_no: invoice.invoiceNumber,
                    purchase_date: invoice.invoiceDate, total: invoice.totals.grandTotal,
                    discount: (invoice.grnTotals || invoice.totals).discount || 0,
                    items: items.map(item => ({ product_id: item.productId, unit_id: item.unitId || null,
                        unit: item.unitName, unit_factor: item.unitId
                            ? item.product.units.find(unit => String(unit.id) === String(item.unitId))?.factor : 1,
                        qty: item.quantity, unit_cost: item.unitPrice })),
                }),
            });
            const review = await response.json();
            if (!response.ok || !review.reviewed || !review.token) throw new Error(review.message || 'Check the reviewed invoice and retry.');
            payload.transferToken = review.token;
            if (selectedFile) await saveHandoffFile(review.token, selectedFile);
            sessionStorage.setItem(storageKey, JSON.stringify(payload));
        } catch (error) {
            refreshInvoiceReconciliation();
            toast(`Could not preserve the reviewed invoice for transfer: ${error.message}`, 'err');
            return;
        }
        setStage('transfer');
        const url = new URL(modal.dataset.createUrl, window.location.origin);
        url.searchParams.set('invoice_transfer', payload.transferToken);
        if (poId) url.searchParams.set('po', poId);
        window.location.href = url.toString();
    });

    const restoreTransferReview = async () => {
        const token = new URLSearchParams(window.location.search).get('invoice_review');
        if (!token) return;
        modal.classList.add('open');
        let payload = null;
        try {
            payload = JSON.parse(sessionStorage.getItem(storageKey) || 'null');
        } catch (_) {
            sessionStorage.removeItem(storageKey);
        }
        if (!payload || payload.version !== 2 || payload.transferToken !== token
            || Date.now() - payload.createdAt > 30 * 60 * 1000) {
            restoredNotice.textContent = 'The saved review is unavailable or expired. Select the invoice file and scan it again.';
            restoredNotice.classList.remove('hidden');
            return;
        }

        extracted = payload.extraction;
        deletedItemUndoStack = payload.deletedRows || [];
        deletedItemIds = new Set(deletedItemUndoStack);
        paymentMethodInput.value = payload.invoice.manualPayment?.method || '';
        paymentPaidInput.value = payload.invoice.manualPayment?.paid ?? '';
        paymentReferenceInput.value = payload.invoice.manualPayment?.reference || '';
        matching = payload.matching;
        duplicateInvoice = Boolean(payload.duplicateInvoice);
        duplicateCheckPending = false;
        duplicateCheckFailed = false;
        supplierSelectionIsManual = Boolean(payload.supplierSelectionIsManual);
        scanWarnings = [...(payload.extraction?.warnings || [])];
        originalHeaderValues = payload.originalHeaderValues || {};
        editedHeaderFields = new Set(payload.editedHeaderFields || []);

        const invoice = payload.invoice || {};
        const values = {
            invoiceSupplierName: invoice.supplierName,
            invoiceSupplierCode: invoice.supplierCode,
            invoiceSupplierPhone: invoice.supplierPhone,
            invoiceSupplierEmail: invoice.supplierEmail,
            invoiceSupplierAddress: invoice.supplierAddress,
            invoiceSupplierVatNumber: invoice.supplierVatNumber,
            invoicePaymentTerms: invoice.paymentTerms,
            invoiceNumber: invoice.invoiceNumber,
            invoiceDate: invoice.invoiceDate,
            invoiceDueDate: invoice.dueDate,
            invoiceReferenceNumber: invoice.referenceNumber,
            invoiceDeliveryNoteNumber: invoice.deliveryNoteNumber,
            invoicePoNumber: invoice.purchaseOrderNumber,
            invoiceCurrency: invoice.currency,
            invoiceSubtotal: invoice.totals?.subtotal,
            invoiceDiscount: invoice.totals?.discount,
            invoiceTax: invoice.totals?.tax,
            invoiceCharges: invoice.totals?.additionalCharges,
            invoiceLineDiscountSummary: invoice.totals?.lineDiscountSummary,
            invoiceRounding: invoice.totals?.rounding,
            invoiceGrandTotal: invoice.totals?.grandTotal,
            invoiceAmountPaid: extracted.totals?.amountPaid,
            invoiceBalance: extracted.totals?.outstandingBalance,
        };
        for (const [id, value] of Object.entries(values)) {
            document.getElementById(id).value = value ?? '';
        }
        invoiceDiscountScope.value = payload.discountScope || 'unresolved';
        invoiceTaxTreatment.value = payload.taxTreatment || 'unknown';
        supplierSelect.value = payload.supplierId ? String(payload.supplierId) : '';
        document.getElementById('invoiceCustomerReference').textContent = payload.customerReference || 'No customer details identified.';
        displayExtraction();
        fileName.textContent = payload.fileName || 'Previously scanned invoice';
        const handoffFile = await loadHandoffFile(token).catch(() => null);
        if (handoffFile) {
            selectedFile = new File([handoffFile], payload.fileName || 'invoice', { type: handoffFile.type || 'application/octet-stream' });
            previewUrl = URL.createObjectURL(selectedFile);
            fileName.textContent = selectedFile.name;
            fileSize.textContent = selectedFile.size >= 1024 * 1024
                ? `${(selectedFile.size / (1024 * 1024)).toFixed(2)} MB`
                : `${selectedFile.size} bytes`;
            const isPdf = /\.pdf$/i.test(selectedFile.name);
            if (isPdf) {
                pdfPreview.src = `${previewUrl}#view=FitH`;
                pdfPreview.classList.remove('hidden');
                imagePreview.classList.add('hidden');
                rotateButton.classList.add('hidden');
            } else {
                imagePreview.src = previewUrl;
                imagePreview.classList.remove('hidden');
                pdfPreview.classList.add('hidden');
                rotateButton.classList.remove('hidden');
            }
            placeholder.classList.add('hidden');
            modal.classList.add('has-file');
        } else {
            fileSize.textContent = 'Original file contents are not retained; reselect it to scan again.';
        }
        fileInfo.classList.remove('hidden');
        scanButton.disabled = true;
        review.classList.remove('hidden');
        continueButton.classList.remove('hidden');
        invoiceReconciliation.classList.remove('hidden');
        restoredNotice.textContent = handoffFile
            ? 'Invoice preview and review restored.'
            : 'Review restored. The original preview is unavailable in this browser.';
        restoredNotice.classList.remove('hidden');

        const confidence = extracted?.confidence || {};
        const confidenceById = {
            invoiceSupplierName: confidence.supplier,
            invoiceSupplierCode: confidence.supplierCode,
            invoiceSupplierAddress: confidence.supplierAddress,
            invoiceSupplierVatNumber: confidence.supplierVatNumber,
            invoicePaymentTerms: confidence.paymentTerms,
            invoiceNumber: confidence.invoiceNumber,
            invoiceDate: confidence.invoiceDate,
            invoiceDueDate: confidence.dueDate,
            invoiceReferenceNumber: confidence.referenceNumber,
            invoicePoNumber: confidence.purchaseOrderNumber,
            invoiceDeliveryNoteNumber: confidence.deliveryNoteNumber,
            invoiceGrandTotal: confidence.grandTotal,
        };
        headerConfidence = confidenceById;
        Object.entries(confidenceById).forEach(([id, value]) => showConfidence(id, value));
        editedHeaderFields.forEach((id) => {
            if (!confidenceById.hasOwnProperty(id)) showConfidence(id, null);
        });

        const poSelect = document.getElementById('invoicePoMatch');
        poSelect.innerHTML = '<option value="">No PO selected</option>'
            + (matching?.purchase_orders || []).map((order) => `<option value="${order.id}">${esc(order.po_no)}</option>`).join('');
        poSelect.value = payload.purchaseOrderId ? String(payload.purchaseOrderId) : '';
        if (Number.isInteger(payload.registrationRow)) {
            const index = payload.registrationRow;
            const registration = JSON.parse(modal.dataset.registration || 'null');
            const line = extracted.items[index];
            if (!line || !matching?.items) throw new Error('The original product row is unavailable.');
            let result = matching.items.find(item => item.index === index);
            if (!result) {
                result = { index, matches: [] };
                matching.items.push(result);
            }
            const created = registration?.row === index ? registration.product : null;
            let product = null;
            if (created) {
                const response = await requestMatches({ items: [created] }, supplierSelect.value, poSelect.value)
                    .catch(() => null);
                product = response?.items?.[0]?.matches?.find(item => item.id === created.id);
            }
            result.exact = false;
            result.exact_match_id = null;
            line.selectedProductId = product ? String(product.id) : '';
            line.matchSelectionIsManual = Boolean(product);
            line.registeredId = product?.id;
            line.unitSelectionIsManual = false;
            line.selectedUnitId = '';
            if (product && !result.matches.some(item => item.id === product.id)) result.matches.push(product);
            if (!product) restoredNotice.textContent += ' Select the product manually for row ' + (index + 1) + '.';
            renderItems(extracted.items);
            refreshWarnings();
        } else {
            await fetchMatches();
        }

        invoiceReconciliation.dataset.status = '';
        refreshInvoiceReconciliation();
        await checkDuplicateInvoice();
        modal.classList.add('has-file');
        dialog.classList.add('has-file');
        setStage('review');
        window.requestAnimationFrame(() => document.getElementById('invoiceReviewHeading').focus());
    };

    if (new URLSearchParams(location.search).get('scanner') === '1') {
        returnFocus = document.querySelector('.invoice-scanner-nav');
        openModal('invoiceScanner');
    }
    restoreTransferReview().catch((error) => {
        restoredNotice.textContent = `Could not restore the saved review: ${error.message}`;
        restoredNotice.classList.remove('hidden');
        modal.classList.add('open');
    });
}
