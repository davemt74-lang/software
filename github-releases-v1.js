(() => {
  'use strict';
  const workspace=window.VP3_GITHUB_WORKSPACE_V1,chat=window.VP3_CHAT_GITHUB_WATCHES_V1,cfg=workspace||chat;
  if(!cfg)return;
  const owner=String(workspace?cfg.owner_key:cfg.ownerKey),csrf=String(cfg.csrf||''),binding=String(chat?.workingAttentionBinding||'');
  let endpoint;try{endpoint=new URL(workspace?cfg.releases_endpoint:cfg.releasesEndpoint,location.href);if(endpoint.origin!==location.origin||!endpoint.pathname.endsWith('/api/github-releases-v1.php')||endpoint.search||endpoint.hash||endpoint.username||endpoint.password)return;}catch{return;}
  const states=new Map();let generation=0;
  const node=(tag,value,cls='')=>{const e=document.createElement(tag);if(value!==undefined)e.textContent=String(value);if(cls)e.className=cls;return e;};
  const date=value=>value>0?new Date(value*1000).toLocaleString():'Not recorded';
  const stateLabel={reviewed:'Merged source reviewed',prepared:'Package verified — awaiting approval',approved:'Package approved for download',interrupted:'Interrupted — recover saved package',needs_attention:'Needs a new review or recovery',access_changed:'Access changed',expired:'Retention ended',cancelled:'Cancelled',queued:'Review receipt saved',reviewing:'Reviewing merged source',preparing:'Verifying package'};
  const installLabel={not_observed:'Installation not observed',owner_reported:'Installation reported by you — source and database unverified',source_unverified:'Installed source could not be verified',version_mismatch:'Installed files differ from this package',upgrade_unverified:'Installed source matches; Database Upgrade is unverified',source_and_upgrade_observed:'Installed files and completed Database Upgrade observed'};
  function source(host){return {agent_id:Number(host.dataset.agentId),conversation_id:Number(host.dataset.conversationId),group_id:host.dataset.githubReleaseGroup};}
  function current(state){
    if(states.get(state.host)!==state||!state.host.isConnected||document.hidden)return false;
    if(workspace)return window.VP3_GITHUB_WORKSPACE_V1?.owner_key===owner&&window.VP3_GITHUB_WORKSPACE_V1?.csrf===csrf&&document.querySelector('[data-github-workspace]')?.dataset.githubActiveTab==='overview';
    const runtime=window.STONEFELLOW_CHAT_CONTINUITY_V87||window.STONEFELLOW_CHAT_CONTINUITY,live=window.STONEFELLOW_CHAT;
    return String(live?.userId)===owner&&Number(live?.agentId)===state.scope.agent_id&&live?.csrf===csrf&&live?.workingAttentionBinding===binding&&Number(runtime?.conversationId?.())===state.scope.conversation_id&&!window.VP3ParticipantContinuity?.selectedContext?.();
  }
  function clear(){generation++;for(const state of states.values()){state.request?.abort();state.panel?.remove();const open=state.host.querySelector('[data-github-release-open]');if(open){open.textContent='Release packages';open.setAttribute('aria-expanded','false');}}states.clear();}
  function button(state,action,label,row=null,fields={}){const b=node('button',label,'button');b.type='button';b.dataset.githubReleaseAction=action;b.disabled=state.busy;b.addEventListener('click',()=>void request(state,action,row,fields));return b;}
  function link(label,address){try{const u=new URL(address,location.href);if(u.origin!==location.origin||u.username||u.password)return node('span',label);const a=node('a',label);a.href=u.href;return a;}catch{return node('span',label);}}
  function render(state){
    if(!current(state))return;state.panel?.remove();const panel=node('section',undefined,'github-release-panel');state.panel=panel;panel.dataset.githubReleasePanel='';panel.setAttribute('aria-label','Private release packages');
    const status=node('p',state.message||'Read the saved release history, then review a merged revision.');status.dataset.githubReleaseStatus='';status.setAttribute('role','status');status.setAttribute('aria-live','polite');
    panel.append(node('h4','Private releases & deployment review'),status);
    const controls=node('div',undefined,'github-dashboard-links');controls.append(button(state,'read','Read saved history'));
    const review=button(state,'review','Review merged release');review.disabled=state.busy||!state.value?.context_revision;controls.append(review);panel.append(controls);
    panel.append(node('p','Review checks merged PR inclusion, current Actions evidence and the official artifact. Package download approval and deployment handoff approval are separate.','github-ci-note'));
    for(const row of state.value?.releases||[]){
      const article=node('article',undefined,'github-release-receipt');article.dataset.githubReleaseId=row.id;article.append(node('h5',stateLabel[row.state]||'Saved release'),node('p','Saved '+date(row.created_epoch)+' · Retained until '+date(row.expires_epoch)));
      if(row.proof){const p=row.proof;article.append(node('p',p.repository+' · '+p.product+' · '+p.artifact_kind));const facts=node('dl',undefined,'github-dashboard-source');for(const [label,value] of [['Merged source',p.commit],['Official ZIP SHA-256',p.package_sha256],['Producer','Run '+p.producer.id+' · attempt '+p.producer.attempt],['Evidence checked',date(p.observed_epoch)]])facts.append(node('dt',label),node('dd',value));article.append(facts);
        const prs=node('ul');for(const pr of p.prs)prs.append(node('li','#'+pr.number+' · '+pr.title+' · merged '+pr.merge_commit));article.append(prs);
        article.append(node('p',p.runs.length+' successful workflow runs · '+p.checks.length+' successful checks. This snapshot does not certify branch rules or authorize a merge.'));
        article.append(node('p',p.requires_database_upgrade?'Run the normal Database Upgrade after extraction.':'No Database Upgrade is declared by this source policy.'));if(!p.database_rollback_verified)article.append(node('p','Database rollback is unverified. Review backups and the native migration plan before rollback.'));
        for(const path of p.upgrade_notes||[])article.append(node('p','Included instructions: '+path));
      }
      if(!row.source_current)article.append(node('p','The selected watches or permissions changed. This is historical evidence; start a new review.'));
      if(row.package){article.append(node('p',row.package.complete_source_verified?'Every eligible Cloud source file matches the exact Git tree.':'Native HomeServer package structure observed; use the native updater for signature and installation qualification.'));
        article.append(node('p',installLabel[row.package.installation?.state]||'Installation unverified'),node('p','Runtime health has not been certified by this source observation.'));
        const observation=row.package.installation;if(observation?.mismatches?.length)article.append(node('p','Different or missing: '+observation.mismatches.join(', ')));
      }
      if(row.proposal){const p=row.proposal;article.append(node('p',(p.kind==='rollback'?'Rollback':'Deployment')+' handoff: '+(p.state==='handoff_approved'?'approved for native review':'awaiting separate approval')+'. No deployment has been executed.'));
        if(p.state==='proposed'&&row.source_current)article.append(button(state,'approve_proposal','Approve exact handoff',row,{kind:p.kind,review_revision:p.review_revision}));
        if(p.state==='handoff_approved')article.append(link(p.product==='cloud'?'Open Cloud Hosting':'Open HomeServer settings',p.product==='cloud'?'/hosting.php':'/settings-homeserver.php'));
      }
      const actions=node('div',undefined,'github-dashboard-links');
      if(row.source_current&&['reviewed','interrupted','needs_attention'].includes(row.state)&&row.proof)actions.append(button(state,'prepare','Prepare / recover full package',row));
      if(row.state==='prepared'&&row.review_revision)actions.append(button(state,'approve','Approve exact package download',row,{review_revision:row.review_revision}));
      if(row.download_url)actions.append(link('Download approved full ZIP',row.download_url));
      if(row.state==='approved'&&row.source_current){if(row.package?.product==='cloud'){const linked=node('button','Coordinate HomeServer upgrade','button');linked.type='button';linked.dataset.githubLinkedOpen='';linked.setAttribute('aria-expanded','false');actions.append(linked);}actions.append(button(state,'propose','Propose deployment',row,{kind:'deploy'}),button(state,'propose','Review rollback',row,{kind:'rollback'}),button(state,'report_installed','I uploaded and extracted this package',row));if(cfg.can_verify_installation===true)actions.append(button(state,'verify_installation','Verify this installation',row));}
      if(!['expired','cancelled'].includes(row.state)&&row.source_current)actions.append(button(state,'cancel','Cancel retained release',row));article.append(actions);panel.append(article);
    }
    state.host.append(panel);state.host.querySelector('[data-github-release-open]').textContent='Hide release packages';state.host.querySelector('[data-github-release-open]').setAttribute('aria-expanded','true');
  }
  async function request(state,action,row=null,fields={}){
    if(state.busy||!current(state))return;state.busy=true;state.message=action==='read'?'Reading saved history…':'Checking the exact release receipt…';render(state);const gen=generation,abort=new AbortController();state.request=abort;const timeout=setTimeout(()=>abort.abort(),115000);
    try{
      const body={action,owner_key:owner,csrf_token:csrf,...state.scope,...fields};if(row){body.release_id=row.id;body.revision=row.revision;}
      if(action==='review'){state.requestId ||= crypto.randomUUID().replaceAll('-','');body.request_id=state.requestId;body.context_revision=state.value.context_revision;}
      const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/json'},body:JSON.stringify(body),signal:abort.signal}),data=await response.json();
      if(gen!==generation||!current(state))return;
      if(!response.ok||!data.ok||data.owner_key!==owner||data.agent_id!==state.scope.agent_id||data.conversation_id!==state.scope.conversation_id||data.group_id!==state.scope.group_id){state.value=null;throw Error(data.error||'Your private release access changed.');}
      if(action==='read')state.value=data.result;
      else{const rows=state.value?.releases||[];state.value={...state.value,releases:[data.result,...rows.filter(v=>v.id!==data.result.id)].slice(0,20)};if(action==='review')state.requestId=null;}
      state.message=action==='read'?(state.value.available?'Saved release history loaded.':'Run Database Upgrade to save release history.'):'Saved. Review the exact source and package below.';
    }catch(error){if(gen===generation&&current(state)){state.value=null;state.message=error.name==='AbortError'?'Delivery was interrupted. Read saved history to recover the bounded operation before retrying.':error.message;}}
    finally{clearTimeout(timeout);if(gen===generation&&current(state)){state.busy=false;render(state);const status=state.panel.querySelector('[data-github-release-status]');status.tabIndex=-1;status.focus({preventScroll:true});}}
  }
  document.addEventListener('click',event=>{const b=event.target.closest('[data-github-release-open]'),host=b?.closest('[data-github-release-group]');if(!host)return;const saved=states.get(host);if(saved){saved.request?.abort();saved.panel?.remove();states.delete(host);b.textContent='Release packages';b.setAttribute('aria-expanded','false');return;}
    const scope=source(host);if(!Number.isSafeInteger(scope.agent_id)||scope.agent_id<1||!Number.isSafeInteger(scope.conversation_id)||scope.conversation_id<1||!/^[a-f0-9]{32}$/.test(scope.group_id))return;
    const state={host,scope,value:null,busy:false,message:''};states.set(host,state);void request(state,'read');});
  const observer=new MutationObserver(()=>{for(const [host,state] of states){if(!current(state)){state.request?.abort();state.panel?.remove();states.delete(host);}}});observer.observe(document.body,{childList:true,subtree:true,attributes:true,attributeFilter:['data-chat-conversation-id','data-view','data-github-active-tab']});
  window.addEventListener('vp3:github-access-changed',clear);window.addEventListener('pagehide',clear);document.addEventListener('visibilitychange',()=>{if(document.hidden)clear();});document.querySelector('[data-github-workspace]')?.addEventListener('vp3:github-dashboard-cleared',clear);
})();
