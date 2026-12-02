<?php
declare(strict_types=1);
require_once __DIR__.'/agent-github-watches-v1.php';
require_once __DIR__.'/agent-github-escalations-schema-v1.php';

const VP3_GITHUB_ESCALATION_TRIGGERS_V1=['failure','conflict','changes_requested','checks_passed','merged'];

function vp3_github_escalation_require_v1(PDO $pdo):void
{
    if(!vp3_github_escalations_ready_v1($pdo))throw new Vp3DevelopmentGitHubErrorV1('Run Database Upgrade to enable GitHub owner calls.',503);
}
function vp3_github_escalation_lock_v1(PDO $pdo,bool $lock):string
{
    return $lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
}
function vp3_github_escalation_hex_v1(mixed $value,int $length=32):bool
{
    return is_string($value)&&preg_match('/\A[a-f0-9]{'.$length.'}\z/D',$value)===1;
}
function vp3_github_escalation_native_v1():void
{
    if(!function_exists('vp3_operator_owner_github_binding_v1'))require_once __DIR__.'/agent-operator-owner-github-v1.php';
}
function vp3_github_escalation_reason_v1(mixed $reason):string
{
    $allowed=['eligible','off','operator_upgrade_required','owner_permission','access_changed','watch_changed','source_changed',
        'source_required','source_backoff','source_busy','source_budget','source_unavailable','policy_changed','binding_changed',
        'incident_closed','acknowledged','snoozed','below_threshold','trigger_disabled'];
    if(is_string($reason)&&(in_array($reason,$allowed,true)
        ||function_exists('vp3_operator_owner_github_reasons_v1')&&isset(vp3_operator_owner_github_reasons_v1()[$reason])))return $reason;
    return 'source_unavailable';
}
function vp3_github_escalation_policy_row_v1(PDO $pdo,int $owner,string $watch,bool $lock=false):?array
{
    $q=$pdo->prepare('SELECT * FROM agent_github_escalation_policies_v1 WHERE owner_user_id=? AND watch_id=?'.vp3_github_escalation_lock_v1($pdo,$lock));
    $q->execute([$owner,$watch]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:null;
}
function vp3_github_incident_row_v1(PDO $pdo,int $owner,string $id,bool $lock=false):?array
{
    $q=$pdo->prepare('SELECT * FROM agent_github_incidents_v1 WHERE owner_user_id=? AND id=?'.vp3_github_escalation_lock_v1($pdo,$lock));
    $q->execute([$owner,$id]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:null;
}
function vp3_github_escalation_watch_row_v1(PDO $pdo,int $owner,string $id,bool $lock=false):?array
{
    $q=$pdo->prepare('SELECT * FROM agent_github_watches_v1 WHERE owner_user_id=? AND id=?'.vp3_github_escalation_lock_v1($pdo,$lock));
    $q->execute([$owner,$id]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:null;
}

/** A caller's older repeatable-read snapshot cannot override current locked authority. */
function vp3_github_escalation_grant_v1(PDO $pdo,array $actor,?string $revision=null,bool $lock=false):array
{
    $live=null;
    if($lock){
        if(!$pdo->inTransaction())throw new LogicException('Lock GitHub escalation authority inside an owner transaction.');
        $q=$pdo->prepare('SELECT * FROM users WHERE id=?'.vp3_github_escalation_lock_v1($pdo,true));$q->execute([(int)($actor['id']??0)]);$live=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if(!$live||!(int)$live['is_active']||!has_permission('account.access',$live,true)||!has_permission('chat.access',$live,true))
            throw new Vp3DevelopmentGitHubErrorV1('Current private owner access is required.',403);
    }
    $ctx=vp3_github_grant_v1($pdo,$actor,$revision);if(!$lock)return $ctx;
    $owner=(int)$ctx['user']['id'];$suffix=vp3_github_escalation_lock_v1($pdo,true);
    $q=$pdo->prepare("SELECT * FROM agent_connections_v1 WHERE owner_user_id=? AND provider='github'".$suffix);$q->execute([$owner]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    $q=$pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=?'.$suffix);
    $q->execute([vp3_github_policy_key_v1($owner)]);$raw=$q->fetchColumn();$q->closeCursor();$policy=is_string($raw)?json_decode($raw,true,32,JSON_THROW_ON_ERROR):null;
    $q->execute(['connections_github_app_v1']);$raw=$q->fetchColumn();$q->closeCursor();$app=is_string($raw)?json_decode(ai_decrypt_secret($raw),true,32,JSON_THROW_ON_ERROR):null;
    if(!$row||$row['status']!=='connected'||!(int)$row['read_enabled']||!is_array($policy)||!is_array($app)
        ||!hash_equals((string)$row['client_fingerprint'],vp3_github_fingerprint_v1($app))
        ||($policy['connection_id']??null)!==(int)$row['id']||!hash_equals((string)($policy['grant']??''),hash('sha256',$row['authorization_key']))
        ||!hash_equals($ctx['stamp'],hash('sha256',$row['authorization_key']."\0".$row['client_fingerprint']."\0".($policy['revision']??''))))
        throw new Vp3DevelopmentGitHubErrorV1('GitHub access changed. Review the current policy.',409);
    return array_replace($ctx,['user'=>$live,'row'=>$row,'policy'=>$policy,'app'=>$app]);
}
function vp3_github_escalation_defaults_v1(int $owner,string $watch,int $now):array
{
    return ['watch_id'=>$watch,'owner_user_id'=>$owner,'revision'=>'','enabled'=>0,'call_failure'=>1,'call_conflict'=>1,'call_changes_requested'=>1,
        'call_checks_passed'=>0,'call_merged'=>0,'importance'=>'normal','min_priority'=>80,'selected_agent_id'=>0,'conversation_id'=>0,'number_id'=>0,
        'phone_revision'=>0,'preferences_revision'=>0,'destination_hash'=>'','line_binding'=>'','owner_fingerprint'=>'','grant_stamp'=>'',
        'armed_watch_generation'=>0,'consent_epoch'=>0,'created_epoch'=>$now,'updated_epoch'=>$now];
}
function vp3_github_escalation_policy_public_v1(PDO $pdo,array $row,?array $watch,?array $grant,int $now):array
{
    $enabled=(bool)$row['enabled'];$reason=$enabled?'eligible':'off';$route=null;
    if($enabled){
        if(!$watch||$watch['status']!=='active')$reason='watch_changed';
        elseif(!$grant||!vp3_github_watch_current_v1($watch,$grant)||!hash_equals($row['grant_stamp'],$grant['stamp'])||empty($grant['policy']['agent_read']))$reason='access_changed';
        else{
            vp3_github_escalation_native_v1();$review=vp3_operator_owner_github_binding_v1($pdo,$grant['user'],$row,$now);
            $route=$review['public'];
            if(empty($review['ready']))$reason=vp3_github_escalation_reason_v1($review['reason']??null);
            else foreach($review['binding'] as $key=>$value)if((string)($row[$key]??'')!==(string)$value){$reason='binding_changed';break;}
        }
    }
    $triggers=[];foreach(VP3_GITHUB_ESCALATION_TRIGGERS_V1 as $key)$triggers[$key]=(bool)$row['call_'.$key];
    return ['watch_id'=>$row['watch_id'],'revision'=>$row['revision'],'enabled'=>$enabled,'importance'=>$row['importance'],
        'min_priority'=>(int)$row['min_priority'],'triggers'=>$triggers,'selected_agent_id'=>(int)$row['selected_agent_id'],
        'conversation_id'=>(int)$row['conversation_id'],'number_id'=>(int)$row['number_id'],'consent_epoch'=>(int)$row['consent_epoch'],
        'created_epoch'=>(int)$row['created_epoch'],'updated_epoch'=>(int)$row['updated_epoch'],'needs_review'=>$enabled&&$reason!=='eligible','reason'=>$reason,'route'=>$route];
}

function vp3_github_escalation_policy_save_v1(PDO $pdo,array $actor,array $input,?int $now=null):array
{
    $now=vp3_github_watch_clock_v1($now);vp3_github_escalation_require_v1($pdo);$actor=vp3_github_user_v1($pdo,$actor);$owner=(int)$actor['id'];
    $allowed=['watch_id','watch_revision','github_revision','expected_revision','enabled','importance','min_priority','triggers','selected_agent_id','conversation_id','number_id','binding_revision'];
    if(array_diff(array_keys($input),$allowed)||!vp3_github_escalation_hex_v1($input['watch_id']??null)
        ||!vp3_github_escalation_hex_v1($input['watch_revision']??null)||!is_bool($input['enabled']??null)
        ||!is_string($input['expected_revision']??null)||($input['expected_revision']!==''&&!vp3_github_escalation_hex_v1($input['expected_revision'])))
        throw new Vp3DevelopmentGitHubErrorV1('Review the current watch and call policy.',422);
    $id=$input['watch_id'];
    section12_owner_transaction($pdo,$owner,static function()use($pdo,$actor,$owner,$input,$id,$now):void{
        vp3_github_user_v1($pdo,$actor);$watch=vp3_github_escalation_watch_row_v1($pdo,$owner,$id,true);
        if(!$watch)throw new Vp3DevelopmentGitHubErrorV1('This GitHub watch is unavailable.',404);
        if(!hash_equals($watch['revision'],$input['watch_revision']))throw new Vp3DevelopmentGitHubErrorV1('This watch changed. Review it again.',409);
        $old=vp3_github_escalation_policy_row_v1($pdo,$owner,$id,true);
        if(!hash_equals((string)($old['revision']??''),$input['expected_revision']))throw new Vp3DevelopmentGitHubErrorV1('This call policy changed. Review it again.',409);
        $next=$old??vp3_github_escalation_defaults_v1($owner,$id,$now);$next['enabled']=$input['enabled']?1:0;
        if(array_key_exists('importance',$input)){
            if(!in_array($input['importance'],['normal','high','critical'],true))throw new Vp3DevelopmentGitHubErrorV1('Choose a supported watch importance.',422);
            $next['importance']=$input['importance'];
        }
        if(array_key_exists('min_priority',$input)){
            if(!is_int($input['min_priority'])||$input['min_priority']<0||$input['min_priority']>100)throw new Vp3DevelopmentGitHubErrorV1('Choose a priority threshold from 0 to 100.',422);
            $next['min_priority']=$input['min_priority'];
        }
        if(array_key_exists('triggers',$input)){
            $triggers=$input['triggers'];if(!is_array($triggers)||array_is_list($triggers)||array_diff(array_keys($triggers),VP3_GITHUB_ESCALATION_TRIGGERS_V1))throw new Vp3DevelopmentGitHubErrorV1('Choose the GitHub call triggers.',422);
            foreach(VP3_GITHUB_ESCALATION_TRIGGERS_V1 as $key){if(!is_bool($triggers[$key]??null))throw new Vp3DevelopmentGitHubErrorV1('Review every GitHub call trigger.',422);$next['call_'.$key]=$triggers[$key]?1:0;}
        }
        if($input['enabled']){
            if(!vp3_github_escalation_hex_v1($input['github_revision']??null)||!vp3_github_escalation_hex_v1($input['binding_revision']??null,64))throw new Vp3DevelopmentGitHubErrorV1('Review the current GitHub permissions and owner phone route.',409);
            if($watch['status']!=='active')throw new Vp3DevelopmentGitHubErrorV1('Resume this watch before enabling calls.',409);
            $grant=vp3_github_escalation_grant_v1($pdo,$actor,$input['github_revision'],true);
            if(!vp3_github_watch_current_v1($watch,$grant)||empty($grant['policy']['agent_read']))throw new Vp3DevelopmentGitHubErrorV1('Enable current GitHub updates and Agent reading first.',403);
            if(!array_sum(array_map(static fn($key)=>(int)$next['call_'.$key],VP3_GITHUB_ESCALATION_TRIGGERS_V1)))throw new Vp3DevelopmentGitHubErrorV1('Choose at least one call trigger.',422);
            foreach(['selected_agent_id','conversation_id','number_id'] as $key)if(!is_int($input[$key]??null)||$input[$key]<($key==='selected_agent_id'?0:1))throw new Vp3DevelopmentGitHubErrorV1('Choose the exact private Agent, Chat and assigned line.',422);
            vp3_github_escalation_native_v1();$review=vp3_operator_owner_github_binding_v1($pdo,$grant['user'],$input,$now,true);
            if(empty($review['ready'])||!hash_equals((string)$review['binding_revision'],$input['binding_revision']))throw new Vp3DevelopmentGitHubErrorV1('The reviewed owner phone route changed or is unavailable. Review it again.',409);
            foreach(['selected_agent_id','conversation_id','number_id','phone_revision','preferences_revision','destination_hash','line_binding','owner_fingerprint'] as $key){
                if(!array_key_exists($key,$review['binding']))throw new RuntimeException('Incomplete owner call binding.');$next[$key]=$review['binding'][$key];
            }
            $next['grant_stamp']=$grant['stamp'];
        }
        $same=$old!==null;
        if($old)foreach($next as $key=>$value)if((string)$old[$key]!==(string)$value){$same=false;break;}
        if($same)return;
        if($input['enabled']){
            $generation=(int)$watch['wake_generation']+1;$next['armed_watch_generation']=$generation;$next['consent_epoch']=$now;
            $backoff=max((int)$watch['retry_until'],vp3_github_watch_backoff_v1($pdo,$owner,$next['grant_stamp']));
            $pdo->prepare('UPDATE agent_github_watches_v1 SET wake_generation=?,next_due_epoch=?,updated_epoch=? WHERE id=? AND owner_user_id=? AND revision=?')
                ->execute([$generation,max($now,$backoff),$now,$id,$owner,$watch['revision']]);
        }
        $next['revision']=bin2hex(random_bytes(16));$next['updated_epoch']=$now;
        $columns=array_keys($next);$assign=implode(',',array_map(static fn($key)=>$key.'=?',array_filter($columns,static fn($key)=>!in_array($key,['watch_id','owner_user_id'],true))));
        if($old){$values=[];foreach($next as $key=>$value)if(!in_array($key,['watch_id','owner_user_id'],true))$values[]=$value;$pdo->prepare('UPDATE agent_github_escalation_policies_v1 SET '.$assign.' WHERE watch_id=? AND owner_user_id=?')->execute([...$values,$id,$owner]);}
        else $pdo->prepare('INSERT INTO agent_github_escalation_policies_v1('.implode(',',$columns).') VALUES('.implode(',',array_fill(0,count($columns),'?')).')')->execute(array_values($next));
    });
    $state=vp3_github_escalation_state_v1($pdo,$actor,$now);$policy=null;foreach($state['policies'] as $row)if($row['watch_id']===$id){$policy=$row;break;}
    return ['policy'=>$policy,'incidents'=>array_values(array_filter($state['incidents'],static fn($row)=>$row['watch_id']===$id)),'readiness'=>$state['readiness']];
}

function vp3_github_escalation_category_v1(array $record):?string
{
    $state=$record['state']??'';return $state==='passed'?'checks_passed':(in_array($state,['failure','conflict','changes_requested','merged'],true)?$state:null);
}
function vp3_github_escalation_priority_v1(string $category,string $importance):array
{
    $base=['failure'=>70,'conflict'=>75,'changes_requested'=>60,'checks_passed'=>30,'merged'=>40][$category]??0;
    $extra=['normal'=>0,'high'=>15,'critical'=>25][$importance]??0;
    return ['score'=>min(100,$base+$extra),'rules_version'=>1,'reasons'=>[['code'=>$category,'points'=>$base],['code'=>'importance_'.$importance,'points'=>$extra]]];
}

/** Called only from the already-fenced successful watch transaction. No native preparation or I/O. */
function vp3_github_escalation_observe_v1(PDO $pdo,array $watch,array $claimed,array $grant,array $record,string $evidenceRevision,int $now):void
{
    if(!$pdo->inTransaction())throw new LogicException('GitHub incident observation requires the watch transaction.');
    if(!vp3_github_escalations_ready_v1($pdo))return;
    $owner=(int)$watch['owner_user_id'];$id=$watch['id'];$head=(string)$record['head'];$category=vp3_github_escalation_category_v1($record);
    $q=$pdo->prepare("SELECT * FROM agent_github_incidents_v1 WHERE owner_user_id=? AND watch_id=? AND state='open'".vp3_github_escalation_lock_v1($pdo,true));$q->execute([$owner,$id]);$open=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
    foreach($open as $incident){
        $state=!hash_equals($incident['grant_stamp'],$grant['stamp'])||$incident['head_sha']!==$head?'superseded':($incident['category']!==$category?'resolved':'open');
        if($state!=='open')$pdo->prepare("UPDATE agent_github_incidents_v1 SET state=?,revision=?,resolved_epoch=?,updated_epoch=? WHERE owner_user_id=? AND id=? AND state='open'")
            ->execute([$state,bin2hex(random_bytes(16)),$now,$now,$owner,$incident['id']]);
    }
    $policy=vp3_github_escalation_policy_row_v1($pdo,$owner,$id,true);
    if(!$policy||!(int)$policy['enabled']||!hash_equals($policy['grant_stamp'],$grant['stamp'])||empty($grant['policy']['agent_read'])
        ||(int)$claimed['wake_generation']<(int)$policy['armed_watch_generation']||$category===null||!(int)$policy['call_'.$category])return;
    $completion=in_array($category,['checks_passed','merged'],true);$current=null;$episode=1;
    $q=$pdo->prepare('SELECT * FROM agent_github_incidents_v1 WHERE owner_user_id=? AND watch_id=? AND head_sha=? AND category=? ORDER BY episode DESC LIMIT 1'.vp3_github_escalation_lock_v1($pdo,true));
    $q->execute([$owner,$id,$head,$category]);$prior=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if($prior){
        if($prior['state']==='open'&&hash_equals($prior['grant_stamp'],$grant['stamp']))$current=$prior;
        elseif($completion){
            // Quiet-hour deferral may have observed a transient completion before any call was prepared.
            // Reopen that same identity only when no native request has ever consumed it, in any state.
            $q=$pdo->prepare('SELECT id FROM phone_agent_github_call_requests_v1 WHERE owner_user_id=? AND (work_key=? OR incident_id=?) LIMIT 1'.vp3_github_escalation_lock_v1($pdo,true));
            $q->execute([$owner,$prior['work_key'],$prior['id']]);$consumed=$q->fetchColumn();$q->closeCursor();if($consumed!==false)return;
            $prior['revision']=bin2hex(random_bytes(16));$prior['state']='open';$prior['grant_stamp']=$grant['stamp'];$prior['resolved_epoch']=0;
            $pdo->prepare("UPDATE agent_github_incidents_v1 SET state='open',revision=?,grant_stamp=?,resolved_epoch=0,updated_epoch=? WHERE owner_user_id=? AND id=?")
                ->execute([$prior['revision'],$grant['stamp'],$now,$owner,$prior['id']]);
            $current=$prior; // Preserve explicit acknowledgement and snooze; never manufacture new consent.
        }
        else $episode=(int)$prior['episode']+1;
    }
    $priority=vp3_github_escalation_priority_v1($category,$policy['importance']);$reasons=json_encode($priority['reasons'],JSON_THROW_ON_ERROR);
    if($current){
        $pdo->prepare('UPDATE agent_github_incidents_v1 SET source_revision=?,watch_generation=?,priority=?,priority_rules_version=?,priority_reasons_json=?,last_observed_epoch=?,updated_epoch=? WHERE owner_user_id=? AND id=?')
            ->execute([$evidenceRevision,(int)$claimed['wake_generation'],$priority['score'],$priority['rules_version'],$reasons,$now,$now,$owner,$current['id']]);
        return;
    }
    $work=hash('sha256',json_encode([$owner,$id,$head,$category,$completion?0:$episode],JSON_THROW_ON_ERROR));
    $pdo->prepare("INSERT INTO agent_github_incidents_v1(id,owner_user_id,watch_id,revision,head_sha,category,episode,work_key,grant_stamp,source_revision,watch_generation,state,priority,priority_rules_version,priority_reasons_json,first_observed_epoch,last_observed_epoch,created_epoch,updated_epoch) VALUES(?,?,?,?,?,?,?,?,?,?,?,'open',?,?,?,?,?,?,?)")
        ->execute([bin2hex(random_bytes(16)),$owner,$id,bin2hex(random_bytes(16)),$head,$category,$episode,$work,$grant['stamp'],$evidenceRevision,(int)$claimed['wake_generation'],$priority['score'],$priority['rules_version'],$reasons,$now,$now,$now,$now]);
}

/** Source authority is independent of retained submitted/uncertain native receipt history. */
function vp3_github_escalation_source_v1(PDO $pdo,int $owner,string $incidentId,int $now,bool $lock=false,?array $freshObservation=null):array
{
    $out=['eligible'=>false,'reason'=>'source_unavailable','retry_until'=>0,'watch'=>null,'policy'=>null,'incident'=>null,'source'=>null];
    if(!vp3_github_escalations_ready_v1($pdo)||!vp3_github_escalation_hex_v1($incidentId))return $out;
    $now=vp3_github_watch_clock_v1($now);
    try{
        $grant=vp3_github_escalation_grant_v1($pdo,['id'=>$owner],null,$lock);
        if(!has_permission('chat.access',$grant['user'],true)){$out['reason']='access_changed';return $out;}
        $incident=vp3_github_incident_row_v1($pdo,$owner,$incidentId,$lock);$out['incident']=$incident;
        if(!$incident)return $out;
        $watch=vp3_github_escalation_watch_row_v1($pdo,$owner,$incident['watch_id'],$lock);$out['watch']=$watch;
        $policy=vp3_github_escalation_policy_row_v1($pdo,$owner,$incident['watch_id'],$lock);$out['policy']=$policy;
        $deny=static function(string $reason,int $until=0)use(&$out):array{$out['reason']=$reason;$out['retry_until']=$until;return $out;};
        if(!$watch||$watch['status']!=='active')return $deny('watch_changed');
        if(!vp3_github_watch_current_v1($watch,$grant)||empty($grant['policy']['agent_read'])||!hash_equals($incident['grant_stamp'],$grant['stamp']))return $deny('access_changed');
        if(!$policy||!(int)$policy['enabled'])return $deny('owner_permission');
        if(!hash_equals($policy['grant_stamp'],$grant['stamp']))return $deny('policy_changed');
        if($incident['state']!=='open')return $deny('incident_closed');
        if((int)$incident['acknowledged_epoch']>0)return $deny('acknowledged');
        if((int)$incident['snooze_until']>$now)return $deny('snoozed',(int)$incident['snooze_until']);
        $category=$incident['category'];
        if(!in_array($category,VP3_GITHUB_ESCALATION_TRIGGERS_V1,true)||!(int)$policy['call_'.$category])return $deny('trigger_disabled');
        $priority=vp3_github_escalation_priority_v1($category,$policy['importance']);
        if(!in_array($category,['checks_passed','merged'],true)&&$priority['score']<(int)$policy['min_priority'])return $deny('below_threshold');
        $backoff=max((int)$watch['retry_until'],vp3_github_watch_backoff_v1($pdo,$owner,$grant['stamp']));
        if($backoff>$now)return $deny('source_backoff',$backoff);
        if($watch['reason']!==''||(int)$watch['last_success_epoch']<$now-300||(int)$watch['last_success_epoch']>$now||(int)$watch['last_success_epoch']===0
            ||(int)$incident['watch_generation']<(int)$policy['armed_watch_generation']||(int)$incident['watch_generation']!==(int)$watch['wake_generation'])return $deny('source_required');
        try{$record=json_decode(ai_decrypt_secret($watch['record_enc']),true,32,JSON_THROW_ON_ERROR);}catch(Throwable){return $deny('source_required');}
        if(!is_array($record)||($record['head']??null)!==$incident['head_sha']||vp3_github_escalation_category_v1($record)!==$category
            ||!hash_equals($incident['source_revision'],$watch['evidence_revision']))return $deny('source_changed');
        $source=['grant_stamp'=>$grant['stamp'],'installation_id'=>(int)$watch['installation_id'],'repository_id'=>(int)$watch['repository_id'],
            'number'=>(int)$watch['number'],'head_sha'=>$record['head'],'evidence_revision'=>$watch['evidence_revision'],
            'verified_epoch'=>(int)$watch['last_success_epoch'],'watch_generation'=>(int)$incident['watch_generation']];
        if($freshObservation!==null){
            $expected=$source+['owner_user_id'=>$owner,'watch_id'=>$watch['id'],'watch_revision'=>$watch['revision']];
            foreach($expected as $key=>$value)if(!array_key_exists($key,$freshObservation)||(string)$freshObservation[$key]!== (string)$value)return $deny('source_changed');
        }
        $out['eligible']=true;$out['reason']='eligible';$out['source']=$source;return $out;
    }catch(Vp3DevelopmentGitHubErrorV1){$out['reason']='access_changed';return $out;}
}

function vp3_github_incident_control_v1(PDO $pdo,array $actor,string $incidentId,string $expectedRevision,string $operation,?int $snoozeUntil=null,?int $now=null):array
{
    $now=vp3_github_watch_clock_v1($now);vp3_github_escalation_require_v1($pdo);$actor=vp3_github_user_v1($pdo,$actor);$owner=(int)$actor['id'];
    if(!vp3_github_escalation_hex_v1($incidentId)||!vp3_github_escalation_hex_v1($expectedRevision)||!in_array($operation,['acknowledge','snooze','resume'],true)
        ||$operation==='snooze'&&($snoozeUntil===null||$snoozeUntil<$now+60||$snoozeUntil>$now+604800))throw new Vp3DevelopmentGitHubErrorV1('Choose a current incident control and a snooze of up to seven days.',422);
    section12_owner_transaction($pdo,$owner,static function()use($pdo,$owner,$actor,$incidentId,$expectedRevision,$operation,$snoozeUntil,$now):void{
        vp3_github_user_v1($pdo,$actor);$row=vp3_github_incident_row_v1($pdo,$owner,$incidentId,true);
        if(!$row)throw new Vp3DevelopmentGitHubErrorV1('This GitHub incident is unavailable.',404);
        if(!hash_equals($row['revision'],$expectedRevision)||$row['state']!=='open')throw new Vp3DevelopmentGitHubErrorV1('This incident changed. Review it again.',409);
        $pdo->prepare('UPDATE agent_github_incidents_v1 SET revision=?,acknowledged_epoch=?,snooze_until=?,updated_epoch=? WHERE owner_user_id=? AND id=? AND revision=?')
            ->execute([bin2hex(random_bytes(16)),$operation==='acknowledge'?$now:0,$operation==='snooze'?$snoozeUntil:0,$now,$owner,$incidentId,$expectedRevision]);
    });
    $state=vp3_github_escalation_state_v1($pdo,$actor,$now);foreach($state['incidents'] as $incident)if($incident['id']===$incidentId)return $incident;
    throw new Vp3DevelopmentGitHubErrorV1('Refresh the incident list.',409);
}

function vp3_github_escalation_state_v1(PDO $pdo,array $actor,?int $now=null):array
{
    $now=vp3_github_watch_clock_v1($now);$actor=vp3_github_user_v1($pdo,$actor);$owner=(int)$actor['id'];
    $out=['available'=>false,'policies'=>[],'incidents'=>[],'readiness'=>['ready'=>false,'reason'=>'operator_upgrade_required'],
        'limits'=>['min_priority'=>0,'max_priority'=>100,'max_snooze_seconds'=>604800,'max_incidents'=>100]];
    if(!vp3_github_escalations_ready_v1($pdo)||!vp3_github_watches_ready_v1($pdo))return $out;
    $out['available']=true;$out['readiness']=['ready'=>true,'reason'=>'eligible'];
    try{$grant=vp3_github_grant_v1($pdo,$actor);}catch(Vp3DevelopmentGitHubErrorV1){$grant=null;}
    $q=$pdo->prepare('SELECT * FROM agent_github_watches_v1 WHERE owner_user_id=? ORDER BY created_epoch DESC,id LIMIT 50');$q->execute([$owner]);$watches=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $watch)$watches[$watch['id']]=$watch;$q->closeCursor();
    $q=$pdo->prepare('SELECT p.* FROM agent_github_escalation_policies_v1 p JOIN agent_github_watches_v1 w ON w.id=p.watch_id AND w.owner_user_id=p.owner_user_id WHERE p.owner_user_id=? ORDER BY w.created_epoch DESC,w.id LIMIT 50');$q->execute([$owner]);$policies=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $policy)$policies[$policy['watch_id']]=$policy;$q->closeCursor();
    foreach($watches as $id=>$watch)$out['policies'][]=vp3_github_escalation_policy_public_v1($pdo,$policies[$id]??vp3_github_escalation_defaults_v1($owner,$id,$now),$watch,$grant,$now);
    $q=$pdo->prepare("SELECT * FROM agent_github_incidents_v1 WHERE owner_user_id=? ORDER BY CASE WHEN state='open' THEN 0 ELSE 1 END,last_observed_epoch DESC,id LIMIT 100");$q->execute([$owner]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
    $requests=[];
    if($rows){$marks=implode(',',array_fill(0,count($rows),'?'));$q=$pdo->prepare('SELECT * FROM phone_agent_github_call_requests_v1 WHERE owner_user_id=? AND incident_id IN('.$marks.') ORDER BY created_epoch,id');$q->execute([$owner,...array_column($rows,'id')]);foreach($q->fetchAll(PDO::FETCH_ASSOC) as $request)$requests[$request['incident_id']]=$request;$q->closeCursor();}
    foreach($rows as $row){
        $watch=$watches[$row['watch_id']]??null;$access=$watch&&$grant&&vp3_github_watch_current_v1($watch,$grant)&&hash_equals($row['grant_stamp'],$grant['stamp'])&&!empty($grant['policy']['agent_read']);
        $source=vp3_github_escalation_source_v1($pdo,$owner,$row['id'],$now);$call=null;
        $readiness=['state'=>in_array($source['reason'],['snoozed','source_required','source_backoff','source_busy'],true)?'deferred':'blocked',
            'reason'=>$source['reason'],'checked_epoch'=>$now,'next_eligible_epoch'=>$source['retry_until']?:null];
        if(isset($requests[$row['id']])){
            $request=$requests[$row['id']];$call=['id'=>$request['id'],'state'=>$request['state'],'reason'=>vp3_github_escalation_reason_v1($request['reason']),
                'call_chat_state'=>$request['call_chat_state'],'call_chat_message_id'=>$request['call_chat_message_id']===null?null:(int)$request['call_chat_message_id'],
                'dial_deadline_epoch'=>(int)$request['dial_deadline_epoch'],'call_expires_epoch'=>(int)$request['call_expires_epoch'],'updated_epoch'=>(int)$request['updated_epoch']];
        }elseif($source['eligible']){
            vp3_github_escalation_native_v1();$readiness=vp3_operator_owner_github_readiness_v1($pdo,$source,$now);$readiness['reason']=vp3_github_escalation_reason_v1($readiness['reason']??null);
        }
        $reasons=json_decode($row['priority_reasons_json'],true,8,JSON_THROW_ON_ERROR);
        $out['incidents'][]=['id'=>$row['id'],'revision'=>$row['revision'],'watch_id'=>$row['watch_id'],'head_sha'=>$access?$row['head_sha']:'','category'=>$row['category'],'state'=>$row['state'],
            'priority'=>['score'=>(int)$row['priority'],'rules_version'=>(int)$row['priority_rules_version'],'reasons'=>$reasons],'access_current'=>(bool)$access,
            'acknowledged_epoch'=>(int)$row['acknowledged_epoch'],'snooze_until'=>(int)$row['snooze_until'],'first_observed_epoch'=>(int)$row['first_observed_epoch'],
            'last_observed_epoch'=>(int)$row['last_observed_epoch'],'resolved_epoch'=>(int)$row['resolved_epoch'],'call'=>$call,'call_readiness'=>$readiness];
    }
    try{$latest=vp3_github_grant_v1($pdo,$actor);}catch(Vp3DevelopmentGitHubErrorV1){$latest=null;}
    if(($latest['stamp']??'')!==($grant['stamp']??''))foreach($out['incidents'] as &$incident){$incident['head_sha']='';$incident['access_current']=false;$incident['call_readiness']=['state'=>'blocked','reason'=>'access_changed','checked_epoch'=>$now,'next_eligible_epoch'=>null];}unset($incident);
    vp3_github_user_v1($pdo,$actor);return $out;
}
