import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {createHash} from 'node:crypto';
import {startMusicIntakeAuthorityFixture} from './music-intake-authority-fixture-v1.mjs';

let checks=0;
const equal=(actual,expected,label)=>{assert.deepEqual(actual,expected,label);checks++;};
const check=(condition,label)=>{assert.ok(condition,label);checks++;};
const f=await startMusicIntakeAuthorityFixture();
try{
  const denied=async(promise,label)=>{
    const result=await promise;
    equal(result.status,403,`${label}: ${JSON.stringify(result.data)}\n${f.logs}`);
    equal(result.data.code,'permission_denied',`${label}: stable permission error`);
    check(!['session','items','workspace','receipt'].some(key=>key in result.data),`${label}: no private projection`);
    return result;
  };
  const html=async(route,status,privateText,label,options)=>{
    const response=await f.get(route,options);const body=await response.text();
    equal(response.status,status,`${label}: ${body.slice(0,200)}\n${f.logs}`);
    if(status===200)check(body.includes(privateText),`${label}: actual private fixture content is present`);
    else check(!body.includes(privateText)&&!body.includes('data-config=')&&!body.includes('window.STONEFELLOW_BROWSER_ZIP'),`${label}: no private page/config`);
  };
  const seam=label=>{
    const observed=f.fired();
    check(observed.independent_connection&&observed.committed&&observed.primary_in_transaction,`${label}: independent grant deletion committed during the request`);
    check(observed.before_sql.startsWith('SELECT id FROM artist_workspaces_v181 WHERE id=?'),`${label}: mutation authority is checked after the boundary`);
    equal(f.query("SELECT permission_key FROM role_permissions WHERE role='artist' AND permission_key='account.access'"),[],`${label}: deletion survives the rejected caller transaction`);
  };

  const song=f.query('SELECT title FROM tracks WHERE id=42')[0].title;
  await html('/music-intake.php?workspace=1',200,'First album','Authorized owner intake page');
  await html('/music-project-import.php?workspace=1&track=10',200,song,'Authorized owner project page');
  await html('/music-project-import.php?workspace=1&source_track=42',200,song,'Authorized legacy project route');
  await html('/music-intake.php?workspace=1',200,'First album','Authorized workspace manager',{user:12});
  equal((await f.request('probe',{}, {user:13})).status,403,'Production-only membership does not gain song intake');
  equal((await f.request('probe',{}, {user:14})).status,403,'Another workspace owner does not gain song intake');
  equal(f.run("echo has_permission('tracks.manage',current_user())?'yes':'no';"),'no','Canonical account grant does not grant global track management');

  for(const [boundary,route,privateText] of [
    ['intake-page','/music-intake.php?workspace=1','First album'],
    ['project-page','/music-project-import.php?workspace=1&track=10',song],
    ['project-page','/music-project-import.php?workspace=1&source_track=42',song],
  ]){
    const rows=f.authoritySnapshot();const files=f.hashes(path.join(f.root,'uploads'));
    f.arm('artist',boundary);
    await html(route,403,privateText,'Account revoked during private native page collection '+route);
    const observed=f.fired();
    check(observed.independent_connection&&observed.committed&&!observed.primary_in_transaction&&observed.boundary===boundary,'Page collection sees an independently committed grant change after its initial scope');
    equal(f.authoritySnapshot(),rows,'Late page rejection changes no private or canonical rows');
    equal(f.hashes(path.join(f.root,'uploads')),files,'Late page rejection changes no stored file');f.grant();
  }

  const intended=f.manifest({title:'Permission boundary song',artwork:f.files.artwork,project:f.files.project});
  const started=await f.start(intended);
  const ready=await f.upload(started.session);
  check(ready.can_commit,'Actual multipart master and artwork reach ready state');
  const stage=f.hashes(f.directory(ready));
  check(Object.keys(stage).some(key=>key==='master.part')&&Object.keys(stage).some(key=>key==='artwork.part'),'Both original staged files exist');
  const beforeDenied=f.authoritySnapshot();const publicBeforeDenied=f.hashes(path.join(f.root,'uploads'));
  f.revoke();
  await html('/music-intake.php?workspace=1',403,'First album','Revoked account intake page');
  await html('/music-project-import.php?workspace=1&track=10',403,song,'Revoked account project page');
  await html('/music-project-import.php?workspace=1&source_track=42',403,song,'Revoked account legacy project route');
  await denied(f.request('probe'),'Revoked account probe');
  await denied(f.request('list'),'Revoked account saved-intake list');
  for(const action of ['read','pause','resume','cancel','commit'])await denied(f.request(action,{session_id:ready.session_id}),`Revoked account ${action}`);
  await denied(f.request('start',intended),'Revoked account exact start replay');
  await denied(f.chunk(ready,'master',0,f.files.master.subarray(0,ready.assets[0].chunk_bytes)),'Revoked account exact chunk replay');
  const stemDenied=await f.stem.request({workspace_id:1,track_id:42,upload_id:'a'.repeat(32)},'probe');
  equal(stemDenied.status,403,'Existing v79 recovery also rejects the canonical revoked account grant');
  equal(f.authoritySnapshot(),beforeDenied,'Denied routes do not mutate saved sessions or canonical catalog');
  equal(f.hashes(f.directory(ready)),stage,'Denied routes preserve the original staged bytes');
  equal(f.hashes(path.join(f.root,'uploads')),publicBeforeDenied,'Denied routes create no public assets');

  f.grant();
  const restored=(await f.checked(f.request('read',{session_id:ready.session_id}))).session;
  equal(restored.session_id,ready.session_id,'Reauthorized read preserves the original session');
  check(restored.can_commit,'Reauthorized read retains completed file evidence');
  equal((await f.checked(f.request('start',intended))).session.session_id,ready.session_id,'Exact start retry recovers the original item after account restoration');

  const beforeLateStart=f.authoritySnapshot();
  const lateManifest=f.manifest({title:'Rejected late start'});
  f.arm();
  await denied(f.request('start',lateManifest),'Account revoked after API acceptance, before start transaction authority');
  seam('Late start');
  equal(f.authoritySnapshot(),beforeLateStart,'Late start rollback creates no session, catalog, or receipt');
  f.grant();
  const resumedStart=await f.start(lateManifest);
  equal(resumedStart.replayed,false,'Authorized retry creates the previously rejected item once');
  const resumedStartRetry=await f.start(lateManifest);
  equal(resumedStartRetry.session.session_id,resumedStart.session.session_id,'Second exact start returns the same item');
  equal(resumedStartRetry.replayed,true,'Second exact start is a retained replay');

  const beforeLateCommit=f.authoritySnapshot();const uploadsBefore=f.hashes(path.join(f.root,'uploads'));
  f.arm();
  await denied(f.request('commit',{session_id:ready.session_id}),'Account revoked after API acceptance, before canonical song write');
  seam('Late commit');
  equal(f.authoritySnapshot(),beforeLateCommit,'Late commit rollback changes no catalog, metadata, receipt, or intake rows');
  // Canonical staging copies initialize these exact static deny-all guards
  // before the transaction. Their presence is allowed, never arbitrary media.
  const expectedFiles={...uploadsBefore};
  for(const relative of ['artist-media/.htaccess','artist-music/.htaccess']){
    const content=fs.readFileSync(path.join(f.root,'uploads',relative),'utf8');
    equal(content,'Require all denied\nDeny from all\n','Late commit retains only the canonical deny-all control at '+relative);
    expectedFiles[relative]=createHash('sha256').update(content).digest('hex');
  }
  equal(f.hashes(path.join(f.root,'uploads')),expectedFiles,'Late commit adds only the two exact storage guards; every media file is unchanged');
  equal(f.hashes(f.directory(ready)),stage,'Late commit keeps original master/artwork for explicit retry');
  f.grant();
  const committed=await f.commit(ready);
  equal(committed.status,'committed','Authorized retry commits the preserved original item');
  check(committed.receipt?.catalog_track_id>0,'Authorized retry returns the canonical song receipt');
  const afterCommit=f.authoritySnapshot();const committedFiles=f.hashes(path.join(f.root,'uploads'));
  const replay=await f.checked(f.request('commit',{session_id:ready.session_id}));
  equal(replay.session.receipt,committed.receipt,'Exact commit retry preserves the canonical song identity');
  equal(f.authoritySnapshot(),afterCommit,'Exact commit retry adds no duplicate song, metadata, or receipt');
  equal(f.hashes(path.join(f.root,'uploads')),committedFiles,'Exact commit retry adds no duplicate media');
  f.revoke();
  await denied(f.request('read',{session_id:ready.session_id}),'Revoked account retained committed read');
  await denied(f.request('commit',{session_id:ready.session_id}),'Revoked account retained commit replay');
  equal(f.authoritySnapshot(),afterCommit,'Denied retained replay never deletes or recreates the committed song');
  f.grant();
  equal((await f.checked(f.request('read',{session_id:ready.session_id}))).session.receipt,committed.receipt,'Reauthorized retained read recovers the exact original receipt');
  console.log(`Music intake account authority HTTP: ${checks} checks passed; zero skips; PHP ${f.run('echo PHP_VERSION;')}.`);
}finally{f.close();}
