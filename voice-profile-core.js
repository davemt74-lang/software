export const VOICE_FEATURE_VERSION='tracky-acoustic-v2';
export const VOICE_MATCH_THRESHOLD=0.945;
export const VOICE_MATCH_MARGIN=0.045;
export const VOICE_PROFILE_MIN_SAMPLES=3;
export const VOICE_PROFILE_MAX_SAMPLES=5;

const FREQUENCIES=[120,180,260,360,500,700,950,1300,1750,2350,3150,4200,5500,6800];

// Add detail in the pitch and lower formant bands. Keep the original
// descriptor first so saved local profiles can still be compared.
const DETAIL=[80,100,140,160,205,230,290,320,410,565,805,1120,1450,1980,2750,3650];
function finite(value){return Number.isFinite(Number(value));}
export function validVoiceEmbedding(value,length=null){
  return Array.isArray(value)&&value.length>=16&&value.length<=64
    &&(length===null||value.length===length)&&value.every(finite);
}
export function normalizeVoiceEmbedding(value){
  if(!Array.isArray(value))return null;
  const vector=value.map(Number);
  if(!vector.length||vector.some(v=>!Number.isFinite(v)))return null;
  const norm=Math.sqrt(vector.reduce((sum,v)=>sum+v*v,0));
  if(!Number.isFinite(norm)||norm<1e-9)return null;
  return vector.map(v=>v/norm);
}
export function voiceCosine(a,b){
  if(!validVoiceEmbedding(a)||!validVoiceEmbedding(b,a.length))return -1;
  let dot=0,aa=0,bb=0;
  for(let i=0;i<a.length;i++){dot+=a[i]*b[i];aa+=a[i]*a[i];bb+=b[i]*b[i];}
  if(aa<=0||bb<=0)return -1;
  return Math.max(-1,Math.min(1,dot/Math.sqrt(aa*bb)));
}
const WINDOW=Float32Array.from({length:512},(_,i)=>.54-.46*Math.cos(2*Math.PI*i/511));
function goertzel(samples,start,length,rate,frequency){
  const omega=2*Math.PI*frequency/rate,coeff=2*Math.cos(omega);
  let s0=0,s1=0,s2=0;
  for(let i=0;i<length;i++){
    s0=samples[start+i]*WINDOW[i]+coeff*s1-s2;s2=s1;s1=s0;
  }
  return Math.max(1e-12,s1*s1+s2*s2-coeff*s1*s2);
}
function frameFeatures(samples,start,size,rate){
  let energy=0,zcr=0,last=samples[start];
  for(let i=0;i<size;i++){
    const value=samples[start+i];energy+=value*value;
    if(i&&((value>=0)!==(last>=0)))zcr+=1;last=value;
  }
  const rms=Math.sqrt(energy/size);
  if(rms<0.022)return null;
  const logs=FREQUENCIES.filter(f=>f<rate*0.47).map(f=>Math.log1p(goertzel(samples,start,size,rate,f)));
  const mean=logs.reduce((a,b)=>a+b,0)/logs.length;
  const centered=logs.map(v=>v-mean);
  centered.push(Math.log1p(rms*100),zcr/size);
  const detail=DETAIL.map(f=>Math.log1p(goertzel(samples,start,size,rate,f)));
  const base=detail.reduce((a,b)=>a+b,0)/detail.length;
  return centered.concat(detail.map(v=>v-base));
}
// The microphone filter limits the input band to 7.6 kHz. Use a 32 ms
// analysis window at every hardware rate. A fixed 512 native samples at
// 48 kHz only sees 10.7 ms and blurs neighbouring low-frequency bands.
function analysisPcm(samples,sampleRate){
  const stride=sampleRate/16000;
  const output=new Float32Array(Math.min(192000,Math.floor(samples.length/stride)));
  let power=0;
  for(let i=0;i<output.length;i++){
    const position=i*stride,whole=Math.floor(position),fraction=position-whole;
    const v=samples[whole]*(1-fraction)+(samples[whole+1]??samples[whole])*fraction;
    output[i]=v;power+=v*v;
  }
  // Match speech shape independently of microphone gain, without amplifying silence.
  const rms=Math.sqrt(power/output.length);
  if(!Number.isFinite(rms)||rms<.006)return new Float32Array(0);
  const gain=.06/rms;
  for(let i=0;i<output.length;i++)output[i]*=gain;
  return output;
}
export function voiceEmbeddingFromPcm(input,sampleRate=16000){
  if(!input?.length||!Number.isFinite(sampleRate)||sampleRate<8000||sampleRate>96000)return null;
  const samples=analysisPcm(input||[],sampleRate);
  sampleRate=16000;
  if(samples.length<Math.round(sampleRate*0.45))return null;
  const maxSamples=Math.min(samples.length,Math.round(sampleRate*12));
  const size=512;
  if(maxSamples<size*3)return null;
  const span=maxSamples-size;
  const targetFrames=96;
  const step=Math.max(1,Math.floor(span/Math.max(1,targetFrames-1)));
  const frames=[];
  for(let start=0;start+size<=maxSamples&&frames.length<targetFrames;start+=step){
    const features=frameFeatures(samples,start,size,sampleRate);
    if(features)frames.push(features);
  }
  if(frames.length<4)return null;
  const width=frames[0].length;
  const means=new Array(width).fill(0);
  for(const row of frames)for(let i=0;i<width;i++)means[i]+=row[i]/frames.length;
  const deviations=new Array(width).fill(0);
  for(const row of frames)for(let i=0;i<width;i++){
    const delta=row[i]-means[i];deviations[i]+=delta*delta/frames.length;
  }
  const sd=deviations.map(Math.sqrt);
  const vector=[...means.slice(0,16),...sd.slice(0,16),...means.slice(16),...sd.slice(16)];
  return normalizeVoiceEmbedding(vector);
}
export function robustVoiceSimilarity(embedding,references,topK=3){
  const scores=(references||[]).filter(v=>validVoiceEmbedding(v,embedding?.length))
    .map(v=>voiceCosine(embedding,v)).filter(Number.isFinite).sort((a,b)=>b-a);
  if(!scores.length)return -1;
  const count=Math.min(Math.max(1,topK),scores.length);
  return scores.slice(0,count).reduce((a,b)=>a+b,0)/count;
}
// Tight groups of enrollment samples are evidence that this speaker is
// more consistent than the generic floor. A noisy enrollment must never
// lower the minimum or let a single outlier define the speaker.
function requiredSimilarity(references,floor){
  const pairs=[];
  for(let i=0;i<references.length;i++)for(let j=0;j<i;j++)pairs.push(voiceCosine(references[i],references[j]));
  if(!pairs.length)return floor;
  pairs.sort((a,b)=>a-b);
  const typical=pairs[Math.floor(pairs.length/2)];
  return Math.max(floor,Math.min(.975,typical-.025));
}
export function bestVoiceParticipantMatch(
  embedding,participants,threshold=VOICE_MATCH_THRESHOLD,minMargin=VOICE_MATCH_MARGIN,minSamples=VOICE_PROFILE_MIN_SAMPLES
){
  if(!validVoiceEmbedding(embedding))return {matched:false,participant:null,similarity:0,secondSimilarity:0,margin:0,ambiguous:false};
  const candidates=[];
  for(const participant of participants||[]){
    if(participant?.voiceRecognitionEnabled!==true||participant?.voiceProfileReady!==true)continue;
    const saved=(participant.voiceEmbeddings||[]).slice(-VOICE_PROFILE_MAX_SAMPLES);
    let probe=embedding,references=saved.filter(v=>validVoiceEmbedding(v,embedding.length));
    // Older saved voices have only the original 32 coefficients. Never
    // pad them with guessed data or mix versions to reach the sample count.
    const legacy=references.length<minSamples&&embedding.length===64;
    if(legacy){
      probe=embedding.slice(0,32);
      references=saved.filter(v=>validVoiceEmbedding(v,32));
    }
    if(references.length<minSamples)continue;
    const minimum=requiredSimilarity(references,legacy?Math.max(.96,threshold):threshold);
    candidates.push({participant,minimum,similarity:robustVoiceSimilarity(probe,references)});
  }
  candidates.sort((a,b)=>b.similarity-a.similarity);
  const best=candidates[0]||null,second=candidates[1]||null;
  const secondSimilarity=second?.similarity||0;
  const margin=best?best.similarity-secondSimilarity:0;
  const matched=Boolean(best&&best.similarity>=best.minimum&&margin>=minMargin);
  return {matched,participant:matched?best.participant:null,similarity:best?.similarity||0,
    secondSimilarity,margin,ambiguous:Boolean(best&&best.similarity>=best.minimum&&margin<minMargin)};
}
