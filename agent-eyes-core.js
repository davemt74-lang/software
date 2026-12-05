/* Shared VP3/HomeServer presence lifecycle. Track IDs never confer identity. */
(function(root,factory){const api=factory();if(typeof module==='object'&&module.exports)module.exports=api;if(root)root.VP3EyesCore=api;})(typeof window==='object'?window:null,()=>{
  'use strict';
  const vector=v=>Array.isArray(v)&&v.length>=16&&v.length<=2048&&v.every(Number.isFinite);
  function similarity(a,b){
    if(!vector(a)||!vector(b)||a.length!==b.length)return -1;
    const ma=Math.max(...a.map(Math.abs)),mb=Math.max(...b.map(Math.abs));if(!ma||!mb)return -1;
    let dot=0,aa=0,bb=0;for(let i=0;i<a.length;i++){const x=a[i]/ma,y=b[i]/mb;dot+=x*y;aa+=x*x;bb+=y*y;}return Math.max(-1,Math.min(1,dot/Math.sqrt(aa*bb)));
  }
  const validEmbedding=v=>vector(v)&&v.some(value=>value!==0);
  function hasVisualSamples(profile,dimensions=null){
    if(profile?.recognitionEnabled===false||!Array.isArray(profile?.embeddings))return false;
    const counts=new Map();
    for(const embedding of profile.embeddings){
      if(!validEmbedding(embedding)||(dimensions!==null&&embedding.length!==dimensions))continue;
      const count=(counts.get(embedding.length)||0)+1;
      if(count>=3)return true;
      counts.set(embedding.length,count);
    }
    return false;
  }
  function assessMatch(embedding,profiles){
    if(!validEmbedding(embedding))return {person:null,reason:'no-descriptor'};
    const ranked=[];
    for(const profile of profiles||[]){
      if(profile.recognitionEnabled===false||!Array.isArray(profile.embeddings))continue;
      const scores=profile.embeddings.filter(v=>v?.length===embedding.length&&validEmbedding(v))
        .map(v=>similarity(embedding,v)).sort((a,b)=>b-a).slice(0,3);
      if(scores.length===3)ranked.push({id:String(profile.id),name:String(profile.name||'Participant').slice(0,120),
        score:scores.reduce((a,b)=>a+b,0)/3});
    }
    ranked.sort((a,b)=>b.score-a.score);
    const best=ranked[0];
    if(!best)return {person:null,reason:'no-compatible-samples'};
    if(best.score<.65)return {person:null,reason:'unrecognized'};
    if(best.score-(ranked[1]?.score||0)<.06)return {person:null,reason:'ambiguous'};
    return {person:best,reason:'matched'};
  }
  function match(embedding,profiles){return assessMatch(embedding,profiles).person;}
  function box(value){if(!Array.isArray(value)||value.length!==4||value.some(v=>!Number.isFinite(v)||v<0||v>1)||value[2]<=0||value[3]<=0||value[0]+value[2]>1.001||value[1]+value[3]>1.001)return null;return value;}
  const separation=(a,b)=>Math.hypot(a[0]+a[2]/2-b[0]-b[2]/2,a[1]+a[3]/2-b[1]-b[3]/2);
  function create({now=()=>Date.now(),id=()=>crypto.randomUUID(),cooldown=600000}={}){
    const tracks=new Map(),greeted=new Map();let lastGreeting=-Infinity,frame=0,nextNumber=0;
    function update(observations,profiles=[]){
      const at=now(),events=[],rows=[];frame++;
      for(const [key,t] of tracks)if(at-t.seen>=8000){if(t.arrived)events.push(event(t,'departure'));tracks.delete(key);}
      const previousIdentities=new Map([...tracks.values()].map(t=>[t.id,[t.person?.id,t.person?.introduced,t.person?.manual]]));
      const inputs=(Array.isArray(observations)?observations:[]).slice(0,8).filter(o=>o&&box(o.box));
      const edges=[];
      for(const observation of inputs)for(const t of tracks.values()){
        const gap=at-t.seen;if(gap<0||gap>=4500)continue;
        const bounds=observation.box,appearance=similarity(observation.embedding,t.embedding);
        const missed=t.seenFrame!==frame-1;
        if((missed&&appearance<.65)||(validEmbedding(observation.embedding)&&validEmbedding(t.embedding)&&appearance<.65))continue;
        const ratio=bounds[2]*bounds[3]/(t.box[2]*t.box[3]);if(ratio<.4||ratio>2.5)continue;
        const predicted=t.box.slice();for(let axis=0;axis<2;axis++)predicted[axis]+=Math.max(-.18,Math.min(.18,(t.velocity?.[axis]||0)*Math.min(gap,2000)));
        const d=separation(bounds,predicted),limit=.16+Math.min(.06,Math.max(0,gap-1000)*.00002);
        if(d>=limit||separation(bounds,t.box)>=.38)continue;
        edges.push({observation,t,cost:d+(appearance<0?0:(1-appearance)*.12)});
      }
      // Decide the entire frame before mutating tracks. Both ends must have a
      // unique best candidate, so detector ordering cannot steal a track/name.
      const uniqueBest=list=>{list.sort((a,b)=>a.cost-b.cost);return list[0]&&(!list[1]||list[1].cost-list[0].cost>.025)?list[0]:null;};
      const assignments=new Map();
      for(const observation of inputs){const best=uniqueBest(edges.filter(e=>e.observation===observation));if(best&&uniqueBest(edges.filter(e=>e.t===best.t))===best)assignments.set(observation,best.t);}
      for(const observation of inputs){
        const bounds=observation.box,previous=assignments.get(observation);
        const t=previous||{id:id(),number:++nextNumber,first:at,seen:at,box:bounds,arrived:false,person:null,candidate:'',streak:0,greeted:false,rejected:new Set()};
        const gap=at-t.seen;
        t.tracking=previous?(gap>2000||t.seenFrame!==frame-1?'reacquired':'tracked'):'new';
        if(!t.arrived){
          // A slow detector can keep returning the same unique track. A
          // missed observation, rather than elapsed inference time, resets it.
          if(t.lastFrame!==frame-1){t.first=at;t.stableFrames=0;}
          t.lastFrame=frame;
          t.stableFrames++;
        }
        if(previous&&gap>0){t.velocity=[0,1].map(axis=>{const displacement=bounds[axis]+bounds[axis+2]/2-t.box[axis]-t.box[axis+2]/2;const measured=Math.max(-.00035,Math.min(.00035,displacement/gap));return .5*measured+.5*(t.velocity?.[axis]||0);});}
        const assessment=assessMatch(observation.embedding,profiles),matched=assessment.person;
        const person=matched&&!t.rejected.has(matched.id)?matched:null;
        t.reason=matched?(person?'confirming':'dismissed'):assessment.reason;
        if(t.candidate===(person?.id||''))t.streak++;else{t.candidate=person?.id||'';t.streak=1;}
        const introduced=t.introducedId&&profiles.find(p=>String(p.id)===t.introducedId);
        const correction=t.correctedId&&profiles.find(p=>String(p.id)===t.correctedId);
        const resolved=correction?{id:String(correction.id),name:String(correction.name).slice(0,120),manual:true}:t.correctedId===''?null:person&&t.streak>=3?person:introduced?{id:String(introduced.id),name:String(introduced.name).slice(0,120),introduced:true}:null;
        if(t.correctedId==='')t.reason='dismissed';
        t.seen=at;t.seenFrame=frame;t.box=bounds.slice();t.embedding=validEmbedding(observation.embedding)?observation.embedding.slice():null;t.person=resolved;tracks.set(t.id,t);rows.push(t);
        if(!t.arrived&&t.stableFrames>=3&&at-t.first>=3000){t.arrived=true;events.push(event(t,'arrival'));}
      }
      for(const t of tracks.values())if(t.seenFrame!==frame&&t.correctedId!==undefined){
        delete t.correctedId;t.person=null;t.candidate='';t.streak=0;
      }
      // Two tracks claiming one profile are both unidentified.
      const counts=new Map();for(const t of rows)if(t.person)counts.set(t.person.id,(counts.get(t.person.id)||0)+1);
      for(const t of rows)if(t.person&&counts.get(t.person.id)>1){t.person=null;t.reason='duplicate';}
      for(const t of rows){
        const prior=previousIdentities.get(t.id);
        if(t.arrived&&prior&&!events.some(e=>e.track_id===t.id&&e.event_type==='arrival')
          &&(prior[0]!==t.person?.id||prior[1]!==t.person?.introduced||prior[2]!==t.person?.manual))events.push(event(t,'identity_changed'));
      }
      // Publish only the identity established for the complete frame.
      for(const e of events){const t=tracks.get(e.track_id);if(t)Object.assign(e,identity(t));}
      return {rows:rows.map(t=>({track_id:t.id,number:t.number,box:t.box.slice(),tracking_state:t.tracking,match_reason:t.person?'matched':t.reason,...identity(t)})),events};
    }
    function identity(t){return {participant_id:t.person?.id||'',display_name:t.person?.name||'',identity_source:t.person?(t.person.manual?'manual_correction':t.person.introduced?'self_introduction':'local_visual_similarity'):'unidentified',authentication_authority:false};}
    function event(t,type){return {event_id:id(),event_type:type,track_id:t.id,...identity(t)};}
    function greeting(){
      const at=now();if(at-lastGreeting<30000)return null;
      const active=[...tracks.values()].filter(t=>t.arrived&&at-t.seen<2000);
      const t=active.find(t=>!t.greeted&&(!t.person?active.length===1:at-(greeted.get(t.person.id)??-Infinity)>=cooldown));if(!t)return null;
      return {track_id:t.id,text:t.person?`Welcome back, ${t.person.name}.`:'Hello! I’m your VP3 agent. What’s your name? Say “My name is” followed by your name.',...identity(t)};
    }
    function acknowledge(trackId){const t=tracks.get(trackId);if(!t)return null;t.greeted=true;lastGreeting=now();if(t.person)greeted.set(t.person.id,now());return event(t,'greeting');}
    function clear(){const events=[...tracks.values()].filter(t=>t.arrived).map(t=>event(t,'departure'));tracks.clear();nextNumber=0;return events;}
    function introduce(trackId,profile){const t=tracks.get(trackId),active=[...tracks.values()].filter(p=>now()-p.seen<2000);if(!t||active.length!==1||active[0]!==t||!profile?.id||!profile.name)return null;delete t.correctedId;t.introducedId=String(profile.id);t.person={id:String(profile.id),name:String(profile.name).slice(0,120),introduced:true};return event(t,'identity_changed');}
    function reject(trackId){const t=tracks.get(trackId);if(!t)return null;const previous=t.person?.id;if(previous)(t.rejected||(t.rejected=new Set())).add(previous);delete t.correctedId;t.introducedId='';t.person=null;t.candidate='';t.streak=0;t.greeted=true;return event(t,'identity_changed');}
    function correct(trackId,expectedId,profile){
      const t=tracks.get(trackId);
      if(!t||t.seenFrame!==frame||now()-t.seen>=3500||String(t.person?.id||'')!==expectedId)return null;
      const id=String(profile?.id||'');
      if(id&&(!profile.name||[...tracks.values()].some(other=>other!==t&&other.seenFrame===frame&&other.person?.id===id)))return null;
      reject(trackId);t.correctedId=id;t.reason='dismissed';
      if(id)t.person={id,name:String(profile.name).slice(0,120),manual:true};
      return event(t,'identity_changed');
    }
    function keepIdentities(keep){
      const events=[];
      for(const track of tracks.values()){
        if(track.correctedId&&!keep({id:track.correctedId,manual:true}))delete track.correctedId;
        if(track.introducedId&&!keep({id:track.introducedId,introduced:true}))track.introducedId='';
        if(track.candidate&&!keep({id:track.candidate})){track.candidate='';track.streak=0;}
        if(track.person&&!keep(track.person)){
          track.person=null;
          if(track.arrived)events.push(event(track,'identity_changed'));
        }
      }
      return events;
    }
    return {update,greeting,acknowledge,clear,introduce,reject,correct,keepIdentities};
  }
  function introductionName(text,awaiting=false){
    const value=String(text||'').normalize('NFKC').trim();
    const explicit=/^(?:(?:hi|hello|hey)[,!.]?\s+)?(?:my name is|i am|i['’]m|call me|it['’]s|it is)\s+(.+?)[.!]?$/iu.exec(value);
    const name=(explicit?explicit[1]:awaiting?value:'').replace(/[.!]$/u,'').trim();
    if(!name||name.length>80||!/^\p{L}[\p{L}\p{M}'’.-]*(?:\s+\p{L}[\p{L}\p{M}'’.-]*){0,3}$/u.test(name))return '';
    if(/\b(?:yes|no|okay|ok|fine|good|great|thanks|thank|you|hello|hey|stop|listening|recording|help|what|who|where|when|why|how|can|could|would|please|tell|show|doing|looking|going|ready|happy|sorry)\b/iu.test(name))return '';
    return name.replace(/\s+/g,' ');
  }
  function explicitIntroductionName(text){
    const value=String(text||'').normalize('NFKC').trim();
    if(!/^(?:(?:hi|hello|hey)[,!.]?\s+)?(?:my name is|call me)\s+/iu.test(value))return '';
    return introductionName(value);
  }
  const PORTRAIT_INTERVAL=7*24*60*60*1000,MAX_PORTRAITS=12;
  function visualReply(text){
    const value=String(text||'').normalize('NFKC').trim().replace(/[.!?]+$/u,'');
    if(/^(?:no(?: thanks| thank you)?|not now|cancel|do not remember me|don't remember me)$/iu.test(value))return 'decline';
    if(/^(?:yes(?: please)?|yeah|yep|sure|ok(?:ay)?|go ahead|(?:please )?(?:remember me visually|save my local visual samples|recognize me next time|take (?:my |the )?(?:photo|picture)|save (?:my |the )?(?:photos?|pictures?)))$/iu.test(value))return 'accept';
    return '';
  }
  function cleanPortraits(rows){return (Array.isArray(rows)?rows:[]).filter(p=>typeof p?.image==='string'&&p.image.length<=65536&&/^data:image\/jpeg;base64,[A-Za-z0-9+/]+=*$/.test(p.image)&&Number.isFinite(Date.parse(p.captured_at))).map(p=>({image:p.image,captured_at:new Date(p.captured_at).toISOString()})).sort((a,b)=>Date.parse(a.captured_at)-Date.parse(b.captured_at)).slice(-MAX_PORTRAITS);}
  function portraitDue(profile,at=Date.now()){
    if(!profile||profile.recognitionEnabled!==true||profile.portraitRefreshEnabled!==true||!hasVisualSamples(profile))return false;
    const dates=cleanPortraits(profile.portraits).map(p=>Date.parse(p.captured_at));
    const last=Math.max(0,...dates,Number(profile.portraitUpdatedAt)||0);
    return Number.isFinite(at)&&at>=last&&at-last>=PORTRAIT_INTERVAL;
  }
  function refreshMatch(embedding,profiles,id){
    const person=match(embedding,profiles);if(!person||person.id!==String(id)||person.score<.85)return false;
    return !(profiles||[]).some(p=>String(p.id)!==String(id)&&p.recognitionEnabled===true&&p.embeddings?.length>=3&&p.embeddings.reduce((n,v)=>n+similarity(embedding,v),0)/p.embeddings.length>person.score-.1);
  }
  function followPoint(rows,mirrored=true){if(!Array.isArray(rows)||rows.length!==1)return null;const b=box(rows[0].box);if(!b)return null;const x=b[0]+b[2]/2;return {x:mirrored?1-x:x,y:b[1]+b[3]/2};}
  function speakerTrack(rows,speaker,at=Date.now()){
    if(!speaker?.participant_id||!Number.isFinite(speaker.at)||!Number.isFinite(speaker.expires_at)||speaker.at>at||speaker.expires_at<=at||speaker.expires_at-speaker.at>3000)return '';
    const same=(Array.isArray(rows)?rows:[]).filter(r=>r?.participant_id===speaker.participant_id);
    return same.length===1&&same[0].track_id===speaker.track_id?same[0].track_id:'';
  }
  function visualState({state='idle',recording=false}={}){return {state:({processing:'thinking',transcribing:'thinking',starting:'connecting'})[state]||(['listening','thinking','speaking','error','connecting'].includes(state)?state:'idle'),recording:recording===true};}
  return {create,match,assessMatch,similarity,validEmbedding,hasVisualSamples,box,visualState,introductionName,explicitIntroductionName,followPoint,speakerTrack,visualReply,cleanPortraits,portraitDue,refreshMatch,PORTRAIT_INTERVAL,MAX_PORTRAITS};
});
