(() => {
  'use strict';
  window.VP3PhoneDashboardV1=({root,detail,list,element:el,request,connection,timestamp:stamp,refresh,selected,selectDevice,state,profile})=>{
    const by=id=>document.getElementById('phone-'+id);
    const query=new URLSearchParams(location.search), url=new URL(location.href);
    const legacy=query.get('layout')==='classic', section=by('panel-devices');
    const back=el('a',legacy?'Use dashboard':'Classic view','pd-return');
    url.searchParams.set('layout',legacy?'dashboard':'classic');back.href=url.href;
    section.querySelector('.phone-list-title').append(back);
    if(legacy)return null;
    const labels={overview:'Overview',location:'Location',trips:'Trips',calls:'Calls',transcripts:'Transcripts',notifications:'Notifications',apps:'Apps',usage:'AI usage',access:'Access',activity:'Activity'};
    const store='vp3:phones:1:'+location.pathname+':'+root.dataset.listOwner;
    let saved={};
    try{saved=JSON.parse(localStorage.getItem(store))||{};}catch{}
    const linked={information:'activity',trip:'trips',managed:'calls'}[query.get('profile')]||
      (location.hash==='#phone-push-owner'?'notifications':/^#phone-(trip|drive)/.test(location.hash)?'trips':query.get('section'));
    let tab=Object.hasOwn(labels,linked)?linked:query.has('device_id')?'location':Object.hasOwn(labels,saved.tab)?saved.tab:'overview';
    let device,phones=[],online=false,data=null,all=false,loading=false,pending=false,epoch=0,requestAt=0,signature='',filter='',lastChanged=0;
    const button=(title,handler,cls)=>{
      const b=el('button',title,cls);b.type='button';b.addEventListener('click',handler);return b;
    };
    const make=(cls,...children)=>{const n=el('div',undefined,'pd-'+cls);n.append(...children);return n;};
    const note=text=>el('p',text,'pd-note');
    const pill=text=>el('span',text,'pd-pill');
    const line=(key,value)=>make('line',el('span',key),el('strong',value));
    const number=n=>n==null?'Not set':Number(n).toLocaleString();
    const title=(text,...actions)=>make('title',el('h3',text),...actions);
    const date=n=>n?stamp(Number(n)):'Unavailable';
    const phoneInfo=d=>data?.phones?.[d?.id];
    const role=d=>{const name=phoneInfo(d)?.policy.role||d.role||'device';return name.charAt(0).toUpperCase()+name.slice(1);};
    const link=(text,key)=>button(text,()=>activate(key,true),'pd-link');
    const select=(label,values,current)=>{
      const node=el('select');node.setAttribute('aria-label',label);
      for(const [key,name] of Object.entries(values))node.add(new Option(name,key));
      node.value=current;return node;
    };
    const field=(label,control)=>{const l=el('label',label);l.append(control);return l;};
    const input=(type,label,value='')=>{const n=el('input');n.type=type;n.setAttribute('aria-label',label);n.value=value??'';return n;};
    const avatar=el('span','','pd-avatar'),name=el('strong'),status=el('span',undefined,'pd-status'),badge=pill('');
    const selector=button('',()=>showAll(!all),'pd-selector');selector.id='phone-selector';
    selector.append(avatar,name,el('span','⌄'));selector.setAttribute('aria-controls','phone-all-devices');
    const chat=el('a','Open chat','pd-chat'),more=button('•••',()=>activate('access',true));
    more.setAttribute('aria-label','Manage phone access');
    const bar=make('bar',selector,badge,status,chat,more);
    const tabs=make('tabs');tabs.setAttribute('role','tablist');tabs.setAttribute('aria-label','Selected phone');
    const banner=el('p',undefined,'pd-message');banner.setAttribute('role','status');
    const head=make('head',bar,tabs,banner);
    const search=input('search','Filter phones');search.placeholder='Find a phone by name, status or role';
    const combined=make('totals'),noMatch=note('No matching phones.');
    const allBox=make('all',combined,search,list,noMatch);allBox.id='phone-all-devices';
    const wrapper=section.querySelector('.phone-devices-layout');wrapper.prepend(head,allBox);
    section.classList.add('pd-enabled');
    const summary=by('detail-summary'),connected=by('communication-profile');
    const original=Array.from(detail.children), panels={},controls={},content={};
    const tray=make('commands'),tripTray=make('commands'),disconnect=make('commands'),tripStatus=make('trip-status');
    for(const [key,label] of Object.entries(labels)){
      const b=button(label,()=>activate(key,true));b.id='phone-section-'+key;
      b.setAttribute('role','tab');b.setAttribute('aria-controls','phone-view-'+key);tabs.append(b);controls[key]=b;
      const p=el('section',undefined,'pd-view');p.id='phone-view-'+key;
      p.setAttribute('role','tabpanel');p.setAttribute('aria-labelledby',b.id);p.tabIndex=0;
      panels[key]=p;content[key]=make('content');p.append(content[key]);detail.append(p);
    }
    for(const node of original){
      if(node===connected)continue;
      const key=({'phone-detail-summary':'location','phone-preferences':'location','phone-transcript-settings':'transcripts',
        'phone-push-owner':'notifications','phone-dialer-owner-host':'calls'})[node.id]||'trips';
      panels[key].append(node);
    }
    panels.calls.insertBefore(connected,content.calls.nextSibling);
    panels.location.append(by('location-memory'));panels.trips.insertBefore(tripTray,content.trips.nextSibling);
    tripTray.after(tripStatus);
    panels.access.append(disconnect);panels.overview.append(tray);
    const actionLinks=new Set(['owner_trip_start','owner_trip_resume','owner_trip_pause','owner_trip_end','send_trip_here','open_connected_call']);
    let actionRow;
    function partition(){
      const row=summary.querySelector('.phone-command-row');
      if(row===actionRow)return;
      actionRow=row;
      tripStatus.replaceChildren(...Array.from(summary.querySelectorAll('p.phone-detail-meta')).filter(n=>n.textContent.includes(' GPS · ')).map(n=>n.cloneNode(true)));
      tray.replaceChildren();tripTray.replaceChildren();disconnect.replaceChildren();
      const a=row?.querySelector('a');chat.hidden=!a;
      if(a){chat.href=a.href;a.hidden=true;}else chat.removeAttribute('href');
      for(const b of Array.from(row?.querySelectorAll('button')||[])){
        const key=b.dataset.action;
        if(actionLinks.has(key))tripTray.append(b);
        if(key==='revoke')disconnect.append(b);
        if(key==='open_stream')tray.append(b);
      }
    }
    function remember(){
      if(!device)return;
      try{localStorage.setItem(store,JSON.stringify({id:device.id,tab}));}catch{}
    }
    function showAll(show){
      if(show){filter='';search.value='';}
      all=show;allBox.hidden=!show&&Boolean(device);detail.classList.toggle('pd-collapsed',show);
      head.hidden=!device;tabs.hidden=show;selector.setAttribute('aria-expanded',String(show));
      name.textContent=show?'All phones':device?.name||'Choose phone';
      for(const n of [status,badge,more])n.hidden=show;
      chat.hidden=show||!chat.href;
      if(show){search.focus({preventScroll:true});renderList();}
    }
    function renderList(){
      let matches=0;
      for(const b of list.querySelectorAll('button[data-focus]')){
        const d=phones.find(x=>x.id===b.dataset.focus);if(!d)continue;
        const f=phoneInfo(d),tag=b.querySelector('.phone-role');
        if(tag&&tag.textContent!==role(d))tag.textContent=role(d);
        let small=b.querySelector('.pd-caption');
        if(!small){small=el('small',undefined,'pd-caption');b.append(small);}
        const caption=[date(d.last_seen_at),f?f.open+' open':'Requests unavailable',
          f?.balance.mode==='off'?'AI paused':f?.balance.left!=null?number(f.balance.left)+' tokens left':'AI approval required',
          f?.battery!=null?f.battery+'% battery · '+date(f.reported):''].filter(Boolean).join(' · ');
        if(small.textContent!==caption)small.textContent=caption;
        const hit=[d.name,connection(d),role(d)].join(' ').toLowerCase().includes(filter);
        b.parentNode.hidden=!hit;if(hit)matches++;
      }
      search.hidden=!phones.length;noMatch.hidden=!phones.length||matches>0;
      const total=phones.reduce((s,d)=>s+(phoneInfo(d)?.open||0),0);
      const rows=data?.usage||[],sum=rows=>number(rows.reduce((s,r)=>s+r.used,0));
      const values=[phones.filter(d=>connection(d)==='Connected').length+' of '+phones.length+' connected',
        data?total+' open requests':'Checking requests',data?.meter?'Month · '+sum(rows)+' account tokens · '+sum(rows.filter(r=>r.device_id))+' phones · '+sum(rows.filter(r=>!r.device_id))+' other activity':'Checking account use'];
      const text=values.join('  /  ');if(combined.textContent!==text)combined.textContent=text;
      combined.hidden=!phones.length;
    }
    search.addEventListener('input',()=>{filter=search.value.trim().toLowerCase();renderList();});
    allBox.addEventListener('keydown',e=>{if(e.key==='Escape'&&device){showAll(false);selector.focus();}});
    tabs.addEventListener('keydown',e=>{
      const keys=Object.keys(labels),i=keys.indexOf(tab);
      const target={ArrowLeft:i-1,ArrowRight:i+1,Home:0,End:keys.length-1}[e.key];
      if(target===undefined)return;
      e.preventDefault();activate(keys[(target+keys.length)%keys.length],true);
    });
    function activate(key,focus=false){
      if(!device)return;
      if(key!==tab){signature='';epoch++;banner.textContent='';}
      tab=key;remember();showAll(false);
      for(const k of Object.keys(labels)){
        panels[k].hidden=k!==key;controls[k].tabIndex=k===key?0:-1;
        controls[k].setAttribute('aria-selected',String(k===key));
      }
      if(['access','activity','calls'].includes(key)){
        if(connected.parentNode!==panels[key])panels[key].insertBefore(connected,content[key].nextSibling);
        profile({access:'permissions',activity:'information',calls:'communication'}[key]);
      }
      if(focus){
        controls[key].focus({preventScroll:true});
        const a=controls[key].getBoundingClientRect(),b=tabs.getBoundingClientRect();
        if(a.left<b.left||a.right>b.right)tabs.scrollLeft+=a.left-b.left-(b.width-a.width)/2;
      }
      draw();
    }
    function balance(f){
      const b=f.balance,p=f.policy,n=el('progress');n.max=Math.max(1,p.daily||1);n.value=b.day;n.setAttribute('aria-label','Daily AI usage including holds');
      const text=b.mode==='off'?'AI paused':p.daily==null?'Owner approval required':number(b.day)+' of '+number(p.daily)+' tokens';
      const v=make('meter',el('strong',text),n,note('Main account · '+number(b.held)+' reserved this month · resets at midnight UTC'));
      if(p.daily==null||b.mode==='off')n.hidden=true;
      return v;
    }
    function overview(d,f){
      const health=el('details'),services=[['Pairing',connection(d)==='Connected'?'Connected':'Open VP3 on the phone and check the network.'],
        ['Chat',d.agent_chat?'Ready':'Review the phone’s chat link in Access.'],['Inbox',d.agent_access?.enabled?'Approved':'Review Agent access.'],
        ['Requests',d.communication?.request_permission_saved?'Approved':'Review both information permissions.'],['Camera','Start or approve a private preview on this phone.'],
        ['Alerts',d.push?.state==='registered'?'Subscription saved':'Check notification permissions on the phone.']];
      health.append(el('summary','Connection health'),...services.map(s=>line(...s)),make('buttons',button('Check again',()=>{refresh();poll(true);}),link('Permissions','access'),link('Test delivery','notifications'),button('Re-pair',()=>by('connect').click())));
      const left=make('block',title('Connection'),line('Last seen',date(d.last_seen_at)),line('Location access',d.allow_location?(d.location_state==='off'?'Approval required':state(d)):'Disabled'),
        line('Push notifications',d.push?.state==='registered'?'Enabled':d.push?.default_enabled?'Setup required':'Off'),line('Session expires',date(d.expires_at)),
        line('VP3 Files',f?.policy.files_bytes!=null?number(f.policy.files_bytes)+' bytes · '+date(f.policy.files_at):'Private'),
        line('Local storage',f?.storage!=null?number(f.storage)+' bytes · '+date(f.reported):'Private or unavailable'),health);
      const apps=make('shortcuts');
      for(const [label,key,mark] of [['Trips','trips','↗'],['Calls','calls','☎'],['Requests','activity','✓'],['Apps','apps','⊞']]){
        const b=link(label,key);b.prepend(el('span',mark));apps.append(b);
      }
      const right=make('block',title('Phone apps',link('Manage apps','apps')),apps,title('AI usage today',link('Manage limits','usage')),f&&data.meter?balance(f):note('Usage unavailable'));
      if(f){
        const recent=f.requests[0];
        right.append(link(f.open+' open requests'+(recent?' · Latest '+recent.state:''),'activity'));
        if(f.policy.ask||f.events.some(x=>x.event_kind==='AI usage'&&Number(x.event_time)*1000>Date.now()-86400000))left.append(link(f.policy.ask?'Review AI request':'Review usage alert','usage'));
      }
      return make('columns',left,right);
    }
    async function change(action,values,message){
      if(pending||!online||!device||!phoneInfo(device))return;
      const d=device,f=phoneInfo(d);
      if(!confirm(message+' · '+d.name+'?'))return;
      pending=true;banner.textContent='Saving…';
      try{
        const response=await request('dashboard_'+action,{device_id:d.id,generation:d.generation,revision:f.revision,account_revision:f.account_revision,confirmed:true,...values});
        if(device?.id===d.id){banner.textContent=response.phone_delivery?'Sent for approval.':'Saved.';signature='';content[tab].removeAttribute('data-edited');}
        await refresh();
      }catch(e){if(device?.id===d.id)banner.textContent=e.status?e.message:'Receipt unavailable. Check Activity before trying again.';}
      finally{pending=false;poll(true);}
    }
    function access(d,f){
      const p=f.policy,form=el('form'),roles=select('Management role',{owner:'Owner',family:'Family',employee:'Employee',guest:'Guest',custom:'Custom'},p.role);
      const assigned=input('checkbox','Restrict Inbox to assigned apps');assigned.checked=p.assigned;
      const limit=input('datetime-local','End access');
      const local=t=>new Date(t*1000-new Date(t*1000).getTimezoneOffset()*60000).toISOString().slice(0,16);
      limit.max=local(d.expires_at);limit.value=p.expires?local(p.expires):'';
      const update=()=>{
        assigned.disabled=['guest','employee','family'].includes(roles.value);
        if(assigned.disabled)assigned.checked=true;
        limit.required=roles.value==='guest';if(limit.required&&!limit.value)limit.value=limit.max;
      };
      roles.onchange=update;update();
      const save=el('button','Review access','phone-primary');save.type='submit';
      form.append(title('Management access'),line('Paired',date(f.created)),line('Session ends',date(d.expires_at)),make('fields',field('Role',roles),field('End access early',limit)),
        field('Restrict Inbox to assigned apps',assigned),note('Roles never sign a phone into the owner account. Extending access after expiry requires pairing again. Calls, location and media need separate consent.'),save);
      form.onsubmit=e=>{e.preventDefault();change('access',{role:roles.value,assigned:assigned.checked,expires:limit.value?Math.floor(new Date(limit.value).getTime()/1000):null},
        'Set '+roles.value+' access'+(assigned.checked?', pause AI, cancel pending apps and withdraw call and request permissions':'')+(limit.value?' until '+limit.value:''));};
      return form;
    }
    function usage(d,f){
      const p=f.policy,rows=data.usage.filter(r=>r.device_id===d.id),form=el('form'),fields=make('fields');
      const mode=select('AI policy',{off:'Paused',approval:'Approve each request',capped:'Use within limits'},p.mode);
      const limits={daily:'Daily tokens',monthly:'Monthly tokens',job:'Per job',service:'Per service / day',app:'Per app / day',background:'Background / day',images:'Images / day',shared:'Account usage ceiling / month',threshold:'Alert at (%)'};
      const values={};
      fields.append(field('Phone AI',mode));
      for(const [key,label] of Object.entries(limits)){
        const n=input('number',label,p[key]);n.min=key==='threshold'?1:0;n.max=key==='threshold'?100:2000000000;
        n.placeholder='Inherit';n.step=1;values[key]=n;fields.append(field(label,n));
      }
      const save=el('button','Review limits','phone-primary');save.type='submit';
      const payload=force=>Object.fromEntries([['mode',force||mode.value],...Object.entries(values).map(([k,n])=>[k,n.value===''?null:Number(n.value)])]);
      form.append(title('Main account',button('Pause AI',()=>change('budget',{...p,mode:'off'},'Pause phone AI'))),balance(f),line('Confirmed this month',number(f.balance.used)),line('Remaining phone allowance',number(f.balance.left)),
        fields,note('The lowest limit wins. The account ceiling counts desktop and all phones. Zero blocks usage. Background and image allowances start at zero. Local work is free.'),save);
      form.onsubmit=e=>{e.preventDefault();change('budget',payload(),'Save '+mode.selectedOptions[0].text+' · '+(values.daily.value||'unset')+' daily · '+(values.monthly.value||'unset')+' monthly');};
      if(p.ask)form.append(button('Approve one request · '+p.ask,()=>change('approve',{app:p.ask},'Allow one '+p.ask+' request within 10 minutes, up to '+p.job+' tokens')));
      for(const a of f.events.filter(a=>a.event_kind==='AI usage').slice(0,3))form.append(note(a.target+' · '+a.event_state+' · '+date(a.event_time)));
      const period=select('Period',{month:'This month',day:'Today'},'month'),source=select('Source',{all:'All work',background:'Background',manual:'Foreground'},'all');
      const filter=input('search','Filter by app or service');filter.placeholder='App or service';
      const entries=make('entries');
      function render(){
        const result=rows.filter(r=>(period.value==='month'||r.today)&&(source.value==='all'||Boolean(r.is_background)===(source.value==='background'))&&
          (r.app_id+' '+r.service_key+' '+(f.apps.find(a=>a.canvas_id===r.app_id)?.title||'')).toLowerCase().includes(filter.value.toLowerCase()));
        entries.replaceChildren(...result.map(r=>line((f.apps.find(a=>a.canvas_id===r.app_id)?.title||r.app_id)+' · '+r.service_key+' · '+(r.credential_source==='own_key'?'Owner key':'VP3 package'),
          number(r.used)+' used · '+number(r.held)+' held · '+number(r.debited)+' debited')));
        if(!result.length)entries.append(note(data.meter?'No matching usage.':'Meter unavailable. Paid work is blocked.'));
      }
      period.onchange=source.onchange=filter.oninput=render;render();
      return make('budget',form,title('Usage by app and service'),make('fields',period,source,filter),entries);
    }

    function apps(d,f){
      const box=make('apps'),target=make('picker');
      const send=button('Send Canvas app',async()=>{
        const serial=epoch;send.disabled=true;target.replaceChildren(note('Checking saved revisions…'));
        try{
          const result=await request('dashboard_catalog');
          if(epoch!==serial)return;
          const choices=result.catalog;
          if(!choices.length){target.replaceChildren(note('Test and save a Canvas in Agent Chat before sending it.'));return;}
          const which=select('Tested Canvas',Object.fromEntries(choices.map(a=>[a.id,a.title+' · v'+a.revision])),choices[0].id);
          const preview=make('preview');
          const review=()=>{
            const a=choices.find(x=>x.id===which.value);
            const grant=d.agent_access?.enabled&&Number(a.agent_id)===d.agent_access.agent_id?'Current Inbox grant':'Changes Inbox to this app’s Agent';
            preview.replaceChildren(line('Delivery',d.name+' · '+grant),line('Actions',a.actions.join(', ')||'Open and save app state'),line('Storage','VP3 Cloud'),
              line('Main account AI',f.policy.mode+' · '+number(f.balance.left)+' remaining'),
              button('Send for approval',()=>change('send',{canvas:a.id,version:Number(a.revision),expected_revision:d.agent_access?.revision||0},
                'Send '+a.title+' v'+a.revision+' · '+grant),'phone-primary'));
          };
          which.onchange=review;review();target.replaceChildren(which,preview);
        }catch{target.replaceChildren(note('Unable to load saved apps. Try again.'));}
        finally{send.disabled=false;}
      },'phone-primary');
      box.append(title('Canvas apps',send),target,note('The phone holder reviews each version in Inbox. Local files and wallpaper stay on the phone.'));
      for(const a of f.apps){
        const used=data.usage.filter(r=>r.app_id===a.canvas_id&&r.device_id===d.id).reduce((s,r)=>s+r.used,0);
        const item=make('app',title(a.title,pill(a.app_state)),note('v'+a.app_version+' · VP3 Cloud · '+number(used)+' tokens this month · '+date(a.changed_at)));
        if(a.previous_version){
          const rollback=el('a','Review rollback to v'+a.previous_version,'pd-return'),url=new URL('chat.php',location.href);
          url.search=new URLSearchParams({agent:Number(a.agent_id)||'system',conversation_id:a.conversation_id,canvas_id:a.canvas_id,canvas_revision:a.previous_version});
          rollback.href=url.href;item.append(note('Test and restore a saved version in Canvas, then send it for approval.'),rollback);
        }
        if(Number(a.latest)!==Number(a.app_version))item.append(button('Review update · v'+a.latest,()=>send.click()));
        if(!['revoked','declined'].includes(a.app_state))item.append(button('Revoke access',()=>change('revoke',{canvas:a.canvas_id,version:Number(a.app_version)},'Revoke '+a.title)));
        box.append(item);
      }
      if(!f.apps.length)box.append(note('No apps sent to this phone yet.'));
      return box;
    }
    function transcripts(d){
      const box=make('library'),search=input('search','Search shared transcripts'),items=make('entries'),serial=epoch;
      search.placeholder='Search title or spoken words';
      box.append(title('Shared transcripts'),search,items);items.append(note('Loading shared text…'));
      request('dashboard_transcripts',{device_id:d.id}).then(result=>{
        if(serial!==epoch)return;
        const rows=new Map();
        for(const x of result.transcripts){
          if(!rows.has(x.session_id))rows.set(x.session_id,{...x,text:[],duration:0});
          const t=rows.get(x.session_id);t.text.push(x.transcript_text);t.duration+=Math.max(0,x.ended_ms-x.started_ms);
        }
        function filter(){
          items.replaceChildren();
          for(const x of rows.values()){
            const text=x.text.join('\n');
            if(!(x.title+' '+text).toLowerCase().includes(search.value.toLowerCase()))continue;
            const copy=button('Copy',async()=>{try{await navigator.clipboard.writeText(text);copy.textContent='Copied';}catch{copy.textContent='Select the text to copy';}});
            const download=button('Download',()=>{
              const a=el('a');a.href=URL.createObjectURL(new Blob([text],{type:'text/plain'}));a.download='Transcript-'+x.session_id+'.txt';a.click();setTimeout(()=>URL.revokeObjectURL(a.href),1000);
            });
            items.append(make('app',title(x.title),note(d.name+' · '+x.created_at+' · '+Math.ceil(x.duration/1000)+' sec'),el('p',text),make('buttons',copy,download)));
          }
          if(!items.children.length)items.append(note('No matching shared transcripts.'));
        }
        search.oninput=filter;filter();
      }).catch(()=>items.replaceChildren(note('Check transcript permissions and reload.')));
      return box;
    }
    function activity(d,f){
      const box=make('activity'),entries=make('entries'),from=input('date','Since');
      const kind=select('Activity type',{all:'All activity',request:'Requests',photo:'Shared photos',access:'Access',system:'Actions and incidents'},'all');
      const status=select('Status',{'':'Any status',pending:'Pending',accepted:'Accepted',completed:'Completed',declined:'Declined',expired:'Expired',canceled:'Canceled',revoked:'Revoked',sent:'Sent',delivered:'Delivered',installed:'Installed'},'');
      const totals=note('');
      const filtered=()=>{
        const active=entries.contains(document.activeElement)?document.activeElement.href:null;
        totals.textContent=f.open+' open · '+(f.requests.length>=20?'Showing the 20 latest requests. ':'')+'Only confirmed responses count as completed.';
        entries.replaceChildren();
        const since=from.value?new Date(from.value+'T00:00').getTime()/1000:0;
        const events=f.events.map(x=>({group:['access','approve','revoke'].includes(x.event_kind)?'access':'system',name:x.actor+' · '+x.event_kind+' · '+x.target,
          state:x.event_state,time:x.event_time,receipt:x.receipt}));
        for(const r of f.requests)events.push({group:'request',name:r.kind.replaceAll('_',' '),time:r.updated_epoch,state:r.state,receipt:r.exchange_id,
          photo:r.kind!=='file_share'&&r.state==='completed'&&r.attachment?.mime.startsWith('image/')});
        for(const call of d.communication?.recent_calls||[])events.push({group:'system',name:'Call · '+Number(call.duration_seconds||0)+' sec',
          time:call.created_epoch,state:call.state,receipt:'Call history'});
        for(const e of events.sort((a,b)=>b.time-a.time)){
          if(e.time<since||status.value&&e.state!==status.value||kind.value!=='all'&&!(kind.value==='photo'&&e.photo)&&kind.value!==e.group)continue;
          const row=make('entry',el('strong',e.name),pill(e.state),note(date(e.time)+' · '+e.receipt.slice(0,10)));
          if(e.group==='request'){
            const open=el('a',e.photo?'View shared photo':'Open request');
            const url=new URL(location.href);url.searchParams.set('device_id',d.id);url.searchParams.set('profile','information');url.searchParams.set('exchange_id',e.receipt);
            url.hash='';open.href=url.href;
            open.onclick=ev=>{const card=connected.querySelector('[data-exchange-id="'+e.receipt+'"]');if(card){ev.preventDefault();card.tabIndex=-1;card.focus();card.scrollIntoView({block:'center'});}};
            row.append(open);
          }
          entries.append(row);
        }
        if(!entries.children.length)entries.append(note(kind.value==='photo'?'No photos submitted to a request.':'No matching activity.'));
        if(active)(Array.from(entries.querySelectorAll('a')).find(a=>a.href===active)||kind).focus({preventScroll:true});
      };
      kind.onchange=status.onchange=from.onchange=filtered;
      const photos=button('Shared photos',()=>{kind.value='photo';status.value='';filtered();void poll(true);});
      const incidents=button('Connection incidents',()=>{
        activate('notifications',true);
        const panel=by('push-owner').querySelector('details:last-child');
        if(panel){panel.open=true;panel.scrollIntoView({block:'center'});}
      });
      box.append(title('Request center',make('buttons',photos,incidents)),totals,make('fields',kind,status,field('Since',from)),entries);
      // Keep filter controls mounted when a submission arrives while the button has focus.
      box.refreshEntries=(next,info)=>{d=next;f=info;filtered();};
      filtered();return box;
    }
    function draw(){
      if(!device)return;
      const d=device,f=phoneInfo(d),box=content[tab];
      const key=JSON.stringify([tab,d.id,d.generation,connection(d),state(d),d.push,d.agent_access,f,tab==='usage'?data?.usage:null]);
      if(key===signature)return;
      if(tab==='activity'&&f&&box.firstElementChild?.refreshEntries){
        signature=key;box.firstElementChild.refreshEntries(d,f);return;
      }
      if(box.dataset.edited||box.contains(document.activeElement)&&signature)return;
      signature=key;
      let node;
      if(tab==='overview')node=overview(d,f);
      else if(tab==='location')node=make('intro',title('Location sharing'),note('Push location shares your position with this phone. Request sharing asks the holder for theirs.'),link('Plan a trip','trips'));
      else if(tab==='trips')node=make('intro',title('Trips'),note('Choose a destination and sharing duration. The holder sees your progress until you stop sharing.'));
      else if(tab==='calls')node=title('Calling and check-ins',link('Review permissions','access'));
      else if(tab==='transcripts')node=transcripts(d);
      else if(tab==='notifications'){
        node=make('intro',title('Notifications',link('Activity','activity')));
        if(d.push&&f){
          const on=d.push.default_enabled;
          const control=button(on?'Notifications On':'Notifications Off',()=>change('notify',{subscription_revision:d.push.revision,expected_enabled:on,enabled:!on},'Turn notifications '+(on?'off':'on')),'phone-primary');
          control.setAttribute('role','switch');control.setAttribute('aria-checked',String(on));
          node.append(control,note('Delivery also requires permission on the phone.'));
        }else node.append(note('Check the phone’s notification enrollment.'));
      }else if(!f)node=note(data?'Review pairing and refresh.':'Waiting for phone controls…');
      else node=({access,usage,activity,apps})[tab](d,f);
      box.replaceChildren(node);
    }
    detail.addEventListener('input',e=>{
      if(content[tab].contains(e.target)&&e.target.closest('form'))content[tab].dataset.edited='1';
    });
    function bind(d,approved,ready){
      phones=approved;online=ready;
      const changed=d?.id!==device?.id;device=d;
      if(changed){
        epoch++;signature='';banner.textContent='';actionRow=null;
        for(const box of Object.values(content)){delete box.dataset.edited;box.replaceChildren();}
        all=false;
      }
      if(!device){head.hidden=true;allBox.hidden=false;renderList();return;}
      partition();
      const text=connection(d)+' · '+state(d),initials=d.name.split(/\s+/).slice(0,2).map(s=>s[0]).join('').toUpperCase();
      if(avatar.textContent!==initials)avatar.textContent=initials;
      if(badge.textContent!==role(d))badge.textContent=role(d);
      if(status.textContent!==text)status.textContent=text;
      if(changed)activate(tab);
      if(!all&&name.textContent!==d.name)name.textContent=d.name;
      if(all){chat.hidden=true;renderList();}else draw();
    }
    async function poll(force=false){
      if(document.hidden||!phones.length||!online||!force&&(loading||Date.now()-lastChanged<12000))return;
      const serial=++requestAt;loading=true;
      try{
        const result=await request('dashboard');
        if(requestAt!==serial||document.hidden)return;
        data=result;lastChanged=Date.now();bind(selected(),phones,online);
        if(banner.dataset.retry){banner.replaceChildren();delete banner.dataset.retry;}
      }catch(e){
        if(requestAt!==serial)return;
        banner.dataset.retry='1';banner.replaceChildren(note(e.status?e.message:'Unable to update. Showing last confirmed data.'),button('Retry',()=>poll(true)));
      }finally{if(serial===requestAt)loading=false;}
    }
    function clear(){
      requestAt++;epoch++;data=null;lastChanged=0;loading=false;signature='';
      device=null;phones=[];head.hidden=true;banner.replaceChildren();tray.replaceChildren();tripTray.replaceChildren();disconnect.replaceChildren();
      for(const box of Object.values(content)){box.replaceChildren();delete box.dataset.edited;}
    }
    head.hidden=true;
    return {savedId:saved.id,linked,bind,poll,clear,choose:()=>showAll(false)};
  };
})();
