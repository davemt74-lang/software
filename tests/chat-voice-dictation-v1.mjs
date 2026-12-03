import fs from 'node:fs';
import vm from 'node:vm';

const source=fs.readFileSync('chat-voice.js','utf8');
const assert=(ok,label)=>{console.log(`${ok?'PASS':'FAIL'} ${label}`);if(!ok)throw new Error(`Failed: ${label}`);};
const sleep=ms=>new Promise(resolve=>setTimeout(resolve,ms));

class FakeClassList{constructor(){this.values=new Set();}toggle(name,on){if(on)this.values.add(name);else this.values.delete(name);}}
class FakeElement{
  constructor(id=''){this.id=id;this.value='';this.hidden=false;this.dataset={};this.classList=new FakeClassList();this.listeners={};this.attributes={};this.children=[];this.style={};this.textContent='';this.scrollTop=0;this.scrollHeight=0;}
  addEventListener(type,fn,options){(this.listeners[type]??=[]).push({fn,capture:options===true||options?.capture});}
  dispatchEvent(event){for(const {fn} of this.listeners[event.type]||[])fn(event);return true;}
  click(){this.dispatchEvent({type:'click',target:this,preventDefault(){},stopImmediatePropagation(){},stopPropagation(){}});}
  setAttribute(name,value){this.attributes[name]=String(value);}
  appendChild(child){this.children.push(child);return child;}
  querySelector(){return null;}
  querySelectorAll(){return [];}
  closest(){return null;}
}
const elements={chatForm:new FakeElement('chatForm'),chatInput:new FakeElement('chatInput'),sendChatButton:new FakeElement('sendChatButton'),chatVoiceStatus:new FakeElement('chatVoiceStatus'),chatVoiceButtonLegacyDormant:new FakeElement('chatVoiceButtonLegacyDormant')};
const recognizers=[];let nativeStarts=0;
class Recognition{constructor(){recognizers.push(this);this.onstart=null;this.onspeechstart=null;this.onresult=null;this.onerror=null;this.onend=null;this.continuous=false;this.interimResults=false;this.lang='';}start(){nativeStarts+=1;queueMicrotask(()=>this.onstart?.());}stop(){queueMicrotask(()=>this.onend?.());}abort(){queueMicrotask(()=>this.onend?.());}}
class CustomEvent{constructor(type,init={}){this.type=type;this.detail=init.detail||{};}}
class Event{constructor(type){this.type=type;}}
const store=new Map();
const localStorage={getItem:key=>store.has(key)?store.get(key):null,setItem:(key,val)=>store.set(key,String(val))};
const document={body:new FakeElement('body'),documentElement:{lang:'en-US'},getElementById:id=>elements[id]||null,querySelector:()=>null,querySelectorAll:()=>[],createElement:()=>new FakeElement(),addEventListener(){},removeEventListener(){}};
const nativeFetchCalls=[];const spoken=[];let premiumStops=0;
const nativeFetch=async(inputArg,init={})=>{const url=String(typeof inputArg==='string'?inputArg:inputArg?.url||'');let payload={};try{payload=JSON.parse(String(init.body||'{}'));}catch(error){}nativeFetchCalls.push({url,init,payload});const answer=nativeFetchCalls.length===1?'I can hear you. What would you like to work on?':'Got it. I heard your interruption.';return new Response(JSON.stringify({ok:true,conversation_id:42,assistant_message_id:70+nativeFetchCalls.length,answer}),{status:200,headers:{'Content-Type':'application/json'}});};
const window={
  STONEFELLOW_CHAT:{userId:1,endpoint:'/api/chat.php',csrf:'csrf',initialConversationId:0,initialView:'chat'},
  STONEFELLOW_CHAT_VOICE_BOOT:{button:elements.chatVoiceButtonLegacyDormant,intro:null,legacyDormant:true},
  SpeechRecognition:Recognition,webkitSpeechRecognition:null,StonefellowAgentContext:{refresh:async()=>({surface:'chat'}),snapshot:()=>({surface:'chat'}),setConversationId(){}},
  StonefellowPremiumVoiceV122:()=>({stop(){premiumStops+=1;},speak:async(text,options={})=>{spoken.push(String(text));options.onStart?.();return true;}}),
  fetch:nativeFetch,addEventListener(){},removeEventListener(){},dispatchEvent(){return true;},setTimeout,clearTimeout,setInterval,clearInterval,
  speechSynthesis:{cancel(){},speak(){}},SpeechSynthesisUtterance:class{}
};
const navigator={userActivation:{isActive:true}};
const location={href:'https://stonefellow.com/chat.php',origin:'https://stonefellow.com',pathname:'/chat.php',search:''};
const sandbox={window,document,navigator,localStorage,location,CustomEvent,Event,URL,URLSearchParams,Response,AbortController,console,setTimeout,clearTimeout,setInterval,clearInterval,queueMicrotask};
Object.assign(window,{window,document,navigator,localStorage,location,CustomEvent,Event,URL,URLSearchParams,Response,AbortController});
elements.chatForm.requestSubmit=()=>{void window.fetch('/api/chat.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'send',conversation_id:0,message:elements.chatInput.value,input_mode:'text',csrf_token:'csrf'})});};

vm.runInNewContext(source,sandbox,{filename:'chat-voice.js'});


const releaseIdle=await window.VP3ConversationControls.beginDraftDictation();
assert(typeof releaseIdle==='function'&&nativeStarts===0,'holding dictation while Chat voice is off starts no recognizer');
releaseIdle();await sleep(200);
assert(nativeStarts===0,'release never enables an inactive Chat microphone');
elements.chatVoiceButtonLegacyDormant.click();await sleep(20);
assert(nativeStarts===1,'the canonical Chat listener can be active before dictation');
const lateResult=recognizers[0].onresult,preferences=JSON.stringify([...store]);
const release=await window.VP3ConversationControls.beginDraftDictation();
assert(typeof release==='function','dictation temporarily holds canonical Chat recognition');
assert(await window.VP3ConversationControls.beginDraftDictation()===null,'a second draft cannot overlap the dictation hold');
assert(window.VP3ConversationControls.suspendForDictation()===null,'Tasks dictation cannot interrupt an active media instructions hold');
lateResult({resultIndex:0,results:[{0:{transcript:'private retake instructions'},isFinal:true}]});
await sleep(250);
assert(nativeFetchCalls.length===0&&nativeStarts===1,'late speech and restart timers cannot send instructions into Chat');
assert(JSON.stringify([...store])===preferences,'temporary dictation leaves the saved voice preference intact');
release();release();await sleep(250);
assert(nativeStarts===2,'release resumes the prior Chat listener exactly once');
const restoreTask=window.VP3ConversationControls.suspendForDictation();
assert(typeof restoreTask==='function'&&!window.VP3ConversationControls.isEnabled(),'the retained Tasks dictation interface still suspends Chat listening');
restoreTask();await sleep(250);
assert(window.VP3ConversationControls.isEnabled()&&nativeStarts===3,'the retained Tasks interface restores its prior listener');
const releaseAgain=await window.VP3ConversationControls.beginDraftDictation();
window.VP3ConversationControls.stop();releaseAgain();await sleep(250);
assert(nativeStarts===3&&!window.VP3ConversationControls.isEnabled(),'a manual Stop during dictation prevents microphone restart');
assert(nativeFetchCalls.length===0,'the entire dictation lifecycle produces no Chat request');
console.log('CHAT_VOICE_DICTATION_V1=PASS 13 checks');
