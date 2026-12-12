(function(root,factory){
  const api=factory();
  if(typeof module==='object'&&module.exports)module.exports=api;
  root.StonefellowStemMasterClockV201=api;
})(typeof globalThis!=='undefined'?globalThis:window,function(){
  'use strict';

  const finite=value=>Number.isFinite(Number(value));
  const cleanRate=value=>Math.max(.25,Math.min(4,finite(value)?Number(value):1));
  const cleanPosition=value=>Math.max(0,finite(value)?Number(value):0);

  function createClock(options={}){
    const audioNow=typeof options.audioNow==='function'?options.audioNow:()=>NaN;
    const fallbackNow=typeof options.fallbackNow==='function'?options.fallbackNow:()=>Date.now()/1000;
    let anchorTimeline=0;
    let anchorClock=0;
    let rate=1;
    let running=false;
    let source='fallback';
    let lastTimeline=0;
    let offsets=[],correction=0,correctFrom=0;
    // One correction per native-speed streaming start. An isolated late track
    // must go through drift recovery, never steer the master clock.
    function observeStreams(errors){
      if(!running||rate!==1||source!=='audio-context'||correction)return false;
      const now=readClock();
      const elapsed=now.time-anchorClock;
      if(now.source!==source||elapsed<.15||elapsed>4)return false;
      const values=errors.filter(Number.isFinite).sort((a,b)=>a-b);
      if(values.length<2||values.length!==errors.length||values.at(-1)-values[0]>.04){
        offsets=[];return false;
      }
      const middle=Math.floor(values.length/2);
      const median=(values[middle]+values[Math.floor((values.length-1)/2)])/2;
      if(Math.abs(median)<.02||Math.abs(median)>.12){offsets=[];return false;}
      if(offsets.length&&Math.abs(median-offsets[0])>.012)offsets=[];
      offsets.push(median);
      if(offsets.length<3)return false;
      correction=offsets.sort((a,b)=>a-b)[1];
      correctFrom=now.time;
      return true;
    }

    const readClock=()=>{
      const audio=Number(audioNow());
      if(finite(audio))return {time:audio,source:'audio-context'};
      return {time:Number(fallbackNow())||0,source:'fallback'};
    };

    const current=()=>{
      if(!running)return anchorTimeline;
      const now=readClock();
      // Never mix two clock epochs during a running transport. AudioContext
      // availability changes are adopted at the next explicit anchor.
      if(now.source!==source)return lastTimeline;
      // Ease in over two seconds so the playhead never jumps backward.
      const blend=Math.min(1,Math.max(0,(now.time-correctFrom)/2));
      lastTimeline=Math.max(0,anchorTimeline+Math.max(0,now.time-anchorClock)*rate+correction*blend);
      return lastTimeline;
    };

    const anchor=(position,nextRate,shouldRun,clockAt=null)=>{
      offsets=[];correction=0;correctFrom=0;
      anchorTimeline=cleanPosition(position);
      rate=cleanRate(nextRate);
      const now=readClock();
      anchorClock=clockAt!==null&&finite(clockAt)?Number(clockAt):now.time;
      source=now.source;
      running=Boolean(shouldRun);
      lastTimeline=anchorTimeline;
      return anchorTimeline;
    };

    return Object.freeze({
      start(position=anchorTimeline,nextRate=rate,clockAt=null){return anchor(position,nextRate,true,clockAt);},
      pause(position=current()){return anchor(position,rate,false);},
      seek(position){return anchor(position,rate,running);},
      setRate(nextRate){return anchor(current(),nextRate,running);},
      current,observeStreams,
      snapshot(){return {position:current(),rate,running,source,anchorClock,anchorTimeline};}
    });
  }

  return Object.freeze({createClock,cleanRate,cleanPosition});
});
