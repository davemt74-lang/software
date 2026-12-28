<?php
declare(strict_types=1);

require_once __DIR__.'/phone-tracking-v1.php';
require_once __DIR__.'/production-desk-schema-v1.php';
require_once __DIR__.'/production-story-shots-v1.php';

/** Manual production records. Installation is explicit; reading never schedules AI work. */
function vp3_production_schema_v1(PDO $pdo,string $options): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_productions_v1 (
        id CHAR(32) PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,title VARCHAR(190) NOT NULL,
        brief TEXT NOT NULL,project_id BIGINT UNSIGNED NULL,state VARCHAR(16) NOT NULL,
        revision INT NOT NULL,created_epoch BIGINT NOT NULL,updated_epoch BIGINT NOT NULL,
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_production_stories_v1 (
        id CHAR(32) PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,production_id CHAR(32) NOT NULL,
        title VARCHAR(190) NOT NULL,brief TEXT NOT NULL,project_id BIGINT UNSIGNED NULL,revision INT NOT NULL,
        created_epoch BIGINT NOT NULL,updated_epoch BIGINT NOT NULL,
        FOREIGN KEY(production_id) REFERENCES vp3_productions_v1(id) ON DELETE CASCADE
    )".$options);
    vp3_story_shot_schema_v1($pdo,$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_production_tasks_v1 (
        id CHAR(32) PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,production_id CHAR(32) NOT NULL,
        story_id CHAR(32) NULL,title VARCHAR(190) NOT NULL,instructions TEXT NOT NULL,media_type VARCHAR(8) NOT NULL,
        due_epoch BIGINT NOT NULL,state VARCHAR(16) NOT NULL,revision INT NOT NULL,assignment_revision INT NOT NULL,
        device_id CHAR(32) NULL,credential_hash CHAR(64) NOT NULL,editor_revision INT NOT NULL,
        agent_id INT UNSIGNED NOT NULL,conversation_id BIGINT UNSIGNED NOT NULL,project_id BIGINT UNSIGNED NULL,
        active_submission CHAR(32) NULL,root_asset_id BIGINT UNSIGNED NULL,latest_asset_id BIGINT UNSIGNED NULL,
        created_epoch BIGINT NOT NULL,updated_epoch BIGINT NOT NULL,
        FOREIGN KEY(production_id) REFERENCES vp3_productions_v1(id) ON DELETE CASCADE
    )".$options);
    schema_metadata_ensure_index($pdo,'vp3_production_tasks_v1','capture_review_v8',['owner_user_id','state','due_epoch']);
    require_once __DIR__.'/production-cut-inputs-v5.php';
    vp3_cut_inputs_schema_v5($pdo,$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_production_operations_v1 (
        operation_id CHAR(32) PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,actor VARCHAR(80) NOT NULL,
        signature CHAR(64) NOT NULL,entity_id CHAR(32) NOT NULL,action VARCHAR(24) NOT NULL,created_epoch BIGINT NOT NULL
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_production_events_v1 (
        id CHAR(32) PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,task_id CHAR(32) NOT NULL,
        device_id CHAR(32) NOT NULL,assignment_revision INT NOT NULL,revision INT NOT NULL,label VARCHAR(32) NOT NULL,note TEXT NOT NULL,
        agent_id INT UNSIGNED NOT NULL,conversation_id BIGINT UNSIGNED NOT NULL,message_id BIGINT UNSIGNED NULL,
        announced SMALLINT NOT NULL DEFAULT 0,created_epoch BIGINT NOT NULL,
        FOREIGN KEY(task_id) REFERENCES vp3_production_tasks_v1(id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_production_uploads_v1 (
        submission_id CHAR(32) PRIMARY KEY,task_id CHAR(32) NOT NULL,state VARCHAR(16) NOT NULL,
        FOREIGN KEY(task_id) REFERENCES vp3_production_tasks_v1(id) ON DELETE CASCADE
    )".$options);
    vp3_desk_install_v1($pdo,$options);
}

function vp3_production_ready_v1(PDO $pdo): bool
{
    foreach(['vp3_productions_v1','vp3_production_stories_v1','vp3_production_tasks_v1','vp3_production_operations_v1','vp3_production_events_v1','vp3_production_uploads_v1'] as $table)
        if(!schema_metadata_table_exists($pdo,$table))return false;
    return true;
}

function vp3_production_need_v1(PDO $pdo): void
{if(!vp3_production_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade for Productions.',503);}

function vp3_production_row_v1(PDO $pdo,int $owner,string $kind,string $id): array
{
    $table=match($kind){'production'=>'vp3_productions_v1','story'=>'vp3_production_stories_v1','task'=>'vp3_production_tasks_v1',default=>throw new LogicException('Unknown production record.')};
    $r=vp3_phone_sql_v1($pdo,'SELECT * FROM '.$table.' WHERE id=? AND owner_user_id=?',[$id,$owner])->fetch(PDO::FETCH_ASSOC);
    return $r?:throw new RuntimeException('Production record unavailable.',404);
}

function vp3_production_text_v1(mixed $text,int $max,bool $required=false): string
{
    if(!is_string($text)||!mb_check_encoding($text,'UTF-8')||mb_strlen($text)>$max||strlen($text)>$max*4||($required&&trim($text)===''))
        throw new RuntimeException('Enter the requested title or instructions within its limit.',422);
    return trim($text);
}

function vp3_production_project_v1(PDO $pdo,int $owner,mixed $id): ?int
{
    if(!is_int($id)||$id<0)throw new RuntimeException('Choose a saved editor project or Media library.',422);
    if($id>0&&(!schema_metadata_table_exists($pdo,'video_editor_projects')||!vp3_video_project_row_v1($pdo,$owner,$id,true)))throw new RuntimeException('Saved editor project unavailable.',404);
    return $id?:null;
}

/** No participant, owner inbox, project catalog or other phone is disclosed by this grant. */
function vp3_production_task_grant_v1(PDO $pdo,array $d,array $task,bool $active=true): void
{
    $owner=(int)$d['owner_user_id'];$editor=vp3_phone_editor_view_v1($pdo,$d);
    $thread=vp3_phone_media_review_thread_v1($pdo,$d);
    if((int)$task['owner_user_id']!==$owner||$task['device_id']!==$d['id']||!hash_equals($task['credential_hash'],$d['token_hash'])
        ||$d['device_status']!=='approved'||(int)$d['expires_at']<=time()||!$editor['enabled']||$editor['revision']!==(int)$task['editor_revision']
        ||!$thread||(int)$thread['agent_id']!==(int)$task['agent_id']||(int)$thread['conversation_id']!==(int)$task['conversation_id']
        ||!vp3_phone_camera_scope_v1($pdo,$owner,(int)$task['agent_id'],(int)$task['conversation_id']))throw new RuntimeException('Capture assignment permissions changed. Save a copy of your take.',409);
    if($active&&($task['state']==='cancelled'||vp3_production_row_v1($pdo,$owner,'production',$task['production_id'])['state']!=='active'))
        throw new RuntimeException('Capture assignment was cancelled or archived. Save a copy of your take.',409);
}

function vp3_production_task_view_v1(PDO $pdo,int $owner,array $task,bool $holder=false): array
{
    $p=vp3_production_row_v1($pdo,$owner,'production',$task['production_id']);
    $story=$task['story_id']?vp3_production_row_v1($pdo,$owner,'story',$task['story_id']):null;
    $state=$task['state'];$review=null;
    if((int)$task['latest_asset_id']>0){
        try{$s=vp3_phone_media_review_source_v1($pdo,$owner,(int)$task['latest_asset_id']);$r=vp3_phone_media_review_row_v1($pdo,$owner,(int)$task['latest_asset_id']);
            if(!$r||!vp3_story_take_matches_v5($task,$s,$r))throw new RuntimeException('Media review unavailable.',404);
            $review=vp3_phone_media_review_view_v1($pdo,$owner,$s,$r,$holder,false);
            if($state!=='cancelled')$state=match($review['state']){'approved'=>$task['media_type']===$review['media_type']?'completed':'type_mismatch','retake_requested'=>'retake_requested','retake_expired'=>'retake_expired',default=>'submitted'};
        }catch(RuntimeException $e){if(!in_array($e->getCode(),[403,404,409],true))throw $e;if($state!=='cancelled')$state='media_unavailable';}
    }
    $available=false;$phoneName='Unassigned';
    if($task['device_id']){try{$d=vp3_phone_row_v1($pdo,$owner,$task['device_id']);$phoneName=$d['device_name'];vp3_production_task_grant_v1($pdo,$d,$task);$available=true;}catch(RuntimeException $e){if(!in_array($e->getCode(),[403,404,409],true))throw $e;}}
    $reply=vp3_phone_sql_v1($pdo,"SELECT note FROM vp3_production_events_v1 WHERE owner_user_id=? AND task_id=? AND device_id=? AND assignment_revision=? AND label='owner_reply' ORDER BY revision DESC LIMIT 1",[$owner,$task['id'],$task['device_id']??'',(int)$task['assignment_revision']])->fetchColumn();
    $out=['owner_reply'=>$reply?:'','id'=>$task['id'],'production_title'=>$p['title'],'story_title'=>$story['title']??'','title'=>$task['title'],
        'instructions'=>$task['instructions'],'media_type'=>$task['media_type'],'due_epoch'=>(int)$task['due_epoch'],
        'state'=>$state,'revision'=>(int)$task['revision'],'assignment_revision'=>(int)$task['assignment_revision'],
        'available'=>$available,'overdue'=>(int)$task['due_epoch']>0&&(int)$task['due_epoch']<time()&&!in_array($state,['completed','cancelled','declined'],true),
        'updated_epoch'=>(int)$task['updated_epoch'],'review'=>$review];
    $projectAvailable=(int)$task['project_id']<1||schema_metadata_table_exists($pdo,'video_editor_projects')&&vp3_video_project_row_v1($pdo,$owner,(int)$task['project_id'])!==null;
    if(!$holder)$out+=['project_unavailable'=>!$projectAvailable,'production_id'=>$task['production_id'],'story_id'=>$task['story_id'],'device_id'=>$task['device_id'],'phone_name'=>$phoneName,
        'project_id'=>$projectAvailable?(int)$task['project_id']:0,'has_upload'=>$task['active_submission']!==null,'has_media'=>$task['root_asset_id']!==null];
    return $out;
}

function vp3_production_progress_v1(array $tasks,int $unassigned=0): array
{
    $counts=['total'=>count($tasks)+$unassigned,'unassigned'=>$unassigned,'completed'=>0,'cancelled'=>0,'submitted'=>0,'needs_attention'=>$unassigned];
    foreach($tasks as $t){if($t['state']==='completed')$counts['completed']++;elseif($t['state']==='cancelled')$counts['cancelled']++;
        elseif(in_array($t['state'],['submitted','retake_requested','retake_expired'],true))$counts['submitted']++;
        if($t['state']!=='cancelled'&&($t['overdue']||!empty($t['project_unavailable'])||in_array($t['state'],['declined','retake_requested','retake_expired','media_unavailable','type_mismatch'],true)||!$t['available']&&!in_array($t['state'],['draft','completed'],true)))$counts['needs_attention']++;}
    $counts['required']=$counts['total']-$counts['cancelled'];
    $counts['percent']=$counts['required']?intdiv(100*$counts['completed'],$counts['required']):0;
    return $counts;
}

function vp3_production_detail_v1(PDO $pdo,int $owner,string $id): array
{
    $p=vp3_production_row_v1($pdo,$owner,'production',$id);
    $tasks=[];foreach(vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_production_tasks_v1 WHERE owner_user_id=? AND production_id=? ORDER BY created_epoch,id',[$owner,$id])->fetchAll(PDO::FETCH_ASSOC) as $t)$tasks[]=vp3_production_task_view_v1($pdo,$owner,$t);
    $stories=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_production_stories_v1 WHERE owner_user_id=? AND production_id=? ORDER BY created_epoch,id',[$owner,$id])->fetchAll(PDO::FETCH_ASSOC);
    $unassigned=vp3_story_unassigned_v5($pdo,$owner,$id);
    foreach($stories as &$s){unset($s['owner_user_id']);$s['revision']=(int)$s['revision'];$s['project_id']=(int)$s['project_id'];$s['project_available']=$s['project_id']<1||schema_metadata_table_exists($pdo,'video_editor_projects')&&vp3_video_project_row_v1($pdo,$owner,$s['project_id'])!==null;$s['progress']=vp3_production_progress_v1(array_values(array_filter($tasks,static fn($t)=>$t['story_id']===$s['id'])),$unassigned[$s['id']]??0);}unset($s);
    unset($p['owner_user_id']);$p['revision']=(int)$p['revision'];$p['project_id']=(int)$p['project_id'];$p['project_available']=$p['project_id']<1||schema_metadata_table_exists($pdo,'video_editor_projects')&&vp3_video_project_row_v1($pdo,$owner,$p['project_id'])!==null;
    $events=vp3_phone_sql_v1($pdo,'SELECT e.task_id,e.label,e.note,e.created_epoch FROM vp3_production_events_v1 e JOIN vp3_production_tasks_v1 t ON t.id=e.task_id WHERE e.owner_user_id=? AND t.production_id=? ORDER BY e.created_epoch DESC,e.id DESC LIMIT 50',[$owner,$id])->fetchAll(PDO::FETCH_ASSOC);
    return ['production'=>$p,'stories'=>$stories,'tasks'=>$tasks,'progress'=>vp3_production_progress_v1($tasks,array_sum($unassigned)),'recent_activity'=>$events];
}

function vp3_production_event_v1(PDO $pdo,array $task,string $label,string $note='',?int $mediaMessage=null): void
{
    require_once __DIR__.'/phone-tracking-chat-v1.php';
    if(!$task['device_id'])return;
    $owner=(int)$task['owner_user_id'];$aid=(int)$task['agent_id'];$cid=(int)$task['conversation_id'];
    if(!vp3_phone_camera_scope_v1($pdo,$owner,$aid,$cid))return;
    $id=bin2hex(random_bytes(16));$message=$mediaMessage;
    if(!$message){$answer='Production update · '.str_replace('_',' ',$label).' · '.$task['title'].($note!==''?"\n".$note:'');
        $message=vp3_phone_chat_store_v1($pdo,$owner,$aid,$cid,'',$answer,'production',null,null,$task['id'])['assistant_message_id'];}
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_production_events_v1(id,owner_user_id,task_id,device_id,assignment_revision,revision,label,note,agent_id,conversation_id,message_id,announced,created_epoch) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$id,$owner,$task['id'],$task['device_id'],(int)$task['assignment_revision'],(int)$task['revision'],$label,$note,$aid,$cid,$message,(int)($mediaMessage!==null),time()]);
    if(!$mediaMessage&&!in_array($label,['assigned','cancelled','owner_reply'],true))vp3_phone_owner_activity_notice_v1($pdo,$owner,$task['device_id'],'response','capture:'.$id,
        'chat.php?agent='.($aid?:'system').'&conversation_id='.$cid.'&message_id='.$message,time());
}

function vp3_production_push_v1(PDO $pdo,array $task): void
{
    if(!$task['device_id'])return;
    $d=vp3_phone_row_v1($pdo,(int)$task['owner_user_id'],$task['device_id']);
    $source=['type'=>'capture_task','id'=>$task['id'],'revision'=>(int)$task['revision'],'expires_epoch'=>time()+86400];
    if(vp3_phone_push_source_target_v1($pdo,$d,$source,time())!==null)vp3_phone_push_event_enqueue_v1($pdo,$d,$source,time());
}

function vp3_production_task_cancel_v1(PDO $pdo,array $task): void
{
    $owner=(int)$task['owner_user_id'];
    $uploads=vp3_phone_sql_v1($pdo,"SELECT submission_id FROM vp3_production_uploads_v1 WHERE task_id=? AND state='active'",[$task['id']])->fetchAll(PDO::FETCH_COLUMN);
    foreach($uploads as $upload){vp3_production_discard_v1($pdo,$owner,$upload);vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_media_chunks_v1 WHERE submission_id=?',[$upload]);vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_media_submissions_v1 WHERE id=? AND asset_id IS NULL',[$upload]);}
    if((int)$task['root_asset_id']>0){$requests=vp3_phone_sql_v1($pdo,"SELECT q.* FROM vp3_phone_media_retakes_v1 q JOIN vp3_phone_media_reviews_v1 r ON r.asset_id=q.asset_id WHERE q.owner_user_id=? AND r.root_asset_id=? AND q.state='pending'",[$owner,(int)$task['root_asset_id']])->fetchAll(PDO::FETCH_ASSOC);foreach($requests as $request){vp3_phone_media_retake_cancel_v1($pdo,$owner,$request);vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_media_reviews_v1 SET state='reviewed',revision=revision+1,updated_epoch=? WHERE owner_user_id=? AND asset_id=? AND state='retake_requested'",[time(),$owner,(int)$request['asset_id']]);}}
    vp3_phone_sql_v1($pdo,"UPDATE vp3_production_tasks_v1 SET state='cancelled',active_submission=NULL,revision=revision+1,updated_epoch=? WHERE id=? AND owner_user_id=?",[time(),$task['id'],$owner]);
}

/** One account lock serializes editor/holder/owner changes. Nonces preserve operation meaning. */
function vp3_production_owner_v1(PDO $pdo,int $owner,string $action,array $input,callable $authority): array
{
    if ($action==='shot_pickup_chunk') return vp3_pickup_chunk_v1($pdo,$owner,$input,$authority);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$action,$input,$authority):array{
        vp3_phone_account_v1($pdo,$owner,true);$authority();vp3_production_need_v1($pdo);
        $perform=static function(string $action,array $input) use($pdo,$owner):array {
        if($action==='list'){
            if(array_diff(array_keys($input),['after']))throw new RuntimeException('Invalid production page.',422);
            $after=$input['after']??'';if($after!=='')vp3_phone_camera_id_v1($after);
            $cursor=$after!==''?vp3_production_row_v1($pdo,$owner,'production',$after):null;
            $rows=vp3_phone_sql_v1($pdo,'SELECT id,title,state,revision FROM vp3_productions_v1 WHERE owner_user_id=?'.($cursor?' AND (created_epoch<? OR (created_epoch=? AND id<?))':'').' ORDER BY created_epoch DESC,id DESC LIMIT 31',[$owner,...($cursor?[(int)$cursor['created_epoch'],(int)$cursor['created_epoch'],$after]:[])])->fetchAll(PDO::FETCH_ASSOC);
            $more=count($rows)>30;$rows=array_slice($rows,0,30);return ['productions'=>$rows,'next'=>$more?end($rows)['id']:''];
        }
        if($action==='detail'){
            if(array_keys($input)!==['id'])throw new RuntimeException('Choose a production.',422);
            return vp3_production_detail_v1($pdo,$owner,vp3_phone_camera_id_v1($input['id']));
        }
        if($action==='choices'){
            if($input!==[])throw new RuntimeException('Invalid production choices.',422);
            $projects=schema_metadata_table_exists($pdo,'video_editor_projects')?vp3_phone_sql_v1($pdo,'SELECT id,title FROM video_editor_projects WHERE user_id=? ORDER BY updated_at DESC,id DESC LIMIT 100',[$owner])->fetchAll(PDO::FETCH_ASSOC):[];
            $phones=[];foreach(vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND device_status='approved' AND expires_at>? ORDER BY device_name,id LIMIT 100",[$owner,time()])->fetchAll(PDO::FETCH_ASSOC) as $d){$thread=vp3_phone_media_review_thread_v1($pdo,$d);$editor=vp3_phone_editor_view_v1($pdo,$d);$phones[]=['id'=>$d['id'],'name'=>$d['device_name'],'ready'=>$editor['enabled']&&($thread===null||vp3_phone_camera_scope_v1($pdo,$owner,(int)$thread['agent_id'],(int)$thread['conversation_id']))];}
            return ['projects'=>$projects,'phones'=>$phones];
        }
        $fields=match($action){
            'production_save'=>['title','brief','project_id'],'story_save'=>['production_id','title','brief','project_id'],
            'task_save'=>['production_id','story_id','title','instructions','media_type','due_epoch'],
            'task_assign'=>['device_id'],'task_reply'=>['note'],'task_cancel','production_archive','production_restore'=>[],default=>throw new RuntimeException('Unknown production action.',422)};
        if(array_diff(array_keys($input),['id','operation_id','expected_revision',...$fields])||array_diff(['id','operation_id','expected_revision',...$fields],array_keys($input))
            ||!is_int($input['expected_revision'])||$input['expected_revision']<0)throw new RuntimeException('Invalid production fields.',422);
        $id=vp3_phone_camera_id_v1($input['id']);$op=vp3_phone_camera_id_v1($input['operation_id']);$sig=hash('sha256',json_encode([$action,$input],JSON_THROW_ON_ERROR));
        $old=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_production_operations_v1 WHERE operation_id=?',[$op])->fetch(PDO::FETCH_ASSOC);
        if($old){if((int)$old['owner_user_id']!==$owner||$old['actor']!=='owner'||!hash_equals($old['signature'],$sig))throw new RuntimeException('Production operation changed.',409);return ['id'=>$id,'replayed'=>true];}
        $kind=str_starts_with($action,'production_')?'production':(str_starts_with($action,'story_')?'story':'task');
        $table=match($kind){'production'=>'vp3_productions_v1','story'=>'vp3_production_stories_v1','task'=>'vp3_production_tasks_v1'};
        $row=vp3_phone_sql_v1($pdo,'SELECT * FROM '.$table.' WHERE id=?',[$id])->fetch(PDO::FETCH_ASSOC);
        if($row&&(int)$row['owner_user_id']!==$owner)throw new RuntimeException('Production record unavailable.',404);
        if((int)($row['revision']??0)!==$input['expected_revision'])throw new RuntimeException('This production record changed. Refresh before saving.',409);
        if(!$row&&!str_ends_with($action,'_save'))throw new RuntimeException('Production record unavailable.',404);
        $now=time();
        if(str_ends_with($action,'_save')){
            $title=vp3_production_text_v1($input['title'],190,true);
            if($kind==='production'){
                $brief=vp3_production_text_v1($input['brief'],2000);$project=vp3_production_project_v1($pdo,$owner,$input['project_id']);
                if($row&&$row['state']!=='active')throw new RuntimeException('Restore this production before editing it.',409);
                if($row)vp3_phone_sql_v1($pdo,'UPDATE vp3_productions_v1 SET title=?,brief=?,project_id=?,revision=revision+1,updated_epoch=? WHERE id=?',[$title,$brief,$project,$now,$id]);
                else{if((int)vp3_phone_sql_v1($pdo,'SELECT COUNT(*) FROM vp3_productions_v1 WHERE owner_user_id=?',[$owner])->fetchColumn()>=200)throw new RuntimeException('Production limit reached.',429);vp3_phone_sql_v1($pdo,"INSERT INTO vp3_productions_v1 VALUES(?,?,?,?,?,'active',1,?,?)",[$id,$owner,$title,$brief,$project,$now,$now]);}
            }else{
                $pid=vp3_phone_camera_id_v1($input['production_id']);$p=vp3_production_row_v1($pdo,$owner,'production',$pid);
                if($p['state']!=='active'||$row&&$row['production_id']!==$pid)throw new RuntimeException('Production changed or archived.',409);
                $cap=$kind==='story'?50:100;
                if(!$row&&(int)vp3_phone_sql_v1($pdo,'SELECT COUNT(*) FROM '.$table.' WHERE owner_user_id=? AND production_id=?',[$owner,$pid])->fetchColumn()>=$cap)throw new RuntimeException('This production reached its story or task limit.',429);
                if($kind==='story'){
                    $brief=vp3_production_text_v1($input['brief'],2000);$project=vp3_production_project_v1($pdo,$owner,$input['project_id']);
                    if($row)vp3_phone_sql_v1($pdo,'UPDATE vp3_production_stories_v1 SET title=?,brief=?,project_id=?,revision=revision+1,updated_epoch=? WHERE id=?',[$title,$brief,$project,$now,$id]);
                    else vp3_phone_sql_v1($pdo,'INSERT INTO vp3_production_stories_v1 VALUES(?,?,?,?,?,?,1,?,?)',[$id,$owner,$pid,$title,$brief,$project,$now,$now]);
                }else{
                    if($row&&!in_array($row['state'],['draft','declined'],true))throw new RuntimeException('Cancel an assigned task before creating revised instructions.',409);
                    $sid=$input['story_id'];if($sid!==null){$s=vp3_production_row_v1($pdo,$owner,'story',vp3_phone_camera_id_v1($sid));if($s['production_id']!==$pid)throw new RuntimeException('Story belongs to another production.',422);}
                    $note=vp3_production_text_v1($input['instructions'],2000,true);$type=$input['media_type'];$due=$input['due_epoch'];
                    if(!in_array($type,['photo','video'],true)||!is_int($due)||$due<0||$due>4102444800)throw new RuntimeException('Choose photo/video and a valid deadline.',422);
                    if($row)vp3_phone_sql_v1($pdo,"UPDATE vp3_production_tasks_v1 SET title=?,instructions=?,story_id=?,media_type=?,due_epoch=?,state='draft',revision=revision+1,updated_epoch=? WHERE id=?",[$title,$note,$sid,$type,$due,$now,$id]);
                    else vp3_phone_sql_v1($pdo,"INSERT INTO vp3_production_tasks_v1(id,owner_user_id,production_id,story_id,title,instructions,media_type,due_epoch,state,revision,assignment_revision,credential_hash,editor_revision,agent_id,conversation_id,created_epoch,updated_epoch) VALUES(?,?,?,?,?,?,?,?,'draft',1,0,'',0,0,0,?,?)",[$id,$owner,$pid,$sid,$title,$note,$type,$due,$now,$now]);
                }
            }
        }elseif($action==='task_assign'){
            $p=vp3_production_row_v1($pdo,$owner,'production',$row['production_id']);
            if($p['state']!=='active'||!in_array($row['state'],['draft','declined'],true)||$row['root_asset_id']!==null||$row['active_submission']!==null)throw new RuntimeException('This task cannot be reassigned. Cancel it and create a new task.',409);
            $d=vp3_phone_row_v1($pdo,$owner,vp3_phone_camera_id_v1($input['device_id']));$editor=vp3_phone_editor_view_v1($pdo,$d);$thread=vp3_phone_media_review_thread_v1($pdo,$d);
            if(!$editor['enabled'])throw new RuntimeException('Enable Editor uploads for this phone before assigning.',409);
            if(!$thread){require_once __DIR__.'/paired-phone-agent-v1.php';$thread=vp3_paired_phone_thread_v1($pdo,$d);}
            if(!vp3_phone_camera_scope_v1($pdo,$owner,(int)$thread['agent_id'],(int)$thread['conversation_id']))throw new RuntimeException('Private phone conversation changed.',409);
            $s=$row['story_id']?vp3_production_row_v1($pdo,$owner,'story',$row['story_id']):null;
            $project=vp3_production_project_v1($pdo,$owner,(int)($s['project_id']??$p['project_id']??0));
            vp3_phone_sql_v1($pdo,"UPDATE vp3_production_tasks_v1 SET state='assigned',revision=revision+1,assignment_revision=assignment_revision+1,device_id=?,credential_hash=?,editor_revision=?,agent_id=?,conversation_id=?,project_id=?,updated_epoch=? WHERE id=?",[$d['id'],$d['token_hash'],$editor['revision'],(int)$thread['agent_id'],(int)$thread['conversation_id'],$project,$now,$id]);
            $task=vp3_production_row_v1($pdo,$owner,'task',$id);vp3_production_event_v1($pdo,$task,'assigned');vp3_production_push_v1($pdo,$task);
        }elseif($action==='task_reply'){
            if(in_array($row['state'],['draft','cancelled'],true))throw new RuntimeException('Choose a current assigned task before replying.',409);
            $d=vp3_phone_row_v1($pdo,$owner,$row['device_id']);vp3_production_task_grant_v1($pdo,$d,$row);$note=vp3_production_text_v1($input['note'],1000,true);
            vp3_phone_sql_v1($pdo,'UPDATE vp3_production_tasks_v1 SET revision=revision+1,updated_epoch=? WHERE id=?',[$now,$id]);$task=vp3_production_row_v1($pdo,$owner,'task',$id);vp3_production_event_v1($pdo,$task,'owner_reply',$note);vp3_production_push_v1($pdo,$task);
        }elseif($action==='task_cancel'){
            if($row['state']==='cancelled')throw new RuntimeException('Task already cancelled.',409);
            vp3_production_task_cancel_v1($pdo,$row);$task=vp3_production_row_v1($pdo,$owner,'task',$id);vp3_production_event_v1($pdo,$task,'cancelled');vp3_production_push_v1($pdo,$task);
        }elseif($action==='production_archive'){
            if($row['state']!=='active')throw new RuntimeException('Production already archived.',409);
            foreach(vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_production_tasks_v1 WHERE owner_user_id=? AND production_id=? AND state<>'cancelled'",[$owner,$id])->fetchAll(PDO::FETCH_ASSOC) as $task){if(vp3_production_task_view_v1($pdo,$owner,$task)['state']==='completed')continue;vp3_production_task_cancel_v1($pdo,$task);vp3_production_event_v1($pdo,vp3_production_row_v1($pdo,$owner,'task',$task['id']),'cancelled','Production archived.');vp3_production_push_v1($pdo,vp3_production_row_v1($pdo,$owner,'task',$task['id']));}
            vp3_phone_sql_v1($pdo,"UPDATE vp3_productions_v1 SET state='archived',revision=revision+1,updated_epoch=? WHERE id=?",[$now,$id]);
            if (vp3_desk_tasks_ready_v1($pdo)) {
                vp3_phone_sql_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET revision=revision+1,updated_epoch=? WHERE production_id=? AND id IN (SELECT node_id FROM vp3_desk_tasks_v1 WHERE reminder_epoch>0 AND reminded_epoch=0)',[$now,$id]);
                vp3_phone_sql_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET reminder_epoch=0 WHERE reminder_epoch>0 AND reminded_epoch=0 AND node_id IN (SELECT id FROM vp3_desk_nodes_v1 WHERE production_id=?)',[$id]);
            }
        }else vp3_phone_sql_v1($pdo,"UPDATE vp3_productions_v1 SET state='active',revision=revision+1,updated_epoch=? WHERE id=?",[$now,$id]);
        vp3_phone_sql_v1($pdo,'INSERT INTO vp3_production_operations_v1 VALUES(?,?,?,?,?,?,?)',[$op,$owner,'owner',$sig,$id,$action,$now]);
        return ['id'=>$id,'replayed'=>false];
        };
        if ($action === 'shot_history_read' || $action === 'shot_history_select') return vp3_shot_history_v1($pdo,$owner,$input,$action==='shot_history_select');
        if ($action === 'shot_pickup_choose') return vp3_pickup_choose_v1($pdo,$owner,$input);
        if ($action === 'shot_match_read' || $action === 'shot_match_save') return vp3_shot_match_v1($pdo, $owner, $input, $action === 'shot_match_save');
        if (in_array($action,['shot_list_read','shot_list_save','shot_list_send'],true)) return vp3_story_shot_action_v1($pdo,$owner,$action,$input,$perform);
        if ($action!=='shot_assign') return $perform($action,$input);
        $fields=['id','operation_id','production_id','story_id','title','instructions','media_type','device_id'];
        if (array_diff(array_keys($input),$fields)||array_diff($fields,array_keys($input))) throw new RuntimeException('Choose the shot, story and phone.',422);
        $id=vp3_phone_camera_id_v1($input['id']);$op=vp3_phone_camera_id_v1($input['operation_id']);
        $p=vp3_production_row_v1($pdo,$owner,'production',vp3_phone_camera_id_v1($input['production_id']));
        if ($p['state']!=='active') throw new RuntimeException('This production is archived.',409);
        $device=vp3_phone_row_v1($pdo,$owner,vp3_phone_camera_id_v1($input['device_id']));
        if (!vp3_phone_editor_view_v1($pdo,$device)['enabled']) throw new RuntimeException('Enable Editor uploads for this phone before assigning.',409);
        // Save and assign the exact shot in a single native transaction. A failed phone handoff leaves no draft or notice.
        $perform('task_save',['id'=>$id,'expected_revision'=>0,'operation_id'=>substr(hash('sha256','shot-save:'.$op),0,32),
            'production_id'=>$p['id'],'story_id'=>$input['story_id'],'title'=>$input['title'],'instructions'=>$input['instructions'],'media_type'=>$input['media_type'],'due_epoch'=>0]);
        return $perform('task_assign',['id'=>$id,'expected_revision'=>1,'operation_id'=>substr(hash('sha256','shot-assign:'.$op),0,32),'device_id'=>$device['id']]);
    });
}

function vp3_production_holder_v1(PDO $pdo,string $token,string $action,array $input): array
{
    $read=$action==='production_tasks';$exact=$action==='production_task_read';$fields=$read?['device_id','generation','before']:($exact?['device_id','generation','task_id']:['device_id','generation','task_id','operation_id','expected_revision','note']);
    if(array_diff(array_keys($input),$fields)||array_diff($read?['device_id','generation']:$fields,array_keys($input)))throw new RuntimeException('Invalid capture assignment fields.',422);
    $hint=vp3_phone_record_device_hint_v1($pdo,$token);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$hint,$input,$action,$read,$exact):array{
        $owner=(int)$hint['owner_user_id'];vp3_phone_account_v1($pdo,$owner,true);vp3_production_need_v1($pdo);$d=vp3_phone_row_v1($pdo,$owner,$hint['id']);
        if(($input['device_id']??null)!==$d['id']||!hash_equals($d['token_hash'],$hint['token_hash'])||$d['device_status']!=='approved'||(int)$d['expires_at']<=time())throw new RuntimeException('Phone unavailable.',403);
        vp3_phone_generation_v1($d,$input);
        if(!vp3_phone_editor_view_v1($pdo,$d)['enabled'])throw new RuntimeException('Editor uploads are disabled for this phone.',403);
        if($read){$before=$input['before']??'';if($before!=='')vp3_phone_camera_id_v1($before);
            $cursor=$before!==''?vp3_production_row_v1($pdo,$owner,'task',$before):null;if($cursor&&($cursor['device_id']!==$d['id']||!hash_equals($cursor['credential_hash'],$d['token_hash'])))throw new RuntimeException('Capture assignment page unavailable.',404);
            $rows=vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_production_tasks_v1 WHERE owner_user_id=? AND device_id=? AND credential_hash=? AND state<>'draft'".($cursor?' AND (created_epoch<? OR (created_epoch=? AND id<?))':'')." ORDER BY created_epoch DESC,id DESC LIMIT 31",[$owner,$d['id'],$d['token_hash'],...($cursor?[(int)$cursor['created_epoch'],(int)$cursor['created_epoch'],$before]:[])])->fetchAll(PDO::FETCH_ASSOC);$more=count($rows)>30;$rows=array_slice($rows,0,30);$out=[];
            foreach($rows as $t)try{vp3_production_task_grant_v1($pdo,$d,$t,false);$out[]=vp3_production_task_view_v1($pdo,$owner,$t,true);}catch(RuntimeException $e){if(!in_array($e->getCode(),[403,404,409],true))throw $e;}return ['tasks'=>$out,'next'=>$more?end($rows)['id']:''];}
        if($exact){$task=vp3_production_row_v1($pdo,$owner,'task',vp3_phone_camera_id_v1($input['task_id']));vp3_production_task_grant_v1($pdo,$d,$task,false);if($task['state']==='draft')throw new RuntimeException('Capture assignment unavailable.',404);return ['task'=>vp3_production_task_view_v1($pdo,$owner,$task,true)];}
        if(!in_array($action,['production_accept','production_decline','production_question'],true)||!is_int($input['expected_revision'])||$input['expected_revision']<1)throw new RuntimeException('Choose a current capture assignment.',422);
        $task=vp3_production_row_v1($pdo,$owner,'task',vp3_phone_camera_id_v1($input['task_id']));vp3_production_task_grant_v1($pdo,$d,$task);
        $note=vp3_production_text_v1($input['note'],1000,$action!=='production_accept');$op=vp3_phone_camera_id_v1($input['operation_id']);$sig=hash('sha256',json_encode([$action,$input],JSON_THROW_ON_ERROR));$actor='phone:'.$d['token_hash'];
        $event=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_production_operations_v1 WHERE operation_id=?',[$op])->fetch(PDO::FETCH_ASSOC);
        if($event){if((int)$event['owner_user_id']!==$owner||$event['actor']!==$actor||!hash_equals($event['signature'],$sig))throw new RuntimeException('Capture response changed.',409);return ['task'=>vp3_production_task_view_v1($pdo,$owner,$task,true),'replayed'=>true];}
        if((int)$task['revision']!==$input['expected_revision']||!in_array($task['state'],['assigned','accepted'],true)||$task['active_submission']!==null)throw new RuntimeException('Capture assignment changed. Refresh before responding.',409);
        $next=match($action){'production_accept'=>'accepted','production_decline'=>'declined',default=>$task['state']};
        vp3_phone_sql_v1($pdo,'UPDATE vp3_production_tasks_v1 SET state=?,revision=revision+1,updated_epoch=? WHERE id=?',[$next,time(),$task['id']]);$task=vp3_production_row_v1($pdo,$owner,'task',$task['id']);
        vp3_production_event_v1($pdo,$task,$action==='production_question'?'question':$next,$note);
        vp3_phone_sql_v1($pdo,'INSERT INTO vp3_production_operations_v1 VALUES(?,?,?,?,?,?,?)',[$op,$owner,$actor,$sig,$task['id'],$action,time()]);
        return ['task'=>vp3_production_task_view_v1($pdo,$owner,$task,true),'replayed'=>false];
    });
}

/** A discarded assignment identity cannot be relabelled as an ordinary upload. */
function vp3_production_upload_binding_v1(PDO $pdo,int $owner,string $submission,?string $ref): void
{
    if(!vp3_production_ready_v1($pdo))return;
    $binding=vp3_phone_sql_v1($pdo,'SELECT u.task_id,u.state,t.owner_user_id FROM vp3_production_uploads_v1 u JOIN vp3_production_tasks_v1 t ON t.id=u.task_id WHERE u.submission_id=?',[$submission])->fetch(PDO::FETCH_ASSOC);
    if($binding&&((int)$binding['owner_user_id']!==$owner||$binding['task_id']!==$ref||$binding['state']==='discarded'))throw new RuntimeException('Capture upload identity was discarded or changed.',409);
}

/** Native upload hook. A per-assignment version prevents reusing a declined/reassigned task. */
function vp3_production_upload_grant_v1(PDO $pdo,array $d,string $ref,int $version,string $submission,string $type,bool $bind): array
{
    vp3_production_need_v1($pdo);$task=vp3_production_row_v1($pdo,(int)$d['owner_user_id'],'task',$ref);vp3_production_task_grant_v1($pdo,$d,$task);
    if($type!==$task['media_type']||$version!==(int)$task['assignment_revision'])throw new RuntimeException('Capture assignment or media type changed.',409);
    $attempt=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_production_uploads_v1 WHERE submission_id=?',[$submission])->fetch(PDO::FETCH_ASSOC);
    if($attempt&&($attempt['task_id']!==$ref||$attempt['state']==='discarded'))throw new RuntimeException('Capture upload was discarded or changed.',409);
    if($attempt&&$attempt['state']==='completed')return $task;
    if($task['state']!=='accepted'||$task['root_asset_id']!==null||$task['active_submission']!==null&&$task['active_submission']!==$submission)throw new RuntimeException('Accept this assignment before uploading, or review its current take.',409);
    if($bind){if(!$attempt&&(int)vp3_phone_sql_v1($pdo,'SELECT COUNT(*) FROM vp3_production_uploads_v1 WHERE task_id=?',[$ref])->fetchColumn()>=20)throw new RuntimeException('Capture upload attempt limit reached. Ask the owner for a new task.',429);
        if(!$attempt)vp3_phone_sql_v1($pdo,"INSERT INTO vp3_production_uploads_v1 VALUES(?,?,'active')",[$submission,$ref]);vp3_phone_sql_v1($pdo,'UPDATE vp3_production_tasks_v1 SET active_submission=? WHERE id=?',[$submission,$ref]);}
    return $task;
}

function vp3_production_upload_intent_v1(PDO $pdo,array $task,string $submission): void
{vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_project_deliveries_v1(submission_id,owner_user_id,route_revision,project_id,auto_add,state,reason) VALUES(?,?,?,?,0,'pending','')",[$submission,(int)$task['owner_user_id'],(int)$task['assignment_revision'],$task['project_id']]);}

function vp3_production_publish_v1(PDO $pdo,int $owner,string $submission): ?array
{
    if(!vp3_production_ready_v1($pdo))return null;
    $t=vp3_phone_sql_v1($pdo,'SELECT t.* FROM vp3_production_uploads_v1 u JOIN vp3_production_tasks_v1 t ON t.id=u.task_id WHERE u.submission_id=? AND t.owner_user_id=?',[$submission,$owner])->fetch(PDO::FETCH_ASSOC);if(!$t)return null;
    $state='library';$reason='';if((int)$t['project_id']>0){$state=vp3_video_project_row_v1($pdo,$owner,(int)$t['project_id'],true)?'project_media':'needs_review';if($state==='needs_review')$reason='project_unavailable';}
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_project_deliveries_v1 SET state=?,reason=? WHERE submission_id=? AND owner_user_id=?',[$state,$reason,$submission,$owner]);return vp3_phone_project_delivery_v1($pdo,$owner,$submission);
}

function vp3_production_retake_guard_v1(PDO $pdo,array $d,int $root): void
{
    if(!vp3_production_ready_v1($pdo))return;
    $t=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_production_tasks_v1 WHERE owner_user_id=? AND root_asset_id=?',[(int)$d['owner_user_id'],$root])->fetch(PDO::FETCH_ASSOC);
    if($t)vp3_production_task_grant_v1($pdo,$d,$t);
}

function vp3_production_complete_v1(PDO $pdo,array $d,string $submission,int $asset): void
{
    if(!vp3_production_ready_v1($pdo))return;$owner=(int)$d['owner_user_id'];
    $r=vp3_phone_media_review_row_v1($pdo,$owner,$asset);if(!$r)return;
    $t=vp3_phone_sql_v1($pdo,'SELECT t.* FROM vp3_production_tasks_v1 t LEFT JOIN vp3_production_uploads_v1 u ON u.task_id=t.id AND u.submission_id=? WHERE t.owner_user_id=? AND (u.task_id IS NOT NULL OR t.root_asset_id=?)',[$submission,$owner,(int)$r['root_asset_id']])->fetch(PDO::FETCH_ASSOC);if(!$t)return;
    vp3_phone_sql_v1($pdo,"UPDATE vp3_production_tasks_v1 SET root_asset_id=?,latest_asset_id=?,state='submitted',active_submission=NULL,revision=revision+1,updated_epoch=? WHERE id=?",[(int)$r['root_asset_id'],$asset,time(),$t['id']]);
    vp3_phone_sql_v1($pdo,"UPDATE vp3_production_uploads_v1 SET state='completed' WHERE submission_id=?",[$submission]);
    $s=vp3_phone_media_review_source_v1($pdo,$owner,$asset);vp3_production_event_v1($pdo,vp3_production_row_v1($pdo,$owner,'task',$t['id']),'submitted','',(int)$s['receipt_id']);
}

function vp3_production_discard_v1(PDO $pdo,int $owner,string $submission): void
{
    if(!vp3_production_ready_v1($pdo))return;
    $t=vp3_phone_sql_v1($pdo,"SELECT t.* FROM vp3_production_uploads_v1 u JOIN vp3_production_tasks_v1 t ON t.id=u.task_id WHERE u.submission_id=? AND t.owner_user_id=? AND u.state='active'",[$submission,$owner])->fetch(PDO::FETCH_ASSOC);if(!$t)return;
    vp3_phone_sql_v1($pdo,"UPDATE vp3_production_uploads_v1 SET state='discarded' WHERE submission_id=?",[$submission]);
    vp3_phone_sql_v1($pdo,'UPDATE vp3_production_tasks_v1 SET active_submission=NULL WHERE id=? AND active_submission=?',[$t['id'],$submission]);
}

function vp3_production_announcements_v1(PDO $pdo,int $owner,int $aid,int $cid,bool $claim): array
{
    if(!vp3_production_ready_v1($pdo))return [];
    $rows=vp3_phone_sql_v1($pdo,"SELECT e.*,t.answer FROM vp3_production_events_v1 e JOIN vp3_phone_chat_turns_v1 t ON t.assistant_message_id=e.message_id AND t.owner_user_id=e.owner_user_id AND t.agent_id=e.agent_id AND t.conversation_id=e.conversation_id AND t.map_link='production' AND t.map_device_id=e.task_id WHERE e.owner_user_id=? AND e.agent_id=? AND e.conversation_id=? AND e.announced=0 ORDER BY e.message_id LIMIT 10",[$owner,$aid,$cid])->fetchAll(PDO::FETCH_ASSOC);
    if(!$claim)return $rows;$out=[];
    foreach($rows as $r){$out[]=['message_id'=>(int)$r['message_id'],'owner_user_id'=>$owner,'agent_id'=>$aid,'conversation_id'=>$cid,'speech'=>$r['answer'],'priority'=>'high','specialist'=>'video','coordinator'=>'top_of_mind','signal_key'=>'production:'.$r['id'],'actions'=>vp3_phone_chat_actions_v1('production',$aid,$cid,$r['task_id'])];vp3_phone_sql_v1($pdo,'UPDATE vp3_production_events_v1 SET announced=1 WHERE id=?',[$r['id']]);}
    return $out;
}
