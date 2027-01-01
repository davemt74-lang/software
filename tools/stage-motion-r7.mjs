/** Run against a disposable Cloud staging tree. Never a browser or an installed service.
 * node tools/stage-motion-r7.mjs staging/assets/mediapipe face [hand]
 * For offline builds, VP3_MP_TEST_DIR points at independently obtained files.
 */
import {createHash} from 'node:crypto';
import {lstat,readFile,writeFile} from 'node:fs/promises';
import {join} from 'node:path';
const pins={
 face:[3758596,'64184e229b263107bc2b804c6625db1341ff2bb731874b0bcc2fe6544e0bc9ff','1683136941916318'],
 hand:[7819105,'fbc2a30080c3c557093b5ddfc334698132eb341044ccee322ccf8bcf3607cde1','1682480004222387']
};
const [dir,...options]=process.argv.slice(2);
if(!dir||!options.length||!options.every(key=>Object.hasOwn(pins,key))||!(await lstat(dir)).isDirectory())throw Error('Choose staging folder and face or hand');
const hash=bytes=>createHash('sha256').update(bytes).digest('hex');
const notices=await readFile(join(dir,'NOTICE-MOTION-R7.txt'),'utf8');
if(!(await readFile(join(dir,'LICENSE.txt'),'utf8')).includes('Apache License'))throw Error('Missing license');
for(const line of (await readFile(new URL('../assets/mediapipe/SHA256SUMS.txt',import.meta.url),'utf8')).trim().split('\n')){
 const [sha,path]=line.trim().split(/\s+/);
 if(hash(await readFile(join(dir,path)))!==sha)throw Error('Unexpected Tasks Vision assets');
}
for(const name of new Set(options)){
 const file=name+'_landmarker.task',out=join(dir,file),[size,digest,generation]=pins[name];
 if(!notices.includes(digest))throw Error('Missing model notice');
 const verify=b=>{if(b.length!==size||hash(b)!==digest)throw Error('Model mismatch. Discard staging folder.')};
 try{
  const present=await lstat(out);
  if(!present.isFile())throw Error('Model is not a regular file');
  verify(await readFile(out));
 }catch(e){
  if(e.code!=='ENOENT')throw e;
  let bytes;
  if(process.env.VP3_MP_TEST_DIR)bytes=await readFile(join(process.env.VP3_MP_TEST_DIR,file));
  else{
   const base=name+'_landmarker';
   const response=await fetch('https://storage.googleapis.com/mediapipe-models/'+base+'/'+base+'/float16/1/'+file+'?generation='+generation,{redirect:'error',signal:AbortSignal.timeout(90000)});
   if(!response.ok||response.headers.get('x-goog-generation')!==generation||Number(response.headers.get('content-length'))!==size)throw Error('Model not available');
   bytes=new Uint8Array(await response.arrayBuffer());
  }
  verify(bytes);
  await writeFile(out,bytes,{flag:'wx'});
  verify(await readFile(out));
 }
 console.log('Verified',file,digest);
}
