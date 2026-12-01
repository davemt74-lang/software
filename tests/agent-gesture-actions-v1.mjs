import assert from 'node:assert/strict';
import {GestureActionRouter,PinchConnection,humanHandInput,DEFAULT_GESTURE_MAPPINGS} from '../modules/agent-motion-v1.js';
let checks=0;const pass=name=>{checks++;console.log('PASS '+name);};
const router=new GestureActionRouter(),effects=[],event={type:'doublepinch',source:'camera',slot:'single-hand',targetId:null};
let now=1000,valid=true;const run=(e=event,extra={})=>router.route(e,{now:now+=1100,current:()=>valid,...extra},a=>(effects.push(a),true));
assert.equal(run(),null);assert.deepEqual(effects,[]);pass('default activation is off');
router.setMode('preview');assert.equal(run().result,'preview');assert.deepEqual(effects,[]);pass('preview identifies a mapping without activating its control');
router.setMode('active');assert.equal(run().action,'focus_chat');assert.deepEqual(effects,['focus_chat']);pass('active mapping invokes its single approved control');
assert.equal(router.route(event,{now:now+1,current:()=>true},()=>{throw Error('Duplicate effect');}),null);pass('one-second cooldown prevents bursts and overlapping notifications');
for(const patch of [{source:'page'},{slot:'right'},{type:'command'},{type:'swipe',direction:'constructor'},{targetId:'record'},{targetId:'gesture:send_chat'}])assert.equal(run({...event,...patch}),null);
pass('unknown inputs and captured training targets never acquire a global action');
assert.equal(run(event,{recording:true}),null);valid=false;assert.equal(run(),null);valid=true;
let calls=0;assert.equal(router.route(event,{now:now+=1100,current:()=>++calls===1},()=>{throw Error('Stale effect');}).result,'unavailable');pass('recording and changed authority block dispatch, including the final control check');
router.configure({...DEFAULT_GESTURE_MAPPINGS,doublepinch:'javascript:bad',hold:'constructor',swipe_left:'stop_camera',arbitrary:'stop_agent'});
assert.equal(router.mappings.doublepinch,'focus_chat');assert.equal(router.mappings.hold,'stop_agent');assert.equal(router.mappings.swipe_left,'stop_camera');assert.equal(Object.keys(router.mappings).length,6);
assert.equal(run({...event,type:'swipe',direction:'left'}).action,'stop_camera');pass('only fixed trigger and action names survive saved preferences');
assert.equal(router.route(event,{now:now+=1100,current:()=>true},()=>false).result,'unavailable');
assert.equal(router.route(event,{now:now+=1100,current:()=>true},()=>{throw Error('Provider text');}).result,'unavailable');assert.doesNotMatch(JSON.stringify(router.snapshot()),/Provider/);pass('unavailable controls produce bounded results without exception text');
assert.equal(run({...event,type:'pinchclick',targetId:'gesture:open_examples'}).action,'open_examples');pass('point-and-select uses the same fixed local controls');
router.clear();assert.equal(run(),null);assert.equal(router.snapshot().last,null);pass('lifecycle clear revokes activation and old receipts');
// Exercise the actual pinned recognizers, including empty-space double pinch,
// held target exclusion and swipe ownership, rather than synthetic DOM events.
const points=Array.from({length:21},()=>[320,220,0]);points[0]=[320,285,0];points[9]=[320,225,0];points[5]=[290,225,0];points[17]=[350,225,0];points[4]=[295,220,0];points[8]=[345,220,0];
const hand=humanHandInput([{score:.99,keypoints:points}],640,480).left;
router.setMode('active');const recognized=[];let time=0,target=null;
const connection=new PinchConnection(e=>{recognized.push(e);router.route(e,{now:time,current:()=>true},a=>(effects.push(a),true));});
const feed=(ratio,duration)=>{for(let elapsed=0;elapsed<duration;elapsed+=40){time+=40;connection.update({left:{...hand,ratio},right:null},time,{target,aspect:4/3});}};
feed(.8,200);feed(.05,120);feed(.8,120);feed(.05,120);feed(.8,200);
assert.equal(recognized.filter(e=>e.type==='doublepinch').length,1);assert.equal(router.snapshot().last?.action,'focus_chat');pass('real empty-space double pinch activates once without two single-click actions');
connection.reset();target='record';feed(.8,200);feed(.05,3200);feed(.8,200);
assert.equal(recognized.filter(e=>e.type==='hold').length,1);assert.equal(router.snapshot().last.action,'focus_chat');pass('a long pinch owned by a training button cannot also stop the Agent');
connection.reset();target=null;feed(.8,200);feed(.05,3200);feed(.8,200);
assert.equal(router.snapshot().last.action,'stop_agent');pass('a real three-second empty-space hold invokes the mapped control once');
const saved=router.snapshot();saved.last.action='bad';assert.equal(router.snapshot().last.action,'stop_agent');pass('diagnostic snapshots cannot mutate router state');
const landmarks=Array.from({length:21},()=>({x:.5,y:.5}));landmarks[0]={x:.5,y:.68};landmarks[5]={x:.42,y:.5};
for(const [mcp,x] of [[9,.5],[13,.54],[17,.58]])for(let joint=0;joint<4;joint++)landmarks[mcp+joint]={x,y:.5-joint*.05};
for(const [direction,dx,dy] of [['left',-.02,0],['right',.02,0],['up',0,-.025],['down',0,.025]]){
 connection.reset();router.setMode('active');router.configure({...DEFAULT_GESTURE_MAPPINGS,['swipe_'+direction]:'open_examples'});
 const send=(ratio,x=0,y=0)=>{time+=40;connection.update({left:{x:.5+x,y:.5+y,ratio,landmarks:landmarks.map(p=>({x:p.x+x,y:p.y+y}))},right:null},time,{aspect:4/3});};
 for(let i=0;i<5;i++)send(.8);for(let i=0;i<6;i++)send(.05);for(let i=1;i<=10;i++)send(.05,dx*i,dy*i);
 assert.ok(recognized.some(e=>e.type==='swipe'&&e.direction===direction));assert.equal(router.snapshot().last?.gesture,'swipe_'+direction);pass('real '+direction+' swipe reaches its mapped local control');
}
console.log(`AGENT_GESTURE_ACTIONS_V1=PASS (${checks} cases)`);
