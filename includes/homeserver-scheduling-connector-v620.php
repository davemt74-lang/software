<?php
declare(strict_types=1);

require_once __DIR__.'/homeserver-connector-grants-r7.php';

const VP3_HOMESERVER_SCHEDULING_CONNECTOR_V620='homeserver-scheduling-connector-v620-20260911';

function homeserver_scheduling_v620_schema_ready(): bool
{
    $pdo = db();
    return $pdo && homeserver_readiness_r7($pdo,'scheduling')['ready'];
}

function homeserver_scheduling_v620_ensure_schema(PDO $pdo): void
{
    homeserver_grant_r7_ensure_schema($pdo);
    $pdo->exec("CREATE TABLE IF NOT EXISTS homeserver_scheduling_tokens (
        user_id INT UNSIGNED NOT NULL PRIMARY KEY,
        token_hash CHAR(64) NOT NULL UNIQUE,
        token_enc TEXT NOT NULL,
        token_prefix VARCHAR(16) NOT NULL DEFAULT '',
        status ENUM('active','revoked') NOT NULL DEFAULT 'active',
        provisioned_at DATETIME NULL,
        last_used_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_hs_sched_token_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS homeserver_scheduling_idempotency (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        operation VARCHAR(64) NOT NULL,
        idempotency_key VARCHAR(160) NOT NULL,
        response_json LONGTEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_hs_sched_idempotency (user_id,operation,idempotency_key),
        KEY idx_hs_sched_idem_created (created_at),
        CONSTRAINT fk_hs_sched_idem_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function homeserver_scheduling_v620_revoke(int $userId): void
{
    homeserver_grant_r7_revoke($userId,'scheduling');
}

function homeserver_scheduling_v620_authenticate(string $rawToken): ?int
{
    return homeserver_grant_r7_authenticate('scheduling',$rawToken);
}

function homeserver_scheduling_v620_connector_status(int $userId): array
{
    return homeserver_grant_r7_status($userId,'scheduling') + ['version'=>'v6.20'];
}

function homeserver_scheduling_v620_provision(int $userId,bool $rotate=false): array
{
    return homeserver_grant_r7_setup($userId,'scheduling',$rotate,url('/api/homeserver-scheduling-v620.php'),
        'vp3.connector.configure',[
            'version'=>'v6.20',
            'capabilities'=>['overview','availability','booking.create','booking.reschedule','booking.cancel','team.availability','team.booking.create','team.booking.cancel'],
        ],static fn(array $result): bool => ($result['cloud_version'] ?? '') === 'v6.20'
    ) + ['version'=>'v6.20'];
}

function homeserver_scheduling_v620_safe_booking(array $row,string $kind='personal'): array
{
    return [
        'kind'=>$kind,
        'booking_id'=>(int)($row['id']??0),
        'status'=>(string)($row['status']??''),
        'title'=>(string)($row['event_title']??$row['pool_name']??''),
        'guest_name'=>(string)($row['guest_name']??''),
        'guest_email'=>(string)($row['guest_email']??''),
        'start_at_utc'=>(string)($row['start_at_utc']??''),
        'end_at_utc'=>(string)($row['end_at_utc']??''),
        'timezone'=>(string)($row['organizer_timezone']??$row['pool_timezone']??$row['timezone']??'UTC'),
        'target_id'=>(int)($row['event_type_id']??$row['pool_id']??0),
        'assigned_name'=>(string)($row['assigned_name']??''),
    ];
}

function homeserver_scheduling_v620_safe_slot(array $slot,string $timezone='UTC'): array
{
    return [
        'start_at_utc'=>(string)($slot['start_at_utc']??''),
        'end_at_utc'=>(string)($slot['end_at_utc']??''),
        'start_local'=>(string)($slot['start_local']??''),
        'timezone'=>(string)($slot['timezone']??$timezone),
    ];
}

function homeserver_scheduling_v620_event(PDO $pdo,int $userId,int $eventTypeId): array
{
    $stmt=$pdo->prepare('SELECT e.*,s.owner_user_id,s.timezone AS schedule_timezone FROM agent_scheduling_event_types e JOIN agent_scheduling_schedules s ON s.id=e.schedule_id WHERE e.id=? AND s.owner_user_id=? AND e.is_active=1 AND s.is_active=1 LIMIT 1');
    $stmt->execute([$eventTypeId,$userId]);
    $row=$stmt->fetch();
    if(!$row)throw new RuntimeException('Appointment type is not available.');
    return $row;
}

function homeserver_scheduling_v620_personal_overview(PDO $pdo,int $userId): array
{
    $stmt=$pdo->prepare('SELECT id,name,timezone,is_default FROM agent_scheduling_schedules WHERE owner_user_id=? AND is_active=1 ORDER BY is_default DESC,id');
    $stmt->execute([$userId]);
    $schedules=$stmt->fetchAll()?:[];
    $events=[];
    foreach($schedules as $s){
        $q=$pdo->prepare('SELECT id,title,duration_minutes,location_type,location_value FROM agent_scheduling_event_types WHERE schedule_id=? AND is_active=1 ORDER BY sort_order,title,id');
        $q->execute([(int)$s['id']]);
        foreach($q->fetchAll()?:[] as $e){$e['schedule_id']=(int)$s['id'];$events[]=$e;}
    }
    $q=$pdo->prepare("SELECT * FROM agent_scheduling_bookings WHERE owner_user_id=? AND status IN ('pending','confirmed') AND end_at_utc>=UTC_TIMESTAMP() ORDER BY start_at_utc,id LIMIT 50");
    $q->execute([$userId]);
    $bookings=array_map(fn($r)=>homeserver_scheduling_v620_safe_booking($r,'personal'),$q->fetchAll()?:[]);
    return ['schedules'=>$schedules,'event_types'=>$events,'upcoming'=>$bookings];
}

function homeserver_scheduling_v620_dispatch(int $userId,string $operation,array $args): array
{
    $pdo=db();
    if(!$pdo)throw new RuntimeException('Scheduling database is unavailable.');
    $operation=trim($operation);
    if($operation==='capabilities'){
        return ['version'=>'v6.20','operations'=>['overview','availability','booking.create','booking.reschedule','booking.cancel','team.availability','team.booking.create','team.booking.cancel'],'personal'=>true,'team'=>true,'provider_secrets_exposed'=>false];
    }
    if($operation==='overview'){
        $personal=homeserver_scheduling_v620_personal_overview($pdo,$userId);
        $pools=function_exists('agent_team_scheduling_pool_list_v600')?agent_team_scheduling_pool_list_v600($pdo,$userId,true):[];
        $team=[];
        foreach($pools as $p)$team[]=['pool_id'=>(int)$p['id'],'name'=>(string)$p['name'],'mode'=>(string)$p['mode'],'timezone'=>(string)$p['timezone']];
        $teamUpcoming=[];
        if(function_exists('agent_team_scheduling_upcoming_v600')){
            foreach(agent_team_scheduling_upcoming_v600($pdo,$userId,0,50) as $r)$teamUpcoming[]=homeserver_scheduling_v620_safe_booking($r,'team');
        }
        return ['personal'=>$personal,'teams'=>$team,'team_upcoming'=>$teamUpcoming];
    }
    if($operation==='availability'){
        $eventId=max(1,(int)($args['event_type_id']??$args['target_id']??0));
        $date=(string)($args['date']??'');
        $event=homeserver_scheduling_v620_event($pdo,$userId,$eventId);
        if(!preg_match('/^20\d{2}-\d{2}-\d{2}$/',$date))throw new InvalidArgumentException('date must be YYYY-MM-DD.');
        $slots=agent_scheduling_slots_for_date_v430($pdo,$eventId,$date,false);
        return ['kind'=>'personal','event_type_id'=>$eventId,'date'=>$date,'slots'=>array_slice(array_map(fn($s)=>homeserver_scheduling_v620_safe_slot($s,(string)$event['schedule_timezone']),$slots),0,100)];
    }
    if($operation==='booking.create'){
        $eventId=(int)($args['event_type_id']??$args['target_id']??0);
        $event=homeserver_scheduling_v620_event($pdo,$userId,$eventId);
        $booking=agent_scheduling_create_booking_v430($pdo,[
            'event_type_id'=>$eventId,
            'start_at_utc'=>(string)($args['start_at_utc']??''),
            'guest_timezone'=>(string)($args['guest_timezone']??$event['schedule_timezone']),
            'guest_name'=>(string)($args['guest_name']??''),
            'guest_email'=>(string)($args['guest_email']??''),
            'guest_phone'=>'','guest_notes'=>'','created_by_user_id'=>$userId,'created_by_agent_id'=>0,'source'=>'homeserver',
        ]);
        agent_scheduling_wake_planning_v430($pdo,$booking);
        return ['booking'=>homeserver_scheduling_v620_safe_booking($booking,'personal')];
    }
    if($operation==='booking.reschedule'){
        $id=(int)($args['booking_id']??0);
        $q=$pdo->prepare('SELECT * FROM agent_scheduling_bookings WHERE id=? AND owner_user_id=? LIMIT 1');
        $q->execute([$id,$userId]);
        $old=$q->fetch();
        if(!$old)throw new RuntimeException('Booking was not found.');
        $new=agent_scheduling_tools_reschedule_owner_v460($pdo,['id'=>$userId],$old,(string)($args['start_at_utc']??''),0);
        return ['booking'=>homeserver_scheduling_v620_safe_booking($new,'personal'),'rescheduled_from_id'=>$id];
    }
    if($operation==='booking.cancel'){
        $id=(int)($args['booking_id']??0);
        $q=$pdo->prepare('SELECT * FROM agent_scheduling_bookings WHERE id=? AND owner_user_id=? LIMIT 1');
        $q->execute([$id,$userId]);
        $row=$q->fetch();
        if(!$row||!in_array((string)($row['status']??''),['pending','confirmed'],true))throw new RuntimeException('Booking was not found or is no longer active.');
        if(!agent_scheduling_cancel_booking_v430($pdo,$id,$userId))throw new RuntimeException('Booking could not be cancelled.');
        $row['status']='cancelled';
        return ['booking'=>homeserver_scheduling_v620_safe_booking($row,'personal')];
    }
    if(str_starts_with($operation,'team.')){
        if(!function_exists('agent_team_scheduling_pool_v600'))throw new RuntimeException('Team Scheduling is unavailable.');
        $poolId=(int)($args['pool_id']??$args['target_id']??0);
        $pool=agent_team_scheduling_pool_v600($pdo,$userId,$poolId);
        if(!$pool||empty($pool['is_active']))throw new RuntimeException('Scheduling team was not found.');
        if($operation==='team.availability'){
            $date=(string)($args['date']??'');
            if(!preg_match('/^20\d{2}-\d{2}-\d{2}$/',$date))throw new InvalidArgumentException('date must be YYYY-MM-DD.');
            $slots=agent_team_scheduling_slots_v600($pdo,$pool,$date,(string)($args['routing_answer']??''));
            return ['kind'=>'team','pool_id'=>$poolId,'date'=>$date,'slots'=>array_slice(array_map(fn($s)=>homeserver_scheduling_v620_safe_slot($s,(string)$pool['timezone']),$slots),0,100)];
        }
        if($operation==='team.booking.create'){
            $booking=agent_team_scheduling_create_booking_v600($pdo,$pool,[
                'start_at_utc'=>(string)($args['start_at_utc']??''),
                'guest_timezone'=>(string)($args['guest_timezone']??$pool['timezone']),
                'guest_name'=>(string)($args['guest_name']??''),
                'guest_email'=>(string)($args['guest_email']??''),
                'routing_answer'=>(string)($args['routing_answer']??''),
                'source'=>'homeserver',
            ]);
            return ['booking'=>homeserver_scheduling_v620_safe_booking($booking,'team')];
        }
        if($operation==='team.booking.cancel'){
            $id=(int)($args['booking_id']??0);
            $booking=agent_team_scheduling_booking_v600($pdo,$userId,$id);
            if(!$booking||(int)($booking['pool_id']??0)!==$poolId)throw new RuntimeException('Team booking was not found.');
            if(!agent_team_scheduling_cancel_booking_v600($pdo,$booking))throw new RuntimeException('Team booking could not be cancelled.');
            $booking['status']='cancelled';
            return ['booking'=>homeserver_scheduling_v620_safe_booking($booking,'team')];
        }
    }
    throw new InvalidArgumentException('Unsupported scheduling operation.');
}

function homeserver_scheduling_v620_execute(int $userId,string $operation,array $args,string $idempotencyKey,string $rawToken): array
{
    $operation = trim($operation);
    $writes=['booking.create','booking.reschedule','booking.cancel','team.booking.create','team.booking.cancel'];
    if(!in_array($operation,$writes,true)){
        if(homeserver_scheduling_v620_authenticate($rawToken)!==$userId)throw new RuntimeException('Scheduling access changed.');
        return homeserver_scheduling_v620_dispatch($userId,$operation,$args);
    }
    $key=trim($idempotencyKey);
    if($key===''||strlen($key)>160)throw new InvalidArgumentException('A valid idempotency_key is required for scheduling mutations.');
    $pdo=db();
    if(!$pdo||$pdo->inTransaction())throw new RuntimeException('Scheduling actions are unavailable.');
    $lockName='vp3_hs_sched_'.substr(hash('sha256',$userId.'|'.$operation.'|'.$key),0,48);
    $lock=$pdo->prepare('SELECT GET_LOCK(?,5)');
    $lock->execute([$lockName]);
    if((int)$lock->fetchColumn()!==1)throw new RuntimeException('Scheduling action is already in progress.');
    try{
        // A disconnect or rotation can finish while the request waits on the lock.
        if(homeserver_scheduling_v620_authenticate($rawToken)!==$userId)throw new RuntimeException('Scheduling access changed.');
        ksort($args,SORT_STRING);
        $digest=hash('sha256',json_encode($args,JSON_THROW_ON_ERROR));
        $identity=[$userId,$operation,$key];
        $q=$pdo->prepare('SELECT response_json FROM homeserver_scheduling_idempotency WHERE user_id=? AND operation=? AND idempotency_key=? LIMIT 1');
        $q->execute($identity);
        $existing=$q->fetch(PDO::FETCH_ASSOC);
        if($existing){
            $receipt=json_decode((string)$existing['response_json'],true);
            if(!is_array($receipt)||!isset($receipt['request_digest'])||!is_array($receipt['booking']??null)){
                throw new RuntimeException('Check the original scheduling action before retrying.');
            }
            if($digest!==$receipt['request_digest'])throw new InvalidArgumentException('The action key was used for a different scheduling request.');
            unset($receipt['request_digest']);
            return $receipt;
        }
        // Reserve before the canonical booking (which can independently commit
        // and call providers). A lost receipt must never cause a second dispatch.
        // Older workers retry NULL responses. A structured pending marker
        // prevents redispatch during a rollback or a mixed-version upgrade.
        $pending='{"pending":true,"error":"Check the original scheduling action before retrying."}';
        $pdo->prepare('INSERT INTO homeserver_scheduling_idempotency(user_id,operation,idempotency_key,response_json) VALUES(?,?,?,?)')
            ->execute([...$identity,$pending]);
        $result=homeserver_scheduling_v620_dispatch($userId,$operation,$args);
        $json=json_encode($result+['request_digest'=>$digest],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        $stmt=$pdo->prepare('UPDATE homeserver_scheduling_idempotency SET response_json=? WHERE user_id=? AND operation=? AND idempotency_key=? AND response_json=?');
        $stmt->execute([$json,...$identity,$pending]);
        if($stmt->rowCount()!==1)throw new RuntimeException('Check the original scheduling action before retrying.');
        return $result;
    }finally{
        try{$r=$pdo->prepare('SELECT RELEASE_LOCK(?)');$r->execute([$lockName]);}catch(Throwable $ignored){}
    }
}
