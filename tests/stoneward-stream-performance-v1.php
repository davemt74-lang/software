<?php
declare(strict_types=1);
// A disposable synthetic byte pattern. No account, database or recording is used.
if(PHP_SAPI!=='cli')exit;
require_once dirname(__DIR__).'/includes/music-provider-rendition-v1.php';
require_once dirname(__DIR__).'/includes/stoneward-hosted-playback-v1.php';
function stream_check(bool $ok,string $name):void {
    if(!$ok)throw new RuntimeException($name);
    echo "PASS $name\n";
}
$now=1800000000;
$expiry=vp3_stoneward_hosted_cache_expiry_v1(($now+300)*1000,$now);
stream_check($expiry>$now+61&&$expiry===$now+285&&vp3_stoneward_hosted_cache_expiry_v1(($now+48)*1000,$now)===$now+33,
    'A seek at 61 s reuses the signed grant with a 15 s safety margin and never extends a shorter ticket');
$denied=false;
try{vp3_stoneward_hosted_cache_expiry_v1(($now+15)*1000,$now);}catch(RuntimeException){$denied=true;}
stream_check($denied,'A near-expiry receipt is not cacheable');
$file=tmpfile();$blocks=[];
$block=MUSIC_PROVIDER_BLOCK_BYTES;
for($i=0;$i<16;$i++){
    $bytes=str_repeat(chr($i),$block);
    if(fwrite($file,$bytes)!==$block)throw new RuntimeException('Unable to seed synthetic blocks.');
    $blocks[]=hash('sha256',$bytes);
}
fflush($file);
$size=$block*16;
$media=['method'=>'GET','original_size'=>$size,'path'=>stream_get_meta_data($file)['uri'],
    'rendition'=>['blocks'=>$blocks,'size'=>$size,'prefix'=>'','offset'=>0]];
$times=[[],[]];
for($iteration=0;$iteration<110;$iteration++){
    $index=1+$iteration%14;
    $start=$index*$block+37;
    $media['range']=['start'=>$start,'length'=>4096,'end'=>$start+4095];
    foreach([$iteration%2,1-$iteration%2] as $compact){
        $then=hrtime(true);
        $span=music_provider_rendition_snapshot($media,(bool)$compact);
        $offset=$compact?0:$start;
        if(fseek($span,$offset)!==0||fread($span,4096)!==str_repeat(chr($index),4096))throw new RuntimeException('Synthetic seek mismatch');
        if($compact&&(fstat($span)['size']!==4096||stream_get_meta_data($span)['uri']!=='php://memory'))throw new RuntimeException('Expected an in-memory span');
        fclose($span);
        if($iteration>=10)$times[$compact][]=(hrtime(true)-$then)/1e6;
    }
}
foreach($times as $compact=>$measurements){
    sort($measurements);
    printf("%s, n=100 verified 4 KiB seeks, median %.3f ms, p95 %.3f ms\n",$compact?'Compact in-memory':'Legacy sparse',$measurements[49],$measurements[94]);
}
$media['range']=['start'=>$size-$block-8,'end'=>$size-$block+19,'length'=>28];
$span=music_provider_rendition_snapshot($media,true);
stream_check(stream_get_contents($span)===str_repeat(chr(14),8).str_repeat(chr(15),20),'Nonzero compact cross-block seek is byte exact');
fclose($span);fclose($file);
