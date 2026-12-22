<?php
declare(strict_types=1);
require __DIR__.'/coding-canvas-workflow-v1.php';
$checks=0;
$id=agent_event_uuid_v1920();
$old=$plan;
foreach(['#add2','#add3'] as $selector){
    $case=$plan[0];$case['steps'][0]['selector']=$selector;
    $old[]=$case;
}
$change=['name'=>'Reset counter','steps'=>[['action'=>'click','selector'=>'#add'],['action'=>'click','selector'=>'#reset']],
    'expect'=>['kind'=>'text','selector'=>'#count','value'=>'0','match'=>'equals'],'persist'=>false];
$base=vp3_coding_canvas_save_draft_v1($pdo,$owner,7,11,$id,'Counter',$code,[],workflowChecks:$old);
$runChange=static function(array $cases,int $version)use($pdo,$owner,$id,$claim,$changed):array{
    $work=vp3_coding_canvas_queue_v1($pdo,$owner,7,11,agent_event_uuid_v1920(),'Add a Reset counter control.',$id,$version);
    $proof=$claim($work['run_id']);
    $out=vp3_coding_canvas_execute_v1($pdo,$owner,$proof,static fn()=>['title'=>'Counter','artifact'=>$changed,'workflow_checks'=>$cases]);
    check($out['ok'],'An authorized private edit creates a new independent revision');
    check(!vp3_coding_canvas_execute_v1($pdo,$owner,$proof,static fn()=>throw new LogicException('Duplicate generation'))['ok'],
        'Replaying a spent worker lease cannot create a second revision');
    return vp3_coding_canvas_read_v1($pdo,$owner,7,$id,$version+1);
};
$rename=$old[0];$rename['name']='Reset';
$missing=$runChange([$rename],1);
check($missing['revision']['needs_change_check']&&$missing['revision']['workflow_checks']===$old,
    'Renaming an old case cannot verify a new request');
$beginChange=static function(array $data)use($pdo,$owner,$id):string{
    $request=agent_event_uuid_v1920();
    vp3_coding_canvas_check_begin_v1($pdo,$owner,7,11,$id,$data['revision']['id'],$request,
        $data['revision']['source_hash'],$data['state']['revision'],null);
    return $request;
};
rejects(fn()=>$beginChange($missing),409,'Old tests alone cannot certify the new request');
$edit=$runChange([$rename,$change],2);
$v=$edit['revision'];
check($v['workflow_checks']===[...$old,$change]&&$v['change_check']['target']===2&&!$v['needs_change_check'],
    'All three prior checks and the separate requirement are bound to the target');
rejects(fn()=>vp3_coding_canvas_source_save_v1($pdo,$owner,7,11,$id,3,$v['source_hash'],agent_event_uuid_v1920(),$changed,3,null,$old),
    409,'Source editing cannot strip the failing requirement');
$request=$beginChange($edit);
$partial=array_replace($pass,['passed'=>3,'failed_case'=>3,'step'=>2,'reason'=>'target_missing']);
$out=vp3_coding_canvas_check_finish_v1($pdo,$owner,7,11,$id,3,$request,$partial);
check($out['revision']['workflow_result']['result']===$partial&&!$out['revision']['test_passed'],
    'Three old passes and a failing new action preserve the failed case');
rejects(fn()=>vp3_coding_canvas_activate_v1($pdo,$owner,7,$id,3,null),409,'The private change cannot be activated');
check(vp3_coding_canvas_publishing_source_v1($pdo,vp3_coding_canvas_require_row_v1($pdo,1,7,$id),3,true)['source']===null,
    'Failed private change cannot supply public source');
$request=$beginChange($edit);
$out=vp3_coding_canvas_check_finish_v1($pdo,$owner,7,11,$id,3,$request,array_replace($pass,['passed'=>4]));
check(vp3_canvas_change_proof_v5($out['revision'])&&$out['revision']['test_passed']&&$out['canvas']['active_revision']===null,
    'A complete matching browser result certifies only the private test and never activates');
$job=vp3_coding_canvas_queue_v1($pdo,$owner,7,11,agent_event_uuid_v1920(),'Change the label',$id,3);
$stale=$claim($job['run_id']);
rejects(fn()=>vp3_coding_canvas_source_save_v1($pdo,$owner,7,11,$id,3,$v['source_hash'],agent_event_uuid_v1920(),$code,3,null),409,
    'The normal owner editor detects a competing job');
// Simulate a second authorized native writer committing between admission and execution.
$ownerEdit=vp3_coding_canvas_save_draft_v1($pdo,$owner,7,11,$id,'Counter',$code,[],0,3,null,[],$v['workflow_checks'],true,$v['change_check']);
$calls=0;
$blocked=vp3_coding_canvas_execute_v1($pdo,$owner,$stale,static function()use(&$calls){$calls++;});
$after=vp3_coding_canvas_read_v1($pdo,$owner,7,$id,4);
check(!$blocked['ok']&&!$calls&&$after['canvas']['draft_revision']===4&&!$after['revision']['test_passed']
    &&$after['revision']['source_hash']===$ownerEdit['revision']['source_hash'],'A concurrent owner edit invalidates generation and proof without losing the owner draft');
echo "CANVAS_CHANGE_V5=PASS ($checks checks)\n";
