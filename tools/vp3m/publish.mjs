// Server-side publisher boundary. The caller owns approval of this exact
// inventory and supplies its own authorized signing callback. No issuer keys.
import {encode,decode,requireValid as check,list} from '../../assets/vp3m/wire.mjs'

export async function approveEdition(manifest,signer,trust) {
    const data=decode(encode(manifest))
    check(list(11,data) && data[0]===1)
    const kid=new Uint8Array(signer.kid)
    trust.maySign(kid,'publisher',data[1])
    const signature=await signer.sign(encode(['VP3/1/record','edition',kid,data]))
    const edition=['edition',kid,data,new Uint8Array(signature)]
    await trust.record(edition,'edition',data[1])
    return edition
}
