<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
require __DIR__.'/fixtures/specialist-soul-v5.php';
require __DIR__.'/fixtures/initiative-scope-ready-v1.php';
require __DIR__.'/fixtures/specialist-controls-v5.php';
require __DIR__.'/fixtures/initiative-live-route-v5.php';
foreach(['agent-loop-v1','agent-specialist-connected-v5','agent-specialist-business-v5','agent-specialist-creative-v5',
    'agent-coordination-sources-v1','agent-coordination-work-v1','agent-top-of-mind-specialists-v1',
    'music-workspace-plugin-v320','music-workspace-resources-v330','stoneward-operations-v1','stoneward-insights-v2'] as $script)
    require_once dirname(__DIR__).'/includes/'.$script.'.php';
if(!function_exists('user_has_role')){
    function user_has_role(string $role,?array $user=null):bool{return $role==='admin'&&($user['id']??0)===1;}
}
vp3_agent_memory_scope_set_current_v410(1,17);
vp3_role_install_v3($pdo);
$policy=vp3_initiative_policy_v1($one,17);
$roles=['connected-sites','commerce','marketing','media'];
foreach($roles as $role)si_edit($role,['enabled'=>true,'activity_mode'=>'proactive']);
$now=time();$sid='cd915f61-cb3b-4396-a05f-b37cf1e69cf7';$grant=str_repeat('c',32);
$pdo->exec("CREATE TABLE agent_main_feeds_v1(owner_user_id INT PRIMARY KEY,conversation_id INT);
    INSERT INTO agent_main_feeds_v1 VALUES(1,170);
    CREATE TABLE artist_workspaces_v181(id INT PRIMARY KEY,artist_user_id INT);
    INSERT INTO artist_workspaces_v181 VALUES(9,1);
    CREATE TABLE music_provider_sites_v1(site_id TEXT PRIMARY KEY,workspace_id INT,creator_user_id INT,revision INT,
       status TEXT,verified_ms INT,created_ms INT,credential_expires_ms INT,origin TEXT);
    INSERT INTO music_provider_sites_v1 VALUES('$sid',9,1,1,'active',1,1,9999999999999,'https://artist.example.test')");
sw_ops_install($pdo);
$scopes='audience,health,music,store,vinyl';
$pdo->exec("INSERT INTO music_provider_ops_v1(site_id,grant_id,instance_id,site_revision,workspace_id,owner_id,access_state,
    scopes,offered,approved,seq,last_seen,verified_to,last_event,schedule_json)
    VALUES('$sid','$grant','$grant',1,9,1,'active','$scopes',$now,$now,4,$now,$now,$now,'{}')");
$snapshot=['metrics'=>['db_ok'=>0,'hosting_review'=>1,'stream_attempts'=>10,'stream_failures'=>4,
    'support_open'=>2,'vinyl_threshold'=>4],'releases'=>[
        ['ref'=>hash('sha256','first'),'open'=>4,'blocked'=>1],
        ['ref'=>hash('sha256','second'),'open'=>6,'blocked'=>2],
        ['ref'=>hash('sha256','third'),'open'=>7,'blocked'=>0]],
    'signups'=>3,'incomplete'=>[],'pending'=>0,'run_source'=>'worker'];
$save=static function(array $snap)use($pdo,$sid,$grant):array{
    $row=sw_ops_row($pdo,$sid,$grant);
    $state=sw_ops_state($row);
    $state['cases']=sw_ops_cases($row,$snap,$state['cases']??[]);
    $pdo->prepare('UPDATE music_provider_ops_v1 SET snapshot=?,control_json=?')
        ->execute([json_encode($snap,JSON_THROW_ON_ERROR),json_encode($state,JSON_THROW_ON_ERROR)]);
    return $state['cases'];
};
$cases=$save($snapshot);
$read=static fn(?array $refs=null)=>vp3_coordination_sources_v1($pdo,$one,$policy,$refs,specialistOnly:'connected-sites');
$view=vp3_site_case_views_v1($pdo,$one,17,170);
scope_check(count($view)===1,'Verified private Main Feed');
$all=$read();
scope_check(count($all['items'])===10&&$all['coverage']['connected-sites']==='ready','Outer coordinator sees separate cases per release');
foreach($all['items'] as $ref=>$item){
    scope_check($read([$ref])['items']===[$ref=>$item]&&vp3_coordination_read_v1($pdo,$one,$policy,[$ref=>$item['revision']])===[$ref=>$item],
        'True outer read and commit proof for '.$item['title']);
}
$eligible=array_filter($all['items'],static fn($item)=>empty($item['hold_question']));$first=reset($eligible);$ref=$first['ref'];
$scope=vp3_agent_activity_scope_v1($pdo,$one,17,170);
$clock=new DateTimeImmutable('now',new DateTimeZone('UTC'));
scope_check(vp3_coordination_connected_sites_sources_v1($pdo,$scope,[$ref],$clock)['items']===[$ref=>$first],'Full prefixed reread');
scope_check(vp3_coordination_item_route_v1([],$first)['action']==='watch'
    &&vp3_coordination_item_route_v1(['rules'=>['connected-sites'=>['stoneward_activity'=>'ask']]],$first)['action']==='ask','Watch default and explicit Ask');
scope_check(!vp3_coordination_sources_v1($pdo,$one,['conversation_id'=>171]+$policy,[$ref])['items']
    &&!vp3_coordination_sources_v1($pdo,$one,vp3_initiative_policy_v1($one,18),[$ref])['items'],'No sibling chat or agent leak');
scope_check(str_contains(vp3_top_of_mind_connected_sites_status_v1($pdo,$scope,$now)['detail'],'Stoneward operations'),'Top of Mind knows the operation feed');
$native=static function(string $role)use($pdo,$one,$policy):array{
    $stamp=vp3_specialist_runtime_stamp_v1(vp3_specialist_runtime_access_v1($pdo,$one,$role,true));
    $reader=match($role){'media'=>'vp3_creative_page_v5','connected-sites'=>'vp3_connected_page_v5',default=>'vp3_business_page_v5'};
    return $reader($pdo,$one,$policy,$role,0,$stamp)[1];
};
$pdo->beginTransaction();
vp3_initiative_owner_lock_v1($pdo,$one);
vp3_specialist_cycle_tick_v1($pdo,$one,$policy,$now-601);
$pdo->commit();
for($i=0;$i<8;$i++){
    $claims=vp3_review_reserve_v2($pdo,$one,$policy);
    if(!$claims)break;
    vp3_review_discover_v2($pdo,$one,$policy,$claims,[]);
}
$scanned=vp3_review_load_v2($pdo,1,17)['specialists'];
scope_check($scanned['connected-sites']['found']===10,'Native receipts do not double count the ten catalog findings');
$coverage=[];
$verified=vp3_connected_reports_v5($pdo,$one,$policy,$coverage)+vp3_business_reports_v5($pdo,$one,$policy,$coverage)
    +vp3_creative_reports_v5($pdo,$one,$policy,$coverage);
$epochs=['ob1'=>'ob1'];$rows=[];
foreach(['connected-sites'=>7,'commerce'=>2,'marketing'=>2,'media'=>2] as $role=>$expected){
    $reports=$native($role);
    scope_check(count($reports)===$expected&&$reports===vp3_site_case_reports_v1($view,$role),$role.' scope-filtered native evidence');
    scope_check(!array_diff_key($reports,$verified),$role.' worker journal confirms exact native receipts');
    $rows[$role]=$scanned[$role];
    $epochs[$role]=$role;
}
$cycle=static function(array $old,array $input,?array $sites,int $at)use($epochs):array{
    vp3_site_case_routes_v1($input,$sites);
    return vp3_loop_reduce_v1($old,[1,17,170,'scope'],$epochs,$input,[],[],$old?'away':'recent',$at,'cron');
};
$links=static fn(array $state)=>array_values(array_filter($state['exchanges'],static fn($x)=>isset($x['site_proof'])&&$x['from']==='ob1'));
$result=vp3_agent_loop_pass_v1($pdo,$one,$policy,time(),'cron');
[, $scopeKey,, $allEpochs]=vp3_loop_scope_v1($pdo,$one,$policy);
$realLoop=vp3_loop_load_v1($pdo,$scopeKey,$allEpochs);
scope_check($result['state']==='complete'&&count($links($realLoop))===9,'Independent worker commits nine distinct scoped requests to three specialists');
if(in_array('--wait-for-worker',$argv,true)){
    $pdo->exec('DELETE FROM agent_activity_state');
    sleep(31);
    for($turn=0;$turn<4;$turn++){
        if($turn)sleep(10);
        vp3_agent_loop_pass_v1($pdo,$one,$policy,time(),'cron');
        $completed=$links(vp3_loop_load_v1($pdo,$scopeKey,$allEpochs));
        if(count($completed)===9&&count(array_filter($completed,static fn($x)=>$x['completed']&&
            in_array($x['outcome'],['changed','unchanged'],true)))===9)break;
    }
    scope_check($turn<4,'All nine live requests complete from current inspection receipts without a Chat heartbeat');
}
$loop=$cycle([],$rows,$view,$now);
scope_check(count($links($loop))===9&&array_sum(array_column($links($loop),'count'))===9,'OB1 routes each covered issue individually');
$retry=$rows;
foreach($roles as $role){
    $retry[$role]['recent_checks']=[['at'=>$now+32]];
    $retry[$role]['attempt_epoch']=$now+31;$retry[$role]['checked_epoch']=$now+32;
}
$retry['commerce']['source_pages'][0]['keys']=[];
$loop=$cycle($loop,$retry,$view,$now+33);
scope_check(count($links($loop))===9&&count(array_filter($links($loop),static fn($x)=>!$x['completed']))===3,'Unrelated read cannot acknowledge the Commerce handoff');
$loop=$cycle($loop,$rows,[],$now+45);
scope_check(in_array('withdrawn',array_column($links($loop),'outcome'),true),'Withdrawal cancels outstanding handoff');
// Same type, same recipient, separate sites. One unavailable scope or delayed
// receipt must never erase another site's pending work or a completed proof.
$A=$view[0];
$A['cases']=array_slice(array_values(array_filter($A['cases'],static fn($item)=>$item['kind']==='vinyl_blocked')),0,1);
$B=$A;
$B['site_id']='cd915f61-cb3b-4396-a05f-b37cf1e69cf8';$B['grant']=str_repeat('d',32);
$B['cases'][0]['key']=hash('sha256','second authorized site');
$B['cases'][0]['revision']=hash('sha256','second revision');
$keyA=$A['cases'][0]['key'];$keyB=$B['cases'][0]['key'];
$checkedRows=static function(array $sites,int $time)use($rows):array{
    $input=$rows;
    foreach($input as $role=>&$row){
        $row['source_pages']=[['offset'=>0,'keys'=>array_keys(vp3_site_case_reports_v1($sites,$role))]];
        $row['recent_checks']=[['at'=>$time]];
        $row['attempt_epoch']=$time-1;$row['checked_epoch']=$time;
    }
    return $input;
};
$byKey=static function(array $state)use($links):array{
    return array_column(array_filter($links($state),static fn($x)=>$x['outcome']!=='withdrawn'),null,'site_key');
};
$trend=$A;
$trend['cases'][0]=['kind'=>'album_trend','scope'=>'music']+$trend['cases'][0];
$other=$B;$other['scopes']='music';$other['cases'][0]=['kind'=>'album_trend','scope'=>'music']+$other['cases'][0];
$projection=[$trend,$other];$origins=[];
foreach($roles as $role){
    $receipt=array_values(vp3_site_case_reports_v1($projection,$role))[0];
    $origins[]=$receipt['case_ref'];
    scope_check($receipt['open_cases']===(in_array($role,['marketing','commerce'],true)?1:2),"$role album grants respected");
}
scope_check(count(array_unique($origins))===1,'Scoped overlaps cannot count as independent evidence');
$audience=vp3_role_hash_v3([$keyA,'marketing']);
$route=$cycle([],$checkedRows($projection,$now),$projection,$now);
scope_check(count($byKey($route))===4&&isset($byKey($route)[$audience]),'One album routes to three permitted peers and one to Media alone');
$projection[0]['incomplete']=['audience'];$projection[0]['status']='partial';
$hold=$cycle($route,$checkedRows($projection,$now+31),$projection,$now+31);
scope_check(isset($byKey($hold)[$audience]['held_since']),'A partial audience archive suspends only its own comparison');
$projection[0]['scopes']='store,music';$projection[0]['incomplete']=[];
$removed=$cycle($hold,$checkedRows($projection,$now+62),$projection,$now+62);
scope_check(!isset($byKey($removed)[$audience])&&count($byKey($removed))===3,'Revoking audience retires Marketing without disturbing the remaining routes');
$both=[$A,$B];
$initial=$cycle([],$checkedRows($both,$now),$both,$now);
$initialLinks=$byKey($initial);
scope_check(count($initialLinks)===2&&$initialLinks[$keyA]['id']!==$initialLinks[$keyB]['id'],
    'Two authorized sites with matching issue types get independent Commerce assignments');
$miss=$cycle($initial,$checkedRows($both,$now+31),null,$now+31);
scope_check(count(array_filter($links($miss),static fn($x)=>!$x['completed']&&$x['held_since']>0))===2,
    'Transient site lookup failure holds both assignments without falsely acknowledging a read');
$part=$both;$part[0]['status']='partial';$part[0]['incomplete']=['vinyl'];$part[0]['cases']=[];
$some=$cycle($miss,$checkedRows($part,$now+62),$part,$now+62);
$some=$cycle($some,$checkedRows($part,$now+93),$part,$now+93);
$pending=$byKey($some);
scope_check(isset($pending[$keyA]['held_since'])&&!$pending[$keyA]['completed']
    &&$pending[$keyB]['completed']===$now+93&&$pending[$keyB]['id']===$initialLinks[$keyB]['id'],
    'Partial order archive keeps its hold while the other grant completes a fresh inspection');
$uncertain=$both;$uncertain[0]['uncertain']=[$keyA];$uncertain[0]['cases']=[];
$held=$cycle($some,$checkedRows($uncertain,$now+124),$uncertain,$now+124);
scope_check(isset($byKey($held)[$keyA]['held_since']),'Missing outcome preserves the pending decision even when the scope itself is current');
$again=$cycle($held,$checkedRows($both,$now+155),$both,$now+155);
scope_check(!isset($byKey($again)[$keyA]['held_since'])&&!$byKey($again)[$keyA]['completed']
    &&$byKey($again)[$keyA]['id']===$initialLinks[$keyA]['id'],'A restored case resumes its original request and requires a later receipt');
$complete=$cycle($again,$checkedRows($both,$now+186),$both,$now+186);
scope_check(count($links($complete))===2&&$byKey($complete)[$keyA]['completed']===$now+186,
    'Verified resumption completes each originating case exactly once');
$revise=$both;$revise[1]['cases'][0]['revision']=hash('sha256','revised paid quantity');
$new=$cycle($initial,$checkedRows($revise,$now+31),$revise,$now+31);
$newLinks=$byKey($new);
scope_check($newLinks[$keyA]['id']===$initialLinks[$keyA]['id']&&$newLinks[$keyA]['completed']===$now+31
    &&$newLinks[$keyB]['id']!==$initialLinks[$keyB]['id']&&count($links($new))===3,
    'Only the case with changed evidence is superseded');
$revoked=$cycle($miss,$checkedRows([$A],$now+62),[$A],$now+62);
scope_check(isset($revoked['site_seen'][$keyA])&&!isset($revoked['site_seen'][$keyB])&&
    $revoked['exchanges'][$initialLinks[$keyB]['id']]['outcome']==='withdrawn',
    'Confirmed grant withdrawal discards its pending proof even after a lookup fault');
$withdraw=$both;$withdraw[1]['scopes']='health,music';
$trimmed=$cycle($miss,$checkedRows($withdraw,$now+62),$withdraw,$now+62);
scope_check(!isset($trimmed['site_seen'][$keyB])&&count($byKey($trimmed))===1,'Scope removal suppresses the case without exposing its old report');
$closed=$both;$closed[0]['cases'][0]['state']='resolved';$closed[0]['cases'][0]['revision']=hash('sha256','verified fulfillment recovery');
$changed=$cycle($complete,$checkedRows($closed,$now+217),$closed,$now+217);
$done=$cycle($changed,$checkedRows($closed,$now+248),$closed,$now+248);
scope_check(count(array_filter($links($done),static fn($x)=>isset($x['recovered_at'])))===1,
    'Only an explicit resolution with a later matching recipient receipt counts as a recovery');
// A separate team-wide issue must never overwrite another role's local decision.
$other=$rows;
$other['media']['found']=0;
$other['media']['evidence']=hash('sha256','cleared');
$other['media']['checked_epoch']=$now+40;
$before=$cycle([],$rows,[],$now);
$competing=vp3_loop_reduce_v1($before,[1,17,170,'scope'],$epochs,$other,
    ['marketing'=>['workload'=>['expired'=>1]]],['commerce'=>['latest'=>78,'waiting'=>1]],'away',$now+40,'timer');
$inbound=array_column(array_filter($competing['exchanges'],static fn($x)=>$x['to']==='ob1'&&$x['at']===$now+40),null,'from');
scope_check($competing['roles']['ob1']['action']==='recover'&&$inbound['media']['decision']==='verify'
    &&$inbound['commerce']['decision']==='coordinate'&&$inbound['commerce']['decision_reason']==='new_report',
    'OB1 keeps a separate disposition for each source while recovering unrelated expired work');
$noCommerce=$checkedRows($both,$now+31);
unset($noCommerce['commerce']);
$noReader=$cycle($initial,$noCommerce,$both,$now+31);
scope_check(count(array_filter($links($noReader),static fn($x)=>isset($x['held_since'])&&!$x['completed']))===2,
    'Unavailable recipient checkpoint cannot cause a withdrawal or a false receipt');
$restored=$cycle($noReader,$checkedRows($both,$now+62),$both,$now+62);
scope_check(!array_filter($links($restored),static fn($x)=>isset($x['held_since'])||$x['completed'])
    &&count(array_filter($links($restored),static fn($x)=>$x['last_held']===$now+31))===2,
    'Restored recipient clears current holds, retains historical time and waits for fresh evidence');
$roster=$readers=$work=[];
foreach(array_keys(vp3_specialist_catalog_v1()) as $n=>$id){
    $roster[$id]=$id;
    $readers[$id]=['coverage'=>'ready','stamp'=>['id'=>$id],'attempt_epoch'=>$now-800+$n,'next_review_epoch'=>$now-1];
    if($n>=14)$work[$id]=['workload'=>['waiting'=>1]];
}
$selected=vp3_loop_targets_v1([],$readers,$roster,$work,$now);
$firstSlice=array_slice(array_keys($selected),0,VP3_REVIEW_BATCH_V2);
scope_check(count($selected)===28&&count(array_intersect($firstSlice,array_keys($work)))===3
    &&array_slice($firstSlice,3)===array_slice(array_keys($readers),0,3),
    'All 28 readers are eligible within one pass and the first six reserve three oldest positions');
$last=array_key_last($readers);
$rosterState=['roles'=>[$last=>['urgent_since'=>$selected[$last]['urgent_since'],'waiting'=>1]]];
$readers[$last]['next_review_epoch']=$now+150;
$readers[$last]['attempt_epoch']=$now-45;
$readers['research']['retry_epoch']=$now+120;
$readers['planning']['lease_until']=$now+50;
$nextTargets=vp3_loop_targets_v1($rosterState,$readers,$roster,$work,$now+10);
scope_check(array_key_first($nextTargets)===$last&&$nextTargets[$last]['urgent_since']===$now
    &&!isset($nextTargets['research'])&&!isset($nextTargets['planning']),
    'A missed urgency survives unchanged workload and leads the next slice without overriding retries or leases');
$recovered=$save(['metrics'=>['db_ok'=>1,'stream_attempts'=>8,'stream_starts'=>8,'stream_p95_ms'=>250],'releases'=>[],'signups'=>0]+$snapshot);
scope_check(count(array_filter($recovered,static fn($c)=>$c['state']==='resolved'))===10&&$read([$ref])['items'][$ref]['history_only'],'Recovery supersedes without inviting an old follow-up');
try{vp3_coordination_read_v1($pdo,$one,$policy,[$ref=>$first['revision']]);throw new LogicException('Stale revision accepted');}
catch(Vp3InitiativeSourcesChangedV1){scope_check(true,'Saved stale revision rejected');}
$save(['incomplete'=>['vinyl']]+$snapshot);
scope_check(count($read()['items'])===5&&$read()['coverage']['connected-sites']==='limited','Unverified vinyl hidden while unrelated scopes continue');
$pdo->exec('UPDATE music_provider_ops_v1 SET last_seen=1');
scope_check(count($read()['items'])===1,'Stale snapshots expose only the permitted health warning');
$pdo->exec("UPDATE music_provider_ops_v1 SET last_seen=$now,scopes='health,music'");
scope_check(count($read()['items'])===3,'Scopes rechecked even against a prior snapshot');
si_edit('connected-sites',['activity_mode'=>'on_request']);
scope_check(!$read()['items']&&!$native('commerce'),'On-request prevents implicit cross-role use');
si_edit('connected-sites',['activity_mode'=>'proactive']);
vp3_site_pass_v2('start');
try{
    $results=[];
    foreach(['connected-sites','media'] as $specialist){
        $native($specialist);
        $results[$specialist]=['coverage'=>'ready'];
    }
    $slice=vp3_site_pass_v2();
    scope_check(isset($slice['roles']['connected-sites'],$slice['roles']['media'])&&count($slice['sites'])===1,
        'Two specialist projections share a single site snapshot in a bounded slice');
    $pdo->exec("UPDATE music_provider_ops_v1 SET access_state='revoked'");
    vp3_site_recheck_pass_v2($results);
    scope_check(array_column($results,'coverage')===['unavailable','unavailable'],
        'Revocation during shared inspection blocks every obsolete projection');
}finally{vp3_site_pass_v2('end');}
scope_check(!$read()['items']&&!$native('commerce'),'No retained evidence after revoke');
$pdo->exec("INSERT INTO agent_memory_items(user_id,user_agent_id,memory_type,subject,is_active,memory_hash,metadata_json)
    VALUES(1,17,'initiative_sweep','coordination-scan',1,'test-one','{}'),(1,18,'initiative_sweep','coordination-scan',1,'test-two','{}')");
sw_ops_wake($pdo,1);
scope_check($pdo->query("SELECT is_active FROM agent_memory_items WHERE memory_hash IN ('test-one','test-two') ORDER BY user_agent_id")
    ->fetchAll(PDO::FETCH_COLUMN)===[0,1],'Committed wake invalidates only the private feed');
