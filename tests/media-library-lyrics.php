<?php
declare(strict_types=1);

require_once __DIR__.'/../includes/media-library-lyrics.php';
require_once __DIR__.'/../includes/agent-tool-json-v1.php';
require_once __DIR__.'/../includes/agent-initiative-image-v1.php';

function has_permission($key,$user):bool { return !empty($user['active']); }
function subscription_has_entitlement($user,$key):bool { return $user['ai']??true; }
function vp3_participant_scope_v1():?array { return $GLOBALS['participant']??null; }
function media_studio_user_root($owner):string { return STONEFELLOW_ROOT.'/'.$owner; }
function url($path):string { return $path; }
function check($condition,$why):void { if (!$condition) throw new LogicException($why); }
function rejected(callable $fn,int $code):void {
    try {$fn();} catch (RuntimeException $e) {check($e->getCode()===$code,$e->getMessage()); return;}
    throw new LogicException("Expected rejection ".$code);
}

define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-song-'.bin2hex(random_bytes(6)));
mkdir(media_studio_user_root(1),0700,true);
file_put_contents(STONEFELLOW_ROOT.'/1/song','audio fixture');
try {
    $db=new PDO('sqlite::memory:');
    $db->exec("PRAGMA foreign_keys=ON; CREATE TABLE user_media_assets(user_id INTEGER,id INTEGER,title TEXT,media_type TEXT, UNIQUE(user_id,id));
      INSERT INTO user_media_assets VALUES(1,4,'Blue at dawn','audio'),(2,5,'Other account','audio')");
    vp3_lyrics_install($db);
    $user=['id'=>1,'active'=>true];
    $principal=['kind'=>'system','agent_id'=>0,'viewer_user_id'=>1];
    $asset=['id'=>4,'user_id'=>1,'media_type'=>'audio','file_path'=>'1/song','mime_type'=>'audio/mpeg'];
    $call=fn($rev,$provider)=>vp3_lyrics_transcribe($db,$user,$asset,$rev,$provider);
    rejected(fn()=>$call(0,fn()=>''),422);
    $track=$call(0,function()use($call){
        rejected(fn()=>$call(0,fn()=>throw new LogicException('Duplicate transcription')),409);
        return 'Moonlight on the platform';
    });
    check($track['revision']===1&&!$track['working'],'Successful transcript');
    $ref='library-lyrics:4';
    $read=fn()=>vp3_lyrics_evidence($db,$user,$principal,[$ref]);
    $before=$read();check(str_contains($before[$ref]['detail'],'platform'),'Lyrics in private evidence');
    $job=['primary'=>$ref,'refs'=>[$ref],'focus'=>'Design album artwork'];
    $concept=vp3_initiative_image_prepare_v1($job,$before,function($input) {
        $context=json_decode($input,true);
        check(str_contains($context['evidence'][0]['detail'],'Moonlight on the platform'),'Image prompt uses lyric content');
        return json_encode(['draft'=>'Moonlight illuminates a quiet railway platform in blue and amber.']);
    });
    check($concept['output']['source_revisions'][$ref]===$before[$ref]['revision'],'Exact song and version');
    rejected(fn()=>$call(1,function()use($db){
        vp3_lyrics_save($db,1,4,1,'Owner correction',true);
        return 'Late service response';
    }),409);
    check(vp3_lyrics_row($db,1,4)['lyrics']==='Owner correction','Preserve edit');
    check($read()[$ref]['revision']!==$before[$ref]['revision'],'Invalidate older evidence');
    vp3_lyrics_save($db,2,5,0,'Other private lyrics',true);
    check(count(vp3_lyrics_evidence($db,$user,$principal,null))===1,'Owner isolation');
    $GLOBALS['participant']=['id'=>5];check(!$read(),'Participant isolation');unset($GLOBALS['participant']);
    check(!vp3_lyrics_evidence($db,$user,['kind'=>'profile_agent'],null),'Private only');
    vp3_lyrics_save($db,1,4,2,'Owner correction',false);check(!$read(),'Withdraw from all new concepts');
    rejected(fn()=>vp3_initiative_image_prepare_v1($job,$read(),null),409);
    $db->exec('DELETE FROM user_media_assets WHERE id=4');
    check(!$db->query('SELECT COUNT(*) FROM vp3_media_lyrics WHERE asset_id=4')->fetchColumn(),'Cascading deletion');
    echo "PASS provider claim, retry, edit race, source revision, owner-only evidence, image input, opt-out and deletion\n";
} finally {
    unlink(STONEFELLOW_ROOT.'/1/song');rmdir(STONEFELLOW_ROOT.'/1');rmdir(STONEFELLOW_ROOT);
}
