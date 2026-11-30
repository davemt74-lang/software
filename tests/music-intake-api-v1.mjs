import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {createHash,randomBytes,randomUUID} from 'node:crypto';
import {startMusicIntakeFixture,musicIntakeProtocol,musicIntakeRoute,intakeDescriptor} from './music-intake-fixture-v1.mjs';

let checks=0;
const equal=(actual,expected,label)=>{assert.deepEqual(actual,expected,label);checks++;};
const ok=(value,label)=>{assert.ok(value,label);checks++;};
const clone=value=>structuredClone(value),hash=bytes=>createHash('sha256').update(bytes).digest('hex');
const f=await startMusicIntakeFixture({install:false});
const response=async(action,fields={},status=200,options={})=>{
  const result=await f.request(action,fields,options);
  equal(result.status,status,`${action} HTTP ${status}: ${JSON.stringify(result.data)}`);
  equal(result.data.protocol,musicIntakeProtocol,action+' uses the stable intake protocol');
  if(status===200){equal(result.data.owner_user_id,options.user??11,action+' binds current account');equal(result.data.workspace.id,fields.workspace_id??1,action+' binds exact workspace');}
  else ok(result.data.ok===false&&!JSON.stringify(result.data).includes(f.root),action+' returns a safe actionable failure');
  return result.data;
};
const ref=session=>({session_id:typeof session==='string'?session:session.session_id});
const rowCount=table=>Number(f.query('SELECT COUNT(*) AS n FROM '+table)[0].n);
try{
  const beforeUpgrade=f.snapshot();
  equal((await response('probe',{},503)).upgrade_required,true,'An explicit upgrade is required');
  const nativeUpgrade=await f.get('/music-intake.php?workspace=1');equal(nativeUpgrade.status,503,'Native intake reports the missing upgrade');
  ok((await nativeUpgrade.text()).includes('Song intake needs a database upgrade'),'Upgrade view has a useful destination');
  equal(f.snapshot(),beforeUpgrade,'Readiness checks perform no schema writes');f.install();

  const beforeInvalid=f.snapshot();
  await response('probe',{},401,{user:0});await response('probe',{},419,{token:'old-session'});
  await response('probe',{},403,{headers:{'X-Test-Account-Denied':'1'}});
  for(const user of [13,14])await response('probe',{},403,{user});
  for(const fields of [{workspace_id:0},{workspace_id:'1'},{workspace_id:1.5},{workspace_id:true},{workspace_id:2147483648},{protocol:'old'},
    {owner_user_id:11},{path:'/tmp/master.wav'},{trusted:true},{session_id:'a'.repeat(32)},{action:'save'}])await response('probe',fields,422);
  await response('probe',{workspace_id:2},403);await response('probe',{workspace_id:999},403);
  for(const body of ['[]','null','{"broken"','{"x":'+('['.repeat(23))+'1'+(']'.repeat(23))+'}'])await response('probe',{},422,{body});
  await response('probe',{},413,{body:' '.repeat(65537)});await response('probe',{},415,{contentType:'text/plain'});
  const method=await f.get(musicIntakeRoute);equal(method.status,405,'GET cannot initiate any upload');equal(method.headers.get('allow'),'POST','Unsupported method states its supported verb');
  for(const query of ['', '?workspace=bogus','?workspace[]=1','?workspace=1&workspace=2','?workspace=01','?workspace=2147483648']){
    const native=await f.get('/music-intake.php'+query);equal(native.status,422,'Native intake requires one canonical workspace: '+query);
  }
  equal(f.snapshot(),beforeInvalid,'Invalid protocol, authority and native navigation make no changes');
  const probeResponse=await f.request('probe');equal(probeResponse.status,200,'Probe uses the actual controller');
  ok(probeResponse.headers.get('cache-control').includes('no-store'),'Private upload replies cannot be cached');
  equal(probeResponse.headers.get('x-content-type-options'),'nosniff','JSON content cannot be sniffed');
  const limits=probeResponse.data.limits;equal(limits.chunk_bytes,65536,'Host advertises the actual bounded chunk size');
  equal([limits.max_batch_items,limits.max_active_sessions,limits.max_active_bytes,limits.lease_seconds],[30,60,2147483648,604800],'Staging and absolute lease limits are explicit');
  equal(probeResponse.data.formats,{master:['mp3','m4a','wav','ogg'],artwork:['jpg','jpeg','png','webp'],project:['zip']},'Accepted roles have explicit formats');

  const input=f.manifest({artwork:f.artwork,project:f.project}),secondInput=f.manifest({master:f.wav,batch_id:input.batch_id,title:'Second intended song',album_id:0});
  const originalCatalog=f.coreSnapshot(),first=(await response('start',input)).session,second=(await response('start',secondInput)).session;
  ok(first.session_id!==second.session_id,'Two intended rows have separate immutable server identities');
  equal(f.coreSnapshot(),originalCatalog,'Preparing a batch creates no catalog, metadata or public asset');
  equal(first.assets.map(asset=>[asset.key,asset.received_bytes,asset.complete]),[['master',0,false],['artwork',0,false]],'Fresh server progress reflects no received bytes');
  equal([first.status,first.receipt,first.can_commit],['uploading',null,false],'Prepared upload is not a usable saved song');
  equal(first.project,input.project,'The optional ZIP is associated with the exact original item');
  const replay=await response('start',input);equal(replay.replayed,true,'A lost start acknowledgement replays');
  equal([replay.session.session_id,replay.session.expires_at],[first.session_id,first.expires_at],'Retry retains the exact session and absolute expiry');
  for(const change of [value=>value.title='Changed title',value=>value.album_id=0,value=>value.duration_seconds=13,value=>value.batch_id=randomUUID(),
    value=>value.assets[0].fingerprint='0'.repeat(64),value=>value.project.name='Different.zip']){const changed=clone(input);change(changed);await response('start',changed,409);}
  for(const change of [value=>value.item_id='invalid',value=>value.album_id=2,value=>value.album_id='1',value=>value.title='',value=>value.title='x'.repeat(191),value=>value.duration_seconds=1.5,
    value=>value.assets[0].name='../song.wav',value=>value.assets[0].fingerprint='a'.repeat(63),value=>value.assets[0].key='production',
    value=>value.assets[0].trusted=true,value=>value.assets.push(clone(value.assets[0])),value=>value.project.name='project.exe']){
    const invalid=clone(input);invalid.item_id=randomUUID();change(invalid);await response('start',invalid,422);
  }
  const oversize=f.manifest();oversize.assets[0].size=limits.master_max_bytes+1;await response('start',oversize,413);
  const emptyFile=f.manifest();emptyFile.assets[0].size=0;await response('start',emptyFile,413);
  await response('commit',ref(first),409);
  await response('chunk',{...ref(first),asset_key:'master',chunk_index:0},415);
  for(const fields of [{chunk_index:'01'},{chunk_index:'-1'},{chunk_index:'1.0'},{workspace_id:'1.0'},{chunk_index:'2147483648'}])
    await response('chunk',{...ref(first),asset_key:'master',chunk_index:0,...fields},422,{bytes:f.files.master.subarray(0,65536)});
  await response('chunk',{...ref(first),asset_key:'master',chunk_index:0},422,{multipart:true});
  await response('chunk',{...ref(first),asset_key:'master',chunk_index:0},422,{bytes:f.files.master.subarray(0,65536),fileFields:{trusted_file:f.wav}});
  await response('chunk',{...ref(first),asset_key:'project',chunk_index:0},422,{bytes:f.project});
  await response('chunk',{...ref(first),asset_key:'master',chunk_index:0},422,{bytes:f.files.master.subarray(0,100)});
  await response('chunk',{...ref(first),asset_key:'master',chunk_index:1},409,{bytes:f.files.master.subarray(65536,131072)});
  const firstChunk=await response('chunk',{...ref(first),asset_key:'master',chunk_index:0},200,{bytes:f.files.master.subarray(0,65536)});
  equal(firstChunk.session.assets[0].received_bytes,65536,'HTTP multipart acknowledges only saved bytes');
  const stage=path.join(f.directory(first),'master.part');equal(fs.statSync(stage).size,65536,'Acknowledged offset exists on disk');
  const savedChunk=f.snapshot();const chunkReplay=await response('chunk',{...ref(first),asset_key:'master',chunk_index:0},200,{bytes:f.files.master.subarray(0,65536)});
  equal(chunkReplay.replayed,true,'Exact chunk retry recovers a lost acknowledgement');equal(f.snapshot(),savedChunk,'Exact chunk retry cannot append or rewrite metadata');
  await response('chunk',{...ref(first),asset_key:'master',chunk_index:0},409,{bytes:Buffer.alloc(65536,11)});
  fs.appendFileSync(stage,Buffer.from('unacknowledged filesystem tail'));
  const reconciled=await response('read',ref(first));equal(reconciled.session.assets[0].received_bytes,65536,'Reload uses the database offset');equal(fs.statSync(stage).size,65536,'Reload truncates only an unacknowledged tail');
  const paused=(await response('pause',ref(first))).session,pausedSnapshot=f.snapshot();
  equal((await response('read',ref(first))).session.status,'paused','Reopening a paused upload never resumes it');equal(f.snapshot(),pausedSnapshot,'Paused read is otherwise unchanged');
  await response('chunk',{...ref(first),asset_key:'master',chunk_index:1},409,{bytes:f.files.master.subarray(65536,131072)});
  await response('resume',ref(paused));
  for(const index of [1,2])await response('chunk',{...ref(first),asset_key:'master',chunk_index:index},200,{bytes:f.files.master.subarray(index*65536,(index+1)*65536)});
  const tail=f.files.master.subarray(3*65536);await response('chunk',{...ref(first),asset_key:'master',chunk_index:3},409,{bytes:Buffer.alloc(tail.length,12)});
  equal((await response('read',ref(first))).session.assets[0].received_bytes,196608,'A mismatched final digest acknowledges no rejected bytes');
  const masterDone=await response('chunk',{...ref(first),asset_key:'master',chunk_index:3},200,{bytes:tail});
  equal([masterDone.session.assets[0].complete,masterDone.session.can_commit],[true,false],'Verified master waits for its associated artwork');
  const ready=(await response('chunk',{...ref(first),asset_key:'artwork',chunk_index:0},200,{bytes:f.artwork})).session;
  equal([ready.status,ready.can_commit],['ready',true],'Ready means all associated HTTP files were verified');
  ok(!JSON.stringify(ready).includes('/private/')&&!JSON.stringify(ready).includes('sha256'),'Progress exposes no server paths or internal digest state');
  equal(f.coreSnapshot(),originalCatalog,'Even a ready upload has not created a catalog song');
  const readySnapshot=f.snapshot();for(let i=0;i<3;i++)await response('read',ref(first));equal(f.snapshot(),readySnapshot,'Reading ready progress never commits');

  const lostAck=await f.request('commit',ref(first),{raw:true});equal(lostAck.status,200,'Canonical save completes before acknowledgement is discarded');await lostAck.arrayBuffer();
  const saved=(await response('read',ref(first))).session,receipt=saved.receipt;
  equal(saved.status,'committed','Read recovers the original completed receipt');
  const current=f.metadata(receipt.catalog_track_id),catalog=f.query('SELECT * FROM artist_catalog_tracks_v181 WHERE id=?',[receipt.catalog_track_id])[0];
  equal([current.recording_id,current.asset_id,current.work_id],[receipt.recording_id,receipt.asset_id,receipt.work_id],'Receipt binds exact canonical recording, asset and work');
  equal([Number(catalog.source_track_id),Number(catalog.album_id),Number(catalog.is_published),catalog.visibility],[receipt.production_track_id,1,0,'members'],'The correct production track and album remain an unpublished draft');
  ok(receipt.cover_photo_id>0,'Artwork has a canonical catalog identity');
  const photo=f.query('SELECT * FROM artist_catalog_photos_v181 WHERE id=?',[receipt.cover_photo_id])[0];
  equal(hash(fs.readFileSync(path.join(f.root,catalog.audio_path))),hash(f.files.master),'Canonical master is byte-identical');
  equal(hash(fs.readFileSync(path.join(f.root,photo.image_path))),hash(f.artwork),'Canonical artwork is byte-identical');
  ok(!fs.existsSync(stage),'Verified committed staging is cleaned');
  const committedSnapshot=f.snapshot();const committedReplay=await response('commit',ref(first));
  equal(committedReplay.replayed,true,'Lost completion acknowledgement replays one receipt');equal(committedReplay.session.receipt,receipt,'Completed replay preserves all original identities');
  equal(f.snapshot(),committedSnapshot,'Completed replay creates no second song, revision, asset or receipt');
  equal((await response('cancel',ref(first))).session.status,'committed','Late cancellation cannot delete a completed song');
  await response('chunk',{...ref(first),asset_key:'master',chunk_index:0},410,{bytes:f.files.master.subarray(0,65536)});
  for(const [field,token]of [['editor_url','edit='+receipt.catalog_track_id],['project_import_url','track='+receipt.catalog_track_id]]){
    ok(receipt[field].includes(token),'Native '+field+' uses the original catalog identity');
    const native=await f.get(receipt[field]);equal(native.status,200,'Native '+field+' opens the real page');ok(!(await native.text()).includes('Fatal error'),'Native destination renders without server failure');
  }
  const studio=await fetch(f.base+receipt.studio_url,{headers:{Cookie:f.cookie,'X-User':'11'},redirect:'manual'});
  equal(studio.status,302,'Studio entry resolves through the real native route');ok(studio.headers.get('location').includes('track='+receipt.production_track_id),'Studio resolves the exact production track');

  // The optional ZIP is bound across the actual intake and existing v79 HTTP APIs.
  const manifest={zip:intakeDescriptor('project','Evening light REAPER.zip',f.project),files:[intakeDescriptor('project','Piano.mp3',f.mp3)],rpp:intakeDescriptor('project','Session.rpp',f.rpp)};
  const target={workspace_id:1,track_id:receipt.production_track_id,catalog_id:receipt.catalog_track_id,upload_id:randomBytes(16).toString('hex')};
  const otherTarget=f.stem.target();
  equal((await f.stem.init(otherTarget,{manifest,fields:{intake_session_id:first.session_id}})).status,409,'A ZIP association cannot be redirected to another production song');
  const wrong=clone(manifest);wrong.zip.fingerprint='0'.repeat(64);
  equal((await f.stem.init({...target,upload_id:randomBytes(16).toString('hex')},{manifest:wrong,fields:{intake_session_id:first.session_id}})).status,409,'A substituted ZIP cannot satisfy the saved association');
  const stemStarted=await f.stem.checked(f.stem.init(target,{manifest,fields:{intake_session_id:first.session_id}}));
  equal(stemStarted.recovery.manifest.intake_session_id,first.session_id,'Actual v79 session retains the exact intake association');
  for(const [kind,bytes,descriptor]of [['rpp',f.rpp,manifest.rpp],['file',f.mp3,manifest.files[0]]])for(let index=0;index<Math.ceil(bytes.length/descriptor.chunk_bytes);index++){
    await f.stem.checked(f.stem.chunk(target,kind,index,{descriptor,bytes:bytes.subarray(index*descriptor.chunk_bytes,(index+1)*descriptor.chunk_bytes)}));
  }
  await f.stem.checked(f.stem.request(target,'meta',{rpp_meta_json:JSON.stringify({project_name:'Evening light project',tempo_bpm:123,time_signature:'4/4',project_sample_rate:48000,file_map:{'piano.mp3':{track_name:'Piano',track_guid:'{00000000-0000-0000-0000-000000000001}',position:0,length:1.25,role:'instrument',instrument:'Piano',volume:0.8,pan:0}}})}));
  const review=await f.stem.checked(f.stem.request(target,'review_prepare'));await f.stem.approve(target,review);
  const stemSaved=await f.stem.save(target);equal(stemSaved.recovery.status,'complete','Associated optional REAPER files save through the actual reviewed v79 flow');
  const stems=f.query('SELECT * FROM track_stems WHERE track_id=?',[receipt.production_track_id]);equal(stems.length,1,'Exactly one intended stem is attached to the original production track');
  equal(hash(fs.readFileSync(path.join(f.root,stems[0].file_path))),hash(f.mp3),'Saved production stem contains the original MP3');
  equal((await response('read',ref(first))).session.receipt,receipt,'Completing the optional project does not rewrite the song receipt');
  equal(hash(fs.readFileSync(path.join(f.root,catalog.audio_path))),hash(f.files.master),'Optional project import preserves the listening master');

  const secondReady=await f.upload(second,{master:f.wav});const secondSaved=await f.commit(secondReady);
  equal([secondSaved.album_id,secondSaved.receipt.cover_photo_id],[0,null],'Unassigned album and omitted artwork remain explicit');
  ok(secondSaved.receipt.catalog_track_id!==receipt.catalog_track_id&&secondSaved.receipt.production_track_id!==receipt.production_track_id,'A different intended song cannot inherit the first identities');

  const managerInput=f.manifest({master:f.wav,title:'Manager private upload'}),manager=(await response('start',managerInput,200,{user:12})).session;
  await response('read',ref(manager),404);await response('read',ref(first),404,{user:12});
  equal((await response('list',{},200,{user:12})).items.map(item=>item.session_id),[manager.session_id],'Manager recovery lists only their own private staging');
  const managerReady=await f.upload(manager,{master:f.wav},{user:12});f.execute('DELETE FROM artist_team_members WHERE artist_user_id=11 AND member_user_id=12');
  const revoked=f.snapshot();for(const action of ['read','commit','resume','cancel'])await response(action,ref(managerReady),403,{user:12});equal(f.snapshot(),revoked,'Revocation cannot mutate a previously prepared item');
  f.execute("INSERT INTO artist_team_members VALUES(11,12,'manager')");await response('cancel',ref(manager),200,{user:12});
  f.execute('UPDATE users SET enabled=0 WHERE id=11');const disabled=f.snapshot();await response('commit',ref(first),403);await response('list',{},403);equal(f.snapshot(),disabled,'Current plugin revocation also blocks old completed receipts');f.execute('UPDATE users SET enabled=1 WHERE id=11');

  const missing=(await response('start',f.manifest())).session;
  await response('chunk',{...ref(missing),asset_key:'master',chunk_index:0},200,{bytes:f.files.master.subarray(0,65536)});
  fs.unlinkSync(path.join(f.directory(missing),'master.part'));
  const missingList=(await response('list',{batch_id:missing.batch_id})).items[0];equal([missingList.status,missingList.restart_required,missingList.can_commit],['paused',true,false],'List does not advertise lost acknowledged storage as usable');
  const missingRead=(await response('read',ref(missing))).session;equal(missingRead.assets[0].received_bytes,65536,'Lost bytes remain acknowledged history and are not invented');
  await response('resume',ref(missing),409);await response('commit',ref(missing),409);await response('cancel',ref(missing));

  f.configure({music_intake_chunk_bytes:131072});const largeInput=f.manifest({chunkBytes:131072});const large=(await response('start',largeInput)).session;f.configure({});
  const smallerHost=await response('start',largeInput);equal([smallerHost.replayed,smallerHost.session.session_id,smallerHost.session.assets[0].chunk_bytes,smallerHost.session.restart_required],[true,large.session_id,131072,true],'A smaller host limit never reinterprets the original identity or chunk boundaries');
  await response('resume',ref(large),409);await response('start',f.manifest({chunkBytes:131072}),409);await response('cancel',ref(large));
  const albumGone=(await response('start',f.manifest())).session;f.execute('UPDATE artist_catalog_albums_v181 SET workspace_id=2 WHERE id=1');
  const albumRead=(await response('read',ref(albumGone))).session;equal([albumRead.status,albumRead.restart_required],['paused',true],'A removed original album cannot silently become unassigned');await response('resume',ref(albumGone),422);await response('cancel',ref(albumGone));f.execute('UPDATE artist_catalog_albums_v181 SET workspace_id=1 WHERE id=1');

  for(const role of ['master','artwork']){
    const bytes=Buffer.from('Not a supported media file'),invalidInput=f.manifest(role==='master'?{master:bytes}:{master:f.wav,artwork:bytes});
    const invalid=(await response('start',invalidInput)).session;
    if(role==='artwork')await f.upload({...invalid,assets:invalid.assets.filter(asset=>asset.key==='master')},{master:f.wav});
    await response('chunk',{...ref(invalid),asset_key:role,chunk_index:0},422,{bytes});
    equal((await response('read',ref(invalid))).session.can_commit,false,'A matching '+role+' fingerprint cannot bypass actual media validation');await response('cancel',ref(invalid));
  }

  const expiringInput=f.manifest(),expiring=(await response('start',expiringInput)).session;
  f.execute('UPDATE music_intake_sessions_v1 SET expires_at=? WHERE session_id=?',[Math.floor(Date.now()/1000)-1,expiring.session_id]);
  equal((await response('read',ref(expiring))).session.status,'expired','An unfinished upload has an absolute expiry');await response('resume',ref(expiring),410);await response('commit',ref(expiring),410);
  const expiredReplay=await response('start',expiringInput);equal([expiredReplay.replayed,expiredReplay.session.session_id,expiredReplay.session.status],[true,expiring.session_id,'expired'],'An expired UUID remains a tombstone, never a new upload');
  f.execute('UPDATE music_intake_sessions_v1 SET expires_at=? WHERE session_id=?',[1,first.session_id]);equal((await response('read',ref(first))).session.status,'committed','Completed receipts survive staging lease expiry');
  const cancelledInput=f.manifest(),cancelled=(await response('start',cancelledInput)).session;await response('cancel',ref(cancelled));const cancelledReplay=await response('start',cancelledInput);equal([cancelledReplay.replayed,cancelledReplay.session.status],[true,'cancelled'],'Cancelled item identity cannot produce a fresh song');

  const batch=randomUUID(),paging=[];
  for(let index=0;index<30;index++)paging.push((await f.start(f.manifest({master:f.wav,batch_id:batch,title:'Queue song '+index}))).session);
  await response('start',f.manifest({master:f.wav,batch_id:batch}),429);
  const page1=await response('list',{batch_id:batch}),page2=await response('list',{batch_id:batch,after:page1.pagination.next_after});
  equal([page1.items.length,page2.items.length,page1.pagination.has_more,page2.pagination.has_more],[25,5,true,false],'Recovery pages are bounded and have a real continuation');
  equal([...page1.items,...page2.items].map(item=>item.session_id),paging.map(item=>item.session_id),'Stable pagination returns every intended item exactly once');
  for(const fields of [{after:'1'},{after:-1},{batch_id:'not-a-batch'},{limit:100}])await response('list',fields,422);
  const beforeStatus=f.coreSnapshot();await response('list');for(const session of paging.slice(0,3))await response('read',ref(session));equal(f.coreSnapshot(),beforeStatus,'Rediscovery never saves or mutates catalog songs');
  for(const session of paging)await f.checked(f.request('cancel',ref(session)));

  const completedBeforeChange=f.query('SELECT receipt_json FROM music_intake_sessions_v1 WHERE session_id=?',[first.session_id])[0].receipt_json;
  const canonicalChange=f.canonicalInput(receipt.catalog_track_id,{title:'Later title retained',description:'Private later edit',visibility:'admin',is_published:0});
  const update=await f.stem.postJson('/api/music-song-metadata-v1.php',{workspace_id:1,action:'save',...canonicalChange});equal(update.status,200,'The existing canonical editor can later change the saved song: '+await update.text());
  const afterEdit=f.snapshot();await response('commit',ref(first));equal(f.snapshot(),afterEdit,'An old upload replay cannot overwrite later metadata');
  equal(f.query('SELECT receipt_json FROM music_intake_sessions_v1 WHERE session_id=?',[first.session_id])[0].receipt_json,completedBeforeChange,'Stored completion evidence is immutable');
  fs.unlinkSync(path.join(f.root,catalog.audio_path));const unavailableMaster=(await response('read',ref(first))).session.receipt;
  equal(unavailableMaster.availability.master,false,'Current master availability is reported honestly');
  f.execute('DELETE FROM artist_catalog_tracks_v181 WHERE id=?',[receipt.catalog_track_id]);const deleted=f.snapshot();
  const gone=(await response('commit',ref(first))).session.receipt;equal([gone.catalog_track_id,gone.availability.catalog,gone.editor_url,gone.studio_url,gone.project_import_url],[receipt.catalog_track_id,false,null,null,null],'Deleted song retains original identity with no unusable actions');
  equal(f.snapshot(),deleted,'Completed retry cannot recreate a deleted catalog song');
  console.log(`MUSIC_INTAKE_API_V1=PASS ${checks} checks; actual JSON/multipart controllers, canonical metadata/files, reviewed v79 association, authority and immutable retries; zero skips`);
}finally{f.close();}
