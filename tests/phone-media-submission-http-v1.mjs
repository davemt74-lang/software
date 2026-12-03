import assert from 'node:assert/strict';
import {spawn,execFileSync} from 'node:child_process';
import {mkdirSync,mkdtempSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {randomUUID} from 'node:crypto';
import {setTimeout as delay} from 'node:timers/promises';
import {preparePhoneSite,localPort} from './fixtures/phone-site-v1.mjs';
const repo=fileURLToPath(new URL('..',import.meta.url)),php=process.env.VP3_PHP_BINARY||'php';
const root=mkdtempSync(path.join(tmpdir(),'phone-media-http-')),site=root+'/web',sessions=root+'/sessions';
let server,errors='';
try {
  const users=preparePhoneSite(repo,site,sessions,php),owner=users[0];
  execFileSync(php,['-r',`$p=new PDO('sqlite:'.$argv[1]);$p->exec('CREATE TABLE user_media_assets(id INTEGER PRIMARY KEY,user_id INTEGER,media_type TEXT,title TEXT,mime_type TEXT,file_path TEXT,file_size INTEGER,duration_seconds REAL,source TEXT,metadata_json TEXT,created_at TEXT,updated_at TEXT)');`,root+'/data.sqlite']);
  const origin='http://127.0.0.1:'+await localPort();
  server=spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-S',origin.slice(7),'-t',site],{stdio:['ignore','ignore','pipe']});
  server.stderr.on('data',bytes=>{if(/Fatal error|Parse error|Uncaught/.test(bytes.toString()))errors+=bytes;});
  let alive=false;
  for(let i=0;i<100;i++){try{if((await fetch(origin+'/health.txt')).ok){alive=true;break;}}catch{}await delay(50);}
  assert.ok(alive,'fixture starts');
  const appPage=await fetch(origin+'/phone-location.php');
  assert.match(appPage.headers.get('content-security-policy'),/img-src[^;]+blob:/,'the real photo-review policy permits selected local blob images');
  const ownerCall=async(action,fields={})=>{
    const response=await fetch(origin+'/api/phone-tracking-v1.php',{method:'POST',headers:{'Content-Type':'application/json',Cookie:'PHPSESSID='+owner.session,'X-VP3-Working-Attention':owner.binding},body:JSON.stringify({action,csrf_token:owner.csrf,...fields,request_id:randomUUID()})});
    const data=await response.json();assert.equal(data.ok,true,action+' '+JSON.stringify(data));return data;
  };
  const invite=await ownerCall('invite',{request_id:randomUUID()});
  const claimed=await fetch(origin+'/api/phone-location-v1.php',{method:'POST',headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},body:JSON.stringify({action:'claim',invite:invite.invite,name:'Media test phone'})});
  const claim=await claimed.json();assert.equal(claim.ok,true);
  const cookie=claimed.headers.getSetCookie().find(value=>value.startsWith('vp3_phone_device_v1=')).split(';')[0];
  await ownerCall('approve',{device_id:claim.device.id,generation:claim.device.generation,request_id:randomUUID(),allow_location:false});
  const status=await fetch(origin+'/api/phone-location-v1.php',{method:'POST',headers:{'Content-Type':'application/json','X-VP3-Phone':'1',Cookie:cookie},body:JSON.stringify({action:'status'})}).then(r=>r.json());
  assert.equal(status.ok,true);
  const bytes=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jlcQAAAAASUVORK5CYII=','base64');
  assert.equal(status.device.editor_access.enabled,false,'a new pairing has no Editor permission');
  const fields={action:'media_submit_chunk',device_id:claim.device.id,generation:String(status.device.generation),submission_id:randomUUID().replaceAll('-',''),index:'0',total_bytes:String(bytes.length),mime_type:'image/png',title:'Phone test photo',editor_revision:'1'};
  const upload=async(headers={})=>{
    const form=new FormData();for(const [key,value] of Object.entries(fields))form.append(key,value);
    form.append('chunk',new Blob([bytes]),'chunk.bin');
    const response=await fetch(origin+'/api/phone-location-v1.php?media_submit=1',{method:'POST',headers:{'X-VP3-Phone':'1',Cookie:cookie,...headers},body:form});
    return {status:response.status,body:await response.json()};
  };
  assert.equal((await upload({Origin:'https://foreign.invalid'})).status,403,'foreign origins cannot submit');
  assert.equal((await upload({Cookie:''})).status,401,'unpaired visitors cannot submit');
  assert.equal((await upload()).status,403,'pairing alone does not allow Editor uploads');
  const forgedOwner=await fetch(origin+'/api/phone-tracking-v1.php',{method:'POST',headers:{'Content-Type':'application/json',Cookie:cookie,'X-VP3-Working-Attention':owner.binding},
    body:JSON.stringify({action:'editor_access',csrf_token:owner.csrf,device_id:claim.device.id,generation:status.device.generation,expected_revision:0,enabled:true})});
  assert.equal(forgedOwner.status,401,'the holder cookie cannot enable its own Editor permission on the owner endpoint');
  const access=await ownerCall('editor_access',{device_id:claim.device.id,generation:status.device.generation,expected_revision:0,enabled:true});
  assert.equal(access.editor_access.enabled,true);
  const recovery=async(extra={},headers={})=>{const response=await fetch(origin+'/api/phone-location-v1.php',{method:'POST',headers:{'Content-Type':'application/json','X-VP3-Phone':'1',Cookie:cookie,...headers},body:JSON.stringify({action:'media_submit_status',device_id:claim.device.id,generation:status.device.generation,submission_id:fields.submission_id,editor_revision:1,route_revision:0,total_bytes:bytes.length,mime_type:'image/png',title:fields.title,duration_seconds:0,...extra})});return {status:response.status,body:await response.json()};};
  const initialRecovery=await recovery();assert.equal(initialRecovery.status,200,JSON.stringify(initialRecovery.body));assert.equal(initialRecovery.body.stage,'not_started');
  assert.equal((await recovery({}, {Cookie:''})).status,401);
  assert.equal((await recovery({}, {Origin:'https://foreign.invalid'})).status,403);
  assert.equal((await recovery({owner_user_id:2})).status,422);
  const submitted=await upload();assert.equal(submitted.status,200);assert.equal(submitted.body.submitted,true);
  assert.equal((await upload()).body.submitted,true,'HTTP retry is idempotent');
  const recovered=await recovery();assert.equal(recovered.body.submitted,true);assert.equal(recovered.body.chunk_hashes.length,1);assert.equal(Object.hasOwn(recovered.body,'asset_id'),false);
  assert.equal((await recovery({title:'Different intent'})).status,409);
  await ownerCall('editor_access',{device_id:claim.device.id,generation:status.device.generation,expected_revision:1,enabled:false});
  assert.equal((await upload()).status,403,'owner revocation closes the real upload endpoint');
  assert.equal((await recovery()).status,403,'owner revocation closes recovery too');
  const rows=JSON.parse(execFileSync(php,['-r',`$p=new PDO('sqlite:'.$argv[1]);echo json_encode($p->query('SELECT id,user_id,source FROM user_media_assets')->fetchAll(PDO::FETCH_ASSOC));`,root+'/data.sqlite'],{encoding:'utf8'}));
  assert.equal(rows.length,1);assert.equal(rows[0].user_id,1);assert.equal(rows[0].source,'phone_companion');
  const mediaURL=origin+'/media-library-file-v86.php?id='+rows[0].id;
  const privateFile=await fetch(mediaURL,{headers:{Cookie:'PHPSESSID='+owner.session}});
  assert.equal(privateFile.status,200);assert.deepEqual(Buffer.from(await privateFile.arrayBuffer()),bytes);
  const foreign=await fetch(mediaURL,{headers:{Cookie:'PHPSESSID='+users[1].session}});assert.ok([403,404].includes(foreign.status));
  assert.equal(errors,'');
  console.log('PASS multipart phone submission, pairing cookie, same-origin enforcement, retry, and owner-only media playback');
} finally {
  if(server){server.kill('SIGTERM');await new Promise(resolve=>server.once('exit',resolve));}
  rmSync(root,{recursive:true,force:true});
}
