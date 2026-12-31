<?php
declare(strict_types=1);
// A separate, opaque-origin SDK client. No cookies, storage, same-origin
// access, opener, provider connection, player file or listener identity.
if (!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)) {http_response_code(405); exit;}
$script=<<<'JS'
if(parent!==window) {
    const {port1:port,port2}=new MessageChannel()
    let session,seq=0
    const buttons=document.querySelectorAll('button')
    port.onmessage=({data})=>{
        if(data.v!==1||data.end) {
            for(const button of buttons) button.disabled=true
            document.querySelector('output').textContent='Session closed'
        } else if(data.session && !session) {
            session=data.session
            for(const button of buttons) button.disabled=false
            send('status')
        } else if(data.seq===seq) document.querySelector('output').textContent=data.playing?'Playing':'Paused'
    }
    function send(action) {
        if(session) port.postMessage(JSON.stringify({v:1,session,seq:++seq,action}))
    }
    for(const button of buttons) button.onclick=()=>send(button.value)
    window.addEventListener('pagehide',()=>port.close(),{once:true})
    // The parent checks the exact frame reference. Only the one-time port is passed.
    parent.postMessage('vp3-controller-ready-v1','*',[port2])
}
JS;
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: sandbox allow-scripts; default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'; style-src 'unsafe-inline'; script-src 'sha256-".base64_encode(hash('sha256',$script,true))."'");
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Temporary playback controls</title>
<style>
body{margin:0;font:14px system-ui;color:#bcd4cd}
div{display:flex;gap:6px;margin-bottom:6px}
button{flex:1;min-width:0;border:1px solid #497b6e;background:#162b29;border-radius:12px;padding:12px 0;font-size:17px;color:#bfeeda;cursor:pointer}
button:focus-visible{outline:2px solid white;outline-offset:-3px}
</style></head><body>
<div><button value="previous" aria-label="Previous track" disabled>◀◀</button><button value="play" disabled>Play</button>
<button value="pause" disabled>Pause</button><button value="next" aria-label="Next track" disabled>▶▶</button></div>
<output aria-live="polite">Connecting…</output>
<script><?= $script ?></script></body></html>
