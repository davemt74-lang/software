<?php
declare(strict_types=1);
require_once __DIR__.'/agent-activity-scope-v1.php';
require_once __DIR__.'/agent-annotation-runtime-v1.php';

function vp3_annotation_scope_v1(PDO $pdo,array $scope): array
{
    $s=vp3_agent_activity_scope_v1($pdo,$scope['user'],(int)$scope['agent_id'],(int)$scope['conversation_id']);
    if($s['conversation_id']<1||!vp3_agent_chat_conversation_v380($pdo,$s['conversation_id'],(int)$s['user']['id'],$s['agent']))throw new RuntimeException('Choose a private Annotation Chat.',403);
    return $s;
}
function vp3_annotation_cursor_v1(?string $raw): ?array
{
    if($raw===null||$raw==='')return null;
    if(!preg_match('/\A([1-9][0-9]{0,15}):(browser|email|note):([a-f0-9]{32}|[0-9]{1,20})\z/D',$raw,$m)||($m[2]!=='note'&&!preg_match('/\A[a-f0-9]{32}\z/D',$m[3])))throw new InvalidArgumentException('Choose a saved Annotation history page.',422);
    if((int)$m[1]>9007199254740991||$m[2]==='note'&&filter_var(ltrim($m[3],'0'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])===false)throw new InvalidArgumentException('Choose a saved Annotation history page.',422);
    return ['at'=>(int)$m[1],'kind'=>$m[2],'id'=>$m[3]];
}
function vp3_annotation_sources_v1(array $scope):array
{
    $owner=(int)$scope['user']['id'];$agent=$scope['agent_id'];$chat=$scope['conversation_id'];
    return [
        'browser'=>['browser_page_captures_v1','SELECT c.* FROM browser_page_captures_v1 c','c.owner_user_id=? AND c.agent_id=? AND c.conversation_id=?','c.created_epoch','c.id',1000000,[$owner,$agent,$chat]],
        'email'=>['agent_gmail_captures_v1','SELECT c.* FROM agent_gmail_captures_v1 c','c.owner_user_id=? AND c.agent_id=? AND c.conversation_id=?','c.created_epoch','c.id',1,[$owner,$agent,$chat]],
        'note'=>['browser_capture_deliveries_r4','SELECT d.id,d.created_at,s.source_title,s.source_url,s.selected_text,s.user_note,d.chat_message_id FROM browser_capture_deliveries_r4 d JOIN browser_shares_v2010 s ON s.id=d.browser_share_id AND s.sender_user_id=d.owner_user_id AND s.deleted_at IS NULL','d.owner_user_id=? AND d.conversation_id=?','d.created_at','d.id',1000000,[$owner,$chat]],
    ];
}

/** Owner-authenticated history and current saved receipts; no inference, mailbox fetch, or schema write. */
function vp3_annotation_page_v1(PDO $pdo,array $scope,?string $before=null): array
{
    $scope=vp3_annotation_scope_v1($pdo,$scope);$cursor=vp3_annotation_cursor_v1($before);$raw=[];
    $definitions=vp3_annotation_sources_v1($scope);
    foreach($definitions as $kind=>[$table,$sql,$where,$time,$id,$unit,$args]){
        if(!table_exists($table)||$kind==='note'&&!table_exists('browser_shares_v2010'))continue;
        if($cursor){
            $bound=intdiv($cursor['at'],$unit);$exact=$cursor['at']%$unit===0;
            if($kind==='note')$bound=gmdate('Y-m-d H:i:s',$bound);
            if(!$exact||strcmp($kind,$cursor['kind'])<0){$where.=" AND $time<=?";$args[]=$bound;}
            elseif($kind===$cursor['kind']){$where.=" AND ($time<? OR ($time=? AND $id<?))";array_push($args,$bound,$bound,$kind==='note'?(int)$cursor['id']:$cursor['id']);}
            else{$where.=" AND $time<?";$args[]=$bound;}
        }
        $q=$pdo->prepare("$sql WHERE $where ORDER BY $time DESC,$id DESC LIMIT 9");$q->execute($args);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){$at=$kind==='note'?(int)strtotime($row['created_at'].' UTC')*1000000:(int)$row['created_epoch']*$unit;$key=$at.':'.$kind.':'.($kind==='note'?str_pad((string)$row['id'],20,'0',STR_PAD_LEFT):$row['id']);$raw[]=['kind'=>$kind,'row'=>$row,'at'=>$at,'key'=>$key];}
    }
    usort($raw,static fn($a,$b)=>($b['at']<=>$a['at'])?:strcmp($b['key'],$a['key']));$more=count($raw)>8;$raw=array_slice($raw,0,8);$items=[];$limited=false;
    foreach($raw as $record){try{$item=vp3_annotation_item_v1($pdo,$scope,$record);if($item!==null)$items[]=$item;else $limited=true;}
        catch(PDOException $e){throw $e;}
        catch(RuntimeException $e){if(!in_array($e->getCode(),[401,403,404,409],true))throw $e;$limited=true;}
        catch(DomainException|InvalidArgumentException|JsonException $e){$limited=true;}}
    vp3_annotation_scope_v1($pdo,$scope);
    return ['items'=>$items,'coverage'=>$limited?'limited':'ready','next_cursor'=>$more&&$raw?end($raw)['key']:null];
}
function vp3_annotation_item_v1(PDO $pdo,array $scope,array $entry): ?array
{
    $row=$entry['row'];$kind=$entry['kind'];$result=null;$source=[];$note='';$state=(string)($row['state']??'saved');$received='';$manual=$kind==='note';$gmailCard=null;
    if($kind==='browser'){
        $source=json_decode(ai_decrypt_secret($row['source_enc']),true,32,JSON_THROW_ON_ERROR);$result=empty($row['result_enc'])?null:json_decode(ai_decrypt_secret($row['result_enc']),true,32,JSON_THROW_ON_ERROR);
        if($state==='failed'&&!empty($row['answer_enc']))$received=mb_substr(ai_decrypt_secret($row['answer_enc']),0,2000);
    }elseif($kind==='email'){
        // A cold work-status request has not opened Gmail or its Chat tools.
        require_once __DIR__.'/agent-connection-email-chat-v1.php';
        require_once __DIR__.'/gmail-email-capture-v1.php';
        gmail_email_capture_reply_owner_surface_v1();
        $saved=json_decode(ai_decrypt_secret($row['capture_enc']),true,16,JSON_THROW_ON_ERROR);
        if(!is_array($saved)||!is_array($saved['source']??null)||!is_string($saved['selected_text']??null)||!is_string($saved['subject']??null)||!in_array($saved['mode']??null,['text','photo'],true))return null;
        $origin=$saved['source']+['expires'=>time()+900];
        $origin=gmail_email_capture_source_open_v1($scope['user'],bin2hex(ai_encrypt_secret(json_encode($origin,JSON_THROW_ON_ERROR))));
        if(!hash_equals($row['source_hash'],gmail_email_capture_source_hash_v1($origin,$scope['agent_id'],$scope['conversation_id'])))return null;
        gmail_email_capture_current_v1($pdo,$scope['user'],$scope['principal'],$scope['conversation_id'],$origin,static fn()=>vp3_annotation_scope_v1($pdo,$scope)!==[],false);
        $source=['title'=>$saved['subject'],'text'=>$saved['selected_text'],'url'=>'','mode'=>$saved['mode']];
        $manual=($saved['kind']??'analysis')==='annotation';
        if ($manual&&($state!=='saved'||!is_string($saved['note']??null))) return null;
        $note=$manual?$saved['note']:'';
        $result=$manual||empty($row['result_enc'])?null:json_decode(ai_decrypt_secret($row['result_enc']),true,32,JSON_THROW_ON_ERROR);
        if($state==='failed'&&!empty($row['answer_enc']))$received=mb_substr(ai_decrypt_secret($row['answer_enc']),0,2000);
        if(in_array($state,['ready','saved'],true)){
            // The same projection as Chat supplies the latest private note,
            // linked saved reading and native outcomes. It never expires a job,
            // fetches Gmail, creates a Chat card or acquires mutation locks.
            $gmailCard=gmail_email_capture_chat_resolve_v1($pdo,$scope['user'],$scope['agent_id'],$scope['conversation_id'],
                $row['id'],static fn()=>vp3_annotation_scope_v1($pdo,$scope)!==[],false,null,true,false,true)['card'];
            $source['title']=$gmailCard['subject'];$source['text']=$gmailCard['selected_text'];$note=$gmailCard['note'];
        }
    }else{$source=['title'=>$row['source_title'],'url'=>$row['source_url'],'text'=>$row['selected_text'],'mode'=>'text'];$note=$row['user_note'];}
    $title=vp3_agent_activity_text_v1($source['title']??'',190)?:'Saved Annotation';
    $summary=vp3_agent_activity_text_v1($gmailCard===null?($result['summary']??$note):($manual?$note:($gmailCard['summary']?:$note)),1500);
    $text=mb_substr((string)($source['text']??''),0,6000);$url=(string)($source['url']??'');$u=parse_url($url);
    if(!$u||!in_array($u['scheme']??'',['http','https'],true)||empty($u['host'])||isset($u['user'])||isset($u['pass']))$url='';
    $quotes=[];foreach($result['highlights']??[] as $highlight)if(is_string($highlight['quote']??null)&&$highlight['quote']!==''&&str_contains($text,$highlight['quote']))$quotes[]=mb_substr($highlight['quote'],0,300);
    $manualDetail='Owner annotation'.($summary!==''?': '.$summary:($gmailCard!==null&&$gmailCard['coverage']!==null?'. Saved highlight with a saved reading.':'. Saved highlight; no AI analysis.'));
    return ['id'=>$kind.':'.$row['id'],'kind'=>'annotation_capture','title'=>$title,'detail'=>$manual?$manualDetail:($summary?:($state==='failed'?'This attempt failed. Its received response is retained.':'Captured material for review.')),'actions'=>[],
        'annotation'=>['source_kind'=>$kind,'capture_kind'=>$manual?'annotation':'analysis','manual'=>$manual,'state'=>$state,'captured_at'=>gmdate('c',intdiv($entry['at'],1000000)),'source_url'=>$url,'selected_text'=>$text,'note'=>mb_substr($note,0,4096),'quotes'=>array_slice($quotes,0,4),'received_answer'=>$received,
            'next_step'=>$manual?'Review the owner’s saved note and selected source before preparing an action.':'Review the source and saved interpretation before preparing an action.','historical'=>true]
            +($gmailCard===null?[]:['gmail_capture_card_v1'=>$gmailCard])];
}
function vp3_annotation_status_v1(PDO $pdo,array $scope,?array $page=null): array
{
    $page??=vp3_annotation_page_v1($pdo,$scope);$counts=['ready'=>0,'failed'=>0,'working'=>0,'notes'=>0];
    foreach($page['items'] as $item){$a=$item['annotation'];if(!empty($a['manual'])||$a['source_kind']==='note')$counts['notes']++;elseif($a['state']==='ready')$counts['ready']++;elseif($a['state']==='failed')$counts['failed']++;elseif(in_array($a['state'],['dispatching','dispatched'],true))$counts['working']++;}
    return ['id'=>'annotation','state'=>$counts['working']?'working':($counts['ready']?'ready':'idle'),'detail'=>$counts['ready'].' saved readings ready to review · '.$counts['notes'].' notes · '.$counts['failed'].' failed attempts retained. Counts cover this history page.','progress'=>null,'annotation_counts'=>$counts];
}
/** OB1 reads bounded saved findings, with stable source revisions and no mailbox or website request. */
function vp3_coordination_annotation_sources_v1(PDO $pdo,array $scope,?array $refs): array
{
    if(!vp3_annotation_access_v1($pdo,$scope['user'])['allowed'])return ['items'=>[],'coverage'=>'unconfigured'];
    $page=$refs===null?vp3_annotation_page_v1($pdo,$scope):['items'=>[],'coverage'=>'ready'];$items=[];
    if($refs!==null)foreach($refs as $ref){$item=vp3_annotation_exact_v1($pdo,$scope,$ref);if($item!==null)$page['items'][]=$item;}
    foreach($page['items'] as $card){if($card['annotation']['state']!=='ready'&&empty($card['annotation']['manual'])&&$card['annotation']['source_kind']!=='note')continue;$ref='annotation:'.$card['id'];if($refs!==null&&!in_array($card['id'],$refs,true))continue;
        $item=vp3_coordination_source_item_v1($ref,'annotation',$card['title'],$card['detail'],$card['annotation']['next_step'],'',vp3_agent_activity_chat_href_v1($scope['agent_id'],$scope['conversation_id']).'&specialist=annotation','open','normal',[$card]);$item['trigger']='saved_finding';$items[$ref]=$item;
    }
    return ['items'=>$items,'coverage'=>$page['coverage']];
}

/** Exact saved references do not depend on the newest history page. */
function vp3_annotation_exact_v1(PDO $pdo,array $scope,string $ref): ?array
{
    $scope=vp3_annotation_scope_v1($pdo,$scope);
    if(!preg_match('/\A(browser|email|note):([a-f0-9]{32}|[1-9][0-9]{0,18})\z/D',$ref,$m)
        ||($m[1]==='note'?filter_var($m[2],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])===false:!preg_match('/\A[a-f0-9]{32}\z/D',$m[2])))return null;
    $owner=(int)$scope['user']['id'];$args=[$m[2],$owner,$scope['agent_id'],$scope['conversation_id']];$kind=$m[1];
    if($kind==='browser'){$table='browser_page_captures_v1';$sql='SELECT * FROM browser_page_captures_v1 WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=?';$unit=1000000;}
    elseif($kind==='email'){$table='agent_gmail_captures_v1';$sql='SELECT * FROM agent_gmail_captures_v1 WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=?';$unit=1;}
    else{$table='browser_capture_deliveries_r4';$sql='SELECT d.id,d.created_at,s.source_title,s.source_url,s.selected_text,s.user_note,d.chat_message_id FROM browser_capture_deliveries_r4 d JOIN browser_shares_v2010 s ON s.id=d.browser_share_id AND s.sender_user_id=d.owner_user_id AND s.deleted_at IS NULL WHERE d.id=? AND d.owner_user_id=? AND d.conversation_id=?';$args=[(int)$m[2],$owner,$scope['conversation_id']];$unit=1000000;}
    if(!table_exists($table))return null;$q=$pdo->prepare($sql);$q->execute($args);$row=$q->fetch(PDO::FETCH_ASSOC);if(!$row)return null;
    try{return vp3_annotation_item_v1($pdo,$scope,['kind'=>$kind,'row'=>$row,'at'=>$kind==='note'?(int)strtotime($row['created_at'].' UTC')*1000000:(int)$row['created_epoch']*$unit]);}
    catch(PDOException $e){throw $e;}
    catch(RuntimeException $e){if(!in_array($e->getCode(),[401,403,404,409],true))throw $e;return null;}
    catch(DomainException|InvalidArgumentException|JsonException){return null;}
}
