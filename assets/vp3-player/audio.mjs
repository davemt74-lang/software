// A single private output. It accepts an authenticated album reader, never
// a public source, stream ticket, analytics callback or raw download URL.
const FRAME=1152
const RATES=[0,32,40,48,56,64,80,96,112,128,160,192,224,256,320,0]
const clamp=(n,min,max)=>Math.max(min,Math.min(max,n))
function requireAudio(ok) { if(!ok) throw new Error('incomplete') }

// The verified offline host installs its embedded decoder at startup.
// Hosted players continue to use the browser's native decoder.
let decodeWindow
export function installDecoder(fn) {
    if(decodeWindow || typeof fn!=='function') throw Error('unsupported')
    decodeWindow=fn
}

// Decode frame-aligned windows. Each window starts at an independent reservoir
// anchor and includes synthesis preroll. Only the new audible samples are
// scheduled. A 400-frame seek gap, 10 priming frames, 192 playback frames and
// a 256 KiB encrypted-block boundary fit inside one MiB of compressed data.
async function* windows(album,id,track,position) {
    const {rate,channels,detail,samples}=track
    const [, ,frames,head, ,seeks]=detail
    const max=1048576
    const pool=new Uint8Array(max)
    let buffered=0, origin=0, first=-1, cursor=0, frame=0, next=position, anchor=0
    let end=Math.min(frames,Math.floor((head+next)/FRAME)+64)
    const source=album.audioFrom(id,position)
    try {
        while(next<samples) {
            if(first<0 || cursor+4>buffered) {
                const {done,value}=await source.next()
                requireAudio(!done && buffered+value.data.length<=max)
                if(first<0) {
                    first=frame=(head+position-value.discard)/FRAME
                    while(seeks[anchor][0]<first) ++anchor
                    requireAudio(seeks[anchor][0]===first)
                    origin=seeks[anchor][1]
                }
                pool.set(value.data,buffered)
                buffered+=value.data.length
                continue
            }
            const code=pool[cursor+2]
            const kbps=RATES[code>>4]
            requireAudio(pool[cursor]===255 && (pool[cursor+1]&254)===250 &&
                kbps && [44100,48000][(code>>2)&3]===rate)
            const length=Math.floor(144000*kbps/rate)+((code>>1)&1)
            if(cursor+length>buffered) {
                const {done,value}=await source.next()
                requireAudio(!done && buffered+value.data.length<=max)
                pool.set(value.data,buffered)
                buffered+=value.data.length
                continue
            }
            cursor+=length
            if(++frame!==end) continue
            // Never let the decoder auto-trim the optional Info/Xing packet.
            // Its approved trim was already counted in the signed sample clock.
            const data=(pool[1]&1?4:6)+(channels===1?17:32)
            const info=first===0 && ['Info','Xing'].includes(String.fromCharCode(...pool.subarray(data,data+4)))
            const from=info?Math.floor(144000*RATES[pool[2]>>4]/rate)+((pool[2]>>1)&1):0
            const startFrame=first+Number(info)
            const until=Math.min(samples,frame*FRAME-head)
            const count=until-next
            requireAudio(count>0 && startFrame<frame)
            const discard=next+head-startFrame*FRAME
            requireAudio(discard>=0)
            // Browsers sniff two headers before accepting a raw MP3. For a
            // one-frame clip only, repeat that verified frame in the decoder
            // input. The scheduled count still ends at the signed trim.
            let packet=pool.slice(from,cursor), decoded=frame-startFrame
            if(!decodeWindow && decoded===1) {
                const pair=new Uint8Array(packet.length*2)
                pair.set(packet)
                pair.set(packet,packet.length)
                packet=pair
                decoded=2
            }
            yield {encoded:packet.buffer,frames:decoded,discard,count,start:next}
            next=until
            if(next===samples) return
            while(seeks[anchor+1]?.[0]<=frame-10) ++anchor
            const [newFirst,offset]=seeks[anchor]
            const drop=offset-origin
            requireAudio(drop>=0 && drop<=cursor)
            pool.copyWithin(0,drop,buffered)
            first=newFirst
            origin=offset
            buffered-=drop
            cursor-=drop
            end=Math.min(frames,frame+192)
        }
    } finally {
        pool.fill(0)
        await source.return?.()
    }
}

export class PrivateAudio extends EventTarget {
    #album=null
    #id=null
    #track=null
    #epoch=0
    #context=null
    #decoder=null
    #gain=null
    #volume=1
    #state='idle'
    #position=0
    #clock=null
    #scheduled=0
    #timer=null
    #sources=new Set()
    #stream=null
    #filling=false
    #done=false

    get occurrence() { return this.#id }
    get duration() { return this.#track?.duration ?? 0 }
    get status() { return this.#state }
    get paused() { return !['playing','buffering'].includes(this.#state) }
    get currentTime() {
        const rate=this.#track?.rate
        if(!rate) return 0
        if(this.#clock===null) return this.#position/rate
        return clamp(this.#context.currentTime-this.#clock,this.#position/rate,this.#scheduled/rate)
    }
    get volume() { return this.#volume }
    set volume(v) {
        if(!Number.isFinite(v)) return
        this.#volume=clamp(v,0,1)
        if(this.#gain) this.#gain.gain.value=this.#volume
    }

    #stateTo(status) {
        if(status===this.#state) return
        this.#state=status
        this.dispatchEvent(new Event('statechange'))
    }
    #time() { this.dispatchEvent(new Event('timeupdate')) }

    #retire() {
        ++this.#epoch
        clearInterval(this.#timer)
        this.#timer=null
        for(const source of this.#sources) {
            source.onended=null
            source.stop()
            source.disconnect()
        }
        this.#sources.clear()
        this.#clock=null
        this.#scheduled=0
        this.#filling=false
        this.#done=false
        this.#stream?.return().catch(()=>{})
        this.#stream=null
    }

    #stopAt(seconds,status) {
        this.#retire()
        this.#position=clamp(Math.round(seconds*this.#track.rate),0,this.#track.samples)
        this.#stateTo(status)
        this.#time()
    }

    clear() {
        this.#retire()
        this.#album=this.#track=this.#id=null
        this.#position=0
        this.#stateTo('idle')
    }

    close() {
        this.clear()
        const context=this.#context
        this.#context=this.#gain=this.#decoder=null
        if(context) {
            context.onstatechange=null
            return context.close()
        }
    }

    load(album,occurrence,seconds=0) {
        this.clear()
        const track=album.track(occurrence)
        requireAudio(track && track.samples>0 && Number.isFinite(seconds))
        this.#album=album
        this.#id=occurrence
        this.#track=track
        this.#position=clamp(Math.round(seconds*track.rate),0,track.samples)
        this.#stateTo('paused')
        this.#time()
    }

    pause() {
        if(this.#track && !this.paused) this.#stopAt(this.currentTime,'paused')
    }

    seek(seconds) {
        if(!this.#track || !Number.isFinite(seconds)) return
        const resume=!this.paused
        this.#stopAt(seconds,'paused')
        if(resume && this.#position<this.#track.samples) return this.play()
    }

    #fail(epoch,error) {
        if(epoch!==this.#epoch) return
        this.#stopAt(this.currentTime,'error')
        const detail=error.name==='NotAllowedError'?'play_blocked':
            error.name==='EncodingError'?'decode_failed':error.message==='incomplete'?'incomplete':'unavailable'
        this.dispatchEvent(new CustomEvent('error',{detail}))
    }

    async play() {
        if(!this.#track || !this.paused) return
        const epoch=++this.#epoch
        const {samples,rate,channels}=this.#track
        if(this.#position>=samples) this.#position=0
        this.#stateTo('buffering')
        try {
            // Create and resume synchronously in the initiating tap, before
            // awaiting file I/O. A call interruption needs a fresh resume.
            if(!this.#context || this.#context.state==='closed') {
                const ctx=this.#context=new AudioContext({sampleRate:rate})
                this.#gain=ctx.createGain()
                this.#gain.gain.value=this.#volume
                this.#gain.connect(ctx.destination)
                ctx.addEventListener?.('sinkchange',()=>{
                    if(ctx===this.#context) this.dispatchEvent(new Event('outputchange'))
                })
                ctx.onstatechange=()=>{
                    if(ctx===this.#context && ctx.state!=='running' && !this.paused)
                        this.#stopAt(this.currentTime,'interrupted')
                }
            }
            const ctx=this.#context
            await ctx.resume()
            if(epoch!==this.#epoch) return
            if(ctx.state!=='running') {
                this.#stopAt(this.currentTime,'interrupted')
                return
            }
            if(!decodeWindow && this.#decoder?.sampleRate!==rate)
                this.#decoder=new OfflineAudioContext(channels,128,rate)
            this.#stream=windows(this.#album,this.#id,this.#track,this.#position)
            this.#timer=setInterval(()=>this.#time(),200)
            await this.#fill(epoch,true)
        } catch(error) { this.#fail(epoch,error) }
    }

    async #fill(epoch,first=false) {
        if(epoch!==this.#epoch || this.#filling || this.#done) return
        this.#filling=true
        try {
            while(epoch===this.#epoch && this.#sources.size<4) {
                const {done,value}=await this.#stream.next()
                if(epoch!==this.#epoch) return
                if(done) {
                    this.#done=true
                    if(!this.#sources.size) this.#finish(epoch)
                    return
                }
                const {encoded,frames,discard,count,start}=value
                const {rate,channels}=this.#track
                let pcm
                if(decodeWindow) {
                    try { pcm=await decodeWindow(this.#context,encoded,frames,rate,channels) }
                    finally { new Uint8Array(encoded).fill(0) }
                } else pcm=await this.#decoder.decodeAudioData(encoded)
                if(epoch!==this.#epoch) return
                requireAudio(pcm.length===frames*FRAME && pcm.sampleRate===rate &&
                    (!decodeWindow || pcm.numberOfChannels===channels))
                const context=this.#context
                const source=context.createBufferSource()
                source.buffer=pcm
                source.connect(this.#gain)
                source.onended=()=>{
                    if(epoch!==this.#epoch) return
                    this.#sources.delete(source)
                    source.disconnect()
                    if(!this.#sources.size) {
                        if(this.#done) return this.#finish(epoch)
                        this.#stateTo('buffering')
                    }
                    void this.#fill(epoch)
                }
                // Anchor the playhead to the audio device clock. On a slow
                // read, advance only as far as the samples actually queued.
                if(this.#clock===null || this.#clock+start/rate<context.currentTime) {
                    this.#position=start
                    this.#clock=context.currentTime+.035-start/rate
                }
                this.#scheduled=start+count
                this.#sources.add(source)
                source.start(this.#clock+start/rate,discard/rate,count/rate)
                this.#stateTo('playing')
                if(first) {
                    this.#filling=false
                    void this.#fill(epoch)
                    return
                }
            }
        } catch(error) {
            this.#fail(epoch,error)
        } finally {
            if(epoch===this.#epoch && !first) this.#filling=false
        }
    }

    #finish(epoch) {
        if(epoch!==this.#epoch) return
        this.#stopAt(this.duration,'ended')
        this.dispatchEvent(new Event('ended'))
    }
}
