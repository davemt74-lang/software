<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
require __DIR__.'/fixtures/specialist-soul-v5.php';
require __DIR__.'/fixtures/initiative-scope-ready-v1.php';
require __DIR__.'/fixtures/specialist-controls-v5.php';
require __DIR__.'/fixtures/initiative-live-route-v5.php';
require __DIR__.'/fixtures/connected-sources-v5.php';
require_once dirname(__DIR__).'/includes/agent-specialist-review-v2.php';
require_once dirname(__DIR__).'/includes/specialist-events-v1.php';
vp3_agent_memory_scope_set_current_v410(1,17);
vp3_specialist_events_install_v1($pdo);
$policy=vp3_initiative_policy_v1($one,17);
$scope=vp3_role_scope_v3($one,$policy);
si_edit('hardware',['enabled'=>true,'activity_mode'=>'proactive']);
connected_setup_v5($pdo);
$closed=in_array('--closed',$argv,true);
if($closed)$pdo->exec('DELETE FROM agent_activity_state');
$pdo->exec("CREATE TABLE agent_main_feeds_v1(owner_user_id INTEGER PRIMARY KEY,conversation_id INTEGER UNIQUE);
    INSERT INTO agent_main_feeds_v1 VALUES(1,170)");
[$project,$draft]=connected_design_v5($pdo,$one);
for($i=2;$i<=9;++$i){
    vp3_hardware_request_v1($pdo,$one,['owner_id'=>1,'action'=>'lab_save','expected_revision'=>0,'draft'=>$draft,
        'id'=>sprintf('ff000000-1111-4111-8111-%012d',$i),'request_id'=>sprintf('ff000000-1111-4111-8112-%012d',$i)]);
}
$access=vp3_specialist_runtime_access_v1($pdo,$one,'hardware',true);
$stamp=vp3_specialist_runtime_stamp_v1($access);
$epoch=vp3_role_epoch_v3($one,'hardware',$access);
$read=static fn(int $offset)=>vp3_connected_page_v5($pdo,$one,$policy,'hardware',$offset,$stamp)[1];
$now=time();
$review=vp3_review_initial_v2($stamp,$now);
$review['role_epoch']=$epoch;
$review['coverage']='limited';
$update=static function(array $offsets)use($pdo,$policy,$review,$read):void{
    $review['source_pages']=array_map(static fn($i)=>['offset'=>$i,'keys'=>array_keys($read($i))],$offsets);
    $record=['contract'=>'vp3.specialist-review.v2','owner'=>1,'agent'=>17,'role'=>'hardware',
        'binding_revision'=>$policy['revision'],'progress'=>$review];
    $pdo->prepare("INSERT OR REPLACE INTO agent_memory_items(user_id,user_agent_id,memory_type,subject,memory_hash,is_active,metadata_json)
        VALUES(1,17,'initiative_sweep','specialist-review-v2:hardware','hardware-test',1,?)")
        ->execute([json_encode($record,JSON_THROW_ON_ERROR)]);
};
$update([0]);
$native=$read(0);
$digest=array_key_first($native);
scope_check(count($native)===4&&count($read(4))===4&&count($read(8))===1,'Nine prototypes traverse 4, 4 and 1');
scope_check($native[$digest]['observed']==='simulation_fault','Original fault came from replay of a real saved simulation');
$entry=vp3_role_record_v3($pdo,$scope,'hardware','report',$digest,$epoch,$digest,'verified',1,$now,$now,$now+3600);
vp3_role_accept_v3($pdo,$scope,[$entry],'ob1',$now,713);
vp3_owner_reviewed_v6($pdo,$one,$policy,[$digest=>$entry],$native,713,$now);
$event=$pdo->query("SELECT * FROM vp3_specialist_events_v1 WHERE kind='review_finding'")->fetch(PDO::FETCH_ASSOC);
scope_check($event&&$event['state']==='pending','Accepted report creates a pending private choice');
$update([4,8]);
$coverage=[];
scope_check(!isset(vp3_connected_reports_v5($pdo,$one,$policy,$coverage)[$digest]),'Discovery has rotated past the original report');
$pdo->beginTransaction();
$pdo->prepare('UPDATE vp3_hardware_prototypes_v1 SET archived=1 WHERE id=?')->execute([$project['id']]);
scope_check(vp3_engagement_delivery_v1($pdo,$event,$one,time())===['source_changed',0],
    'A real withdrawal cancels the choice even after rotation');
$pdo->rollBack();
$counts=['failed'=>0];
vp3_specialist_minute_v8($pdo,1,$counts);
scope_check(!$counts['failed']&&$counts['specialist_events']['posted']===1,'Same original simulation reaches the private Chat');
$post=$pdo->query('SELECT * FROM chat_messages ORDER BY id DESC LIMIT 1')->fetch();
scope_check((int)$post['conversation_id']===170&&str_contains($post['message'],'simulation')
    &&!str_contains(json_encode($post),'PRIVATE PROTOTYPE'),'Delivery contains a scoped question without the private design');
vp3_specialist_minute_v8($pdo,1,$counts);
scope_check($counts['specialist_events']['posted']===1,'Review replay cannot duplicate the hardware question');
scope_check((bool)$pdo->query('SELECT COUNT(*) FROM agent_activity_state')->fetchColumn()!==$closed,'Browser state preserved');
echo 'HARDWARE_PAGE_RECOVERY_V9=PASS '.($closed?'closed':'open')."\n";
