import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {copyFileSync,mkdirSync,mkdtempSync,rmSync,writeFileSync} from 'node:fs';
import {createServer} from 'node:net';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
const root=mkdtempSync(join(tmpdir(),'vp3-email-capture-http-'));let server,logs='';
try{
  mkdirSync(join(root,'api'));mkdirSync(join(root,'includes'));
  for(const name of ['gmail-email-capture-source-v1.php','gmail-email-capture-input-v1.php'])copyFileSync(new URL('../includes/'+name,import.meta.url),join(root,'includes',name));
  copyFileSync(new URL('../api/gmail-email-capture-v1.php',import.meta.url),join(root,'api/gmail-email-capture-v1.php'));
  writeFileSync(join(root,'includes/bootstrap.php'),`<?php
header('X-Fixture-Read-Only-Bootstrap: '.(defined('VP3_SPECIALIST_USAGE_READ_ONLY')&&VP3_SPECIALIST_USAGE_READ_ONLY?'1':'0'));
session_start();
if(isset($_SERVER['HTTP_X_FIXTURE_PHONE']))define('VP3_PHONE_AGENT_NATIVE_V1',true);
function current_user():?array{return isset($_SERVER['HTTP_X_FIXTURE_ANONYMOUS'])?null:['id'=>(int)($_SERVER['HTTP_X_FIXTURE_OWNER']??1)];}
function has_permission($name,$user):bool{return !isset($_SERVER['HTTP_X_FIXTURE_DENY']);}
function csrf_token():string{return 'http-capture-csrf';}
function db():PDO{static $pdo;return $pdo??=new PDO('sqlite::memory:');}
function vp3_participant_scope_v1():?array{return isset($_SERVER['HTTP_X_FIXTURE_PARTICIPANT'])?['participant_id'=>3]:null;}
function ai_decrypt_secret(string $value):string{return $value;}
function agent_connection_gmail_id_v1($value):string{return is_string($value)&&preg_match('/^[A-Za-z0-9_-]{1,190}$/D',$value)?$value:'';}
`);
  writeFileSync(join(root,'includes/agent-chat-runtime-v2160.php'),`<?php
function vp3_agent_chat_resolve_agent_v380(PDO $pdo,array $user,int $agent):?array{
 if($user['id']===1&&in_array($agent,[0,7],true))return $agent?['id'=>$agent]:null;
 throw new DomainException('Foreign Agent.',403);
}
function vp3_agent_chat_principal_v380(array $user,?array $agent):array{return ['agent_id'=>$agent['id']??0];}
`);
  writeFileSync(join(root,'includes/agent-email-preferences-http-v1.php'),`<?php
function agent_email_preferences_http_current_v1(PDO $pdo,array $user,array $principal,int $chat):Closure{
 return static function()use($principal,$chat):bool{
  if(isset($_SERVER['HTTP_X_FIXTURE_REVOKED'])||($principal['agent_id']===7?$chat!==11:$chat!==14))throw new DomainException('Private Chat access changed.',403);
  return true;
 };
}
`);
  writeFileSync(join(root,'includes/gmail-email-capture-v1.php'),`<?php
require_once __DIR__.'/gmail-email-capture-source-v1.php';require_once __DIR__.'/gmail-email-capture-input-v1.php';
function gmail_email_capture_analyze_v1($pdo,$user,$principal,$chat,$source,$input,$current):array{
 $current();$c=gmail_email_capture_input_v1($input);$anchor=gmail_email_capture_anchor_v1($input['anchor']??null,$c['text']);header('X-Fixture-Capture: analyze');
 return ['id'=>substr(gmail_email_capture_hash_v1([$user['id'],$principal['agent_id'],$chat,$input['request_id']]),0,32),'kind'=>'analysis','state'=>'ready','anchor'=>$anchor,'result'=>['summary'=>'Scoped selected text']];
}
function gmail_email_capture_annotate_v1($pdo,$user,$principal,$chat,$source,$input,$current):array{
 $current();if(!is_string($input['request_id']??null)||!preg_match('/^[a-f0-9]{32}$/D',$input['request_id']))throw new DomainException('Invalid annotation request.',422);
 $text=gmail_email_capture_text_v1($input['text']??'',6000);$note=gmail_email_capture_text_v1($input['note']??'',4096);$anchor=gmail_email_capture_anchor_v1($input['anchor']??null,$text);
 header('X-Fixture-Capture: annotate');return ['id'=>substr(gmail_email_capture_hash_v1([$user['id'],$principal['agent_id'],$chat,$input['request_id']]),0,32),'kind'=>'annotation','state'=>'saved','mode'=>'text','selected_text'=>$text,'note'=>$note,'anchor'=>$anchor,'result'=>null,'actions'=>[]];
}
function gmail_email_capture_highlights_v1($pdo,$user,$principal,$chat,$source,$cursor,$current):array{
 $current();header('X-Fixture-Capture: highlights');return ['items'=>[],'next_cursor'=>null];
}
function gmail_email_capture_get_v1($pdo,$user,$principal,$chat,$source,$id,$current):array{
 $current();if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new DomainException('Invalid saved result.',422);
 header('X-Fixture-Capture: get');return ['id'=>$id,'state'=>'ready'];
}
function gmail_email_capture_history_v1($pdo,$user,$principal,$chat,$source,$cursor,$current):array{
 $current();header('X-Fixture-Capture: history');return ['items'=>[],'next_cursor'=>null,'actions'=>[]];
}
function gmail_email_capture_reopen_v1($pdo,$user,$principal,$chat,$id,$current):array{
 $current();header('X-Fixture-Capture: reopen');return ['message'=>['subject'=>'Original email','body'=>'Current source','capture_source'=>'opaque'],'capture'=>['id'=>$id,'state'=>'ready']];
}
function gmail_email_capture_finding_v1($pdo,$user,$principal,$chat,$source,$action,$input,$current):array{
 $current();header('X-Fixture-Capture: '.$action);return ['kind'=>$action,'message'=>'Finding saved'];
}
function gmail_email_capture_save_v1($pdo,$user,$principal,$chat,$source,$action,$input,$current):array{
 $current();header('X-Fixture-Capture: '.$action);return ['kind'=>$action,'message'=>'Saved'];
}
function gmail_email_capture_chat_prepare_v1($pdo,$user,$principal,$chat,$source,$input,$current):array{
 $capture=gmail_email_capture_annotate_v1($pdo,$user,$principal,$chat,$source,$input,$current);
 foreach(['capture_id','reading_id'] as $key)if(isset($input[$key])&&(!is_string($input[$key])||!preg_match('/^[a-f0-9]{32}$/D',$input[$key])))throw new DomainException('Invalid capture identity.',422);
 if(isset($input['capture_id']))$capture['id']=$input['capture_id'];header('X-Fixture-Capture: prepare_chat');
 return ['capture'=>$capture,'card'=>['capture_id'=>$capture['id'],'selected_text'=>$capture['selected_text'],'note'=>$capture['note'],'chat_message_id'=>0],'chat_message_id'=>0];
}
function gmail_email_capture_chat_resolve_v1($pdo,$user,$agent,$chat,$id,$current):array{
 $current();header('X-Fixture-Capture: chat_card');return ['card'=>['capture_id'=>$id,'chat_message_id'=>91,'available'=>true]];
}
function gmail_email_capture_chat_handoff_v1($pdo,$user,$principal,$chat,$source,$input,$current):array{
 $current();if(!in_array($input['route']??null,['research','amazon'],true)||($input['status']??null)!==($input['route']==='research'?'prepared':'opened'))throw new DomainException('Invalid handoff.',422);
 header('X-Fixture-Capture: handoff');return ['card'=>['capture_id'=>$input['capture_id'],'chat_message_id'=>91],'chat_message_id'=>91];
}
function gmail_email_capture_chat_issue_v1($pdo,$user,$principal,$chat,$source,$input,$current):array{
 $current();header('X-Fixture-Capture: action_issue');return ['card'=>['capture_id'=>$input['capture_id'],'chat_message_id'=>91],'chat_message_id'=>91];
}
function fixture_reply_binding(array $input):array{
 foreach(['capture_id'=>32,'source_revision'=>64] as $field=>$length)if(!is_string($input[$field]??null)||!preg_match('/^[a-f0-9]{'.$length.'}$/D',$input[$field]))throw new DomainException('Choose the current saved capture.',422);
 return ['capture_id'=>$input['capture_id'],'source_revision'=>$input['source_revision']];
}
function gmail_email_capture_reply_get_v1($pdo,$user,$agent,$chat,$input,$key,$current):array{
 $current();$binding=fixture_reply_binding($input);header('X-Fixture-Capture: reply_get');
 return ['draft'=>null,'card'=>$binding+['owner_user_id'=>$user['id'],'agent_id'=>$agent,'conversation_id'=>$chat,'chat_message_id'=>91,'available'=>true],'chat_message_id'=>91];
}
function gmail_email_capture_reply_prepare_v1($pdo,$user,$agent,$chat,$input,$key,$current):array{
 $current();$binding=fixture_reply_binding($input);
 if(!is_string($input['request_id']??null)||!preg_match('/^[a-f0-9]{32}$/D',$input['request_id']))throw new DomainException('Choose a valid reply request.',422);
 gmail_email_capture_text_v1($input['instruction']??'',600);header('X-Fixture-Capture: reply_prepare');
 return ['draft'=>['id'=>str_repeat('f',32),'status'=>'write_queued','gmail_capture_reply_v1'=>$binding+['owner_user_id'=>$user['id'],'agent_id'=>$agent,'conversation_id'=>$chat,'chat_message_id'=>91]],
 'card'=>$binding+['owner_user_id'=>$user['id'],'agent_id'=>$agent,'conversation_id'=>$chat,'chat_message_id'=>91,'available'=>true],'chat_message_id'=>91];
}
`);
  const port=await new Promise(resolve=>{const s=createServer().listen(0,'127.0.0.1',()=>{const p=s.address().port;s.close(()=>resolve(p));});});
  server=spawn(process.env.PHP_BINARY||'php',['-S',`127.0.0.1:${port}`,'-t',root],{stdio:['ignore','pipe','pipe']});
  server.stdout.on('data',d=>logs+=d);server.stderr.on('data',d=>logs+=d);
  const url=`http://127.0.0.1:${port}/api/gmail-email-capture-v1.php`;
  for(let i=0;i<80;i++){try{await fetch(url);break;}catch{await new Promise(resolve=>setTimeout(resolve,25));}}
  const source={contract:'gmail-capture-source-v1',owner:1,connection:7,grant:'a'.repeat(64),fingerprint:'fingerprint',account:'owner@example.test',message:'capture_one',thread:'capture_thread',revision:'b'.repeat(64),expires:Math.floor(Date.now()/1000)+900};
  const token=Buffer.from(JSON.stringify(source)).toString('hex');
  const input={action:'analyze',owner_key:'1',agent_id:7,conversation_id:11,csrf_token:'http-capture-csrf',source_ref:token,request_id:'c'.repeat(32),mode:'text',text:'Selected email date',image:'',timezone:'America/Phoenix'};
  async function post(body=input,headers={}){const r=await fetch(url,{method:'POST',headers:{'Content-Type':'application/json',...headers},body:typeof body==='string'?body:JSON.stringify(body)});return {r,data:await r.json()};}
  let n=0;
  const expect=async(body,headers,status,label)=>{const {r}=await post(body,headers);assert.equal(r.status,status,label);n++;};
  let {r,data}=await post();assert.equal(r.status,200);assert.equal(r.headers.get('x-fixture-capture'),'analyze');assert.equal(r.headers.get('cache-control'),'private, no-store');assert.equal(r.headers.get('referrer-policy'),'no-referrer');n++;
  assert.equal(r.headers.get('x-fixture-read-only-bootstrap'),'0','Explicit AI analysis keeps its normal execution path');n++;
  const id=data.capture.id;
  const get={...input,action:'get'};for(const field of ['mode','text','image','timezone'])delete get[field];
  ({r,data}=await post(get));assert.equal(r.status,200);assert.equal(data.capture.id,id,'Lost-body GET derives the exact same scoped saved attempt identity');n++;
  for(const action of ['calendar','reminder']){const body={...input,action,fields:{title:'Reviewed action'}};for(const key of ['request_id','mode','image','timezone'])delete body[key];const {r}=await post(body);assert.equal(r.status,200);assert.equal(r.headers.get('x-fixture-capture'),action);n++;}
  const base={owner_key:input.owner_key,agent_id:7,conversation_id:11,csrf_token:input.csrf_token,source_ref:token};
  ({r,data}=await post({...base,action:'history'}));assert.equal(r.status,200);assert.deepEqual(data.history.items,[]);assert.equal(r.headers.get('x-fixture-capture'),'history');n++;
  const anchor={version:1,text:{exact:input.text,prefix:'',suffix:'',start:0,end:input.text.length},region:{x:2,y:4,width:180,height:30,body_width:400,body_height:200,view:'formatted'}};
  const annotation={...base,action:'annotate',request_id:'e'.repeat(32),text:input.text,note:'My reviewed note.',anchor};
  ({r,data}=await post(annotation));assert.equal(r.status,200);assert.equal(r.headers.get('x-fixture-capture'),'annotate');assert.equal(r.headers.get('x-fixture-read-only-bootstrap'),'0');assert.equal(data.capture.kind,'annotation');assert.equal(data.capture.state,'saved');assert.equal(data.capture.note,'My reviewed note.');assert.deepEqual(data.capture.anchor,anchor);assert.equal(data.capture.result,null);n++;
  ({r,data}=await post({...input,anchor}));assert.equal(r.status,200);assert.equal(data.capture.kind,'analysis');assert.deepEqual(data.capture.anchor,anchor);n++;
  const highlights={...base,action:'highlights'};
  ({r,data}=await post(highlights));assert.equal(r.status,200);assert.equal(r.headers.get('x-fixture-capture'),'highlights');assert.equal(r.headers.get('x-fixture-read-only-bootstrap'),'1','Highlight reads must disable incidental work before bootstrap runs');assert.equal(r.headers.get('cache-control'),'private, no-store');assert.deepEqual(data.highlights,{items:[],next_cursor:null});n++;
  await expect({...highlights,cursor:[]},{},422,'non-string highlights cursor');
  await expect({...annotation,mode:'photo'},{},422,'manual annotations cannot invoke photo analysis');
  await expect({...annotation,anchor:[]},{},422,'array highlight anchor');
  await expect({...annotation,anchor:{...anchor,text:{...anchor.text,exact:'Another email'}}},{},422,'highlight quote must match its selected text');
  await expect({...annotation,anchor:{...anchor,region:{...anchor.region,x:399}}},{},422,'highlight remains within the email body');
  await expect({...annotation,anchor:{...anchor,text:{...anchor.text,end:2}}},{},422,'highlight quote offsets match UTF-16 text length');
  await expect({...annotation,note:'a'.repeat(4097)},{},422,'manual notes are bounded');
  await expect({...annotation,request_id:[]},{},422,'manual annotation identity is a valid request ID');
  for(const body of [annotation,highlights]){
    await expect(body,{'X-Fixture-Anonymous':'1'},401,body.action+' requires owner login');
    await expect({...body,owner_key:'2'},{},409,body.action+' rejects a changed account');
    await expect({...body,csrf_token:'bad'},{},419,body.action+' requires CSRF');
    await expect({...body,agent_id:8},{},403,body.action+' cannot cross Agents');
    await expect({...body,conversation_id:12},{},403,body.action+' cannot cross Chats');
    await expect(body,{'X-Fixture-Phone':'1'},403,body.action+' is not paired Phone authority');
    await expect(body,{'X-Fixture-Participant':'1'},403,body.action+' is not participant authority');
    await expect(body,{'X-Fixture-Revoked':'1'},403,body.action+' rechecks current private scope');
    await expect({...body,source_ref:'invalid'},{},422,body.action+' requires its signed email source');
    await expect({...body,source_ref:Buffer.from(JSON.stringify({...source,owner:2})).toString('hex')},{},409,body.action+' cannot borrow a foreign email source');
  }
  for(const action of ['task','chat']){({r,data}=await post({...base,action,capture_id:id,text:'Reviewed excerpt',fields:action==='task'?{title:'Reviewed task',notes:'Finding'}:{message:'Reviewed finding'}}));assert.equal(r.status,200);assert.equal(data.saved.kind,action);assert.equal(r.headers.get('x-fixture-capture'),action);n++;}
  await expect(input,{'X-Fixture-Anonymous':'1'},401,'anonymous capture');
  await expect(input,{'X-Fixture-Deny':'1'},401,'revoked Chat entitlement');
  await expect({...input,owner_key:'2'},{},409,'changed owner');
  await expect({...input,csrf_token:'bad'},{},419,'CSRF');
  await expect({...input,agent_id:8},{},403,'other Agent');
  await expect({...input,conversation_id:12},{},403,'other Chat');
  await expect(input,{'X-Fixture-Phone':'1'},403,'paired Phone cannot acquire owner capture actions');
  await expect(input,{'X-Fixture-Participant':'1'},403,'reported participant cannot acquire owner capture actions');
  await expect(input,{'X-Fixture-Revoked':'1'},403,'late private scope revocation');
  await expect({...input,url:'https://private.example/action?token=secret'},{},422,'arbitrary target field');
  await expect({...input,mode:'photo',image:'https://private.example/photo'},{},422,'remote image URL');
  await expect({...input,source_ref:'invalid'},{},422,'malformed source');
  await expect({...input,source_ref:Buffer.from(JSON.stringify({...source,owner:2})).toString('hex')},{},409,'foreign signed source');
  await expect({...input,source_ref:Buffer.from(JSON.stringify({...source,expires:1})).toString('hex')},{},409,'expired source');
  await expect({...input,action:'send_email'},{},422,'no email send operation');
  await expect([] ,{},422,'JSON list');await expect('"scalar"',{},422,'JSON scalar');await expect('x'.repeat(460001),{},413,'bounded body');
  await expect({...get,capture_id:'d'.repeat(32)},{},422,'ambiguous saved result identity');
  const captureGet={...base,action:'get',capture_id:[]};await expect(captureGet,{},422,'non-string saved result identity');
  await expect({...base,action:'history',cursor:[]},{},422,'non-string history cursor');
  for(const action of ['history','task','chat']){
    const body={...base,action,...(action==='history'?{}:{fields:{title:'No side effect'},text:''})};
    await expect(body,{'X-Fixture-Revoked':'1'},403,action+' rechecks the live private Chat');
    await expect(body,{'X-Fixture-Phone':'1'},403,action+' remains unavailable to paired Phone authority');
  }
  const reopen={owner_key:'1',agent_id:7,conversation_id:11,csrf_token:input.csrf_token,action:'reopen',capture_id:id};
  ({r,data}=await post(reopen));assert.equal(r.status,200);assert.equal(r.headers.get('x-fixture-capture'),'reopen');assert.equal(data.capture.id,id);n++;
  await expect({...reopen,source_ref:token},{},422,'reopen uses only its exact stored source');
  await expect({...reopen,capture_id:[]},{},422,'reopen refuses non-string capture IDs');
  await expect({...reopen,capture_id:'not-a-capture'},{},422,'reopen refuses malformed capture IDs');
  await expect({...reopen,csrf_token:'bad'},{},419,'reopen requires CSRF');
  await expect({...reopen,agent_id:8},{},403,'reopen cannot cross Agents');
  await expect({...reopen,conversation_id:12},{},403,'reopen cannot cross Chats');
  await expect(reopen,{'X-Fixture-Phone':'1'},403,'reopen is not paired Phone authority');
  await expect(reopen,{'X-Fixture-Participant':'1'},403,'reopen is not participant authority');
  await expect(reopen,{'X-Fixture-Revoked':'1'},403,'reopen rechecks current access');
  const prepare={...annotation,action:'prepare_chat'};
  ({r,data}=await post(prepare));assert.equal(r.status,200);assert.equal(r.headers.get('x-fixture-capture'),'prepare_chat');assert.equal(data.card.selected_text,input.text);assert.equal(data.chat_message_id,0);n++;
  ({r,data}=await post({...prepare,capture_id:id,reading_id:'f'.repeat(32)}));assert.equal(r.status,200);assert.equal(data.capture.id,id);n++;
  const cardRead={...reopen,action:'chat_card'};
  ({r,data}=await post(cardRead));assert.equal(r.status,200);assert.equal(r.headers.get('x-fixture-read-only-bootstrap'),'1');assert.equal(data.card.capture_id,id);assert.equal(data.chat_message_id,91);n++;
  await expect({...cardRead,source_ref:token},{},422,'saved card refresh accepts only the canonical scoped capture ID');
  await expect({...cardRead,capture_id:[]},{},422,'saved card refresh rejects a malformed capture ID');
  const handoff={...base,action:'handoff',capture_id:id,request_id:'f'.repeat(32),route:'research',query:'Camera comparison',status:'prepared'};
  ({r,data}=await post(handoff));assert.equal(r.status,200);assert.equal(r.headers.get('x-fixture-capture'),'handoff');assert.equal(data.card.capture_id,id);n++;
  ({r}=await post({...handoff,route:'amazon',status:'opened'}));assert.equal(r.status,200);n++;
  await expect({...handoff,route:'calendar'},{},422,'public handoff cannot acquire a native mutation route');
  await expect({...handoff,status:'completed'},{},422,'public handoff cannot invent a completed research result');
  const issue={...base,action:'action_issue',capture_id:id,request_id:'f'.repeat(32),kind:'calendar',status:'unconfirmed'};
  ({r,data}=await post(issue));assert.equal(r.status,200);assert.equal(data.chat_message_id,91);n++;
  await expect({...issue,status:'failed'},{},422,'the browser cannot assert definite native failure');
  await expect({...prepare,image:'data:image/jpeg;base64,Zm9v'},{},422,'preparing a Chat source does not start screenshot analysis');
  await expect({...prepare,capture_id:[]},{},422,'preparing rejects malformed saved capture identity');
  await expect({...prepare,reading_id:'foreign'},{},422,'preparing rejects malformed saved reading identity');
  await expect({...base,action:'calendar',capture_id:id,request_id:[],text:'Capture',fields:{title:'Reviewed'}},{},422,'native action request identity is bounded and typed');
  const replyGet={owner_key:'1',agent_id:7,conversation_id:11,csrf_token:input.csrf_token,action:'reply_get',capture_id:id,source_revision:'b'.repeat(64)};
  const replyPrepare={...replyGet,action:'reply_prepare',request_id:'a'.repeat(32),instruction:'Confirm the date and ask which images are needed.'};
  ({r,data}=await post(replyGet));assert.equal(r.status,200);assert.equal(r.headers.get('x-fixture-capture'),'reply_get');assert.equal(r.headers.get('x-fixture-read-only-bootstrap'),'1');assert.equal(data.draft,null);assert.equal(data.card.capture_id,id);n++;
  ({r,data}=await post(replyPrepare));assert.equal(r.status,200);assert.equal(r.headers.get('x-fixture-capture'),'reply_prepare');assert.equal(data.draft.status,'write_queued');assert.equal(data.draft.gmail_capture_reply_v1.source_revision,replyGet.source_revision);assert.equal(r.headers.get('cache-control'),'private, no-store');n++;
  const optionalDirection={...replyPrepare};delete optionalDirection.instruction;await expect(optionalDirection,{},200,'reply direction is optional for a readable saved capture');
  for(const body of [replyGet,replyPrepare]){
    await expect({...body,source_ref:token},{},422,body.action+' rejects browser-provided source authority');
    await expect({...body,capture_id:[]},{},422,body.action+' requires a string canonical capture ID');
    await expect({...body,source_revision:'changed'},{},422,body.action+' requires a full source revision');
    for(const field of ['to','thread_id','body','sent','image','draft_id'])await expect({...body,[field]:'forged'},{},422,body.action+' rejects browser-provided '+field);
  }
  await expect({...replyPrepare,request_id:[]},{},422,'reply preparation requires a stable typed attempt identity');
  await expect({...replyPrepare,instruction:'x'.repeat(601)},{},422,'reply direction is bounded');
  await expect({...replyPrepare,instruction:{body:'forged'}},{},422,'reply direction must be owner text');
  await expect({...replyGet,request_id:'c'.repeat(32)},{},422,'reading a saved reply cannot introduce another writing request');
  for(const body of [prepare,cardRead,handoff,issue,replyGet,replyPrepare]){
    await expect(body,{'X-Fixture-Anonymous':'1'},401,body.action+' requires owner login');
    await expect({...body,owner_key:'2'},{},409,body.action+' rejects changed owner');
    await expect({...body,csrf_token:'bad'},{},419,body.action+' requires CSRF');
    await expect({...body,agent_id:8},{},403,body.action+' cannot cross Agents');
    await expect({...body,conversation_id:12},{},403,body.action+' cannot cross Chats');
    await expect(body,{'X-Fixture-Phone':'1'},403,body.action+' cannot use paired Phone authority');
    await expect(body,{'X-Fixture-Participant':'1'},403,body.action+' cannot use participant authority');
    await expect(body,{'X-Fixture-Revoked':'1'},403,body.action+' rechecks current private scope');
  }
  const system={...input,agent_id:0,conversation_id:14};({r}=await post(system));assert.equal(r.status,200);n++;
  console.log(`GMAIL_EMAIL_CAPTURE_HTTP=PASS (${n} cases)`);
}catch(error){console.error(logs.slice(-3000));throw error;}
finally{if(server){server.kill();await new Promise(resolve=>server.once('exit',resolve));}rmSync(root,{recursive:true,force:true});}
