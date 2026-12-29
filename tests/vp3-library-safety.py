"""Exercise interruption, quota boundaries, visitor isolation and local integrity.
Run from the checkouts' parent with stoneward and a Phase 5 fixture directory.
"""
from pathlib import Path
import os, sys, runpy
from playwright.sync_api import sync_playwright,expect
ROOT=Path(__file__).resolve().parents[1]
site=runpy.run_path(str(ROOT/'tests/vp3-music-offline.py'))['site']
F=Path(sys.argv[2]).resolve()

def test(browser,engine,repo):
    with site(repo) as (base,server):
        ctx=browser.new_context(viewport={'width':390,'height':844})
        errors=[]
        ctx.on('page',lambda page:page.on('pageerror',lambda e:errors.append(str(e))))
        page=ctx.new_page()
        page.goto(base+'/vp3-player.php')
        page.evaluate("""()=>document.querySelector('#file').addEventListener('change',
            e=>{window.testMedia=e.target.files[0]},{capture:true,once:true})""")
        page.set_input_files('#file',F/'media.vp3')
        expect(page.locator('#restore')).to_be_visible()
        result=page.evaluate("""async()=>{
            const lib=await import('/assets/vp3-player/library.mjs')
            const {headerOf}=await import('/assets/vp3m/reader.mjs')
            const file=window.testMedia
            function require(ok,why){if(!ok)throw Error(why)}
            const vault=await lib.enter('Library interrupted transfer checks')
            const db=await new Promise((ok,no)=>{
                const q=indexedDB.open('vp3-personal-music-v1')
                q.onsuccess=()=>ok(q.result)
                q.onerror=()=>no(q.error)
            })
            const writes=async (name,fn)=>new Promise((ok,no)=>{
                const t=db.transaction(name,'readwrite')
                const r=fn(t.objectStore(name))
                t.oncomplete=()=>ok(r.result)
                t.onabort=()=>no(t.error)
            })
            async function empty() {
                for(const n of ['albums','staging','pieces'])
                    require(!await writes(n,s=>s.count()),'unexpected retained '+n)
            }
            const MiB=1048576
            Object.defineProperty(navigator,'storage',{configurable:true,value:{
                estimate:async()=>({usage:0,quota:512*MiB})
            }})
            for(const n of [64,118,256]) await lib.preflight(n*MiB)
            let rejected=false
            try{await lib.preflight(256*MiB+1)}catch(e){rejected=e.message==='capacity'}
            require(rejected,'over 256 MiB')
            const noop=()=>{}
            const unit='0'.repeat(32)
            for(const mode of ['cancel','unplug','clear']) {
                const abort=new AbortController()
                let lost=false,cleaning=null
                const media=Object.freeze({kind:'vp3m-immutable-ranges',size:file.size,
                    slice(a,b){
                        if(lost)throw new DOMException('Source removed','NotReadableError')
                        return file.slice(a,b)
                    }})
                let reason=''
                try {
                    await lib.stage(media,vault,unit,abort.signal,()=>{
                        if(mode==='cancel')abort.abort()
                        if(mode==='unplug')lost=true
                        if(mode==='clear')cleaning=lib.clearStaging()
                    })
                } catch(e){reason=e.name==='NotReadableError'?e.name:e.message}
                await cleaning
                require(reason===(mode==='unplug'?'NotReadableError':'cancelled'),mode+' failed '+reason)
                await empty()
            }
            const signal=new AbortController().signal
            const staged=await lib.stage(file,vault,unit,signal,noop)
            require((await lib.listCopies(vault)).length===0,'partial copy visible')
            const source=lib.source(staged,signal)
            require((await headerOf(source)).personal,'retry failed')
            await writes('pieces',s=>s.put(new Uint8Array(MiB).buffer,[staged.id,1]))
            let corrupted=false
            try{await source.slice(MiB,MiB+10).arrayBuffer()}catch(e){corrupted=e.message==='incomplete'}
            require(corrupted,'changed stored block')
            await lib.discard(staged.id)
            await empty()
            const pending=await lib.stage(file,vault,unit,signal,noop)
            await lib.reset()
            let stale=false
            try{await lib.stage(file,vault,unit,signal,noop)}catch(e){stale=e.message==='cancelled'}
            require(stale,'old tab cannot write after reset')
            await empty()
            db.close()
            return true
        }""")
        assert result
        print('PASS',repo.name,engine,'64/118/256 MiB preflight and limit + 1, cancellation, unplug, abort sweep, retry, changed block, reset race',flush=True)
        page.click('#close')
        page.click('#library-open')
        # Backgrounding outside of a picker must lock the listener gate.
        page.evaluate("""()=>{Object.defineProperty(document,'hidden',{configurable:true,value:true})
            document.dispatchEvent(new Event('visibilitychange'))
            delete document.hidden}""")
        expect(page.locator('#library')).to_be_hidden()
        with page.expect_file_chooser() as await_picker:
            page.locator('#file').click(force=True)
        page.evaluate("""()=>{Object.defineProperty(document,'hidden',{configurable:true,value:true})
            document.dispatchEvent(new Event('visibilitychange'))
            delete document.hidden
            document.dispatchEvent(new Event('visibilitychange'))}""")
        await_picker.value.set_files(F/'media.vp3')
        expect(page.locator('#restore')).to_be_visible()
        with page.expect_file_chooser() as chooser:
            page.locator('#backup').click()
        page.evaluate("""()=>{Object.defineProperty(document,'hidden',{configurable:true,value:true})
            document.dispatchEvent(new Event('visibilitychange'))
            delete document.hidden
            document.dispatchEvent(new Event('visibilitychange'))}""")
        chooser.value.set_files(F/'backup.vp3b')
        expect(page.locator('#restore')).to_be_visible()
        print('PASS',repo.name,engine,'lock on background, picker handoff',flush=True)
        page.close()
        page=ctx.new_page()
        page.add_init_script("""for(const key of ['indexedDB','BroadcastChannel'])
            Object.defineProperty(window,key,{get:()=>{throw new DOMException('Denied','SecurityError')}})""")
        page.goto(base+'/vp3-player.php')
        page.set_input_files('#file',F/'media.vp3')
        expect(page.locator('#restore')).to_be_visible()
        expect(page.locator('#save-option')).to_be_hidden()
        page.set_input_files('#backup',F/'backup.vp3b')
        page.fill('#secret',(F/'secret').read_text().strip())
        page.set_input_files('#proof',[F/'root',F/'snapshot.vp3t'])
        page.click('#open')
        expect(page.locator('#title')).to_have_text('Signal Field',timeout=30000)
        assert not errors,errors
        print('PASS',repo.name,engine,'storage and channel blocked, authorized Use once',flush=True)
        ctx.close()

with sync_playwright() as p:
    for engine,repo in [('chromium',ROOT),('webkit',Path(sys.argv[1]).resolve())]:
        with getattr(p,engine).launch(executable_path=os.getenv('CHROMIUM_EXECUTABLE') if engine=='chromium' else None) as browser:
            test(browser,engine,repo)
