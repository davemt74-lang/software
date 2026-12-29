import {createGuest,recoverGuest,answerGuest} from '../vp3m-guest.mjs';

async function post(action,body) {
    const response=await fetch('/vp3-claim.php',{method:'POST',cache:'no-store',credentials:'same-origin',
        headers:{'Content-Type':'application/json','X-VP3-Claim':'private-test'},body:JSON.stringify({action,...body})});
    const data=await response.json();
    if(!response.ok) throw Error(data.error || 'Check your private claim and try again.');
    return data;
}

function link(unit,name) {
    return '/vp3-claim.php?'+new URLSearchParams({unit,name});
}

async function fingerprint(file) {
    const {streamHash}=await import('../vp3m/stream-hash.mjs');
    const hash=streamHash(file.size);
    for(let at=0;at<file.size;at+=1048576) {
        hash.update(new Uint8Array(await file.slice(at,at+1048576).arrayBuffer()));
    }
    return Array.from(hash.digest(),v=>v.toString(16).padStart(2,'0')).join('');
}

// The verified factory bytes are the complete prefix of a personal edition.
// Read the drive locally and fetch only the listener-specific suffix.
async function importUsb(file,result) {
    const response=await fetch(link(result.unit,'media.vp3'),{
        cache:'no-store',credentials:'same-origin',headers:{Range:'bytes='+file.size+'-'}
    });
    if(response.status!==206 || response.headers.get('Content-Range')!==
        'bytes '+file.size+'-'+(result.bytes-1)+'/'+result.bytes) {
        await response.body?.cancel();
        throw Error('Range unavailable');
    }
    const local=new Blob([file,await response.blob()],{type:'application/octet-stream'});
    if(local.size!==result.bytes || await fingerprint(local)!==result.digest) throw Error('Read-back failed');
    return local;
}

function claimPanel(root,api,collector,initial,done) {
    root.innerHTML=`<div class="box">
        <label>${collector?'Collector unit':'Private code or previous unit ID'}<input class="claim-code" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="90"></label>
        <p>${collector?'Create an offline profile for this kit. Seal its recovery materials separately.':
            'Scanning opens this page. Only your confirmation assigns a copy. For a previously claimed unit, restore the original listener below.'}</p>
        <div class="buttons"><button class="primary new-profile">Create private listener</button>
        <button class="restore-profile">Use existing backup</button></div>
        <div class="restore box" hidden><label>Listener backup<input class="backup" type="file" accept=".vp3b"></label>
        <label>Recovery secret<input class="secret" type="password" autocomplete="off" spellcheck="false"></label>
        <button class="recover">Restore locally</button></div>
        <div class="identity" hidden>
        <small class="listener"></small><h3 class="album-title"></h3>
        <div class="usb-option" hidden>
            <label>Import from USB or Files (optional)<input type="file" class="usb-file" accept=".vp3"></label>
            <p>Select the locked .vp3 to use the audio already on your device. Leave this blank for a complete download. The original stays unchanged.</p>
        </div>
        <p>Save both items before continuing. Store the secret separately. Anyone with both can act as this listener.</p>
        <div class="buttons"><a class="download get-backup" download="listener.vp3b">Save backup</a>
        <a class="download get-secret" download="recovery-secret.txt">Save secret</a></div>
        <label class="check"><input type="checkbox" class="confirm-save"> I saved both items and confirm this listener for this exact copy.</label>
        <button class="primary commit">${collector?'Seal offline kit':'Activate or resume'}</button></div>
        <div class="message" role="status" aria-live="polite"></div></div>
        <div class="delivery box" hidden></div>`;
    const $=selector=>root.querySelector('.'+selector);
    const code=$('claim-code');
    code.value=initial;
    code.readOnly=collector;
    let owner,auth,reference,urls=[];
    function clearAuth() {
        owner=null;auth=null;
        $('commit').hidden=false;
        for(const url of urls) URL.revokeObjectURL(url);
        urls=[];
        $('identity').hidden=true;
        $('usb-option').hidden=true;
        $('usb-file').value='';
        $('delivery').hidden=true;
        $('confirm-save').checked=false;
    }
    function setProfileFile(name,data) {
        const url=URL.createObjectURL(new Blob([data],{type:'application/octet-stream'}));
        urls.push(url);
        $(name).href=url;
    }
    async function run(fn) {
        const ui=root.querySelectorAll('button,input');
        ui.forEach(n=>n.disabled=true);
        $('message').textContent='Checking…';
        try {await fn();}
        catch(e) { $('message').textContent=e.message || 'Could not restore that listener. Check both recovery items.'; }
        finally {ui.forEach(n=>n.disabled=false);}
    }
    function checkCode() {
        const raw=code.value.replace(/\s/g,'').toLowerCase();
        if(!/^[0-9a-f]{32}(-[0-9a-f]{32})?$/.test(raw)) throw Error('Enter the full private code or a previous unit ID.');
        return {unit:raw.slice(0,32),code:raw};
    }
    async function challenge() {
        return api('challenge',{...reference,recipient:owner.recipient,listener:owner.listener});
    }
    async function setup(restoring) {
        clearAuth();
        reference=checkCode();
        if(!collector && !restoring && reference.code.length===32) throw Error('Restore your existing backup to use just a unit ID.');
        if(restoring && !$('backup').files.length) throw Error('Choose your backup file.');
        try {
            owner=restoring?await recoverGuest($('backup').files[0],$('secret').value.trim()):await createGuest();
        } catch {
            throw Error(restoring?'Check the backup and the separate recovery secret.':'Open this page in a browser with secure Web Crypto support.');
        } finally { $('secret').value=''; }
        auth=await challenge();
        $('commit').textContent=auth.preflight?'Verify return route':collector?'Seal offline kit':'Activate or resume';
        $('restore').hidden=true;
        $('identity').hidden=false;
        $('album-title').textContent=auth.title;
        $('usb-option').hidden=!auth.usb;
        $('listener').textContent='Listener '+owner.listener;
        setProfileFile('get-backup',owner.backup);
        setProfileFile('get-secret',owner.secret);
        $('message').textContent='Your private key stays on this device.';
    }
    code.oninput=clearAuth;
    $('new-profile').onclick=()=>run(()=>setup(false));
    $('restore-profile').onclick=()=>{clearAuth();$('restore').hidden=false;};
    $('recover').onclick=()=>run(()=>setup(true));
    $('commit').onclick=()=>run(async()=>{
        if(!$('confirm-save').checked) throw Error('Save your backup and secret, then confirm this listener.');
        if(!auth) auth=await challenge();
        const usb=auth.usb && $('usb-file').files[0];
        if(usb && (usb.size!==auth.usb.bytes || await fingerprint(usb)!==auth.usb.digest)) {
            throw Error('That file does not match this USB insert. Choose the correct file or clear it for a full download.');
        }
        const answer=await answerGuest(owner,auth.challenge);
        const nonce=auth.nonce;
        auth=null;
        const result=await api('confirm',{...reference,nonce,answer,saved:true,confirmed:true});
        const delivery=$('delivery');
        delivery.hidden=false;
        if(result.preflight) {
            delivery.innerHTML='<h2>Return route verified</h2><p>Keep this unit ID with your backup. Once the store confirms payment, open this page with that ID and restore the same listener. You can also check here.</p><p class="unit"></p><button class="check-again">Check payment</button>';
            delivery.querySelector('.unit').textContent=result.unit;
            $('message').textContent='Saved for this listener. No copy has been issued.';
            $('commit').disabled=true;
            $('commit').hidden=true;
            delivery.querySelector('.check-again').onclick=()=>run(async()=>{
                const next=await challenge();
                if(next.preflight) { $('message').textContent='Still waiting for the store.';return; }
                auth=next;
                $('commit').textContent='Activate or resume';
                $('commit').hidden=false;
                $('confirm-save').checked=false;
                $('message').textContent='Payment confirmed. Approve this copy to activate.';
                $('delivery').hidden=true;
            });
            return;
        }
        delivery.innerHTML=`<div class="overline">${collector?'Offline kit prepared':'Your personal edition'}</div>
            <h2></h2><p>Keep your .vp3 file, the reviewer and the two recovery items. The download session lasts 15 minutes. Your file has no renewal timer.</p>
            <div class="buttons"></div><p class="unit"></p><small class="file-hash"></small>`;
        delivery.querySelector('h2').textContent=$('album-title').textContent;
        delivery.querySelector('.unit').textContent='Unit '+result.unit;
        delivery.querySelector('.file-hash').textContent=result.bytes.toLocaleString()+' bytes · SHA-256 '+result.digest;
        const downloaded=new Set();
        let finish;
        for(const name of ['media.vp3','review.html','root','snapshot.vp3t']) {
            const a=document.createElement('a');
            a.textContent=name;
            a.href=link(result.unit,name);
            a.className='download';a.download=name;
            a.addEventListener('click',()=>{downloaded.add(name);
                if(finish) finish.disabled=!(downloaded.has('media.vp3')&&downloaded.has('review.html'));});
            delivery.querySelector('.buttons').append(a);
        }
        if(!collector) {
            const play=document.createElement('button');
            play.className='primary play-owned';
            play.textContent='Open in .vp3 Player';
            play.onclick=()=>{
                // A one-use local pointer, never a credential or an unlock URL.
                try { sessionStorage.setItem('vp3:delivery',result.unit); } catch {}
                location.assign('/vp3-player.php#delivery');
            };
            delivery.querySelector('.buttons').prepend(play);
        }
        if(collector) {
            finish=document.createElement('button');
            finish.textContent='Continue to read-back';
            finish.disabled=true;
            finish.onclick=()=>{clearAuth();done(result);};
            delivery.append(finish);
        }
        $('message').textContent='Keep the personal copy and backup safe.';
        if(usb) {
            try {
                const local=await importUsb(usb,result);
                const href=URL.createObjectURL(local);
                urls.push(href);
                const a=delivery.querySelector('[download="media.vp3"]');
                a.href=href;
                a.textContent='Save imported .vp3';
                $('message').textContent='USB copy verified. Save your personal file before removing the drive.';
            } catch {
                $('message').textContent='Your listener is confirmed. Local import was interrupted. Download the complete media.vp3 below.';
            }
        }
        delivery.scrollIntoView({block:'nearest'});
    });
    return clearAuth;
}

export function prepareCollector(unit,api) {
    return new Promise((resolve,reject)=>{
        const dialog=document.createElement('dialog');
        dialog.className='handoff';
        dialog.innerHTML='<div class="row"><h2>Seal a collector kit</h2><button>Close</button></div><div class="kit-app"></div>';
        document.body.append(dialog);
        let finished=false;
        const dispose=claimPanel(dialog.querySelector('.kit-app'),api,true,unit,result=>{
            finished=true;
            dialog.close();
            resolve(result);
        });
        dialog.querySelector('button').onclick=()=>dialog.close();
        dialog.onclose=()=>{
            dispose();dialog.remove();
            if(!finished) reject(Error('Kit paused. Keep its saved recovery pair to resume.'));
        };
        dialog.showModal();
    });
}
const target=document.getElementById('claim-app');
if(target) {
    const code=location.hash.slice(1);
    history.replaceState(null,'',location.pathname);
    const clear=claimPanel(target,post,false,code);
    window.addEventListener('pagehide',clear);
}
