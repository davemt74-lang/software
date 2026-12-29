<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
define('MUSIC_PROVIDER_PLAYBACK_TEST_LIBRARY_ONLY',true);
require __DIR__.'/music-provider-playback-v1.php';
require_once dirname(__DIR__).'/includes/music-connected-artist.php';
function check_connect(bool $ok,string $msg):void{if(!$ok)throw new RuntimeException($msg);echo "PASS $msg\n";}
music_listening_test_seed();$pdo=db();music_song_metadata_v1_install($pdo);music_listening_v1_install($pdo);
check_connect(!music_connect_ready($pdo),'missing schema');
music_provider_v1_install($pdo);music_provider_v1_install($pdo);
check_connect(music_connect_ready($pdo),'repeatable upgrade');
$signal = ['progress_key'=>bin2hex(random_bytes(32))];
$pending = $signal + ['expires_at'=>time()+600];
music_connect_progress_write($pdo,$pending,'arrived');
foreach (MUSIC_CONNECT_PROOF_REASONS as $reason) {
    $phase = 'proof_'.$reason;
    music_connect_progress_write($pdo,$pending,$phase);
    $reply = music_connect_progress($pdo,$signal);
    check_connect(strlen($phase)<=18 && $reply['phase']==='proof_failed' && $reply['proof_reason']===$reason
        && array_keys($reply)===['ok','phase','observed_at','proof_reason'],'safe progress category '.$reason);
}
foreach (['proof_failed','proof_unknown'] as $phase) {
    music_connect_progress_write($pdo,$pending,$phase);
    $reply = music_connect_progress($pdo,$signal);
    check_connect($reply['phase']==='proof_failed' && !isset($reply['proof_reason']),'legacy and unknown failure '.$phase);
}
music_connect_progress_write($pdo,$pending,'cancelled');
music_connect_progress_write($pdo,$pending,'proof_challenge');
check_connect(music_connect_progress($pdo,$signal)['phase']==='cancelled','late proof error cannot reopen cancelled pairing');
$req=['progress_key'=>bin2hex(random_bytes(32))];$proof=$req+['expires_at'=>time()+600];
foreach(['unconfirmed','arrived','signin','review','approved','arrived','signin'] as $step){
    if($step!=='unconfirmed')music_connect_progress_write($pdo,$proof,$step);
    if($step==='approved')$terminal=true;
    check_connect(music_connect_progress($pdo,$req)['phase']===(!empty($terminal)?'approved':$step),'login signal '.$step);
}
$pdo->exec('UPDATE music_provider_progress_v1 SET expires_at=0');
check_connect(music_connect_progress($pdo,$req)['phase']==='unconfirmed','expired request');
$now=music_provider_v1_now();$created=provider_playback_test_site($now,[]);$id=$created['site_id'];
$c=music_provider_v1_authorize_site($pdo,$id,music_provider_v1_now());
$fields=['bio'=>'Fixture public biography','knowledge'=>'Approved facts'];
$input=['site_id'=>$id,'action'=>'artist.submit','snapshot'=>$fields,'version'=>0];
provider_playback_test_reject(fn()=>music_connected_artist_action($pdo,$c,$input),403,'publish disabled');
provider_playback_test_owner('publishing.update',['site_id'=>$id,'expected_revision'=>$c['revision'],'expected_publishing_revision'=>0,'enabled'=>true,'request_id'=>music_song_metadata_v1_uuid()],music_provider_v1_now());
provider_playback_test_reject(fn()=>music_connected_artist_action($pdo,$c,['snapshot'=>['listener'=>'private']]+$input),422,'unsupported field');
provider_playback_test_reject(fn()=>music_connected_artist_action($pdo,$c,['snapshot'=>['photo'=>'https://example.com/pic.png']]+$input),422,'unverified media origin');
$r=music_connected_artist_action($pdo,$c,$input)['artist'];
check_connect($r['version']===1&&!$r['approved'],'public submission needs independent review');
$valid=fn()=>['site_id'=>$id,'valid'=>array_map(fn($v)=>hash('sha256',$v),$fields)];
check_connect(!music_connected_artist_public($pdo,1,$valid),'pending review is hidden');
provider_playback_test_reject(fn()=>music_connected_artist_review($pdo,14,1,$id,1,true),403,'wrong owner');
provider_playback_test_reject(fn()=>music_connected_artist_review($pdo,14,2,$id,1,true),403,'unrelated workspace');
music_connected_artist_review($pdo,11,1,$id,1,true);
provider_playback_test_reject(fn()=>music_connected_artist_review($pdo,11,1,$id,1,true),409,'replayed review');
provider_playback_test_reject(fn()=>music_connected_artist_action($pdo,$c,$input),409,'stale submission');
check_connect((music_connected_artist_public($pdo,1,$valid)['fields']??[])==$fields,'approved fields with matching live source');
check_connect(!music_connected_artist_public($pdo,2,$valid)&&!music_connected_artist_public($pdo,1,fn()=>[]),'source outage or unrelated workspace');
$changed=$valid();unset($changed['valid']['knowledge']);
check_connect(array_keys(music_connected_artist_public($pdo,1,fn()=>$changed)['fields'])===['bio'],'revoked note dropped');
music_connected_artist_action($pdo,$c,['site_id'=>$id,'action'=>'artist.withdraw','version'=>2]);
check_connect(!music_connected_artist_public($pdo,1,$valid),'withdrawal');
$issue=['site_id'=>$id,'action'=>'edition.pilot','request_id'=>music_song_metadata_v1_uuid(),'edition'=>hash('sha256','test')];
$sim=music_edition_pilot($pdo,$c,$issue);
check_connect($sim===music_edition_pilot($pdo,$c,$issue)&&$sim['charged_cents']===0,'idempotent rehearsal');
provider_playback_test_reject(fn()=>music_edition_pilot($pdo,$c,['payment'=>'yes']+$issue),422,'injected payment');
provider_playback_test_reject(fn()=>music_edition_pilot($pdo,$c,['edition'=>hash('sha256','other')]+$issue),409,'request already used');
$base=['merchant'=>hash('sha256','demo'),'workspace_id'=>1,'site_id'=>$id,'grant_revision'=>$c['revision'],'edition'=>$issue['edition'],'amount'=>299,'currency'=>'USD'];
$payment=hash('sha256','payment');
foreach([1,2] as $n){
    $order[$n]=['unit_id'=>hash('sha256','order '.$n)]+$base;
    music_edition_unit($pdo,$order[$n],'reserve');
    provider_playback_test_reject(fn()=>music_edition_unit($pdo,$order[$n],'issue'),409,'unpaid unit');
    music_edition_unit($pdo,$order[$n],'confirm',$payment);
}
$pdo->exec("UPDATE music_provider_sites_v1 SET status='revoked'");
$issued=music_edition_unit($pdo,$order[1],'issue');
provider_playback_test_reject(fn()=>music_edition_unit($pdo,['workspace_id'=>2]+$order[1],'issue'),409,'alternate workspace');
provider_playback_test_reject(fn()=>music_edition_unit($pdo,['amount'=>1]+$order[1],'issue'),409,'unauthorized price change');
check_connect($issued['issue_ref']===music_edition_unit($pdo,$order[1],'issue')['issue_ref'],'deliver original once after disconnection');
$code=hash('sha256',$issued['issue_ref'].':1');
music_edition_unit($pdo,$order[1],'replace_code',$code);
provider_playback_test_reject(fn()=>music_edition_unit($pdo,$order[1],'claim',$code),409,'expired code');
$code=hash('sha256',$issued['issue_ref'].':2');
music_edition_unit($pdo,$order[1],'claim',$code);
provider_playback_test_reject(fn()=>music_edition_unit($pdo,$order[1],'claim',$code),409,'duplicate claim');
music_edition_unit($pdo,$order[2],'refund',$payment);
check_connect(music_edition_unit($pdo,$order[2],'issue')['unit_state']==='refunded'&&music_edition_unit($pdo,$order[1],'issue')['unit_state']==='claimed','partial refund');
