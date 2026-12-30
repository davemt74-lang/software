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
// HTML parsing normalizes CRLF before CSP checks. Normalize before signing
// and before embedding modules so Windows and Unix exports are identical.
$lf=static fn(string $data): string=>str_replace(["\r\n","\r"],"\n",$data);
$template=$lf(file_get_contents($dir.'/shell.html'));
$policy="default-src 'none'; img-src blob:; media-src blob:; base-uri 'none'; form-action 'none'; object-src 'none'; ";
if (!$offline) {
    // Only an operator can stage a public reader bundle. Never follow a
    // requested filename, serve a personal archive or auto-fetch a release.
    $path=(string)getenv('VP3_PUBLIC_READER_ZIP');
    $sha=(string)getenv('VP3_PUBLIC_READER_SHA256');
    $available=$path!=='' && preg_match('/^[a-f0-9]{64}$/D',$sha)
        && stream_is_local($path) && !is_link($path) && is_file($path) && is_readable($path)
        && basename($path)==='VP3-Reader-Windows-x64.zip';
    if (isset($_GET['windows'])) {
        $fh=$available?fopen($path,'rb'):false;
        if (!$fh) { http_response_code(404); exit; }
        $hash=hash_init('sha256');
        $size=hash_update_stream($hash,$fh);
        if (!hash_equals($sha,hash_final($hash)) || !rewind($fh) || fread($fh,4)!=="PK\x03\x04" || !rewind($fh)) {
            fclose($fh);
            http_response_code(503);
            exit;
        }
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="VP3-Reader-Windows-x64.zip"');
        header('Content-Length: '.$size);
        if (($_SERVER['REQUEST_METHOD']??'GET')!=='HEAD') fpassthru($fh);
        fclose($fh);
        exit;
    }
    if ($available) {
        $template=str_replace('<!--READER-->', '<a download href="/vp3-player.php?windows=1">Keep Windows x64 reader</a>', $template);
    }
    header('Content-Security-Policy: '.$policy."frame-ancestors 'none'; frame-src 'self'; style-src 'self'; script-src 'self' 'wasm-unsafe-eval'; connect-src 'self'");
    echo str_replace('<!--PACK-->', '<link rel="stylesheet" href="/assets/vp3-player/player.css">'.
        '<script type="module" src="/assets/vp3-player/app.mjs"></script>', $template);
    exit;
}

// Save one versioned, self-contained reader. Only public source files are
// included. No album, listener credentials or previous browser state travel.
$map=[];
foreach (['wire','stream-hash','noble-edwards','trust','schema','media','owner','reader','corrections','recovery-trust','range-source','vp3m-guest','offline-decoder','audio','private-state','library','fast-hash','edition','extras','recovery','control','devices','app'] as $name) {
    $sub=in_array($name,['offline-decoder','audio','private-state','library','fast-hash','edition','extras','recovery','control','devices','app'],true)?'vp3-player':'vp3m';
    $path=__DIR__.'/assets/'.$sub.'/'.$name.'.mjs';
    if ($name==='vp3m-guest') $path=__DIR__.'/assets/vp3m-guest.mjs';
    if (!is_readable($path) || !filesize($path)) { http_response_code(503); exit; }
    $map[$name]=base64_encode($lf(file_get_contents($path)));
}
// Only an offline build operator can select a public trust history.
// HTTP parameters, filenames and album contents cannot supply these pins.
$history=null;
if (PHP_SAPI==='cli' && ($base=getenv('VP3_READER_HISTORY'))) {
    $history=[];
    foreach (['root'=>'root','snapshot'=>'snapshot.vp3t','current'=>'current.vp3t','incident'=>'incident'] as $key=>$name) {
        $path=$base.'/'.$name;
        if (!is_file($path) && $key==='incident') continue;
        if (!is_file($path) || !filesize($path) || filesize($path)>1048576) throw new RuntimeException('Missing verification record');
        $history[$key]=base64_encode(file_get_contents($path));
    }
}
$js='const historyPin='.json_encode($history,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).";\n".'const bundle='.json_encode($map,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).";\n".<<<'JS'
const urls={};
try {
    for (const [name,bytes] of Object.entries(bundle)) {
        const source=new TextDecoder().decode(Uint8Array.from(atob(bytes),c=>c.charCodeAt(0)));
        const code=source.replace(/from ['"](?:\.\/(?:vp3m\/)?|\.\.\/(?:vp3m\/)?)([a-z0-9-]+)\.mjs['"]/g,(_,dep)=>{
            if (!urls[dep]) throw Error('Incompatible reader modules');
            return "from '"+urls[dep]+"'";
        });
        urls[name]=URL.createObjectURL(new Blob([code],{type:'text/javascript'}));
    }
    if(historyPin) globalThis.VP3_RETAINED=Object.freeze(historyPin);
    const decoder=await import(urls['offline-decoder']);
    (await import(urls.audio)).installDecoder(decoder.decodeWindow);
    await import(urls.app);
} catch {
    document.getElementById('notice').textContent='Unable to load this offline reader. Keep your previous working copy.';
} finally {
    for (const url of Object.values(urls)) URL.revokeObjectURL(url);
}
JS;
$js=$lf($js);
$css=$lf(file_get_contents($dir.'/player.css'));
$sha=static fn($data)=>"'sha256-".base64_encode(hash('sha256',$data,true))."'";
$policy.="style-src ".$sha($css)."; script-src blob: 'wasm-unsafe-eval' ".$sha($js)."; connect-src 'none'";
header('Content-Security-Policy: '.$policy."; frame-ancestors 'none'");
header('Content-Disposition: attachment; filename="VP3-Player-'.substr(hash('sha256',$js.$css.$template),0,10).'.html"');
echo str_replace('<!--PACK-->', '<meta http-equiv="Content-Security-Policy" content="'.$policy.'">'.
    '<style>'.$css.'</style><script type="module">'.$js.'</script>', $template);
