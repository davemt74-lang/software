import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {execFileSync} from 'node:child_process';
import {createHash} from 'node:crypto';

export async function learningChecks(browser,f){
  const root=path.join(f.root,'learning');
  for(const dir of ['includes','admin','assets/css'])fs.mkdirSync(path.join(root,dir),{recursive:true});
  for(const name of ['my-soundbase.php','chat.css','assets/css/music-soundbase-v1.css','stem-learning.css','admin/stem-soundbase.php','includes/ai-service-usage-v1.php',
    ...fs.readdirSync('includes').filter(x=>/^stem-.*\.php$/.test(x)).map(x=>'includes/'+x)]){
    fs.copyFileSync(name,path.join(root,name));
  }
  fs.writeFileSync(path.join(root,'includes/main-sidebar.php'),'<aside class="chat-sidebar" data-active="<?= e($mainSidebarActive) ?>">VP3</aside><script>window.VP3_ORB_CONFIG={"ownerKey":"1"};</script>');
  fs.writeFileSync(path.join(root,'includes/member-header.php'),'<header><?= e($memberHeaderTitle) ?></header><script>window.VP3_PHONE_WORKSPACE_V1={"owner_id":1};</script><script data-chat-notification-drawer-config>window.VP3_NOTIFICATION_DRAWER={"test":true};window.STONEFELLOW_NOTIFICATION_DRAWER=window.VP3_NOTIFICATION_DRAWER;</script>');
  for(const name of ['_header','_footer'])fs.writeFileSync(path.join(root,'admin',name+'.php'),'');
  fs.writeFileSync(path.join(root,'includes/bootstrap.php'),`<?php
    session_start();
    function current_user(){return ['id'=>(int)($_SERVER['HTTP_X_FIXTURE_USER']??1)];}
    function require_login(){}
    function user_has_role($name,$user){return $name==='admin'&&$user['id']===9;}
    function can_manage_track_production($track,$user){return true;}
    function e($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
    function url($v){return '/learning'.$v;}
    function csrf_field(){return '<input type="hidden" name="csrf_token" value="fixture">';}
    function verify_csrf(){return ($_POST['csrf_token']??'')==='fixture';}
    function flash($key,$msg=null){
      if($msg!==null){$_SESSION[$key]=$msg;return null;}
      $message=$_SESSION[$key]??null;unset($_SESSION[$key]);return $message;
    }
    function db(){static $pdo;return $pdo??=new PDO('sqlite:'.__DIR__.'/history.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);}
  `);
  const file=path.join(root,'includes/history.sqlite');
  const output=execFileSync(process.env.PHP_BINARY||'php',['-r',`
    define('STEM_BROWSER_SNAPSHOT',$argv[1]);require 'tests/stem-inspection.php';
    $p=new PDO('sqlite:'.$argv[1]);
    $p->exec("UPDATE tracks SET title='Summer Light' WHERE id=11;
      UPDATE tracks SET title='First take <script>alert(1)</script>' WHERE id=12;
      UPDATE stem_listening_reviews SET model='Test listener',energy='medium',assessment='Short vocal peak. Try softening the top end.' WHERE user_id=1;
      UPDATE stem_listening_reviews SET feedback=1,feedback_at=1780000001 WHERE id=4");
    $bytes=stem_soundbase_header(96000).str_repeat(chr(0),96000);
    $hash=hash('sha256',$bytes);
    $p->prepare("INSERT INTO stem_soundbase_assets(asset_id,review_id,recipe,output_sha256,created_at,content) VALUES (?,4,'soften',?,1780000000,?)")->execute([str_repeat('b',32),$hash,$bytes]);
    echo $hash;`,file],{encoding:'utf8'}).slice(-64);
  const page=await browser.newPage({viewport:{width:390,height:844}});
  const base=f.base+'/learning',url=base+'/my-soundbase.php',admin=base+'/admin/stem-soundbase.php';
  const errors=[],external=[];
  page.on('pageerror',e=>errors.push(e.message));
  page.on('request',r=>{if(!r.url().startsWith(base+'/'))external.push(r.url());});
  const button=(name,el=page)=>el.getByRole('button',{name,exact:true});
  const tab=name=>page.getByRole('navigation').getByRole('link',{name,exact:true}).click();
  const text=()=>page.locator('body').innerText();
  const fits=async()=>assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
  const shot=async name=>{if(process.env.STEM_RECOVERY_SCREENSHOT)await page.screenshot({path:process.env.STEM_RECOVERY_SCREENSHOT.replace('.png','-'+name+'.png')});};
  page.setDefaultTimeout(7000);
  try{
    const resp=await page.goto(url);
    assert.equal(resp.status(),200);assert.match(resp.headers()['cache-control'],/private, no-store/);
    assert.match(await text(),/AI Listening · Off/);
    assert.equal(await page.locator('.sb-page script').count(),0);
    assert.match(resp.headers()['content-security-policy'],/script-src 'self' 'nonce-[^']+'/);
    assert.deepEqual(await page.evaluate(()=>[window.VP3_ORB_CONFIG?.ownerKey,window.VP3_PHONE_WORKSPACE_V1?.owner_id,window.STONEFELLOW_NOTIFICATION_DRAWER?.test]),['1',1,true]);
    assert.equal(await page.locator('.chat-sidebar').getAttribute('data-active'),'music_soundbase');
    assert.equal(await page.locator('.chat-main header').innerText(),'My Soundbase');
    assert.equal(await page.locator('.sb-page').evaluate(e=>getComputedStyle(e).colorScheme),'light');
    await fits();await tab('Learning');
    assert.match(await text(),/Prefer · Soften treble[\s\S]*Average strength you chose · 1.0 dB/);
    await fits();await shot('preferences');
    await tab('Reference WAVs');
    assert.match(await text(),/earlier Prefer vote/);
    const [download]=await Promise.all([page.waitForEvent('download'),button('Download WAV').click()]);
    assert.equal(download.suggestedFilename(),'VP3-reference-4.wav');
    assert.equal(createHash('sha256').update(fs.readFileSync(await download.path())).digest('hex'),output);
    await page.locator('summary').filter({hasText:'Learning ·'}).click();
    await button('Pause learning').click();
    await page.getByText('Learning · Paused',{exact:true}).waitFor();
    await fits();
    await page.locator('summary').filter({hasText:'Learning ·'}).click();
    await button('Resume learning').click();
    await page.getByText(/Preference resumed/).waitFor();
    await page.getByText(/See where this feedback/).first().click();
    await page.getByText(/References influenced by review #4/).waitFor();
    assert.equal(await page.locator('article').count(),1);
    await tab('Inspections');
    await page.locator('article').filter({hasText:'Pattern screening included'}).getByText(/View findings/).first().click();
    await page.getByText('Export receipts · 2').waitFor();
    await tab('Corrections');
    const master=page.locator('article').filter({hasText:'WAV copy'}).first();
    await master.getByText('Comparison and fingerprints').click();
    await master.locator('summary').filter({hasText:'Learning ·'}).click();
    await fits();await shot('learning');
    await button('Review matching reset',master).click();
    await page.getByText(/cannot be undone/).waitFor();await button('Confirm reset').click();
    await page.getByText(/Matching preferences reset/).waitFor();
    await page.setViewportSize({width:1320,height:850});await fits();
    await tab('Inspections');await shot('library');
    assert.equal((await page.request.post(url,{form:{action:'forget'}})).status(),419);
    assert.equal((await page.request.get(admin)).status(),403);
    assert.equal((await page.request.get(url+'?view=references&item=1',{headers:{'X-Fixture-User':'9'}})).status(),404);
    const stats=await page.request.get(admin,{headers:{'X-Fixture-User':'9'}});
    const html=await stats.text();
    assert.equal(stats.status(),200);assert.match(html,/Music Brain · Learning outcomes/);
    assert.doesNotMatch(html,/Summer Light|script>alert|Short vocal peak|Secret filename/);
    assert.deepEqual(errors,[]);assert.deepEqual(external,[]);
    console.log('STEM_LEARNING_BROWSER=PASS private profile, WAV bytes, usage links, offline learning controls, inspection receipts, CSRF and admin separation');
  }finally{await page.close();fs.rmSync(root,{recursive:true,force:true});}
}
