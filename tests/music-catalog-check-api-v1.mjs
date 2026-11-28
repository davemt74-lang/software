import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';
import {startMusicCatalogCheckFixture} from './music-catalog-check-fixture-v1.mjs';

// Actual private Chat, NDJSON, catalog-check and Top of Mind HTTP. Host login
// and model transport are adapters; catalog scans/current readers remain real.
const f=await startMusicCatalogCheckFixture();
let checks=0;
const equal=(a,b,label)=>{assert.deepEqual(a,b,label);checks++;};
const ok=(value,label)=>{assert.ok(value,label);checks++;};
const scans=()=>f.scanCalls().length;
const marker=data=>data?.music_catalog_check_v1;
const query='Check catalog metadata for workspace 330';
const issueCheck=(requestId=randomUUID(),extra={})=>f.check('check',{request_id:requestId,workspace_id:330,filters:{},...extra});
const read=(value,extra={})=>f.check('read',{reference:value.reference,result_hash:value.result_hash,...extra});
const mind=(cid=14)=>f.json('/api/agent-top-of-mind-v1.php?agent_id=7&conversation_id='+cid,undefined,{'X-VP3-Working-Attention':f.workingAttentionBinding});
async function accepted(promise,status=200){
  const r=await promise;equal(r.response.status,status,r.raw);equal(r.data.ok,status===200,r.raw);
  ok(/no-store/.test(r.response.headers.get('cache-control')||''),'Private check responses are not cacheable.');return r.data;
}
async function voice(input){
  const r=await f.request('/api/chat-stream-v121.php?agent=7',input);
  const events=r.raw.trim().split('\n').filter(Boolean).map(line=>JSON.parse(line));
  return {...r,events,done:events.find(event=>event.type==='done')?.data};
}
const voiceInput=(key=randomUUID(),extra={})=>({message:query,conversation_id:14,agent_context:{user_agent_id:7},csrf_token:'fixture',idempotency_key:'catalog-check-'+key,...extra});
function safe(value,label){
  const text=JSON.stringify(value);
  for(const secret of [...f.catalogSeed.private_sentinels,'review_token','review_generation','rights_notes','contact_email'])
    ok(!text.includes(secret),label+' excludes '+secret+'.');
}
function verify(value){
  equal([value.protocol,value.owner_user_id,value.agent_id,value.conversation_id],['vp3_music_catalog_check_v1',1,7,14]);
  equal(value.reference.kind,'check');ok(/^[a-f0-9]{32}$/.test(value.reference.id),'Stored check has an opaque identity.');
  ok(/^[a-f0-9]{64}$/.test(value.result_hash),'Stored check has an exact result hash.');equal(value.workspace.id,330);
  ok(Number.isFinite(Date.parse(value.checked_at))&&Number.isFinite(Date.parse(value.revalidated_at)),'Original check and current revalidation times are explicit.');
  ok(value.items.length<=25,'Chat retains at most twenty-five exact catalog references.');
  ok(value.actions.open_review.url.includes('workspace=330'),'Open review preserves exact workspace.');
  equal(value.actions.refresh.action,'check');equal(value.actions.refresh.workspace_id,330);safe(value,'Current check');
}
try{
  for(const extra of [{agent_id:'7'},{conversation_id:0},{workspace_id:'330'},{request_id:'bad'},
    {protocol:'unsupported'},{owner_user_id:2},{preview_id:'a'.repeat(32)},{change:{operation:'replace_party'}},{apply:true},{filters:{limit:25}}])
    await accepted(issueCheck(randomUUID(),extra),422);
  await accepted(issueCheck(randomUUID(),{csrf_token:'wrong'}),419);
  await accepted(f.check('preview'),422);await accepted(f.check('apply'),422);await accepted(f.check('review'),422);
  const method=await f.request('/api/music-catalog-check-v1.php');equal(method.response.status,405,'A check is not started by ambient GET.');
  const wrongType=await fetch(f.base+'/api/music-catalog-check-v1.php',{method:'POST',headers:{Cookie:f.cookie,'Content-Type':'text/plain'},body:'{}'});
  equal(wrongType.status,415,'Check endpoint requires JSON.');

  // These are actual model responses delivered through both Chat transports.
  // Current workspace access is necessary but cannot replace the named request.
  await f.control("INSERT INTO artist_workspaces_v181(id,artist_user_id,workspace_name) VALUES(340,1,'Other authorized catalog'),(341,1,'Shared catalog name'),(342,1,'Shared catalog name')");
  const catalogPlan=selector=>({operation:'music_catalog_review',ids:['music.catalog.review'],filters:{},...selector});
  for(const mode of ['typed','voice']){
    const turn=(text,key=randomUUID())=>mode==='typed'?f.chat(text,{music_catalog_check_request_id:key}):voice(voiceInput(key,{message:text}));
    const result=response=>mode==='typed'?response.data:response.done;
    const reject=async(text,plan,clarify=true)=>{
      await f.catalogPlan(text,plan);
      const before=await f.catalogCounts(),beforeScan=scans(),beforeCatalog=await f.canonicalCatalog();
      const response=await turn(text),data=result(response);equal(response.response.status,200,response.raw);
      ok(!marker(data),mode+' mismatched or ungrounded model workspace cannot become a saved check.');
      if(clarify)equal(data.tool_receipt?.status,'clarification_required',mode+' ambiguous workspace requires an explicit choice.');
      equal(scans(),beforeScan,mode+' rejected workspace performs no catalog scan.');
      const after=await f.catalogCounts();
      equal(after.music_catalog_review_results_v1,before.music_catalog_review_results_v1,mode+' rejected workspace creates no catalog-check evidence.');
      equal(after.agent_workflow_runs,before.agent_workflow_runs,mode+' rejected workspace starts no workflow.');
      equal(await f.canonicalCatalog(),beforeCatalog,mode+' rejected workspace changes no catalog, metadata, asset or receipt.');
    };
    await reject('Check catalog metadata for workspace 330 '+mode+' mismatch',catalogPlan({workspace_id:340}));
    await reject('Check catalog metadata for workspace 330 and workspace 340 '+mode+' ambiguous',catalogPlan({workspace_id:330}));
    await reject('Check catalog metadata for workspaces 330 and 340 '+mode+' ambiguous list',catalogPlan({workspace_id:330}));
    await reject('Check catalog metadata for workspace 330.5 '+mode+' invalid numeric identity',catalogPlan({workspace_id:330}));
    await reject('Check catalog metadata '+mode+' without a selected workspace',catalogPlan({workspace_id:340}));
    await reject('Check catalog metadata '+mode+' in my selected workspace',catalogPlan({workspace:'Other authorized catalog'}),false);
    await reject('Check catalog metadata for Shared catalog name '+mode+' duplicate names',catalogPlan({workspace:'Shared catalog name'}));

    const literal='Check catalog metadata for Performance Studio '+mode+' literal name',literalKey=randomUUID();
    await f.catalogPlan(literal,catalogPlan({workspace:'performance studio'}));
    const literalScan=scans(),literalBefore=await f.canonicalCatalog(),literalResponse=await turn(literal,literalKey),literalDone=result(literalResponse);
    equal(literalResponse.response.status,200,literalResponse.raw);ok(marker(literalDone),mode+' a literal unique workspace name is usable.');
    const literalCheck=(await accepted(read(marker(literalDone)))).check;equal(literalCheck.workspace.id,330);
    equal(scans(),literalScan+1,mode+' the literal name scans exactly its authorized catalog.');
    equal(await f.canonicalCatalog(),literalBefore,mode+' a valid check remains read-only.');
    await f.catalogPlan(literal,catalogPlan({workspace_id:340}));
    const replayCounts=await f.catalogCounts(),literalRetry=result(await turn(literal,literalKey));
    equal(marker(literalRetry),marker(literalDone));equal(literalRetry.assistant_message_id,literalDone.assistant_message_id);
    equal(await f.catalogCounts(),replayCounts,mode+' exact replay precedes changed model output, classification and persistence.');
    equal(scans(),literalScan+1,mode+' exact replay never rescans another workspace.');

    await f.control("INSERT INTO user_agent_data_rules(agent_id,resource_type,resource_id,access_mode) VALUES(7,'music_catalog','342','deny')");
    const permitted='Check catalog metadata for Shared catalog name '+mode+' current authority';
    await f.catalogPlan(permitted,catalogPlan({workspace:'Shared catalog name'}));
    const permittedScan=scans(),permittedResponse=await turn(permitted),permittedDone=result(permittedResponse);
    equal(permittedResponse.response.status,200,permittedResponse.raw);ok(marker(permittedDone),mode+' name resolution excludes a currently denied same-name workspace.');
    equal((await accepted(read(marker(permittedDone)))).check.workspace.id,341);equal(scans(),permittedScan+1);
    await f.control("DELETE FROM user_agent_data_rules WHERE agent_id=7 AND resource_type='music_catalog' AND resource_id='342'");
  }

  const canonicalBefore=await f.canonicalCatalog(),key=randomUUID(),beforeScan=scans();
  const created=await accepted(issueCheck(key)),first=created.check;verify(first);equal(created.replayed,false);
  equal(scans(),beforeScan+1,'An explicit catalog check performs one bounded native scan.');
  equal(await f.canonicalCatalog(),canonicalBefore,'A Chat check creates no catalog, work, party, asset or revision changes.');
  const destination=await f.request(first.actions.open_review.url);
  equal(destination.response.status,200,'The exact catalog action opens the real native review page.');
  ok(destination.raw.includes('data-catalog-review')&&destination.raw.includes('data-workspace="330"'),'The destination is the current authorized workspace controller.');
  const native=await f.json('/api/music-catalog-review-v1.php',{protocol:'vp3_music_catalog_review_v1',csrf_token:'fixture',workspace_id:330,action:'list',filters:first.filters});
  equal(native.response.status,200,native.raw);equal(native.data.ok,true,native.raw);
  equal(native.data.filters,first.filters,'The actual destination list accepts the exact retained check filters.');
  const counts=await f.catalogCounts(),readScan=scans();
  const reopened=(await accepted(read(first))).check;equal(reopened.reference,first.reference);equal(reopened.result_hash,first.result_hash);
  equal(reopened.checked_at,first.checked_at);equal(reopened.items,first.items);equal(reopened.coverage,first.coverage);
  equal(await f.catalogCounts(),counts);equal(scans(),readScan,'Reopening uses retained references without a new catalog scan.');
  const sibling=(await accepted(read(first,{conversation_id:15}))).check;equal([sibling.conversation_id,sibling.origin.conversation_id],[15,14]);
  await accepted(read(first,{result_hash:'0'.repeat(64)}),409);
  await accepted(read(first,{conversation_id:12}),403);
  await accepted(f.check('read',{reference:first.reference,result_hash:first.result_hash,agent_id:9,conversation_id:13},{'X-Fixture-User':'2'}),404);
  const retried=await accepted(issueCheck(key));equal(retried.replayed,true);equal(retried.check.reference,first.reference);
  equal(scans(),readScan);equal(await f.catalogCounts(),counts);
  await accepted(issueCheck(key,{workspace_id:331}),409);

  const changedId=f.catalogSeed.shared_catalog_ids[0];
  ok(first.items.some(item=>item.catalog_track_id===changedId),'Fixture check contains the selected shared catalog identity.');
  const edit=(await f.catalogHelper('edit_input',{catalog_track_id:changedId})).data.input;
  const edited=await f.json('/api/music-song-metadata-v1.php',{csrf_token:'fixture',workspace_id:330,action:'save',...edit,title:'Changed after the retained check'});
  equal(edited.response.status,200,edited.raw);equal(edited.data.ok,true,edited.raw);
  const afterEdit=await f.canonicalCatalog(),stale=(await accepted(read(first))).check;
  equal(stale.reference,first.reference);equal(stale.result_hash,first.result_hash);equal(stale.checked_at,first.checked_at);
  ok(stale.stale&&stale.stale_count>=1,'Changed revisions are explicitly stale rather than silently refreshed.');
  const changed=stale.items.find(item=>item.catalog_track_id===changedId);ok(changed,'A stale retained reference preserves its catalog identity.');
  ok(!changed.findings?.length&&!changed.actions?.length,'A stale row cannot keep actionable old findings.');
  ok(!JSON.stringify(changed).includes('Changed after the retained check'),'Read does not substitute a newly scanned title for the reviewed row.');
  equal(scans(),readScan,'Stale-row revalidation is bounded to retained references.');equal(await f.canonicalCatalog(),afterEdit);
  const fresh=(await accepted(issueCheck())).check;ok(fresh.reference.id!==first.reference.id,'Explicit Refresh creates a new check.');
  ok(fresh.items.some(item=>item.catalog_track_id===changedId&&item.title==='Changed after the retained check'),'Explicit Refresh reads the current canonical row.');
  equal(scans(),readScan+1);

  const typedKey=randomUUID(),typed=await f.chat(query,{music_catalog_check_request_id:typedKey});
  equal(typed.response.status,200,typed.raw);ok(marker(typed.data),typed.raw);safe(typed.data,'Typed catalog check');
  const typedRead=(await accepted(read(marker(typed.data)))).check;equal(typedRead.origin.message_id,typed.data.assistant_message_id);
  const typedCounts=await f.catalogCounts(),typedScan=scans(),typedRetry=await f.chat(query,{music_catalog_check_request_id:typedKey});
  equal(typedRetry.response.status,200,typedRetry.raw);equal(marker(typedRetry.data),marker(typed.data));
  equal(typedRetry.data.assistant_message_id,typed.data.assistant_message_id);equal(await f.catalogCounts(),typedCounts);equal(scans(),typedScan);
  for(const input of [{message:query+' now'},{conversation_id:0}]){
    const denied=await f.chat(input.message||query,{music_catalog_check_request_id:typedKey,...input});
    ok(!denied.data.ok&&!marker(denied.data),'Changed typed query or original requested Chat cannot replay an existing check.');
  }
  equal(await f.catalogCounts(),typedCounts);equal(scans(),typedScan);
  const history=await f.json('/api/chat-v236.php?agent=7',{action:'load',conversation_id:14,csrf_token:'fixture'});
  equal(history.response.status,200,history.raw);
  const retained=history.data.messages.find(row=>Number(row.id)===typed.data.assistant_message_id);ok(retained,'Actual Chat history retains the original assistant identity.');
  equal(JSON.parse(retained.context_json).music_catalog_check_v1.reference,marker(typed.data).reference);safe(retained,'History check');equal(scans(),typedScan);
  const recent=await mind();equal(recent.response.status,200,recent.raw);
  equal(recent.data.state.music_catalog_check_v1.reference,marker(typed.data).reference);safe(recent.data.state.music_catalog_check_v1,'Recent catalog check');
  equal(scans(),typedScan,'Top of Mind reprojects retained references without a scan or acknowledgment.');equal(await f.canonicalCatalog(),afterEdit);

  const initialKey=randomUUID(),initial=await f.chat(query,{conversation_id:0,music_catalog_check_request_id:initialKey});
  equal(initial.response.status,200,initial.raw);ok(marker(initial.data),initial.raw);ok(initial.data.conversation_id>0);
  const initialCounts=await f.catalogCounts(),initialScan=scans(),initialRetry=await f.chat(query,{conversation_id:0,music_catalog_check_request_id:initialKey});
  equal(initialRetry.response.status,200,initialRetry.raw);equal(initialRetry.data.conversation_id,initial.data.conversation_id);
  equal(initialRetry.data.assistant_message_id,initial.data.assistant_message_id);equal(await f.catalogCounts(),initialCounts);equal(scans(),initialScan);
  const rebound=await f.chat(query,{conversation_id:initial.data.conversation_id,music_catalog_check_request_id:initialKey});
  ok(!rebound.data.ok&&!marker(rebound.data),'Original CID0 remains literal on exact check retry.');equal(await f.catalogCounts(),initialCounts);

  const spokenInput=voiceInput(randomUUID(),{conversation_id:0}),spoken=await voice(spokenInput);
  equal(spoken.response.status,200,spoken.raw);ok(marker(spoken.done),spoken.raw);safe(spoken.done,'NDJSON check');
  const spokenCounts=await f.catalogCounts(),spokenScan=scans(),spokenRetry=await voice(spokenInput);
  equal(spokenRetry.response.status,200,spokenRetry.raw);equal(marker(spokenRetry.done),marker(spoken.done));
  equal(spokenRetry.done.assistant_message_id,spoken.done.assistant_message_id);equal(await f.catalogCounts(),spokenCounts);equal(scans(),spokenScan);
  const spokenRebound=await voice({...spokenInput,conversation_id:spoken.done.conversation_id});
  ok(!spokenRebound.done||!marker(spokenRebound.done),'Voice retry cannot replace original CID0 with the assigned positive Chat.');

  for(const mode of ['typed','voice']){
    const classifiedQuery='I need a catalog review for workspace 330',key=randomUUID();
    const input=mode==='typed'?{conversation_id:0,music_catalog_check_request_id:key}:voiceInput(key,{message:classifiedQuery,conversation_id:0});
    const attempt=()=>mode==='typed'?f.chat(classifiedQuery,input):voice(input),result=response=>mode==='typed'?response.data:response.done;
    const before=scans(),created=await attempt(),done=result(created);equal(created.response.status,200,created.raw);ok(marker(done),created.raw);
    ok(done.conversation_id>0&&done.user_message_id>0&&done.assistant_message_id>0,mode+' generic model-classified check has canonical saved turn identities.');
    const counts=await f.catalogCounts(),again=await attempt();equal(result(again).conversation_id,done.conversation_id);
    equal(result(again).user_message_id,done.user_message_id);equal(result(again).assistant_message_id,done.assistant_message_id);
    equal(marker(result(again)),marker(done));equal(await f.catalogCounts(),counts);equal(scans(),before+1,mode+' model-classified CID0 retry has no new scan, Chat, message or classification.');
    if(mode==='voice')for(const response of [created,again]){
      const start=response.events.find(event=>event.type==='start');
      equal([start?.conversation_id,start?.user_message_id,start?.assistant_message_id],[done.conversation_id,done.user_message_id,done.assistant_message_id],
        'Generic voice start and done events use the same canonical original Chat and bound message IDs.');
    }
  }

  for(const mode of ['typed','voice'])for(const fault of ['assistant_fault','bind_fault']){
    const crashKey=randomUUID(),input=mode==='typed'?{conversation_id:0,music_catalog_check_request_id:crashKey}:voiceInput(crashKey,{conversation_id:0});
    const attempt=()=>mode==='typed'?f.chat(query,input):voice(input),result=response=>mode==='typed'?response.data:response.done;
    const snapshot=()=>f.catalogHelper('snapshot',mode==='typed'?{request_id:crashKey}:{voice_key:input.idempotency_key});
    await f.catalogHelper(fault,{enabled:true});
    const beforeCrash=await f.catalogCounts(),beforeCrashScan=scans(),interrupted=await attempt();
    ok(!result(interrupted)?.ok||!marker(result(interrupted)),mode+' '+fault+': an interrupted bind is not a completed check.');
    const afterCrash=await f.catalogCounts(),committed=(await snapshot()).data.row;
    ok(committed,mode+' '+fault+': a real immutable check was committed before assistant persistence.');
    equal(committed.assistant_message_id,null,mode+' '+fault+': failed binding remains explicitly unbound.');
    equal(Number(committed.requested_conversation_id),0,mode+' '+fault+': original requested CID0 is preserved.');
    equal((await f.rows('SELECT role,message FROM chat_messages WHERE id=?',[committed.user_message_id]))[0],{role:'user',message:query},
      mode+' '+fault+': the exact original user request remains bound to the check.');
    equal(afterCrash.chat_messages,beforeCrash.chat_messages+1,mode+' '+fault+': assistant INSERT rolls back with a failed binding UPDATE.');
    equal(afterCrash.music_catalog_review_results_v1,beforeCrash.music_catalog_review_results_v1+1);
    equal(scans(),beforeCrashScan+1,mode+' '+fault+': only the first attempt performs a catalog scan.');
    await f.catalogHelper(fault,{enabled:false});
    const recovered=await attempt(),done=result(recovered);equal(recovered.response.status,200,recovered.raw);ok(marker(done),recovered.raw);
    equal([done.conversation_id,done.user_message_id],[Number(committed.origin_conversation_id),Number(committed.user_message_id)],
      mode+' '+fault+': retry recovers the original positive Chat and saved user turn before creating anything new.');
    equal(marker(done).result_hash,committed.result_hash);equal(marker(done).reference.id,committed.id);
    const bound=(await snapshot()).data.row,immutable=row=>Object.fromEntries(Object.entries(row).filter(([field])=>field!=='assistant_message_id'));
    equal(immutable(bound),immutable(committed),mode+' '+fault+': recovery changes only the one-time assistant binding.');
    equal(Number(bound.assistant_message_id),done.assistant_message_id);
    const recoveredCounts=await f.catalogCounts();
    equal(recoveredCounts,{...afterCrash,chat_messages:afterCrash.chat_messages+1},mode+' '+fault+': recovery writes exactly one assistant and no model call, user, Chat or check.');
    equal(scans(),beforeCrashScan+1,mode+' '+fault+': recovery never rescans the catalog.');
    const again=await attempt();equal(result(again).assistant_message_id,done.assistant_message_id);equal(await f.catalogCounts(),recoveredCounts);equal(scans(),beforeCrashScan+1);
    await f.control('DELETE FROM chat_messages WHERE id=?',[done.assistant_message_id]);
    const deletedCounts=await f.catalogCounts(),deleted=await attempt();
    ok(!marker(result(deleted)),mode+' '+fault+': deleting the bound assistant invalidates exact replay.');
    await accepted(read(marker(done),{conversation_id:done.conversation_id}),404);
    equal(await f.catalogCounts(),deletedCounts,mode+' '+fault+': a deleted assistant cannot be silently recreated.');
    equal(scans(),beforeCrashScan+1,mode+' '+fault+': deleted-origin rejection never scans.');
  }

  // Force later real collectors to change the authority/source after an earlier
  // catalog projection. Only actual second-connection writes create these races.
  await f.control("INSERT INTO artist_workspaces_v181(id,artist_user_id,workspace_name) VALUES(331,1,'Second catalog workspace')");
  const earlier=await f.chat(query,{music_catalog_check_request_id:randomUUID()});ok(marker(earlier.data),earlier.raw);
  const later=await f.chat('Check catalog metadata for workspace 331',{music_catalog_check_request_id:randomUUID()});ok(marker(later.data),later.raw);
  const raceOriginal=(await f.rows('SELECT title FROM artist_catalog_tracks_v181 WHERE id=?',[changedId]))[0].title;
  for(const mode of ['history_authority','history_source']){
    await f.catalogHelper('authority_race',{mode});const before=scans();
    const page=await f.json('/api/chat-v236.php?agent=7',{action:'load',conversation_id:14,csrf_token:'fixture'});
    equal(page.response.status,200,page.raw);equal(Number((await f.rows('SELECT fired FROM fixture_catalog_check_race'))[0].fired),1,mode+' ran an independent writer during the later row.');
    const row=page.data.messages.find(item=>Number(item.id)===earlier.data.assistant_message_id);ok(row,'Completed history preserves the original assistant identity.');
    if(mode.endsWith('authority')){
      ok(!JSON.parse(row.context_json).music_catalog_check_v1,'Completed history removes an earlier marker after later authority revocation.');
      ok(!JSON.stringify(row).includes('Performance Studio'),'Completed history redacts the earlier private workspace.');
    }else{
      ok(JSON.parse(row.context_json).music_catalog_check_v1,'An authorized but changed retained check keeps its exact opaque identity.');
      ok(row.message.includes('changed or become unavailable'),'Completed history replaces the earlier summary with a current stale-source projection.');
    }
    ok(JSON.parse(page.data.messages.find(item=>Number(item.id)===later.data.assistant_message_id).context_json).music_catalog_check_v1,
      'The independently authorized later workspace stays usable.');
    equal(scans(),before,'Completed history guards only revalidate retained references.');
    await f.catalogHelper('authority_race',{mode:''});await f.control('UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330');
    await f.control('UPDATE artist_catalog_tracks_v181 SET title=? WHERE id=?',[raceOriginal,changedId]);
  }
  const latest=(await accepted(issueCheck())).check;
  for(const mode of ['tom_authority','tom_source']){
    await f.catalogHelper('authority_race',{mode});const before=scans(),page=await mind();
    equal(page.response.status,200,page.raw);equal(Number((await f.rows('SELECT fired FROM fixture_catalog_check_race'))[0].fired),1,mode+' ran an independent writer after catalog collection.');
    if(mode.endsWith('authority')){
      ok(!page.data.state.music_catalog_check_v1,'The completed Top of Mind response removes a catalog check revoked by a later collector.');
      ok(!JSON.stringify(page.data.state.music_catalog_check_v1).includes('Performance Studio'),'No private catalog workspace survives late revocation.');
    }else{
      const check=page.data.state.music_catalog_check_v1;equal(check.reference,latest.reference);ok(check.stale,'Late source changes are represented as stale in the final Top of Mind projection.');
      const row=check.items.find(item=>item.catalog_track_id===changedId);equal(row.state,'stale');equal(row.title,'Catalog item changed');equal(row.findings,[]);equal(row.actions,[]);
      ok(!JSON.stringify(row).includes(raceOriginal),'The final stale row contains neither old private title nor old findings.');
    }
    equal(scans(),before,'Top of Mind late-source guards never rescan the catalog.');
    await f.catalogHelper('authority_race',{mode:''});await f.control('UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330');
    await f.control('UPDATE artist_catalog_tracks_v181 SET title=? WHERE id=?',[raceOriginal,changedId]);
  }

  for(const mode of ['typed','voice']){
    const releaseKey=randomUUID(),input=mode==='typed'?{conversation_id:0,music_catalog_check_request_id:releaseKey}:voiceInput(releaseKey,{conversation_id:0});
    const attempt=()=>mode==='typed'?f.chat(query,input):voice(input),result=response=>mode==='typed'?response.data:response.done;
    await f.catalogHelper('authority_race',{mode:'release'});const before=scans(),blocked=await attempt();
    equal(Number((await f.rows('SELECT fired FROM fixture_catalog_check_race'))[0].fired),1,mode+' release had an independent authority write after binding.');
    ok(!marker(result(blocked)),mode+' cannot release a retained marker after final authority loss.');
    ok(!JSON.stringify(result(blocked)).includes('Performance Studio'),mode+' cannot release the private workspace summary.');
    const stored=(await f.catalogHelper('snapshot',mode==='typed'?{request_id:releaseKey}:{voice_key:input.idempotency_key})).data.row;
    ok(Number(stored.assistant_message_id)>0,mode+' real check and opaque assistant committed before the final revocation.');
    await f.catalogHelper('authority_race',{mode:''});await f.control('UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330');
    const counts=await f.catalogCounts(),retry=await attempt();ok(marker(result(retry)),retry.raw);equal(marker(result(retry)).reference.id,stored.id);
    equal(await f.catalogCounts(),counts,mode+' exact authorized retry adds no message/model/Chat/check.');equal(scans(),before+1);
  }

  const policyCounts=await f.catalogCounts(),policyScan=scans();
  await f.control("INSERT INTO user_agent_data_rules VALUES(7,'music_catalog','330','deny')");
  await accepted(read(first),403);await accepted(issueCheck(),403);
  const policyRetry=await f.chat(query,{music_catalog_check_request_id:typedKey});
  ok(!marker(policyRetry.data),'The catalog-specific Agent data policy applies to an exact old typed retry.');
  const policyMind=await mind();equal(policyMind.response.status,200,policyMind.raw);
  ok(!policyMind.data.state.music_catalog_check_v1,'The catalog-specific Agent data policy also removes Recent catalog check.');
  equal(await f.catalogCounts(),policyCounts,'A denied resource policy writes no replacement check, message, model call or Chat.');equal(scans(),policyScan,'Denied Agent catalog policy does not scan.');
  await f.control("DELETE FROM user_agent_data_rules WHERE agent_id=7 AND resource_type='music_catalog' AND resource_id='330'");
  const finalScan=scans();
  await f.control('UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=330');
  await accepted(read(first),403);
  const revokedHistory=await f.json('/api/chat-v236.php?agent=7',{action:'load',conversation_id:14,csrf_token:'fixture'});
  equal(revokedHistory.response.status,200,revokedHistory.raw);
  const revokedMessage=revokedHistory.data.messages.find(row=>Number(row.id)===typed.data.assistant_message_id);
  ok(!JSON.parse(revokedMessage.context_json).music_catalog_check_v1,'Authority loss removes actionable retained Chat references.');
  ok(!JSON.stringify(revokedMessage).includes('Performance Studio'),'History cannot expose the private workspace after revocation.');
  const revokedMind=await mind();equal(revokedMind.response.status,200,revokedMind.raw);
  ok(!revokedMind.data.state.music_catalog_check_v1,'Recent catalog check disappears after current authority loss.');equal(scans(),finalScan);
  console.log('MUSIC_CATALOG_CHECK_API_V1=PASS '+checks+' actual PHP/SQLite HTTP, typed/NDJSON and bounded Chat/Top of Mind checks; zero skips');
}catch(error){console.error(f.logs.split('\n').filter(line=>!/ Accepted$| Closing$/.test(line)).slice(-55).join('\n'));throw error;}
finally{f.close();}
