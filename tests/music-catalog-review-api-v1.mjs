import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';
import {startMusicCatalogReviewFixture,catalogReviewProtocol,catalogReviewRoute} from './music-catalog-review-fixture-v1.mjs';

// Actual native JSON, metadata editor and destination routes; canonical writes
// and immutable party/work/recording revisions are never replaced by mocks.
const f=await startMusicCatalogReviewFixture({install:false});
const s=f.seed,ids=s.shared_catalog_ids,recordings=s.shared_recording_ids;
let checks=0;
const equal=(a,b,label)=>{assert.deepEqual(a,b,label);checks++;};
const ok=(value,label)=>{assert.ok(value,label);checks++;};
const response=async(action,input={},status=200,options={})=>{
  const r=await f.review(action,input,options);equal(r.status,status,action+': '+JSON.stringify(r.data));equal(r.data.ok,status===200);
  if(status===200){equal(r.data.protocol,catalogReviewProtocol);equal(r.data.owner_user_id,options.user??11);equal(r.data.workspace.id,input.workspace_id??1);}
  ok(/no-store/.test(r.headers.get('cache-control')||''),'Management responses cannot be cached.');return r.data;
};
const list=(filters={},extra={})=>response('list',{filters,cursor:null,...extra});
const preview=async(change=f.selectChange())=>(await response('preview',change)).preview;
const reference=p=>({preview_id:p.id,preview_hash:p.hash});
const applyInput=(p,key=randomUUID())=>({request_id:key,...reference(p),selected_recording_ids:p.selected_recording_ids});
const current=id=>response('read',{reference:{kind:'catalog',id}});
const count=table=>Number(f.readDb('SELECT COUNT(*) AS n FROM '+table)[0].n);
const unchanged=(before,label)=>equal(f.coreSnapshot(),before,label);
const safe=(value,label)=>{const text=JSON.stringify(value);for(const secret of [...s.private_sentinels,'Foreign secret','/uploads/artist-media/'])ok(!text.includes(secret),label+' excludes private '+secret);};
try{
  const beforeUpgrade=f.snapshot();await response('list',{filters:{},cursor:null},503);
  equal(f.snapshot(),beforeUpgrade,'An unupgraded reader performs no DDL or writes.');f.install();
  const beforeInvalid=f.coreSnapshot();
  await response('list',{filters:{}},401,{user:0});await response('list',{filters:{}},419,{token:'wrong'});
  for(const extra of [{workspace_id:0},{workspace_id:'1'},{workspace_id:1.5},{owner_user_id:11},{protocol:'legacy'},
    {limit:25},{offset:0},{agent_context:{}},{filters:{query:'x'.repeat(121)}},{filters:{review:'royalty'}},{filters:{state:'private'}},{filters:{album_id:'1'}}])
    await response('list',{filters:{},cursor:null,...extra},422);
  for(const user of [13,14])await response('list',{filters:{}},403,{user});
  await response('list',{filters:{},workspace_id:2},403);await response('list',{filters:{},workspace_id:999},403);
  equal((await f.get(catalogReviewRoute)).status,405,'Ambient GET cannot execute a management operation.');
  for(const [body,type,status] of [['{}','text/plain',415],['{"broken"','application/json',422],['[]','application/json',422],['x'.repeat(65537),'application/json',413]]){
    const r=await fetch(f.base+catalogReviewRoute,{method:'POST',headers:{Cookie:f.cookie,'X-User':'11','Content-Type':type},body});equal(r.status,status);await r.arrayBuffer();
  }
  unchanged(beforeInvalid,'Malformed requests and denied actors leave the whole canonical catalog unchanged.');

  const all=await list({state:'all'});ok(all.items.length<=25,'A page returns at most twenty-five matches.');
  equal(all.coverage.candidate_limit,1000);ok(all.coverage.checked_candidates<=1000);safe(all,'Catalog list');
  const byId=new Map(all.items.map(item=>[item.catalog_track_id,item]));
  const incomplete=byId.get(s.incomplete_catalog_id),unassigned=byId.get(s.unassigned_catalog_id);
  ok(incomplete.findings.some(x=>x.code==='writers_not_entered'),'Unknown writer detail has an honest informational finding.');
  ok(incomplete.findings.some(x=>x.code==='isrc_unknown'),'Unknown identifiers are distinguished from format errors.');
  equal(unassigned.identifiers.isrc.status,'unassigned');equal(unassigned.identifiers.iswc.status,'unassigned');
  ok(!unassigned.findings.some(x=>['isrc_unknown','iswc_unknown','isrc_format_invalid','iswc_format_invalid'].includes(x.code)),
    'Explicitly unassigned identifiers remain supported states.');
  equal(byId.get(s.archived_catalog_id).archived,true);equal(byId.get(s.mapping_catalog_id).selectable,false);
  for(const item of all.items)ok(/^[a-f0-9]{64}$/.test(item.revision_fingerprint),'Each row retains its exact current fingerprint.');
  const read=(await current(ids[0])).item;equal(read.recording_id,recordings[0]);
  equal((await response('read',{reference:{kind:'recording',id:recordings[0]}})).item.catalog_track_id,ids[0]);
  await response('read',{reference:{kind:'catalog',id:ids[0],title:'forged'}},422);
  await response('read',{reference:{kind:'catalog',id:s.foreign_catalog_id}},404);

  const filtered=await list({query:'  Needs   metadata  ',review:'credits'});
  equal(filtered.filters.query,'Needs metadata');equal(filtered.items.map(x=>x.catalog_track_id),[s.incomplete_catalog_id]);
  for(const secret of ['CATALOG-PRIVATE-AGREEMENT-KEEP','catalog-private@example.test','%']){
    const result=await list({state:'all',query:secret});equal(result.items,[],'Search never interprets private fields or wildcard punctuation as a match.');
  }
  const partyLookup=await response('lookup',{entity:'party',query:'Corrected',cursor:null,selected_ids:[s.source_credit.party_id]});
  ok(partyLookup.items.some(x=>x.party_id===s.target_party.party_id));equal(partyLookup.selected.map(x=>x.party_id),[s.source_credit.party_id]);
  await response('lookup',{entity:'party',query:'',cursor:null,selected_ids:[],limit:25},422);
  const beforeRead=f.coreSnapshot();
  for(const action of incomplete.actions){
    const url=new URL(action.url,f.base);equal(url.origin,f.base);equal(url.searchParams.get('workspace'),'1');
    if(['open_song','repair_audio'].includes(action.type)){
      equal(Number(url.searchParams.get(action.type==='open_song'?'edit':'id')),s.incomplete_catalog_id,'Implemented destination uses catalog identity, never Player identity.');
      const r=await f.get(url.pathname+url.search);equal(r.status,200,'Actual destination opens: '+action.url);await r.text();
    }
  }
  for(const query of ['','workspace=bogus','workspace[]=1','workspace=1&workspace=2','workspace=1&change=hidden','workspace=1&preview_id='+'a'.repeat(32)]){
    const r=await f.get('/music-catalog-review.php?'+query);equal(r.status,422,'Native navigation rejects ambiguous/unreviewed scope: '+query);await r.text();
  }
  const native=await f.get('/music-catalog-review.php?workspace=1');equal(native.status,200);ok((await native.text()).includes('data-catalog-review'),'Actual native page exposes its shipped controller root.');
  unchanged(beforeRead,'List, lookup, current reads and opening destinations do not change canonical metadata.');

  const beforePreview=f.coreSnapshot(),blocked=await preview(f.selectChange(recordings.slice(0,1)));
  equal(blocked.state,'incomplete');equal(blocked.can_apply,false);
  equal([...blocked.affected_recording_ids].sort(),[...recordings].sort());
  equal([...blocked.additional_recording_ids].sort(),recordings.slice(1).sort());
  ok(blocked.blocking_reasons.includes('selection_incomplete'));
  await response('apply',applyInput(blocked),409);unchanged(beforePreview,'An incomplete preview and rejected apply cannot change any canonical entity.');
  const p=await preview();equal(p.state,'ready');equal(p.can_apply,true);equal(p.records.length,3);
  ok(/^[a-f0-9]{32}$/.test(p.id)&&/^[a-f0-9]{64}$/.test(p.hash));
  equal([...p.selected_recording_ids].sort(),[...recordings].sort());equal(p.works.length,1);
  ok(p.occurrences.every(x=>x.field==='writers'&&x.role==='Composer'&&x.position===0),'Exact shared occurrences retain their credit role and position.');
  unchanged(beforePreview,'A ready durable preview creates no party, work, asset, recording or revision.');
  const reread=await response('read_preview',reference(p));equal(reread.preview.hash,p.hash);equal(reread.preview.expires_at,p.expires_at);equal(reread.receipt,null);
  await response('apply',{...applyInput(p),change:{operation:'unreviewed'}},422);
  await response('apply',{...applyInput(p),selected_recording_ids:recordings.slice(0,2)},409);
  await response('apply',{...applyInput(p),preview_hash:'0'.repeat(64)},409);
  unchanged(beforePreview,'Forged digest, unreviewed payload and incomplete acknowledgement produce no canonical write.');

  const beforeApply=ids.map(id=>f.getMetadata(id)),beforeTables=f.coreSnapshot(),applyKey=randomUUID();
  const applied=await response('apply',applyInput(p,applyKey));equal(applied.replayed,false);equal(applied.receipt.request_id,applyKey);
  equal(applied.receipt.replacement_party_id,s.target_party.party_id);equal(applied.receipt.works.length,1);equal(applied.receipt.recordings.length,3);
  for(const [i,id] of ids.entries()){
    const after=f.getMetadata(id);equal(after.revision,beforeApply[i].revision+1);equal(after.work_revision,beforeApply[i].work_revision+1);
    equal([after.recording_id,after.work_id,after.source_track_id,after.asset?.asset_id],[beforeApply[i].recording_id,beforeApply[i].work_id,beforeApply[i].source_track_id,beforeApply[i].asset?.asset_id]);
    equal(after.metadata.writers[0].party_id,s.target_party.party_id);equal(after.metadata.writers[0].role,'Composer');
    equal(after.metadata.performers,beforeApply[i].metadata.performers);equal(after.metadata.rights_notes,beforeApply[i].metadata.rights_notes);
  }
  const afterApply=f.coreSnapshot();
  for(const table of ['tracks','artist_catalog_tracks_v181','music_assets_v1','music_parties_v1'])equal(afterApply[table],beforeTables[table],table+' remains byte-for-byte unchanged by an existing-party credit correction.');
  const retry=await response('apply',applyInput(p,applyKey));equal(retry.replayed,true);equal(retry.receipt,applied.receipt);unchanged(afterApply,'Exact apply retry cannot write another revision.');
  await response('apply',applyInput(p),409);unchanged(afterApply,'A different key cannot consume an already applied preview.');
  equal((await response('read_preview',reference(p))).preview.state,'applied');

  const reverse=f.selectChange(recordings,{kind:'existing',party_id:s.source_credit.party_id},['writers'],s.target_party);
  const stale=await preview(reverse),concurrent=await f.postJson('/api/music-song-metadata-v1.php',{workspace_id:1,action:'save',...f.catalogInput(ids[1],{title:'Concurrent canonical title'})});
  equal(concurrent.status,200,JSON.stringify(await f.json(concurrent)));
  const afterConcurrent=f.coreSnapshot(),staleRead=await response('read_preview',reference(stale));equal(staleRead.preview.state,'stale');equal(staleRead.preview.can_apply,false);
  await response('apply',applyInput(stale),409);unchanged(afterConcurrent,'One changed catalog revision invalidates the entire shared apply.');
  const afterLaterEdit=await response('apply',applyInput(p,applyKey));equal(afterLaterEdit.receipt,applied.receipt);equal(afterLaterEdit.current.changed_since_apply,true);
  unchanged(afterConcurrent,'Historical completion replay does not overwrite a later edit.');
  f.execute('UPDATE music_catalog_review_previews_v1 SET expires_at=? WHERE id=?',[1,p.id]);
  const expiredRetry=await response('apply',applyInput(p,applyKey));equal(expiredRetry.receipt,applied.receipt);equal(expiredRetry.replayed,true);
  unchanged(afterConcurrent,'A completed receipt survives original preview expiry without another write.');

  const newPlan=await preview(f.selectChange([recordings[0]],{kind:'new',name:'Explicitly corrected performer',ipi:'00555444333',pro:'BMI'},['performers'],s.performer_source));
  const beforeNew=f.coreSnapshot(),newPartyCount=count('music_parties_v1');
  ok(newPlan.occurrences.some(x=>x.after.kind==='new'&&!x.after.party_id),'Preview never allocates a pretend new-party identity.');
  const newKey=randomUUID(),lost=await f.post('apply',applyInput(newPlan,newKey));equal(lost.status,200);await lost.body.cancel();
  const recovered=await response('apply',applyInput(newPlan,newKey));equal(recovered.replayed,true);equal(count('music_parties_v1'),newPartyCount+1);
  equal(f.getMetadata(ids[0]).metadata.performers[0].party_id,recovered.receipt.replacement_party_id);
  equal(f.getMetadata(ids[1]).metadata.performers,beforeApply[1].metadata.performers,'Unselected recordings retain unrelated recording credits.');
  ok(beforeNew.music_parties_v1.every(row=>f.readDb('SELECT * FROM music_parties_v1 WHERE party_id=?',[row.party_id])[0].name===row.name),'Existing immutable party facts remain intact.');

  const archived=await f.postJson('/api/music-song-metadata-v1.php',{workspace_id:1,action:'delete',...f.catalogInput(ids[2])});equal(archived.status,200);await f.json(archived);
  const archivedPlan=await preview(reverse);equal(archivedPlan.can_apply,true,'An explicitly selected archived shared sibling is included in the complete reviewed impact.');
  ok(archivedPlan.records.some(x=>x.recording_id===recordings[2]&&x.archived),'Preview visibly identifies the archived affected sibling.');
  const archiveState=f.getMetadata(ids[2]),archivedApply=await response('apply',applyInput(archivedPlan));equal(archivedApply.receipt.recordings.length,3);
  const archiveAfter=f.getMetadata(ids[2]);equal(archiveAfter.archived_at,archiveState.archived_at);equal(archiveAfter.revision,archiveState.revision+1);

  const rollbackPlan=await preview(f.selectChange(recordings,{kind:'new',name:'Rollback must not allocate',ipi:'',pro:''},['writers']));
  const beforeRollback=f.coreSnapshot();
  f.execute("CREATE TRIGGER fixture_catalog_late_failure BEFORE INSERT ON music_metadata_revisions_v1 WHEN NEW.recording_id='"+recordings.slice().sort().at(-1)+"' BEGIN SELECT RAISE(FAIL,'Controlled final recording revision failure'); END");
  await response('apply',applyInput(rollbackPlan),503);f.execute('DROP TRIGGER fixture_catalog_late_failure');
  unchanged(beforeRollback,'A real final-recording trigger failure rolls back party, work, all recordings, revision rows and request receipt.');

  const paging=f.addPaging();let cursor=null,seen=[],pages=0;
  do{const page=await list({query:'Paging evidence'},{cursor});pages++;ok(page.items.length<=25&&page.coverage.checked_candidates<=1000);
    seen.push(...page.items.map(x=>x.catalog_track_id));if(!page.pagination.has_more)break;
    ok(typeof page.pagination.next_cursor==='string'&&page.pagination.next_cursor!==cursor);cursor=page.pagination.next_cursor;ok(pages<60);
  }while(true);
  equal(seen,paging,'Keyset continuation reaches every exact catalog identity beyond old picker caps.');
  const empty=await list({query:'Paging evidence',review:'audio'});equal(empty.items,[]);equal(empty.coverage.checked_candidates,1000);equal(empty.pagination.has_more,true);
  const final=await list({query:'Paging evidence',review:'audio'},{cursor:empty.pagination.next_cursor});equal(final.items.map(x=>x.catalog_track_id),[paging.at(-1)]);equal(final.pagination.has_more,false);
  await response('list',{filters:{query:'changed'},cursor:empty.pagination.next_cursor},422);
  const frozen=f.coreDigest();f.execute('UPDATE artist_workspaces_v181 SET artist_user_id=14 WHERE id=1');
  await response('read_preview',reference(p),403);await response('apply',applyInput(p,applyKey),403);
  const revoked=f.coreDigest();for(const table of ['music_recordings_v1','music_works_v1','music_parties_v1','music_metadata_revisions_v1','music_catalog_requests_v1'])equal(revoked[table],frozen[table]);
  console.log('MUSIC_CATALOG_REVIEW_API_V1=PASS '+checks+' actual PHP/SQLite HTTP, canonical catalog, preview/apply and retry checks; zero skips');
}catch(error){console.error(f.logs.split('\n').filter(line=>!/ Accepted$| Closing$/.test(line)).slice(-18).join('\n'));throw error;}
finally{f.close();}
