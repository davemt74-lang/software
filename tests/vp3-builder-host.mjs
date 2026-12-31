// Run from the VP3 checkout with Node 24, PHP SQLite and FFmpeg.
import {startVp3BuilderFixture} from './vp3-builder-fixture.mjs';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {randomBytes,createHash} from 'node:crypto';

const f=await startVp3BuilderFixture();
const url=f.base+f.endpoint;
const hash=b=>createHash('sha256').update(b).digest('hex');
const api=async (op,body,status=200,opts={})=>{
  const response=await fetch((opts.url??url)+'&op='+op,{method:body?'POST':'GET',
    headers:{...f.headers,'Content-Type':'application/json',...opts.headers},body:body?JSON.stringify(body):undefined});
  const result=await f.json(response);
  assert.equal(response.status,status,op+' '+response.status+' '+JSON.stringify(result).slice(0,180));
  assert.match(response.headers.get('cache-control'),/no-store/);
  assert.match(response.headers.get('content-security-policy'),/form-action 'none'/);
  assert(!JSON.stringify(result).includes(f.root));
  return result;
};
const create=async(opts={})=>(await api('create',{request:randomBytes(16).toString('hex'),kind:'single',title:'Studio check'},200,opts)).draft;
const revision=d=>({id:d.id,rev:d.rev});
const load=async (d,ref='track-10',status=200)=>(await api('import',{...revision(d),name:'Local recording',ref},status)).draft;
const prepare=async (d,status=200)=>(await api('prepare',{...revision(d),source:d.tracks[0].source},status)).draft;
const manager={headers:{'X-User':'12'}};
try {
  await api('list',null,401,{headers:{'X-User':'0'}});
  for(const headers of [{'X-User':'13'},{'X-User':'14'},{'X-Participant':'1'},{'X-Test-Account-Denied':'1'}])
    await api('list',null,403,{headers});
  await api('list',null,403,{url:url.replace('workspace=1','workspace=2')});
  await api('list',null,422,{url:url+'&workspace=1'});
  await api('list',null,422,{url:url+'&workspace[]=2'});
  await api('list',null,404,{url:url+'&release=album-99'});
  await api('create',{},403,{headers:{'X-VP3-Builder':'different'}});
  assert.equal((await api('list',null,200,manager)).publish,false);
  const shared=await create(manager);
  await api('build',{...revision(shared)},403,manager);
  await api('freeze',{...revision(shared)},403,manager);
  const view=await api('open&id='+shared.id,null);
  assert.equal(view.draft.title,shared.title);
  const page=await fetch(f.base+f.page+'&release=album-1',{headers:f.headers});
  assert.equal(page.status,200);
  const html=await page.text();
  assert.match(html,/VP3 Builder/);
  assert.match(html,/data-member-header/);
  assert.match(html,/id="chatSidebar"/);
  assert.match(html,/chat\.css\?v=/);
  assert.match(html,/id="vp3-builder"/);
  const csp=page.headers.get('content-security-policy');
  assert.match(csp,/script-src 'self'/);
  assert(!csp.includes('unsafe-inline'));
  assert.match(csp,/form-action 'self'/);
  assert.match(page.headers.get('cache-control'),/no-store/);
  const library=await api('library',null);
  assert.equal(library.items.length,1);
  assert.equal(library.items[0].release,'album-1');
  assert.equal(library.items[0].eligible,true);
  f.execute('ALTER TABLE release_plans ADD COLUMN title TEXT');
  f.execute('ALTER TABLE release_items ADD COLUMN track_id INTEGER');
  f.execute('ALTER TABLE release_items ADD COLUMN release_id INTEGER');
  f.execute("INSERT INTO release_plans(id,workspace_id,title) VALUES(5,1,'Release test'),(6,2,'Other artist')");
  f.execute('INSERT INTO release_items(id,workspace_id,track_id,release_id) VALUES(9,1,42,5)');
  const selected=await api('library',null,200,{url:url+'&release=release-5'});
  assert.equal(selected.items[0].release,'release-5');
  await api('library',null,404,{url:url+'&release=release-6'});
  const libraryPage=await fetch(f.base+'/music-library.php?workspace=1&tab=albums',{headers:f.headers});
  assert.equal(libraryPage.status,200);
  assert.match(await libraryPage.text(),/vp3-builder\.php\?workspace=1&amp;release=album-1/);
  const intakePage=await fetch(f.base+'/music-intake.php?workspace=1',{headers:f.headers});
  assert.equal(intakePage.status,200);
  assert.match(await intakePage.text(),/vp3-builder\.php\?workspace=1/);
  await load(shared,'track-20',409);
  await load(shared,'https://invalid.example/song.wav',422);

  // Masking a protected header with a WAV extension must not commit a public song.
  for(const magic of ['VP3M','VP3P','VP3B','VP3L']){
    const master=Buffer.from(f.wav);
    master.write(magic);
    const {session}=await f.start(f.manifest({master}));
    const result=await f.chunk(session,'master',0,master);
    assert.equal(result.status,422,JSON.stringify(result.data));
    assert.match(result.data.error,/protected/i);
  }
  f.execute('CREATE TABLE music_provider_publications_v1(workspace_id INTEGER,asset_id TEXT,audio_sha256 TEXT)');
  const asset=f.query('SELECT * FROM music_assets_v1 WHERE workspace_id=1')[0];
  f.execute('INSERT INTO music_provider_publications_v1 VALUES(1,?,?)',[asset.asset_id,asset.sha256]);
  assert.equal((await api('library',null)).items[0].eligible,false);
  await load(shared,'track-10',409);
  f.execute('DELETE FROM music_provider_publications_v1');
  const local=path.join(f.root,asset.stored_path);
  const preserved=Buffer.from(f.audio);
  preserved[44]=1;
  fs.writeFileSync(local,preserved);
  await load(shared,'track-10',409);
  fs.unlinkSync(local);
  fs.writeFileSync(path.join(f.storage,'outside.wav'),f.audio);
  fs.symlinkSync(path.join(f.storage,'outside.wav'),local);
  await load(shared,'track-10',409);
  fs.unlinkSync(local);
  fs.writeFileSync(local,f.audio);
  const d=await load(shared);
  f.execute('INSERT INTO track_credits(workspace_id,track_id) VALUES(1,42)');
  await prepare(d,409);
  f.execute('DELETE FROM track_credits WHERE track_id=42');
  f.execute('CREATE TABLE music_folder_files_v1(workspace_id INTEGER,user_id INTEGER,item_id TEXT,catalog_id INTEGER,digest TEXT)');
  f.execute('INSERT INTO music_folder_files_v1 VALUES(1,11,?,10,?)',['folder-item',asset.sha256]);
  await prepare(d,409);
  const takeId='7e7088e2-dc6c-4954-be96-2965454b6bdd';
  const stored='/uploads/artist-music/1/take.wav';
  fs.writeFileSync(path.join(f.root,stored),preserved);
  f.execute('INSERT INTO music_assets_v1(asset_id,workspace_id,recording_id,stored_path,source_fingerprint,sha256,byte_size,created_at) VALUES(?,1,?,?,?,?,?,CURRENT_TIMESTAMP)',
    [takeId,asset.recording_id,stored,hash(stored),hash(preserved),preserved.length]);
  const takeRef='take-'+takeId;
  assert((await api('library',null)).items.some(i=>i.id===takeRef && i.eligible && !i.release));
  const previous=await load(await create(),takeRef);
  assert.equal(previous.files[previous.tracks[0].source].digest,hash(preserved));
  f.execute('DELETE FROM music_assets_v1 WHERE asset_id=?',[takeId]);
  await prepare(previous,409);

  const stemPath='/uploads/stems/track-42/recording/bass.wav';
  fs.mkdirSync(path.dirname(path.join(f.root,stemPath)),{recursive:true});
  fs.writeFileSync(path.join(f.root,stemPath),f.audio);
  f.execute("INSERT INTO track_projects(id,workspace_id,track_id,project_name) VALUES(7,1,42,'Session')");
  for(let i=0;i<17;i++){
    f.execute('INSERT INTO track_stems(workspace_id,track_id,project_id,stem_role,file_path,is_active) VALUES(1,42,7,?,?,?)',
      [i===16?'Hidden return':'Stem '+i,i===16?'':stemPath,i===16?0:1]);
  }
  const mix=await load(await create());
  const sid=mix.tracks[0].source;
  const inventory=mix.sources[sid].parts;
  assert.equal(inventory.length,17);
  assert(inventory.every(p=>p.origin==='unknown'));
  assert.equal(inventory[16].role,'Hidden return');
  const omitted=structuredClone(mix);
  omitted.sources[sid].parts.pop();
  await api('save',{...revision(mix),edit:omitted},422);
  const changed=structuredClone(mix);
  changed.sources[sid].parts[0].role='Wrong stem';
  await api('save',{...revision(mix),edit:changed},409);
  const ready=await prepare(mix);
  const approved={[sid]:ready.files[sid].preview.digest};
  const {draft:review}=await api('build',{...revision(ready),rights:true,approved});
  const freeze={...revision(review),digest:review.candidate.digest,confirm:true};
  f.execute("UPDATE track_stems SET plugin_chain_json='[{}]' WHERE is_active=0");
  await api('freeze',freeze,409);
  f.execute('UPDATE track_stems SET plugin_chain_json=NULL WHERE is_active=0');
  const {draft:frozen}=await api('freeze',freeze);
  const access='file&id='+frozen.id+'&edition='+frozen.editions[0].edition+'&name=secret';
  await api(access,null,403,manager);
  fs.unlinkSync(path.join(f.root,stemPath));
  await prepare(frozen,409);
  f.execute('DELETE FROM artist_team_members WHERE member_user_id=12');
  await api('open&id='+frozen.id,null,403,manager);
  const file=await fetch(url+'&op='+access.replace('secret','media.vp3'),{headers:f.headers});
  assert.equal(file.status,200);
  assert.equal(hash(Buffer.from(await file.arrayBuffer())),freeze.digest);
  assert.deepEqual(fs.readFileSync(local),f.audio);
  console.log('VP3_BUILDER_HOST=PASS permissions, release, protected intake, selected takes, folder, provider, credits, 17 parts, hidden return, freeze and immutable download');
} finally {f.close();}
