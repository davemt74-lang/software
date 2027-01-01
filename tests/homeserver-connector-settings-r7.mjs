import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {createRequire} from 'node:module';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const read=p=>readFile(new URL('../'+p,import.meta.url),'utf8');
const source=await read('settings-homeserver.php');
const html=source.slice(source.indexOf('<section class="hs-settings"'),source.indexOf('</main>'))
  .replace(/<script[^]*?<\/script>/gi,'')
  .replace(/<\?=\s*e\(url\((['"])(.*?)\1\)\)\s*\?>/g,(_,quote,url)=>url)
  .replace(/<\?= e\(csrf_token\(\)\) \?>/g,'local-check').replace(/<\?[^]*?\?>/g,'');
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
try{
  const page=await browser.newPage({viewport:{width:375,height:812}});
  page.setDefaultTimeout(4500);
  const errors=[],changes=[],headers=[];
  page.on('pageerror',e=>errors.push(String(e)));
  page.on('dialog',dialog=>dialog.accept());
  const state={connection_state:'connected',paired:true,connected:true,transport:'vp3_https',device_id:'desk',
    scheduling_connector:{supported:false,blocker:'unsupported_transport'},
    commerce_agent_connector:{supported:false,blocker:'unsupported_transport'}};
  await page.route('**/*',route=>{
    const req=route.request(),url=new URL(req.url());
    if(url.origin!=='https://account.invalid')return route.abort();
    if(url.pathname==='/')return route.fulfill({contentType:'text/html',body:'<!doctype html><body>'+html+'</body>'});
    if(req.method()==='GET'&&url.pathname==='/api/homeserver-connection-v1200.php'){
      return route.fulfill({json:{ok:true,status:{...state,last_seen_at:new Date().toISOString()}}});
    }
    const params=new URLSearchParams(req.postData());
    const action=params.get('action');
    changes.push([req.method(),url.pathname,action]);
    headers.push(params.get('csrf_token'));
    if(action==='provision_scheduling'){
      state.scheduling_connector={supported:true,blocker:'',configured:true,provisioned:true};
      return route.abort('connectionreset');
    }
    if(action==='revoke_scheduling'||action==='revoke_commerce_agent'){
      const connector=state[action.slice(7)+'_connector']={supported:true,blocker:'revoked',configured:false,provisioned:false};
      return route.fulfill({json:{ok:true,connector}});
    }
    return route.abort();
  });
  await page.goto('https://account.invalid/');
  await page.addStyleTag({content:await read('homeserver-settings-v1200.css')});
  for(const file of ['homeserver-status-r7.js','homeserver-settings-v1210.js']){
    await page.addScriptTag({content:await read(file)});
  }
  const card=page.locator('#hsConnectorAccess');
  await card.waitFor();
  assert.match(await card.innerText(),/custom WebSocket relay/);
  assert.equal(await card.locator('button').count(),0);
  state.transport='custom_websocket';
  state.scheduling_connector={supported:true,blocker:'connector_setup_required'};
  state.commerce_agent_connector={supported:false,blocker:'connector_upgrade_required'};
  await page.locator('#hsRefresh').click();
  const schedule=card.locator('[data-connector=scheduling]');
  const commerce=card.locator('[data-connector=commerce_agent]');
  await commerce.getByText(/database upgrade/).waitFor();
  assert.equal(await commerce.locator('button').count(),0);
  await schedule.getByRole('button',{name:'Enable Scheduling'}).click();
  await schedule.getByText('Access enabled.').waitFor();
  assert.match(await card.innerText(),/Could not confirm/);
  assert.equal(changes.length,1,JSON.stringify(changes));
  await schedule.getByRole('button',{name:'Revoke access'}).click();
  await schedule.getByText('Access revoked.').waitFor();
  state.commerce_agent_connector={supported:true,blocker:'revocation_unconfirmed'};
  state.connected=false;
  state.connection_state='connection_error';
  await page.locator('#hsRefresh').click();
  await commerce.getByRole('button',{name:'Confirm revocation'}).click();
  await commerce.getByText('Access revoked.').waitFor();
  assert.equal(await card.locator('button').count(),0);
  assert.deepEqual(errors,[]);
  assert.deepEqual(changes,['provision_scheduling','revoke_scheduling','revoke_commerce_agent']
    .map(action=>['POST','/api/homeserver-status.php',action]));
  assert.deepEqual(headers,Array(3).fill('local-check'));
  console.log('PASS Settings at 375px, HTTPS explanation, upgrade blocker, lost response, offline revocation and no changes to pairing');
}finally{await browser.close();}
