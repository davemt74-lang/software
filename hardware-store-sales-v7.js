(() => {
  'use strict';
  const names={manufactured:'Devices',kit:'Kits',accessory:'Components'};
  const dollars=n=>Number.isSafeInteger(n)?new Intl.NumberFormat('en-US',{style:'currency',currency:'USD'}).format(n/100):'Incomplete';
  const percent=n=>n===null?'—':n.toFixed(1)+'%';
  const single=n=>n===null?'Unknown':String(n);
  const moneyRows=[['gross','Product sales'],['credits','Merchandise credits'],['net','Net product sales'],['shipping','Net shipping collected'],
    ['tax','Net tax excluded'],['goods','Product costs'],['fees','Processing'],['postage','Postage'],['packaging','Extra packaging'],['labor','Extra labor'],['service','Other service']];
  function list(ui,rows){
    const dl=ui.node('dl',undefined,'v7-list');
    for(const [key,value] of rows)dl.append(ui.node('dt',key),ui.node('dd',value));
    return dl;
  }
  function fields(ui,record,definitions,save,title){
    const {node,input,label,button}=ui,form=node('form',undefined,'v7-form'),grid=node('div',undefined,'vps-form-grid');
    const controls=[];
    for(const [key,name,type='money',optional=false] of definitions){
      const integer=type==='count',product=type==='product';
      const n=product?record.values.unit_costs[key]:record.values[key];
      const box=input(key,n==null?'':integer?String(n):(n/100).toFixed(2),{required:!optional,inputMode:integer?'numeric':'decimal',maxLength:12});
      box.pattern=integer?'[0-9]+':'[0-9]+([.][0-9]{1,2})?';
      box.title=integer?'Enter a whole number.':'Use a positive amount or zero, with up to two decimal places.';
      grid.append(label(name,box,product));controls.push({box,key,integer,product});
    }
    const submit=button(title,null,true);submit.type='submit';
    const status=node('span',undefined,'v7-feedback');status.setAttribute('role','status');
    form.append(grid,submit,status);
    form.addEventListener('submit',e=>{
      e.preventDefault();
      const values=record.items?{unit_costs:{}}:{};
      for(const {box,key,integer,product} of controls){
        const [whole,fraction='']=box.value.split('.');
        const value=box.value===''?null:integer?Number(whole):Number(whole+fraction.padEnd(2,'0'));
        if(product){if(value!==null)values.unit_costs[key]=value;}else values[key]=value;
      }
      ui.run(async()=>{
        status.textContent='Saving…';
        try{await save(values);status.textContent='Saved.';}
        catch(error){status.textContent=error.message;throw error;}
      });
    });
    return form;
  }
  function costs(parent,id,ui,refresh){
    const {node,button,request,notify}=ui;
    const box=node('section',undefined,'v7-costs');
    function reset(saved=false){
      const open=button('Record actual costs',edit);
      box.replaceChildren(open);
      if(saved)box.append(node('span','Costs saved.','v7-feedback'));
      if(box.isConnected)open.focus();
    }
    const edit=()=>ui.run(async()=>{
      const {record}=await request('sales_costs',{id});
      const definitions=Object.entries(record.items).map(([key,name])=>[key,name+' · unit cost ($)','product',true]);
      definitions.push(['postage','Actual postage ($)','money',true],['fees','Total processing fees ($)','money',true],
        ['packaging','Extra packaging ($)'],['labor','Extra labor ($)'],['service','Other service costs ($)'],
        ['shipping_credit','Shipping credit ($)'],['tax_credit','Tax credit ($)']);
      const form=fields(ui,record,definitions,async values=>{
        await request('sales_costs_save',{id,source_revision:record.source_revision,revision:record.revision,values});
        if(refresh)await refresh();
        else reset(true);
        notify('Order costs saved.');
      },'Save order costs');
      form.append(button('Cancel',()=>reset()));
      box.replaceChildren(node('h4','Full order · '+id.slice(0,8)),node('p','Shipping '+dollars(record.shipping)+' · Tax '+dollars(record.tax)+' · Verified credits '+dollars(record.credit)),
        node('p','Enter full order totals, even when filtering by product. Blank postage assumes the original shipping charge. Blank fees and unit costs use available estimates. Add only costs outside the batch.'),
        node('p','Only allocate the shipping and tax portions of verified, unassigned credits. Saving never issues a refund.'),form);
      form.querySelector('input')?.focus();
    });
    reset();parent.append(box);
  }
  function trend(parent,report,ui){
    const {node,button}=ui,block=node('section',undefined,'v7-panel'),bar=node('div',undefined,'v7-line');
    const plot=node('div',undefined,'v7-plot'),detail=node('div',undefined,'v7-detail');
    detail.setAttribute('aria-live','polite');
    const metrics=[['revenue','Revenue'],['expenses','Expenses'],['profit','Net profit']];
    const metric=ui.select('trend',metrics,'profit');
    bar.append(node('h3','Period trend'),ui.label('Chart metric',metric));
    function draw(){
      const key=metric.value,series=report.series,values=series.map(r=>r[key]);
      const hi=Math.max(0,...values),lo=Math.min(0,...values),span=hi-lo||1;
      const zero=hi===0&&lo===0?85:8+84*hi/span;
      plot.replaceChildren();
      function choose(selected,r){
        for(const item of plot.children)item.setAttribute('aria-pressed',String(item===selected));
        detail.textContent=(r.start===r.end?r.start:r.start+' – '+r.end)+'  ·  '+r.units+' units  ·  Revenue '+dollars(r.revenue)+'  ·  Expenses '+dollars(r.expenses)+'  ·  Profit '+dollars(r.profit);
      }
      for(const r of series){
        const value=r[key],col=button('',()=>choose(col,r));
        col.className='v7-col';col.title=r.start+' – '+r.end+' · '+dollars(value);col.setAttribute('aria-label',col.title);
        const area=node('span',undefined,'v7-range'),fill=node('span',undefined,'v7-bar'),base=node('span',undefined,'v7-zero');
        const h=84*Math.abs(value)/span;
        fill.style.top=(value>0?zero-h:zero)+'%';fill.style.height=h+'%';base.style.top=zero+'%';
        if(value===null){fill.textContent='?';fill.classList.add('v7-na');}
        if(value<0)fill.classList.add('v7-down');
        area.append(base,fill);col.append(area);plot.append(col);
      }
      choose(plot.lastChild,series.at(-1));
    }
    metric.addEventListener('change',draw);draw();
    const scale=node('div',undefined,'v7-line v7-scale');scale.append(node('span',report.start),node('span',report.end));
    block.append(bar,plot,scale,detail);parent.append(block);
  }
  function summary(parent,r,ui){
    const {node}=ui,now=r.current,then=r.previous;
    const grid=node('div',undefined,'v7-stats');
    for(const [key,label] of [['revenue','Revenue'],['expenses','Expenses'],['profit','Net profit'],['margin','Margin']]){
      const fmt=key==='margin'?percent:dollars,stat=node('section',undefined,'v7-stat');
      stat.dataset.metric=key;
      stat.append(node('span',label),node('strong',fmt(now[key])),node('small','Prior '+fmt(then[key])));
      if(now[key]<0)stat.classList.add('v7-loss');
      grid.append(stat);
    }
    parent.append(grid);
    if(!now.orders)parent.append(ui.note('No verified shipped orders in this period. You can still review stock and set cost assumptions.'));
    else if(now.unknown)parent.append(ui.note('Profit is incomplete. Check costs and unresolved payments below.',true));
    else if(now.estimated)parent.append(ui.note('Estimated results include assumed costs. Enter actual postage, processing and unit costs in the order list.'));
    const panels=node('div',undefined,'v7-panels'),breakdown=node('details',undefined,'v7-panel');
    breakdown.open=window.matchMedia('(min-width: 1050px)').matches;
    breakdown.append(node('summary','How profit is calculated'),list(ui,moneyRows.map(([key,label])=>[label,dollars(now[key])])),
      node('p','Revenue includes net merchandise and shipping, excluding tax. Net profit subtracts product and fulfillment costs, including replacements. Margin divides profit by net merchandise sales.'),
      node('p','Shipped orders are grouped by the original payment date in UTC. Refunds and disputes update that period. Unassigned credits reduce merchandise first. Shared costs are split by item value. Estimates use per-unit processing fees and assume original shipping equals postage.'));
    trend(panels,r,ui);panels.append(breakdown);parent.append(panels);
  }
  function product(parent,r,ui,reload,focus){
    const {node,request}=ui,detail=node('details',undefined,'v7-panel v7-product'),head=node('summary');
    const n=r.current,f=r.forecast,p=r.pricing,v=r.plan.values;
    detail.dataset.salesProduct=r.id;
    head.append(node('strong',r.title),node('span',r.sku+' · '+names[r.kind]+' · '+n.sold+' sold · '+dollars(n.profit)+' profit'));
    if(Object.keys(r.warnings).length)head.append(node('small','Review','v7-flag'));
    detail.append(head);
    for(const [key,text] of Object.entries(r.warnings))detail.append(ui.note(text,key!=='growth'));
    const panels=node('div',undefined,'v7-panels');
    function section(title,rows,description){
      const el=node('section',undefined,'v7-box');el.append(node('h4',title),list(ui,rows),node('p',description));panels.append(el);
    }
    section('Sales and profit',[['Revenue',dollars(n.revenue)],['Expenses',dollars(n.expenses)],['Credits',dollars(n.credits)],
      ['Net profit',dollars(n.profit)],['Margin',percent(n.margin)],['Prior profit',dollars(r.previous.profit)],['Prior margin',percent(r.previous.margin)],
      ['Replacements',n.replaced],['Reversed units',n.reversed]],n.unknown?'Check payment status or missing unit costs.':n.estimated?'Includes estimated costs.':'Based on recorded costs.');
    const supply=f.supply,stock=supply.capacity===null?single(null):supply.capacity+' units';
    section('Stock outlook',[['Available',single(f.free)],['Last 30 days',f.volume+' sold'],['Prior 30 days',f.prior_volume+' sold'],['Units per day',f.daily],
      ['Supply + build',f.lead===null?'Set lead time':f.lead+' days'],['Stock runs out',f.stockout||'—'],['Reorder at',f.point??'—'],['Plan to add',f.reorder],
      ['Supplier capacity',stock],['Uncovered units',f.shortfall??'—']],f.risk+'. '+(supply.source==='operator'?'Manual':'Catalog')+' supply · '+supply.status.replaceAll('_',' ')+(supply.date?' · '+supply.date:'')+'. Includes '+v.buffer+' buffer days and 30 days of new stock when due.');
    const priced=x=>x===null?'—':dollars(x);
    section('Price guidance',[['Listed price',priced(r.price)],['Unit cost',priced(p.unit)],['Extra per unit',dollars(p.extra)],['Fee model',p.bps===null?'—':(p.bps/100)+'% + '+dollars(p.fixed)],
      ['Break-even',priced(p.floor)],['At '+v.target/100+'% margin',priced(p.target)],['Suggested',priced(p.suggested)]],p.source+'. '+p.reason);
    detail.append(panels);
    if(r.status!=='archived'){
      const edit=node('details',undefined,'v7-editor');
      edit.append(node('summary','Edit planning assumptions'),node('p','Blanks use available batch, catalog or shipped data. Saving confirms the supplier count for 30 days. Clear it to use catalog evidence. Set both fee fields together. Planning costs may change estimates for past sales without recorded costs.'),
        fields(ui,r.plan,[['unit','Unit cost ($)','money',true],['target','Target margin (%)'],['bps','Processing (%)','money',true],['fixed','Fixed fee ($)','money',true],
          ['lead','Supplier lead days','count',true],['build','Build days','count'],['buffer','Buffer days','count'],['capacity','Supplier units available','count',true]],
        async values=>{
          await request('sales_plan',{id:r.id,revision:r.plan.revision,source_revision:r.revision,values});
          await reload(r.id);ui.notify('Planning assumptions saved. Catalog price and stock are unchanged.');
        },'Save planning assumptions'));
      detail.append(edit);
    }
    detail.open=focus===r.id;parent.append(detail);
    return detail;
  }
  function render(parent,r,ui,focus){
    const {node,label,select,button,run}=ui;
    const root=node('section',undefined,'v7-sales');root.dataset.salesDashboard=r.mode;parent.append(root);
    const filters={days:r.days,mode:r.mode,kind:r.kind,product:r.product,page:r.page};
    const reload=key=>ui.reload(filters,key);
    const header=node('div',undefined,'v7-line'),title=node('div');
    title.append(node('small',r.mode==='live'?'LIVE SALES':'TEST SALES','v7-mode'),node('h2','Sales dashboard'));
    header.append(title,button('Back to catalog',ui.back));root.append(header);
    const controls=node('div',undefined,'v7-controls');
    function filter(key,caption,choices){
      const box=select(key,choices,r[key]);
      box.addEventListener('change',()=>run(async()=>{
        const next={...filters,page:0,[key]:key==='days'?Number(box.value):box.value};
        if(key==='kind')next.product='';
        try{await ui.reload(next);}catch(e){box.value=r[key];throw e;}
      }));
      controls.append(label(caption,box));
    }
    filter('days','Period',[7,30,90,365].map(n=>[n,'Last '+n+' days']));
    filter('mode','Payments',[['live','Live'],['test','Test']]);
    filter('kind','Product type',[['all','All types'],...Object.entries(names)]);
    filter('product','Product',[['','All products'],...r.catalog.map(p=>[p.id,p.sku+' · '+p.title])]);
    root.append(controls,node('div',r.current.orders+(r.current.orders===1?' order':' orders')+' · '+r.current.sold+' sold · '+r.current.replaced+(r.current.replaced===1?' replacement':' replacements')+' · Compared with '+r.previous_start+' – '+r.previous_end+' UTC','v7-caption'));
    summary(root,r,ui);
    root.append(node('h3','Product performance'),node('p','Stock and pricing use the latest 30 days. Pricing includes recent credits, replacements and fulfillment overages. Suggestions never change listings or place orders.'));
    let target;
    for(const row of r.products){
      const card=product(root,row,ui,reload,focus||r.product);
      if(focus===row.id)target=card;
    }
    root.append(node('h3','Shipped orders'));
    if(!r.orders.length)root.append(node('p','No orders on this page.'));
    for(const order of r.orders){
      const card=node('details',undefined,'v7-panel v7-order'),m=order.metrics;
      card.open=focus===order.id;
      if(card.open)target=card;
      card.append(node('summary',order.day+' · '+order.id.slice(0,8)+' · '+dollars(m.profit)+' profit'+(m.estimated?' · Estimated':'')),
        list(ui,moneyRows.map(([key,name])=>[name,dollars(m[key])])));
      costs(card,order.id,ui,()=>reload(order.id));root.append(card);
    }
    if(r.page||r.more){
      const bar=node('div',undefined,'v7-line');
      for(const [delta,caption] of [[-1,'Newer orders'],[1,'Older orders']]){
        if(delta<0?r.page:r.more)bar.append(button(caption,()=>run(()=>ui.reload({...filters,page:r.page+delta},'orders'))));
      }
      root.append(bar);
    }
    if(focus==='orders')target=root.querySelector('.v7-order');
    if(target){target.querySelector('summary').focus({preventScroll:true});target.scrollIntoView({block:'start'});}
  }
  window.VP3StoreSalesV7=Object.freeze({render,costs});
})();
