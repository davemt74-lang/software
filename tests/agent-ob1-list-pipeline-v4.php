<?php
declare(strict_types=1);
define('VP3_COORDINATION_PIPELINE_FIXTURE',true);
require __DIR__.'/agent-coordination-pipeline-v1.php';
require_once dirname(__DIR__).'/includes/agent-coordination-schedule-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-office-entry-scan-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-specialist-evidence-v1.php';
require_once dirname(__DIR__).'/includes/specialist-events-v1.php';
$pdo->exec("ALTER TABLE ai_execution_ledger ADD COLUMN homeserver_state VARCHAR(30) DEFAULT 'not_used'");
$pdo->exec("ALTER TABLE ai_execution_ledger ADD COLUMN fallback_used INTEGER DEFAULT 0");
$pdo->exec("INSERT INTO chat_messages(conversation_id,role,message,created_at) VALUES(11,'assistant','Ready.','2000-01-01 00:00:00')");
vp3_task_lists_schema_v1($pdo);
reminder_schema_v1($pdo);
vp3_specialist_events_install_v1($pdo);
$binding=vp3_initiative_chat_v1($pdo,$owner,$principal,['conversation_id'=>11],'on',null)['initiative_policy'];
coordination_fixture_rule($pdo,$owner,'tasks','overdue','prepare');
coordination_fixture_rule($pdo,$owner,'tasks','waiting_owner','prepare');
coordination_fixture_presence('away');
vp3_initiative_in_scope_v1($owner,7,static function()use($pdo,$owner,$binding){
    $stamp=gmdate('Y-m-d H:i:s',time()-3600);
    $pdo->prepare('INSERT INTO agent_task_lists_v1(id,owner_user_id,agent_scope_id,name,name_key,created_at) VALUES(712,1,7,?,?,?)')
        ->execute(['Launch checklist',vp3_task_list_key_v1('Launch checklist'),$stamp]);
    $insert=$pdo->prepare("INSERT INTO agent_memory_items(id,user_id,user_agent_id,memory_type,subject,memory_text,memory_hash,
        memory_scope_version,confidence,occurrence_count,first_seen_at,last_seen_at,is_active,metadata_json)
        VALUES(?,1,7,'task',?,?,?,410,.95,1,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,1,?)");
    $member=$pdo->prepare('INSERT INTO agent_task_list_items_v1(list_id,task_id,item_key,created_at) VALUES(712,?,?,?)');
    for($i=1;$i<=201;$i++){
        $insert->execute([9000+$i,'Install '.$i,$i===201?'Check the power circuit.':'Item '.$i,sha1('launch-'.$i),
            json_encode(['task_status'=>'open','source_kind'=>'explicit_user','due_at'=>'2020-01-02'])]);
        $member->execute([9000+$i,'launch-'.$i,$stamp]);
    }
    $ref='task-list:712';
    $source=vp3_initiative_office_entry_source_v1($pdo,vp3_initiative_tools_scope_v1($pdo,$owner,$binding),$binding,$ref);
    $goal=['binding'=>$binding,'sources'=>[$ref=>$source['revision']],'primary'=>$ref,'tool'=>$source['tool'],
        'focus'=>'Review the setup list.','report'=>true,'office_entry'=>true,'office_review_version'=>VP3_INITIATIVE_OFFICE_REVIEW_VERSION_V1];
    $hash=vp3_initiative_office_entry_hash_v1($binding,$ref,$source['revision']);
    vp3_initiative_enqueue_v1($pdo,$owner,'initiative.prepare',$goal,$hash,$id);
    $result=vp3_initiative_execute_v1($pdo,$owner,canvas_pipeline_claim($id),static function($prompt,$protocol){
        if(str_contains($prompt,'power circuit'))throw new LogicException('The initial sample was not bounded.');
        return json_encode(['office_disposition'=>'review','draft'=>'Several setup tasks are still open.',
            'action_plan'=>['Review the remaining checklist.'],'owner_attention'=>false]);
    });
    canvas_pipeline_check(!empty($result['ok']),'the initial list report is saved from a bounded sample');
    $key='specialist:office:'.$ref;
    $positions=[];
    for($turn=1;$turn<=12;$turn++){
        $coverage=[];
        $evidence=vp3_initiative_specialist_evidence_v1($pdo,$owner,$binding,new DateTimeImmutable('now'),[$key],$coverage);
        canvas_pipeline_check(($coverage['specialist_tasks']??null)==='limited'&&($evidence[$key]['coverage']??null)==='limited',
            'the native report advertises limited item coverage to the planner');
        $sources=[$key=>$evidence[$key]['revision']];
        $goal=['binding'=>$binding,'sources'=>$sources,'canonical_sources'=>$sources,'role_pages_v3'=>['specialist_tasks']];
        vp3_initiative_enqueue_v1($pdo,$owner,'initiative.plan',$goal,hash('sha256','page-'.$turn),$id);
        $result=vp3_initiative_execute_v1($pdo,$owner,canvas_pipeline_claim($id),
            static function(string $prompt,string $protocol)use(&$positions,$turn){
                $request=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
                if($protocol!=='vp3.initiative-plan.v1'||db()->inTransaction())throw new LogicException('Invalid planner boundary.');
                $items=$request['task_list_detail']['page']['items']??[];
                foreach($items as $item)$positions[$item['position']]=$item['text'];
                if($turn===12&&$items)throw new LogicException('Repeated the last detail page.');
                return '{"jobs":[]}';
            });
        canvas_pipeline_check(!empty($result['ok']),'the planner records an assessment after reading the current list page');
    }
    canvas_pipeline_check(array_keys($positions)===range(1,201)&&$positions[201]==='Check the power circuit.',
        'the actual planner receives the requirement at item 201 in order and stops revisiting the same list');
});
echo "OB1_LIST_PIPELINE_V4=PASS\n";
