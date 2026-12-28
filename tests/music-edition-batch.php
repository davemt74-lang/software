<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/includes/music-edition-batch.php';
function rehearsal_check(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
function rehearsal_blocked(string $code,callable $step):void {
    try{$step();}catch(MusicProviderV1Exception $error){if($error->publicCode===$code)return;throw $error;}
    throw new RuntimeException('Expected '.$code);
}
if(($argv[1]??'')==='--race'){
    $db=music_batch_db($argv[2]);
    $code=trim(fgets(STDIN));
    try{
        if($argv[3]==='print')echo music_batch_sheets($db,true)[0][1]===null?'blank':'replaced';
        else{music_batch_claim($db,2,$code,true,hash('sha256',$argv[3]));echo 'claimed';}
    }catch(MusicProviderV1Exception $error){echo $error->publicCode;}
    exit;
}

umask(0077);
$root=sys_get_temp_dir().'/vp3-unit-test-'.bin2hex(random_bytes(12));
if(!mkdir($root,0700))throw new RuntimeException('Private directory unavailable');
try{
    $db=music_batch_db($root,true);
    $result=music_batch_prepare($db,$root);
    rehearsal_check($result===['consumed'=>102,'usable'=>100,'failed'=>2],'read-back failures');
    rehearsal_check(count(glob($root.'/carriers/*'))===100&&count(glob($root.'/inserts/*'))===100,'separate carriers and inserts');
    $copy=file_get_contents($root.'/carriers/drive-005-unit-004.vp3');
    $key=file_get_contents($root.'/inserts/unit-004.key');
    rehearsal_check(hash('sha256',$copy)===music_batch_unit($db,4)['edition']&&substr($copy,0,5)==="VP3P\1",'replacement identity');
    $data=openssl_decrypt(substr($copy,17,-16),'aes-256-gcm',hex2bin($key),OPENSSL_RAW_DATA,substr($copy,5,12),substr($copy,-16),substr($copy,0,5));
    $size=unpack('V',substr($data,0,4))[1];
    $json=json_decode(substr($data,4,$size),true,16,JSON_THROW_ON_ERROR);
    rehearsal_check($json['files'][0]===['name'=>'silence.wav','size'=>16044,'type'=>'audio/wav']&&substr($data,4+$size,4)==='RIFF','reader contract');
    $pages=music_batch_sheets($db);
    $cells=array_merge(...$pages);
    rehearsal_check(count($pages)===13&&count($cells)===104&&count(array_unique(array_column($cells,'code')))===100,'sheet layout');
    rehearsal_check(array_slice($cells,-4)===array_fill(0,4,null),'unused cells');
    $html=music_batch_print($pages);
    rehearsal_check(substr_count($html,'<article data-token=')===100&&str_contains($html,'qr.createSvgTag('),'printable QR inserts');
    $first=$cells[0]['code'];$buyer=bin2hex(random_bytes(32));
    rehearsal_check(music_batch_claim($db,1,$first)['confirmation_required']&&music_batch_unit($db,1)['unit_state']==='issued','scan must be read only');
    $receipt=music_batch_claim($db,1,$first,true,$buyer);
    rehearsal_blocked('unit_used',fn()=>music_batch_claim($db,1,$first,true,$buyer));
    rehearsal_blocked('recovery_denied',fn()=>music_batch_resume($db,1,'wrong'));
    rehearsal_check(music_batch_resume(music_batch_db($root),1,$buyer)===$receipt,'resume interrupted receipt');
    $reprint=array_merge(...music_batch_sheets($db,true));
    rehearsal_check($reprint[0]===null&&$reprint[1]['slot']===2&&count(array_filter($reprint))===99,'blank consumed inserts');
    rehearsal_blocked('unit_used',fn()=>music_batch_claim($db,2,$cells[1]['code'],true,$buyer));
    // Two independent customers and a reprint compete for the same generation.
    $children=[];
    foreach(['one','two','print'] as $op){
        $process=proc_open([PHP_BINARY,__FILE__,'--race',$root,$op],[['pipe','r'],['pipe','w'],STDERR],$pipes);
        $children[]=[$process,$pipes];
    }
    foreach($children as [$process,$pipes]){fwrite($pipes[0],$reprint[1]['code']."\n");fclose($pipes[0]);}
    $results=[];
    foreach($children as [$process,$pipes]){
        $results[]=stream_get_contents($pipes[1]);fclose($pipes[1]);
        rehearsal_check(proc_close($process)===0,'child execution');
    }
    sort($results);
    rehearsal_check($results===['blank','claimed','unit_used']||$results===['replaced','unit_used','unit_used'],'reprint and claims must serialize');
    $unit=music_batch_unit($db,3);
    for($i=0;$i<2;$i++)music_edition_unit($db,$unit,'refund',$unit['payment_ref']);
    rehearsal_blocked('unit_used',fn()=>music_batch_claim($db,3,music_batch_token($unit),true,$buyer));
    rehearsal_check(music_batch_sheets($db)[0][2]===null&&music_batch_unit($db,4)['unit_state']==='issued','refund isolation');
    echo "Passed 100 editions, replacement, 13 sheets, proof, replay, concurrent reprint and refund.\n";
}finally{
    unset($db);
    music_batch_cleanup($root);
}
