<?php
declare(strict_types=1);

// A neutral reader surface. No storefront session, analytics, artist scripts,
// entitlement lookups, or ambient login are needed to play a local purchase.
if (!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)) { http_response_code(405); exit; }
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cross-Origin-Opener-Policy: same-origin');
header('Cross-Origin-Resource-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header('X-Frame-Options: DENY');
$offline=isset($_GET['offline']);
$dir=__DIR__.'/assets/vp3-player';
$template=file_get_contents($dir.'/shell.html');
$policy="default-src 'none'; img-src blob:; media-src blob:; base-uri 'none'; form-action 'none'; object-src 'none'; ";
if (!$offline) {
    header('Content-Security-Policy: '.$policy."frame-ancestors 'none'; style-src 'self'; script-src 'self' 'wasm-unsafe-eval'; connect-src 'self'");
    echo str_replace('<!--PACK-->', '<link rel="stylesheet" href="/assets/vp3-player/player.css">'.
        '<script type="module" src="/assets/vp3-player/app.mjs"></script>', $template);
    exit;
}

// Save one versioned, self-contained reader. Only public source files are
// included. No album, listener credentials or previous browser state travel.
$map=[];
foreach (['wire','stream-hash','noble-edwards','trust','schema','media','owner','reader','range-source','audio','private-state','library','fast-hash','app'] as $name) {
    $sub=in_array($name,['audio','private-state','library','fast-hash','app'],true)?'vp3-player':'vp3m';
    $path=__DIR__.'/assets/'.$sub.'/'.$name.'.mjs';
    if (!is_readable($path) || !filesize($path)) { http_response_code(503); exit; }
    $map[$name]=base64_encode(file_get_contents($path));
}
$js='const bundle='.json_encode($map,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).";\n".<<<'JS'
const urls={};
try {
    for (const [name,bytes] of Object.entries(bundle)) {
        const source=new TextDecoder().decode(Uint8Array.from(atob(bytes),c=>c.charCodeAt(0)));
        const code=source.replace(/from ['"](?:\.\/|\.\.\/vp3m\/)([a-z-]+)\.mjs['"]/g,(_,dep)=>{
            if (!urls[dep]) throw Error('Incompatible reader modules');
            return "from '"+urls[dep]+"'";
        });
        urls[name]=URL.createObjectURL(new Blob([code],{type:'text/javascript'}));
    }
    await import(urls.app);
} catch {
    document.getElementById('notice').textContent='Unable to load this offline reader. Keep your previous working copy.';
} finally {
    for (const url of Object.values(urls)) URL.revokeObjectURL(url);
}
JS;
$css=str_replace(["\r\n","\r"],"\n",file_get_contents($dir.'/player.css'));
$sha=static fn($data)=>"'sha256-".base64_encode(hash('sha256',$data,true))."'";
$policy.="style-src ".$sha($css)."; script-src blob: 'wasm-unsafe-eval' ".$sha($js)."; connect-src 'none'";
header('Content-Security-Policy: '.$policy."; frame-ancestors 'none'");
header('Content-Disposition: attachment; filename="VP3-Player-'.substr(hash('sha256',$js.$css.$template),0,10).'.html"');
echo str_replace('<!--PACK-->', '<meta http-equiv="Content-Security-Policy" content="'.$policy.'">'.
    '<style>'.$css.'</style><script type="module">'.$js.'</script>', $template);
