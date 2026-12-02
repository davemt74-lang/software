import assert from 'node:assert/strict';
import {spawn,execFileSync} from 'node:child_process';
import {mkdtempSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {randomUUID} from 'node:crypto';
import {setTimeout as delay} from 'node:timers/promises';
import {preparePhoneSite,localPort} from './fixtures/phone-site-v1.mjs';
const repo=fileURLToPath(new URL('..',import.meta.url)),php=process.env.VP3_PHP_BINARY||'php';
const root=mkdtempSync(path.join(tmpdir(),'phone-project-http-')),site=root+'/web',sessions=root+'/sessions';
let server,errors='';
try {
  const users=preparePhoneSite(repo,site,sessions,php),owner=users[0];
  execFileSync(php,['-r',`$p=new PDO('sqlite:'.$argv[1]);
    $p->exec('CREATE TABLE user_media_assets(id INTEGER PRIMARY KEY,user_id INTEGER,media_type TEXT,title TEXT,mime_type TEXT,file_path TEXT,file_size INTEGER,duration_seconds REAL,source TEXT,metadata_json TEXT,created_at TEXT,updated_at TEXT)');
    $p->exec('CREATE TABLE video_editor_projects(id INTEGER PRIMARY KEY,user_id INTEGER,title TEXT,settings_json TEXT,timeline_json TEXT,created_at TEXT,updated_at TEXT)');`,root+'/data.sqlite']);
  const origin='http://127.0.0.1:'+await localPort();
  server=spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-S',origin.slice(7),'-t',site],{stdio:['ignore','ignore','pipe']});
  server.stderr.on('data',bytes=>{if(/Fatal error|Parse error|Uncaught/.test(bytes.toString()))errors+=bytes;});
  let alive=false;for(let i=0;i<100;i++){try{if((await fetch(origin+'/health.txt')).ok){alive=true;break;}}catch{}await delay(50);}
  assert.ok(alive,'the real PHP fixture starts');
  const json=async(endpoint,input,user=owner,extra={})=>{
    const response=await fetch(origin+endpoint,{method:'POST',headers:{'Content-Type':'application/json',Cookie:'PHPSESSID='+user.session,'X-VP3-Working-Attention':user.binding,...extra},body:JSON.stringify({csrf_token:user.csrf,...input})});
    return {status:response.status,body:await response.json()};
  };
  const ownerCall=async(action,fields={})=>{
    const result=await json('/api/phone-tracking-v1.php',{action,request_id:randomUUID(),...fields});
    assert.equal(result.body.ok,true,action+' '+JSON.stringify(result));return result.body;
  };
  const edit=async(input,user=owner)=>json('/api/video-editor-v86.php',input,user);
  const created=await edit({action:'save',project_id:0,title:'Field project',timeline:[],width:1920,height:1080,fps:30});
  assert.equal(created.body.ok,true,JSON.stringify(created));
  const project=created.body.project,id=project.project_id;
  const foreign=await edit({action:'save',project_id:0,title:'SECRET OTHER PROJECT',timeline:[]},users[1]);
  assert.equal(foreign.body.ok,true);
  const invite=await ownerCall('invite');
  const claimed=await fetch(origin+'/api/phone-location-v1.php',{method:'POST',headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},body:JSON.stringify({action:'claim',invite:invite.invite,name:'Project phone'})});
  const claim=await claimed.json();assert.equal(claim.ok,true);
  const cookie=claimed.headers.getSetCookie().find(value=>value.startsWith('vp3_phone_device_v1=')).split(';')[0];
  const pairing={device_id:claim.device.id,generation:claim.device.generation};
  const approved=await ownerCall('approve',{...pairing,allow_location:false});pairing.generation=approved.device.generation;
  await ownerCall('editor_access',{...pairing,expected_revision:0,enabled:true});
  const route={...pairing,expected_revision:0,project_id:id,auto_add:true};
  assert.equal((await json('/api/phone-tracking-v1.php',{action:'editor_destination',...route},{...owner,session:users[1].session})).status,403,'foreign session cannot use the owner page binding');
  assert.equal((await json('/api/phone-tracking-v1.php',{action:'editor_destination',...route},owner,{Cookie:cookie})).status,401,'a companion cannot grant its own project destination');
  assert.equal((await json('/api/phone-tracking-v1.php',{action:'editor_destination',...route,project_id:foreign.body.project_id})).status,404,'the owner cannot select another account’s project');
  const routed=await ownerCall('editor_destination',route);assert.equal(routed.editor_destination.revision,1);
  assert.equal((await json('/api/phone-tracking-v1.php',{action:'editor_destination',...route})).status,409,'stale destination settings cannot replace a newer owner choice');
  const holder=await fetch(origin+'/api/phone-location-v1.php',{method:'POST',headers:{'Content-Type':'application/json','X-VP3-Phone':'1',Cookie:cookie},body:JSON.stringify({action:'status'})}).then(r=>r.json());
  assert.equal(holder.device.editor_access.destination.project_title,'Field project');
  assert.ok(!JSON.stringify(holder).includes('SECRET OTHER PROJECT'),'the holder sees its selected destination, never the project catalog');
  const bytes=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jlcQAAAAASUVORK5CYII=','base64');
  const fields={action:'media_submit_chunk',...pairing,submission_id:randomUUID().replaceAll('-',''),index:0,total_bytes:bytes.length,mime_type:'image/png',title:'Field photo',editor_revision:1,route_revision:1};
  const upload=async()=>{
    const form=new FormData();for(const [key,value] of Object.entries(fields))form.append(key,String(value));form.append('chunk',new Blob([bytes]),'chunk.bin');
    const response=await fetch(origin+'/api/phone-location-v1.php?media_submit=1',{method:'POST',headers:{'X-VP3-Phone':'1',Cookie:cookie},body:form});
    return {status:response.status,body:await response.json()};
  };
  const receipt=await upload();assert.equal(receipt.body.ok,true,JSON.stringify(receipt));
  assert.equal(receipt.body.routing.state,'timeline_added');assert.equal(receipt.body.routing.project_id,id);
  assert.deepEqual((await upload()).body,receipt.body,'a retried HTTP submission returns the same destination receipt');
  const saved=(await edit({action:'read',project_id:id})).body;
  assert.equal(saved.project.timeline.length,1,'the real upload endpoint updates the saved timeline without any editor page');
  assert.equal(saved.project.timeline[0].id,'phone-'+fields.submission_id);assert.equal(saved.project_media.length,1);
  const stale=await edit({action:'save',project_id:id,title:'Old editor',timeline:[],expected_revision:project.revision});
  assert.equal(stale.status,409);assert.equal(stale.body.code,'project_conflict');assert.equal(stale.body.project.timeline.length,1);
  assert.equal((await edit({action:'read',project_id:id},users[1])).status,404,'project reads are owner scoped');
  assert.equal((await edit({action:'read',project_id:id,csrf_token:'stale'})).status,419,'project refresh requires the current session token');
  assert.equal((await json('/api/video-editor-v86.php',{action:'read',project_id:id},owner,{Cookie:cookie})).status,403,'Editor upload permission grants no project-read API access');
  const accepted=await edit({action:'save',project_id:id,title:'Reviewed project',timeline:saved.project.timeline,expected_revision:saved.project.revision});
  assert.equal(accepted.body.ok,true);assert.equal(accepted.body.project.timeline.length,1);
  await ownerCall('editor_destination',{...route,expected_revision:1,auto_add:false});
  fields.submission_id=randomUUID().replaceAll('-','');fields.route_revision=2;
  assert.equal((await upload()).body.routing.state,'project_media');
  const association=(await edit({action:'read',project_id:id})).body;
  assert.equal(association.project.timeline.length,1);assert.equal(association.project_media.length,2,'project media is associated without forcing a timeline edit');
  const rows=JSON.parse(execFileSync(php,['-r',`$p=new PDO('sqlite:'.$argv[1]);echo json_encode($p->query('SELECT asset_id,receipt_id FROM vp3_phone_media_submissions_v1')->fetchAll(PDO::FETCH_ASSOC));`,root+'/data.sqlite'],{encoding:'utf8'}));
  assert.equal(rows.length,2);assert.ok(rows.every(row=>row.asset_id>0&&row.receipt_id>0),'each submission also has a private library asset and specialist Chat receipt');
  const privateFile=await fetch(origin+'/media-library-file-v86.php?id='+rows[0].asset_id,{headers:{Cookie:'PHPSESSID='+owner.session}});
  assert.equal(privateFile.status,200);assert.deepEqual(Buffer.from(await privateFile.arrayBuffer()),bytes);
  assert.equal(errors,'');
  console.log('PASS real HTTP owner destinations, companion privacy, closed-editor timeline routing, retry, revision conflicts, project media and private receipts');
} finally {
  if(server){server.kill('SIGTERM');await new Promise(resolve=>server.once('exit',resolve));}
  rmSync(root,{recursive:true,force:true});
}
