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
        if(($in['action']??'')!==($r['access_state']==='pending'?'approve':'schedule')||
            ($in['scopes']??'')!==$r['scopes']||($in['revision']??0)!==(int)$site['revision'])sw_ops_bad();
        $s=sw_ops_settings($in);
        $next=$s['frequency']==='off'?null:sw_ops_window($s,time(),true)[2];
        $db->prepare("UPDATE music_provider_ops_v1 SET access_state='active',approved=COALESCE(approved,?),schedule_json=?,next_due=? WHERE site_id=? AND grant_id=?")
           ->execute([time(),music_provider_v1_json($s),$next,$sid,$g]);
    });
}
function sw_ops_series(PDO $db,array $r,int $from,int $until):array {
    $q=$db->prepare('SELECT event_type,COUNT(*) FROM music_provider_ops_events_v1 WHERE site_id=? AND grant_id=? AND occurred>=? AND occurred<? GROUP BY event_type');
    $args=[$r['site_id'],$r['grant_id'],$from,$until];$q->execute($args);
    $counts=array_map('intval',$q->fetchAll(PDO::FETCH_KEY_PAIR));
    $q=$db->prepare("SELECT detail FROM music_provider_ops_events_v1 WHERE site_id=? AND grant_id=? AND occurred>=? AND occurred<? AND event_type IN ('purchase','invoice','refund') ORDER BY occurred LIMIT 20001");
    $q->execute($args);$money=[];$n=0;
    while($line=$q->fetchColumn()){
        $e=json_decode($line,true,8,JSON_THROW_ON_ERROR);$k=$e['currency'];
        $money[$k]??=['purchase'=>0,'refund'=>0,'invoice'=>0];
        $money[$k][$e['type']]+=$e['amount'];++$n;
    }
    // Avoid presenting a truncated monetary total as complete.
    $snap=json_decode($r['snapshot']??'{}',true);
    $partial=$snap['incomplete']??[];
    if($n>20000){$partial[]='store';$money=[];}
    if((int)$r['approved']>$from||(int)$r['verified_to']<$until||!empty($snap['pending']))
        $partial=explode(',',$r['scopes']);
    return ['start'=>$from,'end'=>$until,'counts'=>$counts,'money'=>$money,'partial'=>array_values(array_unique($partial))];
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
function sw_ops_deliver(PDO $db,string $id,string $grant,int $now):void {
    music_provider_v1_atomic($db,static function()use($db,$id,$grant,$now){
        $site=music_provider_v1_authorize_site($db,$id,music_provider_v1_now(),true);
        $r=sw_ops_row($db,$id,$grant);
        if(!$r||$r['access_state']!=='active')return;
        $owner=(int)$r['owner_id'];sw_ops_identify($db,$r,$owner);
        $who=music_provider_v1_manager($db,(int)$site['workspace_id'],$owner);
        if(!$who||!has_permission('chat.access',$who)||!has_permission('account.access',$who))return;
        $feed=vp3_main_feed_v1($db,$owner);
        if(!$feed)return;
        $s=json_decode($r['schedule_json'],true,8,JSON_THROW_ON_ERROR);
        if($s['live']&&$r['last_seen'])sw_ops_marker($db,$r,$feed,'live',[(int)$r['approved'],0,$now],$now);
        $due=(int)$r['next_due'];
        if(!$due||$due>$now||$s['frequency']==='off')return;
        // Replay one missed window per invocation. A later receipt corrects
        // that same report on read without emitting a second chat record.
        $window=sw_ops_window($s,$due);
        sw_ops_marker($db,$r,$feed,$s['frequency'].'-'.$window[0].'-'.$window[1],$window,$now);
        $db->prepare('UPDATE music_provider_ops_v1 SET next_due=? WHERE site_id=? AND grant_id=?')
            ->execute([sw_ops_window($s,$due,true)[2],$id,$grant]);
    });
}
function sw_ops_worker(PDO $db):void {
    if($db->inTransaction()||!schema_metadata_table_exists($db,'music_provider_ops_v1'))return;
    $now=time();
    $q=$db->prepare("SELECT site_id,grant_id FROM music_provider_ops_v1 WHERE access_state='active' AND next_due<=? ORDER BY next_due LIMIT 12");
    $q->execute([$now]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
        try{sw_ops_deliver($db,$r['site_id'],$r['grant_id'],$now);}
        catch(MusicProviderV1Exception $e){
            if($e->httpStatus===403)$db->prepare("UPDATE music_provider_ops_v1 SET next_due=NULL WHERE site_id=? AND grant_id=? AND access_state='active'")->execute([$r['site_id'],$r['grant_id']]);
        }catch(Throwable){error_log('Stoneward report delivery will retry.');}
    }
}
function sw_ops_views(PDO $db,int $owner,bool $details=false,?int $feedId=null):array {
    if($owner<1||!schema_metadata_table_exists($db,'music_provider_ops_v1'))return [];
    $q=$db->prepare("SELECT * FROM music_provider_ops_v1 WHERE owner_id=? AND access_state IN ('active','pending') ORDER BY offered DESC LIMIT 50");
    $q->execute([$owner]);$out=[];$now=time();
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        try{$site=sw_ops_identify($db,$row,$owner);}catch(MusicProviderV1Exception){continue;}
        $sid=$site['site_id'];$grant=$row['grant_id'];$args=[$sid,$grant];
        $snap=json_decode($row['snapshot']??'{}',true,10,JSON_THROW_ON_ERROR);
        $settings=json_decode($row['schedule_json']??'null',true);
        $status=match(true){
            $row['access_state']==='pending'=>'pending',
            !$row['last_seen']=>'awaiting',
            min((int)$row['last_seen'],(int)$row['verified_to'])<$now-2100=>'stale',
            !empty($snap['incomplete'])||!empty($snap['pending'])=>'partial',
            default=>'current'
        };
        $item=['site_id'=>$sid,'grant'=>$grant,'workspace'=>(int)$site['workspace_id'],'revision'=>(int)$site['revision'],
            'origin'=>$site['origin'],'scopes'=>$row['scopes'],'status'=>$status,'settings'=>$settings,
            'pending'=>(int)($snap['pending']??0),'oldest'=>(int)($snap['oldest']??0),'metrics'=>$snap['metrics']??[],
            'incomplete'=>$snap['incomplete']??[],'verified'=>(int)$row['verified_to'],'contact'=>(int)$row['last_seen'],
            'duplicates'=>(int)$row['repeat_count'],'next'=>(int)$row['next_due'],'approved'=>(int)$row['approved'],
            'last_event'=>(int)$row['last_event'],'sequence'=>(int)$row['seq'],'reports'=>[]];
        if($status==='pending'){$out[]=$item;continue;}
        $q=$db->prepare('SELECT event_type,occurred,detail FROM music_provider_ops_events_v1 WHERE site_id=? AND grant_id=? ORDER BY occurred DESC,event_id DESC LIMIT 12');
        $q->execute($args);
        $item['recent']=[];
        foreach($q as $e)$item['recent'][]=array_intersect_key(json_decode($e['detail'],true),array_flip(['type','at','label','amount','currency']));
        $q=$db->prepare('SELECT * FROM music_provider_ops_reports_v1 WHERE site_id=? AND grant_id=? ORDER BY sent DESC LIMIT 8');
        $q->execute($args);
        $reports=$q->fetchAll(PDO::FETCH_ASSOC);
        if($feedId&&$settings['live']&&!in_array('live',array_column($reports,'report_key'),true)){
            $q=$db->prepare("SELECT * FROM music_provider_ops_reports_v1 WHERE site_id=? AND grant_id=? AND report_key='live'");
            $q->execute($args);if($live=$q->fetch(PDO::FETCH_ASSOC))$reports[]=$live;
        }
        foreach($reports as $report){
            $live=$report['report_key']==='live';
            if(($live&&!$settings['live'])||($feedId&&(int)$report['conversation_id']!==$feedId))continue;
            $info=['id'=>(int)$report['message_id'],'key'=>$report['report_key'],'sent'=>(int)$report['sent'],'due'=>(int)$report['due']];
            if(!$live&&($details||$feedId))$info['period']=sw_ops_series($db,$row,(int)$report['window_start'],(int)$report['window_end']);
            $item['reports'][]=$info;
        }
        if($details&&$row['last_seen']){
            $local=(new DateTimeImmutable('now',new DateTimeZone($settings['zone'])))->setTime(0,0);
            $item['today']=sw_ops_series($db,$row,$local->getTimestamp(),$now+1);
            $item['today']['partial']=array_values(array_unique(array_merge(
                $item['approved']>$local->getTimestamp()||$item['pending']||$status==='stale'?explode(',',$row['scopes']):$item['incomplete'],
                empty($item['today']['money'])&&array_sum(array_intersect_key($item['today']['counts'],array_flip(['purchase','invoice','refund'])))>0?['store']:[]
            )));
        }
        $out[]=$item;
    }
    return $out;
}

function sw_ops_summary(array $site):string {
    $known=$site['metrics'];$counts=[];
    foreach(['hosting_pending','hosting_review','unavailable','open_orders','requests_open','production_open',
        'accounts','hosted','site_errors_24h','pending_migrations','support_open','low_stock','db_ok','storage_ok'] as $key)
        if(isset($known[$key]))$counts[]=str_replace('_',' ',$key).' '.$known[$key];
    $recent=array_column(array_slice($site['recent']??[],0,4),'type');
    $domain=parse_url($site['origin'],PHP_URL_HOST);
    return mb_substr('Stoneward on '.$domain.' · '.$site['status'].' · '.implode(', ',$counts).
        ($recent?' · Recent changes include '.implode(', ',array_map(static fn($k)=>str_replace('_',' ',$k),$recent)):''),0,420);
}
function sw_ops_diagnostics(PDO $db,int $owner):array {
    $items=[];
    foreach(sw_ops_views($db,$owner) as $s){
        $items[]=array_intersect_key($s,array_flip(['origin','status','pending','oldest','verified','contact','duplicates','next','sequence','incomplete']))
            +['delivery'=>$s['reports'][0]['sent']??0,'activity'=>$s['last_event']];
    }
    return $items;
}
function sw_ops_feed(PDO $db,array $user,int $agent,int $cid,string $etag):array {
    if(!has_permission('chat.access',$user)||!has_permission('account.access',$user)||
        (function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null))return [[], ''];
    $owner=(int)$user['id'];$feed=vp3_main_feed_v1($db,$owner,false);
    if(!$feed||$cid!==$feed['conversation_id']||$agent!==$feed['agent_id'])return [[], ''];
    $q=$db->prepare("SELECT o.site_id,o.site_revision,o.workspace_id,o.owner_id,o.grant_id,o.seq,o.schedule_json,o.last_seen,o.verified_to,
        (SELECT MAX(r.message_id) FROM music_provider_ops_reports_v1 r WHERE r.grant_id=o.grant_id AND r.site_id=o.site_id AND r.conversation_id=?) AS newest
        FROM music_provider_ops_v1 o WHERE o.owner_id=? AND o.access_state='active' ORDER BY o.offered DESC LIMIT 50");
    $q->execute([$cid,$owner]);$versions=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $snapshot){
        if(!$snapshot['newest'])continue;
        try{sw_ops_identify($db,$snapshot,$owner);}catch(MusicProviderV1Exception){continue;}
        $versions[]=$snapshot;
    }
    if(!$versions)return [[], ''];
    $version=hash('sha256',music_provider_v1_json([$cid,$versions,intdiv(time(),60)]));
    if($version===$etag)return [null,$version];
    $cards=[];
    foreach(sw_ops_views($db,$owner,false,$cid) as $site){
        foreach($site['reports'] as $report){
            $cards[]=['id'=>$report['id'],'origin'=>$site['origin'],'status'=>$site['status'],'verified'=>$site['verified'],
                'summary'=>sw_ops_summary($site),'pending'=>$site['pending'],'period'=>$report['period']??null,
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
    foreach(sw_ops_views($db,$owner,true) as $site){
        if($site['status']==='pending')continue;
        $rows[]=['source'=>'agent-brain:connected-sites:stoneward','title'=>'Stoneward · Site operations',
            'text'=>sw_ops_summary($site).' · Verified through '.($site['verified']?gmdate('c',$site['verified']):'unknown').
            '. Use only approved datasets. Missing and partial periods cannot establish zero activity. Public catalog activity is separate from personal listening. '.
            music_provider_v1_json(['scopes'=>$site['scopes'],'today_to_date'=>$site['today']??null,
                'money_units'=>'minor units grouped by currency','incomplete'=>$site['incomplete']])];
        if(count($rows)>=5)break;
    }
    return $rows;
}
