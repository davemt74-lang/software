// Silent side tap. Keep the stereo master only for this listening pass and
// accumulate post-insert stem power without retaining individual recordings.
class StemMixMeter extends AudioWorkletProcessor {
  constructor({processorOptions:{limit,count}}){
    super();
    this.n=0;this.running=false;this.done=false;
    this.left=new Float32Array(limit);this.right=new Float32Array(limit);
    this.energy=new Float64Array(count);
    this.port.onmessage=({data})=>{
      if(data==='start')this.running=true;
      if(data==='stop')this.finish();
    };
  }
  finish(){
    if(this.done)return;
    this.done=true;
    const {left,right,n,energy}=this;
    this.port.postMessage({left,right,n,energy},[left.buffer,right.buffer]);
  }
  process(inputs,outputs){
    if(this.done)return false;
    if(!this.running)return true;
    const frames=Math.min(outputs[0][0].length,this.left.length-this.n);
    const [l,r=l]=inputs[0];
    for(let i=0;i<frames;i++){
      this.left[this.n+i]=l?.[i]??0;this.right[this.n+i]=r?.[i]??0;
    }
    for(let j=1;j<inputs.length;j++){
      const channels=inputs[j];
      let total=0;
      for(const plane of channels)for(let i=0;i<frames;i++)total+=plane[i]*plane[i];
      if(channels.length)this.energy[j-1]+=total/channels.length;
    }
    this.n+=frames;
    if(this.n===this.left.length)this.finish();
    return !this.done;
  }
}
registerProcessor('vp3-stem-mix-meter',StemMixMeter);
