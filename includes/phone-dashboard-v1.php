<?php
declare(strict_types=1);

/** An additive overlay. The underlying pairing, permission and provider ledgers remain authoritative. */
function vp3_phone_dashboard_install_v1(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_controls_v1 (
        owner_user_id INT UNSIGNED NOT NULL, device_id CHAR(32) NOT NULL, revision BIGINT NOT NULL,
        policy TEXT NOT NULL, storage_bytes BIGINT NULL, battery SMALLINT NULL, reported_at BIGINT NULL,
        PRIMARY KEY(owner_user_id,device_id),
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_apps_v1 (
        owner_user_id INT UNSIGNED NOT NULL, device_id CHAR(32) NOT NULL, canvas_id CHAR(36) NOT NULL,
        grant_id CHAR(32) NOT NULL, item_ref CHAR(32) NOT NULL, app_version INT NOT NULL,
        source_hash CHAR(64) NOT NULL, app_state VARCHAR(20) NOT NULL, changed_at BIGINT NOT NULL,
        previous_version INT NULL, previous_hash CHAR(64) NULL,
        PRIMARY KEY(owner_user_id,device_id,canvas_id),
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_account_limit_v1 (
        owner_user_id INT UNSIGNED PRIMARY KEY, monthly_tokens BIGINT NULL, revision BIGINT NOT NULL,
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$options);
    // Keep usage attribution after a device expires. No content or credentials in this index.
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_usage_v1 (
        ledger_id BIGINT UNSIGNED PRIMARY KEY, owner_user_id INT UNSIGNED NOT NULL, device_id CHAR(32) NOT NULL,
        app_id VARCHAR(64) NOT NULL, app_version INT NOT NULL, grant_id CHAR(32) NOT NULL, generation BIGINT NOT NULL,
        job_hash CHAR(64) NOT NULL, UNIQUE(owner_user_id,device_id,ledger_id),
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_events_v1 (
        owner_user_id INT UNSIGNED NOT NULL, device_id CHAR(32) NOT NULL, receipt CHAR(64) NOT NULL,
        actor VARCHAR(12) NOT NULL, event_kind VARCHAR(48) NOT NULL, target VARCHAR(80) NOT NULL,
        event_state VARCHAR(32) NOT NULL, event_time BIGINT NOT NULL, PRIMARY KEY(owner_user_id,device_id,receipt),
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$options);
}

function vp3_phone_dashboard_ready_v1(PDO $pdo):bool
{
    return schema_metadata_table_exists($pdo,'vp3_phone_account_limit_v1')&&schema_metadata_table_exists($pdo,'vp3_phone_controls_v1')&&schema_metadata_table_exists($pdo,'vp3_phone_events_v1')
        &&schema_metadata_table_exists($pdo,'vp3_phone_apps_v1')&&schema_metadata_table_exists($pdo,'vp3_phone_usage_v1');
}

function vp3_phone_dashboard_event_v1(PDO $pdo,array $d,string $actor,string $kind,string $target,string $state,string $key):void
{
    $args=[(int)$d['owner_user_id'],$d['id'],hash('sha256',$key)];
    if(vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_phone_events_v1 WHERE owner_user_id=? AND device_id=? AND receipt=?',$args)->fetchColumn())return;
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_events_v1(owner_user_id,device_id,receipt,actor,event_kind,target,event_state,event_time) VALUES (?,?,?,?,?,?,?,?)',
        [...$args,$actor,$kind,mb_substr($target,0,80),$state,time()]);
    if(in_array($kind,['AI usage','AI request'],true)&&function_exists('notification_create_locked')&&schema_metadata_table_exists($pdo,'notifications')){
        notification_create_locked((int)$d['owner_user_id'],'phone_ai_budget',$kind==='AI usage'?'Phone AI budget alert':'Phone AI approval requested',
            $d['device_name'].' · '.$target.' · '.$state,url('/phone-tracking.php?device_id='.$d['id'].'&section=usage'));
    }
}

function vp3_phone_dashboard_defaults_v1(array $d):array
{
    return ['role'=>in_array($d['device_role'],['guest','owner'],true)?$d['device_role']:'custom','assigned'=>false,
        'expires'=>null,'mode'=>'approval','daily'=>null,'monthly'=>null,'job'=>null,'service'=>null,'app'=>null,
        'background'=>0,'threshold'=>80,'approved_until'=>0,'approved_app'=>'','shared'=>null,'images'=>0];
}

function vp3_phone_dashboard_control_v1(PDO $pdo,array $d):array
{
    $r=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_controls_v1 WHERE owner_user_id=? AND device_id=?',
        [(int)$d['owner_user_id'],$d['id']])->fetch(PDO::FETCH_ASSOC);
    $p=($r?json_decode($r['policy'],true,32,JSON_THROW_ON_ERROR):[])+vp3_phone_dashboard_defaults_v1($d);
    $account=vp3_phone_sql_v1($pdo,'SELECT monthly_tokens,revision FROM vp3_phone_account_limit_v1 WHERE owner_user_id=?',[(int)$d['owner_user_id']])->fetch(PDO::FETCH_ASSOC);
    $p['shared']=isset($account['monthly_tokens'])?(int)$account['monthly_tokens']:null;
    return ['account_revision'=>(int)($account['revision']??0),'revision'=>(int)($r['revision']??0),'policy'=>$p,'storage'=>isset($r['storage_bytes'])?(int)$r['storage_bytes']:null,
        'battery'=>isset($r['battery'])?(int)$r['battery']:null,'reported'=>isset($r['reported_at'])?(int)$r['reported_at']:null];
}

function vp3_phone_dashboard_save_v1(PDO $pdo,array $d,array $c):void
{
    unset($c['policy']['shared']);
    $args=[json_encode($c['policy'],JSON_THROW_ON_ERROR),$c['storage'],$c['battery'],$c['reported'],(int)$d['owner_user_id'],$d['id']];
    if(!$c['revision']){
        vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_controls_v1(policy,storage_bytes,battery,reported_at,owner_user_id,device_id,revision) VALUES(?,?,?,?,?,?,1)',$args);
    }else{
        $q=vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_controls_v1 SET policy=?,storage_bytes=?,battery=?,reported_at=?,revision=revision+1 WHERE owner_user_id=? AND device_id=? AND revision=?',[...$args,$c['revision']]);
        if(!$q->rowCount())throw new RuntimeException('Review the updated settings.',409);
    }
}

function vp3_phone_dashboard_number_v1(mixed $v,int $max=2000000000):?int
{
    if($v!==null&&(!is_int($v)||$v<0||$v>$max))throw new RuntimeException('Choose a valid limit.',422);
    return $v;
}

function vp3_phone_dashboard_check_v1(array $d):void
{
    if($d['device_status']!=='approved'||(int)$d['expires_at']<=time())throw new RuntimeException('Pair this phone again.',403);
}

/** Monthly rows include confirmed usage and holds separately. Only the parent ledger contributes amounts. */
function vp3_phone_dashboard_usage_v1(PDO $pdo,int $owner):array
{
    if(!schema_metadata_table_exists($pdo,'ai_execution_ledger')||!schema_metadata_column_exists($pdo,'ai_execution_ledger','service_budget_tokens'))return [];
    $rows=vp3_phone_sql_v1($pdo,"SELECT u.device_id,u.app_id,l.service_key,l.is_background,l.credential_source,
        CASE WHEN l.created_at>=? THEN 1 ELSE 0 END AS today,
        SUM(CASE WHEN l.usage_known=1 THEN l.total_tokens ELSE 0 END) AS used,
        SUM(CASE WHEN l.usage_known=0 THEN l.service_budget_tokens ELSE 0 END) AS held,
        SUM(l.cloud_tokens_charged) AS debited
        FROM ai_execution_ledger l LEFT JOIN vp3_phone_usage_v1 u ON u.ledger_id=l.id AND u.owner_user_id=l.user_id
        WHERE l.user_id=? AND l.created_at>=?
        GROUP BY u.device_id,u.app_id,l.service_key,l.is_background,l.credential_source,today",
        [gmdate('Y-m-d 00:00:00'),$owner,gmdate('Y-m-01 00:00:00')])->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as &$r)foreach(['today','used','held','debited','is_background'] as $k)$r[$k]=(int)$r[$k];
    return $rows;
}

function vp3_phone_dashboard_balance_v1(array $usage,array $d,array $p):array
{
    $day=$month=$pending=$all=0;
    foreach($usage as $r){
        $n=$r['used']+$r['held'];$all+=$n;
        if($r['device_id']!==$d['id'])continue;
        $month+=$r['used'];$pending+=$r['held'];if($r['today'])$day+=$n;
    }
    $left=[];
    foreach(['daily'=>$day,'monthly'=>$month+$pending,'shared'=>$all] as $k=>$used)if($p[$k]!==null)$left[]=$p[$k]-$used;
    return ['day'=>$day,'used'=>$month,'held'=>$pending,'left'=>$left?max(0,min($left)):null,'mode'=>$p['mode'],
        'max'=>$p['job'],'reset'=>strtotime('tomorrow UTC')];
}

function vp3_phone_dashboard_apps_v1(PDO $pdo,array $d):array
{
    if(!schema_metadata_table_exists($pdo,'vp3_coding_canvases_v1')||!schema_metadata_table_exists($pdo,'vp3_phone_agent_enrollments_v1'))return [];
    return vp3_phone_sql_v1($pdo,"SELECT a.canvas_id,a.item_ref,a.app_version,a.changed_at,a.previous_version,c.title,c.agent_id,c.conversation_id,
        CASE WHEN e.enabled=1 AND e.grant_id=a.grant_id AND e.credential_hash=? THEN a.app_state ELSE 'revoked' END AS app_state,
        COALESCE(c.draft_revision,c.active_revision) AS latest
        FROM vp3_phone_apps_v1 a JOIN vp3_coding_canvases_v1 c ON c.owner_user_id=a.owner_user_id AND c.id=a.canvas_id
        LEFT JOIN vp3_phone_agent_enrollments_v1 e ON e.owner_user_id=a.owner_user_id AND e.device_id=a.device_id
        WHERE a.owner_user_id=? AND a.device_id=? AND c.chat_hidden=0 ORDER BY a.changed_at DESC",[$d['token_hash'],$d['owner_user_id'],$d['id']])->fetchAll(PDO::FETCH_ASSOC);
}

function vp3_phone_dashboard_requests_v1(PDO $pdo,array $d):array
{
    try{
        $r=vp3_phone_information_owner_v1($pdo,(int)$d['owner_user_id'],'information_list',['device_id'=>$d['id']]);
        return array_map(static fn($v)=>array_intersect_key($v,array_flip(['kind','exchange_id','version','state','updated_epoch','expires_epoch','attachment'])),
            $r['information']['items']??[]);
    }catch(RuntimeException $e){if($e instanceof PDOException)throw $e;return [];}
}

function vp3_phone_dashboard_overview_v1(PDO $pdo,array $user):array
{
    $owner=(int)$user['id'];$usage=vp3_phone_dashboard_usage_v1($pdo,$owner);$phones=[];
    $devices=vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND device_status='approved' AND expires_at>? ORDER BY created_at DESC,id LIMIT 32",[$owner,time()])->fetchAll(PDO::FETCH_ASSOC);
    foreach($devices as $d){
        $c=vp3_phone_dashboard_control_v1($pdo,$d);$requests=vp3_phone_dashboard_requests_v1($pdo,$d);
        unset($c['policy']['main_alerts_v1']);
        // The exchange view pages recent requests. Its badge covers every active request.
        $open=count(array_filter($requests,static fn($r)=>in_array($r['state'],['accepted','pending'],true)));
        if(count($requests)>=20){
            $profile=vp3_phone_communication_row_v1($pdo,$d);
            $open=vp3_phone_information_pending_count_v1($pdo,$d,$profile,time())??$open;
        }
        $phones[$d['id']]=$c+['created'=>(int)$d['created_at'],'balance'=>vp3_phone_dashboard_balance_v1($usage,$d,$c['policy']),
            'requests'=>$requests,'open'=>$open,
            'apps'=>vp3_phone_dashboard_apps_v1($pdo,$d),
            'events'=>vp3_phone_sql_v1($pdo,'SELECT actor,event_kind,target,event_time,event_state,receipt FROM vp3_phone_events_v1 WHERE owner_user_id=? AND device_id=? ORDER BY event_time DESC LIMIT 60',[$owner,$d['id']])->fetchAll(PDO::FETCH_ASSOC)];
    }
    return ['phones'=>$phones,'usage'=>$usage,'meter'=>schema_metadata_table_exists($pdo,'ai_execution_ledger')&&schema_metadata_column_exists($pdo,'ai_execution_ledger','service_budget_tokens')];
}

function vp3_phone_dashboard_catalog_v1(PDO $pdo,array $user):array
{
    require_once __DIR__.'/coding-canvas-phone-v1.php';
    if(!schema_metadata_table_exists($pdo,'vp3_coding_canvases_v1'))return [];
    $rows=vp3_phone_sql_v1($pdo,'SELECT id,title,agent_id,COALESCE(draft_revision,active_revision) AS revision FROM vp3_coding_canvases_v1 WHERE owner_user_id=? AND chat_hidden=0 ORDER BY updated_at DESC LIMIT 60',[(int)$user['id']])->fetchAll(PDO::FETCH_ASSOC);
    $out=[];
    foreach($rows as $r){
        try{
            $app=vp3_coding_canvas_read_v1($pdo,$user,(int)$r['agent_id'],$r['id'],(int)$r['revision']);
            if(!empty($app['revision']['test_passed']))$out[]=$r+['actions'=>array_values(array_filter(array_map(static fn($a)=>is_array($a)?($a['label']??$a['name']??'App command'):'App command',$app['revision']['commands']??[])))];
        }catch(RuntimeException $e){if($e instanceof PDOException)throw $e;}
    }
    return $out;
}

function vp3_phone_dashboard_transcripts_v1(PDO $pdo,array $user,array $d):array
{
    if(!has_permission('artist_listening.access',$user)||!schema_metadata_table_exists($pdo,'artist_transcript_segments_v172'))return [];
    return vp3_phone_sql_v1($pdo,"SELECT s.title,s.created_at,t.transcript_text,t.started_ms,t.ended_ms,t.session_id
        FROM artist_transcript_sessions_v172 s JOIN vp3_phone_transcript_grants g ON g.session_id=s.id
        JOIN artist_transcript_segments_v172 t ON t.session_id=s.id
        WHERE s.created_by_user_id=? AND g.device_id=? AND g.credential_hash=? AND t.client_segment_key LIKE ?
        ORDER BY s.id DESC,t.segment_index LIMIT 500",[(int)$user['id'],$d['id'],$d['token_hash'],'mic:'.$d['id'].'%'])->fetchAll(PDO::FETCH_ASSOC);
}

function vp3_phone_dashboard_owner_v1(PDO $pdo,array $user,string $action,array $input):array
{
    if(vp3_participant_scope_v1()!==null)throw new RuntimeException('Open the owner dashboard.',403);
    if(!vp3_phone_dashboard_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to manage phones.',503);
    $owner=(int)$user['id'];vp3_phone_account_v1($pdo,$owner,false);
    if($action==='dashboard')return vp3_phone_dashboard_overview_v1($pdo,$user);
    if($action==='dashboard_catalog')return ['catalog'=>vp3_phone_dashboard_catalog_v1($pdo,$user)];
    $id=vp3_phone_agent_workspace_id_v1($input['device_id']??null);
    if($action==='dashboard_transcripts'){
        $d=vp3_phone_row_v1($pdo,$owner,$id);vp3_phone_dashboard_check_v1($d);
        return ['transcripts'=>vp3_phone_dashboard_transcripts_v1($pdo,$user,$d)];
    }
    if(($input['confirmed']??false)!==true||!is_string($input['request_id']??null))throw new RuntimeException('Confirm the target phone.',422);
    if($action==='dashboard_send'){
        require_once __DIR__.'/coding-canvas-phone-v1.php';
        $app=$input['canvas']??'';
        foreach(vp3_phone_dashboard_catalog_v1($pdo,$user) as $r){
            if($r['id']===$app&&(int)$r['revision']===($input['version']??null)){
                return vp3_coding_canvas_phone_v1($pdo,$user,(int)$r['agent_id'],0,$app,(int)$r['revision'],'phone_send',$input+['dashboard'=>true]);
            }
        }
        throw new RuntimeException('Test this Canvas revision again before sending.',409);
    }
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$id,$action,$input){
        vp3_phone_account_v1($pdo,$owner,true);
        $d=vp3_phone_row_v1($pdo,$owner,$id);vp3_phone_dashboard_check_v1($d);vp3_phone_generation_v1($d,$input);
        $c=vp3_phone_dashboard_control_v1($pdo,$d);$p=$c['policy'];
        if(($input['revision']??null)!==$c['revision'])throw new RuntimeException('This phone changed. Review the latest controls.',409);
        $target=$p['role'];$state='saved';$now=time();
        if($action==='dashboard_access'){
            $role=$input['role']??null;
            if(!in_array($role,['owner','family','employee','guest','custom'],true)||!is_bool($input['assigned']??null))throw new RuntimeException('Choose a role and access.',422);
            $expiry=vp3_phone_dashboard_number_v1($input['expires']??null,PHP_INT_MAX);
            if(($role==='guest'&&!$expiry)||($expiry&&($expiry<=$now||$expiry>(int)$d['expires_at'])))throw new RuntimeException('Choose an expiry within this session.',422);
            $p['role']=$target=$role;
            $p['assigned']=in_array($role,['guest','employee','family'],true)||$input['assigned'];
            if($role!=='owner'||$p['assigned'])unset($p['main_alerts_v1']);
            if($expiry){
                $p['expires']=$expiry;
                vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_devices_v1 SET expires_at=? WHERE owner_user_id=? AND id=?',[$expiry,$owner,$id]);
            }
            // A change in management scope invalidates any one-use approval. Never grant a service by role.
            $p['approved_until']=0;
            if($p['assigned']){
                $p['mode']='off';
                // Restriction ends existing calling and information approvals, including pending exchanges.
                $profile=vp3_phone_communication_row_v1($pdo,$d,true);
                if($profile['owner_calls']||$profile['owner_requests']){
                    vp3_phone_communication_save_v1($pdo,$d,['generation'=>(int)$d['generation'],'communication_revision'=>(int)$profile['revision'],
                        'owner_calls'=>false,'owner_requests'=>false],$now,false);
                }
                vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_apps_v1 SET app_state='revoked',changed_at=? WHERE owner_user_id=? AND device_id=? AND app_state IN ('sent','delivered')",[$now,$owner,$id]);
            }
        }elseif($action==='dashboard_budget'){
            if(!in_array($input['mode']??null,['off','approval','capped'],true))throw new RuntimeException('Choose an AI rule.',422);
            $target=$p['mode']=$input['mode'];$p['approved_until']=0;
            foreach(['daily','monthly','job','service','app','shared','background','images','threshold'] as $key){
                if(!array_key_exists($key,$input))throw new RuntimeException('Review the complete budget.',422);
                $p[$key]=vp3_phone_dashboard_number_v1($input[$key],$key==='threshold'?100:2000000000);
            }
            if(!$p['threshold']||($p['mode']!=='off'&&($p['job']===null||$p['daily']===null||$p['monthly']===null)))
                throw new RuntimeException('Set job, daily and monthly limits and a threshold from 1 to 100.',422);
            $p['background']??=0;$p['images']??=0;
            if($c['account_revision']!==($input['account_revision']??0))throw new RuntimeException('Review the new account ceiling.',409);
            if($c['policy']['shared']!==$p['shared']){
                if(!$c['account_revision'])vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_account_limit_v1(owner_user_id,monthly_tokens,revision) VALUES(?,?,1)',[$owner,$p['shared']]);
                else vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_account_limit_v1 SET monthly_tokens=?,revision=revision+1 WHERE owner_user_id=?',[$p['shared'],$owner]);
            }
        }elseif($action==='dashboard_approve'){
            if($p['mode']!=='approval'||empty($p['job'])||!isset($p['ask'])||$p['ask']!==($input['app']??null))throw new RuntimeException('Review the current approval request.',409);
            $target=$p['approved_app']=$p['ask'];$p['approved_until']=$now+600;unset($p['ask']);$state='approved';
        }elseif($action==='dashboard_notify'){
            $target='Notifications';
            $state=!empty($input['enabled'])?'on':'off';
            vp3_phone_notification_switch_v1($pdo,$d,array_intersect_key($input,array_flip(['device_id','subscription_revision','enabled','expected_enabled'])),$now);
        }elseif($action==='dashboard_revoke'){
            $target=(string)($input['canvas']??'');$state='revoked';
            $q=vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_apps_v1 SET app_state='revoked',changed_at=? WHERE owner_user_id=? AND device_id=? AND canvas_id=? AND app_version=? AND app_state<>'revoked'",[$now,$owner,$id,$target,$input['version']??0]);
            if(!$q->rowCount())throw new RuntimeException('Review the current app version.',409);
            $p['approved_until']=0;
        }else throw new RuntimeException('Unknown dashboard action.',422);
        $c['policy']=$p;vp3_phone_dashboard_save_v1($pdo,$d,$c);
        vp3_phone_dashboard_event_v1($pdo,$d,'Owner',substr($action,10),$target,$state,$input['request_id']);
        return ['saved'=>true];
    });
}

/** One record per phone, grant and exact source. Review the new version even if an older one was installed. */
function vp3_phone_dashboard_deliver_v1(PDO $pdo,array $d,array $e,array $row,array $source,string $key):void
{
    $app=$source['target']['canvas_id'];$v=$source['target']['revision'];$args=[$d['owner_user_id'],$d['id'],$app];
    $old=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_apps_v1 WHERE owner_user_id=? AND device_id=? AND canvas_id=?',$args)->fetch(PDO::FETCH_ASSOC);
    $previous=$old&&$old['app_state']==='installed'&&$e['grant_id']===$old['grant_id']?$old:null;
    if($old)vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_apps_v1 WHERE owner_user_id=? AND device_id=? AND canvas_id=?',$args);
    vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_apps_v1(owner_user_id,device_id,canvas_id,grant_id,item_ref,app_version,source_hash,app_state,changed_at,previous_version,previous_hash)
        VALUES(?,?,?,?,?,?,?,'sent',?,?,?)",[...$args,$e['grant_id'],$row['item_ref'],$v,$source['source_revision'],time(),$previous['app_version']??null,$previous['source_hash']??null]);
    vp3_phone_dashboard_event_v1($pdo,$d,'Owner','Canvas',$app.' v'.$v,'sent',$key);
}

function vp3_phone_dashboard_item_v1(PDO $pdo,array $scope,array $row,?array $source=null):void
{
    if(!vp3_phone_dashboard_ready_v1($pdo))return;
    $d=$scope['device'];$p=vp3_phone_dashboard_control_v1($pdo,$d)['policy'];
    if($row['source_kind']!=='canvas'){
        if($p['assigned'])throw new RuntimeException('Only assigned apps are available.',404);
        return;
    }
    $a=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_apps_v1 WHERE owner_user_id=? AND device_id=? AND canvas_id=?',
        [$d['owner_user_id'],$d['id'],$row['source_id']])->fetch(PDO::FETCH_ASSOC);
    if(!$a&&!$p['assigned'])return;
    if(!$a||$a['grant_id']!==$scope['enrollment']['grant_id']||$a['item_ref']!==$row['item_ref']||$a['app_state']!=='installed'
        ||($source&&$source['source_revision']!==$a['source_hash']))throw new RuntimeException('Review this app in your phone Inbox.',404);
}

/** Called only on the paired cookie path, with no main-account session authority. */
function vp3_phone_dashboard_holder_v1(PDO $pdo,string $token,array $input):array
{
    if(!vp3_phone_dashboard_ready_v1($pdo)||!vp3_phone_secret_valid_v1($token))throw new RuntimeException('Check your connection.',403);
    $hash=vp3_extension_hash_v2000($token);$id=$input['device_id']??null;
    if(!is_string($id))throw new RuntimeException('Choose a phone.',422);
    $owner=(int)vp3_phone_sql_v1($pdo,'SELECT owner_user_id FROM vp3_phone_devices_v1 WHERE id=? AND token_hash=?',[$id,$hash])->fetchColumn();
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$id,$hash,$input){
        vp3_phone_account_v1($pdo,$owner,true);
        $d=vp3_phone_row_v1($pdo,$owner,$id);vp3_phone_dashboard_check_v1($d);
        if(!hash_equals($d['token_hash'],$hash))throw new RuntimeException('Check your pairing.',403);
        $c=vp3_phone_dashboard_control_v1($pdo,$d);$mode=$input['operation']??'status';$now=time();
        if($mode==='files_report'){
            // One snapshot at a time. An old retry must never undo a withdrawal.
            if(array_diff(array_keys($input),['device_id','operation','bytes','confirmed','expected_revision'])
                ||($input['confirmed']??null)!==true||!array_key_exists('bytes',$input))
                throw new RuntimeException('Confirm the Files total only.',422);
            $seq=$c['policy']['files_seq']??0;
            if(($input['expected_revision']??null)!==$seq)throw new RuntimeException('Refresh the Files total.',409);
            $total=vp3_phone_dashboard_number_v1($input['bytes'],PHP_INT_MAX);
            $c['policy']['files_bytes']=$total;
            $c['policy']['files_at']=$total===null?null:$now;
            $c['policy']['files_seq']=$seq+1;
            vp3_phone_dashboard_save_v1($pdo,$d,$c);
        }elseif($mode==='report'){
            if(array_diff(array_keys($input),['device_id','operation','storage','battery']))throw new RuntimeException('Send totals only.',422);
            $c['storage']=vp3_phone_dashboard_number_v1($input['storage']??null,PHP_INT_MAX);
            $c['battery']=vp3_phone_dashboard_number_v1($input['battery']??null,100);
            $c['reported']=$c['storage']===null&&$c['battery']===null?null:$now;
            vp3_phone_dashboard_save_v1($pdo,$d,$c);
        }elseif($mode==='ask'){
            $app=$input['app']??null;
            if($c['policy']['mode']!=='approval'||!in_array($app,array_merge(['email','documents','image'],array_column(array_filter(vp3_phone_dashboard_apps_v1($pdo,$d),static fn($a)=>$a['app_state']==='installed'),'canvas_id')),true))throw new RuntimeException('Approval unavailable.',409);
            if(($c['policy']['ask']??null)!==$app){
                $c['policy']['ask']=$app;vp3_phone_dashboard_save_v1($pdo,$d,$c);
                vp3_phone_dashboard_event_v1($pdo,$d,'Holder','AI request',$app,'pending','ask:'.$c['revision']);
            }
        }elseif(in_array($mode,['installed','declined','delivered'],true)){
            require_once __DIR__.'/phone-agent-workspace-v1.php';
            if(!vp3_phone_agent_device_owner_view_v1($pdo,$d)['enabled'])throw new RuntimeException('Review Inbox access.',403);
            $a=vp3_phone_sql_v1($pdo,"SELECT a.* FROM vp3_phone_apps_v1 a JOIN vp3_phone_agent_enrollments_v1 e ON e.device_id=a.device_id AND e.owner_user_id=a.owner_user_id
                AND e.grant_id=a.grant_id AND e.enabled=1 AND e.credential_hash=? WHERE a.owner_user_id=? AND a.device_id=? AND a.item_ref=? AND a.app_version=?",
                [$hash,$owner,$id,$input['item']??'',$input['version']??0])->fetch(PDO::FETCH_ASSOC);
            if(!$a||!in_array($a['app_state'],['sent','delivered',$mode],true))throw new RuntimeException('The app changed. Refresh Inbox.',409);
            if($mode==='installed'){
                $user=vp3_phone_agent_workspace_user_v1($pdo,$owner,true);
                $e=vp3_phone_agent_workspace_enrollment_v1($pdo,$owner,$id,true);
                $source=vp3_phone_agent_workspace_source_v1($pdo,$user,(int)$e['selected_agent_id'],'canvas',$a['canvas_id'],$now);
                if(!$source||!hash_equals($a['source_hash'],$source['source_revision']))throw new RuntimeException('Ask the owner to send the current version.',409);
            }
            if($a['app_state']!==$mode){
                vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_apps_v1 SET app_state=?,changed_at=? WHERE owner_user_id=? AND device_id=? AND item_ref=?',[$mode,$now,$owner,$id,$a['item_ref']]);
                vp3_phone_dashboard_event_v1($pdo,$d,'Holder','Canvas',$a['canvas_id'].' v'.$a['app_version'],$mode,$a['item_ref'].':'.$a['changed_at'].':'.$mode);
            }
        }elseif($mode!=='status')throw new RuntimeException('Unknown operation.',422);
        $apps=[];
        if(schema_metadata_table_exists($pdo,'vp3_phone_agent_enrollments_v1')){
            require_once __DIR__.'/phone-agent-workspace-v1.php';
            $access=vp3_phone_agent_device_owner_view_v1($pdo,$d);
            if($access['enabled'])foreach(vp3_phone_dashboard_apps_v1($pdo,$d) as $a){
                if(in_array($a['app_state'],['sent','delivered','installed'],true)&&(int)$a['agent_id']===$access['agent_id']){
                    $apps[]=array_intersect_key($a,array_flip(['canvas_id','app_version','item_ref','app_state','title','latest']));
                }
            }
        }
        return ['home_apps'=>$apps,'allowance'=>vp3_phone_dashboard_balance_v1(vp3_phone_dashboard_usage_v1($pdo,$owner),$d,$c['policy']),
            'files_report'=>['bytes'=>$c['policy']['files_bytes']??null,'at'=>$c['policy']['files_at']??null,'revision'=>$c['policy']['files_seq']??0],
            'sharing'=>['storage'=>$c['storage']!==null,'battery'=>$c['battery']!==null]];
    });
}
