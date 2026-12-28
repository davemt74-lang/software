// Real production bootstrap, sessions, permissions and controller under a SELECT-only MySQL credential.
import assert from 'node:assert/strict';
import {randomBytes} from 'node:crypto';
import {execFileSync,spawn} from 'node:child_process';
import fs from 'node:fs/promises';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
const source=path.dirname(path.dirname(fileURLToPath(import.meta.url))),root=await fs.mkdtemp(path.join(os.tmpdir(),'vp3-annotation-http-'));
const php=process.env.PHP_BINARY||'php',suffix=randomBytes(6).toString('hex');
const env={...process.env,VP3_USAGE_HTTP_ROOT:root,VP3_USAGE_HTTP_MYSQL:'1',VP3_USAGE_HTTP_DATABASE:'vp3_usage_http_'+suffix,VP3_USAGE_HTTP_READER:'vp3uh_'+suffix,VP3_USAGE_HTTP_READER_PASSWORD:randomBytes(24).toString('hex')};
const run=(action,...args)=>{const text=execFileSync(php,[path.join(source,'tests/fixtures/specialist-usage-http-v1.php'),action,...args],{env,encoding:'utf8',maxBuffer:5*1024*1024});return text.trim()?JSON.parse(text):null;};
let server,logs='',checks=0;
try{
 await fs.mkdir(path.join(root,'api'));await fs.cp(path.join(source,'includes'),path.join(root,'includes'),{recursive:true});await fs.copyFile(path.join(source,'api/agent-activity-hub-v1.php'),path.join(root,'api/agent-activity-hub-v1.php'));await fs.writeFile(path.join(root,'ready.txt'),'ready');
 const setup=run('setup');assert.equal(setup.readonly_enforced,true);const sessions=setup.sessions;
 run('sql',"ALTER TABLE chat_conversations ADD COLUMN title VARCHAR(190) DEFAULT 'Annotation Chat'");
 run('sql','CREATE TABLE browser_shares_v2010(id BIGINT PRIMARY KEY,sender_user_id INT,public_id VARCHAR(36),source_title VARCHAR(190),source_url VARCHAR(2048),selected_text TEXT,user_note TEXT,deleted_at DATETIME NULL)');
 run('sql','CREATE TABLE browser_capture_deliveries_r4(id BIGINT PRIMARY KEY,owner_user_id INT,browser_share_id BIGINT,conversation_id BIGINT,chat_message_id BIGINT,created_at DATETIME)');
 run('sql',"INSERT INTO browser_shares_v2010 VALUES(1,1,'native-note','Historical selected source','https://example.test/source','A bounded historical quote.','Remember this for my workshop.',NULL)");
 run('sql',"INSERT INTO browser_capture_deliveries_r4 VALUES(1,1,1,992,1,CURRENT_TIMESTAMP)");
 run('sql',"CREATE TABLE chat_messages(id BIGINT PRIMARY KEY,user_id INT,conversation_id BIGINT,role VARCHAR(30),context_json TEXT)");
 run('sql',`INSERT INTO chat_messages VALUES(1,1,992,'user','{"browser_capture":{"id":"native-note"}}')`);
 const baseline=run('snapshot');const probe=net.createServer();await new Promise(r=>probe.listen(0,'127.0.0.1',r));const port=probe.address().port;await new Promise(r=>probe.close(r));
 server=spawn(php,['-d','session.save_path='+path.join(root,'sessions'),'-d','display_errors=0','-S','127.0.0.1:'+port,'-t',root],{env,stdio:['ignore','ignore','pipe']});server.stderr.on('data',d=>logs+=d);const base='http://127.0.0.1:'+port;
 let ready=false;for(let n=0;n<80;n++){try{if((await fetch(base+'/ready.txt')).ok){ready=true;break;}}catch{}await new Promise(r=>setTimeout(r,50));}assert.ok(ready,logs);
 const call=async({user=1,binding=sessions[user]?.attention,agent=991,chat=992,method='GET',cursor='',collection='',status=200}={})=>{
  const query=new URLSearchParams({view:'annotation',agent_id:String(agent),conversation_id:String(chat),...(cursor?{cursor}:{}),...(collection?{collection}:{})});const response=await fetch(base+'/api/agent-activity-hub-v1.php?'+query,{method,headers:{...(user?{Cookie:sessions[user].cookie}:{}),...(binding?{'X-VP3-Working-Attention':binding}:{})}});const text=await response.text();assert.equal(response.status,status,text+'\n'+logs.slice(-3000));assert.match(response.headers.get('cache-control'),/private.*no-store/);assert.equal(response.headers.get('referrer-policy'),'no-referrer');assert.doesNotMatch(text,/SQLSTATE|password_hash|subscription-metadata|private-config|Fatal error/i);const data=JSON.parse(text);assert.equal(data.ok,status===200);checks++;return data;
 };
 const good=await call();assert.equal(good.state.sections.length,1);assert.equal(good.state.sections[0].items[0].annotation.note,'Remember this for my workshop.');assert.equal(good.state.sections[0].items[0].annotation.historical,true);assert.equal(good.state.sections[0].items[0].id,'note:1');assert.equal(good.state.annotation_targets.research,true);
 const inventory=await call({collection:'inventory'});
 assert.deepEqual(inventory.state.sections,[]);
 assert.equal(inventory.state.annotation_inventory.sources.note.count,1);
 assert.equal(inventory.state.annotation_inventory.sources.browser.count,null);
 assert.equal(inventory.state.annotation_inventory.sources.email.count,null);
 assert.doesNotMatch(JSON.stringify(inventory),/native-note|Historical selected source|workshop|example.test/);
 await call({collection:'inventory',user:2,status:403});
 await call({collection:'inventory',cursor:'bad',status:422});
 await call({collection:'inventory',method:'POST',status:405});
 await call({binding:'',status:403});await call({binding:sessions[2].attention,status:403});await call({user:2,status:403});await call({agent:0,status:403});assert.deepEqual((await call({chat:0})).state.sections[0].items,[],'A new unsaved Chat has an empty history without borrowing another Chat');await call({cursor:'bad-cursor',status:422});await call({method:'POST',status:405});await call({user:null,status:401});
 assert.deepEqual(run('snapshot'),baseline,'Every request leaves the entire native database unchanged');
 run('sql','UPDATE browser_shares_v2010 SET deleted_at=CURRENT_TIMESTAMP WHERE id=1');const deleted=run('snapshot');assert.deepEqual((await call()).state.sections[0].items,[],'A deleted manual annotation disappears from the actual protected endpoint');assert.equal((await call({collection:'inventory'})).state.annotation_inventory.sources.note.count,0);assert.deepEqual(run('snapshot'),deleted);
 run('sql','UPDATE user_agents SET is_active=0 WHERE id=991');const revoked=run('snapshot');await call({status:403});assert.deepEqual(run('snapshot'),revoked);
 assert.doesNotMatch(logs,/Fatal error|SQLSTATE|command denied|attempt to write a readonly database|read.only transaction|Notification create failed/i,'Annotation bootstrap must not attempt background maintenance or writes');
 console.log('ANNOTATION_HTTP=PASS ('+checks+' real requests; SELECT-only full production bootstrap and zero database changes)');
}finally{if(server&&server.exitCode===null){server.kill('SIGTERM');await new Promise(r=>server.once('exit',r));}try{run('cleanup');}finally{await fs.rm(root,{recursive:true,force:true});}}
