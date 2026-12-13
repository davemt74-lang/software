<?php
declare(strict_types=1);

/** A decision can allow one non-binding discussion to continue. No paid action or contract is authorized. */
function vp3_operator_decision_install_v1(PDO $pdo):void
{
    $suffix=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS phone_operator_decisions_v1 (
        public_id CHAR(32) PRIMARY KEY, owner_user_id BIGINT NOT NULL, conversation_id BIGINT NOT NULL,
        chat_agent_id BIGINT NOT NULL, call_sid VARCHAR(40) NOT NULL, step_number INTEGER NOT NULL,
        state VARCHAR(20) NOT NULL, expires_epoch BIGINT NOT NULL, UNIQUE(call_sid,step_number))".$suffix);
}
/** Older MySQL decision tables use the server default collation. Carrier IDs are exact bytes. */
function vp3_operator_decision_sid_sql_v1(PDO $pdo):string
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'CAST(d.call_sid AS BINARY)':'d.call_sid';
}
function vp3_operator_decision_required_v1(string $speech):bool
{
    return (bool)preg_match('/\b(?:owner approval|authorize|authorise|approve|accept (?:this|the|our|my)|commit to|place (?:the|an) order|buy it|confirm (?:the|your|this) (?:order|purchase|booking|deal|contract)|will you pay|agree to (?:pay|the|our|this)|sign (?:the|this|our)|book it|make (?:a|the) payment|go ahead with|do we have a deal)\b/iu',$speech);
}
function vp3_operator_decision_pause_v1(int $step,bool $first=false):string
{
    $url=vp3_phone_browser_callback_v1('operator_answer',['event'=>'decision'.$step]);
    return '<Response>'.($first?vp3_phone_voice_say_v140('I cannot make commitments. Please hold briefly while I check whether to continue.'):'')
        .'<Pause length="4"/><Redirect method="POST">'.vp3_phone_browser_xml_v1($url).'</Redirect></Response>';
}
function vp3_operator_decision_open_v1(PDO $pdo,array $context,string $sid,int $step,int $now):void
{
    $row=$context['row'];$id=bin2hex(random_bytes(16));$end=min((int)$row['end_epoch'],$now+40);
    $pdo->prepare("INSERT INTO phone_operator_decisions_v1(public_id,owner_user_id,conversation_id,chat_agent_id,call_sid,step_number,state,expires_epoch)
        VALUES(?,?,?,?,?,?,'waiting',?)")->execute([$id,$row['owner_user_id'],$row['conversation_id'],$row['chat_agent_id'],$sid,$step,$end]);
    $key='decision:'.$id;
    vp3_phone_workspace_delivery_v1($pdo,['owner_user_id'=>(int)$row['owner_user_id'],'conversation_id'=>(int)$row['conversation_id'],
        'chat_agent_id'=>(int)$row['chat_agent_id'],'public_id'=>$key,'contact_id'=>(int)$row['contact_id']],'scheduled_outcome',$key,
        'Operator paused a scheduled call for your decision. Open Phone in this Chat before '.gmdate('H:i:s \U\T\C',$end).'. No commitment was made.',
        ['status'=>'decision_requested']);
}
function vp3_operator_decision_pending_v1(PDO $pdo,array $scope,int $now):array
{
    if(!$scope['conversation_id']||!vp3_phone_voicemail_owner_private_v1())return [];
    try{
        $decisionSid=vp3_operator_decision_sid_sql_v1($pdo);
        $q=$pdo->prepare("SELECT d.public_id,d.expires_epoch,t.speech_text,c.name FROM phone_operator_decisions_v1 d
            JOIN phone_voice_turns_v140 t ON t.call_sid=$decisionSid AND t.step_number=d.step_number AND t.owner_user_id=d.owner_user_id
            JOIN phone_operator_carrier_attempts_v1 a ON a.provider_sid=$decisionSid AND a.owner_user_id=d.owner_user_id
            JOIN phone_operator_occurrences_v1 o ON o.owner_user_id=a.owner_user_id AND o.event_id=a.event_id AND o.start_epoch=a.start_epoch
            JOIN crm_contacts c ON c.id=o.contact_id AND c.owner_user_id=o.owner_user_id AND c.status<>'archived'
            WHERE d.owner_user_id=? AND d.conversation_id=? AND d.chat_agent_id=? AND d.state='waiting' AND d.expires_epoch>?
            AND o.conversation_id=d.conversation_id AND o.chat_agent_id=d.chat_agent_id AND o.state='submitted' AND o.reason='conversation_active'
            AND a.state='submitted' AND a.recording_state='started' AND t.state='owner_wait' LIMIT 1");
        $q->execute([$scope['owner_user_id'],$scope['conversation_id'],$scope['agent_id'],$now]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }catch(PDOException){return [];}
}
function vp3_operator_decision_choose_v1(PDO $pdo,array $scope,array $input,?int $now=null):array
{
    vp3_phone_voicemail_require_private_v1();
    $owner=$scope['owner_user_id'];$id=$input['decision_id']??'';$choice=$input['choice']??'';
    if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)||!in_array($choice,['discuss','end'],true))
        vp3_phone_workspace_error_v1('phone_decision_invalid',422,'Choose whether Operator should keep gathering information.');
    require_once __DIR__.'/agent-operator-answer-v1.php';
    return section12_owner_transaction($pdo,$owner,static function()use($pdo,$owner,$scope,$id,$choice,$now){
        $now??=time();
        $q=$pdo->prepare("SELECT * FROM phone_operator_decisions_v1 WHERE public_id=? AND owner_user_id=? AND conversation_id=?
            AND chat_agent_id=? AND state='waiting' AND expires_epoch>?".vp3_phone_workspace_lock_v1($pdo));
        $q->execute([$id,$owner,$scope['conversation_id'],$scope['agent_id'],$now]);$decision=$q->fetch(PDO::FETCH_ASSOC);
        $context=$decision?vp3_operator_conversation_context_v1($pdo,$owner,$decision['call_sid'],$now,true):[];
        if(!$context||(int)$context['current']['conversation_id']!==$scope['conversation_id']||(int)$context['current']['chat_agent_id']!==$scope['agent_id'])
            vp3_phone_workspace_error_v1('phone_decision_expired',409,'This decision expired or the call changed.');
        $pdo->prepare("UPDATE phone_operator_decisions_v1 SET state=? WHERE public_id=? AND state='waiting'")->execute([$choice,$id]);
        return ['decision'=>$choice];
    });
}
/** Signed carrier polls only observe a decision from the original private owner session. */
function vp3_operator_decision_poll_v1(PDO $pdo,int $owner,string $sid,int $step,callable $clock):string
{
    return section12_owner_transaction($pdo,$owner,static function()use($pdo,$owner,$sid,$step,$clock){
        $now=$clock();$context=vp3_operator_conversation_context_v1($pdo,$owner,$sid,$now,true);
        if(!$context)return vp3_phone_browser_hangup_v1();
        $decisionSid=vp3_operator_decision_sid_sql_v1($pdo);
        $q=$pdo->prepare("SELECT d.* FROM phone_operator_decisions_v1 d JOIN phone_voice_turns_v140 t
            ON t.call_sid=$decisionSid AND t.step_number=d.step_number AND t.owner_user_id=d.owner_user_id
            WHERE d.owner_user_id=? AND d.call_sid=? AND d.step_number=? AND t.state='owner_wait'".vp3_phone_workspace_lock_v1($pdo));
        $q->execute([$owner,$sid,$step]);$decision=$q->fetch(PDO::FETCH_ASSOC);
        if(!$decision)return vp3_phone_browser_hangup_v1();
        $expired=$now>=(int)$decision['expires_epoch'];
        if(!$expired&&$decision['state']==='waiting')return vp3_operator_decision_pause_v1($step);
        $resume=!$expired&&$decision['state']==='discuss'&&$step<8;
        $reply=$resume?'I can gather information only. What options should I pass along?':'The owner will need to review this directly. Thank you. Goodbye.';
        $pdo->prepare("UPDATE phone_operator_decisions_v1 SET state=? WHERE public_id=?")->execute([$resume?'resumed':'closed',$decision['public_id']]);
        $pdo->prepare("UPDATE phone_voice_turns_v140 SET state='ready',response_text=? WHERE call_sid=? AND step_number=? AND state='owner_wait'")
            ->execute([$reply,$sid,$step]);
        if($resume)return vp3_operator_conversation_gather_v1($reply,$step+1);
        $row=$context['row'];
        $pdo->prepare("UPDATE phone_operator_occurrences_v1 SET reason='owner_review_required' WHERE owner_user_id=? AND event_id=? AND start_epoch=? AND state='submitted'")
            ->execute([$owner,$row['event_id'],$row['start_epoch']]);
        return vp3_phone_voice_end_v140($reply);
    });
}
