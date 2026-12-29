// Studio 01 offline trial. All controls operate on an explicit simulation
// clock. A paused or hidden page never collects frames or runs inference.
import {humanRig} from './ddd-rig-v1.js';
import {studioObjectId} from './ddd-studio-reference-v1.js';
import {createTracker} from './ddd-studio-tracking-v1.js';
import {makeStage} from './ddd-studio-stage-v1.js';
import {trialGrant,trialFrame,measure} from './ddd-studio-motion-input-v1.js';

const $=id=>document.getElementById(id),fixture=JSON.parse($('fixture').textContent);
$('fixture').remove();
const decode=key=>Uint8Array.from(atob(fixture[key]),v=>v.charCodeAt(0));
const rig=humanRig(decode('rig').buffer),layout=fixture.layout;
const labels={open:'Walk the aisle',mirror:'Mirrored preview',raised:'One foot raised',hidden:'Foot out of sight',
 overlap:'Two people crossing',poster:'Poster in view',frozen:'Frozen feed',bump:'Camera bumped',blocked:'Coffee table in path'};
const messages={open:'Follow the front aisle, then turn toward the door.',mirror:'The mirrored image should give the same floor path.',
 raised:'One foot leaves the floor for 0.9 seconds.',hidden:'One toe disappears for 0.9 seconds.',
 overlap:'A second person enters the image. Keep the original actor.',
 poster:'A flat image replaces the person. Stop until the source is verified.',
 frozen:'The camera repeats a frame. Stop on the first duplicate.',
 bump:'The camera shifts eight pixels at the same aspect ratio.',
 blocked:'Walk toward the coffee table. Stop before contact.'};
const count=fixture.routes.open.length;
$('lab').innerHTML=`
 <header><div class="brand"><span class="logo">VP3</span> DDD &nbsp; / &nbsp; MOTION LAB</div><span class="badge">Offline simulation</span></header>
 <div class="intro"><h1>Studio 01</h1><span>Saved layout R1 &nbsp; · &nbsp; 53 joints</span></div>
 <div class="deck">
  <section class="screen">
   <div class="bar"><span class="caption">ROOM VIEW</span><div class="views"><button id="perspective" aria-pressed="true">3D</button><button id="top" aria-pressed="false">Overhead</button></div></div>
   <canvas id="stage" aria-label="Studio 01 wireframe with a single tracked avatar and a dotted trail"></canvas>
   <div class="bar keys"><span id="xy"></span><span id="area"></span></div>
   <div class="transport">
    <button id="play" class="primary">Check &amp; play</button><button id="step">Step</button>
    <progress id="time" value="0" max="${count}" aria-label="Route playback"></progress>
    <output id="clock">0.00 s</output><button id="reset">Reset</button>
   </div>
  </section>
  <aside>
   <label for="scenario" class="caption">TEST ROUTE</label>
   <select id="scenario">${Object.entries(labels).map(([id,name])=>`<option value="${id}">${name}</option>`).join('')}</select>
   <p id="hint"></p>
   <section class="status" aria-live="polite" aria-atomic="true"><h2 id="state"></h2><p id="why"></p></section>
   <div class="bar evidence"><b>Floor check</b><button id="check">Check floor</button></div>
   <svg id="diagram" viewBox="0 0 300 108" role="img" aria-label="Virtual camera view with four numbered anchors and ten independent floor readings"></svg>
   <div class="bar legend"><span>4 corners + 10 checks</span><strong id="error">Pending</strong></div>
   <details><summary>Manual placement</summary>
    <div class="controls"><button id="left">←</button><button id="away">↑</button><button id="near">↓</button><button id="right">→</button><button id="turn">Turn</button><button id="center">Center</button></div>
    <p>Move 10 cm or turn 30°. Manual edits end alignment. Replay starts at the original mark.</p>
   </details>
  </aside>
 </div>
 <footer><b>Simulated contact and timing</b> · 20 samples per second. No camera, uploads or location events. Never use this display to judge physical clearance.</footer>`;
const stage=makeStage($('stage'),{glb:decode('glb'),rig,layout,studioObjectId});
delete fixture.glb;delete fixture.rig;
const directions={left:'Move left',right:'Move right',away:'Move toward back wall',near:'Move toward front'};
for(const [id,text] of Object.entries(directions))$(id).setAttribute('aria-label',text);
let api,grant,status,index,now,scenario,trail,mode='perspective',serial=0,playing=false,timer,manual=false,busy=false,ended=false;
const shown=(node,value)=>{if($(node).textContent!==value)$(node).textContent=value};
const issue=()=>['Contact uncertain','Realign camera','Path blocked'].includes(status.state);
function diagram(){
 const spec=scenario==='mirror'?fixture.mirror:fixture.floor;
 const xy=({pixel:[x,y]})=>[(x-480)*.32+150,(y-460)*.32+55];
 const points=[...spec.corners,...spec.checks].map(xy);
 const lo=Math.min(...points.map(p=>p[1])),hi=Math.max(...points.map(p=>p[1]));
 for(const p of points)p[1]+=(108-hi-lo)/2;
 $('diagram').innerHTML=`<polygon points="${points.slice(0,4).join(' ')}"/>`+points.map(([x,y],i)=>
  i<4?`<circle cx="${x}" cy="${y}" r="9"/><text x="${x}" y="${y+4}">${i+1}</text>`:
   `<circle class="dot" cx="${x}" cy="${y}" r="2.75"/>`).join('');
}
function paint(){
 const {pos,yaw,pose,frozen,aligned,maxErrorM,area,state,reason}=status;
 stage.draw({mode,trail,pos,yaw,pose,phase:0,walking:false,showFloor:true,blocked:issue()});
 shown('state',state);shown('why',reason);
 shown('error',aligned?`${(maxErrorM*1000).toFixed(2)} mm max`:'Pending');
 shown('xy',`X ${pos[0].toFixed(2)}    Z ${pos[1].toFixed(2)} m`);
 shown('area',area|| (frozen?'Position held':'Tracking'));
 $('lab').dataset.tone=issue()?'amber':aligned?'green':'neutral';
 $('time').value=index;shown('clock',`${(index/20).toFixed(2)} s`);
 shown('play',playing?'Pause':ended?'Replay':manual?'Restart':index?'Play':aligned?'Play':'Check & play');
 shown('check',state==='Realign camera'?'Realign':'Check floor');
 $('step').disabled=busy||playing||ended;
 $('play').disabled=$('check').disabled=busy;
}
function stop(){clearTimeout(timer);playing=false}
function reset(){
 stop();api?.close();ended=busy=manual=false;now=index=0;trail=[];scenario=$('scenario').value;
 grant=trialGrant(fixture,scenario,'trial-'+ ++serial);
 api=createTracker({grant,layout,current:()=>grant,rig});
 status=api.tick(now);
 shown('hint',messages[scenario]);diagram();paint();
}
function check(then){
 reset();
 const session=api;
 status=api.begin(now);busy=true;paint();
 timer=setTimeout(()=>{
  if(session!==api)return;
  status=api.finish(measure(fixture,grant,20),now=45);
  busy=false;paint();
  if(status.aligned)then?.();
 },330);
}
function advance(){
 const input=trialFrame(fixture,rig,grant,scenario,index++);
 status=api.frame(input,now=input.capturedMs+35);
 if(!status.frozen)trail.push(status.pos);
 if(index>=count||status.state==='Realign camera'||status.state==='Path blocked'){
  stop();
  ended=true;
 }
 paint();
}
function loop(){
 const start=performance.now();advance();
 if(playing)timer=setTimeout(loop,Math.max(0,50-(performance.now()-start)));
}
function play(){
 if(playing){stop();paint();return}
 if(manual||!index&&!status.aligned||ended){check(play);return}
 playing=true;loop();
}
$('play').onclick=play;
$('step').onclick=()=>{if(manual||!status.aligned)check(advance);else advance()};
$('reset').onclick=reset;$('check').onclick=()=>check();$('scenario').onchange=reset;
for(const name of ['perspective','top'])$(name).onclick=()=>{
 mode=name;
 for(const view of ['perspective','top'])$(view).setAttribute('aria-pressed',String(mode===view));
 paint();
};
for(const [id,[x,z,angle]] of Object.entries({left:[-1,0,0],right:[1,0,0],away:[0,-1,0],near:[0,1,0],turn:[0,0,30],center:[0,0,0]})){
 $(id).onclick=()=>{
  stop();manual=true;ended=busy=false;index=0;trail=[];
  const [u,v]=status.pos;
  status=id==='center'?api.recenter(++now):api.manual([Math.round(u*1e6)+x*100000,Math.round(v*1e6)+z*100000,(status.yaw+angle)%360],++now);
  paint();
 };
}
new ResizeObserver(()=>paint()).observe($('stage'));
document.addEventListener('visibilitychange',()=>{if(document.hidden)reset()});
window.addEventListener('pagehide',()=>{stop();api.close();stage.destroy()},{once:true});
reset();
