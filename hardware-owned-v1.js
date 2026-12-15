(() => {
  'use strict';
  const cfg=window.VP3_HARDWARE_OWNED_V1;
  const thread=document.getElementById('chatThread'),main=thread?.closest('.chat-main');
  const template=document.getElementById('vp3HardwareOwnedTemplate');
  if(!cfg||!main||!template)return;
  let current=null,participantActor=0,checkpoint=null,checkpointTimer=null;
  const node=(tag,text,className)=>{const e=document.createElement(tag);if(text!==undefined)e.textContent=String(text);if(className)e.className=className;return e;};
  const stable=value=>JSON.stringify(value,(_,item)=>item&&typeof item==='object'&&!Array.isArray(item)?Object.fromEntries(Object.entries(item).sort(([a],[b])=>a.localeCompare(b))):item);
  const labelize=value=>String(value||'unknown').replaceAll('_',' ').replace(/^./,v=>v.toUpperCase());
  const time=value=>{if(value===null||value===undefined||value==='')return 'Not reported';const date=new Date(typeof value==='number'?value*1000:value);return Number.isNaN(date.getTime())?'Not reported':date.toLocaleString();};
  const ownerCurrent=()=>String(window.STONEFELLOW_CHAT?.userId||'')===String(cfg.ownerId)
    &&String(window.STONEFELLOW_CHAT?.workingAttentionBinding||'')===String(cfg.pageBinding||'')
    &&participantActor===0&&!window.VP3ParticipantContinuity?.selectedContext?.();
  const active=s=>current===s&&s.panel.isConnected&&ownerCurrent();
  const field=(s,id)=>s.root.querySelector('#vho-'+id);
  const button=(text,work,primary=false)=>{const e=node('button',text,'vho-button'+(primary?' primary':''));e.type='button';if(work)e.addEventListener('click',work);return e;};
  const note=(text,warning=false)=>node('p',text,'vho-note'+(warning?' warning':''));
  const label=(text,input,wide=false)=>{const e=node('label',undefined,'vho-label'+(wide?' wide':''));input.setAttribute('aria-label',text);e.append(node('span',text),input);return e;};
  const input=(name,value='',max=80)=>{const e=node('input');e.name=name;e.value=value??'';e.maxLength=max;return e;};
  const area=(name,value,max=2000)=>{const e=node('textarea');e.name=name;e.value=value??'';e.maxLength=max;e.rows=3;return e;};
  const select=(name,options,value)=>{const e=node('select');e.name=name;for(const [id,text]of options)e.add(new Option(text,id));e.value=value??'';return e;};
  function safeLocalUrl(value){try{const url=new URL(value,location.href);return url.origin===location.origin&&!url.username&&!url.password&&/^https?:$/.test(url.protocol)?url.href:null;}catch{return null;}}
  function safeReference(value){try{const url=new URL(value);return url.protocol==='https:'&&!url.username&&!url.password&&!/[\u0000-\u0020\u007f]/.test(value)?url.href:null;}catch{return null;}}
  function notify(s,message,error=false){if(!active(s))return;const e=field(s,'status');e.textContent=message;e.dataset.error=String(error);}
  function forgetCheckpoint(){checkpoint=null;clearInterval(checkpointTimer);checkpointTimer=null;}
  function draft(s){if(!s.installForm)return null;const data=new FormData(s.installForm);return Object.fromEntries(['name','location','receipt_status','installation_status','notes','substitutions'].map(key=>[key,String(data.get(key)||'').trim()]));}
  function dirty(s){return Boolean(s.installForm&&s.baseline!==stable(draft(s)));}
  function canLeave(s){if(!active(s)||s.busy)return false;if(dirty(s)){notify(s,'Save your installation edits, or reload this record to discard them.',true);return false;}return true;}
  function remember(s){
    if(!active(s))return;
    if(!dirty(s)){if(checkpoint?.id===s.item?.id)forgetCheckpoint();return;}
    checkpoint={ownerId:cfg.ownerId,pageBinding:cfg.pageBinding,id:s.item.id,revision:s.item.revision,draft:draft(s),baseline:s.baseline};
    clearInterval(checkpointTimer);checkpointTimer=setInterval(()=>{if(!ownerCurrent())forgetCheckpoint();},800);
  }
  async function request(s,action,data={},endpoint=cfg.endpoint){
    if(!active(s))throw new Error('Your workspace changed. Reopen My hardware.');
    const controller=new AbortController(),abort=()=>controller.abort();let timedOut=false;
    s.controller.signal.addEventListener('abort',abort,{once:true});
    const timeout=setTimeout(()=>{timedOut=true;controller.abort();},30000);
    try{
      const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',signal:controller.signal,
        headers:{'Content-Type':'application/json','X-VP3-Working-Attention':cfg.pageBinding||''},
        body:JSON.stringify({action,csrf_token:cfg.csrf,...(endpoint===cfg.endpoint?{owner_id:Number(cfg.ownerId)}:{}),...data})});
      let result;try{result=await response.json();}catch{throw new Error('The hardware response could not be read. Reload this record before retrying a change.');}
      if(!active(s))throw new Error('Your workspace changed. Reopen My hardware.');
      if(!response.ok||result.ok!==true){const error=new Error(result.error||'The hardware request could not be completed.');error.status=response.status;throw error;}
      return result;
    }catch(error){if(timedOut)throw new Error('The hardware request timed out. Reload the record before retrying a change.');throw error;}
    finally{clearTimeout(timeout);s.controller.signal.removeEventListener('abort',abort);}
  }
  async function operation(s,work){
    if(s.busy||!active(s))return;s.busy=true;s.root.inert=true;s.root.setAttribute('aria-busy','true');
    try{await work();}catch(error){if(error.name!=='AbortError')notify(s,error.message,true);}
    finally{if(active(s)){s.root.inert=false;s.root.removeAttribute('aria-busy');s.busy=false;}}
  }
  function apply(s,result){if(result.tracky_sources)s.sources=result.tracky_sources;if(result.item)s.item=result.item;}
  function content(s){s.kitConnections?.dispose();s.kitConnections=null;s.installForm=null;s.baseline=null;s.logOlder=false;s.logEvents=[];const e=field(s,'content');e.replaceChildren();s.panel.scrollTop=0;return e;}
  function kitConnections(s,root,unitId=null){
    if(cfg.deviceEndpoint&&cfg.deviceWireEndpoint&&window.VP3KitConnectionsV1)s.kitConnections=window.VP3KitConnectionsV1.mount(root,{endpoint:cfg.deviceEndpoint,deviceEndpoint:cfg.deviceWireEndpoint,ownerId:cfg.ownerId,agentId:cfg.agentId,csrf:cfg.csrf,pageBinding:cfg.pageBinding,unitId,product:unitId&&s.item?.dispatch&&cfg.connectedProducts?s.item:null,isActive:()=>active(s)});
  }
  function facts(rows){const dl=node('dl',undefined,'vho-specs');for(const [name,value]of rows)if(value!==undefined&&value!==null&&value!=='')dl.append(node('dt',name),node('dd',value));return dl;}
  function sourceLink(value,text){const href=safeLocalUrl(value);if(!href)return null;const a=node('a',text,'vho-button');a.href=href;return a;}
  function commercialStatus(item){const c=item.commercial||{};return labelize(c.payment_status)+' · '+labelize(c.fulfillment_status);}
  function unitDescription(item){const p=item.purchase||{};return p.kind==='accessory'?(p.quantity||1)+' purchased component'+((p.quantity||1)===1?'':'s'):'Unit '+(p.unit_ordinal||1)+' of '+(p.order_quantity||p.line?.quantity||p.quantity||1);}
  async function loadList(s,more=false){
    const result=await request(s,'list',more&&s.nextCursor?{cursor:s.nextCursor}:{});apply(s,result);
    s.items=more?[...s.items,...result.items]:result.items||[];s.nextCursor=result.next_cursor||null;s.reconciliationPending=Boolean(result.reconciliation_pending);s.item=null;
    renderList(s);notify(s,s.reconciliationPending?'More purchased orders are being registered. Refresh hardware to continue.':'Hardware is up to date. Purchase and installation records remain separate from device observations.');
  }
  function renderList(s){
    const root=content(s),bar=node('div',undefined,'vho-titlebar');bar.append(node('h3','Purchased kits and components'));root.append(bar);
    kitConnections(s,root);
    if(!s.items.length){const box=node('div',undefined,'vho-empty');box.append(node('h3','Your hardware starts with a purchase'),node('p','Kits and components appear here after payment is confirmed. Quotes and unpaid orders stay in My orders.'),button('Browse the VP3 Store',()=>openStore(s),true));root.append(box);return;}
    const grid=node('div',undefined,'vho-grid');
    for(const item of s.items){const card=node('article',undefined,'vho-card vho-unit');card.dataset.hardwareUnitId=item.id;
      card.append(node('span',item.purchase?.kind==='accessory'?'Components':labelize(item.purchase?.kind||'kit'),'vho-badge'),node('h3',item.name||item.purchase?.title||'Purchased hardware'),node('p',unitDescription(item),'vho-muted'));
      if(item.location)card.append(node('p',item.location));
      card.append(node('p',commercialStatus(item),'vho-reference'),node('p','Setup: '+labelize(item.setup?.installation_status||'not_started')+' · your report','vho-reference'));
      if(item.tracky?.binding?.site_id)card.append(node('p','Tracky source linked · '+labelize(item.tracky.state),'vho-reference'));
      const actions=node('div',undefined,'vho-actions');actions.append(button('Manage installation',()=>void operation(s,()=>loadItem(s,item.id)),true));
      if(item.purchase?.kind==='kit'&&cfg.deviceProfiles?.[item.purchase.kit_id])actions.append(button('Connect & Check Kit',()=>void operation(s,async()=>{await loadItem(s,item.id);s.kitConnections?.openGuide();})));
      card.append(actions);grid.append(card);
    }root.append(grid);
    if(s.nextCursor){const page=node('div',undefined,'vho-pagination');page.append(button('More purchased hardware',()=>void operation(s,()=>loadList(s,true))));root.append(page);}
    if(s.reconciliationPending)root.append(note('Older verified purchases are still being registered. Refresh hardware to continue.'));
  }
  async function loadItem(s,id,restore=null){
    apply(s,await request(s,'get',{id}));renderItem(s);
    if(restore&&restore.id===id){
      for(const [key,value]of Object.entries(restore.draft)){const element=s.installForm.elements.namedItem(key);if(element)element.value=value;}
      s.baseline=restore.baseline;s.editRevision=restore.revision;
      notify(s,'Restored your unsaved installation edits. Save them to keep this record.',false);
    }else notify(s,'Installation notes are your reports. Tracky observations are shown with their HomeServer source.');
    field(s,'content').focus();
    if(s.item?.dispatch&&new URLSearchParams(location.search).has('hardware_label')){
      field(s,'content').querySelector('[data-device-service]')?.scrollIntoView({block:'start'});
    }
  }
  function purchaseDetails(item){
    const p=item.purchase||{},line=p.line||{},box=node('details',undefined,'vho-card vho-details');box.open=true;box.append(node('summary','Purchased contents'));
    box.append(node('p','These specifications and quantities were saved with your order. Setup changes are recorded separately.','vho-muted'));
    box.append(facts([['Product',p.title||line.title],['SKU',p.sku||line.sku],['Product revision',line.product_revision||line.revision],['Hardware revision',line.hardware_revision],['Purchased unit',unitDescription(item)]]));
    const parts=line.kit_contents||line.components||[],names=new Map(parts.map(part=>[part.product_id,part.title||part.sku]));
    if(parts.length){const list=node('ul',undefined,'vho-parts');for(const part of parts){const row=node('li');row.append(node('h4',(part.quantity_per_kit||part.quantity||1)+' × '+(part.title||part.name||part.sku||'Component')));
      row.append(facts([['SKU',part.sku],['Manufacturer',part.manufacturer],['Part number',part.mpn],['Hardware revision',part.hardware_revision],...(part.specs||[]).map(spec=>[spec.name,spec.value])]));
      if(part.included_with_product_id)row.append(node('span','Included with '+(names.get(part.included_with_product_id)||'another component'),'vho-badge muted'));
      if(part.notes)row.append(node('p',part.notes,'vho-muted'));list.append(row);
    }box.append(list);}else if(line.details){box.append(facts([['Manufacturer',line.details.manufacturer],['Part number',line.details.mpn],...(line.details.specs||[]).map(spec=>[spec.name,spec.value])]));if(line.details.notes)box.append(node('p',line.details.notes));}
    return box;
  }
  function renderItem(s){
    const item=s.item,root=content(s),bar=node('div',undefined,'vho-titlebar'),actions=node('div',undefined,'vho-actions');
    actions.append(button('All my hardware',()=>{if(canLeave(s))void operation(s,()=>loadList(s));}),button('View purchase',()=>openStore(s,{orderId:item.purchase?.order_id})));
    bar.append(node('h3',item.name||item.purchase?.title||'Purchased hardware'),actions);root.append(bar);
    const statuses=node('dl',undefined,'vho-status-grid');for(const [key,value]of[
      ['Purchase / delivery',commercialStatus(item)],['Installation · your report',labelize(item.setup?.installation_status||'not_started')],['Direct device pairing',labelize(item.device_connection?.state||'not_paired')]]){
      const cell=node('div',undefined,'vho-status-cell');cell.append(node('dt',key),node('dd',value));statuses.append(cell);
    }root.append(statuses);
    if(item.dispatch)window.VP3DispatchV4.owner(root,item,data=>{
      if(!canLeave(s))return;
      void operation(s,async()=>{
        await request(s,'unit_service',data);
        await loadItem(s,item.id);
        notify(s,'Device record updated.');
      });
    });
    if(!item.dispatch||(cfg.connectedProducts&&item.dispatch.registered_at&&['','requested','declined','repaired'].includes(item.dispatch.service)))kitConnections(s,root,item.id);
    const c=item.commercial||{};if(c.payment_status!=='paid')root.append(note('This purchase is '+labelize(c.payment_status).toLowerCase()+'. Its recorded installation history is retained.',true));
    if(c.tracking_number){const tracking=node('div',undefined,'vho-note');tracking.append(node('strong','Shipment tracking: '),document.createTextNode(c.tracking_number));const href=safeReference(c.tracking_url);if(href){const a=node('a','View carrier tracking');a.href=href;a.target='_blank';a.rel='noopener noreferrer';tracking.append(document.createTextNode(' · '),a);}root.append(tracking);}
    const form=node('form',undefined,'vho-card');form.id='vho-install-form';form.append(node('h3','Installation record'));const grid=node('div',undefined,'vho-form-grid');
    const name=input('name',item.name,80);name.required=true;
    grid.append(label('Hardware name',name),label('Location',input('location',item.location,160)),
      label('Receipt · your report',select('receipt_status',[['awaiting_delivery','Awaiting delivery'],['received','Received']],item.setup?.receipt_status||'awaiting_delivery')),
      label('Installation · your report',select('installation_status',[['not_started','Not started'],['in_progress','In progress'],['installed','Installed · my report'],['needs_attention','Needs attention'],['retired','Retired']],item.setup?.installation_status||'not_started')),
      label('Installation notes',area('notes',item.setup?.notes),true),label('Component substitutions',area('substitutions',item.setup?.substitutions),true));
    form.append(grid,node('p','Record what you received and changed. Edit the actual component configuration and SDK history in the linked Hardware Build.','vho-muted'));
    const save=button('Save installation',()=>void operation(s,async()=>{
      if(!form.reportValidity())return;apply(s,await request(s,'save',{id:item.id,expected_revision:s.editRevision,draft:draft(s)}));forgetCheckpoint();renderItem(s);notify(s,'Installation record saved · revision '+s.item.revision+'.');
    }),true);save.id='vho-save';
    const reload=button('Reload record',()=>void operation(s,async()=>{forgetCheckpoint();await loadItem(s,item.id);notify(s,'Reloaded the saved installation record.');}));
    const formActions=node('div',undefined,'vho-actions');formActions.append(save,reload);form.append(formActions);form.addEventListener('submit',event=>{event.preventDefault();save.click();});
    form.addEventListener('input',()=>{if(active(s)&&dirty(s))notify(s,'Unsaved installation edits · save this record to keep them.');});root.append(form);s.installForm=form;s.baseline=stable(draft(s));s.editRevision=item.revision;
    const builder=node('section',undefined,'vho-card');builder.append(node('h3','Hardware Build'));
    if(item.build_id){builder.append(node('p',item.build?.name||item.build?.draft?.name||'Linked saved configuration'),node('p','SDK version · user report: '+(item.build?.sdk?.reported_version||'Not recorded'),'vho-muted'));
      builder.append(button('Open linked Hardware Build',()=>openBuilder(s,item.build_id),true));
    }else{builder.append(node('p','Link this physical unit to its own saved component configuration.'));
      if(item.can_create_build){builder.append(button('Create Hardware Build',()=>{if(!canLeave(s))return;void operation(s,async()=>{const result=await request(s,'open_build',{id:item.id,expected_revision:s.item.revision});apply(s,result);const buildId=result.build?.id||s.item.build_id;close(false);await window.VP3HardwareBuildsV1?.open?.(null,buildId);});},true));}
      else if(item.build_unavailable_reason)builder.append(note(item.build_unavailable_reason));
    }
    const linkArea=node('div');builder.append(linkArea);const pick=button('Link an existing saved build',()=>{if(!canLeave(s))return;void operation(s,async()=>{
      const result=await request(s,'list',{include_archived:false},cfg.buildEndpoint);linkArea.replaceChildren();
      if(!result.builds?.length){linkArea.append(note('No saved builds are available. Create one in Hardware Builds, then return here.'));return;}
      const choice=select('build_id',[['','Choose a saved build…'],...result.builds.filter(b=>!b.archived).map(b=>[b.id,b.name||b.draft?.name||b.id])],'');const row=node('div',undefined,'vho-select-row');
      row.append(label('Saved build',choice),button('Link selected build',()=>{if(!canLeave(s))return;void operation(s,async()=>{const selected=result.builds.find(b=>b.id===choice.value);if(!selected)throw new Error('Choose a saved build first.');apply(s,await request(s,'link_build',{id:item.id,expected_revision:s.item.revision,build_id:selected.id,build_revision:selected.revision}));renderItem(s);notify(s,'Saved build linked to this hardware unit.');});}));linkArea.append(row);
    });});if(!item.build_id)builder.append(pick);root.append(builder);
    if(item.setup?.receipt_status==='received'&&item.setup.installation_status!=='retired'){
      const box=node('details',undefined,'vho-card vho-details'),bench=node('form',undefined,'vho-form-grid');
      box.append(node('summary','Record a physical test'),note('For a test you performed on this unit. A manual report stays separate from simulated and device readings.'));
      const test=select('test',['audio','display','camera','power','reconnect'].map(id=>[id,labelize(id)]),'audio');
      const result=select('result',[['','Choose a result'],['passed','Passed'],['failed','Failed']],'');
      const board=input('board',item.purchase.hardware_revision||''),sdk=input('sdk',item.build?.sdk?.reported_version||'',64),observation=area('observation','',600);
      for(const field of [result,board,sdk,observation])field.required=true;
      sdk.placeholder='Version, unknown, or none';
      bench.append(label('Physical check',test),label('What happened?',result),label('Tested board revision',board),label('Tested SDK version',sdk),label('What you observed',observation,true));
      const record=button('Save test result',()=>void operation(s,async()=>{
        if(!bench.reportValidity())return;
        if(dirty(s))throw new Error('Save installation edits before recording this result.');
        apply(s,await request(s,'bench_report',{id:item.id,expected_revision:item.revision,...Object.fromEntries(new FormData(bench))}));
        renderItem(s);field(s,'history').open=true;notify(s,'Your physical test is in this unit’s history.');
      }),true);
      bench.addEventListener('submit',e=>e.preventDefault());bench.append(record);box.append(bench);root.append(box);
    }
    root.append(renderTracky(s),purchaseDetails(item),renderHistory(s));
  }
  function renderHistory(s){
    const item=s.item,box=node('details',undefined,'vho-card vho-details');box.id='vho-history';box.append(node('summary','Installation history'));const list=node('ol',undefined,'vho-history');
    for(const event of item.timeline||[]){const li=node('li');li.append(node('strong',event.summary||labelize(event.type)),node('p',time(event.created_at)+' · '+(event.source==='purchase_record'?'purchase record':'your report'),'vho-reference'));
      const detail=event.detail||{},rows=[['Hardware name',detail.name],['Location',detail.location],['Receipt',detail.receipt_status?labelize(detail.receipt_status):null],['Installation',detail.installation_status?labelize(detail.installation_status):null],['Installation notes',detail.notes],['Substitutions',detail.substitutions],['Build revision',detail.build_revision]];
      if(event.type==='bench_report')rows.push(['Tested board',detail.board],['SDK during test',detail.sdk],['Observation',detail.observation]);
      const configuration=detail.configuration?.configuration;
      if(configuration){rows.push(['Build name',detail.configuration.name],['Board',configuration.board],['Battery',configuration.battery],['Components',['speaker','lcd','camera'].filter(key=>configuration[key]).map(labelize).join(', ')||'None selected'],['SDK service',detail.configuration.service_mode],['SDK requirements',detail.configuration.custom_sdk_request],['HomeServer requirements',detail.configuration.homeserver_notes]);
        for(const part of configuration.custom_components||[])rows.push(['Added component',part.name+(part.connector?' · '+part.connector:'')+(part.notes?' · '+part.notes:'')]);
      }
      if(rows.some(([,value])=>value!==undefined&&value!==null&&value!=='')){const saved=node('details',undefined,'vho-details');saved.append(node('summary','Saved record at this change'),facts(rows));li.append(saved);}list.append(li);
    }
    if(!list.children.length)list.append(node('li','No installation changes recorded yet.'));box.append(list);
    if(item.timeline_more&&item.next_before)box.append(button('Older installation history',()=>void operation(s,async()=>{
      const result=await request(s,'history',{id:item.id,before:item.next_before});s.item.timeline=[...(s.item.timeline||[]),...(result.timeline||[])];s.item.timeline_more=result.timeline_more;s.item.next_before=result.next_before;
      const next=renderHistory(s);next.open=true;box.replaceWith(next);
    })));
    return box;
  }
  function renderTracky(s){
    const box=node('section',undefined,'vho-card');box.id='vho-tracky';box.append(node('h3','Tracky & HomeServer'));
    box.append(node('p','Associate this installation with an existing HomeServer source. Tracky retains its local permissions and device authority.','vho-muted'));
    const observation=node('div');observation.id='vho-observation';box.append(observation);
    const sourceInfo=s.sources||{available:false,reason:'Tracky sources are unavailable.',sources:[]};
    if(sourceInfo.available&&sourceInfo.sources?.length){
      const choices=[['','Choose an existing Tracky source…'],...sourceInfo.sources.map((source,index)=>[String(index),(source.kind==='device'?'Device: ':'Site activity: ')+source.label+(source.reporting_site_label?' · '+source.reporting_site_label:'')])];
      const bound=s.item.tracky?.binding,index=sourceInfo.sources.findIndex(source=>source.site_id===bound?.site_id&&source.source_id===bound?.source_id);
      const choice=select('tracky_source',choices,index>=0?String(index):''),row=node('div',undefined,'vho-select-row');
      row.append(label('Existing Tracky source',choice),button('Link Tracky source',()=>{if(!canLeave(s))return;void operation(s,async()=>{const source=sourceInfo.sources[Number(choice.value)];if(choice.value===''||!source)throw new Error('Choose an existing source first.');apply(s,await request(s,'tracky_link',{id:s.item.id,expected_revision:s.item.revision,site_id:source.site_id,source_id:source.source_id}));renderItem(s);notify(s,'Tracky source linked. This association does not pair or install the kit.');});}));box.append(row);
    }else box.append(note(sourceInfo.reason||'No authorized Tracky sources are available. Connect and share a HomeServer source in Tracky first.'));
    const actions=node('div',undefined,'vho-actions'),trackyLink=sourceLink(s.item.tracky?.source?.tracky_url||cfg.trackyUrl,'Open Tracky');
    if(trackyLink){trackyLink.addEventListener('click',event=>{if(!event.ctrlKey&&!event.metaKey&&!event.shiftKey&&!event.altKey&&!canLeave(s))event.preventDefault();});actions.append(trackyLink);}
    if(s.item.tracky?.binding?.site_id)actions.append(button('Unlink Tracky source',()=>{if(!canLeave(s))return;void operation(s,async()=>{apply(s,await request(s,'tracky_unlink',{id:s.item.id,expected_revision:s.item.revision}));renderItem(s);notify(s,'Tracky association removed. Your installation history is retained.');});}));box.append(actions);
    // Render after attachment as field() intentionally queries only this canvas.
    queueMicrotask(()=>{if(active(s)&&box.isConnected)renderObservation(s);});return box;
  }
  function renderObservation(s){
    const box=field(s,'observation');if(!box)return;box.replaceChildren();const t=s.item.tracky||{};
    if(!t.binding?.site_id){box.append(note(t.reason||'No Tracky source linked. Direct device pairing and verified SDK state are not available for this kit.'));return;}
    const source=t.source||{},device=t.device;
    box.append(facts([['Observation status',labelize(t.state)],['Reporting HomeServer',source.label||source.device_id],['Last source contact',time(source.last_seen_at)],
      ...(device?[['Reported device',device.label||device.device_id],['Reported runtime',device.runtime_version],['Device state',device.runtime_status||device.state],['Last device report',time(device.last_seen_at)]]:[])]));
    if(t.reason)box.append(note(t.reason,['unavailable','revoked','stale','waiting'].includes(t.state)));
    box.append(note(t.log_scope==='device'?'These events identify the selected device in HomeServer reports. The kit association is your installation record; direct pairing and device-verified SDK status remain unavailable.':'This is activity for the linked Tracky site. Site activity and a connected HomeServer do not prove this kit is installed or online.'));
    const heading=node('div',undefined,'vho-log-heading');heading.append(node('h4',t.log_label||(t.log_scope==='device'?'HomeServer-reported device activity':'Tracky site activity')));
    heading.append(button('Refresh activity',()=>void operation(s,()=>refreshLog(s,false))));box.append(heading);
    const events=s.logOlder?s.logEvents:t.events||[];const list=node('ol',undefined,'vho-events');list.id='vho-events';
    for(const event of events){const li=node('li');li.dataset.eventId=event.event_id||String(event.id);li.append(node('strong',event.summary||labelize(event.event_type),'vho-event-summary'),node('p',time(event.occurred_at)+' · '+(event.scope==='device'?'HomeServer device report':'Tracky site event')+' · '+labelize(event.severity),'vho-event-meta'));if(event.event_type)li.append(node('span',event.event_type,'vho-event-meta'));list.append(li);}
    if(!list.children.length)list.append(node('li','No matching activity has been received.'));box.append(list);
    if(t.next_cursor!==null&&t.next_cursor!==undefined)box.append(button('Older activity',()=>void operation(s,()=>refreshLog(s,true))));
    box.append(node('p',s.logOlder?'Automatic refresh is paused while older activity is shown. Choose Refresh activity to return to recent events.':'Recent activity refreshes every 20 seconds while this view is visible.','vho-reference'));
  }
  async function refreshLog(s,older=false){
    if(!s.item?.tracky?.binding?.site_id)return;const id=s.item.id,revision=s.item.revision,previous=s.item.tracky,binding=stable(previous.binding);
    const result=await request(s,'tracky_log',{id,...(older&&previous.next_cursor!==null&&previous.next_cursor!==undefined?{before:previous.next_cursor}:{})});
    if(!active(s)||s.item?.id!==id||s.item.revision!==revision||stable(s.item.tracky?.binding)!==binding)return;
    if(older&&result.tracky.available){const existing=s.logOlder?s.logEvents:previous.events||[];const combined=[...existing,...(result.tracky.events||[])];s.logEvents=[...new Map(combined.map(e=>[e.event_id||e.id,e])).values()].slice(-500);s.logOlder=true;}
    else{s.logOlder=false;s.logEvents=[];}
    s.item.tracky=result.tracky;renderObservation(s);
  }
  function openStore(s,options={}){if(!canLeave(s))return;if(!window.VP3HardwareStoreV1){notify(s,'The VP3 Store is unavailable in this workspace.',true);return;}close(false);void window.VP3HardwareStoreV1.open(null,options);}
  function openBuilder(s,id=null){if(!canLeave(s))return;if(!window.VP3HardwareBuildsV1){notify(s,'Hardware Builds is unavailable in this workspace.',true);return;}close(false);void window.VP3HardwareBuildsV1.open(null,id);}
  function close(restoreFocus=true,preserve=true){
    const s=current;if(s&&preserve&&ownerCurrent())remember(s);else if(!preserve||!ownerCurrent())forgetCheckpoint();s?.kitConnections?.dispose();current=null;if(!s)return;
    if(thread.closest('.vp3-orb-chat-host')){const view=thread.dataset.view,views=[...thread.querySelectorAll('[data-chat-view]')].map(n=>({node:n,hidden:n.hidden}));window.VP3AgentOrb?.close?.();if(view&&view!=='chat'){thread.dataset.view=view;for(const item of views)item.node.hidden=item.hidden;}}
    clearInterval(s.scopeTimer);clearInterval(s.logTimer);s.controller.abort();s.footerObserver?.disconnect();window.removeEventListener('resize',s.positionPopup);s.form?.removeEventListener('submit',s.showChat,true);
    document.body.classList.remove('vp3-hardware-owned-view');for(const key of['center','bottom','height','width','footer-space'])document.body.style.removeProperty('--vp3-owned-popup-'+key);
    s.panel.remove();main.classList.remove('vp3-hardware-owned-open');if(restoreFocus&&s.opener?.isConnected)s.opener.focus();
  }
  async function open(opener=null,options={}){
    if(!ownerCurrent()){forgetCheckpoint();return false;}
    if(current){if(options.id&&options.id!==current.item?.id&&canLeave(current))await operation(current,()=>loadItem(current,options.id));current?.heading.focus();return true;}
    const restore=checkpoint&&checkpoint.ownerId===cfg.ownerId&&checkpoint.pageBinding===cfg.pageBinding&&(!options.id||options.id===checkpoint.id)?checkpoint:null;
    window.VP3HardwareStoreV1?.close?.(false);window.VP3HardwareBuildsV1?.close?.(false,true);window.STONEFELLOW_CHAT_CONTINUITY_V87?.showChatView?.();if(thread.dataset.view&&thread.dataset.view!=='chat')return false;
    const panel=node('section',undefined,'vp3-hardware-owned-canvas');panel.id='vp3HardwareOwnedCanvas';panel.setAttribute('aria-labelledby','vp3HardwareOwnedTitle');
    const header=node('header',undefined,'vp3-hardware-owned-head'),heading=node('h1','My hardware');heading.id='vp3HardwareOwnedTitle';heading.tabIndex=-1;const dismiss=button('Close',()=>close());dismiss.setAttribute('aria-label','Close My hardware');header.append(heading,dismiss);panel.append(header,template.content.cloneNode(true));main.insertBefore(panel,thread);main.classList.add('vp3-hardware-owned-open');
    const s={panel,heading,root:panel.querySelector('#vp3-hardware-owned'),opener,controller:new AbortController(),busy:false,items:[],item:null,sources:null,nextCursor:null,installForm:null,baseline:null,logOlder:false,logEvents:[]};current=s;document.body.classList.add('vp3-hardware-owned-view');
    s.positionPopup=()=>{if(!active(s))return;const footer=document.getElementById('chatComposerShell'),r=footer?.getBoundingClientRect();if(!r)return;const style=document.body.style;style.setProperty('--vp3-owned-popup-footer-space',Math.max(0,innerHeight-r.top)+'px');style.setProperty('--vp3-owned-popup-center',(r.left+r.width/2)+'px');style.setProperty('--vp3-owned-popup-bottom',Math.max(8,innerHeight-r.top+8)+'px');style.setProperty('--vp3-owned-popup-height',Math.max(80,r.top-76)+'px');style.setProperty('--vp3-owned-popup-width',Math.max(100,r.width-24)+'px');};
    s.showChat=()=>{if(active(s)){s.positionPopup();window.VP3AgentOrb?.open?.();}};s.form=document.getElementById('chatForm');s.form?.addEventListener('submit',s.showChat,true);
    if('ResizeObserver'in window){s.footerObserver=new ResizeObserver(s.positionPopup);const footer=document.getElementById('chatComposerShell');if(footer)s.footerObserver.observe(footer);}window.addEventListener('resize',s.positionPopup);s.positionPopup();
    field(s,'store').addEventListener('click',()=>openStore(s));field(s,'builder').addEventListener('click',()=>openBuilder(s));
    field(s,'refresh').addEventListener('click',()=>{if(!canLeave(s))return;void operation(s,()=>s.item?loadItem(s,s.item.id):loadList(s));});
    s.scopeTimer=setInterval(()=>{if(!ownerCurrent())close(false,false);},800);
    s.logTimer=setInterval(()=>{if(active(s)&&!s.busy&&!s.logBusy&&!s.logOlder&&!document.hidden&&s.item?.tracky?.binding?.site_id){s.logBusy=true;void refreshLog(s,false).catch(error=>{if(error.name!=='AbortError')notify(s,'Activity refresh failed: '+error.message,true);}).finally(()=>{s.logBusy=false;});}},20000);
    heading.focus();await operation(s,async()=>{await loadList(s);const id=options.id||restore?.id;if(id)await loadItem(s,id,restore);});return true;
  }
  document.addEventListener('click',event=>{const link=event.target.closest('[data-hardware-owned-open],a[href]');if(!link)return;let target;try{target=new URL(link.href||location.href,location.href);}catch{return;}
    if(!link.hasAttribute('data-hardware-owned-open')&&!(target.origin===location.origin&&target.pathname.endsWith('/chat.php')&&target.searchParams.get('hardware_owned')==='1'))return;
    if(event.ctrlKey||event.metaKey||event.shiftKey||event.altKey||!ownerCurrent())return;event.preventDefault();void open(link,{id:target.searchParams.get('hardware_unit_id')});});
  window.addEventListener('vp3:chat-canvas-view-changed',()=>{if(current&&thread.dataset.view!=='chat')close(false);});
  window.addEventListener('vp3:participant-selection-changed',()=>{if(!ownerCurrent())close(false,false);});
  window.addEventListener('vp3:participant-task-context',event=>{participantActor=Number(event.detail?.participant_id)||0;if(!ownerCurrent())close(false,false);});
  window.addEventListener('pagehide',()=>close(false,false));
  window.VP3HardwareOwnedV1=Object.freeze({open,close});if(cfg.autoOpen)void open(null,{id:cfg.id});
})();
