import { cropInvoiceEvidence, inspectCropTone } from './invoice-evidence-image.js';
import { interpretInvoiceTranscription } from './invoice-transcription.js';

const EDGES = ['left', 'top', 'right', 'bottom'];
const FULL_PAGE = { left: 0, top: 0, right: 100, bottom: 100 };

export function compareIndependentReading(primary, reading) {
    if (!reading.sufficient_context || primary == null || primary === ''
        || reading.value == null || reading.value === '') return 'Needs human review';
    if (String(primary).trim() !== reading.value.trim()) return 'Readings disagree; both retained for human review';
    return reading.human_review_required || reading.status !== 'visible'
        ? 'An uncertain candidate matches; human review still required'
        : 'Readings agree; source confirmation still required';
}
const createCanvas = (width, height) => Object.assign(document.createElement('canvas'), { width, height });

export function mountInvoiceVisualReview({ getPhoto, rotateCanvas, encodePage, request, onVerification, onCrop, maxBytes, provider = 'Groq Vision', maxRequests = Infinity }) {
    const el = (name) => document.getElementById(`invoiceVisual${name}`);
    const trigger = el('Open');
    const dialog = el('Dialog');
    if (!dialog) return null;
    const preview = el('Preview');
    const region = el('Region');
    const bounds = el('Bounds');
    const consent = el('Consent');
    const taper = el('Taper');
    const filter = el('Filter');
    const inspect = el('Inspect');
    const copy = el('Copy');
    const zoom = el('Zoom');
    const enhance = el('Contrast');
    const status = el('Status');
    const submit = el('Submit');
    const evidence = el('Evidence');
    const result = el('Result');
    const pageInput = el('Page');
    const edges = Object.fromEntries(EDGES.map((edge) => [edge, el(edge[0].toUpperCase() + edge.slice(1))]));
    const crop = () => region.value === 'page' ? FULL_PAGE
        : Object.fromEntries(EDGES.map((edge) => [edge, edges[edge].valueAsNumber]));
    let source;
    let photo;
    let loading = 0;
    let active;
    let extraRotation = 0;
    let preparing;
    let targetLabel = '';
    let fieldTarget = 'other';
    let primaryReading = null;
    let recoveryTarget = null;
    const readingHistory = new Map();
    let limitedUntil = 0;
    let selectionStart;
    const completed = new Map();
    let requests = 0;
    const cacheKey = () => JSON.stringify([region.value, fieldTarget, crop(), enhance.checked, zoom.checked, taper.valueAsNumber, photo.page, photo.rotation, extraRotation]);

    const update = () => {
        const target = crop();
        const full = EDGES.every((edge) => target[edge] === FULL_PAGE[edge]);
        const valid = EDGES.every((edge) => Number.isFinite(target[edge]) && target[edge] >= 0 && target[edge] <= 100)
            && target.left < target.right && target.top < target.bottom && (region.value === 'page' || !full)
            && (region.value !== 'field' || (target.right - target.left) * (target.bottom - target.top) <= 3500);
        bounds.classList.toggle('hidden', region.value === 'page');
        preview.classList.toggle('invoice-crop-selectable', region.value !== 'page');
        inspect.disabled = !source || !valid || Boolean(active) || !taper.validity.valid || !Number.isFinite(taper.valueAsNumber);
        submit.disabled = consent.disabled || !consent.checked || inspect.disabled;
        copy.hidden = true;
        if (!source) return;
        const scale = Math.min(520 / source.width, 225 / source.height, 1);
        preview.width = Math.max(1, Math.round(source.width * scale));
        preview.height = Math.max(1, Math.round(source.height * scale));
        const context = preview.getContext('2d');
        context.drawImage(source, 0, 0, preview.width, preview.height);
        if (region.value === 'page' || !valid) return;
        context.strokeStyle = '#b91c1c';
        context.lineWidth = 2;
        context.strokeRect(preview.width * target.left / 100, preview.height * target.top / 100,
            preview.width * (target.right - target.left) / 100, preview.height * (target.bottom - target.top) / 100);
    };

    const load = async () => {
        const generation = ++loading;
        preparing?.abort();
        const controller = new AbortController();
        preparing = controller;
        source = null;
        photo = null;
        extraRotation = 0;
        preview.width = 0;
        status.textContent = 'Preparing preview locally…';
        update();
        try {
            const prepared = await getPhoto(pageInput.valueAsNumber, controller.signal);
            if (!dialog.open || generation !== loading) return;
            photo = prepared;
            source = photo.canvas;
            if (photo.pageCount) pageInput.max = photo.pageCount;
            status.textContent = '';
            update();
        } catch (error) {
            if (generation === loading && !controller.signal.aborted) status.textContent = error.message;
        }
    };
    const open = ({ label = '', page = 1, pdf = false, field = 'other', primary = null, recovery = null } = {}) => {
        if (dialog.open) return;
        targetLabel = label;
        fieldTarget = field;
        primaryReading = primary;
        recoveryTarget = recovery;
        el('Target').textContent = label ? `Include ${label}, adjacent row labels and enough column context.` : '';
        el('PageField').classList.toggle('hidden', !pdf);
        pageInput.value = page;
        region.value = label || pdf ? 'field' : 'page';
        region.disabled = Boolean(label);
        consent.checked = false;
        enhance.checked = zoom.checked = false;
        filter.value = 'colour';
        taper.value = '0';
        EDGES.forEach((edge) => { edges[edge].value = FULL_PAGE[edge]; });
        dialog.showModal();
        load();
    };
    trigger?.addEventListener('click', () => open());
    pageInput.addEventListener('change', () => {
        if (active) return;
        consent.checked = false;
        load();
    });
    const previewPoint = (event) => {
        const rect = preview.getBoundingClientRect();
        const percent = (value, length) => Math.max(0, Math.min(100, Math.round(value * 1000 / length) / 10));
        return { x: percent(event.clientX - rect.left, rect.width), y: percent(event.clientY - rect.top, rect.height) };
    };
    preview.addEventListener('pointerdown', (event) => {
        if (!source || active || region.value === 'page' || event.button !== 0) return;
        event.preventDefault();
        preview.setPointerCapture(event.pointerId);
        selectionStart = { ...previewPoint(event), id: event.pointerId };
    });
    preview.addEventListener('pointermove', (event) => {
        if (selectionStart?.id !== event.pointerId) return;
        const point = previewPoint(event);
        edges.left.value = Math.min(point.x, selectionStart.x);
        edges.right.value = Math.max(point.x, selectionStart.x);
        edges.top.value = Math.min(point.y, selectionStart.y);
        edges.bottom.value = Math.max(point.y, selectionStart.y);
        update();
    });
    preview.addEventListener('lostpointercapture', () => { selectionStart = null; });
    inspect.addEventListener('click', () => {
        if (inspect.disabled) return;
        try {
            const canvas = cropInvoiceEvidence(source, createCanvas, crop(), enhance.checked, zoom.checked, taper.valueAsNumber);
            inspectCropTone(canvas, filter.value);
            onCrop?.(photo.page || 1, crop(), extraRotation, taper.valueAsNumber);
            copy.width = canvas.width;
            copy.height = canvas.height;
            copy.getContext('2d').drawImage(canvas, 0, 0);
            copy.hidden = false;
        } catch (error) {
            status.textContent = error.message;
        }
    });
    [region, consent, enhance, zoom, filter, taper, ...Object.values(edges)].forEach((input) => input.addEventListener('input', update));
    el('Rotate').addEventListener('click', () => {
        if (!source || active) return;
        extraRotation = (extraRotation + 90) % 360;
        source = rotateCanvas(photo.canvas, extraRotation);
        update();
    });
    el('Cancel').addEventListener('click', () => {
        active?.abort();
        dialog.close();
    });
    dialog.addEventListener('cancel', () => active?.abort());
    dialog.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') event.stopPropagation();
    });
    dialog.addEventListener('close', () => {
        if (!dialog.open) {
            active?.abort();
            preparing?.abort();
            copy.width = 0;
        }
    });
    submit.addEventListener('click', async () => {
        if (submit.disabled || active || !consent.checked || !source) return;
        const target = crop();
        const regionValue = region.value;
        const inset = taper.valueAsNumber;
        const enlarge = zoom.checked;
        const useContrast = enhance.checked;
        const key = cacheKey();
        const comparisonLabel = targetLabel;
        const originalReading = primaryReading;
        if (!completed.has(key) && Date.now() < limitedUntil) {
            status.textContent = `${provider} is rate limited. Wait before retrying or review the field manually.`;
            return;
        }
        if (!completed.has(key) && requests >= maxRequests) {
            status.textContent = 'This document reached its crop request limit. Continue with manual source review.';
            return;
        }
        const controller = new AbortController();
        active = controller;
        update();
        status.textContent = `Reading the selected area with ${provider}…`;
        try {
            let data = completed.get(key);
            if (!data) {
                const original = regionValue === 'page' && !photo.page && !useContrast && !enlarge && !inset && extraRotation === 0 && photo.rotation === 0
                    && ['image/jpeg', 'image/png'].includes(photo.file.type) && photo.file.size <= maxBytes;
                let blob = photo.file;
                if (!original) {
                    const canvas = cropInvoiceEvidence(source, createCanvas, target, useContrast, enlarge, inset);
                    onCrop?.(photo.page || 1, target, extraRotation, inset);
                    blob = await encodePage(canvas);
                    if (blob.size > maxBytes) blob = await encodePage(canvas, 'image/jpeg');
                    if (blob.size > maxBytes) throw new Error('This crop exceeds the upload limit. Select a smaller area.');
                }
                controller.signal.throwIfAborted();
                const body = new FormData();
                body.append('consent', '1');
                body.append('transcribe', regionValue);
                if (regionValue === 'field') body.append('verification_field', fieldTarget);
                body.append('pages[]', blob, blob.type === 'image/jpeg' ? 'selected-area.jpg' : 'selected-area.png');
                requests++;
                data = await request(body, controller.signal);
                if (!data?.transcription && !data?.verification) throw new Error(`${provider} did not return a source reading.`);
                controller.signal.throwIfAborted();
                completed.set(key, data);
            }
            if (data.verification) {
                const reading = data.verification;
                const historyKey = JSON.stringify([key, comparisonLabel, originalReading]);
                if (!readingHistory.has(historyKey)) onVerification?.({
                    field: reading.field, kind: 'independent reading', source_page: photo.page || 1,
                    raw: reading.raw ?? reading.value, candidate: reading.value, alternatives: reading.alternatives,
                    recoveryTarget,
                    reason: [comparisonLabel, 'First reading: ' + (originalReading ?? 'unknown'),
                        compareIndependentReading(originalReading, reading)].filter(Boolean).join(' | '),
                });
                readingHistory.set(historyKey, [
                    `Inset ${inset}% | Zoom ${enlarge ? "enabled" : "off"} | Selected field: ${comparisonLabel || reading.field} · Page ${photo.page || 1} · ${useContrast ? 'colour contrast and shadow correction' : 'original colours'}`,
                    `Original extraction: ${originalReading ?? '[unavailable]'}`,
                    `Independent reading: ${reading.value ?? '[unreadable]'} · ${reading.origin} · ${reading.status}`,
                    reading.raw && `Raw visible text: ${reading.raw}`,
                    reading.alternatives.length && `Alternatives: ${reading.alternatives.join(' / ')}`,
                    compareIndependentReading(originalReading, reading),
                ].filter(Boolean).join('\n'));
                result.textContent = [...readingHistory.values()].join('\n\n');
                evidence.classList.remove('hidden');
                evidence.open = true;
                dialog.close();
                evidence.querySelector('summary').focus();
                return;
            }
            const interpreted = interpretInvoiceTranscription(data.transcription);
            const raw = data.transcription;
            result.textContent = [
                `${provider} · ${regionValue}${photo.page ? ` · Page ${photo.page}` : ''} · ${data.diagnostics.elapsed_ms} ms · ${data.diagnostics.input_tokens} input / ${data.diagnostics.output_tokens} output tokens`,
                targetLabel ? `Selected field: ${targetLabel}` : '',
                `Crop on rotated preview: left ${target.left}%, top ${target.top}%, right ${target.right}%, bottom ${target.bottom}% · rotation ${(photo.rotation + extraRotation) % 360}° · ${useContrast ? 'colour contrast and shadow correction' : 'original tones'}`,
                'Source headings and captured cells',
                raw.headings.map((heading) => heading ?? '[unreadable]').join(' | '),
                ...raw.rows.map((row, index) => `${index + 1}. ${row.map((cell) => cell ?? '[unreadable]').join(' | ')}`),
                ...raw.summary.map((item) => `${item.label ?? '[unreadable heading]'}: ${item.amount ?? '[unreadable amount]'}${item.handwritten ? ' (handwritten)' : ''}`),
                ...raw.annotations,
                'Verification',
                ...interpreted.warnings,
                'Mapped fields with source references',
                JSON.stringify({ table: interpreted.table, summary: interpreted.summary }, null, 2),
            ].join('\n');
            evidence.classList.remove('hidden');
            evidence.open = true;
            dialog.close();
            evidence.querySelector('summary').focus();
        } catch (error) {
            if (!controller.signal.aborted) {
                if (/rate limit|quota/i.test(error.message)) limitedUntil = Date.now() + 60000;
                status.textContent = `${error.message || 'Visual transcription failed.'} Review the printed field manually or retry later.`;
            }
        } finally {
            active = null;
            update();
        }
    });

    return {
        dialog,
        open,
        setAvailable(available) { trigger?.classList.toggle('hidden', !available); },
        clear() {
            active?.abort();
            preparing?.abort();
            completed.clear();
            readingHistory.clear();
            requests = 0;
            result.textContent = '';
            evidence.open = false;
            evidence.classList.add('hidden');
        },
    };
}
