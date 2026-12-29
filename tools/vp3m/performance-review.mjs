// Private, in-memory test desk. This is a separate authority from publishing,
// recording facts, automated checks and sales. There is deliberately no
// conversion from a decision to a listener claim or a public certificate.
import {createHash,KeyObject,randomBytes,verify} from 'node:crypto'
import {encode,uint} from '../../assets/vp3m/wire.mjs'

const sha=bytes=>createHash('sha256').update(bytes).digest('hex')
const valid=(value,n=32)=>typeof value==='string' && value.length===n &&
    /^[0-9a-f]+$/.test(value) && !/^0+$/.test(value)
function check(condition) { if(!condition) throw Error('review_rejected') }
function fields(value,keys) {
    check(value && Object.getPrototypeOf(value)===Object.prototype &&
        Reflect.ownKeys(value).length===keys.length && keys.every(k=>Object.hasOwn(value,k)))
}
const roles=['voice','instrument','played-controller']
const edits=['comping','tuning','effects','cleanup','ai-cleanup','mastering']
const checks=['authority','approvedCredit','declaration','originalTakes','sessionHistory',
    'timing','corroboration','conflictsResolved','editsDisclosed','approvedBounce',
    'exactRelease','noSubstitution','independent']
const reasons=['authority','credit','source','corroboration','conflict','substitution',
    'generated','programmed','derivative','unknown','scope','continuity']
const now=()=>Math.floor(Date.now()/1000)

// An authenticated host supplies a vetted roster, outside applicant control.
// One case covers one performed contribution and one half-open sample interval.
// No names, voiceprints, room recordings, reviewer notes or AI input fields.
export function openReview({environment,applicant,seller,performer,witness,reviewers},claim) {
    check(environment==='test' && valid(seller) && valid(performer))
    const authorities=new Map(), fingerprints=new Set()
    function add({id,publicKey},role) {
        check(valid(id) && !authorities.has(id) && (role==='applicant' || ![seller,performer].includes(id)))
        check(publicKey instanceof KeyObject && publicKey.type==='public' && publicKey.asymmetricKeyType==='ed25519')
        const key=sha(publicKey.export({format:'der',type:'spki'}))
        check(!fingerprints.has(key))
        fingerprints.add(key)
        authorities.set(id,{publicKey,key,role})
    }
    add(applicant,'applicant')
    add(witness,'witness')
    check(Array.isArray(reviewers) && reviewers.length>=2 && reviewers.length<=16)
    for(const reviewer of reviewers) {
        check(reviewer.trained===true && reviewer.independent===true)
        add(reviewer,'reviewer')
    }
    fields(claim,['edition','track','revision','part','partRevision','digest','samples','start','end',
        'role','edits','evidence','inspection','display'])
    const {edition,track,revision,part,partRevision,digest,samples,start,end,role,evidence}=claim
    check([edition,track,revision,part,partRevision].every(v=>valid(v)) &&
        valid(digest,64) && valid(evidence,64) && roles.includes(role))
    check([samples,start,end].every(uint) && start<end && end<=samples)
    check(claim.inspection===true && claim.display===true && Array.isArray(claim.edits) &&
        claim.edits.length<=edits.length && new Set(claim.edits).size===claim.edits.length &&
        Array.from(claim.edits).every(e=>edits.includes(e)))
    const id=randomBytes(16).toString('hex'), opened=now()
    const policy='vp3.private.review.1'
    // Freeze the scope and authority bindings before requesting any signatures.
    const scope=[edition,track,revision,part,partRevision,digest,samples,start,end,role,
        Array.from(claim.edits).sort(),evidence,'inspection+display']
    const roster=Array.from(authorities,([principal,a])=>[principal,a.role,a.key])
    const head=[policy,id,opened,seller,performer,roster,scope]
    const log=[]
    let state='draft',last=null,receipt=null,corroboration=null,first=null

    function status() {
        return {id,policy,state,receipt,asOf:last,appealable:['denied','supported'].includes(state) &&
            first!==null && log.filter(x=>x.action==='decide').length===1,publicClaim:false}
    }
    function prepare(action) {
        const {actor,type,issued}=action
        const authority=authorities.get(actor)
        check(authority && state!=='closed' && uint(issued) && issued>=(last??opened) &&
            issued<=now() && now()-issued<=300)
        let details=[],next
        switch(type) {
        case 'submit':
            fields(action,['actor','type','issued'])
            check(state==='draft' && authority.role==='applicant')
            next='pending'
            break
        case 'witness':
            fields(action,['actor','type','issued','account'])
            check(state==='pending' && authority.role==='witness' && corroboration===null &&
                ['observed','contrary'].includes(action.account))
            details=[action.account]
            next=state
            break
        case 'decide': {
            fields(action,['actor','type','issued','outcome','checks','reason'])
            check(['pending','second-review'].includes(state) && authority.role==='reviewer' && actor!==first)
            fields(action.checks,checks)
            const flags=checks.map(key=>action.checks[key])
            check(flags.every(v=>typeof v==='boolean'))
            const {outcome,reason}=action
            if(outcome==='support') {
                check(flags.every(Boolean) && corroboration==='observed' && reason==='traced')
                next='supported'
            } else {
                check(['deny','uncertain'].includes(outcome) && reasons.includes(reason))
                next=outcome==='deny'?'denied':first===null?'second-review':'withheld'
            }
            details=[outcome,reason,checks.map((key,i)=>[key,Number(flags[i])])]
            break
        }
        case 'appeal':
            fields(action,['actor','type','issued','reason'])
            check(authority.role==='applicant' && status().appealable && reasons.includes(action.reason))
            next='second-review'
            details=[action.reason]
            break
        case 'withdraw':
            fields(action,['actor','type','issued'])
            check(authority.role==='applicant')
            next='closed'
            break
        default: check(false)
        }
        const message=encode([head,receipt,log.length+1,actor,type,issued,details])
        return {message,next,publicKey:authority.publicKey}
    }
    function payload(action) { return prepare(structuredClone(action)).message }
    function apply(input,signature) {
        const action=structuredClone(input)
        const {message,next,publicKey}=prepare(action)
        check(signature instanceof Uint8Array && signature.length===64 &&
            verify(null,message,publicKey,signature))
        if(action.type==='withdraw') return close()
        if(action.type==='witness') corroboration=action.account
        if(action.type==='decide') first??=action.actor
        const record=encode([message,signature])
        log.push({action:action.type,record})
        state=next
        last=action.issued
        receipt=sha(record)
        return status()
    }
    // Trusted hosts tear down the case at session end or on consent withdrawal.
    function close() {
        for(const item of log) item.record.fill(0)
        log.length=head.length=scope.length=roster.length=0
        authorities.clear()
        fingerprints.clear()
        state='closed'
        first=receipt=last=corroboration=null
        return status()
    }
    return Object.freeze({payload,apply,status,close})
}
