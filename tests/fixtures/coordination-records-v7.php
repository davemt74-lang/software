<?php
declare(strict_types=1);

function coordination_fixture_calendar(PDO $pdo): array
{
    $pdo->exec("CREATE TABLE user_calendar_events(id INTEGER PRIMARY KEY,owner_user_id INTEGER,title VARCHAR(190),
        description TEXT,location VARCHAR(190),start_at_utc DATETIME,end_at_utc DATETIME,timezone VARCHAR(80),all_day INTEGER,
        recurrence VARCHAR(16),agent_notifications INTEGER,source VARCHAR(32),source_reference VARCHAR(190),
        status VARCHAR(24),created_by_agent_id INTEGER,updated_at DATETIME)");
    $start = gmdate('Y-m-d H:i:s', time()+86400);
    $end = gmdate('Y-m-d H:i:s', time()+90000);
    $insert = $pdo->prepare("INSERT INTO user_calendar_events VALUES(?,?,?,?,'Launch room',?,?,'UTC',0,'none',1,
        'user','','active',NULL,CURRENT_TIMESTAMP)");
    $insert->execute([701,1,'Vendor launch rehearsal','The vendor delivery must arrive before the rehearsal.', $start, $end]);
    $insert->execute([702,2,'OTHER_OWNER_CALENDAR_FIXTURE','Do not include this calendar.', $start, $end]);
    return ['planning:calendar:event:701', $start];
}

function coordination_fixture_gmail_setup(PDO $pdo, array $owner, bool $mysql, int $agentId=7, int $conversationId=11, bool $installed=false): void
{
    putenv('VP3_GMAIL_CLIENT_ID=coordination-fixture');
    putenv('VP3_GMAIL_CLIENT_SECRET=local-test-only');
    $connectionKey = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
    $ownerKey = $mysql ? 'INT UNSIGNED' : 'INTEGER';
    if(!$installed)$pdo->exec("CREATE TABLE agent_connections_v1 (
        id $connectionKey PRIMARY KEY,owner_user_id $ownerKey NOT NULL,provider VARCHAR(32) NOT NULL,
        status VARCHAR(20) NOT NULL,read_enabled INTEGER NOT NULL,authorization_key CHAR(64) NOT NULL,
        client_fingerprint CHAR(64) NOT NULL)".($mysql ? ' ENGINE=InnoDB' : ''));
    agent_connection_gmail_inbox_install_v1($pdo);
    agent_connection_gmail_inbox_receipts_install_v1($pdo);
    agent_connection_gmail_inbox_initial_install_v1($pdo);
    agent_email_matters_install_v1($pdo);
    agent_email_triage_install_v1($pdo);
    agent_email_running_report_install_v1($pdo);
    agent_connection_gmail_inbox_activity_install_v1($pdo);

    $grant = str_repeat('d',64);
    $pdo->prepare("INSERT INTO agent_connections_v1(id,owner_user_id,provider,status,read_enabled,authorization_key,client_fingerprint) VALUES (88,1,'gmail','connected',1,?,?)")
        ->execute([$grant,agent_connections_client_fingerprint_v1()]);
    $pdo->prepare("INSERT INTO agent_connection_gmail_inbox_v1
        (owner_user_id,connection_id,authorization_key,enabled,rules_json,revision,enabled_at_ms,history_id,last_status)
        VALUES (1,88,?,1,?, ?,?,'111','waiting')")
        ->execute([$grant,json_encode(['triage_enabled'=>true,'content_analysis'=>true],JSON_THROW_ON_ERROR),
            str_repeat('e',32),(time()-3600)*1000]);

    $scope = agent_connection_gmail_inbox_initial_scope_v1($pdo,$owner);
    canvas_pipeline_check(($scope['state'] ?? '') === 'ready', 'the Gmail fixture has an authorized analysis grant');
    $runId = str_repeat('a',32);
    $ref = agent_connection_gmail_inbox_chat_ref_v1($scope,$runId);
    $context = json_encode(['source'=>'agent_connection_gmail_first_review',
        'gmail_first_review_v1'=>['run_id'=>$runId,'report_ref'=>$ref]],JSON_THROW_ON_ERROR);
    $now = agent_commerce_time_pa2();
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at)
        VALUES (?,NULL,'assistant','Saved Gmail connection marker.',?,?)")->execute([$conversationId,$context,$now]);
    $delivery = ['run_id'=>$runId,'report_ref'=>$ref,'agent_id'=>$agentId,'conversation_id'=>$conversationId,'message_id'=>(int)$pdo->lastInsertId()];
    $pdo->prepare("INSERT INTO agent_connection_gmail_inbox_initial_v1
        (owner_user_id,connection_id,generation_id,rules_hash,run_id,days,started_at_ms,phase,report_json,updated_at)
        VALUES (1,88,?,?,?,3,?,'ready',?,?)")
        ->execute([$scope['generation'],$scope['rules_hash'],$runId,(time()-1800)*1000,
            json_encode(['chat_delivery'=>$delivery],JSON_THROW_ON_ERROR),$now]);
}

function coordination_fixture_gmail_observe(PDO $pdo, array $owner, int $version=1,
    ?string $summary='The vendor moved the delivery to the morning of the launch rehearsal.', string $state='open'): string
{
    $policy = agent_connection_gmail_inbox_policy_v1($pdo,(int)$owner['id']);
    $message = [
        'message_id'=>'coordination_vendor_message_'.$version,'thread_id'=>'coordination_vendor_thread',
        'received_at_ms'=>(string)((int)$policy['enabled_at_ms']+($version+1)*1000),'from'=>'vendor@example.test',
        'subject'=>'Vendor delivery change','important'=>true,'reply'=>$version>1,'labels'=>['INBOX'],
        'assessment'=>['status'=>'assessed','reason'=>'deadline','context'=>'business','sender'=>'organization',
            'deadline_date'=>gmdate('Y-m-d',time()+86400)],
    ];
    $key = agent_email_matters_source_key_v1($policy,'thread',$message['thread_id']);
    agent_commerce_atomic_pa2($pdo,static function () use ($pdo,$policy,$message,$key,$summary,$state): void {
        $now = agent_commerce_time_pa2();
        $triage = agent_email_triage_record_v1($pdo,$policy,$message,$now);
        if ($triage === null) return;
        agent_email_running_report_enqueue_v1($pdo,$policy,$message,$triage,$now);
        if ($summary === null) return;
        // Seed the sealed provider analysis for the exact native triage item.
        $finding = ['subject'=>$message['subject'],'summary'=>$summary,'category'=>'decision','priority'=>'high','state'=>$state,
            'next_step'=>'Confirm the delivery window before the rehearsal.','followup_question'=>'Can the vendor arrive earlier?',
            'item_ref'=>$triage['id'],'source_is_evidence'=>true,
            'handoff'=>$state === 'open' ? 'needs_attention' : 'none'];
        $save = $pdo->prepare('UPDATE agent_email_running_report_v1 SET finding_enc=?,finding_priority=2,finding_state=?,
            analyzed_at=?,due_at=NULL,failures=0 WHERE thread_key=? AND source_triage_id=?');
        $save->execute([ai_encrypt_secret(json_encode($finding,JSON_THROW_ON_ERROR)),$state,$now,$key,$triage['id']]);
        canvas_pipeline_check($save->rowCount() === 1, 'Gmail writes one current encrypted finding for the native thread');
    });
    return 'gmail:'.$key;
}
