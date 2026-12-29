// Synthetic silence with a single impulse, no source music or network.
import assert from 'node:assert/strict'
import {createHash} from 'node:crypto'
import {spawnSync} from 'node:child_process'
import {decodeWindow,verifyWindow} from '../assets/vp3-player/offline-decoder.mjs'
import {prepareAudio} from '../tools/vp3m/prepare-audio.mjs'

const sum = b => createHash('sha256').update(b).digest('hex')
function pcm(rate, channels, depth, samples=rate+33) {
    const stride = depth * channels / 8
    const length = samples * stride
    const bytes = Buffer.alloc(44 + length + length % 2)
    bytes.write('RIFF')
    bytes.writeUInt32LE(bytes.length-8,4)
    bytes.write('WAVEfmt ',8)
    bytes.writeUInt32LE(16,16)
    bytes.writeUInt16LE(1,20)
    bytes.writeUInt16LE(channels,22)
    bytes.writeUInt32LE(rate,24)
    bytes.writeUInt32LE(rate*stride,28)
    bytes.writeUInt16LE(stride,32)
    bytes.writeUInt16LE(depth,34)
    bytes.write('data',36)
    bytes.writeUInt32LE(length,40)
    bytes.writeIntLE(depth===16 ? 28000 : 7168000,44 + 2500*stride,depth/8)
    return bytes
}
let receipts = 0
const approve = async ({preview,detail,digest}) => {
    assert.equal(digest,sum(new Uint8Array(await preview.arrayBuffer())))
    detail[0] = -1
    ++receipts
    return digest
}
const blob = (...parts) => new Blob(parts)
let master
for (const rate of [44100,48000]) for (const channels of [1,2]) for (const depth of [16,24]) {
    const samples = rate===48000 && channels===2 && depth===24 ? rate*11+33 : rate+33
    const original = pcm(rate,channels,depth,samples)
    const before = sum(original)
    const result = await prepareAudio(blob(original),{approve})
    const {source,detail,digest} = result
    const [hz,n,frames,head,tail,seeks] = detail
    assert.equal(result.sourceType,'wav')
    assert.match(result.quality,/256 kb\/s/)
    assert.equal(before,sum(original))
    assert.deepEqual([hz,n],[rate,channels])
    assert.equal(frames*1152-head-tail,samples)
    const bytes = Buffer.from(await source.arrayBuffer())
    assert.equal(sum(bytes),Buffer.from(digest).toString('hex'))
    assert.equal(bytes[0],255)
    if (frames > 400) assert.ok(seeks.length > 1)
    const decode = spawnSync('ffmpeg',['-v','error','-f','mp3','-i','pipe:0','-f','s16le','pipe:1'],
        {input:bytes,maxBuffer:4 << 20})
    assert.equal(decode.status,0)
    assert.equal(decode.stdout.length,frames*1152*channels*2)
    let peak = 0, pos = -1
    for (let i=0;i<samples;i++) {
        const amplitude=Math.abs(decode.stdout.readInt16LE((head+i)*channels*2))
        if (amplitude>peak) {peak=amplitude; pos=i}
    }
    assert.equal(pos,2500,'The audible impulse stays at the exact sample after one trim.')
    const context={createBuffer(channels,length,sampleRate) {
        const pcm=Array.from({length:channels},()=>new Float32Array(length))
        return {numberOfChannels:channels,sampleRate,length,getChannelData:i=>pcm[i]}
    }}
    const offline=await decodeWindow(context,await source.arrayBuffer(),frames,hz,n)
    assert.deepEqual([offline.length,offline.numberOfChannels,offline.sampleRate],[frames*1152,n,hz])
    const lane=offline.getChannelData(0)
    let strongest=head
    for(let i=head;i<lane.length-tail;i++) if(Math.abs(lane[i])>Math.abs(lane[strongest])) strongest=i
    assert.equal(strongest-head,2500,'Bundled playback keeps the signed impulse position.')
    master = bytes
}
assert.equal(receipts,8)
console.log('PASS 8 PCM source combinations, 256 kb/s, exact impulse trim, preserved duration and bounded seeking')

const id3 = Buffer.concat([Buffer.from('ID3'),Buffer.of(4,0,0,0,0,0,6),Buffer.from('secret')])
const ape = Buffer.alloc(32)
ape.write('APETAGEX')
ape.writeUInt32LE(2000,8)
ape.writeUInt32LE(32,12)
const tag = Buffer.alloc(128)
tag.write('TAG')
const tagged = blob(id3,master,ape,tag)
const receipt = await prepareAudio(tagged,{approve,trimStart:80,trimEnd:90})
assert.ok(Buffer.from(await receipt.source.arrayBuffer()).equals(master))
assert.equal(receipt.sourceType,'mp3')
assert.deepEqual(receipt.detail.slice(3,5),[80,90])
assert.equal(receipts,9)
const info = Buffer.alloc(768) // 48 kHz stereo at 256 kb/s
info.set(master.subarray(0,4))
info.write('Info',36)
const withHeader = await prepareAudio(blob(info,master),{approve})
assert.equal(withHeader.detail[3],1152)
assert.equal(withHeader.detail[2],receipt.detail[2]+1)
assert.equal(withHeader.source.size,master.length+768)
// A second bitrate on a clean, reservoir-free frame must not trigger a transcode.
const silent = Buffer.alloc(384)
silent.set([255,251,148,master[3]])
const variable = blob(silent,master)
const retained = await prepareAudio(variable,{approve})
assert.equal(retained.source.size,variable.size)
assert.equal(sum(new Uint8Array(await variable.arrayBuffer())), Buffer.from(retained.digest).toString('hex'))
const base = pcm(44100,1,16)
const bad = bytes => assert.rejects(prepareAudio(bytes,{approve}))
for (const [offset,value] of [[0,0],[4,0],[20,3],[22,3],[24,0],[28,0],[32,7],[34,32]])
    await bad(blob(Buffer.from(base).fill(value,offset,offset+1)))
for (const bytes of [blob(base.subarray(0,-1)),blob(master.subarray(0,-1)),
    blob(master,'PRIVATE'),blob(id3,Buffer.of(0),master),blob('Unsupported media format'),
    blob(Buffer.from(info).fill(1,100,101),master)]) await bad(bytes)
await assert.rejects(prepareAudio(tagged,{approve,trimEnd:8193}))
await assert.rejects(prepareAudio(blob(base),{approve,trimStart:10}))
assert.equal(receipts,11,'Invalid inputs cannot reach approval.')
await assert.rejects(prepareAudio(tagged),/approval_required/)
for (const answer of [true,null,sum(base)]) await assert.rejects(
    prepareAudio(tagged,{approve:async ()=>answer}),/approval_required/)
console.log('PASS MP3 exact frames, strip ID3v1/ID3v2/APE, malformed inputs and explicit approval gates')

// The recovery decoder must reject truncated, padded and mismatched packets.
// No native fallback may reinterpret a failed window. A fresh call has a
// fresh reservoir and a fresh bounded heap, even after an earlier error.
const frame=()=>master.slice(0,768).buffer.slice(master.byteOffset,master.byteOffset+768)
for(const bad of [[frame().slice(0,-1),1,48000,2],[frame(),2,48000,2],
    [frame(),1,44100,2],[frame(),1,48000,1],[frame(),1,32000,2],
    [new ArrayBuffer(1048577),1,48000,2],[new ArrayBuffer(768),1,48000,2],
    [frame(),603,48000,2],[frame(),.5,48000,2]]) {
    await assert.rejects(verifyWindow(...bad),{name:'EncodingError'})
}
const padded=new Uint8Array(769)
padded.set(new Uint8Array(frame()))
await assert.rejects(verifyWindow(padded.buffer,1,48000,2),{name:'EncodingError'})
await verifyWindow(frame(),1,48000,2)
const max=new Uint8Array(602*768)
for(let i=0;i<602;i++) max.set(new Uint8Array(frame()),i*768)
await verifyWindow(max.buffer,602,48000,2)
console.log('PASS bundled mono and stereo impulse timing at both rates, rejection and recovery, single and longest windows')
