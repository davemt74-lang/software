// Private test stock. Code material is transient and stays out of previews,
// inventory receipts, analytics and browser storage. PDFs contain secrets.
'use strict';
(() => {
    // Use the asset's install path for the inert sample QR on either host.
    const sampleClaimURL=new URL('../../vp3-claim.php',document.currentScript.src).href;
    const $ = (root, name) => root.querySelector('[data-prod="'+name+'"]');
    const escape = s => String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const hex = bytes => Array.from(bytes,b=>b.toString(16).padStart(2,'0')).join('');
    const request = () => hex(crypto.getRandomValues(new Uint8Array(16)));
    const serial = n => String(n).padStart(3,'0');
    const formats = {qr:'QR cards',usb:'USB + sealed QR',collector:'Collector USB'};
    const paperPoints = {letter:[612,792],a4:[595.276,841.890]};
    const accent = {sage:'#cafa82',iris:'#c9b9ff',sand:'#ffbd98',paper:'#ffffff'};
    function ensure(ok, message) { if (!ok) throw Error(message); }
    function choice(label,name,options) {
        return `<label>${label}<select data-prod="${name}">${Object.entries(options).map(([v,s])=>
            `<option value="${escape(v)}">${escape(s)}</option>`).join('')}</select></label>`;
    }
    const input = (text,name,value='',type='text',attr='')=>
        `<label>${text}<input type="${type}" data-prod="${name}" value="${escape(value)}" ${attr}></label>`;
    const check = (text,name)=>`<label class="check"><input type="checkbox" data-prod="${name}">${text}</label>`;
    const button = (label,action,primary=false)=>
        `<button type="button" data-do="${action}" class="${primary?'primary':''}">${label}</button>`;
    function download(blob,name) {
        const a=document.createElement('a');
        a.href=URL.createObjectURL(blob);
        a.download=name;
        document.body.append(a);
        a.click();
        a.remove();
        setTimeout(()=>URL.revokeObjectURL(a.href),60000);
    }

    // Portrait sheets. Half-inch of combined gutters and cut marks must
    // never shrink a QR module or its four-module blank surround.
    function layout(paper,up,count) {
        ensure(Object.hasOwn(paperPoints,paper) && Number.isInteger(up) && up>=4 && up<=8 &&
            Number.isInteger(count) && count>=1 && count<=Math.ceil(100/up)*up,'Choose 4–8 positions and 1–100 cards.');
        const [width,height]=paperPoints[paper], rows=Math.ceil(up/2);
        const w=(width-54-18)/2,h=(height-54-18*(rows-1))/rows;
        return {width,height,w,h,up,pages:Math.ceil(count/up),
            at:i=>({x:27+(i%2)*(w+18),y:height-27-h-Math.floor(i/2)*(h+18)})};
    }

    function draw(card,design,proof=false) {
        const {w,h}=layout(design.paper,design.up,1);
        const canvas=document.createElement('canvas');
        const scale=4;
        canvas.width=Math.round(w*scale);
        canvas.height=Math.round(h*scale);
        const g=canvas.getContext('2d',{alpha:false});
        g.scale(scale,scale);
        const color=accent[design.color]||accent.sage;
        g.fillStyle='#162021';g.fillRect(0,0,w,h);
        const end=h-(card.voucher?49:38);
        const dim=Math.min(111,end-24);
        const left=design.side==='left';
        const qx=left?10:w-10-dim;
        const qy=Math.floor((end-dim)/2);
        const x=left?qx+dim+10:11;
        const max=w-32-dim;
        function line(text,dx,dy,width,pt,bold=false,ink='#fff',family='sans-serif') {
            g.fillStyle=ink;
            g.font=(bold?'bold ':'')+pt+'px '+family;
            let s=String(text||'');
            if(g.measureText(s).width>width) {
                while(s && g.measureText(s+'…').width>width) s=s.slice(0,-1);
                s+='…';
            }
            g.fillText(s,dx,dy);
        }
        if (design.art) {
            const a=design.art;
            const r=Math.max(w/a.width,end/a.height),dw=a.width*r,dh=a.height*r;
            g.drawImage(a,(w-dw)/2,(end-dh)/2,dw,dh);
            g.fillStyle='rgba(7,10,12,.74)';g.fillRect(0,0,w,end);
        } else {
            g.strokeStyle='#304343';g.lineWidth=.65;
            for (let r=12;r<300;r+=6) {
                g.beginPath();g.arc(w*.55,-h*.1,r,0,Math.PI*2);g.stroke();
            }
        }
        line(proof?'TEST   /   PROOF':'VP3   /   PRIVATE TEST',x,17,max,8,true,color);
        const top=end/2-13;
        line(design.artist,x,top-6,max,9,false,color);
        line(design.title,x,top+11,max,13,true);
        line(card.restore?'Open with your listener backup':design.instruction,x,top+26,max,8.5);
        line(card.serial+'   ·   '+card.insert,x,end-10,max,7.6,true,color,'monospace');

        // Rasterize in integral output pixels at 288 dpi. No external QR API.
        const qr=window.qrcode(0,'Q');
        ensure(/^https?:\/\/[\x21-\x7e]+#[\x21-\x7e]+$/.test(card.url),'Choose an ASCII issuer address.');
        qr.addData(card.url,'Byte');
        qr.make();
        const n=qr.getModuleCount();
        const px=Math.floor(dim*scale/(n+8));
        ensure(px>=4,'The issuer address needs a larger card. Use 4 per page.');
        const box=px*(n+8);
        const ox=Math.round((qx+dim/2)*scale-box/2);
        const oy=Math.round((qy+dim/2)*scale-box/2);
        g.save();g.resetTransform();
        g.fillStyle='#fff';g.fillRect(ox,oy,box,box);
        g.fillStyle='#000';
        for(let row=0;row<n;row++) for(let col=0;col<n;col++) {
            if(qr.isDark(row,col))g.fillRect(ox+(col+4)*px,oy+(row+4)*px,px,px);
        }
        g.restore();
        g.fillStyle=color;g.fillRect(0,end,w,h-end);
        line(proof?'TEST PROOF · No active claim':card.restore?'Restore the original listener · No new claim':'Internet required to claim and download',10,end+11,w-20,8,true,'#0b1614');
        // Preserve case and punctuation exactly, including manual entry.
        const half=Math.ceil(card.code.length/2);
        g.fillStyle='#0b1614';g.font='bold 8.5px monospace';
        g.fillText(card.code.slice(0,half),10,end+22,w-20);
        g.fillText(card.code.slice(half),10,end+32,w-20);
        if(card.voucher) g.fillText('Service · '+card.voucher,10,end+43,w-20);
        return canvas;
    }

    // Produce a real local PDF with a fixed media box, one image per occupied
    // cell and vector crop marks in the gutters. No document scripts or URLs.
    async function sheets(cards,design,proof=false,progress=()=>{}) {
        const {width,height,w,h,pages,up,at}=layout(design.paper,design.up,cards.length);
        const output=[],offsets=[0],ascii=new TextEncoder();
        let bytes=0;
        function append(value) {
            const data=typeof value==='string'?ascii.encode(value):value;
            output.push(data); bytes+=data.length;
        }
        function obj(n,value){offsets[n]=bytes;append(n+' 0 obj\n'+value+'\nendobj\n');}
        function stream(n,attrs,data) {
            offsets[n]=bytes;
            append(n+' 0 obj\n<< '+attrs+' /Length '+data.length+' >>\nstream\n');
            append(data);append('\nendstream\nendobj\n');
        }
        append('%PDF-1.4\n');
        obj(1,'<< /Type /Catalog /Pages 2 0 R >>');
        const refs=Array.from({length:pages},(_,i)=>(3+i*2)+' 0 R').join(' ');
        obj(2,'<< /Type /Pages /Count '+pages+' /Kids [ '+refs+' ] >>');
        for(let p=0;p<pages;p++) {
            let map='',content='0.35 w 0.2 G\n';
            for(let i=0;i<up && p*up+i<cards.length;i++) {
                const j=p*up+i;
                if(!cards[j]) continue;
                const canvas=draw(cards[j],design,proof);
                const photo=await new Promise(resolve=>canvas.toBlob(resolve,'image/jpeg',.99));
                ensure(photo && photo.type==='image/jpeg','Print rendering is unavailable in this browser.');
                const index=Math.max(3+pages*2,offsets.length);
                stream(index,`/Type /XObject /Subtype /Image /Width ${canvas.width} /Height ${canvas.height} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode`,new Uint8Array(await photo.arrayBuffer()));
                canvas.width=canvas.height=1;
                const {x,y}=at(i);
                map+=`/I${i} ${index} 0 R `;
                content+=`q ${w} 0 0 ${h} ${x} ${y} cm /I${i} Do Q\n`;
                for(const [xx,sx] of [[x,-1],[x+w,1]]) for(const [yy,sy] of [[y,-1],[y+h,1]]) {
                    content+=`${xx+sx*2} ${yy} m ${xx+sx*7} ${yy} l S ${xx} ${yy+sy*2} m ${xx} ${yy+sy*7} l S\n`;
                }
                progress(j+1,cards.length);
            }
            stream(4+2*p,'',ascii.encode(content));
            obj(3+2*p,`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${width} ${height}] /Resources << /XObject << ${map}>> >> /Contents ${4+2*p} 0 R >>`);
        }
        const xref=bytes;
        append('xref\n0 '+offsets.length+'\n0000000000 65535 f \n');
        for(const n of offsets.slice(1)) append(String(n).padStart(10,'0')+' 00000 n \n');
        append(`trailer\n<< /Root 1 0 R /Size ${offsets.length} >>\nstartxref\n${xref}\n%%EOF\n`);
        return new Blob(output,{type:'application/pdf'});
    }

    async function checkBytes(file,expected) {
        if (file.size!==expected.bytes) return {digest:'',bytes:file.size};
        const {streamHash}=await import('../vp3m/stream-hash.mjs');
        const hash=streamHash(file.size);
        for(let at=0;at<file.size;at+=1048576) {
            hash.update(new Uint8Array(await file.slice(at,at+1048576).arrayBuffer()));
        }
        return {digest:hex(hash.digest()),bytes:file.size};
    }

    async function writeBlankDrive(handle,card,blob,label) {
        // Browsers cannot detect drive type, true free space or safe ejection.
        // Require an operator check on every target. Do not format, delete or
        // truncate existing data. A failed write is a held job until inspected.
        ensure(handle.kind==='directory' && handle.name && handle.name===label &&
            !/^(windows|users|system|program files|macintosh hd|home|etc|root|var|[a-c]:[\\/]?)$/i.test(label),
            'Volume label mismatch or unsafe target. Check the card.');
        ensure((await checkBytes(blob,card)).digest===card.digest,'Source integrity check failed. Hold this attempt.');
        for await(const entry of handle.values()) throw Error('The selected folder is occupied. Leave its contents intact and choose a blank card.');
        const filename='VP3-'+card.serial+'-'+card.unit+'.vp3';
        const file=await handle.getFileHandle(filename,{create:true});
        ensure((await file.getFile()).size===0,'The target has changed. Stop and inspect this card.');
        const writable=await file.createWritable({mode:'exclusive',keepExistingData:true});
        try {
            ensure((await file.getFile()).size===0,'This file is already in use. Stop and inspect the card.');
            await writable.write(blob);
            await writable.close();
        } catch(error) {
            try {await writable.abort();} catch {}
            throw error;
        }
        const reopened=await handle.getFileHandle(filename);
        ensure(await file.isSameEntry(reopened),'The card changed. Inspect it before continuing.');
        return reopened.getFile();
    }

    async function mount(container,ctx) {
        const root=document.createElement('section');
        const loading=document.createElement('div');
        loading.setAttribute('role','status');
        container.replaceChildren(loading);
        root.classList.add('vp-prod');
        const stationKey='vp3-test-production-station';
        let station;
        try {
            station=sessionStorage.getItem(stationKey)||request();
            sessionStorage.setItem(stationKey,station);
        } catch {
            loading.textContent='Enable private tab storage to resume active card jobs.';
            return;
        }
        let selected=null, pending=null, prepared=null, designArt=null, busy=false;
        let proofed=false, applied=false, locked=false;
        const requests=new Map();
        const field=name=>$(root,name);
        const value=name=>field(name)?.value.trim()||'';
        const checked=name=>!!field(name)?.checked;
        const req=key=>{
            if(!requests.has(key)) requests.set(key,request());
            return requests.get(key);
        };
        const slug=r=>r.id.slice(0,7).toUpperCase();
        const info=(msg,error=false)=>{
            field('result').textContent=msg;
            field('result').classList.toggle('prod-bad',error);
            ctx.status(msg,error);
        };
        const proofBase=ctx.claimBase||sampleClaimURL;
        const specimen=i=>({serial:'SAMPLE-'+serial(i+1),insert:'NONVALID00',
            code:'SAMPLE-ONLY'.padEnd(65,'X'),url:proofBase+'#'+'proof'.padEnd(65,'X'),
            voucher:(selected?.run.kind||value('kind'))==='usb'?'TEST-VOUCHER':null});
        root.innerHTML=`<div class="row"><h2>Physical copies</h2><small>Private test stock</small></div>
          <div class="prod-panel">
            <div class="prod-fields">
              ${choice('Format','kind',formats)}
              ${input('Number of copies','quantity','1','number','min="1" max="100" step="1"')}
            </div>
            <p data-prod="terms"></p>
            <p>Test the finished album on the intended reader. Keep exposed or returned cards out of new stock. For a handed-over USB or QR card, record damage under Orders first. Return here to replace its original position after independent recipient approval. Sealed collector kits require separate support.</p>
            ${check('Include an artist-approved numbered issue in each encrypted copy, signed by the test distributor.','numbered')}
            ${check('I confirm this frozen edition, quantity and handling terms.','approved')}
            <div class="buttons">${button('Create print run','create',true)}${button('Refresh stock','reload')}</div>
          </div>
          <div class="prod-panel" data-prod="runs"></div>
          <div data-prod="result" role="status"></div>
          <section data-prod="designer" class="prod-panel">
            <div class="row"><h3>Card design</h3><small>Proof only · No live claim</small></div>
            <div class="prod-design">
              <div class="prod-fields">
                ${choice('Paper','paper',{letter:'US Letter',a4:'A4'})}
                ${choice('Cards per page','up',{4:4,5:5,6:6,7:7,8:8})}
                ${input('Title','album',ctx.offer.title,'text','maxlength="60"')}
                ${input('Artist','artist',ctx.offer.artist,'text','maxlength="60"')}
                ${choice('Accent','color',{sage:'Sage',iris:'Iris',sand:'Apricot',paper:'White'})}
                ${choice('QR position','side',{right:'Right',left:'Left'})}
                ${input('Scan instruction','instruction','Scan to claim your copy','text','maxlength="45"')}
                ${input('Optional artwork','art','','file','accept="image/jpeg,image/png"')}
              </div>
              <div><div data-prod="sample"></div><small data-prod="paper-info"></small></div>
            </div>
            <p>Print at actual size. Trim along the marks and verify the scan on a test card. Keep each code concealed until handoff.</p>
            ${button('Download test sheet','proof')}
            ${check('I checked a test print, can use this artwork and will keep all inserts private.','checked')}
          </section>
          <section data-prod="active"></section>
          <section data-prod="slots"></section>`;

        function terms() {
            const kind=value('kind');
            field('terms').textContent=kind==='collector'
                ? 'Offline collector test. Each sealed credential opens one matched file without online activation. A complete duplicate also plays. No QR, replacement code or return to stock.'
                : kind==='usb'
                ? 'One blank USB and one concealed QR insert share a single online claim. Never include the claim secret on the drive.'
                : 'Each concealed QR grants one online claim after confirmed handoff. A proof sheet uses no stock.';
            field('approved').checked=false;
            field('designer').hidden=(selected?.run.kind||kind)==='collector';
        }
        function design() {
            return {title:value('album'),artist:value('artist'),paper:value('paper'),up:Number(value('up')),
                color:value('color'),side:value('side'),instruction:value('instruction'),art:designArt};
        }
        function sample() {
            if(field('designer').hidden) return;
            const cfg=design(),qty=selected?.run.quantity||Number(value('quantity'));
            const {w,h,pages}=layout(cfg.paper,cfg.up,Number.isInteger(qty)&&qty>0&&qty<=100?qty:1);
            field('sample').replaceChildren(draw(specimen(0),cfg,true));
            field('paper-info').textContent=`${pages} ${pages===1?'sheet':'sheets'} · ${+(w/72).toFixed(3)} × ${+(h/72).toFixed(3)} in · 100% scale`;
        }
        function canPrint() {
            ensure(proofed && checked('checked'),'Download and check a plain-paper proof before printing any inserts.');
        }
        function changedDesign() {
            proofed=false;
            field('checked').checked=false;
            sample();
        }
        // Render offscreen until both the list and any selected run are ready.
        // A late response must never erase an approval the operator just gave.
        async function load(id) {
            loading.textContent='Loading print runs…';
            try {
                await readStock(id);
            } catch (error) {
                // A failed refresh must not leave stale stock or approvals usable.
                root.replaceWith(loading);
                loading.textContent='Print runs are unavailable. ';
                const retry=document.createElement('button');
                retry.type='button';
                retry.textContent='Retry loading stock';
                retry.onclick=()=>work(async()=>{
                    await load(id);
                    info('Stock refreshed. Check the selected run before continuing.');
                });
                loading.append(retry);
                throw error;
            }
            loading.replaceWith(root);
        }
        async function readStock(id) {
            const {runs}=await ctx.api('runs');
            field('runs').innerHTML=runs.length?choice('Resume a run','resume-run',Object.fromEntries(runs.map(r=>
                [r.id,slug(r)+' · '+formats[r.kind]+' · '+r.quantity+' reserved positions'])))
                :'<small>Your first print run will appear here.</small>';
            if(runs.length) {
                field('resume-run').value=id&&runs.some(r=>r.id===id)?id:runs[0].id;
                selected=await ctx.api('get',{run:value('resume-run')});
            } else selected=null;
            terms();changedDesign();stock();
        }
        function stock() {
            const area=field('slots');
            if(!selected){area.replaceChildren();return;}
            const {run,slots}=selected;
            const counts=Object.entries(run.counts).map(([k,n])=>`<span><b>${n}</b> ${escape(k)}</span>`).join('');
            const row=(c,i)=>{
                const disabled=pending||!run.current?'disabled':'';
                const print=(c.state==='pending' && run.kind==='qr') || (c.state==='ready' && run.kind!=='collector') ||
                    (c.state==='quarantine' && run.kind!=='collector' && (run.kind==='qr'||c.verified));
                const write=run.kind!=='qr' && (c.state==='pending'||(c.state==='quarantine' && run.kind==='usb'));
                const job=c.job && slots.findIndex(v=>v.job===c.job)===i;
                return `<article class="prod-line"><label>${print?`<input type="checkbox" data-cell="${c.slot}" ${disabled}>`:''}
                  <b>${slug(run)}-${serial(c.slot)}</b> · ${escape(c.state)} <small>· ${c.attempts} attempts</small></label>
                  <div class="buttons">
                    ${job?button('Resume','resume:'+c.slot):''}
                    ${write?button(c.state==='pending'?'Start writing':'Retry drive','start:'+c.slot):''}
                    ${c.state==='pending'&&!c.attempts?button('Cancel slot','cancel:'+c.slot):''}
                    ${job||c.state==='ready'?button('Hold','hold:'+c.slot):''}
                  </div>
                  ${c.repair&&!job?`<details><summary>Replace damaged card</summary>
                    <p>Order ${escape(c.repair)} · Unit ${escape(c.unit)}</p>
                    <p>Have the private operator verify the original recipient and their consent. Keep the damaged card out of stock. Never ask for the listener’s receipt, secret or files.</p>
                    ${input('One-use card service approval','approval-'+c.slot,'','password','autocomplete="off" spellcheck="false" maxlength="64"')}
                    ${check('I secured the original card and all exposed inserts for disposal.','custody-'+c.slot)}
                    ${button('Begin same-unit replacement','repair:'+c.slot,true)}</details>`:''}</article>`;
            };
            area.innerHTML=`<div class="prod-panel"><div class="row"><h3>${slug(run)} · ${formats[run.kind]}</h3>
              ${button('Download receipt','report')}</div><div class="prod-counts">${counts}<span><b>${run.quantity}</b> total</span></div>
              ${run.certificate ? (run.certificate.closed ?
                `<p>Signed issue count · ${run.certificate.issued} of ${run.quantity} released. Sales and claims are counted separately.</p>
                <a download="Signed-run.vp3c" href="data:application/octet-stream;base64,${escape(run.certificate.statement)}">Save private signed count</a>
                <small>Statement SHA-256 · ${escape(run.certificate.fingerprint)}</small>` :
                `<p>Numbered issue · Resolve every position before closing.</p>${button('Sign final count','close-press')}`) : ''}
              ${!run.current?'<p>Return to the original approved edition to finish this run.</p>':''}
              <div data-prod="controls">
              ${run.kind==='collector'?'':`<p>Choose only the cells you are printing. For replacements, account for every spoiled drive and insert first.</p>
                ${check('I have inspected the originals, control the affected stock and accounted for all spoiled media.','control')}
                <div class="buttons">${run.kind==='qr'?button('Select pending','select')+button('Print selected','print',true):''}
                ${button('Replace selected inserts','reprint')}</div>`}
              <div class="prod-grid">${slots.map(row).join('')}</div></div></div>`;
            field('controls').inert=!!pending||!run.current;
        }
        function jobParams() {
            return {station,job:pending.job,signature:pending.signature};
        }
        async function printable(cards,proof) {
            const pdf=await sheets(cards,design(),proof,(i,n)=>info(`Rendering ${i} of ${n}${proof?' proof cells':' private inserts'}…`));
            download(pdf,proof?'VP3-proof.pdf':'VP3-private-'+pending.job.slice(0,8)+'.pdf');
            return pdf;
        }
        function showJob() {
            const area=field('active');
            field('runs').inert=!!pending;
            field('kind').closest('.prod-panel').inert=!!pending;
            if(!pending){area.replaceChildren();return;}
            const card=pending.cards[0],batch=pending.mode!=='write',kit=pending.kind==='collector';
            const label=batch?`${pending.cards.length} private inserts`:`Card ${serial(card.slot)} of ${selected.run.quantity}`;
            const release=pending.repair?check('I checked the original recipient and am handing over this replacement only.','recipient-checked'):'';
            let body='';
            if(batch) {
                body=`<p>Compare the trimmed cards to these serials. Conceal the QR and manual code together. Protect or destroy the PDF after use.</p>
                    <details><summary>Sheet map</summary><div class="prod-map">${pending.cards.map(c=>escape(c.serial+' · '+c.insert)).join('<br>')}</div></details>
                    ${button('Download private PDF','pdf',true)}
                    ${release||input('Spoiled positions, separated by commas','spoiled')}
                    ${check('I matched every usable insert and quarantined any spoiled cells.','matched')}
                    <div class="buttons">${button(pending.repair?'Complete replacement handoff':'Confirm printed stock','confirm',true)}${button('Discard this print','abort')}</div>`;
            } else if(pending.verified) {
                body=`<p>The complete read-back matched. Safely remove the USB, then compare its serial with the sealed insert. Do not scan the private claim.</p>
                    ${kit?`<p>Label the sealed collector insert with ${escape(card.insert)}.</p>`:''}
                    ${input('Public insert reference','insert','','text','autocomplete="off" maxlength="10"')}
                    ${check('I safely ejected the card, matched the sealed insert and retained custody.','ejected')}
                    ${kit?check('I checked the offline reader and sealed the matching credential separately.','sealed'):''}
                    ${release}${button(pending.repair?'Complete replacement handoff':'Mark ready','finish',true)}`;
            } else {
                const expected=prepared?.bytes||card.bytes||ctx.offer.bytes;
                body=`<p>${escape(card.serial)} · ${Number(expected).toLocaleString()} bytes ${kit&&!prepared?'estimated':'required'}.
                    Use a new blank removable USB. Verify the volume and available space in your operating system. Browsers cannot identify a physical drive or eject it.</p>
                    ${!locked?`<div class="prod-fields">
                        ${input('Volume label','volume')}
                        ${input('Available bytes','capacity','','number','min="1" step="1"')}
                    </div>
                    ${check('I checked the blank, writable USB and confirmed the selected volume is safe.','safe')}
                    <div class="buttons">${kit?button('Prepare collector kit','collector',true):
                        button('Print sealed insert','pdf')+(window.showDirectoryPicker?button('Select USB and write','write',true):'')+button('Download for manual copy','manual')}</div>`
                    :'<p>Inspect the existing attempt. Never write a second drive while its status is uncertain.</p>'}
                    <p>${kit?'Copy the personal file and offline reader, then seal the credentials separately.':'For manual transfer, copy only the verified .vp3 file. Keep the printed service voucher with its private insert.'}
                    Close the file, reinsert the same drive and select the written file below.</p>
                    ${input('Read back the .vp3 from the USB','readback','','file','accept=".vp3"')}
                    ${button('Verify written file','verify',true)}`;
            }
            area.innerHTML=`<div class="prod-panel prod-job"><div class="row"><h3>${label}</h3>
                <small>Attempt ${escape(pending.job.slice(0,8))}</small></div>
                ${pending.repair?`<p>Replacement · ${escape(card.serial)} · Order ${escape(pending.repair)}. ${card.restore?'Only the existing listener can recover this album.':'The new insert activates only at handoff.'} Never return this card to stock. If a write was interrupted, verify the existing copy or hold the job for inspection.</p>`:''}
                ${body}<div class="buttons">${button('Pause','pause')}${button('Hold for inspection','interrupt')}</div></div>`;
        }
        async function complete(next,message) {
            pending=prepared=null;applied=locked=false;
            showJob();
            if(next){selected=next;stock();}
            else await load(selected.run.id);
            await ctx.refresh();
            info(message);
        }
        async function verify(file) {
            const card=pending.cards[0];
            ensure(file,'Select the file from the written card.');
            const expected=prepared||card;
            info('Verifying every byte of the selected file…');
            const result=await checkBytes(file,{bytes:expected.bytes||file.size});
            const {verified}=await ctx.api('verify',{...jobParams(),...result});
            if(!verified) return complete(null,'Read-back failed. This position is quarantined.');
            pending.verified=true;
            showJob(); info('Read-back matched. Eject the card and compare its insert.');
        }

        function selectedCells() {
            return [...root.querySelectorAll('[data-cell]:checked')].map(el=>Number(el.dataset.cell));
        }
        function preflight() {
            const bytes=Number(value('capacity'));
            ensure(value('volume') && checked('safe') && Number.isSafeInteger(bytes) &&
                bytes>=(pending.cards[0].bytes||ctx.offer.bytes),'Verify the blank drive and space available for this file.');
            ensure(pending.kind==='collector'||applied,'Print and protect the matching insert before copying the USB.');
            ensure(!locked,'Inspect the existing attempt before continuing.');
        }
        async function operate(action,index) {
            const run=selected?.run.id;
            const c=selected?.slots[index-1];
            if(action==='create') {
                const quantity=Number(value('quantity')),kind=value('kind');
                ensure(checked('approved')&&Number.isInteger(quantity)&&quantity>=1&&quantity<=100,'Confirm a quantity of 1–100 whole copies.');
                const numbered=checked('numbered');
                const key=kind+'/'+quantity+'/'+numbered;
                const result=await ctx.api('create',{quantity,kind,numbered,approved:true,collectorTerms:kind==='collector',request:req(key)});
                requests.delete(key);
                await load(result.run.id);
                info(`Reserved ${quantity} numbered positions for this edition.`);
            } else if(action==='close-press') {
                if(!confirm('Sign the final verified count? Canceled positions remain unavailable. Nothing will be published.')) return;
                await ctx.api('close-press',{run,approved:true});
                await load(run);
            } else if(action==='reload') {
                await load(run);
            } else if(action==='proof') {
                await printable(Array.from({length:Number(value('up'))},(_,i)=>specimen(i)),true);
                proofed=true;
                info('Harmless proof created. Check dimensions, trim and scanning before use.');
            } else if(action==='select') {
                for(const node of root.querySelectorAll('[data-cell]')) node.checked=selected.slots[Number(node.dataset.cell)-1].state==='pending';
            } else if(action==='report') {
                const report=await ctx.api('report',{run});
                download(new Blob([JSON.stringify(report,null,2)],{type:'application/json'}),'VP3-stock-'+slug(selected.run)+'.json');
                info('Stock receipt saved without claim credentials.');
            } else if(action==='start'||action==='print'||action==='reprint'||action==='resume'||action==='repair') {
                if(action==='resume') {
                    pending=await ctx.api('resume',{station,job:c.job});
                } else if(action==='repair') {
                    canPrint();
                    const custody=checked('custody-'+index);
                    const approval=value('approval-'+index);
                    ensure(custody && /^[a-f0-9]{64}$/.test(approval),'Check the service approval and secure the originals first.');
                    field('approval-'+index).value='';
                    const key=run+'/repair/'+c.unit;
                    try {
                        pending=await ctx.api('repair',{run,station,request:req(key),proof:true,custody,approval,unit:c.unit,order:c.repair});
                    } catch(error) {
                        // A lost response may have committed. Recover the same
                        // job through its station instead of starting a new one.
                        await load(run);
                        throw error;
                    } finally {requests.delete(key);}
                } else {
                    const write=action==='start';
                    if(!write||selected.run.kind==='usb') canPrint();
                    const slots=write?[index]:selectedCells();
                    ensure(slots.length,'Select at least one eligible position.');
                    const controlled=checked('control');
                    const key=[run,action,...slots].join('/');
                    pending=await ctx.api(action,{run,station,request:req(key),proof:true,custody:controlled,controlled,
                        ...(write?{slot:index}:{slots})});
                    requests.delete(key);
                }
                applied=false;
                locked=action==='resume' && pending.mode==='write' && pending.kind!=='collector';
                prepared=null;
                selected=await ctx.api('get',{run});
                stock();showJob();
                field('active').scrollIntoView({block:'nearest'});
                info('Check the signed assignment. Finish or hold the job before moving on.');
            } else if(action==='pdf') {
                canPrint();
                let cards=pending.cards;
                if(pending.mode==='reprint') {
                    // Keep selected cells in their original position on the sheet.
                    const up=Number(value('up')),pages=new Map();
                    for(const card of cards) {
                        const p=Math.floor((card.slot-1)/up);
                        if(!pages.has(p)) pages.set(p,Array(up).fill(null));
                        pages.get(p)[(card.slot-1)%up]=card;
                    }
                    cards=[...pages.values()].flat();
                }
                await printable(cards,false);
                applied=true;
                info('Private PDF prepared. Keep every code concealed. Confirm only after counting the printed cards.');
            } else if(action==='confirm') {
                ensure(applied && checked('matched'),'Print the private sheet, then inspect and match its inserts.');
                const spoiled=value('spoiled')?value('spoiled').split(',').map(Number):[];
                const repair=pending.repair;
                const result=await ctx.api('confirm',{...jobParams(),spoiled,matched:true,custody:true,
                    ...(repair?{recipientChecked:checked('recipient-checked')}:{})});
                await complete(result,repair?'Replacement handed over on the same order.':'Usable stock confirmed. Spoiled positions are on hold.');
            } else if(action==='abort') {
                if(!confirm('Have you destroyed all copies of this unfinished print, including its saved PDF?')) return;
                await complete(await ctx.api('abort',{...jobParams(),destroyed:true}),'Print discarded. Check the updated stock before continuing.');
            } else if(action==='write'||action==='manual'||action==='collector') {
                preflight();
                const card=pending.cards[0];
                if(action==='collector') {
                    prepared=await ctx.collector(card.unit,jobParams());
                    ensure(prepared?.digest && prepared.bytes,'Keep the sealed credentials and resume this kit.');
                    locked=true;showJob();
                    info('Write only the personal file and reader to the drive. Check free space for both. Keep the backup and secret separate.');
                    return;
                }
                const picker=action==='write'?await window.showDirectoryPicker({mode:'readwrite'}):null;
                const resume=await ctx.api('resume',{station,job:pending.job});
                ensure(resume.signature===pending.signature&&!resume.verified,'Inspect the latest status before continuing.');
                const response=await fetch(ctx.factoryURL(card.unit),{cache:'no-store',credentials:'same-origin',
                    headers:{...ctx.factoryHeaders?.(),'X-VP3-Station':station,'X-VP3-Job':pending.job,'X-VP3-Signature':pending.signature}});
                ensure(response.ok,'Cannot retrieve this factory file. Recheck the active job.');
                const blob=await response.blob();
                if(picker) {
                    locked=true;
                    try {
                        const file=await writeBlankDrive(picker,card,blob,value('volume'));
                        await verify(file);
                    } catch(error) {
                        if(pending&&!pending.verified) showJob();
                        throw error;
                    }
                } else {
                    ensure((await checkBytes(blob,card)).digest===card.digest,'Factory verification failed. Hold this copy.');
                    locked=true;
                    download(blob,'VP3-'+card.serial+'-'+card.unit+'.vp3');
                    showJob();
                    info('Copy the downloaded .vp3 to the blank USB. Select the final file from that drive to verify it.');
                }
            } else if(action==='verify') {
                ensure(locked,'Prepare the authorized file before read-back.');
                await verify(field('readback').files[0]);
            } else if(action==='finish') {
                ensure(checked('ejected'),'Eject the written USB and check the sealed insert.');
                const repair=pending.repair;
                const result=await ctx.api('finish',{...jobParams(),ejected:true,custody:true,insert:value('insert'),collectorSealed:checked('sealed'),
                    ...(repair?{recipientChecked:checked('recipient-checked')}:{})});
                await complete(result,repair?'Replacement handed over on the same order.':'Card verified. Choose a new blank target for the next position.');
            } else if(action==='pause') {
                pending=prepared=null;applied=locked=false;
                showJob();
                await load(run);
                info('Paused. Resume at this station to inspect the same attempt.');
            } else if(action==='hold'||action==='interrupt') {
                if(!confirm('Hold this position and all cells in its active print job for inspection?')) return;
                const held=await ctx.api('hold',{run,slot:c?.slot||pending.cards[0].slot,job:c?.job||pending?.job,reason:'inspection'});
                await complete(held,'Stock quarantined. Account for every original before authorizing a replacement.');
            } else if(action==='cancel') {
                if(!confirm('Cancel this unused position permanently?')) return;
                selected=await ctx.api('cancel',{run,slot:index});stock();
            }
        }

        async function work(fn) {
            if (busy) return;
            busy=true;
            root.inert=true;
            try {await fn();}
            catch (e) {info(e?.message||'Check the active job before trying again.',true);}
            finally {root.inert=false;busy=false;}
        }
        root.onclick=event=>{
            const target=event.target.closest('[data-do]');
            if(!target)return;
            event.preventDefault();
            const [action,index]=target.dataset.do.split(':');
            work(()=>operate(action,Number(index)));
        };
        root.onchange=event=>{
            const k=event.target.dataset.prod;
            if(k==='kind'||k==='quantity'){terms();changedDesign();}
            if(k==='numbered') field('approved').checked=false;
            if(k==='resume-run') work(()=>load(value(k)));
            if(k==='art') work(async()=>{
                designArt=null;changedDesign();
                const file=field('art').files[0];
                if(!file) return;
                ensure(['image/png','image/jpeg'].includes(file.type)&&file.size<=8388608,'Use an image up to 8 MiB.');
                const image=new Image();
                image.src=URL.createObjectURL(file);
                try {await image.decode();designArt=image;} finally {URL.revokeObjectURL(image.src);}
                changedDesign();
            });
        };
        root.oninput=event=>{
            if(event.target.dataset.prod==='quantity') field('approved').checked=false;
            if(['paper','up','album','artist','color','side','instruction'].includes(event.target.dataset.prod)) changedDesign();
        };
        await load();
    }
    window.Vp3Production=Object.freeze({mount});
})();
