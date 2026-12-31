// End-to-end clock test with the existing synthetic owner. The observer
// never drives a job. Only the test timer invokes the offline worker.
// Run with --minutes=45 for acceptance, or --minutes=8 for smoke checks.
// Add --refresh-watch for the offline watch refresh control.
import {spawn} from 'node:child_process';
import {createInterface} from 'node:readline';
import {strict as assert} from 'node:assert';
import {chromium} from 'playwright';
import {readFile} from 'node:fs/promises';
const minutes=Number(process.argv.find(a=>a.startsWith('--minutes='))?.split('=')[1]||45);
assert.ok([8,45].includes(minutes));
const code=await readFile('tests/chat-ddd-live-browser-v1.mjs','utf8');
const shell=code.slice(code.indexOf("const html = '")+13,code.indexOf('const useWebkit'));
const source=await readFile('includes/agent-specialist-catalog-v1.php','utf8');
const labels=Object.fromEntries(Array.from(source.split('$rows = [')[1].split('];')[0].matchAll(/'([\w-]+)'=>\['([^']+)'/g),m=>[m[1],m[2]]));
assert.equal(Object.keys(labels).length,28);
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
let worker;
try{
  const page=await browser.newPage();
  const origin='https://ddd.test';
  // Use the same isolated Chat shell and DDD module as the native-loop
  // browser suite, without keeping a live dashboard open during the sample.
  const html=shell.trim().slice(1,-2).split(/'\s*\+\s*\n\s*'/).join('')
    .replace("'+JSON.stringify(labels)+'",JSON.stringify(labels));
  const scripts=new Set(['chat.css','chat-cognitive-presentation-v510.js','chat-connection-diagnostics-v1.js','chat-cognitive-presentation-v510.css']);
  await page.route('**/*',async route=>{
    const url=new URL(route.request().url()),name=url.pathname.slice(1);
    if(url.origin!==origin)return route.abort();
    if(name==='')return route.fulfill({contentType:'text/html',body:html});
    if(scripts.has(name))return route.fulfill({contentType:name.endsWith('.css')?'text/css':'text/javascript',body:await readFile(name)});
    return route.fulfill({status:404});
  });
  await page.goto(origin);
  const visible=()=>page.evaluate(()=>document.visibilityState==='visible'&&document.hasFocus()&&
    !!document.querySelector('#chatInput')&&window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady());
  assert.ok(await visible(),'Chat must be visible before starting');
  worker=spawn(process.env.VP3_PHP_BINARY||'php',['-d','display_errors=stderr','tests/agent-loop-v1.php','--matched='+minutes,
    ...(process.argv.includes('--refresh-watch')?['--refresh-watch']:[])],{stdio:['pipe','pipe','inherit']});
  const ended=new Promise(resolve=>worker.once('close',resolve));
  let previous;
  for await(const line of createInterface({input:worker.stdout,crlfDelay:Infinity})){
    if(line==='VISIBLE?'){
      assert.ok(browser.isConnected()&&await visible(),'Chat visibility lost');
      worker.stdin.write('visible\n');
    }else if(line==='CLOSE'){
      await browser.close();
      assert.ok(page.isClosed()&&!browser.isConnected());
      console.log(new Date().toISOString(),'Browser process exited');
      worker.stdin.write('closed\n');
    }else if(line.startsWith('SAMPLE=')){
      const sample=JSON.parse(line.slice(7));
      assert.equal(sample.mode,previous?'closed':'open');
      assert.equal(sample.end-sample.start,minutes*60);
      if(previous)assert.ok(sample.start-previous.end>=90,'Wait for quiet before the closed sample');
      assert.equal(browser.isConnected(),!previous);
      assert.equal(Object.keys(sample.roles).length,29);
      for(const [id,row] of Object.entries(sample.roles)){
        assert.ok(row.cycles>(previous?.roles[id].cycles||0),id);
        if(id!=='ob1')assert.ok(row.inspections>(previous?.roles[id].inspections||0),id);
      }
      console.log(line);
      previous=sample;
    }else if(line.startsWith('WINDOW '))console.log(line);
  }
  assert.equal(await ended,0);
  assert.equal(previous?.mode,'closed');
  console.log('MATCHED_CLOCK=PASS',minutes,'minutes per state');
}finally{worker?.kill();await browser.close();}
