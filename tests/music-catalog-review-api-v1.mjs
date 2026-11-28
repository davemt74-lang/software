import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';
import {startMusicCatalogReviewFixture,catalogReviewProtocol,catalogReviewRoute} from './music-catalog-review-fixture-v1.mjs';

let checks=0;const evidence=[];
const equal=(actual,expected,label)=>{assert.deepEqual(actual,expected,label);checks++;evidence.push(label);};
const ok=(value,label)=>{assert.ok(value,label);checks++;evidence.push(label);};
const f=await startMusicCatalogReviewFixture({install:false});
const s=f.seed,ids=s.shared_catalog_ids;
const response=async(action,input={},status=200,options={})=>{
  const result=await f.review(action,input,options);
  equal(result.status,status,`${action} expected HTTP${status}: ${JSON.stringify(result.data)}`);
  equal(result.data.protocol,catalogReviewProtocol,action+' has a stable protocol envelope');
  return result.data;
};
const draft=(change=f.selectChange())=>({request_id:randomUUID(),...change});
const preview=async(change=f.selectChange())=>(await response('preview',draft(change))).plan;
const ref=plan=>({preview_id:plan.id,plan_hash:plan.plan_hash});
const count=table=>Number(f.readDb('SELECT COUNT(*) AS n FROM '+table)[0].n);
const unchanged=(before,label)=>equal(f.coreSnapshot(),before,label);
const safe=(value,label)=>{const text=JSON.stringify(value);for(const marker of [...s.private_sentinels,'Foreign secret','/uploads/artist-media/'])ok(!text.includes(marker),label+' excludes '+marker);};
try{
  const beforeUpgrade=f.snapshot();
  const upgrade=await response('list',{},503);equal(upgrade.upgrade_required,true,'Missing explicit upgrade is actionable');
  equal(f.snapshot(),beforeUpgrade,'An unupgraded reader performs no DDL or writes');f.install();

  const invalidBefore=f.coreSnapshot();
  await response('list',{},401,{user:0});await response('list',{},419,{token:'wrong-session'});
  for(const input of [{workspace_id:0},{workspace_id:'1'},{workspace_id:1.5},{owner_user_id:11},{protocol:'legacy'},
    {query:'x'.repeat(191)},{issue:'royalty'},{state:'private'},{after:-1}])await response('list',input,422);
  for(const user of [13,14])await response('list',{},403,{user});
  await response('list',{workspace_id:2},403);await response('list',{workspace_id:999},403);
  const method=await f.get(catalogReviewRoute);equal(method.status,405,'Review rejects ambient GET execution');
  const wrongType=await fetch(f.base+catalogReviewRoute,{method:'POST',headers:{Cookie:f.cookie,'Content-Type':'text/plain'},body:'{}'});
  equal(wrongType.status,415,'Review requires a JSON media type');
  const malformed=await fetch(f.base+catalogReviewRoute,{method:'POST',headers:{Cookie:f.cookie,'Content-Type':'application/json'},body:'{"broken"'});
  equal(malformed.status,422,'Malformed JSON fails before mutation');
  unchanged(invalidBefore,'Invalid protocol, session and authority requests leave catalog data unchanged');
  for(const query of ['review=1','review=1&workspace=bogus','review=1&workspace[]=1','review=1&workspace=1&workspace=2',
    'workspace=bogus&edit='+s.incomplete_catalog_id+'&review_return=1','workspace[]=1&edit='+s.incomplete_catalog_id+'&review_field=writers']){
    const native=await f.get('/music-library.php?'+query);equal(native.status,422,'Review navigation rejects an ambiguous or missing explicit workspace: '+query);
  }

  const beforeReads=f.coreSnapshot();
  const listResult=await f.review('list');equal(listResult.status,200,'Actual review list opens');
  ok(listResult.headers.get('cache-control').includes('no-store'),'Private review responses cannot be cached');
  equal(listResult.headers.get('x-content-type-options'),'nosniff','Review response has nosniff protection');
  const list=listResult.data;
  equal(list.owner_user_id,11,'Authenticated owner is bound server-side');equal(list.workspace.id,1,'List returns the exact workspace');
  ok(list.items.length<=25&&list.pagination.scanned<=400,'List and scan sizes are bounded');safe(list,'Catalog projection');
  const rows=new Map(list.items.map(row=>[row.catalog_track_id,row]));
  const incomplete=rows.get(s.incomplete_catalog_id),unassigned=rows.get(s.unassigned_catalog_id),unreadable=rows.get(s.unreadable_catalog_id);
  ok(incomplete.findings.some(x=>x.field==='writers'),'Missing writer detail is a typed finding');
  ok(incomplete.findings.some(x=>x.field==='isrc'&&/unknown/i.test(x.label+' '+x.detail)),'Unknown ISRC is stated honestly');
  ok(unassigned.findings.some(x=>x.field==='isrc'&&/unassigned|not assigned/i.test(x.label+' '+x.detail)),'Explicitly unassigned ISRC is distinct from unknown');
  const absentAudio=incomplete.findings.find(x=>x.field==='audio'),missingAudio=unreadable.findings.find(x=>x.field==='audio');
  ok(absentAudio&&missingAudio&&absentAudio.code!==missingAudio.code,'Unassigned audio and an unavailable assigned file have distinct findings');
  const absentArt=incomplete.findings.find(x=>x.field==='artwork'),missingArt=unreadable.findings.find(x=>x.field==='artwork');
  ok(absentArt&&missingArt&&absentArt.code!==missingArt.code,'Unassigned artwork and an unavailable assigned file have distinct findings');
  equal(incomplete.readiness.catalog.ready,true,'Optional missing credits do not invalidate a valid catalog draft');
  ok(rows.get(s.mapping_catalog_id).findings.some(x=>x.field==='mapping'),'Corrupt current mapping is reviewable without foreign details');
  const archived=await response('list',{state:'archived'});
  ok(archived.items.some(x=>x.catalog_track_id===s.archived_catalog_id&&x.state==='archived'),'Archived songs remain explicitly rediscoverable');
  const selected=await response('read',{catalog_track_ids:[...ids,s.foreign_catalog_id,999999]});
  equal(selected.selection.items.map(x=>x.catalog_track_id).sort((a,b)=>a-b),ids,'Selection read resolves only current authorized rows');
  equal([...selected.selection.unavailable_catalog_track_ids].sort((a,b)=>a-b),[s.foreign_catalog_id,999999],'Unavailable selection echoes only requested IDs');
  ok(selected.selection.source_options.some(x=>x.group==='writers'&&x.party_id===s.source_credit.party_id&&x.role===s.source_credit.role&&x.catalog_track_ids.length===3),'Exact selected contributor occurrences are available for review');safe(selected,'Selection projection');
  for(const fields of [{catalog_track_ids:ids,preview_id:'a'.repeat(32)},{catalog_track_ids:[]},{catalog_track_ids:Array.from({length:51},(_,i)=>1000+i)}])await response('read',fields,422);
  const parties=await response('parties',{query:'Corrected'});ok(parties.items.some(x=>x.party_id===s.target_party.party_id),'Existing target parties come from the authorized workspace');safe(parties,'Party search');
  const filtered=await response('list',{query:'Needs metadata',issue:'credits',state:'active',after:0});
  equal(filtered.items.length,1,'Query and issue filters select the intended finding');
  for(const finding of filtered.items[0].findings){
    const url=new URL(finding.url,f.base);equal(url.searchParams.get('workspace'),'1','Finding preserves exact workspace');
    if(finding.field==='audio'){equal(url.pathname,'/music-file-repair.php','Audio finding uses the existing repair route');continue;}
    equal(url.pathname,'/music-library.php','Metadata finding reuses the real editor');
    equal(url.searchParams.get('edit'),String(s.incomplete_catalog_id),'Finding preserves exact song');
    equal(url.searchParams.get('review_field'),finding.field,'Finding uses a fixed field token');
    equal(url.searchParams.get('review_q'),'Needs metadata','Finding retains review query');
    equal(url.searchParams.get('review_issue'),'credits','Finding retains issue filter');
    equal(url.searchParams.get('review_state'),'active','Finding retains lifecycle filter');
  }
  unchanged(beforeReads,'List, current selection, party search and finding URLs are read-only');

  const blockedBefore=f.coreSnapshot();
  const blocked=await preview(f.selectChange(ids.slice(0,2)));
  equal(blocked.can_commit,false,'Partial selection cannot silently update a shared composition');
  equal(blocked.shared_works[0].affected.map(x=>x.catalog_track_id).sort((a,b)=>a-b),ids,'Preview lists every linked recording');
  equal(blocked.shared_works[0].missing_catalog_track_ids,[ids[2]],'Missing linked songs are actionable');
  ok(blocked.blockers.some(x=>x.code==='shared_selection_incomplete'),'Incomplete shared selection has an explicit blocker');
  await response('commit',ref(blocked),409);unchanged(blockedBefore,'Blocked shared preview and commit change no recordings or parties');

  const request=draft(),beforePreview=f.coreSnapshot(),created=await response('preview',request),plan=created.plan;
  equal(created.replayed,false,'First UUID creates one preview');ok(/^[a-f0-9]{32}$/.test(plan.id)&&/^[a-f0-9]{64}$/.test(plan.plan_hash),'Preview returns an opaque server handle and bound hash');
  equal(plan.can_commit,true,'Complete current shared selection is applicable');equal(plan.changed,ids,'Preview identifies exactly the affected selected songs');
  safe(plan,'Durable public plan');unchanged(beforePreview,'A valid preview does not change parties, works, catalog or metadata');
  const retry=await response('preview',request);equal(retry.replayed,true,'Lost preview acknowledgement can replay the same UUID');equal(retry.plan.id,plan.id,'Preview replay keeps its opaque identity');equal(retry.plan.plan_hash,plan.plan_hash,'Preview replay keeps its original plan hash');
  const normalizedRetry=await response('preview',{...request,catalog_track_ids:[...ids].reverse()});equal(normalizedRetry.plan.id,plan.id,'Normalized selection order does not create a different reviewed request');
  const storedPlan=f.readDb('SELECT plan_json,request_json FROM music_catalog_review_plans_v1 WHERE id=?',[plan.id])[0];safe(storedPlan,'Persisted preview evidence');
  await response('preview',{...request,change:{...request.change,target:{kind:'new',name:'Changed draft',ipi:'',pro:''}}},409);
  const read=await response('read',ref(plan));equal(read.plan.plan_hash,plan.plan_hash,'Plan read does not silently refresh reviewed evidence');equal(read.receipt,null,'Uncommitted preview has no completion receipt');
  const forged=await f.review('commit',{...ref(plan),plan_hash:'0'.repeat(64)});ok([403,404,409].includes(forged.status),'A forged plan hash cannot apply metadata');
  await response('commit',{...ref(plan),change:{target:'unreviewed'}},422);unchanged(beforePreview,'Changed UUID content, forged hash and injected commit payload have no metadata effect');

  f.execute('UPDATE users SET enabled=1 WHERE id=12');
  await response('list',{},200,{user:12});
  const otherOwner=await f.review('read',ref(plan),{user:12});ok([403,404].includes(otherOwner.status),'A manager cannot read another actor’s private preview');
  const managerPlan=await response('preview',draft(),200,{user:12});
  f.execute('DELETE FROM artist_team_members WHERE artist_user_id=11 AND member_user_id=12');
  const afterRevoke=f.coreSnapshot();await response('commit',ref(managerPlan.plan),403,{user:12});await response('read',ref(managerPlan.plan),403,{user:12});
  unchanged(afterRevoke,'Revoked current membership prevents both commit and saved-plan access');
  f.execute("INSERT INTO artist_team_members (artist_user_id,member_user_id,team_role) VALUES (11,12,'manager')");

  const originals=ids.map(id=>f.getMetadata(id)),catalogBefore=f.readDb('SELECT * FROM artist_catalog_tracks_v181 ORDER BY id'),backingBefore=f.readDb('SELECT * FROM tracks ORDER BY id');
  const partyCount=count('music_parties_v1'),workRevision=Number(f.readDb('SELECT revision FROM music_works_v1 WHERE work_id=?',[s.work_id])[0].revision);
  const committed=await response('commit',ref(plan));equal(committed.replayed,false,'First exact commit applies one reviewed effect');equal(committed.receipt.changed,ids,'Receipt reports only the reviewed shared selection');
  equal(count('music_parties_v1'),partyCount,'Existing replacement preserves immutable party identity and count');
  equal(Number(f.readDb('SELECT revision FROM music_works_v1 WHERE work_id=?',[s.work_id])[0].revision),workRevision+1,'One shared work advances once for the whole batch');
  for(const [index,id] of ids.entries()){
    const current=f.getMetadata(id),prior=originals[index];
    equal(current.recording_id,prior.recording_id,'Batch preserves recording identity');equal(current.work_id,prior.work_id,'Batch preserves composition identity');equal(current.revision,prior.revision+1,'Every affected selected recording gets one metadata revision');
    equal(current.metadata.writers[0],{...s.target_party,role:s.source_credit.role},'Replacement preserves role and server-owned party facts');
    const {writers:oldWriters,work_revision:oldWork,...oldRest}=prior.metadata,{writers:newWriters,work_revision:newWork,...newRest}=current.metadata;
    equal(newRest,oldRest,'All unrelated public and private metadata remains unchanged');
  }
  equal(f.readDb('SELECT * FROM artist_catalog_tracks_v181 ORDER BY id'),catalogBefore,'Credit-only batch preserves publication, artwork, audio and raw catalog fields');
  equal(f.readDb('SELECT * FROM tracks ORDER BY id'),backingBefore,'Credit-only batch preserves backing tracks and production fields');
  const afterCommit=f.snapshot();const repeated=await response('commit',ref(plan));equal(repeated.replayed,true,'Repeated commit returns its durable receipt');equal(repeated.receipt,committed.receipt,'Repeated commit returns the original exact receipt');equal(f.snapshot(),afterCommit,'Completed commit replay has no further effect');
  f.execute('UPDATE music_catalog_review_plans_v1 SET expires_at=? WHERE id=?',[Math.floor(Date.now()/1000)-20,plan.id]);
  const expiredCommitted=f.snapshot();const lateReplay=await response('commit',ref(plan));equal(lateReplay.receipt,committed.receipt,'A committed receipt remains recoverable after preview expiry');equal(f.snapshot(),expiredCommitted,'Expired committed replay still has no second effect');
  f.execute('UPDATE artist_workspaces_v181 SET artist_user_id=14 WHERE id=1');
  const revokedCommitted=f.coreSnapshot();await response('commit',ref(plan),403);await response('read',ref(plan),403);unchanged(revokedCommitted,'Completed replay still rechecks current workspace authority');
  f.execute('UPDATE artist_workspaces_v181 SET artist_user_id=11 WHERE id=1');
  f.execute('UPDATE users SET enabled=0 WHERE id=11');await response('read',ref(plan),403);f.execute('UPDATE users SET enabled=1 WHERE id=11');
  f.execute('UPDATE users SET is_active=0 WHERE id=11');await response('commit',ref(plan),401);f.execute('UPDATE users SET is_active=1 WHERE id=11');
  const accountDenied=await fetch(f.base+catalogReviewRoute,{method:'POST',headers:{Cookie:f.cookie,'Content-Type':'application/json','X-Test-Account-Denied':'1'},body:JSON.stringify({protocol:catalogReviewProtocol,csrf_token:f.csrf,workspace_id:1,action:'read',...ref(plan)})});
  equal(accountDenied.status,403,'Current account permission gates saved review access');

  const expiringRequest=draft(f.selectChange([ids[0]],{kind:'new',name:'Expired proposed performer',ipi:'',pro:''},'performers',s.performer_source));
  const expiring=(await response('preview',expiringRequest)).plan;
  f.execute('UPDATE music_catalog_review_plans_v1 SET expires_at=? WHERE id=?',[Math.floor(Date.now()/1000)-20,expiring.id]);
  const beforeExpired=f.coreSnapshot(),expiredRead=await response('read',ref(expiring));equal(expiredRead.plan.status,'expired','Uncommitted expiration is explicit on saved-plan read');equal(expiredRead.plan.can_commit,false,'An expired preview cannot silently refresh its approval');
  const expiredPreviewReplay=await response('preview',expiringRequest);equal(expiredPreviewReplay.plan.id,expiring.id,'Expired UUID replay retains the original handle');equal(expiredPreviewReplay.plan.status,'expired','Retrying an expired preview does not extend its review period');
  await response('commit',ref(expiring),410);unchanged(beforeExpired,'Expired preview never creates its proposed party or changes a song');

  const reverse=f.selectChange(ids,{kind:'existing',party_id:s.source_credit.party_id},'writers',s.target_party);
  const stalePlan=await preview(reverse),beforeOtherEdit=f.getMetadata(ids[0]);
  const edit=await f.postJson('/api/music-song-metadata-v1.php',{workspace_id:1,action:'save',...f.catalogInput(ids[0],{title:'Shared composition - renamed by another editor'})});equal(edit.status,200,'A real single-song editor can advance one selected recording');
  const afterOtherEdit=f.coreSnapshot();await response('commit',ref(stalePlan),409);unchanged(afterOtherEdit,'One stale selected item rejects the entire batch atomically');
  const staleRead=await response('read',ref(stalePlan));equal(staleRead.plan.status,'stale','Saved preview read explains current stale state');equal(staleRead.plan.can_commit,false,'A stale plan cannot become silently applicable');equal(staleRead.plan.plan_hash,stalePlan.plan_hash,'Stale projection retains the original reviewed hash');
  equal(f.getMetadata(ids[0]).revision,beforeOtherEdit.revision+1,'Rejected stale batch adds no extra recording revision');

  const workStale=await preview(reverse),publisherPlan=await preview(f.selectChange(ids,{kind:'existing',party_id:s.publisher_target.party_id},'publishers',s.publisher_source));
  await response('commit',ref(publisherPlan));const afterPublisher=f.coreSnapshot();await response('commit',ref(workStale),409);unchanged(afterPublisher,'A concurrent valid shared-work change invalidates the old batch atomically');

  const newTarget={kind:'new',name:'Reviewed new performer',ipi:'00555444333',pro:'BMI'};
  const beforeNewParty=count('music_parties_v1'),performerPlan=await preview(f.selectChange([ids[0]],newTarget,'performers',s.performer_source));
  equal(count('music_parties_v1'),beforeNewParty,'Preview never creates the proposed new contributor');
  const untouched=f.getMetadata(ids[1]),performerBefore=f.getMetadata(ids[0]);
  // Discard the first success body to model a committed response the caller lost.
  const lost=await f.post('commit',ref(performerPlan));equal(lost.status,200,'The server commits before the caller loses its receipt');await lost.body.cancel();
  const recovered=await response('commit',ref(performerPlan));equal(recovered.replayed,true,'Lost acknowledgement recovers the existing receipt');
  equal(count('music_parties_v1'),beforeNewParty+1,'Repeated commit creates a new party exactly once');
  equal(f.getMetadata(ids[0]).revision,performerBefore.revision+1,'Lost acknowledgement does not duplicate the selected metadata change');equal(f.getMetadata(ids[1]),untouched,'Recording-only performer replacement leaves an unselected shared recording unchanged');

  const archiveReply=await f.postJson('/api/music-song-metadata-v1.php',{workspace_id:1,action:'delete',...f.catalogInput(ids[2])});equal(archiveReply.status,200,'A linked recording can be archived through the real canonical endpoint');
  const archivedPlan=await preview(reverse);ok(archivedPlan.blockers.some(x=>x.code==='archived_linked_recording'||x.code==='archived_recording'),'An archived linked recording blocks shared mutation');
  const archivedBefore=f.coreSnapshot();await response('commit',ref(archivedPlan),409);unchanged(archivedBefore,'Archived shared effects cannot partially mutate active recordings');
  const archivedFinding=await response('list',{query:'acoustic',state:'archived'});equal(new URL(archivedFinding.items[0].editor_url,f.base).searchParams.get('archived'),'1','Archived finding opens the real archived editor state');

  const foreignWork=f.readDb('SELECT work_id FROM music_recordings_v1 WHERE catalog_track_id=?',[s.foreign_catalog_id])[0].work_id;
  f.execute('UPDATE music_recordings_v1 SET work_id=? WHERE catalog_track_id=?',[s.work_id,s.foreign_catalog_id]);
  const corrupt=await preview(reverse);equal(corrupt.can_commit,false,'Cross-workspace corrupt shared references block rather than widen authority');safe(corrupt,'Corrupt shared-work preview');
  const leakedIds=[];const collect=node=>{if(node&&typeof node==='object'){if('catalog_track_id'in node)leakedIds.push(node.catalog_track_id);for(const value of Object.values(node))collect(value);}};collect(corrupt);
  ok(!leakedIds.includes(s.foreign_catalog_id),'Shared effects never disclose a foreign recording ID');f.execute('UPDATE music_recordings_v1 SET work_id=? WHERE catalog_track_id=?',[foreignWork,s.foreign_catalog_id]);

  const paging=f.addPaging();let after=0,visited=[],pages=0;
  do{const page=await response('list',{query:'Paging evidence',after});pages++;ok(page.items.length<=25&&page.pagination.scanned<=400,'Every catalog page remains bounded');visited.push(...page.items.map(x=>x.catalog_track_id));if(!page.pagination.has_more)break;ok(page.pagination.next_after>after,'Continuation advances monotonically');after=page.pagination.next_after;ok(pages<30,'Paging eventually terminates');}while(true);
  equal(visited,paging,'Stable paging reaches every recording beyond400 without gaps or duplicates');
  const empty=await response('list',{query:'Paging evidence',issue:'audio'});equal(empty.items,[],'An issue-filtered scan can correctly return an empty page');equal(empty.pagination.scanned,400,'Empty issue page respects the scan bound');equal(empty.pagination.has_more,true,'Empty issue page retains a continuation');
  const final=await response('list',{query:'Paging evidence',issue:'audio',after:empty.pagination.next_after});equal(final.items.map(x=>x.catalog_track_id),[paging.at(-1)],'Continuing an empty page reaches the later missing-audio finding');equal(final.pagination.has_more,false,'Final issue page terminates truthfully');

  ok(!/PHP Warning|Fatal error|Parse error/.test(f.logs),'Actual controllers finish without PHP failures');
  console.log('MUSIC_CATALOG_REVIEW_API_V1=PASS '+checks+' checks; zero skips');
}catch(error){console.error(f.logs.slice(-5000));throw error;}
finally{f.close();}
