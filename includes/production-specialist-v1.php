<?php
declare(strict_types=1);

/** Project only native production work. Opening a briefing never runs a worker or writes a receipt. */
function vp3_production_specialist_board_v1(PDO $pdo,array $s): array
{
    $p=$s['production'];$actor=$s['actor'];$owner=$s['role']==='owner';$active=$p['state']==='active';
    $stories=[];$tasks=[];$cuts=[];$captures=[];$members=[];$captureStories=[];
    $nodes=vp3_desk_q_v1($pdo,"SELECT n.* FROM vp3_desk_nodes_v1 n WHERE n.production_id=? AND n.deleted=0
        AND (n.kind IN ('story','production_task') OR (n.kind='media' AND EXISTS
        (SELECT 1 FROM vp3_desk_video_deliveries_v1 v WHERE v.node_id=n.id))) ORDER BY n.created_epoch,n.id",[$p['id']]);
    foreach ($nodes->fetchAll(PDO::FETCH_ASSOC) as $n) {
        if (!vp3_desk_node_visible_v1($pdo,$s,$n)) continue;
        $view=vp3_desk_node_view_v1($pdo,$s,$n);
        if (!$view['source']['available']) continue;
        $id=$n['id'];$base=['id'=>$id,'title'=>$view['title'],'revision'=>$view['revision']];
        if ($n['kind']==='story') {
            $stories[$id]=$base+['brief'=>$view['source']['summary'],'native_id'=>$n['source_id'],'captures'=>$view['source']['progress'],'cuts'=>[],'open'=>0,'blocked'=>0];
        } elseif ($n['kind']==='production_task') {
            $t=$view['source']['task'];
            if ($t['completed']||$t['video_review']) continue;
            $tasks[]=$base+['story_id'=>$t['story_id'],'assigned_to'=>$t['assignee_name']?:'Production owner','assignee_id'=>$t['assignee_id'],
                'mine'=>$t['assignee_id']===$actor,'progress'=>$t['progress'],'priority'=>$t['video_revision']['priority']??$t['priority'],
                'overdue'=>$t['due_epoch']>0&&$t['due_epoch']<time(),'due_epoch'=>$t['due_epoch'],'can_update'=>$t['can_update']||$t['can_progress']];
        } elseif (!empty($view['video_delivery'])) {
            $v=$view['video_delivery'];
            if ($v['state']==='draft') continue;
            $cuts[]=$base+['story_id'=>$v['story']['node_id']??null,'state'=>$v['state'],'version'=>$v['version'],'deliveries'=>(int)($v['review_work']['delivery_count']??0),
                'cut_group'=>$v['cut_group'],
                'next_actor'=>match($v['state']) {'pending','approved'=>'Production owner','changes_requested'=>'Video contributor',default=>''},
                'can_review'=>$owner&&$active&&in_array($v['state'],['pending','approved','changes_requested'],true)];
        }
    }
    foreach (vp3_desk_story_readiness_v1($pdo,$s,array_keys($stories)) as $id=>$r) $stories[$id]['editorial']=$r['state'];
    foreach ($tasks as $t) if (isset($stories[$t['story_id']])) {
        ++$stories[$t['story_id']]['open'];
        if ($t['progress']==='blocked') ++$stories[$t['story_id']]['blocked'];
    }
    foreach ($cuts as $c) if (isset($stories[$c['story_id']])&&$c['state']!=='previously_approved') {
        $last=$stories[$c['story_id']]['cuts'][$c['cut_group']]??null;
        if (!$last||$c['version']>$last['version']) $stories[$c['story_id']]['cuts'][$c['cut_group']]=$c;
    }
    foreach ($stories as &$story) $story['cuts']=array_values($story['cuts']);
    unset($story);
    if ($owner) {
        $deskStories=array_column($stories,null,'native_id');
        foreach (vp3_desk_q_v1($pdo,'SELECT id,title,brief FROM vp3_production_stories_v1 WHERE production_id=? AND owner_user_id=? ORDER BY created_epoch,id',[$p['id'],$actor])->fetchAll(PDO::FETCH_ASSOC) as $story)
            $captureStories[]=['id'=>$deskStories[$story['id']]['id']??$story['id'],'native_id'=>$story['id'],'title'=>$story['title'],'brief'=>$story['brief']];
        foreach (vp3_desk_q_v1($pdo,'SELECT * FROM vp3_production_tasks_v1 WHERE owner_user_id=? AND production_id=? ORDER BY created_epoch,id',[$actor,$p['id']])->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $t=vp3_production_task_view_v1($pdo,$actor,$row);
            if (in_array($t['state'],['completed','cancelled'],true)) continue;
            $captures[]=['id'=>$t['id'],'title'=>$t['title'],'story'=>$t['story_title'],'state'=>$t['state'],'instructions'=>$t['instructions'],
                'next_actor'=>in_array($t['state'],['assigned','accepted','retake_requested'],true)&&$t['available']?$t['phone_name']:'Production owner'];
        }
        if ($active) {
            $members[]=['id'=>$actor,'name'=>'Me'];
            foreach (vp3_desk_q_v1($pdo,"SELECT u.id,u.display_name FROM vp3_production_members_v1 m JOIN users u ON u.id=m.user_id
                WHERE m.production_id=? AND u.is_active=1 AND m.role IN ('producer','editor','contributor') ORDER BY u.display_name,u.id",[$p['id']])->fetchAll(PDO::FETCH_ASSOC) as $u)
                $members[]=['id'=>(int)$u['id'],'name'=>$u['display_name']?:'Team member'];
        }
    }
    usort($tasks,static fn($a,$b)=>[$b['mine'],$b['progress']==='blocked',$b['overdue'],$b['priority'],$a['id']]<=>[$a['mine'],$a['progress']==='blocked',$a['overdue'],$a['priority'],$b['id']]);
    return ['id'=>$p['id'],'title'=>$p['title'],'brief'=>$p['brief'],'role'=>$s['role'],'state'=>$p['state'],'can_manage'=>$owner&&$active,
        'members'=>$members,'capture_stories'=>$captureStories,'stories'=>array_values($stories),'tasks'=>$tasks,'captures'=>$captures,'cuts'=>$cuts];
}

function vp3_production_specialist_briefing_v1(PDO $pdo,int $actor,array $in): array
{
    if (!empty($in['production_id'])) {
        $scope=vp3_desk_scope_v1($pdo,$actor,vp3_desk_id_v1($in['production_id']));
        return ['ok'=>true,'boards'=>[vp3_production_specialist_board_v1($pdo,$scope)],'next'=>''];
    }
    $after=$in['after']??'';if ($after!=='') vp3_desk_id_v1($after);
    $ids=vp3_desk_q_v1($pdo,"SELECT p.id FROM vp3_productions_v1 p JOIN users u ON u.id=p.owner_user_id AND u.is_active=1
        WHERE p.id>? AND (p.owner_user_id=? OR EXISTS (SELECT 1 FROM vp3_production_members_v1 m WHERE m.production_id=p.id AND m.user_id=? AND m.role<>'removed'))
        ORDER BY p.id LIMIT 4",[$after,$actor,$actor])->fetchAll(PDO::FETCH_COLUMN);
    $page=array_slice($ids,0,3);$boards=[];
    foreach ($page as $id) $boards[]=vp3_production_specialist_board_v1($pdo,vp3_desk_scope_v1($pdo,$actor,$id));
    return ['ok'=>true,'boards'=>$boards,'next'=>count($ids)>3?end($page):''];
}

function vp3_production_delivery_cut_v1(PDO $pdo,array $s,string $id): array
{
    if ($s['role']!=='owner') throw new RuntimeException('Only the production owner manages delivery receipts.',403);
    if (!schema_metadata_table_exists($pdo,'vp3_desk_delivery_receipts_v1')) throw new RuntimeException('Run Database Upgrade for delivery receipts.',503);
    $n=vp3_desk_row_v1($pdo,$s,'nodes',$id);
    if (!vp3_desk_video_revision_source_v1($pdo,$s,$id)) throw new RuntimeException('Shared finished video unavailable.',404);
    return $n;
}

function vp3_production_record_delivery_v1(PDO $pdo,array $s,array $in): array
{
    $id=vp3_desk_id_v1($in['id']??null);$n=vp3_production_delivery_cut_v1($pdo,$s,$id);
    vp3_desk_revision_v1($n,$in['expected_revision']??null);
    $v=vp3_desk_video_row_v1($pdo,$id);
    if ($v['review_state']!=='approved'||$s['production']['state']!=='active') throw new RuntimeException('Choose the current approved cut of an active production.',409);
    vp3_cut_require_current_v5($pdo,(int)$v['source_owner_id'],(int)$v['project_id'],$v['project_revision'],$v['export_id']);
    if (($in['confirmed']??null)!==true) throw new RuntimeException('Confirm that you delivered this exact cut.',422);
    $destination=vp3_production_text_v1($in['destination']??null,200,true);
    $url=vp3_production_text_v1($in['receipt_url']??'',1000);
    if ($url!==''&&(!filter_var($url,FILTER_VALIDATE_URL)||!in_array(strtolower((string)parse_url($url,PHP_URL_SCHEME)),['http','https'],true)
        ||parse_url($url,PHP_URL_USER)!==null||parse_url($url,PHP_URL_PASS)!==null)) throw new RuntimeException('Choose an HTTP or HTTPS receipt link without credentials.',422);
    $now=time();$at=vp3_desk_int_v1($in['delivered_epoch']??null,1,$now);
    $receipt=$in['operation_id'];
    vp3_desk_q_v1($pdo,'INSERT INTO vp3_desk_delivery_receipts_v1(id,delivery_node_id,actor_id,destination,delivered_epoch,recorded_epoch,receipt_url) VALUES(?,?,?,?,?,?,?)',
        [$receipt,$id,$s['actor'],$destination,$at,$now,$url]);
    vp3_desk_event_v1($pdo,$s,'video_delivery_recorded',$id);
    return ['id'=>$id,'receipt_id'=>$receipt,'revision'=>(int)$n['revision']];
}

function vp3_production_delivery_replay_v1(PDO $pdo,array $s,array $saved): array
{
    vp3_production_delivery_cut_v1($pdo,$s,$saved['id']);
    return ['ok'=>true,'replayed'=>true]+$saved;
}

function vp3_production_delivery_history_v1(PDO $pdo,array $s,array $in): array
{
    $id=vp3_desk_id_v1($in['id']??null);vp3_production_delivery_cut_v1($pdo,$s,$id);
    $args=[$id];$where='';$after=$in['after']??'';
    if ($after!=='') {
        if (!is_string($after)||!preg_match('/^([0-9]{1,12}):([a-f0-9]{32})$/D',$after,$m)) throw new RuntimeException('Invalid delivery history cursor.',422);
        $where=' AND (r.recorded_epoch<? OR (r.recorded_epoch=? AND r.id<?))';array_push($args,(int)$m[1],(int)$m[1],$m[2]);
    }
    $rows=vp3_desk_q_v1($pdo,"SELECT r.id,r.destination,r.delivered_epoch,r.recorded_epoch,r.receipt_url,r.actor_id,u.display_name AS actor
        FROM vp3_desk_delivery_receipts_v1 r LEFT JOIN users u ON u.id=r.actor_id WHERE r.delivery_node_id=?".$where.' ORDER BY r.recorded_epoch DESC,r.id DESC LIMIT 26',$args)->fetchAll(PDO::FETCH_ASSOC);
    $items=array_slice($rows,0,25);$last=end($items);
    return ['ok'=>true,'items'=>$items,'next'=>count($rows)>25?$last['recorded_epoch'].':'.$last['id']:''];
}
