<?php
declare(strict_types=1);

// Only the disposable native owner fixture calls this extension of the original
// team rotation. The normal rotation retains its no-message assertion.
if(PHP_SAPI!=='cli'||!defined('VP3_TRIAL_RECOVERY_V7'))exit(64);

function phase7_begin(PDO $db,bool $open,bool $delivery,string $task,string $project,string $story):array
{
    $ticket=getenv('VP3_REHEARSAL_TICKET');
    if($db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite'||!is_string($ticket)||!preg_match('/^[a-f0-9]{32}$/D',$ticket))
        throw new RuntimeException('Use the isolated Phase 7 supervisor');
    $db->exec('CREATE TABLE rehearsal_origin_v8(ticket TEXT PRIMARY KEY)');
    $db->prepare('INSERT INTO rehearsal_origin_v8 VALUES(?)')->execute([$ticket]);
    $schema=hash('sha256',json_encode($db->query("SELECT name,sql FROM sqlite_master WHERE sql IS NOT NULL ORDER BY name")
        ->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR));
    $start=time();$due=$start+1800;
    [$baseline,$cursor]=$db->query('SELECT COUNT(*),COALESCE(MAX(id),0) FROM chat_messages')->fetch(PDO::FETCH_NUM);
    if($delivery){
        // A deadline is shared by two readers. Only one decision is owed.
        $db->prepare("INSERT INTO vp3_production_tasks_v1
            (id,owner_user_id,production_id,story_id,title,instructions,media_type,due_epoch,state,revision,assignment_revision,
             credential_hash,editor_revision,agent_id,conversation_id,created_epoch,updated_epoch)
             VALUES(?,1,?,?,'Unassigned shot','PRIVATE BRIEF','video',?,'draft',1,0,'',0,0,0,?,?)")
           ->execute([$task,$project,$story,$due,$start,$start]);
    }
    return compact('open','delivery','start','due','baseline','cursor','schema');
}

function phase7_turn(PDO $db,array &$trial,int $turn,array $latest,array $scope):void
{
    $q=$db->prepare('SELECT COUNT(*) FROM vp3_role_journal_v3 WHERE '.VP3_ROLE_WHERE_V3." AND kind='inspection'");
    $q->execute($scope);
    $present=(bool)$db->query("SELECT 1 FROM agent_activity_state WHERE user_id=1 AND context_key='chat:170'")->fetchColumn();
    $trial['turns'][]=['attempt'=>$turn+1,'elapsed'=>time()-$trial['start'],'inspections'=>(int)$q->fetchColumn(),
        'open'=>$present,'ready'=>count(array_filter($latest,static fn($s)=>$s==='ready'))];
    scope_check($present===$trial['open']&&$db->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$trial['baseline'],
        'No premature Chat delivery or presence change while OB1 is busy');
}

function phase7_close(PDO $db,array $trial,array $owner,array $binding,array $scope,int $run,array $before):void
{
    $expected=(int)$trial['delivery'];
    $read=static function()use($db,$trial):array{
        $q=$db->prepare('SELECT id,conversation_id,message,context_json FROM chat_messages WHERE id>? ORDER BY id');
        $q->execute([$trial['cursor']]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    };
    if(!$expected){
        // The team fixture includes a real Mission awaiting an owner's review.
        // The larger OB1 batch reaches it on the first pass. Exercise quiet
        // hours with that live question still eligible instead of relying on
        // the older batch size to keep the Mission out of reach.
        $minute=(int)gmdate('G')*60+(int)gmdate('i');
        $db->prepare('INSERT INTO vp3_owner_quiet_v6 VALUES(?,?,?,?,?,?,?,1)')
            ->execute([...$scope,($minute+1380)%1440,($minute+60)%1440,'UTC']);
        scope_check(vp3_owner_quiet_v6($db,$scope,time())['active'],'The owner has active quiet hours');
    }
    $counts=['failed'=>0];
    vp3_specialist_minute_v8($db,3,$counts);
    $saved=$read();
    scope_check(!$counts['failed']&&$counts['specialist_events']['posted']===$expected&&count($saved)===$expected,
        'The scheduled worker saved exactly the expected number of questions');
    if(!$expected){
        $held=$db->prepare("SELECT COUNT(*) FROM vp3_specialist_events_v1 e
            JOIN vp3_owner_decisions_v6 d ON d.report_id=e.source_key AND d.role_id=e.specialist
                AND d.owner_id=e.owner_id AND d.agent_id=e.agent_id AND d.chat_id=e.chat_id AND d.policy_revision=e.policy_revision
            JOIN vp3_report_attention_v8 a ON a.decision_id=d.decision_id
            WHERE e.kind='review_finding' AND e.specialist='mission' AND e.state='pending' AND e.checked_epoch>0
                AND d.run_id=? AND d.message_id=0 AND a.disposition='held' AND a.basis='quiet'");
        $held->execute([$run]);
        scope_check((int)$held->fetchColumn()===1,'The worker holds the reviewed Mission for quiet hours');
        $held->closeCursor();
    }
    $message=(int)($saved[0]['id']??0);
    if($expected){
        $ctx=json_decode($saved[0]['context_json'],true,32,JSON_THROW_ON_ERROR);
        $decision=vp3_owner_lookup_v6($db,$scope,$ctx['owner_decision_id']);
        scope_check((int)$decision['run_id']===$run&&(int)$decision['message_id']===$message
            &&(int)$saved[0]['conversation_id']===$scope[2]&&!str_contains($saved[0]['message'],'PRIVATE BRIEF')
            &&str_contains($saved[0]['message'],gmdate('M j, H:i',$trial['due'])),
            'The question belongs to the correct owner, OB1 review, chat and current deadline');
    }
    // Check the unattended result before restoring presence. No poll was needed.
    if(!$trial['open']){
        scope_check(!(int)$db->query("SELECT COUNT(*) FROM agent_activity_state WHERE user_id=1")->fetchColumn(),
            'No browser heartbeat at closure');
        $db->prepare("INSERT INTO agent_activity_state VALUES(1,'chat','chat:170','paused',NOW(),NULL,?)")
            ->execute([json_encode(['visible'=>true,'conversation_id'=>170,'chat_focused'=>true,'chat_busy'=>false])]);
    }
    $again=['failed'=>0];
    vp3_specialist_minute_v8($db,3,$again);
    $items=vp3_owner_snapshot_v6($db,$owner,$binding)['items'];
    $posted=array_values(array_filter($items,static fn($i)=>$i['message']>0));
    scope_check(!$again['failed']&&!$again['specialist_events']['posted']&&$saved===$read()
        &&count($posted)===$expected&&(!$expected||$posted[0]['message']===$message),
        'The owner view reconciles with the same message after return and worker replay');
    $snapshot=sys_get_temp_dir().'/snapshot.sqlite';
    if(file_exists($snapshot)||is_link($snapshot))throw new RuntimeException('Occupied rehearsal path');
    $db->exec('VACUUM INTO '.$db->quote($snapshot));
    echo 'PROOF8 '.json_encode($trial+['run'=>$run,'pending'=>$before,'revision'=>$scope[3],
        'receipts'=>count($before),'message'=>$message],JSON_THROW_ON_ERROR)."\n";
}
