// Local TLS terminator and isolated SQLite data. Both browser tables are mandatory.
// For each width compare enrollment, reuse and actual session loss on the same profile.
import {strict as assert} from 'node:assert';
import {execFileSync,spawn} from 'node:child_process';
import http from 'node:http';
import https from 'node:https';
import {join,extname} from 'node:path';
import {tmpdir} from 'node:os';
import {randomBytes} from 'node:crypto';
import {setTimeout as sleep} from 'node:timers/promises';
import {readFileSync,writeFileSync,mkdtempSync,rmSync,existsSync} from 'node:fs';
import {chromium} from 'playwright';
import {prepareMainFeedSite} from './fixtures/main-feed-site-v1.mjs';
import {localPort} from './fixtures/phone-site-v1.mjs';

const root=mkdtempSync(join(tmpdir(),'vp3-tls-')),site=join(root,'site'),sessions=join(root,'sessions');
const php=process.env.VP3_PHP_BINARY||'php',runs=Number(process.env.VP3_STARTS||1);
assert.ok(Number.isSafeInteger(runs)&&runs>0&&runs<=100);
let server,front,browser;
const rows=[];
try{
  const user=prepareMainFeedSite(process.cwd(),site,sessions,php,root);
  execFileSync('python3',['-c',String.raw`import re,sqlite3,sys
from pathlib import Path
db=sqlite3.connect(sys.argv[1])
for key in ('web-logins-v1','usage-intervals-v1'):
    db.executescript(re.sub(r'\) ENGINE=.*?;',');',re.sub(r'^\s*KEY [^\n]+$','',Path('sql/'+key+'.sql').read_text(),flags=re.M)))
db.commit()`,join(root,'data.sqlite')]);
  const seed=readFileSync(join(sessions,'sess_'+user.session));
  const port=await localPort(),secure=await localPort(),origin='https://127.0.0.1:'+secure;
  const config=join(site,'config.php');
  writeFileSync(config,readFileSync(config,'utf8').replace("'base_path'=>'']", "'base_path'=>'','base_url'=>'"+origin+"']"));
  execFileSync('openssl',['req','-x509','-nodes','-newkey','ec','-pkeyopt','ec_paramgen_curve:prime256v1',
    '-keyout',root+'/key','-out',root+'/cert','-days','1','-subj','/CN=127.0.0.1'],{stdio:'ignore'});
  // Isolated loopback listener only. The application never reads client headers as server timestamps.
  writeFileSync(root+'/proxy.php',"<?php $_SERVER['HTTPS']='on'; $_SERVER['VP3_SERVER_ACCEPTED_AT']=$_SERVER['HTTP_X_FIXTURE_AT']??0;");
  server=spawn(php,['-d','auto_prepend_file='+root+'/proxy.php','-d','session.save_path='+sessions,
    '-d','opcache.enable_cli=1','-d','opcache.file_update_protection=0','-d','opcache.memory_consumption=256',
    '-d','opcache.optimization_level=0','-S','127.0.0.1:'+port,'-t',site],{stdio:'ignore'});
  for(let i=0;i<100;i++){
    if(await fetch('http://127.0.0.1:'+port+'/health.txt').then(r=>r.ok,()=>false))break;
    await sleep(30);
  }
  const types={'.js':'text/javascript','.css':'text/css','.png':'image/png','.webp':'image/webp','.svg':'image/svg+xml','.woff2':'font/woff2'};
  front=https.createServer({key:readFileSync(root+'/key'),cert:readFileSync(root+'/cert')},(req,res)=>{
    const name=new URL(req.url,origin).pathname,kind=types[extname(name)];
    if(!process.env.VP3_SHARED_LISTENER&&kind&&/^\/[\w/.-]+$/.test(name)&&!name.includes('..')&&existsSync(site+name)){
      res.writeHead(200,{'Content-Type':kind,'Cache-Control':'private, max-age=600'});res.end(readFileSync(site+name));return;
    }
    const upstream=http.request({host:'127.0.0.1',port,path:req.url,method:req.method,
      headers:{...req.headers,'x-fixture-at':String(Date.now()/1000),connection:'close'}},r=>{
      res.writeHead(r.statusCode,{...r.headers,connection:'keep-alive'});r.pipe(res);
    });
    upstream.on('error',()=>{if(!res.headersSent)res.writeHead(502);res.end();});
    req.pipe(upstream);
  });
  await new Promise(done=>front.listen(secure,'127.0.0.1',done));
  browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  for(let trial=1;trial<=runs;trial++)for(const width of (trial%2?[390,1280]:[1280,390])){
    const ctx=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width,height:844},isMobile:width===390,hasTouch:width===390});
    const id=randomBytes(16).toString('hex');
    writeFileSync(join(sessions,'sess_'+id),seed);
    await ctx.addCookies([{url:origin,name:'PHPSESSID',value:id,httpOnly:true,secure:true,sameSite:'Lax'}]);
    let page=await ctx.newPage();
    await ctx.addInitScript(()=>{
      window.__returnScriptSeen=false;
      const on=window.addEventListener;
      window.addEventListener=function(name,...args){
        if(name==='vp3:browser-check')window.__returnScriptSeen=true;
        return on.call(this,name,...args);
      };
    });
    for(const mode of ['enroll','existing','restore']){
      const row={trial,width,mode,listener:process.env.VP3_SHARED_LISTENER?'shared':'separate'};
      try{
        if(mode==='restore'){
          // Close the previous document before expiring PHP. A same-URL
          // fragment change must not count as a restored navigation.
          await page.close();
          await ctx.clearCookies({name:'PHPSESSID'});
          page=await ctx.newPage();
        }
        const nav={waitUntil:'commit',timeout:20000};
        const response=mode==='existing'?await page.reload(nav):await page.goto(origin+'/chat.php',nav);
        assert.ok(response,'No document response received');
        assert.equal(response.status(),200);
        await page.waitForFunction(()=>{
          const chat=window.STONEFELLOW_CHAT_CONTINUITY_V87,box=document.querySelector('#chatInput');
          if(chat?.conversationId?.()===8&&chat.isReady()&&!chat.isRestoring()&&box?.offsetWidth&&!box.readOnly&&!box.disabled&&
            document.querySelector('[data-chat-message-id="103"]')?.innerText.includes('Connected message')){
            window.readyMs=Math.round(performance.now());return true;
          }
        },null,{timeout:15000});
        await page.waitForLoadState('load',{timeout:15000});
        Object.assign(row,await page.evaluate(()=>{
          const nav=performance.getEntriesByType('navigation')[0];
          const timing=Object.fromEntries(nav.serverTiming.filter(t=>t.name!=='vp3_trace').map(t=>[t.name,t.duration]));
          return {ready:window.readyMs,load:Math.round(nav.loadEventEnd),firstByte:Math.round(nav.responseStart),
            usage:!!window.__vp3UsageV1,recovery:window.__returnScriptSeen,timing};
        }));
        assert.ok(row.usage&&row.recovery&&row.load>0,'Both browser scripts must run');
        assert.ok((await ctx.cookies()).some(c=>c.name==='__Host-vp3-browser-v1'&&c.secure));
        if(mode==='restore')assert.ok('vp3_restore' in row.timing,'missing restore span');
        await page.waitForFunction(()=>[...document.querySelectorAll('link[data-chat-later]')].some(link=>link.sheet&&link.href.includes('chat-settings-v237.css')),null,{timeout:9000});
        row.ok=row.ready<3000&&row.load<5000;
      }catch(e){row.error=String(e.message).slice(0,110);row.ok=false;}
      rows.push(row);console.log(JSON.stringify(row));
    }
    await ctx.close();
  }
  for(const width of [390,1280])for(const mode of ['enroll','existing','restore']){
    const group=rows.filter(x=>x.width===width&&x.mode===mode);
    const percentile=(key,p)=>group.map(x=>x[key]||Infinity).sort((a,b)=>a-b)[Math.ceil(p*group.length)-1];
    const p95=percentile('ready',.95),load=percentile('load',.95);
    console.log(width,mode,group.length,'misses',group.filter(x=>!x.ok).length,'ready median/p95/max',
      percentile('ready',.5),p95,percentile('ready',1),'load median/p95/max',percentile('load',.5),load,percentile('load',1));
    if(group.some(x=>x.error)||p95>=3000||load>=5000)process.exitCode=1;
  }
}finally{
  await browser?.close();front?.closeAllConnections();front?.close();server?.kill();rmSync(root,{recursive:true,force:true});
}
