<?php
declare(strict_types=1);

/** Only call after the canonical reply loader has reverified the owner and all sources. */
function vp3_decision_evidence_v1(array $verified,string $question): array
{
    $goal=$verified['goal']??[];
    $primary=$goal['primary']??'';
    $source=$verified['evidence'][$primary]??[];
    $priority=$source['priority']??$goal['coordination_priority']??'normal';
    $conflict=($goal['coordination_route']['trigger']??'')==='conflict';
    $out=['priority'=>$conflict?'high':(in_array($priority,['high','normal','low'],true)?$priority:'normal'),
        'conflict'=>$conflict,'anchors'=>[]];
    $due=$source['due_at']??$source['task_attention']['due_at']??null;
    if(is_string($due)&&preg_match('/^\d{4}-\d\d-\d\d[T ]\d\d:\d\d:\d\d(?:Z|[+-]\d\d:\d\d)?$/D',$due)){
        try{$out['due']=(new DateTimeImmutable($due,new DateTimeZone('UTC')))->getTimestamp();}
        catch(Exception){}
    }
    // Shared wording alone is insufficient. Require a common current record and revision.
    $question=mb_strtolower(trim(preg_replace('/\s+/u',' ',$question)??$question));
    $revisions=$verified['result']['initiative_tool_result']['output']['evidence_revisions']??[$primary=>$source['revision']??''];
    foreach($revisions as $ref=>$revision){
        if(count($out['anchors'])>=5||!is_string($ref)||!$ref||!is_string($revision)||!$revision
            ||($verified['evidence'][$ref]['revision']??null)!==$revision)continue;
        $out['anchors'][]=hash('sha256',json_encode([$ref,$revision,$question],JSON_THROW_ON_ERROR));
    }
    return $out;
}

/** Current verified window only. The specialist detail pages keep their original message cursors. */
function vp3_decision_rank_v1(array $specialists,string $focus,int $now): array
{
    $ranked=[];$seen=[];
    $words=array_unique(preg_split('/[^\pL\pN]+/u',mb_strtolower($focus),-1,PREG_SPLIT_NO_EMPTY)?:[]);
    $words=array_filter($words,static fn($x)=>mb_strlen($x)>=3&&!in_array($x,['and','the','for','with','today','this'],true));
    foreach($specialists as $row){
        foreach($row['open_engagements']??[] as $item){
            $id=$item['message_id']??0;
            if(!is_int($id)||$id<1||isset($seen[$id]))continue;
            $seen[$id]=true;
            $meta=$item['decision']??[];$due=$meta['due']??null;
            $text=mb_strtolower(($item['title']??'').' '.($item['question']??'').' '.($row['id']??''));
            $match=$words&&array_intersect($words,preg_split('/[^\pL\pN]+/u',$text)?:[]);
            [$rank,$why]=match(true){
                $due!==null&&$due<=$now=>[0,'Overdue'],
                $due!==null&&$due<=$now+3600=>[1,'Due within an hour'],
                !empty($meta['conflict'])=>[2,'Scheduling conflict'],
                ($meta['priority']??'')==='high'=>[3,'High priority'],
                $due!==null&&$due<=$now+86400=>[4,'Due within a day'],
                (bool)$match=>[5,'Matches your focus'],
                ($meta['priority']??'')==='low'=>[7,'Optional'],
                default=>[6,'Awaiting your reply']
            };
            $ranked[]=['id'=>$id,'why'=>$why,'specialists'=>[$row['id']],'anchors'=>$meta['anchors']??[],
                'sort'=>[$rank,$due??PHP_INT_MAX,$id]];
        }
    }
    usort($ranked,static fn($a,$b)=>$a['sort']<=>$b['sort']);
    $groups=[];$keys=[];
    foreach($ranked as $item){
        $match=null;
        foreach($item['anchors'] as $key)if(isset($keys[$key])){$match=$keys[$key];break;}
        if($match!==null){
            $groups[$match]['specialists']=array_values(array_unique([...$groups[$match]['specialists'],...$item['specialists']]));
        }else{
            foreach($item['anchors'] as $key)$keys[$key]=count($groups);
            unset($item['anchors'],$item['sort']);$groups[]=$item;
        }
    }
    return $groups;
}

/** Use existing read receipts and only expose counts plus exact local message IDs. */
function vp3_decision_catchup_v1(PDO $pdo,int $owner,int $aid,int $cid): array
{
    require_once __DIR__.'/agent-chat-read-v1.php';
    if(!vp3_chat_read_schema_ready_v1($pdo))return [];
    $eligible=vp3_chat_read_eligible_sql_v1($pdo);
    $source="JSON_EXTRACT(CASE WHEN JSON_VALID(m.context_json) THEN m.context_json ELSE '{}' END,'$.source')";
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite')$source="JSON_UNQUOTE($source)";
    $q=$pdo->prepare("SELECT m.id,m.role,$source AS origin FROM chat_messages m
        LEFT JOIN agent_chat_read_receipts_v1 r ON r.owner_user_id=? AND r.agent_id=?
          AND r.conversation_id=m.conversation_id AND r.message_id=m.id
        WHERE m.conversation_id=? AND ($eligible) AND r.message_id IS NULL ORDER BY m.id DESC LIMIT 51");
    $q->execute([$owner,$aid,$cid]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $groups=[];
    foreach(array_slice($rows,0,50) as $row){
        $type=$row['role']==='user'?'Phone':match($row['origin']){
            'agent_connection_gmail_first_review','agent_connection_gmail_inbox_update'=>'Gmail',
            'agent_initiative_morning_brief'=>'Briefing',
            'operator_callback_reminder','agent_phone_call','agent_voicemail'=>'Operator',
            default=>'Agent'
        };
        $groups[$type]??=['name'=>$type,'count'=>0];
        $groups[$type]['count']++;$groups[$type]['first']=(int)$row['id'];
    }
    return $groups?['items'=>array_values($groups),'more'=>count($rows)>50]:[];
}
