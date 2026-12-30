// Bounded Catmull-Rom interpolation for small magnified fields. Clamp each channel
// to its neighbouring samples to avoid ringing around decimal points and strokes.
function enlargeField(source, context, x, y, width, height, w, h) {
    const input=source.getContext('2d').getImageData(x,y,width,height).data;
    const image=context.createImageData(w,h);
    const kernels=(size,output)=>Array.from({length:output},(_,i)=>{
        const p=(i+.5)*size/output-.5, base=Math.floor(p), t=p-base;
        return {
            indices:[-1,0,1,2].map(k=>Math.min(size-1,Math.max(0,base+k))),
            weights:[-.5*t*(1-t)**2,1-2.5*t*t+1.5*t**3,.5*t+2*t*t-1.5*t**3,-.5*t*t*(1-t)],
        };
    });
    const xs=kernels(width,w), ys=kernels(height,h);
    for(let row=0;row<h;row++) for(let col=0;col<w;col++){
        const a=xs[col], b=ys[row];
        for(let k=0;k<4;k++){
            let v=0, min=255,max=0;
            for(let j=0;j<4;j++) for(let i=0;i<4;i++){
                const pixel=input[(b.indices[j]*width+a.indices[i])*4+k];
                v+=pixel*b.weights[j]*a.weights[i];
                if((j===1||j===2)&&(i===1||i===2)){min=Math.min(min,pixel);max=Math.max(max,pixel);}
            }
            image.data[(row*w+col)*4+k]=Math.min(max,Math.max(min,v));
        }
    }
    context.putImageData(image,0,0);
}

export function cropInvoiceEvidence(source, createCanvas, bounds, enhance = false, enlarge = false, taper = 0) {
    const { left, top, right, bottom } = bounds;
    if (![left, top, right, bottom].every((value) => Number.isFinite(value) && value >= 0 && value <= 100)
        || left >= right || top >= bottom) throw new Error('Choose a valid rectangle within the invoice image.');
    const x = Math.floor(source.width * left / 100);
    const y = Math.floor(source.height * top / 100);
    const width = Math.ceil(source.width * right / 100) - x;
    const height = Math.ceil(source.height * bottom / 100) - y;
    const scale = enlarge ? Math.max(1, Math.min(2, 1800 / Math.max(width, height))) : 1;
    const w = Math.round(width * scale);
    const h = Math.round(height * scale);
    const canvas = createCanvas(w, h);
    const context = canvas.getContext('2d', { willReadFrequently: enhance });
    context.imageSmoothingQuality = 'high';
    if (!Number.isFinite(taper) || Math.abs(taper) > 20) throw new Error('Invalid perspective adjustment.');
    if (!taper && scale>1 && w*h<=180000 && source.getContext) {
        enlargeField(source,context,x,y,width,height,w,h);
    } else if (!taper) {
        context.drawImage(source, x, y, width, height, 0, 0, w, h);
    } else {
        // Rectify a symmetric trapezoid. Positive inset narrows the source top edge.
        const topWidth = 1 - Math.max(taper, 0) / 50;
        const bottomWidth = 1 + Math.min(taper, 0) / 50;
        const project = (t) => t * topWidth / (bottomWidth * (1 - t) + topWidth * t);
        for (let line = 0; line < h; line++) {
            const start = project(line / h);
            const end = project((line + 1) / h);
            const span = width * (topWidth + (bottomWidth - topWidth) * (start + end) / 2);
            context.drawImage(source, x + (width - span) / 2, y + start * height, span, (end - start) * height, 0, line, w, 1);
        }
    }
    if (!enhance) return canvas;

    const pixels = context.getImageData(0, 0, w, h);
    const histogram = new Uint32Array(256);
    const data = pixels.data;
    for (let i = 0; i < data.length; i += 4) {
        const gray = Math.round(.299 * data[i] + .587 * data[i + 1] + .114 * data[i + 2]);
        histogram[gray]++;
    }
    const percentile = (fraction) => {
        let sum = 0;
        return histogram.findIndex((count) => (sum += count) >= w * h * fraction);
    };
    const black = percentile(.02);
    const white = percentile(.98);
    if (white - black >= 24) {
        for (let i = 0; i < data.length; i += 4) {
            // Blend the stretch with the original to retain faint coloured pen strokes.
            for (let channel = i; channel < i + 3; channel++) {
                const stretched = Math.max(0, Math.min(255, (data[channel] - black) * 255 / (white - black)));
                data[channel] = (data[channel] + stretched) / 2;
            }
        }
    }
    // Estimate the paper brightness on a small grid and interpolate smoothly.
    const grid = createCanvas(Math.ceil(w / 64), Math.ceil(h / 64));
    grid.getContext('2d').drawImage(canvas, 0, 0, grid.width, grid.height);
    context.drawImage(grid, 0, 0, w, h);
    const background = context.getImageData(0, 0, w, h).data;
    for (let i = 0; i < data.length; i += 4) {
        const gain = Math.min(1.35, 240 / Math.max(1, background[i], background[i + 1], background[i + 2]));
        if (gain > 1) for (let channel = i; channel < i + 3; channel++) data[channel] *= gain;
    }
    context.putImageData(pixels, 0, 0);
    return canvas;
}

// Local comparison only. Never filter the upload or the independent verification copy.
export function inspectCropTone(canvas, mode) {
    if (!['gray', 'smooth', 'sharp'].includes(mode)) return;
    const { width, height } = canvas;
    const context = canvas.getContext('2d');
    const pixels = context.getImageData(0, 0, width, height);
    const data = pixels.data;
    const stride = width * 4;
    const source = data.slice();
    for (let i = 0; i < data.length; i += 4) {
        if (mode === 'gray') {
            data[i] = data[i + 1] = data[i + 2] = .299 * source[i] + .587 * source[i + 1] + .114 * source[i + 2];
        } else if (i >= stride && i < data.length - stride && i % stride && i % stride < stride - 4) {
            for (let j = i; j < i + 3; j++) {
                const mean = (source[j - stride] + source[j + stride] + source[j - 4] + source[j + 4]) / 4;
                data[j] += (mean - source[j]) * (mode === 'smooth' ? .2 : -.2);
            }
        }
    }
    context.putImageData(pixels, 0, 0);
}
