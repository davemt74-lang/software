<?php
declare(strict_types=1);

// All windows use a half-open interval. Resolve the wall-clock day in the
// selected timezone before converting either boundary to UTC.
function sw_ops_window(array $settings,int $now,bool $advance=false):array {
    $zone=new DateTimeZone($settings['zone']);
    $local=(new DateTimeImmutable('@'.$now))->setTimezone($zone);
    [$h,$m]=array_map('intval',explode(':',$settings['time']));
    $date=$local->setTime(0,0);
    $weekly=$settings['frequency']==='weekly';
    if($weekly)$date=$date->modify('monday this week');
    $period=$weekly?'week':'day';
    if($advance&&$date->setTime($h,$m)<=$local)$date=$date->modify('+1 '.$period);
    return [$date->modify('-1 '.$period)->getTimestamp(),$date->getTimestamp(),$date->setTime($h,$m)->getTimestamp()];
}
function sw_ops_settings(array $input):array {
    $timezone=$input['zone']??'';$when=$input['time']??'';
    if(!in_array($input['frequency']??null,['daily','weekly','off'],true)
        ||!is_string($timezone)||!in_array($timezone,DateTimeZone::listIdentifiers(),true)
        ||!is_string($when)||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$when)
        ||!is_bool($input['live']??null))sw_ops_bad();
    return ['zone'=>$timezone,'time'=>$when,'frequency'=>$input['frequency'],'live'=>$input['live']];
}
function sw_ops_identify(PDO $db,array $r,int $owner,bool $lock=false):array {
    $site=music_provider_v1_authorize_site($db,$r['site_id'],music_provider_v1_now(),$lock);
    if($owner!==(int)$r['owner_id']||$owner!==sw_ops_owner($db,$site)||
       (int)$r['site_revision']!==(int)$site['revision']||(int)$r['workspace_id']!==(int)$site['workspace_id'])
        music_provider_v1_error('access_changed',403,'Site access changed.');
    return $site;
}
function sw_ops_decide(PDO $db,int $owner,array $in):void {
    music_provider_v1_atomic($db,static function()use($db,$owner,$in){
        $sid=music_provider_v1_uuid($in['site_id']??null);$g=$in['grant']??'';
        if(!is_string($g)||!preg_match('/^[a-f0-9]{32}$/D',$g))sw_ops_bad();
        $site=music_provider_v1_authorize_site($db,$sid,music_provider_v1_now(),true);
        $r=sw_ops_row($db,$sid,$g);
        if(!$r||!in_array($r['access_state'],['active','pending'],true))sw_ops_bad();
        sw_ops_identify($db,$r,$owner);
        if(($in['action']??'')==='revoke'){sw_ops_retire($db,$sid,$g);return;}
        if(in_array($in['action']??'', ['approve_change','decline_change'],true)){
            $ctl=sw_ops_state($r);$pending=$ctl['pending']??[];
            if($r['access_state']!=='active'||!$pending||($in['revision']??0)!==(int)$site['revision']||
                ($in['scopes']??null)!==$r['scopes']||($in['request_seq']??null)!==$ctl['request']||
                ($in['requested_scopes']??null)!==$pending)sw_ops_bad();
            $effective=sw_ops_scopes($r['scopes']);
            if($in['action']==='approve_change'){
                $snap=json_decode($r['snapshot']??'{}',true);
                foreach(array_diff($pending,$effective) as $added){
                    $ctl['coverage'][$added]=['from'=>time(),'through'=>0];
                    $snap['incomplete'][]=$added;
                }
                $effective=$pending;$r['snapshot']=music_provider_v1_json($snap);
            }
            $ctl['pending']=[];
            $db->prepare('UPDATE music_provider_ops_v1 SET scopes=?,snapshot=?,control_json=? WHERE site_id=? AND grant_id=?')
               ->execute([implode(',',$effective),$r['snapshot'],music_provider_v1_json($ctl),$sid,$g]);
            return;
        }
        if(($in['action']??'')!==($r['access_state']==='pending'?'approve':'schedule')||
            ($in['scopes']??'')!==$r['scopes']||($in['revision']??0)!==(int)$site['revision'])sw_ops_bad();
        $s=sw_ops_settings($in);
        if($r['access_state']==='pending'){
            // Legacy senders propose a completely new grant. Never retire a
            // working grant while a replacement is merely being considered.
            $others=$db->prepare("SELECT grant_id FROM music_provider_ops_v1 WHERE site_id=? AND access_state='active'");
            $others->execute([$sid]);
            foreach($others->fetchAll(PDO::FETCH_COLUMN) as $old)sw_ops_retire($db,$sid,$old);
        }
        $next=$s['frequency']==='off'?null:sw_ops_window($s,time(),true)[2];
        $old=json_decode($r['schedule_json']??'{}',true);
        if($old&&array_diff_assoc(array_diff_key($old,['live'=>1]),$s)===[])$next=$r['next_due'];
        $live=(int)($s['live']&&$r['last_seen']);
        $db->prepare("UPDATE music_provider_ops_v1 SET live_pending=?,retry_at=NULL,access_state='active',approved=COALESCE(approved,?),schedule_json=?,next_due=? WHERE site_id=? AND grant_id=?")
           ->execute([$live,time(),music_provider_v1_json($s),$next,$sid,$g]);
    });
    // A rapid revoke and regrant must invalidate the baseline even if the
    // next poll sees exactly the previous settings. No site data is stored.
    if(defined('STONEFELLOW_ROOT')&&is_file(__DIR__.'/ddd-windows-v10.php')){
        require_once __DIR__.'/ddd-windows-v10.php';
        vp3_ddd_observe_v10($owner,'grant_change');
    }
}
// Share one indexed, grant-scoped aggregation across the visible reporting periods.
// Periods may overlap (daily and weekly) and each has its own correction boundary.
function sw_ops_periods(PDO $db,array $r,array $windows):array {
    if(!$windows)return [];
    if(count($windows)>9)throw new InvalidArgumentException('Too many report periods.');
    $periods=$sql=$args=$scoped=[];
    $coverage=sw_ops_state($r)['coverage']??[];
    $scopes=sw_ops_scopes($r['scopes']);
    foreach($scopes as $scope)array_push($scoped,...(SW_OP_EVENTS[$scope]??[]));
    foreach($windows as $key=>[$from,$until,$sent]){
        $partial=[];
        foreach($scopes as $scope){
            $c=$coverage[$scope]??null;
            if(!$c||$c['from']>$from||$c['through']<$until)$partial[]=$scope;
        }
        $sql[]='SELECT '.count($sql).' AS idx, CAST(? AS SIGNED) AS first_at, CAST(? AS SIGNED) AS end_at, CAST(? AS SIGNED) AS sent_at';
        array_push($args,$from,$until,$sent);
        $periods[$key]=['start'=>$from,'end'=>$until,'counts'=>[],'money'=>[],'partial'=>$partial,'corrected'=>0];
    }
    if(!$scoped)return $periods;
    $windowsSql=implode(' UNION ALL ',$sql);
    $types=implode(',',array_fill(0,count($scoped),'?'));
    $currency="JSON_EXTRACT(e.detail,'$.currency')";
    if($db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite')$currency="JSON_UNQUOTE($currency)";
    $q=$db->prepare("SELECT w.idx,e.event_type,$currency AS ccy,COUNT(*) AS qty,
            SUM(CAST(JSON_EXTRACT(e.detail,'$.amount') AS SIGNED)) AS minor_units,
            MAX(CASE WHEN w.sent_at>0 AND e.received>w.sent_at THEN e.received ELSE 0 END) AS corrected
        FROM ($windowsSql) w JOIN music_provider_ops_events_v1 e ON e.occurred>=w.first_at AND e.occurred<w.end_at
        WHERE e.site_id=? AND e.grant_id=? AND e.occurred>=? AND e.occurred<? AND e.event_type IN ($types)
        GROUP BY w.idx,e.event_type,$currency ORDER BY w.idx,e.event_type,ccy");
    $q->execute([...$args,$r['site_id'],$r['grant_id'],min(array_column($windows,0)),max(array_column($windows,1)),...$scoped]);
    $keys=array_keys($windows);
    while($line=$q->fetch(PDO::FETCH_ASSOC)){
        $period=&$periods[$keys[(int)$line['idx']]];
        $type=$line['event_type'];$ccy=$line['ccy'];
        $period['counts'][$type]=($period['counts'][$type]??0)+(int)$line['qty'];
        $period['corrected']=max($period['corrected'],(int)$line['corrected']);
        if(in_array($type,['purchase','refund','invoice'],true)){
            if(!is_string($ccy)||!preg_match('/^[A-Z]{3}$/D',$ccy)||$line['minor_units']===null)
                throw new RuntimeException('Invalid monetary aggregate.');
            $period['money'][$ccy]??=['purchase'=>0,'refund'=>0,'invoice'=>0];
            $period['money'][$ccy][$type]=(int)$line['minor_units'];
        }
        unset($period);
    }
    return $periods;
}
function sw_ops_series(PDO $db,array $r,int $from,int $until,int $sent=0):array {
    return sw_ops_periods($db,$r,[[$from,$until,$sent]])[0];
}
function sw_ops_marker(PDO $db,array $row,array $feed,string $key,array $window,int $now):void {
    $pair=[$row['site_id'],$row['grant_id'],$key];
    $find=$db->prepare('SELECT message_id FROM music_provider_ops_reports_v1 WHERE site_id=? AND grant_id=? AND report_key=?');
    $find->execute($pair);if($find->fetchColumn()!==false)return;
    // Chat text is deliberately inert. The authenticated viewer resolves the
    // current evidence so revoked data never remains in stored feed text.
    $cid=$feed['conversation_id'];
    $db->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at)
        VALUES (?,NULL,'assistant',?,?,CURRENT_TIMESTAMP)")->execute([$cid,
        $key==='live'?'Stoneward · Connected Site activity':'Stoneward · Scheduled site report',
        '{"source":"stoneward_operations_v1","specialist":"connected-sites"}']);
    $mid=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO music_provider_ops_reports_v1(site_id,grant_id,report_key,window_start,window_end,due,sent,message_id,conversation_id) VALUES(?,?,?,?,?,?,?,?,?)')
       ->execute([...$pair,...$window,$now,$mid,$cid]);
}
function sw_ops_deliver(PDO $db,string $id,string $grant,int $now):bool {
    return music_provider_v1_atomic($db,static function()use($db,$id,$grant,$now){
        $site=music_provider_v1_authorize_site($db,$id,music_provider_v1_now(),true);
        $r=sw_ops_row($db,$id,$grant);
        if(!$r||$r['access_state']!=='active'||!$r['scopes'])return true;
        $owner=(int)$r['owner_id'];sw_ops_identify($db,$r,$owner);
        $who=music_provider_v1_manager($db,(int)$site['workspace_id'],$owner);
        if(!$who||!has_permission('chat.access',$who)||!has_permission('account.access',$who))return false;
        $feed=vp3_main_feed_v1($db,$owner);
        if(!$feed)return false;
        $s=json_decode($r['schedule_json'],true,8,JSON_THROW_ON_ERROR);
        if($s['live']&&$r['last_seen'])sw_ops_marker($db,$r,$feed,'live',[(int)$r['approved'],0,$now],$now);
        $db->prepare('UPDATE music_provider_ops_v1 SET live_pending=0,retry_at=NULL WHERE site_id=? AND grant_id=?')->execute([$id,$grant]);
        $due=(int)$r['next_due'];
        if(!$due||$due>$now||$s['frequency']==='off')return true;
        // Replay one missed window per invocation. A later receipt corrects
        // that same report on read without emitting a second chat record.
        $window=sw_ops_window($s,$due);
        sw_ops_marker($db,$r,$feed,$s['frequency'].'-'.$window[0].'-'.$window[1],$window,$now);
        $db->prepare('UPDATE music_provider_ops_v1 SET next_due=? WHERE site_id=? AND grant_id=?')
            ->execute([sw_ops_window($s,$due,true)[2],$id,$grant]);
        return true;
    });
}
function sw_ops_attempt(PDO $db,string $id,string $grant,int $now):void {
    try{
        if(sw_ops_deliver($db,$id,$grant,$now))return;
    }catch(Throwable){error_log('Stoneward report delivery deferred.');}
    try{
        $db->prepare("UPDATE music_provider_ops_v1 SET retry_at=? WHERE site_id=? AND grant_id=? AND access_state='active'")
            ->execute([$now+300,$id,$grant]);
    }catch(Throwable){error_log('Site report retry time unavailable.');}
}
function sw_ops_worker(PDO $db):void {
    if($db->inTransaction()||!schema_metadata_table_exists($db,'music_provider_ops_receipts_v2'))return;
    $now=time();
    // Rotate unsuccessful deliveries behind untouched grants even if the
    // hosting interval is longer than the retry delay.
    $q=$db->prepare("SELECT site_id,grant_id FROM music_provider_ops_v1 WHERE access_state='active'
        AND scopes<>'' AND (next_due<=? OR live_pending=1) AND (retry_at IS NULL OR retry_at<=?)
        ORDER BY COALESCE(retry_at,0),COALESCE(next_due,last_seen),site_id LIMIT 12");
    $q->execute([$now,$now]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)sw_ops_attempt($db,$r['site_id'],$r['grant_id'],$now);
}
function sw_ops_views(PDO $db,int $owner,bool $details=false,?int $feedId=null,bool $forAgent=false,?string $question=null):array {
    if($owner<1||!schema_metadata_table_exists($db,'music_provider_ops_receipts_v2'))return [];
    $q=$db->prepare("SELECT * FROM music_provider_ops_v1 WHERE owner_id=? AND access_state IN ('active','pending') ORDER BY offered DESC,site_id");
    $q->execute([$owner]);$out=[];$now=time();
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        try{$site=sw_ops_identify($db,$row,$owner);}catch(MusicProviderV1Exception){continue;}
        $sid=$site['site_id'];$grant=$row['grant_id'];$args=[$sid,$grant];
        if($question!==null&&preg_match('/\b[\w-]+(?:\.[\w-]+)*\.[a-z]{2,}\b/i',$question)){
            $host=preg_quote(parse_url($site['origin'],PHP_URL_HOST),'/');
            if(!preg_match('/(?<![\w.-])'.$host.'(?![\w-]|\.[\w-])/i',$question))continue;
        }
        $ctl=sw_ops_state($row);
        $snap=json_decode($row['snapshot']??'{}',true,10,JSON_THROW_ON_ERROR);
        $settings=json_decode($row['schedule_json']??'null',true);
        $status=sw_ops_status($row,$snap,$now);
        $item=['site_id'=>$sid,'grant'=>$grant,'workspace'=>(int)$site['workspace_id'],'revision'=>(int)$site['revision'],
            'origin'=>$site['origin'],'scopes'=>$row['scopes'],'status'=>$status,'settings'=>$settings,
            'pending'=>(int)($snap['pending']??0),'oldest'=>(int)($snap['oldest']??0),'metrics'=>$snap['metrics']??[],
            'incomplete'=>sw_ops_uncertain($snap,sw_ops_scopes($row['scopes'])),
            'pending_scopes'=>$ctl['pending']??[],'request_seq'=>$ctl['request']??0,'coverage'=>$ctl['coverage']??[],
            'worker'=>$ctl['last_worker']??0,'attempt'=>(int)($snap['metrics']['worker_at']??0),
            'manual'=>(int)($ctl['last_manual']??0),'first'=>(int)($ctl['first_verified']??0),'source'=>$snap['run_source']??'legacy','retry'=>(int)$row['retry_at'],
            'live_pending'=>(bool)$row['live_pending'],'releases'=>array_map(static fn($g)=>array_diff_key($g,['album_source'=>true,'block_set'=>true]),$snap['releases']??[]),
            'content_updated'=>max($ctl['content_times']??[0]),
            'pending_by_scope'=>$snap['pending_by_scope']??[],
            'verified'=>(int)$row['verified_to'],'contact'=>(int)$row['last_seen'],
            'duplicates'=>(int)$row['repeat_count'],'next'=>(int)$row['next_due'],'approved'=>(int)$row['approved'],
            'last_event'=>(int)$row['last_event'],'sequence'=>(int)$row['seq'],'reports'=>[]];
        if($status==='pending'){$out[]=$item;continue;}
        $cases=sw_ops_current_cases($db,$row,$snap,$ctl,$now);
        if(in_array('music',sw_ops_scopes($row['scopes']),true)&&isset($ctl['trend'])){
            $item['album_coverage']=array_intersect_key($ctl['trend'],array_flip(['until','settlement_end','prior_start','recent_start','approved_from','examined','rejected','deferred','verified','rotated','complete','available']));
        }
        $item['source_build']=in_array('health',sw_ops_scopes($row['scopes']),true)&&isset($snap['metrics']['build'])
            &&$snap['metrics']['build']>0&&$snap['metrics']['build']<=281474976710655?sprintf('%012x',$snap['metrics']['build']):null;
        $item['cases']=array_values(array_filter($cases,static fn($case)=>empty($case['uncertain'])&&
            ($status==='stale'||!in_array($case['scope'],$item['incomplete'],true)
                ||($case['kind']==='vinyl_demand'&&$case['state']==='open'&&!empty($case['provisional'])&&!empty($case['hold_question'])))));
        if($forAgent){
            $item['content_times']=$ctl['content_times']??[];
            $item['uncertain']=array_column(array_filter($cases+($ctl['cases']??[]),static fn($c)=>!empty($c['uncertain'])),'key');
            $out[]=$item;continue;
        }
        foreach($item['cases'] as &$signal)unset($signal['block_set'],$signal['intent'],$signal['evidence'],$signal['album_hold'],$signal['album_claims'],$signal['album_title'],$signal['album_artist'],$signal['decision_intent']);
        unset($signal);
        if($details)$item['previous']=array_intersect_key($ctl['last_complete']??[],array_flip($item['incomplete']));
        if(!$row['scopes']){$out[]=$item;continue;}
        $item['recent']=[];
        foreach(sw_ops_scopes($row['scopes']) as $scope){
            $types=SW_OP_EVENTS[$scope];
            if(!$types)continue;
            $where=implode(',',array_fill(0,count($types),'?'));
            $q=$db->prepare("SELECT detail FROM music_provider_ops_events_v1 WHERE site_id=? AND grant_id=? AND event_type IN ($where) ORDER BY occurred DESC,event_id DESC LIMIT 12");
            $q->execute([...$args,...$types]);
            foreach($q as $e)$item['recent'][]=array_intersect_key(json_decode($e['detail'],true),array_flip(['type','at','label','amount','currency']));
        }
        usort($item['recent'],static fn($a,$b)=>$b['at']<=>$a['at']);
        $q=$db->prepare('SELECT * FROM music_provider_ops_reports_v1 WHERE site_id=? AND grant_id=? ORDER BY sent DESC,report_key DESC LIMIT 9');
        $q->execute($args);
        $reports=$q->fetchAll(PDO::FETCH_ASSOC);
        // Reserve the live card separately so it never displaces a scheduled period.
        $hasLive=in_array('live',array_column($reports,'report_key'),true);
        if(!$hasLive)$reports=array_slice($reports,0,8);
        if($feedId&&$settings['live']&&!$hasLive){
            $q=$db->prepare("SELECT * FROM music_provider_ops_reports_v1 WHERE site_id=? AND grant_id=? AND report_key='live'");
            $q->execute($args);if($live=$q->fetch(PDO::FETCH_ASSOC))$reports[]=$live;
        }
        $changes=[];
        if($reports&&($details||$feedId)){
            $keys=implode(',',array_fill(0,count($reports),'?'));
            $q=$db->prepare("SELECT report_key,MAX(changed) AS updated,COUNT(DISTINCT seq) AS revisions FROM music_provider_ops_changes_v2
                WHERE site_id=? AND grant_id=? AND report_key IN ($keys) GROUP BY report_key");
            $q->execute([...$args,...array_column($reports,'report_key')]);
            foreach($q as $change)$changes[$change['report_key']]=$change;
        }
        $windows=[];
        if($details||$feedId)foreach($reports as $report){
            if($report['report_key']==='live'||($feedId&&(int)$report['conversation_id']!==$feedId))continue;
            $windows[$report['report_key']]=[(int)$report['window_start'],(int)$report['window_end'],(int)$report['sent']];
        }
        $periods=sw_ops_periods($db,$row,$windows);
        foreach($reports as $report){
            $live=$report['report_key']==='live';
            if(($live&&!$settings['live'])||($feedId&&(int)$report['conversation_id']!==$feedId))continue;
            $info=['id'=>(int)$report['message_id'],'key'=>$report['report_key'],'sent'=>(int)$report['sent'],'due'=>(int)$report['due']];
            if($live)$info['content_updated']=$item['content_updated'];
            if(!$live&&($details||$feedId))$info['period']=$periods[$report['report_key']];
            if(isset($info['period'],$changes[$report['report_key']])){
                $change=$changes[$report['report_key']];
                $info['period']['corrected']=(int)$change['updated'];
                $info['period']['revision']=1+(int)$change['revisions'];
            }
            $item['reports'][]=$info;
        }
        if($details&&$row['last_seen']&&isset($settings['zone'])){
            $local=(new DateTimeImmutable('now',new DateTimeZone($settings['zone'])))->setTime(0,0);
            $item['today']=sw_ops_series($db,$row,$local->getTimestamp(),max($local->getTimestamp(),min($now,$item['verified'])));
            $item['today']['partial']=array_values(array_unique(array_merge($item['today']['partial'],
                $status==='stale'?sw_ops_scopes($row['scopes']):$item['incomplete'])));
        }
        $out[]=$item;
    }
    return $out;
}

function sw_ops_summary(array $site):string {
    $known=$site['metrics'];$counts=[];
    if(!empty($known['archive_pending'])||!empty($known['requests_verified'])){
        $counts[]='order archive incomplete';
        unset($known['open_orders'],$known['production_open']);
    }
    foreach(['hosting_pending','hosting_review','unavailable','open_orders','requests_open','production_open',
        'accounts','hosted','site_errors_24h','pending_migrations','support_open','low_stock','db_ok','storage_ok'] as $key)
        if(isset($known[$key]))$counts[]=str_replace('_',' ',$key).' '.$known[$key];
    $recent=array_column(array_slice($site['recent']??[],0,4),'type');
    $domain=parse_url($site['origin'],PHP_URL_HOST);
    return mb_substr('Stoneward on '.$domain.' · '.$site['status'].' · '.implode(', ',$counts).
        ($recent?' · Recent changes include '.implode(', ',array_map(static fn($k)=>str_replace('_',' ',$k),$recent)):''),0,420);
}
// Project only grants still accessible to this owner. Each historical row
// comes from the original receipt time, never the time the test is opened.
function sw_ops_diagnostics(PDO $db,int $owner,array $test=[]):array {
    $items=[];$runs=(array)($test['runs']??[]);
    if(!empty($test['active']))$runs['running']=$test['active'];
    $windows=$db->prepare("SELECT run_source,COUNT(*) AS batches,SUM(accepted) AS accepted,SUM(duplicates) AS duplicates,
        MAX(pending) AS peak,MAX(received-source_at) AS lag,SUM(CASE WHEN incomplete<>'' THEN 1 ELSE 0 END) AS partials
        FROM music_provider_ops_receipts_v2 WHERE site_id=? AND grant_id=? AND received>=? AND received<? GROUP BY run_source");
    $delays=$db->prepare("SELECT COUNT(*) AS qty, MAX(received-occurred) AS elapsed,
        SUM(CASE WHEN occurred>received THEN 1 ELSE 0 END) AS skew
        FROM music_provider_ops_events_v1 WHERE site_id=? AND grant_id=? AND received>=? AND received<?");
    $sent=$db->prepare("SELECT MAX(sent) FROM music_provider_ops_reports_v1 WHERE site_id=? AND grant_id=? AND sent>=? AND sent<?");
    foreach(sw_ops_views($db,$owner,false,null,true) as $s){
        $pair=[$s['site_id'],$s['grant']];
        $sent->execute([...$pair,0,time()+1]);
        $item=array_intersect_key($s,array_flip(['origin','workspace','status','pending','oldest','verified','contact','duplicates','next','sequence',
            'incomplete','worker','first','manual','content_updated','attempt','approved','source','retry','live_pending','pending_by_scope','coverage','source_build','album_coverage']))
            +['delivery'=>(int)$sent->fetchColumn(),'activity'=>$s['last_event'],'windows'=>[],
              'open_cases'=>count(array_filter($s['cases']??[],static fn($c)=>$c['state']==='open'))];
        foreach($runs as $name=>$run){
            $from=(int)$run['start'];$until=min(time(),(int)$run['end']);
            if($until<=$from||$s['approved']>=$until||!$s['approved'])continue;
            $args=[...$pair,$from,$until];
            $sent->execute($args);
            $window=['mode'=>$run['mode'],'delivery'=>(int)$sent->fetchColumn(),'worker'=>0,'manual'=>0,'legacy'=>0,
                'accepted'=>0,'duplicates'=>0,'peak'=>0,'lag'=>0,'partials'=>0,'joined'=>$s['approved']>$from];
            $window['content_updated']=0;
            foreach($s['content_times']??[] as $at)
                if($at>=$from&&$at<$until)$window['content_updated']=max($window['content_updated'],$at);
            $delays->execute($args);
            $delay=$delays->fetch(PDO::FETCH_ASSOC);
            $window['event_count']=(int)$delay['qty'];
            $window['event_lag']=$delay['elapsed']!==null&&$delay['elapsed']>=0?(int)$delay['elapsed']:null;
            $window['clock_skew']=(int)$delay['skew'];
            $window['accepted_by_source']=['worker'=>0,'manual'=>0,'legacy'=>0];
            $windows->execute($args);
            foreach($windows->fetchAll(PDO::FETCH_ASSOC) as $data){
                $window[$data['run_source']]=(int)$data['batches'];
                $window['accepted_by_source'][$data['run_source']]=(int)$data['accepted'];
                foreach(['accepted','duplicates','partials'] as $key)$window[$key]+=(int)$data[$key];
                foreach(['peak','lag'] as $key)$window[$key]=max($window[$key],(int)$data[$key]);
            }
            $item['windows'][$name]=$window;
        }
        $items[]=$item;
    }
    return $items;
}
function sw_ops_feed(PDO $db,array $user,int $agent,int $cid,string $etag):array {
    if(!has_permission('chat.access',$user)||!has_permission('account.access',$user)||
        (function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null))return [[], ''];
    $owner=(int)$user['id'];$feed=vp3_main_feed_v1($db,$owner,false);
    if(!$feed||$cid!==$feed['conversation_id']||$agent!==$feed['agent_id'])return [[], ''];
    $q=$db->prepare("SELECT o.site_id,o.site_revision,o.workspace_id,o.owner_id,o.grant_id,o.scopes,o.seq,o.schedule_json,o.access_state,o.approved,o.last_seen,o.verified_to,o.snapshot,o.control_json,
        (SELECT MAX(r.message_id) FROM music_provider_ops_reports_v1 r WHERE r.grant_id=o.grant_id AND r.site_id=o.site_id AND r.conversation_id=?) AS newest
        FROM music_provider_ops_v1 o WHERE o.owner_id=? AND o.access_state='active' ORDER BY o.offered DESC,o.site_id");
    $q->execute([$cid,$owner]);$versions=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $snapshot){
        if(!$snapshot['newest'])continue;
        try{sw_ops_identify($db,$snapshot,$owner);}catch(MusicProviderV1Exception){continue;}
        $snapshot['albums']=sw_ops_album_stamp($db,$snapshot);
        $snap=json_decode($snapshot['snapshot']??'{}',true,10,JSON_THROW_ON_ERROR);
        unset($snapshot['snapshot'],$snapshot['control_json']);
        // Only actual transitions invalidate quiet data. Authorization is always live.
        $now=time();$metrics=$snap['metrics']??[];
        $snapshot['status']=sw_ops_status($snapshot,$snap,$now);
        $snapshot['worker_due']=max((int)($snap['last_worker']??0),(int)$snapshot['approved'])<$now-2700;
        $snapshot['renewal_due']=($metrics['credential_expires']??0)<$now+604800;
        $versions[]=$snapshot;
    }
    if(!$versions)return [[], ''];
    $version=hash('sha256',music_provider_v1_json([$cid,$versions]));
    if($version===$etag)return [null,$version];
    $cards=[];
    foreach(sw_ops_views($db,$owner,false,$cid) as $site){
        foreach($site['reports'] as $report){
            $cards[]=['id'=>$report['id'],'origin'=>$site['origin'],'status'=>$site['status'],'verified'=>$site['verified'],
                'summary'=>sw_ops_summary($site),'pending'=>$site['pending'],'period'=>$report['period']??null,
                'signals'=>isset($report['period'])?[]:array_column(array_filter($site['cases'],static fn($c)=>$c['state']==='open'),'summary'),
                'recent'=>isset($report['period'])?[]:array_slice($site['recent'],0,5)];
        }
    }
    return [$cards,$version];
}
function sw_ops_brain(PDO $db,array $user,int $agent,int $cid,string $query):array {
    if(!preg_match('/\b(?:stoneward|stonefellow|connected sites?|pressings?|signups?|vinyl|sales|store orders?|site health|purchases?|refunds?)\b/iu',$query)
        ||!has_permission('account.access',$user)||!has_permission('chat.access',$user)
        ||(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null))return [];
    $owner=(int)$user['id'];$feed=vp3_main_feed_v1($db,$owner,false);
    if(!$feed||$cid!==$feed['conversation_id']||$agent!==$feed['agent_id'])return [];
    $rows=[];
    foreach(sw_ops_views($db,$owner,true,null,false,$query) as $site){
        if($site['status']==='pending'||!$site['scopes'])continue;
        $rows[]=['source'=>'agent-brain:connected-sites:stoneward','title'=>'Stoneward · Site operations',
            'text'=>sw_ops_summary($site).' · Verified through '.($site['verified']?gmdate('c',$site['verified']):'unknown').
            '. Use only approved datasets. Missing and partial periods cannot establish zero activity. Public catalog activity is separate from personal listening. '.
            music_provider_v1_json(['scopes'=>$site['scopes'],'today_to_date'=>$site['today']??null,
                'issues'=>array_slice(array_column($site['cases'],'summary'),0,8),'money_units'=>'minor units grouped by currency','incomplete'=>$site['incomplete']])];
        if(count($rows)>=5)break;
    }
    return $rows;
}
