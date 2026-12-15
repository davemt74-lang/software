<?php
declare(strict_types=1);
// Real access, discovery, policy, account, conversation and specialist settings.
if(PHP_SAPI!=='cli')exit;
define('VP3_DIRECTORY_BROWSER',true);
ob_start();require __DIR__.'/agent-education-order-v1.php';ob_end_clean();
require_once dirname(__DIR__).'/includes/hardware-specialist-v1.php';
$start=$checks;
vp3_hardware_builds_install_v1($pdo);vp3_hardware_store_install_v1($pdo);vp3_hardware_owned_install_v1($pdo);
vp3_device_install_v1($pdo);
$draft=['name'=>'Test kitchen display','configuration'=>['board'=>'s31','battery'=>'v25','speaker'=>true,'camera'=>false,'lcd'=>true],
    'service_mode'=>'custom_sdk','custom_sdk_request'=>'Never surface these private test notes','homeserver_required'=>false];
$build=vp3_hardware_request_v1($pdo,$owner,['action'=>'save','id'=>vp3_hardware_store_uuid_v1(),'expected_revision'=>0,'draft'=>$draft])['build'];
$prototype=vp3_lab_catalog_v1()['profiles']['mat']['draft'];
$prototype['notes']='private test notes for mat';
$prototypeId=vp3_hardware_store_uuid_v1();
vp3_hardware_request_v1($pdo,$owner,['action'=>'lab_save','owner_id'=>(int)$owner['id'],'id'=>$prototypeId,
    'expected_revision'=>0,'request_id'=>vp3_hardware_store_uuid_v1(),'draft'=>$prototype]);
$home=$dashboard('hardware');
$fetch=static fn()=>array_column($dashboard('hardware',['operation'=>'source','stamp'=>$home['stamp']])['source']['groups'],null,'label');
$data=$fetch();
canvas_pipeline_check(str_contains($data['Prototype Lab']['items'][0]['href'],'hardware_lab=1')&&
    str_contains($data['Prototype Lab']['items'][1]['href'],$prototypeId),'Prototype Lab links reach new and owner-scoped projects');
canvas_pipeline_check($data['My builds']['items'][0]['title']===$draft['name']&&str_contains($data['My builds']['items'][0]['href'],$build['id']),'Saved build opens through the private dashboard');
canvas_pipeline_check(!str_contains(json_encode($data),'private test notes')&&count($data['SDK & firmware']['items'])===2,'SDK profiles without private requirements');
canvas_pipeline_check($data['Diagnostics']['coverage']==='ready'&&$data['My hardware']['items']===[],'Unpaired devices have no fabricated readings');
$quote=vp3_hardware_store_quote_v1($pdo,$owner,['request_id'=>vp3_hardware_store_uuid_v1(),'email'=>'owner@example.test','build_id'=>$build['id'],'build_revision'=>1]);
$offer=['version'=>2,'expires_at'=>time()+400,'total_cents'=>2300,'tax_mode'=>'no_tax'];
$pdo->prepare("UPDATE vp3_hardware_store_orders_v1 SET revision=2,fulfillment_status='quoted' WHERE id=?")->execute([$quote['id']]);
vp3_hardware_store_event_v1($pdo,$quote['id'],1,'offer_sent',$offer);
$data=$fetch();
canvas_pipeline_check(str_contains($data['Store orders']['items'][0]['href'],$quote['id'])&&!str_contains(json_encode($data),'owner@example.test'),'Scoped order link without buyer email');
$policy=vp3_initiative_policy_v1($owner,7);
canvas_pipeline_check(!vp3_hardware_pending_v1($pdo,$owner,$policy),'Read-only mode cannot post');
$permission=vp3_specialist_management_state_v1($pdo,$owner);
vp3_specialist_management_update_v1($pdo,$owner,'hardware',$permission['revision'],['activity_mode'=>'proactive']);
canvas_pipeline_check(!vp3_hardware_pending_v1($pdo,$owner,['enabled'=>false]+$policy),'Disabled initiative cannot deliver');
$second=vp3_hardware_store_quote_v1($pdo,$owner,['request_id'=>vp3_hardware_store_uuid_v1(),'email'=>'owner@example.test','build_id'=>$build['id'],'build_revision'=>1,'note'=>'Second design']);
$pdo->prepare("UPDATE vp3_hardware_store_orders_v1 SET revision=2,fulfillment_status='quoted' WHERE id=?")->execute([$second['id']]);
vp3_hardware_store_event_v1($pdo,$second['id'],1,'offer_sent',['total_cents'=>3500]+$offer);
$chats=$pdo->query('SELECT COUNT(*) FROM chat_conversations')->fetchColumn();
canvas_pipeline_check(vp3_hardware_pending_v1($pdo,$owner,$policy),'One actionable Main Feed delivery');
canvas_pipeline_check(vp3_hardware_pending_v1($pdo,$owner,$policy),'A second pending offer also reaches Main Feed');
canvas_pipeline_check(!vp3_hardware_pending_v1($pdo,$owner,$policy),'Replay never duplicates the offer');
$post=$pdo->query("SELECT conversation_id,message FROM chat_messages WHERE context_json LIKE '%hardware_specialist_v1%' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
canvas_pipeline_check(count($post)===2&&str_contains($post[1]['message'],'$35.00')&&(int)$post[0]['conversation_id']===11&&str_contains($post[0]['message'],'$23.00')&&$chats===$pdo->query('SELECT COUNT(*) FROM chat_conversations')->fetchColumn(),'No second conversation or repeated offer');
echo 'HARDWARE_SPECIALIST=PASS checks='.($checks-$start).PHP_EOL;
