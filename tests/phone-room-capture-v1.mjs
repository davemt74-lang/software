// node --test tests/phone-room-capture-v1.mjs
// All images and adapter events below are synthetic. No camera or ordinary Phone import.
import {test} from 'node:test';
import assert from 'node:assert/strict';
import {createRoomCapture,studioRig} from '../modules/phone-room-capture-v1.js';

const width=480,height=360;
const masks=[[0,0,24,12],[456,0,24,12]];
const region={masks,registered:true};
const open={approved:true,handoff:true},keep={keep:true};
const cleared=bytes=>assert.ok(bytes.every(value=>value===0));

// A perpendicular test camera 2 m above the board looking straight down.
// Each horizontal pixel subtends 1/110 m. Shift the camera in pixel units.
function sample({shift=0,dots=true,floor=true,palette=false}={}){
  const p=new Uint8ClampedArray(width*height*4);
  for(let y=0;y<height;y++)for(let x=0;x<width;x++){
    const key=((x%25)<8)||((y%25)<8);
    const ground=floor&&(!palette||x%5===0);
    p.set(key?(palette?[129,75,142,255]:[38,45,56,255]):
      (ground?[196,184,157,255]:[170,206,215,255]),(y*width+x)*4);
  }
  if(dots)for(const [x,y,r,g,b] of [[185,125,255,0,0],[295,125,0,255,0],
    [295,235,0,0,255],[185,235,255,0,255]]){
    for(let i=-4;i<=4;i++)for(let j=-4;j<=4;j++){
      if(i*i+j*j<=16)p.set([r,g,b,255],((y+j)*width+x+i-shift)*4);
    }
  }
  return p;
}

function fakeTrack(patch={}){
  const settings={width,height,deviceId:'studio-rear',facingMode:'environment',zoom:1,
    resizeMode:'none',rotation:0,mirrored:false,...patch};
  return Object.assign(new EventTarget(),{kind:'video',readyState:'live',enabled:true,muted:false,settings,
    stops:0,getSettings:()=>settings,stop(){this.stops++;this.readyState='ended';}});
}

function setup(t,options={},extra={}){
  const grant={account:'owner',profile:'home',device:'phone',home:'mock',revision:'v1',token:'private-grant',
    purpose:'room-scan',route:'fixture',retention:'temporary',lens:'studio-rear',issuedAt:1000,expiresAt:301000,...extra};
  const state={grant,live:{...grant},clock:0,time:1000,requests:[],resets:0,busy:{},prior:null,owns:true};
  const page=Object.assign(new EventTarget(),{hidden:false,defaultView:new EventTarget()});
  const track=fakeTrack(),tracks=[track],stream=Object.assign(new EventTarget(),{getTracks:()=>tracks});
  const session=createRoomCapture({grant,current:()=>state.live,now:()=>state.time,clock:()=>state.clock,
    previous:()=>state.prior,owns:()=>state.owns,page,rig:studioRig(width,height),reset:()=>{state.resets++;},
    load:()=>state.busy,getUserMedia:async request=>{state.requests.push(request);return stream;},...options});
  t.after(()=>session.close());
  const take=(data={},args=keep)=>{
    state.time++;state.clock++;
    const input={index:0,at:state.time,pixels:data.pixels??sample(),width,height,...region,...data};
    const result=session.frame(input,args);
    cleared(input.pixels);
    return result;
  };
  return {state,session,stream,track,tracks,page,take};
}

test('camera permission, pairing and stream consent never grant a scan',async t=>{
  for(const x of [{purpose:'stream'},{purpose:'pairing'},{purpose:'camera'},{purpose:'tracking'},
    {retention:'permanent'},{route:'ordinary'},{route:'relay'},{device:''},{profile:''},{account:''},
    {home:''},{token:''},{lens:'front'},{issuedAt:1001},{expiresAt:1000},{expiresAt:301001}]){
    const {state,session}=setup(t,{},x);
    await assert.rejects(session.open(open));assert.equal(state.requests.length,0);
  }
  for(const value of [{approved:true},{handoff:true},{approved:1,handoff:true}]){
    const {state,session}=setup(t);
    await assert.rejects(session.open(value));assert.equal(state.requests.length,0);
  }
});

test('camera ownership is exclusive and external audio is untouched',async t=>{
  const old=fakeTrack(),unrelatedAudio=fakeTrack();
  unrelatedAudio.kind='audio';
  const one=setup(t);
  one.state.prior=old;
  await assert.rejects(one.session.open(open));
  assert.equal(one.state.requests.length,0);
  assert.equal(old.stops,0);
  old.stop();
  const a=setup(t),b=setup(t);
  a.state.prior=old;
  await a.session.open(open);
  await assert.rejects(b.session.open(open));
  assert.equal(b.state.requests.length,0);
  assert.deepEqual(a.state.requests,[{audio:false,video:{deviceId:{exact:'studio-rear'},
    facingMode:{exact:'environment'},width:{exact:width},height:{exact:height},
    resizeMode:{exact:'none'},zoom:{exact:1}}}]);
  assert.equal(a.session.release(),true);
  assert.equal(a.track.stops,1);assert.equal(unrelatedAudio.stops,0);
  assert.equal(a.take().accepted,false);
});

test('a cancelled request cannot return a late stream or create an overlapping lease',async t=>{
  let deliver;
  const a=setup(t,{getUserMedia:()=>new Promise(resolve=>{deliver=resolve;})}),b=setup(t);
  const pending=a.session.open(open);
  a.session.close();
  await assert.rejects(b.session.open(open));assert.equal(b.state.requests.length,0);
  deliver(a.stream);
  await assert.rejects(pending);
  assert.equal(a.track.stops,1);
  assert.equal(a.take().accepted,false);
});

test('camera denial, mixed streams and fallback lenses fail without another request',async t=>{
  const denied=setup(t,{getUserMedia:async()=>{throw Error('denied');}});
  await assert.rejects(denied.session.open(open));
  for(const settings of [{facingMode:'user'},{deviceId:'other'},{width:640},{height:720},{zoom:2},
     {zoom:undefined},{rotation:90},{mirrored:true},{resizeMode:'crop-and-scale'}]){
    const {session,track,take,state}=setup(t);
    Object.assign(track.settings,settings);
    await assert.rejects(session.open(open));
    assert.equal(track.stops,1);assert.equal(state.requests.length,1);assert.equal(take().accepted,false);
  }
  const {session,tracks}=setup(t);
  tracks.push(Object.assign(fakeTrack(),{kind:'audio'}));
  await assert.rejects(session.open(open));
  assert.ok(tracks.every(x=>x.stops===1));
});

test('retained and early results are retired on lock, handoff or source changes',async t=>{
  for(const trigger of [a=>a.page.defaultView.dispatchEvent(new Event('pagehide')),
    a=>a.page.dispatchEvent(new Event('freeze')),
    a=>{a.page.hidden=true;a.page.dispatchEvent(new Event('visibilitychange'));},
    a=>a.track.dispatchEvent(new Event('mute')),a=>a.track.dispatchEvent(new Event('ended')),
    a=>a.stream.dispatchEvent(new Event('addtrack')),a=>a.tracks.splice(0,1,fakeTrack()),
    a=>{a.track.settings.zoom=2;},a=>{a.state.owns=false;},a=>{a.state.prior=fakeTrack();},
    a=>{a.state.live=null;}]){
    const a=setup(t);
    await a.session.open(open);
    const {pixels}=a.take();
    assert.ok(pixels);
    trigger(a);
    assert.equal(a.take().accepted,false);
    cleared(pixels);assert.equal(a.track.stops,1);assert.equal(a.state.resets,1);
  }
});

test('every grant field is bound before acquisition and through released transfer',async t=>{
  const first=setup(t);
  for(const key of Object.keys(first.state.grant)){
    const a=setup(t);
    a.state.live[key]+='x';
    await assert.rejects(a.session.open(open));
    assert.equal(a.state.requests.length,0);
    const b=setup(t);
    await b.session.open(open);
    const {pixels}=b.take();
    assert.equal(b.session.release(),true);
    assert.equal(b.session.valid(),true);
    assert.ok(pixels.some(n=>n));
    b.state.live[key]+='x';
    assert.equal(b.session.valid(),false);
    b.state.live={...b.state.grant};
    assert.equal(b.session.valid(),false);
    cleared(pixels);
  }
});

test('299, 300 and 301 seconds, sleep, rollback and grant replay',async t=>{
  for(const [clock,delta,allow] of [[299000,299000,true],[300000,300000,false],[301000,301000,false],
    [300000,2000,false],[600,300000,false],[10,-1,false],[-1,10,false]]){
    const {state,session}=setup(t);
    await session.open(open);
    state.time=1000+delta;state.clock=clock;
    assert.equal(session.valid(),allow);
    if(allow){
      state.time=301000;
      assert.equal(session.valid(),false);
    }
    await assert.rejects(session.open(open));
    assert.equal(state.requests.length,1);
  }
});

test('all optional load signals pause capture until a newly acquired frame is available',async t=>{
  for(const busy of [{frameGapMs:250},{scanLatencyMs:500},{audioQueueMs:100},
    {storagePressure:.95},{battery:.12},{busy:true},{frameGapMs:NaN}]){
    const {session,take,state}=setup(t);
    await session.open(open);
    state.busy=busy;
    assert.equal(take().reason,'paused');
    state.busy={};
    assert.equal(take().reason,'awaiting_fresh_frame');
    assert.equal(take({at:state.time}).reason,'stale_frame');
    assert.equal(take().accepted,true);
    session.close();
  }
});

test('quality checks retain no raster, frame sequence or landmark inventory',async t=>{
  const {session,take,state}=setup(t);
  await session.open(open);
  state.time+=500;
  assert.equal(take({at:state.time-499}).reason,'stale_frame');
  assert.equal(take({at:state.time+2}).reason,'stale_frame');
  const result=take({},{});assert.equal(result.counts,0);assert.equal(result.accepted,false);
  assert.ok(!('pixels' in result)&&!('info' in result)&&!('K' in result));
  assert.ok(result.quality&&result.floor&&result.camera&&result.coverage);
  assert.equal(take({at:state.time}).reason,'stale_frame');
  assert.equal(take().accepted,true);
});

test('the two registered strips and overlapping exclusions are applied before measurement',async t=>{
  const {session,take}=setup(t);
  await session.open(open);
  const extra=[...masks,[9,0,36,50],[15,12,45,40]];
  const a=sample(),b=sample();
  // Nonsensical calibration colors inside the mask must never enter the detector.
  for(let j=0;j<50;j++)for(let i=9;i<45;i++)b.set([255,0,0,255],(j*width+i)*4);
  const first=take({masks:extra,pixels:a},{});
  const second=take({masks:extra,pixels:b});
  assert.deepEqual(second.metrics,first.metrics);assert.equal(second.accepted,true);
  for(const [x,y] of [[0,0],[23,11],[479,0],[9,49],[59,51],[29,31]]){
    assert.deepEqual(Array.from(second.pixels.slice(4*(width*y+x),4*(width*y+x+1))),[0,0,0,255]);
  }
  session.close();cleared(second.pixels);
});

test('missing, incomplete or malformed masks exclude the frame before any quality report',async t=>{
  const {session,take}=setup(t);
  await session.open(open);
  for(const options of [{registered:false},{masks:[]},{masks:[masks[0],masks[0]]},
    {masks:[masks[0],[457,0,23,12]]},{masks:[...masks,[-1,0,5,8]]},{masks:[...masks,[1,1,Infinity,1]]}]){
    const r=take(options);assert.equal(r.reason,'mask_unregistered');
    assert.equal(r.metrics,null);assert.equal(r.accepted,false);
  }
});

test('quality, board visibility and shared surfaces are independent of camera state',async t=>{
  const {session,take}=setup(t);
  await session.open(open);
  const dark=take({pixels:new Uint8ClampedArray(width*height*4)});
  assert.equal(dark.camera,true);assert.equal(dark.quality,false);
  const masked=take({masks:[...masks,[172,112,26,26]]});
  assert.ok(masked.camera&&masked.quality&&!masked.floor&&!masked.coverage);
  assert.equal(take({pixels:sample({dots:false})}).reason,'floor_unverified');
  const weak=take({pixels:sample({floor:false})});
  assert.ok(weak.camera&&weak.quality&&weak.floor&&!weak.coverage);
  assert.equal(weak.reason,'weak_coverage');
  assert.equal(take({masks:[...masks,[0,0,300,360]]}).quality,false);
});

test('only a well-separated overlapping view can fill an unknown slot',async t=>{
  const {session,take}=setup(t);
  await session.open(open);
  assert.equal(take({index:6}).counts,1);
  const duplicate=take({index:2});
  assert.ok(duplicate.quality&&!duplicate.coverage);
  assert.equal(duplicate.reason,'duplicate_view');
  const incompatible=take({index:2,pixels:sample({shift:50,palette:true})});
  assert.equal(incompatible.reason,'insufficient_overlap');
  const better=take({index:2,pixels:sample({shift:50})});
  assert.equal(better.accepted,true);assert.equal(better.counts,2);
  assert.ok(Math.abs(better.metrics.separationM-50/110)<1e-6);
  assert.equal(take({index:2,pixels:sample({shift:-40})}).reason,'already_captured');
});

test('crop, clockwise pixel rotation and adjusted intrinsics agree',async t=>{
  for(const [rotation,W,H,cx,cy,where] of [[0,420,300,219.5,169.5,0],[90,300,420,129.5,219.5,299],
    [180,420,300,199.5,129.5,125999],[270,300,420,169.5,199.5,125700]]){
    const {session,take}=setup(t,{rig:studioRig(width,height,{rotation,crop:[20,10,420,300]})});
    await session.open(open);
    const r=take();
    assert.ok(r.accepted);
    assert.deepEqual(r.K,[[220,0,cx],[0,220,cy],[0,0,1]]);
    assert.deepEqual([r.width,r.height],[W,H]);
    assert.deepEqual([...r.pixels.slice(4*where,4*where+4)],[0,0,0,255]);
    session.close();
  }
});

test('a failed release clears the preview and blocks a new camera until actual stop',async t=>{
  const a=setup(t);
  await a.session.open(open);
  const {pixels}=a.take();
  a.track.stop=()=>{};
  assert.equal(a.session.release(),false);
  cleared(pixels);
  const b=setup(t);
  await assert.rejects(b.session.open(open));
  assert.equal(b.state.requests.length,0);
  a.track.readyState='ended';
  const c=setup(t);
  await c.session.open(open);
  assert.equal(c.session.valid(),true);
});

test('late source metadata disagreement invalidates the complete sequence',async t=>{
  for(const data of [{deviceId:'different'},{zoom:2},{mirrored:true},{rotation:90},{track:fakeTrack()},{width:960}]){
    const a=setup(t);
    await a.session.open(open);
    const {pixels}=a.take();
    assert.equal(a.take(data).reason,'source_changed');
    cleared(pixels);assert.equal(a.session.valid(),false);
  }
});

test('pressure or expiry during measurement cannot release a frame',async t=>{
  let calls=0;
  const a=setup(t,{load:()=>({busy:++calls===3})});
  await a.session.open(open);
  assert.equal(a.take().reason,'paused');
  a.session.close();
  let b,checks=0;
  b=setup(t,{current:()=>++checks===4?null:b.state.live});
  await b.session.open(open);
  assert.equal(b.take().reason,'closed');
  assert.equal(b.state.resets,1);
});
