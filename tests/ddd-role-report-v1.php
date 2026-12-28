<?php
declare(strict_types=1);

// Private SQLite fixture with the real Chat scope, scheduler, grants and history reader.
require __DIR__.'/agent-initiative-runtime-v1.php';
require_once dirname(__DIR__).'/includes/ddd-role-report-v1.php';
function role_report_check(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException($label);
    echo "PASS $label\n";
}
vp3_initiative_chat_v1($pdo,$user,vp3_agent_chat_principal_v380($user,null),['conversation_id'=>42],'on',null);
$policy=vp3_initiative_policy_v1($user,0);
$pdo->exec('DELETE FROM agent_workflow_events; DELETE FROM agent_workflow_receipts;
    DELETE FROM agent_workflow_actions; DELETE FROM agent_workflow_runs');
$coverage=[];
$evidence=vp3_initiative_evidence_v1($pdo,$user,new DateTimeImmutable('now',new DateTimeZone('UTC')),false,[],$coverage,['calendar:event:42'],0);
$source=$evidence['calendar:event:42'];
$admit=function(int $i)use($pdo,$user,$policy,$source):int{
    $goal=['binding'=>$policy,'sources'=>['calendar:event:42'=>$source['revision']],
        'canonical_sources'=>['calendar:event:42'=>$source['canonical_source_revision']??$source['revision']],
        'tool'=>'calendar.read','primary'=>'calendar:event:42','focus'=>'PRIVATE test '.$i,'report'=>false];
    if(!vp3_initiative_enqueue_v1($pdo,$user,'initiative.prepare',$goal,hash('sha256','ddd-role-'.$i),$id))
        throw new RuntimeException('Could not seed task');
    return $id;
};
$ids=array_map($admit,range(1,31));
$load=static function(string $role,array $cursor=[],int $cid=42)use($pdo,$user){
    $pdo->exec('PRAGMA query_only=ON');
    try{return vp3_initiative_in_scope_v1($user,0,static fn()=>vp3_ddd_role_report_v1($pdo,$user,0,$cid,$role,array_map('strval',$cursor)));}
    finally{$pdo->exec('PRAGMA query_only=OFF');}
};
$before=(int)$pdo->query('SELECT total_changes()')->fetchColumn();
foreach([...array_keys(vp3_specialist_catalog_v1()),'ob1'] as $role){
    $page=$load($role);
    role_report_check($page['role']===$role&&$page['conversation_id']===42&&!str_contains(json_encode($page),'PRIVATE')
        &&($role==='planning'||!$page['rows']),$role.' read-only role scope and redaction');
}
role_report_check($before===(int)$pdo->query('SELECT total_changes()')->fetchColumn(),'reading all reports made no writes');
$first=$load('planning');
role_report_check(count($first['rows'])===25&&isset($first['next']['runs']),'bounded first page');
$admit(32);
$second=$load('planning',$first['next']);
role_report_check(array_column([...$first['rows'],...$second['rows']],'run_id')===array_reverse($ids)&&!$second['next'],'cursor survives concurrent insert without duplicate or skipped work');
foreach([['research',$first['next'],42],['planning',[],9999],['invalid',[],42],['planning',['runs'=>'-2'],42]] as $args){
    $denied=false;
    try{$probe=$load(...$args);$denied=$probe['state']==='restricted';}catch(RuntimeException|InvalidArgumentException $e){$denied=in_array($e->getCode(),[403,409,422],true);}
    role_report_check($denied,'reject stale role, unauthorized scope or malformed cursor');
}
echo "DDD_ROLE_REPORT_V1=PASS\n";
