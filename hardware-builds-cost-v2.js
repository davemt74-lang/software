// An estimate belongs to one saved build revision. The server owns all prices,
// compatibility checks and totals, including the final review before handoff.
(() => {
  'use strict';
  const usd=new Intl.NumberFormat('en-US',{style:'currency',currency:'USD'});
  const money=cents=>cents==null?'—':usd.format(cents/100);
  const element=(tag,text,cls)=>{
    const e=document.createElement(tag);
    if(text!=null)e.textContent=text;
    if(cls)e.className=cls;
    return e;
  };
  const group=(cls,...children)=>{const e=element('div',null,cls);e.append(...children);return e;};
  const hint=text=>element('p',text,'hw-small hw-muted');
  function button(title,action,primary=false){
    const b=element('button',title,'hw-btn'+(primary?' vpc-primary':''));b.type='button';
    b.addEventListener('click',action);return b;
  }
  function reference(item){
    const a=element('a',item.label||'Source');
    a.href=item.url;a.rel='noopener noreferrer';a.target='_blank';return a;
  }
  function label(title,input){
    const l=element('label',title,'hw-label');l.append(input);return l;
  }
  function field(key,title,value,type='number',opts={}){
    const input=element('input',null,'hw-input');input.type=type;input.name=key;
    if(type==='number')Object.assign(input,{min:0,step:.01,required:true,inputMode:'decimal'});
    Object.assign(input,opts);input.value=value??'';return label(title,input);
  }
  const amounts=[
    ['units','Batch size',1,10000],['budget','Cost limit / unit ($)'],['retail','Selling price ($)'],
    ['minutes','Minutes / unit',0,10080],['hourly','Labor / hour ($)'],['setup','Batch setup ($)'],
    ['packaging','Packaging / unit ($)'],['shipping','Shipping / unit ($)'],['fee_bps','Processing (%)'],
    ['fixed_fee','Fixed fee / sale ($)'],['margin_bps','Target margin (%)']
  ];
  function mount({root,trigger,active,send,research,production}){
    let build=null,plan=null,inputs=null,stamp=0,timer,busy=false,shellBusy=false,reviewed=false;
    let notice,metrics,save,create,stage,refresh,exportButton,listing,approve,checks,editor,compare;
    const rows=new Map();
    function sync(next,locked){
      shellBusy=locked;
      if(build?.id!==next?.id||build?.revision!==next?.revision){
        ++stamp;clearTimeout(timer);build=next;plan=null;busy=false;inputs=null;
        rows.clear();root.hidden=true;root.replaceChildren();
      }
      trigger.hidden=false;trigger.disabled=locked||busy;
      trigger.textContent=!build?'Save & price build':root.hidden?'Cost & pricing':'Hide pricing';
      trigger.setAttribute('aria-expanded',String(!root.hidden));
      if(plan)controls();
    }
    function controls(){
      const saved=reviewed&&plan.matches,allow=saved&&!plan.totals.missing&&plan.inputs.retail>0&&!plan.checks.some(c=>c.severity==='block');
      save.disabled=busy||shellBusy||!reviewed||saved;
      exportButton.disabled=busy||!reviewed;
      compare.disabled=busy||shellBusy||!saved;compare.title=saved?'Compare production quantities':'Save this estimate before comparing batches';
      refresh.disabled=busy;editor.disabled=busy;
      listing.hidden=!plan.can_create||!!plan.product_id;
      create.disabled=busy||shellBusy||!allow||!approve.checked;
      stage.textContent=!saved?'Save this estimate first.':!allow?'Resolve unpriced items, missing retail price or blocking checks.':'Review the fields below before creating the draft.';
      trigger.disabled=busy||shellBusy;
    }
    function show(){
      if(!build||busy)return;
      if(!plan)return void open();
      root.hidden=false;sync(build,shellBusy);
      root.scrollIntoView({block:'start'});
    }
    function toggle(){
      if(!build||busy)return;
      if(!plan)return void open();
      root.hidden=!root.hidden;sync(build,shellBusy);
      if(!root.hidden)root.scrollIntoView({block:'start'});
    }
    async function call(action,extra={}){
      const data={id:build.id,expected_revision:build.revision,...extra};
      if(action!=='cost_load')data.plan_revision=plan.revision;
      return (await send(action,data)).plan;
    }
    async function open(seed=null){
      if(!active()||!build||busy)return;
      const token=++stamp;clearTimeout(timer);root.hidden=false;
      root.replaceChildren(hint('Loading parts and prices…'));trigger.disabled=true;busy=true;
      try{
        const loaded=await call('cost_load');
        if(!active()||stamp!==token)return;
        plan=loaded;inputs=structuredClone(plan.inputs);
        const apply=seed&&!plan.revision&&(seed.budget||seed.retail);
        if(apply){inputs.budget=seed.budget;inputs.retail=seed.retail;}
        render();busy=false;sync(build,shellBusy);paint();
        root.scrollIntoView({block:'start'});
        if(apply)queue(0);
      }catch(e){
        if(!active()||stamp!==token)return;
        plan=null;busy=false;sync(build,shellBusy);root.replaceChildren(hint(e.message),button('Try again',()=>open(seed)));
      }
    }
    function queue(delay=320){
      if(!active()||!build||busy)return;
      const token=++stamp;clearTimeout(timer);reviewed=false;approve.checked=false;
      notice.textContent='Recalculating…';metrics.setAttribute('aria-busy','true');controls();
      for(const row of rows.values())row.total.textContent='Updating…';
      metrics.replaceChildren(hint('Checking quantities, stock and prices…'));
      timer=setTimeout(async()=>{
        if(!active()||stamp!==token)return;
        try{
          if(!editor.checkValidity())throw new Error('Complete the highlighted fields. Use up to two decimals for prices and percentages.');
          const next=await call('cost_review',{inputs});
          if(!active()||stamp!==token)return;
          plan=next;paint();
        }catch(e){if(active()&&stamp===token){notice.textContent=e.message;metrics.removeAttribute('aria-busy');}}
      },delay);
    }
    async function write(action){
      if(!active()||!build||!reviewed||busy||shellBusy)return;
      const draft=action==='cost_draft',token=++stamp;
      if(draft&&(!approve.checked||!listing.reportValidity()))return;
      const data=draft?{title:listing.elements.title.value,description:listing.elements.description.value,approved:true}:{inputs};
      busy=true;controls();notice.textContent='Checking the saved build and latest prices…';
      try{
        const next=await call(action,{review:plan.review,...data});
        if(!active()||stamp!==token)return;
        plan=next;paint();notice.textContent=draft?'Store draft created. It is private and unavailable for sale.':'Estimate saved privately · version '+plan.revision;
        if(draft)stage.parentNode.scrollIntoView({block:'nearest'});
      }catch(e){
        if(!active()||stamp!==token)return;
        reviewed=false;approve.checked=false;notice.textContent=e.message;
        if(draft)stage.textContent=e.message;
      }finally{if(active()&&stamp===token){busy=false;controls();}}
    }
    function quoteFields(part,row){
      const line=inputs.lines[part.key];
      row.quotes.replaceChildren();
      line.quotes.forEach((q,i)=>{
        const box=group('vpc-fields',
          field('supplier','Supplier',q.supplier,'text',{required:true,maxLength:100}),
          field('sku','Part number',q.sku,'text',{maxLength:80}),
          field('price','Price each ($)',q.price==null?'':q.price/100,'number',{min:.01}),
          field('stock','In stock (units)',q.stock,'number',{step:1,required:false,max:100000000}),
          field('freight','Inbound freight ($)',q.freight/100),
          field('date','Checked on (UTC)',q.date,'date',{required:true,max:plan.today}),
          field('url','HTTPS source',q.url,'url',{maxLength:1000,pattern:'https://.+'}));
        box.dataset.quote=i;
        box.addEventListener('input',event=>{
          const {name,value}=event.target;
          q[name]=['price','freight'].includes(name)?Math.round(Number(value)*100):name==='stock'?(value===''?null:Number(value)):value;
          queue();
        });
        const remove=button('Remove quote '+(i+1),()=>{
          line.quotes.splice(i,1);
          if(line.source.startsWith('quote-')){
            const index=Number(line.source.slice(6));
            if(index>=i)line.source=index===i?'auto':'quote-'+(index-1);
          }
          quoteFields(part,row);queue(0);
        });
        row.quotes.append(group('vpc-quote',element('strong','Private quote '+(i+1)),box,remove));
      });
      row.add.disabled=line.quotes.length>=4;
    }
    function partEditor(part){
      const line=inputs.lines[part.key],details=element('details',null,'vpc-part');
      details.dataset.part=part.key;
      const total=element('span'),summary=element('summary');
      summary.append(element('strong',part.name),total);details.append(summary);
      const row={total};rows.set(part.key,row);
      if(part.included){details.append(hint('Already in the '+part.included+' package. No separate charge.'));return details;}
      const quantity=field('quantity','Per device',line.quantity,'number',{min:part.minimum,max:1000,step:1});
      quantity.addEventListener('input',e=>{line.quantity=Number(e.target.value);queue();});
      row.source=element('select',null,'hw-select');
      row.source.addEventListener('change',()=>{line.source=row.source.value;queue(0);});
      row.offers=group('vpc-offers');row.quotes=group('vpc-quotes');
      row.add=button('Add quote',()=>{
        line.quotes.push({supplier:'',sku:'',price:null,stock:null,freight:0,date:plan.today,url:''});
        quoteFields(part,row);row.quotes.lastChild.querySelector('input').focus();queue(0);
      });
      const ask=button('Research in Chat',()=>research({...part,count:line.quantity*inputs.units}));
      const sources=production?.sources(build,part,offer=>{
        if(!active()||busy||!details.isConnected||line.quotes.length>=4)return false;
        line.quotes.push(offer);quoteFields(part,row);queue(0);
        row.quotes.lastChild.querySelector('input[name=stock]').focus();return true;
      });
      details.append(group('vpc-fields',quantity,label('Source',row.source)),row.offers,
        group('vpc-row',...part.references.map(reference)),row.quotes,group('vpc-row',row.add,ask));
      if(sources)details.append(sources);
      quoteFields(part,row);return details;
    }
    function render(){
      notice=element('p',null,'vpc-notice');notice.setAttribute('role','status');
      metrics=group('vpc-metrics');metrics.setAttribute('aria-live','polite');
      editor=element('fieldset');editor.append(element('legend','Manufacturing assumptions'));
      const fields=group('vpc-fields');
      for(const [key,title,min,max]of amounts){
        const scale=max?1:100,wrap=field(key,title,inputs[key]/scale,'number',max?{min,max,step:1}:{});
        wrap.addEventListener('input',e=>{inputs[key]=Math.round(Number(e.target.value)*scale);queue();});fields.append(wrap);
      }
      checks=element('ul');const review=element('details',null,'vpc-checks');
      review.open=true;review.append(element('summary','Compatibility & SDK review'),checks);
      editor.append(fields,hint('USD per unit unless marked batch. Zero means no cost assumed, or no budget or sale price set. Include engineering in setup. One item per sale. Taxes and returns excluded.'),
        element('h3','Bill of materials'),hint('Expand a part to compare batch prices. Automatic selection uses the lowest eligible total including inbound freight. Store prices use current inventory. Supplier quotes require confirmed stock and a check within 30 days. Freight defaults to zero.'),
        ...plan.bom.map(partEditor),review);
      save=button('Save estimate',()=>write('cost_save'),true);save.id='vpc-save';
      refresh=button('Check prices',()=>queue(0));
      exportButton=button('Export estimate',download);
      compare=button('Plan production',()=>{
        if(!active()||busy||!reviewed||!plan.matches)return;
        const currentBuild=build,approved=plan.review;
        production?.plan(build,plan,units=>{
          if(!active()||build!==currentBuild||!reviewed||plan.review!==approved||!plan.matches)return false;
          const input=editor.querySelector('[name=units]');input.value=units;
          input.dispatchEvent(new Event('input',{bubbles:true}));show();return true;
        });
      });
      compare.id='vpc-production';compare.hidden=!production;
      const reload=button('Reload saved',()=>{if(!busy&&(reviewed&&plan.matches||window.confirm('Discard edits and load the saved estimate?')))void open();});
      listing=element('form',null,'vpc-listing');listing.id='vpc-listing';
      const description=element('textarea',null,'hw-input');Object.assign(description,{name:'description',required:true,maxLength:2000,rows:3});
      approve=element('input');approve.type='checkbox';approve.name='approved';approve.addEventListener('change',controls);
      stage=hint('');create=button('Create Store draft',()=>write('cost_draft'),true);create.id='vpc-create';
      listing.addEventListener('submit',e=>e.preventDefault());
      listing.addEventListener('input',e=>{if(e.target!==approve){approve.checked=false;controls();}});
      listing.append(element('h3','Review Store draft'),stage,field('title','Product name','','text',{required:true,maxLength:160}),label('Product description',description),
        element('p',null,'vpc-transfer'),label('I approve these fields for a private Store draft.',approve),create);
      listing.querySelector('input[type=checkbox]').parentElement.className='hw-check';
      root.replaceChildren(group('vpc-row',element('h3','Cost & pricing'),hint(build.draft.name+' · revision '+build.revision)),metrics,
        notice,group('vpc-row',save,compare,refresh,exportButton,reload),editor,listing,group('vpc-link'));
    }
    function paint(){
      reviewed=true;controls();metrics.removeAttribute('aria-busy');
      const t=plan.totals;
      const metric=(name,value,warn=false)=>group('vpc-metric'+(warn?' vpc-warn':''),element('span',name),element('strong',value));
      metrics.replaceChildren(
        metric('Unit cost',money(t.unit)),metric('Profit / sale',money(t.profit),t.profit<0),
        metric('Margin after fees',t.margin_bps==null?'—':(t.margin_bps/100).toFixed(2)+'%',t.margin_bps<plan.inputs.margin_bps&&t.margin_bps!=null),
        metric(t.budget_left<0?'Over limit':'Below limit',t.budget_left==null?'—':money(Math.abs(t.budget_left)),t.budget_left<0),
        metric('Parts priced',money(t.parts_batch)),metric('Labor / unit',money(t.assembly_each)),
        metric('Processing / sale',money(t.processing_each)),metric(t.missing?'Known batch costs':'Batch cost',money(t.known_batch)),
        metric('Batch profit',money(t.profit_batch),t.profit_batch<0),metric('Break-even',money(t.break_even)),
        metric('Target price',money(t.target_price)),metric('Unpriced parts',String(t.missing),t.missing>0));
      notice.textContent=(plan.previous_build?'Build revised. Recheck the retained quotes. ':'')+
        (plan.matches?'Saved estimate · version '+plan.revision:'Unsaved estimate')+
        (t.missing?' · Confirm prices and stock for '+t.missing+' remaining line(s).':' · All lines priced.')+
        (plan.store_enabled?'':' Store unavailable. Private quotes only.');
      for(const part of plan.bom){
        const row=rows.get(part.key),line=inputs.lines[part.key];
        row.total.textContent=part.count+' units · '+(part.included?'Included':part.reason||money(part.cost));
        row.total.className=part.reason?'vpc-warn':'';
        if(part.included)continue;
        row.source.replaceChildren(new Option('Lowest eligible total','auto'));
        row.offers.replaceChildren();
        for(const o of part.offers){
          const name=o.supplier+(o.sku?' · '+o.sku:'');
          row.source.add(new Option(name+' · '+money(o.lot),o.key));
          const picked=o.key===part.selected&&!part.reason;
          const item=group('vpc-offer',element('strong',(picked?'Selected · ':'')+name),
            element('div',money(o.price)+' each · '+(o.stock??'Unknown')+' available · Freight '+money(o.freight)+' · Batch '+money(o.lot)),
            hint((o.evidence==='owner'?'Your quote':o.evidence==='store'?'Store record':'Supplier research')+' · '+o.date+' · '+(o.reason||'Eligible')));
          if(o.url)item.append(reference({url:o.url,label:'View source'}));row.offers.append(item);
        }
        if(!part.offers.length)row.offers.append(hint('No offers on file. Enter a quote or prepare a research request in Chat.'));
        if(![...row.source.options].some(o=>o.value===line.source))row.source.add(new Option('Source unavailable',line.source));
        row.source.value=line.source;
      }
      checks.replaceChildren(...plan.checks.map(c=>element('li',(c.severity==='block'?'Blocking · ':c.severity==='manual'?'Physical test · ':'')+c.text,c.severity==='block'?'vpc-warn':'')));
      listing.querySelector('.vpc-transfer').textContent='Price '+money(plan.inputs.retail)+' · '+plan.bom.map(p=>p.quantity+' × '+p.name).join(', ')+'. Includes the build revision. Supplier quotes, cost inputs and private notes stay out of the catalog.';
      const link=root.querySelector('.vpc-link');link.replaceChildren();
      if(plan.product_id)link.append(hint('The original catalog item stays linked. Changes to this estimate never overwrite it.'),
        button('Open linked product',()=>{if(active())void window.VP3HardwareStoreV1?.open(null,{tab:'catalog',productId:plan.product_id});}));
      else if(!plan.can_create)link.append(hint('Only Store administrators can create product drafts.'));
    }
    function download(){
      if(!active()||!reviewed)return;
      const record={schema:'vp3.hardware-estimate.v2',build_id:build.id,revision:build.revision,name:build.draft.name,
        currency:'USD',money_unit:'cents',date:plan.today,assumptions:plan.inputs,parts:plan.bom,totals:plan.totals,checks:plan.checks};
      const a=element('a');a.href=URL.createObjectURL(new Blob([JSON.stringify(record,null,2)],{type:'application/json'}));
      a.download='vp3-private-estimate-'+build.id+'.json';a.click();setTimeout(()=>URL.revokeObjectURL(a.href),5000);
    }
    return {sync,toggle,open,show};
  }
  window.VP3HardwareCostV2=Object.freeze({mount});
})();
