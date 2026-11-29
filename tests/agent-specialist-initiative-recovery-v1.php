<?php
declare(strict_types=1);

// Exercise installed SM1 with the native owner, task reader, queue, lease,
// failure receipts, recovery transaction and recovered Office worker.
require_once dirname(__DIR__).'/includes/agent-brain-v82.php';
define('VP3_EMAIL_CANVAS_PIPELINE_FIXTURE',true);
require __DIR__.'/fixtures/initiative-ai-settings-v1.php';
require __DIR__.'/agent-initiative-canvas-pipeline-v1.php';
require_once dirname(__DIR__).'/includes/subscription-entitlements-v340.php';
require_once dirname(__DIR__).'/includes/agent-initiative-tools-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-office-entry-work-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-office-entry-source-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-model-recovery-v1.php';

function specialist_recovery_setup_v1(PDO $pdo): void
{
    // The existing host entitlement bootstrap is a fixture; SM1 reads and
    // updates its actual installed tables and admission receipts below.
    function subscription_schema_ready(?PDO $pdo=null): bool { return table_exists('subscription_packages'); }
    function subscription_is_internal_admin(?array $user=null): bool { return ($user['role']??'')==='admin'; }
    function subscription_current_for_user_id(int $owner,?PDO $pdo=null,bool $lock=false): ?array
    {
        $pdo??=db();
        $suffix=$lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$pdo->prepare("SELECT s.*,p.name package_name FROM user_subscriptions s JOIN subscription_packages p ON p.id=s.package_id
            WHERE user_id=? AND status='active' AND starts_at<=CURRENT_TIMESTAMP AND (ends_at IS NULL OR ends_at>CURRENT_TIMESTAMP)
            ORDER BY s.id DESC LIMIT 1".$suffix);
        $q->execute([$owner]);return $q->fetch()?:null;
    }
    function subscription_current(?array $user=null): ?array { return $user?subscription_current_for_user_id((int)$user['id']):null; }
    function subscription_entitlement_row(int $package,string $key): ?array
    {
        $q=db()->prepare('SELECT is_enabled,limit_value,metadata_json FROM package_entitlements WHERE package_id=? AND capability_key=?');
        $q->execute([$package,$key]);return $q->fetch()?:null;
    }
    $pdo->exec('CREATE TABLE subscription_packages(id INTEGER PRIMARY KEY,name VARCHAR(190));
        CREATE TABLE package_entitlements(package_id INTEGER,capability_key VARCHAR(190),is_enabled INTEGER,limit_value INTEGER,metadata_json TEXT,PRIMARY KEY(package_id,capability_key));
        CREATE TABLE user_subscriptions(id INTEGER PRIMARY KEY,user_id INTEGER,package_id INTEGER,status VARCHAR(20),starts_at DATETIME,ends_at DATETIME);
        CREATE TABLE user_entitlement_grants(id INTEGER PRIMARY KEY,user_id INTEGER,capability_key VARCHAR(190),is_enabled INTEGER,limit_value INTEGER,status VARCHAR(20),starts_at DATETIME,ends_at DATETIME)');
    $pdo->exec("INSERT INTO subscription_packages VALUES(1,'Installed recovery fixture');
        INSERT INTO user_subscriptions VALUES(1,1,1,'active','2020-01-01',NULL);
        INSERT INTO package_entitlements VALUES(1,'main_ai.access',1,NULL,NULL),(1,'specialists.extra_slots',1,0,NULL)");
    vp3_specialist_management_ensure_schema_v1($pdo);
}

function specialist_recovery_check_v1(bool $ok,string $message): void
{
    ++$GLOBALS['checks'];
    if(!$ok)$GLOBALS['recoveryFailures'][]=$message;
    echo ($ok?'PASS ':'FAIL ').$message."\n";
}

function specialist_recovery_edit_v1(array $changes): void
{
    $state=vp3_specialist_management_state_v1(db(),$GLOBALS['owner']);
    vp3_specialist_management_update_v1(db(),$GLOBALS['owner'],'tasks',$state['revision'],$changes);
}

/** Create the original assignment through the real admission and failure APIs. */
function specialist_recovery_failed_v1(string $kind): array
{
    $pdo=db();$owner=$GLOBALS['owner'];
    $id=(int)$pdo->query('SELECT COALESCE(MAX(id),0)+1 FROM agent_memory_items')->fetchColumn();$ref='task:'.$id;
    $pdo->prepare("INSERT INTO agent_memory_items(id,user_id,user_agent_id,memory_type,subject,memory_text,memory_hash,
        memory_scope_version,confidence,occurrence_count,first_seen_at,last_seen_at,is_active,metadata_json)
        VALUES(?,1,7,'task','Confirm the venue booking','The venue booking needs a confirmation.',?,410,.95,1,
        CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,1,?)")
        ->execute([$id,'specialist-recovery-'.$id,json_encode(['task_status'=>'open','source_kind'=>'explicit_user'],JSON_THROW_ON_ERROR)]);
    $binding=vp3_initiative_policy_v1($owner,7);
    $scope=vp3_initiative_tools_scope_v1($pdo,$owner,$binding);
    $source=vp3_initiative_office_entry_source_v1($pdo,$scope,$binding,$ref);
    if(!$source)throw new LogicException('The actual owner task must be available.');
    $work=['binding'=>$binding,'sources'=>[$ref=>$source['revision']],'primary'=>$ref,'tool'=>$source['tool'],
        'focus'=>'Review this saved record and identify any useful next step.','report'=>true,'office_entry'=>true];
    if($kind==='rejected')$work['office_review_version']=VP3_INITIATIVE_OFFICE_REVIEW_VERSION_V1;
    $hash=vp3_initiative_office_entry_hash_v1($binding,$ref,$source['revision']);
    $runId=agent_commerce_atomic_pa2($pdo,static function()use($pdo,$owner,$work,$hash):int{
        vp3_initiative_owner_lock_v1($pdo,$owner);
        if(!vp3_initiative_enqueue_v1($pdo,$owner,'initiative.prepare',$work,$hash,$runId)||!$runId)
            throw new LogicException('The current native assignment must be admitted.');
        return $runId;
    });
    $diagnostic=['failure_phase'=>'tool','failure_cause'=>'unconfirmed'];
    if($kind==='legacy')$diagnostic['model_diagnostic']='invalid_response';
    agent_worker_cloud_result_v1910($pdo,$owner,canvas_pipeline_claim($runId),false,
        'Fixture provider response failed.',$diagnostic,'model_unavailable',false);
    $old=gmdate('Y-m-d H:i:s',time()-600);
    $pdo->prepare('UPDATE agent_workflow_actions SET available_at=?,started_at=?,completed_at=? WHERE run_id=?')
        ->execute([gmdate('Y-m-d H:i:s',time()-900),gmdate('Y-m-d H:i:s',time()-800),$old,$runId]);
    $row=agent_workflow_row_v1400($pdo,1,$runId);
    $q=$pdo->prepare('SELECT * FROM agent_workflow_receipts WHERE run_id=? ORDER BY id');$q->execute([$runId]);
    return ['kind'=>$kind,'id'=>$runId,'work'=>$work,'hash'=>$hash,
        'source_key'=>vp3_initiative_office_entry_key_v1($binding,$ref),'row'=>$row,'receipts'=>$q->fetchAll(),
        'meter_time'=>$old];
}

function specialist_recovery_meter_v1(array $case,bool $unknown=false): string
{
    $legacy=$case['kind']==='legacy';
    $key=hash('sha256','specialist-recovery:'.$case['id'].':'.($unknown?'unknown':'known'));
    db()->prepare("INSERT INTO ai_execution_ledger(user_id,agent_id,conversation_id,run_id,service_key,service_stage,
        service_attempt_key,service_job_key,service_status,is_background,usage_known,credential_source,
        output_tokens,total_tokens,cloud_tokens_charged,cost_rate_source,created_at)
        VALUES(1,7,11,?,'initiative','vp3.initiative-draft.v1',?,?,?,1,?,'own_key',?,?,0,?,?)")
        ->execute([$case['id'],$key,hash('sha256','run:'.$case['id']),$unknown?'unknown':($legacy?'completed':'rejected'),
            $unknown?0:1,$legacy?12:0,$legacy?50:0,$unknown?'unknown_usage':($legacy?'configured':'provider_rejected'),$case['meter_time']]);
    return $key;
}

function specialist_recovery_attempt_v1(array $case,?array $work=null): bool
{
    $pdo=db();$owner=$GLOBALS['owner'];$work??=$case['work'];
    return agent_commerce_atomic_pa2($pdo,static function()use($pdo,$owner,$case,$work):bool{
        vp3_initiative_owner_lock_v1($pdo,$owner);
        $live=vp3_initiative_access_v1($pdo,$owner,$work['binding']);
        return $case['kind']==='rejected'
            ?vp3_initiative_recover_rejected_model_run_v1($pdo,$live,$work,'initiative.prepare',$case['source_key'],$case['hash'])
            :vp3_initiative_recover_office_report_v1($pdo,$live,$work,$case['source_key'],$case['hash']);
    });
}

function specialist_recovery_preserved_v1(array $case,string $status): bool
{
    $row=agent_workflow_row_v1400(db(),1,$case['id']);
    $q=db()->prepare('SELECT * FROM agent_workflow_receipts WHERE run_id=? ORDER BY id');$q->execute([$case['id']]);
    return $row['status']===$status&&$row['goal']===$case['row']['goal']&&$row['dedupe_key']===$case['row']['dedupe_key']
        &&$q->fetchAll()===$case['receipts'];
}

$GLOBALS['recoveryFailures']=[];
specialist_recovery_setup_v1($pdo);
$state=vp3_specialist_runtime_access_v1($pdo,$owner,'tasks',true);
canvas_pipeline_check($state['ready']&&$state['management_mode']==='managed'&&$state['allowed'],
    'Tasks recovery starts with the actual installed proactive assignment policy');
canvas_pipeline_check(!empty(vp3_initiative_chat_v1($pdo,$owner,$principal,['conversation_id'=>11],'on',null)['ok']),
    'the owner enables the native Agent and Chat Initiative scope');

foreach(['rejected','legacy'] as $kind){
    $case=specialist_recovery_failed_v1($kind);
    $saved=json_decode($case['row']['goal'],true,32,JSON_THROW_ON_ERROR);
    canvas_pipeline_check(isset($saved['_specialist_management'])&&!isset($case['work']['_specialist_management']),
        $kind.': native admission retains its server stamp separately from reconstructed business work');
    specialist_recovery_check_v1(!specialist_recovery_attempt_v1($case)&&specialist_recovery_preserved_v1($case,'failed'),
        $kind.': missing meter proof cannot recover or alter the original failure');
    specialist_recovery_meter_v1($case);$unknown=specialist_recovery_meter_v1($case,true);
    specialist_recovery_check_v1(!specialist_recovery_attempt_v1($case)&&specialist_recovery_preserved_v1($case,'failed'),
        $kind.': one known attempt cannot conceal another attempt with unknown usage');
    $pdo->prepare('DELETE FROM ai_execution_ledger WHERE service_attempt_key=?')->execute([$unknown]);
    specialist_recovery_check_v1(!specialist_recovery_attempt_v1($case,array_replace($case['work'],['focus'=>'Different work']))
        &&!specialist_recovery_attempt_v1($case,$case['work']+['_extra_authority'=>true])
        &&specialist_recovery_preserved_v1($case,'failed'),
        $kind.': exact business fields and additional internal-looking fields remain bound');
    $recovered=specialist_recovery_attempt_v1($case);
    specialist_recovery_check_v1($recovered&&specialist_recovery_preserved_v1($case,'approved'),
        $kind.': settled eligible work recovers its original run, full saved goal, deduplication and first receipt');
    if($recovered){
        $calls=0;
        $result=vp3_initiative_execute_v1($pdo,$owner,canvas_pipeline_claim($case['id']),
            static function(string $prompt,string $protocol)use(&$calls):string{
                $calls++;
                if($protocol!==VP3_INITIATIVE_OFFICE_REPORT_PROTOCOL_V1||!str_contains($prompt,'venue booking'))
                    throw new LogicException('Recovery must execute the native source-exact Office contract.');
                return '{"office_disposition":"review","draft":"The venue booking still needs confirmation.","owner_attention":false}';
            });
        specialist_recovery_check_v1($result['ok']&&$calls===1
            &&canvas_pipeline_count('agent_workflow_receipts','run_id='.$case['id'])===2,
            $kind.': the recovered worker completes its exact private report with a new receipt on the same run');
    }

    $stale=specialist_recovery_failed_v1($kind);specialist_recovery_meter_v1($stale);
    specialist_recovery_edit_v1(['enabled'=>false]);specialist_recovery_edit_v1(['enabled'=>true]);
    specialist_recovery_check_v1(!specialist_recovery_attempt_v1($stale)&&specialist_recovery_preserved_v1($stale,'failed'),
        $kind.': disable and re-enable cannot refresh the old assignment or reopen its failed run');

    $background=specialist_recovery_failed_v1($kind);specialist_recovery_meter_v1($background);
    specialist_recovery_edit_v1(['activity_mode'=>'on_request']);
    specialist_recovery_check_v1(!specialist_recovery_attempt_v1($background)&&specialist_recovery_preserved_v1($background,'failed'),
        $kind.': owner-request-only settings deny background recovery');
    specialist_recovery_edit_v1(['activity_mode'=>'proactive']);

    $missing=specialist_recovery_failed_v1($kind);specialist_recovery_meter_v1($missing);
    $goal=json_decode($missing['row']['goal'],true,32,JSON_THROW_ON_ERROR);unset($goal['_specialist_management']);
    $missing['row']['goal']=json_encode($goal,JSON_THROW_ON_ERROR);
    $pdo->prepare('UPDATE agent_workflow_runs SET goal=? WHERE id=?')->execute([$missing['row']['goal'],$missing['id']]);
    specialist_recovery_check_v1(!specialist_recovery_attempt_v1($missing)&&specialist_recovery_preserved_v1($missing,'failed'),
        $kind.': an unstamped installed assignment requires a new admission instead of recovery');

    $tampered=specialist_recovery_failed_v1($kind);specialist_recovery_meter_v1($tampered);
    $goal=json_decode($tampered['row']['goal'],true,32,JSON_THROW_ON_ERROR);
    $goal['_specialist_management']['entitlement_revision']=str_repeat('0',64);
    $tampered['row']['goal']=json_encode($goal,JSON_THROW_ON_ERROR);
    $pdo->prepare('UPDATE agent_workflow_runs SET goal=? WHERE id=?')->execute([$tampered['row']['goal'],$tampered['id']]);
    specialist_recovery_check_v1(!specialist_recovery_attempt_v1($tampered)&&specialist_recovery_preserved_v1($tampered,'failed'),
        $kind.': a mismatched saved policy receipt is never replaced during recovery');
}
if($GLOBALS['recoveryFailures'])throw new RuntimeException(implode("\n",$GLOBALS['recoveryFailures']));
echo 'SPECIALIST_INITIATIVE_RECOVERY_V1=PASS ('.$checks.' assertions, '.($mysql?'mysql':'sqlite').")\n";
