<?php
declare(strict_types=1);

define('VP3_TASK_RESEARCH_READY_V5',true);
require __DIR__.'/agent-initiative-task-research-pipeline-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-discovery-v5.php';
require_once dirname(__DIR__).'/includes/agent-initiative-result-evidence-v1.php';

$inferences=0;$requests=0;
$done=vp3_initiative_execute_v1($pdo,$user,scope_claim($user,$runId),
    static function()use(&$inferences){++$inferences;return '{}';},[
        'search'=>static fn()=>['ok'=>true,'results'=>array_map(static fn($n)=>[
            'url'=>'https://example.org/topics/'.$n,'title'=>'Ventilation '.$n,'snippet'=>'Unverified deadline is Friday.'],[1,2,3])],
        'request'=>static function()use(&$requests){++$requests;throw new RuntimeException('unavailable');}
    ], allowDelivery:false);
$extra=$keys=[];
$reports=vp3_initiative_specialist_research_reports_v1($pdo,$user,$policy,[],time(),$extra,$keys,true);
$r=$reports[0]??[];
scope_check($done['ok']&&$requests>0&&$inferences===0&&($r['outcome']??null)==='unverified'
    &&$r['verification']==='leads_only'&&$r['search_leads']===3&&$r['page_excerpts']===0&&$r['distinct_excerpts']===0,
    'three search leads without an original page cannot become evidence or trigger synthesis');
scope_check(str_contains($r['next_check'],'original page')&&!str_contains($r['summary'],'Friday')&&$r['source_date']==='unknown',
    'the next check names the missing evidence and does not repeat a search snippet or invent a publication date');
$coverage=[];
$results=vp3_initiative_result_evidence_v1($pdo,$user,$policy,new DateTimeImmutable(),null,$coverage);
scope_check(!isset($results['specialist-result:'.$runId]),'a completed search without evidence never supplies a fact to OB1');
$stamp=vp3_specialist_runtime_stamp_v1(vp3_specialist_runtime_access_v1($pdo,$user,'research',true));
$observation=vp3_specialist_discovery_v5($pdo,$user,$policy,'research',['stamp'=>$stamp]);
scope_check($observation['coverage']==='limited'&&$observation['found']>=1,
    'independent discovery distinguishes an approved research topic from a verified result');
$pdo->exec("DELETE FROM agent_workflow_receipts WHERE run_id=$runId");
$extra=$keys=[];
$after=vp3_initiative_specialist_research_reports_v1($pdo,$user,$policy,[],time(),$extra,$keys,true);
scope_check(!$keys&&!array_filter($after,static fn($report)=>isset($report['verification'])),
    'losing the original receipt retires the previous review');
echo "AGENT_RESEARCH_LEADS_V5=PASS\n";
