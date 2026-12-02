<?php
declare(strict_types=1);

require_once __DIR__.'/tracky-cloud-v270.php';
require_once __DIR__.'/agent-tracky-read-v1.php';

/**
 * Owner-selected links to existing Tracky observations. These are associations,
 * not pairing credentials, physical identity proof, or an execution adapter.
 * All reads use the installed mirrors; no schema creation or remote I/O occurs.
 */
const VP3_HARDWARE_TRACKY_EVENT_LIMIT_V1=25;
const VP3_HARDWARE_TRACKY_EVENT_SCAN_V1=200;
const VP3_HARDWARE_TRACKY_HISTORY_DAYS_V1=30;
const VP3_HARDWARE_TRACKY_SOURCE_LIMIT_V1=200;

function vp3_hardware_tracky_scope_v1(PDO $pdo,array $user): array
{
    $owner=(int)($user['id']??0);
    if($owner<1)throw new RuntimeException('Sign in to view your Tracky sources.',401);
    $q=$pdo->prepare('SELECT * FROM users WHERE id=?');$q->execute([$owner]);$live=$q->fetch(PDO::FETCH_ASSOC);
    if(!$live||empty($live['is_active']))throw new RuntimeException('This account is unavailable.',403);
    $live=array_replace($user,$live);
    if(!function_exists('has_permission')||!has_permission('account.access',$live)||!has_permission('chat.access',$live)
        ||(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)){
        throw new RuntimeException('Use your owner workspace to view hardware observations.',403);
    }
    return $live;
}

function vp3_hardware_tracky_ready_v1(PDO $pdo): bool
{
    try{
        foreach([
            'tracky_cloud_sites'=>'user_id,site_id,device_id,label,protocol_version,status,last_seen_at',
            'tracky_cloud_events'=>'id,user_id,site_id,event_id,event_type,severity,confidence,privacy_class,occurred_at,received_at,event_json',
            'homeserver_https_sessions'=>'user_id,device_id,status,session_token_hash',
        ] as $table=>$fields){
            if($pdo->query('SELECT '.$fields.' FROM '.$table.' WHERE 1=0')===false)return false;
        }
        return true;
    }catch(PDOException){return false;}
}

function vp3_hardware_tracky_text_v1(mixed $value,int $max=160): string
{
    if(!is_string($value)||strlen($value)>$max*4||preg_match('//u',$value)!==1
        ||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u',$value))return '';
    return mb_substr(trim($value),0,$max);
}

function vp3_hardware_tracky_time_v1(mixed $value): ?string
{
    $stamp=vp3_tracky_timestamp_v1($value);
    return $stamp===null?null:gmdate('Y-m-d\TH:i:s\Z',$stamp);
}

function vp3_hardware_tracky_recent_v1(mixed $value,?int $now=null): bool
{
    $now??=time();$stamp=vp3_tracky_timestamp_v1($value);
    return $stamp!==null&&$stamp<=$now&&$now-$stamp<=300;
}

/** Session rows are the authority used by /api/tracky-sync-v270.php. */
function vp3_hardware_tracky_site_v1(PDO $pdo,int $owner,string $siteId): ?array
{
    $q=$pdo->prepare('SELECT s.user_id,s.site_id,s.device_id,s.label,s.protocol_version,s.status,s.last_seen_at,
        h.device_id AS authorized_device_id,h.status AS session_status,h.session_token_hash AS authorization_hash
        FROM tracky_cloud_sites s LEFT JOIN homeserver_https_sessions h ON h.user_id=s.user_id
        WHERE s.user_id=? AND s.site_id=? LIMIT 1');
    $q->execute([$owner,$siteId]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||!hash_equals($siteId,(string)$row['site_id'])||(int)$row['user_id']!==$owner)return null;
    $row['authorized']=($row['session_status']??'')==='active'&&(string)$row['device_id']!==''
        &&hash_equals((string)$row['device_id'],(string)($row['authorized_device_id']??''))
        &&preg_match('/\A[a-f0-9]{64}\z/D',(string)($row['authorization_hash']??''))===1
        &&($row['protocol_version']??'')==='physical_context.v1';
    return $row;
}

function vp3_hardware_tracky_source_id_v1(string $nativeSite,string $device): string
{
    return 'native:'.hash('sha256',$nativeSite."\0".$device);
}

/** Only the reporting HomeServer's own, permitted local diagnostics are exposed. */
function vp3_hardware_tracky_native_v1(PDO $pdo,int $owner,string $siteId): array
{
    try{
        $q=$pdo->prepare('SELECT reporting_site_id,local_site_uuid,generated_at_ms,semantic_hash,snapshot_json,received_at,updated_at
            FROM tracky_cloud_federation_fleet_health WHERE user_id=? AND reporting_site_id=? LIMIT 1');
        if($q===false||!$q->execute([$owner,$siteId]))return [];
        $row=$q->fetch(PDO::FETCH_ASSOC);
    }catch(PDOException){return [];}
    if(!$row||!hash_equals($siteId,(string)$row['reporting_site_id'])||strlen((string)$row['snapshot_json'])>262144)return [];
    try{
        $snapshot=json_decode((string)$row['snapshot_json'],true,24,JSON_THROW_ON_ERROR);
        if(!is_array($snapshot)||array_is_list($snapshot))return [];
        $normalized=tracky_v280_ffh_normalize($snapshot);
        if(!hash_equals((string)$row['semantic_hash'],hash('sha256',tracky_cloud_v270_json($normalized)))
            ||($normalized['local_site_id']??'')!==$row['local_site_uuid']
            ||(int)$normalized['generated_at']!==(int)$row['generated_at_ms'])return [];
    }catch(Throwable){return [];}
    $local=(string)$normalized['local_site_id'];$out=[];$now=time();
    $generated=(int)$normalized['generated_at'];
    $nowMs=(int)floor(microtime(true)*1000);
    $generatedFresh=$generated>0&&$generated<=$nowMs&&$nowMs-$generated<=300000;
    $mirrorFresh=$generatedFresh&&vp3_hardware_tracky_recent_v1($row['received_at'],$now)
        &&vp3_hardware_tracky_recent_v1($row['updated_at'],$now);
    foreach($normalized['sites'] as $site){
        if(($site['site_id']??'')!==$local||empty($site['diagnostics_allowed'])||empty($site['agent_visible']))continue;
        foreach($site['devices'] as $device){
            $id=vp3_hardware_tracky_text_v1($device['device_id']??'',80);if($id==='')continue;
            $key=vp3_hardware_tracky_source_id_v1($local,$id);
            if(isset($out[$key]))return []; // Ambiguous native identity cannot be selected.
            $out[$key]=[
                'source_id'=>$key,'site_id'=>$local,'device_id'=>$id,
                'label'=>vp3_hardware_tracky_text_v1($device['label']??'',120)?:$id,
                'state'=>$device['state'],'runtime_status'=>vp3_hardware_tracky_text_v1($device['runtime_status']??'',32),
                'runtime_version'=>vp3_hardware_tracky_text_v1($device['runtime_version']??'',80),
                'last_seen_at'=>vp3_hardware_tracky_time_v1($device['last_seen_at']??null),
                'fresh'=>$mirrorFresh&&!empty($site['diagnostics_current'])&&!empty($site['current_claims_allowed'])
                    &&($site['federation_state']??'')==='current'&&!empty($site['federation_recovery_complete'])
                    &&vp3_hardware_tracky_recent_v1($device['last_seen_at']??null,$now)
                    &&($device['stale_age_ms']??PHP_INT_MAX)<=300000,
                'reported_by'=>'HomeServer','identity_verified_for_kit'=>false,
            ];
        }
    }
    return $out;
}

function vp3_hardware_tracky_sources_v1(PDO $pdo,array $user): array
{
    $user=vp3_hardware_tracky_scope_v1($pdo,$user);
    if(!tracky_cloud_v270_plugin_enabled($pdo,$user))return ['available'=>false,'reason'=>'Enable Tracky to link an existing HomeServer source.','sources'=>[]];
    if(!vp3_hardware_tracky_ready_v1($pdo))return ['available'=>false,'reason'=>'Tracky and HomeServer storage need Database Upgrade.','sources'=>[]];
    $q=$pdo->prepare("SELECT s.site_id FROM tracky_cloud_sites s
        JOIN homeserver_https_sessions h ON h.user_id=s.user_id AND h.device_id=s.device_id AND h.status='active'
        WHERE s.user_id=? ORDER BY s.site_id LIMIT 101");$q->execute([(int)$user['id']]);$ids=$q->fetchAll(PDO::FETCH_COLUMN);
    $sources=[];$truncated=count($ids)>100;
    foreach(array_slice($ids,0,100) as $id){
        if(count($sources)>=VP3_HARDWARE_TRACKY_SOURCE_LIMIT_V1){$truncated=true;break;}
        $site=vp3_hardware_tracky_site_v1($pdo,(int)$user['id'],(string)$id);if(!$site||!$site['authorized'])continue;
        $label=vp3_hardware_tracky_text_v1($site['label'])?:$id;
        $sources[]=['site_id'=>$id,'source_id'=>'','kind'=>'site','label'=>$label.' — site activity',
            'reporting_site_label'=>$label,'native_site_id'=>null,'native_device_id'=>null];
        foreach(vp3_hardware_tracky_native_v1($pdo,(int)$user['id'],(string)$id) as $native){
            if(count($sources)>=VP3_HARDWARE_TRACKY_SOURCE_LIMIT_V1){$truncated=true;break 2;}
            $sources[]=['site_id'=>$id,'source_id'=>$native['source_id'],'kind'=>'device',
                'label'=>$label.' — '.$native['label'].' (HomeServer-reported source)',
                'reporting_site_label'=>$label,'native_site_id'=>$native['site_id'],'native_device_id'=>$native['device_id']];
        }
    }
    return ['available'=>true,'reason'=>$sources?'':'Pair HomeServer and enable its Tracky Cloud sync to see sources.',
        'sources'=>$sources,'truncated'=>$truncated];
}

function vp3_hardware_tracky_validate_v1(PDO $pdo,array $user,string $siteId,string $sourceId=''): array
{
    if(preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{2,99}\z/D',$siteId)!==1
        ||($sourceId!==''&&preg_match('/\Anative:[a-f0-9]{64}\z/D',$sourceId)!==1)){
        throw new InvalidArgumentException('Choose an existing Tracky source.');
    }
    $options=vp3_hardware_tracky_sources_v1($pdo,$user);
    if(!$options['available'])throw new RuntimeException($options['reason'],403);
    foreach($options['sources'] as $source){
        if(hash_equals($source['site_id'],$siteId)&&hash_equals($source['source_id'],$sourceId))return ['site_id'=>$siteId,'source_id'=>$sourceId];
    }
    throw new RuntimeException('That Tracky source is no longer available to this account.',404);
}

/** Scan a bounded page. An exact native reference never falls back to site activity. */
function vp3_hardware_tracky_events_v1(PDO $pdo,int $owner,array $site,?array $native,int $before=0): array
{
    if($before<0||$before>9007199254740991)throw new InvalidArgumentException('Choose a valid activity page.');
    $sql='SELECT id,site_id,event_id,event_type,severity,confidence,privacy_class,occurred_at,received_at,event_json
        FROM tracky_cloud_events WHERE user_id=? AND site_id=? AND received_at>=?';
    $args=[$owner,$site['site_id'],gmdate('Y-m-d H:i:s',time()-VP3_HARDWARE_TRACKY_HISTORY_DAYS_V1*86400)];
    if($before>0){$sql.=' AND id<?';$args[]=$before;}
    $q=$pdo->prepare($sql.' ORDER BY id DESC LIMIT '.(VP3_HARDWARE_TRACKY_EVENT_SCAN_V1+1));$q->execute($args);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $continuity=vp3_tracky_continuity_v1($pdo,$owner);$events=[];$scanned=0;$last=null;$hasMore=false;
    foreach(array_slice($rows,0,VP3_HARDWARE_TRACKY_EVENT_SCAN_V1) as $row){
        $scanned++;$last=(int)$row['id'];
        try{
            if(($row['site_id']??null)!==$site['site_id'])continue;
            $raw=vp3_tracky_json_v1($row['event_json']??null);
            tracky_cloud_v270_assert_governed_value($raw,'event');
            $event=vp3_tracky_event_v1($row,$site,$continuity);
            $stamp=vp3_tracky_timestamp_v1($row['occurred_at']);$received=vp3_tracky_timestamp_v1($row['received_at']);
            if($stamp===null||$stamp>time()||$received===null||$received>time())continue;
            if(str_starts_with($event['event_id'],'agent-eyes:')
                ||str_starts_with($event['subject_id'],'agent-eyes-')||str_starts_with($event['object_id'],'agent-eyes-'))continue;
            if($native!==null){
                $matched=false;
                foreach(['subject','object'] as $key){
                    $ref=$raw[$key]??null;
                    if(is_array($ref)&&($ref['entity_id']??null)===$native['device_id']
                        &&in_array($ref['type']??null,['device','hardware','sensor','camera','appliance','controller'],true))$matched=true;
                }
                if(!$matched)continue;
            }
            $events[]=['id'=>(int)$row['id'],'event_id'=>$event['event_id'],'event_type'=>$event['event_type'],
                'summary'=>$event['summary'],'severity'=>tracky_cloud_v270_severity((string)$row['severity']),
                'occurred_at'=>gmdate('Y-m-d\TH:i:s\Z',$stamp),'received_at'=>gmdate('Y-m-d\TH:i:s\Z',$received),
                'scope'=>$native===null?'site':'device'];
        }catch(RuntimeException|JsonException){continue;}
        if(count($events)>=VP3_HARDWARE_TRACKY_EVENT_LIMIT_V1){$hasMore=count($rows)>$scanned;break;}
    }
    if($scanned>=VP3_HARDWARE_TRACKY_EVENT_SCAN_V1&&count($rows)>$scanned)$hasMore=true;
    return ['events'=>$events,'next_cursor'=>$hasMore?$last:null,'history_days'=>VP3_HARDWARE_TRACKY_HISTORY_DAYS_V1];
}

function vp3_hardware_tracky_view_v1(PDO $pdo,array $user,array $row,int $before=0,bool $withEvents=true): array
{
    $user=vp3_hardware_tracky_scope_v1($pdo,$user);
    if((int)($row['owner_user_id']??0)!==(int)$user['id'])throw new RuntimeException('Hardware record not found.',404);
    $siteId=(string)($row['tracky_site_id']??'');$sourceId=(string)($row['tracky_source_id']??'');
    $base=['available'=>false,'state'=>'unlinked','reason'=>'Choose an existing Tracky source to view its observations.',
        'binding'=>$siteId===''?null:['site_id'=>$siteId,'source_id'=>$sourceId,'kind'=>$sourceId===''?'site':'device'],
        'source'=>null,'device'=>null,'events'=>[],'next_cursor'=>null,'log_scope'=>$sourceId===''?'site':'device',
        'log_label'=>$sourceId===''?'Tracky site activity':'HomeServer-reported device activity',
        'paired'=>false,'verified_sdk_version'=>null,'history_days'=>VP3_HARDWARE_TRACKY_HISTORY_DAYS_V1];
    if($siteId==='')return $base;
    if(!tracky_cloud_v270_plugin_enabled($pdo,$user))return array_replace($base,['state'=>'unavailable','reason'=>'Tracky is disabled. The saved association is retained.']);
    if(!vp3_hardware_tracky_ready_v1($pdo))return array_replace($base,['state'=>'unavailable','reason'=>'Tracky and HomeServer storage need Database Upgrade.']);
    try{
        $site=vp3_hardware_tracky_site_v1($pdo,(int)$user['id'],$siteId);
        if(!$site)return array_replace($base,['state'=>'unavailable','reason'=>'The linked Tracky source is unavailable.']);
        if(!$site['authorized'])return array_replace($base,['state'=>'revoked','reason'=>'The linked HomeServer is no longer authorized.']);
        $continuity=vp3_tracky_continuity_v1($pdo,(int)$user['id']);
        $fresh=vp3_hardware_tracky_recent_v1($site['last_seen_at'])&&($site['status']??'')==='healthy'&&($continuity['current']??false)===true;
        $label=vp3_hardware_tracky_text_v1($site['label'])?:$siteId;
        $path='/tracky.php?site='.rawurlencode($siteId);
        $base['source']=['label'=>$label,'device_id'=>(string)$site['device_id'],
            'status'=>in_array($site['status'],['healthy','degraded','offline','disabled','unknown'],true)?$site['status']:'unknown',
            'last_seen_at'=>vp3_hardware_tracky_time_v1($site['last_seen_at']),'fresh'=>$fresh,
            'tracky_url'=>function_exists('url')?url($path):$path,'continuity'=>$continuity['state']??'unknown'];
        $native=null;
        if($sourceId!==''){
            $native=vp3_hardware_tracky_native_v1($pdo,(int)$user['id'],$siteId)[$sourceId]??null;
            if(!$native)return array_replace($base,['state'=>'unavailable','reason'=>'This native source is no longer shared by HomeServer. No site activity is substituted.']);
            $native['fresh']=$fresh&&$native['fresh'];$base['device']=$native;
            $base['log_label']='HomeServer-reported device activity — '.$native['label'];
        }else $base['log_label']='Tracky site activity — '.$label;
        $log=$withEvents?vp3_hardware_tracky_events_v1($pdo,(int)$user['id'],$site,$native,$before):[];
        // Observation reads can span revocation, plugin changes, or re-pairing.
        // Fence the result against the same native session generation; never
        // expose this internal credential hash in any projection or history.
        $live=vp3_hardware_tracky_scope_v1($pdo,$user);
        $again=vp3_hardware_tracky_site_v1($pdo,(int)$live['id'],$siteId);
        if(!tracky_cloud_v270_plugin_enabled($pdo,$live)||!$again||!$again['authorized']
            ||!hash_equals((string)$site['device_id'],(string)$again['device_id'])
            ||!hash_equals((string)$site['authorization_hash'],(string)$again['authorization_hash'])){
            return array_replace($base,['available'=>false,'state'=>'revoked','reason'=>'Tracky or HomeServer authorization changed. Refresh the record.',
                'source'=>null,'device'=>null,'events'=>[],'next_cursor'=>null]);
        }
        $continuity=vp3_tracky_continuity_v1($pdo,(int)$live['id']);
        $fresh=vp3_hardware_tracky_recent_v1($again['last_seen_at'])&&($again['status']??'')==='healthy'&&($continuity['current']??false)===true;
        $base['source']['fresh']=$fresh;$base['source']['last_seen_at']=vp3_hardware_tracky_time_v1($again['last_seen_at']);
        $base['source']['continuity']=$continuity['state']??'unknown';
        if($native!==null){
            $native=vp3_hardware_tracky_native_v1($pdo,(int)$live['id'],$siteId)[$sourceId]??null;
            if(!$native)return array_replace($base,['state'=>'unavailable','reason'=>'This native source is no longer shared by HomeServer.',
                'device'=>null,'events'=>[],'next_cursor'=>null]);
            $native['fresh']=$fresh&&$native['fresh'];$base['device']=$native;
        }
        $current=$native===null?$fresh:$native['fresh'];
        return array_replace($base,$log,['available'=>true,'state'=>$current?'observed':'stale',
            'reason'=>$current?'Observed through the existing HomeServer connection. This association does not pair or verify the purchased kit.':'The saved source is last known; current device operation is unverified.']);
    }catch(PDOException){return array_replace($base,['state'=>'unavailable','reason'=>'Tracky observations are temporarily unavailable.']);}
}
