<?php
declare(strict_types=1);

// Reuse the guarded canonical native host and connection helpers. No metadata,
// permission, intake or catalog service is replaced by the test.
define('MUSIC_INTAKE_NATIVE_LIBRARY_ONLY',true);
require __DIR__.'/music-intake-mysql-v1.php';
define('MUSIC_INTAKE_TEST_LIBRARY_ONLY',true);
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-intake-authority-native-'.bin2hex(random_bytes(8)));
$pdo=music_intake_native_connection();$GLOBALS['musicSongTestConnection']=$pdo;
require __DIR__.'/music-intake-v1.php';
require __DIR__.'/fixtures/music-intake-authority-v1.php';
music_intake_authority_load_permissions_v1();

function music_intake_authority_snapshot_v1(PDO $pdo): array
{
    $snapshot=music_intake_test_snapshot($pdo);
    unset($snapshot['permissions'],$snapshot['role_permissions']);
    return $snapshot;
}

function music_intake_authority_files_v1(string $root): array
{
    $files=[];
    if(!is_dir($root))return $files;
    $walk=static function(string $directory)use(&$walk,&$files,$root):void{
        foreach(scandir($directory) as $entry){
            if(in_array($entry,['.','..','.lock'],true))continue;
            $file=$directory.'/'.$entry;
            if(is_dir($file))$walk($file);else $files[substr($file,strlen($root)+1)]=hash_file('sha256',$file);
        }
    };
    $walk($root);ksort($files);return $files;
}

try{
    mkdir(STONEFELLOW_ROOT,0700);
    music_intake_native_reset($pdo);music_intake_native_host($pdo);music_intake_authority_seed_v1($pdo);
    $GLOBALS['musicSongTestUserId']=11;$GLOBALS['musicIntakeTestChecks']=0;
    $GLOBALS['config']=['site'=>['base_url'=>'https://vp3.example.test','base_path'=>''],'uploads'=>['music_intake_chunk_bytes'=>65536]];
    music_song_metadata_v1_install($pdo);music_intake_schema_v1($pdo);
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MusicIntakeTestStatement::class,[]]);
    $writer=music_intake_native_connection();$user=current_user();
    music_intake_test_check($pdo->query('SELECT CONNECTION_ID()')->fetchColumn()!==$writer->query('SELECT CONNECTION_ID()')->fetchColumn(),'authority writer has an independent native connection');
    music_intake_test_check(has_permission('account.access',$user)&&!has_permission('tracks.manage',$user),'canonical role grants authorize only account access and ordinary workspace management');
    $revoke=static function()use($writer):void{$writer->beginTransaction();$writer->exec("DELETE FROM role_permissions WHERE role='artist' AND permission_key='account.access'");$writer->commit();};
    $grant=static function()use($writer):void{$writer->exec("INSERT INTO role_permissions(role,permission_key) VALUES('artist','account.access')");};
    $revoke();$denied=music_intake_authority_snapshot_v1($pdo);
    music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'probe'),403,'native service rejects an account grant revoked after principal capture');
    music_intake_test_check(music_intake_authority_snapshot_v1($pdo)===$denied,'denied native read changes no canonical or staging row');$grant();

    $audio=music_intake_test_wav(128);
    $arm=static function(string $boundary)use($pdo,$revoke):void{
        $GLOBALS['musicIntakeAuthorityFired']=false;
        $GLOBALS['musicIntakeTestObserver']=static function(string $phase,string $sql)use($pdo,$revoke,$boundary):void{
            if($GLOBALS['musicIntakeAuthorityFired']||!$pdo->inTransaction())return;
            $matches=$boundary==='before-lock'
                ?$phase==='before'&&$sql==='SELECT id FROM artist_workspaces_v181 WHERE id=? FOR UPDATE'
                :$phase==='after'&&str_starts_with($sql,'INSERT INTO artist_catalog_tracks_v181');
            if(!$matches)return;
            $GLOBALS['musicIntakeAuthorityFired']=true;$revoke();
        };
    };
    $request=music_intake_test_request($audio);$before=music_intake_authority_snapshot_v1($pdo);$arm('before-lock');
    music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'start',$request),403,'native late account revocation blocks start after initial scope');
    unset($GLOBALS['musicIntakeTestObserver']);
    music_intake_test_check($GLOBALS['musicIntakeAuthorityFired'],'late start observer committed the real grant deletion');
    music_intake_test_check(music_intake_authority_snapshot_v1($pdo)===$before,'late native start creates no session or receipt');$grant();
    $start=music_intake_test_action($pdo,$user,'start',$request);$id=$start['session']['session_id'];
    music_intake_test_upload($pdo,$user,$id,'master',$audio);$row=music_intake_test_row($pdo,$user,$id);
    $stage=music_intake_directory_v1($row,false);$stageBefore=music_intake_authority_files_v1($stage);$before=music_intake_authority_snapshot_v1($pdo);
    $arm('before-lock');
    music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'commit',['session_id'=>$id]),403,'native late account revocation blocks the canonical song write');
    unset($GLOBALS['musicIntakeTestObserver']);
    music_intake_test_check($GLOBALS['musicIntakeAuthorityFired'],'late commit observer committed the real grant deletion');
    music_intake_test_check(music_intake_authority_snapshot_v1($pdo)===$before,'native rejected commit creates no song, recording, asset or receipt');
    music_intake_test_check(music_intake_authority_files_v1($stage)===$stageBefore,'native rejected commit retains original staged audio');
    $controls=music_intake_authority_files_v1(STONEFELLOW_ROOT.'/uploads');
    music_intake_test_check($controls===['artist-music/.htaccess'=>hash('sha256',"Require all denied\nDeny from all\n")],'native rejected commit leaves only the exact canonical deny-all storage control');$grant();
    $saved=music_intake_test_action($pdo,$user,'commit',['session_id'=>$id]);$durable=music_intake_authority_snapshot_v1($pdo);
    $retry=music_intake_test_action($pdo,$user,'commit',['session_id'=>$id]);
    music_intake_test_check($retry['replayed']&&$retry['session']['receipt']===$saved['session']['receipt']&&music_intake_authority_snapshot_v1($pdo)===$durable,'reauthorized native retry commits one canonical identity and then replays without writes');

    // A later authority boundary must not read an obsolete InnoDB consistent
    // snapshot after an independently committed grant change.
    $later=music_intake_test_action($pdo,$user,'start',music_intake_test_request($audio));$laterId=$later['session']['session_id'];
    music_intake_test_upload($pdo,$user,$laterId,'master',$audio);$before=music_intake_authority_snapshot_v1($pdo);
    $lateStage=music_intake_directory_v1(music_intake_test_row($pdo,$user,$laterId),false);$lateFiles=music_intake_authority_files_v1($lateStage);$uploads=music_intake_authority_files_v1(STONEFELLOW_ROOT.'/uploads');
    $arm('after-catalog-write');
    music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'commit',['session_id'=>$laterId]),403,'native independently committed revocation after a canonical write is denied');
    unset($GLOBALS['musicIntakeTestObserver']);
    music_intake_test_check($GLOBALS['musicIntakeAuthorityFired'],'final-boundary observer actually committed the grant deletion');
    music_intake_test_check(music_intake_authority_snapshot_v1($pdo)===$before,'final authority denial rolls back every song, recording, asset, receipt and session write');
    music_intake_test_check(music_intake_authority_files_v1($lateStage)===$lateFiles&&music_intake_authority_files_v1(STONEFELLOW_ROOT.'/uploads')===$uploads,'final authority denial keeps original staging and removes new final copies');$grant();
    $completed=music_intake_test_action($pdo,$user,'commit',['session_id'=>$laterId]);$after=music_intake_authority_snapshot_v1($pdo);
    music_intake_test_check($completed['session']['status']==='committed'&&$completed['session']['receipt']['catalog_track_id']!==$saved['session']['receipt']['catalog_track_id'],'restored authority can commit the exact preserved later item');
    foreach(['artist_catalog_tracks_v181','tracks','music_recordings_v1','music_assets_v1','music_catalog_requests_v1'] as $table)
        music_intake_test_check(count($after[$table])===count($before[$table])+1,'retry after final rollback creates exactly one '.$table.' row');
    $replayed=music_intake_test_action($pdo,$user,'commit',['session_id'=>$laterId]);
    music_intake_test_check($replayed['replayed']&&$replayed['session']['receipt']===$completed['session']['receipt']&&music_intake_authority_snapshot_v1($pdo)===$after,'later commit replay preserves all original identities and rows');

    $pdo->beginTransaction();
    music_intake_test_reject(fn()=>music_intake_test_action($pdo,$user,'probe'),409,'intake rejects an unowned ambient transaction');
    music_intake_test_reject(fn()=>music_intake_transaction_v1($pdo,1,$user,static fn():bool=>true),409,'the intake wrapper cannot reset an ambient transaction isolation');
    music_intake_test_check($pdo->inTransaction(),'ambient transaction remains owned by its caller');$pdo->rollBack();
    $ordinary=music_catalog_transaction($pdo,1,static function()use($user,$revoke):array{
        $first=has_permission('account.access',$user);$revoke();
        return [$first,has_permission('account.access',$user)];
    });
    music_intake_test_check($ordinary===[true,true]&&!has_permission('account.access',$user),'ordinary catalog transactions retain their original repeatable-read behavior; intake isolation does not leak');$grant();
    echo 'MUSIC_INTAKE_AUTHORITY_MYSQL_V1=PASS '.$GLOBALS['musicIntakeTestChecks'].' checks; zero skips; server '.$pdo->query('SELECT VERSION()')->fetchColumn().'; PHP '.PHP_VERSION.PHP_EOL;
}finally{
    unset($GLOBALS['musicIntakeTestObserver']);
    if($pdo->inTransaction())$pdo->rollBack();
    music_intake_native_reset($pdo);music_intake_test_remove(STONEFELLOW_ROOT);
}
