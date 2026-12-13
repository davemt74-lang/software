<?php
declare(strict_types=1);

/** A grant can shape replies on an already admitted contact call. It cannot originate a call. */
function vp3_call_guidance_install_v1(PDO $pdo,string $suffix):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS phone_call_guidance_v1 (
        binding_key CHAR(64) PRIMARY KEY, owner_user_id BIGINT NOT NULL, revision INTEGER NOT NULL,
        method_key CHAR(64) NOT NULL, call_kind VARCHAR(16) NOT NULL, pause_phrase VARCHAR(80) NOT NULL,
        call_limit INTEGER NOT NULL, started_count INTEGER NOT NULL, through_id BIGINT NOT NULL)".$suffix);
    $pdo->exec("CREATE TABLE IF NOT EXISTS phone_call_guidance_uses_v1 (
        call_id BIGINT PRIMARY KEY, owner_user_id BIGINT NOT NULL, binding_key CHAR(64) NOT NULL, source_key CHAR(64) NOT NULL,
        revision INTEGER NOT NULL, method_key CHAR(64) NOT NULL, call_kind VARCHAR(16) NOT NULL,
        replies INTEGER NOT NULL, pauses INTEGER NOT NULL)".$suffix);
}

function vp3_call_guidance_row_v1(PDO $pdo,int $owner,string $binding):array
{
    $q=$pdo->prepare('SELECT * FROM phone_call_guidance_v1 WHERE binding_key=? AND owner_user_id=?');
    $q->execute([$binding,$owner]);
    return $q->fetch(PDO::FETCH_ASSOC)?:['revision'=>0,'call_kind'=>'','method_key'=>'','pause_phrase'=>'','call_limit'=>0,'started_count'=>0];
}

/** Use opaque references. Only resolve the exact version and wording shown to the owner. */
function vp3_call_guidance_methods_v1(string $binding,array $strategies,array $trial):array
{
    $methods=[];
    if(in_array($trial['state'],['trying','kept'],true)){
        $methods[]=['title'=>$trial['state']==='trying'?'Approved trial':'Approved guidance',
            'version'=>$trial['version'],'approach'=>$trial['instruction'],'state'=>$trial['state']];
    }
    foreach($strategies as $s)$methods[]=['title'=>$s['title'],'version'=>$s['version'],'approach'=>$s['approach'],'state'=>'strategy'];
    $out=[];
    foreach($methods as $m){
        $key=hash('sha256',json_encode([$binding,$m],JSON_THROW_ON_ERROR));
        $out[$key]=['key'=>$key]+$m;
    }
    return $out;
}

function vp3_call_guidance_save_v1(PDO $pdo,int $owner,string $binding,array $row,array $methods,array $input):array
{
    if(($input['revision']??null)!==(int)$row['revision'])
        vp3_phone_workspace_error_v1('phone_review_conflict',409,'Agent call guidance changed. Reopen this review before making changes.');
    $action=$input['decision']??'';
    $key='';$kind='';$phrase='';$limit=0;$through=0;
    if($action==='approve'){
        $key=$input['method_key']??null;$kind=$input['call_kind']??null;$limit=$input['call_limit']??null;
        if(!is_string($key)||!isset($methods[$key])||!in_array($kind,['scheduled','automatic','both'],true)||!in_array($limit,[1,3],true))
            vp3_phone_workspace_error_v1('phone_review_invalid',409,'Review the current approach, call type and limit again.');
        $phrase=vp3_phone_contact_text_v1($input['pause_phrase']??'','a phrase',80);
        $q=$pdo->prepare('SELECT MAX(id) FROM phone_browser_calls_v1 WHERE owner_user_id=?');
        $q->execute([$owner]);$through=(int)$q->fetchColumn();$q->closeCursor();
    }elseif($action!=='stop'||$row['method_key']==='')vp3_call_review_unavailable_v1();
    if($row['method_key']!==''){
        // Withdraw a stale decision card on this approval only. The signed poll will hang up.
        $decisionSid=vp3_operator_decision_sid_sql_v1($pdo);
        $pdo->prepare("UPDATE phone_operator_decisions_v1 AS d SET state='closed' WHERE owner_user_id=? AND state='waiting'
            AND $decisionSid IN (SELECT c.provider_call_sid FROM phone_call_guidance_uses_v1 u JOIN phone_browser_calls_v1 c
                ON c.id=u.call_id AND c.owner_user_id=u.owner_user_id
                WHERE u.owner_user_id=? AND u.binding_key=? AND u.revision=? AND c.ended_epoch IS NULL)")
            ->execute([$owner,$owner,$binding,$row['revision']]);
    }
    $revision=(int)$row['revision']+1;
    $sql=$revision===1?'INSERT INTO phone_call_guidance_v1(revision,method_key,call_kind,pause_phrase,call_limit,started_count,through_id,binding_key,owner_user_id)
            VALUES(?,?,?,?,?,0,?,?,?)':'UPDATE phone_call_guidance_v1 SET revision=?,method_key=?,call_kind=?,pause_phrase=?,call_limit=?,started_count=0,through_id=?
            WHERE binding_key=? AND owner_user_id=?';
    $pdo->prepare($sql)->execute([$revision,$key,$kind,$phrase,$limit,$through,$binding,$owner]);
    return vp3_call_guidance_row_v1($pdo,$owner,$binding);
}

/** Only signed completed calls and the owner's latest feedback contribute to results. */
function vp3_call_guidance_report_v1(PDO $pdo,int $owner,string $binding,array $methods,array $rows,?array $call):array
{
    $stats=[];$receipt=null;
    $ids=array_keys($rows);
    if($call&&$call['transport_kind']==='operator_scheduled')$ids[]=(int)$call['id'];
    if($ids){
        $q=$pdo->prepare('SELECT * FROM phone_call_guidance_uses_v1 WHERE owner_user_id=? AND binding_key=?
            AND call_id IN ('.implode(',',array_fill(0,count($ids),'?')).')');
        $q->execute([$owner,$binding,...$ids]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
            $id=(int)$r['call_id'];$kind=$r['call_kind'];$method=$methods[$r['method_key']]??null;
            if($call&&$id===(int)$call['id']&&hash_equals($r['source_key'],vp3_call_learning_source_v1($call))){
                $receipt=['kind'=>$kind,'title'=>$method['title']??'Earlier approach','version'=>$method['version']??'',
                    'replies'=>(int)$r['replies'],'pauses'=>(int)$r['pauses']];
            }
            if(!$r['replies']||!isset($rows[$id])||!hash_equals($r['source_key'],$rows[$id]['source_key']))continue;
            $stats[$kind]??=['calls'=>0,'assessed'=>0,'achieved'=>0,'pauses'=>0];
            ++$stats[$kind]['calls'];$stats[$kind]['pauses']+=(int)$r['pauses'];
            foreach($rows[$id]['lesson']['goals'] as $g){
                if($g['status']==='unknown')continue;
                ++$stats[$kind]['assessed'];
                if($g['status']==='achieved')++$stats[$kind]['achieved'];
            }
        }
    }
    return compact('receipt','stats');
}

function vp3_call_guidance_view_v1(PDO $pdo,int $owner,string $binding,array $strategies,array $trial,array $rows,?array $call,array $input):array
{
    $row=vp3_call_guidance_row_v1($pdo,$owner,$binding);
    $methods=vp3_call_guidance_methods_v1($binding,$strategies,$trial);
    if($input['mode']==='guidance')$row=vp3_call_guidance_save_v1($pdo,$owner,$binding,$row,$methods,$input);
    // Invalidated trials must not silently resume if earlier feedback is restored later.
    if($row['method_key']!==''&&!isset($methods[$row['method_key']])&&in_array($input['mode'],['learn','forget','improvement','strategy','remove_strategy'],true))
        $row=vp3_call_guidance_save_v1($pdo,$owner,$binding,$row,$methods,['decision'=>'stop','revision'=>(int)$row['revision']]);
    $remaining=(int)$row['call_limit']-(int)$row['started_count'];
    $state=match(true){
        $row['method_key']===''=>'off',
        !isset($methods[$row['method_key']])=>'changed',
        $remaining<1=>'spent',
        default=>'active',
    };
    return ['state'=>$state,'revision'=>(int)$row['revision'],'method_key'=>$row['method_key'],'call_kind'=>$row['call_kind'],
        'call_limit'=>(int)$row['call_limit'],'remaining'=>$remaining,'pause_phrase'=>$row['pause_phrase'],'methods'=>array_values($methods)]
        +vp3_call_guidance_report_v1($pdo,$owner,$binding,$methods,$rows,$call);
}

/**
 * Called only under the owner lock, after current admission, recording and consent checks.
 * null = ordinary call, [] = a pinned call lost permission, otherwise the exact approved method.
 */
function vp3_call_guidance_live_v1(PDO $pdo,array $context,string $sid,bool $start=false):?array
{
    $current=$context['current'];$kind=$current['contact_call_kind']??'';
    if(!in_array($kind,['scheduled','automatic'],true))return null;
    $owner=(int)$context['row']['owner_user_id'];$contact=$current['contact_id'];$peer=$current['fields']['To'];
    $scope=['owner_user_id'=>$owner,'conversation_id'=>$current['conversation_id'],'agent_id'=>$current['chat_agent_id']];
    // The previous release has neither table. A partial migration must never allow an unchecked reply.
    if(!table_exists('phone_call_guidance_v1')&&!table_exists('phone_call_guidance_uses_v1'))return null;
    $q=$pdo->prepare("SELECT c.* FROM phone_browser_calls_v1 c JOIN phone_operator_carrier_attempts_v1 a
        ON a.owner_user_id=c.owner_user_id AND a.provider_sid=c.provider_call_sid AND a.call_public_id=c.public_id
        WHERE c.owner_user_id=? AND c.provider_call_sid=? AND c.transport_kind='operator_scheduled'
        AND c.conversation_id=? AND c.chat_agent_id=? AND c.agent_id=? AND c.phone_number_id=? AND c.phone_e164=? AND c.peer_e164=?
        AND c.owner_phone_revision=0 AND c.paired_profile_id IS NULL AND c.paired_device_id IS NULL AND c.ended_epoch IS NULL
        AND a.event_id=? AND a.start_epoch=? AND a.state='submitted'");
    $q->execute([$owner,$sid,$scope['conversation_id'],$scope['agent_id'],$current['agent_id'],$current['number_id'],
        $current['fields']['From'],$peer,$context['row']['event_id'],$context['row']['start_epoch']]);
    $call=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if(!$call)return [];
    $id=(int)$call['id'];$source=vp3_call_learning_source_v1($call);
    $q=$pdo->prepare('SELECT * FROM phone_call_guidance_uses_v1 WHERE call_id=?');
    $q->execute([$id]);$pin=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if(!$pin&&!$start)return null;
    $line=vp3_phone_workspace_number_v1($pdo,$scope,$current['number_id']);
    $binding=vp3_call_review_binding_v1($scope,$line,$peer,$contact);
    $row=vp3_call_guidance_row_v1($pdo,$owner,$binding);
    $revision=(int)$row['revision'];$key=$row['method_key'];
    if($pin){
        if((int)$pin['owner_user_id']!==$owner||$pin['source_key']!==$source||$pin['binding_key']!==$binding
            ||$pin['method_key']!==$key||(int)$pin['revision']!==$revision||$pin['call_kind']!==$kind)return [];
    }elseif($key===''||!in_array($row['call_kind'],[$kind,'both'],true)||$id<=(int)$row['through_id']
        ||(int)$row['started_count']>=(int)$row['call_limit'])return null;
    $matches=vp3_phone_caller_contacts_lookup_v1($pdo,$owner,[$peer],true);
    if(($matches[$peer]['id']??0)!==$contact)return [];
    $read=static fn(array $refs)=>vp3_call_learning_rows_v1($pdo,$scope,$binding,$contact,$peer,$line,$refs);
    $trial=vp3_call_improvement_v1($pdo,$owner,$binding,[],$read,null,['mode'=>'load']);
    $methods=vp3_call_guidance_methods_v1($binding,vp3_call_learning_strategies_v1($pdo,$owner,$binding),$trial);
    if(!isset($methods[$key]))return [];
    if(!$pin){
        $q=$pdo->prepare('UPDATE phone_call_guidance_v1 SET started_count=started_count+1 WHERE owner_user_id=? AND binding_key=?
            AND revision=? AND started_count<call_limit');
        $q->execute([$owner,$binding,$revision]);
        if($q->rowCount()!==1)return [];
        $pdo->prepare('INSERT INTO phone_call_guidance_uses_v1(call_id,owner_user_id,binding_key,source_key,revision,method_key,call_kind,replies,pauses)
            VALUES(?,?,?,?,?,?,?,0,0)')->execute([$id,$owner,$binding,$source,$revision,$key,$kind]);
    }
    return ['call_id'=>$id,'revision'=>$revision,'method_key'=>$key,'approach'=>$methods[$key]['approach'],'pause_phrase'=>$row['pause_phrase']];
}

function vp3_call_guidance_count_v1(PDO $pdo,int $owner,array $guidance,bool $pause):void
{
    $field=$pause?'pauses':'replies';
    $q=$pdo->prepare("UPDATE phone_call_guidance_uses_v1 SET $field=$field+1 WHERE call_id=? AND owner_user_id=? AND revision=? AND method_key=?");
    $q->execute([$guidance['call_id'],$owner,$guidance['revision'],$guidance['method_key']]);
    if($q->rowCount()!==1)throw new RuntimeException('Call guidance changed during this turn.');
}
