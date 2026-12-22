"""Pass a well-lit, 4:3 interior photo with clear floor space as the first argument.
The frame is streamed from a local canvas. No hardware access or remote service is needed.
Pass a full-body JPEG as argument two to exercise the local MediaPipe model.
Set DDD_POSE_DELAY_MS to inject delivery latency before pose inference.
Requires Python Playwright with Chromium. Run against a complete checkout.
"""
import json, os, sys, threading
from pathlib import Path
from http.server import SimpleHTTPRequestHandler,ThreadingHTTPServer
from playwright.sync_api import sync_playwright
root=Path(os.environ.get('DDD_SITE_ROOT',Path(__file__).resolve().parents[1])).resolve()
damage=None
photo=Path(sys.argv[1]).read_bytes()
pose=Path(sys.argv[2]).read_bytes() if len(sys.argv)>2 else None
class Handler(SimpleHTTPRequestHandler):
 def log_message(self,*args):pass
 def do_HEAD(self):self.do_GET()
 def do_GET(self):
  route=self.path.split('?',1)[0]
  if self.command=='GET' and self.path=='/integration/assets/mediapipe/vision_bundle.mjs':
   # The header check can succeed while a script GET fails. The retry has a fresh URL.
   return self.send_error(503)
  if route=='/fixture/':body,mime=b'<!doctype html><body></body>','text/html'
  elif route=='/fixture/pose' and pose:body,mime=pose,'image/jpeg'
  elif route=='/fixture/photo':body,mime=photo,'image/jpeg'
  else:
   if not route.startswith(('/integration/assets/','/integration/modules/')):return self.send_error(404)
   f=(root/route[len('/integration/'):]).resolve()
   if not f.is_relative_to(root) or not f.is_file():return self.send_error(404)
   mime={'.mjs':'text/javascript','.wasm':'application/wasm','.js':'text/javascript'}.get(f.suffix,self.guess_type(str(f)))
   body=f.read_bytes()
   if f.name=='metric-2.bin':
    if damage=='missing':return self.send_error(404)
    if damage=='truncated':body=body[:-1]
    if damage=='corrupt':body=bytes([body[0]^1])+body[1:]
  self.send_response(200);self.send_header('Content-Type',mime);self.send_header('Content-Length',str(len(body)));self.end_headers()
  if self.command=='HEAD':return
  try:self.wfile.write(body)
  except (ConnectionResetError,BrokenPipeError):pass # Cancellation closes the request.
server=ThreadingHTTPServer(('127.0.0.1',0),Handler)
threading.Thread(target=server.serve_forever,daemon=True).start()
url='http://127.0.0.1:'+str(server.server_port)
with sync_playwright() as pw:
 b=pw.chromium.launch(executable_path=os.environ.get('PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH'),headless=True,args=['--enable-unsafe-swiftshader','--use-gl=angle','--use-angle=swiftshader']);p=b.new_page(viewport={'width':900,'height':700},accept_downloads=True)
 errors=[];reqs=[]
 p.on('pageerror',lambda e: errors.append(str(e)) or print('PAGEERR',e,flush=True))
 p.on('request',lambda r:reqs.append((r.method,r.url)))
 p.goto(url+'/fixture/')
 p.evaluate('''async ()=>{
 document.body.innerHTML='<div id="root" class="ddd"><div class="ddd-stage"><div class="ddd-body" style="width:330px;height:380px"></div></div></div><dialog id="panel"></dialog>';
 window.STONEFELLOW_CHAT={userId:19};
 window.live=true;window.active=false;window.capture=34;window.total=0;
 window.cid=80;window.current=80;window.img=new Image();img.src='/fixture/photo';await img.decode();
 let cv=document.createElement('canvas');cv.width=640;cv.height=480;
 let c=cv.getContext('2d');c.drawImage(img,0,0,640,480);
 const video=document.createElement("video");video.srcObject=cv.captureStream(5);video.muted=true;video.playsInline=true;await video.play();
 window.sim={cv,video,c};
 window.VP3AgentEyes={motionSource:()=>active?{capture_id:capture,context:{owner_user_id:19,agent_id:2,conversation_id:cid}}:null,
  detectBodyFrame:async (id,s,fn)=>{
   total++;
   if(window.delayMs)await new Promise(r=>setTimeout(r,delayMs));
   return s.aborted?null:window.multiple?'multiple':fn(video)
  },isActive:()=>active,diagnostics:()=>({state:active?'ready':'off'}),start:async()=>{active=true},stop:()=>{active=false}};
 window.ctrl=new AbortController();
 const {mountWire}=await import('/integration/modules/ddd-wire-v1.js');
 window.studio=await mountWire({root,panel,asset:s=>new URL('/integration/'+s,location.href).href,options:{live:()=>live,agentId:2,get conversationId(){return current}},signal:ctrl.signal,requestDraw(){}})
 }''')
 p.set_default_timeout(20000)
 assert not p.locator('[data-room]').is_visible()
 p.locator('[data-camera]').click()
 p.wait_for_selector('[data-room]')
 assert not any('room-' in u for _,u in reqs)
 p.locator('[data-room]').click()
 p.get_by_text('Snapshot in 5 seconds').wait_for()
 p.get_by_role('button',name='Cancel',exact=True).click()
 assert p.evaluate('total')==0
 p.locator('[data-room]').click()
 p.get_by_text('Use sample room',exact=True).click()
 p.get_by_text('Sample studio',exact=True).wait_for()
 assert p.locator('#track').is_visible() and p.evaluate('total')==0
 p.locator('#backBtn').click()
 print('PASS five-second countdown, cancel and sample studio without capture',flush=True)
 p.evaluate('cid=100')
 p.locator('[data-room]').click()
 assert p.evaluate('total')==0
 p.evaluate('cid=80;window.multiple=true')
 p.locator('[data-room]').click()
 p.locator('[data-now]').click()
 p.get_by_text('More than one person',exact=False).wait_for();p.get_by_role('button',name='Close',exact=True).click()
 p.evaluate("window.multiple=false;sim.c.fillStyle='#020202';sim.c.fillRect(0,0,640,480)");p.wait_for_timeout(380)
 p.locator('[data-room]').click()
 p.locator('[data-now]').click()
 p.get_by_text('Too dark',exact=False).wait_for();p.get_by_role('button',name='Close',exact=True).click()
 assert not any('metric-' in u or 'depth-worker' in u for _,u in reqs)
 p.evaluate("sim.c.drawImage(img,0,0,640,480)");p.wait_for_timeout(380)
 print('PASS inactive and wrong chat, multi-person, dark image, lazy model',flush=True)
 for damage in ('missing','truncated','corrupt'):
  start_request=len(reqs)
  p.locator('[data-room]').click();p.locator('[data-now]').click()
  p.get_by_text('Room model missing or damaged',exact=False).wait_for()
  assert any(u.endswith('metric-2.bin') for _,u in reqs[start_request:])
  assert not any(u.endswith('.wasm') for _,u in reqs)
  assert p.locator('[data-sample]').is_visible()
  p.get_by_role('button',name='Close',exact=True).click()
  print('PASS',damage,'model part rejected before inference',flush=True)
 damage=None
 p.locator('[data-room]').click();p.locator('[data-now]').click();p.evaluate('cid=current=81')
 p.locator('[aria-label="Agent Eyes room mesh"]').wait_for(state='detached')
 print('PASS active chat changed while processing',flush=True)
 p.evaluate('cid=current=80')
 p.locator('[data-room]').click();p.evaluate('capture=35')
 p.locator('[aria-label="Agent Eyes room mesh"]').wait_for(state='detached')
 print('PASS camera replaced during countdown',flush=True)
 before=p.evaluate('total')
 start_request=len(reqs)
 start=p.evaluate('performance.now()')
 p.locator('[data-room]').click()
 try:
  p.get_by_role('button',name='Save GLB',exact=True).wait_for(timeout=90000)
 except:
  print('PAGE',p.evaluate('document.querySelector("dialog[open]")?.firstElementChild?.shadowRoot?.textContent?.slice(-500)'),errors);raise
 assert p.evaluate('performance.now()')-start>=4950
 assert p.evaluate('total')==before+1
 assert sorted(u.rsplit('/',1)[1] for _,u in reqs[start_request:] if '/metric-' in u)==[f'metric-{i}.bin' for i in range(7)]
 p.wait_for_timeout(330)
 print('PASS mapped a real photo through a generated video stream',p.locator('.dims').inner_text(),p.locator('#coords').inner_text(),flush=True)
 p.locator('[data-cam="Top"]').click();p.wait_for_timeout(250)
 p.get_by_role('button',name='Turn avatar right',exact=True).click()
 with p.expect_download() as down:p.get_by_role('button',name='Save GLB',exact=True).click()
 data=down.value.path().read_bytes()
 doc=json.loads(data[20:20+int.from_bytes(data[12:16],'little')])
 assert doc['scenes'][0]['extras']['pose'][2]==15 and len(doc['skins'][0]['joints'])==53
 assert doc['scenes'][0]['extras']['capture'] and len(doc['images'])==1
 if pose:
  assert p.evaluate('total')==before+1
  delay=max(0,min(1500,int(os.environ.get('DDD_POSE_DELAY_MS',0))))
  p.evaluate('n=>window.delayMs=n',delay)
  if delay:print('Injected pose delivery latency in ms',delay,flush=True)
  assert not any('/mediapipe/' in u for _,u in reqs)
  p.locator('[data-cam="Camera"]').click()
  p.evaluate('''async()=>{
   const jpg=window.subject=new Image();subject.src='/fixture/pose';await jpg.decode();
   window.offset=0;window.sendFrame=()=>{
    sim.c.fillStyle='#222';sim.c.fillRect(0,0,640,480);
    sim.c.drawImage(subject,offset,0,640,480)
   };sendFrame();window.repeat=setInterval(sendFrame,95)
  }''')
  # A failed first import must recover locally without a CDN request.
  p.locator('#track').click()
  p.wait_for_function("document.querySelector('.ddd-motion').dataset.poseStage==='failed'")
  assert p.locator('#track').get_attribute('aria-pressed')=='false'
  assert p.evaluate('active')
  print('PASS unavailable local model releases motion and keeps Agent Eyes ready for retry',flush=True)
  p.locator('#track').click()
  def tracking():
   try:p.get_by_text('Tracking · feet on the floor',exact=True).wait_for(timeout=32000)
   except:
    print('STATUS',p.locator('#guide').inner_text(),p.locator('.ddd-feedback small').all_text_contents(),p.evaluate('studio.metrics()'),flush=True);raise
  tracking()
  print('PASS real MediaPipe loaded on demand and mapped a full pose',flush=True)
  def save_pose(name):
   with p.expect_download(timeout=30000) as exp:p.get_by_role('button',name='Save GLB',exact=True).click(timeout=32000,no_wait_after=True)
   blob=exp.value.path().read_bytes()
   if os.environ.get('DDD_POSE_OUTPUT'):
    folder=Path(os.environ['DDD_POSE_OUTPUT']);(folder/(name+'.glb')).write_bytes(blob)
    p.screenshot(path=str(folder/(name+'.png')))
   return json.loads(blob[20:20+int.from_bytes(blob[12:16],'little')])
  result=save_pose('tracked')
  assert len(result['skins'][0]['joints'])==53 and len(result['images'])==1 and not result.get('animations')
  assert sum(1 for n in result['nodes'][1:53] if sum(abs(x) for x in n.get('rotation',[])[:3])>.1)>6
  assert not any(word in json.dumps(result['scenes']) for word in ('rgba','landmarks','mask','frames'))
  p.evaluate('''async()=>{for(let i=0;i<8;i++){
   offset+=5;await new Promise(r=>setTimeout(r,220))
  }}''')
  before=result['scenes'][0]['extras']['pose'][0]
  p.wait_for_function('''x=>parseFloat(document.querySelector('[aria-label="Agent Eyes room mesh"]').firstElementChild.shadowRoot.querySelector('#coords').textContent.slice(2))>x+.065''',arg=before,timeout=14000)
  updated=save_pose('moved')
  assert updated['scenes'][0]['extras']['pose'][0]>before+.045
  print('PASS moved across visible floor',result['scenes'][0]['extras']['pose'],updated['scenes'][0]['extras']['pose'],flush=True)
  p.locator('#calibrate').click();tracking()
  p.evaluate('window.multiple=true')
  p.get_by_text('Tracking paused · one person at a time',exact=True).wait_for()
  missing=save_pose('missing')
  assert 'rotation' not in missing['nodes'][12]
  p.evaluate('window.multiple=false');tracking()
  p.locator('#track').click()
  assert not p.evaluate("document.querySelector('[data-pipe]').getAttribute('aria-checked')==='true'")
  assert p.evaluate('active')
  print('PASS pose export, recenter, ambiguity, clear, recovery, stop and camera ownership',flush=True)
  p.evaluate('studio.pipe()')
  p.wait_for_function("document.querySelector('.ddd-motion').dataset.poseStage==='tracking'",timeout=30000)
  requested_pipes=sum(1 for m,u in reqs if m=='GET' and 'pose_landmarker_lite.task' in u)
  p.locator('#track').click();tracking()
  assert p.get_by_text('Unlink motion',exact=True).is_visible()
  p.locator('#track').click()
  assert p.evaluate("document.querySelector('[data-pipe]').getAttribute('aria-checked')==='true'")
  assert sum(1 for m,u in reqs if m=='GET' and 'pose_landmarker_lite.task' in u)==requested_pipes
  p.evaluate('studio.haltTracking()')
  print('PASS reused original tracker, no duplicate model, unlink retains original DDD session',flush=True)
  p.locator('#track').click();tracking()
 p.set_viewport_size({'width':390,'height':810});p.locator('[data-cam="3D"]').click();p.wait_for_timeout(320)
 p.locator('#backBtn').click();p.wait_for_timeout(300)
 if pose:
  assert p.evaluate("document.querySelector('[data-pipe]').getAttribute('aria-checked')==='false'")
  p.evaluate('window.delayMs=0')
  p.locator('[data-room]').click();p.locator('[data-sample]').click()
  p.locator('#track').click();tracking()
  assert p.get_by_text('Sample studio',exact=True).is_visible()
  p.locator('#backBtn').click()
  print('PASS real pose in sample studio at phone width',flush=True)
  p.evaluate('clearInterval(repeat);sim.c.drawImage(img,0,0,640,480)')
  print('PASS closing an active mapped room releases its own tracker',flush=True)
 else:assert p.evaluate('total')==before+1
 assert p.evaluate('active') and not errors
 assert all(m in ('GET','HEAD') and u.startswith(url) for m,u in reqs),reqs
 assert p.locator('[data-room]').is_enabled()
 p.locator('[data-room]').click();p.wait_for_timeout(250);p.evaluate('live=false;ctrl.abort()');p.wait_for_timeout(360)
 assert p.locator('[aria-label="Agent Eyes room mesh"]').count()==0
 print('PASS export, top, mobile, no uploads, shutdown, no browser errors',flush=True)
 b.close()
