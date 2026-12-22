import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {execFileSync} from 'node:child_process';
import {createServer} from 'node:http';
import {chromium} from 'playwright';

// Same production pager and browser shell for both builds. Simulate only the
// 211 ms spent validating an offscreen briefing in the reported incident.
const shell=readFileSync('tests/chat-history-slow-browser-v1.mjs','utf8').match(/const html=`([\s\S]*?)`;/)[1]
  .replace('initialConversationId:35','mainFeedConversationId:35,initialConversationId:35');
const previous=process.env.VP3_CHAT_BASELINE;
const files=new Map([...shell.matchAll(/(?:src|href)="\/(.+?\.(?:css|js))"/g)].map(([,name])=>['/'+name,readFileSync(name)]));
const oldClient=previous?readFileSync(previous):null;
const history=String.raw`
require "includes/agent-chat-history-page-v1.php";
$db=new PDO('sqlite::memory:');
$db->exec("CREATE TABLE chat_messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,role TEXT,message TEXT,context_json TEXT,created_at TEXT)");
$q=$db->prepare("INSERT INTO chat_messages VALUES(?,35,'assistant',?,?,CURRENT_TIMESTAMP)");
for($id=1;$id<=15;$id++){
    $context=$id===7?['source'=>'agent_initiative_morning_brief']:($id===15?['source'=>'operator_callback_reminder',
        'operator_brief'=>['count'=>1,'items'=>[['caller'=>'Maria','line'=>'Office','attempts'=>2,'message_id'=>12,'through'=>15,'number_id'=>1]]]]:[]);
    $q->execute([$id,'Saved message '.$id,json_encode($context)]);
}
$input=json_decode($argv[1],true);
if($input['action']==='history_findings'){
    if(($input['conversation_id']??null)!==35||($input['agent_context']['user_agent_id']??null)!==0
        ||empty($input['briefs'])||$input['message_ids']!==[7])throw new RuntimeException('Unexpected brief scope');
    $row=$db->query('SELECT * FROM chat_messages WHERE conversation_id=35 AND id=7')->fetch(PDO::FETCH_ASSOC);
    echo json_encode(['ok'=>true,'agent_id'=>0,'messages'=>[$row],'conversation_id'=>35]);
    exit;
}
$w=vp3_chat_history_window_v1($db,35,$input);
echo json_encode(['ok'=>true,'messages'=>$w['rows'],'history_page'=>$w['page'],'conversation_id'=>35]);`;
let variant='after';
const server=createServer(async(req,res)=>{
  const url=new URL(req.url,'http://localhost');
  const send=(type,data,cache='no-store')=>{res.writeHead(200,{'Content-Type':type,'Cache-Control':cache});res.end(data);};
  if(url.pathname==='/chat.php')return send('text/html; charset=utf-8',shell);
  if(files.has(url.pathname))return send(url.pathname.endsWith('js')?'application/javascript':'text/css',
    variant==='before'&&url.pathname==='/chat.js'?oldClient:files.get(url.pathname),'public,max-age=600');
  let raw='';for await(const chunk of req)raw+=chunk;
  if(raw.startsWith('{')&&['load','history_findings'].includes(JSON.parse(raw).action)){
    const out=execFileSync('php',['-r',history,raw],{encoding:'utf8'});
    if(JSON.parse(out).messages.some(m=>m.id===7))await new Promise(resolve=>setTimeout(resolve,211));
    return send('application/json',out);
  }
  send('application/json',JSON.stringify({ok:true,messages:[],conversations:[],updates:[]}));
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const data={};
try {
  for(const width of [1280,390]){
    for(let trial=0;trial<5;trial++){
      for(const build of (previous?(trial%2?['after','before']:['before','after']):['after'])){
        variant=build;
        const context=await browser.newContext({viewport:{width,height:844},timezoneId:'America/Phoenix'});
        const page=await context.newPage();
        page.setDefaultTimeout(6500);
        await page.addInitScript(()=>{
          window.timings={};
          document.addEventListener('DOMContentLoaded',()=>window.timings.dom=Math.round(performance.now()),{once:true});
          const read=()=>{
            const t=window.timings,now=Math.round(performance.now());
            const row=document.querySelector('[data-chat-message-id="15"]');
            const composer=document.querySelector('#chatInput');
            const action=row?.querySelector('.brief-callback-actions button');
            const ready=window.STONEFELLOW_CHAT_CONTINUITY_V87?.conversationId?.()===35
              &&!window.STONEFELLOW_CHAT_CONTINUITY_V87?.isRestoring?.();
            const visible=el=>{const r=el?.getBoundingClientRect();return r&&r.height>0&&r.bottom>0&&r.top<innerHeight;};
            if(visible(row))t.visible??=now;
            if(ready&&visible(composer)&&!composer.disabled&&!composer.readOnly)t.composer??=now;
            if(ready&&visible(action)&&!action.disabled)t.action??=now;
            if(!t.visible||!t.composer||!t.action)requestAnimationFrame(read);
          };
          requestAnimationFrame(read);
        });
        for(const cache of ['cold','warm']){
          await page.goto('http://127.0.0.1:'+server.address().port+'/chat.php',{waitUntil:'domcontentloaded'});
          try{
            await page.waitForFunction(()=>window.timings.action&&window.timings.composer&&window.timings.visible);
            await page.waitForFunction(()=>document.querySelectorAll('[data-chat-message-id]').length===15);
          }catch(e){console.log(await page.evaluate(()=>[window.timings,document.body.innerText.slice(-360)]));throw e;}
          const stats=await page.evaluate(()=>({...window.timings,requests:performance.getEntriesByType('resource').length,
            ids:[...document.querySelectorAll('[data-chat-message-id]')].map(x=>+x.dataset.chatMessageId)}));
          assert.deepEqual(stats.ids,Array.from({length:15},(_,i)=>i+1));
          if(cache==='cold')console.log('COLD '+width+' '+JSON.stringify(stats));
          const key=width+' '+cache;
          ((data[key]??={})[build]??=[]).push(stats);
        }
        await context.close();
      }
    }
  }
  const median=(runs,k)=>runs.map(x=>x[k]).sort((a,b)=>a-b)[2];
  for(const [key,values] of Object.entries(data)){
    const summary=Object.fromEntries(Object.entries(values).map(([build,runs])=>[build,
      Object.fromEntries(['visible','composer','action','dom','requests'].map(k=>[k,median(runs,k)]))]));
    console.log('MEDIAN '+key+' '+JSON.stringify(summary));
    if(previous)for(const k of ['visible','composer','action'])assert.ok(summary.after[k]<summary.before[k],key+' '+k);
  }
}finally{await browser.close();server.close();}
