// All coordinates are pixel edges in the EXIF-oriented raster. No OCR or network dependencies.
export const version = 'invoice-pixels-3';
export const maxPixels = 6000000;
const clamp = (x, lo = 0, hi = 255) => Math.min(hi, Math.max(lo, x));
const quantile = (hist, q) => {
    let left = hist.reduce((a,b) => a+b, 0) * q;
    return hist.findIndex(n => (left -= n) <= 0);
};
const rectangle = (w,h) => [[0,0],[w,0],[w,h],[0,h]];
export function mapPoint(m, [x,y]) {
    const z = m[6]*x + m[7]*y + m[8];
    return [(m[0]*x + m[1]*y + m[2])/z, (m[3]*x + m[4]*y + m[5])/z];
}
function inverse([a,b,c,d,e,f,g,h,i]) {
    return [e*i-f*h,c*h-b*i,b*f-c*e,f*g-d*i,a*i-c*g,c*d-a*f,d*h-e*g,b*g-a*h,a*e-b*d];
}
export function toOriginal(points, matrix, rotation, width, height) {
    return points.map(point => {
        const [x,y] = mapPoint(matrix, point);
        return ({90:[y,height-x],180:[width-x,height-y],270:[width-y,x]})[rotation] || [x,y];
    });
}

// Map the unit square to an ordered quadrilateral, then extend to include the entire photo.
export function geometry(w,h,corners,angle = 0) {
    let forward;
    if (corners) {
        if (corners.length !== 4 || corners.some(([x,y],i) => {
            const [a,b] = corners[(i+1)%4], [c,d] = corners[(i+2)%4];
            return !(x>=0 && x<=w && y>=0 && y<=h && (a-x)*(d-b)-(b-y)*(c-a)>w*h*.22);
        })) throw Error('Check all four page corners.');
        const [[x,y],[a,b],[c,d],[e,f]] = corners;
        const det = (a-c)*(f-d)-(e-c)*(b-d);
        const u = ((x-a+c-e)*(f-d)-(y-b+d-f)*(e-c))/det;
        const v = ((y-b+d-f)*(a-c)-(x-a+c-e)*(b-d))/det;
        const width = Math.max(Math.hypot(a-x,b-y),Math.hypot(c-e,d-f));
        const height = Math.max(Math.hypot(e-x,f-y),Math.hypot(c-a,d-b));
        forward = inverse([(a-x+u*a)/width,(e-x+v*e)/height,x,
            (b-y+u*b)/width,(f-y+v*f)/height,y,u/width,v/height,1]);
    } else {
        const s = Math.sin(angle), c = Math.cos(angle);
        forward = [c,s,0,-s,c,0,0,0,1];
    }
    const frame = rectangle(w,h);
    if (frame.some(([x,y]) => (forward[6]*x+forward[7]*y+forward[8])/forward[8] < .55))
        throw Error('Excessive perspective.');
    const mapped = frame.map(p => mapPoint(forward,p));
    const range = axis => mapped.map(p => p[axis]);
    const left = Math.min(...range(0)), top = Math.min(...range(1));
    const width = Math.ceil(Math.max(...range(0))-left), height = Math.ceil(Math.max(...range(1))-top);
    if (!(width*height <= Math.min(maxPixels,w*h*1.65))) throw Error('Expanded page too large.');
    for (let i=0;i<3;i++) {
        forward[i] -= left*forward[i+6];
        forward[i+3] -= top*forward[i+6];
    }
    return { width,height,forward,back:inverse(forward) };
}
export function warp(src,w,h,frame) {
    const {width,height,back:m}=frame;
    frame.padding=0;
    const out = new Uint8ClampedArray(width*height*4).fill(255);
    for(let y=0;y<height;y++) for(let x=0;x<width;x++) {
        const [xx,yy] = mapPoint(m,[x+.5,y+.5]);
        if(xx<0 || yy<0 || xx>=w || yy>=h) { frame.padding++; continue; }
        const sx=clamp(xx-.5,0,w-1), sy=clamp(yy-.5,0,h-1);
        const i=(Math.floor(sy)*w+Math.floor(sx))*4;
        const right=sx<w-1?4:0, down=sy<h-1?w*4:0;
        const fx=sx%1, fy=sy%1;
        for(let k=0;k<4;k++) out[(y*width+x)*4+k] =
            (src[i+k]*(1-fx)+src[i+right+k]*fx)*(1-fy)
            +(src[i+down+k]*(1-fx)+src[i+right+down+k]*fx)*fy;
    }
    return out;
}

// Robust straight edge fits on the outer silhouette. Require four supported sides and visible margins.
function boundary(gray,w,h,cut) {
    const fit = (n,len,at) => {
        let pts=[];
        for(let i=Math.floor(n*.18);i<n*.82;i+=Math.max(1,Math.floor(n/150))){
            let j=0;
            while(j<len*.28 && at(i,j)<cut) j++;
            if(j>len*.009 && j<len*.28 && at(i,j+2)>=cut) pts.push([i,j]);
        }
        if(pts.length<Math.min(n,150)*.48) return null;
        let m,b;
        for(let pass=0;pass<2;pass++) {
            let x=0,y=0,xx=0,xy=0;
            for(const [i,j] of pts){x+=i;y+=j;xx+=i*i;xy+=i*j;}
            m=(xy*pts.length-x*y)/(xx*pts.length-x*x);
            b=(y-m*x)/pts.length;
            pts=pts.filter(([i,j])=>Math.abs(j-m*i-b)<Math.max(2,len*.004));
        }
        return pts.length>=Math.min(n,150)*.46 && Math.abs(m)<.24 ? [m,b] : null;
    };
    const l=fit(h,w,(y,x)=>gray[y*w+x]), r=fit(h,w,(y,x)=>gray[y*w+w-1-x]);
    const t=fit(w,h,(x,y)=>gray[y*w+x]), b=fit(w,h,(x,y)=>gray[(h-1-y)*w+x]);
    if(!l||!r||!t||!b) return null;
    r[0]*=-1;r[1]=w-r[1];b[0]*=-1;b[1]=h-b[1];
    const cross=([a,c],[d,e])=>{const x=(a*e+c)/(1-a*d);return [x,d*x+e];};
    const corners=[cross(l,t),cross(r,t),cross(r,b),cross(l,b)];
    return corners.every(([x,y])=>x>w*.01&&x<w*.99&&y>h*.01&&y<h*.99)
        ? {corners,distortion:Math.max(Math.abs(l[0]-r[0]),Math.abs(t[0]-b[0]))} : null;
}

// Score horizontal edge projections in three independent bands to reject isolated marks.
function baselines(gray,w,h,delta) {
    const bands=[[],[],[]], stride=Math.max(1,Math.floor(w/600));
    for(let y=2;y<h-2;y++) for(let x=2;x<w-2;x+=stride) {
        const i=y*w+x, band=bands[Math.floor(y*3/h)];
        if(gray[i-w]-gray[i]>delta && band.length<24000) band.push(x,y);
    }
    const angles=[];
    for(const pts of bands) {
        if(pts.length<Math.max(140,w*.6/stride)) continue;
        const rows=new Uint16Array(h+w+8);
        let best=0,zero=0,angle=0,scores=0;
        for(let a=-40;a<=40;a++) {
            rows.fill(0);
            const slope=Math.tan(a*Math.PI/900);
            let score=0;
            for(let i=0;i<pts.length;i+=2) score+=rows[Math.round(pts[i+1]-pts[i]*slope+w*.5)]++;
            if(score>best){best=score;angle=a;}
            if(!a) zero=score;
            scores+=score;
        }
        if(best>scores/81*1.3 && (best>zero*1.16 || !angle)) angles.push(angle);
    }
    angles.sort((a,b)=>a-b);
    const median=angles[Math.floor(angles.length/2)] || 0;
    return angles.filter(a=>Math.abs(a-median)<=2).length>=2 ? median/5 : null;
}

// Nearby letters usually share a baseline more often than a cap line.
// Require agreement across many independent pairs. Ambiguous pages stay as supplied.
function orientation(boxes) {
    const votes=[0,0,0,0];
    for(let axis=0;axis<2;axis++){
        const cross=1-axis;
        boxes.sort((a,b)=>a[axis]-b[axis]);
        for(let i=0;i<boxes.length;i++){
            const a=boxes[i], height=a[cross+2]-a[cross];
            if(height<8) continue;
            for(let j=i+1;j<Math.min(i+80,boxes.length);j++){
                const b=boxes[j], gap=b[axis]-a[axis+2];
                if(gap>height) break;
                if(gap<0) continue;
                const top=Math.abs(a[cross]-b[cross]), bottom=Math.abs(a[cross+2]-b[cross+2]);
                if(Math.max(top,bottom)>height*.48 || Math.min(top,bottom)>1) continue;
                if(Math.abs(top-bottom)>=3) votes[axis+(bottom<top?0:2)]++;
                break;
            }
        }
    }
    const best=Math.max(...votes), index=votes.indexOf(best);
    return {votes,turn:best>=24 && best>=2*votes[(index+2)%4] &&
        best>=1.5*Math.max(votes[(index+1)%4],votes[(index+3)%4]) ? index*90 : 0};
}
function measure(data,w,h,detect) {
    const n=w*h, gray=new Uint8Array(n), hist=new Uint32Array(256);
    const tile=clamp(Math.round(Math.min(w,h)/10),32,128);
    const cols=Math.ceil(w/tile), rows=Math.ceil(h/tile);
    const local=Array.from({length:cols*rows},()=>new Uint32Array(256));
    let sum=0,ink=0;
    for(let i=0;i<n;i++){
        const j=i*4,r=data[j],g=data[j+1],b=data[j+2];
        const v=gray[i]=Math.round((.299*r+.587*g+.114*b)*data[j+3]/255+255-data[j+3]);
        sum+=v;hist[v]++;local[Math.floor(i/w/tile)*cols+Math.floor(i%w/tile)][v]++;
        if(Math.max(r,g,b)-Math.min(r,g,b)>35 && v<200) ink++;
    }
    const bg=local.map(a=>quantile(a,.85));
    const sorted=bg.slice().sort((a,b)=>a-b), white=quantile(hist,.9);
    const contrast=white-quantile(hist,.015), shadow=white-sorted[Math.floor(sorted.length*.09)];
    const delta=clamp(contrast*.18,10,38);
    const heights=new Uint32Array(100), runs=new Uint16Array(w);
    const lines=[],vertical=[],vx=new Uint16Array(w);
    let lap=0,lapSum=0,edge=0,noise=0,block=0,other=0,border=0,components=0,obstruction=0;
    const minInk=clamp(contrast*.4,14,85);
    const mask=new Uint8Array(n);
    for(let y=1;y<h-1;y++){
        let length=0;
        for(let x=1;x<w-1;x++){
            const i=y*w+x,v=gray[i], dx=Math.abs(v-gray[i-1]),dy=Math.abs(v-gray[i-w]);
            const d=4*v-gray[i-1]-gray[i+1]-gray[i-w]-gray[i+w];
            lap+=d*d;
            lapSum+=d;
            if(Math.max(dx,dy)>delta) edge++;
            if(dx<16 && dy<16 && Math.abs(d)>22) noise++;
            if(x%8) other+=dx;else block+=dx;
            if(v<bg[Math.floor(y/tile)*cols+Math.floor(x/tile)]-minInk){
                mask[i]=1;
                if(x<3||y<3||x>=w-3||y>=h-3) border++;
                if(++length===Math.ceil(w*.28)) lines.push(y);
                if(++vx[x]===Math.ceil(h*.15)) vertical.push(x);
            } else {
                length=0;vx[x]=0;
            }
            if(mask[i]||length) runs[x]++;
            else if(runs[x]){
                if(runs[x]<100) heights[runs[x]]++;
                runs[x]=0;
            }
        }
    }
    // Four-connected flood fill, counting components and measuring their bounding boxes.
    const stack=new Int32Array(n);
    const glyphs=[], annotations=[], obstructions=[];
    for(let i=0;i<n;i++){
        if(!mask[i]) continue;
        let count=0,size=1,left=w,right=0,top=h,bottom=0,color=0;
        stack[0]=i;mask[i]=0;
        while(size){
            const j=stack[--size],x=j%w,y=Math.floor(j/w),p=4*j;
            count++;left=Math.min(left,x);right=Math.max(right,x);top=Math.min(top,y);bottom=Math.max(bottom,y);
            if(Math.max(data[p],data[p+1],data[p+2])-Math.min(data[p],data[p+1],data[p+2])>40) color++;
            for(const k of [j+1,j-1,j+w,j-w]) if(mask[k]){stack[size++]=k;mask[k]=0;}
        }
        if(count>=3) components++;
        if(glyphs.length<6000 && count>=12 && Math.min(right-left,bottom-top)>=3 &&
            Math.max(right-left,bottom-top)<75) glyphs.push([left,top,right,bottom]);
        if(color>10 && annotations.length<32) annotations.push([left,top,right+1,bottom+1]);
        if(count>n*.0006 && bottom-top>h*.018 && right-left>w*.012 && count>(right-left)*(bottom-top)*.18 &&
            (left<w*.06||top<h*.06||right>w*.94||bottom>h*.94 ||
                (count>n*.001 && count>(right-left)*(bottom-top)*.62 && right-left<w*.3))) {
            obstruction++;
            if(obstructions.length<16) obstructions.push([left,top,right+1,bottom+1]);
        }
        if(bottom-top>3 && bottom-top<99 && right-left<w*.1) heights[bottom-top+1]+=8;
    }
    const boundaryFit=detect && white>145 ? boundary(gray,w,h,white-38):null;
    const metrics={orientation:detect?orientation(glyphs):0,brightness:sum/n,contrast,white,shadow,localContrast:local.reduce((a,b,i)=>a+bg[i]-quantile(b,.02),0)/local.length,
        laplacian:lap/((w-2)*(h-2))-(lapSum/((w-2)*(h-2)))**2,
        darkFraction:hist.slice(0,12).reduce((a,b)=>a+b)/n,
        brightFraction:hist.slice(244).reduce((a,b)=>a+b)/n,obstructions,
        edges:edge/n,noise:noise/n,blockRatio:7*block/Math.max(1,other),
        clipped:(hist[0]+hist[255])/n,ink,components,characterPx:quantile(heights,.85),
        horizontal:lines.slice(0,256),vertical:vertical.slice(0,256),annotations,
        possibleClipping:border>5 && !boundaryFit,possibleObstruction:!!obstruction,
        skew:detect?baselines(gray,w,h,delta):null,boundary:boundaryFit};
    return {metrics,gray,bg,tile,cols,rows};
}

// Local print inspection only. Sliding column sums keep auxiliary space linear in width.
function thresholdPrint(src,w,h,gray,m) {
    const out=src.slice(), histogram=new Uint32Array(256);
    let sum=0, count=0, partial=0, best=0, split=0;
    for(const v of gray){histogram[v]++;sum+=v;}
    for(let v=0;v<255;v++) {
        count+=histogram[v];partial+=v*histogram[v];
        if(!count||count===gray.length) continue;
        const score=(sum*count-gray.length*partial)**2/(count*(gray.length-count));
        if(score>best){split=v;best=score;}
    }
    const adaptive=m.shadow>18 || m.contrast<85;
    const radius=clamp(Math.round(m.characterPx*1.25),12,42);
    const sums=new Float64Array(w), squares=new Float64Array(w);
    const addRow=(y,sign)=>{
        if(y<0||y>=h) return;
        for(let x=0;x<w;x++){
            const v=gray[y*w+x];
            sums[x]+=v*sign;squares[x]+=v*v*sign;
        }
    };
    if(adaptive) for(let y=0;y<radius;y++) addRow(y,1);
    for(let y=0;y<h;y++){
        let s=0,ss=0;
        if(adaptive){
            addRow(y-radius-1,-1);addRow(y+radius,1);
            for(let i=0;i<Math.min(radius,w);i++){s+=sums[i];ss+=squares[i];}
        }
        for(let x=0;x<w;x++){
            let cutoff=split;
            if(adaptive){
                const start=x-radius-1,end=x+radius;
                if(start>=0){s-=sums[start];ss-=squares[start];}
                if(end<w){s+=sums[end];ss+=squares[end];}
                const n=(Math.min(w-1,end)-Math.max(0,start+1)+1)*
                    (Math.min(h-1,y+radius)-Math.max(0,y-radius)+1);
                const mean=s/n, sd=Math.sqrt(Math.max(0,ss/n-mean*mean));
                cutoff=mean*(1+(m.contrast<65?.045:.12)*(sd/128-1));
            }
            const i=y*w+x, v=gray[i]<=cutoff?0:255;
            out[4*i]=out[4*i+1]=out[4*i+2]=v;
        }
    }
    return {out,methods:[adaptive?'Sauvola local print':'Otsu print']};
}

function enhance(src,w,h,{metrics:m,gray,bg,tile,cols,rows},mode) {
    if(mode==='E') return thresholdPrint(src,w,h,gray,m);
    const out=src.slice(), noisy=m.noise>.018 || m.blockRatio>1.5;
    const gain=m.contrast<120?1.32:1.06;
    const sharpen=!noisy && m.laplacian<350 && m.edges>.009;
    const methods=['local luminance contrast'];
    if(m.shadow>22 || m.white<205) methods.push('reduce shadows');
    if(noisy) methods.push('edge-limited smoothing');
    if(sharpen) methods.push('limited sharpening');
    const at=(x,y)=>bg[clamp(y,0,rows-1)*cols+clamp(x,0,cols-1)];
    for(let y=0;y<h;y++) for(let x=0;x<w;x++){
        const tx=(x+.5)/tile-.5,ty=(y+.5)/tile-.5,a=Math.floor(tx),b=Math.floor(ty);
        const fx=tx-a,fy=ty-b;
        const paper=(at(a,b)*(1-fx)+at(a+1,b)*fx)*(1-fy)+(at(a,b+1)*(1-fx)+at(a+1,b+1)*fx)*fy;
        const i=y*w+x,j=i*4,v=gray[i];
        const high=x&&y&&x<w-1&&y<h-1 ? v-(gray[i-1]+gray[i+1]+gray[i-w]+gray[i+w])/4 : 0;
        // Edge-aware 3x3 Gaussian. Never smooth isolated dots or ink boundaries.
        let detail=sharpen?clamp(high*.24,-5,5):0;
        if(noisy && Math.abs(high)<6 && x && y && x<w-1 && y<h-1) {
            const diagonal=(gray[i-w-1]+gray[i-w+1]+gray[i+w-1]+gray[i+w+1])/4;
            if(Math.abs(diagonal-v)<8) detail=((diagonal-v)*.25-high*.5)*.36;
        }
        const lift=Math.min(m.shadow>50?64:46,Math.max(0,Math.max(m.white,218)-paper)*(m.shadow>50?.78:.65));
        const diff=lift*clamp(v/Math.max(paper,1),0,1)-clamp((paper-v)*(gain-1),0,36)+detail;
        if(mode==='D') {
            out.fill(v+diff,j,j+3);
        } else {
            const low=Math.min(src[j],src[j+1],src[j+2]),highChannel=Math.max(src[j],src[j+1],src[j+2]);
            if(highChannel-low>16 || src[j+3]!==255) continue;
            const shift=clamp(Math.round(diff),-low,255-highChannel);
            for(let k=j;k<j+3;k++) out[k]+=shift;
        }
    }
    return {out,methods};
}
export function processPage({data,width:w,height:h,mode='auto',corners=null,allowTurn=true}) {
    const start=performance.now();
    if(!Number.isInteger(w)||!Number.isInteger(h)||w<8||h<8||w*h>maxPixels||Math.max(w,h)>8192
        ||data?.length!==w*h*4) throw Error('Image outside processing limits.');
    const sample=measure(data,w,h,true), m=sample.metrics, warnings=[];
    const blurred=m.laplacian<Math.max(30,m.contrast**2*.01);
    if(blurred) warnings.push('Soft or faint print. Retake in focus if possible.');
    if(Math.min(w,h)<650 || (m.characterPx && m.characterPx<9)) warnings.push('Small codes may lack detail. Check the original.');
    if(m.shadow>38) warnings.push('Uneven light or shadows. Try even lighting.');
    if(m.brightness<100) warnings.push('Dark image. Increase lighting.');
    if(m.contrast<70) warnings.push(m.brightness>240?'Possible washed-out print. Reduce glare.':'Low contrast. Inspect faded amounts.');
    if(m.possibleClipping) warnings.push('Possible cropped edges. Check header and footer.');
    if(m.possibleObstruction) warnings.push('Possible obstruction. Check covered text and retake with the page flat and clear.');
    if(m.blockRatio>1.5) warnings.push('Possible compression artifacts. Use the original photo.');
    if(!m.horizontal.length && m.vertical.length>=3) warnings.push('Check orientation. Rotate manually if sideways.');
    if(m.boundary?.distortion>.025) warnings.push('Possible perspective distortion. Check corners.');
    if(Math.abs(m.skew)>=.6) warnings.push('Tilted lines detected. Check the prepared page.');
    const result={version,width:w,height:h,metrics:m,warnings,quality:['Good','Fair','Poor','Severely degraded'][Math.min(3,Math.ceil(warnings.length/1.7))],
        methods:[],variant:'A',estimatedBytes:w*h*32,back:[1,0,0,0,1,0,0,0,1]};
    const done=()=>({...result,ms:Math.round(performance.now()-start),
        decision:result.decision || (mode==='original'?'original requested':result.rejected?'preservation checks failed':
            result.data?result.methods.join(', '):'no reliable correction needed')});
    if(mode==='original') return done();
    const analysis=['D','E'].includes(mode);
    // Integer quarter turns retain every channel exactly. Manual rotation takes precedence.
    const turn=m.orientation.turn;
    if(turn && allowTurn && !corners && mode==='auto' && !m.boundary){
        const width=turn===180?w:h,height=turn===180?h:w;
        const forward=turn===90?[0,-1,h,1,0,0,0,0,1]:turn===180?
            [-1,0,w,0,-1,h,0,0,1]:[0,1,0,-1,0,w,0,0,1];
        const frame={width,height,forward,back:inverse(forward)};
        const rotated=warp(data,w,h,frame);
        Object.assign(result,frame,{data:rotated,variant:'B',methods:['rotate '+turn+' degrees']});
        warnings.push('Check automatic rotation against the original. Manual rotation overrides it.');
        return done();
    }
    const quad=corners || (!m.possibleClipping && m.boundary?.distortion>.025 ? m.boundary.corners:null);
    const skew=Math.abs(m.skew)>=.6 && Math.abs(m.skew)<8;
    const geometric=!analysis && (quad||skew);
    // Sparse pages can have a flat 1.5th percentile despite sharp individual glyphs.
    // Low high-frequency energy relative to the available contrast indicates
    // defocus. Avoid making already soft glyphs look more authoritative.
    const defocused=m.laplacian<Math.max(3,m.contrast**2*.01) && m.shadow<=32;
    const tonal=!defocused && m.edges>.003 && m.characterPx>=9 && !m.boundary && (m.shadow>32 ||
        m.white<205 || m.laplacian<200 && (m.contrast<90 || blurred) || m.blockRatio>1.5 || m.noise>.08);
    if(!geometric&&!tonal&&!analysis) {
        if(defocused) result.decision='insufficient stroke detail';
        return done();
    }
    let candidate, padding=0;
    if(geometric){
        try {
            const g=geometry(w,h,quad,m.skew*Math.PI/180);
            candidate=warp(data,w,h,g);
            padding=g.padding/(g.width*g.height);
            Object.assign(result,{width:g.width,height:g.height,back:g.back,forward:g.forward});
            result.methods.push(quad?'full-frame perspective':'deskew');
        } catch {
            result.decision='unsafe geometry';
            warnings.push('Unreliable corners or excessive expansion. Original retained.');
            return done();
        }
    } else {
        const {out,methods}=enhance(data,w,h,sample,mode);
        candidate=out;result.methods=methods;
    }
    const after=measure(candidate,result.width,result.height,!!geometric).metrics;
    result.comparison=after;
    const safe=after.edges>=m.edges*.78 && after.edges<=m.edges*1.36 &&
        after.components>=m.components*.86 && after.components<=m.components*1.14+1 &&
        after.ink>=m.ink*.88 && after.clipped-padding<= (1-padding)*(m.clipped+.035) && after.noise<=m.noise*1.4+.006 &&
        after.characterPx>=m.characterPx*.72 && (geometric || (after.horizontal.length>=m.horizontal.length*.85 &&
        after.vertical.length>=m.vertical.length*.85));
    // Expansion adds white margins, so a dark outside contour may no longer be detectable.
    const perspectiveImproved = quad && (corners || !after.possibleClipping && (after.boundary
        ? after.boundary.distortion<m.boundary.distortion*.5
        : after.laplacian>=m.laplacian*.55 && after.localContrast>=m.localContrast*.95 && after.shadow<m.shadow*.5));
    const useful=geometric ? (quad?perspectiveImproved:
        after.skew!=null && Math.abs(after.skew)<Math.abs(m.skew)*.5) : (after.localContrast>m.localContrast*1.04 || after.shadow<m.shadow*.8 || after.noise<m.noise*.78);
    const slow=performance.now()-start>9500;
    if(!analysis && (!safe || !useful || slow)) {
        if(slow) result.decision='processing time limit';
        if (quad) warnings.push('Perspective correction did not pass quality checks. Original retained.');
        result.rejected=result.methods; result.methods=[];
        Object.assign(result,{width:w,height:h,back:[1,0,0,0,1,0,0,0,1],forward:undefined});
        return done();
    }
    result.data=candidate;result.variant=analysis?mode:geometric?'B':'C';
    return done();
}
