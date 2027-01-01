import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import {execFileSync} from 'node:child_process';
import {startMusicIntakeFixture,intakeDescriptor} from './music-intake-fixture-v1.mjs';

const f=await startMusicIntakeFixture();
try {
  for(const file of ['api/music-folder-v1.php','includes/music-folder-v1.php','includes/main-feed-v1.php','includes/schema-metadata.php','includes/cloud-alert-wake-v1.php',
    'includes/owner-alert-events-v3.php','includes/main-feed-push-sources-v2.php','includes/private-alert-policy-r7.php','includes/alert-targets-v4.php']){
    fs.copyFileSync(file,path.join(f.root,file));
  }
  const route=f.base+'/api/music-folder-v1.php';
  const request=async(action,params={},key=null,status=200,bytes=null,user=11)=>{
    const body=new FormData();
    const headers=key?{'X-User':'0','X-VP3-Music-Key':key}:{'X-User':String(user),Cookie:f.cookie};
    for(const [k,v] of Object.entries({action,...(!key?{csrf_token:f.csrf,owner:user,workspace:1}:{}),...params}))body.set(k,v);
    if(bytes)body.set('chunk',new Blob([bytes]),'chunk.part');
    const res=await fetch(route,{method:'POST',headers,body});
    const text=await res.text();
    assert.equal(res.status,status,action+' '+text.slice(0,280));
    return JSON.parse(text);
  };
  await request('status',{},null,503);
  f.run("require dirname($argv[1]).'/music-folder-v1.php';music_folder_schema_v1(db());music_folder_schema_v1(db());");
  f.run("db()->exec('CREATE TABLE IF NOT EXISTS chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER,is_shared INTEGER); CREATE TABLE IF NOT EXISTS chat_messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,user_id INTEGER,role TEXT,message TEXT,context_json TEXT,created_at TEXT)');");
  await request('connect',{csrf_token:'wrong'},null,419);
  await request('connect',{owner:12},null,403);
  await request('connect',{workspace:2},null,403);
  await request('connect',{},null,403,null,13);
  const expired=(await request('connect')).code;
  f.run('db()->exec("UPDATE music_folder_links_v1 SET code_until=0");');
  await request('pair',{},expired,401);
  const old=(await request('connect')).code;
  const {code}=await request('connect');
  await request('pair',{},old,401);
  const {token}=await request('pair',{},code);
  assert.match(token,/^[0-9a-f]{64}$/);
  await request('pair',{},code,401);
  await request('disconnect',{},token,403);
  await request('review',{},token,403);
  assert.equal((await request('probe',{},token)).chunk_bytes,65536);
  const bytes=f.files.master;
  const sha256=createHash('sha256').update(bytes).digest('hex');
  const descriptor=intakeDescriptor('master','Morning song.wav',bytes);
  const start={...descriptor,sha256,workspace:2,is_published:1};
  await request('start',{...start,name:'../Outside.wav'},token,422);
  await request('start',{...start,name:'test.txt'},token,422);
  await request('start',{...start,chunk_bytes:1},token,409);
  await request('start',{...start,size:999999999},token,413);
  const countBefore=f.query('SELECT * FROM artist_catalog_tracks_v181').length;
  const wrong='a'.repeat(64);
  const bad=(await request('start',{...start,sha256:wrong},token)).session_id;
  for(let i=0;i*65536<bytes.length;i++){
    await request('chunk',{session_id:bad,sha256:wrong,chunk_index:i},token,200,bytes.subarray(i*65536,(i+1)*65536));
  }
  await request('commit',{session_id:bad,sha256:wrong},token,409);
  assert.equal(f.query('SELECT * FROM artist_catalog_tracks_v181').length,countBefore);
  assert.equal(f.query('SELECT * FROM chat_messages').length,0);
  console.log('FOLDER_MISMATCH_ROLLBACK=PASS');
  const browserUpload=await f.start();
  await request('chunk',{session_id:browserUpload.session.session_id,chunk_index:0,sha256},token,404,bytes.subarray(0,65536));
  const {session_id}=await request('start',start,token);
  const upload={session_id,sha256};
  await request('chunk',{...upload,chunk_index:0},token,200,bytes.subarray(0,65536));
  assert.equal((await request('start',start,token)).received,1);
  await request('pause');
  await request('commit',upload,token,423);
  await request('resume');
  for(let i=1;i*65536<bytes.length;i++){
    await request('chunk',{...upload,chunk_index:i},token,200,bytes.subarray(i*65536,(i+1)*65536));
  }
  await request('commit',{...upload,sha256:'0'.repeat(64)},token,404);
  assert.equal((await request('commit',upload,token)).complete,true);
  assert.equal((await request('commit',upload,token)).complete,true);
  assert.equal((await request('start',{...start,name:'Renamed.wav'},token)).complete,true);
  assert.equal(f.query('SELECT * FROM chat_conversations').length,0);
  f.run("db()->exec('INSERT INTO chat_conversations(id,user_id,is_shared) VALUES(1,11,1),(2,11,0),(3,12,0)');");
  await request('probe',{},token);
  await request('finish',{state:'ok'},token);
  const rows=f.query('SELECT * FROM chat_messages');
  assert.equal(rows.length,1);
  assert.equal(Number(rows[0].conversation_id),2);
  assert.equal(JSON.parse(rows[0].context_json).source,'music_folder_review_v1');
  assert.ok(!JSON.stringify(rows).includes('Morning song'));
  const card={message:rows[0].id,conversation:2};
  const view=await request('review',card);
  assert.equal(view.title,'Morning song');
  assert.equal(view.workspace_id,1);
  assert.equal(view.published,false);
  assert.equal(view.reviewed,false);
  await request('review',{...card,conversation:1},null,404);
  await request('review',card,null,404,null,12);
  if(process.env.MUSIC_FOLDER_BROWSER){
    const engine=(await import('playwright'))[process.env.MUSIC_FOLDER_BROWSER];
    const browser=await engine.launch({headless:true,executablePath:process.env.MUSIC_FOLDER_BROWSER==='chromium'?process.env.CHROME_EXECUTABLE_PATH:undefined});
    try {
      const context=await browser.newContext({viewport:{width:390,height:844},extraHTTPHeaders:{'X-User':'11'}});
      const [name,value]=f.cookie.split('=');
      await context.addCookies([{url:f.base,name,value}]);
      const page=await context.newPage();
      page.setDefaultTimeout(6000);
      const errors=[];
      page.on('pageerror',error=>errors.push(error.message));
      await page.goto(f.base+'/music-library.php?workspace=1');
      assert.equal(await page.locator('.ml-bar').count(),0);
      assert.equal(await page.getByRole('link',{name:/Workspace Home|Team Messages|Missing files/}).count(),0);
      const open=page.getByRole('button',{name:'Map folder on computer'});
      await open.click();
      await page.getByRole('button',{name:'Pause uploads'}).click();
      await page.getByRole('button',{name:'Resume uploads'}).click();
      await page.getByRole('button',{name:'Pause uploads'}).waitFor();
      assert.equal(await page.locator('#musicFolder').evaluate(el=>el.scrollWidth<=el.clientWidth+1),true);
      if(process.env.FOLDER_SCREENSHOTS)await page.screenshot({path:process.env.FOLDER_SCREENSHOTS+'/folder.png'});
      await page.keyboard.press('Escape');
      await page.setViewportSize({width:1440,height:900});
      if(process.env.FOLDER_SCREENSHOTS)await page.screenshot({path:process.env.FOLDER_SCREENSHOTS+'/library.png'});
      f.run("db()->exec(\"INSERT INTO artist_team_members VALUES (14,11,'manager')\");");
      await page.reload();
      assert.equal(await page.locator('.ml-bar select option').count(),2);
      await page.locator('.ml-bar select').selectOption('2');
      await page.waitForURL('**/music-library.php?workspace=2*');
      assert.equal(await page.locator('#musicFolder').getAttribute('data-workspace'),'2');
      await open.click();
      await page.getByRole('button',{name:'Create connection code'}).click();
      await page.locator('#musicFolder input').waitFor();
      await page.keyboard.press('Escape');
      // A native dialog queues its close event after Escape. Observe completion without logging the code.
      await page.waitForFunction(()=>{
        const dialog=document.querySelector('#musicFolder');
        return !dialog.open&&dialog.querySelector('input').value.length===0;
      });
      // Use the production chat renderer with a minimal history transport and the actual stored message.
      fs.copyFileSync('chat.js',path.join(f.root,'chat.js'));
      const cfg={userId:11,agentId:0,endpoint:'/api/chat.php',csrf:f.csrf,initialConversationId:2,initialView:'chat'};
      fs.writeFileSync(path.join(f.root,'chat.php'),`<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="chat.css"><style>.chat-app{grid-template-columns:minmax(0,1fr)}</style></head>
        <body><div class="chat-app"><main class="chat-main"><nav hidden><button id="newChatButton">New</button><div id="chatHistory"></div></nav>
        <section id="chatThread" class="chat-thread"><div id="chatWelcome" hidden></div></section>
        <div class="chat-composer-shell"><form class="chat-composer" id="chatForm"><textarea id="chatInput"></textarea><button id="chatSend"></button></form></div>
        </main></div><script>window.STONEFELLOW_CHAT=${JSON.stringify(cfg)};</script><script src="chat.js"></script></body></html>`);
      await page.route('**/api/chat.php',r=>r.fulfill({json:{ok:true,conversation:{id:2},conversation_id:2,conversations:[],messages:rows}}));
      await page.goto(f.base+'/chat.php');
      const review=page.getByRole('link',{name:'Review song'});
      await review.waitFor();
      const song=page.locator('.music-folder-card strong');
      await song.waitFor({state:'visible'});
      assert.equal(await song.textContent(),'Morning song');
      assert.ok((await review.getAttribute('href')).endsWith('/music-library.php?workspace=1&tab=tracks&edit='+view.track_id+'#editor'));
      if(process.env.FOLDER_SCREENSHOTS)await page.screenshot({path:process.env.FOLDER_SCREENSHOTS+'/card.png'});
      await page.getByRole('button',{name:'Mark reviewed'}).click();
      await page.getByRole('link',{name:'Open song'}).click();
      await page.locator('#editor').waitFor();
      assert.deepEqual(errors,[]);
      console.log('MUSIC_FOLDER_BROWSER=PASS');
    } finally {await browser.close();}
  }
  assert.equal((await request('reviewed',card)).reviewed,true);
  assert.equal((await request('review',card)).reviewed,true);
  assert.equal((await request('status')).uploads,1);
  await request('disconnect');
  await request('probe',{},token,401);
  assert.equal((await request('status')).connected,false);
  assert.equal((await request('review',card)).published,false);
  const reconnect=(await request('connect')).code;
  const next=(await request('pair',{},reconnect)).token;
  if(process.env.MUSIC_FOLDER_PWSH){
    const local=path.join(f.root,'local');
    fs.mkdirSync(path.join(local,'subfolder'),{recursive:true});
    const write=(name,content,old=true)=>{
      const file=path.join(local,name);
      fs.writeFileSync(file,content);
      if(old)fs.utimesSync(file,1000,1000);
    };
    write('old.wav',bytes);
    write('subfolder/other.mp3',f.mp3);
    write('private.txt',f.mp3);
    const ps=command=>execFileSync(process.env.MUSIC_FOLDER_PWSH,['-NoProfile','-NonInteractive','-Command',`
      . ./assets/music/VP3-Music-Folder.ps1
      $folder=$env:LOCAL_FIXTURE
      $index=Join-Path $folder 'index.txt'
      $link=@{Api=$env:FIXTURE_API; Key=$env:FIXTURE_KEY}
      ${command}`],{encoding:'utf8',env:{...process.env,LOCAL_FIXTURE:local,FIXTURE_API:route,FIXTURE_KEY:next}});
    ps('$seen=@{}; foreach($file in Get-MusicFiles $folder){$seen[(Get-MusicStamp $file)]=$true};Save-MusicIndex $seen $index');
    const scan=()=>ps('Invoke-MusicScan $link $folder $index');
    scan();
    assert.equal((await request('status')).uploads,1);
    write('Open mix.mp3',f.mp3,false);
    scan();
    assert.equal((await request('status')).uploads,1);
    write('Lumière.mp3',f.mp3);
    const log=scan();
    assert.equal((await request('status')).uploads,2,log);
    fs.renameSync(path.join(local,'Lumière.mp3'),path.join(local,'new name.mp3'));
    scan();
    assert.equal((await request('status')).uploads,2);
    assert.equal(f.query('SELECT * FROM chat_messages').length,2);
    assert.ok(f.query('SELECT title FROM artist_catalog_tracks_v181').some(row=>row.title==='Lumière'));
    console.log('MUSIC_FOLDER_POWERSHELL_SCAN=PASS');
  }
  const manager=(await request('connect',{},null,200,null,12)).code;
  const managerKey=(await request('pair',{},manager)).token;
  f.run('db()->exec("DELETE FROM artist_team_members WHERE member_user_id=12");');
  await request('probe',{},managerKey,403);
  f.run('db()->exec("UPDATE users SET is_active=0 WHERE id=11");');
  await request('probe',{},next,403);
  await request('review',card,null,401);
  console.log('MUSIC_FOLDER_API=PASS');
} catch (error) {
  console.error(f.logs.slice(-1100));throw error;
} finally {f.close();}
