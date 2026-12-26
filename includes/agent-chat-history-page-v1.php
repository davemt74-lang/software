<?php
declare(strict_types=1);

final class Vp3ChatCardTimings
{
    private ?string $active = null;
    private int $started = 0;
    private array $elapsed = [];

    /** Callers pass fixed handler labels only. Measurements live for one history request. */
    public function start(?string $type): void
    {
        $now = hrtime(true);
        if ($this->active !== null) {
            $this->elapsed[$this->active] = ($this->elapsed[$this->active] ?? 0) + $now - $this->started;
        }
        $this->started = $now;
        $this->active = $type;
    }

    public function serverTiming(): string
    {
        $this->start(null);
        arsort($this->elapsed, SORT_NUMERIC);
        $metrics = [];
        foreach ($this->elapsed as $type => $nanoseconds) {
            $metrics[] = sprintf('card_%s;dur=%.1F', $type, $nanoseconds / 1e6);
        }
        return implode(', ', $metrics);
    }
}

/** Private cards need a fresh proof before any saved content can leave
 * the server. Only an empty slot travels on first paint. */
function vp3_chat_history_brief_v1(array $row): bool
{
    if(($row['role']??null)!=='assistant')return false;
    $context=json_decode((string)($row['context_json']??''),true,32);
    return ($context['source']??null)==='agent_initiative_morning_brief';
}

function vp3_chat_history_finding_v1(array $row,?bool &$specialist=null): bool
{
    $specialist=false;
    if (($row['role']??null)!=='assistant') return false;
    $context=json_decode((string)($row['context_json']??''),true,32);
    $specialist=($context['source']??null)==='specialist_event_v1';
    return $specialist||($context['initiative_output']['type']??null)==='initiative_coordination'
        || (($context['initiative_coordination_reply_v1']??null)===true
            && ($context['initiative_coordination_source_changed_v1']??null)!==true);
}

/** Both Chat controllers check conversation access again before this read.
 * Never trust the old projection or a caller's copy of a finding. */
function vp3_chat_history_findings_v1(PDO $pdo,array $user,int $agent,int $cid,array $input): array
{
    $ids=$input['message_ids']??null;
    if (!is_array($ids)||!array_is_list($ids)||!$ids||count($ids)>15) {
        throw new RuntimeException('Invalid history card selection.',422);
    }
    foreach ($ids as $id) {
        if (!is_int($id)||$id<1||$id>9007199254740991) throw new RuntimeException('Invalid history card id.',422);
    }
    if (vp3_participant_scope_v1()!==null||vp3_participant_chat_actor_v1($pdo,$user,$input)!==null) {
        throw new RuntimeException('Private Chat access changed.',403);
    }
    $params=implode(',',array_fill(0,count($ids),'?'));
    $query=$pdo->prepare("SELECT id,role,message,context_json,created_at FROM chat_messages
        WHERE conversation_id=? AND role='assistant' AND id IN ($params) ORDER BY id");
    $query->execute([$cid,...$ids]);
    $rows=array_values(array_filter($query->fetchAll(PDO::FETCH_ASSOC),static function(array $row)use($input):bool {
        if(($input['briefs']??false)===true)return vp3_chat_history_brief_v1($row);
        if(!vp3_chat_history_finding_v1($row,$specialist))return false;
        // Older clients send all deferred findings in a single batch.
        return ($input['specialist_events']??false)!==true||$specialist;
    }));
    $timings=new Vp3ChatCardTimings();
    $messages=vp3_agent_chat_history_content_v2160($pdo,$user,$agent,$cid,$rows,$input,$timings);
    $metrics=$timings->serverTiming();
    if ($metrics!=='') header('Server-Timing: '.$metrics,false);
    return ['ok'=>true,'conversation_id'=>$cid,'agent_id'=>$agent,'messages'=>$messages];
}

/** Caller must first authorize the live account, Agent and conversation. */
function vp3_chat_history_window_v1(PDO $pdo,int $conversation,array $input,int $owner=0,int $agent=0): array
{
    $position=static function(mixed $value): int {
        if(is_string($value)&&preg_match('/^[1-9][0-9]{0,15}$/D',$value))$value=(int)$value;
        if(!is_int($value)||$value<0||$value>9007199254740991)throw new RuntimeException('Invalid history position.',422);
        return $value;
    };
    $before=$position($input['before_message_id']??0);$after=$position($input['after_message_id']??0);
    if($before&&$after)throw new RuntimeException('Choose one history direction.',422);
    $latestQuery=$pdo->prepare('SELECT COALESCE(MAX(id),0) FROM chat_messages WHERE conversation_id=?');
    $latestQuery->execute([$conversation]);$latest=(int)$latestQuery->fetchColumn();
    $through=$position($input['through_message_id']??0);if($through)$latest=min($latest,$through);
    $unread=0;
    // A slow-chat recovery starts at the same unread anchor. Subsequent pages keep their usual size.
    $limit=!$before&&!$after&&($input['compact_history']??false)===true ? 3 : 15;
    if(!$before&&!$after&&empty($input['source_message_id'])&&$owner>0){
        require_once __DIR__.'/agent-chat-read-v1.php';
        if(vp3_chat_read_schema_ready_v1($pdo)){
            $eligible=vp3_chat_read_eligible_sql_v1($pdo);
            $q=$pdo->prepare("SELECT m.id FROM chat_messages m LEFT JOIN agent_chat_read_receipts_v1 r
                ON r.owner_user_id=? AND r.agent_id=? AND r.conversation_id=m.conversation_id AND r.message_id=m.id
                WHERE m.conversation_id=? AND m.id<=? AND ($eligible) AND r.message_id IS NULL ORDER BY m.id ASC LIMIT 1");
            $q->execute([$owner,$agent,$conversation,$latest]);$unread=(int)$q->fetchColumn();
        }
    }
    // IDs match live delivery. Capture the high-water mark before the window so
    // arriving posts cannot disappear into an unloaded historical gap.
    $forward=$after>0||$unread>0;
    $where='conversation_id=? AND id<=?';$params=[$conversation,$latest];
    if($before){$where.=' AND id<?';$params[]=$before;}
    elseif($after){$where.=' AND id>?';$params[]=$after;}
    elseif($unread){$where.=' AND id>=?';$params[]=$unread;}
    $q=$pdo->prepare('SELECT id,role,message,context_json,created_at FROM chat_messages WHERE '.$where
        .' ORDER BY id '.($forward?'ASC':'DESC').' LIMIT '.($limit+1));
    $q->execute($params);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$extra=count($rows)>$limit;
    if($extra)array_pop($rows);
    // The first rows in query order are nearest the landing point, whether
    // that's oldest unread or the newest post. Page before the first distant
    // briefing so its live source checks don't hold up the visible messages.
    $resume=null;
    $deferBriefs=($input['defer_briefs']??false)===true;
    if(!$deferBriefs && ($input['start_main_feed']??false)===true&&!$before&&!$after&&!$through
        &&empty($input['source_message_id'])&&$limit===15){
        foreach(array_slice($rows,6,null,true) as $index=>$candidate){
            if(($candidate['role']??'')!=='assistant'||!str_contains((string)$candidate['context_json'],'agent_initiative_morning_brief'))continue;
            $context=json_decode((string)$candidate['context_json'],true,32);
            if(($context['source']??null)!=='agent_initiative_morning_brief')continue;
            $resume=$forward?'newer':'older';
            $rows=array_slice($rows,0,$index);
            $extra=true;
            break;
        }
    }
    if(!$forward)$rows=array_reverse($rows);
    $first=$rows?(int)$rows[0]['id']:0;$last=$rows?(int)$rows[count($rows)-1]['id']:0;
    $older=$extra;
    if($forward){$q=$pdo->prepare('SELECT 1 FROM chat_messages WHERE conversation_id=? AND id<? LIMIT 1');$q->execute([$conversation,$first]);$older=(bool)$q->fetchColumn();}
    $pending=[];
    if(!$before&&!$after){
        $q=$pdo->prepare("SELECT id FROM chat_messages WHERE conversation_id=? AND id<=? AND role='assistant'
            AND TRIM(message)='' AND (context_json IS NULL OR context_json='' OR context_json='{}') ORDER BY id DESC LIMIT 40");
        $q->execute([$conversation,$latest]);$pending=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
    }
    // Keep paging, unread and sync cursors on the original saved ids. Direct
    // links and reply recovery still need the entire verified source up front.
    $deferFindings=($input['defer_findings']??false)===true;
    if (($deferFindings||$deferBriefs)&&!$before&&!$after&&!$through
        &&empty($input['source_message_id'])) {
        foreach ($rows as $i=>$row) {
            $brief=$deferBriefs&&vp3_chat_history_brief_v1($row);
            if (!$brief && (!$deferFindings||!vp3_chat_history_finding_v1($row,$specialist))) continue;
            $rows[$i]=['id'=>(int)$row['id'],'role'=>'assistant','message'=>'','context_json'=>'{}',
                'created_at'=>$row['created_at'],'finding_pending'=>true,'brief_pending'=>$brief,
                'specialist_pending'=>!$brief&&$specialist];
        }
    }
    return ['rows'=>$rows,'page'=>['version'=>1,'has_more'=>$older,'before_message_id'=>$first,'limit'=>$limit,
        'has_newer'=>$forward?$extra:$last<$latest,'after_message_id'=>$last,'latest_message_id'=>$latest,
        'oldest_unread_message_id'=>$unread,'pending_message_ids'=>$pending]+($resume?['resume_history'=>$resume]:[])];
}
