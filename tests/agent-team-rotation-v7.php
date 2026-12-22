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
$history=$latest=[];
for($turn=0;$turn<VP3_INSPECTION_BATCH_V7;$turn++){
    if($turn)sleep(30);
    // Keep the observation current during pagination using the normal watch
    // transport. A stale listing must never receive credit for a complete read.
    if($turn&&$turn%4===0)$refresh();
    for($batch=0;$batch<5;$batch++){
        $claims=vp3_review_reserve_v2($pdo,$one,$binding);
        if(!$claims)break;
        foreach(vp3_review_discover_v2($pdo,$one,$binding,$claims,[]) as $role=>$status){
            if(!in_array($status,['limited','ready'],true))throw new RuntimeException("Unexpected $role status $status");
            $history[$role][]=$latest[$role]=$status;
        }
    }
    ksort($latest);
    $ready=count(array_filter($latest,static fn($s)=>$s==='ready'));
    printf("Turn %d: %d complete inspections, %d pending\n",$turn+1,$ready,count($roles)-$ready);
    if($ready===count($roles))break;
}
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
    },allowDelivery:false);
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
echo 'TEAM_ROTATION_V7=PASS roles='.count($roles).' receipts='.count($after)."\n";
