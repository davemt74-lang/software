<?php
declare(strict_types=1);
require_once __DIR__.'/schema-metadata.php';
require_once __DIR__.'/music-provider-v1.php';
require_once __DIR__.'/main-feed-v1.php';

// An operations grant is never a personal listening token or a publishing permission.
// Keep a tombstone for retired offers so a delayed request cannot resurrect an old grant.
const SW_OP_EVENTS = [
    'health'=>[], 'music'=>[],
    'audience'=>['signup','verified','trial','canceled','paid_activation','resumed'],
    'store'=>['purchase','refund','invoice','shipment','item_track','item_album','item_merch','item_license','item_cassette','item_other'],
    'vinyl'=>['vinyl_request','vinyl_withdrawn','vinyl_accepted','vinyl_converted','vinyl_album','vinyl_custom',
        'artwork_approved','in_production','quality_check','production_complete','vinyl_blocked']
];
const SW_OP_METRICS = [
    'health'=>['db_ok','storage_ok','free_mb','pending_migrations','site_errors_24h','worker_at','credential_expires','build'],
    'music'=>['published','selected','hosted','hosting_pending','hosting_review','unavailable','linked','stream_attempts','stream_starts','stream_failures','stream_stalls','stream_p95_ms','stream_window_start','stream_progress','stream_mature','stream_missing'],
    'audience'=>['accounts','verified_accounts','active_subscribers'],
    'store'=>['store_live','open_orders','low_stock','support_open','item_units','archive_pending'],
    'vinyl'=>['requests_open','production_open','paid_blocked','vinyl_units','vinyl_threshold','releases_omitted','requests_verified']
];

require_once __DIR__.'/stoneward-insights-v2.php';

function sw_ops_install(PDO $db):void {
    $sqlite=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $tail=$sqlite?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $db->exec("CREATE TABLE IF NOT EXISTS music_provider_ops_v1 (
        site_id CHAR(36) NOT NULL, grant_id CHAR(32) NOT NULL, instance_id CHAR(32) NOT NULL,
        site_revision INTEGER NOT NULL, workspace_id BIGINT NOT NULL, owner_id BIGINT NOT NULL,
        access_state VARCHAR(12) NOT NULL, scopes VARCHAR(128) NOT NULL, offered BIGINT NOT NULL, approved BIGINT NULL,
        seq BIGINT NOT NULL DEFAULT 0, fingerprint CHAR(64) NULL, last_seen BIGINT NULL,
        verified_to BIGINT NULL, snapshot TEXT NULL, schedule_json TEXT NULL,
        next_due BIGINT NULL, repeat_count BIGINT NOT NULL DEFAULT 0, last_event BIGINT NULL,
        PRIMARY KEY(site_id,grant_id))$tail");
    $db->exec("CREATE TABLE IF NOT EXISTS music_provider_ops_events_v1 (
        site_id CHAR(36) NOT NULL, grant_id CHAR(32) NOT NULL, event_id CHAR(64) NOT NULL,
        occurred BIGINT NOT NULL, received BIGINT NOT NULL, event_type VARCHAR(40) NOT NULL,
        detail TEXT NOT NULL, PRIMARY KEY(site_id,grant_id,event_id))$tail");
    $db->exec("CREATE TABLE IF NOT EXISTS music_provider_ops_reports_v1 (
        site_id CHAR(36) NOT NULL, grant_id CHAR(32) NOT NULL, report_key VARCHAR(80) NOT NULL,
        window_start BIGINT NOT NULL, window_end BIGINT NOT NULL, due BIGINT NOT NULL, sent BIGINT NULL,
        message_id BIGINT NULL, conversation_id BIGINT NULL,
        PRIMARY KEY(site_id,grant_id,report_key))$tail");
    $columns=music_provider_v1_columns($db,'music_provider_ops_v1');
    foreach(['control_json'=>($sqlite?'TEXT':'MEDIUMTEXT').' NULL','retry_at'=>'BIGINT NULL','live_pending'=>'INTEGER NOT NULL DEFAULT 0'] as $field=>$type)
        if(!in_array($field,$columns,true))$db->exec("ALTER TABLE music_provider_ops_v1 ADD COLUMN $field $type");
    $db->exec("CREATE TABLE IF NOT EXISTS music_provider_ops_changes_v2 (
        site_id CHAR(36) NOT NULL, grant_id CHAR(32) NOT NULL, report_key VARCHAR(80) NOT NULL,
        seq BIGINT NOT NULL, dataset VARCHAR(12) NOT NULL, changed BIGINT NOT NULL,
        PRIMARY KEY(site_id,grant_id,report_key,seq,dataset))$tail");
    $db->exec("CREATE TABLE IF NOT EXISTS music_provider_ops_receipts_v2 (
        site_id CHAR(36) NOT NULL, grant_id CHAR(32) NOT NULL, seq BIGINT NOT NULL,
        received BIGINT NOT NULL, source_at BIGINT NOT NULL, run_source VARCHAR(10) NOT NULL,
        accepted INTEGER NOT NULL, duplicates INTEGER NOT NULL, pending BIGINT NOT NULL,
        incomplete VARCHAR(128) NOT NULL, PRIMARY KEY(site_id,grant_id,seq))$tail");
    foreach(['music_provider_ops_v1'=>['sw_ops_owners'=>'owner_id,access_state','sw_ops_due'=>'access_state,next_due','sw_ops_retry'=>'access_state,live_pending,retry_at'],
             'music_provider_ops_receipts_v2'=>['sw_ops_receipt_time'=>'site_id,grant_id,received'],
             'music_provider_ops_events_v1'=>['sw_ops_window'=>'site_id,grant_id,occurred'],
             'music_provider_ops_reports_v1'=>['sw_ops_sent'=>'site_id,grant_id,sent']] as $table=>$indexes){
        foreach($indexes as $name=>$fields){
            if(!$sqlite){
                $q=$db->prepare('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?');
                $q->execute([$table,$name]);if($q->fetchColumn())continue;
            }
            $db->exec('CREATE INDEX '.($sqlite?'IF NOT EXISTS ':'')."$name ON $table ($fields)");
        }
    }
    if(!sw_ops_ready($db))throw new RuntimeException('Check the Connected Site reporting tables.');
}
function sw_ops_ready(PDO $db):bool {
    foreach(['music_provider_ops_v1'=>['site_id grant_id instance_id site_revision workspace_id owner_id access_state scopes offered approved seq fingerprint last_seen verified_to snapshot schedule_json next_due repeat_count last_event control_json live_pending retry_at',2],
             'music_provider_ops_changes_v2'=>['site_id grant_id report_key seq dataset changed',5],
             'music_provider_ops_receipts_v2'=>['site_id grant_id seq received source_at run_source accepted duplicates pending incomplete',3],
             'music_provider_ops_events_v1'=>['site_id grant_id event_id occurred received event_type detail',3],
             'music_provider_ops_reports_v1'=>['site_id grant_id report_key window_start window_end due sent message_id conversation_id',3]] as $table=>[$list,$keys]){
        $fields=explode(' ',$list);
        if(array_diff($fields,music_provider_v1_columns($db,$table))||
            !in_array(array_slice($fields,0,$keys),music_provider_v1_unique_keys($db,$table),true))return false;
    }
    return true;
}
function sw_ops_owner(PDO $db,array $site):int {
    $q=$db->prepare('SELECT artist_user_id FROM artist_workspaces_v181 WHERE id=?');
    $q->execute([$site['workspace_id']]);
    $owner=(int)$q->fetchColumn();
    if(!$owner||($owner!==(int)$site['creator_user_id']&&!music_provider_v1_manager($db,(int)$site['workspace_id'],$owner)))music_provider_v1_error('owner_unavailable',403,'This workspace has no active owner.');
    return $owner;
}
function sw_ops_row(PDO $db,string $id,string $grant):?array {
    $q=$db->prepare('SELECT * FROM music_provider_ops_v1 WHERE site_id=? AND grant_id=?');
    $q->execute([$id,$grant]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
function sw_ops_bad():never {music_provider_v1_error('invalid_operations',422,'Review the connected site data format.');}
function sw_ops_list(mixed $xs,array $valid):array {
    if(!is_array($xs)||!array_is_list($xs)||count($xs)>count($valid))sw_ops_bad();
    foreach($xs as $x)if(!is_string($x)||!in_array($x,$valid,true))sw_ops_bad();
    if(count(array_unique($xs))!==count($xs))sw_ops_bad();
    sort($xs);return $xs;
}
function sw_ops_payload(array $b,int $now):array {
    music_provider_v1_management_fields($b,['installation_id','origin','expected_site_revision','expected_workspace_id',
        'instance','grant','enabled','scopes','through','oldest','pending','metrics','events','incomplete','seq',
        'ops_version','requested_scopes','request_seq','run_source','pending_by_scope','releases','release_set','album_v3']);
    if(isset($b['workspace_id'])||isset($b['csrf_token'])||!is_bool($b['enabled']??null))sw_ops_bad();
    foreach(['instance','grant'] as $key)if(!is_string($b[$key]??null)||!preg_match('/^[0-9a-f]{32}$/D',$b[$key]))sw_ops_bad();
    foreach(['through','oldest','pending','seq'] as $k)if(!is_int($b[$k]??null)||$b[$k]<0)sw_ops_bad();
    if($b['seq']<1||$b['through']<1||$b['through']>$now+300||$b['oldest']>$now+300||!is_array($b['metrics']??null)||
       !is_array($b['events']??null)||!array_is_list($b['events'])||count($b['events'])>50)sw_ops_bad();
    $scopes=sw_ops_list($b['scopes']??null,array_keys(SW_OP_EVENTS));
    if($b['enabled']&&!$scopes&&($b['ops_version']??1)!==2)sw_ops_bad();
    $partial=sw_ops_list($b['incomplete']??[],$scopes);
    $metrics=$events=[];
    foreach($scopes as $s){$metrics=array_merge($metrics,SW_OP_METRICS[$s]);$events=array_merge($events,SW_OP_EVENTS[$s]);}
    foreach($b['metrics'] as $k=>$v)if(!in_array($k,$metrics,true)||!is_int($v)||$v<0||$v>9007199254740991)sw_ops_bad();
    $ids=[];
    foreach($b['events'] as $e){
        if(!is_array($e)||array_diff(array_keys($e),['id','type','at','amount','currency','ref','label'])||
            !in_array($e['type']??null,$events,true)||!is_int($e['at']??null)||$e['at']<=0||$e['at']>$now+300)sw_ops_bad();
        foreach(['id','ref'] as $key)if(!is_string($e[$key]??null)||!preg_match('/^[0-9a-f]{64}$/D',$e[$key]))sw_ops_bad();
        if(isset($ids[$e['id']]))sw_ops_bad();
        $ids[$e['id']]=true;
        if(in_array($e['type'],['purchase','invoice','refund'],true)){
            if(!is_int($e['amount']??null)||$e['amount']<0||$e['amount']>100000000000||
                !is_string($e['currency']??null)||!preg_match('/^[A-Z]{3}$/D',$e['currency']))sw_ops_bad();
        }elseif(array_intersect(['amount','currency'],array_keys($e)))sw_ops_bad();
        if(array_key_exists('label',$e)&&(!in_array($e['type'],SW_OP_EVENTS['vinyl'],true)||!is_string($e['label'])||
            mb_strlen($e['label'])>120||preg_match('/[\x00-\x1f<>]/u',$e['label'])))sw_ops_bad();
    }
    return [$scopes,sw_ops_v2_fields($b,$scopes)+['metrics'=>$b['metrics'],'pending'=>$b['pending'],'oldest'=>$b['oldest'],'incomplete'=>$partial]];
}
function sw_ops_retire(PDO $db,string $sid,string $grant,string $state='revoked'):void {
    $db->prepare("UPDATE music_provider_ops_v1 SET access_state=?,control_json=NULL,retry_at=NULL,live_pending=0,snapshot=NULL,schedule_json=NULL,next_due=NULL WHERE site_id=? AND grant_id=?")
        ->execute([$state,$sid,$grant]);
    $db->prepare('DELETE FROM music_provider_ops_events_v1 WHERE site_id=? AND grant_id=?')->execute([$sid,$grant]);
    $db->prepare('DELETE FROM music_provider_ops_reports_v1 WHERE site_id=? AND grant_id=?')->execute([$sid,$grant]);
    $db->prepare('DELETE FROM music_provider_ops_receipts_v2 WHERE site_id=? AND grant_id=?')->execute([$sid,$grant]);
    $db->prepare('DELETE FROM music_provider_ops_changes_v2 WHERE site_id=? AND grant_id=?')->execute([$sid,$grant]);
    // Keep the tombstone. Old cards contain no business data and lose their live projection.
}
function sw_ops_receive(PDO $db,array $auth,array $body):array {
    $now=time();
    [$scopes,$snap]=sw_ops_payload($body,$now);
    $installation=music_provider_v1_installation($db)['installation_id'];
    if($installation!==($body['installation_id']??null)||$auth['site_id']!==($body['site_id']??null))sw_ops_bad();
    if(!sw_ops_ready($db))music_provider_v1_error('schema_unavailable',503,'Run VP3 Database Upgrade for site operations.');
    $result=music_provider_v1_atomic($db,static function()use($db,$body,$auth,$now,$scopes,$installation,$snap){
        $sid=$auth['site_id'];$grant=$body['grant'];$pair=[$sid,$grant];
        $site=music_provider_v1_authorize_site($db,$sid,music_provider_v1_now(),true);
        if($site['token_hash']!==$auth['token_hash']||($body['expected_site_revision']??null)!==(int)$site['revision']||
           ($body['expected_workspace_id']??null)!==(int)$site['workspace_id']||$site['origin']!==($body['origin']??null))
           music_provider_v1_error('connection_conflict',409,'Refresh the artist connection.');
        $owner=sw_ops_owner($db,$site);
        $base=['ops_version'=>2,'album_contract'=>1,'album_pages'=>true,'album_keys'=>true,'quality_progress'=>true,'decision_evidence'=>true,'ok'=>true,'installation_id'=>$installation,'site'=>music_provider_v1_site_projection($site),'grant'=>$grant];
        $row=sw_ops_row($db,$sid,$grant);
        if(!$row){
            if($body['events']||$body['metrics']||isset($body['requested_scopes'])||($body['enabled']&&!$scopes))sw_ops_bad();
            if($body['enabled']){
                $q=$db->prepare("SELECT grant_id FROM music_provider_ops_v1 WHERE site_id=? AND access_state='pending'");
                $q->execute([$sid]);
                foreach($q->fetchAll(PDO::FETCH_COLUMN) as $g)sw_ops_retire($db,$sid,$g);
            }
            $state=$body['enabled']?'pending':'disabled';
            $db->prepare('INSERT INTO music_provider_ops_v1(site_id,grant_id,instance_id,site_revision,workspace_id,owner_id,access_state,scopes,offered) VALUES(?,?,?,?,?,?,?,?,?)')
               ->execute([$sid,$grant,$body['instance'],$site['revision'],$site['workspace_id'],$owner,$state,implode(',',$scopes),$now]);
            return $base+['access'=>$state,'accepted'=>[]];
        }
        if($row['instance_id']!==$body['instance']||(int)$row['site_revision']!==(int)$site['revision']||
           $owner!==(int)$row['owner_id']||(int)$site['workspace_id']!==(int)$row['workspace_id']){
            return $base+['access'=>'revoked','accepted'=>[]];
        }
        if(!$body['enabled']){
            if($row['access_state']==='active'&&$body['seq']<=(int)$row['seq'])
                music_provider_v1_error('stale_operations',409,'Refresh the site before stopping reports.');
            sw_ops_retire($db,$sid,$grant,'disabled');
            return $base+['access'=>'disabled','accepted'=>[]];
        }
        if($row['access_state']!=='active')return $base+['access'=>$row['access_state'],'accepted'=>[]];
        $control=sw_ops_state($row);$before=$control['cases']??[];
        $effective=sw_ops_scopes($row['scopes']);
        if($effective!==$scopes&&(($body['ops_version']??1)!==2||$scopes!==($control['previous']??null)))sw_ops_bad();
        $fingerprint=hash('sha256',music_provider_v1_json($body));
        $seq=$body['seq'];
        if($seq<(int)$row['seq']||($seq===(int)$row['seq']&&$row['fingerprint']!==$fingerprint))
            music_provider_v1_error('stale_operations',409,'Send a fresh site snapshot.');
        if(isset($body['requested_scopes'])){
            $wanted=sw_ops_list($body['requested_scopes'],array_keys(SW_OP_EVENTS));
            $request=$body['request_seq'];
            if($request>($control['request']??0)){
                $control['request']=$request;$control['requested']=$wanted;$control['previous']=$scopes;
                $effective=array_values(array_intersect($effective,$wanted));
                sw_ops_restrict($db,$row,$control,$effective);
                $control['pending']=$wanted===$effective?[]:$wanted;
            }elseif($request!==$control['request']||$wanted!==$control['requested'])sw_ops_bad();
        }
        $base+=['effective_scopes'=>$effective,'pending_scopes'=>$control['pending']??[]];
        if($seq===(int)$row['seq'])return $base+['access'=>'active','accepted'=>array_column($body['events'],'id')];
        // A previously approved wire list may be in flight. Data must fit the
        // intersection until both sides have received the decision.
        $allowed=array_values(array_intersect($effective,$scopes));
        if($allowed!==$scopes)sw_ops_payload(['scopes'=>$allowed]+$body,$now);
        if($scopes===$effective&&empty($control['pending']))unset($control['previous']);
        // A newly added scope is unknown until the sender actually observes it.
        $snap['incomplete']=array_unique(array_merge($snap['incomplete'],array_diff($effective,$allowed)));
        $snap['incomplete']=array_values($snap['incomplete']);
        if(!$body['metrics']&&!$body['events']&&empty($body['incomplete'])&&empty($body['releases'])){
            $db->prepare('UPDATE music_provider_ops_v1 SET control_json=?,seq=?,fingerprint=? WHERE site_id=? AND grant_id=?')
                ->execute([music_provider_v1_json($control),$seq,$fingerprint,...$pair]);
            return $base+['access'=>'active','accepted'=>[]];
        }
        $read=$db->prepare('SELECT detail FROM music_provider_ops_events_v1 WHERE site_id=? AND grant_id=? AND event_id=?');
        $add=$db->prepare('INSERT INTO music_provider_ops_events_v1(site_id,grant_id,event_id,occurred,received,event_type,detail) VALUES(?,?,?,?,?,?,?)');
        $last=$row['last_event'];$duplicates=0;$additions=[];
        foreach($body['events'] as $event){
            $detail=music_provider_v1_json($event);
            $read->execute([$sid,$grant,$event['id']]);$old=$read->fetchColumn();
            if($old!==false){
                if($old!==$detail)music_provider_v1_error('event_conflict',409,'The source record changed. Reconcile site activity.');
                ++$duplicates;continue;
            }
            $add->execute([$sid,$grant,$event['id'],$event['at'],$now,$event['type'],$detail]);
            $last=$now;$additions[]=$event;
        }
        $prior=json_decode($row['snapshot']??'{}',true);
        if(sw_ops_status($row,$prior,$now)==='stale')
            $control['cases']=sw_ops_cases($row,$prior,[],true)+($control['cases']??[]);
        if($additions)sw_ops_corrections($db,$pair,$additions,$seq,$now);
        sw_ops_record($db,$row,$body,$snap,$control,$now,$duplicates);
        $changed=music_provider_v1_json($before)!==music_provider_v1_json($control['cases'])||count($body['events'])>$duplicates;
        // Delivery is a separate clock. An unchanged heartbeat or a retry of
        // a queued report must never advance the evidence timestamp.
        $clock=['worker_at'=>true,'stream_window_start'=>true,'stream_progress'=>true,'free_mb'=>true];
        if($changed||!$row['last_seen']||array_diff_key($prior['metrics']??[],$clock)!=array_diff_key($snap['metrics'],$clock)){
            $times=array_filter($control['content_times']??[],static fn($at)=>$at>=$now-172800);
            $times[]=$now;
            $control['content_times']=array_slice(array_unique($times),-1024);
        }
        $live=!empty(json_decode($row['schedule_json'],true)['live']);
        $pending=$live&&(!$row['last_seen']||$row['live_pending']||$changed);
        $db->prepare('UPDATE music_provider_ops_v1 SET seq=?,fingerprint=?,last_seen=?,verified_to=?,snapshot=?,repeat_count=repeat_count+?,last_event=?,control_json=?,live_pending=? WHERE site_id=? AND grant_id=?')
            ->execute([$seq,$fingerprint,$now,$body['through'],music_provider_v1_json($snap),$duplicates,$last,music_provider_v1_json($control),(int)$pending,...$pair]);
        return $base+['access'=>'active','accepted'=>array_column($body['events'],'id'),
            '_wake'=>$changed?$owner:0,'_deliver'=>($pending||($row['next_due']&&$row['next_due']<=$now))&&$row['retry_at']<=$now];
    });
    if(!empty($result['_wake'])){
        try{
            require_once __DIR__.'/agent-stoneward-cases-v1.php';
            sw_ops_wake($db,$result['_wake']);
        }catch(Throwable){error_log('Stoneward review deferred to the next inspection.');}
    }
    if(!empty($result['_deliver']))sw_ops_attempt($db,$auth['site_id'],$body['grant'],$now);
    unset($result['_wake'],$result['_deliver']);
    return $result;
}
require_once __DIR__.'/stoneward-site-reports-v1.php';
