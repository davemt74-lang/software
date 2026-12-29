// Trusted private player transport. Only the issuing site's session cookie
// authorizes media. Never follow a redirect, request a public stream, or
// accept an unbounded 200 response as a substitute for a partial read.
import {MAX} from './wire.mjs'

function requireRange(ok,reason='range_changed') {
    if (!ok) throw new Error(reason)
}

async function exactBytes(response,length) {
    const reader=response.body.getReader()
    const bytes=new Uint8Array(length)
    let used=0
    try {
        while(true) {
            const {done,value}=await reader.read()
            if (done) break
            requireRange(value.length<=length-used)
            bytes.set(value,used)
            used+=value.length
        }
        requireRange(used===length)
        return bytes
    } finally {
        await reader.cancel().catch(()=>{})
        reader.releaseLock()
    }
}

export async function rangeSource(url,{signal}={}) {
    const page=new URL(globalThis.location.href)
    const target=new URL(url,page)
    const unit=target.searchParams.get('unit')
    requireRange(target.origin===page.origin &&
        (target.protocol==='https:' || (target.protocol==='http:' &&
            ['127.0.0.1','localhost','[::1]'].includes(target.hostname))) &&
        target.pathname==='/vp3-claim.php' && !target.username && !target.password && !target.hash &&
        /^[a-f0-9]{32}$/.test(unit) && target.searchParams.get('name')==='media.vp3' &&
        target.searchParams.size===2,'range_unavailable')

    let etag,size,requests=0,bytesRead=0,stopped=null
    function active() {
        requireRange(!stopped,stopped)
        requireRange(!signal?.aborted,'range_cancelled')
    }
    async function read(start,end) {
        active()
        const headers={Range:'bytes='+start+'-'+(end-1)}
        if (etag) headers['If-Range']=etag
        let response
        try {
            requests++
            response=await fetch(target.href,{
                signal,headers,cache:'no-store',credentials:'same-origin',
                redirect:'error',mode:'same-origin',referrerPolicy:'no-referrer'
            })
            requireRange(![401,403].includes(response.status),'range_expired')
            requireRange(response.status===206,[200,409,412,416].includes(response.status) ?
                'range_changed' : 'range_unavailable')
            const field=name=>response.headers.get(name)
            const tag=field('ETag')
            const length=end-start
            const range=field('Content-Range')?.match(/^bytes (\d+)-(\d+)\/(\d+)$/)
            const total=Number(range?.[3])
            requireRange(range && Number(range[1])===start && Number(range[2])===end-1 &&
                total>=end && total<=MAX && (!size || total===size) &&
                /^"[0-9a-f]{64}"$/.test(tag) && (!etag || tag===etag) &&
                field('Content-Length')===String(length) &&
                [null,'identity'].includes(field('Content-Encoding')))
            etag=tag
            size=total
            const data=await exactBytes(response,length)
            active()
            bytesRead+=length
            return data
        } catch (error) {
            stopped??=signal?.aborted ? 'range_cancelled' :
                ['range_changed','range_expired'].includes(error.message) ? error.message : 'range_unavailable'
            if (response?.body && !response.body.locked) await response.body.cancel().catch(()=>{})
            throw new Error(stopped)
        }
    }
    // The initial request both pins the strong validator and supplies the
    // fixed-size header. No HEAD request or full-file probe is required.
    const header=await read(0,48)
    return Object.freeze({
        kind:'vp3m-immutable-ranges',unit,etag,size,
        get requests() { return requests },
        get bytesRead() { return bytesRead },
        slice(start,end) {
            requireRange(Number.isSafeInteger(start) && Number.isSafeInteger(end) &&
                start>=0 && end>start && end<=size && end-start<=4194320+64,'capacity')
            return {async arrayBuffer() {
                active()
                if (end<=header.length) return header.slice(start,end).buffer
                return (await read(start,end)).buffer
            }}
        }
    })
}
