(() => {
  'use strict';
  const money=n=>n==null?'—':new Intl.NumberFormat('en-US',{style:'currency',currency:'USD'}).format(n/100);
  const cents=n=>Math.round(Number(n)*100);
  const stages={purchasing:'Purchasing',assembly:'Assembly',inspection:'Inspection',costs:'Confirm costs',ready:'Ready to transfer',closed:'Complete',cancelled:'Cancelled'};
  const labels={reserve:'Store parts reserved',unreserve:'Store reservation released',start:'Plan approved',approve:'Line approved',order:'Order recorded',receive:'Delivery recorded',step:'Assembly step',quality:'Inspection',costs:'Costs recorded',release:'Stock transferred',cancel:'Run cancelled'};
  function el(tag,cls,...items){
    const e=document.createElement(tag);if(cls)e.className=cls;
    e.append(...items.filter(x=>x!=null));return e;
  }
  const box=(...items)=>el('div','vpr-box',...items),row=(...items)=>el('div','vpr-row',...items);
  const grid=(...items)=>el('div','vpr-grid',...items),note=s=>el('p','vpr-note',s);
  const strong=s=>el('strong','',s),title=s=>el('h3','',s),text=s=>el('p','',s);
  const fold=(label,...items)=>el('details','vpr-fold',el('summary','',label),...items);
  const metric=(name,value,highlight=false)=>el('div','vpr-number'+(highlight?' vpr-focus':''),el('span','',name),strong(value));
  function button(label,click,primary=false){
    const b=el('button','hw-btn'+(primary?' vpr-main':''),label);b.type='button';b.addEventListener('click',click);return b;
  }
  function link(href,label){
    if(!/^https:\/\//i.test(href))return null;
    const a=el('a','',label);Object.assign(a,{href,target:'_blank',rel:'noopener noreferrer'});return a;
  }
  function field(label,name,value='',props={}){
    const input=el('input','hw-input');
    Object.assign(input,{name,required:true,maxLength:100},props);input.value=value;
    return el('label','hw-label',label,input);
  }
  const amount=(label,name,value='')=>field(label,name,value,{type:'number',min:0,max:9999999999.99,step:.01,inputMode:'decimal'});
  function check(label,name='approved',required=true){
    const input=el('input');Object.assign(input,{type:'checkbox',name,required});
    return el('label','vpr-check',input,el('span','',label));
  }
  function form(action,send,...items){
    const submit=el('button','hw-btn vpr-main',action);submit.type='submit';
    const f=el('form','vpr-form',...items,submit);
    f.addEventListener('submit',e=>{e.preventDefault();send(Object.fromEntries(new FormData(f)),f);});return f;
  }
  function download(value,filename,type){
    const a=el('a');a.download=filename;
    a.href=URL.createObjectURL(new Blob([value],{type}));a.click();setTimeout(()=>URL.revokeObjectURL(a.href),5000);
  }
  function shoppingList(batch){
    const rows=[['Supplier','Part','Supplier SKU','Required','Unit USD','Freight USD','Expected USD','Checked','URL','Approved','Order reference','Actual USD','Received','Outstanding']];
    for(const [key,p] of Object.entries(batch.spec.items)){
      const order=batch.work.purchases[key]||{},received=order.received||0;
      rows.push([p.supplier,p.name,p.sku,p.count,(p.unit_price/100).toFixed(2),(p.freight/100).toFixed(2),(p.total/100).toFixed(2),
        p.date,p.url,order.approved_at||'',order.reference||'',order.paid==null?'':(order.paid/100).toFixed(2),received,p.count-received]);
    }
    const escape=v=>'"'+String(v).replace(/^[\s\u0000-\u001f]*[=+@\-\uFF1D\uFF0B\uFF20\uFF0D]/,m=>"'"+m).replaceAll('"','""')+'"';
    download('\uFEFF'+rows.map(r=>r.map(escape).join(',')).join('\r\n'),'vp3-purchases-'+batch.id+'.csv','text/csv;charset=utf-8');
  }
  function mount({root,trigger,active,send,pricing}){
    const status=el('div','vpr-status'),body=el('fieldset','vpr-body');
    status.setAttribute('role','status');root.append(status,body);trigger.hidden=false;
    let working=false,current=null;
    const reveal=element=>element.scrollIntoView({block:'start',behavior:'instant'});
    function show(value){
      root.hidden=!value;trigger.setAttribute('aria-expanded',String(value));
      trigger.textContent=value?'Hide production':'Production';
    }
    async function run(action,data,render){
      if(working||!active())return;
      working=true;body.disabled=true;trigger.disabled=true;show(true);
      root.setAttribute('aria-busy','true');status.textContent='Updating production…';
      try{
        const result=await send(action,data);
        if(!active())return;
        status.textContent='';render(result);
      }catch(e){
        if(!active())return;
        status.replaceChildren(text(e.message),button('All batches',()=>list()));
        if(current)status.append(button('Reload saved batch',()=>get(current.id)));
        reveal(root);
      }finally{
        if(active()){body.disabled=false;trigger.disabled=false;root.removeAttribute('aria-busy');}
        working=false;
      }
    }
    function get(id){void run('prod_get',{batch_id:id},r=>renderBatch(r.batch));}
    function list(offset=0){
      current=null;
      void run('prod_list',{offset},r=>{
        body.replaceChildren(row(title('Production runs'),button('Refresh',()=>list(offset))),
          note('Private to this account. Open a batch to resume it. For a new run, save an estimate and choose Plan production.'));
        if(!r.batches.length)body.append(box(strong('No runs here yet'),button('Go to pricing',()=>{show(false);pricing();})));
        for(const b of r.batches){
          body.append(box(row(strong(b.name),el('span','vpr-pill',stages[b.stage])),
            note(b.units+' units · Build revision '+b.build_revision+' · '+new Date(b.updated_at*1000).toLocaleString()),
            button('Open batch',()=>get(b.id))));
        }
        body.append(row(offset?button('Previous',()=>list(Math.max(0,offset-30))):null,r.more?button('Next',()=>list(offset+30)):null));
        reveal(root);
      });
    }
    trigger.addEventListener('click',()=>{if(!active()||working)return;if(root.hidden)list();else show(false);});
    function sources(build,part,add){
      const url=field('Product page','supplier_page','',{type:'url',placeholder:'https://…',maxLength:1000,required:false});
      const input=url.querySelector('input'),result=el('div','vpr-results');result.setAttribute('aria-live','polite');
      const query=encodeURIComponent(part.name);
      const links=row(link('https://www.digikey.com/en/products/result?keywords='+query,'Search DigiKey'),
        link('https://www.mouser.com/c/?q='+query,'Search Mouser'),link('https://www.adafruit.com/search?q='+query,'Search Adafruit'));
      const existing=[...new Set(part.offers.map(o=>o.url).filter(Boolean))];
      const choices=row(...existing.map((u,i)=>button('Use source '+(i+1),()=>{input.value=u;result.replaceChildren();})));
      const lookup=button('Check supplier page',async()=>{
        if(!active()||!input.value.trim()){result.textContent='Enter a supplier product URL first.';return;}
        lookup.disabled=true;result.textContent='Checking price and availability…';input.readOnly=true;
        try{
          const found=await send('prod_supplier',{id:build.id,expected_revision:build.revision,key:part.key,url:input.value.trim()});
          if(!active()||!result.isConnected)return;
          result.replaceChildren(link(found.source,'Open product page'));
          if(!found.offers.length)result.append(note('No supported USD offer found. Check the page and enter a dated quote.'));
          for(const item of found.offers){
            const q=item.quote;
            const use=button('Use as private quote',()=>{
              if(!active()||!item.available)return;
              if(!add({...q})){result.textContent='Remove a quote or wait for the estimate to finish saving.';return;}
              use.disabled=true;use.textContent='Quote added';
            });
            use.disabled=!item.available;
            result.append(box(strong(item.name),text([q.sku,money(q.price)+' each',item.available?(q.stock==null?'Confirm quantity':q.stock+' available'):'Stock unavailable or unconfirmed',q.date].filter(Boolean).join(' · ')),
              note('Check the part number and price tier. Add inbound freight before saving.'),use));
          }
        }catch(e){if(active())result.textContent=e.message;}
        finally{lookup.disabled=false;input.readOnly=false;}
      });
      input.addEventListener('input',()=>result.replaceChildren());
      const details=fold('Find suppliers & check prices',note('Search links send the part name to the selected supplier when opened. A page check reads public USD offers from DigiKey, Mouser, Adafruit or Voltaic V-series. No purchase is placed.'),
        links,choices,url,lookup,result);details.classList.add('vpr');return details;
    }
    function plan(build,estimate,apply){
      const anchor={id:build.id,expected_revision:build.revision,plan_revision:estimate.revision,review:estimate.review};
      const units=estimate.inputs.units,id=crypto.randomUUID();
      current=null;
      void run('prod_compare',anchor,r=>{
        body.replaceChildren(row(title('Plan production'),button('All batches',()=>list())),
          strong(build.draft.name),note('Design revision '+build.revision+' · Estimate '+estimate.revision+' · USD. Each scenario rechecks the chosen sources and quantity required.'));
        const scenarios=grid();
        for(const trial of r.scenarios){
          const count=trial.units,t=trial.totals;
          const card=box(strong(count+(count===1?' unit':' units')));
          if(!t){card.append(note(trial.error));scenarios.append(card);continue;}
          const lines=fold('Materials');
          for(const p of trial.items)lines.append(text(p.count+' × '+p.name),note([p.supplier,p.reason||money(p.cost)].filter(Boolean).join(' · ')));
          card.append(metric('Unit cost',money(t.unit),count===units),
            note(t.missing?t.missing+' lines need a price or stock':'Batch '+money(t.batch)+' · Potential profit '+money(t.profit_batch)),lines);
          if(count===units)card.append(el('span','vpr-pill','Saved quantity'));
          else card.append(button('Use '+count,()=>{
            if(!apply(count)){status.textContent='The estimate changed. Reopen Plan production.';return;}
            show(false);
          }));
          scenarios.append(card);
        }
        body.append(scenarios);
        const blockers=estimate.checks.filter(c=>c.severity==='block');
        if(estimate.totals.missing||blockers.length){
          body.append(note('Resolve the remaining supplier or compatibility gaps, then save the estimate again.'));reveal(root);return;
        }
        const submit=form('Start batch',values=>{
          void run('prod_start',{...anchor,batch_id:id,name:values.batch_name,approved:!!values.approved},out=>renderBatch(out.batch));
        },field('Batch name','batch_name',(build.draft.name+' · '+units+' units').slice(0,100)),
        check('I reviewed this design, its compatibility notes and the '+units+'-unit material list. Save the plan without ordering parts.'));
        body.append(box(title('Start with '+units+(units===1?' unit':' units')),
          note('Estimated cost '+money(estimate.totals.batch)+' · Parts '+money(estimate.totals.parts_batch)+'. Changes to the estimate will not rewrite this batch.'),
          ...estimate.checks.map(c=>note(c.text)),submit));
        reveal(root);
      });
    }
    function change(operation,detail,section){
      if(!current||!active()||working)return;
      const data={batch_id:current.id,revision:current.revision,event_id:crypto.randomUUID(),operation,detail};
      void run('prod_change',data,r=>renderBatch(r.batch,section));
    }
    function purchases(b){
      const section=el('div','vpr-group',row(title('Purchase list'),button('Export purchase CSV',()=>shoppingList(b))),
        note('Approve one line at a time. Place any order yourself on the supplier site, then log its reference and total here. Store reservations use the same stock as checkout. The first assembly step consumes reserved parts.'));
      const groups=new Map();
      for(const [key,part] of Object.entries(b.spec.items)){
        const order=b.work.purchases[key]||{},received=order.received||0,remaining=part.count-received;
        if(!groups.has(part.supplier)){
          const group=el('div','vpr-vendor',strong(part.supplier));
          groups.set(part.supplier,group);section.append(group);
        }
        const card=fold(part.name+' · '+(remaining?(order.reference?remaining+' outstanding':order.approved_at?'Approved':'Review'):'Received'),
          text(part.count+' × '+money(part.unit_price)+' + '+money(part.freight)+' freight = '+money(part.total)),
          note([part.sku,'Checked '+part.date,received+' of '+part.count+' received'].filter(Boolean).join(' · ')),
          part.url?link(part.url,'Open supplier page'):null);
        card.dataset.purchase=key;
        if(order.reference)card.append(note('Order '+order.reference+' · '+money(order.paid)+' actual · '+money(order.paid-part.total)+' vs estimate'));
        const stock=b.stock?.[key];
        if(order.inventory==='reserved')card.append(note('Store stock reserved until assembly starts.'),form('Release reservation',v=>change('unreserve',{key,approved:!!v.approved},key),check('Return unused parts to available inventory.')));
        if(order.inventory==='consumed')card.append(note('Store stock consumed at assembly.'));
        if(stock&&!order.approved_at&&b.stage==='purchasing'){
          card.append(note(stock.sku+' · '+stock.free+' available · '+part.count+' needed'));
          if(stock.free>=part.count)card.append(form('Reserve Store parts',v=>change('reserve',{key,revision:stock.revision,cost:cents(v.cost),approved:!!v.approved},key),
            amount('Total cost of these parts ($)','cost'),check('Set aside '+part.count+' from Store stock for this run.')));
        }
        if(b.stage==='purchasing'&&remaining){
          if(!order.approved_at){
            card.append(form('Approve line',v=>change('approve',{key,approved:!!v.approved},key),check('I checked this part, price and quantity with the supplier.')));
          }else if(!order.reference){
            card.append(form('Log external order',v=>change('order',{key,reference:v.reference,paid:cents(v.paid),approved:!!v.approved},key),
              grid(field('Order reference','reference'),amount('Total paid incl. freight ($)','paid')),
              check('I placed the order outside VP3 and checked the amount.')));
          }else{
            card.append(form('Record delivery',v=>change('receive',{key,received:Number(v.received)},key),
              field('Total received to date','received','',{type:'number',min:received+1,max:part.count,step:1})));
          }
        }
        groups.get(part.supplier).append(card);
      }
      return section;
    }
    function diagram(spec){
      const graph=el('div','vpr-map');
      const board=spec.items.board;
      const included=spec.bom.filter(p=>!Object.values(spec.items).some(i=>i.name===p.name));
      graph.append(el('div','vpr-hub',note('Board'),strong(board.name),included.length?note('Bundled parts · '+included.map(p=>p.name).join(', ')):null));
      const branches=el('div','vpr-branches');
      const groups=[
        ['Power',key=>['battery','supply'].includes(key)],
        ['Interfaces',key=>['data','interface','speaker'].includes(key)],
        ['Additional parts',key=>key.startsWith('part-')]
      ];
      for(const [name,include] of groups){
        const items=Object.entries(spec.items).filter(([key])=>include(key)).map(([,p])=>p.quantity+' × '+p.name);
        if(items.length)branches.append(el('div','vpr-node',strong(name),...items.map(note)));
      }
      graph.append(branches);return graph;
    }
    function assembly(b){
      const done=b.work.steps.length;
      const area=el('div','vpr-group',title('Assembly · '+done+' of '+b.spec.steps.length),
        note('Component groups per device. Use the approved drawings and manufacturer instructions for physical connections.'),
        diagram(b.spec),fold('Design checks',...b.spec.checks.map(c=>text(c.text))));
      const steps=el('ol','vpr-steps');
      b.spec.steps.forEach((step,i)=>{
        const item=el('li',i<done?'done':i===done&&b.stage==='assembly'?'next':'',strong(step.title));
        if(i===done&&b.stage==='assembly'){
          item.append(text(step.instruction),form('Complete step',v=>change('step',{index:i,note:v.observation},'assembly'),
            field('Work completed or procedure reference','observation','',{maxLength:600})));
        }else if(i<done)item.append(note(b.work.steps[i].note+' · '+new Date(b.work.steps[i].at).toLocaleString()));
        else item.append(note(step.instruction));
        steps.append(item);
      });
      area.append(steps);return area;
    }
    function inspections(b){
      const w=b.work;
      const area=el('div','vpr-group',title('Physical inspection'),
        grid(metric('Tested',w.tested+' / '+b.spec.costs.units),metric('Passed',String(w.passed)),
          metric('On hold',String(w.tested-w.passed-w.scrapped)),metric('Scrapped',String(w.scrapped))));
      const editable=['inspection','costs','ready'].includes(b.stage);
      const serial=field('Device serial','serial','',{maxLength:64,pattern:'[A-Za-z0-9][A-Za-z0-9._\\x2d]{0,63}'});
      const select=el('select','hw-select');select.name='result';
      select.add(new Option('Hold for review','hold'));select.add(new Option('Passed','pass'));select.add(new Option('Scrap permanently','scrap'));
      const list=el('div','vpr-group');
      if(editable){
        const inspection=form('Save inspection',v=>change('quality',{
          serial:v.serial,result:v.result,fit:!!v.fit,power:!!v.power,function:!!v.function,software:!!v.software,note:v.observation,approved:!!v.approved
        },'inspection'),grid(serial,el('label','hw-label','Result',select)),
        note('Record one physical test at a time. A pass requires all four checks. Retest held units using the same serial.'),
        grid(check('Fit and enclosure','fit',false),check('Power check','power',false),check('Intended function','function',false),check('Software and SDK','software',false)),
        field('Observation, defect or corrective action','observation','',{maxLength:600}),
        check('I confirm this physical test and the selected outcome. Scrapping is permanent.'));
        select.addEventListener('change',()=>{inspection.elements.approved.checked=false;});
        inspection.elements.serial.addEventListener('input',()=>{inspection.elements.approved.checked=false;});
        area.append(inspection);
      }
      if(b.units.length){
        const filter=field('Find serial','filter','',{type:'search',required:false});
        const draw=()=>{
          const query=filter.querySelector('input').value.trim().toUpperCase();
          list.replaceChildren();
          const matches=b.units.filter(unit=>unit.serial.includes(query));
          if(matches.length>40)list.append(note('Showing 40 of '+matches.length+'. Search by serial to narrow the list.'));
          for(const unit of matches.slice(0,40)){
            const report=unit.report;
            const checks=['fit','power','function','software'].filter(key=>report[key]).join(', ');
            const item=fold(unit.serial+' · '+(unit.released?'Transferred':unit.result),text(report.note),note('Recorded '+new Date(report.at).toLocaleString()+' · '+(checks||'No passed checks')));
            if(editable&&unit.result!=='scrap')item.append(button('Retest unit',()=>{
              const f=area.querySelector('form');f.reset();f.elements.serial.value=unit.serial;f.elements.result.focus();reveal(f);
            }));
            list.append(item);
          }
          if(!matches.length)list.append(note('No matching serial.'));
        };
        filter.addEventListener('input',draw);draw();area.append(filter,list);
      }
      return area;
    }
    function costs(b){
      const c=b.cost,w=b.work,inBatch=b.spec.costs;
      const area=el('div','vpr-group',title('Actual batch costs'),
        grid(metric('Parts paid',money(c.parts_spend)),metric('Total recorded',money(c.actual)),metric('Over / under estimate',money(c.variance)),
          metric('Cost per passed unit',money(c.cost_per_pass)),metric('Potential batch profit',money(c.potential_profit)),metric('Profit vs plan',money(c.profit_delta))),
        note('Profit assumes every passed unit sells at '+money(inBatch.retail||null)+' with the estimated processing fees. Scrapped units add cost without revenue. Unresolved tests keep profit open.'));
      if(['inspection','costs','ready'].includes(b.stage)){
        const fields=grid();
        for(const [key,label] of [['labor','Labor'],['setup','Setup'],['packaging','Packaging'],['shipping','Shipping']]){
          fields.append(amount(label+' for batch ($)',key,w.overhead?w.overhead[key]/100:''));
        }
        area.append(form('Save actual costs',v=>change('costs',Object.fromEntries(Object.entries(v).map(([k,n])=>[k,cents(n)])),'costs'),
          note('Use batch totals. Include inbound freight in the purchase lines only. Enter 0 for a cost you did not incur.'),fields));
      }
      return area;
    }
    function transfer(b){
      const area=el('div','vpr-group',title('Finished inventory')),p=b.destination,count=b.work.passed-b.work.released;
      if(b.work.released)area.append(strong(b.work.released+(b.work.released===1?' unit transferred':' units transferred')),note('The Store keeps its existing visibility and sale settings.'));
      if(p){
        area.append(text(p.title+' · '+p.sku),note('Status '+p.status+' · Stock on hand '+p.stock+' · Price '+money(p.price)));
        if(b.stage==='ready'){
          area.append(form('Transfer '+count+(count===1?' unit':' units'),v=>{
            change('release',{count,product_revision:p.revision,approved:!!v.approved},'transfer');
          },check('I approve moving '+count+' passed units to this product. An existing live listing can sell them immediately.')));
        }
        area.append(button('Review Store product',()=>{if(active())void window.VP3HardwareStoreV1?.open(null,{tab:'catalog',productId:p.id});}));
      }else if(!b.work.released){
        area.append(note('A Store administrator needs a matching manufactured draft for this exact build revision and parts list. Create the draft from the saved estimate, then reload this batch.'));
      }
      return area;
    }
    function renderBatch(b,focus=''){
      current=b;
      const w=b.work,n=b.spec.costs.units,completed=b.stage==='closed'||b.stage==='cancelled';
      const header=el('div','vpr-banner',
        row(el('span','vpr-pill',stages[b.stage]),note('Batch revision '+b.revision)),
        title(b.name),note(b.spec.design+' · Design '+b.build_revision+' · Estimate '+b.plan_revision),
        grid(metric('Planned units',String(n)),metric('Estimated cost',money(b.spec.estimate.batch)),
          metric('Lines received',b.cost.delivered+' / '+Object.keys(b.spec.items).length),metric('Passed',String(w.passed))));
      const downloadRecord=button('Export batch',async()=>{
        if(!active())return;
        downloadRecord.disabled=true;
        try{
          const history=[...b.history];
          while(history.length&&history.at(-1).revision>1){
            const before=history.at(-1).revision;
            const next=await send('prod_history',{batch_id:b.id,before_revision:before});
            if(!active()||!downloadRecord.isConnected)return;
            if(!next.history.length||next.history[0].revision!==before-1)throw new Error('The batch history is incomplete. Reload and try again.');
            history.push(...next.history);
          }
          download(JSON.stringify({schema:'vp3.hardware-batch.v3',currency:'USD',money_unit:'cents',batch:{...b,history}},null,2),'vp3-batch-'+b.id+'.json','application/json');
        }catch(e){if(active())status.textContent=e.message;}
        finally{downloadRecord.disabled=false;}
      });
      body.replaceChildren(row(button('All batches',()=>list()),button('Reload batch',()=>get(b.id)),downloadRecord),header);
      if(w.cancelled)body.append(note('Cancelled · '+w.cancelled));
      const tabs=row(),content=el('div');body.append(tabs,content);
      const sections={purchasing:['Purchases',purchases],assembly:['Assembly',assembly],inspection:['Quality',inspections],costs:['Costs',costs],transfer:['Inventory',transfer]};
      function display(key){
        for(const b of tabs.children)b.setAttribute('aria-pressed',String(b.dataset.section===key));
        content.replaceChildren(sections[key][1](current));content.dataset.current=key;
      }
      for(const [key,[label]] of Object.entries(sections)){
        const tab=button(label,()=>display(key));tab.dataset.section=key;tabs.append(tab);
      }
      const history=fold('Recent activity · '+b.history.length);
      for(const e of b.history){
        const d=e.detail;
        history.append(note('v'+e.revision+' · '+new Date(e.at).toLocaleString()+' · '+labels[e.operation]),
          text([b.spec.items[d.key]?.name,d.reference,d.serial,d.result,d.note,d.reason,d.received!=null?d.received+' received':'',
            d.paid!=null?money(d.paid):'',e.operation==='costs'?money(Object.values(d).reduce((a,v)=>a+v,0)):''].filter(Boolean).join(' · ')));
      }
      if(b.revision>b.history.length)history.append(note('Export the batch for all '+b.revision+' recorded revisions.'));
      body.append(history);
      if(!completed)body.append(fold('Cancel this run',form('Cancel batch',v=>change('cancel',{reason:v.reason,approved:!!v.approved}),
        field('Reason','reason','',{maxLength:300}),check('Close this batch permanently. External orders will remain unchanged.'))));
      const next=({ready:'transfer',closed:'transfer',cancelled:'purchasing'})[b.stage]||b.stage;
      const section=focus==='costs'&&b.stage==='ready'?'transfer':focus==='inspection'&&b.stage==='costs'?'costs':
        focus==='assembly'&&b.stage==='inspection'?'inspection':Object.hasOwn(sections,focus)?focus:next;
      display(section);
      const item=Array.from(content.querySelectorAll('[data-purchase]')).find(r=>r.dataset.purchase===focus);
      if(item){item.open=true;reveal(item);}
      else if(focus&&section==='assembly'&&content.querySelector('li.next'))reveal(content.querySelector('li.next'));
      else reveal(root);
    }
    return {sources,plan};
  }
  window.VP3HardwareProductionV3=Object.freeze({mount});
})();
