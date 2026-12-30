import {createGuest,recoverGuest,answerGuest} from '../vp3m-guest.mjs';
import {ENVELOPE,MAX} from '../vp3m/wire.mjs';

// A retry note can be reopened on another private browser. It contains no
// secret or backup and cannot authorize delivery. Only the issuing origin and
// the original recipient can reuse it with the normal proof of ownership.
const text=new TextEncoder();
// Keep the original encrypted record and issuer proof unchanged. An outer
// type label survives renaming and MIME loss when a file moves between devices.
const retryTag=text.encode('VP3R/1:retry:'),receiptTag='VP3R/1:receipt:';
async function retryKey(profile,iv) {
    const source=await crypto.subtle.importKey('raw',text.encode(profile.secret),'HKDF',false,['deriveKey']);
    return crypto.subtle.deriveKey({name:'HKDF',hash:'SHA-256',salt:iv,info:text.encode('VP3/1/retry')},
        source,{name:'AES-GCM',length:256},false,['encrypt','decrypt']);
}
function retryParams(profile,iv) {
    const binding=['VP3R/1',location.origin,profile.listener,profile.recipient];
    return {name:'AES-GCM',iv,additionalData:text.encode(JSON.stringify(binding))};
}
async function makeRetry(profile,ref) {
    const iv=crypto.getRandomValues(new Uint8Array(12));
    const ciphertext=await crypto.subtle.encrypt(retryParams(profile,iv),await retryKey(profile,iv),text.encode(ref.code));
    return new Blob([retryTag,iv,ciphertext],{type:'application/vnd.vp3.retry'});
}
async function readRetry(file,profile) {
    try {
        if(!file) throw Error();
        const legacy=[60,93].includes(file.size);
        if(!legacy && ![60,93].includes(file.size-retryTag.length)) throw Error();
        const saved=new Uint8Array(await file.arrayBuffer());
        if(!legacy && !retryTag.every((byte,i)=>saved[i]===byte)) throw Error();
        const bytes=legacy?saved:saved.subarray(retryTag.length),iv=bytes.slice(0,12);
        const plain=await crypto.subtle.decrypt(retryParams(profile,iv),await retryKey(profile,iv),bytes.slice(12));
        const code=new TextDecoder().decode(plain);
        if(!/^[0-9a-f]{32}(-[0-9a-f]{32})?$/.test(code)) throw Error();
        return code;
    } catch { throw Error('Choose the saved retry file for this listener on the original site.'); }
}

function showTransfer(canvas,code) {
    if(!window.qrcode) throw Error('Open the original invitation directly on your own device.');
    const qr=window.qrcode(0,'Q');
    qr.addData(location.origin+'/vp3-claim.php#'+code);
    qr.make();
    const size=qr.getModuleCount(),scale=6;
    canvas.width=canvas.height=(size+8)*scale;
    const g=canvas.getContext('2d');
    g.fillStyle='#fff';
    g.fillRect(0,0,canvas.width,canvas.height);
    g.fillStyle='#000';
    for(let y=0;y<size;y++) for(let x=0;x<size;x++)
        if(qr.isDark(y,x)) g.fillRect((x+4)*scale,(y+4)*scale,scale,scale);
}

async function capacity(offer,display) {
    const size=offer.bytes;
    if(!Number.isSafeInteger(size)||size<=ENVELOPE||size>MAX ||
       (offer.usb && size!==offer.usb.bytes+ENVELOPE)) {
        throw Error('Check this edition with its publisher before assigning a listener.');
    }
    const need=2*size+2*1048576; // Reserve staging, final copy and reader materials.
    let quota,usage;
    try { ({quota,usage}=await navigator.storage.estimate()); } catch {}
    const known=Number.isFinite(quota)&&Number.isFinite(usage);
    display.textContent='Personal file · '+size.toLocaleString()+' bytes. Allow '+Math.ceil(need/1048576)+
        ' MiB for import and recovery. '+(known?'Estimated browser space · '+Math.max(0,Math.floor((quota-usage)/1048576))+' MiB.':
        'Storage estimates are unavailable. Check space in device settings.');
    if(known && quota-usage<need && !offer.assigned)
        throw Error('Low space. Free storage or open the invitation on a private phone or computer before claiming.');
}

async function post(action,body) {
    let response,data;
    try {
        response=await fetch('/vp3-claim.php',{method:'POST',cache:'no-store',credentials:'same-origin',redirect:'error',
            headers:{'Content-Type':'application/json','X-VP3-Claim':'private-test'},body:JSON.stringify({action,...body})});
        data=await response.json();
    } catch {
        throw Error(action==='confirm'?'Delivery interrupted. Retry here or use your backup, separate secret and saved retry file to resume the same copy.':
            'The issuer is unreachable. Keep this invitation and try again online.');
    }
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
        <label>${collector?'Collector unit':'Private code or previous unit ID'}<input class="claim-code" type="password" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="90"></label>
        <p>${collector?'Create an offline profile for this kit. Seal its recovery materials separately.':
            'Scanning opens this page. Only your confirmation assigns a copy. For a previously claimed unit, restore the original listener below.'}</p>
        <div class="transfer" hidden>
            <div class="buttons"><button class="primary own-device">This is my private device</button>
            <button class="transfer-device">Move invitation to another device</button></div>
            <p>On a borrowed device, move the invitation before creating or restoring a listener. The original code stays private.</p>
            <div class="transfer-box" hidden>
                <p>Scan on your private phone. This QR contains the invitation. Keep it out of photos and close it when done.</p>
                <canvas class="handoff-qr" aria-label="Private invitation"></canvas>
                <button class="clear-transfer">Clear invitation</button>
            </div>
        </div>
        <div class="personal">
        <div class="buttons"><button class="primary new-profile">Create private listener</button>
        <button class="restore-profile">Use existing backup</button></div>
        <div class="restore box" hidden><label>Listener backup<input class="backup" type="file" accept=".vp3b"></label>
        <label>Recovery secret<input class="secret" type="password" autocomplete="off" spellcheck="false"></label>
        <label class="retry-label">Saved retry file (optional)<input type="file" class="retry" accept=".vp3r"></label>
        <button class="recover">Restore locally</button></div>
        <details class="assistance box" hidden>
            <summary>Lost your listener credentials?</summary>
            <p>First try your saved backup and secret offline. For a claimed copy, enter the unit ID above. A private test operator must separately verify you as the original recipient. A service code or purchase number cannot replace either proof.</p>
            <label>Private owner receipt (paste the entire line)<input class="owner-receipt" type="password" autocomplete="off" spellcheck="false" maxlength="96"></label>
            <label>One-use operator approval<input class="approval" type="password" autocomplete="off" spellcheck="false" maxlength="64"></label>
            <p>Replacement changes online delivery for this unit only. Old offline kits still work. Keep every older backup until all your copies open with the new one.</p>
            <button class="replace-owner">Prepare new credentials</button>
            <details><summary>Already replaced another copy?</summary>
                <p>Reuse that newer backup for the same listener across both stores.</p>
                <label>Newer backup<input class="newer-backup" type="file" accept=".vp3b"></label>
                <label>Separate secret<input class="newer-secret" type="password" autocomplete="off" spellcheck="false"></label>
                <button class="reuse-owner">Use newer credentials</button>
            </details>
        </details>
        <p class="capacity"></p>
        <div class="identity" hidden>
        <small class="listener"></small><h3 class="album-title"></h3>
        <div class="usb-option" hidden>
            <label>Import from USB or Files (optional)<input type="file" class="usb-file" accept=".vp3"></label>
            <p>Select the locked .vp3 to use the audio already on your device. Leave this blank for a complete download. The original stays unchanged.</p>
        </div>
        <p>Save both items outside shared or synced folders. Store the secret separately. Anyone with both can act as this listener.</p>
        <div class="buttons"><a class="download get-backup" download="listener.vp3b">Save backup</a>
        <a class="download get-secret" download="recovery-secret.txt">Save secret</a></div>
        <div class="read-back" hidden>
            <a class="download get-retry" download="resume.vp3r">Save retry file</a>
            <p>Keep this encrypted reference with your private backup. Reopen your saved files here before activating. A retry on this site uses the same listener even if the browser closes.</p>
            <label class="check-backup-label">Saved listener backup<input type="file" class="check-backup" accept=".vp3b"></label>
            <label class="check-secret-label">Separate recovery secret<input type="password" class="check-secret" autocomplete="off" spellcheck="false"></label>
            <label>Saved retry file<input type="file" class="check-retry" accept=".vp3r"></label>
            <button class="test-recovery">Check saved files</button>
            <small class="check-status"></small>
        </div>
        <label class="check"><input type="checkbox" class="confirm-save"> I saved both items and confirm this listener for this exact copy.</label>
        <button class="primary commit">${collector?'Seal offline kit':'Activate or resume'}</button></div>
        </div><div class="message" role="status" aria-live="polite"></div></div>
        <div class="delivery box" hidden></div>`;
    const $=selector=>root.querySelector('.'+selector);
    const code=$('claim-code');
    code.value=initial;
    code.readOnly=collector;
    if(collector) code.type='text';
    let owner,auth,reference,urls=[],verified=false,restored=false,closed=false;
    $('personal').hidden=!collector;
    $('transfer').hidden=collector;
    $('retry-label').hidden=$('assistance').hidden=collector;
    function clearAssistance() {
        for(const key of ['owner-receipt','approval','newer-backup','newer-secret']) $(key).value='';
        $('assistance').open=false;
    }
    function clearAuth() {
        owner=null;auth=null;reference=null;verified=restored=false;
        $('commit').hidden=false;
        for(const url of urls) URL.revokeObjectURL(url);
        urls=[];
        for(const key of ['listener','album-title','check-status','capacity','delivery','message']) $(key).replaceChildren();
        for(const key of ['check-backup','check-secret','check-retry','usb-file']) $(key).value='';
        $('handoff-qr').width=0;
        $('transfer-box').hidden=true;
        $('read-back').hidden=true;
        $('identity').hidden=true;
        $('usb-option').hidden=true;
        $('delivery').hidden=true;
        $('confirm-save').checked=false;
    }
    function reset() {
        clearAuth();clearAssistance();
        for(const key of ['backup','secret','retry']) $(key).value='';
        $('restore').hidden=true;
        $('personal').hidden=true;
        $('own-device').hidden=false;
    }
    $('own-device').onclick=()=>{
        reset();
        $('own-device').hidden=true;
        $('personal').hidden=false;
    };
    $('transfer-device').onclick=()=>run(()=>{
        reset();
        showTransfer($('handoff-qr'),checkCode().code);
        $('transfer-box').hidden=false;
        $('message').textContent='Only the invitation moves. No purchase is claimed by scanning.';
    });
    $('clear-transfer').onclick=()=>{reset();code.value='';};
    function setProfileFile(name,data,type='application/octet-stream') {
        const url=URL.createObjectURL(data instanceof Blob?data:new Blob([data],{type}));
        urls.push(url);
        $(name).href=url;
    }
    async function run(fn) {
        if(closed) return;
        const ui=root.querySelectorAll('button,input');
        ui.forEach(n=>n.disabled=true);
        $('message').textContent='Checking…';
        try {await fn();}
        catch(e) { $('message').textContent=e.message || 'Could not restore that listener. Check both recovery items.'; }
        finally {
            if(closed) reset();
            ui.forEach(n=>n.disabled=false);
        }
    }
    function checkCode() {
        const raw=code.value.replace(/\s/g,'').toLowerCase();
        if(!/^[0-9a-f]{32}(-[0-9a-f]{32})?$/.test(raw)) throw Error('Enter the full private code or a previous unit ID.');
        return {unit:raw.slice(0,32),code:raw};
    }
    async function challenge() {
        if(closed) throw Error();
        const result=await api('challenge',{...reference,recipient:owner.recipient,listener:owner.listener,version:owner.version});
        if(!collector) await capacity(result,$('capacity'));
        if(closed || result.unit!==reference.unit || result.challenge.unit!==reference.unit) throw Error('Check the delivery reference.');
        return {...result,started:Date.now()};
    }
    async function setup(restoring,replace=false) {
        clearAuth();
        const retry=!collector && !replace && restoring && $('retry').files[0];
        if(!retry) reference=checkCode();
        if(!collector && !replace && !restoring && reference.code.length===32) throw Error('Restore your existing backup to use just a unit ID.');
        const backup=$(replace?'newer-backup':'backup').files[0],secret=$(replace?'newer-secret':'secret');
        if(restoring && !backup) throw Error('Choose your backup file.');
        let target;
        try {
            if(replace) {
                const saved=$('owner-receipt').value.trim(),approval=$('approval').value.trim();
                const receipt=saved.startsWith(receiptTag)?saved.slice(receiptTag.length):saved;
                if(![receipt,approval].every(v=>/^[a-f0-9]{64}$/.test(v))) throw Error('Enter both private recovery proofs.');
                reference={code:reference.unit,unit:reference.unit,receipt,approval,replace:true};
                target=await api('assistance',reference);
                if(closed) return;
            }
            try {
                owner=restoring?await recoverGuest(backup,secret.value.trim()):await createGuest(target);
            } catch {
                throw Error(restoring?'Check the backup and the separate recovery secret.':'Open this page in a browser with secure Web Crypto support.');
            }
            if(replace && restoring && (!target.canReuse || target.listener!==owner.listener || owner.version<2)) {
                owner=null;
                throw Error('Choose a newer backup for this same listener.');
            }
        } finally { secret.value=''; }
        if(retry) {
            const saved=await readRetry(retry,owner);
            if(code.value && checkCode().unit!==saved.slice(0,32)) throw Error('That saved reference is for a different copy.');
            code.value=saved;
            reference=checkCode();
        }
        try { auth=await challenge(); }
        catch(error) { owner=null; throw error; }
        restored=restoring;
        verified=collector || !!retry || (!replace && restored && auth.assigned);
        if(!verified) {
            setProfileFile('get-retry',await makeRetry(owner,reference));
            $('read-back').hidden=false;
            $('check-backup-label').hidden=$('check-secret-label').hidden=restored;
        }
        clearAssistance();
        $('commit').textContent=replace?'Confirm credential replacement':auth.preflight?'Verify return route':collector?'Seal offline kit':'Activate or resume';
        $('restore').hidden=true;
        $('identity').hidden=false;
        $('album-title').textContent=auth.title;
        $('usb-option').hidden=!auth.usb;
        $('listener').textContent='Listener '+owner.listener+' · Credential '+owner.version;
        setProfileFile('get-backup',owner.backup);
        setProfileFile('get-secret',owner.secret);
        $('message').textContent=replace?'Check your saved files before replacement. If delivery is interrupted, use these credentials with the unit ID to resume.':'Your private key stays on this device.';
    }
    code.oninput=()=>{clearAuth();clearAssistance();};
    $('replace-owner').onclick=()=>run(()=>setup(false,true));
    $('reuse-owner').onclick=()=>run(()=>setup(true,true));
    $('new-profile').onclick=()=>run(()=>{
        $('restore').hidden=true;
        for(const key of ['backup','secret','retry']) $(key).value='';
        return setup(false);
    });
    $('restore-profile').onclick=()=>{clearAuth();$('restore').hidden=false;};
    $('recover').onclick=()=>run(()=>setup(true));
    $('test-recovery').onclick=()=>run(async()=>{
        verified=false;
        $('check-status').textContent='';
        let saved=owner;
        try {
            if(!restored) saved=await recoverGuest($('check-backup').files[0],$('check-secret').value.trim());
            if(saved.listener!==owner.listener || saved.recipient!==owner.recipient) throw Error();
        } catch {
            throw Error('Reopen the matching backup and enter its separate secret.');
        } finally { $('check-secret').value=''; }
        const value=await readRetry($('check-retry').files[0],saved);
        if(value!==reference.code) throw Error('Reopen the retry file for this copy.');
        verified=true;
        $('check-status').textContent='Listener and retry file checked locally.';
        $('message').textContent='Confirm this listener to continue.';
    });
    $('commit').onclick=()=>run(async()=>{
        if(!verified) throw Error('Check your saved files before assigning this copy.');
        if(!$('confirm-save').checked) throw Error('Save your backup and secret, then confirm this listener.');
        if(!auth || Date.now()-auth.started>100000) auth=await challenge();
        if(!collector) await capacity(auth,$('capacity'));
        const usb=auth.usb && $('usb-file').files[0];
        if(usb && (usb.size!==auth.usb.bytes || await fingerprint(usb)!==auth.usb.digest)) {
            throw Error('That file does not match this USB insert. Choose the correct file or clear it for a full download.');
        }
        const answer=await answerGuest(owner,auth.challenge);
        if(closed) throw Error();
        const nonce=auth.nonce;
        auth=null;
        const result=await api('confirm',{...reference,nonce,answer,saved:true,confirmed:true});
        if(closed) return;
        const replaced=reference.replace;
        if(replaced) {
            reference={unit:result.unit,code:result.unit};
            $('commit').hidden=true;
        }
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
            <h2></h2><p>Keep your personal .vp3, root, snapshot and player with your listener backup. Store your recovery secret separately. The download session lasts 15 minutes. Your file has no renewal timer.</p>
            <div class="buttons"></div><p class="unit"></p><small class="file-hash"></small>`;
        delivery.querySelector('h2').textContent=$('album-title').textContent;
        delivery.querySelector('.unit').textContent='Unit '+result.unit+' · Credential '+result.version;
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
            if(result.updatesUnavailable) {
                const warning=document.createElement('p')
                warning.textContent='Signed recording updates need repair. Keep earlier copies and contact the issuer. You can still save your album.'
                delivery.append(warning)
            }
            if(result.updates?.length) {
                const details=document.createElement('section')
                const summary=document.createElement('p')
                summary.textContent='Optional signed recording corrections · '+result.updates.length+
                    ' files. Save all alongside this edition and open them in the retained player. Keep earlier files with their original backup.'
                details.append(summary)
                for(const {name,bytes} of result.updates) {
                    const linkEl=document.createElement('a')
                    linkEl.className='download'
                    linkEl.href=link(result.unit,name)
                    linkEl.download=name
                    linkEl.textContent='Save '+name+' · '+bytes.toLocaleString()+' bytes'
                    details.append(linkEl)
                }
                delivery.append(details)
            }
            const note=document.createElement('p');
            note.textContent=(replaced?'Keep the earlier offline kit until you have tested this replacement. ':'')+
                'Save your private receipt separately outside shared or synced folders. It can help an operator verify a future replacement. Offline playback never requires it.';
            const receipt=document.createElement('a');
            receipt.className='download get-receipt';
            receipt.download='owner-'+result.unit+'-v'+result.version+'.txt';
            receipt.textContent='Save private receipt';
            delivery.append(note,receipt);
            setProfileFile('get-receipt',receiptTag+result.receipt,'application/vnd.vp3.receipt');
            const play=document.createElement('button');
            play.className='primary play-owned';
            play.textContent='Open in .vp3 Player';
            play.onclick=()=>{
                // A one-use local pointer, never a credential or an unlock URL.
                try { sessionStorage.setItem('vp3:delivery',result.unit); }
                catch {
                    $('message').textContent='This browser cannot transfer the session. Save the media, root and snapshot, then open your personal file in Music.';
                    return;
                }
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
    return ()=>{closed=true;code.value='';reset();};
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
    const clear=claimPanel(target,post,false,/^[a-f0-9]{32}(-[a-f0-9]{32})?$/i.test(code)?code:'');
    window.addEventListener('pagehide',clear);
    window.addEventListener('pageshow',event=>{if(event.persisted) location.reload();});
}
