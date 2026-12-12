import fs from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';
import {webcrypto} from 'node:crypto';
const nodes={},calls=[],sounds=new Map();
const node=id=>nodes[id]??={style:{},classList:{toggle(){}},addEventListener(type,fn){this[type]=fn;}};
const files=Array.from({length:6},(_,i)=>new File([String(i)],i+'.wav'));
node('directStemFiles').files=files;
let active=0,peak=0,cancel=true,placed=0,metadata;
const context={
  crypto:webcrypto,FormData,AbortController,console,URL:{
    createObjectURL(file){active++;peak=Math.max(peak,active);return file.name;},
    revokeObjectURL(){active--;}
  },
  document:{getElementById:node,createElement(){
    const audio={addEventListener(type,fn){this[type]=fn;},removeAttribute(){},
      set src(name){
        this.duration=Number(name[0])+1;
        if(!cancel)setTimeout(()=>this.loadedmetadata(),10-this.duration);
        sounds.set(name,this);
      }};
    return audio;
  }},
  window:{setTimeout,clearTimeout,STONEFELLOW_DIRECT_STEM_UPLOAD:{endpoint:'/api',csrf:'csrf',trackId:1,maxBytes:5000,musicLibrary:true},
    STONEFELLOW_STEM_IMPORT_META:{review:async()=>null}},
  async fetch(url,{body}){
    const action=body.get('action');calls.push(action);
    const data={ok:true,max_chunk_bytes:65536,total_stems:6,complete:true};
    if(action==='init')metadata=JSON.parse(body.get('files_json'));
    if(action==='file_chunk')data.file_index=Number(body.get('file_index'));
    if(action==='file_place')Object.assign(data,{phase:action,completed:++placed});
    if(action==='save_finish')throw new Error('response lost');
    if(action==='receipt')Object.assign(data,{phase:'complete',stem_count:6});
    return Response.json(data);
  }
};
vm.runInNewContext(fs.readFileSync('admin/direct-stem-upload-v79.js','utf8'),context);
const start=node('directStemUploadButton');
const first=start.click();
await new Promise(resolve=>setTimeout(resolve,20));
assert.equal(active,3);
node('directStemUploadCancel').click();
await first;
assert.deepEqual(calls,['probe','abort']);assert.equal(active,0);
cancel=false;calls.length=0;
await start.click();
assert.deepEqual(metadata.map(m=>[m.name,m.duration]),files.map((f,i)=>[f.name,i+1]));
assert.equal(peak,3);assert.equal(active,0);assert.equal(placed,6);
assert.deepEqual(calls.slice(-2),['save_finish','receipt']);assert.ok(!calls.includes('abort'));
console.log('STEM_DIRECT_CLIENT=PASS bounded metadata, preserved ordering, cancellation and lost response');
