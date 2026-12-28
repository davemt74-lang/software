// Fetched only when the owner opens Productivity. The worker owns all collection.
const css=new URL('chat-ddd-productivity-v1.css',import.meta.url);
css.search=new URL(import.meta.url).search;
await new Promise((resolve,reject)=>{
  const sheet=document.createElement('link');
  sheet.rel='stylesheet';sheet.href=css.href;sheet.onload=resolve;
  sheet.onerror=()=>{sheet.remove();reject(new Error('dashboard_styles'));};
  document.head.append(sheet);
});

const pages=['Results','Warnings','OB1 oversight','OB1 management','Specialists','Collaboration map','Learning','Daily report'];
const managementTab=pages.indexOf('OB1 management');
const metrics={
  completed:'Verified results',advanced:'Tasks advanced',collaborations:'Joint results',changed:'Decisions changed',
  findings:'New findings',opportunities:'Opportunities',resolved:'Problems resolved',creative:'Creative outputs',
  engagement:'Owner responses',accepted:'Accepted',declined:'Declined',useful:'Useful',unhelpful:'Unhelpful',posts:'Chat posts',
  shared:'Shared',received:'Received',contributions:'Assists',open:'Open',blocked:'Blocked',reviews:'OB1 reviews',validated_decisions:'Validated decisions',
  checks:'Rule checks',inspections:'Source reads',calls:'Model calls',measured:'Metered calls',tokens:'Measured tokens',
  cost_micros:'Measured cost',cost_per_result_micros:'Cost per result'
};
const oversight={
  reviewed:['Specialists reviewed','Distinct roles with an OB1 review, out of eligible specialists.'],
  waiting:['Awaiting review','Specialists with a finding newer than their latest recorded review in this period.'],
  converted:['Opportunities advanced','A linked assignment, later work by this specialist on the same source revision, or an explicit owner report that it was done.'],
  cross_assignments:['Joint assignments','Tasks linked to an independent comparison between specialists.'],
  disagreements:['Open disagreements','Conflicting evidence that still needs verification.'],
  stalled:['Stalled work','Work that has had repeated reviews without progress.'],
  recovered:['Recovered','Previously blocked work with recorded recovery.'],
  followed:['Follow-through','New OB1 assignments with a verified result, out of OB1 assignments started this period.']
};
const learning={
  new_sources:['New evidence','Unique source versions observed in findings.'],
  reused_sources:['Evidence reused','Source versions used again in later work.'],
  connections:['Active connections','Distinct directions of exchange between specialists.'],
  decisions_changed:['Decisions changed','Independent evidence changed a proposed next step.'],
  qualified:['Context added','A teammate added context without changing the next step.'],
  conflicts:['Disagreements','Independent observations pointed to different conclusions.'],
  reopened:['Work reopened','Previously blocked work with evidence that it restarted.'],
  repeated_failures:['Repeat failures','Failures that returned on the same project.']
};
const text=(v,n=220)=>typeof v==='string'?v.replace(/[\u0000-\u001f\u007f]/g,' ').trim().slice(0,n):'';
const label=v=>text(v,80).replaceAll('_',' ').replace(/^\w/,s=>s.toUpperCase());
const list=v=>Array.isArray(v)?v:[];
const join=(...a)=>a.filter(Boolean).join(' · ');
const num=v=>Number.isFinite(v)?v.toLocaleString():'—';
const date=s=>Number.isFinite(s)&&s>0?new Date(s*1000).toLocaleString(undefined,{month:'short',day:'numeric',hour:'numeric',minute:'2-digit',second:'2-digit'}):'';
const money=v=>Number.isFinite(v)?v>0&&v<1000?'<$0.001':(v/1e6).toLocaleString(undefined,{style:'currency',currency:'USD',maximumFractionDigits:3}):'—';
function amount(key,row){
  const n=row[key];
  if(key==='cost_micros'&&!row.cost_known&&row.calls)return row.measured&&n>0?money(n)+'*':'—';
  return key.endsWith('_micros')?money(n):num(n);
}
function el(tag,cls='',...kids){
  const x=document.createElement(tag);x.className=cls;
  x.append(...kids.filter(k=>k!==undefined&&k!==null));return x;
}
function button(title,fn,style=''){
  const b=el('button',style,title);b.type='button';b.addEventListener('click',fn);return b;
}
const heading=(name,note='')=>el('div','dp-heading',el('h3','',name),note?el('p','',note):null);
function select(title,choices,value,fn){
  const control=el('select');control.setAttribute('aria-label',title);
  for(const [v,name] of choices)control.add(new Option(name,v));
  control.value=String(value);control.addEventListener('change',()=>fn(control.value));return control;
}

export function createDashboard(panel,options,roster,signal,icon,inspect){
  const modal=el('dialog','ddd-productivity');
  modal.setAttribute('aria-labelledby','dp-title');
  const title=el('h2','','Productivity');title.id='dp-title';
  const names=new Map(roster.map(x=>[x.id,x.name]));
  const name=id=>names.get(id)||'Unavailable';
  const body=el('div','dp-body');body.tabIndex=-1;
  const status=el('div','dp-status');status.setAttribute('role','status');
  const periods=[[1,'Last hour'],[24,'Last 24 hours'],[168,'Last 7 days'],[720,'Last 30 days']];
  const period=select('Report period',periods,24,()=>{reset();load();});
  const retry=button('Refresh',()=>load());
  const exit=button('×',close,'dp-close');exit.setAttribute('aria-label','Close productivity');
  const tools=el('div','dp-tools',period,retry,exit);
  const nav=el('nav','dp-nav');nav.setAttribute('aria-label','Productivity sections');
  const tabs=pages.map((key,i)=>button(key,()=>change(i)));
  nav.append(...tabs);
  modal.append(el('header','dp-top',el('div','dp-bar',el('div','',el('small','','DDD  /  TEAM REPORT'),title),tools),nav),
    status,body);
  panel.append(modal);

  let managerRole='',managerView='timeline',managerFilter='';
  let req=null,timer=0,play=0,step=0,tab=0,view=null,origin=null,focusBefore=null;
  let data=null,events=new Map(),journeys=[],sort='completed',ascending=false,filter='',journey='',savedY=0;
  function stop(){clearInterval(play);play=0;}
  function reset(){
    clearTimeout(timer);stop();req?.abort();req=null;data=view=null;events.clear();journeys=[];
    managerRole=managerFilter='';managerView='timeline';
    journey=filter='';step=0;focusBefore=null;body.replaceChildren();body.scrollTop=0;retry.disabled=false;
    tabs[1].textContent=pages[1];
  }
  function close(){if(modal.open)modal.close();reset();status.replaceChildren();}
  modal.addEventListener('cancel',e=>{e.preventDefault();e.stopPropagation();close();});
  modal.addEventListener('keydown',e=>{if(e.key==='Escape'){e.stopPropagation();e.preventDefault();close();}});
  modal.addEventListener('close',()=>{if(!modal.open){reset();if(origin?.isConnected)origin.focus({preventScroll:true});origin=null;}});
  signal.addEventListener('abort',()=>{origin=null;close();modal.remove();},{once:true});
  function change(i,role='',section='timeline'){
    stop();view=null;tab=i;journey=filter=managerFilter='';step=0;
    managerRole=role;managerView=section;
    draw();body.scrollTop=0;body.focus({preventScroll:true});
    tabs[tab].scrollIntoView({block:'nearest',inline:'nearest'});
  }
  function notice(extra=''){
    const c=data.coverage;
    const partial=Boolean(c.partial||data.truncated);
    const start=c.last?Math.max(data.since,c.since||0):data.since;
    status.classList.toggle('dp-incomplete',partial);
    status.textContent=join(partial?'Partial history':'',c.last?'Last observation '+date(c.last):'Waiting for worker history',
      start>data.since?'Recording began '+date(start):'',data.truncated?'Showing '+num(data.events.length)+' of '+num(data.total_events)+' evidence records':'',
      list(c.issues).slice(0,4).map(label).join(', '),extra);
  }
  async function load(auto=false){
    if(!modal.open||!options.live()||req)return;
    clearTimeout(timer);
    const mine=req=new AbortController();
    const cancel=setTimeout(()=>mine.abort(),15000);
    retry.disabled=true;
    if(!data){status.classList.remove('dp-incomplete');status.textContent='Reading verified work…';markTabs();}
    try{
      const next=await options.productivity(Number(period.value),mine.signal);
      if(req!==mine||!modal.open||!options.live()||mine.signal.aborted)return;
      const scopeChanged=data&&data.stamp!==next.stamp;
      const reading=view||play||body.querySelector('details[open]')||body.contains(document.activeElement)&&body!==document.activeElement;
      const kept=new Set(next.events.map(x=>x.id));
      const removed=data?.events.some(x=>!['check','inspection'].includes(x.kind)&&!kept.has(x.id));
      if(!scopeChanged&&!removed&&auto&&reading&&next.now-data.now<=90&&!next.coverage.partial&&
          (!data.management?.at||next.management?.at&&!next.management.partial)){
        // Do not move a button during a click or interrupt playback.
        notice('Refresh for the latest work.');return;
      }
      if(scopeChanged||removed){view=null;journey=filter=managerRole=managerFilter='';body.scrollTop=0;}
      stop();
      data=next;events=new Map(next.events.map(e=>[e.id,e]));
      journeys=next.journeys.filter(j=>list(j.ids).some(id=>events.has(id)));
      const y=body.scrollTop;
      notice();draw();body.scrollTop=y;
    }catch(err){
      if(req!==mine||!modal.open)return;
      reset();
      status.textContent=err.message==='changed'?'Access changed. Refresh to verify the current scope.':'Could not verify productivity history. Refresh to retry.';
      body.append(heading('History unavailable','The worker can keep running while this report is unavailable.'));
    }finally{
      clearTimeout(cancel);
      if(req===mine){req=null;retry.disabled=false;}
      if(!req&&modal.open&&options.live()){
        clearTimeout(timer);timer=setTimeout(()=>load(true),30000);
      }
    }
  }
  function markTabs(){
    for(const [i,b] of tabs.entries())b.setAttribute('aria-pressed',String(tab===i));
    tabs[1].textContent=pages[1]+(data?' · '+data.warnings.length:'');
    tabs[7].textContent=period.value==='24'?'Daily report':'Period report';
  }
  function draw(){
    markTabs();body.replaceChildren();
    if(!data)return;
    if(tab!==managementTab&&!data.coverage.last&&!data.events.length){
      body.append(heading('No saved observations yet','The first worker pass will start this report. Existing work is unchanged.'));return;
    }
    if(view){evidence();return;}
    [overview,()=>warnings(false),()=>measures(oversight,'ob1'),management,table,map,()=>measures(learning,'growth'),brief][tab]();
  }
  const roleList=()=>[...names].filter(([k])=>Object.hasOwn(data.roles,k));
  const eligible=id=>data.roles[id]?.eligible===true;
  const byRole=(e,id)=>e.role===id||e.from===id||(id==='ob1'&&e.kind==='review')||list(e.contributors).includes(id);
  function show(title,ids,role='',description=''){
    stop();savedY=body.scrollTop;
    view={title,ids:[...new Set(list(ids))],role,description};
    const selected=[...body.querySelectorAll('button')].indexOf(document.activeElement);
    focusBefore=selected;draw();body.scrollTop=0;body.focus({preventScroll:true});
  }
  function drill(label,stats,k,role='',info=''){
    show((role?name(role)+' · ':'')+label,stats.ids?.[k],role,info);
  }
  function metric(stats,k,role=''){
    const b=button('',()=>drill(metrics[k],stats,k,role),'dp-stat');
    b.dataset.key=k;
    b.append(el('span','',metrics[k]),el('strong','',amount(k,stats)));
    if(k==='cost_micros'&&stats.calls&&!stats.cost_known)b.append(el('small','','Pricing incomplete'));
    if(k==='cost_per_result_micros'&&stats[k]==null)b.append(el('small','','Requires priced calls and a verified result'));
    return b;
  }
  function group(stats,keys,role){
    return el('div','dp-stats',...keys.map(k=>metric(stats,k,role)));
  }
  function badge(id){
    const box=el('span','dp-badge');
    const glyph=el('i');glyph.innerHTML=icon(id==='ob1'?'Brain':'Users');box.append(glyph,name(id));return box;
  }
  function overview(){
    body.append(heading('Verified team results','A shared result counts once for the team. Select any metric to see its supporting records.'),
      group(data.team,['completed','advanced','collaborations','changed']));
    const row=el('div','dp-split');
    const lead=el('section','dp-surface');warnings(true,lead);
    const right=el('section','dp-surface',heading('OB1 oversight'));
    right.append(...['reviewed','waiting','disagreements','followed'].map(key=>measure(oversight,'ob1',key,true)),
      button('Review all OB1 measures →',()=>change(2),'dp-link'),
      button('Open OB1 management →',()=>change(managementTab),'dp-open-manager'));
    row.append(lead,right);body.append(row);
    for(const [caption,metrics,note] of [
      ['Findings and outcomes',['findings','opportunities','resolved','creative'],''],
      ['Owner response',['accepted','declined','useful','unhelpful'],'Only explicit responses count. Silence has no rating.'],
      ['Work in progress',['open','blocked','shared','received'],'Open and blocked include unfinished work from earlier periods.'],
      ['Activity and cost',['checks','inspections','reviews','validated_decisions','posts','calls','tokens','cost_micros','cost_per_result_micros'],
        'Rule checks and source reads show activity. An asterisk marks a partial cost estimate. '+num(data.team.measured)+' of '+num(data.team.calls)+' calls measured.']
    ])body.append(heading(caption,note),group(data.team,metrics));
  }
  function warnings(short,parent=body){
    const alerts=data.warnings;
    const partial=data.coverage.partial;
    parent.append(heading('Productivity warnings',partial?'Incomplete evidence can hide problems. Some checks require a complete observation period.':
      'Each warning includes the reason, supporting records and a next step.'));
    if(!alerts.length)parent.append(el('p','dp-info',partial?'No warnings confirmed in available data.':'No warning thresholds reached in the observed period.'));
    for(const x of short?alerts.slice(0,3):alerts){
      const b=button('',()=>show(text(x.title),x.ids,x.role,join(text(x.why),text(x.next))),'dp-warning');
      b.dataset.level=x.level==='high'?'high':'medium';
      b.append(el('small','',join(name(x.role),label(x.level),date(x.at))),el('strong','',text(x.title)),
        el('span','',text(x.why,400)),el('span','dp-action',text(x.next,300)),el('b','','See evidence →'));
      parent.append(b);
    }
    if(short){parent.append(button('All warnings and criteria →',()=>change(1),'dp-link'));return;}
    parent.append(button('See how OB1 responded →',()=>change(managementTab),'dp-open-manager'));
    const t=data.thresholds;
    if(!t)return;
    const age=seconds=>num(seconds/60)+' min';
    const guide=el('details','dp-surface',el('summary','','How the six checks work'));
    for(const [k,d] of [
      ['High activity, low productivity',num(t.checks)+' rule checks with open work but no recorded progress over '+age(t.watch_seconds)+'.'],
      ['Isolated specialist',num(t.findings)+' findings with no recorded peer use after '+age(t.unused_seconds)+'.'],
      ['Circular collaboration',num(t.legs)+' or more unchanged handoffs in a loop about the same source version, or a repeated circuit with identical evidence.'],
      ['Unproductive spending',num(t.calls)+' measured calls, at least '+num(t.tokens)+' tokens or '+money(t.cost_micros)+' and no verified progress.'],
      ['Neglected opportunity','High priority and still unassigned after '+age(t.opportunity_seconds)+'.'],
      ['Stalled project',num(t.reviews)+' reviews with no verified advancement on work open for '+age(t.stalled_seconds)+'.']
    ])guide.append(el('p','',el('strong','',k+' · '),d));
    parent.append(guide);
  }
  function measure(defs,key,k,small=false){
    const s=data[key],[title,note]=defs[k];
    const rate={reviewed:['eligible','coverage_pct'],converted:['opportunities','conversion_pct'],followed:['assigned','follow_pct']}[k];
    const fraction=rate?num(s[k])+' / '+num(s[rate[0]]):num(s[k]);
    const b=button('',()=>drill(title,s,k,'',note),small?'dp-line':'dp-measure');
    b.dataset.key=k;b.append(el('span','',title),el('strong','',fraction));
    if(!small){
      if(rate){
        const pct=s[rate[1]],bar=el('progress');bar.max=100;bar.value=Number.isFinite(pct)?pct:0;
        bar.setAttribute('aria-label',title);
        if(Number.isFinite(pct))b.append(bar,el('b','',num(pct)+'%'));
      }
      b.append(el('small','',note),el('b','dp-action','View evidence →'));
    }
    return b;
  }
  function measures(defs,key){
    const ob=key==='ob1';
    body.append(heading(ob?'OB1 management performance':'How knowledge grows',ob?
      'Only recorded reviews count. A queued task stays open until its result is verified.':
      'Evidence reuse and independent contributions are tracked separately from routine exchanges.'),
      el('div','dp-grid',...Object.keys(defs).map(k=>measure(defs,key,k))));
  }
  function table(){
    const keys=['label','findings','shared','advanced','completed','contributions','blocked','cost_micros'];
    const rows=roleList();
    const tbl=el('table','dp-table'),headers=el('tr');
    body.append(heading('Specialist performance',num(rows.filter(([id])=>eligible(id)).length)+' of '+num(rows.length)+
      ' roles in scope. Select a specialist for its records or a result to trace the work.'),
      el('div','dp-scroll',tbl));
    for(const k of keys){
      const b=button((k==='label'?'Role':metrics[k])+(sort===k?(ascending?' ↑':' ↓'):''),
        ()=>{ascending=k===sort?!ascending:k==='label';sort=k;draw();body.querySelector('[aria-sort] button')?.focus();});
      const th=el('th','',b);th.scope='col';if(k===sort)th.setAttribute('aria-sort',ascending?'ascending':'descending');
      headers.append(th);
    }
    const trs=el('tbody');tbl.append(el('thead','',headers),trs);
    rows.sort(([a,an],[b,bn])=>Number(eligible(b))-Number(eligible(a))||
      (ascending?1:-1)*(sort==='label'?an.localeCompare(bn):data.roles[a][sort]-data.roles[b][sort])||an.localeCompare(bn));
    for(const [id,n] of rows){
      const r=data.roles[id];
      const row=el('tr');row.dataset.role=id;
      const title=el('th');title.scope='row';
      row.append(title);
      if(!eligible(id)){
        title.append(n);const td=el('td','dp-muted','Outside the current scope');td.colSpan=keys.length-1;row.append(td);
      }else{
        const b=button(n,()=>show(n,data.events.filter(x=>byRole(x,id)).map(x=>x.id),id),'dp-name');
        title.append(b,el('small','',date(r.last)||'No recent record'));
        for(const k of keys.slice(1)){
          const val=amount(k,r);
          const cell=button(val,()=>drill(metrics[k],r,k,id));
          cell.setAttribute('aria-label',join(n,metrics[k],val));cell.dataset.key=k;
          row.append(el('td','',cell));
        }
      }
      trs.append(row);
    }
    body.append(el('p','dp-info','Assists count verified contributions to another specialist’s result. Team totals count each result once. An asterisk marks a partial cost estimate.'));
  }
  function eventCard(x,sequence=false){
    const direction=x.kind==='review'?'OB1 reviewed '+name(x.role):
      x.from&&x.from!==x.role?name(x.from)+' → '+name(x.role):name(x.role);
    const card=el('article','dp-event');
    const desc=x.kind==='handoff'?(x.role==='ob1'?join('Rule check',label(x.status)):x.status==='changed'?'Source changed':label(x.status)) :
      label(x.status);
    card.append(el('small','',join(date(x.at),x.backlog?'Earlier open work':'',label(x.kind),desc)),
      el('strong','',direction));
    if(x.title)card.append(el('p','',text(x.title)));
    const extra=join(x.priority?label(x.priority)+' priority':'',label(x.reason),
      x.original&&x.next?label(x.original)+' → '+label(x.next):'',
      x.kind==='usage'?join(num(x.count)+' calls',num(x.measured)+' measured',num(x.tokens)+' tokens',money(x.value)):'',
      x.kind!=='usage'&&x.count>1?num(x.count)+' recorded':'',
      x.run?'Run '+x.run:'',x.message?'Message '+x.message:'',
      x.start&&x.start<x.at?'Started '+date(x.start):'',
      list(x.contributors).length?'Contributors · '+x.contributors.map(name).join(', '):'');
    if(extra)card.append(el('p','',extra));
    if(x.kind==='handoff'&&x.status==='changed')card.append(el('small','','A source changed. Look for a linked decision to see its effect.'));
    const refs=[];
    for(const [k,v] of [['Record',x.id],['Linked record',x.parent],['Related record',x.link],['Project',x.project],['Source version',x.source]]){
      if(typeof v==='string'&&/^[a-f0-9]{24}$/.test(v))refs.push(k+' #'+v.slice(0,10));
    }
    if(refs.length)card.append(el('small','dp-refs',join(...refs)));
    if(!sequence){
      const chain=journeys.find(j=>j.ids.includes(x.id));
      if(chain)card.append(button('Open in map →',()=>{stop();view=null;tab=5;filter='';journey=chain.id;step=chain.ids.length;draw();body.scrollTop=0;},'dp-link'));
    }
    return card;
  }
  function evidence(){
    const {title,role,ids,description}=view;
    const bar=el('div','dp-bar',button('← Back to '+pages[tab],()=>{
      view=null;draw();body.scrollTop=savedY;body.querySelectorAll('button')[focusBefore]?.focus({preventScroll:true});
    }));
    if(role&&eligible(role))bar.append(button('Full specialist report →',()=>{origin=null;close();inspect(role);},'dp-link'));
    body.append(bar,heading(title,description));
    const selected=ids.map(id=>events.get(id)).filter(Boolean);
    if(ids.length>selected.length||data.truncated)body.append(el('p','dp-info','Some historical records are outside the loaded evidence window.'));
    if(!selected.length)body.append(el('p','dp-info','No matching evidence records are available in this window.'));
    if(role&&title===name(role))body.append(group(data.roles[role],
      ['checks','inspections','reviews','received','creative','accepted','open','calls','posts','changed','contributions','cost_per_result_micros'],role));
    if(role&&eligible(role)&&tab!==managementTab)
      body.append(button('OB1 management · '+name(role)+' →',()=>change(managementTab,role,tab===1?'timeline':'evaluations'),'dp-open-manager'));
    if(selected.length&&!(role&&title===name(role)))body.append(el('p','dp-info','Showing '+num(selected.length)+' supporting records. Each record can cover several checks or calls.'));
    for(const x of selected)body.append(eventCard(x));
  }
  function brief(){
    const caption=period.value==='24'?'Daily accomplishments':'Accomplishments for this period';
    body.append(heading(caption,join(date(data.since)+' – '+date(data.now),'Recorded results only')));
    for(const entry of data.brief){
      const b=button('',()=>show(text(entry.title),entry.ids,'',text(entry.text,620)),'dp-brief');
      b.append(el('strong','',text(entry.title)),el('p','',text(entry.text,620)),el('b','','See records →'));
      body.append(b);
    }
    if(!data.brief.length)body.append(el('p','dp-info','No verified accomplishments have been recorded in this window.'));
    body.append(button('Review unresolved warnings →',()=>change(1),'dp-link'));
  }
  const actions=new Map([
    ['inspect','Prioritize inspection'],['consult','Consult a specialist'],['break_cycle','Stop duplicate handoffs'],
    ['limit_retry','Limit repeat attempts'],['assign','Assign a follow-up'],['recover','Recheck stalled work'],
    ['observe','Hold for review'],['collaboration','Collaboration']
  ]);
  const warningsByCode=new Map([
    ['high_activity','High activity, low productivity'],['isolated','Isolated specialist'],['circular','Circular collaboration'],
    ['spending','Unproductive spending'],['neglected','Neglected opportunity'],['stalled','Stalled project']
  ]);
  const outcomes=new Map([
    ['active',['Active','active']],['verified',['Verified','ok']],['held',['Held','wait']],
    ['failed',['Failed','error']],['expired',['Expired','muted']]
  ]);
  const managerViews=[
    ['timeline','Timeline'],['evaluations','Self-evaluations'],['impact','Impact'],['learning','Adaptive decisions']
  ];
  const validRef=id=>typeof id==='string'&&/^[0-9a-f]{24}$/.test(id);
  function toneTag(title,tone){
    const tag=el('span','dp-manage-tag',title);tag.dataset.tone=tone;return tag;
  }
  function moment(at){
    if(!Number.isSafeInteger(at)||at<=0||at>8640000000000)return null;
    const stamp=el('time','',date(at));
    stamp.dateTime=new Date(at*1000).toISOString();return stamp;
  }
  function managerRefs(item,caption){
    const refs=[...new Set([item.target,...list(item.ids),...list(item.proof)].filter(validRef))];
    const records=refs.filter(id=>events.has(id));
    const links=el('div','dp-bar');
    if(records.length)
      links.append(button('View evidence ('+num(records.length)+') →',()=>show(caption,refs,item.role),'dp-link'));
    if(eligible(item.role))
      links.append(button('Specialist report →',()=>{origin=null;close();inspect(item.role);},'dp-link'));
    const meta=join(validRef(item.id)?'Intervention #'+item.id.slice(0,10):'',
      Number.isSafeInteger(item.run)&&item.run>0?'Run '+item.run:'',
      validRef(item.project)?'Project #'+item.project.slice(0,10):'',
      validRef(item.source)?'Source version #'+item.source.slice(0,10):'',
      validRef(item.link)?'Handoff #'+item.link.slice(0,10):'');
    const panel=el('div','dp-record-links',links);
    if(refs.length||meta){
      const more=el('details','dp-details',el('summary','','Record details'));
      if(meta)more.append(el('p','dp-refs',meta));
      const identifiers=refs.map(id=>(list(item.proof).includes(id)?'Proof':id===item.target?'Target':'Record')+' #'+id.slice(0,10));
      if(refs.length)more.append(el('p','dp-refs',join(...identifiers)));
      if(refs.length>records.length)more.append(el('p','','Some references fall outside the loaded evidence. Only available records can be opened.'));
      panel.append(more);
    }
    return panel;
  }
  function management(){
    const m=data.management;
    if(!m?.at||!m.stats||!Array.isArray(m.timeline)||!m.reviews||!Array.isArray(m.learning)){
      body.append(heading('OB1 management'),
        el('p','dp-info','No management report is available yet. This section uses the latest saved worker evaluation.'));
      return;
    }
    const stats=m.stats;
    const safe=x=>x&&eligible(x.role)&&(!x.peer||eligible(x.peer))&&list(x.contributors).every(eligible);
    const timeline=m.timeline.filter(safe);
    const reviews=roleList().map(([id])=>m.reviews[id]).filter(safe);
    const current=managerView==='evaluations'||managerView==='learning';
    const note=current?'Latest worker review, independent of period':'Selected period plus earlier active work';
    body.append(el('p','dp-manager-note',join('Last evaluation '+date(m.at),note)));
    if(m.partial)body.append(el('p','dp-info dp-incomplete',
      'Management evidence is incomplete. Some actions or outcomes may be missing.'));
    const nav=el('div','dp-manager-nav');
    nav.setAttribute('role','group');nav.setAttribute('aria-label','Management views');
    for(const [key,title] of managerViews){
      const b=button(title,()=>{
        managerView=key;managerFilter='';draw();body.scrollTop=0;
        body.querySelector('.dp-manager-nav [aria-pressed=true]')?.focus({preventScroll:true});
      });
      b.dataset.section=key;b.setAttribute('aria-pressed',String(managerView===key));nav.append(b);
    }
    body.append(nav);
    if(managerView==='impact'){
      impact(stats);return;
    }
    const choices=roleList().filter(([id])=>eligible(id));
    if(managerRole&&!eligible(managerRole))managerRole='';
    const tools=el('div','dp-manager-tools');
    const byRole=select('Management specialist',[['','All roles'],...choices],managerRole,value=>{
      managerRole=value;draw();body.querySelector('.dp-manager-tools select')?.focus({preventScroll:true});
    });
    tools.append(byRole);
    const selected=x=>!managerRole||x.role===managerRole;
    if(managerView==='evaluations'){
      const rows=reviews.filter(selected);
      body.append(heading('Specialist self-evaluations',num(reviews.length)+' of '+num(choices.length)+
        ' eligible roles reviewed. Summaries cover the worker’s last 24 hours.'),tools);
      const grid=el('div','dp-grid');
      for(const x of rows){
        const tile=el('article','dp-surface dp-manager-record',
          el('div','dp-bar',badge(x.role),toneTag(label(x.state)||'Review',x.state==='blocked'?'wait':'active')),moment(x.at),
          el('p','dp-reason',text(x.summary,500)),
          text(x.why)?el('p','dp-reason',text(x.why,650)):null,
          el('p','dp-outcome',el('strong','','Next step'),el('span','',text(x.next,500))));
        tile.dataset.role=x.role;
        if(x.peer)tile.append(el('p','dp-reason',join('Suggested collaborator',name(x.peer))));
        tile.append(managerRefs(x,name(x.role)+' · Self-evaluation'));
        grid.append(tile);
      }
      body.append(rows.length?grid:el('p','dp-info','No current evaluation is available for this selection.'));
      return;
    }
    if(managerView==='learning'){
      const rows=m.learning.filter(safe).filter(selected);
      body.append(heading('How OB1 adapts',
        'OB1 weighs the last 24 hours of evidence, explicit feedback and past interventions. Successes raise a preference score and failures lower it. A score of 50 is neutral.'),tools);
      if(!rows.length)body.append(el('p','dp-info','No outcomes have informed the next decision for this selection.'));
      const grid=el('div','dp-grid');
      for(const x of rows){
        const title=actions.get(x.action)||label(x.action);
        const score=Number.isFinite(x.score)?Math.min(100,Math.max(0,x.score)):null;
        const names=join(name(x.role),x.peer?'with '+name(x.peer):'');
        const box=el('article','dp-surface dp-manager-record',
          el('div','dp-bar',el('strong','',title),toneTag(num(score)+' / 100',
            score==null||score===50?'muted':score>50?'ok':'wait')),
          el('p','dp-reason',names));
        box.dataset.role=x.role;
        if(score!=null){
          const bar=el('progress');bar.max=100;bar.value=score;
          bar.setAttribute('aria-label',join(names,title,'Preference score'));box.append(bar);
        }
        box.append(el('p','dp-reason',join('Successes '+num(x.successes),'Failures '+num(x.failures))),
          managerRefs(x,join(names,title)));
        grid.append(box);
      }
      body.append(grid);return;
    }
    tools.append(select('Intervention status',[['','Every status'],...[...outcomes].map(([k,[v]])=>[k,v])],
      managerFilter,value=>{managerFilter=value;draw();body.querySelector('.dp-manager-tools select:last-child')?.focus({preventScroll:true});}));
    const rows=timeline.filter(selected).filter(x=>!managerFilter||x.status===managerFilter);
    body.append(heading('Management timeline',
      'Held decisions leave the work unchanged.'),
      tools,el('p','dp-manager-count',join(num(rows.length)+(rows.length===1?' decision':' decisions'),'Latest activity first')));
    if(!rows.length){
      body.append(el('p','dp-info',timeline.length?'No decisions match these filters.':'No interventions or holds were recorded for this period.'),
        button('See current self-evaluations →',()=>change(managementTab,managerRole,'evaluations'),'dp-open-manager'));
      return;
    }
    const trail=el('ol','dp-manager-timeline dp-trail');
    trail.setAttribute('aria-label','OB1 decisions');
    for(const x of rows){
      const title=warningsByCode.get(x.code)||label(x.code);
      const [caption,tone]=outcomes.get(x.status)||['Unknown','muted'];
      const card=el('li','dp-event dp-manager-record',
        el('div','dp-bar',el('small','',join(name(x.role),x.peer?'with '+name(x.peer):'',x.backlog?'Earlier work':'')),
          moment(x.at)),el('div','dp-bar',el('strong','',title),toneTag(caption,tone)),
        el('p','dp-reason',text(x.why,500)),
        el('p','dp-step',el('strong','',actions.get(x.action)||label(x.action)),el('span','',text(x.next,500))));
      card.dataset.role=x.role;card.dataset.status=x.status;
      const outcome=text(x.outcome,500)||(x.status==='active'?'Awaiting evidence of progress.':
        x.status==='held'?'OB1 has held this action.':'No further evidence is available.');
      const when=x.resolved?'Updated '+date(x.resolved):x.status==='active'&&x.until?'Check by '+date(x.until):'';
      card.append(el('p','dp-outcome',outcome,when?el('small','',when):null),managerRefs(x,join(name(x.role),title)));
      if(x.discovered>0&&x.result_at>=x.discovered)
        card.append(el('p','dp-reason',join('Discovered '+date(x.discovered),'Result '+date(x.result_at))));
      trail.append(card);
    }
    body.append(trail);
  }
  function impact(s){
    body.append(heading('Intervention impact',
      'Team totals for the selected period. A verified result needs evidence linked to the intervention.'));
    const grid=el('div','dp-grid');
    for(const [key,title,detail] of [
      ['interventions','Interventions','Actions OB1 started. Held decisions are counted separately.'],
      ['verified','Verified outcomes','Actions with evidence that the targeted work advanced.'],
      ['failed','Failed actions','Attempts with a recorded failure.'],
      ['active','In progress','Actions awaiting verification.'],
      ['expired','Expired','The verification period ended without a confirmed outcome.'],
      ['held','Held for review','OB1 identified a concern and left the work unchanged.'],
      ['recovered','Work recovered','Progress on the same assignment after a recovery attempt.'],
      ['assigned','Opportunities assigned','Follow-up work matched to the opportunity.'],
      ['collaborations','Confirmed collaborations','A handoff led to a comparison or joint result.'],
      ['prevented','Repeats prevented','A recorded guard stopped a redundant action.'],
      ['median_seconds','Median time to progress','From intervention to a verified next step.'],
      ['results','Finished work','Linked deliverables completed during this period.'],
      ['discovery_seconds','Discovery to result','Median time from the original finding or task to a verified deliverable.'],
      ['cost_saved_micros','Verified savings','Savings require a measured cost difference.']
    ]){
      const n=s[key];
      const value=n==null?'Unmeasured':key==='cost_saved_micros'?money(n):key.endsWith('_seconds')?num(n)+' s':num(n);
      const card=el('article','dp-measure',el('span','',title),el('strong','',value),el('small','',detail));
      card.dataset.key=key;
      if(outcomes.has(key)&&n>0)card.append(button('See decisions →',()=>{
        managerFilter=key;managerRole='';managerView='timeline';draw();body.scrollTop=0;body.focus({preventScroll:true});
      },'dp-link'));
      grid.append(card);
    }
    body.append(grid);
  }
  function map(){
    body.append(heading('Collaboration map','Choose a trail, then replay the recorded steps. Arrows show who requested a check or contributed evidence. Only a verified output counts as a result.'));
    // Start with a connected path, especially one with a verified result.
    const rank=j=>(j.roles.length>1?4:0)+(j.ids.length>1?2:0)+Number(j.outcome);
    const filtered=journeys.filter(j=>!filter||j.roles.includes(filter)).sort((a,b)=>rank(b)-rank(a));
    const choose=select('Filter trails by specialist',[['','All specialists'],...roleList().filter(([id])=>eligible(id))],filter,v=>{
      stop();filter=v;journey='';step=0;draw();
    });
    const top=el('div','dp-filters',choose);
    body.append(top);
    const trail=filtered.find(j=>j.id===journey)||filtered[0];
    if(!trail){
      body.append(el('p','dp-info','No linked records found. Events without a verified connection stay separate.'));return;
    }
    const entries=j=>list(j.ids).map(id=>events.get(id)).filter(Boolean);
    const options=filtered.map((j,i)=>{
      const row=entries(j).find(x=>x.from);
      const route=row?name(row.from)+' → '+name(row.role):list(j.roles).map(name).join(' + ');
      return [j.id,join('#'+(i+1),route,j.outcome?'Verified result':date(j.at))];
    });
    top.append(select('Choose a trail',options,trail.id,v=>{stop();journey=v;step=0;draw();}));
    journey=trail.id;
    const items=entries(trail);
    step=step?Math.min(step,items.length):items.length;
    const board=el('section','dp-map');
    const playButton=button('Replay',()=>{
      if(play){stop();reveal();return;}
      step=1;reveal();
      play=setInterval(()=>{step++;if(step>=items.length)stop();reveal();},1400);
      playButton.textContent='Pause';
    },'dp-replay');
    playButton.disabled=items.length<2;
    const range=el('input');range.type='range';range.min=1;range.max=items.length;
    range.disabled=items.length<2;range.setAttribute('aria-label','Replay step');
    range.addEventListener('input',()=>{stop();step=Number(range.value);reveal();});
    const count=el('b');
    const canvas=el('div','dp-flow');
    const timeline=el('div','dp-trail');
    board.append(el('div','dp-controls',playButton,range,count),canvas,timeline);
    body.append(board);
    if(items.length<trail.ids.length)body.append(el('p','dp-info','Part of this trail falls outside the loaded evidence.'));
    function reveal(){
      playButton.textContent=play?'Pause':step===items.length?'Replay':'Restart';
      range.value=step;count.textContent=step+' / '+items.length;
      const shown=items.slice(0,step);
      const edges=[];
      for(const x of shown){
        const sender=x.from;
        if(x.kind==='review'&&eligible('ob1'))edges.push(['ob1',x.role,'Reviewed',x]);
        else if(sender)edges.push([sender,x.role,x.kind==='comparison'?'Advice':
          x.role==='ob1'?(x.status==='pending'?'Review requested':'Rule check'):'Check requested',x]);
        const credited=x.kind==='outcome'?list(x.contributors):[];
        const linked=new Set(shown.filter(p=>p.id===x.parent||p.id===x.link).map(p=>p.role));
        for(const id of linked)if(id!==x.role&&id!==sender&&!credited.includes(id))
          edges.push([id,x.role,'Linked work',x]);
        for(const id of credited)if(id!==x.role&&id!==sender)edges.push([id,x.role,'Contribution',x]);
      }
      canvas.replaceChildren();
      const connect=id=>{
        const node=button('',()=>show(name(id),list(trail.ids).filter(k=>events.has(k)&&byRole(events.get(k),id)),id),'dp-node');
        node.append(badge(id));return node;
      };
      for(const [from,to,why,x] of edges){
        const arrow=button('',()=>show(why,[x.id],x.role),'dp-arrow');
        arrow.append(el('small','',why),el('b','','⟶'));
        canvas.append(el('div','dp-edge',connect(from),arrow,connect(to)));
      }
      if(!edges.length)canvas.append(el('div','dp-single',connect(shown[0].role),el('small','','No directed exchange at this step')));
      timeline.replaceChildren();
      for(const x of shown)timeline.append(eventCard(x,true));
    }
    reveal();
  }
  return {
    open(button){
      if(modal.open)return;origin=button;tab=0;period.value='24';reset();
      modal.showModal();nav.scrollLeft=0;exit.focus({preventScroll:true});void load();
    },
    invalidate(){
      if(!modal.open)return;
      reset();void load();
    }
  };
}
