import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import net from 'node:net';
import {spawn,spawnSync} from 'node:child_process';
import {setTimeout as delay} from 'node:timers/promises';
import {fileURLToPath} from 'node:url';
import {VP3ProfileWebMCPRuntimeV100} from '../profile-webmcp-v100.js';
await import('../profile-webmcp-external-v120.js');
const {ExternalRuntime}=globalThis.VP3ProfileWebMCPExternalV120;
const repo=path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const root=fs.mkdtempSync(path.join(os.tmpdir(),'vp3-discovery-http-'));
const php=process.env.VP3_PHP_BINARY||process.env.PHP_BINARY||'php';
const tools=['vp3.profile.links.list','vp3.profile.media.get','vp3.profile.public_state.get','vp3.agent.get'];
let server,logs='',checks=0;
function run(code,args=[]){const r=spawnSync(php,['-r',code,...args],{encoding:'utf8',env:{...process.env,DISCOVERY_FIXTURE_ROOT:root}});assert.equal(r.status,0,r.stderr||r.stdout);return r.stdout;}
const mutate=sql=>run('require getenv("DISCOVERY_FIXTURE_ROOT")."/includes/bootstrap.php";db()->exec($argv[1]);',[sql]);
const dump=()=>run('require getenv("DISCOVERY_FIXTURE_ROOT")."/includes/bootstrap.php";foreach(["users","user_profiles","user_agents","role_permissions","vp3_radar_properties"] as $t)echo json_encode(db()->query("SELECT * FROM ".$t." ORDER BY 1,2")->fetchAll());');
class ModelContext{
  tools=new Map();
  async registerTool(tool,{signal}={}){this.tools.set(tool.name,tool);signal?.addEventListener('abort',()=>this.tools.delete(tool.name),{once:true});}
}
try{
  for(const dir of ['api','includes','tests/fixtures'])fs.mkdirSync(path.join(root,dir),{recursive:true});
  const realIncludes=['profile-webmcp-v100','profile-webmcp-capability-resolver-v190','profile-webmcp-release-v196','profile-webmcp-negotiation-v200','profile-webmcp-health-v201','profile-webmcp-observability-v205','profile-webmcp-analytics-v130','profile-webmcp-acceptance-v206','profile-webmcp-compatibility-v203','profile-webmcp-discovery-v110','profile-public-media-v174','agent-observation-authority-v1','profile-webmcp-external-v120','profile-webmcp-tool-router-v191','profile-webmcp-confirmation-v192'];
  for(const name of realIncludes)fs.copyFileSync(path.join(repo,'includes',name+'.php'),path.join(root,'includes',name+'.php'));
  for(const name of ['profile-agent-transcription-context','profile-agent-public-service-v110','profile-webmcp-chat-v140','profile-webmcp-scheduling-v150','profile-webmcp-commerce-v160','profile-webmcp-campaigns-v170','profile-webmcp-rewards-v180','profile-webmcp-sites-v204'])fs.writeFileSync(path.join(root,'includes',name+'.php'),'<?php // Explicit unrelated business-provider fixture.\n');
  for(const name of ['profile-webmcp-v100','profile-webmcp-external-v120','profile-media'])fs.copyFileSync(path.join(repo,'api',name+'.php'),path.join(root,'api',name+'.php'));
  fs.copyFileSync(path.join(repo,'tests/fixtures/profile-webmcp-discovery-v110.php'),path.join(root,'tests/fixtures/profile-webmcp-discovery-v110.php'));
  fs.writeFileSync(path.join(root,'includes/bootstrap.php'),`<?php
require dirname(__DIR__).'/tests/fixtures/profile-webmcp-discovery-v110.php';
set_error_handler(static function($n,$m,$f,$l){throw new ErrorException($m,0,$n,$f,$l);});
define('STONEFELLOW_ROOT',dirname(__DIR__));
$GLOBALS['discovery_pdo']=new PDO('sqlite:'.STONEFELLOW_ROOT.'/fixture.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$_SESSION=['vp3_profile_webmcp_proofs'=>['1'=>str_repeat('c',64)]];
function vp3_profile_webmcp_site_record_origin_denied_v204(PDO $pdo,array $property):void{}
`);
  fs.writeFileSync(path.join(root,'manifest.php'),`<?php
require __DIR__.'/includes/bootstrap.php';require __DIR__.'/includes/profile-webmcp-v100.php';
header('Content-Type: application/json');echo json_encode(vp3_profile_webmcp_manifest_v100(db(),profile_for_user(db(),1,false),current_user()));
`);
  run('require getenv("DISCOVERY_FIXTURE_ROOT")."/includes/bootstrap.php";discovery_fixture_schema_v110(db());discovery_fixture_media_v110(STONEFELLOW_ROOT);');
  const listener=net.createServer();await new Promise(resolve=>listener.listen(0,'127.0.0.1',resolve));const port=listener.address().port;await new Promise(resolve=>listener.close(resolve));
  const origin=`http://127.0.0.1:${port}`;
  server=spawn(php,['-S',`127.0.0.1:${port}`,'-t',root],{stdio:['ignore','pipe','pipe']});server.stdout.on('data',b=>logs+=b);server.stderr.on('data',b=>logs+=b);
  let ready=false;for(let n=0;n<100;n++){try{await fetch(origin+'/manifest.php');ready=true;break;}catch{await delay(50);}}assert.ok(ready,logs);
  const before=dump(),requests=[];
  const nativeManifest=await (await fetch(origin+'/manifest.php')).json();
  const native=new VP3ProfileWebMCPRuntimeV100({documentObject:{modelContext:new ModelContext()},endpoint:origin+'/api/profile-webmcp-v100.php',sessionProof:'c'.repeat(64),fetchImpl:async(url,options)=>{requests.push({surface:'native',body:JSON.parse(options.body)});return fetch(url,options);}});
  const external=new ExternalRuntime({documentObject:{modelContext:new ModelContext()},endpoint:origin+'/api/profile-webmcp-external-v120.php',publicKey:'a'.repeat(40),fetchImpl:async(url,options)=>{if(options.body)requests.push({surface:'external',body:JSON.parse(options.body)});return fetch(url,{...options,headers:{...options.headers,Origin:'https://site.example'}});}});
  await native.start(nativeManifest);await external.start();assert.equal(external.chatGrant,'','read-only Agent discovery needs no chat grant');
  for(const runtime of [native,external])for(const name of tools){
    const definition=runtime.documentObject.modelContext.tools.get(name);assert.ok(definition,name+' registered');assert.equal(definition.annotations.readOnlyHint,true);assert.equal(definition.annotations.consequentialHint,false);
    const result=await definition.execute({},{});assert.equal(result.ok,true,JSON.stringify(result)+'\n'+logs);assert.doesNotMatch(JSON.stringify(result),/SECRET|instructions|owner_user_id|visitor_user_id|confirmation_token/);checks++;
    assert.equal(requests.at(-1).body.tool,name);assert.deepEqual(requests.at(-1).body.input,{});
    if(name==='vp3.agent.get')assert.equal(result.agent.ai_representative,true);
    if(name==='vp3.profile.public_state.get')Object.values(result.public_state).forEach(v=>assert.equal(typeof v,'boolean'));
    if(name==='vp3.profile.media.get'){
      assert.match(result.media.avatar_url,/\/api\/profile-media.php\?/);assert.match(result.media.cover_url,/bucket=profile-covers/);
      for(const mediaUrl of Object.values(result.media)){
        const media=await fetch(mediaUrl);assert.equal(media.status,200);assert.match(media.headers.get('content-type'),/image\/png/);
        assert.equal(media.headers.get('x-content-type-options'),'nosniff');assert.ok((await media.arrayBuffer()).byteLength>0);checks++;
      }
    }
  }
  assert.equal(dump(),before,'native/external real API and runtime reads preserve canonical rows');
  async function post(surface,name,input={},expected=200,extra={}){
    const endpoint=surface==='native'?'profile-webmcp-v100':'profile-webmcp-external-v120';
    const body={manifest_version:'vp3.profile.webmcp.v1',surface:surface==='native'?'native_profile':'external_site',profile_username:'owner',tool:name,input,property_id:101,...extra.body};
    const r=await fetch(`${origin}/api/${endpoint}.php`+(surface==='external'?'?key='+'a'.repeat(40):''),{method:'POST',headers:{'Content-Type':'application/json','X-VP3-WebMCP-Session':'c'.repeat(64),Origin:surface==='native'?origin:'https://site.example',...extra.headers},body:JSON.stringify(body)});
    const text=await r.text();assert.equal(r.status,expected,text+'\n'+logs);assert.match(r.headers.get('cache-control'),/no-store/);assert.equal(r.headers.get('x-content-type-options'),'nosniff');assert.doesNotMatch(text,/SECRET|instructions|confirmation_token|PDOException/);checks++;return JSON.parse(text);
  }
  for(const surface of ['native','external']){
    for(const name of tools)await post(surface,name,{owner_id:2},400);
    await post(surface,tools[0],{},200,{headers:{'X-Fixture-Viewer':'2'}});
    mutate('UPDATE user_profiles SET is_public=0 WHERE user_id=1');
    for(const viewer of ['0','1','2'])await post(surface,tools[0],{},404,{headers:{'X-Fixture-Viewer':viewer}});
    for(const bucket of ['avatars','profile-covers']){const media=await fetch(`${origin}/api/profile-media.php?bucket=${bucket}&file=public.png`);assert.equal(media.status,404,'unpublished media is unavailable to guests');assert.match(media.headers.get('cache-control'),/no-store/);checks++;}
    mutate('UPDATE user_profiles SET is_public=1 WHERE user_id=1');
    mutate('UPDATE users SET is_active=0 WHERE id=1');await post(surface,tools[0],{},404);mutate('UPDATE users SET is_active=1 WHERE id=1');
    mutate('UPDATE user_profiles SET profile_agent_enabled=0 WHERE user_id=1');
    assert.equal((await post(surface,tools[2])).public_state.profile_agent_available,false);await post(surface,'vp3.agent.get',{},404);mutate('UPDATE user_profiles SET profile_agent_enabled=1 WHERE user_id=1');
  }
  await post('native',tools[0],{},403,{headers:{'X-VP3-WebMCP-Session':'wrong'}});
  await post('external',tools[0],{},403,{headers:{Origin:'https://unrelated.example'}});
  await post('external',tools[0],{},403,{body:{property_id:102}});
  mutate('UPDATE user_profiles SET share_visit_identity=1 WHERE user_id=2');
  const disclosed=await post('native',tools[2],{},200,{headers:{'X-Fixture-Viewer':'2'}});assert.equal(disclosed.public_state.viewer_identity_disclosed,true);
  const anonymous=await post('external',tools[2],{},200,{headers:{'X-Fixture-Viewer':'2'}});assert.equal(anonymous.public_state.viewer_authenticated,false);assert.equal(anonymous.public_state.viewer_identity_disclosed,false);
  mutate("UPDATE users SET avatar_path='/private/SECRET.png' WHERE id=1");mutate("UPDATE user_profiles SET cover_path='/uploads/profile-covers/missing.png' WHERE user_id=1");
  for(const surface of ['native','external'])assert.deepEqual((await post(surface,tools[1])).media,{},'unavailable media is an empty JSON object');
  native.stop();external.stop();assert.equal(native.registrations.size,0);assert.equal(external.registrations.size,0);
  assert.doesNotMatch(logs,/PHP (?:Warning|Notice|Fatal|Parse)/);console.log(`PROFILE_WEBMCP_DISCOVERY_V110_HTTP_RUNTIME=PASS (${checks} real API requests)`);
}finally{
  if(server){server.kill();if(server.exitCode===null)await new Promise(resolve=>server.once('exit',resolve));}
  fs.rmSync(root,{recursive:true,force:true});
}
