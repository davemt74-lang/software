<?php
declare(strict_types=1);

// Supplemental rehearsal on a disposable owner. Never advance a trial clock or
// substitute a ready observation for an earlier partial one.
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
define('VP3_TRIAL_RECOVERY_V7',true);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/agent-specialist-discovery-v5.php';

$refresh=static function()use($pdo,$one,$binding):void{
    $tick=vp3_github_watch_tick_v1($pdo,null,'trial_github_transport_v7');
    scope_check($tick['updated']===1&&$tick['errors']===0&&trial_exact_observation_v7($pdo,$one,$binding),
        'The offline watch confirms the same pull request');
};
$refresh();
profile_analytics_period_fixture_row_v1($pdo,'profile_events',$pendingEvent7);
trial_catalog_v7($pdo);
trial_github_list_v7($pdo,$one);
$scope=vp3_role_scope_v3($one,$binding);
$roles=array_keys(vp3_specialist_catalog_v1());
sort($roles);
$rehearsal=in_array('--paired',$argv,true);
$delivery=$rehearsal&&in_array('--delivery',$argv,true);
$open=in_array('--open',$argv,true);
if($rehearsal){
    if(!in_array('--phase2',$argv,true)||$open===in_array('--closed',$argv,true)
        ||$delivery===in_array('--quiet',$argv,true))throw new InvalidArgumentException('Choose one population and one Chat state');
    require __DIR__.'/phase7/team-v8.php';
    $trial=phase7_begin($pdo,$open,$delivery,$ids(11),$pid,$sid);
}

$history=$latest=[];
for($turn=0;$turn<VP3_INSPECTION_BATCH_V7;$turn++){
    if($turn)sleep(30);
    // Keep the observation current during pagination using the normal watch
    // transport. A stale listing must never receive credit for a complete read.
    if($turn&&$turn%4===0)$refresh();
    if(in_array('--phase2',$argv,true)){
        // Keep the planner occupied. Compare the same three admissions with
        // three actual source reads and with the complete rotation.
        if(!$turn){
            // Mirror the account used to provision this isolated fixture.
            // Keep the other agents enabled so they compete for service.
            if(!$pdo->query("SELECT COUNT(*) FROM pragma_table_info('users') WHERE name='role'")->fetchColumn())
                $pdo->exec('ALTER TABLE users ADD COLUMN role TEXT');
            $pdo->exec("UPDATE users SET role='admin' WHERE id=1");
            if(in_array('--closed',$argv,true))$pdo->exec("DELETE FROM agent_activity_state");
            $controls=['tasks','planning','profile'];
            $state=vp3_specialist_cycle_read_v1($pdo,1,17);
            foreach($controls as $role){
                $state['specialists'][$role]['assessment_run_id']=133;
                vp3_review_assignment_v2($state['specialists'][$role],133,true);
            }
            $pdo->beginTransaction();
            vp3_initiative_owner_lock_v1($pdo,$one);
            vp3_specialist_cycle_write_v1($pdo,$one,17,$state);
            $pdo->commit();
            $claims=vp3_review_reserve_v2($pdo,$one,$binding,array_diff($roles,$controls));
            $sample=vp3_review_discover_v2($pdo,$one,$binding,$claims,[]);
            $remaining=static function(int $expected)use($pdo):void{
                $rows=vp3_specialist_cycle_read_v1($pdo,1,17)['specialists'];
                $admitted=count(array_filter($rows,static fn($r)=>$r['assignment']==='admitted'));
                $due=count(array_filter($rows,static fn($r)=>$r['next_review_epoch']<=time()));
                scope_check($admitted===3&&$due===$expected,"Three recorded admissions with $expected reviews still due");
            };
            scope_check(count($sample)===3&&array_unique(array_values($sample))===['ready'],'First three native sources verified');
            $remaining(25);
        }
        // The isolated owner starts with no activity rows. UPDATE alone used to
        // exercise the closed path twice. Verify the same presence the planner reads.
        if(!in_array('--closed',$argv,true)){
            $pdo->prepare("INSERT OR REPLACE INTO agent_activity_state VALUES(1,'chat','chat:170','paused',NOW(),NULL,?)")
                ->execute([json_encode(['visible'=>true,'conversation_id'=>170,'chat_focused'=>true,'chat_busy'=>false])]);
        }
        $presence=vp3_initiative_owner_context_v1($pdo,$one,$binding,false);
        scope_check(!empty($presence['text_delivery_available'])&&
            !empty($presence['quiet_chat'])===!in_array('--closed',$argv,true),'Planner sees the selected Chat state');
        $service=vp3_initiative_sweep_v1($pdo,1,true);
        if($service['failed'])throw new RuntimeException('Review failure '.json_encode($service));
        if(!$turn){
            $other=vp3_specialist_cycle_read_v1($pdo,2,19);
            scope_check($service['visited']>=2&&array_filter(array_column($other['specialists'],'attempt_epoch')),
                'A second account receives service with one planner slot');
        }
        $entries=$pdo->prepare('SELECT role_id,status FROM vp3_role_journal_v3 WHERE '.VP3_ROLE_WHERE_V3." AND kind='inspection' ORDER BY id");
        $entries->execute($scope);
        $latest=$history=[];
        foreach($entries as $entry){
            $role=$entry['role_id'];
            $history[$role][]=$latest[$role]=$entry['status'];
        }
        $entries->closeCursor();
    }else{
        for($batch=0;$batch<5;$batch++){
            $claims=vp3_review_reserve_v2($pdo,$one,$binding);
            if(!$claims)break;
            foreach(vp3_review_discover_v2($pdo,$one,$binding,$claims,[]) as $role=>$status){
                if(!in_array($status,['limited','ready'],true))throw new RuntimeException("Unexpected $role status $status");
                $history[$role][]=$latest[$role]=$status;
            }
        }
    }
    if(isset($remaining)){
        $pending=array_diff_key(array_flip($roles),array_filter($latest,static fn($s)=>$s==='ready'));
        foreach($pending as $role=>$index)printf("Incomplete %s, %d receipts\n",$role,count($history[$role]??[]));
    }
    if($rehearsal)phase7_turn($pdo,$trial,$turn,$latest,$scope);
    ksort($latest);
    $ready=count(array_filter($latest,static fn($s)=>$s==='ready'));
    printf("Turn %d: %d complete inspections, %d pending\n",$turn+1,$ready,count($roles)-$ready);
    if($ready===count($roles))break;
}
if(isset($remaining))$remaining(0);
ksort($history);
scope_check(count($roles)===28&&array_keys($latest)===$roles&&$ready===28,
    'All 28 specialists completed their own inspections on one account');
foreach(['commerce','brainstorm'] as $role){
    scope_check($history[$role][0]==='limited'&&$latest[$role]==='ready',
        "The $role reader completed pagination without losing the first status");
}

$journal=$pdo->prepare('SELECT entry_key,role_id,status,ob1_epoch,run_id FROM vp3_role_journal_v3 WHERE '
    .VP3_ROLE_WHERE_V3." AND kind='inspection' ORDER BY id");
$journal->execute($scope);
$before=$recorded=[];
foreach($journal as $row){
    if($row['ob1_epoch']||$row['run_id'])throw new RuntimeException('Premature OB1 acknowledgment');
    $before[$row['entry_key']]=[$row['role_id'],$row['status']];
    $recorded[$row['role_id']][]=$row['status'];
}
ksort($recorded);
scope_check($recorded===$history&&count($before)===array_sum(array_map('count',$history)),
    'Each completed lease has its own pending receipt in the original order');
vp3_initiative_schedule_v1($pdo,$one,17);
$plans=scope_runs(1,17,'initiative.plan');
$run=(int)end($plans)['id'];
$offered=[];
$result=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$run),
    static function(string $prompt)use(&$offered):string{
        $packet=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
        foreach($packet['specialists'] as $role=>$spec){
            if(isset($spec['inspection_history']))$offered[$role]=array_column($spec['inspection_history'],'coverage');
        }
        return '{"jobs":[]}';
    },allowDelivery:$delivery);
ksort($offered);
scope_check($result['ok']&&$offered===$history&&!scope_messages(),
    'OB1 received every partial and complete observation without posting');
$journal->execute($scope);
$after=[];
foreach($journal as $row){
    if((int)$row['ob1_epoch']<1||(int)$row['run_id']!==$run)throw new RuntimeException('Incorrect OB1 acknowledgment');
    $after[$row['entry_key']]=[$row['role_id'],$row['status']];
}
scope_check($before===$after,'The same OB1 run acknowledged exactly the original receipt set');
if($rehearsal)phase7_close($pdo,$trial,$one,$binding,$scope,$run,$before);
echo 'TEAM_ROTATION_V7=PASS roles='.count($roles).' receipts='.count($after)."\n";
