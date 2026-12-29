<?php
declare(strict_types=1);

/** Only anonymous public play counts, catalog positions and source proofs are
 * projected. The raw playback event and recording never leave the database. */
function sw_album_allowed_v3(PDO $db,array $row,int $until):bool {
    $start=$until-1209600;
    if($row['access_state']!=='active'||!in_array('music',sw_ops_scopes($row['scopes']),true)
        ||empty($row['approved'])||$row['approved']>$start)return false;
    foreach(['tracks','music_provider_sessions_v1','music_provider_selections_v1','music_recordings_v1',
        'artist_catalog_tracks_v181','artist_catalog_albums_v181','albums','music_provider_catalog_map_v1',
        'music_provider_publish_grants_v1'] as $table)if(!schema_metadata_table_exists($db,$table))return false;
    if(!schema_metadata_column_exists($db,'artist_catalog_tracks_v181','album_id')
        ||!schema_metadata_column_exists($db,'music_provider_publish_grants_v1','updated_ms'))return false;
    return true;
}

function sw_album_counts_v3(PDO $db,array $row,int $until,array $keys):array {
    if(!$keys||!sw_album_allowed_v3($db,$row,$until))return [];
    if(count($keys)>128)throw new LogicException('Use a bounded album page.');
    $start=$until-1209600;$in=implode(',',array_fill(0,count($keys),'?'));
    // Count sessions, never distinct people. A new mix, private track or
    // unselected recording cannot contribute stale plays to a different album.
    $q=$db->prepare("SELECT map.source_key,map.native_revision,c.id,
            SUM(CASE WHEN s.created_ms<? THEN 1 ELSE 0 END) AS prior_plays,
            SUM(CASE WHEN s.created_ms>=? THEN 1 ELSE 0 END) AS recent_plays
        FROM music_provider_sessions_v1 s
        JOIN music_provider_publish_grants_v1 g ON g.site_id=s.site_id AND g.site_revision=s.site_revision AND g.enabled=1 AND g.updated_ms<=?
        JOIN music_provider_selections_v1 sel ON sel.site_id=s.site_id AND sel.recording_id=s.recording_id AND sel.selected_ms<=?
        JOIN music_recordings_v1 r ON r.recording_id=s.recording_id AND r.workspace_id=s.workspace_id
            AND r.catalog_track_id=s.catalog_track_id AND r.archived_at IS NULL AND r.current_asset_id=s.asset_id AND r.revision=s.metadata_revision
        JOIN artist_catalog_tracks_v181 c ON c.id=r.catalog_track_id AND c.workspace_id=r.workspace_id
        JOIN tracks b ON b.id=c.source_track_id AND b.workspace_id=c.workspace_id AND b.is_published=1 AND b.visibility='public'
        JOIN music_provider_catalog_map_v1 map ON map.catalog_id=c.album_id AND map.workspace_id=c.workspace_id AND map.site_id=s.site_id AND map.kind='album'
        JOIN artist_catalog_albums_v181 a ON a.id=map.catalog_id AND a.workspace_id=map.workspace_id
        WHERE s.site_id=? AND s.site_revision=? AND s.workspace_id=? AND s.created_ms>=? AND s.created_ms<?
            AND s.listen_class='public_anonymous_unclassified' AND s.started_ms IS NOT NULL AND s.accepted_played_ms>=10000
            AND s.state<>'revoked' AND s.clipped=0 AND s.muted_seen=0 AND s.loop_seen=0 AND s.expires_ms<=?
            AND c.visibility='public' AND c.is_published=1 AND a.visibility='public' AND a.is_published=1
            AND COALESCE(a.release_date,a.created_at)<?
        AND map.source_key IN ($in)
        GROUP BY map.source_key,map.native_revision,c.id ORDER BY map.source_key,c.id");
    $mid=($until-604800)*1000;
    $q->execute([$mid,$mid,$start*1000,$start*1000,$row['site_id'],$row['site_revision'],$row['workspace_id'],
        $start*1000,$until*1000,($until+86400)*1000,gmdate('Y-m-d',$start),...$keys]);
    $groups=[];
    while($r=$q->fetch(PDO::FETCH_ASSOC)){
        $source=$r['source_key'];
        $groups[$source]??=['source'=>$source,'stamp'=>$r['native_revision'],'prior'=>0,'current'=>0,'until'=>$until,
            'gains'=>0,'losses'=>0,'rising'=>0,'falling'=>0,'total_tracks'=>0,'tracks'=>[]];
        $a=&$groups[$source];
        $prior=(int)$r['prior_plays'];$current=(int)$r['recent_plays'];$delta=$current-$prior;
        $a['prior']+=$prior;$a['current']+=$current;$a['total_tracks']++;
        if($delta>0){$a['gains']+=$delta;$a['rising']++;}
        if($delta<0){$a['losses']-=$delta;$a['falling']++;}
        // Keep a bounded breakdown. Full totals and a digest include every track.
        $track=[(int)$r['id'],$prior,$current];
        $a['breakdown']=hash('sha256',($a['breakdown']??'').json_encode($track,JSON_THROW_ON_ERROR));
        if(count($a['tracks'])<32)$a['tracks'][]=$track;
        unset($a);
    }
    return $groups;
}

function sw_album_qualifies_v3(array $t):bool {
    return $t['prior']>=5&&$t['current']>=2*$t['prior']&&$t['current']-$t['prior']>=10;
}

function sw_album_key_v3(array $row,string $source):string {
    return hash('sha256',implode('|',[$row['site_id'],$row['grant_id'],'album_trend','trend.'.$source]));
}

/** Keyset pages advance by stable source key. Count changes never rewind the
 * cursor. Invalid bindings cannot spend an admission slot. Never resolve an
 * omitted, remapped or withdrawn case solely because it is absent. */
function sw_album_scan_v3(PDO $db,array $row,int $until,array $last):array {
    $prior=($last['until']??0)===$until?$last:[];
    $scan=['until'=>$until,'settlement_end'=>$until+86400,'prior_start'=>$until-1209600,
        'recent_start'=>$until-604800,'approved_from'=>(int)($row['approved']??0),'items'=>[],'cursor'=>'','examined'=>0,'rejected'=>0,'deferred'=>0,'verified'=>0,
        'complete'=>false,'below'=>[],'available'=>false];
    if(!sw_album_allowed_v3($db,$row,$until))return $scan;
    $scan['available']=true;
    // A period change carries only progress, never yesterday's evidence.
    // Continue after the last key and wrap exactly once to recheck the head.
    $cursor=$last['cursor']??'';
    $pivot=$prior?($prior['pivot']??''):$cursor;
    if($pivot!=='')$scan['pivot']=$pivot;
    if($cursor!==''&&$prior)foreach(['examined','rejected','verified'] as $k)$scan[$k]=(int)($prior[$k]??0);
    $keep=array_column($prior['items']??[],null,'source');
    $where=" FROM music_provider_catalog_map_v1 WHERE site_id=? AND workspace_id=? AND kind='album'";
    $read=static function(string $after,string $through,int $limit=129)use($db,$row,$where):array {
        $sql="SELECT source_key".$where." AND source_key>?";
        $args=[$row['site_id'],$row['workspace_id'],$after];
        if($through!==''){$sql.=' AND source_key<=?';$args[]=$through;}
        $q=$db->prepare($sql." ORDER BY source_key LIMIT ".$limit);
        $q->execute($args);
        return $q->fetchAll(PDO::FETCH_COLUMN);
    };
    $wrapped=$pivot!==''&&strcmp($cursor,$pivot)<=0&&!empty($prior['wrapped']);
    $page=$read($cursor,$wrapped?$pivot:'');
    if($pivot!==''&&!$wrapped&&count($page)<129)
        $page=array_merge($page,$read('',$pivot,129-count($page)));
    $keys=array_slice($page,0,128);
    $counts=sw_album_counts_v3($db,$row,$until,$keys);
    $valid=sw_ops_verified_albums($db,$row,['album_trends'=>array_values($counts)]);
    $admitted=0;$advanced=0;
    foreach($keys as $key){
        $t=$counts[$key]??null;$binding=$valid['trend.'.$key]['binding']??null;
        $current=$t&&$binding&&preg_match('/^[a-f0-9]{64}$/D',$key);
        $qualifies=$current&&sw_album_qualifies_v3($t);
        if($qualifies&&$admitted>=16)break;
        ++$advanced;++$scan['examined'];$scan['cursor']=$key;
        if(!$qualifies){
            ++$scan['rejected'];
            if($current)$scan['below'][sw_album_key_v3($row,$key)]=
                array_intersect_key($t,array_flip(['source','stamp','until','breakdown']))+compact('binding');
            unset($keep[$key]);
            continue;
        }
        ++$scan['verified'];++$admitted;
        unset($keep[$key]);$keep[$key]=$t+compact('binding');
    }
    if($advanced===count($page)){
        $scan['complete']=true;$scan['cursor']='';
        unset($scan['pivot']);
    }else{
        $args=[$row['site_id'],$row['workspace_id'],$scan['cursor']];
        $filter=" AND source_key>?";
        if($pivot!==''){
            $wrapped=strcmp($scan['cursor'],$pivot)<=0;
            $scan['wrapped']=$wrapped;
            $filter=$wrapped?" AND source_key>? AND source_key<=?":" AND (source_key>? OR source_key<=?)";
            $args[]=$pivot;
        }
        $n=$db->prepare("SELECT COUNT(*)".$where.$filter);
        $n->execute($args);
        $scan['deferred']=(int)$n->fetchColumn();
    }
    // Rotation limits active storage, never the set of eligible sources scanned.
    // Eviction does not prove recovery or close a case.
    $scan['rotated']=max(0,count($keep)-128);
    $scan['items']=array_values(array_slice($keep,-128,null,true));
    return $scan;
}

function sw_ops_album_trends(PDO $db,array $row,int $until):array {
    return sw_album_scan_v3($db,$row,$until,[])['items'];
}

/** Reuse the exact half-open windows for each authorized site-level measure. */
function sw_album_business_v3(PDO $db,array $row,array $snap,array $coverage,int $until):array {
    $scopes=sw_ops_scopes($row['scopes']);
    $usable=array_diff(array_intersect(['audience','store'],$scopes),sw_ops_uncertain($snap,$scopes));
    $facts=[];
    if(!$usable)return [];
    $windows=sw_ops_periods($db,['scopes'=>implode(',',$usable),'site_id'=>$row['site_id'],'grant_id'=>$row['grant_id'],
        'control_json'=>music_provider_v1_json(compact('coverage'))],[
            'prior'=>[$until-1209600,$until-604800,0],'recent'=>[$until-604800,$until,0]]);
    foreach($usable as $scope){
        if(in_array($scope,$windows['prior']['partial'],true)||in_array($scope,$windows['recent']['partial'],true))continue;
        foreach($windows as $when=>$period){
            if($scope==='audience'){
                $facts[$scope][$when]=['signup'=>$period['counts']['signup']??0,'activation'=>$period['counts']['paid_activation']??0];
            }else{
                $facts[$scope][$when]=['purchase'=>$period['counts']['purchase']??0,'refund'=>$period['counts']['refund']??0,
                    'amounts'=>$period['money']];
            }
        }
    }
    return $facts;
}

/** Role-specific proofs. Rebuilding the scope list on every read prevents a
 * still-authorized vinyl reviewer from seeing a removed store conclusion. */
function sw_album_insight_v3(array $row,array $snap,array $t):array {
    $allowed=array_diff(sw_ops_scopes($row['scopes']),sw_ops_uncertain($snap,sw_ops_scopes($row['scopes'])));
    $claims=[];$proofs=[];$details=[];$holds=[];
    $source=$t['source'];$period=$t['until'];
    $identity=[$row['site_id'],$row['grant_id'],$row['site_revision']??0,$source,$t['binding'],$period];
    $proof=static fn(string $scope,array $evidence):string=>hash('sha256',music_provider_v1_json([$identity,$scope,$evidence]));
    $proofs['media']=$proof('music',[$t['breakdown'],$t['stamp']]);
    $details[]=$t['rising'].' tracks gained '.$t['gains'].' plays, '.$t['falling'].' lost '.$t['losses'].'.';
    $facts=$snap['album_business']??[];
    $extra=$snap['album_v3']??[];
    if(($extra['until']??null)!==$period)$extra=[];
    $can=static fn(string $scope):bool=>in_array($scope,$allowed,true);
    if($can('audience')&&isset($facts['audience'])){
        $b=$facts['audience'];$claims['audience']=$b;
        $details[]='Sitewide self-signups '.$b['prior']['signup'].' → '.$b['recent']['signup'].'.';
    }
    if($can('store')&&isset($facts['store'])){
        $b=$facts['store'];$claims['store']=$b;
        $details[]='Sitewide purchases '.$b['prior']['purchase'].' → '.$b['recent']['purchase'].'.';
    }
    $saleState='not_authorized';
    if($can('vinyl')){
        $localized=0;
        foreach($snap['releases']??[] as $g){
            if(isset($g['album_source']))$localized+=(int)$g['blocked'];
            if(($g['album_source']??null)!==$source)continue;
            $claims['vinyl']=array_intersect_key($g,array_flip(['open','paid','blocked','block_set']));
            $details[]=$g['open'].' open pressing requests, '.$g['blocked'].' blocked lines.';
        }
        $blocked=(int)($snap['metrics']['paid_blocked']??$localized);
        if(!empty($claims['vinyl']['blocked']))$holds[]='paid pressing';
        elseif($blocked!==$localized)$holds[]='unattributed pressing issue';
        elseif(!empty($snap['metrics']['releases_omitted'])&&$blocked)$holds[]='incomplete pressing coverage';
    }elseif(in_array('vinyl',sw_ops_scopes($row['scopes']),true))$holds[]='incomplete pressing coverage';
    if(!empty($snap['fulfillment_hold']))$holds[]='shared fulfillment';
    if($can('store')&&$can('vinyl')){
        $saleState=$extra?($snap['sales_status'][$source]??($extra['sales_page']['omitted'][$source]??'not_on_page')):'unavailable';
        foreach($extra['sales']??[] as $entry){
            if($entry['source']!==$source)continue;
            $claims['sales'][]=$entry;$saleState='complete';
            $details[]=$entry['currency'].' · '.$entry['gross'].' gross archive pressing units, '.($entry['net']===null?'retained units unknown':$entry['net'].' retained').'.';
        }
    }
    if($saleState==='zero'&&isset($claims['vinyl'])&&$claims['vinyl']['paid']===0)
        $details[]='Verified archive · no paid pressing units.';
    elseif(!in_array($saleState,['complete','not_authorized'],true))
        $details[]='Release sales coverage unavailable. No demand change inferred.';
    if($can('store')&&$can('audience')&&isset($extra['attribution'])){
        $a=$extra['attribution'];
        foreach($a['albums'] as $record)if($record['source']===$source){
            $claims['association']=['counts'=>$record,'matched'=>$a['matched'],'unmatched'=>$a['unmatched'],'totals'=>$a['totals']];
            $details[]='Last-listen matches · '.$record['registrations'].' registrations, '.$record['purchases'].' purchases. Association only.';
        }
    }
    if(!empty($snap['playback_hold']))$holds[]='playback';
    $marketing=array_intersect_key($claims,['audience'=>1,'association'=>1]);
    $commerce=array_intersect_key($claims,['store'=>1,'vinyl'=>1,'sales'=>1]);
    if($marketing)$proofs['marketing']=$proof('audience',$marketing);
    if($commerce)$proofs['commerce']=$proof('commerce',[(int)$can('store'),(int)$can('vinyl'),$commerce]);
    $hold=implode(' and ',$holds);
    $details[]=$hold!==''?'Review '.$hold.' before committing.':'Consider a private review of the gaining tracks.';
    $terms=hash('sha256',music_provider_v1_json([$source,$t['binding'],$hold,array_keys($claims),
        array_map(static fn($line)=>[$line['currency'],$line['net']===null?'unallocated':($line['net']?'retained':'refunded')],$claims['sales']??[])]));
    $decision=hash('sha256',music_provider_v1_json(['track_review',$source,$t['binding'],$hold]));
    return ['evidence'=>$proofs,'terms'=>$terms,'decision'=>$decision,'claims'=>$claims,
        'sales_status'=>$saleState,'notes'=>implode(' ',$details),'hold'=>$hold];
}

/** Positive allowlist for the negotiated aggregate extension. Reject all extra
 * fields, including any customer, media, payment or track identifiers. */
function sw_album_validate_v3(array $body,array $scopes):void {
    $v=$body['album_v3'];$until=intdiv((int)($body['through']??0),86400)*86400-86400;
    $usable=array_diff($scopes,sw_ops_uncertain($body,$scopes));
    if(!is_array($v)||($v['version']??null)!==1||($v['until']??null)!==$until||$until<=0
        ||array_diff(['music','store'],$usable)||!empty($body['pending'])||isset($body['requested_scopes'])
        ||count($v)<3||array_diff(array_keys($v),['version','until','sales','attribution','sales_page'])
        ||strlen(music_provider_v1_json($v))>11500)sw_ops_bad();
    $valid=static fn($key)=>is_string($key)&&preg_match('/^[a-f0-9]{64}$/D',$key);
    $number=static fn($n)=>is_int($n)&&$n>=0&&$n<=2147483647;
    if(array_key_exists('sales',$v)){
        if(!in_array('vinyl',$usable,true)||!is_array($v['sales'])||!array_is_list($v['sales'])||count($v['sales'])>48)sw_ops_bad();
        $sum=$seen=[];
        $known=array_column(array_filter($body['releases']??[],static fn($r)=>isset($r['album_source'])),'paid','album_source');
        foreach($v['sales'] as $entry){
            if(!is_array($entry)||count($entry)!==5||!$valid($entry['source']??null)||!$valid($entry['basis']??null)
                ||!$number($entry['gross']??null)||!$entry['gross']||!array_key_exists('net',$entry)
                ||($entry['net']!==null&&(!$number($entry['net'])||$entry['net']>$entry['gross']))
                ||!is_string($entry['currency']??null)||!preg_match('/^[A-Z]{3}$/D',$entry['currency']))sw_ops_bad();
            $source=$entry['source'];$currency=$entry['currency'];
            if(isset($seen[$source][$currency]))sw_ops_bad();
            $seen[$source][$currency]=true;$sum[$source]=($sum[$source]??0)+$entry['gross'];
        }
        foreach($sum as $key=>$n)if(($known[$key]??null)!==$n)sw_ops_bad();
    }
    if(array_key_exists('sales_page',$v)){
        $page=$v['sales_page'];
        if(!in_array('vinyl',$usable,true)||!is_array($page)||count($page)!==2
            ||!$valid($page['manifest']??null)||!is_array($page['omitted']??null))sw_ops_bad();
        $missing=[];
        foreach($body['releases']??[] as $row)if(isset($row['album_source'])&&$row['paid']&&!isset($sum[$row['album_source']]))
            $missing[$row['album_source']]=true;
        foreach($page['omitted'] as $source=>$reason){
            if(!isset($missing[$source])||!in_array($reason,['unverified','limit','oversize'],true))sw_ops_bad();
            unset($missing[$source]);
        }
        if($missing)sw_ops_bad();
    }
    if(!array_key_exists('attribution',$v))return;
    $a=$v['attribution'];
    if(!in_array('audience',$usable,true)||!is_array($a)||count($a)!==4
        ||!is_array($a['albums']??null)||!array_is_list($a['albums'])||count($a['albums'])>32)sw_ops_bad();
    $metrics=['registrations'=>0,'subscriptions'=>0,'purchases'=>0];
    $sum=$metrics;$seen=[];
    foreach(['totals','matched','unmatched'] as $f)if(!is_array($a[$f]??null)||count($a[$f])!==3)sw_ops_bad();
    foreach($a['albums'] as $row){
        if(!is_array($row)||count($row)!==4||!$valid($row['source']??null)||isset($seen[$row['source']]))sw_ops_bad();
        $seen[$row['source']]=true;
        foreach($metrics as $k=>$_){
            if(!$number($row[$k]??null))sw_ops_bad();
            $sum[$k]+=$row[$k];
        }
    }
    foreach($metrics as $k=>$_){
        foreach(['totals','matched','unmatched'] as $f)if(!$number($a[$f][$k]??null))sw_ops_bad();
        if($sum[$k]!==$a['matched'][$k]||$a['totals'][$k]!==$sum[$k]+$a['unmatched'][$k])sw_ops_bad();
    }
}

/** Join only pages from the same grant, cutoff, release inventory and
 * archive proof. Legacy pages are useful individually, never as a cache.
 * Each release is present as a complete group or explicitly unavailable. */
function sw_album_sales_inventory_v1(array &$control,array $snap,array $row,int $until):void {
    $extension=$snap['album_v3']??[];
    $page=$extension['sales_page']??null;
    if(!$page||$extension['until']!==$until||array_diff(['music','store','vinyl'],sw_ops_scopes($row['scopes']))
        ||array_intersect(['music','store','vinyl'],sw_ops_uncertain($snap,sw_ops_scopes($row['scopes'])))){
        unset($control['sale_pages']);return;
    }
    $version=hash('sha256',music_provider_v1_json([$row['site_id'],$row['grant_id'],$row['site_revision'],$until,
        $page['manifest'],$snap['release_set']??$snap['releases']??[]]));
    $cache=$control['sale_pages']??[];
    if(($cache['version']??null)!==$version)$cache=['version'=>$version,'manifest'=>$page['manifest'],'until'=>$until,'rows'=>[]];
    $sales=[];
    foreach($extension['sales']??[] as $sale)$sales[$sale['source']][]=$sale;
    foreach($snap['releases']??[] as $group){
        $id=$group['album_source']??null;
        if(!$id)continue;
        $reason=$page['omitted'][$id]??'';
        if($reason==='limit'&&isset($cache['rows'][$id]['sales']))continue;
        $cache['rows'][$id]=isset($sales[$id])?['sales'=>$sales[$id]]:['status'=>$group['paid']?($reason?:'unverified'):'zero'];
    }
    $cache['rows']=array_slice($cache['rows'],-512,null,true);
    $control['sale_pages']=$cache;
}
