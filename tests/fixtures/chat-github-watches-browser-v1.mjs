import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import {execFileSync,spawn} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import {localPort} from './phone-site-v1.mjs';

const source = path.resolve(fileURLToPath(new URL('../..',import.meta.url)));
export async function githubWatchFixture({repairs = false,retries = false,dependencies = false,dashboard = false,insights = false,releases = false,coordination = false} = {}) {
  if(coordination)releases=true;
  if(releases){dashboard=true;dependencies=true;}
  if(insights){dashboard=true;dependencies=true;}
  const root = await fs.mkdtemp(path.join(os.tmpdir(),'vp3-chat-github-http-'));
  const php = process.env.VP3_PHP_BINARY || process.env.PHP_BINARY || 'php';
  const env = {...process.env,VP3_CSG_HTTP_ROOT:root,VP3_CSG_HTTP_SOURCE:source,PHP_CLI_SERVER_WORKERS:'4'};
  delete env.VP3_TEST_MYSQL_DSN;delete env.VP3_TEST_MYSQL_USER;delete env.VP3_TEST_MYSQL_PASS;
  let server,logs = '';
  const run = code => execFileSync(php,['-r','require getenv("VP3_CSG_HTTP_SOURCE")."/tests/fixtures/chat-github-watches-http-v1.php";' + code],{env,encoding:'utf8'});
  const value = code => JSON.parse(run('echo json_encode(' + code + ',JSON_THROW_ON_ERROR);'));
  const scalar = sql => value('$pdo->query(' + JSON.stringify(sql) + ')->fetchColumn()');
  const close = async () => { if (server?.pid) { try { process.kill(-server.pid,'SIGTERM'); } catch {} } await fs.rm(root,{recursive:true,force:true}); };
  try {
    for (const directory of ['api','includes',...(dashboard?['admin']:[])]) await fs.mkdir(path.join(root,directory));
    for (const name of ['chat-sources-v1.php','chat-github-watches-v1.php','chat-v236.php',...(dashboard?['github-project-dashboard-v1.php','admin-github-connection-status-v1.php']:[]),...(insights?['github-ci-insights-v1.php']:[]),...(releases?['github-releases-v1.php']:[]),...(coordination?['github-release-coordination-v1.php']:[])]) await fs.copyFile(path.join(source,'api',name),path.join(root,'api',name));
    for (const entry of await fs.readdir(path.join(source,'includes'),{withFileTypes:true})) if (entry.isFile() && entry.name !== 'bootstrap.php')
      await fs.symlink(path.join(source,'includes',entry.name),path.join(root,'includes',entry.name));
    await fs.writeFile(path.join(root,'includes/bootstrap.php'),'<?php require getenv("VP3_CSG_HTTP_SOURCE")."/tests/fixtures/chat-github-watches-http-v1.php";');
    if(releases)await fs.copyFile(path.join(source,'github-release-download-v1.php'),path.join(root,'github-release-download-v1.php'));
    if(dashboard){
      await fs.copyFile(path.join(source,'github-workspace.php'),path.join(root,'github-workspace.php'));
      // Page asset hashes resolve against the isolated root too.
      for(const name of ['github-project-dashboard-v1.js','github-workspace-v1.js','github-ci-insights-v1.js','github-releases-v1.js','github-release-coordination-v1.js'])await fs.symlink(path.join(source,name),path.join(root,name));
      for(const name of ['github-connection-status.php','_header.php','_footer.php','admin-header-standard-v1.css','admin-agent-v1.css'])await fs.copyFile(path.join(source,'admin',name),path.join(root,'admin',name));
      await fs.appendFile(path.join(root,'includes/bootstrap.php'),'require_once getenv("VP3_CSG_HTTP_SOURCE")."/tests/fixtures/github-dashboard-shell-v1.php";');
    }
    run('csg_http_fixture_seed(' + String(repairs) + ',' + String(retries) + ',' + String(dependencies) + ',' + String(insights) + ',' + String(releases) + ',' + String(coordination) + ');');
    await fs.writeFile(path.join(root,'session.php'),`<?php require __DIR__.'/includes/bootstrap.php';header('Content-Type: application/json');echo json_encode(['csrf'=>csrf_token(),'binding'=>vp3_catch_up_page_binding_v1(current_user())]);`);
    const composer = (await fs.readFile(path.join(source,'chat-legacy-v108.php'),'utf8')).match(/<form class="chat-composer" id="chatForm">[\s\S]*?<\/form>/)?.[0];
    assert.ok(composer,'Use the production Chat composer markup.');
    // Reuse the canonical sidebar class so the real mobile backdrop stays below it.
    const sidebarClass=(await fs.readFile(path.join(source,'includes/main-sidebar.php'),'utf8')).match(/<aside\s+class="([^"]+)"\s+id="chatSidebar"/)?.[1];
    assert.ok(sidebarClass,'Use the production Chat sidebar classes.');
    await fs.writeFile(path.join(root,'chat.php'),`<?php require __DIR__.'/includes/bootstrap.php';$user=current_user();$binding=vp3_catch_up_page_binding_v1($user);$cid=max(1,(int)($_GET['conversation_id']??11));
$chat=['userId'=>1,'agentId'=>7,'csrf'=>csrf_token(),'endpoint'=>'/api/chat-v236.php?agent=7','initialView'=>'chat','initialConversationId'=>$cid,'workingAttentionBinding'=>$binding];
$sources=['ownerKey'=>'1','agentId'=>7,'csrf'=>csrf_token(),'endpoint'=>'/api/chat-sources-v1.php','workingAttentionBinding'=>$binding];
$watches=['ownerKey'=>'1','agentId'=>7,'csrf'=>csrf_token(),'endpoint'=>'/api/chat-github-watches-v1.php','workspaceUrl'=>'/github-workspace.php','workingAttentionBinding'=>$binding,'releasesEndpoint'=>'/api/github-releases-v1.php','coordinationEndpoint'=>'/api/github-release-coordination-v1.php'];
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>GitHub Chat fixture</title>
${['chat.css','chat-v97.css','chat-v100.css','chat-rail-controls-v132.css','agent-ui-v034.css','chat-tools.css','chat-source-commands-v1.css','chat-github-watches-v1.css','github-workspace-v1.css','github-releases-v1.css'].map(name=>'<link rel="stylesheet" href="/'+name+'">').join('')}
<script>window.STONEFELLOW_CHAT=<?=json_encode($chat)?>;window.VP3_CHAT_SOURCES_V1=<?=json_encode($sources)?>;window.VP3_CHAT_GITHUB_WATCHES_V1=<?=json_encode($watches)?>;</script>
${['chat.js','chat-tools.js','chat-source-commands-v1.js','chat-github-watches-v1.js','github-releases-v1.js','github-release-coordination-v1.js'].map(name=>'<script defer src="/'+name+'"></script>').join('')}
</head><body><div class="chat-app"><aside class="${sidebarClass}" id="chatSidebar"><button class="chat-icon-button mobile-only" id="closeChatSidebar" type="button" aria-label="Close chats">×</button><button id="newChatButton">New chat</button><div id="chatHistory"></div></aside><div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div><main class="chat-main"><header class="chat-topbar"><button class="chat-icon-button mobile-only" id="openChatSidebar" type="button" aria-label="Open chats">☰</button><strong>VP3 Agent Chat</strong></header><section class="chat-thread" id="chatThread" data-view="chat"><div id="chatWelcome" hidden></div></section><div class="chat-composer-shell" id="chatComposerShell">${composer.replace('aria-label="Message Stonefellow"','aria-label="Chat draft"')}</div></main></div></body></html>`);
    await fs.writeFile(path.join(root,'ready.txt'),'ready');
    await fs.writeFile(path.join(root,'router.php'),`<?php
$path=(string)parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if(preg_match('~\\.(css|js)$~',$path)){$file=realpath(getenv('VP3_CSG_HTTP_SOURCE').$path);if($file&&str_starts_with($file,getenv('VP3_CSG_HTTP_SOURCE').'/')){header('Content-Type: '.(str_ends_with($file,'.css')?'text/css':'text/javascript'));readfile($file);return true;}}
if($path==='/api/chat-v236.php'){$input=json_decode((string)file_get_contents('php://input'),true)?:[];if(($input['action']??'')==='activity'){require __DIR__.'/includes/bootstrap.php';$cid=(int)($input['conversation_id']??11);$q=db()->prepare('SELECT COALESCE(MAX(id),0) FROM chat_messages WHERE conversation_id=?');$q->execute([$cid]);header('Content-Type: application/json');echo json_encode(['ok'=>true,'updates'=>[],'latest_id'=>0,'unread_count'=>0,'conversation_id'=>$cid,'latest_message_id'=>(int)$q->fetchColumn()]);return true;}}
if(str_starts_with($path,'/api/')&&!in_array($path,['/api/chat-sources-v1.php','/api/chat-github-watches-v1.php','/api/chat-v236.php',${dashboard?"'/api/github-project-dashboard-v1.php','/api/admin-github-connection-status-v1.php',":''}${insights?"'/api/github-ci-insights-v1.php',":''}${releases?"'/api/github-releases-v1.php',":''}${coordination?"'/api/github-release-coordination-v1.php',":''}],true)){header('Content-Type: application/json');echo '{"ok":true,"items":[],"unread":0,"agents":[]}';return true;}
return false;`);
    const port = await localPort(),base = 'http://127.0.0.1:' + port;
    server = spawn(php,['-d','display_errors=0','-d','opcache.enable_cli=0','-S','127.0.0.1:' + port,'-t',root,path.join(root,'router.php')],{env,detached:true,stdio:['ignore','ignore','pipe']});
    server.stderr.on('data',bytes=>logs += bytes);
    for (let attempt=0; ;attempt++) { try { if ((await fetch(base + '/ready.txt')).ok) break; } catch {} if (attempt>80) throw Error('PHP fixture did not start: '+logs);await new Promise(resolve=>setTimeout(resolve,50)); }
    const response = await fetch(base + '/session.php'),raw = await response.text();
    let session;try { session = JSON.parse(raw); } catch { throw Error('Session failed: '+raw+'\n'+logs); }
    const cookie = response.headers.get('set-cookie')?.split(';')[0];assert.ok(cookie && session.csrf && session.binding,'Actual browser session initialized.');
    async function call(action,fields={},options={}) {
      const endpoint = options.endpoint || '/api/chat-github-watches-v1.php';
      const result = await fetch(base + endpoint,{method:options.method || 'POST',headers:{'Content-Type':'application/json',Cookie:cookie,'X-VP3-Working-Attention':session.binding,...options.headers},
        body:JSON.stringify({action,owner_key:'1',agent_id:7,conversation_id:11,csrf_token:session.csrf,...fields})});
      const raw = await result.text();let data;try { data = JSON.parse(raw); } catch { throw Error('HTTP '+result.status+': '+raw+'\n'+logs); }
      return {status:result.status,data,headers:result.headers};
    }
    return {root,base,run,value,scalar,call,close,cookie,session,get logs(){return logs;},
      source:(action,fields={},options={})=>call(action,fields,{...options,endpoint:'/api/chat-sources-v1.php'}),
      async configure(changes){
        const statePath=path.join(root,'state.json');
        const previous=JSON.parse(await fs.readFile(statePath,'utf8'));
        // PHP workers read this file while the browser changes simulated provider state.
        const nextPath=path.join(root,'next-state.json');
        await fs.writeFile(nextPath,JSON.stringify({...previous,...changes}));
        await fs.rename(nextPath,statePath);
      },
      async providerReads(){try{return (await fs.readFile(path.join(root,'provider-reads.jsonl'),'utf8')).trim().split('\n').filter(Boolean).map(line=>JSON.parse(line));}catch{return [];}},
      worker:outcome=>value('csg_http_fixture_worker('+JSON.stringify(outcome)+')'),
    };
  } catch (error) { await close();throw error; }
}

// Capture the receipt being qualified after real responsive transitions settle.
export async function showGitHubReceiptForScreenshot(page, receipt) {
  await page.locator('#chatSidebar').evaluate(async sidebar => {
    await Promise.all(sidebar.getAnimations().map(animation => animation.finished.catch(() => {})));
  });
  await receipt.evaluate(element => element.scrollIntoView({block:'center',inline:'nearest',behavior:'instant'}));
  await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
  assert.ok(await receipt.evaluate(element => {
    const r=element.getBoundingClientRect();
    const x=Math.max(1,Math.min(innerWidth-1,r.left+r.width/2));
    const y=Math.max(80,Math.min(innerHeight-100,r.top+r.height/2));
    return r.width>0 && r.height>0 && r.top<innerHeight && r.bottom>80
      && element.contains(document.elementFromPoint(x,y));
  }), 'The actual release receipt must be visible and unobscured in its retained screenshot.');
}
