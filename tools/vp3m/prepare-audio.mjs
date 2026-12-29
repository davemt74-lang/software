// Trusted publisher worker only. Inputs are immutable media, never commands,
// paths or URLs. Both transcode and decode use private pipes, no temp files.
import {spawn} from 'node:child_process'
import {createHash} from 'node:crypto'
import {pipeline} from 'node:stream/promises'
import {verifyWindow} from '../../assets/vp3-player/offline-decoder.mjs'
import {mp3Verifier} from '../../assets/vp3m/media.mjs'
import {BLOCK, MAX, ENVELOPE, hex} from '../../assets/vp3m/wire.mjs'

const limit = MAX - ENVELOPE
const bitrates = [0,32,40,48,56,64,80,96,112,128,160,192,224,256,320,0]
const check = (ok, reason='unsupported_audio') => { if (!ok) throw new Error(reason) }
const read = async (file, offset, count) => Buffer.from(await file.slice(offset, offset + count).arrayBuffer())

async function wave(file) {
    const riff = await read(file, 0, 12)
    check(riff.toString('latin1',8) === 'WAVE' && riff.readUInt32LE(4) + 8 === file.size)
    let format, pcm, chunks = 0
    for (let pos = 12; pos < file.size;) {
        check(++chunks <= 4096 && pos + 8 <= file.size)
        const header = await read(file,pos,8)
        const size = header.readUInt32LE(4), kind = header.toString('latin1',0,4)
        pos += 8
        check(pos + size + size % 2 <= file.size)
        if (kind === 'fmt ') {
            check(!format && [16,18,40].includes(size))
            const b = await read(file,pos,size)
            const code = b.readUInt16LE(0), channels = b.readUInt16LE(2)
            const rate = b.readUInt32LE(4), depth = b.readUInt16LE(14)
            if (code === 65534) {
                check(size === 40 && b.readUInt16LE(16) === 22 && b.readUInt16LE(18) === depth &&
                    b.toString('hex',24) === '0100000000001000800000aa00389b71')
                const layout = b.readUInt32LE(20)
                check(!layout || layout === (channels === 1 ? 4 : 3))
            } else check(code === 1 && (size === 16 || size === 18 && b.readUInt16LE(16) === 0))
            check([1,2].includes(channels) && [44100,48000].includes(rate) && [16,24].includes(depth))
            const stride = channels * depth / 8
            check(b.readUInt16LE(12) === stride && b.readUInt32LE(8) === rate * stride)
            format = {rate, channels, stride, depth}
        } else if (kind === 'data') {
            check(format && !pcm && size && size % format.stride === 0 && size <= format.rate * format.stride * 7200)
            pcm = file.slice(pos,pos+size)
        }
        pos += size + size % 2
    }
    check(pcm)
    return {...format, pcm, samples:pcm.size / format.stride}
}

async function stripTags(file) {
    let start = 0, end = file.size
    const b = await read(file,0,10)
    if (b.toString('latin1',0,3) === 'ID3') {
        check([2,3,4].includes(b[3]) && b.subarray(6).every(n => n < 128))
        start = 10 + b.subarray(6).reduce((n,x) => n * 128 + x,0)
        if (b[3] === 4 && b[5] & 16) {
            const footer = await read(file,start,10)
            check(footer.toString('latin1',0,3) === '3DI' && footer.subarray(3).equals(b.subarray(3)))
            start += 10
        }
    }
    if (end >= 128 && (await read(file,end-128,3)).toString('latin1') === 'TAG') end -= 128
    if (end >= 32) {
        const ape = await read(file,end-32,32)
        if (ape.toString('latin1',0,8) === 'APETAGEX') {
            const size = ape.readUInt32LE(12)
            check(ape.readUInt32LE(8) === 2000 && size >= 32 && size <= end - start)
            end -= size
            if (ape[23] & 128) {
                check(end >= start + 32 && (await read(file,end-32,8)).toString('latin1') === 'APETAGEX')
                end -= 32
            }
        }
    }
    check(end > start && end - start <= limit)
    return file.slice(start,end,'audio/mpeg')
}

async function ffmpeg(input, options, maximum, collect) {
    const child = spawn('ffmpeg', ['-nostdin','-v','error','-xerror','-protocol_whitelist','pipe',
        ...options,'pipe:1'], {stdio:['pipe','pipe','ignore'], windowsHide:true, timeout:600000,
        env:{PATH:process.env.PATH, SystemRoot:process.env.SystemRoot}})
    const done = new Promise((resolve,reject) => {
        child.once('error',reject)
        child.once('close',code => code === 0 ? resolve() : reject(new Error('codec_failed')))
    })
    const chunks = []
    let bytes = 0
    try {
        await Promise.all([done, pipeline(input.stream(), child.stdin), (async () => {
            for await (const chunk of child.stdout) {
                check((bytes += chunk.length) <= maximum)
                // Blob parts can be combined without a second full output copy.
                if (collect) chunks.push(new Blob([chunk]))
            }
        })()])
        check(bytes && (collect || bytes === maximum))
    } catch {
        child.kill('SIGKILL')
        throw new Error('codec_failed')
    }
    if (collect) return new Blob(chunks,{type:'audio/mpeg'})
}

// Find safe restart frames without accumulating an array for every packet.
// The common verifier then checks all headers, side data, trims and seeks.
async function describe(source, head, tail, wav) {
    let rate, channels, frames = 0, offset = 0, latest, infoSize = 0
    const seeks = [[0,0]]
    while (offset < source.size) {
        const chunk = await read(source,offset,BLOCK)
        let p = 0
        while (p + 8 <= chunk.length) {
            const kbps = bitrates[chunk[p+2] >> 4]
            const hz = [44100,48000][chunk[p+2] >> 2 & 3]
            const n = chunk[p+3] >> 6 === 3 ? 1 : 2
            if (!frames) { rate = hz; channels = n }
            check(chunk[p] === 255 && (chunk[p+1] & 254) === 250 && kbps && hz && rate === hz && channels === n)
            if (wav) check(rate === wav.rate && channels === wav.channels && kbps === 256)
            const length = Math.floor(144000 * kbps / hz) + (chunk[p+2] >> 1 & 1)
            const side = p + (chunk[p+1] & 1 ? 4 : 6)
            if (!frames && !wav) {
                const data = side + (channels === 1 ? 17 : 32)
                if (['Xing','Info'].includes(chunk.toString('latin1',data,data+4))) {
                    // Only an empty ancillary frame can be excluded from the
                    // decoder check. The common verifier validates its fields.
                    check(!chunk.subarray(side,data).some(Boolean))
                    infoSize = length
                    if (head === 0) head = 1152
                }
            }
            if (chunk.readUInt16BE(side) >> 7 === 0) latest = [frames,offset+p]
            if (frames - seeks.at(-1)[0] === 400) {
                check(latest && latest[0] > seeks.at(-1)[0], 'corrected_master_required')
                seeks.push(latest)
            }
            p += length
            frames++
        }
        check(p > 0 && offset + p <= source.size)
        offset += p
    }
    if (wav) tail = frames * 1152 - head - wav.samples
    const detail = [rate,channels,frames,head,tail,seeks]
    const validator = mp3Verifier([null,'mp3',source.size,null,detail])
    const hash = createHash('sha256')
    for await (const block of source.stream()) {
        validator.push(block)
        hash.update(block)
    }
    validator.finish()
    // Verify the complete pre-trim clock. Keep an approved Info/Xing packet
    // in the output but omit it here so FFmpeg never applies gapless trims.
    await ffmpeg(source.slice(infoSize),['-err_detect','explode','-f','mp3','-i','pipe:0','-map','0:a:0','-f','s16le'],
        (frames - Number(infoSize > 0)) * 1152 * channels * 2,false)
    // Each signed seek is an independent reservoir anchor. Run the recovery
    // decoder on every delivery frame before presenting these bytes for approval.
    for(let i=0;i<seeks.length;i++) {
        const [first,start]=seeks[i]
        const [last,end]=seeks[i+1] || [frames,source.size]
        const skip=i===0 && infoSize>0
        if(last===first+Number(skip)) continue
        const packet=await source.slice(skip?infoSize:start,end).arrayBuffer()
        try { await verifyWindow(packet,last-first-Number(skip),rate,channels) }
        catch { throw Error('codec_failed') }
        finally { new Uint8Array(packet).fill(0) }
    }
    return {detail, digest:new Uint8Array(hash.digest())}
}

// approve is a trusted approval workflow, supplied by the caller. Present these
// exact bytes to the artist, then require the matching SHA-256 hex receipt.
// Sign the returned detail and digest in the edition with fresh origin records.
export async function prepareAudio(file, {approve, trimStart=0, trimEnd=0}={}) {
    check(typeof approve === 'function', 'approval_required')
    check(file instanceof Blob && file.size >= 12 && file.size <= 2 ** 31)
    const isWave = (await read(file,0,4)).toString('latin1') === 'RIFF'
    const wav = isWave ? await wave(file) : null
    let source
    if (wav) {
        check(trimStart === 0 && trimEnd === 0)
        source = await ffmpeg(wav.pcm, ['-f',wav.depth === 16 ? 's16le' : 's24le',
            '-ar',String(wav.rate),'-ac',String(wav.channels),'-i','pipe:0','-map','0:a:0','-map_metadata','-1',
            '-c:a','libmp3lame','-reservoir','0','-b:a','256k','-write_xing','0','-id3v2_version','0','-f','mp3'],limit,true)
        // LAME priming (576) plus MPEG synthesis delay (529), no Xing frame.
        trimStart = 1105
    } else source = await stripTags(file)
    const {detail,digest} = await describe(source,trimStart,trimEnd,wav)
    const sourceType = isWave ? 'wav' : 'mp3'
    const quality = isWave ? 'MP3 · 256 kb/s · lossy rendition' : 'MP3 · original MPEG frames'
    const receipt = await approve({preview:source.slice(0,source.size,source.type),
        detail:structuredClone(detail), digest:hex(digest), quality, sourceType})
    check(receipt === hex(digest), 'approval_required')
    return {source,detail,digest,quality,sourceType}
}
