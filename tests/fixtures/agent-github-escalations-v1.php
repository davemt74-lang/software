<?php
declare(strict_types=1);
// Backend-only boundary fixture. Native phone policy/transport is tested separately with its real adapter.
require_once __DIR__.'/agent-development-github-v1.php';
function vp3_operator_owner_github_binding_v1(PDO $pdo,array $actor,array $selection,int $now,bool $lock=false):array
{
    $phone=(int)($GLOBALS['ge_phone_revision']??1);$binding=['selected_agent_id'=>(int)($selection['selected_agent_id']??0),
        'conversation_id'=>(int)($selection['conversation_id']??0),'number_id'=>(int)($selection['number_id']??0),
        'phone_revision'=>$phone,'preferences_revision'=>1,'destination_hash'=>hash('sha256','fixture-destination-'.$phone),
        'line_binding'=>hash('sha256','fixture-line'),'owner_fingerprint'=>hash('sha256','fixture-owner-'.(int)$actor['id'])];
    $ready=empty($GLOBALS['ge_binding_block'])&&$binding['conversation_id']===31&&$binding['number_id']===17;
    $reason=$ready?'eligible':'owner_phone_changed';$revision=hash('sha256',json_encode($binding,JSON_THROW_ON_ERROR));
    $limits=['timezone'=>'UTC','window_start'=>'09:00','window_end'=>'17:00','max_calls_per_day'=>1,'min_gap_minutes'=>240,'max_duration_seconds'=>180];
    $public=['ready'=>$ready,'reason'=>$reason,'binding_revision'=>$revision,'masked_destination'=>'Ending in 0101',
        'assigned_line_label'=>'Fixture line','selected_agent_id'=>$binding['selected_agent_id'],'conversation_id'=>31,'number_id'=>17,'limits'=>$limits];
    return ['ready'=>$ready,'reason'=>$reason,'binding_revision'=>$revision,'binding'=>$binding,'limits'=>$limits,'public'=>$public];
}
function vp3_operator_owner_github_reasons_v1():array
{
    return array_fill_keys(['eligible','owner_phone_changed','calling_window','carrier_uncertain','carrier_submitted','delivery_pending','source_unavailable'],'Fixture reason');
}
function vp3_operator_owner_github_readiness_v1(PDO $pdo,array $source,int $now):array
{
    $reason=$GLOBALS['ge_readiness']??'eligible';$review=vp3_operator_owner_github_binding_v1($pdo,['id'=>(int)$source['policy']['owner_user_id']],$source['policy'],$now);
    foreach($review['binding'] as $key=>$value)if((string)$source['policy'][$key]!==(string)$value)$reason='owner_phone_changed';
    return ['state'=>$reason==='eligible'?'ready':'deferred','reason'=>$reason,'checked_epoch'=>$now,'next_eligible_epoch'=>null];
}
require_once dirname(__DIR__,2).'/includes/agent-github-escalations-v1.php';
function ge_fixture_setup():array
{
    $pdo=pr_fixture_connect();pr_fixture_seed($pdo);vp3_github_watches_install_v1($pdo);$owner=['id'=>3];$now=time();
    $state=pr_fixture_github_grant($pdo,$owner);$state=vp3_github_policy_save_v1($pdo,$owner,['revision'=>$state['revision'],'repositories'=>[1357596172],'updates'=>true,'agent_read'=>true,'code_read'=>false],'ge_fixture_http');
    $watch=vp3_github_watch_create_v1($pdo,$owner,1357596172,1008,'ge_fixture_http',$now,$state['revision']);
    return compact('pdo','owner','now','state','watch');
}
function ge_fixture_http(string $path,string $token,int $timeout):array
{
    $GLOBALS['ge_timeouts'][]=$timeout;
    if(isset($GLOBALS['ge_http_hook']))($GLOBALS['ge_http_hook'])($path,$timeout);
    $response=vp3_dev_pr_http_v1($path,$token,$timeout);$state=$GLOBALS['ge_source_state']??'passed';
    if(isset($response['body']['check_runs']))foreach($response['body']['check_runs'] as &$row){$row['status']=$state==='running'?'in_progress':'completed';$row['conclusion']=$state==='failure'?'failure':($state==='running'?null:'success');}unset($row);
    if(isset($response['body']['workflow_runs']))foreach($response['body']['workflow_runs'] as &$row){$row['status']=$state==='running'?'in_progress':'completed';$row['conclusion']=$state==='failure'?'failure':($state==='running'?null:'success');}unset($row);
    if(preg_match('~/pulls/\d+$~',$path)){
        if($state==='merged'){$response['body']['merged']=true;$response['body']['state']='closed';}
        if($state==='conflict'){$response['body']['mergeable']=false;$response['body']['mergeable_state']='dirty';}
        if(isset($GLOBALS['ge_head']))$response['body']['head']['sha']=$GLOBALS['ge_head'];
    }
    if($state==='changes_requested'&&str_contains($path,'/reviews'))$response['body']=[['id'=>1,'state'=>'CHANGES_REQUESTED','submitted_at'=>'2026-01-01T00:00:00Z','user'=>['login'=>'fixture']]];
    return $response;
}
function ge_fixture_input(array $watch,array $state,string $revision=''):array
{
    $input=['watch_id'=>$watch['id'],'watch_revision'=>$watch['revision'],'github_revision'=>$state['revision'],'expected_revision'=>$revision,
        'enabled'=>true,'importance'=>'high','min_priority'=>80,'triggers'=>array_fill_keys(VP3_GITHUB_ESCALATION_TRIGGERS_V1,true),
        'selected_agent_id'=>0,'conversation_id'=>31,'number_id'=>17];
    $input['binding_revision']=vp3_operator_owner_github_binding_v1(db(),['id'=>3],$input,time())['binding_revision'];return $input;
}
function ge_fixture_incidents(PDO $pdo,int $owner=3):array
{
    $q=$pdo->prepare('SELECT * FROM agent_github_incidents_v1 WHERE owner_user_id=? ORDER BY created_epoch,id');$q->execute([$owner]);return $q->fetchAll(PDO::FETCH_ASSOC);
}
function ge_fixture_refresh(array $fixture,int $now):array
{
    $pdo=$fixture['pdo'];$watch=vp3_github_watch_row_v1($pdo,3,$fixture['watch']['id']);
    return vp3_github_watch_refresh_v1($pdo,3,$watch['id'],$watch['revision'],$watch['grant_stamp'],'ge_fixture_http',$now);
}
function ge_fixture_request(PDO $pdo,array $incident,array $policy,array $watch,int $now,string $state='uncertain'):array
{
    $row=['id'=>bin2hex(random_bytes(16)),'owner_user_id'=>3,'watch_id'=>$watch['id'],'incident_id'=>$incident['id'],'work_key'=>$incident['work_key'],
        'revision'=>bin2hex(random_bytes(16)),'policy_revision'=>$policy['revision'],'incident_revision'=>$incident['revision'],'watch_revision'=>$watch['revision'],
        'grant_stamp'=>$watch['grant_stamp'],'head_sha'=>$incident['head_sha'],'source_revision'=>$incident['source_revision'],'authority_hash'=>str_repeat('d',64),
        'selected_agent_id'=>0,'conversation_id'=>31,'number_id'=>17,'phone_revision'=>1,'preferences_revision'=>1,'destination_hash'=>$policy['destination_hash'],
        'line_binding'=>$policy['line_binding'],'owner_fingerprint'=>$policy['owner_fingerprint'],'event_id'=>900,'start_epoch'=>$now,'dial_deadline_epoch'=>$now+300,
        'end_epoch'=>$now+480,'max_duration_seconds'=>180,'call_expires_epoch'=>$now+180,'state'=>$state,'reason'=>'carrier_'.$state,
        'call_chat_notice_state'=>$state,'call_chat_state'=>'deferred','created_epoch'=>$now,'updated_epoch'=>$now];
    $pdo->prepare('INSERT INTO phone_agent_github_call_requests_v1('.implode(',',array_keys($row)).') VALUES('.implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row));return $row;
}
