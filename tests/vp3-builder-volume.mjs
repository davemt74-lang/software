// Usage: node tests/vp3-builder-volume.mjs /path/to/stoneward
// A real HTTP transfer, private PHP storage, FFmpeg, worker and both readers.
// Synthetic silence and disposable test credentials only.
import assert from 'node:assert/strict';
import {createHash,randomBytes} from 'node:crypto';
import {resolve} from 'node:path';
import {readFileSync} from 'node:fs';
import {pathToFileURL} from 'node:url';
import {readAlbum} from '../assets/vp3m/reader.mjs';
import {startVp3BuilderFixture} from './vp3-builder-fixture.mjs';

assert(process.argv[2],'Supply a Stoneward checkout');
const stoneward = await import(pathToFileURL(resolve(process.argv[2],'assets/vp3m/reader.mjs')));
const hash = data => createHash('sha256').update(data).digest('hex');
const MiB = 1024 * 1024;
// Paired runner can supply an ephemeral local Stoneward fixture on stdin.
function localStore() {
  const data = JSON.parse(readFileSync(0, 'utf8'));
  assert.equal(new URL(data.base).hostname, '127.0.0.1');
  return {...data, endpoint:'/admin/api/vp3-builder.php?fixture=volume',
    audio:Buffer.from(data.audio,'base64'), json:response=>response.json(), close(){}};
}
const f = process.argv.includes('--stoneward') ? localStore() : await startVp3BuilderFixture();
const api = f.base+f.endpoint;
const call = async (op, data, body) => {
  const method = data ? 'POST' : 'GET';
  const params = new URLSearchParams({op,...(body ? data : {})});
  const result = await fetch(api+'&'+params,{method,headers:{...f.headers,
    'Content-Type':body?'application/octet-stream':'application/json'},body:body??JSON.stringify(data)});
  const response = await f.json(result);
  assert.equal(result.status,200,op+' '+JSON.stringify(response).slice(0,160));
  return response;
};
try {
  const {chunk,worker,publish} = await call('list');
  assert(worker && publish);
  assert.equal(chunk,MiB);
  let {draft} = await call('create',{request:randomBytes(16).toString('hex'),kind:'album',title:'31 recordings'});
  const mutate = async (op,params) => {
    ({draft}=await call(op,{id:draft.id,rev:draft.rev,...params}));
  };
  async function upload(name,bytes,restart=false) {
    const {id}=draft;
    const hashes=[];
    for(let p=0;p<bytes.length;p+=chunk) hashes.push(hash(bytes.subarray(p,p+chunk)));
    const token=hash(hashes.join(''));
    const begin=()=>call('begin',{name,size:bytes.length,id,token});
    let {offset}=await begin();
    assert.equal(offset,0);
    while(offset<bytes.length){
      if(restart && offset===32*MiB) {
        // Re-select via the same metadata and server-side persisted position.
        const resumed=await begin();
        assert.equal(resumed.offset,offset);
        offset=resumed.offset;
      }
      const block=bytes.subarray(offset,offset+chunk);
      const ack=await call('chunk',{offset,id,token,hash:hashes[offset/chunk]},block);
      assert.equal(ack.offset,offset+block.length);
      offset=ack.offset;
    }
    await mutate('finish',{token});
    assert.equal(draft.files[draft.tracks.at(-1).source].digest,hash(bytes));
  }
  // Vary the silent duration by one complete MPEG frame for each PCM master.
  for(let i=0;i<30;i++){
    const audio=Buffer.alloc(f.audio.length+i*1152*2);
    f.audio.copy(audio);
    audio.writeUInt32LE(audio.length-8,4);
    audio.writeUInt32LE(audio.length-44,40);
    await upload('PCM '+(i+1)+'.wav',audio);
  }
  const reopened=await call('open',{id:draft.id});
  assert.equal(reopened.draft.tracks.length,30);
  draft=reopened.draft;
  // 71,000 silent MPEG-1 Layer III frames, 320 kb/s, 48 kHz, two channels.
  const mp3=Buffer.alloc(71000*960);
  for(let p=0;p<mp3.length;p+=960) mp3.set([255,251,228,0],p);
  await upload('Extended silence.mp3',mp3,true);
  assert.equal(draft.tracks.length,31);
  assert.equal(new Set(draft.tracks.map(t=>t.source)).size,31);
  const approved={};
  for(const {source} of draft.tracks){
    await mutate('prepare',{source});
    approved[source]=draft.files[source].preview.digest;
  }
  assert.equal(approved[draft.tracks[30].source],hash(mp3));
  await mutate('build',{rights:true,approved});
  const {digest,edition,bytes} = draft.candidate;
  assert(bytes>64*MiB);
  await mutate('freeze',{confirm:true,digest});
  assert.equal(draft.editions[0].digest,digest);

  const download=async (name,headers={})=>fetch(api+'&'+new URLSearchParams({op:'file',name,id:draft.id,edition}),
    {headers:{...f.headers,...headers}});
  const cut=32*MiB+197;
  const a=await download('media.vp3',{Range:'bytes=0-'+(cut-1)});
  assert.equal(a.status,206);
  const first=Buffer.from(await a.arrayBuffer());
  assert.equal(first.length,cut);
  const tag=a.headers.get('etag');
  assert.equal(tag,'"'+digest+'"');
  const b=await download('media.vp3',{Range:'bytes='+cut+'-','If-Range':tag});
  assert.equal(b.status,206);
  assert.equal(b.headers.get('content-range'),'bytes '+cut+'-'+(bytes-1)+'/'+bytes);
  const last=Buffer.from(await b.arrayBuffer());
  assert.equal(first.length+last.length,bytes);
  assert.equal(createHash('sha256').update(first).update(last).digest('hex'),digest);
  const file=new Blob([first,last]);
  const data=async name=>{
    const r=await download(name);
    assert.equal(r.status,200);
    return new Uint8Array(await r.arrayBuffer());
  };
  const options={root:await data('root'),snapshot:await data('snapshot.vp3t'),backup:await data('backup.vp3b'),
    secret:new TextDecoder().decode(await data('secret')).trim()};
  for(const read of [readAlbum,stoneward.readAlbum]){
    const album=await read(file,options);
    assert.equal(album.info.status,'usable');
    assert.deepEqual(album.info.order,draft.tracks.map(t=>t.id));
    assert.equal(album.content.children.length,31);
    assert.deepEqual(album.info.damaged,[]);
  }
  console.log('VP3_BUILDER_VOLUME=PASS',JSON.stringify({batches:[30,1],mp3:mp3.length,uploadResume:32*MiB,
    sealed:bytes,downloadResume:cut,readers:2,tracks:31}));
} finally { f.close(); }
