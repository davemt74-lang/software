<?php
declare(strict_types=1);

// Only this explicit public reader bundle can enter Music's Cache Storage.
// A new bundle installs under a new name. An interrupted install leaves the
// previous working version in place until the replacement activates.
define('VP3_MUSIC_WORKER',true);
require __DIR__.'/music.php';
require __DIR__.'/music-icon.php';
header('Content-Type: text/javascript; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: default-src \'none\'; connect-src \'self\'');
$files=['music.php'=>hash('sha256',vp3_music_shell()),
    'music-icon.php'=>hash('sha256',vp3_music_icon(192)),
    'music-icon.php?size=512'=>hash('sha256',vp3_music_icon(512))];
$names=['music.webmanifest','player.css','offline.mjs','app.mjs','control.mjs','devices.mjs','edition.mjs','extras.mjs','recovery.mjs','../vp3m-guest.mjs','private-state.mjs','audio.mjs','library.mjs','fast-hash.mjs'];
foreach (['wire','trust','media','noble-edwards','owner','range-source','reader','corrections','recovery-trust','schema','stream-hash'] as $name) {
    $names[]='../vp3m/'.$name.'.mjs';
}
foreach ($names as $name) {
    $file=__DIR__.'/'.$name;
    if (!is_readable($file) || !filesize($file)) { http_response_code(503); exit; }
    $files[$name]=hash_file('sha256',$file);
}
$bundle=json_encode($files,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
echo "const files=".$bundle.", version='".hash('sha256',$bundle.hash_file('sha256',__FILE__))."';\n";
?>
const scope=self.registration.scope
const prefix='vp3-music-reader-v1:'
const cacheName=prefix+version
const targets=new Map(Object.entries(files).map(([path,digest])=>[new URL(path,scope).href,digest]))
const start=new URL('music.php',scope).href

// Cache Storage belongs to the origin. Validate each match before use,
// including when restoring an interrupted install or revisiting an old tab.
async function matches(response,url) {
    if(response?.status!==200 || response.url!==url) return false
    const bytes=await response.clone().arrayBuffer()
    const hash=await crypto.subtle.digest('SHA-256',bytes)
    const actual=Array.from(new Uint8Array(hash),b=>b.toString(16).padStart(2,'0')).join('')
    return actual===targets.get(url)
}
async function readAsset(cache,url) {
    const saved=await cache.match(url,{ignoreVary:true})
    if(await matches(saved,url)) return {response:saved,cached:true}
    const response=await fetch(url,{credentials:'omit',mode:'same-origin',cache:'no-store',
        redirect:'error',referrerPolicy:'no-referrer'})
    if(!await matches(response,url)) throw Error('Reader version changed')
    await cache.put(url,response.clone())
    return {response,cached:false}
}
async function prepare() {
    const cache=await caches.open(cacheName)
    for(const url of targets.keys()) await readAsset(cache,url)
}
self.addEventListener('install',event=>event.waitUntil(prepare()))
self.addEventListener('activate',event=>event.waitUntil((async()=>{
    await self.clients.claim()
    for(const name of await caches.keys())
        if(name.startsWith(prefix)&&name!==cacheName) await caches.delete(name)
})()))
self.addEventListener('message',event=>{
    if(event.data!=='vp3-static-check' || event.source?.url!==start || !event.ports[0]) return
    const reply=ready=>event.ports[0].postMessage({ready})
    event.waitUntil(prepare().then(()=>reply(true),()=>reply(false)))
})
self.addEventListener('fetch',event=>{
    const request=event.request
    if(request.method!=='GET'||request.headers.has('Range')||!targets.has(request.url)) return
    event.respondWith((async()=>{
        const cache=await caches.open(cacheName)
        const {response:saved,cached}=await readAsset(cache,request.url)
        if(request.url!==start || !cached) return saved
        // Identify a cache-backed cold launch separately from online setup.
        const headers=new Headers(saved.headers)
        for(const key of ['content-encoding','content-length','etag','last-modified']) headers.delete(key)
        const html=(await saved.text()).replace('<html lang="en">','<html lang="en" data-cached-music="true">')
        return new Response(html,{headers})
    })())
})
