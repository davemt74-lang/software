<?php
declare(strict_types=1);

// Reuse the native email/Canvas fixture with real Brain/Soul and installed SM1.
// Only provider responses and the host's existing native permissions are fixtures.
require_once dirname(__DIR__).'/includes/agent-brain-v82.php';
define('VP3_CURIOSITY_EMAIL_PIPELINE_FIXTURE',true);
require __DIR__.'/agent-initiative-email-canvas-pipeline-v1.php';
require_once dirname(__DIR__).'/includes/subscription-entitlements-v340.php';
require_once dirname(__DIR__).'/includes/agent-initiative-email-canvas-start-v1.php';

function specialist_email_setup_v1(PDO $pdo): void
{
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
    $pdo->exec("INSERT INTO subscription_packages VALUES(1,'Installed email Canvas fixture');
        INSERT INTO user_subscriptions VALUES(1,1,1,'active','2020-01-01',NULL)");
    foreach(['main_ai.access','specialists.extra_slots','specialist.gmail.access','specialist.coding.access'] as $key){
        $pdo->prepare('INSERT INTO package_entitlements VALUES(1,?,1,?,NULL)')->execute([$key,$key==='specialists.extra_slots'?2:null]);
    }
    vp3_specialist_management_ensure_schema_v1($pdo);
}
function specialist_email_edit(array $changes): void
{
    $state=vp3_specialist_management_state_v1(db(),$GLOBALS['owner']);
    vp3_specialist_management_update_v1(db(),$GLOBALS['owner'],'coding',$state['revision'],$changes);
}

specialist_email_setup_v1($pdo);
$state=vp3_specialist_management_state_v1($pdo,$owner);
vp3_specialist_management_update_v1($pdo,$owner,'gmail',$state['revision'],['enabled'=>true,'activity_mode'=>'proactive']);
if(defined('VP3_PROPOSAL_ONLY_V5'))return;
specialist_email_edit(['enabled'=>true,'activity_mode'=>'on_request']);
vp3_role_install_v3($pdo);
$state=vp3_specialist_runtime_access_v1($pdo,$owner,'coding');
canvas_pipeline_check($state['ready']&&$state['management_mode']==='managed'&&$state['allowed']
    && !vp3_specialist_runtime_access_v1($pdo,$owner,'coding',true)['allowed'],
    'the installed package permits owner-requested Coding while autonomous Coding remains off');
canvas_pipeline_check(!empty(vp3_initiative_chat_v1($pdo,$owner,$principal,['conversation_id'=>11],'on',null)['ok']),
    'the real owner enables the native linked Initiative scope');
canvas_pipeline_email_seed($pdo,$owner,$mysql);
$request=agent_event_uuid_v1920();
$manual=vp3_initiative_email_canvas_start_v1($pdo,$owner,7,11,$request);
$run=agent_workflow_row_v1400($pdo,1,$manual['preparation_run_id']);
$goal=json_decode($run['goal'],true,16,JSON_THROW_ON_ERROR);
$count=canvas_pipeline_count('agent_workflow_runs');
canvas_pipeline_check(vp3_initiative_email_canvas_start_verify_v1($pdo,$owner,$goal)
    && $goal['_specialist_management']===vp3_specialist_runtime_stamp_v1($state)
    && vp3_initiative_email_canvas_start_v1($pdo,$owner,7,11,$request)===$manual
    && canvas_pipeline_count('agent_workflow_runs')===$count
    && !vp3_initiative_email_canvas_start_available_v1($pdo,$owner,7,11),
    'installed explicit start seals its current assignment and retries the same deduplicated workflow');
$altered=$goal;$altered['_specialist_management']['generation']++;
canvas_pipeline_check(!vp3_initiative_email_canvas_start_verify_v1($pdo,$owner,$altered)
    && !vp3_initiative_email_canvas_start_verify_v1($pdo,$owner,array_replace($goal,['focus'=>'Changed owner request']))
    && !vp3_initiative_email_canvas_start_verify_v1($pdo,$owner,$goal+['_extra_authority'=>true]),
    'installed owner proof rejects altered stamp, altered request, and extra internal-looking fields');
$prepared=vp3_initiative_execute_v1($pdo,$owner,canvas_pipeline_claim($manual['preparation_run_id']),canvas_pipeline_email_model($goal['primary']));
canvas_pipeline_check($prepared['ok'],'the installed foreground preparation verifies the complete owner seal');
$output=canvas_pipeline_result($manual['preparation_run_id'])['initiative_tool_result']['output'];
$codingRun=$output['coding_run_id']??0;
$generate=static function(...$args): array {
    canvas_pipeline_check(($args[8]['_specialist_runtime']??null) instanceof Vp3SpecialistRuntimeV1
        && $args[8]['_specialist_runtime']->specialist()==='coding'
        && $args[8]['_specialist_runtime']->receipt()['specialist_soul_revision']!=='',
        'the installed Coding continuation receives its sealed private Soul snapshot');
    return canvas_pipeline_email_generate(...array_slice($args,0,6));
};
canvas_pipeline_check(($output['status']??null)==='draft_queued'&&$codingRun>0
    && vp3_coding_canvas_execute_v1($pdo,$owner,canvas_pipeline_claim($codingRun),$generate)['ok'],
    'the installed owner request saves its private draft with Auto Build and proactive Coding off');

canvas_pipeline_email_observe($pdo,$owner,2,1);
$request=agent_event_uuid_v1920();
$queued=vp3_initiative_email_canvas_start_v1($pdo,$owner,7,11,$request);
specialist_email_edit(['enabled'=>false]);specialist_email_edit(['enabled'=>true]);
$calls=0;
$late=vp3_initiative_execute_v1($pdo,$owner,canvas_pipeline_claim($queued['preparation_run_id']),
    static function()use(&$calls): string { $calls++;throw new LogicException('A revoked request cannot call a provider.'); });
canvas_pipeline_check(!$late['ok']&&$late['reason']==='specialist_unavailable'&&$calls===0,
    'disable and re-enable fence the previously signed owner request before preparation inference');
$count=canvas_pipeline_count('agent_workflow_runs');
$replay=vp3_initiative_email_canvas_start_v1($pdo,$owner,7,11,$request);
canvas_pipeline_check($replay['preparation_run_id']===$queued['preparation_run_id']
    && canvas_pipeline_count('agent_workflow_runs')===$count,
    'an old explicit-start retry preserves its original assignment instead of refreshing a revoked stamp');

echo 'SPECIALIST_EMAIL_CANVAS_V1=PASS ('.$checks.' assertions, '.($mysql?'mysql':'sqlite').")\n";
