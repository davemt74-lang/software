(() => {
  'use strict';
  const cfg=window.VP3_DEV_PR_TRACKER_V1,root=document.querySelector('.vp3-pr-tracker');
  if(!cfg||!root||typeof cfg.owner_key!=='string')return;
  const endpoint=new URL(cfg.endpoint,location.href);if(endpoint.origin!==location.origin)return;
  const $=s=>root.querySelector(s),status=$('[data-pr-status]'),cards=$('[data-pr-cards]'),settings=$('[data-pr-settings]');
  const labels={success:'Passed',passed:'Checks passed',failure:'Needs repair',cancelled:'Cancelled',skipped:'Skipped',neutral:'Neutral',running:'Running',queued:'Queued',unknown:'Unknown',unverified:'Not verified',draft:'Draft',conflict:'Merge conflict',changes_requested:'Changes requested',merged:'Merged',closed:'Closed',loading:'Reading current head',stale:'Refresh needed'};
  let config=null,development={available:false,mode:'off',revisions:[]},page=1,nextPage=null,rows=[],records=new Map(),generation=0,busy=false,mutating=false,paused=false,disposed=false,timer=0,dirty=false,blockedUntil=0;
  const controllers=new Set(),node=(tag,text,cls)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=String(text);if(cls)n.className=cls;return n;};
  const active=()=>!disposed&&window.VP3_DEV_PR_TRACKER_V1===cfg;
  const say=(text,error=false)=>{status.textContent=text;status.dataset.error=String(error);};
  function stop(){generation++;busy=false;$('[data-pr-refresh]').disabled=false;clearTimeout(timer);controllers.forEach(c=>c.abort());controllers.clear();}
  function deny(){stop();paused=true;records.clear();rows=[];cards.replaceChildren();$('[data-pr-stats]').replaceChildren();settings.elements.token.value='';$('[data-pr-native]').replaceChildren();$('[data-pr-investigation]').hidden=true;$('[data-pr-native-form]').elements.request.value='';}
  async function request(action,fields={}){
    const controller=new AbortController(),started=generation;controllers.add(controller);const timeout=setTimeout(()=>controller.abort(),21000);
    try{
      const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',signal:controller.signal,headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify({action,owner_key:cfg.owner_key,csrf_token:cfg.csrf,...fields})});
      const data=await response.json();if(!active()||started!==generation)throw new DOMException('The tracker context changed.','AbortError');
      if(!response.ok||data.ok!==true){const error=Error(typeof data.error==='string'?data.error:'The tracker did not return a verified result.');error.clear=data.clear===true;error.status=response.status;error.retryAfter=Number(data.retry_after)||0;
        if([401,403,419].includes(response.status))deny();if(error.retryAfter)blockedUntil=Math.max(blockedUntil,Date.now()+error.retryAfter*1000);throw error;}
      if(data.owner_key!==cfg.owner_key){deny();throw Error('The administrator account changed. Reload this view.');}return data;
    }finally{clearTimeout(timeout);controllers.delete(controller);}
  }
  function applyConfig(value,force=false){
    if(!value||typeof value.revision!=='string'||typeof value.repository!=='string')throw Error('The connection response was incomplete.');
    if(config&&value.revision!==config.revision){records.clear();rows=[];cards.replaceChildren();}
    config=value;
    if(force||!dirty){settings.elements.repository.value=value.repository;settings.elements.watched.value=(value.watched||[]).join(', ');}
    if(force){settings.elements.token.value='';dirty=false;}
    $('[data-pr-login]').textContent=value.configured?'Connected as '+value.login:'No live GitHub connection';
    $('[data-pr-disconnect]').disabled=!value.configured;
    if(!value.configured)$('[data-pr-connection]').open=true;
  }
  function nativeState(value){
    development=value||{available:false,mode:'off',revisions:[]};const host=$('[data-pr-native]');host.replaceChildren();
    const name={off:'Off',outline:'Outline and propose',code_stage:'Code and stage'}[development.mode]||'Unavailable';
    host.append(node('strong','Development specialist: '+(development.available?name:'Upgrade required')));
    const live=(development.revisions||[]).filter(r=>['queued','building','outlining'].includes(r.status));
    if(live.length)host.append(node('span',live.filter(r=>r.status==='building').length+' building · '+live.filter(r=>r.status==='queued').length+' queued'));
    const link=node('a','Revisions & automation');link.href=location.pathname;host.append(link);
  }
  function githubLink(label,href){const a=node('a',label);try{const u=new URL(href);if(u.protocol!=='https:'||u.hostname!=='github.com'||u.username||u.password)throw Error();a.href=u.href;a.target='_blank';a.rel='noopener noreferrer';}catch{a.removeAttribute('href');}return a;}
  function badge(state){const n=node('span',labels[state]||'Unknown','pr-badge');n.dataset.state=state;return n;}
  function summary(){
    const vals=rows.map(r=>records.get(r.number)).filter(Boolean);const counts=[['On this page',rows.length],['Checks active',vals.filter(r=>['running','queued'].includes(r.state)).length],['Need attention',vals.filter(r=>['failure','conflict','changes_requested'].includes(r.state)).length],['Checks passed',vals.filter(r=>r.state==='passed').length]];
    $('[data-pr-stats]').replaceChildren(...counts.map(([label,value])=>{const n=node('div',undefined,'pr-stat');n.append(node('strong',value),node('span',label));return n;}));
  }
  function render(){
    const open=new Map([...cards.querySelectorAll('details[open]')].map(n=>[n.dataset.key,true]));
    const result=[];
    for(const base of rows){
      const r=records.get(base.number),data=r||base,stale=r&&(r.stale||Date.now()/1000-(r.observed_epoch||0)>180),state=stale?'stale':(r?.state||'unverified');
      const card=node('article',undefined,'pr-card');card.dataset.number=String(base.number);card.dataset.state=state;
      const head=node('div',undefined,'pr-card-head');head.append(githubLink('#'+base.number+' · '+(data.title||'Pull request'),data.url),badge(state));card.append(head);
      const meta=node('p',undefined,'pr-card-meta');meta.append(node('code',(data.head||'').slice(0,12)),node('span',' · '+(data.author||'')+' · into '+(data.base||'—')));
      if(data.merge_state==='blocked')meta.append(node('span',' · GitHub merge rules need review'));card.append(meta);
      if(r){
        const progress=node('div',undefined,'pr-progress');progress.setAttribute('role','progressbar');progress.setAttribute('aria-label','Discovered checks completed');progress.setAttribute('aria-valuemin','0');progress.setAttribute('aria-valuemax','100');
        const value=Math.max(0,Math.min(100,Number(r.progress)||0));progress.setAttribute('aria-valuenow',String(value));const fill=node('span');fill.style.width=value+'%';progress.append(fill);card.append(progress);
        card.append(node('p',r.total?r.finished+' of '+r.total+' checks finished · '+value+'%':'Waiting for GitHub to create check jobs','pr-checks-label'));
        const counts=node('div',undefined,'pr-counts');for(const [key,label] of [['success','passed'],['running','running'],['queued','queued'],['failure','failed'],['cancelled','cancelled'],['skipped','skipped'],['neutral','neutral'],['unknown','unknown']])if(r.counts?.[key])counts.append(node('span',r.counts[key]+' '+label));card.append(counts);
        const observed=r.observed_at?new Date(r.observed_at).toLocaleString():'Not observed';
        const foot=node('div',undefined,'pr-card-foot');foot.append(node('span',(stale?'Last observation: ':'Observed: ')+observed));
        const draft=node('button','Draft investigation','button');draft.type='button';draft.disabled=!development.available||development.mode==='off'||stale||['merged','closed'].includes(r.state)||config.repository!=='davemt74-lang/software';
        draft.title=draft.disabled?'Use Revisions & automation to enable the VP3 Development specialist. Refresh this open PR before drafting.':'';
        draft.addEventListener('click',()=>void prepare(r,draft));foot.append(draft);card.append(foot);
        const native=(development.revisions||[]).find(v=>v.head_sha&&v.head_sha===r.head);
        if(native){const line=node('p',undefined,'pr-card-meta'),a=node('a','Matching VP3 revision · '+native.status);a.href=location.pathname+'?revision='+encodeURIComponent(native.id);line.append(a);card.append(line);}
        else card.append(node('p','No matching VP3 worker candidate recorded. GitHub check activity is shown above.','pr-card-meta'));
        const details=node('details');details.dataset.key=r.number+':'+r.head;if(open.has(details.dataset.key))details.open=true;details.append(node('summary','Workflows and checks'));
        for(const [title,jobs] of [['Latest workflow attempts',r.workflows||[]],['Check jobs',r.checks||[]]]){
          details.append(node('h4',title));const ul=node('ul',undefined,'pr-jobs');
          for(const job of jobs){const li=node('li'),text=node('span');text.append(githubLink(job.name,job.url));if(job.attempt)text.append(node('small',' · attempt '+job.attempt));li.append(text,badge(job.state));ul.append(li);}details.append(ul);
        }
        if(r.checks_omitted)details.append(node('p',r.checks_omitted+' additional jobs are included in the totals. Open this PR on GitHub for the full list.','pr-muted'));card.append(details);
      }else card.append(node('p','Reading this pull request’s current checks…','pr-card-meta'));
      result.push(card);
    }
    cards.replaceChildren(...(result.length?result:[node('div',nextPage?'No matching PRs on this page. Continue to the next page.':($('[data-pr-scope]').value==='watched'?'Add PR numbers in GitHub connection to keep watching them after merge.':'No matching open pull requests on this page.'),'pr-empty')]));
    summary();$('[data-pr-prev]').disabled=page<=1;$('[data-pr-next]').disabled=nextPage===null;$('[data-pr-page]').textContent='Page '+page;
  }
  async function prepare(record,button){
    const form=$('[data-pr-native-form]'),section=$('[data-pr-investigation]');
    if(form.elements.request.value.trim()){section.hidden=false;say('Your investigation draft is kept. Finish it before preparing another.');section.scrollIntoView({block:'nearest'});return;}
    button.disabled=true;
    try{const data=await request('draft',{revision:config.revision,number:record.number,head:record.head});if(typeof data.draft!=='string'||!Number.isInteger(data.epoch))throw Error('The investigation draft was not verified.');
      form.elements.request.value=data.draft;form.elements.epoch.value=String(data.epoch);$('[data-pr-draft-mode]').textContent=data.mode==='outline'?'Submitting creates a proposal with the existing configured model.':'Submitting queues the existing coding worker and staging review.';
      $('[data-pr-submit]').textContent=data.mode==='outline'?'Create reviewed proposal':'Queue reviewed investigation';section.hidden=false;section.scrollIntoView({block:'nearest'});form.elements.request.focus();say('Investigation draft ready. Review it before submitting to the Development specialist.');
    }catch(error){say(error.message,true);}finally{button.disabled=false;}
  }
  async function hydrate(force=false){const data=await request('state');applyConfig(data.config,force);nativeState(data.development);for(const r of data.records||[])records.set(r.number,r);}
  function schedule(){clearTimeout(timer);if(!active()||paused||document.hidden||!config?.configured)return;const delay=Math.max(90000,blockedUntil-Date.now());timer=setTimeout(()=>void cycle(),delay);}
  async function cycle(){
    if(busy||mutating||!active()||paused||document.hidden||!config?.configured)return;
    if(Date.now()<blockedUntil){say('GitHub updates are paused until '+new Date(blockedUntil).toLocaleTimeString()+'.');schedule();return;}
    const gen=++generation;busy=true;$('[data-pr-refresh]').disabled=true;clearTimeout(timer);
    try{
      await hydrate();if(gen!==generation)return;
      if($('[data-pr-scope]').value==='watched'){
        const numbers=(config.watched||[]).slice((page-1)*10,page*10);rows=numbers.map(number=>records.get(number)||{number,title:'Pull request',url:'https://github.com/'+config.repository+'/pull/'+number});nextPage=config.watched.length>page*10?page+1:null;
      }else{const data=await request('discover',{revision:config.revision,page,mine:$('[data-pr-mine]').checked});if(gen!==generation)return;rows=data.items;nextPage=data.next_page;}
      render();let errors=0;
      for(let i=0;i<rows.length;i++){
        if(gen!==generation||paused||document.hidden)break;
        say('Reading '+config.repository+' · PR #'+rows[i].number+' · '+(i+1)+' of '+rows.length);
        try{const data=await request('refresh',{revision:config.revision,number:rows[i].number});if(gen!==generation)return;const r=data.record;if(r.number!==rows[i].number)throw Error('The PR response did not match this card.');records.set(r.number,r);}
        catch(error){if(gen!==generation)return;if(error.clear)records.delete(rows[i].number);else if(records.has(rows[i].number))records.get(rows[i].number).stale=true;errors++;say(error.message,true);if([401,403,419,429].includes(error.status))break;}
        render();
      }
      if(gen!==generation)return;
      $('[data-pr-updated]').textContent='Last page sync '+new Date().toLocaleTimeString();
      say(errors?'Some current checks could not be verified. Affected cards need refresh.':'Current heads checked. Updates refresh every 90 seconds while this view is visible.',errors>0);
    }catch(error){if(gen===generation&&error.name!=='AbortError')say(error.message,true);}
    finally{if(gen===generation){busy=false;$('[data-pr-refresh]').disabled=false;schedule();}}
  }
  settings.addEventListener('input',()=>{dirty=true;});
  settings.addEventListener('submit',async event=>{
    event.preventDefault();stop();mutating=true;const submit=settings.querySelector('[type=submit]');submit.disabled=true;
    try{
      const raw=settings.elements.watched.value.trim();if(raw&&!/^\d+(?:\s*,\s*\d+)*$/.test(raw))throw Error('Separate PR numbers with commas.');
      const watched=raw?raw.split(',').map(s=>Number(s.trim())):[];
      const data=await request('save',{revision:config?.revision||'',repository:settings.elements.repository.value.trim(),token:settings.elements.token.value.trim(),watched});
      applyConfig(data.config,true);records.clear();rows=[];page=1;render();say('GitHub connection saved. Reading pull requests…');
    }catch(error){say(error.message,true);}finally{mutating=false;submit.disabled=false;void cycle();}
  });
  $('[data-pr-disconnect]').addEventListener('click',async()=>{stop();mutating=true;try{const data=await request('disconnect',{revision:config.revision});applyConfig(data.config,true);records.clear();rows=[];render();say('GitHub disconnected. Saved PR observations were removed.');}catch(error){say(error.message,true);}finally{mutating=false;}});
  $('[data-pr-refresh]').addEventListener('click',()=>void cycle());
  $('[data-pr-pause]').addEventListener('click',()=>{paused=!paused;$('[data-pr-pause]').textContent=paused?'Resume updates':'Pause updates';if(paused){stop();say('Updates paused. Observation times remain visible.');}else void cycle();});
  for(const selector of ['[data-pr-scope]','[data-pr-mine]'])$(selector).addEventListener('change',()=>{stop();page=1;nextPage=null;rows=[];render();setTimeout(()=>void cycle(),0);});
  $('[data-pr-prev]').addEventListener('click',()=>{if(page>1){page--;void cycle();}});$('[data-pr-next]').addEventListener('click',()=>{if(nextPage){page=nextPage;void cycle();}});
  $('[data-pr-close-draft]').addEventListener('click',()=>{$('[data-pr-investigation]').hidden=true;});
  $('[data-pr-native-form]').addEventListener('submit',()=>{const button=$('[data-pr-submit]');button.disabled=true;button.textContent='Submitting to the existing revision queue…';});
  document.addEventListener('visibilitychange',()=>{if(document.hidden)stop();else void cycle();});
  window.addEventListener('online',()=>void cycle());window.addEventListener('pagehide',()=>{disposed=true;stop();});
  void hydrate().then(()=>{say(config.configured?'Reading current GitHub progress…':'Connect GitHub to see live PR and workflow progress.');return cycle();}).catch(error=>say(error.message,true));
})();
