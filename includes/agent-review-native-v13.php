<?php
declare(strict_types=1);

require_once __DIR__.'/agent-review-peers-v8.php';

/**
 * Short-lived typed attestations per source adapter and case in this private Chat.
 * The native readers do not, for example, know a setup margin or whether a
 * completed call contained an offer. Never infer those fields from a title,
 * visit, scan, recording, successful call, saved draft or uploaded clip.
 *
 * A trusted, owner-authorized adapter can publish or withdraw these links in
 * its existing transaction using vp3_peer_publish_v13. No web/model writer.
 * Each receipt pins two independently verified revisions. The adapter must
 * replace it after a new measurement, version, request or scope change.
 */
const VP3_NATIVE_PEERS_V13=[
    'planning'=>'location','transcripts'=>'gmail','production'=>'operator','commerce'=>'canvas','hardware'=>'video',
];

function vp3_peer_native_fields_v13(string $role,array $fields):bool
{
    $digest=static fn($v)=>is_string($v)&&preg_match('/^[a-f0-9]{64}$/D',$v);
    $minute=static fn($v)=>is_int($v)&&$v>=0&&$v<=1440;
    $positive=static fn($v)=>is_int($v)&&$v>0;
    $f=$fields;
    return match($role){
        'planning'=>count($f)===4&&$digest($f['occurrence']??null)&&$digest($f['arrival']??null)
            &&$minute($f['setup_minutes']??null)&&$minute($f['delay_minutes']??null),
        'transcripts'=>count($f)===11&&$digest($f['event']??null)&&$digest($f['mail_event']??null)
            &&$digest($f['speaker']??null)&&$positive($f['segment']??null)&&$digest($f['turn']??null)
            &&$digest($f['thread']??null)&&$digest($f['room']??null)&&$digest($f['mail_room']??null)
            &&($f['conditional']??false)===true&&is_string($f['date']??null)&&$f['date']===($f['mail_date']??null)
            &&preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$f['date'],$m)&&checkdate((int)$m[2],(int)$m[3],(int)$m[1]),
        'production'=>count($f)===4&&$digest($f['shot']??null)&&is_string($f['call']??null)
            &&preg_match('/^[a-f0-9]{32}$/D',$f['call'])&&($f['requested']??null)===true&&($f['offer_verified']??null)===true,
        'commerce'=>count($f)===4&&$digest($f['order']??null)&&$digest($f['order_revision']??null)
            &&is_string($f['record']??null)&&preg_match('/^[a-f0-9-]{36}:[a-f0-9]{64}$/D',$f['record'])
            &&($f['resolution_verified']??null)===true,
        'hardware'=>count($f)===5&&($f['requested']??null)===true&&$positive($f['clip']??null)
            &&is_int($f['in_ms']??null)&&$f['in_ms']>=0&&$positive($f['out_ms']??null)&&$f['out_ms']>$f['in_ms']
            &&is_array($f['measurement']??null)&&vp3_peer_measurement_v13($f['measurement'])===$f['measurement'],
        default=>false,
    };
}

/** Compare-and-swap protects a withdrawal from an in-flight or replayed write.
 * A null record is a tombstone. The revision is never reset. */
function vp3_peer_case_v14(string $role,array $f):string
{
    return match($role){
        'planning'=>$f['occurrence'],'production'=>$f['shot'],'commerce'=>$f['order'],'transcripts'=>$f['event'],
        'hardware'=>vp3_role_hash_v3([$f['measurement']['device'],$f['clip'],$f['in_ms'],$f['out_ms']]),
    };
}

function vp3_peer_slot_v14(array $scope,string $role,string $case):string
{
    return 'peer14_'.substr(vp3_role_hash_v3([$scope,$role,$case]),0,40);
}

function vp3_peer_publish_v13(PDO $db,array $user,array $binding,string $role,int $version,?array $record,?string $case=null):int
{
    if(!$db->inTransaction()||!isset(VP3_NATIVE_PEERS_V13[$role])||$version<0)throw new LogicException('Invalid comparison request.');
    $scope=vp3_role_scope_v3($user,$binding);
    $body=[];
    $slot='peer_evidence_v13'; // Legacy slot never addresses an individually keyed case.
    if($case!==null){
        if(!preg_match('/^[a-f0-9]{64}$/D',$case))throw new InvalidArgumentException('Invalid case.');
        $slot=vp3_peer_slot_v14($scope,$role,$case);
        if(!$version){
            // Writers serialize on the owner lock. Bound simultaneous slots per adapter.
            $q=$db->prepare("SELECT COUNT(*) FROM agent_personal_settings_v1
                WHERE owner_user_id=? AND agent_id=? AND specialist=? AND setting_name LIKE 'peer14_%'
                  AND body_json<>'[]'");
            $q->execute([$scope[0],$scope[1],$role]);
            if((int)$q->fetchColumn()>=32)throw new RuntimeException('Withdraw old cases before publishing.',409);
        }
    }
    if($record!==null){
        $now=time();
        if(count($record)!==5||!is_array($record['fields']??null)||!vp3_peer_native_fields_v13($role,$record['fields'])
            ||!is_int($record['observed']??null)||$record['observed']>$now||$record['observed']<$now-86400
            ||!is_int($record['expires']??null)||$record['expires']<=$now||$record['expires']>$record['observed']+86400)
            throw new InvalidArgumentException('Invalid evidence or verification interval.');
        foreach(['primary','advisor'] as $key)
            if(!is_string($record[$key]??null)||!preg_match('/^[a-f0-9]{64}$/D',$record[$key]))throw new InvalidArgumentException('Missing version.');
        $authority=[$scope];
        foreach([$role,VP3_NATIVE_PEERS_V13[$role]] as $id){
            $access=vp3_specialist_runtime_access_v1($db,$user,$id,true);
            if(empty($access['allowed'])||($access['activity_mode']??null)!=='proactive')throw new RuntimeException('Review unavailable.',403);
            $authority[]=vp3_role_epoch_v3($user,$id,$access);
        }
        $body=['scope'=>vp3_role_hash_v3($authority),'record'=>$record,'received'=>$now];
        if($case!==null){
            if($case!==vp3_peer_case_v14($role,$record['fields']))throw new InvalidArgumentException('Case mismatch.');
            $body['case']=$case;
        }
    }
    $args=[$version+1,json_encode($body,JSON_THROW_ON_ERROR),$scope[0],$scope[1],$role,$slot];
    if(!$version){
        $stmt=$db->prepare('INSERT INTO agent_personal_settings_v1 (revision,body_json,owner_user_id,agent_id,specialist,setting_name) VALUES(?,?,?,?,?,?)');
    }else{
        $stmt=$db->prepare('UPDATE agent_personal_settings_v1 SET revision=?,body_json=? WHERE owner_user_id=? AND agent_id=? AND specialist=? AND setting_name=? AND revision=?');
        $args[]=$version;
    }
    $stmt->execute($args);
    if($stmt->rowCount()!==1)throw new RuntimeException('Evidence changed.',409);
    return $version+1;
}

/** Bind one unambiguous, dated room mention. A conditional statement is
 * never evidence of confirmation. No text enters the stored receipt. */
function vp3_peer_room_v13(string $text,string $date,string $room,bool $conditional):bool
{
    return strlen($text)<=2048&&preg_match_all('/\b\d{4}-\d{2}-\d{2}\b/u',$text,$dates)===1
        &&$dates[0][0]===$date&&preg_match_all('/\broom\s+([a-z0-9-]{1,24})\b/iu',$text,$rooms)===1
        &&vp3_role_hash_v3([strtoupper($rooms[1][0])])===$room
        &&!preg_match('/\b(?:never|not|canceled|cancelled|instead|withdrawn)\b|\?/iu',$text)
        &&(!$conditional||preg_match('/\b(?:if|unless|tentative|conditional|pending|subject to)\b/iu',$text));
}

/** Retrieve a second native version from saved metadata only. Authorization
 * applies to the exact Chat, source and role. Never open media or place calls. */
function vp3_peer_advisor_v13(PDO $db,array $scope,array $binding,string $role,array $f,int $now):?string
{
    $owner=(int)$scope['user']['id'];$agent=$scope['agent_id'];$chat=$scope['conversation_id'];
    if($role==='planning'){
        require_once __DIR__.'/agent-specialist-connected-v5.php';
        $page=vp3_connected_location_page_v5($db,$scope,0);
        foreach($page[1] as $fix){
            if(($fix['source_kind']??null)==='phone_arrival'&&($fix['case_ref']??null)===$f['arrival']
                &&($fix['expires_epoch']??0)>$now&&($fix['consent_active']??false)===true
                &&($fix['uses_live_fix']??false)===true&&($fix['delayed_fix']??true)===false
                &&($fix['accuracy']??null)==='within_saved_zone')return $fix['source_revision'];
        }
    }
    if($role==='transcripts'){
        require_once __DIR__.'/agent-coordination-sources-v1.php';
        $mail=vp3_coordination_gmail_sources_v1($db,$scope,$binding,[$f['thread']]);
        $item=$mail['items']['gmail:'.$f['thread']]??null;
        if(($mail['coverage']??null)!=='ready'||($item['source_action']['item_ref']??null)!==$f['turn']
            ||!vp3_peer_room_v13($item['summary']??'',$f['mail_date'],$f['mail_room'],false))return null;
        // A saved finding can intentionally refer to an older handoff. The
        // current report anchor and the selected turn must agree exactly.
        $mailbox=agent_connection_gmail_inbox_bound_scope_v1($db,$scope['user']);
        $bound=agent_email_matters_policy_scope_v1($mailbox['policy']);
        if(!$bound)return null;
        $stmt=$db->prepare('SELECT source_triage_id FROM agent_email_running_report_v1 WHERE owner_user_id=? AND connection_id=? AND grant_key=? AND thread_key=? AND due_at IS NULL AND failures=0');
        $stmt->execute([...$bound,$f['thread']]);
        if($stmt->fetchColumn()===$f['turn'])return $item['revision'];
    }
    if($role==='production'){
        require_once __DIR__.'/phone-workspace-v1.php';
        $phone=vp3_phone_workspace_scope_v1($db,$scope['user'],['agent_id'=>$agent,'conversation_id'=>$chat]);
        if(!vp3_phone_package_v100($db,$owner)['voice'])return null;
        $stmt=$db->prepare("SELECT c.public_id,c.phone_number_id,c.ended_epoch,c.updated_epoch,c.duration_seconds
            FROM phone_browser_calls_v1 c JOIN phone_cloud_numbers_v100 n ON n.id=c.phone_number_id
                AND n.owner_user_id=c.owner_user_id AND n.agent_id=c.agent_id AND n.provider='twilio' AND n.voice_enabled=1
            WHERE c.owner_user_id=? AND c.agent_id=? AND c.conversation_id=? AND c.public_id=? AND c.state='completed'
                AND c.direction='inbound' AND c.duration_seconds>0 AND c.ended_epoch BETWEEN ? AND ?");
        $stmt->execute([$phone['owner_user_id'],$agent,$chat,$f['call'],$now-86400,$now]);
        if($row=$stmt->fetch(PDO::FETCH_ASSOC))return vp3_role_hash_v3(array_map('strval',$row));
    }
    if($role==='commerce'){
        require_once __DIR__.'/agent-coordination-canvas-v1.php';
        $canvas=vp3_coordination_canvas_sources_v1($db,$scope,[$f['record']],new DateTimeImmutable('@'.$now));
        $item=$canvas['items']['canvas:'.$f['record']]??null;
        if(($canvas['coverage']??null)==='ready'&&($item['status']??null)==='completed')return $item['revision'];
    }
    if($role==='hardware'){
        if($agent>0&&(!function_exists('user_data_policy_can_use_v236')
            ||!user_data_policy_can_use_v236($db,$scope['principal'],$owner,'knowledge','phone-media',false)))return null;
        $stmt=$db->prepare("SELECT s.id,s.signature,s.receipt_id,a.id AS asset_id,a.updated_at,a.duration_seconds,a.file_size
            FROM vp3_phone_media_submissions_v1 s JOIN user_media_assets a ON a.user_id=s.owner_user_id AND a.id=s.asset_id
            JOIN vp3_phone_chat_turns_v1 t ON t.owner_user_id=s.owner_user_id AND t.agent_id=s.agent_id
                AND t.conversation_id=s.conversation_id AND t.assistant_message_id=s.receipt_id AND t.map_link='phone_media'
            JOIN chat_messages m ON m.user_id=s.owner_user_id AND m.conversation_id=s.conversation_id AND m.id=s.receipt_id AND m.role='assistant'
            WHERE s.owner_user_id=? AND s.agent_id=? AND s.conversation_id=? AND a.id=? AND a.media_type='video'
                AND a.source='phone_companion' AND a.file_size>0 AND t.map_device_id=? LIMIT 2");
        $stmt->execute([$owner,$agent,$chat,$f['clip'],(string)$f['clip']]);
        $rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)!==1||$f['out_ms']>(float)$rows[0]['duration_seconds']*1000)return null;
        if(schema_metadata_table_exists($db,'vp3_phone_media_reviews_v1')){
            $q=$db->prepare('SELECT state,revision FROM vp3_phone_media_reviews_v1 WHERE owner_user_id=? AND asset_id=?');
            $q->execute([$owner,$f['clip']]);
            if($review=$q->fetch(PDO::FETCH_ASSOC)){
                if(!in_array($review['state'],['received','approved'],true))return null;
                $rows[0]+=$review;
            }
        }
        return vp3_role_hash_v3(array_map('strval',$rows[0]));
    }
    return null;
}

function vp3_peer_primary_v13(PDO $db,array $scope,string $role,string $ref,array $a,array $f,int $now):?array
{
    if($role==='planning'){
        $window=$a['review_window']??[];
        if(($a['kind']??null)!=='calendar'||($window['all_day']??true)!==false
            ||($window['content_truncated']??true)!==false||empty($window['start_at_utc'])||empty($window['end_at_utc'])
            ||strtotime($window['end_at_utc'].' UTC')<=$now
            ||vp3_role_hash_v3([$ref,$window['start_at_utc'],$window['end_at_utc']])!==$f['occurrence'])return null;
        return [['occurrence_id'=>$f['occurrence'],'setup_margin_minutes'=>$f['setup_minutes']],
            ['occurrence_id'=>$f['occurrence'],'delay_minutes'=>$f['delay_minutes'],'consent_active'=>true,
                'uses_live_fix'=>true,'delayed_fix'=>false,'accuracy'=>'within_saved_zone']];
    }
    if($role==='transcripts'){
        if(($a['kind']??null)!=='transcript'||!preg_match('/^transcript:([1-9][0-9]*)$/D',$ref,$m)
            ||$f['event']!==$f['mail_event'])return null;
        // The transcript capability already checked the current session.
        // Also verify the exact authorized speaker and range, excluding notes.
        [$where,$args]=vp3_transcript_scope_v1($scope['user'],$scope['principal']);
        $q=$db->prepare("SELECT t.speaker_label,t.started_ms,t.ended_ms,t.transcript_text FROM artist_transcript_segments_v172 t
            JOIN artist_transcript_sessions_v172 s ON s.id=t.session_id WHERE ($where) AND s.id=? AND t.id=?
            AND t.segment_type='transcript' AND t.started_ms>=0 AND t.ended_ms>t.started_ms");
        $q->execute([...$args,(int)$m[1],$f['segment']]);
        $segment=$q->fetch(PDO::FETCH_ASSOC);
        if(!$segment||trim((string)$segment['speaker_label'])===''
            ||!vp3_peer_room_v13((string)$segment['transcript_text'],$f['date'],$f['room'],true)
            ||vp3_role_hash_v3([$ref,$f['segment'],$segment['speaker_label'],(int)$segment['started_ms'],(int)$segment['ended_ms']])!==$f['speaker'])return null;
        return [['event_ref'=>$f['event'],'event_date'=>$f['date'],'room'=>$f['room'],'conditional'=>true],
            ['event_ref'=>$f['mail_event'],'event_date'=>$f['mail_date'],'room'=>$f['mail_room'],'latest_turn'=>true]];
    }
    if($role==='production'&&($a['source_kind']??null)==='production_capture'&&($a['private_review']??null)===true
        &&($a['shot_key']??null)===$f['shot']&&($a['capture_state']??null)==='unassigned'
        &&(empty($a['due_epoch'])||$a['due_epoch']>$now)){
        return [[],['request_ref'=>$f['shot'],'callback_verified'=>true,'replacement_offered'=>true]];
    }
    if($role==='commerce'&&($a['business_review']??false)===true&&($a['order_ref']??null)===$f['order']
        &&($a['order_revision']??null)===$f['order_revision']){
        return [[],['order_ref'=>$f['order'],'order_revision'=>$f['order_revision'],'resolution_verified'=>true]];
    }
    if($role==='hardware'&&($a['source_kind']??null)==='prototype_lab'&&($a['simulated']??false)===true
        &&($a['device_ref']??null)===$f['measurement']['device']){
        return [[],['device_ref'=>$a['device_ref'],'device_revision'=>$f['measurement']['revision'],
            'physical'=>true,'measurement'=>$f['measurement']]];
    }
    return null;
}

/** Rebuild all five optional joins from current server input. A failed or
 * unavailable reader cannot add any advice. A later invalidation causes the
 * assessment to be retried before its jobs or comparison credits commit. */
function vp3_peer_native_v13(PDO $db,array $user,array $binding,array $epochs,array $catalog,array $evidence,array $reports,int $now,?array &$matrix=null):array
{
    $matrix=[];
    foreach(VP3_NATIVE_PEERS_V13 as $role=>$peer){
        $allowed=isset($epochs[$role],$epochs[$peer])&&($catalog[$role]['review_access']['review']??null)==='eligible'
            &&($catalog[$peer]['review_access']['review']??null)==='eligible';
        $matrix[$role]=['state'=>$allowed?'not_checked':'restricted','count'=>0,'observed'=>0,'received'=>0];
    }
    if(!$epochs||(!$reports&&!$evidence)||!schema_metadata_table_exists($db,'agent_personal_settings_v1')
        ||!schema_metadata_column_exists($db,'agent_personal_settings_v1','revision')
        ||(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null))return [];
    $scope=vp3_role_scope_v3($user,$binding);
    $q=$db->prepare("SELECT specialist,setting_name,revision,body_json FROM agent_personal_settings_v1
        WHERE owner_user_id=? AND agent_id=? AND (setting_name='peer_evidence_v13'
          OR (setting_name LIKE 'peer14_%' AND body_json<>'[]'))
        AND specialist IN ('planning','transcripts','production','commerce','hardware') ORDER BY specialist,setting_name");
    $q->execute([$scope[0],$scope[1]]);
    $records=$q->fetchAll(PDO::FETCH_ASSOC);
    foreach($matrix as $role=>$cell)if($cell['state']==='not_checked')$matrix[$role]['state']='not_supplied';
    if(!$records)return [];
    $items=vp3_review_observations_v8(['evidence'=>$evidence,'specialist_reports'=>$reports],$now);
    $out=[];
    foreach($records as $row){
        $role=$row['specialist'];$peer=VP3_NATIVE_PEERS_V13[$role];
        if(!isset($epochs[$role],$epochs[$peer])||($catalog[$role]['review_access']['review']??null)!=='eligible'
            ||($catalog[$peer]['review_access']['review']??null)!=='eligible'||strlen($row['body_json'])>4096)continue;
        $body=json_decode($row['body_json'],true,8);
        $r=$body['record']??null;
        if(is_array($r)&&($body['scope']??null)===vp3_role_hash_v3([$scope,$epochs[$role],$epochs[$peer]])
            &&!$matrix[$role]['count']){
            $matrix[$role]['state']=is_int($r['expires']??null)&&$r['expires']<=$now?'expired':'unmatched';
        }
        if(!is_array($r)||($body['scope']??null)!==vp3_role_hash_v3([$scope,$epochs[$role],$epochs[$peer]])
            ||!is_int($r['observed']??null)||$r['observed']>$now||!is_int($r['expires']??null)
            ||$r['expires']<=$now||$r['expires']>$r['observed']+86400||!is_array($r['fields']??null)
            ||!vp3_peer_native_fields_v13($role,$r['fields'])||!is_string($r['advisor']??null)
            ||!is_string($r['primary']??null)||$r['advisor']===$r['primary'])continue;
        $case=vp3_peer_case_v14($role,$r['fields']);
        $key=$role;
        if($row['setting_name']!=='peer_evidence_v13'){
            if(($body['case']??null)!==$case||$row['setting_name']!==vp3_peer_slot_v14($scope,$role,$case))continue;
            $key=$role.':'.$case;
        }else{
            // Migration cannot revive legacy support when a replacement is withdrawn.
            $exists=$db->prepare('SELECT 1 FROM agent_personal_settings_v1 WHERE owner_user_id=? AND agent_id=? AND specialist=? AND setting_name=?');
            $exists->execute([$scope[0],$scope[1],$role,vp3_peer_slot_v14($scope,$role,$case)]);
            if($exists->fetchColumn())continue;
        }
        foreach($items as $ref=>$a){
            $isReport=str_starts_with((string)$ref,'@report:');
            if(($a['source_revision']??$a['revision']??null)!==$r['primary']
                ||($isReport?vp3_role_report_id_v3($a):vp3_initiative_source_specialist_v1($a))!==$role
                ||(!$isReport&&!in_array($ref,$catalog[$role]['current_sources']??[],true)))continue;
            try{
                $toolsScope??=vp3_initiative_tools_scope_v1($db,$user,$binding);
                $join=vp3_peer_primary_v13($db,$toolsScope,$role,$ref,$a,$r['fields'],$now);
                if(!$join||vp3_peer_advisor_v13($db,$toolsScope,$binding,$role,$r['fields'],$now)!==$r['advisor'])continue;
            }catch(Throwable $error){
                if($db->inTransaction()&&$error instanceof PDOException)throw $error;
                continue;
            }
            [$left,$right]=$join;
            $effect=vp3_peer_relation_v8($role,$peer,$a+$left,$right);
            if($effect==='unlinked')continue;
            $cell=$matrix[$role];
            $matrix[$role]=['state'=>'available','count'=>$cell['count']+1,
                'observed'=>max($cell['observed'],$r['observed']),
                'received'=>max($cell['received'],(int)($body['received']??0))];
            $out[$key]=['case'=>$case,'observed'=>$r['observed'],'revision'=>(int)$row['revision'],'source'=>$ref,'primary'=>$r['primary'],'left'=>$left,'right'=>$right,
                'report'=>['specialist'=>$peer,'state'=>'ready','source_kind'=>'native_peer_review','observed'=>$effect,
                    'expires_epoch'=>$r['expires'],'source_revision'=>$r['advisor'],'comparison_only'=>true]];
            break;
        }
    }
    return $out;
}

/** The provider sees only a comparison code. Exact values and source
 * identifiers stay on the server for the post-inference comparison. */
function vp3_peer_packet_v13(array &$packet,array $native):void
{
    if(!$native)return;
    foreach($native as $role=>$join){
        $packet['specialist_reports'][]=$join['report'];
        $ref='@report:'.count($packet['specialist_reports']);
        $packet['comparison_context_only'][]=$ref;
        $packet['peer_proofs'][$ref]=$join;
    }
    $packet['peer_rule']='Native peer reviews are comparison context only. No independent assignments. A matching room does not confirm a conditional booking. A replacement is an option. A resolution requires a fresh transaction check. A clip without an independent measurement proves no physical result.';
}

/** This adapter is restricted to trusted, local server processes. Consume
 * exactly one bounded stdin object. No source identifiers in argv or logs. */
function vp3_peer_command_v13(string $operation,string $json):array
{
    if(PHP_SAPI!=='cli'||!in_array($operation,['--publish','--withdraw'],true)||strlen($json)>4096)
        throw new InvalidArgumentException('Invalid comparison request.');
    $input=json_decode($json,true,8,JSON_THROW_ON_ERROR);
    $expected=['owner','agent','chat','policy','role','version'];
    if($operation==='--publish')$expected[]='record';
    if(is_array($input)&&array_key_exists('case',$input)){
        if(!is_string($input['case'])||!preg_match('/^[a-f0-9]{64}$/D',$input['case']))
            throw new InvalidArgumentException('Invalid case.');
        $expected[]='case';
    }
    if(!is_array($input)||count($input)!==count($expected)||array_diff($expected,array_keys($input))
        ||!is_string($input['role'])||!isset(VP3_NATIVE_PEERS_V13[$input['role']])
        ||!is_string($input['policy'])||!preg_match('/^[a-f0-9]{32}$/D',$input['policy'])
        ||($operation==='--publish'&&!is_array($input['record'])))throw new InvalidArgumentException('Invalid comparison scope.');
    foreach(['owner'=>1,'agent'=>0,'chat'=>1,'version'=>$operation==='--withdraw'?1:0] as $key=>$min)
        if(!is_int($input[$key])||$input[$key]<$min||$input[$key]>9007199254740991)throw new InvalidArgumentException('Invalid identifier.');
    return $input;
}

function vp3_peer_import_v13(PDO $db,string $operation,string $json):int
{
    $input=vp3_peer_command_v13($operation,$json);
    $user=agent_cognitive_loop_v310_user($input['owner']);
    if(!$user||(int)$user['id']!==$input['owner']||$db->inTransaction())throw new RuntimeException('Owner unavailable.',403);
    return vp3_initiative_in_scope_v1($user,$input['agent'],static function()use($db,$user,$input):int{
        $db->beginTransaction();
        try{
            vp3_initiative_owner_lock_v1($db,$user);
            $binding=vp3_initiative_policy_v1($user,$input['agent']);
            if(($binding['revision']??null)!==$input['policy']||($binding['conversation_id']??null)!==$input['chat']
                ||vp3_initiative_binding_agent_v1($binding)!==$input['agent'])throw new RuntimeException('Scope changed.',403);
            $scope=vp3_initiative_checked_access_v1($db,$user,$binding);
            $role=$input['role'];$record=$input['record']??null;
            $version=vp3_peer_publish_v13($db,$scope['user'],$binding,$role,$input['version'],$record,$input['case']??null);
            if($record!==null&&vp3_peer_advisor_v13($db,$scope,$binding,$role,$record['fields'],time())!==$record['advisor'])
                throw new RuntimeException('Advisor version changed.',409);
            $db->commit();
            return $version;
        }catch(Throwable $error){
            if($db->inTransaction())$db->rollBack();
            throw $error;
        }
    });
}
