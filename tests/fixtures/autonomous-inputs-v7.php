<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'||!defined('VP3_TRIAL_RECOVERY_V7'))throw new LogicException('Private test only.');
require_once __DIR__.'/profile-specialist-data-v1.php';
require_once __DIR__.'/profile-commerce-followthrough-data-v1.php';

// Split the saved reply from the matching authority event. The reader must hold
// the first statement until the import has supplied both halves on this account.
function trial_profile_start_v7(PDO $pdo):array
{
    if(!$pdo instanceof InitiativeScopePDO||$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite'
        ||'sqlite:'.$pdo->query('PRAGMA database_list')->fetch()['file']!==getenv('VP3_IMAGE_TEST_DSN'))
        throw new LogicException('Private SQLite fixture required.');
    $GLOBALS['profileSpecialistCapabilities']=['profile_agent.access'=>true,'profile_chat.access'=>true];
    $data=profile_specialist_fixture_settled_v1($pdo,1,18);
    $q=$pdo->prepare('SELECT * FROM profile_events WHERE id=? AND owner_user_id=1');
    $q->execute([$data['event']]);
    $event=$q->fetch(PDO::FETCH_ASSOC);
    $pdo->prepare('DELETE FROM profile_events WHERE id=? AND owner_user_id=1')->execute([$event['id']]);
    $pdo->exec('ALTER TABLE agent_commerce_payments_v800 ADD COLUMN id INTEGER;
        UPDATE agent_commerce_payments_v800 SET id=order_id');
    profile_analytics_period_fixture_schema_v1($pdo);
    profile_analytics_period_fixture_table_v1($pdo,'agent_commerce_products_v800',[
        'product_type'=>"TEXT DEFAULT 'digital'",'deposit_cents'=>'INTEGER DEFAULT 0']);
    profile_analytics_period_fixture_table_v1($pdo,'agent_commerce_product_bindings_v800',
        ['binding_type'=>'TEXT','binding_id'=>'INTEGER']);
    profile_commerce_fixture_schema_v7($pdo);
    return $event;
}

function trial_catalog_v7(PDO $pdo):void
{
    $pdo->exec("INSERT INTO agent_commerce_products_v800(id,owner_user_id,product_key,title,is_active,description,
        payment_mode,provider_mode,price_cents,currency,fulfillment_type,metadata_json,updated_at)
        VALUES(992101,1,'profile:analytics-992101','Controlled product',1,'Controlled product',
        'full','guest_choice',1200,'usd','digital','{\"profile_visibility\":\"public\"}',CURRENT_TIMESTAMP)");
    profile_commerce_fixture_catalog_v7($pdo,1,17,170,strtotime('today UTC'));
}

function trial_watch_v7(PDO $pdo,array $one,array $watched):bool
{
    $now=time();
    $claim=vp3_github_watch_claim_v1($pdo,$watched,$now);
    if(!$claim)return false;
    $record=['repository'=>'fixture/private-source','number'=>21,'head'=>str_repeat('c',40),'base_sha'=>str_repeat('a',40),
        'title'=>'Controlled watch','state'=>'running','counts'=>['success'=>1,'failure'=>0,'queued'=>0,'running'=>1],
        'checks'=>[],'workflows'=>[],'observed_epoch'=>$now,'url'=>'https://github.com/fixture/private-source/pull/21'];
    if(!vp3_github_watch_complete_v1($pdo,$claim,vp3_github_grant_v1($pdo,$one),$record,$now))
        throw new LogicException('Watch lease changed.');
    return true;
}

// Recheck the exact repository, number and head through the separate
// coordination reader. A successful watch never proves an entire repository.
function trial_exact_observation_v7(PDO $pdo,array $one,array $binding):bool
{
    $ref=hash('sha256','fixture/private-source|21|'.str_repeat('c',40));
    $scope=vp3_initiative_tools_scope_v1($pdo,$one,$binding);
    $current=vp3_coordination_github_sources_v1($pdo,$scope,[$ref],new DateTimeImmutable());
    return $current['coverage']==='ready'&&array_keys($current['items'])===['github:'.$ref]
        &&$current['items']['github:'.$ref]['status']==='running';
}

const TRIAL_SITE_INSTANCE_V7='00000000-0000-4000-8000-000000000001';

function trial_site_setup_v7(PDO $pdo):void
{
    $id=sprintf('%032x',1);
    $row=vp3_gelato_connection_v1($pdo,1,$id);
    $row['instance_id']=TRIAL_SITE_INSTANCE_V7;
    $token=ai_encrypt_secret_with_key('fm2_'.str_repeat('x',43),vp3_gelato_token_key_v1($row,true));
    $pdo->prepare('UPDATE vp3_gelato_connections_v1 SET instance_id=?,token_ciphertext=? WHERE id=? AND owner_user_id=1')
        ->execute([$row['instance_id'],$token,$id]);
    $revision=vp3_connected_sites_report_grant_v1(vp3_gelato_connection_v1($pdo,1,$id));
    $pdo->prepare('UPDATE vp3_connected_site_reports_v1 SET grant_revision=? WHERE owner_user_id=1 AND connection_id=? AND location_id=1')
        ->execute([$revision,$id]);
}

function trial_site_transport_v7(?array $body=null,?string $bearer=null):array
{
    $common=['ok'=>true,'instanceId'=>TRIAL_SITE_INSTANCE_V7];
    if($body===null&&$bearer===null)return $common+['schema'=>'food-monster-vp3-v1','capabilities'=>['tickets.open.read'],
        'pairing'=>'admin-issued-one-time-code','authentication'=>'bearer'];
    if($body!==['action'=>'tickets.open.read','locationId'=>1,'limit'=>50]||$bearer!=='fm2_'.str_repeat('x',43))
        throw new LogicException('Unexpected site read.');
    return $common+['schema'=>'food-monster-vp3-operations-v1','connectionId'=>sprintf('%032x',1),
        'agentName'=>'Shop','capability'=>'tickets.open.read','location'=>['id'=>1,'name'=>'PRIVATE LOCATION','timezone'=>'UTC'],
        'asOf'=>gmdate('c'),'source'=>['label'=>'Fixture POS','path'=>'/pos.php'],'data'=>['tickets'=>[],'truncated'=>false]];
}

function trial_site_receipt_v7(PDO $db,array $claim,array $goal,array $result):bool
{
    $target=$goal['connected_site_target']??[];
    $id=sprintf('%032x',1);
    if(empty($result['ok'])||($target['connection_id']??'')!==$id||($target['location_id']??0)!==1)return false;
    $q=$db->prepare("SELECT a.result_json, p.result_json AS proof FROM agent_workflow_runs r
        JOIN agent_workflow_actions a ON a.run_id=r.id AND a.owner_user_id=r.owner_user_id
        JOIN agent_workflow_receipts p ON p.run_id=r.id AND p.action_id=a.id AND p.owner_user_id=r.owner_user_id
        WHERE r.id=? AND a.id=? AND p.id=? AND r.owner_user_id=1 AND r.agent_id=17
            AND r.status='completed' AND a.status='completed' AND p.status='completed'
            AND r.capability_key='initiative.prepare' AND a.capability_key=r.capability_key
            AND r.source_kind='agent_initiative' AND r.source_key=? AND p.attempt_no=a.attempt_count AND p.executor='cloud'");
    $q->execute([$claim['run_id'],$claim['action']['id'],$result['receipt']['receipt_id']??0,
        vp3_initiative_connected_sites_key_v1($target)]);
    $action=$q->fetch(PDO::FETCH_ASSOC);
    $site=vp3_connected_sites_report_row_v1($db,1,$id,1);
    $data=json_decode($action['result_json']??'{}',true);
    return $action&&$data===json_decode($action['proof'],true)
        &&($data['effect_state']??null)==='connected_site_scan_checked'&&($data['source_coverage']??null)==='ready'
        &&($site['state']??null)==='ready'&&$site['grant_revision']===$target['grant_revision']
        &&(int)$site['checked_at']>$target['checked_at']&&(int)$site['verified_at']>=$target['checked_at']
        &&(int)$site['tickets_checked']===0;
}

// Local transport only. Exercise the authorized GitHub list reader separately
// from the watch receipt. A cached PR alone proves nothing about the list.
function trial_github_setup_v7(PDO $pdo):void
{
    require_once dirname(__DIR__,2).'/includes/agent-github-specialist-v1.php';
    require_once dirname(__DIR__,2).'/includes/agent-github-repairs-schema-v1.php';
    require_once dirname(__DIR__,2).'/includes/chat-github-watches-schema-v1.php';
    require_once dirname(__DIR__,2).'/includes/chat-github-dependencies-schema-v1.php';
    vp3_github_repairs_install_v1($pdo);
    vp3_chat_github_watches_install_v1($pdo);
    vp3_github_dependencies_install_v1($pdo);
    $pdo->prepare("UPDATE agent_connections_v1 SET access_token_enc=? WHERE owner_user_id=1 AND provider='github' AND id=81")
        ->execute([ai_encrypt_secret('offline-only')]);
}

function trial_pull_v7():array
{
    return ['number'=>21,'state'=>'open','title'=>'Controlled watch','head'=>['sha'=>str_repeat('c',40)],
        'base'=>['repo'=>['id'=>81,'full_name'=>'fixture/private-source'],'sha'=>str_repeat('a',40)]];
}

function trial_github_list_v7(PDO $pdo,array $one,?array $pulls=null,int $page=1):void
{
    $pulls??=[trial_pull_v7()];
    vp3_github_discover_v1($pdo,$one,81,$page,static function(string $path,string $token)use($pulls,$page):array{
        if($token!=='offline-only')throw new LogicException('Expected private GitHub fixture.');
        return ['status'=>200,'body'=>match($path){
            '/repos/fixture/private-source'=>['id'=>81],
            '/repos/fixture/private-source/pulls?state=open&sort=updated&direction=desc&per_page=10&page='.$page=>$pulls,
            default=>throw new LogicException('Unexpected GitHub request.'),
        }];
    });
}

function trial_github_transport_v7(string $path,string $token):array
{
    if($token!=='offline-only')throw new LogicException('Expected private GitHub fixture.');
    $prefix='/repos/fixture/private-source';
    $head=str_repeat('c',40);
    return ['status'=>200,'body'=>match($path){
        $prefix=>['id'=>81],
        $prefix.'/pulls/21'=>trial_pull_v7(),
        $prefix.'/commits/'.$head.'/check-runs?filter=latest&per_page=100&page=1'=>
            ['total_count'=>1,'check_runs'=>[['id'=>1,'head_sha'=>$head,'name'=>'Controlled run','status'=>'in_progress']]],
        $prefix.'/actions/runs?head_sha='.$head.'&per_page=100&page=1'=>['total_count'=>0,'workflow_runs'=>[]],
        $prefix.'/pulls/21/reviews?per_page=100&page=1'=>[],
        $prefix.'/commits/'.$head.'/status?per_page=100'=>['total_count'=>0,'statuses'=>[]],
        $prefix.'/pulls?state=open&sort=updated&direction=desc&per_page=10&page=1'=>[trial_pull_v7()],
        default=>throw new LogicException('Unexpected GitHub request.'),
    }];
}

function trial_github_background_v7(PDO $pdo,array $one,array $watched):bool
{
    $ctx=vp3_github_repo_access_v1($pdo,$one,81,false,'trial_github_transport_v7');
    return vp3_github_watch_inventory_v7($pdo,$ctx,$watched);
}
