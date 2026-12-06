<?php
declare(strict_types=1);
require_once __DIR__.'/agent-operator-dispatch-preview-v1.php';
require_once __DIR__.'/phone-managed-transport-v1.php';
require_once __DIR__.'/agent-operator-recording-v1.php';

/** Submit one prepared occurrence through the supplied carrier adapter. */
function vp3_operator_carrier_attempt_v1(PDO $pdo,int $owner,int $series,int $start,callable $carrier,?int $clock=null,?callable $sourceHttp=null,?array &$sourceBudget=null):string
{
    if(vp3_phone_transaction_active_v1($pdo))throw new LogicException('Carrier submission requires its own committed reservation.');
    $key=[$owner,$series,$start];
    $where='owner_user_id=? AND event_id=? AND start_epoch=?';
    $githubId=null;$proof=null;
    $prior=$pdo->prepare('SELECT state FROM phone_operator_carrier_attempts_v1 WHERE '.$where);$prior->execute($key);
    $priorState=$prior->fetchColumn();$prior->closeCursor();if($priorState!==false)return $priorState;
    $hint=$pdo->prepare('SELECT * FROM phone_operator_occurrences_v1 WHERE '.$where);$hint->execute($key);$row=$hint->fetch(PDO::FETCH_ASSOC);$hint->closeCursor();
    if($row&&($githubId=vp3_operator_github_occurrence_id_v1($pdo,$row))!==null){
        require_once __DIR__.'/agent-operator-owner-github-v1.php';
        $sourceBudget??=['remaining'=>1,'deadline'=>microtime(true)+25];
        if($sourceBudget['remaining']<1||microtime(true)>=$sourceBudget['deadline']){
            vp3_operator_owner_github_hold_v1($pdo,$row,'source_budget',$clock??time());return 'source_budget';
        }
        --$sourceBudget['remaining'];
        $preflight=vp3_operator_owner_github_preflight_v1($pdo,$row,$clock,$sourceHttp,$sourceBudget['deadline']);
        if($preflight['reason']!=='eligible')return $preflight['reason'];
        $proof=$preflight['proof'];
    }
    $reserved=section12_owner_transaction($pdo,$owner,static function()use($pdo,$key,$where,$clock,$proof,$githubId){
        $prior=$pdo->prepare("SELECT state FROM phone_operator_carrier_attempts_v1 WHERE ".$where);
        $prior->execute($key);
        if(($state=$prior->fetchColumn())!==false)return ['existing'=>$state];
        $query=$pdo->prepare("SELECT * FROM phone_operator_occurrences_v1 WHERE ".$where);
        $query->execute($key);
        $row=$query->fetch(PDO::FETCH_ASSOC);
        if(!$row)return ['existing'=>'unavailable'];
        $now=$clock??time();
        $plan=vp3_operator_preview_request_v1($pdo,$row,$now,$proof);
        if(isset($plan['owner_github_request_id'])&&$proof===null)$plan=['reason'=>'source_required'];
        if($plan['reason']!=='eligible'){
            if($row['state']==='prepared'&&isset(vp3_operator_dispatch_block_labels_v1()[$plan['reason']])){
                // Keep the last actual dialing check while leaving the occurrence
                // retryable until its original window closes. No carrier claim.
                $pdo->prepare('UPDATE phone_operator_occurrences_v1 SET reason=?,observed_epoch=? WHERE '.$where." AND state='prepared'")
                    ->execute([$plan['reason'],$now,...$key]);
                if($githubId!==null)vp3_operator_owner_github_sync_v1($pdo,$key[0],$key[1],$key[2],$now);
            }
            return ['existing'=>$plan['reason']];
        }
        require_once __DIR__.'/agent-specialist-native-v1.php';
        $specialist = vp3_specialist_native_job_v1($pdo,['id'=>$key[0]],'operator',true,'operator-occurrence',$key[1].':'.$key[2]);
        $pdo->prepare("INSERT INTO phone_operator_carrier_attempts_v1(owner_user_id,event_id,start_epoch,started_epoch,state,destination_hash)
            VALUES(?,?,?,?,'submitting',?)")->execute([...$key,$now,hash('sha256',$plan['fields']['To'])]);
        $pdo->prepare("UPDATE phone_operator_occurrences_v1 SET state='submitting',reason='carrier_submitting' WHERE ".$where)->execute($key);
        if(isset($plan['owner_email_request_id']))vp3_operator_owner_email_sync_v1($pdo,$key[0],$key[1],$key[2],$now);
        if(isset($plan['owner_github_request_id']))vp3_operator_owner_github_sync_v1($pdo,$key[0],$key[1],$key[2],$now);
        return ['plan'=>$plan,'account'=>$plan['account_sid'],'specialist_runtime'=>$specialist];
    });
    if(isset($reserved['existing']))return $reserved['existing'];
    // The committed claim also fences another worker while this request is in flight.
    $sid=null;$veto=null;$carrierEntered=false;
    if(isset($reserved['plan']['owner_email_request_id'])){
        try{$reserved['plan']=vp3_operator_owner_email_transport_current_v1($pdo,$reserved['plan'],$clock,$sourceHttp);}
        catch(VP3PhoneAgentEmailCallException $error){$veto=vp3_operator_owner_email_reason_v1($error->reason);}
        catch(Throwable){$veto='source_unavailable';}
    }
    if(isset($reserved['plan']['owner_github_request_id'])){
        try{$reserved['plan']=vp3_operator_owner_github_transport_current_v1($pdo,$reserved['plan'],$clock);}
        catch(VP3OperatorOwnerGitHubExceptionV1 $error){$veto=$error->reason;}
        catch(Throwable){$veto='source_unavailable';}
    }
    if ($veto === null) {
        try { $reserved['specialist_runtime']->assertCurrent(); }
        catch (RuntimeException $error) { $veto='specialist_unavailable'; }
    }
    if($veto!==null&&isset($reserved['plan']['owner_github_request_id'])&&!$carrierEntered
        &&vp3_operator_owner_github_release_before_transport_v1($pdo,$reserved['plan'],$veto,$clock??time()))return $veto;
    if($veto===null){
        try{
            $carrierEntered=true;
            $reply=$carrier($reserved['plan']);
            $fields=$reserved['plan']['fields'];
            if(is_array($reply)&&vp3_managed_transport_sid_v1($reply['sid']??null)
                &&($reply['account_sid']??null)===$reserved['account']&&($reply['from']??null)===$fields['From']
                &&($reply['to']??null)===$fields['To'])$sid=$reply['sid'];
        }catch(VP3PhoneBeforeSendException){
            $veto='carrier_not_sent';
        }catch(VP3PhoneCallRejectedException $error){
            $veto=in_array($error->getMessage(),['carrier_invalid_destination','carrier_unverified_destination'],true)?$error->getMessage():'carrier_rejected';
        }catch(Throwable){ /* A timeout can arrive after carrier acceptance. Keep the claim. */ }
    }
    $receiptTransaction=isset($reserved['plan']['owner_github_request_id'])?'vp3_operator_owner_github_receipt_transaction_v1':'section12_owner_transaction';
    $result=$receiptTransaction($pdo,$owner,static function()use($pdo,$sid,$key,$where,$reserved,$clock,$veto){
        if($veto!==null&&isset($reserved['plan']['owner_github_request_id'])){
            $q=$pdo->prepare('SELECT is_active FROM users WHERE id=?'.vp3_phone_workspace_lock_v1($pdo));$q->execute([$key[0]]);
            $active=(int)$q->fetchColumn();$q->closeCursor();if($active!==1)$veto='owner_unavailable';
        }
        $state=$veto!==null?'blocked':($sid===null?'uncertain':'submitted');
        $update=$pdo->prepare("UPDATE phone_operator_carrier_attempts_v1 SET state=?,provider_sid=? WHERE ".$where." AND state='submitting'");
        try{
            $update->execute([$state,$sid,...$key]);
        }catch(PDOException $error){
            if($error->getCode()!=='23000'||$sid===null)throw $error;
            $state='uncertain';
            $update->execute([$state,null,...$key]);
        }
        $pdo->prepare("UPDATE phone_operator_occurrences_v1 SET state=?,reason=?,observed_epoch=?,
                chat_notice_after=CASE WHEN contact_id>0 AND ?='blocked' THEN ? ELSE chat_notice_after END
            WHERE ".$where." AND state='submitting'")
            ->execute([$state,$veto??'carrier_'.$state,$clock??time(),$state,$clock??time(),...$key]);
        if($state==='submitted'){
            $attempt=vp3_operator_recording_attempt_v1($pdo,$key[0],$sid,true);
            vp3_operator_recording_bind_call_v1($pdo,$attempt,$reserved['plan'],$clock??time());
        }
        if(isset($reserved['plan']['owner_email_request_id']))vp3_operator_owner_email_sync_v1($pdo,$key[0],$key[1],$key[2],$clock??time());
        if(isset($reserved['plan']['owner_github_request_id']))vp3_operator_owner_github_sync_v1($pdo,$key[0],$key[1],$key[2],$clock??time());
        return $state;
    });
    if(isset($reserved['plan']['owner_github_request_id'])){
        // Acceptance is already durable. A missing Chat can only defer this separate receipt.
        try{vp3_operator_owner_github_deliver_v1($pdo,$owner,$reserved['plan']['owner_github_request_id'],$clock??time());}catch(Throwable){}
    }
    return $result;
}
