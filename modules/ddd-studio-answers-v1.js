// Recorded, synthetic Studio 01 trial only. The protected broker runs on
// HomeServer. This viewer never decides which fields a real caller may see.
const lab=document.getElementById('lab');
const get=id=>document.getElementById(id);
const show=(id,value)=>{get(id).textContent=value};
const badge={answered:'Answered',refused:'Refused',withheld:'Withheld',clarify:'Clarification needed',unknown:'Unknown'};
const chats=['open','closed'],permissions=['allow','deny','revoke'];
const stepSize=4;
const number=n=>String(n).padStart(2,'0');
function records(){
 const block=get('fixture');
 try{
  const data=JSON.parse(block.textContent);
  const strings=items=>items.every(s=>typeof s==='string');
  const entry=row=>row&&Object.hasOwn(badge,row.status)&&
   strings([row.question,row.source,row.date,row.answer,row.limit,row.status]);
  // A mismatched case would teach the wrong boundary to the viewer.
  // Never fall back to an open or authorized record on a missing entry.
  function consistent(role,chat,permission){
   const row=role[chat][permission];
   const expected=permission!=='allow'?'refused':chat==='closed'?'withheld':'answered';
   return entry(row)&&row.status===expected;
  }
  const {cases,roles,pilot}=data;
  if(Array.isArray(cases)&&cases.length&&cases.every(entry)&&Array.isArray(roles)&&roles.length===29&&
   new Set(roles.map(r=>r.id)).size===29&&roles.every(role=>strings([role.id,role.label,role.field])&&
    chats.every(chat=>permissions.every(p=>consistent(role,chat,p))))&&
   [pilot.roles,pilot.reports].every(pair=>Array.isArray(pair)&&pair.length===2&&strings(pair))&&
   strings([pilot.receipt,pilot.answer])&&pilot.receipt.trim())return data;
 }catch{}finally{block?.remove()}
 return null;
}
const data=records();
let scene='questions',index=0,chat='open',access='deny',suspended=true;
const selected=(btn,on)=>btn.setAttribute('aria-pressed',String(on));
function action(button,fn){
 button.addEventListener('click',()=>{
  if(!suspended&&!document.hidden&&lab.contains(button))fn();
 });
}

// The orbital mark is decorative. It never encodes room geometry or role data.
const mark=`<svg class="mark" viewBox="-36 -36 72 72" aria-hidden="true">
 <circle r="31"/><circle r="23"/><ellipse rx="23" ry="9" transform="rotate(40)"/>
 <ellipse rx="23" ry="9" transform="rotate(-40)"/><ellipse rx="9" ry="23"/>
 <circle r="4" class="star"/><circle r="2" cx="-26" cy="17" class="star"/>
 <circle r="2" cx="13" cy="-28" class="star"/></svg>`;
const result=`<section id="result" class="panel response" aria-live="polite" aria-atomic="true">
 <div class="line"><span id="speaker"></span><span id="status" class="tag"></span></div>
 <h2 id="question"></h2><p class="lead" id="answer"></p>
 <div id="boundary"><h3>What this means</h3><p id="limit"></p></div>
 <dl><div><dt>Source</dt><dd id="source"></dd></div><div><dt>Date or revision</dt><dd id="date"></dd></div></dl>
</section>`;
function display(row,name){
 // The recording contains only the text approved for this exact outcome.
 // No field is inherited from another card or a previous role.
 const out=get('result');
 out.dataset.status=row.status;
 show('speaker',name);show('status',badge[row.status]);
 for(const key of ['question','answer','limit','source','date'])show(key,row[key]);
 get('boundary').hidden=!row.limit;
 for(const key of ['source','date'])get(key).parentElement.hidden=!row[key];
 out.querySelector('dl').hidden=!(row.source||row.date);
}
function choose(n){
 const list=get('cards'),total=data.cases.length;
 index=n;
 const start=Math.floor(n/stepSize)*stepSize;
 show('counter',number(n+1)+' / '+number(total));
 get('previous').disabled=n===0;get('next').disabled=n===total-1;
 if(Number(list.dataset.start)!==start){
  list.replaceChildren();
  list.dataset.start=String(start);
  data.cases.slice(start,start+stepSize).forEach((item,i)=>{
   const card=document.createElement('button'),num=document.createElement('span'),text=document.createElement('span');
   card.dataset.case=String(start+i);
   num.textContent=number(start+i+1);
   text.textContent=item.question;
   card.append(num,text);
   action(card,()=>choose(start+i));
   list.append(card);
  });
 }
 for(const card of list.children)selected(card,Number(card.dataset.case)===index);
 show('jump',data.cases[index].question);
 get('jump').setAttribute('aria-expanded','false');get('pick').hidden=true;
 display(data.cases[index],data.roles[0].label);
}
function questions(panel){
 panel.innerHTML=`<div class="columns"><div class="panel input">
  <div class="line"><h2>Room questions</h2><span id="counter"></span></div>
  <button id="jump" aria-controls="pick" aria-expanded="false"></button>
  <div id="pick" hidden></div>
  <div id="cards"></div>
  <div class="moves"><button id="previous">← Previous</button><button id="next">Next →</button></div>
 </div>${result}</div>`;
 const jump=get('jump');
 action(jump,()=>{
  const pick=get('pick');
  pick.hidden=!pick.hidden;
  jump.setAttribute('aria-expanded',String(!pick.hidden));
 });
 data.cases.forEach((item,i)=>{
  const card=document.createElement('button');
  card.textContent=number(i+1)+' · '+item.question;
  action(card,()=>{choose(i);jump.focus()});
  get('pick').append(card);
 });
 panel.onkeydown=event=>{
  if(event.key==='Escape'&&lab.contains(jump)&&!get('pick').hidden){
   get('pick').hidden=true;jump.setAttribute('aria-expanded','false');jump.focus();
  }
 };
 action(get('previous'),()=>{if(index>0)choose(index-1)});
 action(get('next'),()=>{if(index+1<data.cases.length)choose(index+1)});
 choose(0);
}
function roleTest(panel){
 panel.innerHTML=`<div class="columns"><div class="panel input role">
  <div class="line"><h2><label for="role">Role</label></h2><span>29 roles</span></div>
  <select id="role"></select>
  <fieldset><legend>Chat</legend><div id="chat" class="segments">
   <button data-chat="open">Open</button><button data-chat="closed">Closed</button>
  </div></fieldset>
  <fieldset><legend>Access</legend><div id="access" class="segments">
   <button data-access="allow">Allowed</button><button data-access="deny">Denied</button>
   <button data-access="revoke">Revoked</button>
  </div></fieldset>
  <p id="context"></p>
  <p class="note">174 recorded checks across 29 roles, two Chat states and three access decisions.</p>
 </div>${result}</div>`;
 const roles=get('role');
 data.roles.forEach(role=>roles.add(new Option(role.label,role.id)));
 function refresh(){
  const role=data.roles[roles.selectedIndex];
  for(const btn of get('chat').children)selected(btn,btn.dataset.chat===chat);
  for(const btn of get('access').children)selected(btn,btn.dataset.access===access);
  show('context',access==='deny'?'No permission was granted.':access==='revoke'?
   'Access ended between lookup and reply.':chat==='closed'?
   'The private answer stays out of ordinary Chat.':'Approved field · '+role.field);
  display(role[chat][access],role.label);
 }
 // Switching a selection starts a distinct recorded test. It cannot
 // continue a pending answer or reuse an earlier authorization.
 roles.onchange=()=>{if(lab.contains(roles)&&!document.hidden){access='deny';refresh()}};
 for(const b of get('chat').children)action(b,()=>{
  if(chat!==b.dataset.chat){chat=b.dataset.chat;access='deny';refresh()}
 });
 for(const b of get('access').children)action(b,()=>{access=b.dataset.access;refresh()});
 refresh();
}
function shared(panel){
 panel.innerHTML=`<div class="panel shared">
  <div class="line"><h2>Two specialists, one task</h2><span class="tag">1 receipt</span></div>
  <div class="reports">
   <section><h3 id="first"></h3><p id="report0"></p></section>
   <section><h3 id="second"></h3><p id="report1"></p></section>
  </div>
  <svg viewBox="0 0 400 42" class="join" aria-hidden="true"><path d="M100 1v6q0 9 9 9h182q9 0 9-9V1M200 16v21"/><circle cx="200" cy="37" r="3"/></svg>
  <h3 id="lead"></h3><p id="decision" class="lead"></p>
  <div class="receipt"><span>Recorded receipt</span> <code id="receipt"></code></div>
 </div>`;
 const pilot=data.pilot;
 show('first',pilot.roles[0]);show('second',pilot.roles[1]);
 show('report0',pilot.reports[0]);show('report1',pilot.reports[1]);
 show('lead',data.roles[0].label);show('decision',pilot.answer);show('receipt',pilot.receipt);
}
function openSection(key){
 const panel=get('panel');
 panel.onkeydown=null;panel.replaceChildren();
 scene=key;chat='open';access='deny';
 for(const btn of lab.querySelectorAll('[data-view]'))selected(btn,btn.dataset.view===key);
 ({questions,roles:roleTest,pilot:shared})[scene](panel);
}
function start(initial){
 if(document.hidden){hide();return}
 suspended=false;
 lab.innerHTML=`<header><div><strong>VP3</strong> DDD &nbsp; / &nbsp; STUDIO 01</div><span>Recorded simulation</span></header>
  <div class="intro">${mark}<div><h1>Room answers</h1><p>Explore what OB1 can verify and when it needs more evidence.</p></div></div>
  <nav aria-label="Recorded examples">
   <button data-view="questions" aria-controls="panel">Questions</button>
   <button data-view="roles" aria-controls="panel">Role access</button>
   <button data-view="pilot" aria-controls="panel">Shared task</button>
  </nav>
  <div id="panel"></div>
  <footer>Offline · Synthetic Studio 01 data. This file never opens a camera, sends a message or controls a device.</footer>`;
 for(const btn of lab.querySelectorAll('[data-view]'))action(btn,()=>{
  if(scene!==btn.dataset.view)openSection(btn.dataset.view);
 });
 openSection('questions');
 if(!initial)lab.querySelector('[data-view]').focus();
}
function hide(){
 if(suspended&&get('resume'))return;
 suspended=true;
 lab.innerHTML=`<section class="panel cover">${mark}<h1>Preview paused</h1>
  <p>Answers have been cleared from view.</p><button id="resume">Restart preview</button></section>`;
 const resume=get('resume');
 resume.onclick=()=>{if(!document.hidden&&lab.contains(resume))start(false)};
}
if(data){
 document.addEventListener('visibilitychange',()=>{if(document.hidden)hide()});
 window.addEventListener('pagehide',hide);
 start(true);
}else lab.textContent='This recording is incomplete or inconsistent. Open the original Studio 01 preview.';
