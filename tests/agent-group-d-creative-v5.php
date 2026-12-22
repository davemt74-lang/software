<?php
declare(strict_types=1);

require __DIR__.'/agent-specialist-initiative-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-work-cycle-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-review-v2.php';
require_once dirname(__DIR__).'/includes/agent-specialist-creative-v5.php';
require_once dirname(__DIR__).'/includes/agent-initiative-specialist-reports-v1.php';
require_once dirname(__DIR__).'/includes/production-workspace-v1.php';
require_once dirname(__DIR__).'/includes/production-cut-inputs-v5.php';

$binding=vp3_initiative_policy_v1($one,17);
if(!column_exists('users','role'))$pdo->exec('ALTER TABLE users ADD COLUMN role TEXT');
$pdo->exec("UPDATE users SET role='admin' WHERE id=1");
$one['role']='admin';
vp3_agent_memory_scope_set_current_v410(1,17);
vp3_role_install_v3($pdo);
require __DIR__.'/fixtures/video-shot-v5.php';
$scope=vp3_role_scope_v3($one,$binding);
foreach(['production','video'] as $id){
    si_edit($id,['enabled'=>true,'activity_mode'=>'on_request']);
    scope_check(!vp3_specialist_runtime_access_v1($pdo,$one,$id,true)['allowed'],$id.' cannot review privately while on request');
    si_edit($id,['enabled'=>true,'activity_mode'=>'proactive']);
}
$pdo->beginTransaction();
vp3_initiative_owner_lock_v1($pdo,$one);
vp3_specialist_cycle_tick_v1($pdo,$one,$binding,time()-601);
$pdo->commit();
$seen=[];
for($pass=0;$pass<6;$pass++){
    $claims=vp3_review_reserve_v2($pdo,$one,$binding);
    if(!$claims)break;
    $seen+=vp3_review_discover_v2($pdo,$one,$binding,$claims,[]);
}
scope_check(($seen['production']??null)==='ready'&&($seen['video']??null)==='ready',
    'independent Production and Video sweeps inspect a shot before a phone assignment exists');
$read=static function()use($pdo,$one,$binding){
    $coverage=[];
    return vp3_creative_reports_v5($pdo,$one,$binding,$coverage);
};
$reports=$read();
$captures=array_filter($reports,static fn($r)=>$r['source_kind']==='production_capture');
scope_check(array_column($captures,'specialist')===['production','video']&&count(array_unique(array_column($captures,'shot_key')))===1
    &&array_column($captures,'capture_state')===['unassigned','unassigned']&&!str_contains(json_encode($captures),'DO NOT COPY'),
    'the same shot reaches both specialists with one shared identity and no raw instructions');
$decisions=vp3_creative_decisions_v5($captures);
scope_check(count($decisions)===1&&reset($decisions)['reviewed_by']===['production','video']
    &&vp3_creative_decisions_v5(array_reverse($captures,true))===$decisions,
    'the same outstanding shot creates one OB1 decision regardless of which reviewer finished first');
$waiting=vp3_role_stage_v3($pdo,$one,$binding,['report_keys'=>$decisions],time());
$again=vp3_role_stage_v3($pdo,$one,$binding,['report_keys'=>$decisions],time());
scope_check(count($waiting)===1&&$waiting===$again,'replaying the same two specialist receipts leaves a single decision for OB1');
$raw=json_encode(vp3_review_load_v2($pdo,1,17)).json_encode(vp3_role_rows_v3($pdo,$scope,'report',time()));
scope_check(!str_contains($raw,'Opening wide shot')&&!str_contains($raw,'DO NOT COPY'),'progress and Top of Mind keep only scoped hashes');
$target=$waiting[0];
$payload=['binding'=>$binding,'sources'=>[],'report_only'=>$target];
vp3_initiative_enqueue_v1($pdo,$one,'initiative.plan',$payload,hash('sha256','current production report'),$run);
$observe=0;
$result=vp3_initiative_execute_v1($pdo,$one,scope_claim($one,$run),
    static function(string $prompt,string $protocol)use(&$observe){
        $packet=json_decode($prompt,true,64,JSON_THROW_ON_ERROR);
        if($protocol!=='vp3.initiative-plan.v1'||($packet['specialist_reports'][0]['subject']??null)!=='Opening wide shot'
            ||($packet['specialist_reports'][0]['reviewed_by']??[])!==['production','video']||empty($packet['creative_review'])
            ||str_contains($prompt,'DO NOT COPY')||db()->inTransaction())throw new LogicException('Unexpected OB1 input');
        ++$observe;
        return '{"jobs":[]}';
    },allowDelivery:false);
scope_check($result['ok']&&$observe===1,'a real governed OB1 assessment receives the verified risk without opening Chat');
$left=vp3_role_stage_v3($pdo,$one,$binding,['report_keys'=>$decisions],time());
scope_check($left===[],'the same reviewed risk does not create a new assessment');
$pdo->prepare("UPDATE vp3_story_shots_v1 SET title='Wide replacement' WHERE id=?")->execute([$ids(11)]);
scope_check(!array_intersect_key($read(),$captures),'retiring a shot invalidates the old finding before the next sweep');
$blocked=false;
try{vp3_initiative_specialist_report_only_v1($pdo,$one,$binding,$target);}
catch(Vp3InitiativeSourcesChangedV1){$blocked=true;}
scope_check($blocked,'a stale reminder cannot reopen a replaced shot');
for($i=2;$i<=14;$i++)$add($i,'Take '.$i);
$access=vp3_specialist_runtime_access_v1($pdo,$one,'production',true);
$stamp=vp3_specialist_runtime_stamp_v1($access);
$page=vp3_creative_discovery_v5($pdo,$one,$binding,'production',['stamp'=>$stamp]);
$tail=vp3_creative_discovery_v5($pdo,$one,$binding,'production',['stamp'=>$stamp,'review_offset'=>$page['review_offset']]);
scope_check($page['coverage']==='limited'&&$page['found']===12&&$page['more_records']&&$tail['found']===2
    &&$tail['review_offset']===0&&!array_intersect($page['creative_keys'],$tail['creative_keys']),
    'fourteen planned shots rotate in bounded private pages without duplicate checks or false completion');
si_edit('production',['activity_mode'=>'on_request']);
$denied=false;
try{vp3_creative_discovery_v5($pdo,$one,$binding,'production',['stamp'=>$stamp]);}catch(Vp3SpecialistUnavailableV1){$denied=true;}
scope_check($denied,'a changed proactive grant stops further inspection');
$audio=['fps'=>30,'inputs'=>['track:32'=>['type'=>'audio','path'=>'SECRET_TRACK'],'asset:5'=>['type'=>'audio']],
    'clips'=>[
        ['input'=>'track:32','type'=>'audio','trim'=>10,'from'=>0,'to'=>600,'gain'=>1],
        ['input'=>'track:32','type'=>'audio','trim'=>40,'from'=>720,'to'=>900,'gain'=>1],
        ['input'=>'asset:5','type'=>'audio','trim'=>0,'from'=>1,'to'=>60,'gain'=>0],
    ]];
$spans=vp3_cut_audio_spans_v5($audio);
scope_check($spans===['fps'=>30,'sources'=>['track:32'=>[
    ['trim_ms'=>10000,'from'=>0,'to'=>600],['trim_ms'=>40000,'from'=>720,'to'=>900]]]],
    'the soundtrack comparison keeps both inserts, omits silent audio and never exposes private source paths');
unset($audio['inputs']['track:32']);
scope_check(vp3_cut_audio_spans_v5($audio)===[],'an unidentified version cannot establish an audio match');
$failed=false;
try{vp3_cut_check_plan_v5($pdo,1,1,$audio);}catch(RuntimeException $e){$failed=$e->getCode()===409;}
scope_check($failed,'an unidentified source cannot be used to render or approve a new export');
echo "GROUP_D_CREATIVE_V5=PASS\n";
