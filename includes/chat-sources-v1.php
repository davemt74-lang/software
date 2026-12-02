<?php
declare(strict_types=1);

require_once __DIR__.'/chat-sources-schema-v1.php';
require_once __DIR__.'/agent-annotation-workspace-v1.php';
require_once __DIR__.'/agent-connection-email-chat-v1.php';
require_once __DIR__.'/agent-gmail-documents-v1.php';

const VP3_CHAT_SOURCES_PROTOCOL_V1='vp3.chat-sources.v1';
const VP3_CHAT_SOURCES_MAX_V1=10;
const VP3_CHAT_SOURCES_BODY_V1=24000;
const VP3_CHAT_SOURCES_TEXT_V1=60000;

function vp3_chat_sources_hash_v1(mixed $value): string
{return hash('sha256',json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));}

function vp3_chat_sources_scope_v1(PDO $pdo,array $user,int $agent,int $chat): array
{
    if(defined('VP3_PHONE_AGENT_NATIVE_V1')||vp3_participant_scope_v1()!==null)throw new DomainException('Open your private owner Chat to select sources.',403);
    $scope=vp3_annotation_scope_v1($pdo,['user'=>$user,'agent_id'=>$agent,'conversation_id'=>$chat]);
    if(!has_permission('chat.access',$scope['user']))throw new DomainException('Chat access changed.',403);
    return $scope;
}

function vp3_chat_sources_token_v1(array $scope,string $type,array $value): string
{
    return bin2hex(ai_encrypt_secret(json_encode(['version'=>'chat-sources-v1','owner'=>(int)$scope['user']['id'],
        'agent'=>$scope['agent_id'],'chat'=>$scope['conversation_id'],'type'=>$type,'value'=>$value,'expires'=>time()+3600],JSON_THROW_ON_ERROR)));
}

function vp3_chat_sources_open_v1(array $scope,string $type,mixed $token): array
{
    if(!is_string($token)||strlen($token)>12000||strlen($token)%2||!preg_match('/\A[a-f0-9]+\z/D',$token))throw new DomainException('Choose a current source from the list.',422);
    $saved=json_decode(ai_decrypt_secret(hex2bin($token)),true,16);
    if(!is_array($saved)||($saved['version']??null)!=='chat-sources-v1'||($saved['owner']??null)!==(int)$scope['user']['id']
        ||($saved['agent']??null)!==$scope['agent_id']||($saved['chat']??null)!==$scope['conversation_id']||($saved['type']??null)!==$type
        ||!is_array($saved['value']??null)||!is_int($saved['expires']??null)||$saved['expires']<time()||$saved['expires']>time()+3600)
        throw new DomainException('This selection expired or belongs to another Chat. Select it again.',409);
    return $saved['value'];
}

function vp3_chat_sources_connection_v1(PDO $pdo,array $scope): array
{
    $row=agent_connections_find_v1($pdo,(int)$scope['user']['id'],'gmail');
    if(!$row)throw new DomainException('Connect Gmail with mail reading enabled to select emails.',409);
    return agent_connections_require_grant_v1($pdo,(int)$scope['user']['id'],(int)$row['id'],'read',$row['authorization_key'],false);
}

function vp3_chat_sources_origin_v1(array $connection,array $mail): array
{
    return ['kind'=>'email','connection'=>(int)$connection['id'],'grant'=>$connection['authorization_key'],
        'fingerprint'=>$connection['client_fingerprint'],'account'=>$connection['account_email'],
        'message'=>$mail['message_id'],'thread'=>$mail['thread_id']];
}

function vp3_chat_sources_email_item_v1(array $scope,array $connection,array $mail): array
{
    $origin=vp3_chat_sources_origin_v1($connection,$mail);
    return ['key'=>'email:'.$connection['id'].':'.$mail['message_id'],'kind'=>'email','title'=>$mail['subject']?:'Email',
        'from'=>$mail['from'],'received_at'=>$mail['received_at_ms']>0?gmdate('c',intdiv($mail['received_at_ms'],1000)):'',
        'snippet'=>$mail['snippet'],'source_chat_id'=>$scope['conversation_id'],'source_chat_title'=>'This Chat',
        'ref'=>vp3_chat_sources_token_v1($scope,'selection',$origin),'coverage'=>'not_read','attachment_count'=>null];
}

/** Metadata-only paginated Gmail search. No model request or attachment-body read. */
function vp3_chat_sources_emails_v1(PDO $pdo,array $scope,string $query='',?string $cursor=null,?callable $http=null): array
{
    $query=trim($query);if(mb_strlen($query)>500)throw new DomainException('Use a search up to 500 characters.',422);
    $connection=vp3_chat_sources_connection_v1($pdo,$scope);$parameters=['q'=>$query,'maxResults'=>10];
    if($cursor!==null&&$cursor!==''){
        $page=vp3_chat_sources_open_v1($scope,'emails-page',$cursor);
        if(($page['query']??null)!==$query||($page['connection']??null)!==(int)$connection['id']||($page['grant']??null)!==$connection['authorization_key']
            ||!is_string($page['page']??null)||strlen($page['page'])>2000)throw new DomainException('Restart this email search.',409);
        $parameters['pageToken']=$page['page'];
    }
    $access=agent_connections_access_v1((int)$scope['user']['id'],(int)$connection['id'],'read',$http,$connection['authorization_key']);
    $listed=agent_connection_gmail_api_v1($access['access_token'],'/messages?'.http_build_query($parameters,'','&',PHP_QUERY_RFC3986),null,$http);
    $items=[];$limited=false;$seen=[];
    foreach(array_slice((array)($listed['messages']??[]),0,10) as $row){
        $id=agent_connection_gmail_id_v1($row['id']??'');if($id===''||isset($seen[$id])){$limited=true;continue;}$seen[$id]=true;
        try{$mail=agent_connection_gmail_message_v1(agent_connection_gmail_get_v1($access['access_token'],$id,false,$http));
            if(array_intersect(['TRASH','SPAM','DRAFT'],$mail['labels'])){$limited=true;continue;}
            $items[]=vp3_chat_sources_email_item_v1($scope,$connection,$mail);
        }catch(AgentConnectionGmailExceptionV1 $error){if($error->getCode()!==404)throw $error;$limited=true;}
    }
    $next=$listed['nextPageToken']??null;
    if($next!==null&&(!is_string($next)||strlen($next)>2000||$next===''))throw new DomainException('Gmail returned an invalid next page.',502);
    vp3_chat_sources_scope_v1($pdo,$scope['user'],$scope['agent_id'],$scope['conversation_id']);
    agent_connections_require_grant_v1($pdo,(int)$scope['user']['id'],(int)$connection['id'],'read',$connection['authorization_key'],false);
    return ['items'=>$items,'coverage'=>$limited?'partial':'ready','next_cursor'=>$next===null?null:vp3_chat_sources_token_v1($scope,'emails-page',
        ['query'=>$query,'connection'=>(int)$connection['id'],'grant'=>$connection['authorization_key'],'page'=>$next])];
}

/** Frozen selection is always individual messages; expanding a thread is an explicit list operation. */
function vp3_chat_sources_thread_v1(PDO $pdo,array $scope,string $ref,?callable $http=null): array
{
    $origin=vp3_chat_sources_open_v1($scope,'selection',$ref);
    if(($origin['kind']??null)!=='email')throw new DomainException('Choose an email conversation.',422);
    $connection=vp3_chat_sources_email_authority_v1($pdo,$scope,$origin);
    $access=agent_connections_access_v1((int)$scope['user']['id'],$origin['connection'],'read',$http,$origin['grant']);
    $messages=agent_connection_gmail_thread_v1($access['access_token'],$origin['thread'],$http,true);
    $items=[];$present=false;
    foreach($messages as $mail){if($mail['message_id']===$origin['message'])$present=true;if(!array_intersect(['TRASH','SPAM','DRAFT'],$mail['labels']))$items[]=vp3_chat_sources_email_item_v1($scope,$connection,$mail);}
    if(!$present)throw new DomainException('The selected email is no longer in this conversation.',409);
    vp3_chat_sources_email_authority_v1($pdo,$scope,$origin);
    return ['items'=>array_slice($items,0,VP3_CHAT_SOURCES_MAX_V1),'count'=>count($items),'total_count'=>count($items),
        'truncated'=>count($items)>VP3_CHAT_SOURCES_MAX_V1,'coverage'=>count($items)>VP3_CHAT_SOURCES_MAX_V1?'partial':'ready','next_cursor'=>null];
}

/** Search encrypted captures only after resolving their original owner/Agent/Chat boundary. */
function vp3_chat_sources_captures_v1(PDO $pdo,array $scope,string $query='',string $range='chat',?string $cursor=null): array
{
    $query=trim($query);if(mb_strlen($query)>500||!in_array($range,['chat','agent'],true))throw new DomainException('Choose a capture search and Chat scope.',422);
    $before=null;if($cursor!==null&&$cursor!==''){$page=vp3_chat_sources_open_v1($scope,'capture-page',$cursor);
        if(($page['query']??null)!==$query||($page['scope']??null)!==$range)throw new DomainException('Restart this capture search.',409);
        $before=vp3_annotation_cursor_v1($page['before']??null);}
    $owner=(int)$scope['user']['id'];$agent=$scope['agent_id'];$raw=[];
    $specs=[
        'browser'=>['browser_page_captures_v1','c.id,c.conversation_id,c.created_epoch','browser_page_captures_v1 c','c.owner_user_id=? AND c.agent_id=?','c.created_epoch',1000000,[$owner,$agent]],
        'email'=>['agent_gmail_captures_v1','c.id,c.conversation_id,c.created_epoch','agent_gmail_captures_v1 c','c.owner_user_id=? AND c.agent_id=?','c.created_epoch',1,[$owner,$agent]],
        'note'=>['browser_capture_deliveries_r4','c.id,c.conversation_id,c.created_at','browser_capture_deliveries_r4 c JOIN chat_conversations q ON q.id=c.conversation_id','c.owner_user_id=? AND q.user_id=? AND '.($agent>0?'q.user_agent_id=?':'q.user_agent_id IS NULL'),'c.created_at',1000000,$agent>0?[$owner,$owner,$agent]:[$owner,$owner]],
    ];
    foreach($specs as $kind=>[$table,$select,$from,$where,$time,$unit,$args]){
        if(!table_exists($table))continue;
        if($range==='chat'){$where.=' AND c.conversation_id=?';$args[]=$scope['conversation_id'];}
        if($before){$bound=intdiv($before['at'],$unit);$exact=$before['at']%$unit===0;if($kind==='note')$bound=gmdate('Y-m-d H:i:s',$bound);
            if(!$exact||strcmp($kind,$before['kind'])<0){$where.=" AND $time<=?";$args[]=$bound;}
            elseif($kind===$before['kind']){$where.=" AND ($time<? OR ($time=? AND c.id<?))";array_push($args,$bound,$bound,$kind==='note'?(int)$before['id']:$before['id']);}
            else{$where.=" AND $time<?";$args[]=$bound;}}
        $q=$pdo->prepare("SELECT $select FROM $from WHERE $where ORDER BY $time DESC,c.id DESC LIMIT 41");$q->execute($args);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){$at=$kind==='note'?(int)strtotime($row['created_at'].' UTC')*1000000:(int)$row['created_epoch']*$unit;
            $raw[]=['kind'=>$kind,'id'=>$row['id'],'chat'=>(int)$row['conversation_id'],'at'=>$at,'key'=>$at.':'.$kind.':'.($kind==='note'?str_pad((string)$row['id'],20,'0',STR_PAD_LEFT):$row['id'])];}
    }
    usort($raw,static fn($a,$b)=>($b['at']<=>$a['at'])?:strcmp($b['key'],$a['key']));$items=[];$scanned=0;$last=null;$limited=false;
    foreach(array_slice($raw,0,40) as $entry){++$scanned;$last=$entry['key'];
        try{$source=vp3_chat_sources_capture_v1($pdo,$scope,['kind'=>'capture','ref'=>$entry['kind'].':'.$entry['id'],'source_chat_id'=>$entry['chat']],true);
            $match=mb_strtolower(implode("\n",[$source['title'],$source['from'],$source['_search_text']??$source['text'],$source['note']]));
            if($query!==''&&!str_contains($match,mb_strtolower($query)))continue;
            $items[]=array_intersect_key($source,array_flip(['key','kind','title','from','received_at','source_chat_id','source_chat_title','coverage','ref']))
                +['snippet'=>mb_substr($source['text']?:$source['note'],0,300),'attachment_count'=>0];
        }catch(PDOException $error){throw $error;}catch(RuntimeException|DomainException|InvalidArgumentException|JsonException $error){$limited=true;}
        if(count($items)>=10)break;
    }
    vp3_chat_sources_scope_v1($pdo,$scope['user'],$agent,$scope['conversation_id']);
    return ['items'=>$items,'scanned'=>$scanned,'coverage'=>$limited?'partial':'ready','next_cursor'=>count($raw)>$scanned&&$last!==null?
        vp3_chat_sources_token_v1($scope,'capture-page',['query'=>$query,'scope'=>$range,'before'=>$last]):null];
}

function vp3_chat_sources_capture_v1(PDO $pdo,array $scope,array $origin,bool $issueRef=false): array
{
    if(!is_int($origin['source_chat_id']??null)||!is_string($origin['ref']??null))throw new DomainException('Choose a saved capture.',422);
    $sourceScope=vp3_chat_sources_scope_v1($pdo,$scope['user'],$scope['agent_id'],$origin['source_chat_id']);
    $item=vp3_annotation_exact_v1($pdo,$sourceScope,$origin['ref']);
    if($item===null)throw new DomainException('This capture is no longer available.',404);
    $a=$item['annotation'];if(!in_array($a['state'],['saved','ready'],true))throw new DomainException('Choose a saved or completed capture.',409);
    $card=$a['gmail_capture_card_v1']??null;$text=$a['selected_text'];$note=$a['note'];$from='';$coverage='readable';$detail='Saved selected text and annotation.';
    $savedRevision=null;$rawSource=null;$reading=null;
    // Workspace cards are intentionally short display projections. Resolve the
    // same original private record for evidence, coverage and full-text search.
    if($a['source_kind']==='browser'){
        $q=$pdo->prepare('SELECT state,source_enc,result_enc FROM browser_page_captures_v1 WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=?');
        $q->execute([substr($origin['ref'],8),(int)$scope['user']['id'],$scope['agent_id'],$origin['source_chat_id']]);$stored=$q->fetch(PDO::FETCH_ASSOC);
        if(!$stored||!in_array($stored['state'],['saved','ready'],true))throw new DomainException('This saved reading changed.',409);
        $rawSource=json_decode(ai_decrypt_secret($stored['source_enc']),true,32,JSON_THROW_ON_ERROR);
        $reading=empty($stored['result_enc'])?null:json_decode(ai_decrypt_secret($stored['result_enc']),true,32,JSON_THROW_ON_ERROR);
        if(!is_array($rawSource)||!is_string($rawSource['text']??null)||($reading!==null&&!is_array($reading)))throw new DomainException('This saved reading is unavailable.',409);
        $text=$rawSource['text'];$savedRevision=vp3_chat_sources_hash_v1([$rawSource,$reading,$stored['state']]);
        foreach(['extracted_text'=>'Saved captured-area reading','summary'=>'Saved interpretation'] as $key=>$label)if(is_string($reading[$key]??null)&&$reading[$key]!=='')$text.="\n\n".$label.":\n".$reading[$key];
        if(($reading['coverage']??null)==='partial'||!empty($rawSource['page']['truncated'])){$coverage='partial';$detail='The saved page capture or reading covers only part of the source.';}
        if(($reading['coverage']??null)==='unreadable'){$coverage=trim($rawSource['text'])===''?'unavailable':'partial';$detail='The saved captured-area reading is unreadable; any selected text is shown separately.';}
    }elseif($a['source_kind']==='note'){
        $q=$pdo->prepare('SELECT s.source_title,s.source_url,s.selected_text,s.user_note FROM browser_capture_deliveries_r4 d JOIN browser_shares_v2010 s ON s.id=d.browser_share_id AND s.sender_user_id=d.owner_user_id AND s.deleted_at IS NULL WHERE d.id=? AND d.owner_user_id=? AND d.conversation_id=?');
        $q->execute([(int)substr($origin['ref'],5),(int)$scope['user']['id'],$origin['source_chat_id']]);$stored=$q->fetch(PDO::FETCH_ASSOC);
        if(!$stored)throw new DomainException('This owner annotation is no longer available.',404);
        $text=(string)$stored['selected_text'];$note=(string)$stored['user_note'];$savedRevision=vp3_chat_sources_hash_v1($stored);
    }
    if(is_array($card)){$text=$card['selected_text'];$note=$card['note'];$from=$card['from'];
        foreach(['extracted_text'=>'Saved captured-area reading','summary'=>'Saved interpretation'] as $key=>$label)if(($card[$key]??'')!=='')$text.="\n\n".$label.":\n".$card[$key];
        if(($card['coverage']??null)==='partial'){$coverage='partial';$detail='The saved captured-area reading is partial.';}
        if(($card['coverage']??null)==='unreadable'){$coverage=trim($card['selected_text'])===''?'unavailable':'partial';$detail='The saved captured-area reading is unreadable; any selected text is shown separately.';}
    }
    $searchText=$text;$characters=mb_strlen($text);
    if($characters>VP3_CHAT_SOURCES_BODY_V1){$text=mb_substr($text,0,VP3_CHAT_SOURCES_BODY_V1);$coverage='partial';$detail.=' First '.VP3_CHAT_SOURCES_BODY_V1.' of '.$characters.' saved characters included.';}
    if(trim($text)===''&&trim($note)===''){$coverage='unavailable';$detail='No readable selected text or saved reading is available.';}
    $conversation=vp3_agent_chat_conversation_v380($pdo,$origin['source_chat_id'],(int)$scope['user']['id'],$sourceScope['agent']);
    $result=['key'=>'capture:'.$origin['source_chat_id'].':'.$origin['ref'],'kind'=>'capture','title'=>$item['title'],'from'=>$from,
        'received_at'=>$a['captured_at'],'source_chat_id'=>$origin['source_chat_id'],'source_chat_title'=>$conversation['title']?:'Chat '.$origin['source_chat_id'],
        'text'=>$text,'note'=>$note,'coverage'=>$coverage,'coverage_detail'=>$detail,'characters_available'=>$characters,'attachments'=>[],
        'view_url'=>vp3_agent_activity_chat_href_v1($scope['agent_id'],$origin['source_chat_id']).'&specialist=annotation',
        'origin'=>$origin,'revision'=>is_array($card)?$card['source_revision']:($savedRevision??vp3_chat_sources_hash_v1([$item['title'],$text,$note,$a['state']]))];
    if(is_array($card)){
        $resolved=gmail_email_capture_chat_resolve_v1($pdo,$scope['user'],$scope['agent_id'],$origin['source_chat_id'],substr($origin['ref'],6),null,false,null,false,false,true);
        $result['message_key']=$resolved['source']['connection'].':'.$resolved['source']['message'];
        $result['thread_key']=$resolved['source']['connection'].':'.$resolved['source']['thread'];
    }
    if($issueRef){$result['ref']=vp3_chat_sources_token_v1($scope,'selection',$origin);$result['_search_text']=$searchText;}
    return $result;
}

function vp3_chat_sources_email_authority_v1(PDO $pdo,array $scope,array $origin): array
{
    if(!is_int($origin['connection']??null)||!is_string($origin['grant']??null)||!is_string($origin['message']??null)
        ||agent_connection_gmail_id_v1($origin['message'])!==$origin['message']||$origin['message']===''
        ||!is_string($origin['thread']??null)||agent_connection_gmail_id_v1($origin['thread'])!==$origin['thread']||$origin['thread']==='')
        throw new DomainException('Choose a current email.',422);
    vp3_chat_sources_scope_v1($pdo,$scope['user'],$scope['agent_id'],$scope['conversation_id']);
    $row=agent_connections_require_grant_v1($pdo,(int)$scope['user']['id'],$origin['connection'],'read',$origin['grant'],false);
    if($row['client_fingerprint']!==($origin['fingerprint']??null)||$row['account_email']!==($origin['account']??null))throw new DomainException('The connected Gmail account changed.',409);
    return $row;
}

/** Decode the readable body without the older reader's implicit 8,000-character cut. */
function vp3_chat_sources_body_v1(array $raw): array
{
    $decodingLoss=false;
    $inspect=static function(array $part,int $depth=0)use(&$inspect,&$decodingLoss):void{
        $mime=strtolower((string)($part['mimeType']??''));
        if($decodingLoss||$depth>15||!empty($part['filename'])||$mime==='message/rfc822')return;
        $encoded=(string)($part['body']['data']??'');
        if($encoded!==''&&in_array($mime,['text/plain','text/html'],true)){
            $decoded=base64_decode(strtr($encoded,'-_','+/'),true);
            if($decoded===false||!mb_check_encoding($decoded,'UTF-8'))$decodingLoss=true;
        }
        foreach((array)($part['parts']??[]) as $child)if(is_array($child))$inspect($child,$depth+1);
    };$inspect((array)($raw['payload']??[]));
    $plain=$html=[];agent_connection_gmail_body_parts_v1((array)($raw['payload']??[]),$plain,$html);$body=implode("\n",$plain);
    if(trim($body)===''&&$html){$body=preg_replace('~<(script|style|head)\b[^>]*>.*?</\1\s*>~is','',implode("\n",$html))??'';
        $body=preg_replace('~<br\s*/?>|</(?:p|div|li|tr|h[1-6])\s*>~i',"\n",$body)??'';$body=html_entity_decode(strip_tags($body),ENT_QUOTES|ENT_HTML5,'UTF-8');}
    $body=trim(preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/','',$body)??'');$total=mb_strlen($body);
    if($body===''){$snippet=trim(mb_substr((string)($raw['snippet']??''),0,500));return ['text'=>$snippet,'coverage'=>$snippet===''?'unavailable':'partial',
        'coverage_detail'=>$snippet===''?'Neither a readable body nor a snippet is available.':'Only the email snippet is readable; the full body is unavailable.','characters_available'=>0];}
    $decodingLoss=$decodingLoss||str_contains($body,"\u{FFFD}");$limited=$total>VP3_CHAT_SOURCES_BODY_V1;
    $detail=$limited?'First '.VP3_CHAT_SOURCES_BODY_V1.' of '.$total.' body characters included.':($decodingLoss?'Readable email body included; attachments are separate.':'Complete readable email body; attachments are separate.');
    if($decodingLoss)$detail.=' Some original text bytes could not be decoded and were replaced or omitted.';
    return ['text'=>mb_substr($body,0,VP3_CHAT_SOURCES_BODY_V1),'coverage'=>$limited||$decodingLoss?'partial':'readable',
        'coverage_detail'=>$detail,
        'characters_available'=>$total];
}

function vp3_chat_sources_saved_reviews_v1(PDO $pdo,array $scope,array $origin,array $parts,string $revision): array
{
    $out=[];foreach($parts as $part)$out[$part['part']]=['id'=>$part['part'],'name'=>$part['name'],'mime'=>$part['mime'],'coverage'=>'not_included','included'=>false,'review_id'=>null];
    if(!$out||!agent_gmail_documents_ready_v1($pdo))return array_values($out);
    $q=$pdo->prepare("SELECT * FROM agent_gmail_document_reviews_v1 WHERE owner_user_id=? AND agent_id=? AND state='ready' ORDER BY created_epoch DESC,id DESC LIMIT 100");
    $q->execute([(int)$scope['user']['id'],$scope['agent_id']]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){try{
        $chat=(int)$row['conversation_id'];$sourceScope=vp3_chat_sources_scope_v1($pdo,$scope['user'],$scope['agent_id'],$chat);
        $saved=agent_gmail_document_origin_v1($pdo,$scope['user'],$sourceScope['principal'],$chat,$row);if($saved===null)continue;
        $s=$saved['source'];$key=$saved['part']['part'];if(!isset($out[$key])||$out[$key]['review_id']!==null||$s['connection']!==$origin['connection']
            ||$s['grant']!==$origin['grant']||$s['message']!==$origin['message']||!hash_equals($s['revision'],$revision))continue;
        $out[$key]['review_id']=$row['id'];$out[$key]['coverage']=$saved['review']['coverage'];$out[$key]['source_chat_id']=$chat;
        $out[$key]['saved_review']=$saved['review'];
    }catch(PDOException $error){throw $error;}catch(RuntimeException|DomainException|JsonException $ignored){}}
    return array_values($out);
}

/** The regenerated browser-token expiry is not part of a durable document revision. */
function vp3_chat_sources_review_revision_v1(array $saved): string
{
    unset($saved['source']['expires']);
    return vp3_chat_sources_hash_v1($saved);
}

function vp3_chat_sources_email_v1(PDO $pdo,array $scope,array $origin,array $reviewIds=[],?callable $http=null): array
{
    vp3_chat_sources_email_authority_v1($pdo,$scope,$origin);
    $access=agent_connections_access_v1((int)$scope['user']['id'],$origin['connection'],'read',$http,$origin['grant']);
    $raw=agent_connection_gmail_get_v1($access['access_token'],$origin['message'],true,$http);$mail=agent_connection_gmail_message_v1($raw);
    if($mail['thread_id']!==$origin['thread']||array_intersect(['TRASH','SPAM','DRAFT'],$mail['labels']))throw new DomainException('The selected email moved or is no longer available.',409);
    $body=vp3_chat_sources_body_v1($raw);$revision=agent_gmail_document_hash_v1($raw['payload']??[]);$parts=agent_gmail_document_parts_v1($raw);
    $attachments=vp3_chat_sources_saved_reviews_v1($pdo,$scope,$origin,$parts,$revision);$included=[];$includedParts=[];
    foreach($reviewIds as $id){
        // Exact frozen selections never depend on which review is newest or on
        // the bounded discovery list. Reauthorize this precise saved record.
        $q=$pdo->prepare("SELECT * FROM agent_gmail_document_reviews_v1 WHERE id=? AND owner_user_id=? AND agent_id=? AND state='ready'");
        $q->execute([$id,(int)$scope['user']['id'],$scope['agent_id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row)throw new DomainException('This attachment review is no longer available.',409);
        $chat=(int)$row['conversation_id'];$sourceScope=vp3_chat_sources_scope_v1($pdo,$scope['user'],$scope['agent_id'],$chat);
        $saved=agent_gmail_document_origin_v1($pdo,$scope['user'],$sourceScope['principal'],$chat,$row);
        if($saved===null)throw new DomainException('This attachment review is no longer available.',409);
        foreach(['connection','grant','fingerprint','account','message','thread'] as $field)if(($saved['source'][$field]??null)!==$origin[$field])throw new DomainException('This saved review belongs to another email.',409);
        if(!hash_equals($saved['source']['revision'],$revision))throw new DomainException('This saved review belongs to a different email revision.',409);
        $key=$saved['part']['part'];$matched=null;foreach($parts as $part)if($part['part']===$key)$matched=$part;
        if($matched===null||$matched!==$saved['part']||isset($includedParts[$key]))throw new DomainException('Choose one current saved review per attachment.',409);
        $includedParts[$key]=true;
        foreach($attachments as &$part)if($part['id']===$key){$part['included']=true;$part['review_id']=$id;$part['source_chat_id']=$chat;$part['coverage']=$saved['review']['coverage'];$part['saved_review']=$saved['review'];}unset($part);
        $included[]=['id'=>$id,'source_chat_id'=>$chat,'revision'=>vp3_chat_sources_review_revision_v1($saved),
            'name'=>$matched['name'],'coverage'=>$saved['review']['coverage'],'review'=>$saved['review']];
    }
    vp3_chat_sources_email_authority_v1($pdo,$scope,$origin);
    return ['key'=>'email:'.$origin['connection'].':'.$origin['message'],'kind'=>'email','title'=>$mail['subject']?:'Email','from'=>$mail['from'],
        'received_at'=>$mail['received_at_ms']>0?gmdate('c',intdiv($mail['received_at_ms'],1000)):'','source_chat_id'=>$scope['conversation_id'],
        'source_chat_title'=>'This Chat','note'=>'','attachments'=>$attachments,'included_reviews'=>$included,'origin'=>$origin,'revision'=>$revision,
        'view_url'=>'','message_key'=>$origin['connection'].':'.$origin['message'],'thread_key'=>$origin['connection'].':'.$origin['thread']]+$body;
}

function vp3_chat_sources_preview_v1(PDO $pdo,array $scope,string $ref,array $reviewIds=[],?callable $http=null,?Vp3ChatGitHubReadBatchV1 $github=null): array
{
    if(!array_is_list($reviewIds)||count($reviewIds)>20)throw new DomainException('Select valid saved attachment reviews.',422);
    foreach($reviewIds as $id)if(!is_string($id)||!preg_match('/\A[a-f0-9]{32}\z/D',$id))throw new DomainException('Select valid saved attachment reviews.',422);
    if(count(array_unique($reviewIds))!==count($reviewIds))throw new DomainException('Select valid saved attachment reviews.',422);
    $origin=vp3_chat_sources_open_v1($scope,'selection',$ref);
    if(($origin['kind']??null)==='github_pr')require_once __DIR__.'/chat-github-sources-v1.php';
    $source=match($origin['kind']??null){'capture'=>vp3_chat_sources_capture_v1($pdo,$scope,$origin),'email'=>vp3_chat_sources_email_v1($pdo,$scope,$origin,$reviewIds,$http),
        'github_pr'=>vp3_chat_sources_github_source_v1($pdo,$scope,$origin,$http,null,$github),default=>throw new DomainException('Choose an email, capture or GitHub PR.',422)};
    if($source['kind']!=='email'&&$reviewIds)throw new DomainException('Attachment reviews belong to selected emails.',422);
    $source['ref']=$ref;return $source;
}

function vp3_chat_sources_public_source_v1(array $source,array $scope,string $group=''): array
{
    $out=$source;unset($out['origin'],$out['revision'],$out['included_reviews'],$out['message_key'],$out['thread_key'],$out['_search_text']);
    if($group!=='')foreach($out['attachments'] as &$attachment)if(empty($attachment['included']))unset($attachment['saved_review']);
    unset($attachment);
    $out['ref']=vp3_chat_sources_token_v1($scope,'selection',$source['origin']);
    if($group!=='')$out['view_url']=vp3_agent_activity_chat_href_v1($scope['agent_id'],$scope['conversation_id']).'&source_group='.$group.'&source='.($source['label']??'S1');
    return $out;
}

function vp3_chat_sources_review_v1(PDO $pdo,array $scope,array $selections,?callable $http=null,?float $deadline=null): array
{
    if(!array_is_list($selections)||!$selections||count($selections)>VP3_CHAT_SOURCES_MAX_V1)throw new DomainException('Choose between one and ten sources.',422);
    if(!vp3_chat_sources_ready_v1($pdo))throw new DomainException('Run Database Upgrade to save reviewed Chat sources.',503);
    $sources=[];$keys=[];$chars=0;$github=null;$deadline??=microtime(true)+30;
    foreach($selections as $selection){
        if(!is_array($selection)||array_diff(array_keys($selection),['ref','review_ids'])||!is_string($selection['ref']??null)||!is_array($selection['review_ids']??[]))throw new DomainException('Choose valid source references.',422);
        $origin=vp3_chat_sources_open_v1($scope,'selection',$selection['ref']);
        if(($origin['kind']??null)==='github_pr'&&$github===null){require_once __DIR__.'/chat-github-sources-v1.php';$github=new Vp3ChatGitHubReadBatchV1($pdo,$scope,$http,$deadline);}
        $source=vp3_chat_sources_preview_v1($pdo,$scope,$selection['ref'],$selection['review_ids']??[],$http,$github);unset($source['ref']);
        if(isset($keys[$source['key']]))continue;$keys[$source['key']]=true;$source['label']='S'.(count($sources)+1);
        $chars+=mb_strlen($source['text'])+mb_strlen($source['note'])+mb_strlen(json_encode($source['included_reviews']??[],JSON_UNESCAPED_UNICODE));
        if($chars>VP3_CHAT_SOURCES_TEXT_V1)throw new DomainException('This selection exceeds 60,000 readable characters. Select fewer emails or use annotated captures.',422);
        foreach($sources as $previous)if($source['kind']==='email'&&$previous['kind']==='email'&&$source['origin']['thread']===$previous['origin']['thread']
            &&$source['text']!==''&&$source['text']===$previous['text'])$source['duplicate_of']=$previous['label'];
        $sources[]=$source;
    }
    foreach($sources as $index=>&$source){
        $overlap=[];$thread=[];
        foreach($sources as $otherIndex=>$other){if($index===$otherIndex)continue;
            if(isset($source['message_key'],$other['message_key'])&&$source['message_key']===$other['message_key'])$overlap[]=$other['label'];
            if(isset($source['thread_key'],$other['thread_key'])&&$source['thread_key']===$other['thread_key'])$thread[]=$other['label'];
        }
        if($overlap)$source['overlaps_with']=$overlap;
        if($thread)$source['same_conversation']=$thread;
    }unset($source);
    if($github!==null&&microtime(true)>=$deadline)throw new DomainException('GitHub verification reached its time limit. Your selection is kept.',503);
    $revision=vp3_chat_sources_hash_v1($sources);$id=substr(vp3_chat_sources_hash_v1([(int)$scope['user']['id'],$scope['agent_id'],$scope['conversation_id'],$revision]),0,32);
    vp3_chat_sources_scope_v1($pdo,$scope['user'],$scope['agent_id'],$scope['conversation_id']);
    $row=vp3_chat_sources_row_v1($pdo,$scope,$id);
    if($row===null){try{$pdo->prepare('INSERT INTO chat_source_sets_v1(id,owner_user_id,agent_id,conversation_id,revision,sources_enc,created_epoch) VALUES(?,?,?,?,?,?,?)')
        ->execute([$id,(int)$scope['user']['id'],$scope['agent_id'],$scope['conversation_id'],$revision,ai_encrypt_secret(json_encode($sources,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)),time()]);}
        catch(PDOException $error){if(vp3_chat_sources_row_v1($pdo,$scope,$id)===null)throw $error;}}
    return vp3_chat_sources_get_v1($pdo,$scope,$id);
}

function vp3_chat_sources_row_v1(PDO $pdo,array $scope,string $id): ?array
{
    if(!preg_match('/\A[a-f0-9]{32}\z/D',$id))throw new DomainException('Choose a saved source group.',422);
    if(!vp3_chat_sources_ready_v1($pdo))return null;
    $q=$pdo->prepare('SELECT * FROM chat_source_sets_v1 WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=?');
    $q->execute([$id,(int)$scope['user']['id'],$scope['agent_id'],$scope['conversation_id']]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

/** Current authority/revision proof uses stores only unless an explicit send requests live email verification. */
function vp3_chat_sources_validate_v1(PDO $pdo,array $scope,array $sources,bool $live=false,?callable $http=null,?float $deadline=null): void
{
    vp3_chat_sources_scope_v1($pdo,$scope['user'],$scope['agent_id'],$scope['conversation_id']);
    $github=null;$deadline??=microtime(true)+30;
    foreach($sources as $source){
        if($source['kind']==='capture'){$now=vp3_chat_sources_capture_v1($pdo,$scope,$source['origin']);
            if(!hash_equals($source['revision'],$now['revision']))throw new DomainException('A selected capture changed. Review the sources again.',409);
        }elseif($source['kind']==='github_pr'){
            require_once __DIR__.'/chat-github-sources-v1.php';
            vp3_chat_sources_github_authority_v1($pdo,$scope,$source['origin'],$pdo->inTransaction());
            if($live){$github??=new Vp3ChatGitHubReadBatchV1($pdo,$scope,$http,$deadline);
                $current=vp3_chat_sources_github_source_v1($pdo,$scope,$source['origin'],$http,$deadline,$github);
                if(!hash_equals($source['revision'],$current['revision']))throw new DomainException('A selected PR changed. Review the sources again.',409);}
        }elseif($source['kind']==='email'){vp3_chat_sources_email_authority_v1($pdo,$scope,$source['origin']);
            if($live){$now=vp3_chat_sources_email_v1($pdo,$scope,$source['origin'],array_column($source['included_reviews'],'id'),$http);
                if(!hash_equals($source['revision'],$now['revision']))throw new DomainException('A selected email changed. Review the sources again.',409);}
            foreach($source['included_reviews'] as $review){
                $q=$pdo->prepare("SELECT * FROM agent_gmail_document_reviews_v1 WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=? AND state='ready'");
                $q->execute([$review['id'],(int)$scope['user']['id'],$scope['agent_id'],$review['source_chat_id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
                if(!$row)throw new DomainException('A selected attachment review is no longer available.',409);
                vp3_chat_sources_scope_v1($pdo,$scope['user'],$scope['agent_id'],$review['source_chat_id']);
                $origin=agent_gmail_document_origin_v1($pdo,$scope['user'],$scope['principal'],$review['source_chat_id'],$row);
                if($origin===null||!hash_equals($review['revision'],vp3_chat_sources_review_revision_v1($origin)))throw new DomainException('A selected attachment review changed.',409);
            }
        }else throw new DomainException('A selected source type is unavailable.',422);
    }
    if($github!==null&&microtime(true)>=$deadline)throw new DomainException('GitHub verification reached its time limit. Your selection is kept.',503);
}

function vp3_chat_sources_get_v1(PDO $pdo,array $scope,string $id,bool $live=false,?callable $http=null,bool $internal=false): array
{
    $row=vp3_chat_sources_row_v1($pdo,$scope,$id);if($row===null)throw new DomainException('This source group is unavailable in this Chat.',404);
    $sources=json_decode(ai_decrypt_secret($row['sources_enc']),true,32,JSON_THROW_ON_ERROR);
    if(!is_array($sources)||!array_is_list($sources)||!hash_equals($row['revision'],vp3_chat_sources_hash_v1($sources)))throw new DomainException('This source group could not be verified.',409);
    vp3_chat_sources_validate_v1($pdo,$scope,$sources,$live,$http);
    $group=['id'=>$id,'revision'=>$row['revision'],'available'=>true,'owner_user_id'=>(int)$scope['user']['id'],'agent_id'=>$scope['agent_id'],
        'conversation_id'=>$scope['conversation_id'],'count'=>count($sources),'created_at'=>gmdate('c',(int)$row['created_epoch']),
        'sources'=>array_map(static fn($source)=>vp3_chat_sources_public_source_v1($source,$scope,$id),$sources),
        'limits'=>['max_sources'=>VP3_CHAT_SOURCES_MAX_V1,'max_body_characters'=>VP3_CHAT_SOURCES_BODY_V1,'max_total_characters'=>VP3_CHAT_SOURCES_TEXT_V1,'max_homeserver_request_characters'=>6000]];
    return $internal?['group'=>$group,'sources'=>$sources]:$group;
}
