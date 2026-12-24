<?php
declare(strict_types=1);

require __DIR__.'/agent-specialist-initiative-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-work-cycle-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-review-v2.php';
require_once dirname(__DIR__).'/includes/agent-specialist-business-v5.php';
require_once dirname(__DIR__).'/includes/agent-initiative-specialist-reports-v1.php';
require_once dirname(__DIR__).'/includes/advertising-campaigns-v1.php';
require_once dirname(__DIR__).'/includes/profile-commerce-refund-requests-v1100.php';
require_once dirname(__DIR__).'/includes/agent-commerce-v800.php';

$binding=vp3_initiative_policy_v1($one,17);
if(!column_exists('users','role'))$pdo->exec('ALTER TABLE users ADD COLUMN role TEXT');
$pdo->exec("UPDATE users SET role='admin' WHERE id=1");
$one['role']='admin';
$GLOBALS['profileSpecialistCapabilities']['profile_chat.access']=true;
vp3_agent_memory_scope_set_current_v410(1,17);
vp3_role_install_v3($pdo);
foreach(VP3_BUSINESS_ROLES_V5 as $role){
    si_edit($role,['enabled'=>true,'activity_mode'=>'on_request']);
    scope_check(!vp3_specialist_runtime_access_v1($pdo,$one,$role,true)['allowed'],$role.' honors on-request mode');
    si_edit($role,['enabled'=>true,'activity_mode'=>'proactive']);
    scope_check(vp3_specialist_runtime_access_v1($pdo,$one,$role,true)['allowed'],$role.' can perform an independent review');
}
require __DIR__.'/fixtures/business-profile-v5.php';
require __DIR__.'/fixtures/business-orders-v5.php';
for($i=3;$i<510;$i++)$pdo->exec("INSERT INTO agent_commerce_orders_v800(id,metadata_json,payment_status) VALUES($i,'broken legacy metadata','cancelled')");
$pdo->prepare("INSERT INTO agent_commerce_orders_v800(id,metadata_json,owner_user_id) VALUES(510,?,2)")
    ->execute([json_encode($meta+['customer_refund_request'=>$request])]);
$refunds=profile_commerce_refund_requests_for_owner_v1100($pdo,1,1);
scope_check(count($refunds)===1&&(int)$refunds[0]['id']===1,'a new refund request on an old order outranks 507 newer unrelated rows');

require __DIR__.'/fixtures/business-placement-v5.php';
$stamp=static fn(string $id)=>vp3_specialist_runtime_stamp_v1(vp3_specialist_runtime_access_v1($pdo,$one,$id,true));
$page=static fn(string $id,int $offset=0)=>vp3_business_page_v5($pdo,$one,$binding,$id,$offset,$stamp($id));
$kinds=static fn(array $reports)=>array_column($reports,'source_kind');
foreach(VP3_BUSINESS_ROLES_V5 as $role){
    [$state,$found]=$page($role);
    scope_check($state!=='unavailable',$role.' can inspect native evidence without an assignment');
}

$pdo->beginTransaction();
for($i=4;$i<=27;$i++){
    $pdo->exec("INSERT INTO profile_agent_handoff_turns_pa3(id,owner_user_id,conversation_id,profile_agent_id,profile_session_id,
        visitor_message_id,version,state,conversation_epoch,created_at) VALUES($i,1,1,18,81,$i,1,'agent_ready',1,CURRENT_TIMESTAMP);
        INSERT INTO profile_agent_messages VALUES($i,1,'visitor','Unrelated question',NULL)");
}
$head=$page('profile');$tail=$page('profile',$head[2]);
scope_check($head[0]==='limited'&&$head[2]===24&&!$head[1]&&$tail[2]===0&&$kinds($tail[1])===['inquiry_theme'],
    'a recurring Profile review visits older inquiries behind 24 unrelated messages');
$pdo->rollBack();
$now=time();$before=count(scope_messages());
$pdo->beginTransaction();
vp3_initiative_owner_lock_v1($pdo,$one);
vp3_specialist_cycle_tick_v1($pdo,$one,$binding,$now-601);
$pdo->commit();
$seen=[];
for($pass=0;$pass<6;$pass++){
    $claims=vp3_review_reserve_v2($pdo,$one,$binding);
    if(!$claims)break;
    $seen+=vp3_review_discover_v2($pdo,$one,$binding,$claims,[]);
}
$read=static function()use($pdo,$one,$binding){
    $coverage=[];
    return vp3_business_reports_v5($pdo,$one,$binding,$coverage);
};
$reports=$read();
$byKind=static fn($kind)=>array_filter($read(),static fn($r)=>$r['source_kind']===$kind);
scope_check(count($byKind('inquiry_theme'))===1&&array_values($byKind('inquiry_theme'))[0]['distinct_threads']===2,
    'two same-owner public threads form a theme and the other account contributes nothing');
scope_check(count($byKind('paid_exposure'))===1&&array_values($byKind('paid_exposure'))[0]['measured']['spend']===10,
    'one paid render remains distinct from prepaid balance and private previews');
scope_check(count($byKind('refund_request'))===1&&count($byKind('overdue_fulfillment'))===1,
    'the old order refund and separate overdue paid order both survive a real worker inspection');
scope_check(!str_contains(json_encode([$reports,vp3_review_load_v2($pdo,1,17)]),'DO NOT COPY'),
    'visitor words, private catalog text, refund reasons and ad copy do not enter business reports or review state');
$next=$page('commerce',8);
$tailOffers=array_filter($next[1],static fn($r)=>$r['source_kind']==='offer_review');
scope_check(count($tailOffers)===2&&!$next[2]&&!array_intersect_key($reports,$tailOffers),
    'continued catalog inspection reaches both remaining positions');
$another=['request_id'=>str_repeat('e',32),'requested_at'=>gmdate('c')]+$request;
$pdo->prepare("UPDATE agent_commerce_orders_v800 SET metadata_json=?,payment_status='paid' WHERE id=509")
    ->execute([json_encode($meta+['customer_refund_request'=>$another])]);
$latePage=$page('commerce',8);
scope_check(count(array_filter($kinds($latePage[1]),static fn($kind)=>$kind==='refund_request'))===2
    &&count(array_intersect_key($tailOffers,$latePage[1]))===2,'a fresh request reaches the next sweep while the catalog continues from its own position');
$pdo->exec("UPDATE agent_commerce_orders_v800 SET metadata_json=NULL,payment_status='cancelled' WHERE id=509");
$refund=array_key_first($byKind('refund_request'));
$late=array_key_first($byKind('overdue_fulfillment'));
$theme=array_key_first($byKind('inquiry_theme'));
$ad=array_key_first($byKind('paid_exposure'));
$scope=vp3_role_scope_v3($one,$binding);
$waiting=vp3_role_stage_v3($pdo,$one,$binding,['report_keys'=>$reports],time());
scope_check($waiting===vp3_role_stage_v3($pdo,$one,$binding,['report_keys'=>$reports],time())
    &&vp3_ob1_report_order_v4([$theme,$ad,$late],$reports,$pdo,$scope,time())===[$late,$theme,$ad],
    'replaying receipts creates no duplicate and OB1 protects one place for the oldest unrelated report');
$pdo->exec('INSERT INTO user_blocks VALUES(2,1)');
scope_check(!isset($read()[$theme])&&isset($read()[$late]),'a newly blocked visitor drops out of theme counts');
$pdo->exec('DELETE FROM user_blocks;
    UPDATE profile_agent_messages SET conversation_id=1,sender_user_id=NULL WHERE id=2;
    UPDATE profile_agent_handoff_turns_pa3 SET conversation_id=1,profile_session_id=81,visitor_user_id=0 WHERE id=2');
scope_check(!isset($read()[$theme])&&isset($read()[$late]),'repeat messages in one thread lose trend weight without suppressing a buyer obligation');
$pdo->exec('UPDATE profile_agent_messages SET conversation_id=2,sender_user_id=2 WHERE id=2;
    UPDATE profile_agent_handoff_turns_pa3 SET conversation_id=2,profile_session_id=82,visitor_user_id=2 WHERE id=2');
$pdo->exec("UPDATE profile_agent_handoff_conversations_pa3 SET mode='owner',epoch=2 WHERE conversation_id=2");
scope_check(!isset($read()[$theme])&&isset($read()[$late]),'owner takeover invalidates the previous visitor turn');
$pdo->exec("UPDATE profile_agent_handoff_conversations_pa3 SET mode='agent',epoch=1 WHERE conversation_id=2");
$GLOBALS['profileSpecialistCapabilities']['profile_chat.access']=false;
scope_check(!isset($read()[$theme])&&isset($read()[$late]),'Profile revocation does not revoke independent Commerce evidence');
$GLOBALS['profileSpecialistCapabilities']['profile_chat.access']=true;
$pdo->exec("UPDATE agent_commerce_payments_v800 SET status='pending'");
scope_check(!isset($read()[$late])&&isset($read()[$refund]),'a changed payment receipt withdraws the overdue classification independently');
$pdo->exec("UPDATE agent_commerce_payments_v800 SET status='completed'");
$commitment=['binding'=>$binding,'sources'=>[],'report_only'=>$late];
vp3_initiative_enqueue_v1($pdo,$one,'initiative.plan',$commitment,hash('sha256','current buyer obligation'),$run);
$seenPlan=0;
$result=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$run),
    static function(string $prompt,string $protocol)use(&$seenPlan){
        $packet=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
        if($protocol!=='vp3.initiative-plan.v1'||($packet['specialist_reports'][0]['source_kind']??null)!=='overdue_fulfillment'
            ||empty($packet['business_review'])||isset($packet['creative_review'])||str_contains($prompt,'DO NOT COPY')||db()->inTransaction())
            throw new LogicException('Unexpected OB1 business assessment input');
        ++$seenPlan;
        return '{"jobs":[]}';
    },allowDelivery:false);
scope_check(!empty($result['ok'])&&$seenPlan===1&&count(scope_messages())===$before,
    'a real private OB1 assessment reads the verified obligation without sending a message or issuing a remedy');
$pdo->exec("UPDATE agent_commerce_order_items_v800 SET fulfillment_status='fulfilled'");
scope_check(!isset($read()[$late]),'fulfilled work cannot reappear as an overdue promise');
$pdo->exec("UPDATE agent_commerce_order_items_v800 SET fulfillment_status='processing'");
$pdo->exec("UPDATE agent_commerce_orders_v800 SET terms_snapshot_json=NULL WHERE id=2");
$unclocked=$kinds($page('commerce')[1]);
scope_check(!in_array('overdue_fulfillment',$unclocked,true)&&in_array('fulfillment_terms',$unclocked,true),
    'age and checkout expiration do not establish a fulfillment promise');
$pdo->prepare("UPDATE agent_commerce_orders_v800 SET metadata_json=? WHERE id=1")
    ->execute([json_encode($meta+['customer_refund_request'=>['status'=>'seller_refund_submitted']+$request])]);
scope_check(!isset($read()[$refund])&&in_array('refund_reconciliation',$kinds($page('commerce')[1]),true),
    'submission replaces the pending decision without asserting payment of a refund');
$pdo->prepare("UPDATE agent_commerce_orders_v800 SET metadata_json=? WHERE id=1")
    ->execute([json_encode($meta+['customer_refund_request'=>$request])]);
$pdo->exec("UPDATE vp3_ad_budgets SET spent=880");
scope_check(!isset($read()[$ad])&&!$page('advertising')[1]&&!(int)$pdo->query('SELECT COUNT(*) FROM vp3_ad_budget_notices')->fetchColumn(),
    'the native cap alert stays on its own path and a passive inspection cannot acknowledge it');
$pdo->exec("UPDATE vp3_ad_budgets SET spent=10;UPDATE vp3_ad_events SET gross=0");
scope_check(!$page('advertising')[1],'funded balance and a free exposure do not establish paid delivery');
$pdo->exec("UPDATE vp3_ad_events SET gross=10");
$live=vp3_ad_live($pdo,'ad-'.$campaign.'-1');
$adGoal=['binding'=>$binding,'sources'=>[],'report_only'=>$ad];
vp3_initiative_enqueue_v1($pdo,$one,'initiative.plan',$adGoal,hash('sha256','review paid exposure'),$adRun);
$reviewed=0;
$attempt=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$adRun),
    static function(string $prompt)use(&$reviewed){
        $packet=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
        if(($packet['specialist_reports'][0]['source_kind']??null)!=='paid_exposure'||db()->inTransaction())
            throw new LogicException('Wrong placement review.');
        ++$reviewed;
        db()->exec("UPDATE vp3_ad_variants SET stock=0, version=version+1");
        return '{"jobs":[]}';
    },allowDelivery:false);
$journal=vp3_role_rows_v3($pdo,$scope,'report',time());
$accepted=array_filter($journal,static fn($row)=>$row['evidence']===$ad&&$row['ob1_epoch']);
scope_check($reviewed===1&&!$attempt['ok']&&!$accepted&&count(scope_messages())===$before,
    'inventory removal during OB1 inference leaves no accepted decision or public message');
$blocked=false;
try{ad_placement_tx($pdo,static fn()=>ad_record_delivery($pdo,$live,['owner_user_id'=>2,'generation_id'=>'failed'],[],false));}
catch(AdRenderBudgetUnavailable $error){$blocked=true;}
scope_check($blocked&&!isset($read()[$ad])&&!$page('advertising')[1]&&
    (int)$pdo->query('SELECT balance FROM vp3_ad_wallets WHERE brand=1')->fetchColumn()===5000&&
    (int)$pdo->query('SELECT COUNT(*) FROM vp3_ad_events')->fetchColumn()===1&&
    (int)$pdo->query('SELECT COUNT(*) FROM vp3_ad_placements')->fetchColumn()===1,
    'losing the last sellable option invalidates a queued recommendation and blocks the real debit and placement');
$pdo->exec("UPDATE vp3_ad_variants SET stock=3, version=version+1");
scope_check(!isset($read()[$ad])&&count($page('advertising')[1])===1,'restock requires a fresh review of the changed revision');
$pdo->exec("UPDATE agent_commerce_products_v800 SET is_active=0 WHERE id=101");
scope_check(!$page('advertising')[1]&&isset($read()[$refund]),'a disabled listing blocks promotion and preserves the old buyer request');
si_edit('commerce',['activity_mode'=>'on_request']);
scope_check(!isset($read()[$refund])&&count(scope_messages())===$before,'the Commerce mode change withdraws its old reports without side effects');
echo "GROUP_E_BUSINESS_V5=PASS\n";
