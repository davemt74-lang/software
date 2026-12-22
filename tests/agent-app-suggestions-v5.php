<?php
declare(strict_types=1);
define('VP3_PROPOSAL_ONLY_V5',true);
require __DIR__.'/agent-specialist-email-canvas-v1.php';
$state=vp3_specialist_management_state_v1($pdo,$owner);
vp3_specialist_management_update_v1($pdo,$owner,'app-suggestions',$state['revision'],['enabled'=>true,'activity_mode'=>'proactive']);
vp3_role_install_v3($pdo);
specialist_email_edit(['enabled'=>false]);
canvas_pipeline_check(vp3_specialist_runtime_access_v1($pdo,$owner,'app-suggestions',true)['allowed']
    &&!vp3_specialist_runtime_access_v1($pdo,$owner,'coding')['allowed'],'App Suggestions has its own grant with Coding disabled');
vp3_initiative_chat_v1($pdo,$owner,$principal,['conversation_id'=>11],'on',null);
$rules=vp3_coordination_rule_settings_v1($pdo,$owner,7,11);
vp3_coordination_rule_settings_v1($pdo,$owner,7,11,$rules['revision'],['curiosity'=>['open_question'=>'watch']]);
canvas_pipeline_email_seed($pdo,$owner,$mysql);
$setting=vp3_initiative_canvas_setting_v1($pdo,$owner,7);
vp3_initiative_canvas_setting_v1($pdo,$owner,7,true,$setting['revision']);
$binding=vp3_initiative_policy_v1($owner,7);
$ev=vp3_initiative_email_canvas_evidence_v1($pdo,$owner,$binding);
$ref=array_key_first($ev);
require_once dirname(__DIR__)."/includes/agent-initiative-tools-v1.php";
$tool=vp3_initiative_tools_catalog_v1($pdo,$owner,$binding,$ev,true)['canvas.prepare'];
canvas_pipeline_check($tool['ready']&&$tool['specialist']==='app-suggestions'&&$tool['capability']==='initiative.prepare',
    'Proposal catalog never advertises build authority for a shared package slot');
require_once dirname(__DIR__).'/includes/agent-specialist-apps-v5.php';
$role='app-suggestions';
$claim=['stamp'=>vp3_specialist_runtime_stamp_v1(vp3_specialist_runtime_access_v1($pdo,$owner,$role,true))];
$reading=vp3_app_discovery_v5($pdo,$owner,$binding,$role,$claim);
canvas_pipeline_check($reading['role']===$role&&$reading['found']===1&&!str_contains(json_encode($reading),$ref),
    'The independent proposal review finds the Gmail need while keeping raw sources out of the checkpoint');
$catalog=vp3_initiative_specialist_catalog_v1(['canvas.prepare'=>$tool]);
canvas_pipeline_check($catalog[$role]['ready_tools']===['canvas.prepare']&&!$catalog['coding']['ready_tools'],
    'OB1 sees the role that can actually propose an app');
if(defined('VP3_MATCHING_APP_V5')){
    specialist_email_edit(['enabled'=>true,'activity_mode'=>'proactive']);
    $pdo->exec("INSERT INTO chat_conversations(id,user_id,user_agent_id) VALUES(88026,1,7)");
    $existing=agent_event_uuid_v1920();
    $saved=vp3_coding_canvas_save_draft_v1($pdo,$owner,7,88026,$existing,'Email deadline board',
        ['html'=>'<main>Owner draft</main>','css'=>'','js'=>''],[]);
    $binding=vp3_initiative_policy_v1($owner,7);
    canvas_pipeline_check($binding['allow_auto_drafts']&&vp3_specialist_runtime_access_v1($pdo,$owner,'coding',true)['allowed']
        &&vp3_canvas_existing_v5($pdo,$owner,$principal,'Email deadline board')['draft']===1,
        'The owner already has a matching draft in a second authorized Chat with Coding and Auto Build available');
}
$id=canvas_pipeline_email_prepare($owner,$ref);
$report=canvas_pipeline_result($id);
$out=$report['initiative_tool_result']['output'];
canvas_pipeline_check($out['status']==='proposal_ready'&&!empty($out['proposal']['title'])&&empty($out['coding_run_id'])
    &&!canvas_pipeline_count('agent_workflow_runs',"source_kind='coding_canvas'")
    &&vp3_initiative_goal_specialist_v1(json_decode(agent_workflow_row_v1400($pdo,1,$id)['goal'],true))==='app-suggestions',
    'A real scheduled proposal survives without a Coding child even with Auto Build selected');
if(defined('VP3_MATCHING_APP_V5')){
    $again=vp3_coding_canvas_read_v1($pdo,$owner,7,$existing,1);
    canvas_pipeline_check(str_contains($report['initiative_draft'],'private draft with this name')&&$again['revision']===$saved['revision']
        &&!$again['canvas']['active_revision']&&$again['canvas']['draft_revision']===1,'Compare the existing draft before proposing any duplicate build');
}
$before=count(canvas_pipeline_runs('initiative.prepare'));
vp3_initiative_schedule_direct_canvas_v1($pdo,$owner,$binding);
canvas_pipeline_check(count(canvas_pipeline_runs('initiative.prepare'))===$before,'The same recurring evidence cannot queue the same proposal twice');
echo "APP_SUGGESTIONS_V5=PASS\n";
