import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';
import {chromium} from 'playwright';

// Replay the actual committed PHP Chat rows and controls responses through both Chat readers.
const source=readFileSync('tests/chat-history-slow-browser-v1.mjs','utf8');
const shell=source.split('const html='+String.fromCharCode(96))[1].split(String.fromCharCode(96)+';')[0];
const html=shell.replace('agentId:0,initialConversationId:35','agentId:7,mainFeedConversationId:11,initialConversationId:11')
  .replace('</body>',"<script>window.STONEFELLOW_NOTIFICATION_DRAWER={discoveryEndpoint:'/api/agent-discovery-v1.php'};</script>"+
    '<link rel="stylesheet" href="/agent-discovery-v1.css"><script src="/agent-discovery-v1.js"></script></body>');
const output=execFileSync('php',['tests/agent-discovery-v1.php','--emit-learning-chat'],{encoding:'utf8'});
const fixtures=JSON.parse(output.match(/^LEARNING_CHAT=(.+)$/m)[1]);
const origin='https://learning-private.test';
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
try{
  for(const [width,index,live] of [[390,0,true],[1280,0,false],[320,1,false],[1280,1,true]]){
    const {post,before,after}=fixtures[index];
    const page=await browser.newPage({viewport:{width,height:820}});
    const errors=[],writes=[];
    page.on('pageerror',e=>errors.push(e.message));page.setDefaultTimeout(14000);
    let available=!live,answered=false,reads=0,loads=0,appends=0;
    const existing={id:1,role:'assistant',message:'Existing post'};
    await page.route(origin+'/**',async route=>{
      const request=route.request(),url=new URL(request.url());
      if(url.pathname==='/chat.php')return route.fulfill({contentType:'text/html',body:html});
      if(/\.(js|css)$/.test(url.pathname)){
        return route.fulfill({contentType:url.pathname.endsWith('.js')?'text/javascript':'text/css',body:readFileSync('.'+url.pathname)});
      }
      const input=request.postData()?request.postDataJSON():Object.fromEntries(url.searchParams);
      if(url.pathname==='/api/agent-discovery-v1.php'){
        reads++;
        assert.equal(input.cid,11);assert.equal(input.agent,7);
        if(input.action!=='read'){
          writes.push(input);answered=true;
          assert.equal(input.action,'answer');assert.equal(input.revision,before.revision);assert.equal(input.scope,before.scope);
          assert.equal(input.id,before.trial.id);assert.equal(input.choice,1);
          assert.deepEqual(input.values,index?[8,120,2]:[8,120]);
          assert.equal(input.answer,'more');assert.ok(!('result' in input));
        }
        return route.fulfill({json:{ok:true,state:answered?after:available?before:{...before,trial:null}}});
      }
      assert.ok(!['new','send'].includes(input.action));
      const messages=[];
      if(input.action==='load'){loads++;messages.push(existing);if(available)messages.push(post);}
      if(input.action==='messages_after'&&available&&Number(input.after_id)<Number(post.id)){messages.push(post);appends++;}
      return route.fulfill({json:{ok:true,conversation_id:11,conversations:[],updates:[],messages,latest_message_id:available?Number(post.id):1}});
    });
    try{
      await page.goto(origin+'/chat.php');
      await page.getByText('Existing post',{exact:true}).waitFor();
      await page.locator('.vp3-d-bar').waitFor();
      if(live){
        assert.equal(await page.locator('.vp3-d-inline').count(),0);
        available=true;
      }
      const host=page.locator('[data-chat-message-id="'+post.id+'"] .vp3-d-inline');
      await host.getByText(before.trial.activity.title,{exact:true}).waitFor({timeout:35000});
      assert.equal(await page.locator('.vp3-d-inline').count(),1);
      assert.equal(await page.locator('dialog[open]').count(),0);
      assert.equal(loads,1);if(live)assert.equal(appends,1);
      const panel=page.locator('dialog.vp3-discovery');
      const box=index?panel:host;
      if(index){
        assert.equal(await host.getByRole('slider').count(),0);
        await host.getByRole('button',{name:'Open activity'}).click();
        await panel.waitFor();
      }
      await box.getByText(index?/Seconds\s+16$/:/Seconds\s+8$/).waitFor();
      await box.getByRole('slider',{name:'Bars'}).press('End');
      await box.getByRole('button',{name:'Run calculation'}).click();
      await box.getByText(index?/Seconds\s+32$/:/Seconds\s+16$/).waitFor();
      if(index){
        await page.keyboard.press('Escape');await panel.waitFor({state:'hidden'});
        await host.getByRole('button',{name:'Open activity'}).click();
        await box.getByText(/Seconds\s+32$/).waitFor();
      }
      await box.getByRole('button',{name:'Fast',exact:true}).click();
      await box.getByText('Shorten each beat.').waitFor();
      assert.equal(writes.length,0);
      for(const element of [host,box])assert.ok(await element.evaluate(n=>n.scrollWidth<=n.clientWidth+1),'Unexpected horizontal overflow at '+width);
      await box.getByRole('button',{name:'More like this'}).click();
      await panel.waitFor({state:'hidden'});
      const link=host.getByRole('link',{name:'View in Knowledge'});
      await link.waitFor();
      assert.equal(await link.getAttribute('href'),origin+after.responses[0].knowledge_url);
      assert.equal(writes.length,1);
      await page.reload();
      await host.getByRole('link',{name:'View in Knowledge'}).waitFor();
      assert.equal(await host.getByRole('slider').count(),0);
      await page.evaluate(()=>{window.VP3ParticipantContinuity={selectedContext:()=>({id:42})};window.dispatchEvent(new Event('vp3:participant-selection-changed'));});
      assert.equal(await page.locator('.vp3-d-inline').count(),0);
      assert.equal(writes.length,1);assert.deepEqual(errors,[]);
      console.log('PASS',width,live?'live':'history',index?'modal':'inline','private choice, saved result, reload, participant switch');
    }catch(error){
      console.error({width,index,live,loads,appends,reads,errors,ui:(await page.locator('body').innerText()).slice(0,700)});
      throw error;
    }finally{await page.close();}
  }
}finally{await browser.close();}
