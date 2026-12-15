(() => {
  'use strict';
  if(window.VP3DispatchV4)return;
  function el(tag,text='',cls=''){
    const e=document.createElement(tag);if(text!=='')e.textContent=String(text);if(cls)e.className=cls;return e;
  }
  const block=(cls='')=>el('div','','vpd '+cls);
  const words=s=>String(s||'').replaceAll('_',' ').replace(/^./,c=>c.toUpperCase());
  const money=c=>c==null?'Private':(c/100).toLocaleString('en-US',{style:'currency',currency:'USD'});
  const day=n=>n?new Date(Number(n)*1000).toLocaleDateString():'';
  const note=t=>el('p',t,'vpd-muted');
  function button(title,action,primary=false){
    const b=el('button',title,primary?'vpd-primary':'');b.type='button';b.addEventListener('click',action);return b;
  }
  function field(parent,title,name,props={}){
    const label=el('label',title),input=el('input');
    input.name=name;input.autocomplete='off';Object.assign(input,props);
    if(input.type==='checkbox'){label.className='vpd-confirm';label.prepend(input);}
    else label.append(input);
    parent.append(label);return input;
  }
  function select(parent,title,options){
    const label=el('label',title),s=el('select');
    for(const [value,text] of options)s.append(new Option(text,value));
    label.append(s);parent.append(label);return s;
  }
  function form(parent,submit){
    const f=el('form','','vpd-fields');f.addEventListener('submit',e=>{e.preventDefault();submit(f);});parent.append(f);return f;
  }
  function save(f,title){
    const b=el('button',title,'vpd-primary');b.type='submit';f.append(b);return b;
  }
  let serialIndex=0;
  function serial(f,label,options){
    const input=field(f,label,'serial',{required:true,maxLength:64,placeholder:'Enter the device serial'});
    if(options?.length){
      const list=el('datalist');list.id='vpd-serial-'+(++serialIndex);
      for(const val of options)list.append(new Option(val,val));
      f.append(list);input.setAttribute('list',list.id);
      f.append(note('Available serials include '+options.slice(0,4).join(', ')+(options.length>4?'…':'')));
    }
    return input;
  }
  function facts(box,items){
    const dl=el('dl','','vpd-facts');
    for(const [name,value] of items){
      const cell=el('div');cell.append(el('dt',name),el('dd',value));dl.append(cell);
    }
    box.append(dl);
  }
  function history(box,r){
    if(!r.history?.length)return;
    const d=el('details'),list=el('ol');
    d.append(el('summary','Device history · '+r.history.length));
    for(const event of r.history){
      const li=el('li');
      li.append(el('b',words(event.operation)+' · '+event.serial),note(day(event.created_at)+(event.note?' · '+event.note:'')));
      if(event.claim_id)li.append(note('Case '+event.claim_id.slice(0,8).toUpperCase()));
      list.append(li);
    }
    d.append(list);box.append(d);
  }
  function overview(box,r){
    const coverage=r.warranty_until?'Through '+day(r.warranty_until):'Review store terms';
    facts(box,[['Serial',r.serial],['Shipment',words(r.stage)],['Registration',r.registered_at?day(r.registered_at):'Pending'],['Warranty',coverage]]);
    if(r.tracking_number)box.append(note('Tracking · '+r.tracking_number));
    if(r.claim_id)box.append(el('b','Case '+r.claim_id.slice(0,8).toUpperCase()+' · '+words(r.service)));
  }
  function owner(root,item,send){
    const r=item.dispatch,p=item.purchase,box=block('vpd-card');
    box.dataset.deviceService=item.id;root.append(box);
    box.append(el('h4',r.replacement?'Replacement device':'Your device'));overview(box,r);
    const url=new URL(location.href),label=url.searchParams.get('hardware_label');
    const act=(op,data)=>send({op,id:p.order_id,unit_id:item.id,label_id:r.id,revision:r.revision,...data});
    if(label&&url.searchParams.get('hardware_unit_id')===item.id&&label!==r.id){
      box.append(note('This label has been retired. Open the current device in My hardware or scan the new label.'));
      const clean=new URL(url);clean.searchParams.delete('hardware_label');
      const a=el('a','Open current record');a.href=clean.href;box.append(a);
    }else if(item.commercial.payment_status!=='paid')box.append(note('Payment needs review. Contact the Store about this order.'));
    else if(r.service==='retired')box.append(note('This returned device is retired. See the case history for its resolution.'));
    else if(!r.registered_at){
      box.append(el('h5','1. Confirm your delivery'),note('Match the label to this purchase, then enter the serial on the device.'));
      const f=form(box,()=>act('register',{serial:scan.value,confirmed:confirm.checked}));
      const scan=serial(f,'Device serial');
      const confirm=field(f,'I received this device and checked its label.','received',{type:'checkbox',required:true});
      save(f,'Register device');
    }else{
      const open=['requested','authorized','returned','repairing'].includes(r.service);
      if(!['returned','repairing'].includes(r.service)){
        box.append(el('h5','2. Set up your device'));
        const steps=el('ol');
        for(const s of ['Review the contents against your purchase below.','Follow the supplied installation guide. Use Connect & Check for supported devices.','Report your result. Pairing and device tests are separate.'])steps.append(el('li',s));
        box.append(steps);
        const f=form(box,()=>act('setup',{setup:status.value,confirmed:confirm.checked}));
        const status=select(f,'My setup result',[['in_progress','Setup in progress'],['installed','Installation complete'],['needs_attention','I need help']]);
        if(['installed','needs_attention'].includes(item.setup.installation_status))status.value=item.setup.installation_status;
        const confirm=field(f,'This is my own setup report.','reported',{type:'checkbox',required:true});
        save(f,'Save setup result');
      }
      if(open)box.append(note('Your request is open. Follow the latest Store instructions in Device history.'));
      else{
        const d=el('details');d.append(el('summary','Warranty or return request'));box.append(d);
        d.append(note('Describe the issue and the resolution you want. The Store reviews coverage and return instructions.'));
        const f=form(d,()=>act('claim',{note:reason.value}));
        const reason=field(f,'Issue and requested resolution','note',{required:true,maxLength:700});
        save(f,'Request service');
      }
    }
    history(box,r);
  }

  // Same-origin reference only. The signed-in owner must confirm receipt on the server.
  function labelLink(chatUrl,item){
    const url=new URL(chatUrl,location.origin);if(url.origin!==location.origin)throw new Error('Unexpected registration origin.');
    url.search=new URLSearchParams({hardware_owned:'1',hardware_unit_id:item.unit_id,hardware_label:item.record.id});
    return url.href;
  }
  function paper(order,items,chatUrl){
    const sheet=block('vpd-paper'),a=order.shipping;
    sheet.append(el('h3','VP3 · Packing slip'),note('Order '+order.id),el('b',a.name),
      el('p',[a.line1,a.line2,a.city,a.region,a.postal_code,a.country].filter(Boolean).join(' · ')));
    for(const line of order.snapshot.items)sheet.append(el('p',line.quantity+' × '+line.title+' · '+line.sku));
    for(const item of items){
      const label=el('section','','vpd-label'),text=el('div'),url=labelLink(chatUrl,item);
      const code=window.qrcode(0,'M');code.addData(url);code.make();
      const img=el('img');img.alt='Register '+item.record.serial;img.src=code.createDataURL(5,20);
      text.append(el('b',item.sku+' · '+item.record.serial),el('p','Scan to open My hardware. Sign in with the purchasing account.'));
      label.append(img,text);sheet.append(label);
    }
    return sheet;
  }
  function printSheet(sheet){
    const copy=sheet.cloneNode(true);copy.id='vpd-print-copy';document.body.append(copy);
    try{window.print();}finally{copy.remove();}
  }
  function service(box,r,options,act){
    const paths={requested:[['authorize','Authorize return'],['decline','Decline request']],authorized:[['receive_return','Confirm returned unit']],
      returned:[['repair','Start repair'],['replace','Send replacement'],['retire','Retire returned unit']],
      repairing:[['reship','Ship repaired unit'],['replace','Send replacement'],['retire','Retire returned unit']]};
    const choices=paths[r.service];if(!choices)return;
    const f=form(box,()=>{
      const op=choice.value,data={note:message.value};
      if(['replace','reship','retire'].includes(op))data.confirmed=check.checked;
      if(['replace','reship'].includes(op))data.tracking=tracking.value;
      if(op==='replace')data.serial=scan.value;
      act(op,data);
    });
    const choice=select(f,'Service action',choices);
    const message=field(f,'Customer-visible instructions or decision','note',{required:true,maxLength:700});
    const replace=el('div'),ship=el('div'),resolve=el('div');
    const scan=serial(replace,'Replacement serial',options);
    const tracking=field(ship,'New shipment tracking number','tracking',{required:true,maxLength:100});
    const check=field(resolve,'I checked the returned serial and approve this resolution.','reviewed',{type:'checkbox',required:true});
    f.append(replace,ship,resolve);
    const b=save(f,'Save decision');
    function sync(){
      const op=choice.value;
      scan.disabled=replace.hidden=op!=='replace';
      tracking.disabled=ship.hidden=!['replace','reship'].includes(op);
      check.disabled=resolve.hidden=!['replace','reship','retire'].includes(op);
      b.textContent=choice.selectedOptions[0].textContent;
    }
    choice.addEventListener('change',sync);sync();
    box.append(note('A replacement uses one unreserved unit. Returns stay out of saleable stock. Use Refunds & payment review on the order for any credit.'));
  }

  function packing(parent,{order,units,choices},chatUrl,send){
    const box=block('vpd-board');box.dataset.packing=order.id;parent.append(box);
    if(!units.length){box.append(note('This purchase has no production serials. Use the standard fulfillment controls.'));return;}
    const packed=units.filter(x=>x.record&&x.record.stage!=='picked').length;
    box.append(el('h3','Pack & service devices'),note(packed+' of '+units.length+' verified · '+words(order.fulfillment_status)));
    if(order.fulfillment_status==='processing')box.append(note('Pick the serial from released stock. Read it again at packing, then update shipment tracking below.'));
    const buttons=block('vpd-actions'),preview=el('div');
    if(packed===units.length){
      buttons.append(button('Preview packing slip',()=>{
        preview.replaceChildren();
        if(typeof window.qrcode!=='function'){preview.append(note('QR generator unavailable. Reload the Store.'));return;}
        const sheet=paper(order,units,chatUrl);
        preview.append(sheet,button('Print slip and labels',()=>printSheet(sheet),true),button('Close preview',()=>preview.replaceChildren()));
      }));
    }
    box.append(buttons,preview);
    for(const item of units){
      const r=item.record,card=block('vpd-card'),options=choices[item.product_id];
      card.dataset.packingUnit=item.unit_id;
      const act=(op,extra={})=>send({id:order.id,unit_id:item.unit_id,revision:order.revision,label_id:r?.id||null,op,...extra});
      card.append(el('h4',item.title+' · Unit '+item.ordinal),note(item.sku));
      if(!r&&order.fulfillment_status==='processing'){
        const f=form(card,()=>act('pick',{serial:scan.value}));
        const scan=serial(f,'Pick serial',options);save(f,'Assign serial');
      }else if(!r)card.append(note('This order has no recorded serial. Review the original shipment before proceeding.'));
      else{
        if(r.stage==='picked'){
          card.append(el('b','Picked · '+r.serial));
          const f=form(card,()=>act('pack',{serial:scan.value,days:days.valueAsNumber}));
          const scan=serial(f,'Verify packed serial');
          const days=field(f,'Warranty days from shipment · 0 for manual review','days',{type:'number',min:0,max:3650,required:true,value:0});
          save(f,'Verify package');
        }else if(r.stage==='packed')card.append(el('b','Verified · '+r.serial),note(r.warranty_days?r.warranty_days+' warranty days from shipment':'Manual warranty review'));
        else{overview(card,r);service(card,r,options,act);}
        if(['processing','ready'].includes(order.fulfillment_status)&&!r.shipped_at)card.append(button('Release assignment',()=>act('unpick')));
        history(card,r);
      }
      box.append(card);
    }
  }

  function insights(parent,products,ops){
    const box=block('vpd-board'),top=block('vpd-actions');
    top.append(button('Manage catalog',ops.back),button('Refresh report',ops.reload));
    if(ops.sales)top.append(button('Sales dashboard',ops.sales));
    box.append(el('h3','Production and sales'),note('Hardware Specialist · Manufactured inventory and service'),top);
    if(!products.length)box.append(note('Create a Store draft from a production estimate to review its inventory here.'));
    for(const p of products){
      const card=block('vpd-card');card.dataset.insight=p.id;
      card.append(el('h4',p.title),note(p.sku));
      facts(card,[['Available',p.free],['Reserved',p.reserved],['Released',p.released],['Sales shipped',p.sold],['Replacements',p.replaced],['Open cases',p.cases]]);
      if(p.actions.length){
        const list=el('ul','','vpd-alert');for(const text of p.actions)list.append(el('li',text));card.append(list);
      }
      for(const incident of p.service_orders){
        const line=block('vpd-stock-line');
        line.append(el('b',incident.serial),note(words(incident.status)),button('Review case',()=>ops.order(incident.order)));
        card.append(line);
      }
      facts(card,[['Batch spend',money(p.run_cost)],['Shipped sales',money(p.gross)],['Product credits',money(p.credits)],['Net sales',money(p.net)],['Net fulfillment cost',money(p.fulfillment)],['Cost of shipped units',money(p.cost)],
        ['Est. processing',money(p.fees)],['Est. profit',money(p.profit)],['Est. margin',p.margin==null?'—':p.margin+'%']]);
      card.append(note('All-time inventory history includes test orders. Shipped costs include scrap and replacements. Credits reduce sales. Missing postage is estimated at the original shipping charge. Open Sales dashboard to separate test and live results.'));
      const plan=el('details');plan.append(el('summary','Reorder levels'));
      const f=form(plan,()=>ops.update({product_id:p.id,revision:p.revision,minimum:low.valueAsNumber,target:goal.valueAsNumber}));
      const low=field(f,'Alert at or below','minimum',{type:'number',min:0,max:99999,required:true,value:p.minimum});
      const goal=field(f,'Replenish to','target',{type:'number',min:1,max:100000,required:true,value:p.target??''});
      save(f,'Save reorder levels');
      plan.append(note('This is a planning suggestion. No orders are placed.'));
      const list=block('vpd-stock'),draw=(page=0,serial='')=>ops.stock({product_id:p.id,page,serial},result=>{
        list.replaceChildren();
        if(!result.rows.length)list.append(note('No matching released serials.'));
        for(const row of result.rows){
          const line=block('vpd-stock-line'),ref=el('div');
          ref.append(el('b',row.serial),note('Batch '+row.batch_id.slice(0,8).toUpperCase()+' · '+day(row.released_at)));
          const status=row.service|| (row.registered_at?'registered':row.stage)||'unassigned';
          line.append(ref,el('span',words(status)));
          if(row.order_id)line.append(button('Open order',()=>ops.order(row.order_id)));
          list.append(line);
        }
        if(page)list.append(button('Previous serials',()=>draw(page-1,serial)));
        if(result.more)list.append(button('Next serials',()=>draw(page+1,serial)));
      });
      const search=form(card,()=>draw(0,term.value.trim()));
      const term=field(search,'Find an exact serial or leave blank for all','serial',{maxLength:64});
      save(search,'Show inventory');
      card.append(list,plan);box.append(card);
    }
    parent.append(box);
  }
  window.VP3DispatchV4=Object.freeze({owner,packing,insights});
})();
