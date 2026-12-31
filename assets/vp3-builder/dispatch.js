'use strict';
window.Vp3Desk={async open(root,{info,request,close,status,escape:esc,uuid,factoryURL,factoryHeaders}) {
    const offer=info.offer;
    const money=cents=>new Intl.NumberFormat('en-US',{style:'currency',currency:'USD'}).format(cents/100);
    const names={digital:'Digital download',usb:'USB card',qr:'Printed QR',collector:'Collector kit'};
    const short=id=>id.slice(-8).toUpperCase();
    const call=(action,params={})=>request('orders',{...params,action});
    const production=(action,params={})=>request('production',{...params,action});
    const storage='vp3-test-reservation/'+offer.seller+'/'+offer.edition;
    let current='orders',pending=false,record,model,page=0;
    root.innerHTML=`<div class="row"><button data-act="back">‹ Back to Builder</button><span class="overline">Private test · No live sales</span></div>
        <div class="dispatch-title"><div><h1>${esc(offer.title)}</h1><p>${esc(offer.artist)} · ${offer.tracks} ${offer.tracks===1?'track':'tracks'} · ${(offer.bytes/1048576).toFixed(2)} MiB · ${esc(info.profile||'Profile unavailable')}</p></div>
        <div><span class="overline">Test price per copy</span><h2>${money(offer.amount)}</h2></div></div>
        ${info.fulfillmentReady===false?'<p role="alert">The private issuer could not verify this edition. New orders are paused. Keep your order reference and reopen this desk after service is restored.</p>':''}
        <nav aria-label="Private distribution"><button data-tab="orders">Orders</button><button data-tab="packages">Offers</button><button data-tab="production">USB &amp; QR studio</button>
        <button data-tab="stock">Stock &amp; counters</button><button data-tab="events">Activity</button></nav>
        <div class="desk-content"></div>`;
    const panel=root.querySelector('.desk-content');
    const find=selector=>panel.querySelector(selector);
    function note(message,error=false) {
        status(message,error);
        if(error) document.getElementById('notice').scrollIntoView({block:'nearest'});
    }
    function option(value,label) {return `<option value="${esc(value)}">${esc(label)}</option>`;}
    const lineTitle=u=>names[u.kind]+(u.slot?' · #'+u.slot:'')+' · '+short(u.id);
    const field=(kind,label)=>`<label>${label}<input type="number" id="qty-${kind}" min="0" max="100" step="1" value="${kind==='digital'?1:0}"></label>`;
    const detail=(title,value)=>`<div><small>${title}</small><b>${esc(value)}</b></div>`;
    function counts() {
        return `<div class="stats">${detail('Orders shown',model.orders.length)}${detail('Ready online',model.stock.filter(s=>!s.register).length)}
            ${detail('At counters',model.stock.filter(s=>s.register).length)}${detail('Open counters',model.registers.filter(r=>r.state==='open').length)}</div>`;
    }
    function summary() {
        const pages=(page||model.more)?`<div class="buttons"><button data-act="newer" ${page?'':'disabled'}>Newer</button>
            <span>Page ${page+1}</span><button data-act="older" ${model.more?'':'disabled'}>Older</button></div>`:'';
        return `<div class="box"><div class="row"><h3>Test orders</h3><button data-act="refresh">Refresh</button></div>`+
        pages+(model.orders.length?model.orders.map(o=>`<button class="recent" data-act="get" data-id="${o.id}">
            <b>${short(o.id)} · ${money(o.total)}</b><small>${o.units.length} ${o.units.length===1?'copy':'copies'} · ${esc(o.status.replaceAll('_',' '))}</small></button>`).join(''):
            '<p>Reserve copies to begin a test order.</p>')+'</div>';
    }
    const delayNotice=info.claimsPaused?
        '<p role="status">Activation is paused. Downloads and QR cards must wait. Sealed collector kits still work offline.</p><label class="check"><input type="checkbox" class="delay"> The buyer accepts delayed USB activation</label>':'';
    const products={edition:'Edition only',vinyl:'Edition + vinyl',merch:'Edition + merch',upgrade:'Optional digital upgrade'};
    const entries=map=>Object.entries(map).map(([k,v])=>option(k,v)).join('');
    const choice=kind=>model.catalog.find(c=>c.sku===find('#sku-'+kind)?.value);
    function packageControls(kind) {
        const items=model.catalog.filter(c=>c.medium===kind && c.remaining>0);
        if(!items.length) return '';
        return `<label>${names[kind]} offer<select id="sku-${kind}">${option('','Standard · '+money(offer.amount))}
            ${items.map(c=>option(c.sku,c.sku+' · '+c.title+' · '+money(c.amount)+' · '+c.remaining+' left')).join('')}</select></label>`;
    }
    function included(tracks) {
        return tracks?.length?`<details><summary>Included tracks · ${tracks.length}</summary><ol>${tracks.map(t=>
            `<li>${esc(t.title||'Track '+t.position)} ${t.id?`<small>${esc(short(t.id))}</small>`:''}</li>`).join('')}</ol></details>`:'';
    }
    function summaryOfEdition(data) {
        return (data.quality?`<p>${esc(data.quality)}</p>`:'')+
            (data.includedExtras?.length?`<p>Includes ${data.includedExtras.map(label=>esc(label)).join(', ')}</p>`:'')+
            included(data.trackSlots||data.included);
    }
    function packages() {
        return `<div class="desk-cols"><div class="box"><h2>New test offer</h2>
            <p>Each purchase includes one complete ${esc(offer.kind)}. For a separate single, publish a one-track edition. Every card uses one prepared slot. Merch and vinyl ship separately and add no audio rights.</p>
            ${summaryOfEdition(offer)}
            <div class="pair"><label>SKU<input id="sku" maxlength="32" placeholder="ALBUM-01"></label>
            <label>Offer name<input id="sku-title" maxlength="100" placeholder="Tour edition"></label>
            <label>Package<select id="product">${entries(products)}</select></label>
            <label>Format<select id="medium">${entries(names)}</select></label>
            <label>USD cents<input id="amount" type="number" min="1" max="100000000" value="${offer.amount}"></label>
            <label>Stock limit<input id="limit" type="number" min="1" max="100000" value="1"></label></div>
            <div id="upgrade" hidden><label>Eligible earlier edition<select id="previous">
            ${option('','Choose a paid edition')}${model.earlier.map(e=>option(e,e)).join('')}</select></label>
            <p>Publish a separate remaster first. A buyer can opt in using the original listener backup. Their original order, files and playback stay intact.</p></div>
            <label class="check"><input type="checkbox" id="approved"> I approve this fixed price, package and quantity.</label>
            <button class="primary" data-act="define" ${info.publisher&&info.sell?'':'disabled'}>Save test offer</button></div>
            <div><h2>Available offers</h2><p>Choose an offer in Orders. Refunds keep allocated copies out of stock. Use a new SKU for a different price or quantity.</p>
            ${model.catalog.map(c=>`<div class="box"><div class="row"><h3>${esc(c.title)}</h3><b>${money(c.amount)}</b></div>
                <p>${esc(c.sku)} · ${products[c.product]} · ${names[c.medium]} · ${c.remaining} left</p>
                ${c.previous?`<small>Earlier edition ${esc(c.previous)}</small>`:''}</div>`).join('')||'<p>Standard price only.</p>'}</div></div>`;
    }
    function checkout() {
        let saved;
        try {saved=JSON.parse(sessionStorage.getItem(storage));} catch {}
        const recovery=saved?'<div class="box"><p>An earlier reservation needs a status check. Use the same request to avoid a duplicate.</p><button data-act="retry">Resume reservation</button> <button data-act="discard">Clear local request</button></div>':'';
        return recovery+`<div class="box"><h2>New test order</h2>${summaryOfEdition(offer)}
        <p>Reserve before payment. Each physical copy uses one prepared slot. A separate download adds another unit. Standard USB needs one online activation.</p>${delayNotice}
        <label>Stock location<select id="counter">${option('','Online store')}${model.registers.filter(r=>r.state==='open').map(r=>option(r.name,r.name)).join('')}</select></label>
        <div class="pair">${Object.entries(names).map(([k,v])=>field(k,v)).join('')}</div>
        ${Object.keys(names).map(packageControls).join('')}
        <div id="accept-upgrade" hidden>
        <p>Use the same listener backup for this optional release. Original orders, files and playback stay intact.</p>
        <label>Original unit ID<input id="previous-unit" maxlength="32" autocomplete="off"></label>
        <label class="check"><input type="checkbox" id="accepted"> The original buyer accepts this optional upgrade and price.</label></div>
        <div class="pick-stock"></div>
        <label>Recipient<select id="recipient"><option value="guest">Buyer</option><option value="gift">Gift recipient</option></select></label>
        <label class="check"><input id="grant" type="checkbox"> Authorize a free test grant for this entire order</label>
        <div class="row"><button class="primary" data-act="reserve" ${!info.sell||saved?'disabled':''}>Reserve copies</button><strong id="total"></strong></div>
        ${info.sell?'':'<p>New orders are paused. Check seller permission and source revisions.</p>'}</div>`;
    }
    function selectedStock() {
        const reg=find('#counter').value;
        const digital=find('#qty-digital');
        digital.disabled=!!reg;
        if(reg) digital.value=0;
        const rows=model.stock.filter(s=>s.register===reg);
        find('.pick-stock').innerHTML=rows.length?`<details><summary>Choose exact copies · ${rows.length} available</summary>
        <p>Leave unchecked for automatic allocation or select the full quantity for that format.</p>
        ${rows.map(u=>`<label class="check"><input type="checkbox" value="${u.id}" data-stock="${u.kind}">${esc(lineTitle(u))}</label>`).join('')}</details>`:
        '<p>Prepare physical stock in the USB &amp; QR studio.</p>';
    }
    function price() {
        let total=0,hasSku=false;
        for(const k of Object.keys(names)) {
            const selected=choice(k),quantity=Number(find('#qty-'+k).value);
            total+=quantity*(selected?.amount??offer.amount);
            if(quantity&&selected) hasSku=true;
        }
        find('#accept-upgrade').hidden=!(choice('digital')?.product==='upgrade' && Number(find('#qty-digital').value));
        if(hasSku) find('#grant').checked=false;
        find('#grant').disabled=hasSku;
        find('#total').textContent=money(find('#grant').checked?0:total);
    }
    function basket() {
        const lines=[];
        const free=find('#grant').checked;
        for(const kind of Object.keys(names)) {
            const quantity=Number(find('#qty-'+kind).value);
            const units=[...panel.querySelectorAll(`[data-stock="${kind}"]:checked`)].map(el=>el.value);
            if(!Number.isInteger(quantity)||quantity<0||quantity>100||(units.length && quantity!==units.length))
                throw Error('Choose quantities that match your selected copies.');
            if(!quantity) continue;
            const selected=choice(kind);
            const line={quantity,kind,units,recipient:find('#recipient').value,price:free?0:selected?.amount??offer.amount};
            if(selected) line.sku=selected.sku;
            if(selected?.product==='upgrade') {
                line.previousUnit=find('#previous-unit').value.trim().toLowerCase();
                line.accepted=find('#accepted').checked;
                if(!line.accepted||quantity!==1||line.recipient!=='guest'||!/^[a-f0-9]{32}$/.test(line.previousUnit))
                    throw Error('Confirm one optional upgrade for the original buyer and enter their complete unit ID.');
            }
            lines.push(line);
        }
        if(!lines.length) throw Error('Select at least one copy.');
        return {lines,delayed:!!find('.delay')?.checked,register:find('#counter').value,request:uuid(),free,confirmFree:free};
    }
    function goods(u,id) {
        if(!u.package) return '';
        const summary=`<p>${esc(u.package.sku)} · ${esc(u.package.title)} · ${products[u.package.product]}</p>`;
        if(!['merch','vinyl'].includes(u.package.product)) return summary;
        if(u.goods.method) return summary+`<p>Goods · ${esc(u.goods.method)} · ${esc(u.goods.parcel)}</p>`;
        if(u.refund || u.hold || !['paid','claimed','delivered'].includes(u.state)) return summary;
        return summary+`<details><summary>Goods awaiting handoff</summary><div class="pair">
            <label>Method<select class="goods-method">${entries({ship:'Ship',pickup:'Pickup'})}</select></label>
            <label>Goods reference<input class="goods-reference" maxlength="40"></label></div>
            <button data-act="goods"${id}>Record goods handoff</button></details>`;
    }
    function correctionForm(result,id) {
        if(!result.facts.length) return '<p>This copy has no signed recording statements.</p>';
        return `<p>${result.count} approved updates. Changes are signed for this unit. The listener can download them separately when they resume delivery.</p>
            <label>Original credit<select class="statement">${result.facts.map(f=>option(f.statement,
                f.track+' · '+f.role+' · '+(f.credit||'Uncredited')+' · '+(f.scoped?f.rate+' Hz':'No sample interval')+' · '+short(f.statement))).join('')}</select></label>
            <label>Action<select class="decision">${entries({corrected:'Correct credit or narrow range',withdrawn:'Withdraw',disputed:'Flag a dispute'})}</select></label>
            <label>Revised credit for a correction<input class="credit" maxlength="256"></label>
            <p>Optionally narrow the original interval. Use source samples, with an exclusive end. Leave both blank for an unchanged range.</p>
            <div class="pair"><label>Start<input class="start" type="number" min="0"></label><label>End<input class="end" type="number" min="1"></label></div>
            <button data-act="correct" data-id="${id}" data-count="${result.count}" data-request="${uuid()}">Sign approved update</button>`;
    }
    function unitView(o,u) {
        const canRefund=o.settled&&!o.free&&!u.refund;
        const canSupport=o.settled&&!u.refund&&!['cancelled','refunded','reserved'].includes(u.state);
        const id=' data-id="'+u.id+'"';
        const shipped=u.method==='ship'||u.method==='pickup'||u.method==='gift';
        return `<section class="box unit-row"><div class="row"><b>${esc(lineTitle(u))}</b>
            <small>${money(u.price)} · ${esc(u.state)}${u.refund?' · Refunded':''}</small></div>
            <small>Line ${esc(u.line)} · Position ${u.ordinal} · ${esc(u.recipient)}${u.hold?' · '+esc(u.hold):''}
            ${shipped?' · '+esc(u.method)+' '+esc(u.parcel):''}</small>
            ${shipped&&u.hold==='damaged'&&!u.refund?u.kind==='collector'?
                '<p>Sealed collector exception recorded. Keep the original offline kit separate. No reprint, reissue or return to stock.</p>':
                `<p>Verify recipient consent through the private operator. In USB &amp; QR studio select run ${esc(u.run.slice(0,7).toUpperCase())}, position ${u.slot} and choose Replace damaged card. Preserve the original listener and backup.</p><small>Order ${esc(o.id)} · Unit ${esc(u.id)}</small>`:''}
            ${goods(u,id)}
            <details><summary>Unit reference</summary><small>${esc(u.id)}</small></details>
            ${u.state==='claimed' && u.kind!=='collector' && info.publisher?
                `<details><summary>Signed recording updates</summary><div class="credits">
                <button data-act="credits"${id}>Review original credits</button></div></details>`:''}
            ${u.setup?`<p>Have the recipient save their private backup before payment. Refresh the order when they have verified the return route.</p>
            <div class="buttons"><a class="download prepare-link" rel="noreferrer noopener" target="_blank" href="${esc(u.setup)}">Set up recipient</a>
            <button data-act="copy"${id}>Copy setup link</button></div>`:u.verifiedRoute?'<p>Private return route verified.</p>':''}
            ${u.url?`<details><summary>Private listener invitation</summary><p>Give this to the intended recipient only. Opening the link does not claim the copy.</p>
            <input readonly aria-label="Private claim code" value="${esc(u.code)}"><div class="buttons">
            <a class="download" rel="noreferrer noopener" target="_blank" href="${esc(u.url)}">Open handoff</a><button data-act="copy"${id}>Copy link</button></div></details>`:''}
            ${u.state==='paid'?`<div class="pair"><label>Delivery<select class="method"><option value="ship">Ship</option><option value="pickup">Pickup</option>
                ${u.recipient==='gift'?'<option value="gift">Gift</option>':''}</select></label><label>Parcel reference<input class="parcel" placeholder="Required for shipping"></label></div>
                ${delayNotice}<button data-act="handoff"${id}>Record handoff</button>`:''}
            ${u.kind==='usb'&&u.method?`<details><summary>Check service reference</summary>
                <label>Reference on insert<input class="service" autocomplete="off" maxlength="32" spellcheck="false"></label>
                <button data-act="service"${id}>Match to this USB</button></details>`:''}
            ${canRefund||canSupport?`<details><summary>Support and refunds</summary>
                <label ${canSupport?'':'hidden'}>Issue<select class="reason"><option value="lost">Lost</option><option value="damaged">Damaged</option><option value="return">Return</option><option value="dispute">Dispute</option></select></label>
                <div class="buttons"><button data-act="hold"${id} ${canSupport?'':'hidden'}>Record issue</button><button data-act="refund"${id} ${canRefund?'':'hidden'}>Refund this copy</button></div>
                ${u.state==='held'&&u.kind==='digital'?`<button data-act="resume"${id}>Replace private invitation</button>`:''}</details>`:''}</section>`;
    }
    function orderView(o) {
        const unpaid=['reserved','pending','partial','failed','review'].includes(o.status);
        return `<div class="row"><h2>Order ${short(o.id)}</h2><button data-act="new">New order</button></div>
            <p>${esc(o.status.replaceAll('_',' '))} · ${money(o.total)} · ${money(o.refunded)} refunded</p>
            ${summaryOfEdition(o)}
            ${unpaid?`<div class="box"><h3>Merchant simulator</h3><p>Test events never charge a real payment method.</p>${delayNotice}
                <div class="buttons">${(o.free?['free']:['cleared','pending','partial','failed','review']).map((r,i)=>
                `<button class="${i?'':'primary'}" data-act="settle" data-result="${r}" ${((info.fulfillmentReady===false&&r!=='failed')||(o.units.some(u=>u.setup)&&["free","cleared","partial"].includes(r)))?"disabled":""}>${r==='free'?'Confirm grant':r==='cleared'?'Clear test payment':r}</button>`).join('')}
                ${['reserved','pending','failed'].includes(o.status)?'<button data-act="cancel">Cancel unpaid</button>':''}</div></div>`:''}
            ${o.status==='cancelled'&&!o.free?'<button data-act="settle" data-result="cleared">Simulate late payment</button>':''}
            ${o.status==='review'&&o.settled?'<p>Funds are held for review. Restore the original terms before retrying clearance or refund the affected copy.</p>':''}
            ${o.units.map(u=>unitView(o,u)).join('')}`;
    }
    function stock() {
        return counts()+`<div class="desk-cols"><div class="box"><h2>Set aside stock</h2>
        <p>Choose available cards for one sales counter. Reserved copies cannot be sold online.</p>
        <label>Counter name<input id="station-name" maxlength="40" placeholder="Merch table"></label>
        ${model.stock.filter(u=>!u.register).map(u=>`<label class="check"><input name="assign" type="checkbox" value="${u.id}">${esc(lineTitle(u))}</label>`).join('')}
        <button data-act="register">Assign selected stock</button></div>
        <div><h2>Counter reconciliation</h2>${model.registers.map(r=>`<div class="box"><h3>${esc(r.name)} · ${esc(r.state)}</h3>
        <p>${r.available} ready · ${r.reserved} reserved · ${r.paid} awaiting handoff · ${r.handed} handed over</p>
        ${r.state==='open'?`<button data-act="reconcile" data-name="${esc(r.name)}">Close and return unused stock</button>`:''}</div>`).join('')||'<p>No stock at counters yet.</p>'}</div></div>`;
    }
    async function refresh() {
        model=await call('list',{page});
        root.querySelectorAll('[data-tab]').forEach(b=>b.setAttribute('aria-current',String(b.dataset.tab===current)));
        if(current==='production') {
            panel.innerHTML='';
            return window.Vp3Production.mount(panel,{api:production,offer,claimBase:info.claimBase,factoryURL,factoryHeaders,status:note,refresh:async()=>{model=await call('list',{page});},
                collector:async (unit,job)=>(await import('./claim.mjs')).prepareCollector(unit,(action,data)=>request('collector',{action,...job,...data}))});
        }
        if(current==='events') {
            info=await request('dispatch');
            panel.innerHTML='<h2>Latest activity</h2><p>Private rehearsal only. No customer payments or registrations.</p>'+
                (info.events.map(e=>`<div class="recent row"><b>${esc(e.event)}</b><small>${esc(short(e.ref))} · ${esc(new Date(e.at*1000).toLocaleString())}</small></div>`).join('')||'<p>No events.</p>');
            return;
        }
        if(current==='packages') {panel.innerHTML=packages();return;}
        if(current==='stock') {panel.innerHTML=stock();return;}
        if(record) record=model.orders.find(o=>o.id===record.id) || (await call('get',{order:record.id})).order;
        panel.innerHTML=counts()+`<div class="desk-cols"><div>${record?orderView(record):checkout()}</div><div>${summary()}</div></div>`;
        if(!record) {selectedStock();price();}
    }
    root.oninput=event=>{
        if(event.target.id==='product') {
            const upgrade=event.target.value==='upgrade';
            find('#upgrade').hidden=!upgrade;
            if(upgrade) find('#medium').value='digital';
            find('#medium').disabled=upgrade;
        }
        if(!find('#total')) return;
        if(event.target.id==='counter') selectedStock();
        price();
    };
    root.onclick=async e=>{
        const b=e.target.closest('[data-act],[data-tab]');
        if(!b || pending) return;
        const {act,id,tab}=b.dataset;
        const order=record?.id;
        if(act==='back') {root.onclick=root.oninput=null;close();return;}
        pending=true;
        b.disabled=true;
        note('');
        try {
            if(tab) current=tab;
            else if(act==='define') {
                const product=find('#product').value;
                await call('define',{sku:find('#sku').value.trim().toUpperCase(),title:find('#sku-title').value.trim(),
                    product,medium:find('#medium').value,amount:Number(find('#amount').value),limit:Number(find('#limit').value),
                    approved:find('#approved').checked,previous:product==='upgrade'?find('#previous').value:null});
                note('Test offer saved. Select it on the order form.');
            }
            else if(act==='new') {record=null;page=0;}
            else if(act==='newer') page=Math.max(0,page-1);
            else if(act==='older') page++;
            else if(act==='discard') {
                if(!confirm('Clear this browser’s retry record? Check existing orders before reserving again.')) return;
                sessionStorage.removeItem(storage);
            } else if(act==='get') record=(await call('get',{order:id})).order;
            else if(act==='copy') {
                const copy=record.units.find(u=>u.id===id);
                await navigator.clipboard.writeText(copy.setup || copy.url);note('Private link copied.');return;
            } else if(['reserve','retry'].includes(act)) {
                const data=act==='retry'?JSON.parse(sessionStorage.getItem(storage)):basket();
                sessionStorage.setItem(storage,JSON.stringify(data));
                record=(await call('reserve',data)).order;
                page=0;
                sessionStorage.removeItem(storage);
            } else if(act==='settle') record=(await call('simulate',{order,result:b.dataset.result,delayed:!!find('.delay')?.checked,event:uuid()})).order;
            else if(act==='cancel') record=(await call('cancel',{order})).order;
            else if(act==='register') {
                await call('register',{register:find('#station-name').value,units:[...panel.querySelectorAll('[name="assign"]:checked')].map(n=>n.value)});
            } else if(act==='reconcile') {
                if(!confirm('Confirm counter receipts and return unused copies to online stock?')) return;
                await call('reconcile',{register:b.dataset.name,confirm:true});
            } else if(act!=='refresh') {
                const row=b.closest('.unit-row');
                const data={order,unit:id};
                if(act==='goods') Object.assign(data,{method:row.querySelector('.goods-method').value,parcel:row.querySelector('.goods-reference').value.trim()});
                if(act==='credits') {
                    row.querySelector('.credits').innerHTML=correctionForm(await call(act,data),id);
                    return;
                }
                if(act==='correct') {
                    const value=name=>row.querySelector('.'+name).value.trim(),start=value('start'),end=value('end');
                    if(!!start!==!!end) throw Error('Enter both ends of a sample interval.');
                    if(!confirm('Sign this change for the selected unit? All earlier signed versions will remain available.')) return;
                    const response=await call(act,{...data,approved:true,statement:value('statement'),decision:value('decision'),
                        range:start?[[Number(start),Number(end)]]:null,credit:value('credit'),
                        count:Number(b.dataset.count),request:b.dataset.request});
                    note('Signed update '+response.count+' is ready for the listener.');
                    await refresh();
                    return;
                }
                if(act==='handoff') Object.assign(data,{delayed:!!row.querySelector('.delay')?.checked,method:row.querySelector('.method').value,parcel:row.querySelector('.parcel').value});
                if(act==='service') {
                    data.voucher=row.querySelector('.service').value.trim();
                    row.querySelector('.service').value='';
                    await call('service',data);
                    note('USB insert matches this order. Listener and ownership are unchanged.');
                    return;
                }
                if(act==='hold') data.reason=row.querySelector('.reason').value;
                if(act==='refund' && !confirm('Refund only this copy? An assigned listener keeps permanent playback.')) return;
                if(act==='resume') {
                    if(!confirm('Have you verified the recipient and their consent to replace this unused invitation?')) return;
                    Object.assign(data,{confirm:true,request:uuid()});
                }
                record=(await call(act,data)).order;
            }
            await refresh();
        } catch(error) {
            note(error.message,true);
            if(act==='reserve') await refresh().catch(()=>{});
        } finally {pending=false;b.disabled=false;}
    };
    await refresh();
    root.scrollIntoView({block:'start'});
}};
