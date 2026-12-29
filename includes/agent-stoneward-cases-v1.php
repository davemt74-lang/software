<?php
declare(strict_types=1);

require_once __DIR__.'/main-feed-v1.php';

/** Wake only this owner's private Main Feed. A wake is never a delivery or permission grant. */
function sw_ops_wake(PDO $db,int $owner):void
{
    if($owner<1||$db->inTransaction())return;
    try{
        if(!schema_metadata_table_exists($db,'agent_memory_items'))return;
        $feed=vp3_main_feed_v1($db,$owner,false);
        if(!$feed)return;
        require_once __DIR__.'/agent-coordination-source-change-v1.php';
        vp3_coordination_source_changed_v1($db,$owner,$feed['agent_id'],true);
    }catch(Throwable $error){
        // A committed ingestion must not be replayed when the optional worker cannot wake.
        if(function_exists('agent_runtime_v125_trace'))agent_runtime_v125_trace('initiative.site_wake_unavailable',['error_class'=>get_class($error)]);
    }
}

/** Fixed policy vocabulary. No customer, site URL, payment, publishing or playback authority is delegated. */
const VP3_SITE_CASES_V1=[
    'vinyl_blocked'=>['vinyl','commerce','Vinyl production blocker','high','Check the hold and the latest production stage before promising a date.'],
    'vinyl_demand'=>['vinyl','marketing','Vinyl requests','normal','Compare verified requests with available fulfillment capacity. A request is not a sale.'],
    'purchases'=>['store','commerce','Purchase activity','normal','Compare verified purchases by currency. Keep invoices and refunds separate.'],
    'membership'=>['audience','marketing','Membership activity','normal','Review verified subscription changes against complete periods.'],
    'commerce_review'=>['store','commerce','Store review','high','Reconcile the affected store records. Keep orders, invoices and paid sales separate.'],
    'playback'=>['music','media','Playback availability','high','Verify the affected public streams without starting playback or changing recordings.'],
    'hosting'=>['music','media','Catalog hosting','normal','Compare hosted copies with the verified catalog before relying on VP3 streaming.'],
    'audience'=>['audience','marketing','Audience activity','normal','Compare verified signups with prior complete periods. Do not infer revenue or contact fans.'],
    'health'=>['health',null,'Installation health','high','Check the latest site diagnostics and reporting freshness before relying on totals.'],
];

/** The caller established the private principal. Recheck its exact feed and background policy on every read. */
function vp3_site_case_views_v1(PDO $db,array $user,int $agent,int $cid):array
{
    if(!schema_metadata_table_exists($db,'music_provider_ops_v1'))return [];
    require_once __DIR__.'/connected-sites-reports-v1.php';
    require_once __DIR__.'/agent-specialist-runtime-v1.php';
    $owner=vp3_connected_sites_report_owner_v1($user);
    // Most accounts have no active operations grants. Avoid repeated feed and
    // entitlement lookups for those accounts during ordinary worker passes.
    $active=$db->prepare("SELECT 1 FROM music_provider_ops_v1 WHERE owner_id=? AND access_state='active' LIMIT 1");
    $active->execute([$owner]);
    if(!$active->fetchColumn())return [];
    $feed=vp3_main_feed_v1($db,$owner,false);
    if(!$feed||$feed['agent_id']!==$agent||$feed['conversation_id']!==$cid
        ||!vp3_specialist_runtime_access_v1($db,$user,'connected-sites',true)['allowed'])return [];
    require_once __DIR__.'/stoneward-operations-v1.php';
    return sw_ops_views($db,$owner,false,null,true);
}

/** Partial coverage in one dataset never promotes it or hides an independently verified dataset. */
function vp3_site_cases_v1(array $site):array
{
    if(!in_array($site['status'],['current','partial','stale'],true))return [];
    $scopes=explode(',',$site['scopes']);
    $out=[];
    foreach($site['cases']??[] as $case){
        $kind=$case['kind']??'';
        $rule=VP3_SITE_CASES_V1[$kind]??null;
        if(!$rule||!empty($case['uncertain'])||($case['scope']??null)!==$rule[0]||!in_array($rule[0],$scopes,true)
            ||($site['status']==='stale'&&$kind!=='health')
            ||(in_array($rule[0],$site['incomplete'],true)&&!($site['status']==='stale'&&$kind==='health'))
            ||!in_array($case['state']??null,['open','resolved'],true)
            ||!preg_match('/^[a-f0-9]{64}$/D',$case['key']??'')
            ||!preg_match('/^[a-f0-9]{64}$/D',$case['revision']??''))continue;
        $out[$case['key']]=$case;
    }
    return $out;
}

function vp3_site_case_sources_v1(array $sites,?array $refs,string &$coverage):array
{
    $items=$origins=[];
    foreach(vp3_site_case_groups_v1($sites,'connected-sites') as $kind=>$versions)
        $origins[$kind]=vp3_site_case_origin_v1($kind,$versions);
    $selected=static fn(string $key):bool=>$refs===null||in_array($key,$refs,true)||isset($refs[$key])
        ||in_array('connected-sites:'.$key,$refs,true)||isset($refs['connected-sites:'.$key]);
    foreach($sites as $site){
        if($site['status']==='pending')continue;
        if($site['status']!=='current'||$coverage==='unavailable')$coverage='limited';
        elseif($coverage==='unconfigured')$coverage='ready';
        // Retain compatibility with a previous snapshot reader during an in-place upgrade.
        if(!isset($site['cases'])&&$site['status']==='current'){
            $key=hash('sha256','stoneward|'.$site['site_id'].'|'.$site['grant']);
            if(!$selected($key))continue;
            $ref='connected-sites:'.$key;
            $summary=sw_ops_summary($site);
            $items[$ref]=vp3_coordination_source_item_v1($ref,'connected-sites','Stoneward site activity',
                $summary,'Review Site operations in Connected Sites.','','','open','normal',
                ['stoneward_activity',$site['grant'],$site['last_event'],$summary])+['trigger'=>'stoneward_activity'];
            continue;
        }
        foreach(vp3_site_cases_v1($site) as $key=>$case){
            if(!$selected($key))continue;
            [, ,$title,$priority,$check]=VP3_SITE_CASES_V1[$case['kind']];
            $resolved=$case['state']==='resolved';
            $held=!empty($case['hold_question']);
            $question=$case['question']??match($case['kind']){
                'vinyl_blocked'=>'Should I check the fulfillment stage and outstanding paid pressing lines?',
                'vinyl_demand'=>'Would you like me to compare open requests with verified production capacity?',
                'playback'=>'Should I compare playback starts, failures and stalls against the previous complete window?',
                'hosting'=>'Should I check which hosted copies still need verification?',
                'audience'=>'Would you like a comparison with the previous complete signup period?',
                'membership'=>'Should I compare activations and cancellations with the previous period?',
                'purchases'=>'Would you like a purchase comparison by currency?',
                'commerce_review'=>'Should I reconcile the affected store records before you decide?',
                default=>'Should I check the last scheduled worker run and reporting coverage?',
            };
            $episode=$case['episode']??null;
            if(!is_string($episode)||!preg_match('/^[a-f0-9]{64}$/D',$episode))$episode=$case['revision'];
            $ref='connected-sites:'.$key;
            $items[$ref]=vp3_coordination_source_item_v1($ref,'connected-sites','Stoneward · '.$title.($resolved?' · Resolved':''),
                $case['summary'],$resolved?'The issue has cleared. Retire the previous follow-up.':$check,
                $resolved||$held?'':$question, '',
                $case['state'],$resolved?'normal':$priority,[$case['kind'],$case['state'],$case['revision'],$episode,$held])
                +['trigger'=>'stoneward_activity','history_only'=>$resolved,'site_case'=>true,'site_episode'=>$episode,
                    'hold_question'=>$held,'case_ref'=>$origins[$case['kind']]];
        }
    }
    return $items;
}

/** One bounded native receipt per kind covers all its case revisions, including distinct vinyl groups.
 * Different reviewers of this same snapshot must never count as independent corroboration. */
function vp3_site_case_groups_v1(array $sites,string $role):array
{
    $groups=[];
    foreach($sites as $site)foreach(vp3_site_cases_v1($site) as $key=>$case){
        $kind=$case['kind'];
        if($role!=='connected-sites'&&VP3_SITE_CASES_V1[$kind][1]!==$role)continue;
        $groups[$kind][$key]=[$case['state'],$case['revision']];
    }
    ksort($groups);
    foreach($groups as &$versions)ksort($versions);
    return $groups;
}

function vp3_site_case_origin_v1(string $kind,array $versions):string
{
    return hash('sha256',json_encode([$kind,array_keys($versions)],JSON_THROW_ON_ERROR));
}

function vp3_site_case_reports_v1(array $sites,string $role):array
{
    $reports=[];
    foreach(vp3_site_case_groups_v1($sites,$role) as $kind=>$versions){
        $open=count(array_filter($versions,static fn($entry)=>$entry[0]==='open'));
        $record=['specialist'=>$role,'state'=>'ready','connected_review'=>true,'source_kind'=>'stoneward_'.$kind,
            'case_ref'=>vp3_site_case_origin_v1($kind,$versions),'source_revision'=>vp3_role_hash_v3([$kind,$versions]),
            'observed'=>$open?'open_site_case':'resolved_site_case','open_cases'=>$open,'resolved_cases'=>count($versions)-$open,
            'next_check'=>$open?VP3_SITE_CASES_V1[$kind][4]:'Retire the prior follow-up. Recheck only on a new change.'];
        $reports[vp3_role_hash_v3($record)]=$record;
    }
    return $reports;
}

function vp3_site_case_page_v1(PDO $db,array $scope,string $role,array $page):array
{
    $sites=vp3_site_case_views_v1($db,$scope['user'],$scope['agent_id'],$scope['conversation_id']);
    $cases=vp3_site_case_reports_v1($sites,$role);
    if(!$cases)return $page;
    [$state,$reports,$next,$proof]=$page;
    $complete=$state==='unconfigured'||($page[4]??($state==='ready'));
    if($state==='unconfigured')$state='ready';
    if($state==='unavailable')$state='limited';
    if($role==='connected-sites'&&array_diff(array_column($sites,'status'),['current','pending'])){
        $state='limited';$complete=false;
    }
    return [$state,$cases+$reports,$next,[...$proof,...array_keys($cases)],$complete];
}

function vp3_site_loop_views_v1(PDO $db,array $user,array $scope):?array
{
    try{return vp3_site_case_views_v1($db,$user,$scope[1],$scope[2]);}
    catch(Throwable $error){
        if(function_exists('agent_runtime_v125_trace'))agent_runtime_v125_trace('initiative.site_review_failed',['error_class'=>get_class($error)]);
        return null; // A read fault cannot prove a withdrawal.
    }
}

/** Keep grouped native reads for bounded source pages. Split the verified
 * revision into distinct assignments. Never delegate a grant or case data. */
function vp3_site_case_routes_v1(array &$rows,?array $sites):void
{
    if(!isset($rows['connected-sites'])||$sites===null)return;
    $hub=&$rows['connected-sites'];
    $hub['site_scopes']=$hub['site_uncertain']=$hub['site_routes']=[];
    $receipts=static function(array $row):array{
        if(!in_array($row['coverage']??'',['ready','limited'],true))return [];
        $pages=$row['source_pages']??[];
        return $pages?array_flip(end($pages)['keys']):[];
    };
    $checked=[];
    foreach(['connected-sites','commerce','marketing','media'] as $role){
        if(!isset($rows[$role]))continue;
        $keys=$receipts($rows[$role]);
        $reports=vp3_site_case_reports_v1($sites,$role);
        foreach($reports as $digest=>$report){
            $kind=substr($report['source_kind'],strlen('stoneward_'));
            $checked[$role][$kind]=isset($keys[$digest]);
        }
        if(!$reports)continue;
        if($role==='connected-sites'&&array_diff_key($reports,$keys))$hub['site_due']=true;
        if(!array_diff_key($reports,$keys)&&!array_diff_key($keys,$reports)
            &&($role==='connected-sites'||$rows[$role]['found']===count($reports)))$rows[$role]['site_only']=true;
    }
    foreach($sites as $site){
        if($site['status']==='pending')continue;
        $ids=[];
        foreach(explode(',',$site['scopes']) as $scope){
            $id=vp3_role_hash_v3([$site['site_id'],$site['grant'],$scope]);
            $ids[$scope]=$id;
            $hub['site_scopes'][$id]=in_array($scope,$site['incomplete']??[],true)
                ||!in_array($site['status'],['current','partial'],true);
        }
        foreach($site['uncertain']??[] as $key)$hub['site_uncertain'][$key]=true;
        foreach(vp3_site_cases_v1($site) as $key=>$case){
            $kind=$case['kind'];
            [, $peer, ,$priority]=VP3_SITE_CASES_V1[$kind];
            $target=$peer??'ob1';
            $proof=vp3_role_hash_v3([$key,$case['state'],$case['revision']]);
            $covered=!empty($checked['connected-sites'][$kind]);
            $hub['site_routes'][$key]=['peer'=>$target,'proof'=>$proof,'scope'=>$ids[$case['scope']],
                'covered'=>$covered,'verified'=>$covered&&(!$peer||!empty($checked[$peer][$kind])),
                'resolved'=>$case['state']==='resolved','urgent'=>$priority==='high'&&$case['state']==='open'];
        }
    }
}

/** A missing grant or scope ends access immediately. A transient failure,
 * partial dataset, or delayed origin receipt can only suspend an opaque key. */
function vp3_site_case_hold_v1(array $hub,string $key,string $scope):bool
{
    if(!isset($hub['site_scopes']))return true;
    if(!isset($hub['site_scopes'][$scope]))return false;
    $route=$hub['site_routes'][$key]??null;
    if($route)return !$route['covered'];
    return $hub['site_scopes'][$scope]||isset($hub['site_uncertain'][$key]);
}

/** Reconcile prior assignments individually, including after a partial read.
 * The deduplication index survives rotation of the 24-hour diagnostic history.
 * Its contents are opaque and usable only while both role epochs still match. */
function vp3_site_case_dispatch_v1(array &$state,array $rows,int $now):void
{
    $roles=$state['roles'];
    $hub=$rows['connected-sites']??[];
    $known=$state['site_seen']??[];
    foreach($known as $key=>$item){
        $peer=$item['peer'];
        if(!isset($roles['connected-sites'],$roles[$peer])||
            $item['fence']!==vp3_role_hash_v3([$roles['connected-sites']['authority'],$roles[$peer]['authority']])){
            unset($known[$key]);continue;
        }
        if(vp3_site_case_hold_v1($hub,$key,$item['scope']))continue;
        if(($hub['site_routes'][$key]['proof']??null)!==$item['proof'])unset($known[$key]);
    }
    $pending=0;
    foreach($state['exchanges'] as &$x){
        if(!isset($x['site_proof'])||$x['completed'])continue;
        $key=$x['site_key']??'';
        if(($known[$key]['proof']??null)!==$x['site_proof']){
            $x['completed']=$now;$x['outcome']='withdrawn';
            $x['decision_reason']=isset($hub['site_routes'][$key])?'changed_source':'source_missing';
            $x['decision_at']=$now;$x['decision']='blocked';
            unset($x['held_since']);
            continue;
        }
        $reader=$rows[$x['to']]??null;
        if(!$reader||($reader['coverage']??'')==='unavailable'||vp3_site_case_hold_v1($hub,$key,$known[$key]['scope'])){
            $x['held_since']??=$now;
            $x['last_held']=$x['held_since'];
            $x['decision']='watch';$x['decision_at']=$x['held_since'];
            $x['decision_reason']=$reader&&isset($hub['site_scopes'])?'partial_source':'source_missing';
            continue;
        }
        ++$pending;
        if(isset($x['held_since'])){
            unset($x['held_since']);
            $x['decision']='inspect';$x['decision_reason']='peer_input';$x['decision_at']=$now;
            // A read made while the case was hidden is never its receipt.
            $x['baseline']=max($x['baseline'],(int)$rows[$x['to']]['attempt_epoch']);
            $x['resumed_at']=$now;
        }
    }
    unset($x);
    $routes=$hub['site_routes']??[];
    uasort($routes,static fn($a,$b)=>$b['urgent']<=>$a['urgent']);
    $state['site_deferred']=0;
    foreach($routes as $key=>$route){
        $peer=$route['peer'];
        if(isset($known[$key]))continue;
        if(!$route['covered']||!isset($roles[$peer])||($peer!=='ob1'&&!isset($rows[$peer]))||($peer!=='ob1'&&$pending>=40)){
            ++$state['site_deferred'];continue;
        }
        $from=$peer==='ob1'?'connected-sites':'ob1';
        $reason=$route['resolved']?'cleared_source':'changed_source';
        $id=vp3_loop_send_v1($state,$from,$peer,'finding',$reason,$now,1,
            'site:'.$route['proof'].':'.$state['cycles'],(int)($rows[$peer]['attempt_epoch']??0),$route['proof'],$key);
        if($id===null){++$state['site_deferred'];continue;}
        $state['exchanges'][$id]+=['decision'=>'inspect','decision_reason'=>$reason,'decision_at'=>$now,
            'site_resolved'=>$route['resolved']];
        $known[$key]=['proof'=>$route['proof'],'scope'=>$route['scope'],'peer'=>$peer,
            'fence'=>vp3_role_hash_v3([$roles['connected-sites']['authority'],$roles[$peer]['authority']])];
        if($peer!=='ob1')++$pending;
    }
    $state['site_seen']=$known;
}
