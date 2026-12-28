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
scope_check(count($all['items'])===8&&$all['coverage']['connected-sites']==='ready','Outer coordinator sees separate cases per release');
foreach($all['items'] as $ref=>$item){
    scope_check($read([$ref])['items']===[$ref=>$item]&&vp3_coordination_read_v1($pdo,$one,$policy,[$ref=>$item['revision']])===[$ref=>$item],
        'True outer read and commit proof for '.$item['title']);
}
$first=reset($all['items']);$ref=$first['ref'];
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
scope_check($scanned['connected-sites']['found']===8,'Native receipts do not double count the eight catalog findings');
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
$cycle=static function(array $old,array $input,array $sites,int $at)use($epochs):array{
    vp3_site_case_routes_v1($input,$sites);
    return vp3_loop_reduce_v1($old,[1,17,170,'scope'],$epochs,$input,[],[],$old?'away':'recent',$at,'cron');
};
$links=static fn(array $state)=>array_values(array_filter($state['exchanges'],static fn($x)=>isset($x['site_proof'])));
$result=vp3_agent_loop_pass_v1($pdo,$one,$policy,time(),'cron');
[, $scopeKey,, $allEpochs]=vp3_loop_scope_v1($pdo,$one,$policy);
$realLoop=vp3_loop_load_v1($pdo,$scopeKey,$allEpochs);
scope_check($result['state']==='complete'&&count($links($realLoop))===3,'Independent worker commits all three scoped requests');
if(in_array('--wait-for-worker',$argv,true)){
    $pdo->exec('DELETE FROM agent_activity_state');
    sleep(31);
    for($turn=0;$turn<4;$turn++){
        if($turn)sleep(10);
        vp3_agent_loop_pass_v1($pdo,$one,$policy,time(),'cron');
        $completed=$links(vp3_loop_load_v1($pdo,$scopeKey,$allEpochs));
        if(count($completed)===3&&count(array_filter($completed,static fn($x)=>$x['completed']&&
            in_array($x['outcome'],['changed','unchanged'],true)))===3)break;
    }
    scope_check($turn<4,'All three live requests complete from current inspection receipts without a Chat heartbeat');
}
$loop=$cycle([],$rows,$view,$now);
scope_check(count($links($loop))===3&&array_sum(array_column($links($loop),'count'))===7,'OB1 routes only covered issues, grouping releases per peer');
$retry=$rows;
foreach($roles as $role){
    $retry[$role]['recent_checks']=[['at'=>$now+32]];
    $retry[$role]['attempt_epoch']=$now+31;$retry[$role]['checked_epoch']=$now+32;
}
$retry['commerce']['source_pages'][0]['keys']=[];
$loop=$cycle($loop,$retry,$view,$now+33);
scope_check(count($links($loop))===3&&count(array_filter($links($loop),static fn($x)=>!$x['completed']))===1,'Unrelated read cannot acknowledge the Commerce handoff');
$loop=$cycle($loop,$rows,[],$now+45);
scope_check(in_array('withdrawn',array_column($links($loop),'outcome'),true),'Withdrawal cancels outstanding handoff');
$recovered=$save(['metrics'=>['db_ok'=>1,'stream_attempts'=>8],'releases'=>[],'signups'=>0]+$snapshot);
scope_check(count(array_filter($recovered,static fn($c)=>$c['state']==='resolved'))===8&&$read([$ref])['items'][$ref]['history_only'],'Recovery supersedes without inviting an old follow-up');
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
$pdo->exec("UPDATE music_provider_ops_v1 SET access_state='revoked'");
scope_check(!$read()['items']&&!$native('commerce'),'No retained evidence after revoke');
$pdo->exec("INSERT INTO agent_memory_items(user_id,user_agent_id,memory_type,subject,is_active,memory_hash,metadata_json)
    VALUES(1,17,'initiative_sweep','coordination-scan',1,'test-one','{}'),(1,18,'initiative_sweep','coordination-scan',1,'test-two','{}')");
sw_ops_wake($pdo,1);
scope_check($pdo->query("SELECT is_active FROM agent_memory_items WHERE memory_hash IN ('test-one','test-two') ORDER BY user_agent_id")
    ->fetchAll(PDO::FETCH_COLUMN)===[0,1],'Committed wake invalidates only the private feed');
