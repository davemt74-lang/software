import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';

const {stats,compare,plan,process:render,listen,encode,verify,readiness,interPeak}=
  createRequire(import.meta.url)('../admin/stem-master-engine.js');
const n=48000;
const tone=(hz,peak=.2,phi=0)=>Float32Array.from({length:n},(_,i)=>peak*Math.sin(Math.PI*hz*i/24000+phi));
const low=tone(80),high=tone(4200),mono=tone(1000),opp=mono.map(x=>-x);
const pair=[low.map((x,i)=>x+mono[i]),high.map((x,i)=>x+mono[i])];
const original=pair.map(a=>a.slice()),m=stats(pair),mid=stats([mono]),cancel=stats([mono,opp]);
const gap=new Float32Array(n*4);gap.set(mono);gap.set(mono,n*3);gap[n*3+24000]=1;
const issue=stats([gap]);
const near=(a,b,eps=.04)=>Math.abs(a-b)<=eps;
const cases=[];
function pass(label,ok){assert.ok(ok,label);cases.push(label);}
function group(i){
  assert.equal(cases.length,10);
  console.log('PHASE10_'+i+'='+JSON.stringify(cases.splice(0)));
}

const base=plan(m,null),voice=plan(m,null,{},'vocal'),hit=plan(m,null,{},'impact');
pass('The full pass locates a late overload and includes the last frame',
  issue.firstAt===3.5&&issue.duration===4&&issue.frames===n*4&&issue.peak===0);
const priority=plan(issue,null).steps;
pass('Clipping and two seconds of silence take priority over tone and gain',
  priority[0][0]==='Review clipping'&&priority[1][0]==='Check silence'&&issue.longestQuiet===2);
const monoPlan=plan(cancel,null);
pass('Phase cancellation calls for a mono check and a narrower image',
  monoPlan.steps[0][0]==='Check mono'&&monoPlan.options.every(x=>x.width<1));
pass('A vocal goal adds presence to each proposed version',
  voice.options.every((x,i)=>x.eq[3]>base.options[i].eq[3]));
pass('Preserving dynamics limits compression and targets less loudness than impact',
  base.options.every((x,i)=>x.ratio<=1.4&&x.target<hit.options[i].target)&&base.options[2].ratio<hit.options[2].ratio);
const tuned=plan(m,null,{preferred:2,headroom:2.7,density:.15},'impact');
pass('Personal headroom and density shape only the preferred recipe',
  tuned.suggested===2&&tuned.options[2].ceiling===-2.7&&tuned.options[2].ratio>hit.options[2].ratio&&
  tuned.options[0].ceiling===hit.options[0].ceiling&&tuned.options.filter(x=>x.recommended).length===1);
const versions=base.options.map(x=>render(pair,m,x).out);
const bytes=versions.map(x=>Buffer.from(encode(x)));
pass('Open, Balanced and Forward yield three different full-length renders',
  bytes.every((b,i)=>b.length===n*4+44&&bytes.every((c,j)=>i===j||!b.equals(c))));
assert.deepEqual(original,pair);
assert.deepEqual(render(pair,m,base.options[1]).out,versions[1]);
pass('Repeated renders are deterministic and preserve both source channels',versions.every(x=>x[0]!==pair[0]&&x[1]!==pair[1]));
const over=render([gap],issue,hit.options[2]);
pass('Output peak protection takes precedence over the loudness goal',stats(over.out).estimated<=hit.options[2].ceiling);
assert.throws(()=>stats([new Float32Array(n)]),/loudness/);
assert.throws(()=>stats([mono.slice(0,19199)]),/six minutes/);
assert.throws(()=>stats([mono,low,high]),/stereo/);
assert.throws(()=>stats([mono,low.subarray(1)]),/stereo/);
assert.throws(()=>stats([mono.with(0,NaN)]),/Invalid audio/);
assert.throws(()=>plan(m,null,{},'invalid'),/goal/);
pass('Invalid, silent, mismatched, short and multichannel sources are rejected',stats([mono.slice(0,19200)]).frames===19200);
group(1);

const half=stats([mono.map(x=>x*.5)]),diff=compare(mid,half);
pass('An identical comparison has zero difference on every measure',compare(m,m).length===9&&compare(m,m).every(x=>x.delta===0));
pass('Doubling amplitude raises measured loudness by about 6.02 LU',near(diff[0].delta,6.02)&&diff[0].reference===half.lufs);
pass('Crest factor stays constant under gain and changes with transient content',
  near(diff[1].delta,0)&&compare(issue,mid)[1].delta>10);
pass('Side energy distinguishes centered, wide and opposite-phase material',
  mid.width===0&&m.width>0&&m.width<100&&compare(cancel,mid)[2].delta===100);
pass('Peak differences retain direction and the dBFS unit',near(compare(half,mid)[3].delta,-6.02)&&diff[3].unit==='dBFS');
const bands=[70,250,1000,3200,10500].map(hz=>stats([tone(hz)]));
pass('Five measured tones land in their corresponding frequency bands',bands.every((x,i)=>x.bands[i]>98));
pass('Band differences use song minus reference and preserve opposite-phase energy',
  compare(bands[0],bands[4])[4].delta>98&&compare(bands[0],bands[4])[8].delta< -98&&cancel.bands[2]===mid.bands[2]);
const brighter=plan(bands[0],bands[4]).options[1];
pass('A brighter reference gently cuts bass and lifts air within the EQ limits',
  brighter.eq[0]<0&&brighter.eq[4]>0&&brighter.eq.every(x=>Math.abs(x)<=2.5));
pass('Extreme width differences are bounded and cancellation protection wins',
  plan(mid,cancel).options[2].width===1.12&&plan(cancel,mid).options[2].width===.78&&plan(m,mid).options[2].width>=.85);
const before=JSON.stringify(m);
pass('Reference loudness is bounded at both ends and preserves source measurements',
  plan(m,stats([tone(1000,.9)])).options[1].target===-11&&plan(m,stats([tone(1000,.002)])).options[1].target===-20&&JSON.stringify(m)===before);
group(2);

const output=Object.fromEntries(['monitors','car','phone','earbuds','mono'].map(k=>[k,listen(pair,k)]));
assert.deepEqual(output.monitors,pair);
pass('Monitor playback preserves the stereo samples on separate buffers',output.monitors[0]!==pair[0]&&output.monitors[1]!==pair[1]);
assert.deepEqual(output.mono[0],output.mono[1]);
pass('Mono uses the mean of the two channels',output.mono[0].every((x,i)=>near(x,(pair[0][i]+pair[1][i])/2,1e-7)));
pass('Opposite-phase material cancels during mono and phone playback',
  ['mono','phone'].every(k=>listen([mono,opp],k).every(x=>x.every(v=>v===0))));
const peak=(x,k)=>stats(listen([x],k)).lufs-stats([x]).lufs;
pass('The phone speaker simulation attenuates deep bass and the highest frequencies',peak(low,'phone')< -20&&peak(tone(15000),'phone')< -8);
pass('Car playback emphasizes bass and softens low mids',peak(low,'car')>3&&peak(tone(340),'car')< -1);
pass('Earbud playback adds presence while retaining left and right separation',
  peak(high,'earbuds')>2&&stats(output.earbuds).width>0);
pass('All five listening paths have distinct audio and unchanged duration',
  new Set(Object.values(output).map(x=>stats(x).lufs)).size===5&&Object.values(output).every(x=>x.every(y=>y.length===n)));
pass('Level matching applies the requested attenuation and never adds gain',
  near(stats(listen(pair,'monitors',-4)).lufs,m.lufs-4)&&stats(listen(pair,'monitors',6)).peak===m.peak);
pass('Output protection controls peaks after the car bass boost',interPeak(listen([tone(85,.99)],'car')[0])<=.99901);
assert.throws(()=>listen(pair,'unknown'),/Unknown/);assert.deepEqual(pair,original);
pass('Unsupported modes fail and playback leaves the render source unchanged',Buffer.from(encode(versions[0])).equals(bytes[0]));
group(3);

const wav=encode(versions[1]),report=verify(wav,n),opt=base.options[1];
const checks=(x,y=opt,z=m)=>Object.fromEntries(readiness(x,y,z).map(r=>[r.label,r.state]));
const approved=checks(report);
pass('A verified WAV reports all eight checks on decoded stereo PCM',
  Object.keys(approved).length===8&&approved['WAV integrity']==='pass'&&report.frames===n&&report.channels===2&&near(report.lufs,stats(versions[1]).lufs,.01));
for(const pos of [0,4,8,12,16,20,22,24,28,32,34,36,40]){
  const corrupt=wav.slice(0);new Uint8Array(corrupt)[pos]^=1;
  assert.throws(()=>verify(corrupt,n),/integrity/);
}
assert.throws(()=>verify(wav.slice(0,-4),n),/integrity/);
assert.throws(()=>verify(wav,n+1),/integrity/);
pass('Corrupt headers, missing frames and unexpected durations fail verification',verify(wav,n).frames===n);
const overloaded=verify(encode([gap]),n*4);
pass('Full-scale samples in the encoded file stop approval',checks(overloaded)['Full scale']==='stop'&&overloaded.fullScale===2);
const square=Float32Array.from(mono,(_,i)=>i%4<2?.95:-.95),overs=verify(encode([square]),n);
pass('Estimated intersample overs stop approval even below digital full scale',overs.peak<0&&overs.estimated>0&&checks(overs)['Estimated peak']==='stop');
pass('Peak ceiling warnings are distinct from digital overloads',
  approved['Estimated peak']==='pass'&&checks(stats([tone(1000,.95)]))['Estimated peak']==='review');
pass('Loudness within one LU passes and a missed target is flagged',
  checks(mid,{...opt,target:mid.lufs+1}).Loudness==='pass'&&checks(half,{...opt,target:mid.lufs}).Loudness==='review');
pass('Low crest factor and lost dynamics each trigger a warning',
  checks(mid).Dynamics==='review'&&checks(m,opt,issue).Dynamics==='review'&&m.crest>=6);
pass('One-sided audio and phase cancellation receive a mono warning',
  checks(cancel).Phase==='review'&&checks(stats([mono,new Float32Array(n)])).Phase==='review'&&checks(mid).Phase==='pass');
pass('Long quiet passages are flagged after WAV encoding',checks(overloaded).Silence==='review'&&approved.Silence==='pass');
const fixed=checks(verify(encode(over.out),gap.length),hit.options[2],issue);
pass('A safer master retains the warning about clipping on the original',
  fixed['Full scale']==='pass'&&fixed['Original recording']==='review');
group(6);

process.stdout.write(execFileSync(process.env.PHP_BINARY||'php',['tests/stem-mastering.php'],{encoding:'utf8'}));
