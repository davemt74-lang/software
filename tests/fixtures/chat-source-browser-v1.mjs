import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {createHash} from 'node:crypto';

const root = new URL('../../',import.meta.url), origin = 'https://chat-sources.test';
const read = name => fs.readFile(new URL(name,root),'utf8');
export const sources = [
  {key:'email:one',kind:'email',title:'Vendor One quote <img src=x onerror="window.sourceInjected=true">',from:'one@example.test',date:'2026-12-01 09:30:00',
    text:'Vendor One quotes $2,400 and commits to delivery by December 12.',snippet:'Vendor One quotes $2,400…',ref:'email_one_reference_abcdefghijklmnop',coverage:'full',attachments:[]},
  {key:'email:two',kind:'email',title:'Vendor Two quote',from:'two@example.test',date:'2026-12-01 08:00:00',text:'Vendor Two quotes $2,100 with delivery in January.',
    snippet:'Vendor Two quotes $2,100…',ref:'email_two_reference_abcdefghijklmnop',coverage:'full',attachment_count:2,
    attachments:[{id:'quote',name:'Quote.pdf',coverage:'readable',review_id:'a'.repeat(32),included:false,saved_review:{coverage:'readable',summary:'The attached quote includes a two-year warranty.',facts:[{text:'Two-year warranty is included.',page:2}],questions:['Does the price include installation?']}},
      {id:'terms',name:'Terms.pdf',coverage:'unavailable',included:false}]},
  {key:'email:three',kind:'email',title:'Vendor Three long quote',from:'three@example.test',date:'2026-11-30 09:30:00',text:'Vendor Three quotes $2,900. '.repeat(450),
    snippet:'Vendor Three quotes $2,900…',ref:'email_three_reference_abcdefghijklmnop',coverage:'partial',coverage_detail:'The message exceeded the readable text budget; review the original for remaining terms.',attachments:[]},
  {key:'capture:one',kind:'capture',title:'Selected delivery commitment',from:'one@example.test',date:'2026-11-29 10:00:00',text:'We guarantee delivery before December 12.',
    note:'Compare this promise with the final quote. <script>window.sourceInjected=true</script>',snippet:'We guarantee delivery before December 12.',
    ref:'capture_one_reference_abcdefghijklmnop',coverage:'full',source_chat_id:42,source_chat_title:'Vendor quotes',attachments:[]},
  {key:'capture:two',kind:'capture',title:'Earlier procurement note',from:'',date:'2026-11-27 10:00:00',text:'The approved budget is $2,500.',
    note:'Keep delivery dates visible.',snippet:'The approved budget is $2,500.',ref:'capture_two_reference_abcdefghijklmnop',coverage:'full',source_chat_id:88,source_chat_title:'Procurement planning',attachments:[]},
  ...[
    {number:17,title:'Fix vendor import checks',state:'open'},
    {number:18,title:'Improve vendor comparison',state:'merged'},
    {number:19,title:'Retired vendor experiment',state:'closed'},
  ].map(pr => ({key:'github:' + pr.number,kind:'github_pr',title:pr.title,from:'fixture-author',
    text:'PR metadata snapshot. Checks failed. Code, diffs, comments and logs are not included.',snippet:pr.title,
    ref:'github_' + pr.number + '_reference_abcdefghijklmnop',coverage:'full',attachments:[],
    github:{repository_id:301,repository:'fixture/vendor-tools',number:pr.number,state:pr.state,head:'a'.repeat(40)}})),
];

const originalComposer = (await read('chat-legacy-v108.php')).match(/<form class="chat-composer" id="chatForm">[\s\S]*?<\/form>/)?.[0];
assert.ok(originalComposer,'Use the actual production Chat composer markup.');
const composer = originalComposer.replace('aria-label="Message Stonefellow"','aria-label="Chat draft"');
const html = `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body>
<div class="chat-app"><aside class="chat-sidebar"><button id="newChatButton">New chat</button><div id="chatHistory"></div></aside>
<main class="chat-main"><header class="chat-topbar"><strong>VP3 Agent Chat</strong></header>
<section class="chat-thread" id="chatThread" data-view="chat"><div id="chatWelcome" hidden></div></section>
<div class="chat-composer-shell" id="chatComposerShell">${composer}</div>
</main></div><div id="fixtureNotice" role="status"></div></body></html>`;

export async function sourceFixture(browser,{fullChat = false,viewport = {width:1180,height:900}} = {}) {
  const page = await browser.newPage({viewport}), errors = [], requests = [], messages = [], groups = new Map(), sent = new Map();
  const deferred = new Map(), overrides = new Map(), unanswered = new Set();let referenceVersion = 0, nextMessage = 100, failNext = false, loseNext = false, unconfirmedNext = false, truncateThread = false;
  page.setDefaultTimeout(8000);page.on('pageerror',error => errors.push(error.message));
  function clone(value) { return structuredClone(value); }
  const reference = source => source.ref + (referenceVersion ? '_renewed_' + referenceVersion : '');
  const sourceProjection = source => ({...clone(source),ref:reference(source)});
  function publicGroup(group) { return group.available ? clone(group) : {...clone(group),sources:[],count:0}; }
  const messageProjection = row => {
    const next = clone(row), context = JSON.parse(next.context_json || '{}');
    if (context.chat_sources_v1) {
      const source = groups.get(context.chat_sources_v1.id);
      context.chat_sources_v1 = source.available ? {...publicGroup(source),user_message_id:context.chat_sources_v1.user_message_id,assistant_message_id:context.chat_sources_v1.assistant_message_id,request_id:context.chat_sources_v1.request_id}
        : {id:source.id,available:false,owner_user_id:1,agent_id:7,conversation_id:source.conversation_id,count:0,sources:[]};
      if (!source.available && next.role === 'assistant') next.message = 'The sources for this report are no longer available.';
      next.context_json = JSON.stringify(context);
    }
    return next;
  };
  await page.route(origin + '/**',async route => {
    const request = route.request();if (request.method() !== 'POST') return route.fulfill({contentType:'text/html',body:html});
    const payload = request.postDataJSON(), path = new URL(request.url()).pathname;requests.push({path,...payload});
    const gate = deferred.get(payload.action);if (gate) { deferred.delete(payload.action);gate.entered(payload);await gate.wait; }
    const override = overrides.get(payload.action);if (override) { overrides.delete(payload.action);return route.fulfill(override); }
    const ok = data => route.fulfill({json:{ok:true,...data}});
    if (path === '/api/chat-sources-v1.php') {
      assert.equal(payload.owner_key,'1');assert.equal(payload.agent_id,7);assert.equal(payload.csrf_token,'fixture');
      assert.equal(request.headers()['x-vp3-working-attention'],'source-fixture-binding');
      const envelope = {owner_key:'1',agent_id:7,conversation_id:payload.conversation_id};
      const respond = data => ok({...envelope,...data});
      if (payload.action === 'github_repositories') {
        const repositories = [{id:301,full_name:'fixture/vendor-tools',installation_id:9},{id:302,full_name:'fixture/other-project',installation_id:9}]
          .filter(repository => repository.full_name.includes(payload.query || ''));
        return respond({available:true,reason:'ready',repositories,default_repository_id:null,github_revision:'a'.repeat(32),coverage:'ready',truncated:false});
      }
      if (payload.action === 'list') {
        const matches = sources.filter(source => (payload.kind === 'emails' ? source.kind === 'email' : payload.kind === 'github' ? source.kind === 'github_pr' && source.github.repository_id === payload.repository_id : source.kind === 'capture')
          && (payload.kind !== 'capture' || payload.scope === 'agent' || source.source_chat_id === payload.conversation_id)
          && (source.title + source.from + source.text + (source.note || '') + (source.github?.number || '')).toLowerCase().includes(String(payload.query || '').replace(/^#/,'').toLowerCase()));
        const offset = payload.cursor === 'page-two' ? 2 : 0;
        return respond({items:matches.slice(offset,offset+2).map(sourceProjection),next_cursor:matches.length > offset + 2 ? 'page-two' : null,coverage:'full'});
      }
      if (payload.action === 'thread') return respond({items:sources.slice(0,2).map(sourceProjection),count:truncateThread ? 11 : 2,total_count:truncateThread ? 11 : 2,truncated:truncateThread});
      if (payload.action === 'preview') {
        const source = sources.find(source => reference(source) === payload.ref);
        return source ? respond({source:sourceProjection(source)}) : route.fulfill({status:403,json:{ok:false,error:'The source selection expired. Select it again.'}});
      }
      if (payload.action === 'review') {
        assert.ok(Array.isArray(payload.selections) && payload.selections.length > 0 && payload.selections.length <= 10);
        if (payload.selections.some(item => !sources.some(source => reference(source) === item.ref)))
          return route.fulfill({status:403,json:{ok:false,error:'The source selection expired. Select it again.'}});
        const rows = payload.selections.map((item,index) => {
          assert.deepEqual(Object.keys(item).sort(),['ref','review_ids']);
          const source = sourceProjection(sources.find(source => reference(source) === item.ref));assert.ok(source);
          source.label = 'S' + (index+1);
          for (const attachment of source.attachments) attachment.included = (item.review_ids || []).includes(attachment.review_id);
          return source;
        });
        const revision = createHash('sha256').update(JSON.stringify(rows.map(({ref,view_url,...source}) => source))).digest('hex');
        const id = createHash('sha256').update('1:7:' + payload.conversation_id + ':' + revision).digest('hex').slice(0,32);
        for (const source of rows) source.view_url = '/chat.php?agent=7&conversation_id=' + payload.conversation_id + '&source_group=' + id + '&source=' + source.label;
        const group = {id,revision,owner_user_id:1,agent_id:7,
          conversation_id:payload.conversation_id,available:true,count:rows.length,sources:rows,created_at:'2026-12-01 10:00:00',limits:{max_sources:10}};
        groups.set(id,group);return respond({group:publicGroup(group)});
      }
      if (payload.action === 'get') {
        const group = groups.get(payload.group_id);
        if (!group || group.conversation_id !== payload.conversation_id) return route.fulfill({status:404,json:{ok:false,error:'Source group unavailable.'}});
        for (const source of group.sources) source.ref = reference(sources.find(original => original.key === source.key));
        return respond({group:publicGroup(group)});
      }
      throw new Error('Unexpected source action ' + payload.action);
    }
    if (path === '/api/agent-missions-cloud-v1.php') return ok({route:'chat',missions:[],items:[],updates:[],schedules:[]});
    if (path === '/api/chat-browser-research-v1.php') return ok({contract:'vp3.chat-browser-research.v1',requests:[],runtimes:[],projects:[]});
    if (path !== '/api/chat.php') return ok({items:[],updates:[],conversations:[]});
    if (payload.action === 'load') return ok({conversation_id:payload.conversation_id,messages:payload.conversation_id === 42 ? messages.map(messageProjection) : []});
    if (payload.action === 'messages_after') return ok({conversation_id:payload.conversation_id,messages:payload.conversation_id === 42 ? messages.filter(row => row.id > Number(payload.after_id || 0)).map(messageProjection) : []});
    if (payload.action === 'task.route') return ok({route:'chat'});
    if (payload.action === 'new') return ok({conversation_id:99});
    if (payload.action !== 'send') return ok({conversations:[{id:42,title:'Vendor quotes'},{id:99,title:'Other Chat'}],items:[],updates:[]});
    if (failNext) { failNext = false;return route.fulfill({status:503,json:{ok:false,error:'Temporary model outage.'}}); }
    let result;
    if (payload.chat_sources_v1) {
      const selection = payload.chat_sources_v1;assert.deepEqual(Object.keys(selection).sort(),['group_id','request_id','revision']);assert.match(selection.request_id,/^[a-f0-9]{32}$/);
      const group = groups.get(selection.group_id);assert.ok(group);assert.equal(selection.revision,group.revision);assert.equal(payload.conversation_id,group.conversation_id);
      if (!group.available) return route.fulfill({status:409,json:{ok:false,error:'A source changed. Review the selection before sending.'}});
      if (unanswered.has(selection.request_id)) return route.fulfill({status:409,json:{ok:false,error:'This source request was already submitted. Its response is not confirmed; reload Chat to check the saved result.'}});
      result = sent.get(selection.request_id);
      if (!result) {
        const user_message_id = nextMessage++, assistant_message_id = nextMessage++;
        const context = {...publicGroup(group),user_message_id,assistant_message_id,request_id:selection.request_id};
        const answer = 'The reviewed sources show different prices and delivery commitments. ' + group.sources.map(source => '[' + source.label + ']').join(' ');
        if (unconfirmedNext) {
          unconfirmedNext = false;unanswered.add(selection.request_id);context.assistant_message_id = 0;
          messages.push({id:user_message_id,role:'user',message:payload.message,created_at:'2026-12-01 10:00:01',context_json:JSON.stringify({chat_sources_v1:context})});
          return route.fulfill({status:503,json:{ok:false,error:'The source analysis could not be confirmed. This request will not run again automatically.'}});
        }
        messages.push({id:user_message_id,role:'user',message:payload.message,created_at:'2026-12-01 10:00:01',context_json:JSON.stringify({chat_sources_v1:context})},
          {id:assistant_message_id,role:'assistant',message:answer,created_at:'2026-12-01 10:00:02',context_json:JSON.stringify({chat_sources_v1:context})});
        result = {conversation_id:group.conversation_id,agent_id:7,user_message_id,assistant_message_id,answer,chat_sources_v1:context,chat_sources_request_id:selection.request_id};sent.set(selection.request_id,result);
      }
    } else {
      const user_message_id = nextMessage++, assistant_message_id = nextMessage++;
      messages.push({id:user_message_id,role:'user',message:payload.message},{id:assistant_message_id,role:'assistant',message:'Ordinary Chat response.'});
      result = {conversation_id:payload.conversation_id || 42,agent_id:7,user_message_id,assistant_message_id,answer:'Ordinary Chat response.'};
    }
    if (loseNext) { loseNext = false;return route.fulfill({status:503,json:{ok:false,error:'Saved response acknowledgement was interrupted.'}}); }
    return ok(result);
  });
  async function boot(query = '') {
    await page.goto(origin + '/chat.php' + query);
    await page.evaluate(() => {
      window.STONEFELLOW_CHAT = {userId:1,agentId:7,csrf:'fixture',endpoint:'/api/chat.php',initialView:'chat',initialConversationId:42,workingAttentionBinding:'source-fixture-binding'};
      window.VP3_CHAT_SOURCES_V1 = {ownerKey:'1',agentId:7,csrf:'fixture',endpoint:'/api/chat-sources-v1.php',workingAttentionBinding:'source-fixture-binding'};
      window.VP3_AGENT_TEAMS_A3 = {endpoint:'/api/agent-missions-cloud-v1.php',csrf:'fixture',version:'A3',knowledgeUrl:'/knowledge.php'};
      window.VP3_CHAT_RESEARCH = {endpoint:'/api/chat-browser-research-v1.php',csrf:'fixture'};
      window.fixture = {ready:true,busy:false,cid:42,valid:true,participant:false,notices:[],commands:[],image:false};
      window.VP3ParticipantContinuity = {selectedContext:() => window.fixture.participant ? {id:2} : null};
      window.VP3ImageComposer = {hasSelection:() => window.fixture.image,requestContext:() => null};
    });
    for (const style of ['chat.css','chat-v97.css','chat-v100.css','chat-rail-controls-v132.css','agent-ui-v034.css','chat-tools.css'])
      await page.addStyleTag({content:await read(style)});
    if (fullChat) {
      for (const style of ['chat-agent-teams-a3.css','chat-browser-research-v1.css']) await page.addStyleTag({content:await read(style)});
      for (const script of ['chat.js','chat-tools.js','chat-agent-teams-a3.js','chat-browser-research-v1.js']) await page.addScriptTag({content:await read(script)});
    }
    else await page.evaluate(() => {
      const state = window.fixture;
      const runtime = {conversationId:() => state.cid,isReady:() => state.ready,isBusy:() => state.busy,isRestoring:() => !state.ready,
        hasInitiativeReply:() => false,hasGmailCaptureDraft:() => false,showTurnNotice:text => { state.notices.push(text);document.getElementById('fixtureNotice').textContent = text || ''; },
        mediaCommandContext:() => ({ownerKey:'1',agentId:7,conversationId:state.cid,isCurrent:() => state.valid && state.ready && !state.busy})};
      window.STONEFELLOW_CHAT_CONTINUITY = window.STONEFELLOW_CHAT_CONTINUITY_V87 = runtime;
      window.addEventListener('vp3:chat-command-open',event => state.commands.push(event.detail));
    });
    await page.addStyleTag({content:await read('chat-source-commands-v1.css')});
    await page.addScriptTag({content:await read('chat-source-commands-v1.js')});
    await page.waitForFunction(() => window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady());
  }
  await boot();
  return {page,errors,requests,messages,groups,sent,reload:boot,history:() => messages.map(messageProjection),
    async open(kind = 'emails',query = '') { assert.equal(await page.evaluate(({kind,query}) => VP3ChatSources.open(kind,STONEFELLOW_CHAT_CONTINUITY_V87.mediaCommandContext(),{query}),{kind,query}),true); },
    async select(key) { await page.locator('[data-source-key="' + key + '"]').check(); },
    async stage(keys = ['email:one']) { await this.open();for (const value of keys) await this.select(value);await page.getByRole('button',{name:'Add selected',exact:true}).click();await page.locator('[data-chat-sources]:not([hidden])').waitFor(); },
    response(action,value) { overrides.set(action,value); },failNext() { failNext = true; },loseResponse() { loseNext = true; },unconfirmResponse() { unconfirmedNext = true; },truncate(value = true) { truncateThread = value; },rotateRefs() { referenceVersion++; },
    defer(action) { let release,entered;const wait = new Promise(resolve => { release = resolve; }), began = new Promise(resolve => { entered = resolve; });
      deferred.set(action,{wait,entered});return {release,began}; },
  };
}
