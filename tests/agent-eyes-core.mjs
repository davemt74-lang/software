import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
const root=fs.existsSync('agent-eyes-core.js')?'':'ui/';
const sandbox={window:{}};vm.runInNewContext(fs.readFileSync(root+'agent-eyes-core.js','utf8'),sandbox);
const core=sandbox.window.VP3EyesCore;let checks=0;
const test=(name,fn)=>{fn();checks++;console.log('PASS '+name);};
const v=Array(32).fill(0);v[0]=1;const v2=Array(32).fill(0);v2[1]=1;
const profile={id:'7',name:'David',embeddings:[v,v,v],recognitionEnabled:true};
const observation={box:[.2,.3,.2,.3],embedding:v};
test('finite large vectors do not overflow',()=>assert.ok(core.similarity(Array(32).fill(1e308),Array(32).fill(1e308))>.99));
test('empty / zero / malformed embeddings cannot identify',()=>{for(const bad of [[],[1],Array(32).fill(0),[NaN,...v.slice(1)]])assert.equal(core.match(bad,[profile]),null);});
test('three valid samples required',()=>assert.equal(core.match(v,[{...profile,embeddings:[v,v]}]),null));
test('revoked profile remains unknown',()=>assert.equal(core.match(v,[{...profile,recognitionEnabled:false}]),null));
test('ambiguous profiles cannot choose first match',()=>assert.equal(core.match(v,[profile,{...profile,id:'8'}]),null));
test('match has no authentication flags',()=>{const m=core.match(v,[profile]);assert.equal(m.id,'7');assert.equal(m.authentication_authority,undefined);});
function setup(){let now=100000,id=0;const tracker=core.create({now:()=>now,id:()=>String(++id)});return {tracker,tick:ms=>{now+=ms;}};}
test('arrival waits for stable presence',()=>{const {tracker,tick}=setup();assert.equal(tracker.update([observation],[profile]).events.length,0);tick(1000);tracker.update([observation],[profile]);tick(1000);assert.equal(tracker.update([observation],[profile]).events.length,0);tick(1000);assert.equal(tracker.update([observation],[profile]).events[0].event_type,'arrival');});
test('known arrivals greet automatically once',()=>{const {tracker,tick}=setup();for(let i=0;i<4;i++){tracker.update([observation],[profile]);tick(1000);}const greeting=tracker.greeting();assert.equal(greeting.text,'Welcome back, David.');assert.equal(tracker.acknowledge(greeting.track_id).event_type,'greeting');assert.equal(tracker.greeting(),null);});
test('unknown arrival asks name without inventing profile',()=>{const {tracker,tick}=setup();for(let i=0;i<4;i++){tracker.update([{...observation,embedding:null}],[]);tick(1000);}const g=tracker.greeting();assert.match(g.text,/What’s your name/);assert.equal(g.participant_id,'');assert.equal(g.authentication_authority,false);});
test('multiple unknown people do not get ambiguous name invitation',()=>{const {tracker,tick}=setup();for(let i=0;i<4;i++){tracker.update([observation,{box:[.6,.3,.2,.3]}]);tick(1000);}assert.equal(tracker.greeting(),null);});
test('short detector dropout does not create departure',()=>{const {tracker,tick}=setup();for(let i=0;i<4;i++){tracker.update([observation]);tick(1000);}assert.equal(tracker.update([]).events.length,0);tick(1000);assert.equal(tracker.update([observation]).events.length,0);});
test('departure expires exactly once',()=>{const {tracker,tick}=setup();for(let i=0;i<4;i++){tracker.update([observation]);tick(1000);}tick(8000);assert.equal(tracker.update([]).events.length,1);assert.equal(tracker.update([]).events.length,0);});
test('revocation removes displayed identity on next frame',()=>{const {tracker,tick}=setup();for(let i=0;i<4;i++){tracker.update([observation],[profile]);tick(1000);}const update=tracker.update([observation],[]);assert.equal(update.rows[0].participant_id,'');assert.equal(update.events[0].identity_source,'unidentified');});
test('different appearance cannot inherit old track',()=>{const {tracker,tick}=setup();const first=tracker.update([observation]).rows[0];tick(1000);const second=tracker.update([{...observation,embedding:v2}]).rows[0];assert.notEqual(first.track_id,second.track_id);});
test('duplicate visual profile claims both become unknown',()=>{const {tracker,tick}=setup();let update;for(let i=0;i<4;i++){update=tracker.update([observation,{box:[.6,.3,.2,.3],embedding:v}],[profile]);tick(1000);}assert.ok(update.rows.every(r=>r.participant_id===''));assert.ok(update.events.every(r=>r.participant_id===''));});
test('camera stop clears every track without repeat departure',()=>{const {tracker,tick}=setup();for(let i=0;i<4;i++){tracker.update([observation]);tick(1000);}assert.equal(tracker.clear().length,1);assert.equal(tracker.clear().length,0);assert.equal(tracker.greeting(),null);});
test('malformed boxes rejected',()=>{const {tracker}=setup();assert.equal(tracker.update([{box:[0,0,2,2]},{box:[NaN,0,.2,.2]}]).rows.length,0);});
test('recording remains independent of speech state',()=>{const s=core.visualState({state:'speaking',recording:true});assert.equal(s.state,'speaking');assert.equal(s.recording,true);assert.equal(core.visualState({state:'listening'}).recording,false);});
test('introduction keeps the canonical name without saving visual consent',()=>{const {tracker,tick}=setup();let row;for(let i=0;i<4;i++){row=tracker.update([observation]).rows[0];tick(1000);}const p={id:'17',name:'David',recognitionEnabled:false,embeddings:[]};const event=tracker.introduce(row.track_id,p);assert.equal(event.identity_source,'self_introduction');assert.equal(event.authentication_authority,false);tick(1000);assert.equal(tracker.update([observation],[p]).rows[0].display_name,'David');tick(1000);assert.equal(tracker.update([observation],[]).rows[0].display_name,'');});
test('a different person or expired track cannot inherit an introduced name',()=>{const {tracker,tick}=setup();const row=tracker.update([observation]).rows[0];tracker.introduce(row.track_id,{id:'17',name:'David'});tick(1000);assert.equal(tracker.update([{...observation,embedding:v2}],[{id:'17',name:'David',embeddings:[]}]).rows[0].display_name,'');tick(8000);tracker.update([]);assert.equal(tracker.introduce(row.track_id,{id:'17',name:'David'}),null);});
test('multiple people cannot be bound to a spoken name',()=>{const {tracker}=setup();const rows=tracker.update([observation,{...observation,box:[.6,.2,.2,.2]}]).rows;assert.equal(tracker.introduce(rows[0].track_id,{id:'17',name:'David'}),null);});
test('spoken and typed names accept explicit introductions and a brief answer after a prompt',()=>{assert.equal(core.introductionName('My name is David Evans.'),'David Evans');assert.equal(core.introductionName("I'm María-José O’Neil"),'María-José O’Neil');assert.equal(core.introductionName('David',true),'David');assert.equal(core.introductionName('David',false),'');});
test('questions, controls and ordinary replies cannot become participant names',()=>{for(const text of ['Are you listening?','Stop listening','I am fine','Thank you','What is my name','Tell me the weather','<script>David</script>'])assert.equal(core.introductionName(text,true),'',text);});
test('movement follows mirrored camera coordinates and pauses for ambiguous views',()=>{assert.ok(core.followPoint([{box:[.1,.2,.2,.2]}],true).x>.7);assert.ok(core.followPoint([{box:[.1,.2,.2,.2]}],false).x<.3);assert.equal(core.followPoint([]),null);assert.equal(core.followPoint([{box:[0,0,.2,.2]},{box:[.5,0,.2,.2]}]),null);assert.equal(core.followPoint([{box:[NaN,0,.2,.2]}]),null);});
test('dismissing a visual match prevents immediate reacquisition on that track',()=>{const {tracker,tick}=setup();let row;for(let i=0;i<4;i++){row=tracker.update([observation],[profile]).rows[0];tick(1000);}assert.equal(row.participant_id,'7');tracker.reject(row.track_id);for(let i=0;i<5;i++){row=tracker.update([observation],[profile]).rows[0];tick(1000);assert.equal(row.participant_id,'');}assert.equal(tracker.greeting(),null);});
test('a later camera visit can recognize a profile after an earlier correction',()=>{const {tracker,tick}=setup();let row;for(let i=0;i<4;i++){row=tracker.update([observation],[profile]).rows[0];tick(1000);}tracker.reject(row.track_id);tracker.clear();for(let i=0;i<4;i++){row=tracker.update([observation],[profile]).rows[0];tick(1000);}assert.equal(row.participant_id,'7');});
test('detector order cannot change two established track IDs',()=>{const {tracker,tick}=setup();const other={box:[.55,.3,.2,.3],embedding:v2};const first=tracker.update([observation,other]).rows;tick(900);const rows=tracker.update([other,observation]).rows;assert.equal(rows[0].track_id,first[1].track_id);assert.equal(rows[1].track_id,first[0].track_id);});
test('two observations cannot steal the same previous track',()=>{const {tracker,tick}=setup();const initial=tracker.update([{box:[.3,.3,.1,.2]}]).rows[0];tick(900);const rows=tracker.update([{box:[.29,.3,.1,.2]},{box:[.31,.3,.1,.2]}]).rows;assert.ok(rows.every(r=>r.track_id!==initial.track_id));assert.notEqual(rows[0].track_id,rows[1].track_id);});
test('ambiguous crossing starts fresh tracks without transferring introduced names',()=>{const {tracker,tick}=setup();const first=tracker.update([{box:[.2,.3,.1,.2]}]).rows[0];tracker.introduce(first.track_id,{id:'7',name:'David'});tick(900);tracker.update([{box:[.2,.3,.1,.2]},{box:[.4,.3,.1,.2]}],[{...profile,embeddings:[]}]);tick(900);const rows=tracker.update([{box:[.29,.3,.1,.2]},{box:[.31,.3,.1,.2]}],[{...profile,embeddings:[]}]).rows;assert.ok(rows.every(r=>!r.participant_id));});
test('distinct appearances keep IDs through a crossing',()=>{const {tracker,tick}=setup();const a=x=>({box:[x,.3,.1,.2],embedding:v}),b=x=>({box:[x,.3,.1,.2],embedding:v2});let rows=tracker.update([a(.2),b(.5)]).rows;const ids=rows.map(r=>r.track_id);for(const [x,y] of [[.3,.4],[.4,.3],[.5,.2]]){tick(900);rows=tracker.update([b(y),a(x)]).rows;assert.equal(rows[0].track_id,ids[1]);assert.equal(rows[1].track_id,ids[0]);}});
test('predicted movement keeps an accelerating track within the bounded gate',()=>{const {tracker,tick}=setup();const a=x=>({box:[x,.2,.1,.2],embedding:v});const first=tracker.update([a(.1)]).rows[0];for(const x of [.2,.33,.49]){tick(900);assert.equal(tracker.update([a(x)]).rows[0].track_id,first.track_id);}});
test('persistent duplicate claims explain the ambiguity without repeated identity events',()=>{
 const {tracker,tick}=setup(),both=[observation,{box:[.7,.3,.2,.3],embedding:v}];
 for(let i=0;i<8;i++){
  const frame=tracker.update(both,[profile]);
  if(i>=2)assert.ok(frame.rows.every(row=>row.participant_id===''&&row.match_reason==='duplicate'));
  assert.ok(frame.events.every(e=>e.event_type!=='identity_changed'));tick(900);
 }
});
test('unknown track numbers remain stable when two detections reorder',()=>{
 const {tracker,tick}=setup(),left={box:[.1,.2,.15,.3]},right={box:[.7,.2,.15,.3]};
 const rows=tracker.update([left,right]).rows;tick(900);
 const next=tracker.update([right,left]).rows;
 assert.deepEqual(Array.from(next,r=>r.number),[rows[1].number,rows[0].number]);assert.notEqual(rows[0].number,rows[1].number);
});
test('a missing frame requires matching appearance to reclaim a visit',()=>{
 const {tracker,tick}=setup();const first=tracker.update([observation],[profile]).rows[0];
 tick(900);tracker.update([]);tick(900);
 const row=tracker.update([{box:observation.box}],[profile]).rows[0];assert.notEqual(row.track_id,first.track_id);
 assert.equal(row.participant_id,'');assert.equal(row.match_reason,'no-descriptor');
});
test('per-person correction checks the visible track and expected identity, and ends on loss',()=>{
 const {tracker,tick}=setup(),other={id:'8',name:'Jamie',recognitionEnabled:false,embeddings:[]};
 const original=JSON.stringify([profile,other]);let row;
 for(let i=0;i<4;i++){row=tracker.update([observation],[profile,other]).rows[0];tick(900);}
 assert.equal(tracker.correct(row.track_id,'wrong',other),null);
 const changed=tracker.correct(row.track_id,'7',other);assert.equal(changed.identity_source,'manual_correction');
 assert.equal(changed.authentication_authority,false);tick(900);
 assert.equal(tracker.update([observation],[profile,other]).rows[0].participant_id,'8');
 tracker.update([]);assert.equal(tracker.correct(row.track_id,'8',profile),null);tick(900);
 assert.notEqual(tracker.update([observation],[profile,other]).rows[0].participant_id,'8');
 assert.equal(JSON.stringify([profile,other]),original);
});
test('brief detector gaps reacquire the same visit without duplicate arrival',()=>{const {tracker,tick}=setup();let row;for(let i=0;i<5;i++){row=tracker.update([observation],[profile]).rows[0];tick(900);}tracker.update([]);tick(2300);const update=tracker.update([observation],[profile]);assert.equal(update.rows[0].track_id,row.track_id);assert.equal(update.rows[0].tracking_state,'reacquired');assert.equal(update.events.length,0);});
test('a long dropout starts a new track and cannot inherit an introduced identity',()=>{const {tracker,tick}=setup();const row=tracker.update([observation]).rows[0];tracker.introduce(row.track_id,{id:'7',name:'David'});tick(4500);const next=tracker.update([observation],[{...profile,embeddings:[]}]).rows[0];assert.notEqual(next.track_id,row.track_id);assert.equal(next.participant_id,'');});
test('large size changes cannot transfer a track',()=>{const {tracker,tick}=setup();const old=tracker.update([{box:[.2,.2,.05,.05]}]).rows[0];tick(900);assert.notEqual(tracker.update([{box:[.15,.15,.2,.2]}]).rows[0].track_id,old.track_id);});
test('caller mutation cannot move a stored track',()=>{const {tracker,tick}=setup();const row=tracker.update([observation]).rows[0];row.box[0]=.7;tick(900);assert.equal(tracker.update([observation]).rows[0].track_id,row.track_id);});
test('null observations are safely ignored',()=>assert.equal(setup().tracker.update([null,undefined,{}]).rows.length,0));
test('speaker highlight requires one current matching track',()=>{const rows=[{track_id:'a',participant_id:'7'},{track_id:'b',participant_id:'8'}],speaker={participant_id:'7',track_id:'a',at:1000,expires_at:4000};assert.equal(core.speakerTrack(rows,speaker,1200),'a');assert.equal(core.speakerTrack([...rows,{track_id:'c',participant_id:'7'}],speaker,1200),'');assert.equal(core.speakerTrack([{...rows[0],track_id:'new'}],speaker,1200),'');});
test('expired, future, malformed and oversized speaker windows cannot highlight',()=>{const rows=[{track_id:'a',participant_id:'7'}],s={participant_id:'7',track_id:'a',at:1000,expires_at:4000};for(const [value,at] of [[s,4000],[s,999],[{...s,expires_at:4001},1200],[{...s,at:NaN},1200],[null,1200]])assert.equal(core.speakerTrack(rows,value,at),'');});
test('an unnamed face is never assigned the off-camera voice identity',()=>assert.equal(core.speakerTrack([{track_id:'a',participant_id:''}],{participant_id:'7',track_id:'a',at:1000,expires_at:4000},1200),''));
test('photo consent replies do not consume unrelated requests',()=>{for(const text of ['Yes!','yes please','remember me visually','Take my photo.'])assert.equal(core.visualReply(text),'accept');for(const text of ['No thanks','not now','cancel'])assert.equal(core.visualReply(text),'decline');for(const text of ['Yes add pizza dough','What photos do you have?','My name is David'])assert.equal(core.visualReply(text),'');});
test('periodic photos require separate opt-in and a full week since the latest save',()=>{const at=Date.parse('2026-11-01T12:00:00Z'),p={...profile,portraitRefreshEnabled:true,portraitUpdatedAt:at-core.PORTRAIT_INTERVAL,portraits:[]};assert.equal(core.portraitDue(p,at),true);assert.equal(core.portraitDue({...p,portraitUpdatedAt:at-1},at),false);assert.equal(core.portraitDue({...p,portraitRefreshEnabled:false},at),false);assert.equal(core.portraitDue({...p,recognitionEnabled:false},at),false);assert.equal(core.portraitDue({...p,portraitUpdatedAt:at+1},at),false);});
test('photo refresh requires a stronger unique match than provisional identification',()=>{const weaker=v.map((x,i)=>i===0?.8:i===1?.6:0);assert.ok(core.match(weaker,[profile]));assert.equal(core.refreshMatch(weaker,[profile],'7'),false);assert.equal(core.refreshMatch(v,[profile],'7'),true);assert.equal(core.refreshMatch(v,[profile,{...profile,id:'8'}],'7'),false);assert.equal(core.refreshMatch(v,[{...profile,recognitionEnabled:false}],'7'),false);});
test('gallery keeps a bounded dated history and rejects malformed images',()=>{const rows=Array.from({length:20},(_,i)=>({image:'data:image/jpeg;base64,/9j/2Q==',captured_at:new Date(1760000000000+i*1000).toISOString()}));const clean=core.cleanPortraits([...rows,{image:'https://example.test/photo',captured_at:rows[0].captured_at},{image:rows[0].image,captured_at:'invalid'}]);assert.equal(clean.length,12);assert.equal(clean[0].captured_at,rows[8].captured_at);assert.equal(clean.at(-1).captured_at,rows[19].captured_at);});
console.log(`AGENT_EYES_CORE=PASS (${checks} cases)`);
