<?php
declare(strict_types=1);
require_once __DIR__.'/production-workspace-v1.php';
require_once __DIR__.'/phone-agent-workspace-v1.php';
require_once __DIR__.'/production-desk-schema-v1.php';
require_once __DIR__.'/production-desk-sources-v1.php';
require_once __DIR__.'/production-desk-tasks-v1.php';
require_once __DIR__.'/production-task-queue-v1.php';
require_once __DIR__.'/production-story-readiness-v1.php';
require_once __DIR__.'/production-desk-video-v1.php';
require_once __DIR__.'/production-video-revisions-v1.php';
require_once __DIR__.'/production-video-review-work-v1.php';
require_once __DIR__.'/production-specialist-v1.php';

const VP3_DESK_KINDS_V1 = ['series','story','knowledge_folder','knowledge_item','media','music','playlist','youtube','email','email_filter','canvas','task','task_list','contact','scheduled_call'];

/** A request must see grants committed while it waited for another desk writer.
 * SET TRANSACTION applies to this transaction only; other VP3 coordinators retain
 * their native isolation. Entry points never join an unknown caller snapshot.
 */
function vp3_desk_transaction_v1(PDO $pdo, callable $work): array
{
    if (vp3_phone_transaction_active_v1($pdo)) throw new LogicException('Open desk actions outside an existing transaction.');
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    return vp3_phone_transaction_v1($pdo,$work);
}
function vp3_desk_q_v1(PDO $pdo, string $sql, array $args=[]): PDOStatement
{
    $q=$pdo->prepare($sql); $q->execute($args); return $q;
}
function vp3_desk_id_v1(mixed $id): string
{
    if (!is_string($id)||!preg_match('/\A[a-f0-9]{32}\z/D',$id)) throw new RuntimeException('Choose a saved desk item.',422);
    return $id;
}
function vp3_desk_int_v1(mixed $v, int $min=0, int $max=PHP_INT_MAX): int
{
    if (!is_int($v)||$v<$min||$v>$max) throw new RuntimeException('Enter a valid revision or position.',422);
    return $v;
}
function vp3_desk_bool_v1(mixed $v): bool
{
    if (!is_bool($v)) throw new RuntimeException('Choose an explicit sharing setting.',422);
    return $v;
}
function vp3_desk_user_v1(PDO $pdo, int $id): array
{
    $u=vp3_desk_q_v1($pdo,'SELECT * FROM users WHERE id=?',[$id])->fetch(PDO::FETCH_ASSOC);
    if (!$u || !(int)$u['is_active'] || (function_exists('has_permission')&&(!has_permission('account.access',$u)||!has_permission('chat.access',$u))))
        throw new RuntimeException('Production account access is unavailable.',403);
    return $u;
}
/** Production row serializes membership, content, leases and layout writes. */
function vp3_desk_scope_v1(PDO $pdo, int $actor, string $pid, bool $lock=false): array
{
    $p=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_productions_v1 WHERE id=?'.($lock?vp3_phone_lock_v1($pdo):''),[$pid])->fetch(PDO::FETCH_ASSOC);
    if (!$p) throw new RuntimeException('Production unavailable.',404);
    vp3_desk_user_v1($pdo,$actor); vp3_desk_user_v1($pdo,(int)$p['owner_user_id']);
    $role=(int)$p['owner_user_id']===$actor?'owner':vp3_desk_q_v1($pdo,'SELECT role FROM vp3_production_members_v1 WHERE production_id=? AND user_id=?',[$pid,$actor])->fetchColumn();
    if (!in_array($role,['owner','producer','editor','contributor','viewer'],true)) throw new RuntimeException('Production unavailable.',404);
    return ['production'=>$p,'actor'=>$actor,'role'=>$role,'write'=>in_array($role,['owner','producer','editor','contributor'],true)];
}
function vp3_desk_row_v1(PDO $pdo, array $scope, string $table, string $id): array
{
    if (!in_array($table,['nodes','edges'],true)) throw new LogicException('Unknown desk record.');
    $r=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_'.$table.'_v1 WHERE production_id=? AND id=?',[$scope['production']['id'],$id])->fetch(PDO::FETCH_ASSOC);
    return $r?:throw new RuntimeException('Desk item unavailable.',404);
}
function vp3_desk_revision_v1(array $r, mixed $rev): void
{
    if (vp3_desk_int_v1($rev)!==(int)$r['revision']) throw new RuntimeException('This item changed. Refresh before saving.',409);
}
function vp3_desk_event_v1(PDO $pdo, array $s, string $label, string $target): string
{
    $event_number=1+(int)vp3_desk_q_v1($pdo,'SELECT MAX(event_number) FROM vp3_desk_activity_v1 WHERE production_id=?',[$s['production']['id']])->fetchColumn();
    $id=bin2hex(random_bytes(16));
    vp3_desk_q_v1($pdo,'INSERT INTO vp3_desk_activity_v1(id,production_id,user_id,label,target_id,event_number,created_epoch) VALUES(?,?,?,?,?,?,?)',
        [$id,$s['production']['id'],$s['actor'],$label,$target,$event_number,time()]);
    return $id;
}
function vp3_desk_parent_v1(PDO $pdo, array $s, ?string $parent, string $child): void
{
    $seen=[$child=>true];
    for ($i=0;$parent!==null;$i++) {
        if ($i>=100||isset($seen[$parent])) throw new RuntimeException('A folder cannot contain itself or its ancestors.',422);
        $seen[$parent]=true; $r=vp3_desk_row_v1($pdo,$s,'nodes',vp3_desk_id_v1($parent));
        if ((int)$r['deleted']||!in_array($r['kind'],['series','story','knowledge_folder'],true)||!vp3_desk_node_visible_v1($pdo,$s,$r))
            throw new RuntimeException('Choose a shared folder, series or story on this desk.',422);
        $parent=$r['folder_id'];
    }
}
/** A removed contributor cannot keep sharing private sources into a team. */
function vp3_desk_contributor_v1(PDO $pdo, array $s, array $n): bool
{
    $id=(int)$n['contributor_id'];
    if (isset($s['read_contributors'][$id])) return $s['read_contributors'][$id];
    try { vp3_desk_scope_v1($pdo,$id,$s['production']['id']); return true; }
    catch (RuntimeException $e) { if ($e instanceof PDOException||!in_array($e->getCode(),[403,404],true)) throw $e; return false; }
}
function vp3_desk_node_visible_v1(PDO $pdo, array $s, array $n): bool
{
    if ($n['kind']==='production_task'&&$s['role']!=='owner'&&vp3_desk_video_review_work_row_v1($pdo,$n['id'],true)) return false;
    return !(int)$n['deleted'] && ((int)$n['contributor_id']===$s['actor'] || ((int)$n['shared']&&vp3_desk_contributor_v1($pdo,$s,$n)));
}
function vp3_desk_node_view_v1(PDO $pdo, array $s, array $n): array
{
    $mine=(int)$n['contributor_id']===$s['actor']; $visible=vp3_desk_node_visible_v1($pdo,$s,$n);
    $source=$visible?vp3_desk_source_safe_v1($pdo,$s,$n):['available'=>false,'reason'=>'private_contribution'];
    $available=$source['available'];
    $out=['id'=>$n['id'],'kind'=>$n['kind'],'revision'=>(int)$n['revision'],'contributor_id'=>(int)$n['contributor_id'],
        'mine'=>$mine,'shared'=>(bool)$n['shared'],'restricted'=>!$visible,'folder_id'=>$visible?$n['folder_id']:null,
        'can_delete'=>$mine,'can_edit'=>$s['write']&&($mine||in_array($s['role'],['owner','producer','editor'],true)),
        'title'=>$visible&&$available?($n['title']?:$source['title']):($visible?'Source unavailable':'Private contribution'),
        'note'=>$visible&&$available?$n['note']:'','source'=>$source];
    if ($visible && $available && $n['kind']==='media' && ($video=vp3_desk_video_row_v1($pdo,$n['id']))) {
        $out['video_delivery']=vp3_desk_video_view_v1($pdo,$s,$n,$video);
    }
    if ($n['kind']==='production_task') {
        $out['folder_id']=$source['task']['story_id']??null;
        $out['can_edit']=$mine&&$available&&empty($source['task']['video_revision'])&&empty($source['task']['video_review'])&&$s['actor']===(int)$s['production']['owner_user_id']&&$s['production']['state']==='active';
    }
    if ($mine&&$n['kind']==='email_filter') {
        $out['title']=$n['title'];$out['filter']=vp3_desk_filter_view_v1($pdo,$n);
        $out['email_owner_control']=$s['actor']===(int)$s['production']['owner_user_id'];
        $out['filter']['review_required']=!$out['email_owner_control']||$out['filter']['config']['direction']!=='from';
        $out['can_edit']=$out['can_edit']&&$out['email_owner_control'];
        if($out['filter']['review_required'])$out['filter']['config']['watch']=false;
        if($out['email_owner_control']&&$source['available']){
            $c=vp3_desk_email_grant_v1($pdo,$n);
            foreach($out['filter']['results']as&$m)$m['picker_ref']=vp3_desk_email_selection_v1($s,'candidate',vp3_desk_email_origin_v1($c,$m));unset($m);
        }
    }
    return $out;
}
function vp3_desk_read_v1(PDO $pdo, array $s, array $input): array
{
    $pid=$s['production']['id'];
    $known=$input['if_snapshot']??'';
    if (!is_string($known)||($known!==''&&!preg_match('/\A[a-f0-9]{64}\z/D',$known))) throw new RuntimeException('Invalid desk snapshot.',422);
    $members=vp3_desk_q_v1($pdo,"SELECT m.user_id,u.display_name,m.role,m.revision FROM vp3_production_members_v1 m JOIN users u ON u.id=m.user_id WHERE m.production_id=? AND u.is_active=1 AND m.role<>'removed' ORDER BY u.display_name,m.user_id",[$pid])->fetchAll(PDO::FETCH_ASSOC);
    $layout=vp3_desk_q_v1($pdo,'SELECT revision,layout_json FROM vp3_desk_layouts_v1 WHERE production_id=? AND user_id=?',[$pid,$s['actor']])->fetch(PDO::FETCH_ASSOC);
    $owner=(int)$s['production']['owner_user_id'];
    $snapshot='';
    // Owner-authored series and YouTube cards have no mutable external source.
    // Every content mutation is recorded in the ordered desk history. For other
    // kinds always revalidate the native record, including physical media files.
    $external=vp3_desk_q_v1($pdo,"SELECT 1 FROM vp3_desk_nodes_v1 WHERE production_id=? AND deleted=0 AND (kind NOT IN ('series','youtube') OR contributor_id<>? OR source_owner_id<>?) LIMIT 1",[$pid,$owner,$owner])->fetchColumn();
    if (!$external&&!isset($input['activity_after'])) {
        $latest=vp3_desk_q_v1($pdo,'SELECT MAX(event_number) FROM vp3_desk_activity_v1 WHERE production_id=?',[$pid])->fetchColumn();
        $snapshot=hash('sha256',json_encode([$s['actor'],$s['role'],$s['production'],$members,$layout['revision']??0,$latest],JSON_THROW_ON_ERROR));
        if ($known===$snapshot) return ['ok'=>true,'unchanged'=>true,'snapshot'=>$snapshot];
    }
    $nodes=[];
    $s['read_contributors']=[$owner=>true,$s['actor']=>true];
    $s['read_accounts']=[$owner=>true,$s['actor']=>true];
    foreach (vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_nodes_v1 WHERE production_id=? AND deleted=0 ORDER BY created_epoch,id LIMIT 501',[$pid])->fetchAll(PDO::FETCH_ASSOC) as $n) {
        $author=(int)$n['contributor_id'];
        $source=(int)$n['source_owner_id'];
        if (!isset($s['read_contributors'][$author])) $s['read_contributors'][$author]=vp3_desk_contributor_v1($pdo,$s,$n);
        if ($source>0&&!isset($s['read_accounts'][$source])) {
            try { vp3_desk_user_v1($pdo,$source); $s['read_accounts'][$source]=true; }
            catch (RuntimeException $e) { if ($e instanceof PDOException||$e->getCode()!==403) throw $e; $s['read_accounts'][$source]=false; }
        }
        $nodes[]=vp3_desk_node_view_v1($pdo,$s,$n);
    }
    if (count($nodes)>500) throw new RuntimeException('Desk item limit exceeded.',409);
    $stories=array_filter($nodes,static fn($n)=>$n['kind']==='story'&&$n['source']['available']);
    $readiness=vp3_desk_story_readiness_v1($pdo,$s,array_column($stories,'id'));
    foreach ($stories as $i=>$story) $nodes[$i]['readiness']=$readiness[$story['id']];
    $visible=[]; foreach ($nodes as $n) if (!$n['restricted']) $visible[$n['id']]=true;
    $edges=[];
    foreach (vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_edges_v1 WHERE production_id=? AND deleted=0 ORDER BY created_epoch,id',[$pid])->fetchAll(PDO::FETCH_ASSOC) as $e) {
        if (isset($visible[$e['from_id']],$visible[$e['to_id']])) $edges[]=['id'=>$e['id'],'from_id'=>$e['from_id'],'to_id'=>$e['to_id'],'label'=>$e['label'],
            'revision'=>(int)$e['revision'],'can_delete'=>(int)$e['contributor_id']===$s['actor']];
    }
    $history=vp3_desk_activity_page_v1($pdo,$pid,$input['activity_after']??'');
    $removed=vp3_desk_q_v1($pdo,'SELECT id,kind,revision FROM vp3_desk_nodes_v1 WHERE production_id=? AND contributor_id=? AND deleted=1 ORDER BY updated_epoch DESC,id DESC LIMIT 30',[$pid,$s['actor']])->fetchAll(PDO::FETCH_ASSOC);
    $p=$s['production'];
    $view=['ok'=>true,'production'=>['id'=>$pid,'title'=>$p['title'],'brief'=>$p['brief'],'state'=>$p['state'],'owner_id'=>(int)$p['owner_user_id']],
        'role'=>$s['role'],'can_add'=>$s['write']&&$p['state']==='active','can_manage'=>in_array($s['role'],['owner','producer'],true),
        'can_route_email'=>$s['actor']===(int)$p['owner_user_id']&&$p['state']==='active',
        'nodes'=>$nodes,'edges'=>$edges,'members'=>$members,'removed'=>$removed,
        'layout'=>['revision'=>(int)($layout['revision']??0),'positions'=>$layout?json_decode($layout['layout_json'],true,512,JSON_THROW_ON_ERROR):(object)[]],
    ]+$history;
    if ($snapshot==='') {
        $stable=$view;
        foreach ($stable['nodes'] as &$node) {
            if (empty($node['filter']['results'])) continue;
            foreach ($node['filter']['results'] as &$result) if (isset($result['picker_ref'])) $result['picker_ref']=intdiv(time(),300);
            unset($result);
        }
        unset($node);
        $snapshot=hash('sha256',json_encode([$s['actor'],$stable],JSON_THROW_ON_ERROR));
        if ($snapshot===$known) return ['ok'=>true,'unchanged'=>true,'snapshot'=>$snapshot];
    }
    return $view+['snapshot'=>$snapshot];
}

function vp3_desk_activity_page_v1(PDO $pdo,string $pid,mixed $after): array
{
    if ($after!=='' && (!is_string($after)||!preg_match('/\A[0-9]{1,12}:[a-f0-9]{32}\z/D',$after))) throw new RuntimeException('Invalid history cursor.',422);
    $args=[$pid];$where='';
    if ($after!=='') { [$at,$ref]=explode(':',$after);$where=' AND (event_number<? OR (event_number=? AND id<?))';array_push($args,(int)$at,(int)$at,$ref); }
    $events=vp3_desk_q_v1($pdo,"SELECT id,user_id,label,target_id,event_number,created_epoch FROM vp3_desk_activity_v1 WHERE production_id=? AND label NOT IN ('task_reply','story_marked_ready','story_needs_review','video_approved','video_revision_requested')".$where.' ORDER BY event_number DESC,id DESC LIMIT 51',$args)->fetchAll(PDO::FETCH_ASSOC);
    $more=count($events)>50; $events=array_slice($events,0,50);$last=end($events);
    return ['activity'=>$events,'activity_next'=>$more?$last['event_number'].':'.$last['id']:''];
}
function vp3_desk_insert_node_v1(PDO $pdo, array $s, array $n): void
{
    if ((int)vp3_desk_q_v1($pdo,'SELECT COUNT(*) FROM vp3_desk_nodes_v1 WHERE production_id=? AND deleted=0',[$s['production']['id']])->fetchColumn()>=500)
        throw new RuntimeException('This desk holds up to 500 active items. Remove an item before adding another.',409);
    vp3_desk_q_v1($pdo,'INSERT INTO vp3_desk_nodes_v1(id,production_id,contributor_id,kind,source_id,source_owner_id,source_grant,title,note,payload_json,shared,folder_id,revision,deleted,created_epoch,updated_epoch) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,1,0,?,?)',
        [$n['id'],$s['production']['id'],$s['actor'],$n['kind'],$n['source_id'],$n['source_owner_id'],$n['source_grant'],$n['title'],$n['note'],json_encode($n['payload'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),(int)$n['shared'],$n['folder_id'],time(),time()]);
    vp3_desk_event_v1($pdo,$s,'contribution_added',$n['id']);
}
/** Strict native service boundary. No caller-provided owner, grant or role is accepted. */
function vp3_desk_call_v1(PDO $pdo, int $actor, string $action, array $input, callable $authority): array
{
    if (!vp3_desk_ready_v1($pdo)) throw new RuntimeException('Run Database Upgrade for Production Desk.',503);
    $fields=match($action) {
        'list','story_review_queue'=>['after'],
        'video_review_queue'=>['filter','after','production_id','delivery_id'],
        'specialist_briefing'=>['after'],
        'delivery_history'=>['id','after'],
        'video_record_delivery'=>['id','expected_revision','destination','delivered_epoch','receipt_url','confirmed'],
        'video_review_settings'=>['id','expected_revision','expected_task_revision','priority','due_local','reminder_local','repeat_days','timezone'],
        'video_review_remind'=>['id','expected_revision','expected_task_revision','days','timezone'],
        'video_release_checklist'=>['id','expected_revision','preview','version','destination','destination_note'],
        'read'=>['activity_after','if_snapshot'],
        'activity_page'=>['activity_after'],
        'choices'=>['kind','search','after'],
        'node_read'=>['id','after'],
        'member_save'=>['email','role','expected_revision'],
        'member_remove'=>['user_id','expected_revision'],
        'node_add'=>['id','kind','source_id','title','note','shared','folder_id','url'],
        'folder_create','series_create','story_create'=>['id','title','note','shared','folder_id'],
        'node_edit'=>['id','title','note','shared','expected_revision'],
        'node_group'=>['id','folder_id','expected_revision'],
        'node_delete','node_restore','edge_delete','edge_restore'=>['id','expected_revision'],
        'edge_add'=>['id','from_id','to_id','label'],
        'layout_save'=>['positions','expected_revision'],
        'filter_save'=>['id','expected_revision','title','connection_id','addresses','direction','subject','label','after_date','before_date','watch','share_matches'],
        'filter_pause'=>['id','expected_revision'],
        'task_create'=>['id','story_id','title','note','assignee_id','due_local','reminder_local','timezone','priority','repeat_days'],
        'task_create_from_email'=>['id','email_id','expected_revision','title','note','assignee_id','due_local','reminder_local','timezone'],
        'task_edit'=>['id','expected_revision','title','note','assignee_id','due_local','reminder_local','timezone','priority','repeat_days'],
        'task_status'=>['id','expected_revision','completed'],
        'task_progress'=>['id','expected_revision','progress','note'],
        'task_reply'=>['id','expected_revision','note'],
        'task_history'=>['id','before'],
        'story_mark_ready'=>['id','expected_revision','review_token'],
        'video_destinations'=>['export_id','asset_id','message_id','after'],
        'video_attach'=>['export_id','asset_id','message_id','story_id','shared'],
        'video_review'=>['id','expected_revision','review_token','decision','note'],
        'video_submit'=>['id','expected_revision'],
        'video_revision_response'=>['id','expected_revision','command','days','note','timezone'],
        'video_revision_settings'=>['id','expected_revision','priority','due_local','reminder_local','repeat_days','timezone'],
        default=>throw new RuntimeException('Unknown desk action.',422)
    };
    $read=in_array($action,['list','read','activity_page','specialist_briefing','delivery_history','choices','node_read','task_history','story_review_queue','video_review_queue','video_destinations'],true);
    $scopeFields=in_array($action,['story_review_queue','video_review_queue'],true)?[]:['production_id'];
    if (array_diff(array_keys($input),array_merge($fields,$scopeFields,$read?[]:['operation_id']))) throw new RuntimeException('Unsupported desk fields.',422);
    return vp3_desk_transaction_v1($pdo,static function() use($pdo,$actor,$action,$input,$authority,$read): array {
        $authority();vp3_desk_user_v1($pdo,$actor);
        if ($action==='specialist_briefing') return vp3_production_specialist_briefing_v1($pdo,$actor,$input);
        if ($action==='video_destinations') return ['ok'=>true]+vp3_desk_video_destinations_v1($pdo,$actor,$input);
        if ($action==='video_review_queue') return vp3_desk_video_review_queue_v1($pdo,$actor,$input);
        if ($action==='story_review_queue') return vp3_desk_story_review_queue_v1($pdo,$actor,$input['after']??'');
        if ($action==='list') {
            $after=$input['after']??'';if ($after!=='') vp3_desk_id_v1($after);
            $rows=vp3_desk_q_v1($pdo,"SELECT p.id,p.title,p.brief,p.state,p.owner_user_id FROM vp3_productions_v1 p JOIN users u ON u.id=p.owner_user_id AND u.is_active=1
                WHERE p.id>? AND (p.owner_user_id=? OR EXISTS(SELECT 1 FROM vp3_production_members_v1 m WHERE m.production_id=p.id AND m.user_id=? AND m.role<>'removed'))
                ORDER BY p.id LIMIT 31",[$after,$actor,$actor])->fetchAll(PDO::FETCH_ASSOC);
            $more=count($rows)>30;$rows=array_slice($rows,0,30);
            return ['ok'=>true,'productions'=>$rows,'next'=>$more?end($rows)['id']:''];
        }
        $s=vp3_desk_scope_v1($pdo,$actor,vp3_desk_id_v1($input['production_id']??null),!$read||$action==='task_history');
        if ($action==='activity_page') return ['ok'=>true]+vp3_desk_activity_page_v1($pdo,$s['production']['id'],$input['activity_after']??'');
        if ($action==='read') return vp3_desk_read_v1($pdo,$s,$input);
        if ($action==='choices') return vp3_desk_choices_v1($pdo,$s,$input);
        if ($action==='delivery_history') return vp3_production_delivery_history_v1($pdo,$s,$input);
        if ($action==='task_history') return vp3_desk_task_history_v1($pdo,$s,$input);
        if ($action==='node_read') {
            $n=vp3_desk_row_v1($pdo,$s,'nodes',vp3_desk_id_v1($input['id']??null));
            if (!vp3_desk_node_visible_v1($pdo,$s,$n)) throw new RuntimeException('Contribution unavailable.',404);
            $view=vp3_desk_node_view_v1($pdo,$s,$n);
            $detail=$n['kind']==='email_filter'?['items'=>[],'next'=>'']:vp3_desk_source_detail_v1($pdo,$s,$n,$input['after']??'');
            if ($n['kind']==='story'&&$view['source']['available']) {
                $view['readiness']=vp3_desk_story_readiness_v1($pdo,$s,[$n['id']],true)[$n['id']];
                $view['video_story_id']=$n['source_id'];
            }
            if (isset($view['video_delivery'])) $view['video_delivery']=vp3_desk_video_detail_v1($pdo,$s,$n,vp3_desk_video_row_v1($pdo,$n['id']));
            return ['ok'=>true,'node'=>$view,'detail'=>$detail];
        }
        $op=vp3_desk_id_v1($input['operation_id']??null);$signature=hash('sha256',json_encode([$action,$input],JSON_THROW_ON_ERROR));
        $receipt=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_operations_v1 WHERE user_id=? AND operation_id=?',[$actor,$op])->fetch(PDO::FETCH_ASSOC);
        if ($receipt) {
            if (!hash_equals($signature,$receipt['signature'])||$receipt['production_id']!==$s['production']['id']) throw new RuntimeException('This saved action has different contents.',409);
            if ($action==='video_record_delivery') return vp3_production_delivery_replay_v1($pdo,$s,json_decode($receipt['result_json'],true,512,JSON_THROW_ON_ERROR));
            if ($action==='video_attach') {
                $saved=json_decode($receipt['result_json'],true,512,JSON_THROW_ON_ERROR);
                $video=vp3_desk_video_row_v1($pdo,$saved['id']);
                if (!$video) throw new RuntimeException('Video delivery unavailable.',404);
                return ['ok'=>true,'replayed'=>true]+vp3_desk_video_attachment_v1($pdo,$s,$video,true);
            }
            if (in_array($action,['video_revision_response','video_revision_settings'],true))
                return ['ok'=>true,'replayed'=>true]+vp3_desk_video_revision_replay_v1($pdo,$s,json_decode($receipt['result_json'],true,512,JSON_THROW_ON_ERROR));
            if (in_array($action,['video_review_settings','video_review_remind','video_release_checklist'],true))
                return ['ok'=>true,'replayed'=>true]+vp3_desk_video_review_work_replay_v1($pdo,$s,$action,json_decode($receipt['result_json'],true,512,JSON_THROW_ON_ERROR));
            return ['ok'=>true,'replayed'=>true]+json_decode($receipt['result_json'],true,512,JSON_THROW_ON_ERROR);
        }
        if ($s['production']['state']!=='active'&&$action!=='layout_save') throw new RuntimeException('This production is archived. Its desk is read-only.',409);
        if (!$s['write']&&!in_array($action,['layout_save','node_delete','edge_delete','filter_pause'],true)) throw new RuntimeException('Your production role allows viewing and personal arrangement.',403);
        $result=vp3_desk_mutate_v1($pdo,$s,$action,$input);
        $stored=$result;
        if (in_array($action,['video_revision_response','video_revision_settings'],true))
            $stored['video_revision']=['request_event_id'=>$result['video_revision']['request_event_id']];
        vp3_desk_q_v1($pdo,'INSERT INTO vp3_desk_operations_v1(user_id,operation_id,production_id,signature,result_json,created_epoch) VALUES(?,?,?,?,?,?)',
            [$actor,$op,$s['production']['id'],$signature,json_encode($stored,JSON_THROW_ON_ERROR),time()]);
        return ['ok'=>true]+$result;
    });
}

function vp3_desk_mutate_v1(PDO $pdo, array $s, string $action, array $in): array
{
    $pid=$s['production']['id'];$actor=$s['actor'];
    if ($action==='video_record_delivery') return vp3_production_record_delivery_v1($pdo,$s,$in);
    if ($action==='story_mark_ready') return vp3_desk_mark_story_ready_v1($pdo,$s,$in);
    if ($action==='video_attach') return vp3_desk_video_attach_v1($pdo,$s,$in);
    if ($action==='video_review') return vp3_desk_video_review_v1($pdo,$s,$in);
    if (in_array($action,['video_review_settings','video_review_remind','video_release_checklist'],true)) return vp3_desk_video_review_work_mutate_v1($pdo,$s,$action,$in);
    if ($action==='video_submit') return vp3_desk_video_submit_v1($pdo,$s,$in);
    if (in_array($action,['video_revision_response','video_revision_settings'],true)) return vp3_desk_video_revision_mutate_v1($pdo,$s,$action,$in);
    if (in_array($action,['member_save','member_remove'],true)) {
        if (!in_array($s['role'],['owner','producer'],true)) throw new RuntimeException('Only the producer can manage this team.',403);
        if ($action==='member_save') {
            $email=vp3_production_text_v1($in['email']??null,190,true);
            if (!filter_var($email,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Enter the exact VP3 account email.',422);
            $u=vp3_desk_q_v1($pdo,'SELECT id FROM users WHERE email=? AND is_active=1',[$email])->fetchColumn();
            if (!$u) throw new RuntimeException('No active VP3 account has this email.',404);
            $uid=(int)$u; $role=$in['role']??'';
            if (!in_array($role,['producer','editor','contributor','viewer'],true)) throw new RuntimeException('Choose a production role.',422);
        } else { $uid=vp3_desk_int_v1($in['user_id']??null,1);$role=''; }
        if ($uid===(int)$s['production']['owner_user_id']||$uid===$actor) throw new RuntimeException('The production owner and your own membership are managed separately.',403);
        $old=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_production_members_v1 WHERE production_id=? AND user_id=?',[$pid,$uid])->fetch(PDO::FETCH_ASSOC);
        if (!(($old['role']??'')==='removed'&&($in['expected_revision']??null)===0&&$action==='member_save'))
            vp3_desk_revision_v1($old?:['revision'=>0],$in['expected_revision']??null);
        if ($s['role']!=='owner'&&($role==='producer'||($old['role']??'')==='producer')) throw new RuntimeException('Only the owner can appoint or remove another producer.',403);
        vp3_desk_user_v1($pdo,$uid);
        if ($action==='member_save') {
            if ($old) vp3_desk_q_v1($pdo,'UPDATE vp3_production_members_v1 SET role=?,revision=revision+1,joined_epoch=? WHERE production_id=? AND user_id=?',[$role,time(),$pid,$uid]);
            else vp3_desk_q_v1($pdo,'INSERT INTO vp3_production_members_v1(production_id,user_id,role,revision,joined_epoch) VALUES(?,?,?,?,?)',[$pid,$uid,$role,1,time()]);
            if ($role==='viewer') {
                if (vp3_desk_video_review_work_ready_v1($pdo)) {
                    foreach (vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_video_deliveries_v1 WHERE production_id=? AND source_owner_id=?',[$pid,$uid])->fetchAll(PDO::FETCH_ASSOC) as $delivery)
                        vp3_desk_video_review_work_withdrawn_v1($pdo,$delivery);
                }
                vp3_desk_q_v1($pdo,'UPDATE vp3_desk_email_watch_v1 SET enabled=0,lease_id=?,lease_until=0 WHERE node_id IN (SELECT id FROM vp3_desk_nodes_v1 WHERE production_id=? AND contributor_id=?)',['',$pid,$uid]);
                vp3_desk_task_unassign_member_v1($pdo,$pid,$uid);
            }
        } else {
            if (!$old||$old['role']==='removed') throw new RuntimeException('This member was already removed.',409);
            vp3_desk_q_v1($pdo,"UPDATE vp3_production_members_v1 SET role='removed',revision=revision+1 WHERE production_id=? AND user_id=?",[$pid,$uid]);
            // Removed members lose leases, layouts and sharing immediately. Old content remains attributed.
            vp3_desk_q_v1($pdo,'DELETE FROM vp3_desk_layouts_v1 WHERE production_id=? AND user_id=?',[$pid,$uid]);
            vp3_desk_q_v1($pdo,'UPDATE vp3_desk_email_watch_v1 SET enabled=0,lease_id=?,lease_until=0 WHERE node_id IN (SELECT id FROM vp3_desk_nodes_v1 WHERE production_id=? AND contributor_id=?)',['',$pid,$uid]);
            vp3_desk_q_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET shared=0,revision=revision+1 WHERE production_id=? AND contributor_id=?',[$pid,$uid]);
            vp3_desk_task_unassign_member_v1($pdo,$pid,$uid);
            if (vp3_desk_video_review_work_ready_v1($pdo)) {
                foreach (vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_video_deliveries_v1 WHERE production_id=? AND source_owner_id=?',[$pid,$uid])->fetchAll(PDO::FETCH_ASSOC) as $delivery)
                    vp3_desk_video_review_work_withdrawn_v1($pdo,$delivery);
            }
        }
        vp3_desk_event_v1($pdo,$s,$action==='member_save'?'team_updated':'member_removed','');
        return ['user_id'=>$uid];
    }
    if ($action==='layout_save') {
        $positions=$in['positions']??null;
        if (!is_array($positions)||count($positions)>500) throw new RuntimeException('Save up to 500 personal positions.',422);
        $clean=[];
        foreach ($positions as $id=>$pos) {
            vp3_desk_id_v1($id);$n=vp3_desk_row_v1($pdo,$s,'nodes',$id);
            if ((int)$n['deleted']) continue;
            if (!is_array($pos)||array_diff(array_keys($pos),['x','y','w'])) throw new RuntimeException('Save only personal card positions and widths.',422);
            // Five hundred standard cards can form one 157,000px column.
            $clean[$id]=['x'=>vp3_desk_int_v1($pos['x']??null,0,8000),'y'=>vp3_desk_int_v1($pos['y']??null,0,200000),'w'=>vp3_desk_int_v1($pos['w']??null,240,640)];
        }
        $old=vp3_desk_q_v1($pdo,'SELECT revision FROM vp3_desk_layouts_v1 WHERE production_id=? AND user_id=?',[$pid,$actor])->fetch(PDO::FETCH_ASSOC);
        vp3_desk_revision_v1($old?:['revision'=>0],$in['expected_revision']??null);$rev=(int)($old['revision']??0)+1;
        vp3_desk_q_v1($pdo,'DELETE FROM vp3_desk_layouts_v1 WHERE production_id=? AND user_id=?',[$pid,$actor]);
        vp3_desk_q_v1($pdo,'INSERT INTO vp3_desk_layouts_v1(production_id,user_id,revision,layout_json) VALUES(?,?,?,?)',[$pid,$actor,$rev,json_encode((object)$clean,JSON_THROW_ON_ERROR)]);
        return ['revision'=>$rev];
    }
    if ($action==='filter_save') return vp3_desk_filter_save_v1($pdo,$s,$in);
    if ($action==='filter_pause') return vp3_desk_filter_pause_v1($pdo,$s,$in);
    if (in_array($action,['task_create','task_create_from_email','task_edit','task_status','task_progress','task_reply'],true)) return vp3_desk_task_mutate_v1($pdo,$s,$action,$in);
    if (in_array($action,['node_add','folder_create','series_create','story_create'],true)) {
        $id=vp3_desk_id_v1($in['id']??null);
        if (vp3_desk_q_v1($pdo,'SELECT 1 FROM vp3_desk_nodes_v1 WHERE id=?',[$id])->fetchColumn()) throw new RuntimeException('This contribution already exists.',409);
        $kind=match($action){'folder_create'=>'knowledge_folder','series_create'=>'series','story_create'=>'story',default=>$in['kind']??''};
        if (!in_array($kind,VP3_DESK_KINDS_V1,true)||$kind==='email_filter') throw new RuntimeException('Choose a supported desk item.',422);
        $title=vp3_production_text_v1($in['title']??'',190,$action!=='node_add');
        $note=vp3_production_text_v1($in['note']??'',2000);
        $shared=vp3_desk_bool_v1($in['shared']??null);
        $folder=$in['folder_id']??null;if ($folder!==null) vp3_desk_id_v1($folder);
        vp3_desk_parent_v1($pdo,$s,$folder,$id);
        $source=$in['source_id']??'';$payload=[];$grant='';$sourceOwner=$actor;
        if ($action==='folder_create') {
            require_once __DIR__.'/shared-folders-v161.php';
            if (!vp3_desk_table_v1($pdo,'artist_transcript_folders_v177')) throw new RuntimeException('Run Database Upgrade for Knowledge folders.',503);
            vp3_desk_knowledge_permission_v1($pdo,$actor,true);
            $folderRow=shared_folders_v161_create($pdo,['id'=>$actor],$title);$source=(string)$folderRow['id'];
        } elseif ($action==='series_create') $source=$id;
        elseif ($action==='story_create') {
            $source=$id;$sourceOwner=(int)$s['production']['owner_user_id'];
            vp3_desk_q_v1($pdo,'INSERT INTO vp3_production_stories_v1(id,owner_user_id,production_id,title,brief,project_id,revision,created_epoch,updated_epoch) VALUES(?,?,?,?,?,NULL,1,?,?)',[$id,$sourceOwner,$pid,$title,$note,time(),time()]);
        } elseif ($kind==='youtube') {
            $payload=vp3_desk_youtube_v1($in['url']??null);$source=$payload['video_id']?:$payload['playlist_id'];
        } elseif ($kind==='email') {
            vp3_desk_email_owner_v1($s);throw new RuntimeException('Select and preview the email with the production email picker.',422);
        }
        if (!is_string($source)||$source===''||strlen($source)>190) throw new RuntimeException('Choose an existing source.',422);
        if (in_array($kind,['knowledge_folder','knowledge_item','media','music','playlist','task','task_list','contact','scheduled_call'],true)
            && !preg_match('/\A[1-9][0-9]{0,14}\z/D',$source)) throw new RuntimeException('Choose a valid native source ID.',422);
        if ($kind==='canvas'&&!preg_match('/\A[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}\z/D',$source)) throw new RuntimeException('Choose a saved Canvas.',422);
        if ($kind==='story') vp3_desk_id_v1($source);
        $n=['id'=>$id,'production_id'=>$pid,'contributor_id'=>$actor,'kind'=>$kind,'source_id'=>$source,'source_owner_id'=>$sourceOwner,
            'source_grant'=>$grant,'title'=>$title,'note'=>$note,'payload'=>$payload,'payload_json'=>json_encode($payload,JSON_THROW_ON_ERROR),'shared'=>$shared,'folder_id'=>$folder,'deleted'=>0];
        if (in_array($action,['folder_create','story_create'],true)) $n['title']='';
        if ($action==='story_create') $n['note']='';
        if ($kind==='story'&&$action==='node_add') {
            $n['source_owner_id']=(int)$s['production']['owner_user_id'];
            if ($actor!==$n['source_owner_id']) throw new RuntimeException('Only the story owner can attach an existing private story.',403);
        }
        if ($kind==='music') {
            $track=function_exists('get_track_by_id')&&ctype_digit($source)?get_track_by_id((int)$source):null;
            if (!$track||!function_exists('can_view_track')||!can_view_track($track,vp3_desk_user_v1($pdo,$actor))) throw new RuntimeException('Track unavailable to this account.',404);
        }
        $projection=vp3_desk_source_v1($pdo,$s,$n);
        if (!$projection['available']) throw new RuntimeException('The selected source is unavailable.',404);
        // Canonical source title is used live when a custom title was not entered.
        vp3_desk_insert_node_v1($pdo,$s,$n);
        return ['id'=>$id,'revision'=>1];
    }
    if (in_array($action,['node_edit','node_group','node_delete','node_restore'],true)) {
        $n=vp3_desk_row_v1($pdo,$s,'nodes',vp3_desk_id_v1($in['id']??null));vp3_desk_revision_v1($n,$in['expected_revision']??null);
        $mine=(int)$n['contributor_id']===$actor;
        if (in_array($action,['node_delete','node_restore'],true)) {
            if (!$mine) throw new RuntimeException('Only the contributor can remove or restore this contribution.',403);
            $restore=$action==='node_restore';
            if ($restore && $n['kind']==='production_task' && ($revision=vp3_desk_video_revision_row_v1($pdo,$n['id']))) {
                vp3_desk_video_revision_restore_guard_v1($pdo,$s,$revision);
            }
            if ($restore && (int)vp3_desk_q_v1($pdo,'SELECT COUNT(*) FROM vp3_desk_nodes_v1 WHERE production_id=? AND deleted=0',[$pid])->fetchColumn()>=500) throw new RuntimeException('Desk item limit reached.',409);
            if ($restore && !vp3_desk_source_safe_v1($pdo,$s,$n)['available']) throw new RuntimeException('Restore the source permission before restoring this item.',409);
            vp3_desk_q_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET deleted=?,revision=revision+1,updated_epoch=? WHERE id=?',[(int)!$restore,time(),$n['id']]);
            if (!$restore) vp3_desk_q_v1($pdo,'UPDATE vp3_desk_email_watch_v1 SET enabled=0,lease_id=?,lease_until=0 WHERE node_id=?',['',$n['id']]);
            if (!$restore && $n['kind']==='production_task') {
                vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET reminder_epoch=0 WHERE node_id=? AND reminded_epoch=0',[$n['id']]);
                if ($reviewWork=vp3_desk_video_review_work_row_v1($pdo,$n['id'],true)) {
                    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_video_review_work_v1 SET repeat_days=0 WHERE delivery_node_id=?',[$reviewWork['delivery_node_id']]);
                    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET reminder_epoch=0,reminded_epoch=0 WHERE node_id=?',[$n['id']]);
                }
            }
            vp3_desk_event_v1($pdo,$s,$restore?'contribution_restored':'contribution_removed',$n['id']);
            if ($n['kind']==='media'&&($delivery=vp3_desk_video_row_v1($pdo,$n['id']))) {
                if ($restore&&(bool)$n['shared']) {
                    vp3_desk_video_revision_submitted_v1($pdo,$s,$delivery);
                    vp3_desk_video_review_work_shared_v1($pdo,$s,$delivery);
                } elseif (!$restore) {
                    vp3_desk_video_revision_withdrawn_v1($pdo,$s,$delivery);
                    vp3_desk_video_review_work_withdrawn_v1($pdo,$delivery);
                }
            }
        } else {
            if ((int)$n['deleted']||!vp3_desk_node_visible_v1($pdo,$s,$n)) throw new RuntimeException('Contribution unavailable.',404);
            if ($n['kind']==='production_task') throw new RuntimeException('Use the production task controls to change this item.',403);
            if($n['kind']==='email_filter')vp3_desk_email_owner_v1($s);
            if (!$mine&&!in_array($s['role'],['owner','producer','editor'],true)) throw new RuntimeException('Only an editor or this contributor can change shared content.',403);
            if ($action==='node_edit') {
                $shared=vp3_desk_bool_v1($in['shared']??null);
                if (!$mine && $shared!==(bool)$n['shared']) throw new RuntimeException('Only the contributor can change source sharing.',403);
                if ($shared && !(bool)$n['shared'] && $n['kind']==='media' && vp3_desk_video_row_v1($pdo,$n['id'])
                    && !vp3_desk_source_safe_v1($pdo,$s,$n)['available']) throw new RuntimeException('The exported video is unavailable.',409);
                $title=vp3_production_text_v1($in['title']??null,190);$note=vp3_production_text_v1($in['note']??null,2000);
                vp3_desk_q_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET title=?,note=?,shared=?,revision=revision+1,updated_epoch=? WHERE id=?',[$title,$note,(int)$shared,time(),$n['id']]);
                if ($shared!==(bool)$n['shared']&&$n['kind']==='media'&&($delivery=vp3_desk_video_row_v1($pdo,$n['id']))) {
                    if ($shared) {
                        vp3_desk_video_revision_submitted_v1($pdo,$s,$delivery);
                        vp3_desk_video_review_work_shared_v1($pdo,$s,$delivery);
                    } else {
                        vp3_desk_video_revision_withdrawn_v1($pdo,$s,$delivery);
                        vp3_desk_video_review_work_withdrawn_v1($pdo,$delivery);
                    }
                }
            } else {
                $folder=$in['folder_id']??null;if ($folder!==null) vp3_desk_id_v1($folder);vp3_desk_parent_v1($pdo,$s,$folder,$n['id']);
                vp3_desk_place_knowledge_v1($pdo,$s,$n,$folder);
                vp3_desk_q_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET folder_id=?,revision=revision+1,updated_epoch=? WHERE id=?',[$folder,time(),$n['id']]);
            }
            vp3_desk_event_v1($pdo,$s,$action==='node_edit'?'contribution_updated':'folder_assignment_updated',$n['id']);
        }
        return ['id'=>$n['id'],'revision'=>(int)$n['revision']+1];
    }
    if ($action==='edge_add') {
        $id=vp3_desk_id_v1($in['id']??null);$from=vp3_desk_id_v1($in['from_id']??null);$to=vp3_desk_id_v1($in['to_id']??null);
        if ($from===$to) throw new RuntimeException('Connect two different items.',422);
        foreach ([$from,$to] as $ref) if (!vp3_desk_node_visible_v1($pdo,$s,vp3_desk_row_v1($pdo,$s,'nodes',$ref))) throw new RuntimeException('Choose two available desk items.',404);
        if ((int)vp3_desk_q_v1($pdo,'SELECT COUNT(*) FROM vp3_desk_edges_v1 WHERE production_id=? AND deleted=0',[$pid])->fetchColumn()>=1000) throw new RuntimeException('This desk holds up to 1000 relationships.',409);
        $label=vp3_production_text_v1($in['label']??null,120,true);
        vp3_desk_q_v1($pdo,'INSERT INTO vp3_desk_edges_v1(id,production_id,contributor_id,from_id,to_id,label,revision,deleted,created_epoch) VALUES(?,?,?,?,?,?,1,0,?)',[$id,$pid,$actor,$from,$to,$label,time()]);
        vp3_desk_event_v1($pdo,$s,'relationship_added',$id); return ['id'=>$id,'revision'=>1];
    }
    if (in_array($action,['edge_delete','edge_restore'],true)) {
        $e=vp3_desk_row_v1($pdo,$s,'edges',vp3_desk_id_v1($in['id']??null));vp3_desk_revision_v1($e,$in['expected_revision']??null);
        if ((int)$e['contributor_id']!==$actor) throw new RuntimeException('Only the contributor can remove or restore this relationship.',403);
        $restore=$action==='edge_restore';
        if ($restore&&(int)vp3_desk_q_v1($pdo,'SELECT COUNT(*) FROM vp3_desk_edges_v1 WHERE production_id=? AND deleted=0',[$pid])->fetchColumn()>=1000) throw new RuntimeException('Relationship limit reached.',409);
        if ($restore) foreach ([$e['from_id'],$e['to_id']] as $id) if (!vp3_desk_node_visible_v1($pdo,$s,vp3_desk_row_v1($pdo,$s,'nodes',$id))) throw new RuntimeException('Restore both contributions first.',409);
        vp3_desk_q_v1($pdo,'UPDATE vp3_desk_edges_v1 SET deleted=?,revision=revision+1 WHERE id=?',[(int)!$restore,$e['id']]);
        vp3_desk_event_v1($pdo,$s,$restore?'relationship_restored':'relationship_removed',$e['id']);
        return ['id'=>$e['id'],'revision'=>(int)$e['revision']+1];
    }
    throw new LogicException('Unimplemented desk action.');
}
