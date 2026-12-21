<?php
declare(strict_types=1);
define('VP3_EMAIL_CANVAS_PIPELINE_FIXTURE',true);
require __DIR__.'/agent-initiative-canvas-pipeline-v1.php';
require_once __DIR__.'/../includes/agent-coordination-schedule-v1.php';
require_once __DIR__.'/../includes/agent-coordination-canvas-v1.php';
vp3_coding_canvas_command_grants_install_v1($pdo);
vp3_initiative_chat_v1($pdo,$owner,$principal,['conversation_id'=>11],'on',null);
$binding=vp3_initiative_policy_v1($owner,7);
$code=['html'=>'<main>Work</main>','css'=>'','js'=>''];
$grant=static function(string $id,bool $review)use($pdo,$owner){
    $app=vp3_coding_canvas_require_row_v1($pdo,1,7,$id);
    $s=vp3_coding_canvas_command_settings_v1($pdo,$app);
    vp3_coding_canvas_commands_save_v1($pdo,$owner,7,11,$id,[
        'app_data'=>['app_access'=>false,'specialist_review'=>$review],
        'gmail'=>['app_access'=>false,'specialist_review'=>false,'scope'=>null]],$s['revision']);
};
$apps=[];
for($i=1;$i<=26;++$i){
    $id=$apps[$i]=sprintf('7f000000-0000-4000-8000-%012d',$i);
    $tasks=[];
    for($j=1;$j<=($i===1?31:1);++$j)$tasks[]=['id'=>'row'.$j,'title'=>"Private task $i / $j",
        'status'=>($i===1&&$j<=30)||$i===26?'blocked':'open','priority'=>$j===31?'low':'normal'];
    if($i===2)$tasks[]=$tasks[0];
    $saved=vp3_coding_canvas_save_draft_v1($pdo,$owner,7,11,$id,"Owner app $i",$code,['tasks'=>$tasks],commands:['app-data']);
    vp3_coding_canvas_mark_tested_v1($pdo,$owner,7,$id,1,$saved['state']['revision']);
    vp3_coding_canvas_activate_v1($pdo,$owner,7,$id,1,null);
    $grant($id,true);
}
$draft=vp3_coding_canvas_save_draft_v1($pdo,$owner,7,11,$apps[26],'Owner app 26',$code,[],0,null,1,['app-data']);
$scan=static function(bool $rollback=false)use($pdo,$owner,$binding){
    return vp3_initiative_in_scope_v1($owner,7,static function()use($pdo,$owner,$binding,$rollback){
        $pdo->beginTransaction();
        $result=vp3_coordination_scan_page_v5($pdo,$owner,$binding,0);
        $rollback?$pdo->rollBack():$pdo->commit();
        return $result;
    });
};
$first=$scan(true);
canvas_pipeline_check(($first['canvas_scan']['ambiguous']??null)===1&&$first['coverage']['canvas']==='limited',
    'Ambiguous IDs receive no decision and the incomplete page remains visible');
$all=[];$passes=[];
for($n=1;$n<=6;++$n){
    $pdo->exec("UPDATE vp3_coding_canvases_v1 SET updated_at=CURRENT_TIMESTAMP WHERE id<'".$apps[26]."'");
    $result=$scan();
    if($n===1)canvas_pipeline_check(array_keys($first['items'])===array_keys($result['items']),'A rolled-back review cannot consume the page');
    foreach($result['items'] as $ref=>$item)if($item['specialist']==='canvas'){$all[$ref]=$item;$passes[$ref]??=$n;}
}
$ref=static fn($i,$j)=>'canvas:'.$apps[$i].':'.hash('sha256','tasks:row'.$j);
canvas_pipeline_check(count($all)===55&&!isset($all[$ref(2,1)])&&$passes[$ref(26,1)]===2&&$passes[$ref(1,31)]<=5,
    'All 55 unambiguous records were inspected including app 26 and the quiet row behind thirty blockers');
$before=vp3_coding_canvas_read_v1($pdo,$owner,7,$apps[26],2);
$pdo->exec("INSERT INTO chat_conversations(id,user_id,user_agent_id) VALUES(88026,1,7)");
$library=static function($cid)use($pdo,$owner,$apps){
    $live=vp3_coding_canvas_scope_v1($pdo,$owner,7,$cid);
    return array_column(vp3_coding_canvas_list_v1($pdo,$live),null,'id')[$apps[26]]??null;
};
require_once dirname(__DIR__).'/includes/agent-specialist-apps-v5.php';
$codingStamp=vp3_specialist_runtime_stamp_v1(vp3_specialist_runtime_access_v1($pdo,$owner,'coding',true));
$review=vp3_app_discovery_v5($pdo,$owner,$binding,'coding',['stamp'=>$codingStamp]);
canvas_pipeline_check($review['coverage']==='ready'&&$review['found']===1&&!str_contains(json_encode($review),$apps[26]),
    'Coding inspects only the authorized private draft while Canvas reviews the active app');
$entry=$library(11);
canvas_pipeline_check($entry&&$entry===$library(88026)&&$entry['conversation_id']===11&&$entry['draft_revision']===2&&$entry['active_revision']===1,
    'The original and second private Chat share one owner entry without moving its origin, active version or draft');
try{
    vp3_coding_canvas_command_grant_v1($pdo,$owner,7,11,$apps[26],1,'app-data','app_access');
    throw new LogicException('Review must not imply app access');
}catch(RuntimeException $error){canvas_pipeline_check($error->getCode()===403,'Review access cannot grant app-data access to the app');}
$exact=vp3_coordination_sources_v1($pdo,$owner,$binding,[$ref(26,1)]);
canvas_pipeline_check(isset($exact['items'][$ref(26,1)])&&$before['canvas']['active_revision']===1,'Exact rechecks ignore scan position and read the active revision');
$grant($apps[26],false);
$exact=vp3_coordination_sources_v1($pdo,$owner,$binding,[$ref(26,1)]);
$after=vp3_coding_canvas_read_v1($pdo,$owner,7,$apps[26],2);
canvas_pipeline_check(!$exact['items']&&$before['revision']===$after['revision']&&$before['canvas']===$after['canvas'],
    'Revoking data review denies the next read and preserves the private draft, app and active version');
echo 'CANVAS_ROTATION_V5=PASS blocker_pass='.$passes[$ref(26,1)].' quiet_pass='.$passes[$ref(1,31)]."\n";
