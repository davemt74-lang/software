<?php
declare(strict_types=1);

require_once __DIR__.'/music-provider-rendition-v1.php';

const MUSIC_PROVIDER_HOSTED_ACTIONS=['hosted.verify','hosted.grant','hosted.active'];
const MUSIC_PROVIDER_HOSTED_GRANT_MS=120000;

function music_provider_hosted_unavailable(): never
{
    music_provider_v1_error('hosted_unavailable',404,'This hosted recording needs verification.');
}

/** Activity delivery never owns a publication, proof or playback transaction. */
function music_provider_hosted_activity(PDO $pdo,array $site,string $recording,string $stage): bool
{
    if($pdo->inTransaction()||!is_file(__DIR__.'/music-hosting-activity-v1.php'))return false;
    try{
        require_once __DIR__.'/music-hosting-activity-v1.php';
        music_hosting_activity_v1($pdo,$site,$recording,$stage);
        return true;
    }catch(Throwable){
        if($pdo->inTransaction())$pdo->rollBack();
        error_log('Music hosting activity unavailable.');
        return false;
    }
}

/** A missing grant must never downgrade a locked recording to ordinary anonymous streaming. */
function music_provider_hosted_record(PDO $pdo,array $site,string $recording): ?array
{
    $q=$pdo->prepare('SELECT site_revision,asset_id,proof_json FROM music_provider_hosted_v1 WHERE site_id=? AND recording_id=?');
    $q->execute([$site['site_id'],$recording]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)return null;
    $proof=json_decode($row['proof_json'],true,12,JSON_THROW_ON_ERROR);
    if(!is_array($proof)||$proof['recording_id']!==$recording||$proof['asset_id']!==$row['asset_id']||
        $proof['site_revision']!==(int)$row['site_revision']||$proof['site_id']!==$site['site_id']||
        $proof['workspace_id']!==(int)$site['workspace_id'])music_provider_hosted_unavailable();
    return $proof;
}

/** Caller has verified the live site, selection and public publication in this transaction. */
function music_provider_hosted_current(PDO $pdo,array $site,array $public,array $proof): void
{
    if($proof['site_revision']!==(int)$site['revision']||$proof['asset_id']!==$public['asset_id']||
        ($proof['origin']??$site['origin'])!==$site['origin']||
        $public['availability']!=='ready'||$proof['installation_id']!==music_provider_v1_installation($pdo)['installation_id'])
        music_provider_hosted_unavailable();
    $q=$pdo->prepare('SELECT p.asset_id,p.source_key,p.audio_sha256,a.byte_size,a.sha256
        FROM music_provider_publications_v1 p JOIN music_assets_v1 a ON a.asset_id=p.asset_id
          AND a.workspace_id=p.workspace_id AND a.recording_id=p.recording_id
        WHERE p.workspace_id=? AND p.site_id=? AND p.recording_id=? AND p.catalog_track_id=?');
    $q->execute([$site['workspace_id'],$site['site_id'],$public['recording_id'],$public['catalog_track_id']]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||$row['asset_id']!==$proof['asset_id']||$row['source_key']!==$proof['source_key']||
        $row['audio_sha256']!==$proof['sha256']||$row['sha256']!==$proof['sha256']||
        (isset($proof['byte_size'])&&(int)$row['byte_size']!==$proof['byte_size']))music_provider_hosted_unavailable();
}

function music_provider_hosted_summary(array $proof): array
{
    return array_intersect_key($proof,array_flip(['recording_id','asset_id','source_key','sha256','byte_size','mime',
        'verified_ms','preview_ready','duration_ms','site_revision','workspace_id','site_id','installation_id']));
}

/** Stored proof and selected publication must agree independently of the write permission. */
function music_provider_hosted_action(PDO $pdo,array $site,array $input,array $context=[]): array
{
    $action=$input['action'];$grant=$action==='hosted.grant';
    if($pdo->inTransaction())music_provider_v1_error('transaction_boundary_required',409,'Start hosting outside an existing transaction.');
    music_provider_v1_management_fields($input,['installation_id','origin','recording_id','asset_id','sha256',
        ...($grant?['mode','audience','site_test']:['source_key']), 'expected_site_revision','expected_workspace_id','expected_selection_revision']);
    $settings=music_provider_v1_installation($pdo);
    if(array_intersect(['workspace_id','csrf_token'],array_keys($input))||$site['environment']!=='production'||
        ($input['site_id']??null)!==$site['site_id']||($input['installation_id']??null)!==$settings['installation_id']||
        ($input['origin']??null)!==$site['origin'])music_provider_hosted_unavailable();
    // A reconnect may keep the same site UUID. Never apply a review to a newer binding or selection.
    foreach(['site_revision'=>'revision','workspace_id'=>'workspace_id','selection_revision'=>'selection_revision'] as $field=>$name)
        if(array_key_exists('expected_'.$field,$input)&&$input['expected_'.$field]!== (int)$site[$name])
            music_provider_v1_error('connection_conflict',409,'Refresh this site and review the selected recording again.');
    $rid=music_provider_v1_uuid($input['recording_id']??null);
    $asset=music_provider_v1_uuid($input['asset_id']??null);
    $sha=$input['sha256']??null;
    if(!is_string($sha)||!preg_match('/^[0-9a-f]{64}$/D',$sha))music_provider_hosted_unavailable();
    if($grant&&(!in_array($input['mode']??null,['preview','full'],true)||
        !in_array($input['audience']??'site',['site','chat'],true)))music_provider_hosted_unavailable();
    if(array_key_exists('site_test',$input)&&($input['site_test']!==true||$input['mode']!=='full'||
        ($input['audience']??'site')!=='site'))music_provider_hosted_unavailable();
    if(!$grant&&(!is_string($input['source_key']??null)||!preg_match('/^[0-9a-f]{64}$/D',$input['source_key'])))music_provider_hosted_unavailable();
    $verified=null;
    if($action==='hosted.verify'){
        // No catalog or site lock while reading and hashing the full file.
        $identity=['recording_id'=>$rid,'asset_id'=>$asset,'sha256'=>$sha,'source_key'=>$input['source_key'],
            'site_revision'=>(int)$site['revision'],'site_id'=>$site['site_id'],'installation_id'=>$settings['installation_id'],
            'workspace_id'=>(int)$site['workspace_id'],'origin'=>$site['origin']];
        $public=music_provider_v1_public_recording($pdo,$site,$rid);
        music_provider_hosted_current($pdo,$site,$public,$identity);
        $file=music_provider_v1_open_asset($pdo,$site,$rid,$asset,true);
        try{
            if(!hash_equals($sha,$file['sha256']))music_provider_hosted_unavailable();
            $renditions=music_provider_renditions($file);
            $verified=$identity+['byte_size'=>$file['size'],'mime'=>$file['mime'],'duration_ms'=>$renditions['full']['duration_ms'],
                'preview_ready'=>true,'renditions'=>$renditions];
        }finally{fclose($file['handle']);}
    }
    $result=music_provider_v1_atomic($pdo,static function()use($pdo,$site,$input,$context,$verified,$settings,$grant,$rid,$asset,$sha):array{
        if($verified){
            $lock=$pdo->prepare('SELECT id FROM artist_workspaces_v181 WHERE id=?'.($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
            $lock->execute([$site['workspace_id']]);$lock->fetchColumn();$lock->closeCursor();
        }
        $now=music_provider_v1_now($context);
        $current=music_provider_v1_authorize_site($pdo,$site['site_id'],$now,true);
        if((int)$site['revision']!==(int)$current['revision']||$site['origin']!==$current['origin']||
            (int)$site['workspace_id']!==(int)$current['workspace_id']||
            (isset($input['expected_selection_revision'])&&$input['expected_selection_revision']!==(int)$current['selection_revision'])||
            !hash_equals($site['token_hash'],$current['token_hash']))music_provider_hosted_unavailable();
        $public=music_provider_v1_public_recording($pdo,$current,$rid);
        $prior=music_provider_hosted_record($pdo,$current,$rid);
        if($verified&&$prior){
            foreach(['installation_id','workspace_id','site_id','recording_id','source_key','asset_id','sha256'] as $field)
                if(($prior[$field]??null)!==$verified[$field])music_provider_hosted_unavailable();
            if(($prior['origin']??$current['origin'])!==$current['origin'])music_provider_hosted_unavailable();
        }
        $proof=$verified??$prior;
        if(!$proof||$proof['asset_id']!==$asset||$proof['sha256']!==$sha||
            (!$grant&&$proof['source_key']!==$input['source_key']))music_provider_hosted_unavailable();
        music_provider_hosted_current($pdo,$current,$public,$proof);
        $base=['ok'=>true,'installation_id'=>$settings['installation_id'],'site'=>music_provider_v1_site_projection($current)];
        if($grant)return $base+music_provider_hosted_grant($settings,$current,$proof,$input['mode'],$input['audience']??'site',$now,$input['site_test']??false);
        if($verified){
            $same=$prior&&$prior['site_revision']===$proof['site_revision']&&$prior['asset_id']===$asset&&
                $prior['sha256']===$sha&&$prior['source_key']===$proof['source_key'];
            if($same)$proof['verified_ms']=$prior['verified_ms'];
            else{
                $proof['verified_ms']=$now;
                // Never let an existing unrestricted session cross the hosting boundary.
                $pdo->prepare("UPDATE music_provider_sessions_v1 SET state='revoked' WHERE site_id=? AND recording_id=?
                    AND state NOT IN ('ended','stopped','revoked')")->execute([$site['site_id'],$rid]);
            }
            if(!$same||music_provider_v1_json($prior)!==music_provider_v1_json($proof)){
                $pdo->prepare('DELETE FROM music_provider_hosted_v1 WHERE site_id=? AND recording_id=?')->execute([$site['site_id'],$rid]);
                $pdo->prepare('INSERT INTO music_provider_hosted_v1 (site_id,recording_id,site_revision,asset_id,proof_json) VALUES(?,?,?,?,?)')
                    ->execute([$site['site_id'],$rid,$current['revision'],$asset,music_provider_v1_json($proof)]);
            }
        }
        return $base+['proof'=>music_provider_hosted_summary($proof)];
    });
    if($verified)music_provider_hosted_activity($pdo,$site,$rid,'verified');
    if($action==='hosted.active'&&!music_provider_hosted_activity($pdo,$site,$rid,'active'))
        music_provider_v1_error('activity_unavailable',503,'Retry the hosting activity update.');
    return $result;
}

/** A single play ID makes each short-lived grant idempotent without a replay table. */
function music_provider_hosted_grant(array $settings,array $site,array $proof,string $mode,string $audience,int $now,bool $siteTest=false): array
{
    $rendition=$proof['renditions'][$mode];$play=music_song_metadata_v1_uuid();
    $expires=min((int)$site['credential_expires_ms'],$now+MUSIC_PROVIDER_HOSTED_GRANT_MS);
    $claims=['i'=>$settings['installation_id'],'s'=>$site['site_id'],'r'=>$proof['recording_id'],'a'=>$proof['asset_id'],
        'p'=>$play,'v'=>(int)$site['revision'],'q'=>(int)$site['selection_revision'],'h'=>$rendition['sha256'],
        'm'=>$mode,'u'=>$audience,'n'=>$now,'e'=>$expires];
    if($siteTest)$claims['test']=true;
    $payload=rtrim(strtr(base64_encode(music_provider_v1_json($claims)),'+/','-_'),'=');
    $token='mhg1.'.$payload.'.'.hash_hmac('sha256','mhg1.'.$payload,$settings['signing_key']);
    return ['recording_id'=>$proof['recording_id'],'asset_id'=>$proof['asset_id'],'mode'=>$mode,'play_id'=>$play,
        'hosted_grant'=>$token,'expires_ms'=>$expires,'sha256'=>$rendition['sha256'],'byte_size'=>$rendition['size'],'mime'=>$rendition['mime']];
}

function music_provider_hosted_begin(PDO $pdo,array $site,array $public,array $input,array $context,int $now): ?array
{
    $proof=music_provider_hosted_record($pdo,$site,$public['recording_id']);
    if(!$proof&&!array_key_exists('hosted_grant',$input)&&!isset($context['hosted_audience']))return null;
    $token=$input['hosted_grant']??null;
    if(!$proof||!is_string($token)||!preg_match('/^mhg1\.([A-Za-z0-9_-]{1,1600})\.([0-9a-f]{64})$/D',$token,$m))music_provider_hosted_unavailable();
    $settings=music_provider_v1_setting($pdo);
    if(!hash_equals(hash_hmac('sha256','mhg1.'.$m[1],$settings['signing_key']),$m[2]))music_provider_hosted_unavailable();
    $c=json_decode(base64_decode(strtr($m[1],'-_','+/'),true),true,8,JSON_THROW_ON_ERROR);
    if($c['i']!==$settings['installation_id']||$c['s']!==$site['site_id']||$c['r']!==$public['recording_id']||
        $c['a']!==$public['asset_id']||$c['v']!==(int)$site['revision']||$c['q']>(int)$site['selection_revision']||
        $c['p']!==$input['play_id']||$c['n']>$now||$c['e']<=$now||$c['e']-$c['n']>MUSIC_PROVIDER_HOSTED_GRANT_MS||
        $c['u']!==($context['hosted_audience']??'site')||$c['h']!==($proof['renditions'][$c['m']]['sha256']??null))
        music_provider_hosted_unavailable();
    if($c['q']!==(int)$site['selection_revision']){
        // An unrelated addition must not invalidate an unused grant. Require
        // continuous membership since issue, including across remove/re-add.
        $q=$pdo->prepare('SELECT selected_ms FROM music_provider_selections_v1 WHERE site_id=? AND recording_id=?');
        $q->execute([$site['site_id'],$public['recording_id']]);
        $since=$q->fetchColumn();
        if($since===false||(int)$since>=$c['n'])music_provider_hosted_unavailable();
    }
    music_provider_hosted_current($pdo,$site,$public,$proof);
    return ['mode'=>$c['m'],'audience'=>$c['u'],'site_test'=>($c['test']??false)===true,'asset'=>music_provider_hosted_asset($proof,$c['m'])];
}

function music_provider_hosted_asset(array $proof,string $mode): array
{
    $r=$proof['renditions'][$mode];
    return ['sha256'=>$r['sha256'],'size'=>$r['size'],'mime'=>$r['mime'],'duration_ms'=>$r['duration_ms'],
        'duration_source'=>$mode==='preview'?'server_preview':($r['duration_ms']===null?'unknown':($r['mime']==='audio/mpeg'?'server_mp3_probe':'server_wave_samples')),
        'etag'=>'"sha256-'.$r['sha256'].'"','rendition'=>$r,'original_size'=>$proof['byte_size']];
}

function music_provider_hosted_session(PDO $pdo,array $site,array $public,array $session,array $context): ?array
{
    $source=json_decode($session['source_json'],true,12,JSON_THROW_ON_ERROR);
    if(!isset($source['hosted_mode'])){
        if(isset($context['hosted_audience']))music_provider_hosted_unavailable();
        return null;
    }
    if($source['hosted_audience']!==($context['hosted_audience']??'site'))music_provider_hosted_unavailable();
    $proof=music_provider_hosted_record($pdo,$site,$session['recording_id']);
    if(!$proof||$session['asset_id']!==$proof['asset_id'])music_provider_hosted_unavailable();
    music_provider_hosted_current($pdo,$site,$public,$proof);
    $asset=music_provider_hosted_asset($proof,$source['hosted_mode']);
    music_provider_v1_playback_asset_match($session,$asset);
    return $asset;
}

function music_provider_hosted_path(PDO $pdo,array $site,array $session): string
{
    $q=$pdo->prepare('SELECT stored_path FROM music_assets_v1 WHERE workspace_id=? AND recording_id=? AND asset_id=?');
    $q->execute([$site['workspace_id'],$session['recording_id'],$session['asset_id']]);
    $path=music_media_local_path((string)$q->fetchColumn());
    $root=realpath(STONEFELLOW_ROOT.'/uploads');
    if(!$root||!$path||!str_starts_with($path,$root.DIRECTORY_SEPARATOR))music_provider_hosted_unavailable();
    return $path;
}
