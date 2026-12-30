import { maxPixels, toOriginal, mapPoint, version } from './invoice-pixels.js';
import { cropInvoiceEvidence } from './invoice-evidence-image.js';

const canvas = (width, height) => Object.assign(document.createElement('canvas'), { width, height });
export function runPixelWorker(payload, signal, create = () =>
    new Worker(new URL('./invoice-pixel-worker.js', import.meta.url), { type: 'module' })) {
    return new Promise((resolve, reject) => {
        signal.throwIfAborted();
        const worker = create();
        const finish = (callback, value) => {
            clearTimeout(timeout);
            signal.removeEventListener('abort', cancel);
            worker.terminate();
            callback(value);
        };
        const cancel = () => finish(reject, signal.reason);
        const fail = () => finish(reject, Error('Local enhancement unavailable.'));
        const timeout = setTimeout(fail, 12000);
        signal.addEventListener('abort', cancel, { once: true });
        worker.onerror = fail;
        worker.onmessageerror = fail;
        worker.onmessage = event => finish(resolve, event.data);
        try { worker.postMessage(payload, [payload.data.buffer]); } catch { fail(); }
    });
}

// JPEG APP1 is diagnostic only. The browser already applied the EXIF transform.
export function exifOrientation(view) {
    try {
        if (view.getUint16(0) !== 0xffd8) return null;
        for (let offset = 2; offset + 4 < view.byteLength;) {
            const tag = view.getUint16(offset), length = view.getUint16(offset + 2);
            if (tag === 0xffda || length < 2) break;
            if (tag === 0xffe1 && view.getUint32(offset + 4) === 0x45786966) {
                const start = offset + 10, little = view.getUint16(start) === 0x4949;
                const dir = start + view.getUint32(start + 4, little);
                for (let i = 0; i < view.getUint16(dir, little); i++) {
                    const pos = dir + 2 + 12*i;
                    if (view.getUint16(pos, little) === 274) {
                        const code = view.getUint16(pos + 8, little);
                        return code >= 1 && code <= 8 ? code : null;
                    }
                }
            }
            offset += length + 2;
        }
    } catch { /* Truncated or nonstandard metadata. Keep decoder orientation. */ }
    return null;
}

const $ = id => document.getElementById('invoice' + id);
const fallback = 'Local enhancement unavailable. Original retained. Check orientation or replace the file.';
export function mountPreprocessing({ decode, rotate, rotation, resetRotation, busy }) {
    const panel = $('Quality'), summary = $('QualitySummary'), note = $('QualityNotes');
    const input = $('Before'), output = $('After'), crop = $('OriginalCrop');
    const auto = $('AutoEnhance'), mode = $('LocalVariant'), logs = $('PixelLog');
    let file, pending, corners, active, crops = 0, metadata, fingerprint;
    const records = new Map(), preparedCrop = $('PreparedCrop'), cancel = $('StopPreview');
    const clearImages = () => {
        for (const c of [input, output, crop, preparedCrop]) c.width = c.height = 0;
        $('CropPair').hidden=true;
        active = null;
    };
    const stop = () => { pending?.abort(); pending = null; cancel.hidden=true; };
    cancel.onclick = () => {
        stop();
        auto.checked=false; mode.value='auto'; $('UsePrepared').checked=false; corners=null;
        summary.textContent='Preview cancelled. Original ready.';
        note.textContent='Enable Improve readability to compare again.';
    };
    const clear = () => {
        stop(); clearImages(); records.clear();
        file = metadata = fingerprint = corners = null;
        crops = 0; panel.hidden = true; panel.open = false;
        auto.checked = true; mode.value = 'auto'; $('UsePrepared').checked = false;
        logs.textContent = note.textContent = '';
    };
    const log = () => {
        logs.textContent = JSON.stringify({ version, ...metadata, crops, pages: [...records.values()].sort((a,b)=>a.page-b.page) },
            (_,v) => typeof v === 'number' ? Math.round(v*10000)/10000 : v, 2);
    };
    const show = (source, result, info) => {
        active = { source, result, info };
        for (const [el, image] of [[input,source],[output,result]]) {
            const scale = Math.min(1, 900 / Math.max(image.width,image.height));
            el.width = Math.max(1, Math.round(image.width*scale));
            el.height = Math.max(1, Math.round(image.height*scale));
            el.getContext('2d').drawImage(image,0,0,el.width,el.height);
        }
        $('CropPair').hidden=true;
        crop.width = preparedCrop.width = 0;
        summary.textContent = 'Page ' + info.page + ' · ' + info.quality + ' · ' +
            (info.methods.join(', ') || 'Original retained');
        note.textContent = info.warnings.join(' ') || 'Check small print and orientation against the original.';
    };
    const prepare = async (source, page, signal, purpose = 'preview', digital = false) => {
        signal.throwIfAborted();
        const angle = rotation();
        const { width, height } = source;
        const scaled = width*height > maxPixels || Math.max(width,height)>8192;
        const pdf = /\.pdf$/i.test(file.name);
        const chosen = purpose === 'vision' ? 'auto' : mode.value;
        const action = scaled || digital || !auto.checked || (purpose==='vision' && !$('UsePrepared').checked)
            ? 'original' : chosen;
        try {
            const sample = scaled ? canvas(Math.max(8,Math.round(1400*width/Math.max(width,height))),
                Math.max(8,Math.round(1400*height/Math.max(width,height)))) : source;
            if (scaled) sample.getContext('2d').drawImage(source,0,0,sample.width,sample.height);
            const pixels = sample.getContext('2d').getImageData(0,0,sample.width,sample.height);
            const { data, ...info } = await runPixelWorker({ data:pixels.data, width:sample.width,
                height:sample.height, mode:action, allowTurn:angle===0, corners:!pdf && corners?.length===4 ? corners : null },signal);
            signal.throwIfAborted();
            let result = source;
            if (scaled) {
                info.sample = [sample.width,sample.height];
                info.width = width; info.height = height;
                info.warnings.push('Large page. Quality sampled only. Full resolution retained.');
                sample.width = 0;
            }
            if (data) {
                result = canvas(info.width,info.height);
                result.getContext('2d').putImageData(new ImageData(data,info.width,info.height),0,0);
            }
            const original = angle%180 ? [height,width] : [width,height];
            Object.assign(info,{ page, original, angle, purpose, digital,
                filePixels:metadata.exif>=5 && metadata.exif<=8 ? original.slice().reverse() : original,
                regions:records.get(page)?.regions, pdfGeometry:records.get(page)?.pdfGeometry });
            records.set(page,info); log(); show(source,result,info);
            return result;
        } catch (error) {
            signal.throwIfAborted();
            clearImages(); summary.textContent = fallback;
            records.set(page,{page,width,height,angle,variant:'A',failed:true,warnings:[fallback]}); log();
            return source;
        }
    };
    const refresh = async () => {
        if (!file || busy()) return;
        stop(); clearImages();
        if (/\.pdf$/i.test(file.name)) {
            summary.textContent = 'PDF · Embedded text first. Scanned pages checked during scan.';
            return;
        }
        pending = new AbortController();
        const {signal} = pending;
        cancel.hidden=false;
        records.clear();log();
        summary.textContent = 'Checking image locally…';
        try {
            const original = await decode(file);
            signal.throwIfAborted();
            const source = rotate(original, rotation());
            if (source !== original) original.width = 0;
            summary.textContent='Checking lighting, print and alignment…';
            await prepare(source,1,signal);
        } catch { if (!signal.aborted) summary.textContent = fallback; }
        finally { if (pending?.signal === signal) stop(); }
    };
    const select = selected => {
        clear(); file = selected; panel.hidden = false;
        metadata = { type:file.type || file.name.split('.').pop(), orientation:'browser from-image' };
        selected.slice(0,131072).arrayBuffer().then(bytes => {
            if (file===selected) {metadata.exif = exifOrientation(new DataView(bytes)); log();}
        }).catch(()=>{});
        fingerprint = selected.arrayBuffer().then(bytes => crypto.subtle.digest('SHA-256',bytes))
            .then(hash => Array.from(new Uint8Array(hash), b=>b.toString(16).padStart(2,'0')).join('')).catch(()=>null);
        $('Corners').hidden = /\.pdf$/i.test(file.name);
        refresh();
    };
    auto.onchange = mode.onchange = event => {
        corners=null;
        if(event.target===mode) auto.checked=true;
        if (!auto.checked || mode.value!=='auto') $('UsePrepared').checked=false;
        if (!auto.checked) mode.value='auto';
        if (mode.value!=='auto') auto.checked=true;
        refresh();
    };
    $('UsePrepared').onchange = () => {
        if ($('UsePrepared').checked) {
            auto.checked=true;
            mode.value='auto';
            refresh();
        }
    };
    $('ResetPixels').onclick = () => {
        if (busy()) return;
        corners=null;auto.checked=false;mode.value='auto';$('UsePrepared').checked=false;
        resetRotation(); refresh();
    };
    $('Corners').onclick = () => {
        if (!active || busy()) return;
        auto.checked=true;mode.value='auto';corners=[];
        note.textContent='Tap four corners on Original, starting at top left and going clockwise.';
    };
    for (const el of [input,output]) el.onclick = event => {
        if (!active || busy()) return;
        const {source,result,info} = active, rect=el.getBoundingClientRect();
        const x=(event.clientX-rect.left)/rect.width, y=(event.clientY-rect.top)/rect.height;
        if(el===input && corners && corners.length<4){
            corners.push([x*source.width,y*source.height]);
            note.textContent=corners.length+' of 4 corners selected.';
            if(corners.length===4) refresh();
            return;
        }
        const [ox,oy] = el===input ? [x*info.width,y*info.height] :
            toOriginal([[x*info.width,y*info.height]],info.back,0,...info.original)[0];
        const cx=el===input?x:ox/source.width, cy=el===input?y:oy/source.height;
        if(cx<0||cy<0||cx>1||cy>1) return;
        const bounds={left:Math.max(0,cx*100-21),right:Math.min(100,cx*100+21),
            top:Math.max(0,cy*100-9),bottom:Math.min(100,cy*100+9)};
        const region=cropInvoiceEvidence(source,canvas,bounds,false,true);
        crop.width=region.width;crop.height=region.height;
        crop.getContext('2d').drawImage(region,0,0);
        const points=[[bounds.left,bounds.top],[bounds.right,bounds.top],[bounds.right,bounds.bottom],[bounds.left,bounds.bottom]]
            .map(([a,b])=>[a*source.width/100,b*source.height/100]);
        const mapped=info.forward ? points.map(p=>mapPoint(info.forward,p)) : points;
        const xs=mapped.map(p=>p[0]*100/result.width), ys=mapped.map(p=>p[1]*100/result.height);
        const projected={left:Math.max(0,Math.min(...xs)),right:Math.min(100,Math.max(...xs)),
            top:Math.max(0,Math.min(...ys)),bottom:Math.min(100,Math.max(...ys))};
        const detail=result===source?region:cropInvoiceEvidence(result,canvas,projected,false,true);
        preparedCrop.width=detail.width;preparedCrop.height=detail.height;
        preparedCrop.getContext('2d').drawImage(detail,0,0);
        $('CropPair').hidden=false;
        info.lastPreparedCrop=projected;
        info.lastOriginalCrop=toOriginal(points,[1,0,0,0,1,0,0,0,1],info.angle,...info.original);
        crops+=detail===region?1:2;log();
    };
    return {select,clear,prepare,stop,begin:()=>{stop();clearImages();records.clear();log();},
        recordCrop:(page,bounds,extraRotation,taper)=>{
            if (!metadata) return;
            crops++;
            metadata.lastVerificationCrop={page,boundsPercent:bounds,angle:(rotation()+extraRotation)%360,taper};
            log();
        },
        rotated:()=>{corners=null;refresh();}, hash:()=>fingerprint,
        identity:()=>JSON.stringify([version,auto.checked && $('UsePrepared').checked,corners]),
        version, variants:()=>[...records.values()].sort((a,b)=>a.page-b.page).map(r=>r.sent==='original'?'A':r.variant),
        warnings:()=>[...records.values()].flatMap(r=>(r.warnings||[]).map(w=>'Page '+r.page+' · '+w)),
        regions:(page,regions)=>{const record=records.get(page);if(record){record.regions=regions;log();}},
        digital:(page,width,height,regions,rotation)=>{
            records.set(page,{page,width,height,variant:'embedded text',regions,pdfGeometry:{width,height,rotation}});
            summary.textContent='PDF · Embedded text found on page '+page;
            log();
        },
        retained:source=>active?.source===source || active?.result===source,
        original:(page,reason)=>{const record=records.get(page);if(record){record.sent='original';record.warnings.push(reason);log();note.textContent=reason;}},
    };
}
