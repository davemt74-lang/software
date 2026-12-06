<?php
declare(strict_types=1);
require_once __DIR__.'/agent-operator-scheduled-assignment-v1.php';

/** Fixed public reasons only; never persist provider errors or private call text. */
function vp3_operator_dispatch_block_labels_v1():array
{
    return [
        'owner_permission'=>'Owner Auto Call permission is off.',
        'recipient_opted_out'=>'A recorded do-not-call request blocks this number.',
        'calling_window'=>'The call is outside the owner’s saved calling hours.',
        'call_frequency'=>'The owner’s daily call limit or minimum time between calls blocks this attempt.',
        'phone_busy'=>'Another call or unsettled carrier attempt occupies the phone.',
        'route_or_recording_changed'=>'The assigned line or recording/transcription permission changed.',
        'assignment_changed'=>'The schedule or its Operator assignment changed.',
        'agenda_changed'=>'The enabled call agenda changed.',
        'calendar_conflict'=>'Another Calendar event or booking overlaps the call.',
        'chat_unavailable'=>'The assigned private Chat is unavailable.',
        'access_changed'=>'Calling access changed.',
        'carrier_unavailable'=>'The carrier configuration or callback route is unavailable.',
        'specialist_unavailable'=>'Operator is unavailable.',
        'question_preparation_changed'=>'The reviewed call questions changed.',
        'questions_reviewed'=>'The agenda’s questions are already reviewed and there is no new call reason.',
        'owner_phone_required'=>'Save an owner callback number before enabling GitHub calls.',
        'owner_phone_changed'=>'The reviewed owner number or calling preferences changed.',
        'private_chat_required'=>'An exact private Agent conversation is required.',
        'line_changed'=>'The reviewed outbound line changed.',
        'policy_changed'=>'The GitHub call policy changed.',
        'source_changed'=>'The GitHub incident or its verification changed.',
        'source_unavailable'=>'Current GitHub evidence could not be verified.',
        'source_required'=>'A fresh GitHub check is required before dialing.',
        'source_busy'=>'Another GitHub verification holds the source lease.',
        'source_backoff'=>'GitHub requests are waiting for the provider retry time.',
        'source_budget'=>'The worker reached its GitHub verification budget.',
        'source_proof_expired'=>'The short pre-call GitHub verification expired.',
        'carrier_not_sent'=>'The call was stopped before contacting the carrier. Check the assigned line and carrier settings.',
        'carrier_rejected'=>'The carrier rejected the call request.',
        'carrier_invalid_destination'=>'The carrier rejected the destination number. Check the contact number.',
        'carrier_unverified_destination'=>'The carrier requires a verified destination for this account.',
        'carrier_changed'=>'The carrier account or callback route changed.',
    ];
}

function vp3_operator_outreach_diagnostics_ready_v1(PDO $pdo):bool
{
    try{$pdo->query('SELECT decision,decision_epoch FROM phone_operator_agendas_v1 WHERE 1=0');return true;}
    catch(PDOException){return false;}
}

function vp3_operator_outreach_last_review_v1(PDO $pdo,array $scope):?array
{
    if(empty($scope['conversation_id'])||(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null))return null;
    try{
        $q=$pdo->prepare('SELECT decision,decision_epoch FROM phone_operator_agendas_v1 WHERE owner_user_id=? AND conversation_id=?
            AND chat_agent_id=? AND enabled=1 AND decision_epoch>0 AND decision_epoch=checked_epoch ORDER BY decision_epoch DESC,contact_id LIMIT 1');
        $q->execute([$scope['owner_user_id'],$scope['conversation_id'],$scope['agent_id']]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        return $row?vp3_operator_outreach_decision_v1($row['decision'],(int)$row['decision_epoch']):null;
    }catch(PDOException){return null;}
}

/** Only fixed decision codes may enter app diagnostics. */
function vp3_operator_outreach_decision_v1(string $state,int $now):array
{
    $reasons=['prepared','owner_permission','recipient_permission','recipient_opted_out','no_reason','brainstorm_unavailable','already_planned','contact_changed','route_or_recording_changed','questions_reviewed','question_preparation_changed',
        'calling_window','call_frequency','phone_busy','calendar_conflict','chat_unavailable','carrier_unavailable','access_changed','changed','error'];
    return ['reason'=>in_array($state,$reasons,true)?$state:'error','at'=>gmdate(DATE_ATOM,$now)];
}

function vp3_operator_outreach_schema_ready_v1(PDO $pdo):bool
{
    try{
        $pdo->query('SELECT owner_user_id,contact_id,conversation_id,chat_agent_id,number_id,destination_hash,topics,questions,review_missed,review_account,enabled,revision,checked_epoch,decision,decision_epoch FROM phone_operator_agendas_v1 WHERE 1=0');
        $pdo->query('SELECT owner_user_id,contact_id,reason_hash,event_id,agenda_revision,purpose,missed_event_id FROM phone_operator_outreach_uses_v1 WHERE 1=0');
        return true;
    }catch(PDOException){return false;}
}

/** Owner attestation is NOT independent recipient verification or a dial grant. */
function vp3_operator_admission_schema_ready_v1(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT owner_user_id,contact_id,agent_id,revision,enabled,binding_hash,purpose,attested_epoch,expires_epoch FROM phone_operator_consent_reviews_v1 WHERE 1=0');
        $pdo->query('SELECT owner_user_id,destination_hash,withdrawn_epoch FROM phone_operator_recipient_optouts_v1 WHERE 1=0');
        return vp3_operator_schedule_assignment_ready_v1($pdo);
    }catch(PDOException){return false;}
}
function vp3_operator_admission_install_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new RuntimeException('Install Operator readiness storage outside a transaction.');
    $suffix=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS phone_operator_consent_reviews_v1 (
        owner_user_id BIGINT NOT NULL,contact_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,revision BIGINT NOT NULL,
        enabled SMALLINT NOT NULL DEFAULT 0,binding_hash CHAR(64) NOT NULL,purpose VARCHAR(32) NOT NULL,
        attested_epoch BIGINT NOT NULL,expires_epoch BIGINT NOT NULL,
        PRIMARY KEY(owner_user_id,contact_id,agent_id)
    )".$suffix);
    $pdo->exec("CREATE TABLE IF NOT EXISTS phone_operator_recipient_optouts_v1 (
        owner_user_id BIGINT NOT NULL,destination_hash CHAR(64) NOT NULL,withdrawn_epoch BIGINT NOT NULL,
        PRIMARY KEY(owner_user_id,destination_hash)
    )".$suffix);
    $pdo->exec("CREATE TABLE IF NOT EXISTS phone_operator_agendas_v1 (
        owner_user_id BIGINT NOT NULL,contact_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL,chat_agent_id BIGINT NOT NULL,
        number_id BIGINT NOT NULL,destination_hash CHAR(64) NOT NULL,topics TEXT NOT NULL,questions TEXT NOT NULL,review_missed SMALLINT NOT NULL,
        review_account SMALLINT NOT NULL DEFAULT 0,
        enabled SMALLINT NOT NULL,revision BIGINT NOT NULL,checked_epoch BIGINT NOT NULL,
        PRIMARY KEY(owner_user_id,contact_id,conversation_id,chat_agent_id)
    )".$suffix);
    $pdo->exec("CREATE TABLE IF NOT EXISTS phone_operator_outreach_uses_v1 (
        owner_user_id BIGINT NOT NULL,contact_id BIGINT NOT NULL,reason_hash CHAR(64) NOT NULL,event_id BIGINT NOT NULL,
        agenda_revision BIGINT NOT NULL,purpose VARCHAR(32) NOT NULL,missed_event_id BIGINT NOT NULL,PRIMARY KEY(owner_user_id,contact_id,reason_hash),UNIQUE(owner_user_id,event_id)
    )".$suffix);
    require_once __DIR__.'/schema-metadata.php';
    foreach(['review_account'=>'SMALLINT NOT NULL DEFAULT 0','decision'=>"VARCHAR(32) NOT NULL DEFAULT ''",'decision_epoch'=>'BIGINT NOT NULL DEFAULT 0'] as $column=>$definition){
        if(!schema_metadata_column_exists($pdo,'phone_operator_agendas_v1',$column)){
            try{$pdo->exec('ALTER TABLE phone_operator_agendas_v1 ADD COLUMN '.$column.' '.$definition);}
            catch(PDOException $e){if(!schema_metadata_column_exists($pdo,'phone_operator_agendas_v1',$column))throw $e;}
        }
    }
    vp3_operator_schedule_assignment_install_v1($pdo,$suffix);
    if(!vp3_operator_admission_schema_ready_v1($pdo))throw new RuntimeException('Operator readiness storage could not be installed.');
}
