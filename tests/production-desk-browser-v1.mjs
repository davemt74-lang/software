import assert from 'node:assert/strict';
import {spawn,execFileSync} from 'node:child_process';
import {mkdtempSync,writeFileSync,readFileSync,rmSync,mkdirSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {fileURLToPath} from 'node:url';
import {randomUUID} from 'node:crypto';
import {createRequire} from 'node:module';
import {setTimeout as delay} from 'node:timers/promises';
import {preparePhoneSite,localPort} from './fixtures/phone-site-v1.mjs';
const {chromium}=createRequire(import.meta.url)(process.env.PLAYWRIGHT_MODULE||'playwright');
const repo=fileURLToPath(new URL('..',import.meta.url)),php=process.env.VP3_PHP_BINARY||'php',id=()=>randomUUID().replaceAll('-','');
const root=mkdtempSync(tmpdir()+'/desk-browser-'),site=root+'/web',sessions=root+'/sessions';
let server,browser,errors='',checks=0;
const check=(v,label)=>{assert.ok(v,label);console.log('PASS '+label);checks++;};
try {
  const users=preparePhoneSite(repo,site,sessions,php),owner=users[0],member=users[1];
  const sql=code=>execFileSync(php,['-r',"$p=new PDO('sqlite:'.$argv[1]);$p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);"+code,root+'/data.sqlite'],{encoding:'utf8'});
  sql("$p->exec('CREATE TABLE artist_transcript_folders_v177(id INTEGER PRIMARY KEY,created_by_user_id INTEGER,folder_name TEXT,sort_order INTEGER DEFAULT 0,created_at TEXT DEFAULT CURRENT_TIMESTAMP,updated_at TEXT DEFAULT CURRENT_TIMESTAMP,UNIQUE(created_by_user_id,folder_name))');"+
      "$p->exec('CREATE TABLE knowledge_items(id INTEGER PRIMARY KEY,created_by_user_id INTEGER,folder_id INTEGER,knowledge_scope TEXT,title TEXT,description TEXT,content_text TEXT,file_type TEXT)');"+
      "$p->exec(\"INSERT INTO knowledge_items VALUES(1,1,NULL,'personal','Location notes','','Original <b>literal</b> research','personal_note'),(2,2,NULL,'personal','Camera plan','','Member camera notes','personal_note')\");"+
      "$p->exec('CREATE TABLE user_media_assets(id INTEGER PRIMARY KEY,user_id INTEGER,media_type TEXT,title TEXT,mime_type TEXT,file_path TEXT,file_size INTEGER,duration_seconds REAL,source TEXT,metadata_json TEXT,created_at TEXT,updated_at TEXT)');"+
      "$p->exec(\"INSERT INTO user_media_assets VALUES(1,1,'photo','Location photo','image/png','private/user-media/1/photo.png',68,0,'upload','{}',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)\");"+
      "$p->exec('CREATE TABLE agent_connections_v1(id INTEGER PRIMARY KEY,owner_user_id INTEGER,provider TEXT,status TEXT,read_enabled INTEGER,send_enabled INTEGER,followups_enabled INTEGER,authorization_key TEXT,client_fingerprint TEXT,account_email TEXT,access_token_enc TEXT,refresh_token_enc TEXT,access_expires_at INTEGER)');");
  const png=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jlcQAAAAASUVORK5CYII=','base64');
  mkdirSync(site+'/private/user-media/1',{recursive:true});writeFileSync(site+'/private/user-media/1/photo.png',png);
  writeFileSync(site+'/private/ai-key.php',"<?php return '"+Buffer.alloc(32,7).toString('base64')+"';");
  writeFileSync(site+'/config.php',"<?php return ['db'=>['dsn'=>'sqlite:'.dirname(__DIR__).'/data.sqlite'],'site'=>['name'=>'VP3 Test','base_path'=>''],'connections'=>['gmail'=>['client_id'=>'desk-browser-client','client_secret'=>'desk-browser-secret']]];");
  execFileSync(php,['-r',"define('STONEFELLOW_ROOT',$argv[1]);require $argv[1].'/includes/ai-settings.php';$p=new PDO('sqlite:'.$argv[2]);$p->prepare(\"INSERT INTO agent_connections_v1 VALUES(1,1,'gmail','connected',1,0,0,?,?,?,?,'',?)\")->execute([str_repeat('c',64),hash('sha256','desk-browser-client'),'member1@example.test',ai_encrypt_secret('fixture-browser-token'),time()+3600]);",site,root+'/data.sqlite']);
  // Only provider HTTP is substituted. Session, permissions, native queries, API and files are real.
  writeFileSync(site+'/desk-provider-fixture.php',"<?php $deskFixtureHttp=static function($method,$url,$headers,$body,$form){"+
    "if(is_file(dirname(__FILE__).'/private/provider-failed'))return ['status'=>503,'json'=>[]];"+
    "if(str_contains($url,'/messages?'))return ['status'=>200,'json'=>['messages'=>[['id'=>'mail1']]]];"+
    "return ['status'=>200,'json'=>['id'=>'mail1','threadId'=>'thread1','internalDate'=>'1796364000000','snippet'=>'Production email reference','payload'=>['headers'=>[['name'=>'From','value'=>'vendor@example.test'],['name'=>'To','value'=>'member1@example.test'],['name'=>'Subject','value'=>'Shoot location']],'mimeType'=>'text/plain','body'=>['data'=>rtrim(strtr(base64_encode('Email body <b>literal</b>'),'+/','-_'),'=')],'parts'=>[['filename'=>'storyboard.pdf']]]]];};");
  const api=site+'/api/production-desk-v1.php';
  writeFileSync(api,readFileSync(api,'utf8').replace('vp3_phone_http_headers_v1();',"require dirname(__DIR__).'/desk-provider-fixture.php';\nvp3_phone_http_headers_v1();")
    .replace("vp3_desk_email_check_v1($pdo,(int)$user['id'],$in,$authority)","vp3_desk_email_check_v1($pdo,(int)$user['id'],$in,$authority,$deskFixtureHttp)")
    .replace("vp3_desk_email_read_v1($pdo,(int)$user['id'],$in,$authority)","vp3_desk_email_read_v1($pdo,(int)$user['id'],$in,$authority,$deskFixtureHttp)"));
  const origin='http://127.0.0.1:'+await localPort();
  server=spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-S',origin.slice(7),'-t',site],{stdio:['ignore','ignore','pipe']});
  server.stderr.on('data',b=>{if(/Fatal error|Parse error|Uncaught|Warning:/.test(String(b)))errors+=b;});
  for(let i=0;i<100;i++){try{if((await fetch(origin+'/health.txt')).ok)break;}catch{}await delay(50);}
  async function call(u,action,fields={},headers={}){const r=await fetch(origin+'/api/production-desk-v1.php',{method:'POST',headers:{'Content-Type':'application/json',Cookie:'PHPSESSID='+u.session,'X-VP3-Working-Attention':u.binding,...headers},body:JSON.stringify({action,csrf_token:u.csrf,...fields})});return {status:r.status,...await r.json()};}
  check((await call(owner,'list',{}, {Cookie:''})).status===401,'logged-out visitors cannot read private production desks');
  check((await call(owner,'list',{}, {'X-VP3-Working-Attention':'wrong'})).status===403,'desk reads require the current account page binding');
  check((await call(owner,'list',{csrf_token:'wrong'})).status===419,'all desk POST reads check CSRF');
  browser=await chromium.launch({headless:true,...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{}),args:['--no-sandbox']});
  const oc=await browser.newContext({viewport:{width:1440,height:1100}}),mc=await browser.newContext({viewport:{width:1440,height:1100}});
  await oc.addCookies([{name:'PHPSESSID',value:owner.session,url:origin}]);await mc.addCookies([{name:'PHPSESSID',value:member.session,url:origin}]);
  const o=await oc.newPage(),m=await mc.newPage(),pageErrors=[];for(const p of [o,m])p.on('pageerror',e=>pageErrors.push(String(e)));
  await o.goto(origin+'/production-desk.php');await o.getByText('Create a production to begin.',{exact:true}).waitFor();
  check(await o.locator('[data-vp3-nav-key="productions"]').count()===1,'Production Home uses the canonical VP3 workspace navigation');
  await o.getByRole('button',{name:'+ Production',exact:true}).click();await o.getByLabel('Production title',{exact:true}).fill('Desert <b>literal</b> production');await o.getByLabel('Production brief',{exact:true}).fill('A shared shoot');
  await o.getByRole('button',{name:'Create production',exact:true}).click();await o.getByText('Production created.',{exact:true}).waitFor();
  const pid=new URL(o.url()).searchParams.get('production');check(!!pid&&await o.locator('#desk-title b').count()===0,'native production creation displays literal title text');
  check((await call(member,'read',{production_id:pid})).status===404,'an unrelated account cannot read a guessed production ID');
  await o.getByRole('button',{name:'Team',exact:true}).click();await o.getByRole('button',{name:'Add member',exact:true}).click();await o.getByLabel('Exact VP3 account email').fill('member2@example.test');await o.getByLabel('Role',{exact:true}).selectOption('contributor');await o.getByRole('button',{name:'Save team member'}).click();await o.getByText('Saved.',{exact:true}).waitFor();
  await m.goto(origin+'/production-desk.php');await m.getByRole('heading',{name:'Desert <b>literal</b> production',exact:true}).waitFor();await m.getByRole('button',{name:'Open desk'}).click();await m.getByText('Desk ready. Your layout is private.',{exact:true}).waitFor();
  check((await call(member,'read',{production_id:pid})).role==='contributor','a production member opens the same shared desk from their own home');
  await o.getByRole('button',{name:'+ Knowledge folder'}).click();await o.getByLabel('Knowledge folder title').fill('Shoot research');await o.getByRole('button',{name:'Create knowledge folder',exact:true}).click();await o.locator('.desk-card h2',{hasText:'Shoot research'}).waitFor();
  const folderId=await o.locator('.desk-card').first().getAttribute('data-node-id');
  check(sql("echo $p->query(\"SELECT COUNT(*) FROM artist_transcript_folders_v177 WHERE folder_name='Shoot research' AND created_by_user_id=1\")->fetchColumn();")==='1','desk folder creation is visible to the canonical Knowledge folder table');
  sql("$p->exec('UPDATE knowledge_items SET folder_id=(SELECT id FROM artist_transcript_folders_v177 LIMIT 1) WHERE id=1');");
  await m.getByRole('button',{name:'Refresh',exact:true}).click();await m.locator('.desk-card h2',{hasText:'Shoot research'}).waitFor();await m.locator('.desk-card').getByRole('button',{name:'Open',exact:true}).click();await m.getByText('Original <b>literal</b> research',{exact:true}).waitFor();
  check(await m.locator('#desk-dialog-body b').count()===0,'shared Knowledge previews use current canonical text without HTML execution');await m.getByRole('button',{name:'Close dialog'}).click();
  await o.getByRole('button',{name:'+ Story',exact:true}).click();await o.getByLabel('Story title',{exact:true}).fill('Opening story');await o.getByRole('button',{name:'Create story',exact:true}).click();await o.locator('.desk-card h2',{hasText:'Opening story'}).waitFor();
  check(sql("echo $p->query(\"SELECT COUNT(*) FROM vp3_production_stories_v1 WHERE title='Opening story'\")->fetchColumn();")==='1','desk stories reuse the retained capture-assignment story table');
  await m.getByRole('button',{name:'+ Add item'}).click();await m.getByLabel('Item type').selectOption('knowledge_item');await m.getByLabel('Existing source').selectOption('2');await m.getByLabel('Display title (optional)').fill('Camera setup');await m.getByLabel(/Share this source/).check();await m.getByRole('button',{name:'Add to desk',exact:true}).click();await m.locator('.desk-card h2',{hasText:'Camera setup'}).waitFor();
  let d=await call(member,'read',{production_id:pid}),memberNode=d.nodes.find(n=>n.title==='Camera setup');
  await o.getByRole('button',{name:'Refresh',exact:true}).click();await o.locator('.desk-card h2',{hasText:'Camera setup'}).waitFor();
  check(await o.locator('[data-node-id="'+memberNode.id+'"]').getByRole('button',{name:/Remove my contribution/}).count()===0,'another contributors card has no delete control for the owner');
  check((await call(owner,'node_delete',{production_id:pid,id:memberNode.id,expected_revision:memberNode.revision,operation_id:id()})).status===403,'the real HTTP endpoint also rejects deleting another contributors item');
  const handle=o.getByRole('button',{name:'Move Shoot research',exact:true});const box=await handle.boundingBox();await o.mouse.move(box.x+box.width/2,box.y+box.height/2);await o.mouse.down();await o.mouse.move(box.x+box.width/2+55,box.y+box.height/2+90,{steps:6});await o.mouse.up();await o.getByText('Your arrangement is saved. Shared content was preserved.',{exact:true}).waitFor();
  const moved=(await call(owner,'read',{production_id:pid})).layout;
  check(moved.revision===1&&moved.positions[folderId].y>12,'actual pointer dragging saves a personal arrangement through native HTTP');
  check((await call(member,'read',{production_id:pid})).layout.revision===0,'dragging one account does not rearrange the other members desk');
  await o.reload();await o.getByText('Desk ready. Your layout is private.',{exact:true}).waitFor();check((await call(owner,'read',{production_id:pid})).layout.positions[folderId].y===moved.positions[folderId].y,'arrangement survives a page reload');
  await o.getByRole('button',{name:'Move Shoot research',exact:true}).focus();await o.keyboard.press('ArrowDown');await o.getByText('Your arrangement is saved. Shared content was preserved.',{exact:true}).waitFor();
  check((await call(owner,'read',{production_id:pid})).layout.revision===2,'keyboard arrow controls save the same durable layout');
  const tallLayout=(await call(owner,'read',{production_id:pid})).layout;
  tallLayout.positions[folderId].y=12+499*314;
  check((await call(owner,'layout_save',{production_id:pid,positions:tallLayout.positions,expected_revision:tallLayout.revision,operation_id:id()})).ok,'native HTTP accepts the final row of the supported 500-card layout');
  await o.reload();await o.getByText('Desk ready. Your layout is private.',{exact:true}).waitFor();
  check(await o.locator('[data-node-id="'+folderId+'"]').evaluate(n=>n.offsetTop===12+499*314&&n.closest('.desk-stage').scrollHeight>=n.offsetTop+n.offsetHeight),'actual Chrome reopens a tall saved desk without clipping the last card');
  await o.getByRole('button',{name:'Tidy my layout'}).click();await o.getByText('Your cards are arranged. Shared content was preserved.',{exact:true}).waitFor();
  await m.locator('[data-node-id="'+memberNode.id+'"]').getByRole('button',{name:'Add to folder',exact:true}).click();await m.getByLabel('Shared destination').selectOption(folderId);await m.getByRole('button',{name:'Save shared destination'}).click();await m.getByText('In Shoot research',{exact:true}).waitFor();
  check((await call(owner,'node_read',{production_id:pid,id:memberNode.id})).node.folder_id===folderId,'explicit shared grouping is separate from personal drag positions');
  await o.getByRole('button',{name:'Refresh',exact:true}).click();await o.getByText('Desk refreshed.',{exact:true}).waitFor();await o.getByRole('button',{name:'Connect items',exact:true}).click();const live=await call(owner,'read',{production_id:pid});const story=live.nodes.find(n=>n.kind==='story');await o.getByLabel('From item').selectOption(story.id);await o.getByLabel('To item').selectOption(memberNode.id);await o.getByLabel('Relationship',{exact:true}).fill('Needs camera setup');await o.getByRole('button',{name:'Connect items',exact:true}).last().click();await o.getByText('Saved.',{exact:true}).waitFor();
  check((await call(member,'read',{production_id:pid})).edges.length===1,'shared relationship connections persist without running an automation');
  await m.locator('[data-node-id="'+memberNode.id+'"]').getByRole('button',{name:/Remove my contribution/}).click();await m.getByRole('button',{name:'Remove from desk',exact:true}).click();await m.getByRole('button',{name:'Undo removal'}).waitFor();check((await call(owner,'read',{production_id:pid})).nodes.every(n=>n.id!==memberNode.id),'the contributor can remove their own reference');
  await m.getByRole('button',{name:'Undo removal'}).click();await m.locator('[data-node-id="'+memberNode.id+'"]').waitFor();check((await call(owner,'read',{production_id:pid})).edges.length===1,'Undo restores relationships when their endpoints are available');
  await o.getByRole('button',{name:'+ Add item'}).click();await o.getByLabel('Item type').selectOption('media');await o.getByLabel('Existing source').selectOption('1');await o.getByLabel(/Share this source/).check();await o.getByRole('button',{name:'Add to desk',exact:true}).click();await o.locator('.desk-card h2',{hasText:'Location photo'}).waitFor();
  const media=(await call(owner,'read',{production_id:pid})).nodes.find(n=>n.kind==='media');
  const full=await fetch(origin+media.source.preview_url,{headers:{Cookie:'PHPSESSID='+member.session}});check(full.status===200&&Buffer.from(await full.arrayBuffer()).equals(png),'a shared member receives exact authorized native media bytes');
  const range=await fetch(origin+media.source.preview_url,{headers:{Cookie:'PHPSESSID='+member.session,Range:'bytes=0-7'}});check(range.status===206&&Buffer.from(await range.arrayBuffer()).equals(png.subarray(0,8)),'media previews preserve HTTP range playback');
  const anon=await fetch(origin+media.source.preview_url);check(anon.status===401,'the same media URL confers no public access');
  await o.locator('[data-node-id="'+media.id+'"]').getByRole('button',{name:'Open',exact:true}).click();await o.locator('#desk-dialog-body img').waitFor();check(await o.locator('#desk-dialog-body img').evaluate(n=>n.complete&&n.naturalWidth>0),'actual Chrome decodes the protected media preview');await o.getByRole('button',{name:'Close dialog'}).click();
  await o.getByRole('button',{name:'+ Add item'}).click();await o.getByRole('button',{name:'Create email filter',exact:true}).click();await o.getByLabel('Filter title').fill('Location emails');await o.getByLabel('Exact email addresses (one per line)').fill('vendor@example.test');await o.getByLabel(/Share matching emails/).check();
  check(!await o.getByLabel(/Automatically check this saved filter/).isChecked(),'the browser form leaves automatic email checks disabled by default');
  await o.getByRole('button',{name:'Save email filter'}).click();await o.locator('.desk-card h2',{hasText:'Location emails'}).waitFor();const filter=(await call(owner,'read',{production_id:pid})).nodes.find(n=>n.kind==='email_filter');
  await o.locator('[data-node-id="'+filter.id+'"]').getByRole('button',{name:'Filter & history'}).click();await o.getByRole('button',{name:'Check now',exact:true}).click();await o.getByText('Email check complete · 1 match.',{exact:true}).waitFor();
  check((await call(owner,'read',{production_id:pid})).nodes.some(n=>n.kind==='email'),'explicit filter sharing publishes a canonical email reference after a verified provider result');
  await m.getByRole('button',{name:'Refresh',exact:true}).click();await m.getByText('Desk refreshed.',{exact:true}).waitFor();const email=(await call(member,'read',{production_id:pid})).nodes.find(n=>n.kind==='email');await m.locator('[data-node-id="'+email.id+'"]').getByRole('button',{name:'Open',exact:true}).click();await m.getByText('Email body <b>literal</b>',{exact:true}).waitFor();check(await m.locator('#desk-dialog-body b').count()===0,'shared email body is read-only text with no HTML execution');await m.getByRole('button',{name:'Close dialog'}).click();
  writeFileSync(site+'/private/provider-failed','1');await o.locator('[data-node-id="'+filter.id+'"]').getByRole('button',{name:'Filter & history'}).click();await o.getByRole('button',{name:'Check now',exact:true}).click();await o.getByText('Email check failed · Gmail could not be reached.',{exact:true}).waitFor();
  await o.locator('[data-node-id="'+filter.id+'"]').getByRole('button',{name:'Filter & history'}).click();check((await o.locator('#desk-dialog-body').innerText()).includes('failed · 0 matches · Gmail could not be reached.'),'provider failures remain visible in the saved result history');await o.getByRole('button',{name:'Close dialog'}).click();
  await o.getByRole('button',{name:'Tidy my layout'}).click();await o.getByText('Your cards are arranged. Shared content was preserved.',{exact:true}).waitFor();
  check((await call(member,'read',{production_id:pid})).layout.revision===0,'tidying cards changes only the current accounts layout');
  await o.locator('[data-node-id="'+media.id+'"]').getByRole('button',{name:'Card size'}).click();await o.getByLabel('Width',{exact:true}).selectOption('420');await o.getByRole('button',{name:'Save card width'}).click();await o.getByText('Your arrangement is saved. Shared content was preserved.',{exact:true}).waitFor();
  check((await call(owner,'read',{production_id:pid})).layout.positions[media.id].w===420,'card width is saved with the personal layout');
  await o.getByRole('button',{name:'Tidy my layout'}).click();await o.getByText('Your cards are arranged. Shared content was preserved.',{exact:true}).waitFor();
  await o.setViewportSize({width:390,height:850});await delay(250);check(await o.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'desk cards fit a narrow phone without horizontal overflow');
  check(await o.locator('#production-desk').evaluate(n=>n.scrollHeight>n.clientHeight&&document.documentElement.scrollHeight<=innerHeight+1),'the workspace has one active page content scroll');
  mkdirSync(repo+'/tests/artifacts/production-desk',{recursive:true});await o.screenshot({path:repo+'/tests/artifacts/production-desk/mobile.png'});await o.setViewportSize({width:1440,height:1100});await delay(250);await o.screenshot({path:repo+'/tests/artifacts/production-desk/desktop.png'});
  await o.getByRole('button',{name:'+ Story',exact:true}).click();await o.getByLabel('Story title',{exact:true}).fill('Unsaved story draft');await o.waitForTimeout(15500);check(await o.getByLabel('Story title',{exact:true}).inputValue()==='Unsaved story draft','background refresh preserves an open unsaved form');await o.getByRole('button',{name:'Close dialog'}).click();
  await o.getByRole('button',{name:'Team',exact:true}).click();await o.getByRole('button',{name:'Remove member',exact:true}).click();await o.getByText('Saved.',{exact:true}).waitFor();
  check((await call(member,'read',{production_id:pid})).status===404,'member removal revokes the real HTTP desk grant');
  check((await fetch(origin+media.source.preview_url,{headers:{Cookie:'PHPSESSID='+member.session}})).status===404,'member removal also revokes already known media URLs');
  await m.getByRole('button',{name:'Refresh',exact:true}).click();await m.waitForFunction(()=>document.querySelectorAll('.desk-card').length===0);check(await m.locator('#desk-stage').isHidden(),'a rejected refresh clears private desk content from the browser');
  const {checkDeskRefresh}=await import('./fixtures/production-refresh-browser-v1.mjs');
  await checkDeskRefresh({browser,origin,owner,call,check,id,sql});
  check(pageErrors.length===0&&errors==='', 'native PHP and actual Chrome finish without runtime errors: '+pageErrors.join('; ')+' '+errors);
  console.log('PRODUCTION_DESK_BROWSER_V1=PASS '+checks+' checks');
} finally {await browser?.close();if(server){server.kill('SIGTERM');await new Promise(r=>server.once('exit',r));}rmSync(root,{recursive:true,force:true});}
