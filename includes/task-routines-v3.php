<?php
declare(strict_types=1);

/** Templates are reviewed snapshots; instances remain ordinary canonical lists/tasks. */
function vp3_task_routines_schema_v3(PDO $pdo): void
{
    $tail=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_task_templates_v3(id CHAR(32) PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,agent_scope_id BIGINT NOT NULL,name VARCHAR(120) NOT NULL,snapshot_json MEDIUMTEXT NOT NULL,enabled INT NOT NULL DEFAULT 1,revision INT NOT NULL DEFAULT 1,created_epoch BIGINT NOT NULL,FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_task_routines_v3(id CHAR(32) PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,agent_scope_id BIGINT NOT NULL,template_id CHAR(32) NOT NULL,snapshot_json MEDIUMTEXT NOT NULL,start_local VARCHAR(19) NOT NULL,timezone VARCHAR(80) NOT NULL,cadence VARCHAR(12) NOT NULL,interval_days INT NOT NULL DEFAULT 1,next_epoch BIGINT NOT NULL,enabled INT NOT NULL DEFAULT 1,revision INT NOT NULL DEFAULT 1,last_state VARCHAR(24) NOT NULL DEFAULT '',created_epoch BIGINT NOT NULL,FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE,FOREIGN KEY(template_id) REFERENCES agent_task_templates_v3(id) ON DELETE CASCADE)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_task_cycles_v3(id CHAR(32) PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,agent_scope_id BIGINT NOT NULL,template_id CHAR(32) NOT NULL,routine_id CHAR(32) NULL,scheduled_epoch BIGINT NOT NULL,list_id BIGINT NOT NULL,created_epoch BIGINT NOT NULL,UNIQUE(routine_id,scheduled_epoch),FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE,FOREIGN KEY(template_id) REFERENCES agent_task_templates_v3(id) ON DELETE CASCADE,FOREIGN KEY(routine_id) REFERENCES agent_task_routines_v3(id) ON DELETE CASCADE)$tail");
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$pdo->exec('CREATE INDEX IF NOT EXISTS agent_task_routines_due_v3 ON agent_task_routines_v3(enabled,next_epoch,owner_user_id)');
    else { $q=$pdo->query("SHOW INDEX FROM agent_task_routines_v3 WHERE Key_name='agent_task_routines_due_v3'");if(!$q->fetch())$pdo->exec('CREATE INDEX agent_task_routines_due_v3 ON agent_task_routines_v3(enabled,next_epoch,owner_user_id)'); }
}
function vp3_task_routines_ready_v3(): bool
{
    foreach(['agent_task_templates_v3','agent_task_routines_v3','agent_task_cycles_v3'] as $t)if(!table_exists($t))return false;
    return true;
}
function vp3_task_ref_v3(mixed $v): string
{ if(!is_string($v)||preg_match('/\A[a-f0-9]{32}\z/D',$v)!==1)throw new InvalidArgumentException('Choose a saved template, routine or share.');return $v; }
function vp3_task_row_v3(PDO $pdo,string $sql,array $args): ?array
{ $q=$pdo->prepare($sql);$q->execute($args);return $q->fetch(PDO::FETCH_ASSOC)?:null; }
function vp3_task_principal_v3(int $owner,int $agent): array
{ return $agent?['kind'=>'user_agent','owner_user_id'=>$owner,'agent_id'=>$agent]:['kind'=>'system','agent_id'=>0]; }
/** Internal worker/holder authorization does not manufacture an owner web session. */
function vp3_task_owner_current_v3(PDO $pdo,int $owner,int $agent): array
{
    $u=vp3_task_row_v3($pdo,'SELECT * FROM users WHERE id=?',[$owner]);
    if(!$u||!(int)$u['is_active']||!has_permission('account.access',$u)||!has_permission('chat.access',$u)||!personal_capability_has_v242('agent_brain.access',$u))throw new RuntimeException('Task access unavailable.',403);
    if($agent&&!vp3_task_row_v3($pdo,'SELECT id FROM user_agents WHERE id=? AND owner_user_id=? AND is_active=1',[$agent,$owner]))throw new RuntimeException('Agent unavailable.',403);
    return $u;
}
function vp3_task_template_v3(PDO $pdo,array $u,array $p,string $id,bool $active=true): array
{
    $r=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_templates_v3 WHERE id=? AND owner_user_id=? AND agent_scope_id=?',[$id,(int)$u['id'],vp3_task_list_agent_v1($p)]);
    if(!$r||($active&&!(int)$r['enabled']))throw new RuntimeException('Template unavailable in this Agent.',404);
    vp3_task_snapshot_access_v3($pdo,$u,$p,json_decode($r['snapshot_json'],true,64,JSON_THROW_ON_ERROR));return $r;
}
function vp3_task_snapshot_access_v3(PDO $pdo,array $u,array $p,array $s): void
{
    vp3_task_controls_record_v1($pdo,$u,$p,'list',(int)$s['source_list_id']);
    foreach($s['items'] as $item)vp3_task_list_existing_task_v1($pdo,$u,$p,(int)$item['source_id']);
}
function vp3_task_snapshot_schedule_v3(?array $r,DateTimeImmutable $now): ?array
{
    if(!$r||!in_array($r['status'],['active','paused'],true))return null;
    $zone=reminder_zone_v1($r['timezone']);$local=$now->setTimezone(new DateTimeZone($zone));
    $when=new DateTimeImmutable($r['next_at']??$r['start_local'],new DateTimeZone($zone));
    $days=max(0,(int)$local->setTime(0,0)->diff($when->setTimezone(new DateTimeZone($zone))->setTime(0,0))->format('%r%a'));
    return ['enabled'=>$r['status']==='active','days'=>$days,'time'=>substr($r['start_local'],11,8),'timezone'=>$zone,'recurrence'=>$r['recurrence'],'delivery'=>$r['delivery']]
        +(($monthDays=vp3_calendar_month_days_v1($r))?['month_days'=>$monthDays]:[]);
}
function vp3_task_snapshot_v3(PDO $pdo,array $u,array $p,int $listId,string $timezone,DateTimeImmutable $now): array
{
    $zone=reminder_zone_v1($timezone);$list=vp3_task_controls_record_v1($pdo,$u,$p,'list',$listId);
    if($list['archived_at']!==null)throw new RuntimeException('Restore this list before saving a template.',409);
    $q=$pdo->prepare("SELECT i.task_id FROM agent_task_list_items_v1 i JOIN agent_memory_items t ON t.id=i.task_id WHERE i.list_id=? AND t.is_active=1 AND t.memory_type IN ('task','commitment') ORDER BY i.created_at,i.task_id LIMIT 201");$q->execute([$listId]);$ids=$q->fetchAll(PDO::FETCH_COLUMN);
    if(count($ids)>200)throw new RuntimeException('Choose a list with at most 50 active items for a template.',422);
    $items=[];$versions=[$list['revision']];$day=$now->setTimezone(new DateTimeZone($zone))->setTime(0,0);
    foreach($ids as $id){
        $r=vp3_task_controls_record_v1($pdo,$u,$p,'task',(int)$id);$versions[]=$r['revision'];if($r['archived_at']!==null)continue;
        $due=vp3_task_daily_day_v2($r['due_at'],$zone);$offset=$due===null?null:max(0,(int)$day->diff(new DateTimeImmutable($due,new DateTimeZone($zone)))->format('%r%a'));
        $items[]=['source_id'=>$r['id'],'title'=>vp3_task_list_text_v1($r['title'],180),'notes'=>reminder_text_v1($r['notes'],4000),'priority_rating'=>$r['priority_rating'],'due_days'=>$offset,'reminder'=>vp3_task_snapshot_schedule_v3($r['reminder'],$now)];
    }
    if(count($items)>50)throw new RuntimeException('Choose a list with at most 50 active items for a template.',422);
    $snapshot=['source_list_id'=>$listId,'name'=>$list['title'],'timezone'=>$zone,'priority_rating'=>$list['priority_rating'],'reminder'=>vp3_task_snapshot_schedule_v3($list['reminder'],$now),'items'=>$items];
    return ['snapshot'=>$snapshot,'source_revision'=>hash('sha256',json_encode([$versions,$snapshot],JSON_THROW_ON_ERROR))];
}
/** Repeating dates are anchored to the original local day/time, including month-end. */
function vp3_task_routine_next_v3(array $r,DateTimeImmutable $after,bool $inclusive=false): DateTimeImmutable
{
    $tz=new DateTimeZone(reminder_zone_v1($r['timezone']));$start=new DateTimeImmutable($r['start_local'],$tz);$local=$after->setTimezone($tz);
    $monthly=$r['cadence']==='monthly';$step=match($r['cadence']){'daily'=>1,'weekly'=>7,'interval'=>(int)$r['interval_days'],'monthly'=>1,default=>throw new InvalidArgumentException('Choose a routine repeat interval.')};
    $startDate=new DateTimeImmutable($start->format('Y-m-d'),new DateTimeZone('UTC'));
    $date=new DateTimeImmutable($local->format('Y-m-d'),new DateTimeZone('UTC'));
    $index=$monthly?max(0,((int)$local->format('Y')-(int)$start->format('Y'))*12+(int)$local->format('n')-(int)$start->format('n')):max(0,intdiv(max(0,(int)$startDate->diff($date)->format('%r%a')),$step));
    for($n=0;$n<4;$n++,$index++){
        if($monthly){$month=$startDate->modify('first day of this month')->modify('+'.$index.' months');$day=min((int)$start->format('j'),(int)$month->format('t'));$calendar=$month->format('Y-m-').str_pad((string)$day,2,'0',STR_PAD_LEFT);}
        else $calendar=$startDate->modify('+'.($index*$step).' days')->format('Y-m-d');
        // PHP moves a missing DST wall time forward by the gap; the next date reuses the original clock.
        $candidate=new DateTimeImmutable($calendar.'T'.$start->format('H:i:s'),$tz);
        if($inclusive?$candidate>=$after:$candidate>$after)return $candidate->setTimezone(new DateTimeZone('UTC'));
    }
    throw new RuntimeException('The next routine time could not be verified.',409);
}
function vp3_task_cycle_schedule_v3(array $s,DateTimeImmutable $now,bool $routine): array
{
    $tz=new DateTimeZone($s['timezone']);$date=$now->setTimezone($tz)->modify('+'.$s['days'].' days')->format('Y-m-d');
    $local=new DateTimeImmutable($date.'T'.$s['time'],$tz);
    if($local<=$now)$local=(new DateTimeImmutable($now->setTimezone($tz)->format('Y-m-d').'T'.$s['time'],$tz))->modify('+1 day');
    if(!$routine&&!empty($s['month_days'])&&!in_array((int)$local->format('j'),$s['month_days'],true))
        $local=vp3_calendar_next_month_date_v1($s['month_days'],$local,$local);
    if(!$routine&&$s['recurrence']==='weekdays'&&(int)$local->format('N')>5)$local=$local->modify('+'.(8-(int)$local->format('N')).' days');
    return vp3_task_controls_schedule_v1(['start_local'=>$local->format('Y-m-d\TH:i:s'),'timezone'=>$s['timezone'],'recurrence'=>$routine?'none':$s['recurrence'],'delivery'=>$s['delivery']],'Task reminder',$now);
}
/** Caller owns the account lock and transaction. A cycle commits all canonical rows or none. */
function vp3_task_instantiate_v3(PDO $pdo,array $u,array $p,array $t,array $s,string $name,string $cycle,?string $routine,int $scheduled,int $cid,DateTimeImmutable $now): array
{
    vp3_task_snapshot_access_v3($pdo,$u,$p,$s);$owner=(int)$u['id'];$agent=vp3_task_list_agent_v1($p);
    $list=vp3_task_list_create_v1($pdo,$u,$p,$name);$lid=(int)$list['id'];vp3_task_controls_set_state_v1($pdo,$owner,$agent,'list',$lid,['priority_rating'=>$s['priority_rating'],'archived_at'=>null]);
    foreach($s['items'] as $index=>$item){
        $id=vp3_task_list_save_task_v1($pdo,$u,$p,$item['title'],$list,'cycle:'.$cycle.':'.$index,$cid);
        $row=vp3_task_row_v3($pdo,'SELECT metadata_json FROM agent_memory_items WHERE id=? AND user_id=?',[$id,$owner]);$meta=json_decode($row['metadata_json'],true,32,JSON_THROW_ON_ERROR);
        $meta['due_at']=$item['due_days']===null?'':$now->setTimezone(new DateTimeZone($s['timezone']))->modify('+'.$item['due_days'].' days')->format('Y-m-d');$meta['task_cycle_ref']=$cycle;
        $pdo->prepare('UPDATE agent_memory_items SET memory_text=?,metadata_json=? WHERE id=? AND user_id=?')->execute([$item['notes'],json_encode($meta,JSON_THROW_ON_ERROR),$id,$owner]);
        vp3_task_controls_set_state_v1($pdo,$owner,$agent,'task',$id,['priority_rating'=>$item['priority_rating'],'archived_at'=>null]);
        if(!empty($item['reminder']['enabled'])){
            $r=vp3_task_controls_record_v1($pdo,$u,$p,'task',$id);$schedule=vp3_task_cycle_schedule_v3($item['reminder'],$now,$routine!==null);$schedule['title']=$r['title'];
            vp3_task_controls_link_schedule_v1($pdo,$u,$p,$r,$schedule,$cid,'cycle:'.$cycle.':task:'.$index,$now);
        }
    }
    if(!empty($s['reminder']['enabled'])){
        $r=vp3_task_controls_record_v1($pdo,$u,$p,'list',$lid);$schedule=vp3_task_cycle_schedule_v3($s['reminder'],$now,$routine!==null);$schedule['title']=$name;
        vp3_task_controls_link_schedule_v1($pdo,$u,$p,$r,$schedule,$cid,'cycle:'.$cycle.':list',$now);
    }
    $pdo->prepare('INSERT INTO agent_task_cycles_v3(id,owner_user_id,agent_scope_id,template_id,routine_id,scheduled_epoch,list_id,created_epoch) VALUES(?,?,?,?,?,?,?,?)')->execute([$cycle,$owner,$agent,$t['id'],$routine,$scheduled,$lid,$now->getTimestamp()]);
    return vp3_task_controls_record_v1($pdo,$u,$p,'list',$lid);
}
function vp3_task_template_public_v3(array $r): array
{
    $s=json_decode($r['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
    return ['id'=>$r['id'],'name'=>$r['name'],'enabled'=>(bool)$r['enabled'],'revision'=>(int)$r['revision'],'item_count'=>count($s['items']),'timezone'=>$s['timezone'],'priority_rating'=>$s['priority_rating']];
}
function vp3_task_routine_v3(PDO $pdo,array $u,array $p,string $id): array
{
    $r=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_routines_v3 WHERE id=? AND owner_user_id=? AND agent_scope_id=?',[$id,(int)$u['id'],vp3_task_list_agent_v1($p)]);
    if(!$r)throw new RuntimeException('Routine unavailable in this Agent.',404);
    vp3_task_snapshot_access_v3($pdo,$u,$p,json_decode($r['snapshot_json'],true,64,JSON_THROW_ON_ERROR));return $r;
}
function vp3_task_routine_public_v3(PDO $pdo,array $r): array
{
    $q=$pdo->prepare('SELECT COUNT(*) FROM agent_task_cycles_v3 WHERE routine_id=? AND owner_user_id=?');$q->execute([$r['id'],(int)$r['owner_user_id']]);
    $s=json_decode($r['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
    return ['id'=>$r['id'],'name'=>$s['name'],'template_id'=>$r['template_id'],'revision'=>(int)$r['revision'],'enabled'=>(bool)$r['enabled'],'cadence'=>$r['cadence'],'interval_days'=>(int)$r['interval_days'],'start_local'=>$r['start_local'],'timezone'=>$r['timezone'],'next_epoch'=>(int)$r['next_epoch'],'last_state'=>$r['last_state'],'cycle_count'=>(int)$q->fetchColumn()];
}
function vp3_task_routines_execute_v3(PDO $pdo,array $u,array $p,int $cid,array $input,DateTimeImmutable $now): array
{
    if(!vp3_task_routines_ready_v3())throw new RuntimeException('Run upgrade.php to enable templates and routines.',503);
    $action=$input['action'];$owner=(int)$u['id'];$agent=vp3_task_list_agent_v1($p);
    if($action==='template_preview')return ['ok'=>true,...vp3_task_snapshot_v3($pdo,$u,$p,vp3_task_controls_id_v1($input['source_list_id']??null),$input['timezone']??'UTC',$now)];
    if(in_array($action,['template_catalog','routine_catalog'],true)){
        $cursor=$input['cursor']??'';if($cursor!=='')vp3_task_ref_v3($cursor);$table=$action==='template_catalog'?'agent_task_templates_v3':'agent_task_routines_v3';
        $q=$pdo->prepare("SELECT * FROM $table WHERE owner_user_id=? AND agent_scope_id=?".($cursor!==''?' AND id<?':'').' ORDER BY id DESC LIMIT 21');$q->execute([$owner,$agent,...($cursor!==''?[$cursor]:[])]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$out=[];
        foreach(array_slice($rows,0,20) as $r)try{vp3_task_snapshot_access_v3($pdo,$u,$p,json_decode($r['snapshot_json'],true,64,JSON_THROW_ON_ERROR));$out[]=$action==='template_catalog'?vp3_task_template_public_v3($r):vp3_task_routine_public_v3($pdo,$r);}catch(RuntimeException $e){if(!in_array($e->getCode(),[403,404],true))throw $e;}
        return ['ok'=>true,'items'=>$out,'next_cursor'=>count($rows)>20?$rows[19]['id']:null];
    }
    if($action==='routine_history'){
        $r=vp3_task_routine_v3($pdo,$u,$p,vp3_task_ref_v3($input['routine_id']??null));$before=$input['cursor']??'';$args=[$owner,$r['id']];$where='';
        if($before!==''){$last=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_cycles_v3 WHERE id=? AND owner_user_id=? AND routine_id=?',[vp3_task_ref_v3($before),$owner,$r['id']]);if(!$last)throw new RuntimeException('Refresh routine history.',409);$where=' AND (created_epoch<? OR (created_epoch=? AND id<?))';array_push($args,(int)$last['created_epoch'],(int)$last['created_epoch'],$before);}
        $q=$pdo->prepare('SELECT * FROM agent_task_cycles_v3 WHERE owner_user_id=? AND routine_id=?'.$where.' ORDER BY created_epoch DESC,id DESC LIMIT 21');$q->execute($args);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$out=[];
        foreach(array_slice($rows,0,20) as $c){try{$list=vp3_task_controls_record_v1($pdo,$u,$p,'list',(int)$c['list_id']);$out[]=['id'=>$c['id'],'scheduled_epoch'=>(int)$c['scheduled_epoch'],'created_epoch'=>(int)$c['created_epoch'],'record'=>$list];}catch(RuntimeException $e){if(!in_array($e->getCode(),[403,404],true))throw $e;}}
        return ['ok'=>true,'routine'=>vp3_task_routine_public_v3($pdo,$r),'cycles'=>$out,'next_cursor'=>count($rows)>20?$rows[19]['id']:null];
    }
    $key=$input['request_id']??'';if(!is_string($key)||!preg_match('/\A[A-Za-z0-9:_-]{8,80}\z/D',$key))throw new InvalidArgumentException('A unique save request is required.');
    $hash=hash('sha256',json_encode([$cid,$input],JSON_THROW_ON_ERROR));$pdo->beginTransaction();
    try{
        if(!reminder_owner_lock_v1($pdo,$owner))throw new RuntimeException('Account unavailable.',403);vp3_task_controls_scope_v1($pdo,$u,$p,$cid);
        $prior=vp3_task_row_v3($pdo,'SELECT payload_hash,result_json FROM agent_task_control_requests_v1 WHERE owner_user_id=? AND agent_scope_id=? AND request_key=?',[$owner,$agent,$key]);
        if($prior){if(!hash_equals($prior['payload_hash'],$hash))throw new RuntimeException('This save request changed.',409);$out=json_decode($prior['result_json'],true,64,JSON_THROW_ON_ERROR);if(!empty($out['template']))vp3_task_template_v3($pdo,$u,$p,$out['template']['id'],false);if(!empty($out['routine']))vp3_task_routine_v3($pdo,$u,$p,$out['routine']['id']);if(!empty($out['record']))vp3_task_controls_record_v1($pdo,$u,$p,'list',$out['record']['id']);$pdo->commit();return $out;}
        if($action==='template_save'){
            $name=vp3_task_list_text_v1($input['name']??'',120);if($name==='')throw new InvalidArgumentException('Name this template.');
            $s=vp3_task_snapshot_v3($pdo,$u,$p,vp3_task_controls_id_v1($input['source_list_id']??null),$input['timezone']??'UTC',$now);
            if(!is_string($input['source_revision']??null)||!hash_equals($s['source_revision'],$input['source_revision']))throw new RuntimeException('The list changed. Review the template again.',409);
            $id=bin2hex(random_bytes(16));$s['snapshot']['name']=$name;$pdo->prepare('INSERT INTO agent_task_templates_v3(id,owner_user_id,agent_scope_id,name,snapshot_json,created_epoch) VALUES(?,?,?,?,?,?)')->execute([$id,$owner,$agent,$name,json_encode($s['snapshot'],JSON_THROW_ON_ERROR),$now->getTimestamp()]);
            $out=['ok'=>true,'message'=>'Saved reusable template.','template'=>vp3_task_template_public_v3(vp3_task_template_v3($pdo,$u,$p,$id))];
        }elseif(in_array($action,['template_state','template_instantiate','routine_save'],true)){
            $t=vp3_task_template_v3($pdo,$u,$p,vp3_task_ref_v3($input['template_id']??null),$action!=='template_state');
            if(!is_int($input['expected_revision']??null)||$input['expected_revision']!==(int)$t['revision'])throw new RuntimeException('The template changed. Refresh it.',409);
            $s=json_decode($t['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
            if($action==='template_state'){
                if(!is_bool($input['enabled']??null))throw new InvalidArgumentException('Choose template availability.');
                $pdo->prepare('UPDATE agent_task_templates_v3 SET enabled=?,revision=revision+1 WHERE id=? AND owner_user_id=?')->execute([(int)$input['enabled'],$t['id'],$owner]);
                $out=['ok'=>true,'message'=>$input['enabled']?'Template restored.':'Template archived. Existing routines keep their saved version.','template'=>vp3_task_template_public_v3(vp3_task_template_v3($pdo,$u,$p,$t['id'],false))];
            }elseif($action==='template_instantiate'){
                $name=vp3_task_list_text_v1($input['name']??'',120);if($name==='')throw new InvalidArgumentException('Name the new list.');
                $r=vp3_task_instantiate_v3($pdo,$u,$p,$t,$s,$name,bin2hex(random_bytes(16)),null,$now->getTimestamp(),$cid,$now);
                $out=['ok'=>true,'message'=>'Created a fresh list. Earlier completions are preserved.','record'=>$r,'template'=>vp3_task_template_public_v3($t)];
            }else{
                $cadence=$input['cadence']??'';$interval=$input['interval_days']??1;
                if(!in_array($cadence,['daily','weekly','monthly','interval'],true)||!is_int($interval)||$interval<1||$interval>365)throw new InvalidArgumentException('Choose daily, weekly, monthly, or every 1–365 days.');
                $schedule=vp3_task_controls_schedule_v1(['start_local'=>$input['start_local']??'','timezone'=>$input['timezone']??$s['timezone'],'recurrence'=>'none'],'Routine',$now);
                $id=bin2hex(random_bytes(16));$q=$pdo->prepare('SELECT COUNT(*) FROM agent_task_routines_v3 WHERE owner_user_id=? AND enabled=1');$q->execute([$owner]);if((int)$q->fetchColumn()>=50)throw new RuntimeException('Pause a routine before adding another. Up to 50 active routines are supported.',422);
                $pdo->prepare('INSERT INTO agent_task_routines_v3(id,owner_user_id,agent_scope_id,template_id,snapshot_json,start_local,timezone,cadence,interval_days,next_epoch,created_epoch) VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute([$id,$owner,$agent,$t['id'],$t['snapshot_json'],$schedule['start_local'],$schedule['timezone'],$cadence,$interval,(new DateTimeImmutable($schedule['next_at']))->getTimestamp(),$now->getTimestamp()]);
                $out=['ok'=>true,'message'=>'Routine scheduled. The existing reminder cron will create each fresh cycle.','routine'=>vp3_task_routine_public_v3($pdo,vp3_task_routine_v3($pdo,$u,$p,$id))];
            }
        }elseif($action==='routine_state'){
            $r=vp3_task_routine_v3($pdo,$u,$p,vp3_task_ref_v3($input['routine_id']??null));if(!is_bool($input['enabled']??null)||!is_int($input['expected_revision']??null)||$input['expected_revision']!==(int)$r['revision'])throw new RuntimeException('The routine changed. Refresh it.',409);
            if($input['enabled']&&!(int)$r['enabled']){$q=$pdo->prepare('SELECT COUNT(*) FROM agent_task_routines_v3 WHERE owner_user_id=? AND enabled=1');$q->execute([$owner]);if((int)$q->fetchColumn()>=50)throw new RuntimeException('Pause a routine before resuming another. Up to 50 active routines are supported.',422);}
            $next=$input['enabled']?vp3_task_routine_next_v3($r,$now)->getTimestamp():(int)$r['next_epoch'];
            $pdo->prepare("UPDATE agent_task_routines_v3 SET enabled=?,next_epoch=?,revision=revision+1,last_state='' WHERE id=? AND owner_user_id=?")->execute([(int)$input['enabled'],$next,$r['id'],$owner]);
            $out=['ok'=>true,'message'=>$input['enabled']?'Routine resumed at its next future cycle.':'Routine paused. Completed history is preserved.','routine'=>vp3_task_routine_public_v3($pdo,vp3_task_routine_v3($pdo,$u,$p,$r['id']))];
        }else throw new InvalidArgumentException('Unknown template or routine action.');
        $pdo->prepare('INSERT INTO agent_task_control_requests_v1(owner_user_id,agent_scope_id,request_key,payload_hash,result_json,created_at) VALUES(?,?,?,?,?,?)')->execute([$owner,$agent,$key,$hash,json_encode($out,JSON_THROW_ON_ERROR),reminder_utc_v1($now)]);$pdo->commit();return $out;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();if($e instanceof PDOException&&preg_match('/unique|duplicate/i',$e->getMessage()))throw new RuntimeException('That list name is in use. Choose another name.',409);throw $e;}
}
/** CLI-only caller; one latest due cycle per routine, bounded work, no catch-up bursts. */
function vp3_task_routine_tick_v3(PDO $pdo,?DateTimeImmutable $now=null,int $limit=20): int
{
    if(!vp3_task_routines_ready_v3())return 0;$now??=reminder_now_v1();$limit=max(1,min(50,$limit));$count=0;
    $q=$pdo->prepare('SELECT id,owner_user_id FROM agent_task_routines_v3 WHERE enabled=1 AND next_epoch<=? ORDER BY next_epoch,id LIMIT '.$limit);$q->execute([$now->getTimestamp()]);$hints=$q->fetchAll(PDO::FETCH_ASSOC);
    foreach($hints as $hint){
        $pdo->beginTransaction();try{
            $owner=(int)$hint['owner_user_id'];if(!reminder_owner_lock_v1($pdo,$owner))throw new RuntimeException('Account unavailable.',403);
            $r=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_routines_v3 WHERE id=? AND owner_user_id=?',[$hint['id'],$owner]);if(!$r||!(int)$r['enabled']||(int)$r['next_epoch']>$now->getTimestamp()){$pdo->commit();continue;}
            $u=vp3_task_owner_current_v3($pdo,$owner,(int)$r['agent_scope_id']);$p=vp3_task_principal_v3($owner,(int)$r['agent_scope_id']);$s=json_decode($r['snapshot_json'],true,64,JSON_THROW_ON_ERROR);vp3_task_snapshot_access_v3($pdo,$u,$p,$s);
            $t=['id'=>$r['template_id']];$date=$now->setTimezone(new DateTimeZone($r['timezone']))->format('Y-m-d');$base=mb_substr($s['name'],0,95).' · '.$date;$name=$base;
            for($suffix=2;vp3_task_list_find_v1($pdo,$u,$p,$name)!==null;$suffix++){if($suffix>100)throw new RuntimeException('Routine names are busy.',409);$name=$base.' ('.$suffix.')';}
            vp3_task_instantiate_v3($pdo,$u,$p,$t,$s,$name,bin2hex(random_bytes(16)),$r['id'],(int)$r['next_epoch'],0,$now);
            $next=vp3_task_routine_next_v3($r,$now)->getTimestamp();$pdo->prepare("UPDATE agent_task_routines_v3 SET next_epoch=?,revision=revision+1,last_state='created' WHERE id=? AND owner_user_id=?")->execute([$next,$r['id'],$owner]);$pdo->commit();$count++;
        }catch(Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            // A failed source cannot monopolize the due queue. Retry requires an explicit owner resume.
            $pdo->beginTransaction();try{if(reminder_owner_lock_v1($pdo,(int)$hint['owner_user_id']))$pdo->prepare("UPDATE agent_task_routines_v3 SET enabled=0,revision=revision+1,last_state='needs_review' WHERE id=? AND owner_user_id=? AND enabled=1 AND next_epoch<=?")->execute([$hint['id'],(int)$hint['owner_user_id'],$now->getTimestamp()]);$pdo->commit();}catch(Throwable $pauseError){if($pdo->inTransaction())$pdo->rollBack();throw $pauseError;}
        }
    }
    return $count;
}
