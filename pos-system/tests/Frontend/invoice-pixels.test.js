import {it,expect,vi} from 'vitest';
import { createCanvas } from '@napi-rs/canvas';
import {processPage, geometry, mapPoint, toOriginal} from '../../resources/js/invoice-pixels.js';
import {exifOrientation,runPixelWorker} from '../../resources/js/invoice-preprocessing.js';
import {candidateRegions,parseInvoiceOcr} from '../../resources/js/invoice-parser.js';
import {cropInvoiceEvidence} from '../../resources/js/invoice-evidence-image.js';
import {reusableVisionResult} from '../../resources/js/invoice-vision-cache.js';

function page({angle=0, faded=false, shade=false}={}) {
    const c=createCanvas(780,780), ctx=c.getContext('2d');
    ctx.fillStyle=faded?'#ccc':'white';ctx.fillRect(0,0,780,780);
    if(shade) {
        const bg=ctx.createLinearGradient(0,0,780,0);
        bg.addColorStop(0,'#999');bg.addColorStop(1,'white');
        ctx.fillStyle=bg;ctx.fillRect(0,0,780,780);
    }
    ctx.save();ctx.translate(390,390);ctx.rotate(angle);ctx.translate(-390,-390);
    ctx.fillStyle=faded?'#999':'black';ctx.font='18px Arial';
    for(let y=80;y<730;y+=45){
        ctx.fillText('0009  1/2   2,015.20    15%   01.05     0044   මුදල්',70,y);
        ctx.fillRect(60,y+8,650,2);
    }
    ctx.restore();
    ctx.fillStyle='blue';ctx.fillRect(10,10,10,10);
    ctx.fillStyle='red';ctx.fillRect(25,10,10,10);
    return ctx.getImageData(0,0,780,780);
}
const options=(p,mode='auto')=>({width:p.width,height:p.height,data:p.data,mode});
it('keeps original samples, leading zero strokes and punctuation on clear pages',()=>{
    const p=page(),before=p.data.slice();
    const result=processPage(options(p));
    expect(result.variant).toBe('A');
    expect(Buffer.compare(Buffer.from(before.buffer),Buffer.from(p.data.buffer))).toBe(0);
    expect(result.metrics.horizontal.length).toBeGreaterThan(10);
});
it('deskews supported baselines with full-frame bounds',()=>{
    const p=page({angle:.05236}), result=processPage(options(p));
    expect(result.metrics.skew).toBeCloseTo(3,0);
    expect(result.variant).toBe('B');
    expect(result.width).toBeGreaterThan(p.width);
    expect(result.height).toBeGreaterThan(p.height);
});
it('rectifies a quadrilateral, maps crops back and rejects invalid boundaries',()=>{
    const corners=[[100,60],[700,60],[740,710],[60,710]];
    const g=geometry(800,800,corners);
    const points=corners.map(p=>mapPoint(g.forward,p));
    expect(points[0][0]).toBeCloseTo(points[3][0]);
    const original=toOriginal(points,g.back,0,800,800);
    original.forEach((p,i)=>p.forEach((n,j)=>expect(n).toBeCloseTo(corners[i][j])));
    expect(()=>geometry(800,800,corners.slice().reverse())).toThrow();
    expect(()=>geometry(800,800,[[0,0],[0,0],[10,12],[3,0]])).toThrow();
});
it.each([[90,[50,180]],[180,[280,150]],[270,[250,20]]])('reverses manual rotation %i',(angle,expected)=>{
    expect(toOriginal([[20,50]],[1,0,0,0,1,0,0,0,1],angle,300,200)[0]).toEqual(expected);
});
it('reads EXIF for diagnostics without rotating the decoded pixels',()=>{
    const view=new DataView(new ArrayBuffer(48));
    view.setUint16(0,0xffd8);view.setUint16(2,0xffe1);view.setUint16(4,40);
    view.setUint32(6,0x45786966);view.setUint16(12,0x4949);view.setUint32(16,8,true);
    view.setUint16(20,1,true);view.setUint16(22,274,true);view.setUint16(30,6,true);
    expect(exifOrientation(view)).toBe(6);
    expect(exifOrientation(new DataView(view.buffer,0,6))).toBeNull();
});
it('checks local contrast, illumination and ink retention before accepting corrections',()=>{
    for(const p of [page({shade:true}),page({faded:true})]){
        const r=processPage(options(p));
        expect(r.comparison).toBeTruthy();
        expect(r.comparison.localContrast>r.metrics.localContrast || r.comparison.shadow<r.metrics.shadow).toBe(true);
        for(const x of [12,28]){
            const j=4*(780*12+x);
            expect((r.data||p.data).slice(j,j+4)).toEqual(p.data.slice(j,j+4));
        }
    }
});
it('keeps grayscale and thresholded local variants independent',()=>{
    const p=page({faded:true});
    const gray=processPage(options(p,'D')),binary=processPage(options(p,'E'));
    expect(gray.variant).toBe('D');
    expect(new Set(binary.data)).toEqual(new Set([0,255]));
    expect(binary.metrics.ink).toBeGreaterThan(0);
});
it('terminates workers on abort, failed post and successful completion',async()=>{
    for(const action of ['abort','fail','success']){
        const signal=new AbortController();
        const worker={terminate:vi.fn(),postMessage:()=>{if(action==='fail') throw Error('failed');}};
        const promise=runPixelWorker({data:new Uint8Array(4)},signal.signal,()=>worker);
        if(action==='abort') signal.abort();
        if(action==='success') {
            worker.onmessage({data:'ok'});
            await expect(promise).resolves.toBe('ok');
        } else await expect(promise).rejects.toThrow();
        expect(worker.terminate).toHaveBeenCalledOnce();
    }
});
it('rejects invalid and oversized buffers before allocating',()=>{
    for(const width of [NaN,-1,32,9000]) expect(()=>processPage({width,height:800,data:[]})).toThrow();
});
it('clusters variable headings and separates footer candidates on independent pages',()=>{
    const words=['Qty','Description','Amount'].map((text,i)=>({text,x:i*100,y:-40}));
    const rows=candidateRegions([...words,{text:'Part',x:100,y:-70},{text:'Grand total',x:120,y:-100}]);
    expect(rows[0].columns.map(c=>c.role)).toEqual(['quantity','description','lineTotal']);
    expect(rows.map(r=>r.type)).toEqual(['headings','table band','footer']);
    expect(candidateRegions([{text:'Invoice',x:20,y:730}],800)[0]).toMatchObject({type:'invoice header',y:70});
});

it('maps reordered borderless headings to candidates and keeps summary bands separate',()=>{
    const words=[['Amount','Code','Description','Qty','Unit','Rate'],['40','002','Screw','2','PKT','20'],['Total']]
        .flatMap((line,i)=>line.map((text,j)=>({text,y:-i*24,x:j*100,width:40})));
    const regions=candidateRegions(words);
    expect(regions[1].cells.map(c=>c.role)).toEqual(['lineTotal','code','description','quantity','unit','unitPrice']);
    expect(regions[2].type).toBe('footer');
});

it('preserves isolated dark strokes, decimal dots and percentage marks under seeded noise',()=>{
    const p=page({faded:true});
    let seed=1812;
    for(let i=0;i<p.data.length;i+=4){
        seed=(Math.imul(seed,1664525)+1013904223)>>>0;
        const shift=seed%15-7;
        for(let j=i;j<i+3;j++) p.data[j]+=shift;
    }
    const r=processPage(options(p));
    expect(r.metrics.noise).toBeGreaterThan(.018);
    expect([...r.methods,...(r.rejected||[])]).toContain('edge-limited smoothing');
    const after=r.data||p.data;
    let dark=0, lost=0;
    for(let y=54;y<82;y++) for(let x=70;x<400;x++){
        const i=4*(y*p.width+x);
        if(p.data[i]<170){dark++;if(after[i]>180) lost++;}
    }
    expect(dark).toBeGreaterThan(100);
    expect(lost).toBe(0);
});

it('bounds bicubic enlargement and does not add overshoot around tiny dots',()=>{
    const c=createCanvas(24,12),ctx=c.getContext('2d');
    ctx.fillStyle='#cccccc';ctx.fillRect(0,0,24,12);
    ctx.fillStyle='#333333';ctx.fillRect(10,8,1,1);
    const detail=cropInvoiceEvidence(c,createCanvas,{left:0,top:0,right:100,bottom:100},false,true);
    expect(detail.width).toBe(48);
    const red=detail.getContext('2d').getImageData(0,0,48,24).data.filter((_,i)=>i%4===0);
    expect(Math.min(...red)).toBeGreaterThanOrEqual(51);
    expect(Math.min(...red)).toBeLessThan(130);
    expect(Math.max(...red)).toBe(204);
});

it('rejects cache entries from a different actual variant or page digest',()=>{
    const identity={fingerprint:'file',provider:'openai',model:'astra',processing:'v2:A:original'};
    const entry={identity,result:{items:[{}],diagnostics:{provider:'openai',model:'astra'}}};
    expect(reusableVisionResult(entry,identity)).toBe(entry.result);
    for(const processing of ['v1:A:original','v2:C:enhanced','v2:A:other']){
        expect(reusableVisionResult(entry,{...identity,processing})).toBeNull();
    }
});

it('leaves the supplier empty when only a financial summary remains',()=>{
    const text='Currency: LKR\nTotal line discount: LKR 52.45\nGrand total: LKR 500.00';
    expect(parseInvoiceOcr({text}).supplierName).toBe('');
});
it('uses repeated baseline evidence for reversible turns and respects overrides',()=>{
    for (const turn of [90,180,270]){
        const ctx=createCanvas(420,420).getContext('2d');
        ctx.fillStyle='white';ctx.fillRect(0,0,420,420);
        ctx.translate(210,210);ctx.rotate(-turn*Math.PI/180);
        ctx.fillStyle='blue';
        for(let y=-145;y<=145;y+=40) for(let x=-150;x<150;x+=15)
            ctx.fillRect(x,y,8,x%30===0?-14:-18);
        const p=ctx.getImageData(0,0,420,420), before=p.data.slice();
        const result=processPage(options(p));
        expect(result.metrics.orientation.turn).toBe(turn);
        expect(result.methods).toEqual(['rotate '+turn+' degrees']);
        expect(mapPoint(result.back,mapPoint(result.forward,[12,38]))).toEqual([12,38]);
        expect(result.data[(65*420+60)*4+1]).toBe(255);
        expect(result.data[(64*420+60)*4+1]).toBe(0);
        expect(p.data.every((v,i)=>v===before[i])).toBe(true);
        expect(processPage({...options(p),allowTurn:false}).methods.join()).not.toContain('rotate');
        expect(processPage(options(p,'original')).data).toBeUndefined();
    }
});
