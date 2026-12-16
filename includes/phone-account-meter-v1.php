<?php
declare(strict_types=1);

require_once __DIR__.'/phone-tracking-v1.php';

/** Only the native wrapper or the server's immutable Canvas job can supply an origin. */
function vp3_phone_meter_origin_v1(PDO $pdo,int $owner,?string $generation):?array
{
    if($generation!==null){
        $row=vp3_phone_sql_v1($pdo,'SELECT actor_json,canvas_id,revision,trigger_kind FROM vp3_coding_canvas_image_requests_v1 WHERE owner_user_id=? AND generation_id=?',[$owner,$generation])->fetch(PDO::FETCH_ASSOC);
        if(!$row)throw new RuntimeException('Canvas request unavailable.',403);
        if($row['actor_json']===null)return null;
        $actor=json_decode($row['actor_json'],true,16,JSON_THROW_ON_ERROR);
        return ['scope'=>$actor['scope'],'app'=>$row['canvas_id'],'version'=>(int)$row['revision'],'automatic'=>$row['trigger_kind']!=='manual',
            'ref'=>$actor['item_ref'],'hash'=>$actor['source_revision']];
    }
    $native=$GLOBALS['VP3_PHONE_AGENT_NATIVE_EXECUTION_CONTEXT_V1']??null;
    if(!defined('VP3_PHONE_AGENT_NATIVE_V1')&&!$native)return null;
    if(!isset($native['context']['scope']['device']['id']))throw new RuntimeException('Phone origin unavailable.',403);
    $item=$native['context']['resolved']['item'];
    return ['scope'=>$native['context']['scope'],'app'=>$item['target']['canvas_id']??$native['kind'],'version'=>(int)($item['target']['revision']??0),
        'automatic'=>false,'ref'=>$item['item_ref'],'hash'=>$item['source_revision']];
}

/** Runs inside the existing meter's owner lock, before funding or dispatch. */
function vp3_phone_meter_bound_v1(PDO $pdo,int $owner,array $origin,string $service,bool $background,string $job):array
{
    if(!vp3_phone_dashboard_ready_v1($pdo))throw new RuntimeException('Phone accounting unavailable.',503);
    $s=$origin['scope'];$d=vp3_phone_row_v1($pdo,$owner,$s['device']['id']);vp3_phone_dashboard_check_v1($d);
    $e=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_agent_enrollments_v1 WHERE owner_user_id=? AND device_id=?'.vp3_phone_lock_v1($pdo),[$owner,$d['id']])->fetch(PDO::FETCH_ASSOC);
    if(!$e||!$e['enabled']||(int)$s['user']['id']!==$owner||!hash_equals($d['token_hash'],$s['device']['token_hash'])
        ||!hash_equals($e['credential_hash'],$d['token_hash'])||!hash_equals($e['grant_id'],$s['enrollment']['grant_id'])
        ||(int)$e['revision']!==(int)$s['enrollment']['revision']||(int)$d['generation']!==(int)($s['device']['generation']??-1))
        throw new RuntimeException('Phone permission changed.',403);
    $row=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_agent_items_v1 WHERE owner_user_id=? AND item_ref=? AND agent_id=?',[$owner,$origin['ref'],$e['selected_agent_id']])->fetch(PDO::FETCH_ASSOC);
    if(!$row||!hash_equals($row['source_revision'],$origin['hash'])||($row['source_kind']==='canvas'&&$row['source_id']!==$origin['app']))throw new RuntimeException('App version changed.',403);
    vp3_phone_dashboard_item_v1($pdo,['device'=>$d,'enrollment'=>$e],$row,['source_revision'=>$origin['hash']]);
    $control=vp3_phone_dashboard_control_v1($pdo,$d);$p=$control['policy'];
    if($p['mode']==='off'||$p['job']===null||$p['daily']===null||$p['monthly']===null
        ||($p['mode']==='approval'&&($background||$p['approved_until']<=time()||$p['approved_app']!==$origin['app'])))
        throw new RuntimeException('Ask the owner to approve phone AI. Local tools remain available.',403);
    $usage=vp3_phone_dashboard_usage_v1($pdo,$owner);
    $balance=vp3_phone_dashboard_balance_v1($usage,$d,$p);
    $app=$allServices=$bg=0;
    foreach($usage as $r){
        if($r['device_id']!==$d['id']||!$r['today'])continue;
        $n=$r['used']+$r['held'];
        if($r['app_id']===$origin['app'])$app+=$n;
        if($r['service_key']===$service)$allServices+=$n;
        if($r['is_background'])$bg+=$n;
    }
    $prior=vp3_phone_sql_v1($pdo,'SELECT COALESCE(SUM(l.service_budget_tokens),0) FROM ai_execution_ledger l JOIN vp3_phone_usage_v1 u ON l.id=u.ledger_id AND l.user_id=u.owner_user_id WHERE u.owner_user_id=? AND u.device_id=? AND u.job_hash=?',[$owner,$d['id'],$job])->fetchColumn();
    $left=min($balance['left'],$p['job']-(int)$prior,($p['app']??PHP_INT_MAX)-$app,($p['service']??PHP_INT_MAX)-$allServices,$background?$p['background']-$bg:PHP_INT_MAX);
    if($service==='image_generation'){
        $images=vp3_phone_sql_v1($pdo,"SELECT COUNT(*) FROM ai_execution_ledger l JOIN vp3_phone_usage_v1 u ON l.id=u.ledger_id AND l.user_id=u.owner_user_id WHERE u.owner_user_id=? AND u.device_id=? AND l.created_at>=? AND l.service_key='image_generation' AND l.service_status<>'rejected'",[$owner,$d['id'],gmdate('Y-m-d 00:00:00')])->fetchColumn();
        if((int)$images>=$p['images'])throw new RuntimeException('Image allowance reached.',402);
    }
    if($p['mode']==='approval'){
        $control['policy']['approved_until']=0;vp3_phone_dashboard_save_v1($pdo,$d,$control);
    }
    return ['revision'=>$control['revision']+($p['mode']==='approval'?1:0),'account_revision'=>$control['account_revision'],'left'=>max(0,$left),'keys'=>[$owner,$d['id'],$origin['app'],$origin['version'],$e['grant_id'],$d['generation'],$job]];
}

function vp3_phone_meter_alert_v1(PDO $pdo,int $owner,int $ledger):void
{
    $d=vp3_phone_sql_v1($pdo,'SELECT d.* FROM vp3_phone_usage_v1 u JOIN vp3_phone_devices_v1 d ON d.owner_user_id=u.owner_user_id AND d.id=u.device_id WHERE u.ledger_id=? AND u.owner_user_id=?',[$ledger,$owner])->fetch(PDO::FETCH_ASSOC);
    if(!$d)return;
    $c=vp3_phone_dashboard_control_v1($pdo,$d);$p=$c['policy'];
    $b=vp3_phone_dashboard_balance_v1(vp3_phone_dashboard_usage_v1($pdo,$owner),$d,$p);
    foreach(['daily'=>[$b['day'],gmdate('Y-m-d')],'monthly'=>[$b['used']+$b['held'],gmdate('Y-m')]] as $key=>[$used,$period]){
        if(!$p[$key]||$used*100<$p[$key]*$p['threshold'])continue;
        $over=$used>$p[$key];$target=$key.' · '.$p['threshold'].'%';
        vp3_phone_dashboard_event_v1($pdo,$d,'System','AI usage',$target,$over?'over limit':'threshold reached',$period.$target.($over?'over':'alert'));
        if($over&&$c['policy']['mode']!=='off'){$c['policy']['mode']='off';vp3_phone_dashboard_save_v1($pdo,$d,$c);}
    }
}
