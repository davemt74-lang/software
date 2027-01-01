// Isolated local fixture. No real accounts, service credentials, external network or persistent data.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import {localPort} from './fixtures/phone-site-v1.mjs';
import {prepareMainFeedSite} from './fixtures/main-feed-site-v1.mjs';
import {createRequire} from 'node:module';
import {spawn,execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const repo=fileURLToPath(new URL('../',import.meta.url));
const editor=fs.readFileSync(path.join(repo,'chat-home-r7.js'),'utf8');
const PrivateMainFeed=Function(editor+'\nreturn PrivateMainFeed;')();
const scope={owner:'1',agent:'0',thread:'7'};
const grant={source:'phone',actor:'limited-1',origin:'phone-thread',revision:1,enabled:true,authors:['phone','agent','owner']};
const turn={...scope,...grant,id:'turn-1',destination:'7',author:'phone',version:1,text:'hello',title:'PRIVATE',reaction:'PRIVATE'};
const feed=new PrivateMainFeed(scope);
assert.equal(feed.project(turn),false);
assert.ok(feed.channel(grant));
for (const patch of [{owner:'2'},{agent:'1'},{actor:'limited-2'},{source:'home'},{destination:'8'},
    {origin:'other'},{revision:2},{author:'tool'},{version:0},{id:[]},{text:{}}]) {
  assert.equal(feed.project({...turn,...patch}),false);
}
assert.ok(feed.project(turn));
assert.equal(feed.project(turn),false);
assert.deepEqual(feed.visible(),[{source:'phone',id:'turn-1',author:'phone',text:'hello',read:false}]);
feed.markRead();
assert.ok(feed.project({...turn,version:2}));
assert.equal(feed.visible().filter(t=>!t.read).length,0);
assert.ok(feed.project({...turn,author:'agent'}));
assert.ok(feed.project({...turn,author:'owner',version:2}));
assert.equal(feed.project({...turn,author:'agent',version:3}),false);
assert.equal(feed.visible().length,2);
assert.equal(feed.visible().at(-1).author,'owner');
const revoked={...grant,revision:2,enabled:false};
assert.ok(feed.channel(revoked));
assert.equal(feed.channel(grant),false);
assert.equal(feed.project(turn),false);
assert.deepEqual(feed.visible(),[]);
const reopened=new PrivateMainFeed(scope);
assert.ok(reopened.channel(revoked));
assert.equal(reopened.project(turn),false);
assert.ok(reopened.channel({...grant,revision:3}));
assert.equal(reopened.project(turn),false);
assert.ok(reopened.project({...turn,revision:3}));
console.log('PASS scoped projection, retries, read state, takeover, revocation and recovery');

const root=fs.mkdtempSync(path.join(os.tmpdir(),'vp3-chat-home-r7-'));
const endpoints=['chat.php','chat-v236.php','chat-stream-v121.php','phone-chat-reply-v1.php'];
let server,browser,logs='';
try {
  const php=process.env.VP3_PHP_BINARY||'php';
  const site=path.join(root,'site'),sessions=path.join(root,'sessions');
  const owner=prepareMainFeedSite(repo,site,sessions,php,root);
  const sql=query=>execFileSync(php,['-r','$p=new PDO("sqlite:".$argv[1]);$p->exec($argv[2]);echo $p->query("SELECT COUNT(*) FROM chat_messages")->fetchColumn();',
    path.join(root,'data.sqlite'),query],{encoding:'utf8'});
  execFileSync(php,["-r",'require "includes/main-feed-v1.php";vp3_main_feed_install_v1(new PDO("sqlite:".$argv[1]));',path.join(root,"data.sqlite")],{cwd:site});
  const expectedCount=sql(`
    ALTER TABLE chat_conversations ADD COLUMN is_shared INT DEFAULT 0;
    UPDATE chat_messages SET user_id=1 WHERE id=103;
    INSERT INTO chat_messages(id,conversation_id,user_id,role,message) VALUES
      (104,8,1,'user','safe owner'), (105,8,2,'user','other-owner'),
      (106,8,1,'user','</script><script>document.title=111</script>'),
      (107,8,1,'user','Phone owner reply');
    INSERT INTO vp3_paired_phone_owner_replies_v1(phone_message_id,owner_message_id,message)
      VALUES (103,107,'Phone owner reply');`);
  const address='127.0.0.1:'+await localPort();
  server=spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-S',address,'-t',site],{cwd:site});
  for(const pipe of [server.stdout,server.stderr])pipe.on('data',data=>logs+=data);
  const base='http://'+address, home=base+'/chat.php?chat_storage=home';
  for(let i=0;i<80;i++) {
    try { if((await fetch(base+'/health.txt')).status===200)break; } catch {}
    if(i===79)throw new Error(logs.slice(-1200));
    await new Promise(resolve=>setTimeout(resolve,50));
  }
  const headers={Cookie:'PHPSESSID='+owner.session};
  const initial=await fetch(base+'/chat.php',{headers});
  const html=await initial.text();
  assert.match(html,/data-home-draft-r7 href="[^"]*chat.php\?chat_storage=home"/);
  assert.match(html,/data-conversation-row="8" data-main-feed/);
  assert.equal((await fetch(home+'&thread=8',{headers})).status,400);
  assert.equal((await fetch(base+'/chat.php?private_home=1',{headers})).status,400);
  assert.equal((await fetch(home,{method:'POST',headers})).status,400);
  const other=await fetch(home,{headers:{Cookie:'PHPSESSID='+owner.other.session}});
  assert.equal(other.status,503);
  assert.doesNotMatch(await other.text(),/safe owner|Existing Main Feed post|chatInput/);
  assert.equal((await fetch(home,{redirect:'manual'})).ok,false);
  sql('UPDATE chat_conversations SET is_shared=1 WHERE id=8');
  assert.equal((await fetch(home,{headers})).status,503);
  sql('UPDATE chat_conversations SET is_shared=0 WHERE id=8;UPDATE user_agents SET is_active=0 WHERE id=7');
  assert.equal((await fetch(home,{headers})).status,503);
  sql('UPDATE user_agents SET is_active=1 WHERE id=7');
  for(const route of endpoints) {
    for(const [field,extra] of [[{chat_storage:'home'},{}],[{chat_storage:null},{}],
        [{chat_storage:'cloud',storage_destination:'home'},{}],[{}, {'X-VP3-Chat-Storage':'home'}],
        [{private_home:true},{'X-VP3-Chat-Storage':'cloud'}],[{home_storage:['home']},{}]]) {
      const res=await fetch(base+'/api/'+route,{method:'POST',headers:{...headers,'Content-Type':'application/json','X-CSRF-Token':owner.csrf,...extra},
        body:JSON.stringify({...field,action:'send',message:'PRIVATE_TEXT',image:'PRIVATE_IMAGE',title:'PRIVATE_TITLE',
          tool:'PRIVATE_TOOL',phone_reply:'PRIVATE_REPLY',csrf_token:owner.csrf})});
      const body=await res.text();
      assert.equal(res.status,409,route+' '+body.slice(0,150)+' '+logs.slice(-400));
      assert.equal(JSON.parse(body).code,'private_destination_required');
      if(route.includes('stream'))assert.equal(JSON.parse(body).type,'error');
      assert.doesNotMatch(body,/PRIVATE_/);
    }
  }
  console.log('PASS owner/pinned feed gates and four Cloud/phone endpoint refusals');
  browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  const context=await browser.newContext({viewport:{width:390,height:800}});
  const page=await context.newPage();
  page.setDefaultTimeout(4000);
  await page.context().addCookies([{name:'PHPSESSID',value:owner.session,url:base,httpOnly:true}]);
  const requests=[],errors=[];
  page.on('request',request=>requests.push(request.url()));
  page.on('pageerror',error=>errors.push(String(error)));
  page.on('console',event=>{if(event.text().includes('PRIVATE_'))errors.push('private console message');});
  const loaded=await page.goto(home);
  if(loaded.status()!==200)throw new Error(loaded.status()+" "+(await loaded.text()).slice(0,150)+logs.slice(-400));
  assert.match(loaded.headers()['content-security-policy'],/connect-src 'none'/);
  assert.match(loaded.headers()['permissions-policy'],/camera=\(\).*display-capture=\(\)/);
  assert.match(loaded.headers()['cache-control'],/no-store/);
  assert.doesNotMatch(await loaded.text(),/Separate system conversation|other-owner|Connected message|Phone owner reply|An incoming call/);
  assert.match(await page.title(),/Main Feed/);
  assert.match(await page.innerText('#thread'),/safe owner/);
  assert.equal(await page.locator('form,script[src],iframe,video,audio').count(),0);
  assert.match(await page.innerText('.privacy'),/Saving to HomeServer is unavailable/);
  assert.equal(await page.locator('script').count(),0);
  for(const [width,height] of [[320,640],[390,800]]) {
    await page.setViewportSize({width,height});
    assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
  }
  await page.fill('#text','PRIVATE_TEXT');
  await page.press('#text','Enter');
  const upload=mimeType=>page.setInputFiles('#image',{name:'PRIVATE_NAME.png',mimeType,buffer:Buffer.from('PRIVATE_IMAGE')});
  await upload('application/octet-stream');
  assert.match(await page.innerText('#status'),/unchanged/);
  await upload('image/png');
  await page.click('#hold');
  assert.match(await page.innerText('#thread'),/PRIVATE_TEXT\s+Image held locally/);
  assert.match(await page.innerText('#status'),/1 draft held in this tab/);
  assert.equal(await page.inputValue('#text'),'');
  await page.fill('#text','PRIVATE_CANCEL');
  page.once('dialog',d=>d.accept());
  await page.click('#clear');
  assert.equal(await page.inputValue('#text'),'');
  page.once('dialog',d=>d.dismiss());
  await page.click('#return');
  assert.match(await page.innerText('#thread'),/PRIVATE_TEXT/);
  assert.deepEqual(await page.evaluate(async()=>[localStorage.length,sessionStorage.length,(await indexedDB.databases()).length,(await caches.keys()).length]),[0,0,0,0]);
  assert.deepEqual(requests,[home]);
  assert.deepEqual(errors,[]);
  // Even a forced fetch for a tool / fallback cannot leave the document.
  for(const target of ['/api/chat.php','/api/chat-stream-v121.php','/api/tool']) {
    assert.equal(await page.evaluate(async t=>fetch(t,{method:'POST'}).then(()=>false,()=>true),target),true);
  }
  let prompted=false;
  page.once('dialog',async d=>{prompted=d.type()==='beforeunload';await d.dismiss();});
  await page.reload({timeout:1500}).catch(()=>{});
  assert.ok(prompted);
  assert.match(await page.innerText('#thread'),/PRIVATE_TEXT/);
  page.once('dialog',d=>d.accept());
  await page.reload();
  assert.doesNotMatch(await page.innerText('body'),/PRIVATE_/);
  assert.equal(await page.inputValue('#text'),'');
  assert.deepEqual(errors,[]);
  for(const name of ['stonefellow:session-expired','stonefellow:logout','vp3:participant-selection-changed','pagehide']){
    await page.fill('#text','PRIVATE_HELD');
    await upload('image/png');
    await page.click('#hold');
    await page.fill('#text','PRIVATE_TYPED');
    await page.evaluate(event=>window.dispatchEvent(new Event(event)),name);
    assert.equal(await page.inputValue('#text'),'');
    assert.equal(await page.innerText('#thread'),'');
    assert.equal(await page.locator('button:enabled,input:enabled,textarea:enabled').count(),0);
    assert.doesNotMatch(await page.content(),/PRIVATE_|safe owner|Existing Main Feed post/);
    await page.reload();
  }
  assert.equal(sql('SELECT 1'),expectedCount);
  assert.equal(fs.readFileSync(path.join(root,'data.sqlite')).includes('PRIVATE_'),false);
  assert.doesNotMatch(logs,/PRIVATE_|PHP (Warning|Fatal)/);
  assert.equal((logs.match(/POST \/api\//g)||[]).length,24);
  console.log('PASS mobile private editor, denied attachment, hold, cancel, unload and reload. Zero outbound draft requests or persisted data.');
  // Exercise the real sidebar, ordinary recovery record and a confirmed
  // return. No ordinary draft is imported into the isolated editor.
  const chat=await context.newPage();
  await chat.setViewportSize({width:1280,height:850});
  chat.setDefaultTimeout(18000);
  await chat.route('**/*',route=>new URL(route.request().url()).origin===base?route.continue():route.abort());
  await chat.goto(base+'/chat.php',{waitUntil:'domcontentloaded'});
  await chat.getByText('Existing Main Feed post',{exact:true}).first().waitFor();
  const input=chat.locator('#chatInput');
  await input.fill('ordinary draft retained');
  const storage=()=>chat.evaluate(()=>sessionStorage.getItem('vp3:chat:drafts:1:7'));
  assert.equal(JSON.parse(await storage())[8].text,'ordinary draft retained');
  await chat.locator('[data-home-draft-r7]').click();
  await chat.waitForURL(home);
  // Ordinary Chat refreshes its own timestamp on pagehide.
  const original=await storage();
  assert.equal(JSON.parse(original)[8].text,'ordinary draft retained');
  assert.equal(await chat.inputValue('#text'),'');
  assert.doesNotMatch(await chat.innerText('body'),/ordinary draft retained/);
  await chat.fill('#text','PRIVATE_DISCARD');
  await chat.click('#hold');
  chat.once('dialog',d=>d.accept());
  await chat.getByText('Discard draft',{exact:true}).click();
  assert.doesNotMatch(await chat.innerText('#thread'),/PRIVATE_DISCARD/);
  await chat.fill('#text','PRIVATE_RETURN');
  await chat.click('#hold');
  assert.equal(await storage(),original);
  chat.once('dialog',d=>d.accept());
  await chat.click('#return');
  await chat.waitForFunction(()=>document.querySelector('#chatInput')?.value==='ordinary draft retained');
  assert.doesNotMatch(await chat.innerText('body'),/PRIVATE_/);
  assert.equal(fs.readFileSync(path.join(root,'data.sqlite')).includes('PRIVATE_'),false);
  assert.doesNotMatch(logs,/PRIVATE_/);
  console.log('PASS ordinary Cloud Chat draft survives sidebar entry, isolated discard and confirmed return');
} finally {
  if(browser)await browser.close();
  if(server)server.kill();
  fs.rmSync(root,{recursive:true,force:true});
}
