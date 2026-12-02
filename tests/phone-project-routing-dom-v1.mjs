import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
import {createHash} from 'node:crypto';
const {JSDOM}=createRequire(import.meta.url)(process.env.VP3_DOM_MODULE||'jsdom');
const read=name=>readFileSync(new URL('../'+name,import.meta.url),'utf8');
const clone=value=>JSON.parse(JSON.stringify(value));
const drain=()=>new Promise(resolve=>setImmediate(resolve));
const clip=(id,source=1,start=0)=>({id,source_kind:'asset',source_id:source,media_type:'photo',title:'Photo '+source,start,duration:5,
  trim_start:0,trim_end:0,volume:1,muted:false,opacity:1,fade_in:0,fade_out:0,lane:0,locked:false,lane_volume:1,lane_muted:false,lane_solo:false,order:0});
const asset=(id,managed=false)=>({id,title:'Photo '+id,media_type:'photo',mime_type:'image/png',source:'phone_companion',url:'/media/'+id,available:true,
  phone_project_routing_v1:managed?{managed:true,project_id:1,state:'timeline_added'}:null});

function editor(){
  const dom=new JSDOM(read('video-editor.php').replace(/<\?[\s\S]*?\?>/g,''),{url:'https://vp3.test/video-editor.php?project=1',runScripts:'outside-only',pretendToBeVisual:true});
  const w=dom.window,d=w.document;w.confirm=()=>true;w.matchMedia=()=>({matches:false});
  for(const method of ['pause','load'])w.HTMLMediaElement.prototype[method]=function(){};
  w.HTMLMediaElement.prototype.play=async()=>{};w.HTMLMediaElement.prototype.canPlayType=()=> 'probably';
  d.getElementById('videoProjectTitle').value='Field';d.getElementById('videoProjectWidth').value='1920';d.getElementById('videoProjectHeight').value='1080';d.getElementById('videoProjectFps').value='30';
  d.querySelector('.video-media-filters').innerHTML=['all','photo','video','audio'].map(kind=>`<button data-media-filter="${kind}">${kind}<span data-media-count="${kind}"></span></button>`).join('');
  let version=0,listed=[asset(1)],nextSave=null;
  const hash=()=>createHash('sha256').update(String(++version)).digest('hex');
  const projects=new Map([[1,{project_id:1,title:'Field',settings:{width:1920,height:1080,fps:30},timeline:[clip('manual')],revision:hash()}]]);
  const calls=[];
  w.fetch=async(_url,options={})=>{
    if(!options.method)return {ok:true,status:200,json:async()=>({ok:true,assets:clone(listed)})};
    const input=JSON.parse(options.body);calls.push(clone(input));
    if(input.action==='read'){
      const project=projects.get(input.project_id);
      return {ok:!!project,status:project?200:404,json:async()=>project?{ok:true,project:clone(project),project_media:project.timeline.filter(c=>c.id.startsWith('phone-')).map(c=>({asset_id:c.source_id,clip_id:c.id,state:'timeline_added'}))}:{ok:false}};
    }
    if(input.action==='save'){
      if(nextSave){const action=nextSave;nextSave=null;await action();}
      let id=input.project_id;const previous=projects.get(id);
      if(id&&previous?.revision!==input.expected_revision)return {ok:false,status:409,json:async()=>({ok:false,code:'project_conflict',project:clone(previous)})};
      if(!id)id=Math.max(...projects.keys())+1;
      const project={project_id:id,title:input.title,settings:{width:input.width,height:input.height,fps:input.fps},timeline:clone(input.timeline),revision:hash()};
      projects.set(id,project);
      return {ok:true,status:200,json:async()=>({ok:true,project_id:id,project:clone(project)})};
    }
    throw Error('Unexpected editor request '+input.action);
  };
  w.STONEFELLOW_VIDEO_EDITOR={userId:1,projectId:1,projectRevision:projects.get(1).revision,projectMedia:[],timeline:[clip('manual')],assets:[asset(1)],tracks:[],saveEndpoint:'/project',mediaEndpoint:'/media',csrfToken:'fixture'};
  w.eval(read('video-project-sync-v1.js'));w.eval(read('video-editor.js'));
  return {w,d,bridge:w.StonefellowVideoEditor,calls,projects,
    append:(id=2)=>{const p=projects.get(1);p.timeline.push({...clip('phone-'+String(id).repeat(32),id,p.timeline.length*5),order:p.timeline.length});p.revision=hash();listed.push(asset(id,true));},
    change:fields=>{Object.assign(projects.get(1),clone(fields));projects.get(1).revision=hash();},
    nextSave:fn=>{nextSave=fn;},close:()=>w.close()};
}

{
  const f=editor();f.d.getElementById('videoAutoAdd').click();f.append();
  await f.bridge.refreshMedia();
  assert.equal(f.bridge.getState().clips.length,2,'an open editor loads the phone clip already appended by the server');
  await f.bridge.refreshMedia();assert.equal(f.bridge.getState().clips.length,2,'local auto-add cannot duplicate a routed clip');
  f.d.getElementById('videoLibraryScope').value='project';f.d.getElementById('videoLibraryScope').dispatchEvent(new f.w.Event('change'));
  assert.equal(f.d.querySelectorAll('[data-preview-asset]').length,2,'Project media includes existing timeline sources and new routed media');
  f.close();
}
{
  const f=editor();await f.bridge.executeCommands([{type:'trim',clip_id:'manual',duration:8}]);f.append();
  await f.bridge.syncProject();let state=f.bridge.getState();
  assert.equal(state.clips[0].duration,8,'a local trim survives the incoming project update');
  assert.equal(state.clips[1].start,8,'incoming phone media follows the locally edited visual tail');
  assert.equal(f.bridge.getSaveStatus(),'ready');assert.equal(f.bridge.hasUnsavedChanges(),true);
  assert.equal(await f.bridge.saveProject(),true);assert.equal(f.projects.get(1).timeline[0].duration,8);
  assert.equal(f.projects.get(1).timeline[1].start,8);assert.equal(f.bridge.hasUnsavedChanges(),false);f.close();
}
{
  const f=editor();await f.bridge.executeCommands([{type:'trim',clip_id:'manual',duration:7}]);
  f.nextSave(()=>f.append());
  assert.equal(await f.bridge.saveProject(),true,'a phone arrival between reads and saves is merged and retried once');
  assert.equal(f.calls.filter(c=>c.action==='save').length,2);assert.equal(f.projects.get(1).timeline.length,2);f.close();
}
{
  const f=editor();f.d.getElementById('videoProjectTitle').value='My unsaved title';f.change({title:'Other tab title'});
  assert.equal(await f.bridge.saveProject(),false);assert.equal(f.bridge.getSaveStatus(),'conflict');
  assert.equal(f.d.getElementById('videoProjectConflict').hidden,false);
  assert.equal(f.d.getElementById('videoProjectTitle').value,'My unsaved title');assert.equal(f.projects.get(1).title,'Other tab title');
  const before=f.calls.length;assert.equal(await f.bridge.saveProject(),false);assert.equal(f.calls.length,before,'conflict pauses repeated autosave writes');
  assert.equal(await f.bridge.saveProject(true),true);assert.equal(f.bridge.getProjectId(),2);assert.equal(f.projects.get(2).title,'My unsaved title');
  assert.equal(f.projects.get(1).title,'Other tab title');assert.equal(f.d.getElementById('videoProjectConflict').hidden,true);f.close();
}
{
  const f=editor();f.d.getElementById('videoProjectTitle').value='Local';f.change({title:'Saved elsewhere'});
  await f.bridge.saveProject();f.d.getElementById('videoLoadSaved').click();
  assert.equal(f.d.getElementById('videoProjectTitle').value,'Saved elsewhere');assert.equal(f.bridge.hasUnsavedChanges(),false);f.close();
}
{
  const f=editor();let release;f.nextSave(()=>new Promise(resolve=>{release=resolve;}));
  f.d.getElementById('videoProjectTitle').value='First edit';const saving=f.bridge.saveProject();await drain();
  f.d.getElementById('videoProjectTitle').value='Typed while saving';release();await saving;
  assert.equal(f.projects.get(1).title,'First edit');assert.equal(f.d.getElementById('videoProjectTitle').value,'Typed while saving');
  assert.equal(f.bridge.hasUnsavedChanges(),true,'edits made during an in-flight save remain pending');f.close();
}
console.log('PASS canonical editor project refresh, routed-media deduplication, safe arrival merging, save conflicts, copy/reload and in-flight edits');
