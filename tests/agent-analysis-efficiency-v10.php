<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
define('VP3_TRIAL_RECOVERY_V7',true);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/agent-initiative-curiosity-analysis-v1.php';

// Count successful prepared SELECT executions, including repeated execute()
// on one statement. Exclude fixture setup, direct PDO::query() and writes.
// This disposable SQLite reader checks table existence differently than Cloud.
final class AnalysisReadProbeV10 extends PDOStatement
{
    public static int $reads=0;
    protected function __construct(){}
    public function execute(?array $params=null):bool
    {
        $ok=parent::execute($params);
        if($ok&&preg_match('/^\s*SELECT\b/i',$this->queryString))++self::$reads;
        return $ok;
    }
}
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[AnalysisReadProbeV10::class,[]]);
$report=static function()use($one,$binding,$pdo):array{
    AnalysisReadProbeV10::$reads=0;
    $curiosity=vp3_curiosity_analysis_report_v1($pdo,$one,$binding);
    $first=AnalysisReadProbeV10::$reads;
    $brainstorm=vp3_brainstorm_report_v1($pdo,$one,$binding);
    return [$curiosity['run_id']??null,$brainstorm['run_id']??null,$first,AnalysisReadProbeV10::$reads-$first];
};
$providerCalls=0;
$answer=static function(string $prompt,string $protocol)use(&$providerCalls,$pdo):string{
    ++$providerCalls;
    if($pdo->inTransaction()||str_contains($prompt,'Other owner task'))throw new RuntimeException('Cross-owner prompt or held transaction');
    return $protocol==='vp3.initiative-plan.v1'?'{"jobs":[],"opportunities":[]}':'{"draft":"Review current evidence privately.","questions":[]}';
};
$change=$pdo->prepare("UPDATE agent_memory_items SET memory_text=? WHERE user_id=1 AND user_agent_id=17 AND id=1002");
$initialScope=$GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410'];
$reads=[];
for($i=0;$i<3;++$i){
    foreach(['curiosity','brainstorm'] as $role){
        $schedule=$role==='curiosity'?'vp3_curiosity_analysis_schedule_v1':'vp3_brainstorm_schedule_v1';
        $id=null;
        AnalysisReadProbeV10::$reads=0;
        $outcome=$schedule($pdo,$one,$binding,null,$id);
        $counts[$i][$role]['admit']=AnalysisReadProbeV10::$reads;
        scope_check($outcome==='queued'&&$id>0,"$role independently schedules revision $i");
        $last[$role]=$id;
        $claim=scope_claim($one,$id);
        AnalysisReadProbeV10::$reads=0;
        $result=vp3_initiative_execute_v1($pdo,$one,$claim,$answer,allowDelivery:false);
        $counts[$i][$role]['execute']=AnalysisReadProbeV10::$reads;
        scope_check(!empty($result['ok'])&&!empty($result['receipt']['receipt_id']),"$role confirms revision $i through a real lease");
    }
    $history[$i]=array_values($last);
    [$curiosity,$brainstorm]=$report();
    scope_check([$curiosity,$brainstorm]===array_values($last),'The current receipts remain visible');
    $change->execute(['Revised venue preparation '.($i+1)]);
    [$curiosity,$brainstorm,$rc,$rb]=$report();
    scope_check($curiosity===null&&$brainstorm===null,'A native change immediately invalidates both reports');
    $reads[]=[$rc,$rb];
    echo 'READS '.json_encode([$rc,$rb,$counts[$i]]).PHP_EOL;
}
scope_check($providerCalls===6&&$GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410']===$initialScope&&!$pdo->inTransaction(),
    'Three independent revisions each take one private analysis per role and restore scope');
echo 'ANALYSIS_READS '.json_encode($reads).PHP_EOL;
scope_check(min($reads[0])>0&&$reads[2][0]<=$reads[0][0]+8&&$reads[2][1]<=$reads[0][1]+8,
    'Additional stale revisions cost only bounded receipt paging');
scope_check($reads[2][1] < $reads[2][0]*1.3,
    'A nested lookup shares only the fresh native brief from this call');
$change->execute(['Revised venue preparation 1']);
scope_check(array_slice($report(),0,2)===$history[1],
    'A mismatched newer row cannot hide an older exact receipt');
$policy=['conversation_id'=>171]+$binding;
scope_check(vp3_curiosity_analysis_report_v1($pdo,$one,$policy)===null&&vp3_brainstorm_report_v1($pdo,$one,$policy)===null,
    'A second Chat cannot reuse a verified result');
$pdo->beginTransaction();
$pdo->prepare("UPDATE agent_workflow_receipts SET result_json='{}' WHERE run_id=?")->execute([$history[1][0]]);
scope_check(array_slice($report(),0,2)===[null,null],
    'A mismatched Curiosity proof immediately invalidates the dependent creative brief');
$pdo->rollBack();
scope_check(array_slice($report(),0,2)===$history[1],'A later read observes restored native receipts');
$change->execute(['One last revision']);
foreach(['vp3_curiosity_analysis_schedule_v1','vp3_brainstorm_schedule_v1'] as $i=>$schedule){
    $id=null;
    scope_check($schedule($pdo,$one,$binding,null,$id)==='queued'&&$schedule($pdo,$one,$binding)==='already_handled',
        'An active revision has a single canonical assignment');
    $pdo->prepare("UPDATE agent_workflow_runs SET status='paused' WHERE id=?")->execute([$id]);
    AnalysisReadProbeV10::$reads=0;
    scope_check($schedule($pdo,$one,$binding)==='blocked'&&AnalysisReadProbeV10::$reads<$reads[0][$i]/4,
        'An exact pause stops collection before the full source scan');
}
scope_check($providerCalls===6&&!$pdo->inTransaction()&&!scope_messages(),'All proof checks were private and model-free');
echo "ANALYSIS_EFFICIENCY_V10=PASS\n";
