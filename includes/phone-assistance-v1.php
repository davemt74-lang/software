<?php
declare(strict_types=1);

require_once __DIR__.'/main-feed-v1.php';
require_once __DIR__.'/private-owner-chat-v1.php';

// One bounded record per pairing. All writers hold the existing phone account lock.
// Samples contain codes only. No Chat content, media, endpoints or coordinates.
function vp3_phone_assist_install_v1(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_assistance_v1 (
        owner_user_id INT UNSIGNED NOT NULL, device_id CHAR(32) NOT NULL, credential_hash CHAR(64) NOT NULL,
        sample_epoch BIGINT NOT NULL DEFAULT 0, sample_json TEXT NOT NULL, ledger_json TEXT NOT NULL,
        challenge CHAR(32) NULL, requested_epoch BIGINT NOT NULL DEFAULT 0, verified_epoch BIGINT NOT NULL DEFAULT 0,
        next_scan BIGINT NOT NULL DEFAULT 0, PRIMARY KEY(owner_user_id,device_id),
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
}

function vp3_phone_assist_ready_v1(PDO $pdo):bool
{
    return schema_metadata_table_exists($pdo,'vp3_phone_assistance_v1');
}

function vp3_phone_assist_forget_v1(PDO $pdo,array $d):void
{
    if(vp3_phone_assist_ready_v1($pdo))
        vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_assistance_v1 WHERE owner_user_id=? AND device_id=?',[$d['owner_user_id'],$d['id']]);
}

function vp3_phone_assist_row_v1(PDO $pdo,array $d):array
{
    if(!vp3_phone_transaction_active_v1($pdo))throw new LogicException('Check phones under the owner lock.');
    $args=[$d['owner_user_id'],$d['id']];
    $row=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_assistance_v1 WHERE owner_user_id=? AND device_id=?'.vp3_phone_lock_v1($pdo),$args)->fetch(PDO::FETCH_ASSOC);
    if($row&&hash_equals($d['token_hash'],$row['credential_hash']))return $row;
    if($row)vp3_phone_assist_forget_v1($pdo,$d);
    vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_assistance_v1(owner_user_id,device_id,credential_hash,sample_json,ledger_json)
        VALUES(?,?,?,'{}','[]')",[...$args,$d['token_hash']]);
    return ['sample_epoch'=>0,'sample_json'=>'{}','ledger_json'=>'[]','challenge'=>null,'requested_epoch'=>0,'verified_epoch'=>0,'next_scan'=>0];
}

/** A phone can only describe its own installation on an authenticated status poll. */
function vp3_phone_assist_sample_v1(PDO $pdo,array $d,array $input,int $now):array
{
    if($d['device_status']!=='approved'||!vp3_phone_assist_ready_v1($pdo))return [];
    $row=vp3_phone_assist_row_v1($pdo,$d);
    $waiting=$row['challenge']!==null&&(int)$row['requested_epoch']>$now-90&&(int)$row['verified_epoch']===0;
    $sample=$input['health']??null;
    if(is_array($sample)&&($input['device_id']??null)===$d['id']){
        $clean=[];
        foreach(['chat','inbox','requests','camera','notifications'] as $name){
            $allowed=match($name){
                'camera'=>['ok','unsupported','weak','interrupted','frozen','unavailable'],
                'notifications'=>['ok','install','unsupported','permission','mismatch','unavailable'],
                default=>['ok','access','upgrade','feed','server','limited','timeout','network']
            };
            if(in_array($sample[$name]??null,$allowed,true))$clean[$name]=$sample[$name];
        }
        $verified=$waiting&&$clean&&($input['health_check']??null)===$row['challenge'];
        $json=json_encode($clean,JSON_THROW_ON_ERROR);
        $changed=$row['sample_json']!==$json;
        if($verified||$changed||(int)$row['sample_epoch']<=$now-30){
            vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_assistance_v1 SET sample_epoch=?,sample_json=?,verified_epoch=?,next_scan=?
                WHERE owner_user_id=? AND device_id=?',[$now,$json,$verified?$now:$row['verified_epoch'],
                $changed||$verified?0:$row['next_scan'],$d['owner_user_id'],$d['id']]);
        }
        if($verified)$waiting=false;
    }
    return $waiting?['health_check'=>$row['challenge']]:[];
}

function vp3_phone_assist_age_v1(int $seconds):string
{
    [$n,$unit]=match(true){
        $seconds>=86400=>[intdiv($seconds,86400),'day'],
        $seconds>=3600=>[intdiv($seconds,3600),'hour'],
        $seconds>=60=>[intdiv($seconds,60),'minute'],
        default=>[max(0,$seconds),'second']
    };
    return $n.' '.$unit.($n===1?'':'s').' ago';
}

function vp3_phone_assist_issue_v1(string $feature,string $code):string
{
    $label=ucfirst($feature);
    return match($code){
        'worker'=>"The notification worker missed its check-in. Check the once-per-minute phone-push-worker-v1.php job in Admin → Phone.",
        'transport'=>'The worker cannot send. Check PHP and the required extensions in Admin → Phone.',
        'credentials'=>'The server notification key is unavailable. Check Admin → Phone.',
        'subscription'=>'The saved subscription is no longer usable. Reopen the installed VP3 Phone app and check Notifications.',
        'display'=>'The phone could not display the alert. Check notification permission on the phone, then send a test.',
        'rejected'=>'The push service rejected the alert. Check notification history and server credentials.',
        'failed'=>'Delivery failed. Review notification history, then send a test.',
        'uncertain'=>'The sender could not confirm the outcome. Check the phone before sending another alert.',
        'expired'=>'The delivery window expired without a display report. Send a new test.',
        'permission'=>'Notification permission is needed. Open Notifications on the phone and review device settings.',
        'install'=>'Open VP3 Phone from the Home Screen to receive notifications.',
        'mismatch'=>'The installed app and saved subscription differ. Reopen Notifications on this phone.',
        'weak'=>'The live camera connection is weak. Move closer to Wi-Fi.',
        'interrupted'=>'A camera preview was interrupted. Reopen that preview.',
        'frozen'=>'The camera appears frozen. Check the local preview before restarting sharing.',
        'unsupported'=>"$label is unsupported in this browser. Open the installed phone app.",
        'unavailable'=>"$label is unavailable on the phone. Reopen the app and check its settings.",
        'access'=>"$label access could not be confirmed. Review the pairing and section permissions.",
        'upgrade'=>"$label needs Database Upgrade.",
        'feed'=>"$label needs a private Main Feed. Open private Chat to set it up.",
        'server'=>"$label received an unexpected server response. Retry and check the Cloud deployment.",
        'limited'=>"$label is temporarily rate limited. Wait before checking again.",
        'timeout'=>"$label timed out. Check the phone’s network and retry.",
        'network'=>"$label could not load. Check the connection and retry.",
        default=>"$label needs another check."
    };
}

/** Keep provider acceptance, phone display and a user opening an alert distinct. */
function vp3_phone_assist_receipt_v1(array $e,int $now):string
{
    if((int)$e['opened_epoch']>0)return 'opened';
    if((int)$e['client_observed_epoch']>0)return 'shown';
    if($e['state']==='cancelled')return 'cancelled';
    if(in_array($e['preview_result']??'',['display_failed','preview_failed'],true))return 'display';
    if($e['state']==='failed')return match($e['last_code']){
        'provider_rejected','provider_auth_failed'=>'rejected',
        'subscription_gone','subscription_expired'=>'subscription',default=>'failed'
    };
    if($e['state']==='uncertain')return 'uncertain';
    if($e['state']==='expired'||(int)$e['expires_epoch']<=$now)return 'expired';
    return (int)$e['provider_accepted_epoch']>0?'accepted':($e['state']==='retry'?'retry':'queued');
}

/** No diagnosis is allowed to enqueue a push or mutate a permission. */
function vp3_phone_assist_signals_v1(PDO $pdo,array $d,array $row,int $now,?string $event=null):array
{
    $fresh=(int)$row['sample_epoch']>$now-90;
    $sample=$fresh?json_decode($row['sample_json'],true,8,JSON_THROW_ON_ERROR):[];
    $seen=(int)$d['last_seen_at'];
    $pair=$seen>$now-VP3_PHONE_FRESH_SECONDS_V1?'Connected.':'Paired. '.($seen?'Last phone check-in was '.vp3_phone_assist_age_v1($now-$seen).'.':'Waiting for a phone check-in.').' Open VP3 Phone to check again.';
    $issues=[];$good=[];$detail=[];
    foreach(['chat','inbox','requests','camera'] as $feature){
        $code=$sample[$feature]??null;
        if(!$code)$detail[$feature]=ucfirst($feature).' has no recent check. Open VP3 Phone and use Connection health → Check now.';
        elseif($code==='ok'){
            $good[]=$feature;
            $detail[$feature]=$feature==='camera'?'Camera service responded. A live picture still needs a preview.':ucfirst($feature).' responded.';
        }else{
            $issues[$feature]=$code;
            $detail[$feature]=vp3_phone_assist_issue_v1($feature,$code);
        }
    }
    $status=vp3_phone_push_delivery_status_v1($pdo,$now);
    $push=vp3_phone_push_view_v1($pdo,$d,$now,false,null,false);
    $enabled=!empty($push['default_enabled']);
    $subscribed=($push['state']??'')==='registered';
    $worker=$status['worker'];
    $last=(int)$worker['last_observed_epoch'];
    $test=null;$latest=null;
    if($enabled&&$subscribed&&$status['enabled']){
        $args=[$d['owner_user_id'],$d['id'],$d['token_hash'],$push['revision'],$status['revision']];
        $base='SELECT * FROM vp3_phone_push_outbox_v1 WHERE owner_user_id=? AND device_id=? AND credential_hash=?
            AND subscription_revision=? AND config_revision=?';
        $latest=vp3_phone_sql_v1($pdo,$base." AND created_epoch>=? AND state<>'cancelled' ORDER BY created_epoch DESC,event_ref DESC LIMIT 1",
            [...$args,$now-30*86400])->fetch(PDO::FETCH_ASSOC);
        if($event!==null){
            $exact=vp3_phone_sql_v1($pdo,$base." AND source_type='test' AND event_ref=?",[...$args,$event])->fetch(PDO::FETCH_ASSOC);
            if($exact)$test=vp3_phone_assist_receipt_v1($exact,$now);
        }
    }
    $stage=$latest?vp3_phone_assist_receipt_v1($latest,$now):null;
    $setup=match(true){
        !$push||!empty($push['upgrade_required'])||$status['state']==='upgrade_required'=>'Run Database Upgrade for phone notifications.',
        !$enabled=>'Notifications are Off on the phone. Use Notifications there to enable alerts.',
        $status['state']==='credential_unavailable'=>vp3_phone_assist_issue_v1('notifications',$issues['setup']='credentials'),
        !$subscribed&&($push['state']==='unavailable'||$push['revision']>0)=>vp3_phone_assist_issue_v1('notifications',$issues['setup']='subscription'),
        !$subscribed&&!$push['enrollment_enabled']=>'Server enrollment is Off. Check Admin → Phone.',
        !$subscribed=>'No active subscription. Open Notifications in the installed phone app.',
        !$status['enabled']=>'Server delivery is Off. Check Admin → Phone.',
        default=>'Notifications are On. Subscription saved.'
    };
    $parts=[$setup];
    $local=$sample['notifications']??null;
    if($enabled&&$local&&$local!=='ok'){
        $parts[]=vp3_phone_assist_issue_v1('notifications',$local);
        if(!in_array($local,['install','unsupported'],true)&&$subscribed)$issues['notifications']=$local;
    }elseif($local==='ok'&&$enabled&&$subscribed)$good[]='notifications';
    if($enabled&&$subscribed&&$status['enabled']){
        $good[]='setup';
        if($status['state']==='worker_unavailable'){
            $issues['worker']='worker';
            $parts[]=$last?'The worker last checked in '.vp3_phone_assist_age_v1($now-$last).'.':'The worker has never checked in.';
            $parts[]=vp3_phone_assist_issue_v1('worker','worker');
        }elseif($status['state']==='transport_unavailable'){
            $issues['worker']='transport';
            $parts[]=vp3_phone_assist_issue_v1('worker','transport');
        }elseif($status['ready']){
            $good[]='worker';
            $parts[]='Worker checked in '.vp3_phone_assist_age_v1($now-$last).'.';
        }
        if(in_array($stage,['shown','opened'],true)){
            $good[]='delivery';
            $parts[]='The phone reported the latest alert '.($stage==='opened'?'opened.':'displayed.');
        }elseif(in_array($stage,['failed','rejected','subscription','display','expired','uncertain'],true)){
            $issues['delivery']=$stage;
            $parts[]=vp3_phone_assist_issue_v1('delivery',$stage);
        }else{
            $parts[]=match($stage){
                'accepted'=>'The push service accepted the latest alert. Phone display is unconfirmed.',
                'queued'=>'The latest alert is queued. Delivery is unconfirmed.',
                'retry'=>'The sender is waiting to retry. Delivery is unconfirmed.',
                default=>'Delivery is unconfirmed. Send a test to check display.'
            };
        }
    }
    $detail['notifications']=implode(' ',$parts);
    return ['connection'=>$pair,'detail'=>$detail,'issues'=>$issues,'good'=>$good,'test'=>$test,'worker_seen'=>$last,
        'request_delivery'=>($latest['source_type']??null)==='agent_request'&&vp3_followup_ready_v1($pdo),
        'can_test'=>$enabled&&$subscribed&&$status['ready'],'subscription_revision'=>(int)($push['revision']??0),
        'config_revision'=>(int)$status['revision'],'notifications_enabled'=>$enabled];
}

/** Missing data is never evidence of recovery. Store one transition per cause,
 * including whether Main Feed has already received it, under the account lock. */
function vp3_phone_assist_check_v1(PDO $pdo,array $d,int $now,string $mode='read',?string $event=null):array
{
    if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now)throw new RuntimeException('Choose an approved phone.',403);
    if(!vp3_phone_assist_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade for phone troubleshooting.',503);
    $row=vp3_phone_assist_row_v1($pdo,$d);
    $s=vp3_phone_assist_signals_v1($pdo,$d,$row,$now,$event);
    $ledger=json_decode($row['ledger_json'],true,8,JSON_THROW_ON_ERROR);
    $active=[];$alerts=[];$recoveries=[];
    $notify=$mode==='feed';
    // Keep the actual three-minute health status and incident history. A late
    // heartbeat alone should not create a post and a recovery every cron cycle.
    $lastWarning=0;
    foreach($ledger as &$item){
        $f=$item['feature'];
        if($f==='worker'&&$item['code']==='worker'&&$item['reported']){
            $lastWarning=max($lastWarning,(int)($item['reported_epoch']??$item['opened']));
        }
        if($item['ended'])continue;
        if(in_array($f,$s['good'],true)){
            $item['ended']=$now;
            $item['state']='verified';
        }elseif(isset($s['issues'][$f])&&$s['issues'][$f]!==$item['code']){
            $item['ended']=$now;
            $item['state']='changed';
        }else $active[$f]=true;
    }
    unset($item);
    foreach($s['issues'] as $feature=>$code){
        if(!isset($active[$feature])){
            array_unshift($ledger,['feature'=>$feature,'code'=>$code,'opened'=>$now,'ended'=>0,'state'=>'open',
                'reported'=>false,'resolved_notice'=>false]);
        }
    }
    $history=[];$keep=[];
    foreach($ledger as $item){
        $f=$item['feature'];
        if($item['ended']&&($item['ended']<=$now-30*86400||count($keep)>=24))continue;
        $why=vp3_phone_assist_issue_v1($f,$item['code']);
        $present=isset($s['issues'][$f])&&!$item['ended'];
        // Alert after ten minutes without a check-in and at most once an hour
        // for repeated gaps on this pairing. Never delay failed deliveries,
        // broken transport, or a first warning for a worker that has never run.
        $waitForWorker=$f==='worker'&&$item['code']==='worker'&&(
            ($s['worker_seen']>0&&$s['worker_seen']<=$now&&$s['worker_seen']>$now-600)
            ||($lastWarning>0&&$lastWarning>$now-3600));
        if($notify&&$present&&!$item['reported']&&!$waitForWorker&&!($f==='delivery'&&$s['request_delivery'])){
            $alerts[]=$why;
            $item['reported']=true;
            $item['reported_epoch']=$now;
        }
        if($notify&&$item['state']==='verified'&&$item['reported']&&!$item['resolved_notice']){
            $item['resolved_notice']=true;
            if(in_array($f,$s['good'],true)&&$item['ended']>$now-86400){
                $recoveries[]=match($f){
                    'worker'=>'The notification worker checked in and its transport is ready.',
                    'delivery'=>'The phone reported displaying an alert.',
                    'setup'=>'The notification subscription is active again.',
                    default=>ucfirst($f).' passed a fresh check.'
                };
            }
        }
        $history[]=['feature'=>$f,'issue'=>$why,'opened'=>$item['opened'],'ended'=>$item['ended'],
            'state'=>!$item['ended']&&!$present?'unverified':$item['state']];
        $keep[]=$item;
    }
    if($mode==='recheck'&&((int)$row['requested_epoch']<=$now-15||!$row['challenge'])){
        $row['challenge']=bin2hex(random_bytes(16));
        $row['requested_epoch']=$now;
        $row['verified_epoch']=0;
    }
    $json=json_encode($keep,JSON_THROW_ON_ERROR);
    if($notify||$json!==$row['ledger_json']||$mode==='recheck'){
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_assistance_v1 SET ledger_json=?,next_scan=?,challenge=?,requested_epoch=?,verified_epoch=?
            WHERE owner_user_id=? AND device_id=?',[$json,$notify?$now+45:0,$row['challenge'],$row['requested_epoch'],$row['verified_epoch'],$d['owner_user_id'],$d['id']]);
    }
    $name=vp3_phone_chat_label_v1(['name'=>$d['device_name']]);
    $features=array_intersect_key($s['detail'],array_flip(['chat','inbox','requests','camera']));
    $problems=array_intersect_key($features,$s['issues']);
    $summary=$name.' · '.$s['connection'].' '.implode(' ',[...array_values($problems),$s['detail']['notifications']]);
    $notice=implode(' ',array_unique([...$alerts,...$recoveries]));
    if(isset($s['issues']['worker'])&&in_array(vp3_phone_assist_issue_v1('worker',$s['issues']['worker']),$alerts,true)){
        $notice=implode(' ',[$s['detail']['notifications'],...array_intersect($alerts,$problems),...$recoveries]);
    }
    return ['device_id'=>$d['id'],'name'=>$name,'summary'=>$summary,'connection'=>$s['connection'],'features'=>$s['detail'],
        'history'=>array_slice($history,0,24),'notice'=>$notice?$name.' · '.trim($notice):'',
        'check_id'=>$row['challenge'],'checked'=>(int)$row['verified_epoch'],'sample_epoch'=>(int)$row['sample_epoch'],
        'can_test'=>$s['can_test'],'subscription_revision'=>$s['subscription_revision'],'config_revision'=>$s['config_revision'],
        'needs_push_help'=>isset($s['issues']['worker'])||isset($s['issues']['notifications'])||isset($s['issues']['delivery'])||isset($s['issues']['setup']),
        'test'=>$s['test'],'notifications_enabled'=>$s['notifications_enabled']];
}

function vp3_phone_assist_owner_v1(PDO $pdo,int $owner,array $input):array
{
    if(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)throw new RuntimeException('Open your private Phone workspace.',403);
    $id=$input['device_id']??null;$event=$input['event_ref']??null;
    if(array_diff(array_keys($input),['request_id','device_id','event_ref','test_request_id','recheck','message_id','agent_id','conversation_id'])
        ||!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)
        ||$event!==null&&(!is_string($event)||!preg_match('/^[a-f0-9]{32}$/D',$event)))throw new RuntimeException('Choose a connected phone.',422);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$id,$input,$event):array{
        vp3_phone_account_v1($pdo,$owner,true);
        $d=vp3_phone_row_v1($pdo,$owner,$id);
        if(isset($input['message_id'])){
            $cid=(int)($input['conversation_id']??0);$aid=(int)($input['agent_id']??-1);
            vp3_private_owner_chat_scope_v1($pdo,['id'=>$owner],$aid,$cid,true,true);
            $turn=vp3_phone_sql_v1($pdo,"SELECT 1 FROM vp3_phone_chat_turns_v1 WHERE owner_user_id=? AND agent_id=? AND conversation_id=?
                AND assistant_message_id=? AND map_device_id=? AND map_link IN ('health','healthpush')",
                [$owner,$aid,$cid,(int)$input['message_id'],$id])->fetchColumn();
            if(!$turn)throw new RuntimeException('Open the original phone check.',403);
        }
        if(isset($input['test_request_id'])){
            $key=$input['test_request_id'];
            if($event!==null||!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key)||!empty($input['recheck']))
                throw new RuntimeException('Choose the original test.',422);
            $ref=vp3_phone_sql_v1($pdo,"SELECT event_ref FROM vp3_phone_push_outbox_v1 WHERE owner_user_id=? AND device_id=?
                AND credential_hash=? AND source_type='test' AND source_id=? AND created_epoch>=? ORDER BY created_epoch DESC LIMIT 1",
                [$owner,$id,$d['token_hash'],$key,time()-600])->fetchColumn();
            $result=vp3_phone_assist_check_v1($pdo,$d,time(),'read',$ref?:null);
            return $result+['test_ref'=>$result['test']!==null?$ref:null];
        }
        return vp3_phone_assist_check_v1($pdo,$d,time(),($input['recheck']??false)===true?'recheck':'read',$event);
    });
}

function vp3_phone_assist_plan_v1(string $text):?array
{
    $text=str_replace('’',"'",$text);
    $topic='all';$target='';
    $phone='(?:.{1,60}?\b)?(?:phone|device|iphone)';
    $feature='(?:push |phone |pwa )?(?:notifications?|alerts?)|(?:notification |push )?worker|(?:phone )?(?:camera|video|chat|inbox|requests?)';
    $symptom='(?: (?:not )?(?:working|coming through|loading|arriving|showing up|frozen|stuck|failing|broken|delayed|late|offline))?';
    $intent='(?:why (?:am i not|aren\x27t i) (?:getting|receiving|seeing)|(?:why )?i(?: am|\x27m) not (?:getting|receiving|seeing)|'
        .'(?:why (?:can\x27t|don\x27t) i|i (?:can\x27t|cannot|don\x27t)) (?:get|see|receive)|check|diagnose|troubleshoot|why (?:is|are|isn\x27t|aren\x27t)|what(?: is|\x27s) wrong with|fix)';
    if(preg_match('/^(?:check|show|diagnose|troubleshoot|recheck)(?: me)? (?:my |the )?(?:phone (?:health|connection)|connection health)(?: (?:on|for|of) (.+))?$/iu',$text,$m)){
        $target=$m[1]??'';
    }elseif(preg_match('/^(?:troubleshoot|diagnose|check(?: the connection (?:to|on))?|what(?: is|\x27s) wrong with|why is|why isn\x27t) ('.$phone.')(?: (?:not )?(?:working|connecting|connected|offline|disconnecting|reconnecting|online))?$/iu',$text,$m)
        ||preg_match('/^why (?:won\x27t|can\x27t|doesn\x27t) ('.$phone.') (?:connect|reconnect|work)$/iu',$text,$m)
        ||preg_match('/^('.$phone.') (?:is |isn\x27t |keeps )(?:not )?(?:working|connecting|offline|disconnecting|reconnecting)$/iu',$text,$m)){
        $target=$m[1];
    }elseif(preg_match('/^(?:show|check|review|list)(?: me)? (?:my |the )?(?:phone |connection )?(?:incident history|connection incidents|phone incidents)(?: (?:for|on) (.+))?$/iu',$text,$m)){
        $topic='history';$target=$m[1]??'';
    }elseif(preg_match('/^(?:why (?:is|isn\x27t) (.+?) (?:not )?|('.$phone.') (?:is not|isn\x27t) )(?:getting|receiving|seeing) (?:push |phone |pwa )?(?:notifications?|alerts?)$/iu',$text,$m)){
        $target=$m[1]?:$m[2];$topic='notifications';
    }elseif(preg_match('/^'.$intent.' (?:my |the )?('.$feature.')'.$symptom.'(?: (?:on|for|from|to) (.+?))?'.$symptom.'$/iu',$text,$m)){
        $target=$m[2]??'';
        if($target===''&&!preg_match('/\b(?:phone|notifications?|alerts?|worker|push|pwa)\b/i',$text))return null;
        $topic=match(strtolower(preg_replace('/^phone /i','',$m[1]))){
            'camera','video'=>'camera','chat'=>'chat','inbox'=>'inbox','request','requests'=>'requests',default=>'notifications'
        };
    }else return null;
    if(preg_match('/^(?:my |the )?iphone$/i',$target))$target='phone';
    return ['action'=>'phone_assist','target'=>$target,'topic'=>$topic];
}

function vp3_phone_assist_chat_v1(PDO $pdo,int $uid,int $aid,int $cid,array $plan):array
{
    vp3_private_owner_chat_scope_v1($pdo,['id'=>$uid],$aid,$cid,true,true);
    if(!vp3_phone_assist_ready_v1($pdo))return ['Run Database Upgrade to enable phone troubleshooting.','health'];
    $now=time();
    $devices=vp3_phone_sql_v1($pdo,"SELECT id,device_name AS name,device_role AS role,device_status AS status
        FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND device_status IN ('approved','pending') AND expires_at>? ORDER BY device_name,id",[$uid,$now])->fetchAll(PDO::FETCH_ASSOC);
    $matches=vp3_phone_chat_matches_v1($devices,$plan['target']);
    if(preg_match('/^#([a-f0-9]{8})$/iD',$plan['target'],$short)){
        $matches=array_values(array_filter($devices,static fn($d)=>str_starts_with($d['id'],strtolower($short[1]))));
    }
    if(!$matches)return [$devices?'I could not match that phone. Use the exact name from Phone Tracking.':'No paired phone found. Open Phone Tracking to pair one.','health'];
    if(count($matches)!==1){
        $choices=array_map(static fn($d)=>vp3_phone_chat_label_v1($d).' (#'.substr($d['id'],0,8).')',array_slice($matches,0,6));
        return ['Which phone should I check? '.implode(', ',$choices).'. Ask “Check phone health for” followed by its name or short #ID.','health'];
    }
    if($matches[0]['status']!=='approved')return ['This phone is waiting for approval. Review it in Phone Tracking.','health'];
    $id=$matches[0]['id'];
    $d=vp3_phone_row_v1($pdo,$uid,$id);
    $r=vp3_phone_assist_check_v1($pdo,$d,$now);
    $topic=$plan['topic'];
    $answer=$r['summary'];
    if($topic==='history'){
        $lines=[];
        foreach(array_slice($r['history'],0,5) as $item){
            $lines[]=gmdate('M j H:i',$item['opened']).' UTC · '.$item['state'].' · '.$item['issue'];
        }
        $answer=$r['name'].' · '.($lines?"Recent connection incidents\n".implode("\n",$lines):'No recorded incidents in the last 30 days.');
    }elseif(isset($r['features'][$topic]))$answer=$r['name'].' · '.$r['connection'].' '.$r['features'][$topic];
    return [$answer,in_array($topic,['notifications','all'],true)&&$r['notifications_enabled']?'healthpush':'health','device_id'=>$id];
}

function vp3_phone_assist_actions_v1(?string $id,bool $push):array
{
    $base='/phone-tracking.php';
    if(!$id||!preg_match('/^[a-f0-9]{32}$/D',$id))return [['type'=>'open_url','label'=>'Open Phone Tracking','url'=>url($base)]];
    $base.='?device_id='.$id;
    $link=static fn($label,$op)=>['type'=>'open_url','label'=>$label,'url'=>url($base.($op?'&assist='.$op:'').'#phone-push-owner')];
    $links=[$link($push?'Check worker':'Check again','check')];
    if($push)$links[]=$link('Send test notification','test');
    $links[]=$link('Incident history','history');
    $links[]=$link('Open settings','');
    return $links;
}

/** Cron and foreground activity share the same due times and incident ledger.
 * The foreground path can still detect a stalled notification worker. */
function vp3_phone_assist_due_v1(PDO $pdo,int $now,?int $owner=null):array
{
    if(!vp3_phone_assist_ready_v1($pdo)||!schema_metadata_table_exists($pdo,'vp3_phone_chat_turns_v1'))return [];
    return vp3_phone_sql_v1($pdo,"SELECT d.owner_user_id,d.id FROM vp3_phone_devices_v1 d
        JOIN users u ON d.owner_user_id=u.id AND u.is_active=1
        LEFT JOIN vp3_phone_assistance_v1 a ON a.owner_user_id=d.owner_user_id AND a.device_id=d.id
        WHERE d.device_status='approved' AND d.expires_at>? AND (a.next_scan IS NULL OR a.next_scan<=?)".
        ($owner===null?'':' AND d.owner_user_id=?').' ORDER BY COALESCE(a.next_scan,0),d.id LIMIT 8',
        $owner===null?[$now,$now]:[$now,$now,$owner])->fetchAll(PDO::FETCH_ASSOC);
}

function vp3_phone_assist_scan_v1(PDO $pdo,int $now,?int $owner=null,?int $aid=null,?int $cid=null):array
{
    $updates=[];
    $due=vp3_phone_assist_due_v1($pdo,$now,$owner);
    if($owner!==null&&$cid!==null&&$due){
        $feed=vp3_main_feed_v1($pdo,$owner);
        if(!$feed||$feed['conversation_id']!==$cid||$feed['agent_id']!==$aid)return [];
    }
    foreach($due as $item){
        $uid=(int)$item['owner_user_id'];
        try{
            $turn=vp3_phone_transaction_v1($pdo,static function()use($pdo,$item,$uid,$now,$aid,$cid):array{
                vp3_phone_account_v1($pdo,$uid,true);
                $d=vp3_phone_row_v1($pdo,$uid,$item['id']);
                if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now)return [];
                $row=vp3_phone_assist_row_v1($pdo,$d);
                if((int)$row['next_scan']>$now)return [];
                $feed=vp3_main_feed_v1($pdo,$uid);
                if($cid!==null&&(!$feed||$cid!==$feed['conversation_id']||$aid!==$feed['agent_id']))return [];
                if($feed)vp3_private_owner_chat_scope_v1($pdo,['id'=>$uid],$feed['agent_id'],$feed['conversation_id'],true,true);
                $r=vp3_phone_assist_check_v1($pdo,$d,$now,$feed?'feed':'read');
                if(!$feed){
                    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_assistance_v1 SET next_scan=? WHERE owner_user_id=? AND device_id=?',[$now+300,$uid,$d['id']]);
                    return [];
                }
                $alert=vp3_followup_alert_v1($pdo,$d,$feed,$now);
                if(!$r['notice'])return $alert?[$alert]:[];
                $health=vp3_phone_chat_store_v1($pdo,$uid,$feed['agent_id'],$feed['conversation_id'],'',$r['notice'],
                    $r['notifications_enabled']&&$r['needs_push_help']?'healthpush':'health',null,null,$d['id']);
                return $alert?[$alert,$health]:[$health];
            });
            foreach($turn as $notice)$updates[]=vp3_phone_chat_announcement_v1($notice);
        }catch(RuntimeException $e){
            if(!in_array($e->getCode(),[403,404,409],true))throw $e;
            // An unavailable owner must not monopolize the worker's bounded batch.
            if($owner===null)vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_assistance_v1 SET next_scan=? WHERE owner_user_id=? AND device_id=? AND next_scan<=?',
                [$now+300,$uid,$item['id'],$now]);
        }
    }
    return $updates;
}
