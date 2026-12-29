// VP3M 1.0 §§2–3. Definite, minimal CBOR without maps, floats, tags or coercion.
const utf8 = new TextEncoder()
const decoder = new TextDecoder('utf-8', {fatal:true, ignoreBOM:true})
export const ascii = s => utf8.encode(s)
export const equal = (a,b) => a instanceof Uint8Array && b instanceof Uint8Array &&
    a.length === b.length && a.every((x,i) => x === b[i])
export const hex = a => Array.from(a, n => n.toString(16).padStart(2,'0')).join('')
export const bytes = (n,b) => b instanceof Uint8Array && b.length === n
export const id = b => bytes(16,b) && b.some(Boolean)
export const list = (n,v) => Array.isArray(v) && v.length === n
export const uint = n => Number.isSafeInteger(n) && n >= 0
export function requireValid(ok, reason='invalid_root') { if (!ok) throw new Error(reason) }
export function join(...values) {
    const result = new Uint8Array(values.reduce((total,x) => total+x.length,0))
    let p=0
    for (const v of values) { result.set(v,p); p+=v.length }
    return result
}
export function big(n, size) {
    requireValid(uint(n))
    const out = new Uint8Array(size)
    for (let i=size-1; i>=0 && n; --i) { out[i]=n%256; n=Math.floor(n/256) }
    requireValid(n===0)
    return out
}
export function number(b,pos,n) {
    requireValid(pos+n<=b.length)
    let v=0
    for (let i=pos;i<pos+n;i++) v=v*256+b[i]
    requireValid(uint(v))
    return v
}

export function encode(value, limit=4194304) {
    let count=0, length=0
    const pieces=[]
    function emit(data) {
        length+=data.length
        requireValid(length<=limit)
        pieces.push(data)
    }
    function lead(prefix,n) {
        requireValid(uint(n))
        if (n<24) return emit(Uint8Array.of(prefix+n))
        const power = n<=255 ? 0 : n<=65535 ? 1 : n<=4294967295 ? 2 : 3
        emit(Uint8Array.of(prefix+24+power))
        emit(big(n,1<<power))
    }
    function put(x,d) {
        requireValid(++count<=262144 && d<=20)
        if (x===null) return emit(Uint8Array.of(246))
        if (uint(x)) return lead(0,x)
        if (typeof x==='string') {
            requireValid(x.length<=4096)
            const buf=utf8.encode(x)
            requireValid(buf.length<=4096 && decoder.decode(buf)===x)
            lead(96,buf.length)
            return emit(buf)
        }
        if (x instanceof Uint8Array) { lead(64,x.length); return emit(x) }
        requireValid(Array.isArray(x) && x.length<=262144-count)
        lead(128,x.length)
        for (const item of x) put(item,d+1)
    }
    put(value,1)
    const out=new Uint8Array(length)
    let p=0
    for (const piece of pieces) { out.set(piece,p); p+=piece.length }
    return out
}

export function decode(buffer,limit=4194304) {
    requireValid(buffer instanceof Uint8Array && buffer.length<=limit)
    let pos=0, left=262144
    function read(depth) {
        requireValid(depth<=20 && --left>=0 && pos<buffer.length)
        const tag=buffer[pos++], major=tag>>5, info=tag&31
        if (tag===246) return null
        requireValid([0,2,3,4].includes(major) && info<=27)
        let n=info
        if (info>=24) {
            const size=1<<(info-24)
            n=number(buffer,pos,size)
            pos+=size
            requireValid(n>=[24,256,65536,4294967296][info-24])
        }
        if (major===0) return n
        requireValid(n<=buffer.length-pos)
        if (major===4) {
            requireValid(n<=left)
            const rows=[]
            for(let i=0;i<n;i++) rows.push(read(depth+1))
            return rows
        }
        if (major===3) requireValid(n<=4096)
        const raw=buffer.subarray(pos,pos+n)
        pos+=n
        if (major===2) return new Uint8Array(raw)
        try { return decoder.decode(raw) } catch { throw new Error('invalid_root') }
    }
    const result=read(1)
    requireValid(pos===buffer.length)
    return result
}

export const MAGIC=Uint8Array.of(86,80,51,77,13,10,26,10)
export const LICENSE=Uint8Array.of(86,80,51,76,1,0,0,0)
export const BACKUP=Uint8Array.of(86,80,51,66,1,0,0,0)
export const BLOCK=262144, ENVELOPE=65536, MAX=268435456
export function geometry(header,size) {
    requireValid(bytes(48,header) && uint(size) && size<=MAX)
    requireValid(equal(header.subarray(0,8),MAGIC) && header[8]===1 &&
        !header.subarray(9,12).some(Boolean) && !header.subarray(40).some(Boolean),'unsupported')
    const directory=number(header,12,4), factory=number(header,16,8)
    requireValid(directory>=17 && directory<=4194320 && factory>112+directory &&
        factory<=MAX-ENVELOPE && (size===factory || size===factory+ENVELOPE))
    return {directory, factory, mediaStart:112+directory, personal:size!==factory}
}
