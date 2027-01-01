<?php
declare(strict_types=1);
require_once __DIR__.'/private-alert-policy-r7.php';

require_once __DIR__.'/agent-chat-boundary-v380.php';

const VP3_COGNITIVE_PRESENTATION_V510='vp3-cognitive-presentation-v510-20260918';
const VP3_COGNITIVE_PRESENTATION_POLL_SECONDS_V510=30;
const VP3_COGNITIVE_DIGEST_NORMAL_IDLE_MINUTES_V510=60;
const VP3_COGNITIVE_DIGEST_ATTENTION_IDLE_MINUTES_V510=30;

function vp3_cognitive_presentation_owns_attention_v510(): bool{return true;}

function vp3_cognitive_presentation_schema_ready_v510(?PDO $pdo=null): bool
{
    $pdo??=db();
    return (bool)$pdo&&table_exists('cognitive_presentation_state_v510')&&table_exists('cognitive_return_digests_v510');
}

function vp3_cognitive_presentation_ensure_schema_v510(?PDO $pdo=null): void
{
    $pdo??=db();
    if(!$pdo)throw new RuntimeException('Database connection is unavailable.');
    if(vp3_cognitive_presentation_schema_ready_v510($pdo))return;
    if(!table_exists('users'))throw new RuntimeException('VP3 users must exist before Cognitive Presentation.');

    $pdo->exec("CREATE TABLE IF NOT EXISTS cognitive_presentation_state_v510 (
      owner_user_id INT UNSIGNED NOT NULL,
      agent_namespace VARCHAR(80) NOT NULL DEFAULT 'system',
      last_meaningful_at DATETIME NOT NULL,
      baseline_notification_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
      last_voice_notification_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
      last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (owner_user_id,agent_namespace),
      INDEX idx_cognitive_presentation_seen_v510 (owner_user_id,last_seen_at),
      CONSTRAINT fk_cognitive_presentation_state_owner_v510 FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS cognitive_return_digests_v510 (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      public_id CHAR(36) NOT NULL,
      owner_user_id INT UNSIGNED NOT NULL,
      agent_namespace VARCHAR(80) NOT NULL DEFAULT 'system',
      start_notification_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
      end_notification_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
      idle_minutes INT UNSIGNED NOT NULL DEFAULT 0,
      summary VARCHAR(600) NOT NULL,
      items_json MEDIUMTEXT NOT NULL,
      status VARCHAR(24) NOT NULL DEFAULT 'presented',
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      acknowledged_at DATETIME NULL,
      dismissed_at DATETIME NULL,
      UNIQUE KEY uq_cognitive_return_digest_public_v510 (public_id),
      UNIQUE KEY uq_cognitive_return_digest_window_v510 (owner_user_id,agent_namespace,end_notification_id),
      INDEX idx_cognitive_return_digest_owner_v510 (owner_user_id,agent_namespace,status,created_at,id),
      CONSTRAINT fk_cognitive_return_digest_owner_v510 FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function vp3_cognitive_presentation_latest_notification_id_v510(PDO $pdo,int $uid): int
{
    if($uid<1||!table_exists('notifications'))return 0;
    try{$s=$pdo->prepare('SELECT COALESCE(MAX(id),0) FROM notifications WHERE user_id=?');$s->execute([$uid]);return max(0,(int)$s->fetchColumn());}
    catch(Throwable $e){return 0;}
}

function vp3_cognitive_presentation_state_row_v510(PDO $pdo,array $user,string $namespace): array
{
    if(!vp3_cognitive_presentation_schema_ready_v510($pdo))throw new RuntimeException('Cognitive Presentation schema is not ready.');
    $uid=(int)($user['id']??0);if($uid<1)throw new RuntimeException('A signed-in VP3 user is required.');
    $namespace=vp3_cognitive_validate_namespace_v500($pdo,$user,$namespace);
    $s=$pdo->prepare('SELECT * FROM cognitive_presentation_state_v510 WHERE owner_user_id=? AND agent_namespace=? LIMIT 1');
    $s->execute([$uid,$namespace]);$row=$s->fetch();
    if(is_array($row))return $row;
    $latest=vp3_cognitive_presentation_latest_notification_id_v510($pdo,$uid);
    $pdo->prepare('INSERT INTO cognitive_presentation_state_v510 (owner_user_id,agent_namespace,last_meaningful_at,baseline_notification_id,last_voice_notification_id,last_seen_at) VALUES (?,?,UTC_TIMESTAMP(),?,?,UTC_TIMESTAMP())')
        ->execute([$uid,$namespace,$latest,$latest]);
    $s->execute([$uid,$namespace]);$row=$s->fetch();
    if(!is_array($row))throw new RuntimeException('Cognitive Presentation state could not be initialized.');
    return $row;
}

function vp3_cognitive_presentation_touch_v510(PDO $pdo,array $user,string $namespace): void
{
    vp3_cognitive_presentation_state_row_v510($pdo,$user,$namespace);
    $latest=vp3_cognitive_presentation_latest_notification_id_v510($pdo,(int)$user['id']);
    $pdo->prepare('UPDATE cognitive_presentation_state_v510 SET last_meaningful_at=UTC_TIMESTAMP(),baseline_notification_id=?,last_seen_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE owner_user_id=? AND agent_namespace=?')
        ->execute([$latest,(int)$user['id'],$namespace]);
}

function vp3_cognitive_presentation_idle_minutes_v510(array $row): int
{
    $last=strtotime((string)($row['last_meaningful_at']??''))?:time();
    return max(0,(int)floor((time()-$last)/60));
}

function vp3_cognitive_presentation_internal_url_v510(string $url): string
{
    $url=trim($url);
    return $url!==''&&str_starts_with($url,'/')&&!str_starts_with($url,'//')?mb_strimwidth($url,0,500,''):'';
}

function vp3_cognitive_presentation_notification_rows_v510(PDO $pdo,array $user,int $afterId,int $limit=100): array
{
    $uid=(int)($user['id']??0);$limit=max(1,min(150,$limit));
    if($uid<1||!table_exists('notifications'))return [];
    try{
        $predicate=function_exists('notification_system_sql_predicate')?notification_system_sql_predicate('n'):'1=1';
        if(function_exists('notification_gmail_inbox_scope_sql_v1'))$predicate.=' AND '.notification_gmail_inbox_scope_sql_v1($pdo,$user,'n');
        $s=$pdo->prepare("SELECT n.* FROM notifications n WHERE n.user_id=? AND n.id>? AND n.is_read=0 AND {$predicate} ORDER BY n.id ASC LIMIT {$limit}");
        $s->execute([$uid,max(0,$afterId)]);
        return vp3_cloud_alert_rows_r7($s->fetchAll());
    }catch(Throwable $e){
        error_log('VP3 Cognitive Presentation notification read unavailable: '.$e->getMessage());
        return [];
    }
}

function vp3_cognitive_presentation_digest_items_v510(array $rows,int $idleMinutes): array
{
    $groups=[];
    foreach($rows as $row){
        if(!is_array($row)||!vp3_cloud_alert_notice_r7($row))continue;
        $attention=function_exists('notification_requires_attention')&&notification_requires_attention($row);
        if($idleMinutes<VP3_COGNITIVE_DIGEST_NORMAL_IDLE_MINUTES_V510&&!$attention)continue;
        $sourceType=strtolower(trim((string)($row['source_type']??'')));$sourceId=max(0,(int)($row['source_id']??0));
        $type=strtolower(trim((string)($row['type']??'')));$title=vp3_cognitive_text_v500($row['title']??'Update',190);
        $key=$sourceType!==''&&$sourceId>0?$sourceType.':'.$sourceId:$type.':'.sha1(strtolower($title));
        if(!isset($groups[$key])){
            $groups[$key]=[
                'id'=>(int)($row['id']??0),'type'=>$type,'title'=>$title,
                'body'=>vp3_cognitive_text_v500($row['body']??'',420),
                'target_url'=>vp3_cognitive_presentation_internal_url_v510((string)($row['target_url']??'')),
                'created_at'=>(string)($row['created_at']??''),'attention'=>$attention,'count'=>1,
                'source_type'=>$sourceType,'source_id'=>$sourceId,
                'card_request'=>function_exists('vp3_cognitive_cards_notification_request_v520')
                    ? vp3_cognitive_cards_notification_request_v520($row)
                    : null,
            ];
        }else{
            $groups[$key]['count']++;
            $groups[$key]['attention']=$groups[$key]['attention']||$attention;
            if((int)($row['id']??0)>$groups[$key]['id']){
                $groups[$key]['id']=(int)$row['id'];$groups[$key]['title']=$title;
                $groups[$key]['body']=vp3_cognitive_text_v500($row['body']??'',420);
                $groups[$key]['target_url']=vp3_cognitive_presentation_internal_url_v510((string)($row['target_url']??''));
                $groups[$key]['created_at']=(string)($row['created_at']??'');
                if(function_exists('vp3_cognitive_cards_notification_request_v520')){
                    $groups[$key]['card_request']=vp3_cognitive_cards_notification_request_v520($row);
                }
            }
        }
    }
    $items=array_values($groups);
    usort($items,static function($a,$b){
        $x=((int)!empty($b['attention']))<=>((int)!empty($a['attention']));
        return $x!==0?$x:((int)($b['id']??0)<=>((int)($a['id']??0)));
    });
    return array_slice($items,0,8);
}

function vp3_cognitive_presentation_digest_summary_v510(array $items): string
{
    $total=0;$attention=0;
    foreach($items as $item){$count=max(1,(int)($item['count']??1));$total+=$count;if(!empty($item['attention']))$attention+=$count;}
    if($total<1)return '';
    if($attention>0&&$attention<$total)return 'While you were away, '.$attention.' item'.($attention===1?' needs':'s need').' your attention and '.($total-$attention).' other update'.(($total-$attention)===1?' came':'s came').' in.';
    if($attention>0)return 'While you were away, '.$attention.' item'.($attention===1?' needs':'s need').' your attention.';
    return 'While you were away, '.$total.' update'.($total===1?' came':'s came').' in.';
}

function vp3_cognitive_presentation_digest_public_v510(array $row): array
{
    $stored=vp3_cognitive_decode_array_v500($row['items_json']??'[]');
    $items=vp3_cloud_alert_rows_r7($stored);
    return [
        'id'=>(string)($row['public_id']??''),'idle_minutes'=>max(0,(int)($row['idle_minutes']??0)),
        'summary'=>count($items)===count($stored)?(string)($row['summary']??''):vp3_cognitive_presentation_digest_summary_v510($items),
        'items'=>$items,
        'status'=>(string)($row['status']??'presented'),'created_at'=>(string)($row['created_at']??''),
    ];
}

function vp3_cognitive_presentation_open_digest_v510(PDO $pdo,array $user,string $namespace): ?array
{
    $s=$pdo->prepare("SELECT * FROM cognitive_return_digests_v510 WHERE owner_user_id=? AND agent_namespace=? AND status='presented' ORDER BY id DESC LIMIT 1");
    $s->execute([(int)$user['id'],$namespace]);$row=$s->fetch();
    if(!is_array($row))return null;
    $digest=vp3_cognitive_presentation_digest_public_v510($row);
    if(!$digest['items'])return null;
    if(!array_filter($digest['items'],static fn($item):bool=>is_array($item)&&vp3_cognitive_presentation_gmail_private_v510($item)))return $digest;

    $currentNotice=table_exists('notifications')?$pdo->prepare('SELECT 1 FROM notifications WHERE id=? AND user_id=?
        AND type=? AND source_type=? AND source_id=?'):null;
    $items=array_values(array_filter($digest['items'],static function($item)use($pdo,$user,$currentNotice):bool{
        if(!is_array($item))return false;
        if(!vp3_cognitive_presentation_gmail_private_v510($item))return true;
        if(!$currentNotice)return false;
        $generation=notification_gmail_review_generation_v1($pdo,$user,notification_is_gmail_github_actions_v1($item));
        if($generation===null||(int)($item['source_id']??0)!==$generation)return false;
        $currentNotice->execute([(int)($item['id']??0),(int)$user['id'],$item['type']??'',$item['source_type']??'',$generation]);
        return $currentNotice->fetchColumn()!==false;
    }));
    if(!$items)return null;
    if(count($items)!==count($digest['items'])){
        $digest['items']=$items;
        $digest['summary']=vp3_cognitive_presentation_digest_summary_v510($items);
    }
    return $digest;
}

function vp3_cognitive_presentation_digest_v510(PDO $pdo,array $user,string $namespace,array $state): ?array
{
    if($open=vp3_cognitive_presentation_open_digest_v510($pdo,$user,$namespace))return $open;
    $idle=vp3_cognitive_presentation_idle_minutes_v510($state);
    if($idle<VP3_COGNITIVE_DIGEST_ATTENTION_IDLE_MINUTES_V510)return null;
    $rows=vp3_cognitive_presentation_notification_rows_v510($pdo,$user,(int)($state['baseline_notification_id']??0),100);
    $eligible=array_values(array_filter($rows,static function($row) use($idle): bool {
        if($idle>=VP3_COGNITIVE_DIGEST_NORMAL_IDLE_MINUTES_V510)return true;
        return function_exists('notification_requires_attention')&&notification_requires_attention((array)$row);
    }));
    $items=vp3_cognitive_presentation_digest_items_v510($eligible,$idle);$summary=vp3_cognitive_presentation_digest_summary_v510($items);
    if($summary==='')return null;
    if(function_exists('vp3_cognitive_proactive_now_digest_summary_v2340')){
        $summary=vp3_cognitive_proactive_now_digest_summary_v2340($pdo,$user,$namespace,$summary);
    }

    $ids=array_map(static fn($r)=>max(0,(int)($r['id']??0)),$eligible);
    if(!$ids)return null;
    $start=min($ids);$end=max($ids);$public=vp3_cognitive_uuid_v500();
    try{
        $pdo->prepare('INSERT INTO cognitive_return_digests_v510 (public_id,owner_user_id,agent_namespace,start_notification_id,end_notification_id,idle_minutes,summary,items_json) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$public,(int)$user['id'],$namespace,$start,$end,$idle,$summary,vp3_cognitive_json_v500($items)]);
    }catch(PDOException $e){if((string)$e->getCode()!=='23000')throw $e;}
    $pdo->prepare('UPDATE cognitive_presentation_state_v510 SET baseline_notification_id=GREATEST(baseline_notification_id,?),last_seen_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE owner_user_id=? AND agent_namespace=?')
        ->execute([$end,(int)$user['id'],$namespace]);
    return vp3_cognitive_presentation_open_digest_v510($pdo,$user,$namespace);
}

function vp3_cognitive_presentation_digest_ack_v510(PDO $pdo,array $user,string $namespace,string $publicId,string $status): void
{
    $dismiss=$status==='dismissed';
    $sql=$dismiss
        ?"UPDATE cognitive_return_digests_v510 SET status='dismissed',dismissed_at=UTC_TIMESTAMP() WHERE public_id=? AND owner_user_id=? AND agent_namespace=? AND status='presented'"
        :"UPDATE cognitive_return_digests_v510 SET status='acknowledged',acknowledged_at=UTC_TIMESTAMP() WHERE public_id=? AND owner_user_id=? AND agent_namespace=? AND status='presented'";
    $pdo->prepare($sql)->execute([$publicId,(int)$user['id'],$namespace]);
}

function vp3_cognitive_presentation_homeserver_presence_v220(PDO $pdo,array $user): ?array
{
    $uid=(int)($user['id']??0);
    if($uid<1||!table_exists('notifications'))return null;
    try{
        $s=$pdo->prepare("SELECT id,type,title,body,target_url,created_at,source_type
          FROM notifications
          WHERE user_id=? AND type IN ('homeserver_connection_update','homeserver_needs_attention')
            AND created_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY)
          ORDER BY id DESC LIMIT 1");
        $s->execute([$uid]);$row=$s->fetch();
        if(!is_array($row)||!vp3_cloud_alert_notice_r7($row))return null;
        return [
          'id'=>(int)$row['id'],
          'type'=>(string)$row['type'],
          'title'=>(string)$row['title'],
          'body'=>(string)$row['body'],
          'target_url'=>vp3_cognitive_presentation_internal_url_v510((string)($row['target_url']??'')),
          'created_at'=>(string)$row['created_at'],
          'priority'=>(string)$row['type']==='homeserver_needs_attention'?'critical':'status',
        ];
    }catch(Throwable $e){
        return null;
    }
}

function vp3_cognitive_presentation_voice_sensitive_v510(array $row): bool
{
    $text=strtolower(implode(' ',[
        (string)($row['type']??''),(string)($row['source_type']??''),
        (string)($row['title']??''),(string)($row['body']??'')
    ]));
    return (bool)preg_match('/(?:security|password|credential|token|billing|payment|financial|medical|health|private|secret)/',$text);
}

function vp3_cognitive_presentation_voice_allowed_type_v510(array $row): bool
{
    if(!vp3_cloud_alert_notice_r7($row))return false;
    if(vp3_cognitive_presentation_gmail_private_v510($row))return false;
    if(vp3_cognitive_presentation_voice_sensitive_v510($row))return false;
    if(strtolower(trim((string)($row['source_type']??'')))==='tracky_event'&&function_exists('tracky_v272_notification_voice_allowed')){
        return tracky_v272_notification_voice_allowed($row);
    }
    if(function_exists('notification_requires_attention')&&notification_requires_attention($row))return true;
    $type=strtolower(trim((string)($row['type']??'')));$source=strtolower(trim((string)($row['source_type']??'')));
    if($type==='homeserver_connection_update')return true;
    if($source==='profile_event'&&str_starts_with($type,'profile_'))return true;
    return (bool)preg_match('/(?:meeting|appointment|booking|calendar|profile|order|message|approval|workflow|failed|failure)/',$type);
}

function vp3_cognitive_presentation_gmail_private_v510(array $row): bool
{
    return (function_exists('notification_is_gmail_inbox_review_v1') && notification_is_gmail_inbox_review_v1($row))
        || (function_exists('notification_is_gmail_github_actions_v1') && notification_is_gmail_github_actions_v1($row));
}

function vp3_cognitive_presentation_voice_text_v510(array $user,array $row,int $count=1): string
{
    if(!vp3_cloud_alert_notice_r7($row))return '';
    $name=trim((string)($user['display_name']??''));$first=$name!==''?(preg_split('/\s+/',$name)[0]??''):'';
    $title=vp3_cognitive_text_v500($row['title']??'You have a new notification.',180);
    $body=vp3_cognitive_text_v500($row['body']??'',150);
    $message=($first!==''?$first.', ':'').$title.($body!==''?'. '.$body:'');
    if($count>1)$message.=' There are '.$count.' new items to review.';
    return mb_strimwidth($message,0,360,'…');
}

function vp3_cognitive_presentation_voice_candidate_v510(PDO $pdo,array $user,array $state,?array $digest=null): ?array
{
    try{
        if(function_exists('chat_settings_agent_voice_enabled_v237')){
            if(!chat_settings_agent_voice_enabled_v237($pdo,$user))return null;
        }elseif(function_exists('chat_settings_get_v237')){
            $settings=chat_settings_get_v237($pdo,(int)$user['id']);
            if(empty($settings['agent_voice_enabled']))return null;
        }else return null;
    }catch(Throwable $e){
        error_log('VP3 Cognitive Presentation voice settings unavailable: '.$e->getMessage());
        return null;
    }
    $rows=vp3_cognitive_presentation_notification_rows_v510($pdo,$user,max(0,(int)($state['last_voice_notification_id']??0)),50);
    if(!$rows)return null;
    $maxId=max(array_map(static fn($r)=>max(0,(int)($r['id']??0)),$rows));
    // Only this digest defers Profile/Radar speech to the canonical canvas handoff.
    $eligible=array_values(array_filter($rows,static fn(array $row):bool=>vp3_cognitive_presentation_voice_allowed_type_v510($row)&&!notification_is_profile_attention_v1341($row)));
    if(!$eligible)return ['skip_through_id'=>$maxId];
    usort($eligible,static function($a,$b){
        $aa=function_exists('notification_requires_attention')&&notification_requires_attention($a)?1:0;
        $bb=function_exists('notification_requires_attention')&&notification_requires_attention($b)?1:0;
        return $aa!==$bb?$bb<=>$aa:((int)($b['id']??0)<=>((int)($a['id']??0)));
    });

    if(function_exists('vp3_cognitive_attention_notification_row_signal_v2410')
        &&function_exists('vp3_cognitive_attention_arbitrate_v2410')){
        $namespace=(string)($state['agent_namespace']??'system');
        $signal=vp3_cognitive_attention_notification_row_signal_v2410($user,$eligible[0],count($eligible));
        $context=function_exists('vp3_cognitive_presentation_context_v500')
            ?vp3_cognitive_presentation_context_v500($pdo,$user,[
                'agent_voice_enabled'=>true,
                'voice_candidate_allowed'=>true,
                'idle_minutes'=>vp3_cognitive_presentation_idle_minutes_v510($state),
            ])
            :['agent_voice_enabled'=>true,'voice_candidate_allowed'=>true,'interruptible'=>true];
        $attention=vp3_cognitive_attention_arbitrate_v2410($pdo,$user,$namespace,$signal,$context);
        if(empty($attention['voice'])){
            return ['skip_through_id'=>$maxId,'attention_reason'=>(string)($attention['reason_code']??'attention_policy')];
        }
        // Gmail review rows do not enter this generic digest speech path.
        if($digest&&array_filter($digest['items']??[],static fn($item):bool=>is_array($item)&&vp3_cognitive_presentation_gmail_private_v510($item)))$digest=null;
        $message=$digest&&(int)($digest['idle_minutes']??0)>=VP3_COGNITIVE_DIGEST_ATTENTION_IDLE_MINUTES_V510
            ?vp3_cognitive_text_v500($digest['summary']??'',360)
            :vp3_cognitive_presentation_voice_text_v510($user,$eligible[0],count($eligible));
        return [
            'through_id'=>$maxId,'message'=>$message,'kind'=>$digest?'return_digest':'notification',
            'attention_score'=>(float)($attention['score']??$attention['attention_score']??0),
            'attention_band'=>(string)($attention['band']??$attention['attention_band']??''),
            'attention_reason'=>(string)($attention['reason_code']??''),
        ];
    }

    return ['through_id'=>$maxId,'message'=>vp3_cognitive_presentation_voice_text_v510($user,$eligible[0],count($eligible)),'kind'=>'notification'];
}

function vp3_cognitive_presentation_voice_delivered_v510(PDO $pdo,array $user,string $namespace,int $throughId): void
{
    vp3_cognitive_presentation_state_row_v510($pdo,$user,$namespace);
    $pdo->prepare('UPDATE cognitive_presentation_state_v510 SET last_voice_notification_id=GREATEST(last_voice_notification_id,?),updated_at=UTC_TIMESTAMP() WHERE owner_user_id=? AND agent_namespace=?')
        ->execute([max(0,$throughId),(int)$user['id'],$namespace]);
    if(function_exists('vp3_cognitive_attention_mark_latest_voice_v2410')){
        vp3_cognitive_attention_mark_latest_voice_v2410($pdo,$user,$namespace,true);
    }
}

function vp3_cognitive_presentation_voice_suppressed_v510(PDO $pdo,array $user,string $namespace,int $throughId): void
{
    // A user stop/cancel is an explicit consumption decision. Advance the
    // proactive voice cursor so the same report is not announced again.
    vp3_cognitive_presentation_voice_delivered_v510($pdo,$user,$namespace,$throughId);
    if(function_exists('vp3_cognitive_attention_mark_latest_voice_v2410')){
        vp3_cognitive_attention_mark_latest_voice_v2410($pdo,$user,$namespace,false);
    }
    vp3_cognitive_presentation_touch_v510($pdo,$user,$namespace);
}

function vp3_cognitive_presentation_brief_v510(PDO $pdo,array $user,int $agentId=0): array
{
    require_once __DIR__.'/agent-chat-intelligence-v171.php';
    $agent=$agentId>0&&function_exists('user_agent_get_v236')?user_agent_get_v236($pdo,(int)$user['id'],$agentId):null;
    $available=$agentId<1||($agent&&!empty($agent['is_active']));
    $name=$available ? vp3_cognitive_text_v500(vp3_owner_chat_name_v1($pdo,(int)$user['id'],$agent),120) : 'Unavailable agent';
    $model=vp3_agent_chat_intelligence_model_v171($pdo,$user,$agent,$name);
    $activity=is_array($model['activity']??null)?$model['activity']:[];
    $state=strtolower(trim((string)($activity['state']??'idle')))?:'idle';
    $working=in_array($state,['working','processing','executing','listening','speaking'],true);
    $queue=is_array($model['work_queue']??null)?$model['work_queue']:[];
    $lanes=is_array($queue['lanes']??null)?$queue['lanes']:[];
    $current=null;
    foreach(['active','approval','blocked','scheduled','failed_retry'] as $lane){
        if(is_array($lanes[$lane][0]??null)){$item=$lanes[$lane][0];$current=['lane'=>$lane,'title'=>vp3_cognitive_text_v500($item['title']??'Agent work',160),'detail'=>vp3_cognitive_text_v500($item['detail']??$item['status']??'',240)];break;}
    }
    $suggestion=is_array($model['suggestions'][0]??null)?$model['suggestions'][0]:null;
    if(function_exists('agent_cognitive_loop_v310_priority_items')){
        try{
            $priorities=agent_cognitive_loop_v310_priority_items($user,1);
            if(is_array($priorities[0]??null)){
                $priority=$priorities[0];
                $suggestion=[
                    'title'=>(string)($priority['title']??'Agent Brain priority'),
                    'reason'=>(string)($priority['reason']??''),
                    'prompt'=>(string)($priority['prompt']??''),
                ];
            }
        }catch(Throwable $e){}
    }
    $calendar=is_array($model['calendar'][0]??null)?$model['calendar'][0]:null;
    return [
        'agent_id'=>$agentId,'agent_name'=>$name,'active'=>$available,'working'=>$working,
        'status'=>$available?($working?'working':'active'):'inactive','status_label'=>$available?($working?'Working':'Active'):'Inactive',
        'activity_title'=>vp3_cognitive_text_v500($activity['task_title']??($working?'Agent working':'Ready'),180),
        'attention_count'=>max(0,(int)($model['attention_count']??0)),'current_work'=>$current,
        'top_suggestion'=>$suggestion?[
            'title'=>vp3_cognitive_text_v500($suggestion['title']??'Suggested next action',180),
            'reason'=>vp3_cognitive_text_v500($suggestion['reason']??'',380),
            'prompt'=>vp3_cognitive_text_v500($suggestion['prompt']??'',700),
        ]:null,
        'next_calendar'=>$calendar?['title'=>vp3_cognitive_text_v500($calendar['title']??'Upcoming calendar item',180),'start_at_utc'=>(string)($calendar['start_at_utc']??'')]:null,
        'counts'=>[
            'approvals'=>max(0,(int)($model['workflow_approvals']??0)),'blocked'=>max(0,(int)($model['workflow_blocked']??0)),
            'failed'=>max(0,(int)($model['workflow_failures']??0)),'unread'=>max(0,(int)($model['unread_notifications']??0)),
        ],
    ];
}

function vp3_cognitive_presentation_working_attention_v510(?array $top): ?array
{
    if($top===null||trim((string)($top['title']??''))==='')return null;
    $href=(string)($top['url']??'');
    return vp3_cognitive_presentation_firewall_validate_v2590([
        'type'=>'working_attention',
        'title'=>$top['title'],
        'summary'=>$top['reason']??'',
        'status'=>'current',
        'href'=>str_contains($href,'\\')?'':$href,
        'action_label'=>$top['source_label']??'',
    ])['presentation'];
}

/** Evaluate one proven situation without claiming delivery or writing history. */
function vp3_cognitive_presentation_greeting_preview_v510(array $row,?array $workingBrief,bool $working,DateTimeImmutable $now): array
{
    if($working)return ['decision'=>'quiet','reason'=>'agent_busy'];
    if($workingBrief===null||($workingBrief['coverage']['meeting_prep']??'')==='unavailable'){
        return ['decision'=>'quiet','reason'=>'source_unavailable'];
    }
    $last=vp3_catch_up_timestamp_v1($row['last_meaningful_at']??null,new DateTimeZone('UTC'));
    if($last===null||$now->getTimestamp()-$last<VP3_COGNITIVE_DIGEST_ATTENTION_IDLE_MINUTES_V510*60){
        return ['decision'=>'quiet','reason'=>'recent_interaction'];
    }
    $top=$workingBrief['items'][0]??null;
    $start=vp3_catch_up_timestamp_v1($top['starts_at']??null,new DateTimeZone('UTC'));
    $untilStart=$start===null?0:$start-$now->getTimestamp();
    if(!str_starts_with((string)($top['id']??''),'meeting-prep:')||($top['status']??'')!=='open'||$untilStart<=0||$untilStart>1800){
        return ['decision'=>'quiet','reason'=>'no_candidate'];
    }
    return ['decision'=>'would_mention','reason'=>'linked_meeting_followup'];
}

/** Present one source-backed suggestion in foreground Chat without creating a delivery event. */
function vp3_cognitive_presentation_live_context_v510(array $user,int $agentId,int $conversationId,array $row,?array $workingBrief,bool $working,DateTimeImmutable $now,array $initiative): array
{
    require_once __DIR__.'/agent-working-context-v1.php';
    $top=$workingBrief['items'][0]??null;
    $id=is_array($top)&&is_string($top['id']??null)?$top['id']:'';
    $attention=$id!==''?vp3_cognitive_presentation_working_attention_v510($top):null;
    $coverage=$workingBrief['coverage']??[];
    $checked=$top===null&&in_array('ready',$coverage,true)&&!array_intersect($coverage,['limited','unavailable']);
    $opening=false;
    if($attention!==null){
        $attention=['key'=>vp3_working_context_key_v1((int)$user['id'],$agentId,$conversationId,$top)]
            +array_intersect_key($attention,array_flip(['title','summary','href','action_label']));
        if(preg_match('/\A(task|reminder):[1-9][0-9]*\z/D',$id,$match)
            &&personal_capability_has_v242('agent_brain.access',$user))$attention['control_kind']=$match[1];
        $last=vp3_catch_up_timestamp_v1($row['last_meaningful_at']??null,new DateTimeZone('UTC'));
        $opening=!$working&&$last!==null&&$now->getTimestamp()-$last>=VP3_COGNITIVE_DIGEST_ATTENTION_IDLE_MINUTES_V510*60;
    }
    return ['state'=>$attention!==null?'current':($checked?'quiet':'unavailable'),
        'attention'=>$attention,'opening'=>$opening,'initiative'=>$initiative];
}

function vp3_cognitive_presentation_state_v510(PDO $pdo,array $user,string $namespace,int $agentId=0,bool $includeWorkingAttention=false,bool $includeGreetingPreview=false,?int $liveConversationId=null,bool $includeReturnDigest=true): array
{
    $row=vp3_cognitive_presentation_state_row_v510($pdo,$user,$namespace);
    $digest=$includeReturnDigest?vp3_cognitive_presentation_digest_v510($pdo,$user,$namespace,$row):null;
    $voice=vp3_cognitive_presentation_voice_candidate_v510($pdo,$user,$row,$digest);
    $homeServerPresence=vp3_cognitive_presentation_homeserver_presence_v220($pdo,$user);
    if(is_array($voice)&&isset($voice['skip_through_id'])){
        vp3_cognitive_presentation_voice_delivered_v510($pdo,$user,$namespace,(int)$voice['skip_through_id']);$voice=null;
    }
    // The client polls presentation state every 30 seconds, but idle/digest
    // semantics use last_meaningful_at. Keep last_seen_at as coarse presence
    // telemetry without creating a write/lock on every poll.
    $pdo->prepare("UPDATE cognitive_presentation_state_v510
      SET last_seen_at=UTC_TIMESTAMP(),updated_at=updated_at
      WHERE owner_user_id=? AND agent_namespace=?
        AND last_seen_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 5 MINUTE)")
      ->execute([(int)$user['id'],$namespace]);
    $attentionStatus=function_exists('vp3_cognitive_attention_status_v2410')
        ?vp3_cognitive_attention_status_v2410($pdo,$user,$namespace)
        :['ready'=>false];
    $brief=vp3_cognitive_presentation_brief_v510($pdo,$user,$agentId);
    $followthrough=function_exists('vp3_cognitive_followthrough_brief_v2450')
        ?vp3_cognitive_followthrough_brief_v2450($pdo,$user,$namespace,$row)
        :['build'=>'','focus'=>null,'items'=>[],'counts'=>[],'away'=>['count'=>0,'summary'=>'','items'=>[]]];
    $supervision=function_exists('vp3_cognitive_supervision_activity_projection_v2460')
        ?vp3_cognitive_supervision_activity_projection_v2460($pdo,$user,$namespace)
        :['build'=>'','focus'=>null,'issues'=>[],'counts'=>[]];
    $autonomy=function_exists('vp3_cognitive_autonomy_activity_projection_v2470')
        ?vp3_cognitive_autonomy_activity_projection_v2470($pdo,$user,$namespace)
        :['build'=>'','focus'=>null,'items'=>[],'counts'=>[]];
    $portfolio=function_exists('vp3_cognitive_portfolio_activity_projection_v2480')
        ?vp3_cognitive_portfolio_activity_projection_v2480($pdo,$user,$namespace)
        :['build'=>'','focus'=>null,'items'=>[],'counts'=>[],'capacity'=>[]];
    $forecast=function_exists('vp3_cognitive_forecast_activity_projection_v2490')
        ?vp3_cognitive_forecast_activity_projection_v2490($pdo,$user,$namespace)
        :['build'=>'','focus'=>null,'items'=>[],'counts'=>[],'conflicts'=>[]];
    $optimization=function_exists('vp3_cognitive_optimization_activity_projection_v2510')
        ?vp3_cognitive_optimization_activity_projection_v2510($pdo,$user,$namespace)
        :['build'=>'','recommended_strategy'=>'','focus'=>null,'items'=>[],'scenarios'=>[],'counts'=>[]];
    $resourceBudget=function_exists('vp3_cognitive_resource_activity_projection_v2520')
        ?vp3_cognitive_resource_activity_projection_v2520($pdo,$user,$namespace)
        :['build'=>'','focus'=>null,'reservations'=>[],'executors'=>[],'counts'=>[]];
    $replanning=function_exists('vp3_cognitive_replanning_activity_projection_v2530')
        ?vp3_cognitive_replanning_activity_projection_v2530($pdo,$user,$namespace)
        :['build'=>'','health'=>'unavailable','replan_needed'=>false,'focus'=>null,'issues'=>[],'changes'=>[],'counts'=>[]];
    $commitmentProtection=function_exists('vp3_cognitive_commitment_activity_projection_v2540')
        ?vp3_cognitive_commitment_activity_projection_v2540($pdo,$user,$namespace)
        :['build'=>'','focus'=>null,'commitments'=>[],'counts'=>[]];
    $economics=function_exists('vp3_cognitive_economics_activity_projection_v2550')
        ?vp3_cognitive_economics_activity_projection_v2550($pdo,$user,$namespace)
        :['build'=>'','focus'=>null,'goals'=>[],'usage'=>[],'quota'=>[],'counts'=>[]];
    $budgetGovernance=function_exists('vp3_cognitive_budget_activity_projection_v2560')
        ?vp3_cognitive_budget_activity_projection_v2560($pdo,$user,$namespace)
        :['build'=>'','configured'=>false,'focus'=>null,'policies'=>[],'held_goals'=>[],'counts'=>[],'manage_url'=>''];
    $valueRoi=function_exists('vp3_cognitive_value_activity_projection_v2570')
        ?vp3_cognitive_value_activity_projection_v2570($pdo,$user,$namespace)
        :['build'=>'','configured'=>false,'focus'=>null,'goals'=>[],'profiles'=>[],'counts'=>[],'calibration'=>[],'manage_url'=>''];
    $decisionCalibration=function_exists('vp3_cognitive_decision_activity_projection_v2580')
        ?vp3_cognitive_decision_activity_projection_v2580($pdo,$user,$namespace,[
            'portfolio'=>$portfolio,'forecast'=>$forecast,'resource_budget'=>$resourceBudget,
            'replanning'=>$replanning,'value_roi'=>$valueRoi,
        ])
        :['build'=>'','ready'=>false,'calibration'=>[],'accuracy'=>[],'recent'=>[],'manage_url'=>''];
    $currentState=function_exists('vp3_cognitive_current_state_projection_v2590')
        ?vp3_cognitive_current_state_projection_v2590($pdo,$user,$namespace)
        :['build'=>'','ready'=>false,'session'=>[],'activity'=>[],'domains'=>[],'recent'=>[],'attention_candidate'=>null,'counts'=>[]];
    $currentStatePresentation=function_exists('vp3_cognitive_presentation_from_current_state_v2590')
        ?vp3_cognitive_presentation_from_current_state_v2590($currentState)
        :[];
    $brief['followthrough']=$followthrough['focus']??null;
    $brief['followthrough_counts']=$followthrough['counts']??[];
    $brief['away_followthrough']=$followthrough['away']??['count'=>0,'summary'=>'','items'=>[]];
    $brief['supervision_focus']=$supervision['focus']??null;
    $brief['supervision_counts']=$supervision['counts']??[];
    $brief['autonomy_focus']=$autonomy['focus']??null;
    $brief['autonomy_counts']=$autonomy['counts']??[];
    $brief['portfolio_focus']=$portfolio['focus']??null;
    $brief['portfolio_counts']=$portfolio['counts']??[];
    $brief['portfolio_capacity']=$portfolio['capacity']??[];
    $brief['forecast_focus']=$forecast['focus']??null;
    $brief['forecast_counts']=$forecast['counts']??[];
    $brief['forecast_conflicts']=$forecast['conflicts']??[];
    $brief['optimization_focus']=$optimization['focus']??null;
    $brief['optimization_strategy']=$optimization['recommended_strategy']??'';
    $brief['optimization_counts']=$optimization['counts']??[];
    $brief['optimization_scenarios']=$optimization['scenarios']??[];
    $brief['resource_budget_focus']=$resourceBudget['focus']??null;
    $brief['resource_budget_counts']=$resourceBudget['counts']??[];
    $brief['resource_budget_executors']=$resourceBudget['executors']??[];
    $brief['replanning_health']=$replanning['health']??'unavailable';
    $brief['replanning_needed']=!empty($replanning['replan_needed']);
    $brief['replanning_focus']=$replanning['focus']??null;
    $brief['replanning_counts']=$replanning['counts']??[];
    $brief['replanning_changes']=$replanning['changes']??[];
    $brief['commitment_focus']=$commitmentProtection['focus']??null;
    $brief['commitment_counts']=$commitmentProtection['counts']??[];
    $brief['commitments']=$commitmentProtection['commitments']??[];
    $brief['economics_focus']=$economics['focus']??null;
    $brief['economics_counts']=$economics['counts']??[];
    $brief['economics_usage']=$economics['usage']??[];
    $brief['economics_quota']=$economics['quota']??[];
    $brief['budget_focus']=$budgetGovernance['focus']??null;
    $brief['budget_counts']=$budgetGovernance['counts']??[];
    $brief['budget_policies']=$budgetGovernance['policies']??[];
    $brief['budget_manage_url']=$budgetGovernance['manage_url']??'';
    $brief['value_focus']=$valueRoi['focus']??null;
    $brief['value_counts']=$valueRoi['counts']??[];
    $brief['value_calibration']=$valueRoi['calibration']??[];
    $brief['value_manage_url']=$valueRoi['manage_url']??'';
    $brief['decision_calibration']=$decisionCalibration['calibration']??[];
    $brief['decision_accuracy']=$decisionCalibration['accuracy']??[];
    $brief['decision_manage_url']=$decisionCalibration['manage_url']??'';
    $brief['current_state_presentation']=$currentStatePresentation;
    if($includeWorkingAttention&&!empty($brief['active'])){
        require_once __DIR__.'/agent-catch-up-v1.php';
        try{$workingBrief=vp3_agent_catch_up_v1($pdo,$user,'office',$agentId);}
        catch(Throwable $e){$workingBrief=null;}
        $brief['working_attention']=vp3_cognitive_presentation_working_attention_v510($workingBrief['items'][0]??null);
        if($includeGreetingPreview){
            $brief['greeting_preview']=vp3_cognitive_presentation_greeting_preview_v510(
                $row,$workingBrief,!empty($brief['working']),new DateTimeImmutable('now',new DateTimeZone('UTC'))
            );
        }
    }
    $state=[
        'build'=>VP3_COGNITIVE_PRESENTATION_V510,'agent_namespace'=>$namespace,
        'idle_minutes'=>vp3_cognitive_presentation_idle_minutes_v510($row),
        'brief'=>$brief,
        'followthrough'=>$followthrough,
        'supervision'=>$supervision,
        'autonomy'=>$autonomy,
        'portfolio'=>$portfolio,
        'forecast'=>$forecast,
        'optimization'=>$optimization,
        'resource_budget'=>$resourceBudget,
        'replanning'=>$replanning,
        'commitment_protection'=>$commitmentProtection,
        'economics'=>$economics,
        'budget_governance'=>$budgetGovernance,
        'value_roi'=>$valueRoi,
        'decision_calibration'=>$decisionCalibration,
        'current_state'=>$currentState,
        'current_state_presentation'=>$currentStatePresentation,
        'digest'=>$digest,'voice_candidate'=>$voice,'homeserver_presence'=>$homeServerPresence,'attention'=>$attentionStatus,
        'poll_seconds'=>VP3_COGNITIVE_PRESENTATION_POLL_SECONDS_V510,
    ];
    if($liveConversationId!==null){
        require_once __DIR__.'/agent-initiative-v1.php';
        $liveBrief=null;
        if(!empty($brief['active'])){
            try{$liveBrief=vp3_agent_catch_up_v1($pdo,$user,'all',$agentId);}
            catch(Throwable $e){}
        }
        try{$initiative=vp3_initiative_foreground_status_v1($pdo,$user,$agentId,$liveConversationId);}
        catch(Throwable $e){$initiative=['state'=>'unavailable'];}
        $state['live_context']=vp3_cognitive_presentation_live_context_v510(
            $user,$agentId,$liveConversationId,$row,$liveBrief,!empty($brief['working']),new DateTimeImmutable('now',new DateTimeZone('UTC')),$initiative
        );
    }
    return $state;
}
