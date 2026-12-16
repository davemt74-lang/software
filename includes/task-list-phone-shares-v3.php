<?php
declare(strict_types=1);
require_once __DIR__.'/phone-transactions-v1.php';

/** A pairing grants nothing by itself. Each share binds one list and the current phone credential. */
function vp3_task_phone_shares_schema_v3(PDO $pdo): void
{
    $tail=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_task_phone_shares_v3(share_ref CHAR(32) PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,agent_scope_id BIGINT NOT NULL,list_id BIGINT NOT NULL,device_id CHAR(32) NOT NULL,credential_hash CHAR(64) NOT NULL,enabled INT NOT NULL DEFAULT 1,can_check INT NOT NULL DEFAULT 0,can_add INT NOT NULL DEFAULT 0,revision INT NOT NULL DEFAULT 1,created_epoch BIGINT NOT NULL,UNIQUE(owner_user_id,agent_scope_id,list_id,device_id),FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_task_phone_activity_v3(id CHAR(32) PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,agent_scope_id BIGINT NOT NULL,list_id BIGINT NOT NULL,device_name VARCHAR(48) NOT NULL,task_id BIGINT NOT NULL,operation VARCHAR(16) NOT NULL,created_epoch BIGINT NOT NULL,FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_task_phone_item_authors_v1(
        list_id BIGINT UNSIGNED NOT NULL, task_id BIGINT UNSIGNED NOT NULL, device_id CHAR(32) NOT NULL,
        credential_hash CHAR(64) NOT NULL, remove_ref CHAR(32) NOT NULL, PRIMARY KEY(list_id,task_id),
        FOREIGN KEY(list_id,task_id) REFERENCES agent_task_list_items_v1(list_id,task_id) ON DELETE CASCADE
    )$tail");
}
function vp3_task_phone_shares_ready_v3(): bool
{ return table_exists('agent_task_phone_shares_v3')&&table_exists('agent_task_phone_activity_v3')&&table_exists('agent_task_phone_item_authors_v1')&&table_exists('vp3_phone_devices_v1'); }
function vp3_task_phone_fingerprint_v3(array $d): string
{ return hash('sha256',$d['id'].':'.$d['token_hash']); }
function vp3_task_phone_owner_view_v3(PDO $pdo,array $u,array $p,int $listId,DateTimeImmutable $now): array
{
    $owner=(int)$u['id'];$agent=vp3_task_list_agent_v1($p);$list=vp3_task_controls_record_v1($pdo,$u,$p,'list',$listId);
    $q=$pdo->prepare('SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? ORDER BY device_name,id LIMIT 101');$q->execute([$owner]);$devices=[];$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    foreach(array_slice($rows,0,100) as $d){
        $g=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_phone_shares_v3 WHERE owner_user_id=? AND agent_scope_id=? AND list_id=? AND device_id=?',[$owner,$agent,$listId,$d['id']]);
        $available=$d['device_status']==='approved'&&(int)$d['expires_at']>$now->getTimestamp();$bound=$g&&hash_equals($g['credential_hash'],$d['token_hash']);
        $devices[]=['id'=>$d['id'],'name'=>$d['device_name'],'available'=>$available,'fingerprint'=>vp3_task_phone_fingerprint_v3($d),'enabled'=>$bound&&(bool)$g['enabled'],'can_check'=>$bound&&(bool)$g['can_check'],'can_add'=>$bound&&(bool)$g['can_add'],'revision'=>(int)($g['revision']??0)];
    }
    $q=$pdo->prepare('SELECT * FROM agent_task_phone_activity_v3 WHERE owner_user_id=? AND agent_scope_id=? AND list_id=? ORDER BY created_epoch DESC,id DESC LIMIT 20');$q->execute([$owner,$agent,$listId]);$activity=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $e)try{$r=vp3_task_controls_record_v1($pdo,$u,$p,'task',(int)$e['task_id']);$activity[]=['phone'=>$e['device_name'],'title'=>$r['title'],'operation'=>$e['operation'],'created_epoch'=>(int)$e['created_epoch']];}catch(RuntimeException $e){if(!in_array($e->getCode(),[403,404],true))throw $e;}
    return ['ok'=>true,'record'=>$list,'devices'=>$devices,'more_devices'=>count($rows)>100,'activity'=>$activity];
}
function vp3_task_phone_owner_execute_v3(PDO $pdo,array $u,array $p,int $cid,array $input,DateTimeImmutable $now): array
{
    if(!vp3_task_phone_shares_ready_v3())throw new RuntimeException('Run upgrade.php to enable list sharing.',503);
    $listId=vp3_task_controls_id_v1($input['id']??null);$owner=(int)$u['id'];$agent=vp3_task_list_agent_v1($p);
    if($input['action']==='share_read')return vp3_task_phone_owner_view_v3($pdo,$u,$p,$listId,$now);
    $changes=$input['shares']??null;$key=$input['request_id']??'';
    if(!is_array($changes)||!array_is_list($changes)||count($changes)<1||count($changes)>20||!is_string($key)||!preg_match('/\A[A-Za-z0-9:_-]{8,80}\z/D',$key))throw new InvalidArgumentException('Review 1–20 phone permissions before saving.');
    $hash=hash('sha256',json_encode([$cid,$input],JSON_THROW_ON_ERROR));$pdo->beginTransaction();
    try{
        if(!reminder_owner_lock_v1($pdo,$owner))throw new RuntimeException('Account unavailable.',403);vp3_task_controls_scope_v1($pdo,$u,$p,$cid);$list=vp3_task_controls_record_v1($pdo,$u,$p,'list',$listId);
        $prior=vp3_task_row_v3($pdo,'SELECT payload_hash FROM agent_task_control_requests_v1 WHERE owner_user_id=? AND agent_scope_id=? AND request_key=?',[$owner,$agent,$key]);
        if($prior){if(!hash_equals($prior['payload_hash'],$hash))throw new RuntimeException('This sharing request changed.',409);$out=vp3_task_phone_owner_view_v3($pdo,$u,$p,$listId,$now);$pdo->commit();return $out+['message'=>'Phone permissions already saved.'];}
        if(!is_string($input['revision']??null)||!hash_equals($list['revision'],$input['revision']))throw new RuntimeException('The list changed. Review sharing again.',409);
        $seen=[];$validated=[];
        foreach($changes as $c){
            if(!is_array($c)||array_diff(array_keys($c),['device_id','fingerprint','enabled','can_check','can_add','expected_revision'])||!is_bool($c['enabled']??null)||!is_bool($c['can_check']??null)||!is_bool($c['can_add']??null)||!is_int($c['expected_revision']??null))throw new InvalidArgumentException('Choose valid phone permissions.');
            $id=vp3_task_ref_v3($c['device_id']??null);if(isset($seen[$id]))throw new InvalidArgumentException('Choose each phone once.');$seen[$id]=true;
            $d=vp3_task_row_v3($pdo,'SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND id=?',[$owner,$id]);if(!$d)throw new RuntimeException('Phone unavailable.',403);
            $g=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_phone_shares_v3 WHERE owner_user_id=? AND agent_scope_id=? AND list_id=? AND device_id=?',[$owner,$agent,$listId,$id]);
            if((int)($g['revision']??0)!==$c['expected_revision']||!is_string($c['fingerprint']??null)||!hash_equals(vp3_task_phone_fingerprint_v3($d),$c['fingerprint']))throw new RuntimeException('A phone connection or permission changed. Review sharing again.',409);
            if($c['enabled']&&($list['archived_at']!==null||$d['device_status']!=='approved'||(int)$d['expires_at']<=$now->getTimestamp()))throw new RuntimeException('Restore the list and approve this phone before sharing.',409);
            $validated[]=[$c,$d,$g];
        }
        foreach($validated as [$c,$d,$g]){
            $enabled=(int)$c['enabled'];$check=$enabled?(int)$c['can_check']:0;$add=$enabled?(int)$c['can_add']:0;
            if($g){$ref=$enabled&&(!(int)$g['enabled']||!hash_equals($g['credential_hash'],$d['token_hash']))?bin2hex(random_bytes(16)):$g['share_ref'];
                $pdo->prepare('UPDATE agent_task_phone_shares_v3 SET share_ref=?,credential_hash=?,enabled=?,can_check=?,can_add=?,revision=revision+1 WHERE owner_user_id=? AND agent_scope_id=? AND list_id=? AND device_id=?')->execute([$ref,$d['token_hash'],$enabled,$check,$add,$owner,$agent,$listId,$d['id']]);
            }else $pdo->prepare('INSERT INTO agent_task_phone_shares_v3(share_ref,owner_user_id,agent_scope_id,list_id,device_id,credential_hash,enabled,can_check,can_add,created_epoch) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([bin2hex(random_bytes(16)),$owner,$agent,$listId,$d['id'],$d['token_hash'],$enabled,$check,$add,$now->getTimestamp()]);
        }
        $pdo->prepare('INSERT INTO agent_task_control_requests_v1(owner_user_id,agent_scope_id,request_key,payload_hash,result_json,created_at) VALUES(?,?,?,?,?,?)')->execute([$owner,$agent,$key,$hash,'{}',reminder_utc_v1($now)]);
        $out=vp3_task_phone_owner_view_v3($pdo,$u,$p,$listId,$now);$pdo->commit();return $out+['message'=>'Saved permissions for the selected phones.'];
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function vp3_task_phone_grant_v3(PDO $pdo,array $d,string $ref): array
{
    $g=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_phone_shares_v3 WHERE share_ref=? AND owner_user_id=? AND device_id=?',[$ref,(int)$d['owner_user_id'],$d['id']]);
    if(!$g||!(int)$g['enabled']||!hash_equals($g['credential_hash'],$d['token_hash']))throw new RuntimeException('Shared list unavailable.',404);
    $u=vp3_task_owner_current_v3($pdo,(int)$g['owner_user_id'],(int)$g['agent_scope_id']);$p=vp3_task_principal_v3((int)$g['owner_user_id'],(int)$g['agent_scope_id']);
    $list=vp3_task_controls_record_v1($pdo,$u,$p,'list',(int)$g['list_id']);if($list['archived_at']!==null)throw new RuntimeException('Shared list unavailable.',404);
    return [$g,$u,$p,$list];
}
function vp3_task_phone_list_revision_v3(array $g,array $list): string
{ return hash('sha256',$g['share_ref'].':'.$g['revision'].':'.$list['revision']); }
/** A current arrival can reorder only items already visible through this exact grant. */
function vp3_task_phone_item_page_v3(PDO $pdo,array $g,int|string $after):array
{
    $matches=[];$notice=null;
    if((int)$g['agent_scope_id']===0&&schema_metadata_table_exists($pdo,'agent_item_place_notice_v1')){
        $links=vp3_phone_sql_v1($pdo,'SELECT p.task_id,p.conversation_id,n.notice_ref FROM agent_place_list_phone_v1 n
            JOIN agent_item_place_notice_v1 f ON f.notice_ref=n.notice_ref JOIN agent_item_places_v1 p ON p.version=f.version
            WHERE n.share_ref=? AND n.owner_user_id=? AND n.created_epoch>? AND p.list_id=? AND p.device_id=? AND p.credential_hash=? ORDER BY p.task_id',
            [$g['share_ref'],$g['owner_user_id'],time()-3600,$g['list_id'],$g['device_id'],$g['credential_hash']])->fetchAll(PDO::FETCH_ASSOC);
        if($links){
            require_once __DIR__.'/trip-checklist-recap-v1.php';
            $uid=(int)$g['owner_user_id'];$list=(int)$g['list_id'];$allowed=[];
            $open=array_column(vp3_place_list_items_v1($pdo,$uid,$list),'id','id');
            foreach($links as $link){
                $cid=(int)$link['conversation_id'];$id=(int)$link['task_id'];
                $allowed[$cid]??=vp3_checklist_recap_allowed_v1($pdo,$uid,$cid,$list);
                if(isset($open[$id])&&$allowed[$cid]){$matches[$id]=true;$notice=$link['notice_ref'];}
            }
        }
    }
    if(!$matches){
        if(!is_int($after))throw new RuntimeException('The arrival list changed. Refresh it.',409);
        $ids=vp3_phone_sql_v1($pdo,'SELECT task_id FROM agent_task_list_items_v1 WHERE list_id=? AND task_id>? ORDER BY task_id LIMIT 51',[$g['list_id'],$after])->fetchAll(PDO::FETCH_COLUMN);
        return [$ids,[],count($ids)>50?(int)$ids[49]:null];
    }
    // Bind paging to the arrival and matching set. A completion or a new arrival requires a fresh page.
    $stamp=substr(hash('sha256',$notice.':'.implode(',',array_keys($matches))),0,32);
    if($after!==0){
        if(!is_string($after)||!preg_match('/^([a-f0-9]{32}):([01]):([1-9][0-9]*)$/D',$after,$m)||$m[1]!==$stamp)
            throw new RuntimeException('The arrival list changed. Refresh it.',409);
        $phase=(int)$m[2];$last=(int)$m[3];
    }else{$phase=0;$last=0;}
    $ids=$phase===0?array_values(array_filter(array_keys($matches),static fn($id)=>$id>$last)):[];
    if(count($ids)<51){
        // Read the ordinary keyset in bounded pages. Focused items were already emitted.
        $ordinary=$phase===1?$last:0;
        do{
            $batch=vp3_phone_sql_v1($pdo,'SELECT task_id FROM agent_task_list_items_v1 WHERE list_id=? AND task_id>? ORDER BY task_id LIMIT 51',
                [$g['list_id'],$ordinary])->fetchAll(PDO::FETCH_COLUMN);
            foreach($batch as $id){$ordinary=(int)$id;if(!isset($matches[$ordinary]))$ids[]=$ordinary;}
        }while(count($ids)<51&&count($batch)===51);
    }
    $next=count($ids)>50?$stamp.':'.(isset($matches[$ids[49]])?'0':'1').':'.$ids[49]:null;
    return [$ids,$matches,$next];
}
function vp3_task_phone_public_list_v3(PDO $pdo,array $g,array $u,array $p,array $list,int|string $after=0,string $view='all'): array
{
    $items=[];$followthrough=vp3_task_ft_ready_v4();
    do{
        [$ids,$matches,$next]=vp3_task_phone_item_page_v3($pdo,$g,$after);
        $page=array_slice($ids,0,50);$authors=[];
        if($view!=='all'&&$followthrough&&$page){
            $marks=implode(',',array_fill(0,count($page),'?'));
            $q=$pdo->prepare("SELECT task_id,assignee_ref FROM agent_task_list_assignments_v4 WHERE owner_user_id=? AND agent_scope_id=? AND list_id=? AND task_id IN ($marks)");
            $q->execute([$g['owner_user_id'],$g['agent_scope_id'],$g['list_id'],...$page]);
            $assignments=$q->fetchAll(PDO::FETCH_KEY_PAIR);
            $wanted=$view==='mine'?$g['share_ref']:null;
            $page=array_values(array_filter($page,static fn($id)=>($assignments[$id]??null)===$wanted));
        }
        if($page&&$g['can_add']){
            $marks=implode(',',array_fill(0,count($page),'?'));
            $q=$pdo->prepare("SELECT task_id,remove_ref FROM agent_task_phone_item_authors_v1 WHERE list_id=? AND device_id=? AND credential_hash=? AND task_id IN ($marks)");
            $q->execute([$list['id'],$g['device_id'],$g['credential_hash'],...$page]);
            $authors=$q->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        $proposals=$followthrough?vp3_replacement_page_v1($pdo,(int)$list['id'],$page):[];
        $options=$followthrough?vp3_replacement_list_options_v1($pdo,$list['id'],$page):[];
        foreach($page as $id)try{
            $r=vp3_task_controls_record_v1($pdo,$u,$p,'task',(int)$id);if($r['archived_at']!==null)continue;
            $ft=$followthrough?vp3_task_ft_public_v4($pdo,$g,$r,$proposals[$id]??null):null;
            $option=$options[$id]??null;
            if($ft&&$option){
                if($option['replacement']!==null)$ft['approved_replacement']=['name'=>$option['replacement'],'version'=>$option['version']];
                if($option['picked_up']!==null&&$r['status']==='completed'&&$ft['assignment_revision']===(int)$option['assignment_revision'])
                    $ft['picked_up']=$option['picked_up'];
            }
            if($view!=='all'&&(in_array($r['status'],['completed','cancelled'],true)
                ||($ft['assignment']??'unassigned')!==($view==='mine'?'this_phone':'unassigned')))continue;
            $items[]=['id'=>$r['id'],'title'=>$r['title'],'status'=>$r['status'],'priority_rating'=>$r['priority_rating'],'due_at'=>$r['due_at'],'revision'=>$r['revision']]+(isset($authors[$id])?['remove_ref'=>$authors[$id]]:[])+(isset($matches[$id])?['matches_arrival'=>true]:[])+($ft?['followthrough'=>$ft]:[]);
        }catch(RuntimeException $e){if(!in_array($e->getCode(),[403,404],true))throw $e;}
        $after=$next;
    }while($view!=='all'&&!$items&&$next!==null);
    $practice=vp3_shopping_run_v1($pdo,$list['id']);
    $lesson=[];
    if($practice){
        $progress=vp3_shopping_progress_v1($practice);
        if(!in_array($progress['target'],array_column($items,'id'),true))$progress['target']=null;
        $lesson=['practice'=>$progress];
    }
    return $lesson+['ref'=>$g['share_ref'],'name'=>$list['title'],'revision'=>vp3_task_phone_list_revision_v3($g,$list),'share_revision'=>(int)$g['revision'],'can_check'=>(bool)$g['can_check'],'can_add'=>(bool)$g['can_add'],'photo_enabled'=>table_exists('agent_task_replacement_photos_v1'),'replacements_enabled'=>table_exists('agent_task_replacements_v1'),'items'=>$items,'next_cursor'=>$next]+(vp3_task_ft_ready_v4()?['followthrough'=>['preferences'=>array_intersect_key(vp3_task_ft_pref_v4($pdo,$g),array_flip(['enabled','revision'])),'alerts_allowed'=>(bool)vp3_task_ft_settings_v4($pdo,(int)$g['owner_user_id'],(int)$g['agent_scope_id'],(int)$g['list_id'])['alerts']]]:[]);
}
/** The landing page gets labels and navigation targets only, scoped to the calling phone. */
function vp3_task_phone_resume_v3(PDO $pdo,array $device,array $input): array
{
    $result=['list'=>null,'decision'=>null];
    $bookmark=$input['share_ref']??'';
    if($bookmark!==''){
        try{
            [$grant,,,$list]=vp3_task_phone_grant_v3($pdo,$device,vp3_task_ref_v3($bookmark));
            $result['list']=['ref'=>$grant['share_ref'],'name'=>$list['title']];
        }catch(RuntimeException $e){if(!in_array($e->getCode(),[403,404],true))throw $e;}
    }
    if(!vp3_task_ft_ready_v4() || !table_exists('agent_task_replacements_v1'))return $result;
    $seen=$input['seen_skip']??0;
    if(!is_int($seen)||$seen<0)throw new InvalidArgumentException('Invalid decision pointer.');
    $rows=vp3_phone_sql_v1($pdo,"SELECT r.* FROM agent_task_phone_shares_v3 g
        JOIN agent_task_replacements_v1 r ON r.share_ref=g.share_ref AND r.owner_user_id=g.owner_user_id
            AND r.list_id=g.list_id AND r.agent_scope_id=g.agent_scope_id AND r.share_revision=g.revision
        JOIN agent_task_list_assignments_v4 a ON a.list_id=r.list_id AND a.task_id=r.task_id
            AND a.owner_user_id=r.owner_user_id AND a.agent_scope_id=r.agent_scope_id
        WHERE g.owner_user_id=? AND g.device_id=? AND g.credential_hash=? AND g.enabled=1 AND g.can_check=1
            AND ((r.decision IN ('use','remember','look') AND a.response='accepted' AND a.assignee_ref=g.share_ref AND a.revision=r.assignment_revision)
                OR (r.decision='skip' AND r.message_id>? AND a.assignee_ref IS NULL AND a.revision=r.assignment_revision+1))
            AND NOT EXISTS(SELECT 1 FROM agent_task_replacements_v1 newer WHERE newer.list_id=r.list_id AND newer.task_id=r.task_id AND newer.message_id>r.message_id)
        ORDER BY r.message_id DESC",[$device['owner_user_id'],$device['id'],$device['token_hash'],$seen])->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as $r){
        try{
            [$g,$u,$p,$list]=vp3_task_phone_grant_v3($pdo,$device,$r['share_ref']);
            $task=vp3_task_ft_member_v4($pdo,$u,$p,$list,(int)$r['task_id']);
            $ft=vp3_task_ft_public_v4($pdo,$g,$task,$r);
        }catch(RuntimeException $e){if(in_array($e->getCode(),[403,404],true))continue;throw $e;}
        $decision=$ft['replacement'];
        if(!$decision || ($decision['decision']==='use' && empty($decision['pickup_message'])))continue;
        $result['decision']=['ref'=>$g['share_ref'],'task_id'=>$task['id'],'message_id'=>(int)$r['message_id'],
            'choice'=>$decision['decision'],'original'=>$decision['original'],'suggestion'=>$decision['suggestion']];
        break;
    }
    return $result;
}

/** The cookie holder reaches only its current explicit list grants, never owner APIs or Chat. */
function vp3_task_phone_holder_v3(PDO $pdo,string $token,string $action,array $input,?DateTimeImmutable $now=null): array
{
    $now??=reminder_now_v1();$read=$action==='task_lists';$exact=$action==='task_list_read';
    $common=['device_id','generation'];$follow=in_array($action,['task_list_reply','task_list_preferences','task_list_remind','task_list_reminder_cancel'],true);
    $extra=match($action){'task_list_reply'=>['task_id','task_revision','assignment_revision','choice','text',...(($input['choice']??null)==='pickup'?['preference_version']:[]),...(($input['choice']??null)==='pickup_decision'?['decision_message']:[]),...(($input['choice']??null)==='replacement'?['photo']:[])],'task_list_preferences'=>['enabled','preference_revision'],'task_list_remind'=>['task_id','task_revision','assignment_revision','days','timezone'],'task_list_reminder_cancel'=>['task_id','task_revision','assignment_revision'],default=>[]};
    $fields=$read?[...$common,'cursor']:($exact?[...$common,'share_ref','cursor','view','photo_message']:[...$common,'share_ref','share_revision','request_id',...($follow?$extra:match($action){'task_list_check'=>['task_id','task_revision','done'],'task_list_remove'=>['task_id','task_revision','remove_ref'],default=>['title','list_revision']})]);
    if($action==='task_list_finish')$fields=[...$common,'share_ref','share_revision','after_stop','request_id'];
    if($action==='task_list_reply'&&in_array($input['choice']??'',['done','pickup','pickup_decision'],true))$fields[]='after_stop';
    if($action==='task_list_import')$fields=[...$common,'share_ref','share_revision','list_revision','request_id','titles'];
    if($action==='task_list_resume')$fields=[...$common,'share_ref','seen_skip'];
    if(!in_array($action,['task_lists','task_list_finish','task_list_import','task_list_resume','task_list_read','task_list_check','task_list_add','task_list_remove','task_list_reply','task_list_preferences','task_list_remind','task_list_reminder_cancel'],true)||array_diff(array_keys($input),$fields)||array_diff($common,array_keys($input)))throw new RuntimeException('Invalid shared list request.',422);
    if(!vp3_task_phone_shares_ready_v3())throw new RuntimeException('Upgrade required.',503);
    if(!vp3_phone_secret_valid_v1($token))throw new RuntimeException('Phone unavailable.',403);
    $hash=vp3_extension_hash_v2000($token);$hint=vp3_task_row_v3($pdo,'SELECT id,owner_user_id FROM vp3_phone_devices_v1 WHERE token_hash=?',[$hash]);if(!$hint)throw new RuntimeException('Phone unavailable.',403);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$input,$hash,$hint,$action,$read,$exact,$follow,$now):array{
        $owner=(int)$hint['owner_user_id'];vp3_phone_account_v1($pdo,$owner,true);
        $d=vp3_task_row_v3($pdo,'SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND id=?',[$owner,$hint['id']]);
        if(!$d||!hash_equals($d['token_hash'],$hash)||($input['device_id']??null)!==$d['id']||$d['device_status']!=='approved'||(int)$d['expires_at']<=$now->getTimestamp())throw new RuntimeException('Phone unavailable.',403);
        vp3_phone_generation_v1($d,$input);
        if($action==='task_list_resume')return vp3_task_phone_resume_v3($pdo,$d,$input);
        if($read){
            $cursor=$input['cursor']??'';if($cursor!=='')vp3_task_ref_v3($cursor);
            $q=$pdo->prepare('SELECT share_ref FROM agent_task_phone_shares_v3 WHERE owner_user_id=? AND device_id=? AND credential_hash=? AND enabled=1'.($cursor!==''?' AND share_ref<?':'').' ORDER BY share_ref DESC LIMIT 21');$q->execute([$owner,$d['id'],$hash,...($cursor!==''?[$cursor]:[])]);$rows=$q->fetchAll(PDO::FETCH_COLUMN);$out=[];
            foreach(array_slice($rows,0,20) as $ref)try{[$g,$u,$p,$list]=vp3_task_phone_grant_v3($pdo,$d,$ref);$out[]=['ref'=>$ref,'name'=>$list['title'],'can_check'=>(bool)$g['can_check'],'can_add'=>(bool)$g['can_add']];}catch(RuntimeException $e){if(!in_array($e->getCode(),[403,404],true))throw $e;}
            if(schema_metadata_table_exists($pdo,'agent_place_list_phone_v1')){
                foreach($out as &$entry){
                    $notice=vp3_task_row_v3($pdo,'SELECT created_epoch FROM agent_place_list_phone_v1 WHERE share_ref=? AND owner_user_id=? AND created_epoch>?',[$entry['ref'],$owner,$now->getTimestamp()-3600]);
                    if($notice)$entry['ready_epoch']=(int)$notice['created_epoch'];
                }
                unset($entry);
            }
            return ['lists'=>$out,'next_cursor'=>count($rows)>20?$rows[19]:null];
        }
        [$g,$u,$p,$list]=vp3_task_phone_grant_v3($pdo,$d,vp3_task_ref_v3($input['share_ref']??null));
        if($exact&&isset($input['photo_message'])){
            $mid=vp3_task_controls_id_v1($input['photo_message']);
            $r=vp3_task_row_v3($pdo,'SELECT task_id FROM agent_task_replacements_v1 WHERE message_id=? AND owner_user_id=? AND list_id=? AND share_ref=?',[$mid,$owner,$list['id'],$g['share_ref']]);
            if(!$r)throw new RuntimeException('Photo unavailable.',404);
            vp3_task_ft_member_v4($pdo,$u,$p,$list,(int)$r['task_id']);
            $photo=vp3_replacement_photo_v1($pdo,$mid);
            if($photo===null)throw new RuntimeException('Photo unavailable.',404);
            return ['photo'=>$photo];
        }
        if($action==='task_list_finish'||($exact&&($input['view']??null)==='checkout')){
            require_once __DIR__.'/shopping-trip-recap-v1.php';
            if($action==='task_list_finish')return vp3_shopping_finish_v1($pdo,$d,$g,$u,$p,$list,$input,$now);
            return ['list'=>vp3_shopping_checkout_v1($pdo,$g,$u,$p,$list)];
        }
        if($exact){$view=$input['view']??'all';if(!in_array($view,['all','mine','available'],true))throw new RuntimeException('Unknown list view.',422);$cursor=$input['cursor']??0;if(!(is_int($cursor)&&$cursor>=0)&&!(is_string($cursor)&&preg_match('/^[a-f0-9]{32}:[01]:[1-9][0-9]{0,18}$/D',$cursor)))throw new RuntimeException('Refresh shared list.',422);return ['list'=>vp3_task_phone_public_list_v3($pdo,$g,$u,$p,$list,$cursor,$view)];}
        if($follow)return vp3_task_ft_holder_locked_v4($pdo,$d,$g,$u,$p,$list,$action,$input,$now);
        if(!is_int($input['share_revision']??null)||$input['share_revision']!==(int)$g['revision'])throw new RuntimeException('List permissions changed.',409);
        $check=$action==='task_list_check';if(!(int)$g[$check?'can_check':'can_add'])throw new RuntimeException('This action has not been shared with this phone.',403);
        $key=$input['request_id']??'';if(!is_string($key)||!preg_match('/\A[A-Za-z0-9:_-]{8,80}\z/D',$key))throw new RuntimeException('Use a unique shared list request.',422);
        $request='phone:'.hash('sha256',$g['share_ref'].':'.$key);$signature=hash('sha256',json_encode([$action,$input,$hash],JSON_THROW_ON_ERROR));
        $task=null;
        if($check){
            $id=vp3_task_controls_id_v1($input['task_id']??null);if(!vp3_task_row_v3($pdo,'SELECT task_id FROM agent_task_list_items_v1 WHERE list_id=? AND task_id=?',[$list['id'],$id]))throw new RuntimeException('List item unavailable.',404);
            $task=vp3_task_controls_record_v1($pdo,$u,$p,'task',$id);if($task['archived_at']!==null)throw new RuntimeException('List item unavailable.',404);
            if(vp3_task_ft_ready_v4())vp3_task_ft_can_act_v4($g,vp3_task_ft_assignment_v4($pdo,$g,$id));
        }
        $prior=vp3_task_row_v3($pdo,'SELECT payload_hash,result_json FROM agent_task_control_requests_v1 WHERE owner_user_id=? AND agent_scope_id=? AND request_key=?',[$owner,(int)$g['agent_scope_id'],$request]);
        if($prior){if(!hash_equals($prior['payload_hash'],$signature))throw new RuntimeException('Shared list request changed.',409);return ['list'=>vp3_task_phone_public_list_v3($pdo,$g,$u,$p,$list),'replayed'=>true,'message'=>'This change was already saved.']+($action==='task_list_add'?['added_task_id'=>(int)(json_decode($prior['result_json'],true)['task_id']??0)]:[]);}
        $old=$GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410']??null;vp3_agent_memory_scope_set_current_v410($owner,(int)$g['agent_scope_id']);
        try{
            if($check){
                if(!is_bool($input['done']??null)||!is_string($input['task_revision']??null)||!hash_equals($task['revision'],$input['task_revision']))throw new RuntimeException('List item changed. Refresh it.',409);
                $status=$input['done']?'completed':'open';if(!agent_task_v123_update($u,$task['id'],$status,'connected_phone'))throw new RuntimeException('List update could not be verified.',409);$id=$task['id'];$operation=$input['done']?'completed':'reopened';$message='Item marked '.$operation.'.';
            }elseif($action==='task_list_remove'){
                $id=vp3_task_controls_id_v1($input['task_id']??null);
                $ref=vp3_task_ref_v3($input['remove_ref']??null);
                $task=vp3_task_ft_member_v4($pdo,$u,$p,$list,$id);
                $author=vp3_task_row_v3($pdo,'SELECT remove_ref FROM agent_task_phone_item_authors_v1 WHERE list_id=? AND task_id=? AND device_id=? AND credential_hash=?',[$list['id'],$id,$d['id'],$hash]);
                if(!$author)throw new RuntimeException('Only the phone that added this item can remove it.',403);
                if(!hash_equals($author['remove_ref'],$ref)||!is_string($input['task_revision']??null)||!hash_equals($task['revision'],$input['task_revision']))
                    throw new RuntimeException('The item changed. Refresh the list.',409);
                if(vp3_task_ft_ready_v4()){
                    foreach(['agent_task_list_assignments_v4','agent_task_list_reminders_v4'] as $table){
                        $pdo->prepare("DELETE FROM $table WHERE owner_user_id=? AND agent_scope_id=? AND list_id=? AND task_id=?")->execute([$owner,(int)$g['agent_scope_id'],$list['id'],$id]);
                    }
                }
                $pdo->prepare('DELETE FROM agent_task_phone_item_authors_v1 WHERE list_id=? AND task_id=?')->execute([$list['id'],$id]);
                $pdo->prepare('DELETE FROM agent_task_list_items_v1 WHERE list_id=? AND task_id=?')->execute([$list['id'],$id]);
                $operation='removed';$message='Item removed from this shared list.';
            }else{
                if(!is_string($input['list_revision']??null)||!hash_equals(vp3_task_phone_list_revision_v3($g,$list),$input['list_revision']))throw new RuntimeException('List changed. Refresh it.',409);
                $titles=$action==='task_list_import'?($input['titles']??null):[$input['title']??''];
                if(!is_array($titles)||!array_is_list($titles)||!$titles||count($titles)>30)throw new InvalidArgumentException('Review up to 30 items per import.');
                $added=0;
                foreach($titles as $index=>$title){
                    if(!is_string($title)||mb_strlen($title)>180)throw new InvalidArgumentException('Each item needs a title of up to 180 characters.');
                    $title=vp3_task_list_text_v1($title,180);if($title==='')throw new RuntimeException('Enter an item title.',422);
                    $existing=vp3_task_row_v3($pdo,'SELECT task_id FROM agent_task_list_items_v1 WHERE list_id=? AND item_key=?',[$list['id'],vp3_task_list_key_v1($title)]);
                    $itemKey=$action==='task_list_import'?hash('sha256',$request.':'.$index):$request;
                    $id=vp3_task_list_save_task_v1($pdo,$u,$p,$title,['id'=>$list['id']],$itemKey,0);
                    if($existing)continue;
                    $pdo->prepare('INSERT INTO agent_task_phone_item_authors_v1(list_id,task_id,device_id,credential_hash,remove_ref) VALUES(?,?,?,?,?)')->execute([$list['id'],$id,$d['id'],$hash,bin2hex(random_bytes(16))]);
                    vp3_task_controls_set_state_v1($pdo,$owner,(int)$g['agent_scope_id'],'task',$id,['priority_rating'=>$list['priority_rating'],'archived_at'=>null]);
                    $pdo->prepare('INSERT INTO agent_task_phone_activity_v3(id,owner_user_id,agent_scope_id,list_id,device_name,task_id,operation,created_epoch) VALUES(?,?,?,?,?,?,?,?)')->execute([bin2hex(random_bytes(16)),$owner,(int)$g['agent_scope_id'],$list['id'],$d['device_name'],$id,'added',$now->getTimestamp()]);
                    require_once __DIR__.'/paired-phone-agent-v1.php';
                    vp3_phone_list_added_v1($pdo,$d,$g,$list,$id,$title);
                    $added++;
                }
                $message=$action==='task_list_import'?"Added $added to ".$list['title'].'. Already on list: '.(count($titles)-$added).'.':($added?'Item added to the shared list.':'Item is already in this list.');
            }
        }finally{if($old===null)unset($GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410']);else $GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410']=$old;}
        if($check||$action==='task_list_remove')$pdo->prepare('INSERT INTO agent_task_phone_activity_v3(id,owner_user_id,agent_scope_id,list_id,device_name,task_id,operation,created_epoch) VALUES(?,?,?,?,?,?,?,?)')->execute([bin2hex(random_bytes(16)),$owner,(int)$g['agent_scope_id'],$list['id'],$d['device_name'],$id,$operation,$now->getTimestamp()]);
        if($check)vp3_task_ft_checked_v4($pdo,$g,$u,$p,$list,$id,$input['done'],$request,$now->getTimestamp());
        $pdo->prepare('INSERT INTO agent_task_control_requests_v1(owner_user_id,agent_scope_id,request_key,payload_hash,result_json,created_at) VALUES(?,?,?,?,?,?)')->execute([$owner,(int)$g['agent_scope_id'],$request,$signature,json_encode(['task_id'=>$id],JSON_THROW_ON_ERROR),reminder_utc_v1($now)]);
        return ['list'=>vp3_task_phone_public_list_v3($pdo,$g,$u,$p,$list),'replayed'=>false,'message'=>$message]+($action==='task_list_add'?['added_task_id'=>$id]:[]);
    });
}
