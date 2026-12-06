<?php
declare(strict_types=1);

define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-catalog-authority-'.bin2hex(random_bytes(8)));
require __DIR__.'/fixtures/music-catalog-review-authority-v1.php';
set_error_handler(static function(int $severity,string $message,string $file,int $line):bool{
    if(error_reporting()&$severity)throw new ErrorException($message,0,$severity,$file,$line);return false;
});
$pdo=catalog_authority_connection();$seed=catalog_authority_seed($pdo);$user=current_user();
try{
    catalog_authority_check(has_permission('account.access',$user)&&music_workspace_resources_v330_can_manage($pdo,1,'tracks',$user),'fixture uses real account, plugin, entitlement and manager authority');
    $pdo->exec("DELETE FROM role_permissions WHERE role='artist' AND permission_key='account.access'");
    catalog_authority_check(music_workspace_resources_v330_can_manage($pdo,1,'tracks',$user),'account permission is independent from current Music Workspace management');
    $status=catalog_authority_status(fn()=>music_catalog_review_list_v1($pdo,$user,1));
    catalog_authority_check($status===403,'direct review service rejects an active manager without account.access');
    $pdo->exec("INSERT INTO role_permissions VALUES('artist','account.access')");
    $ids=$seed['shared_catalog_ids'];$last=$ids[count($ids)-1];
    $later=static function(callable $change,callable $operation,string $label,array $allowed=[404,409])use($last):void{
        $fired=false;
        $GLOBALS['catalogAuthorityObserver']=static function(string $phase,string $sql,array $args)use(&$fired,$change,$last):void{
            if(!$fired&&$phase==='before'&&str_starts_with($sql,'SELECT * FROM music_recordings_v1 WHERE workspace_id=? AND catalog_track_id=?')&&($args[1]??0)===$last){$fired=true;$change();}
        };
        try{$status=catalog_authority_status($operation);}finally{unset($GLOBALS['catalogAuthorityObserver']);}
        catalog_authority_check($fired,$label.' changes the actual source after earlier row collection');
        catalog_authority_check(in_array($status,$allowed,true),$label.' rejects the withdrawn source without returning its earlier projection (status '.$status.')');
    };
    $read=static fn()=>music_catalog_review_read_v1($pdo,$user,1,['catalog_track_ids'=>$ids]);
    $list=static fn()=>music_catalog_review_list_v1($pdo,$user,1,['query'=>'Shared composition']);
    $later(static fn()=>$pdo->exec("DELETE FROM role_permissions WHERE role='artist' AND permission_key='account.access'"),$list,'late account permission removal',[403]);
    $pdo->exec("INSERT INTO role_permissions VALUES('artist','account.access')");
    foreach(['list'=>$list,'selection'=>$read] as $kind=>$operation){
        $later(static fn()=>$pdo->exec('UPDATE artist_catalog_tracks_v181 SET workspace_id=2 WHERE id='.$ids[0]),$operation,$kind.' catalog move');
        $pdo->exec('UPDATE artist_catalog_tracks_v181 SET workspace_id=1 WHERE id='.$ids[0]);
    }
    $recording=$seed['shared_recording_ids'][0];
    $later(static fn()=>$pdo->prepare('UPDATE music_recordings_v1 SET workspace_id=2 WHERE recording_id=?')->execute([$recording]),$read,'recording move');
    $pdo->prepare('UPDATE music_recordings_v1 SET workspace_id=1 WHERE recording_id=?')->execute([$recording]);
    $later(static fn()=>$pdo->prepare('UPDATE music_works_v1 SET workspace_id=2 WHERE work_id=?')->execute([$seed['work_id']]),$read,'composition move');
    $pdo->prepare('UPDATE music_works_v1 SET workspace_id=1 WHERE work_id=?')->execute([$seed['work_id']]);
    $catalog=music_song_metadata_v1_catalog($pdo,1,$ids[0]);$source=(int)$catalog['source_track_id'];
    $later(static fn()=>$pdo->exec('UPDATE tracks SET workspace_id=2 WHERE id='.$source),$read,'backing Player move');
    $pdo->exec('UPDATE tracks SET workspace_id=1 WHERE id='.$source);
    $pdo->exec('UPDATE artist_catalog_tracks_v181 SET album_id=1 WHERE id='.$ids[0]);
    $later(static fn()=>$pdo->exec('UPDATE artist_catalog_albums_v181 SET workspace_id=2 WHERE id=1'),$read,'selected album move');
    $pdo->exec('UPDATE artist_catalog_albums_v181 SET workspace_id=1 WHERE id=1');
    $imageFolder=STONEFELLOW_ROOT.'/uploads/artist-media/1/photos';mkdir($imageFolder,0700,true);
    file_put_contents($imageFolder.'/cover.png',base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aP9sAAAAASUVORK5CYII='));
    $pdo->exec('UPDATE artist_catalog_albums_v181 SET cover_photo_id=1 WHERE id=1');
    catalog_authority_check(!in_array('artwork_unavailable',array_column($read()['selection']['items'][0]['findings'],'code'),true),'album fallback uses an actually readable selected image');
    $later(static fn()=>$pdo->exec('UPDATE artist_catalog_photos_v181 SET workspace_id=2 WHERE id=1'),$read,'album fallback artwork move');
    $pdo->exec('UPDATE artist_catalog_photos_v181 SET workspace_id=1 WHERE id=1');
    $pdo->exec('UPDATE artist_catalog_albums_v181 SET cover_photo_id=NULL WHERE id=1');
    $pdo->exec('UPDATE artist_catalog_tracks_v181 SET album_id=NULL WHERE id='.$ids[0]);
    $audio='/uploads/artist-music/1/legacy.wav';$file=STONEFELLOW_ROOT.$audio;$audioBytes=file_get_contents($file);
    $pdo->prepare('UPDATE artist_catalog_tracks_v181 SET audio_path=? WHERE id=?')->execute([$audio,$ids[0]]);
    $pdo->prepare('UPDATE tracks SET audio_path=? WHERE id=?')->execute([$audio,$source]);
    catalog_authority_check(!in_array('audio_unavailable',array_column($read()['selection']['items'][0]['findings'],'code'),true),'availability fixture starts with a real readable listening file');
    $later(static function()use($file):void{
        $process=proc_open([PHP_BINARY,'-r','file_put_contents($argv[1], "");',$file],[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($process))throw new RuntimeException('Could not start independent file change.');
        fclose($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[2]);
        if(proc_close($process)!==0)throw new RuntimeException('Independent file change failed: '.$error);
    },$read,'independent listening file withdrawal');
    file_put_contents($file,$audioBytes);
    $pdo->prepare('UPDATE artist_catalog_tracks_v181 SET audio_path=? WHERE id=?')->execute([$catalog['audio_path'],$ids[0]]);
    $pdo->prepare('UPDATE tracks SET audio_path=? WHERE id=?')->execute([$catalog['audio_path'],$source]);

    $party=$seed['target_party']['party_id'];$fired=false;
    $GLOBALS['catalogAuthorityObserver']=static function(string $phase,string $sql,array $args)use($pdo,$party,&$fired):void{
        if(!$fired&&$phase==='after'&&str_starts_with($sql,'SELECT party_id,name,ipi,pro FROM music_parties_v1 WHERE ')&&str_contains($sql,'ORDER BY name,party_id LIMIT 26')){
            $fired=true;$pdo->prepare('UPDATE music_parties_v1 SET workspace_id=2 WHERE party_id=?')->execute([$party]);
        }
    };
    try{$status=catalog_authority_status(fn()=>music_catalog_review_parties_v1($pdo,$user,1,['query'=>'Corrected Composer']));}finally{unset($GLOBALS['catalogAuthorityObserver']);}
    catalog_authority_check($fired&&in_array($status,[404,409],true),'party search does not release facts after that party moves out of the workspace (status '.$status.')');
    $pdo->prepare('UPDATE music_parties_v1 SET workspace_id=1 WHERE party_id=?')->execute([$party]);

    foreach(['account','owner'] as $change){
        $fired=false;
        $GLOBALS['catalogAuthorityObserver']=static function(string $phase,string $sql,array $args)use($pdo,$party,$change,&$fired):void{
            if(!$fired&&$phase==='after'&&$sql==='SELECT party_id,name,ipi,pro FROM music_parties_v1 WHERE workspace_id=? AND party_id=?'&&($args[1]??null)===$party){
                $fired=true;
                $pdo->exec($change==='account'?"DELETE FROM role_permissions WHERE role='artist' AND permission_key='account.access'":'UPDATE artist_workspaces_v181 SET artist_user_id=14 WHERE id=1');
            }
        };
        try{$status=catalog_authority_status(fn()=>music_catalog_review_parties_v1($pdo,$user,1,['query'=>'Corrected Composer']));}finally{unset($GLOBALS['catalogAuthorityObserver']);}
        catalog_authority_check($fired&&$status===403,'final '.$change.' authority is rechecked after the last contributor source query');
        if($change==='account')$pdo->exec("INSERT INTO role_permissions VALUES('artist','account.access')");
        else $pdo->exec('UPDATE artist_workspaces_v181 SET artist_user_id=11 WHERE id=1');
    }

    // A normal edit under the same source grant is finite read consistency,
    // never an account/workspace denial. A fresh read must expose its new title.
    $oldTitle=$catalog['title'];$fired=false;
    $GLOBALS['catalogAuthorityObserver']=static function(string $phase,string $sql,array $args)use($pdo,$ids,$last,&$fired):void{
        if(!$fired&&$phase==='before'&&str_starts_with($sql,'SELECT * FROM music_recordings_v1 WHERE workspace_id=? AND catalog_track_id=?')&&($args[1]??0)===$last){
            $fired=true;$pdo->prepare('UPDATE artist_catalog_tracks_v181 SET title=? WHERE id=?')->execute(['Current ordinary edited title',$ids[0]]);
        }
    };
    try{$status=catalog_authority_status($read);}finally{unset($GLOBALS['catalogAuthorityObserver']);}
    catalog_authority_check($fired&&in_array($status,[200,409],true),'ordinary same-workspace edits are finite read consistency or refresh conflict, not privacy revocation');
    catalog_authority_check(music_catalog_review_read_v1($pdo,$user,1,['catalog_track_ids'=>[$ids[0]]])['selection']['items'][0]['title']==='Current ordinary edited title','fresh selection reads the current ordinary title');
    $pdo->prepare('UPDATE artist_catalog_tracks_v181 SET title=? WHERE id=?')->execute([$oldTitle,$ids[0]]);
    $before=catalog_authority_snapshot($pdo);music_catalog_review_list_v1($pdo,$user,1);music_catalog_review_parties_v1($pdo,$user,1);$read();
    catalog_authority_check($before===catalog_authority_snapshot($pdo),'guarded current reads preserve all catalog, metadata, party and plan rows');
    echo 'MUSIC_CATALOG_REVIEW_AUTHORITY_V1='.(empty($GLOBALS['catalogAuthorityFailures'])?'PASS ':'FAIL ').($GLOBALS['catalogAuthorityChecks']??0).' checks; '.count($GLOBALS['catalogAuthorityFailures']??[]).' failures'.PHP_EOL;
}finally{catalog_authority_cleanup();}
