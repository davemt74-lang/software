<?php
declare(strict_types=1);

// Independent source recovery case. Keep the timed trial's original gaps observable.
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
require __DIR__.'/fixtures/specialist-soul-v5.php';
require __DIR__.'/fixtures/initiative-scope-ready-v1.php';
require __DIR__.'/fixtures/specialist-controls-v5.php';
require __DIR__.'/fixtures/initiative-live-route-v5.php';
require __DIR__.'/fixtures/delivery-sources-v5.php';
require __DIR__.'/fixtures/profile-specialist-data-v1.php';
require __DIR__.'/fixtures/profile-commerce-followthrough-data-v1.php';
foreach(['agent-specialist-work-cycle-v1','agent-specialist-delivery-v5','agent-specialist-business-v5',
    'agent-specialist-discovery-v5','agent-specialist-review-v2','agent-commerce-v800'] as $file)
    require_once dirname(__DIR__).'/includes/'.$file.'.php';

$one['role']='admin';
foreach(vp3_specialist_catalog_v1() as $id=>$definition)si_edit($id,['enabled'=>true,'activity_mode'=>'proactive']);
$GLOBALS['profileSpecialistCapabilities']=['profile_agent.access'=>true,'profile_chat.access'=>true];
vp3_agent_memory_scope_set_current_v410(1,17);
$binding=vp3_initiative_policy_v1($one,17);
vp3_role_install_v3($pdo);
delivery_setup_v5($pdo);
require_once dirname(__DIR__).'/includes/agent-development-v1.php';
vp3_dev_install_v1($pdo);
vp3_dev_set_mode_v1($pdo,$one,'outline',0);
[$watched]=delivery_sources_v5($pdo,$one);
$read=static function(string $role)use($pdo,$one,$binding):array{
    $access=vp3_specialist_runtime_access_v1($pdo,$one,$role,true);
    $claim=['stamp'=>vp3_specialist_runtime_stamp_v1($access)];
    return match($role){
        'github'=>vp3_delivery_discovery_v5($pdo,$one,$binding,$role,$claim),
        'brainstorm'=>vp3_specialist_discovery_v5($pdo,$one,$binding,$role,$claim),
        default=>vp3_business_discovery_v5($pdo,$one,$binding,$role,$claim)
    };
};

$pending=$read('github');
scope_check($pending['coverage']==='limited'&&$pending['coverage_detail']['watch']==='awaiting_first_observation',
    'a watch starts without evidence of a result');
$now=time();
$record=['repository'=>'fixture/private-source','number'=>21,'head'=>str_repeat('c',40),'base_sha'=>str_repeat('a',40),
    'title'=>'Controlled watch','state'=>'running','counts'=>['success'=>1,'failure'=>0,'queued'=>0,'running'=>1],
    'checks'=>[],'workflows'=>[],'observed_epoch'=>$now,'url'=>'https://github.com/fixture/private-source/pull/21'];
$claim=vp3_github_watch_claim_v1($pdo,$watched,$now);
scope_check($claim&&vp3_github_watch_complete_v1($pdo,$claim,vp3_github_grant_v1($pdo,$one),$record,$now),
    'the native watch worker stores a scoped observation without connecting to GitHub');
[$state,$reports]=vp3_delivery_github_v5($pdo,['user'=>$one],0);
$observed=$read('github');
scope_check($state==='ready'&&count($reports)===1&&reset($reports)['observed']==='running'
    &&$observed['coverage']==='limited'&&$observed['coverage_detail']===['watch'=>'observed_current','catalog'=>'limited']
    &&$observed['evidence']!==$pending['evidence'],
    'one verified watch clears the pending flag while repository coverage stays limited');

// Provide authenticated native rows on the same private Chat, independently of the public agent.
profile_specialist_fixture_settled_v1($pdo,1,18);
profile_specialist_fixture_column_v1($pdo,'users','email','TEXT');
profile_specialist_fixture_column_v1($pdo,'users','avatar_path','TEXT');
$pdo->exec("UPDATE users SET email='owner' || id || '@example.invalid'");
$profile=$read('profile');
scope_check($profile['coverage']==='ready'&&$profile['found']>0,'Profile verifies its own conversation and period');
$empty=$read('marketing');
scope_check($empty['coverage']==='unconfigured'&&!$empty['found'],'Profile access cannot supply an absent Marketing catalog');

// The analytics fixture explicitly assigns the canonical fan role. Check the
// resulting restriction before restoring the test owner's original role.
$ownerRole=$pdo->query('SELECT role FROM users WHERE id=1')->fetchColumn();
profile_commerce_followthrough_fixture_v1($pdo,1,17,170);
$restricted=vp3_specialist_cycle_access_v1($pdo,$one);
scope_check($ownerRole==='admin'&&!$restricted['development']['allowed']
    &&count(array_filter($restricted,static fn($entry)=>$entry['allowed']))===27,
    'the analytics fixture withdraws admin-only access even with a stale owner object');
$pdo->prepare('UPDATE users SET role=? WHERE id=1')->execute([$ownerRole]);
scope_check(vp3_specialist_cycle_access_v1($pdo,$one)['development']['allowed'],
    'the original test role restores access for the complete roster');
profile_analytics_period_fixture_table_v1($pdo,'agent_commerce_products_v800',[
    'product_type'=>"TEXT DEFAULT 'digital'",'deposit_cents'=>'INTEGER DEFAULT 0','workspace_owner_user_id'=>'INTEGER',
    'is_active'=>'INTEGER','provider_mode'=>'TEXT','price_cents'=>'INTEGER','payment_mode'=>'TEXT','currency'=>'TEXT',
    'fulfillment_type'=>'TEXT','metadata_json'=>'TEXT','description'=>'TEXT','updated_at'=>'DATETIME']);
profile_analytics_period_fixture_table_v1($pdo,'agent_commerce_product_bindings_v800',
    ['product_id'=>'INTEGER','binding_type'=>'TEXT','binding_id'=>'INTEGER']);
$pdo->exec("UPDATE agent_commerce_products_v800 SET is_active=1,description='Controlled product',payment_mode='full',
    provider_mode='guest_choice',price_cents=1200,currency='usd',fulfillment_type='digital',
    metadata_json='{\"profile_visibility\":\"public\"}' WHERE owner_user_id=1");
$configured=$read('marketing');
scope_check($configured['coverage']==='ready'&&$configured['found']>0&&$configured['evidence']!==$empty['evidence'],
    'Marketing reads an authorized catalog and public offer after configuration');
$brain=$read('brainstorm');
scope_check($brain['coverage']==='limited'&&$brain['found']>0&&$brain['coverage_detail']['inputs']==='unavailable',
    'available briefs cannot certify missing inputs for Brainstorm');
// Recheck after adding the publication. A previously complete Profile review
// is not proof that the newly added material has been verified.
$pdo->beginTransaction();
vp3_initiative_owner_lock_v1($pdo,$one);
vp3_specialist_cycle_tick_v1($pdo,$one,$binding,time()-301);
$pdo->commit();
$results=[];
for($i=0;$i<5;$i++){
    $claims=vp3_review_reserve_v2($pdo,$one,$binding);
    $results+=vp3_review_discover_v2($pdo,$one,$binding,$claims,[]);
}
scope_check(count($results)===28&&$results['github']==='limited'&&$results['brainstorm']==='limited'
    &&$results['marketing']==='ready'&&$results['profile']===$read('profile')['coverage'],
    'the same 28 readers recheck current sources after the new publication');
vp3_initiative_schedule_v1($pdo,$one,17);
$plans=scope_runs(1,17,'initiative.plan');
$run=(int)end($plans)['id'];
$offered=[];
$verified=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$run),
    static function(string $prompt)use(&$offered){
        $packet=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
        foreach($packet['specialists'] as $role=>$spec){
            if(!isset($spec['inspection_history']))continue;
            if(count($spec['inspection_history'])!==1)throw new LogicException('Unexpected receipt count.');
            $offered[$role]=$spec['inspection_history'][0]['coverage'];
        }
        return '{"jobs":[]}';
    },allowDelivery:false);
$expected=array_filter($results,static fn($status)=>$status!=='unavailable');
$q=$pdo->prepare("SELECT role_id,status FROM vp3_role_journal_v3 WHERE ".VP3_ROLE_WHERE_V3."
    AND run_id=? AND kind='inspection' AND ob1_epoch>0");
$q->execute([...vp3_role_scope_v3($one,$binding),$run]);
$acknowledged=$q->fetchAll(PDO::FETCH_KEY_PAIR);
ksort($offered);ksort($expected);ksort($acknowledged);
scope_check($verified['ok']&&$offered===$expected&&$acknowledged===$expected,
    'OB1 receives and acknowledges the precise current coverage of every eligible role');
scope_check(!scope_messages(),'source recovery creates no messages');
echo "SOURCE_RECOVERY_V7=PASS\n";
