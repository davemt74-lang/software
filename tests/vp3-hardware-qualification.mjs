import assert from 'node:assert/strict'
import {review,profiles,checks,fields,returnRoute} from '../assets/vp3-hardware/qualification.mjs'
import fs from 'node:fs'
import path from 'node:path'
import {fileURLToPath} from 'node:url'

const root=fileURLToPath(new URL('../',import.meta.url))
if (process.argv[2]) {
    const shared=['vp3-hardware-check.php',...fs.readdirSync(path.join(root,'assets/vp3-hardware')).map(f=>'assets/vp3-hardware/'+f)]
    for (const f of shared) assert.deepEqual(fs.readFileSync(path.join(process.argv[2],f)),fs.readFileSync(path.join(root,f)),f)
    console.log('PASS identical lab source on both hosts')
}

for (const product of ['VP3','Stoneward']) {
    for (const role of Object.keys(profiles)) {
        const evidence={
            role,product,scope:'physical',firmware:'10.0.17000',reader:'1.0',edition:'1.0',board:'windows',
            output:role==='remote'?'none':'local',decoder:role==='remote'?'none':'native',
            certified:true,resaleAllowed:true,eraseVerified:true,
            source:'Private purchase',pairing:'Private session',listener:'Private listener',wallet:'Private wallet',
            ...Object.fromEntries(fields(role).map(k=>[k,1])),
            ...Object.fromEntries(checks(role).map(([k])=>[k,true])),
            elapsed:15,budget:10,power:7,resets:0,gaps:0,frames:0
        }
        const hold=overrides=>assert.equal(review({...evidence,...overrides}).disposition,'hold')
        const record=review(evidence)
        assert.equal(record.certified,false)
        assert.equal(record.resaleAllowed,false)
        assert.equal(record.eraseVerified,false)
        assert.ok(!JSON.stringify(record).includes('Private'))
        assert.equal(record.product,product)
        if (['starter','usb'].includes(role)) {
            hold({})
            assert.deepEqual(record.observed,{})
            assert.deepEqual(record.measurements,{})
            continue
        }
        assert.equal(record.disposition,'independent-review')
        hold({scope:'simulation'})
        hold({board:'lyrat'})
        hold({board:'s31'})
        hold({board:'other'})
        hold({power:11})
        if (role==='desktop') {
            hold({elapsed:14.999})
            hold({resets:1})
            hold({frames:1})
            assert.equal(review({...evidence,survivor:60}).measurements.survivor,60)
        }
        if (['desktop','personal','online'].includes(role)) {
            hold({reader:'1.2'})
            hold({edition:'1.1'})
            hold({edition:'2.0'})
            const movie={...evidence,edition:'1.1',reader:'1.1'}
            assert.equal(review(movie).disposition,'incomplete')
            assert.equal(review({...movie,video:true}).disposition,'independent-review')
        }
        if (role==='remote') {
            hold({output:'builtin'})
            hold({decoder:'native'})
            assert.equal(record.measurements.gaps,undefined)
        } else {
            hold({gaps:1})
            hold({output:'none'})
        }
        for (const [k] of checks(role)) {
            for (const value of ['true',0,false,undefined]) {
                assert.equal(review({...evidence,[k]:value}).disposition,'incomplete',k)
            }
        }
        for (const k of fields(role)) {
            for (const value of ['0','',null,NaN,Infinity,undefined]) {
                assert.equal(review({...evidence,[k]:value}).disposition,'incomplete',k)
            }
        }
        for (const k of ['product','board','firmware','output','decoder','scope','reader']) {
            const report=review({...evidence,[k]:'Private name'})
            assert.ok(!JSON.stringify(report).includes('Private'))
        }
    }
    console.log('PASS',product,'all roles, measured limits, simulated vs reported evidence, no grants or customer records')
}
assert.match(returnRoute('opened'),/Quarantine/)
assert.match(returnRoute('sealed'),/Do not automatically restock/)
assert.match(returnRoute('failed'),/original order, unit and File IDs/)
assert.match(returnRoute('__proto__'),/Quarantine/)
console.log('PASS returned cards never imply reset, resale or a second sale')
