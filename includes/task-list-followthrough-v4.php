<?php
declare(strict_types=1);

/** Shared-list authority always comes from V3's current credential-bound grant. */
function vp3_task_ft_schema_v4(PDO $pdo): void
{
    $tail=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    require_once __DIR__.'/shopping-trip-recap-v1.php';
    vp3_shopping_recap_schema_v1($pdo,$tail);
    $owner='FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE';
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_task_list_settings_v4(owner_user_id INT UNSIGNED NOT NULL,agent_scope_id BIGINT NOT NULL,list_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL DEFAULT 0,owner_updates INT NOT NULL DEFAULT 0,alerts INT NOT NULL DEFAULT 0,timezone VARCHAR(64) NOT NULL DEFAULT 'UTC',quiet_start VARCHAR(5) NOT NULL DEFAULT '22:00',quiet_end VARCHAR(5) NOT NULL DEFAULT '08:00',revision INT NOT NULL DEFAULT 1,task_cursor BIGINT NOT NULL DEFAULT 0,last_scan_epoch BIGINT NOT NULL DEFAULT 0,PRIMARY KEY(owner_user_id,agent_scope_id,list_id),$owner)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_task_list_assignments_v4(owner_user_id INT UNSIGNED NOT NULL,agent_scope_id BIGINT NOT NULL,list_id BIGINT NOT NULL,task_id BIGINT NOT NULL,assignee_ref CHAR(32) NULL,revision INT NOT NULL DEFAULT 1,response VARCHAR(24) NOT NULL DEFAULT 'assigned',PRIMARY KEY(owner_user_id,agent_scope_id,list_id,task_id),$owner)$tail");
    // No FK to a mutable share_ref: credential rotation must never transfer an assignment or opt-in.
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_task_list_phone_prefs_v4(share_ref CHAR(32) PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,enabled INT NOT NULL DEFAULT 0,revision INT NOT NULL DEFAULT 1,enabled_since BIGINT NOT NULL DEFAULT 0,$owner)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_task_list_reminders_v4(reminder_ref CHAR(32) PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,agent_scope_id BIGINT NOT NULL,list_id BIGINT NOT NULL,task_id BIGINT NOT NULL,share_ref CHAR(32) NOT NULL,revision INT NOT NULL DEFAULT 1,wake_epoch BIGINT NOT NULL,timezone VARCHAR(64) NOT NULL,state VARCHAR(16) NOT NULL DEFAULT 'pending',UNIQUE(share_ref,task_id),$owner)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_task_list_events_v4(event_ref CHAR(32) PRIMARY KEY,dedupe_key CHAR(64) NOT NULL UNIQUE,owner_user_id INT UNSIGNED NOT NULL,agent_scope_id BIGINT NOT NULL,list_id BIGINT NOT NULL,task_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL,actor_ref CHAR(32) NULL,target_ref CHAR(32) NULL,kind VARCHAR(24) NOT NULL,note TEXT NOT NULL,phone_name VARCHAR(48) NOT NULL,assignment_revision INT NOT NULL,settings_revision INT NOT NULL,preference_revision INT NOT NULL,task_status VARCHAR(24) NOT NULL,reminder_ref CHAR(32) NULL,reminder_revision INT NOT NULL DEFAULT 0,created_epoch BIGINT NOT NULL,available_epoch BIGINT NOT NULL,owner_delivery VARCHAR(16) NOT NULL,owner_message_id BIGINT NULL,notice_state VARCHAR(24) NOT NULL,expires_epoch BIGINT NOT NULL,$owner)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_task_replacements_v1(
        message_id BIGINT UNSIGNED PRIMARY KEY,conversation_id BIGINT UNSIGNED NOT NULL,owner_user_id INT UNSIGNED NOT NULL,
        agent_scope_id BIGINT NOT NULL,list_id BIGINT UNSIGNED NOT NULL,task_id BIGINT UNSIGNED NOT NULL,share_ref CHAR(32) NOT NULL,
        share_revision INT NOT NULL,assignment_revision INT NOT NULL,task_revision CHAR(64) NOT NULL,
        original_title VARCHAR(180) NOT NULL,suggestion VARCHAR(180) NOT NULL,decision VARCHAR(12) NOT NULL DEFAULT 'pending',
        $owner,FOREIGN KEY(list_id,task_id) REFERENCES agent_task_list_items_v1(list_id,task_id) ON DELETE CASCADE,
        FOREIGN KEY(message_id) REFERENCES chat_messages(id) ON DELETE CASCADE)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_task_replacement_photos_v1(
        message_id BIGINT UNSIGNED PRIMARY KEY, jpeg MEDIUMBLOB NOT NULL,
        FOREIGN KEY(message_id) REFERENCES agent_task_replacements_v1(message_id) ON DELETE CASCADE)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_task_replacement_prefs_v1(
        list_id BIGINT UNSIGNED NOT NULL,item_key CHAR(64) NOT NULL,original_title VARCHAR(180) NOT NULL,
        replacement VARCHAR(180) NOT NULL,version CHAR(32) NOT NULL,PRIMARY KEY(list_id,item_key),
        FOREIGN KEY(list_id) REFERENCES agent_task_lists_v1(id) ON DELETE CASCADE)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_task_replacement_pickups_v1(
        list_id BIGINT UNSIGNED NOT NULL,task_id BIGINT UNSIGNED NOT NULL,assignment_revision INT NOT NULL,
        replacement VARCHAR(180) NOT NULL,PRIMARY KEY(list_id,task_id),
        FOREIGN KEY(list_id,task_id) REFERENCES agent_task_list_items_v1(list_id,task_id) ON DELETE CASCADE)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS specialist_training_shopping_v1(
        list_id BIGINT UNSIGNED PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,agent_scope_id BIGINT NOT NULL,
        first_task_id BIGINT UNSIGNED NOT NULL,next_task_id BIGINT UNSIGNED NULL,claim_event CHAR(32) NULL,
        approval_message BIGINT UNSIGNED NULL,pickup_event CHAR(32) NULL,
        FOREIGN KEY(list_id) REFERENCES agent_task_lists_v1(id) ON DELETE CASCADE)$tail");
    foreach(['specialist_training_shopping_v1'=>['owner'=>'owner_user_id,agent_scope_id,list_id'],'agent_task_replacements_v1'=>['latest'=>'list_id,task_id,message_id','pending'=>'owner_user_id,agent_scope_id,decision,message_id'],'agent_task_list_reminders_v4'=>['wake'=>'state,wake_epoch,reminder_ref'],'agent_task_list_events_v4'=>['notice'=>'notice_state,available_epoch,event_ref','owner'=>'owner_user_id,agent_scope_id,list_id,created_epoch,event_ref']] as $table=>$indexes)foreach($indexes as $key=>$columns){
        $name='idx_'.$table.'_'.$key;
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$pdo->exec("CREATE INDEX IF NOT EXISTS $name ON $table($columns)");
        else{$q=$pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?');$q->execute([$table,$name]);if(!$q->fetchColumn())$pdo->exec("CREATE INDEX $name ON $table($columns)");}
    }
}
function vp3_task_ft_ready_v4(): bool
{
    foreach(['settings','assignments','phone_prefs','reminders','events'] as $name)if(!table_exists('agent_task_list_'.$name.'_v4'))return false;
    return vp3_task_phone_shares_ready_v3();
}
function vp3_task_ft_settings_v4(PDO $pdo,int $owner,int $agent,int $list): array
{
    return vp3_task_row_v3($pdo,'SELECT * FROM agent_task_list_settings_v4 WHERE owner_user_id=? AND agent_scope_id=? AND list_id=?',[$owner,$agent,$list])
        ??['owner_user_id'=>$owner,'agent_scope_id'=>$agent,'list_id'=>$list,'conversation_id'=>0,'owner_updates'=>0,'alerts'=>0,'timezone'=>'UTC','quiet_start'=>'22:00','quiet_end'=>'08:00','revision'=>0];
}
function vp3_task_ft_assignment_v4(PDO $pdo,array $g,int $task): array
{
    return vp3_task_row_v3($pdo,'SELECT * FROM agent_task_list_assignments_v4 WHERE owner_user_id=? AND agent_scope_id=? AND list_id=? AND task_id=?',[(int)$g['owner_user_id'],(int)$g['agent_scope_id'],(int)$g['list_id'],$task])
        ??['assignee_ref'=>null,'revision'=>0,'response'=>'unassigned'];
}
function vp3_task_ft_pref_v4(PDO $pdo,array $g): array
{ return vp3_task_row_v3($pdo,'SELECT * FROM agent_task_list_phone_prefs_v4 WHERE share_ref=? AND owner_user_id=?',[$g['share_ref'],(int)$g['owner_user_id']])??['enabled'=>0,'revision'=>0,'enabled_since'=>0]; }
function vp3_task_ft_member_v4(PDO $pdo,array $u,array $p,array $list,int $id): array
{
    if(!vp3_task_row_v3($pdo,'SELECT task_id FROM agent_task_list_items_v1 WHERE list_id=? AND task_id=?',[$list['id'],$id]))throw new RuntimeException('List item unavailable.',404);
    $task=vp3_task_controls_record_v1($pdo,$u,$p,'task',$id);
    if($task['archived_at']!==null)throw new RuntimeException('List item unavailable.',404);
    return $task;
}
function vp3_task_ft_bound_v4(PDO $pdo,string $ref,int $owner,int $agent,int $list,int $now): ?array
{
    $g=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_phone_shares_v3 WHERE share_ref=? AND owner_user_id=? AND agent_scope_id=? AND list_id=? AND enabled=1',[$ref,$owner,$agent,$list]);
    if(!$g)return null;
    $d=vp3_task_row_v3($pdo,'SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND id=?',[$owner,$g['device_id']]);
    if(!$d||$d['device_status']!=='approved'||(int)$d['expires_at']<=$now||!hash_equals($g['credential_hash'],$d['token_hash']))return null;
    return [$g,$d];
}
function vp3_task_ft_can_act_v4(array $g,array $assignment): void
{
    if(!(int)$g['can_check'])throw new RuntimeException('Checking off items has not been shared with this phone.',403);
    if($assignment['assignee_ref']!==null&&$assignment['assignee_ref']!==$g['share_ref'])throw new RuntimeException('This item is assigned to another phone. Ask the owner to reassign it.',403);
}
function vp3_task_ft_public_v4(PDO $pdo,array $g,array $task,?array $proposal=null): array
{
    $a=vp3_task_ft_assignment_v4($pdo,$g,$task['id']);$ref=$a['assignee_ref'];
    $bound=$ref===null?null:vp3_task_ft_bound_v4($pdo,$ref,(int)$g['owner_user_id'],(int)$g['agent_scope_id'],(int)$g['list_id'],time());$valid=$ref===null||$bound&&(int)$bound[0]['can_check'];
    $r=vp3_task_row_v3($pdo,'SELECT wake_epoch,timezone,state,revision FROM agent_task_list_reminders_v4 WHERE owner_user_id=? AND share_ref=? AND task_id=?',[(int)$g['owner_user_id'],$g['share_ref'],$task['id']]);
    $replacement=null;
    if($proposal){
        $decision=$proposal['decision'];
        if((in_array($decision,['pending','look'],true)&&vp3_replacement_current_v1($proposal,$task,$a,$bound[0]??null))
            ||(in_array($decision,['use','remember'],true)&&$task['title']===$proposal['suggestion'])||($decision==='skip'&&$task['status']==='cancelled'))
            $replacement=['decision'=>$decision==='remember'?'use':$decision,'original'=>$proposal['original_title'],'suggestion'=>$proposal['suggestion']]+($proposal['share_ref']===$g['share_ref']&&!empty($proposal['has_photo'])?['photo_message'=>(int)$proposal['message_id']]:[]);
    }
    $pickupMessage=vp3_replacement_pickup_message_v1($proposal,$g,$a,$task);
    if($pickupMessage!==null)$replacement['pickup_message']=$pickupMessage;
    return ['replacement'=>$replacement,'assignment_revision'=>(int)$a['revision'],'assignment'=>$ref===null?'unassigned':(!$valid?'unavailable':($ref===$g['share_ref']?'this_phone':'another_phone')),'response'=>$a['response'],
        'claimed_by'=>$valid&&$ref!==null&&$a['response']==='accepted'?$bound[1]['device_name']:null,
        'can_respond'=>(bool)$g['can_check']&&($ref===null||$ref===$g['share_ref']),
        'reminder'=>$r?['wake_epoch'=>(int)$r['wake_epoch'],'timezone'=>$r['timezone'],'state'=>$r['state'],'revision'=>(int)$r['revision']]:null];
}
function vp3_task_ft_set_assignment_v4(PDO $pdo,array $g,int $task,?string $ref,string $response): array
{
    $a=vp3_task_ft_assignment_v4($pdo,$g,$task);$args=[$ref,$response,(int)$g['owner_user_id'],(int)$g['agent_scope_id'],(int)$g['list_id'],$task];
    if($a['revision'])$pdo->prepare('UPDATE agent_task_list_assignments_v4 SET assignee_ref=?,response=?,revision=revision+1 WHERE owner_user_id=? AND agent_scope_id=? AND list_id=? AND task_id=?')->execute($args);
    else $pdo->prepare('INSERT INTO agent_task_list_assignments_v4(assignee_ref,response,owner_user_id,agent_scope_id,list_id,task_id) VALUES(?,?,?,?,?,?)')->execute($args);
    // A new hand-off never transfers another phone's personal reminder.
    $pdo->prepare("UPDATE agent_task_list_reminders_v4 SET state='cancelled',revision=revision+1 WHERE owner_user_id=? AND agent_scope_id=? AND list_id=? AND task_id=? AND state<>'cancelled' AND (? IS NULL OR share_ref<>?)")->execute([(int)$g['owner_user_id'],(int)$g['agent_scope_id'],(int)$g['list_id'],$task,$ref,$ref]);
    return vp3_task_ft_assignment_v4($pdo,$g,$task);
}
function vp3_task_ft_event_v4(PDO $pdo,array $g,array $task,string $kind,string $key,int $now,?string $actor=null,?string $target=null,string $note='',?array $reminder=null): array
{
    $dedupe=hash('sha256',json_encode([(int)$g['owner_user_id'],(int)$g['agent_scope_id'],(int)$g['list_id'],$task['id'],$kind,$key,$target],JSON_THROW_ON_ERROR));
    if($old=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_list_events_v4 WHERE dedupe_key=?',[$dedupe]))return $old;
    $s=vp3_task_ft_settings_v4($pdo,(int)$g['owner_user_id'],(int)$g['agent_scope_id'],(int)$g['list_id']);$a=vp3_task_ft_assignment_v4($pdo,$g,$task['id']);$name='Owner';
    if($actor&&($bound=vp3_task_ft_bound_v4($pdo,$actor,(int)$g['owner_user_id'],(int)$g['agent_scope_id'],(int)$g['list_id'],$now)))$name=$bound[1]['device_name'];
    $pref=$target?vp3_task_row_v3($pdo,'SELECT * FROM agent_task_list_phone_prefs_v4 WHERE owner_user_id=? AND share_ref=?',[(int)$g['owner_user_id'],$target]):null;
    $ref=bin2hex(random_bytes(16));$values=[$ref,$dedupe,(int)$g['owner_user_id'],(int)$g['agent_scope_id'],(int)$g['list_id'],$task['id'],(int)$s['conversation_id'],$actor,$target,$kind,$note,$name,(int)$a['revision'],(int)$s['revision'],(int)($pref['revision']??0),$task['status'],$reminder['reminder_ref']??null,(int)($reminder['revision']??0),$now,$now,(int)$s['owner_updates']&&$kind!=='reminder_due'?'pending':'off',(int)$s['alerts']&&$pref&&(int)$pref['enabled']?'pending':'off',$now+86400];
    $pdo->prepare('INSERT INTO agent_task_list_events_v4(event_ref,dedupe_key,owner_user_id,agent_scope_id,list_id,task_id,conversation_id,actor_ref,target_ref,kind,note,phone_name,assignment_revision,settings_revision,preference_revision,task_status,reminder_ref,reminder_revision,created_epoch,available_epoch,owner_delivery,notice_state,expires_epoch) VALUES('.implode(',',array_fill(0,count($values),'?')).')')->execute($values);
    return vp3_task_row_v3($pdo,'SELECT * FROM agent_task_list_events_v4 WHERE event_ref=?',[$ref]);
}
function vp3_task_ft_owner_view_v4(PDO $pdo,array $u,array $p,int $id,int $cursor=0): array
{
    $list=vp3_task_controls_record_v1($pdo,$u,$p,'list',$id);$s=vp3_task_ft_settings_v4($pdo,(int)$u['id'],vp3_task_list_agent_v1($p),$id);
    $base=['owner_user_id'=>(int)$u['id'],'agent_scope_id'=>vp3_task_list_agent_v1($p),'list_id'=>$id];
    $q=$pdo->prepare('SELECT task_id FROM agent_task_list_items_v1 WHERE list_id=? AND task_id>? ORDER BY task_id LIMIT 26');$q->execute([$id,$cursor]);$ids=$q->fetchAll(PDO::FETCH_COLUMN);$items=[];
    foreach(array_slice($ids,0,25) as $tid)try{$t=vp3_task_ft_member_v4($pdo,$u,$p,$list,(int)$tid);$a=vp3_task_ft_assignment_v4($pdo,$base,$t['id']);$b=$a['assignee_ref']?vp3_task_ft_bound_v4($pdo,$a['assignee_ref'],(int)$u['id'],$base['agent_scope_id'],$id,time()):null;$items[]=['record'=>$t,'assignment_revision'=>(int)$a['revision'],'assignee_ref'=>$a['assignee_ref'],'assignee'=>$a['assignee_ref']===null?'Unassigned':($b&&(int)$b[0]['can_check']?$b[1]['device_name']:'Unavailable phone — reassign'),'response'=>$a['response']];}catch(RuntimeException $e){if(!in_array($e->getCode(),[403,404],true))throw $e;}
    $q=$pdo->prepare('SELECT share_ref FROM agent_task_phone_shares_v3 WHERE owner_user_id=? AND agent_scope_id=? AND list_id=? AND enabled=1 AND can_check=1 ORDER BY device_id LIMIT 100');$q->execute([(int)$u['id'],$base['agent_scope_id'],$id]);$phones=[];
    foreach($q->fetchAll(PDO::FETCH_COLUMN) as $ref)if($b=vp3_task_ft_bound_v4($pdo,$ref,(int)$u['id'],$base['agent_scope_id'],$id,time()))$phones[]=['ref'=>$ref,'name'=>$b[1]['device_name'],'revision'=>(int)$b[0]['revision']];
    $q=$pdo->prepare('SELECT * FROM agent_task_list_events_v4 WHERE owner_user_id=? AND agent_scope_id=? AND list_id=? ORDER BY created_epoch DESC,event_ref DESC LIMIT 30');$q->execute([(int)$u['id'],$base['agent_scope_id'],$id]);$events=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $e)try{$t=vp3_task_ft_member_v4($pdo,$u,$p,$list,(int)$e['task_id']);$events[]=['ref'=>$e['event_ref'],'title'=>$t['title'],'phone'=>$e['phone_name'],'kind'=>$e['kind'],'note'=>$e['note'],'created_epoch'=>(int)$e['created_epoch'],'notice_state'=>$e['notice_state'],'owner_delivery'=>$e['owner_delivery']];}catch(RuntimeException $e){if(!in_array($e->getCode(),[403,404],true))throw $e;}
    return ['ok'=>true,'record'=>$list,'settings'=>array_intersect_key($s,array_flip(['conversation_id','owner_updates','alerts','timezone','quiet_start','quiet_end','revision'])),'items'=>$items,'phones'=>$phones,'events'=>$events,'next_cursor'=>count($ids)>25?(int)$ids[24]:null];
}
function vp3_task_ft_owner_v4(PDO $pdo,array $u,array $p,int $cid,array $input,DateTimeImmutable $now): array
{
    require_once __DIR__.'/phone-tracking-v1.php';
    if(!vp3_task_ft_ready_v4())throw new RuntimeException('Run upgrade.php to enable shared-list follow-through.',503);
    $id=vp3_task_controls_id_v1($input['id']??null);$owner=(int)$u['id'];$agent=vp3_task_list_agent_v1($p);
    if($input['action']==='list_followthrough_read')return vp3_task_ft_owner_view_v4($pdo,$u,$p,$id,vp3_task_controls_id_v1($input['cursor']??0,true));
    $key=vp3_task_ft_request_key_v4($input['request_id']??null);$signature=hash('sha256',json_encode([$cid,$input],JSON_THROW_ON_ERROR));
    return vp3_phone_transaction_v1($pdo,function()use($pdo,$u,$p,$cid,$input,$id,$owner,$agent,$now,$key,$signature):array{
        vp3_phone_account_v1($pdo,$owner,true);vp3_task_controls_scope_v1($pdo,$u,$p,$cid);$list=vp3_task_controls_record_v1($pdo,$u,$p,'list',$id);
        if($list['archived_at']!==null)throw new RuntimeException('Restore the list before changing follow-through.',409);
        $g=['owner_user_id'=>$owner,'agent_scope_id'=>$agent,'list_id'=>$id];$task=null;$ref=null;
        if($input['action']==='list_assign'){
            $task=vp3_task_ft_member_v4($pdo,$u,$p,$list,vp3_task_controls_id_v1($input['task_id']??null));$ref=$input['assignee_ref']??null;
            if($ref!==null){vp3_task_ref_v3($ref);$b=vp3_task_ft_bound_v4($pdo,$ref,$owner,$agent,$id,$now->getTimestamp());if(!$b||!(int)$b[0]['can_check'])throw new RuntimeException('Choose a current phone with check-off permission.',403);if(!is_int($input['share_revision']??null)||$input['share_revision']!==(int)$b[0]['revision'])throw new RuntimeException('Phone permissions changed. Refresh follow-through.',409);}
        }
        $request='ft-owner:'.hash('sha256',$key);$prior=vp3_task_row_v3($pdo,'SELECT payload_hash FROM agent_task_control_requests_v1 WHERE owner_user_id=? AND agent_scope_id=? AND request_key=?',[$owner,$agent,$request]);
        if($prior){if(!hash_equals($prior['payload_hash'],$signature))throw new RuntimeException('This follow-through request changed.',409);return vp3_task_ft_owner_view_v4($pdo,$u,$p,$id)+['message'=>'This change was already saved.','replayed'=>true];}
        if(!is_string($input['revision']??null)||!hash_equals($list['revision'],$input['revision']))throw new RuntimeException('The list changed. Refresh follow-through.',409);
        if($task){
            $a=vp3_task_ft_assignment_v4($pdo,$g,$task['id']);
            if(!is_int($input['assignment_revision']??null)||$input['assignment_revision']!==(int)$a['revision']||!is_string($input['task_revision']??null)||!hash_equals($task['revision'],$input['task_revision']))throw new RuntimeException('The item or assignment changed. Refresh follow-through.',409);
            if(in_array($task['status'],['completed','cancelled'],true))throw new RuntimeException('Reopen the item before assigning it.',409);
            vp3_task_ft_set_assignment_v4($pdo,$g,$task['id'],$ref,$ref===null?'unassigned':'assigned');
            vp3_task_ft_event_v4($pdo,$g,$task,$ref===null?'unassigned':'assigned',$request,$now->getTimestamp(),null,$ref);$message='Assignment saved.';
        }else{
            $s=vp3_task_ft_settings_v4($pdo,$owner,$agent,$id);$v=$input['settings']??null;
            if(!is_array($v)||array_diff(array_keys($v),['owner_updates','alerts','timezone','quiet_start','quiet_end'])||!is_bool($v['owner_updates']??null)||!is_bool($v['alerts']??null)||!is_string($v['timezone']??null)||!in_array($v['timezone'],DateTimeZone::listIdentifiers(),true))throw new InvalidArgumentException('Choose valid list follow-through settings.');
            foreach(['quiet_start','quiet_end'] as $k)if(!is_string($v[$k]??null)||!preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/D',$v[$k]))throw new InvalidArgumentException('Choose valid quiet hours.');
            if(!is_int($input['settings_revision']??null)||$input['settings_revision']!==(int)$s['revision'])throw new RuntimeException('List settings changed. Refresh follow-through.',409);
            if($v['owner_updates']&&$cid<1)throw new RuntimeException('Open a private Chat before enabling specialist updates.',409);
            $values=[$cid,(int)$v['owner_updates'],(int)$v['alerts'],$v['timezone'],$v['quiet_start'],$v['quiet_end'],$owner,$agent,$id];
            if($s['revision'])$pdo->prepare('UPDATE agent_task_list_settings_v4 SET conversation_id=?,owner_updates=?,alerts=?,timezone=?,quiet_start=?,quiet_end=?,revision=revision+1 WHERE owner_user_id=? AND agent_scope_id=? AND list_id=?')->execute($values);
            else $pdo->prepare('INSERT INTO agent_task_list_settings_v4(conversation_id,owner_updates,alerts,timezone,quiet_start,quiet_end,owner_user_id,agent_scope_id,list_id) VALUES(?,?,?,?,?,?,?,?,?)')->execute($values);
            $message='List follow-through settings saved. Existing phone notification preferences stay in effect.';
        }
        vp3_task_ft_receipt_v4($pdo,$owner,$agent,$request,$signature,$now);
        return vp3_task_ft_owner_view_v4($pdo,$u,$p,$id)+['message'=>$message,'replayed'=>false];
    });
}
function vp3_task_ft_request_key_v4(mixed $key): string
{ if(!is_string($key)||!preg_match('/\A[A-Za-z0-9:_-]{8,80}\z/D',$key))throw new InvalidArgumentException('Use a unique follow-through request.');return $key; }
function vp3_task_ft_receipt_v4(PDO $pdo,int $owner,int $agent,string $key,string $signature,DateTimeImmutable $now): void
{ $pdo->prepare('INSERT INTO agent_task_control_requests_v1(owner_user_id,agent_scope_id,request_key,payload_hash,result_json,created_at) VALUES(?,?,?,?,?,?)')->execute([$owner,$agent,$key,$signature,'{}',reminder_utc_v1($now)]); }
function vp3_task_ft_holder_locked_v4(PDO $pdo,array $d,array $g,array $u,array $p,array $list,string $action,array $input,DateTimeImmutable $now): array
{
    if(!vp3_task_ft_ready_v4())throw new RuntimeException('Upgrade required.',503);
    if(!is_int($input['share_revision']??null)||$input['share_revision']!==(int)$g['revision'])throw new RuntimeException('List permissions changed.',409);
    $key=vp3_task_ft_request_key_v4($input['request_id']??null);$request='ft-phone:'.hash('sha256',$g['share_ref'].':'.$key);$signature=hash('sha256',json_encode([$action,$input,$d['token_hash']],JSON_THROW_ON_ERROR));$task=null;
    if($action!=='task_list_preferences'){
        $task=vp3_task_ft_member_v4($pdo,$u,$p,$list,vp3_task_controls_id_v1($input['task_id']??null));$a=vp3_task_ft_assignment_v4($pdo,$g,$task['id']);vp3_task_ft_can_act_v4($g,$a);
    }
    $prior=vp3_task_row_v3($pdo,'SELECT payload_hash FROM agent_task_control_requests_v1 WHERE owner_user_id=? AND agent_scope_id=? AND request_key=?',[(int)$g['owner_user_id'],(int)$g['agent_scope_id'],$request]);
    if($prior){if(!hash_equals($prior['payload_hash'],$signature))throw new RuntimeException('This response changed.',409);return ['list'=>vp3_task_phone_public_list_v3($pdo,$g,$u,$p,$list),'replayed'=>true,'message'=>'This response was already saved.'];}
    if($task&&(!is_string($input['task_revision']??null)||!hash_equals($task['revision'],$input['task_revision'])||!is_int($input['assignment_revision']??null)||$input['assignment_revision']!==(int)$a['revision']))throw new RuntimeException('The item or assignment changed. Refresh it.',409);
    if($action==='task_list_preferences'){
        $pref=vp3_task_ft_pref_v4($pdo,$g);if(!is_bool($input['enabled']??null)||!is_int($input['preference_revision']??null)||$input['preference_revision']!==(int)$pref['revision'])throw new RuntimeException('List notification preferences changed. Refresh it.',409);
        $values=[(int)$input['enabled'],$input['enabled']?$now->getTimestamp():0,(int)$g['owner_user_id'],$g['share_ref']];
        if($pref['revision'])$pdo->prepare('UPDATE agent_task_list_phone_prefs_v4 SET enabled=?,enabled_since=?,revision=revision+1 WHERE owner_user_id=? AND share_ref=?')->execute($values);
        else $pdo->prepare('INSERT INTO agent_task_list_phone_prefs_v4(enabled,enabled_since,owner_user_id,share_ref) VALUES(?,?,?,?)')->execute($values);
        $message=$input['enabled']?'List alerts requested. Delivery also requires this phone’s saved notification setup.':'List alerts disabled for this phone.';
    }elseif($action==='task_list_reminder_cancel'){
        $pdo->prepare("UPDATE agent_task_list_reminders_v4 SET state='cancelled',revision=revision+1 WHERE owner_user_id=? AND share_ref=? AND task_id=? AND state<>'cancelled'")->execute([(int)$g['owner_user_id'],$g['share_ref'],$task['id']]);$message='Your phone reminder was cancelled.';
    }elseif($action==='task_list_remind'){
        if(in_array($task['status'],['completed','cancelled'],true))throw new RuntimeException('Reopen the item before setting a reminder.',409);
        $days=$input['days']??null;$zone=$input['timezone']??null;
        if(!is_int($days)||$days<1||$days>30||!is_string($zone)||!in_array($zone,DateTimeZone::listIdentifiers(),true))throw new InvalidArgumentException('Choose 1–30 days and a valid timezone.');
        $wake=$now->setTimezone(new DateTimeZone($zone))->modify('+'.$days.' days')->getTimestamp();
        $r=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_list_reminders_v4 WHERE owner_user_id=? AND share_ref=? AND task_id=?',[(int)$g['owner_user_id'],$g['share_ref'],$task['id']]);
        if($r)$pdo->prepare("UPDATE agent_task_list_reminders_v4 SET wake_epoch=?,timezone=?,state='pending',revision=revision+1 WHERE reminder_ref=?")->execute([$wake,$zone,$r['reminder_ref']]);
        else $pdo->prepare('INSERT INTO agent_task_list_reminders_v4(reminder_ref,owner_user_id,agent_scope_id,list_id,task_id,share_ref,wake_epoch,timezone) VALUES(?,?,?,?,?,?,?,?)')->execute([bin2hex(random_bytes(16)),(int)$g['owner_user_id'],(int)$g['agent_scope_id'],(int)$g['list_id'],$task['id'],$g['share_ref'],$wake,$zone]);
        vp3_task_ft_event_v4($pdo,$g,$task,'reminder_requested',$request,$now->getTimestamp(),$g['share_ref']);$message='Your phone reminder is saved. It appears in this list when due; push follows your saved opt-ins.';
    }elseif($action==='task_list_reply'&&($input['choice']??null)==='replacement'){
        $message=vp3_replacement_ask_v1($pdo,$u,$g,$list,$task,$a,$input['text']??null,$now,$input['photo']??null);
    }else{
        $pickup=null;
        if(($input['choice']??null)==='pickup_decision'){
            $proposal=vp3_replacement_page_v1($pdo,$list['id'],[$task['id']])[$task['id']]??null;
            $messageId=vp3_replacement_pickup_message_v1($proposal,$g,$a,$task);
            if($messageId===null || $messageId!==($input['decision_message']??null))
                throw new RuntimeException('The replacement decision changed. Refresh the list.',409);
            $pickup=$proposal['suggestion'];
        }elseif(($input['choice']??null)==='pickup'){
            if($a['assignee_ref']!==$g['share_ref']||$a['response']!=='accepted')throw new RuntimeException('Claim this item first.',403);
            $pref=vp3_replacement_pref_v1($pdo,$list['id'],$task['title']);
            if(!$pref||$pref['version']!==($input['preference_version']??null))throw new RuntimeException('The approved replacement changed. Refresh the list.',409);
            $pickup=$pref['replacement'];
        }
        $choice=$pickup===null?($input['choice']??''):'done';if(!in_array($choice,['claim','release','done','blocked','reply'],true))throw new InvalidArgumentException('Choose a supported response.');
        $note=reminder_text_v1($input['text']??'',500);if($choice==='reply'&&$note==='')throw new InvalidArgumentException('Enter a reply.');
        if(in_array($task['status'],['completed','cancelled'],true))throw new RuntimeException('This item is already closed. Refresh its current state.',409);
        if($choice==='release'&&($a['assignee_ref']!==$g['share_ref']||$a['response']!=='accepted'))
            throw new RuntimeException('Only the phone that claimed this item can release it.',409);
        if($choice==='claim'&&$a['response']==='accepted'&&$a['assignee_ref']===$g['share_ref'])
            throw new RuntimeException('This item is already claimed. Refresh the list.',409);
        if($choice!=='reply'){
            $status=match($choice){'claim'=>'in_progress','release'=>'open','done'=>'completed','blocked'=>'waiting'};
            $old=$GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410']??null;vp3_agent_memory_scope_set_current_v410((int)$g['owner_user_id'],(int)$g['agent_scope_id']);
            try{if(!agent_task_v123_update($u,$task['id'],$status,'connected_phone'))throw new RuntimeException('The response could not be verified.',409);}finally{if($old===null)unset($GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410']);else $GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410']=$old;}
            vp3_task_ft_set_assignment_v4($pdo,$g,$task['id'],$choice==='release'?null:$g['share_ref'],match($choice){'claim'=>'accepted','release'=>'unassigned','done'=>'completed','blocked'=>'blocked'});
            $task=vp3_task_ft_member_v4($pdo,$u,$p,$list,$task['id']);
            if($choice==='done')$pdo->prepare("UPDATE agent_task_list_reminders_v4 SET state='cancelled',revision=revision+1 WHERE owner_user_id=? AND agent_scope_id=? AND task_id=? AND state<>'cancelled'")->execute([(int)$g['owner_user_id'],(int)$g['agent_scope_id'],$task['id']]);
        }
        if($pickup!==null){
            $assignment=vp3_task_ft_assignment_v4($pdo,$g,$task['id']);
            $pdo->prepare('DELETE FROM agent_task_replacement_pickups_v1 WHERE list_id=? AND task_id=?')->execute([$list['id'],$task['id']]);
            $pdo->prepare('INSERT INTO agent_task_replacement_pickups_v1(list_id,task_id,assignment_revision,replacement) VALUES(?,?,?,?)')
                ->execute([$list['id'],$task['id'],$assignment['revision'],$pickup]);
            $note='Picked up '.$pickup.' for '.($proposal['original_title']??$task['title']).'.';
        }
        $event=vp3_task_ft_event_v4($pdo,$g,$task,match($choice){'claim'=>'accepted','release'=>'unassigned','done'=>'completed','blocked'=>'blocked','reply'=>'reply'},$request,$now->getTimestamp(),$g['share_ref'],null,$note);$message=match($choice){'claim'=>'You are handling this item.','release'=>'Item released. Another phone can claim it.','done'=>'Item completed.','blocked'=>'Item marked blocked; the owner can review it.','reply'=>'Reply saved for the owner.'};
        if($choice==='done'){
            require_once __DIR__.'/shopping-trip-recap-v1.php';
            vp3_shopping_late_pickup_v1($pdo,$g,$task,$input,$pickup);
        }
        if($choice==='claim'||($input['choice']??null)==='pickup')vp3_shopping_phone_event_v1($pdo,$event,$pickup!==null);
    }
    if(isset($pickup))$message=$note;
    vp3_task_ft_receipt_v4($pdo,(int)$g['owner_user_id'],(int)$g['agent_scope_id'],$request,$signature,$now);
    return ['list'=>vp3_task_phone_public_list_v3($pdo,$g,$u,$p,$list),'replayed'=>false,'message'=>$message];
}

/** Legacy checkboxes keep their endpoint while respecting a current assignment. */
function vp3_task_ft_checked_v4(PDO $pdo,array $g,array $u,array $p,array $list,int $id,bool $done,string $request,int $now): void
{
    if(!vp3_task_ft_ready_v4())return;
    $a=vp3_task_ft_assignment_v4($pdo,$g,$id);vp3_task_ft_set_assignment_v4($pdo,$g,$id,$a['assignee_ref'],$done?'completed':'reopened');
    $task=vp3_task_ft_member_v4($pdo,$u,$p,$list,$id);
    if($done)$pdo->prepare("UPDATE agent_task_list_reminders_v4 SET state='cancelled',revision=revision+1 WHERE owner_user_id=? AND agent_scope_id=? AND task_id=? AND state<>'cancelled'")->execute([(int)$g['owner_user_id'],(int)$g['agent_scope_id'],$id]);
    vp3_task_ft_event_v4($pdo,$g,$task,$done?'completed':'reopened',$request,$now,$g['share_ref']);
}

/** Current source proof for both worker delivery and Top of Mind. Never a stored-content authorization. */
function vp3_task_ft_event_source_v4(PDO $pdo,array $e,int $now): array
{
    $owner=(int)$e['owner_user_id'];$agent=(int)$e['agent_scope_id'];$lid=(int)$e['list_id'];
    $u=vp3_task_owner_current_v3($pdo,$owner,$agent);$p=vp3_task_principal_v3($owner,$agent);
    vp3_task_controls_scope_v1($pdo,$u,$p,0);$list=vp3_task_controls_record_v1($pdo,$u,$p,'list',$lid);
    if($list['archived_at']!==null)throw new RuntimeException('List unavailable.',404);
    $task=vp3_task_ft_member_v4($pdo,$u,$p,$list,(int)$e['task_id']);$a=vp3_task_ft_assignment_v4($pdo,$e,$task['id']);
    if((int)$a['revision']!==(int)$e['assignment_revision'])throw new RuntimeException('Assignment changed.',409);
    foreach(['actor_ref','target_ref'] as $key)if($e[$key]&&!vp3_task_ft_bound_v4($pdo,$e[$key],$owner,$agent,$lid,$now))throw new RuntimeException('Phone sharing changed.',403);
    if($task['status']!==$e['task_status'])throw new RuntimeException('Task state changed.',409);
    if($e['kind']==='urgent'&&(int)$task['priority_rating']<9)throw new RuntimeException('Priority changed.',409);
    $s=vp3_task_ft_settings_v4($pdo,$owner,$agent,$lid);
    if($e['kind']==='overdue'&&($task['due_at']===''||substr($task['due_at'],0,10)>=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone($s['timezone']))->format('Y-m-d')))throw new RuntimeException('Due date changed.',409);
    if($e['kind']==='reminder_due'){
        $r=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_list_reminders_v4 WHERE owner_user_id=? AND reminder_ref=?',[$owner,$e['reminder_ref']]);
        if(!$r||$r['state']!=='fired'||(int)$r['revision']!==(int)$e['reminder_revision']||(int)$r['wake_epoch']>$now||$r['share_ref']!==$e['target_ref'])throw new RuntimeException('Reminder changed.',409);
    }
    if($e['target_ref']&&($a['assignee_ref']!==null&&$a['assignee_ref']!==$e['target_ref']||in_array($task['status'],['completed','cancelled'],true)))throw new RuntimeException('Phone action is no longer current.',409);
    return [$u,$p,$list,$task,$s,$a];
}
function vp3_task_ft_push_target_v4(PDO $pdo,array $d,array $source,int $now): ?array
{
    if(!vp3_task_ft_ready_v4()||($source['type']??null)!=='shared_list'||($source['revision']??null)!==1||!is_string($source['id']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$source['id'])||$d['device_status']!=='approved'||(int)$d['expires_at']<=$now)return null;
    $e=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_list_events_v4 WHERE owner_user_id=? AND event_ref=?',[(int)$d['owner_user_id'],$source['id']]);
    if(!$e||!$e['target_ref']||(int)$e['expires_epoch']<=$now||($source['grant_id']??null)!==$e['target_ref'])return null;
    try{
        [,,$list,$task,$s,$a]=vp3_task_ft_event_source_v4($pdo,$e,$now);$bound=vp3_task_ft_bound_v4($pdo,$e['target_ref'],(int)$d['owner_user_id'],(int)$e['agent_scope_id'],(int)$list['id'],$now);
        if(!$bound||$bound[1]['id']!==$d['id']||!hash_equals($bound[1]['token_hash'],$d['token_hash'])||!(int)$bound[0]['can_check'])return null;
        $pref=vp3_task_ft_pref_v4($pdo,$bound[0]);
        if(!(int)$s['alerts']||!(int)$pref['enabled']||(int)$pref['enabled_since']>(int)$e['created_epoch']||(int)$s['revision']!==(int)$e['settings_revision']||(int)$pref['revision']!==(int)$e['preference_revision'])return null;
        if(vp3_task_daily_quiet_until_v2($s,$s['timezone'],new DateTimeImmutable('@'.$now))>$now)return null;
        return ['tab'=>'requests','shared_list_ref'=>$e['target_ref'],'shared_task_id'=>$task['id']];
    }catch(RuntimeException $error){if($error instanceof PDOException)throw $error;return null;}
}
function vp3_task_ft_text_v4(array $e,array $task,array $list): string
{
    $verb=match($e['kind']){'accepted'=>'is handling','completed'=>'completed','reopened'=>'reopened','blocked'=>'is blocked on','reply'=>'replied about','assigned'=>'assigned','unassigned'=>'released','overdue'=>'Overdue item:','urgent'=>'Urgent item:','reminder_requested'=>'requested a reminder for','reminder_due'=>'Reminder due:',default=>'updated'};
    return 'Tasks & Lists · '.$list['title'].': '.$e['phone_name'].' '.$verb.' “'.$task['title'].'”.'.($e['note']!==''?' Reply: '.$e['note']:'');
}
function vp3_task_ft_deliver_v4(PDO $pdo,array $candidate,DateTimeImmutable $now): void
{
    if(!vp3_task_ft_worker_account_v4($pdo,(int)$candidate['owner_user_id'],$now->getTimestamp()))return;
    $e=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_list_events_v4 WHERE event_ref=?',[$candidate['event_ref']]);$epoch=$now->getTimestamp();
    if(!$e)return;
    try{[$u,$p,$list,$task,$s]=vp3_task_ft_event_source_v4($pdo,$e,$epoch);if((int)$e['expires_epoch']<=$epoch)throw new RuntimeException('Event expired.',409);}
    catch(RuntimeException $error){if($error instanceof PDOException)throw $error;$pdo->prepare("UPDATE agent_task_list_events_v4 SET owner_delivery=CASE WHEN owner_delivery='pending' THEN 'cancelled' ELSE owner_delivery END,notice_state=CASE WHEN notice_state='pending' THEN 'cancelled' ELSE notice_state END WHERE event_ref=?")->execute([$e['event_ref']]);return;}
    if($e['owner_delivery']==='pending'){
        $cid=(int)$e['conversation_id'];
        $destination=(int)$s['owner_updates']&&$cid>0&&$cid===(int)$s['conversation_id'];
        if($destination)try{vp3_task_controls_scope_v1($pdo,$u,$p,$cid);}catch(RuntimeException $error){if($error instanceof PDOException||!in_array($error->getCode(),[403,404,409],true))throw $error;$destination=false;}
        if(!$destination)$pdo->prepare("UPDATE agent_task_list_events_v4 SET owner_delivery='cancelled' WHERE event_ref=?")->execute([$e['event_ref']]);
        else{
            $context=['skip_brain_archive'=>true,'shared_list_followthrough_v4'=>['event_ref'=>$e['event_ref'],'kind'=>$e['kind'],'priority'=>$task['priority_rating']>=9||$task['status']==='waiting'||in_array($e['kind'],['blocked','overdue'],true)?'high':'normal','specialist'=>'tasks'],'tool_receipt'=>['capability'=>'tasks.manage','operation'=>'read','record_id'=>$task['id']],'sticky_notes'=>[['kind'=>'task_list','id'=>$list['id']]]];
            $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,NULL,'assistant',?,?)")->execute([$cid,vp3_task_ft_text_v4($e,$task,$list),json_encode($context,JSON_THROW_ON_ERROR)]);$mid=(int)$pdo->lastInsertId();
            $pdo->prepare('UPDATE chat_conversations SET updated_at=? WHERE id=? AND user_id=?')->execute([$now->format('Y-m-d H:i:s'),$cid,(int)$u['id']]);
            $pdo->prepare("UPDATE agent_task_list_events_v4 SET owner_delivery='posted',owner_message_id=? WHERE event_ref=?")->execute([$mid,$e['event_ref']]);
        }
    }
    if($e['notice_state']!=='pending')return;
    $quiet=vp3_task_daily_quiet_until_v2($s,$s['timezone'],$now);
    if($quiet>$epoch){$pdo->prepare('UPDATE agent_task_list_events_v4 SET available_epoch=? WHERE event_ref=?')->execute([$quiet,$e['event_ref']]);return;}
    $bound=$e['target_ref']?vp3_task_ft_bound_v4($pdo,$e['target_ref'],(int)$e['owner_user_id'],(int)$e['agent_scope_id'],(int)$e['list_id'],$epoch):null;
    $source=['type'=>'shared_list','id'=>$e['event_ref'],'revision'=>1,'grant_id'=>$e['target_ref'],'expires_epoch'=>(int)$e['expires_epoch']];
    if(!$bound||!vp3_task_ft_push_target_v4($pdo,$bound[1],$source,$epoch))$state='cancelled';
    elseif(!function_exists('vp3_phone_push_event_enqueue_v1'))$state='unavailable';
    else{$out=vp3_phone_push_event_enqueue_v1($pdo,$bound[1],$source,$epoch);$state=($out['state']??'')?:'not_configured';}
    $pdo->prepare('UPDATE agent_task_list_events_v4 SET notice_state=? WHERE event_ref=?')->execute([$state,$e['event_ref']]);
}
/** A disabled account cannot starve another account's due queue. Only tombstone pending work. */
function vp3_task_ft_worker_account_v4(PDO $pdo,int $owner,int $epoch): bool
{
    try{vp3_phone_account_v1($pdo,$owner,true);return true;}
    catch(RuntimeException $error){if($error instanceof PDOException||$error->getCode()!==403)throw $error;}
    $pdo->prepare("UPDATE agent_task_list_reminders_v4 SET state='cancelled',revision=revision+1 WHERE owner_user_id=? AND state='pending'")->execute([$owner]);
    $pdo->prepare("UPDATE agent_task_list_events_v4 SET owner_delivery=CASE WHEN owner_delivery='pending' THEN 'cancelled' ELSE owner_delivery END,notice_state=CASE WHEN notice_state='pending' THEN 'cancelled' ELSE notice_state END WHERE owner_user_id=? AND (owner_delivery='pending' OR notice_state='pending')")->execute([$owner]);
    $pdo->prepare('UPDATE agent_task_list_settings_v4 SET last_scan_epoch=? WHERE owner_user_id=?')->execute([$epoch,$owner]);return false;
}
/** Existing reminder CLI only. Bounded queues and a rotating member cursor prevent catch-up floods. */
function vp3_task_ft_tick_v4(PDO $pdo,?DateTimeImmutable $now=null,int $limit=20): int
{
    if(PHP_SAPI!=='cli'||!vp3_task_ft_ready_v4())return 0;
    require_once __DIR__.'/phone-tracking-v1.php';
    $now??=reminder_now_v1();$epoch=$now->getTimestamp();$limit=max(1,min(50,$limit));$count=0;
    $q=$pdo->prepare("SELECT * FROM agent_task_list_reminders_v4 WHERE state='pending' AND wake_epoch<=? ORDER BY wake_epoch,reminder_ref LIMIT $limit");$q->execute([$epoch]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $candidate)vp3_phone_transaction_v1($pdo,function()use($pdo,$candidate,$now,$epoch,&$count):array{
        if(!vp3_task_ft_worker_account_v4($pdo,(int)$candidate['owner_user_id'],$epoch))return [];
        $r=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_list_reminders_v4 WHERE reminder_ref=?',[$candidate['reminder_ref']]);if(!$r||$r['state']!=='pending'||(int)$r['wake_epoch']>$epoch)return [];
        try{
            $b=vp3_task_ft_bound_v4($pdo,$r['share_ref'],(int)$r['owner_user_id'],(int)$r['agent_scope_id'],(int)$r['list_id'],$epoch);if(!$b)throw new RuntimeException('Phone unavailable.',403);
            [$g,$u,$p,$list]=vp3_task_phone_grant_v3($pdo,$b[1],$r['share_ref']);$task=vp3_task_ft_member_v4($pdo,$u,$p,$list,(int)$r['task_id']);vp3_task_ft_can_act_v4($g,vp3_task_ft_assignment_v4($pdo,$g,$task['id']));
            if(in_array($task['status'],['completed','cancelled'],true))throw new RuntimeException('Task closed.',409);
            $pdo->prepare("UPDATE agent_task_list_reminders_v4 SET state='fired' WHERE reminder_ref=?")->execute([$r['reminder_ref']]);
            vp3_task_ft_event_v4($pdo,$g,$task,'reminder_due',$r['reminder_ref'].':'.$r['revision'],$epoch,null,$r['share_ref'],'',$r);$count++;
        }catch(RuntimeException $error){if($error instanceof PDOException)throw $error;$pdo->prepare("UPDATE agent_task_list_reminders_v4 SET state='cancelled',revision=revision+1 WHERE reminder_ref=?")->execute([$r['reminder_ref']]);}
        return [];
    });
    $q=$pdo->query("SELECT * FROM agent_task_list_settings_v4 WHERE owner_updates=1 OR alerts=1 ORDER BY last_scan_epoch,list_id LIMIT $limit");
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $candidate)vp3_phone_transaction_v1($pdo,function()use($pdo,$candidate,$epoch):array{
        $owner=(int)$candidate['owner_user_id'];$agent=(int)$candidate['agent_scope_id'];$lid=(int)$candidate['list_id'];if(!vp3_task_ft_worker_account_v4($pdo,$owner,$epoch))return [];
        $s=vp3_task_ft_settings_v4($pdo,$owner,$agent,$lid);$pdo->prepare('UPDATE agent_task_list_settings_v4 SET last_scan_epoch=? WHERE owner_user_id=? AND agent_scope_id=? AND list_id=?')->execute([$epoch,$owner,$agent,$lid]);
        try{$u=vp3_task_owner_current_v3($pdo,$owner,$agent);$p=vp3_task_principal_v3($owner,$agent);$list=vp3_task_controls_record_v1($pdo,$u,$p,'list',$lid);if($list['archived_at']!==null)return [];}
        catch(RuntimeException $error){if($error instanceof PDOException)throw $error;return [];}
        $q=$pdo->prepare('SELECT task_id FROM agent_task_list_items_v1 WHERE list_id=? AND task_id>? ORDER BY task_id LIMIT 51');$q->execute([$lid,(int)($s['task_cursor']??0)]);$ids=$q->fetchAll(PDO::FETCH_COLUMN);
        foreach(array_slice($ids,0,50) as $id)try{
            $task=vp3_task_ft_member_v4($pdo,$u,$p,$list,(int)$id);if(in_array($task['status'],['completed','cancelled'],true))continue;
            $base=['owner_user_id'=>$owner,'agent_scope_id'=>$agent,'list_id'=>$lid];$a=vp3_task_ft_assignment_v4($pdo,$base,$task['id']);$kinds=[];
            if($task['due_at']!==''&&substr($task['due_at'],0,10)<(new DateTimeImmutable('@'.$epoch))->setTimezone(new DateTimeZone($s['timezone']))->format('Y-m-d'))$kinds[]='overdue';
            if($task['priority_rating']>=9)$kinds[]='urgent';
            foreach($kinds as $kind){
                $key=hash('sha256',json_encode([$task['priority_rating'],$task['due_at'],$task['status'],$a['revision']],JSON_THROW_ON_ERROR));
                // One owner report plus independently authorized phone wakes.
                vp3_task_ft_event_v4($pdo,$base,$task,$kind,$key,$epoch);
                $q=$pdo->prepare('SELECT share_ref FROM agent_task_phone_shares_v3 WHERE owner_user_id=? AND agent_scope_id=? AND list_id=? AND enabled=1 AND can_check=1 ORDER BY device_id LIMIT 100');$q->execute([$owner,$agent,$lid]);
                foreach($q->fetchAll(PDO::FETCH_COLUMN) as $ref)if(($a['assignee_ref']===null||$a['assignee_ref']===$ref)&&vp3_task_ft_bound_v4($pdo,$ref,$owner,$agent,$lid,$epoch)){
                    $event=vp3_task_ft_event_v4($pdo,$base,$task,$kind,$key,$epoch,null,$ref);$pdo->prepare("UPDATE agent_task_list_events_v4 SET owner_delivery='off' WHERE event_ref=? AND owner_delivery='pending'")->execute([$event['event_ref']]);
                }
            }
        }catch(RuntimeException $error){if($error instanceof PDOException)throw $error;if(!in_array($error->getCode(),[403,404],true))throw $error;}
        $cursor=count($ids)>50?(int)$ids[49]:0;$pdo->prepare('UPDATE agent_task_list_settings_v4 SET task_cursor=? WHERE owner_user_id=? AND agent_scope_id=? AND list_id=?')->execute([$cursor,$owner,$agent,$lid]);return [];
    });
    $q=$pdo->prepare("SELECT * FROM agent_task_list_events_v4 WHERE (owner_delivery='pending' OR notice_state='pending') AND available_epoch<=? ORDER BY available_epoch,event_ref LIMIT ".($limit*2));$q->execute([$epoch]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $e)vp3_phone_transaction_v1($pdo,function()use($pdo,$e,$now):array{vp3_task_ft_deliver_v4($pdo,$e,$now);return [];});
    return $count;
}
function vp3_task_ft_summary_v4(PDO $pdo,array $scope,int $now): ?array
{
    if(!vp3_task_ft_ready_v4())return null;$owner=(int)$scope['user']['id'];$agent=(int)$scope['agent_id'];$cid=(int)$scope['conversation_id'];
    try{vp3_task_controls_scope_v1($pdo,$scope['user'],$scope['principal'],max(0,$cid));}
    catch(RuntimeException $error){if($error instanceof PDOException||!in_array($error->getCode(),[403,404,409],true))throw $error;return null;}
    $q=$pdo->prepare("SELECT e.* FROM agent_task_list_events_v4 e JOIN agent_task_list_settings_v4 s ON s.owner_user_id=e.owner_user_id AND s.agent_scope_id=e.agent_scope_id AND s.list_id=e.list_id WHERE e.owner_user_id=? AND e.agent_scope_id=? AND e.conversation_id=? AND s.conversation_id=? AND s.owner_updates=1 AND e.owner_delivery IN ('pending','posted') AND e.created_epoch>? ORDER BY e.created_epoch DESC,e.event_ref DESC LIMIT 30");$q->execute([$owner,$agent,$cid,$cid,$now-86400]);
    $best=null;
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $e)try{
        [,,$list,$task]=vp3_task_ft_event_source_v4($pdo,$e,$now);$high=$task['priority_rating']>=9||$task['status']==='waiting'||in_array($e['kind'],['blocked','overdue'],true);
        $item=['priority'=>$high?2:1,'update'=>['specialist_id'=>'tasks','title'=>$high?'Shared list needs attention':'Shared list update','detail'=>vp3_task_ft_text_v4($e,$task,$list),'next_step'=>'Open Tasks & Lists → Follow-through to review assignments and responses.','event_ref'=>$e['event_ref'],'list_id'=>$list['id'],'task_id'=>$task['id']]];
        if($high)return $item;$best??=$item;
    }catch(RuntimeException $error){if($error instanceof PDOException)throw $error;if(!in_array($error->getCode(),[403,404,409],true))throw $error;}
    return $best;
}
/** Transport states remain observations, not assumptions about device display. */
function vp3_task_ft_observe_push_v4(PDO $pdo,array $e): void
{
    if(($e['source_type']??null)!=='shared_list'||!vp3_task_ft_ready_v4())return;
    $state=(int)$e['opened_epoch']>0?'opened':((int)$e['client_observed_epoch']>0?'device_reported_display':((int)$e['provider_accepted_epoch']>0?'push_accepted':$e['state']));
    $pdo->prepare('UPDATE agent_task_list_events_v4 SET notice_state=? WHERE owner_user_id=? AND event_ref=? AND target_ref=?')->execute([$state,(int)$e['owner_user_id'],$e['source_id'],$e['source_grant_id']]);
}
