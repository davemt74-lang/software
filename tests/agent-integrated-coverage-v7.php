<?php
declare(strict_types=1);

// Rehearse real readers and real saved state. This test earns no wall time.
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
define('VP3_TRIAL_RECOVERY_V7',true);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/agent-specialist-discovery-v5.php';
$read=static function(string $role,array $previous=[])use($pdo,$one,$binding):array{
    $access=vp3_specialist_runtime_access_v1($pdo,$one,$role,true);
    $claim=['stamp'=>vp3_specialist_runtime_stamp_v1($access),'epoch'=>'integration-test']
        +array_intersect_key($previous,array_flip(['brief_positions','brief_scan']));
    return $role==='github'?vp3_delivery_discovery_v5($pdo,$one,$binding,$role,$claim)
        :vp3_specialist_discovery_v5($pdo,$one,$binding,$role,$claim);
};
$verified=static fn()=>$read('github')['coverage']==='ready';
scope_check(!$verified(),'a pending watch supplies no credit');
$tick=vp3_github_watch_tick_v1($pdo,null,'trial_github_transport_v7');
scope_check($tick['updated']===1&&$tick['errors']===0&&trial_exact_observation_v7($pdo,$one,$binding)
    &&!$verified(),'a confirmed watch with one listing is insufficient');
$firstListing=vp3_github_setting_v1($pdo,vp3_github_inventory_key_v7(1,81));
scope_check(($firstListing['count']??null)===1&&!trial_github_background_v7($pdo,$one,$watched),
    'the authorized worker lists once while Chat is closed and skips a duplicate request');
profile_analytics_period_fixture_row_v1($pdo,'profile_events',$pendingEvent7);
trial_catalog_v7($pdo);
trial_github_list_v7($pdo,$one);
scope_check($verified(),'two authorized listings agree with the verified watch');
$brief=[];
for($n=1;$n<=20;++$n){
    $brief=$read('brainstorm',$brief);
    if($brief['coverage']==='ready')break;
    scope_check(!empty($brief['more_records'])&&$brief['coverage']==='limited','partial pages continue');
}
scope_check($n>1&&$n<=20&&$brief['coverage']==='ready'&&$brief['found']>0,
    'Brainstorm checks all permitted contributors across '.$n.' pages');
// Use the ordinary scheduler on the same owner after both imports. Preserve
// limited pagination receipts exactly as they were delivered to OB1.
$results=[];
for($i=0;$i<5;$i++){
    $claims=vp3_review_reserve_v2($pdo,$one,$binding);
    $results+=vp3_review_discover_v2($pdo,$one,$binding,$claims,[]);
}
scope_check(count($results)===28&&!array_diff($results,['ready','limited'])
    &&$results['github']==='ready'&&$results['profile']==='ready'&&$results['marketing']==='ready',
    'all 28 readers return inspections with the configured GitHub, Profile and Marketing sources');
vp3_initiative_schedule_v1($pdo,$one,17);
$plans=scope_runs(1,17,'initiative.plan');
$run=(int)end($plans)['id'];
$offered=[];
$executed=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$run),
    static function(string $prompt)use(&$offered){
        $packet=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
        foreach($packet['specialists'] as $role=>$spec){
            if(!isset($spec['inspection_history']))continue;
            if(count($spec['inspection_history'])!==1)throw new LogicException('Unexpected history.');
            $offered[$role]=$spec['inspection_history'][0]['coverage'];
        }
        return '{"jobs":[]}';
    },allowDelivery:false);
$q=$pdo->prepare("SELECT role_id,status FROM vp3_role_journal_v3 WHERE ".VP3_ROLE_WHERE_V3."
    AND run_id=? AND kind='inspection' AND ob1_epoch>0");
$q->execute([...vp3_role_scope_v3($one,$binding),$run]);
$acknowledged=$q->fetchAll(PDO::FETCH_KEY_PAIR);
ksort($offered);ksort($results);ksort($acknowledged);
scope_check($executed['ok']&&$offered===$results&&$acknowledged===$results&&!scope_messages(),
    'OB1 reads and acknowledges all 28 actual statuses without sending messages');
$readInputs=static function()use($pdo,$one,$binding):array{
    $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
    $coverage=[];$base=vp3_initiative_evidence_v1($pdo,$one,$now,false,[],$coverage,null,17,false);
    $original=$coverage['product_context'];
    vp3_brainstorm_products_v5($pdo,$one,$binding,$now,$base,$coverage);
    return [$original,$coverage['product_context'],$coverage['workbench_marketing'],
        count(array_filter(array_keys($base),static fn($ref)=>str_starts_with($ref,'product-context:')))];
};
$total=(int)$pdo->query("SELECT COUNT(*) FROM agent_commerce_products_v800 WHERE owner_user_id=1")->fetchColumn();
scope_check($total>6&&$readInputs()===['limited','ready','ready',$total],'the six-product window stays bounded and exact reads cover every permitted product');
$pdo->exec("UPDATE agent_commerce_products_v800 SET metadata_json='invalid' WHERE id=101");
scope_check($readInputs()[2]==='limited','corrupt Marketing metadata cannot claim complete coverage');
$pdo->exec("UPDATE agent_commerce_products_v800 SET metadata_json='{}' WHERE id=101");
for($i=1;$i<=7;$i++)$pdo->exec("INSERT INTO agent_commerce_product_bindings_v800(product_id,binding_type,binding_id) VALUES(101,'test',$i)");
scope_check($readInputs()[1]==='limited','an incomplete product binding list still blocks Brainstorm');
$pdo->exec("DELETE FROM agent_commerce_product_bindings_v800 WHERE product_id=101 AND binding_type='test'");
$pdo->exec("DROP TABLE agent_task_lists_v1");
scope_check(($read('brainstorm')['coverage_detail']['inputs']??null)==='unavailable','losing an authorized ledger invalidates broad coverage');
$refresh=static function(?array $pulls=null,int $page=1)use($pdo,$one){
    for($i=0;$i<2;$i++)trial_github_list_v7($pdo,$one,$pulls,$page);
};
$changed=trial_pull_v7();$changed['base']['sha']=str_repeat('b',40);
$refresh([$changed]);scope_check(!$verified(),'base moved under a matching head');
$changed=trial_pull_v7();$changed['head']['sha']=str_repeat('f',40);
$refresh([$changed]);scope_check(!$verified(),'head moved under a matching number');
$refresh([trial_pull_v7(),trial_pull_v7()]);scope_check(!$verified(),'duplicate pull identifiers are rejected');
$refresh([trial_pull_v7()],2);scope_check(!$verified(),'a later page cannot prove completeness');
$tooMany=[];
for($i=21;$i<=30;$i++)$tooMany[]=['number'=>$i]+trial_pull_v7();
$refresh($tooMany);scope_check(!$verified(),'a full ten-entry page with a possible continuation is limited');
$refresh();scope_check($verified(),'current complete inventory recovers');
$failed=false;
try{vp3_github_discover_v1($pdo,$one,81,1,static fn()=>['status'=>503,'body'=>[]]);}
catch(Vp3DevelopmentGitHubErrorV1 $error){$failed=$error->getCode()===503;}
scope_check($failed&&!$verified()&&trial_exact_observation_v7($pdo,$one,$binding),
    'a failed refresh invalidates broad credit while the exact watch stays separate');
$refresh();
$key=vp3_github_inventory_key_v7(1,81);
$proof=vp3_github_setting_v1($pdo,$key);
vp3_github_save_setting_v1($pdo,$key,['since'=>time()-301]+$proof);
scope_check(!$verified(),'both observations must be recent');
$refresh();scope_check($verified(),'fresh confirmations recover expired inventory');
$ctx=vp3_github_grant_v1($pdo,$one)+['repository'=>['id'=>81,'full_name'=>'fixture/private-source']];
$first=vp3_github_inventory_begin_v7($pdo,$ctx,81);
$second=vp3_github_inventory_begin_v7($pdo,$ctx,81);
vp3_github_inventory_finish_v7($pdo,$ctx,$first,1,[trial_pull_v7()],[vp3_dev_pr_summary_v1(trial_pull_v7(),'fixture/private-source')]);
scope_check(!$verified(),'out-of-order responses cannot restore invalidated coverage');
$refresh();
$policyKey=vp3_github_policy_key_v1(1);
$policy=vp3_github_setting_v1($pdo,$policyKey);
$policy['repositories'][]=['id'=>82,'full_name'=>'fixture/second','installation_id'=>22];
vp3_github_save_setting_v1($pdo,$policyKey,$policy);
scope_check(!$verified(),'every repository in the grant must be covered');
$pdo->exec("UPDATE agent_connections_v1 SET read_enabled=0 WHERE owner_user_id=1 AND id=81");
scope_check(!$verified(),'revocation takes effect before the next coverage credit');
vp3_github_clear_derived_v1($pdo,1);
scope_check(vp3_github_setting_v1($pdo,$key)===[],'connection cleanup removes the derived inventory');
echo "INTEGRATED_COVERAGE_V7=PASS\n";
