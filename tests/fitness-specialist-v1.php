<?php
declare(strict_types=1);

// The catalog is stable for one request. Exercise both deployment states in separate CLI runs.
if (PHP_SAPI !== 'cli' || function_exists('db')) exit(64);
$configured = in_array('--configured', $argv, true);
putenv('VP3_FITNESS_CLIENT_SECRET='.($configured ? bin2hex(random_bytes(32)) : 'invalid'));
require __DIR__.'/fixtures/specialist-soul-v5.php';
require __DIR__.'/fixtures/initiative-scope-ready-v1.php';
require __DIR__.'/fixtures/specialist-controls-v5.php';
require __DIR__.'/fixtures/initiative-live-route-v5.php';
require __DIR__.'/fixtures/connected-sources-v5.php';
foreach (['agent-specialist-work-cycle-v1','agent-specialist-review-v2','agent-loop-rules-v1',
    'agent-review-decisions-v8','ddd-reliability-v30','fitness-connection-v2','agent-discovery-everyday-v1'] as $file) {
    require_once dirname(__DIR__).'/includes/'.$file.'.php';
}

$catalog = vp3_specialist_catalog_v1();
scope_check(count($catalog)===($configured ? 29 : 28) && isset($catalog['fitness'])===$configured,
    'Register Fitness only when a private client is configured');
scope_check(isset(VP3_LOOP_LINKS_V1['fitness'])===$configured
    && isset(VP3_SPECIALIST_STARTERS_V1['starter-fitness'])===$configured
    && in_array('fitness', VP3_CONNECTED_ROLES_V5, true)===$configured
    && isset(vp3_initiative_specialist_catalog_v1([])['fitness'])===$configured,
    'Reader, invitation, worker and initiative registries match the deployed roster');
scope_check(vp3_everyday_route_v1('Compare my workouts')===($configured ? ['fitness','request'] : null),
    'Only configured sites can route an everyday workout request');
$settings = vp3_specialist_management_default_record_v1();
$settings['revision'] = bin2hex(random_bytes(32));
$settings['preferences']['fitness'] = ['enabled'=>true,'activity_mode'=>'on_request','generation'=>3,'display_name'=>'My workouts'];
scope_check(vp3_specialist_management_validate_record_v1($settings)['preferences']===$settings['preferences'],
    'A temporarily unavailable client does not invalidate or erase saved preferences');

$actors = $catalog + ['ob1'=>[]];
$roles = $expected = $checksByRole = [];
foreach ($actors as $id=>$definition) {
    $roles[$id] = ['idle_review_due'=>true,'review_access'=>['review'=>$id==='ob1' ? 'coordinator' : 'eligible']];
    $expected[$id] = ['state'=>'ready'];
    $checksByRole[$id] = ['due'=>1,'checked'=>1];
}
$inputs = vp3_review_inputs_v8($roles, [], []);
$receipts = vp3_review_receipts_v8($inputs, [], [], array_fill_keys(array_keys($actors),'test'), 'test');
scope_check(array_keys(vp3_review_safe_v8($receipts))===array_keys($actors),
    'The full specialist roster and the final OB1 receipt survive validation');
$window = ['start'=>time()-30,'end'=>time()+30,'expected'=>$expected,'metrics'=>['totals'=>[]],'leadership'=>['roles'=>$checksByRole]];
scope_check(vp3_ddd_reliability_v30($window,time())['complete'], 'DDD recognizes the complete roster');
unset($window['expected']['tasks']);
scope_check(!vp3_ddd_reliability_v30($window,time())['complete'], 'DDD never certifies a partial roster');
if (!$configured) exit(0);

$initial = array_column(vp3_specialist_management_state_v1($pdo,$one)['specialists'],null,'id')['fitness'];
scope_check(!$initial['enabled'] && $initial['activity_mode']==='on_request' && $initial['uses_slot']
    && $initial['capability_key']==='specialist.fitness.access', 'Fitness starts off with independent eligibility');
$pdo->exec("CREATE TABLE user_connected_sites(id INTEGER PRIMARY KEY,user_id INTEGER,app_key TEXT,client_id TEXT,status TEXT,metadata_json TEXT);
    INSERT INTO user_connected_sites VALUES(1,1,'fitness','fitness','active','{\"fitness_status\":\"pending\"}')");
$denied = false;
try { si_edit('fitness',['enabled'=>true]); }
catch (RuntimeException $e) { $denied = $e->getCode()===409; }
scope_check($denied, 'An unfinished account link cannot activate Fitness');
$pdo->exec("UPDATE user_connected_sites SET metadata_json='{\"fitness_status\":\"confirmed\"}' WHERE id=1");
si_edit('fitness',['enabled'=>true]);
scope_check(!vp3_specialist_runtime_access_v1($pdo,$one,'fitness',true)['allowed'],
    'Specialist activation alone does not schedule background reads');
vp3_fit_install_v1($pdo);
vp3_agent_memory_scope_set_current_v410(1,17);
vp3_role_install_v3($pdo);
$policy = vp3_initiative_policy_v1($one,17);
si_edit('fitness',['activity_mode'=>'proactive']);
$stamp = vp3_specialist_runtime_stamp_v1(vp3_specialist_runtime_access_v1($pdo,$one,'fitness',true));
$page = static fn()=>vp3_connected_page_v5($pdo,$one,$policy,'fitness',0,$stamp);
$summary = ['ref'=>hash('sha256','sample workout'),'started'=>time()-100,'seconds'=>60,'moves'=>[['Bicycle',60,6]]];
$pdo->prepare('INSERT INTO vp3_fit_reports_v1 VALUES (?,?,?,?)')
    ->execute([1,$summary['ref'],$summary['started'],json_encode($summary,JSON_THROW_ON_ERROR)]);
scope_check(!$page()[1], 'Background mode alone does not authorize workout reports');
scope_check(vp3_fit_choice_v1($pdo,$one,'allow'), 'The linked owner explicitly grants summary access');
[$state,$reports] = $page();
$report = reset($reports);
scope_check($state==='ready' && count($reports)===1 && $report['source_kind']==='workout_summary'
    && $report['tracked_seconds']===60 && $report['energy_is_estimate']
    && !str_contains(json_encode($reports),$summary['ref']), 'The scoped reader returns only the approved facts');
scope_check(!vp3_fit_brief_v1($pdo,$two) && !vp3_fit_brief_v1($pdo,['participant_id'=>7]+$one),
    'Other accounts and participants cannot read the report');
$packet = ['specialists'=>$roles,'review_contract'=>vp3_review_contract_v8($inputs),'specialist_reports'=>[$report]];
$proposal = ['depth'=>'compare','basis'=>'new_fact','preference'=>'default','alternative'=>'none',
    'next'=>'review','source'=>'@report:1','peer'=>'planning'];
$review = vp3_peer_reviews_v8(['fitness'=>$proposal,'ob1'=>$proposal,'planning'=>$proposal],$packet,time(),time());
scope_check(!isset($review['planning']) && $review['fitness']['peer']===null && $review['ob1']['peer']===null
    && $review['fitness']['inspection']['fact']==='workout'
    && !vp3_loop_rule_v1('fitness',['coverage'=>'ready','found'=>1,'changed'=>true])['peers'],
    'Workout observations stay private to Fitness and OB1');
scope_check(vp3_fit_choice_v1($pdo,$one,'pause') && !$page()[1], 'Pause withdraws previously available observations');
vp3_fit_choice_v1($pdo,$one,'allow');
si_edit('fitness',['enabled'=>false]);
scope_check(vp3_fit_approval_v1($pdo,1)==='' && !vp3_fit_brief_v1($pdo,$one), 'Disabling the specialist withdraws consent');
echo "FITNESS_SPECIALIST_V1=PASS\n";
