<?php
declare(strict_types=1);

/** Exact private projections of completed visitor renders. Reads never create work. */
require_once __DIR__.'/profile-image-edit-v1.php';
require_once __DIR__.'/profile-analytics-period-v1.php';
require_once __DIR__.'/profile-attention-pa4b.php';

const VP3_PROFILE_IMAGE_OWNER_NOTICE_V1='vp3.profile-image-owner-notice.v1';
const VP3_PROFILE_IMAGE_OWNER_NOTICES_V1='vp3.profile-image-owner-notices.v1';

function vp3_profile_image_owner_notice_ready_v1(PDO $pdo): bool
{
    if(!vp3_profile_image_edit_ready_v1($pdo)||!vp3_profile_attention_schema_ready_pa4b($pdo))return false;
    try{$pdo->query('SELECT id,owner_user_id,profile_session_id,visitor_user_id,profile_agent_id,event_type,dedupe_key,metadata_json,created_at FROM profile_events WHERE 1=0');
        $pdo->query('SELECT id,owner_user_id,receipt_key,run_id,action_id,status,result_json FROM agent_workflow_receipts WHERE 1=0');return true;
    }catch(PDOException){return false;}
}
function vp3_profile_image_owner_notice_error_v1(): never
{vp3_profile_image_edit_error_v1('Image not found.','PROFILE_IMAGE_NOT_FOUND',404);}

/** Historical private ownership does not require today's public catalog or selected Agent. */
function vp3_profile_image_owner_notice_owner_v1(PDO $pdo,int $owner,int $cid=0): array
{
    $q=$pdo->prepare('SELECT * FROM users WHERE id=?');$q->execute([$owner]);$user=$q->fetch(PDO::FETCH_ASSOC);
    if(!$user||empty($user['is_active'])||!has_permission('account.access',$user))vp3_profile_image_owner_notice_error_v1();
    if(!function_exists('vp3_observation_personal_permission_v1'))require_once __DIR__.'/agent-observation-authority-v1.php';
    foreach(['profile_agent.access','profile_chat.access'] as $permission)if(!vp3_observation_personal_permission_v1($pdo,$user,$permission))vp3_profile_image_owner_notice_error_v1();
    if($cid>0&&!vp3_profile_agent_owner_conversation_v390($pdo,$cid,$owner))vp3_profile_image_owner_notice_error_v1();
    return $user;
}

/** Precise immutable evidence; no whole-owner scan, pixels, public grant or mutable turn outcome. */
function vp3_profile_image_owner_notice_proof_v1(PDO $pdo,int $owner,string $request,int $cid=0,bool $verifyBase=true): ?array
{
    if($owner<1||$cid<0||!preg_match('/\A[a-f0-9]{32}\z/D',$request))return null;
    $q=$pdo->prepare('SELECT request_id,owner_user_id,profile_agent_id,conversation_id,profile_session_id,visitor_user_id,visitor_key,visitor_message_id,turn_id,conversation_epoch,root_message_id,base_message_id,request_hash,prompt,input_name,input_mime,input_bytes,input_sha256,input_width,input_height,catalog_json,config_json,state,output_sha256,output_bytes,output_width,output_height,result_message_id,created_at,completed_at FROM profile_image_edits_v1 WHERE request_id=? AND owner_user_id=?');$q->execute([$request,$owner]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||$row['state']!=='completed'||($cid>0&&(int)$row['conversation_id']!==$cid)||(int)$row['result_message_id']<1)return null;
    $cid=(int)$row['conversation_id'];$q=$pdo->prepare('SELECT * FROM profile_agent_conversations WHERE id=? AND owner_user_id=?');$q->execute([$cid,$owner]);$conversation=$q->fetch(PDO::FETCH_ASSOC);
    $q=$pdo->prepare('SELECT id,owner_user_id,session_key FROM profile_visit_sessions WHERE id=? AND owner_user_id=?');$q->execute([(int)$row['profile_session_id'],$owner]);$session=$q->fetch(PDO::FETCH_ASSOC);
    $q=$pdo->prepare('SELECT id FROM user_agents WHERE id=? AND owner_user_id=?');$q->execute([(int)$row['profile_agent_id'],$owner]);$agent=$q->fetchColumn();
    $q=$pdo->prepare("SELECT context_json FROM profile_agent_messages WHERE conversation_id=? AND sender_type='system' ORDER BY id LIMIT 2");$q->execute([$cid]);$bindings=$q->fetchAll(PDO::FETCH_COLUMN);$binding=count($bindings)===1?vp3_profile_analytics_json_v1($bindings[0]):null;
    if(!$conversation||!$session||!$agent||!vp3_profile_agent_conversation_authority_valid_v1($binding,$owner)||$binding['transport']!=='native'
        ||(int)$row['profile_agent_id']!==(int)$conversation['profile_agent_id']||(int)$row['profile_session_id']!==(int)$conversation['profile_session_id']
        ||(int)$row['visitor_user_id']!==(int)($conversation['visitor_user_id']??0)||(int)$row['visitor_user_id']===$owner
        ||(int)$binding['profile_agent_id']!==(int)$row['profile_agent_id']||(int)$binding['profile_session_id']!==(int)$row['profile_session_id']||$binding['visitor_user_id']!==(int)$row['visitor_user_id'])return null;
    $q=$pdo->prepare('SELECT * FROM profile_agent_handoff_turns_pa3 WHERE id=? AND owner_user_id=?');$q->execute([(int)$row['turn_id'],$owner]);$turn=$q->fetch(PDO::FETCH_ASSOC);if(!$turn)return null;
    $q=$pdo->prepare('SELECT id,conversation_id,sender_type,sender_user_id,message,context_json,created_at FROM profile_agent_messages WHERE conversation_id=? AND id IN (?,?) ORDER BY id');$q->execute([$cid,(int)$row['visitor_message_id'],(int)$row['result_message_id']]);$messages=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $message)$messages[(int)$message['id']]=$message;
    $history=['conversations'=>[$cid=>$conversation],'valid'=>[$cid=>$binding],'sessions'=>[(int)$session['id']=>$session],'messages'=>$messages];
    $catalog=vp3_profile_image_analytics_catalog_v1($row['catalog_json'],$owner);
    if(!vp3_profile_image_analytics_admission_v1($row,$turn,$history,$owner,$catalog,$pdo))return null;
    $message=$messages[(int)$row['result_message_id']]??null;$context=$message?vp3_profile_analytics_json_v1($message['context_json']):null;
    if(!$message||($context['answer_mode']??null)!=='profile_image_edit'||($context['profile_image_request']??null)!==$request
        ||($context['profile_image_ready']??null)!==true||($context['visitor_message_id']??null)!==(int)$row['visitor_message_id'])return null;
    $turn['_at']=vp3_profile_analytics_utc_v1($turn['created_at']);
    $q=$pdo->prepare('SELECT id,agent_id,source_key,source_kind,workflow_type FROM agent_workflow_runs WHERE id=? AND owner_user_id=?');$q->execute([(int)$turn['run_id'],$owner]);$run=$q->fetch(PDO::FETCH_ASSOC);
    $q=$pdo->prepare('SELECT id,run_id,action_key,capability_key FROM agent_workflow_actions WHERE id=? AND owner_user_id=?');$q->execute([(int)$turn['action_id'],$owner]);$action=$q->fetch(PDO::FETCH_ASSOC);
    $receiptKey=hash('sha256',$owner.'|'.$turn['run_id'].'|'.$turn['action_id'].'|profile-turn:'.$turn['id'].':reply');
    $q=$pdo->prepare('SELECT * FROM agent_workflow_receipts WHERE owner_user_id=? AND receipt_key=? ORDER BY id LIMIT 2');$q->execute([$owner,$receiptKey]);$receipts=$q->fetchAll(PDO::FETCH_ASSOC);
    if(!$run||$run['source_kind']!=='profile_visitor_turn'||!$action||$action['capability_key']!=='profile.visitor.reply')return null;
    $proof=vp3_profile_analytics_agent_reply_proof_v1($owner,$message,$turn,[(int)$run['id']=>$run],[(int)$action['id']=>$action],[$receiptKey=>$receipts]);
    $completed=vp3_profile_analytics_utc_v1($row['completed_at']);$created=vp3_profile_analytics_utc_v1($row['created_at']);
    if(!$proof||$completed===null||$created===null||$completed<$proof['at']||(int)$row['output_bytes']<1||(int)$row['output_bytes']>vp3_image_output_bytes_limit_v1()
        ||min((int)$row['output_width'],(int)$row['output_height'])<1||max((int)$row['output_width'],(int)$row['output_height'])>4096
        ||!preg_match('/\A[a-f0-9]{64}\z/D',(string)$row['output_sha256']))return null;
    $base=(int)$row['base_message_id'];$root=(int)$row['root_message_id'];
    if($base===0){if($root!==(int)$row['visitor_message_id'])return null;}
    else{
        if($base>=(int)$row['visitor_message_id']||$root<1||$root>=$base)return null;
        $config=vp3_profile_analytics_json_v1($row['config_json']);$input=$config['reference']['generated_output']??null;
        if(!is_array($input)||!is_string($input['request_id']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$input['request_id'])||($input['output_sha256']??null)!==$row['input_sha256'])return null;
        if($verifyBase){
            // The canonical parent receipt proves the completed subject used by
            // this admission. Verify that exact parent and initial root, without
            // walking every past revision or imposing a new generation limit.
            $parent=vp3_profile_image_owner_notice_proof_v1($pdo,$owner,$input['request_id'],$cid,false);
            if(!$parent||$parent['result_message_id']!==$base||$parent['completed_at_ms']>$created||$root!==(int)$parent['_row']['root_message_id']
                ||!hash_equals((string)$parent['_row']['output_sha256'],(string)$row['input_sha256']))return null;
            $q=$pdo->prepare('SELECT request_id FROM profile_image_edits_v1 WHERE owner_user_id=? AND conversation_id=? AND visitor_message_id=?');$q->execute([$owner,$cid,$root]);$rootId=$q->fetchColumn();
            $origin=$rootId===$parent['request_id']?$parent:(is_string($rootId)?vp3_profile_image_owner_notice_proof_v1($pdo,$owner,$rootId,$cid,false):null);
            if(!$origin||(int)$origin['_row']['base_message_id']!==0||$origin['completed_at_ms']>$created)return null;
        }
    }
    $q=$pdo->prepare("SELECT * FROM profile_events WHERE owner_user_id=? AND dedupe_key=? ORDER BY id LIMIT 2");$q->execute([$owner,hash('sha256','profile-message-sent|'.$owner.'|'.$row['result_message_id'])]);$events=$q->fetchAll(PDO::FETCH_ASSOC);$event=count($events)===1?$events[0]:null;$metadata=$event?vp3_profile_analytics_json_v1($event['metadata_json']):null;
    if(!$event||$event['event_type']!=='message_sent'||(int)$event['profile_agent_id']!==(int)$row['profile_agent_id']||(int)$event['profile_session_id']!==(int)$row['profile_session_id']
        ||(int)($event['visitor_user_id']??0)!==(int)$row['visitor_user_id']||($metadata['conversation_id']??null)!==$cid||($metadata['message_id']??null)!==(int)$row['result_message_id']
        ||($metadata['sender_type']??null)!=='agent'||!array_key_exists('sender_user_id',$metadata)||$metadata['sender_user_id']!==null||vp3_profile_analytics_utc_v1($event['created_at'])===null)return null;
    $credit=vp3_profile_image_edit_source_credit_v1($row);if(!$credit)return null;
    $identity=['contract'=>VP3_PROFILE_IMAGE_OWNER_NOTICE_V1,'owner_user_id'=>$owner,'request_id'=>$request,'public_conversation_id'=>$cid,'turn_id'=>(int)$turn['id'],
        'visitor_message_id'=>(int)$row['visitor_message_id'],'result_message_id'=>(int)$row['result_message_id'],'profile_event_id'=>(int)$event['id'],'receipt_id'=>$proof['receipt_id'],
        'completed_at'=>$row['completed_at'],'completed_at_ms'=>$completed,'source_credit'=>$credit];
    $hash=vp3_profile_analytics_hash_v1([$identity,$row,$catalog,$turn['accepted_json'],$turn['request_hash'],$metadata,$receipts[0]['result_json'],hash('sha256',$message['message'])]);
    return $identity+['source_hash'=>$hash,'_row'=>$row,'_turn'=>$turn,'_event'=>$event,'_catalog'=>$catalog];
}

function vp3_profile_image_owner_notice_source_v1(PDO $pdo,int $owner,string $requestId,int $publicCid=0): ?array
{
    vp3_profile_image_owner_notice_owner_v1($pdo,$owner,$publicCid);
    if(!vp3_profile_image_owner_notice_ready_v1($pdo))return null;
    $source=vp3_profile_image_owner_notice_proof_v1($pdo,$owner,$requestId,$publicCid);
    vp3_profile_image_owner_notice_owner_v1($pdo,$owner,$publicCid);return $source;
}

function vp3_profile_image_owner_notice_attention_marker_v1(array $row,array $source): ?array
{
    $context=vp3_profile_analytics_json_v1($row['context_json']);$marker=$context['profile_image_notice']??null;
    if((int)$row['owner_user_id']!==$source['owner_user_id']||(int)$row['source_event_id']!==$source['profile_event_id']
        ||$row['attention_type']!=='message_sent'||(int)$row['source_conversation_id']!==$source['public_conversation_id']
        ||(int)$row['profile_agent_id']!==(int)$source['_row']['profile_agent_id']||(int)($row['visitor_user_id']??0)!==(int)$source['_row']['visitor_user_id']
        ||!is_array($marker)||($marker['contract']??null)!==VP3_PROFILE_IMAGE_OWNER_NOTICE_V1||($marker['request_id']??null)!==$source['request_id']
        ||($marker['source_hash']??null)!==$source['source_hash']||($marker['result_message_id']??null)!==$source['result_message_id'])return null;
    return $row+['_context'=>$context,'_marker'=>$marker];
}
function vp3_profile_image_owner_notice_attention_v1(PDO $pdo,array $source,bool $lock=false): ?array
{
    $suffix=$lock?vp3_profile_handoff_lock_pa3($pdo):'';
    $q=$pdo->prepare('SELECT * FROM agent_attention_items WHERE owner_user_id=? AND source_event_id=?'.$suffix);$q->execute([$source['owner_user_id'],$source['profile_event_id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
    $row=$row?vp3_profile_image_owner_notice_attention_marker_v1($row,$source):null;if(!$row)return null;
    $q=$pdo->prepare("SELECT * FROM notifications WHERE user_id=? AND source_type='profile_event' AND source_id=? ORDER BY id LIMIT 2");$q->execute([$source['owner_user_id'],$source['profile_event_id']]);$notes=$q->fetchAll(PDO::FETCH_ASSOC);
    if(count($notes)!==1||$notes[0]['type']!=='profile_image_completed')return null;
    return $row+['_notification'=>$notes[0]];
}
function vp3_profile_image_owner_notice_text_v1(array $source): array
{
    return ['title'=>(int)$source['_row']['base_message_id']>0?'A visitor completed an image revision':'A visitor created an image with your reference',
        'body'=>'A completed Profile image used your '.$source['_catalog']['name'].' reference collection. Review the images or reply to the visitor.',
        'target'=>url('/profile-agent.php?tab=inbox&conversation='.$source['public_conversation_id'])];
}

/** Classification only: damaged image evidence must never fall through to generic repair. */
function vp3_profile_image_owner_notice_owns_attention_v1(PDO $pdo,array $row): bool
{
    $context=vp3_profile_analytics_json_v1($row['context_json']??null);
    if(array_key_exists('profile_image_notice',$context??[])||str_contains((string)($row['context_json']??''),'profile_image_notice'))return true;
    if(($row['attention_type']??null)!=='message_sent'||!vp3_profile_image_edit_ready_v1($pdo))return false;
    $q=$pdo->prepare('SELECT metadata_json FROM profile_events WHERE id=? AND owner_user_id=?');$q->execute([(int)$row['source_event_id'],(int)$row['owner_user_id']]);$metadata=vp3_profile_analytics_json_v1($q->fetchColumn());
    $mid=$metadata['message_id']??null;$cid=$metadata['conversation_id']??null;if(!is_int($mid)||$mid<1||!is_int($cid)||$cid<1)return false;
    $q=$pdo->prepare('SELECT request_id FROM profile_image_edits_v1 WHERE owner_user_id=? AND conversation_id=? AND result_message_id=?');$q->execute([(int)$row['owner_user_id'],$cid,$mid]);if($q->fetchColumn())return true;
    $q=$pdo->prepare('SELECT m.context_json FROM profile_agent_messages m INNER JOIN profile_agent_conversations c ON c.id=m.conversation_id AND c.owner_user_id=? WHERE m.id=? AND m.conversation_id=?');$q->execute([(int)$row['owner_user_id'],$mid,$cid]);$message=vp3_profile_analytics_json_v1($q->fetchColumn());
    return array_key_exists('profile_image_request',$message??[])||($message['answer_mode']??null)==='profile_image_edit';
}
/** null = ordinary attention; 0 = withheld/already present; 1 = exact repair. */
function vp3_profile_image_owner_notice_repair_v1(PDO $pdo,array $row): ?int
{
    if(!vp3_profile_image_owner_notice_owns_attention_v1($pdo,$row))return null;
    if(!$pdo->inTransaction())throw new RuntimeException('Image notification repair requires the attention transaction.');
    if(!vp3_profile_image_owner_notice_ready_v1($pdo)||!in_array($row['status'],['pending','seen','snoozed'],true))return 0;
    $marker=vp3_profile_analytics_json_v1($row['context_json'])['profile_image_notice']??null;
    if(!is_array($marker)||!is_string($marker['request_id']??null))return 0;
    try{$source=vp3_profile_image_owner_notice_source_v1($pdo,(int)$row['owner_user_id'],$marker['request_id'],(int)$row['source_conversation_id']);}catch(VP3ProfileAgentPublicException){return 0;}
    if(!$source||!vp3_profile_image_owner_notice_attention_marker_v1($row,$source))return 0;
    $text=vp3_profile_image_owner_notice_text_v1($source);
    if($row['headline']!==$text['title']||$row['summary']!==$text['body'])return 0;
    $q=$pdo->prepare("SELECT id FROM notifications WHERE user_id=? AND source_type='profile_event' AND source_id=?".vp3_profile_handoff_lock_pa3($pdo));$q->execute([$source['owner_user_id'],$source['profile_event_id']]);if($q->fetchColumn())return 0;
    $read=(int)$row['read_generation']>=(int)$row['wake_generation'];$readAt=$read?gmdate('Y-m-d H:i:s',intdiv(max(1,(int)$row['state_changed_at_ms']?:$source['completed_at_ms']),1000)):null;
    $pdo->prepare("INSERT INTO notifications(user_id,type,title,body,target_url,source_type,source_id,is_read,created_at,read_at) VALUES(?,'profile_image_completed',?,?,?,'profile_event',?,?,?,?)")
        ->execute([$source['owner_user_id'],$text['title'],$text['body'],$text['target'],$source['profile_event_id'],$read?1:0,$source['completed_at'],$readAt]);
    $fresh=vp3_profile_image_owner_notice_source_v1($pdo,$source['owner_user_id'],$source['request_id'],$source['public_conversation_id']);
    if(!$fresh||!hash_equals($source['source_hash'],$fresh['source_hash']))throw new RuntimeException('Image notification recovery evidence changed.');
    return 1;
}

/** Called after the canonical workflow success is saved, in the same publication transaction. */
function vp3_profile_image_owner_notice_completed_v1(PDO $pdo,array $turn,int $resultMessageId): void
{
    if(!$pdo->inTransaction())throw new RuntimeException('Image completion attention requires its publication transaction.');
    if(!vp3_profile_image_owner_notice_ready_v1($pdo))return;
    $q=$pdo->prepare("SELECT request_id FROM profile_image_edits_v1 WHERE owner_user_id=? AND turn_id=? AND visitor_message_id=? AND result_message_id=? AND state='completed'");$q->execute([(int)$turn['owner_user_id'],(int)$turn['id'],(int)$turn['visitor_message_id'],$resultMessageId]);$id=$q->fetchColumn();if(!is_string($id))return;
    $source=vp3_profile_image_owner_notice_proof_v1($pdo,(int)$turn['owner_user_id'],$id,(int)$turn['conversation_id']);if(!$source)throw new RuntimeException('Image completion evidence is unavailable.');
    $owner=$source['owner_user_id'];$q=$pdo->prepare('SELECT id FROM users WHERE id=?'.vp3_profile_handoff_lock_pa3($pdo));$q->execute([$owner]);if(!$q->fetchColumn())throw new RuntimeException('Image owner is unavailable.');
    if(vp3_profile_image_owner_notice_attention_v1($pdo,$source,true))return;
    $q=$pdo->prepare('SELECT id FROM agent_attention_items WHERE source_event_id=?');$q->execute([$source['profile_event_id']]);if($q->fetchColumn())throw new RuntimeException('Image completion attention changed.');
    $marker=['contract'=>VP3_PROFILE_IMAGE_OWNER_NOTICE_V1,'request_id'=>$id,'source_hash'=>$source['source_hash'],'result_message_id'=>$resultMessageId];
    $text=vp3_profile_image_owner_notice_text_v1($source);$title=$text['title'];$summary=$text['body'];
    $pdo->prepare("INSERT INTO agent_attention_items(owner_user_id,source_event_id,source_conversation_id,profile_agent_id,visitor_user_id,attention_type,priority,headline,summary,assessment,recommended_response,actions_json,context_json,read_generation) VALUES(?,?,?,?,?,'message_sent',60,?,?,?,?,?,?,0)")
        ->execute([$owner,$source['profile_event_id'],$source['public_conversation_id'],(int)$source['_row']['profile_agent_id'],(int)$source['_row']['visitor_user_id']?:null,$title,$summary,'Verified completed visitor image.','Review the reference and result; reply if you wish.',json_encode(['open_conversation','reply','ignore'],JSON_THROW_ON_ERROR),json_encode(['profile_session_id'=>(int)$source['_row']['profile_session_id'],'profile_image_notice'=>$marker],JSON_THROW_ON_ERROR)]);
    $q=$pdo->prepare("SELECT id FROM notifications WHERE user_id=? AND source_type='profile_event' AND source_id=?");$q->execute([$owner,$source['profile_event_id']]);if($q->fetchColumn())throw new RuntimeException('Image completion notification changed.');
    $pdo->prepare("INSERT INTO notifications(user_id,type,title,body,target_url,source_type,source_id,is_read,created_at) VALUES(?,'profile_image_completed',?,?,?,'profile_event',?,0,?)")
        ->execute([$owner,$title,$summary,$text['target'],$source['profile_event_id'],$source['completed_at']]);
}

function vp3_profile_image_owner_notice_reference_v1(PDO $pdo,array $user,array $source,int $referenceId): array
{
    $snapshot=vp3_profile_analytics_json_v1($source['_row']['catalog_json']);$reference=null;
    foreach($snapshot['references']??[] as $candidate)if($candidate['asset_id']===$referenceId)$reference=$candidate;
    if(!$reference)vp3_profile_image_owner_notice_error_v1();
    $current=vp3_image_reference_source_v1($pdo,$user,$referenceId);
    foreach(['sha256','revision','mime_type','width','height'] as $field)if($current[$field]!==$reference[$field])vp3_profile_image_owner_notice_error_v1();
    if(strlen($current['bytes'])!==$reference['byte_size'])vp3_profile_image_owner_notice_error_v1();
    return $current;
}
/** Preview candidates are cheap metadata checks; only the byte endpoint certifies pixels. */
function vp3_profile_image_owner_notice_reference_available_v1(PDO $pdo,array $source,int $referenceId): bool
{
    $snapshot=vp3_profile_analytics_json_v1($source['_row']['catalog_json']);$reference=null;foreach($snapshot['references']??[] as $candidate)if($candidate['asset_id']===$referenceId)$reference=$candidate;
    if(!$reference)return false;$q=$pdo->prepare('SELECT id,user_id,media_type,mime_type,file_path,file_size,updated_at FROM user_media_assets WHERE id=? AND user_id=?');$q->execute([$referenceId,$source['owner_user_id']]);$asset=$q->fetch(PDO::FETCH_ASSOC);
    if(!$asset||$asset['media_type']!=='photo'||$asset['mime_type']!==$reference['mime_type']||(int)$asset['file_size']!==$reference['byte_size'])return false;
    $revision=hash('sha256',json_encode([$source['owner_user_id'],$referenceId,$asset['file_path'],$asset['mime_type'],(int)$asset['file_size'],(string)($asset['updated_at']??''),$reference['sha256']],JSON_THROW_ON_ERROR));
    if(!hash_equals($reference['revision'],$revision))return false;
    $base=realpath(media_studio_private_root());$root=realpath(media_studio_user_root($source['owner_user_id']));$path=realpath(STONEFELLOW_ROOT.'/'.ltrim((string)$asset['file_path'],'/'));
    return $base&&$root===$base.DIRECTORY_SEPARATOR.$source['owner_user_id']&&is_string($path)&&str_starts_with($path,$root.DIRECTORY_SEPARATOR)&&is_file($path)&&(int)filesize($path)===$reference['byte_size'];
}
function vp3_profile_image_owner_notice_url_v1(array $source,string $kind,int $reference=0,bool $preview=true): string
{
    $query=['action'=>'owner_image_notice','conversation_id'=>$source['public_conversation_id'],'request_id'=>$source['request_id'],'kind'=>$kind];
    if($kind==='reference')$query['reference_id']=$reference;if($preview)$query['preview']='1';
    return url('/api/profile-agent.php').'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
}
function vp3_profile_image_owner_notice_card_key_v1(array $delivery): string
{return hash('sha256',json_encode([(int)$delivery['chat_conversation_id'],(int)$delivery['chat_agent_id'],(int)$delivery['chat_message_id'],(int)$delivery['turn_id'],(int)($delivery['turn_version']??0)],JSON_THROW_ON_ERROR));}
function vp3_profile_image_owner_notice_delivery_map_v1(array $attention): array
{
    $map=$attention['_marker']['deliveries']??[];return is_array($map)&&count($map)<=64?$map:[];
}
function vp3_profile_image_owner_notice_one_delivery_valid_v1(PDO $pdo,array $source,array $attention,array $d): bool
{
    if(($d['source_hash']??null)!==$source['source_hash']||($d['wake_generation']??null)!==(int)$attention['wake_generation']
        ||!is_string($d['delivery_id']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$d['delivery_id']))return false;
    if(!array_key_exists('presented_at_ms',$d)||($d['presented_at_ms']!==null&&(!is_int($d['presented_at_ms'])||$d['presented_at_ms']<1)))return false;
    foreach(['chat_conversation_id','chat_agent_id','chat_message_id','turn_id','turn_version'] as $key)if(!is_int($d[$key]??null)||$d[$key]<($key==='chat_agent_id'?0:1))return false;
    $q=$pdo->prepare('SELECT d.delivery_id FROM profile_agent_handoff_deliveries_pa3 d INNER JOIN profile_agent_handoff_turns_pa3 t ON t.id=d.turn_id AND t.owner_user_id=d.owner_user_id WHERE d.owner_user_id=? AND d.delivery_id=? AND d.turn_id=? AND t.conversation_id=? AND d.chat_conversation_id=? AND d.chat_agent_id=? AND d.chat_message_id=? AND d.turn_version=? AND d.turn_version=t.version AND NOT EXISTS(SELECT 1 FROM profile_agent_handoff_turns_pa3 newer WHERE newer.owner_user_id=t.owner_user_id AND newer.conversation_id=t.conversation_id AND newer.id>t.id)');
    $q->execute([$source['owner_user_id'],$d['delivery_id'],$d['turn_id'],$source['public_conversation_id'],$d['chat_conversation_id'],$d['chat_agent_id'],$d['chat_message_id'],$d['turn_version']]);if(!$q->fetchColumn())return false;
    $q=$pdo->prepare('SELECT user_id,user_agent_id FROM chat_conversations WHERE id=?');$q->execute([$d['chat_conversation_id']]);$chat=$q->fetch(PDO::FETCH_ASSOC);
    if(!$chat||(int)$chat['user_id']!==$source['owner_user_id']||(int)($chat['user_agent_id']??0)!==$d['chat_agent_id'])return false;
    $q=$pdo->prepare("SELECT 1 FROM chat_messages WHERE id=? AND conversation_id=? AND role='assistant' AND user_id IS NULL AND message='Profile visitor conversation.'");$q->execute([$d['chat_message_id'],$d['chat_conversation_id']]);if(!$q->fetchColumn())return false;
    try{vp3_profile_handoff_card_identity_pa3($pdo,$source['owner_user_id'],$d['chat_conversation_id'],$d['chat_message_id'],$d['turn_id'],$source['public_conversation_id']);return true;}catch(VP3ProfileHandoffException){return false;}
}
function vp3_profile_image_owner_notice_delivery_valid_v1(PDO $pdo,array $source,array $attention): bool
{
    foreach(vp3_profile_image_owner_notice_delivery_map_v1($attention) as $key=>$marker)if(is_array($marker)&&$key===vp3_profile_image_owner_notice_card_key_v1($marker)&&vp3_profile_image_owner_notice_one_delivery_valid_v1($pdo,$source,$attention,$marker))return true;return false;
}
function vp3_profile_image_owner_notice_projection_v1(PDO $pdo,array $source): array
{
    $user=vp3_profile_image_owner_notice_owner_v1($pdo,$source['owner_user_id'],$source['public_conversation_id']);$attention=vp3_profile_image_owner_notice_attention_v1($pdo,$source);
    $result=false;try{$path=vp3_profile_image_edit_path_v1($source['owner_user_id'],$source['request_id']);$result=is_file($path)&&(int)filesize($path)===(int)$source['_row']['output_bytes'];}catch(RuntimeException){}
    $references=[];foreach($source['_catalog']['references'] as $reference){$available=vp3_profile_image_owner_notice_reference_available_v1($pdo,$source,$reference['asset_id']);
        $references[]=['asset_id'=>$reference['asset_id'],'title'=>$reference['title'],'available'=>$available,'preview_url'=>$available?vp3_profile_image_owner_notice_url_v1($source,'reference',$reference['asset_id']):null];}
    $disposition=$attention?vp3_profile_attention_disposition_pa4b($attention):'unavailable';$read=$attention?(int)$attention['read_generation']>=(int)$attention['wake_generation']:false;
    $due=$attention&&($attention['status']!=='snoozed'||vp3_profile_attention_due_pa4b($attention));$pending=$attention&&!$read&&$due&&in_array($disposition,['pending','snoozed'],true);
    $delivered=$attention&&vp3_profile_image_owner_notice_delivery_valid_v1($pdo,$source,$attention);
    $out=['request_id'=>$source['request_id'],'public_conversation_id'=>$source['public_conversation_id'],'turn_id'=>$source['turn_id'],'visitor_message_id'=>$source['visitor_message_id'],'result_message_id'=>$source['result_message_id'],
        'completed_at'=>$source['completed_at'],'visitor_prompt'=>mb_substr($source['_row']['prompt'],0,4000),'collection_name'=>$source['_catalog']['name'],'is_revision'=>(int)$source['_row']['base_message_id']>0,
        'source_hash'=>$source['source_hash'],'source_credit'=>$source['source_credit'],'attention_id'=>$attention?(int)$attention['id']:0,'notification_id'=>$attention?(int)$attention['_notification']['id']:0,
        'state_revision'=>$attention?(int)$attention['state_revision']:0,'wake_generation'=>$attention?(int)$attention['wake_generation']:0,'read'=>$read,'disposition'=>$disposition,
        'delivery_needed'=>$pending&&!$delivered,'presentation_needed'=>$pending,
        'result'=>['available'=>$result,'preview_url'=>$result?vp3_profile_image_owner_notice_url_v1($source,'result'):null,'download_url'=>$result?vp3_profile_image_owner_notice_url_v1($source,'result',0,false):null],'references'=>$references];
    $fresh=vp3_profile_image_owner_notice_source_v1($pdo,$source['owner_user_id'],$source['request_id'],$source['public_conversation_id']);if(!$fresh||!hash_equals($source['source_hash'],$fresh['source_hash']))vp3_profile_image_owner_notice_error_v1();return $out;
}
function vp3_profile_image_owner_notice_v1(PDO $pdo,int $owner,int $publicCid,string $requestId): ?array
{
    $source=vp3_profile_image_owner_notice_source_v1($pdo,$owner,$requestId,$publicCid);
    return $source?vp3_profile_image_owner_notice_projection_v1($pdo,$source):null;
}
/** Filter ordinary messages and future snoozes before the bounded proof scan. */
function vp3_profile_image_owner_notice_candidates_v1(PDO $pdo,int $owner,int $cid,int $limit): array
{
    $limit=max(1,min(401,$limit));$mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $extract=static function(string $column,string $key)use($mysql):string{
        $value="JSON_EXTRACT(CASE WHEN JSON_VALID($column) THEN $column ELSE '{}' END,'$.".$key."')";
        return $mysql?'JSON_UNQUOTE('.$value.')':$value;
    };
    $request=$extract('a.context_json','profile_image_notice.request_id');$contract=$extract('a.context_json','profile_image_notice.contract');
    $message=$extract('e.metadata_json','message_id');$conversation=$extract('e.metadata_json','conversation_id');
    $sql="SELECT DISTINCT a.id,i.request_id FROM agent_attention_items a
        INNER JOIN notifications n ON n.user_id=a.owner_user_id AND n.source_type='profile_event' AND n.source_id=a.source_event_id AND n.type='profile_image_completed'
        INNER JOIN profile_events e ON e.id=a.source_event_id AND e.owner_user_id=a.owner_user_id AND e.event_type='message_sent'
        INNER JOIN profile_image_edits_v1 i ON i.request_id=$request AND i.owner_user_id=a.owner_user_id AND i.conversation_id=a.source_conversation_id AND i.profile_agent_id=a.profile_agent_id
            AND i.profile_agent_id=e.profile_agent_id AND i.profile_session_id=e.profile_session_id AND i.state='completed' AND i.result_message_id>0 AND i.result_message_id=$message AND i.conversation_id=$conversation
        WHERE a.owner_user_id=? AND a.attention_type='message_sent' AND $contract=? AND a.read_generation<a.wake_generation
            AND (a.status IN ('pending','seen') OR (a.status='snoozed' AND a.snoozed_until<=?))";
    $params=[$owner,VP3_PROFILE_IMAGE_OWNER_NOTICE_V1,gmdate('Y-m-d H:i:s',intdiv(vp3_profile_attention_now_pa4b(),1000))];
    if($cid>0){$sql.=' AND a.source_conversation_id=?';$params[]=$cid;}
    $q=$pdo->prepare($sql.' ORDER BY a.id ASC LIMIT '.$limit);$q->execute($params);return array_column($q->fetchAll(PDO::FETCH_ASSOC),'request_id');
}
function vp3_profile_image_owner_notices_v1(PDO $pdo,int $owner,int $publicCid,int $limit=20): array
{
    vp3_profile_image_owner_notice_owner_v1($pdo,$owner,$publicCid);$out=['contract'=>VP3_PROFILE_IMAGE_OWNER_NOTICES_V1,'ready'=>vp3_profile_image_owner_notice_ready_v1($pdo),'items'=>[],'truncated'=>false];if(!$out['ready']||$publicCid<1)return $out;
    $limit=max(1,min(100,$limit));$scan=min(400,max(40,$limit*4));
    $pending=vp3_profile_image_owner_notice_candidates_v1($pdo,$owner,$publicCid,$scan+1);$out['truncated']=count($pending)>$scan;$requests=array_fill_keys(array_slice($pending,0,$scan),true);
    $q=$pdo->prepare("SELECT request_id FROM profile_image_edits_v1 WHERE owner_user_id=? AND conversation_id=? AND state='completed' ORDER BY visitor_message_id DESC LIMIT ".($limit+1));$q->execute([$owner,$publicCid]);$history=$q->fetchAll(PDO::FETCH_COLUMN);$out['truncated']=$out['truncated']||count($history)>$limit;
    foreach($history as $request)$requests[$request]=true;
    $items=[];foreach(array_keys($requests) as $request){$item=vp3_profile_image_owner_notice_v1($pdo,$owner,$publicCid,$request);if($item)$items[]=$item;}
    usort($items,static fn(array $a,array $b):int=>((int)$b['presentation_needed']<=>(int)$a['presentation_needed'])?:($a['presentation_needed']?($a['visitor_message_id']<=>$b['visitor_message_id']):($b['visitor_message_id']<=>$a['visitor_message_id'])));
    $out['truncated']=$out['truncated']||count($items)>$limit;$out['items']=array_slice($items,0,$limit);vp3_profile_image_owner_notice_owner_v1($pdo,$owner,$publicCid);return $out;
}

function vp3_profile_image_owner_notice_file_v1(PDO $pdo,int $owner,int $publicCid,string $requestId,string $kind,int $referenceId=0): array
{
    if($publicCid<1||!in_array($kind,['result','reference'],true)||($kind==='result'&&$referenceId!==0)||($kind==='reference'&&$referenceId<1))vp3_profile_image_owner_notice_error_v1();
    $user=vp3_profile_image_owner_notice_owner_v1($pdo,$owner,$publicCid);$source=vp3_profile_image_owner_notice_source_v1($pdo,$owner,$requestId,$publicCid);if(!$source)vp3_profile_image_owner_notice_error_v1();
    try{if($kind==='result')$file=['bytes'=>vp3_profile_image_edit_output_bytes_v1($source['_row']),'mime'=>'image/png','name'=>'edited-photo.png'];
        else{$reference=vp3_profile_image_owner_notice_reference_v1($pdo,$user,$source,$referenceId);$extension=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$reference['mime_type']];$file=['bytes'=>$reference['bytes'],'mime'=>$reference['mime_type'],'name'=>'reference-image-'.$referenceId.'.'.$extension];}
    }catch(PDOException $error){throw $error;}catch(DomainException|InvalidArgumentException|RuntimeException){vp3_profile_image_owner_notice_error_v1();}
    $fresh=vp3_profile_image_owner_notice_source_v1($pdo,$owner,$requestId,$publicCid);if(!$fresh||!hash_equals($source['source_hash'],$fresh['source_hash']))vp3_profile_image_owner_notice_error_v1();
    if($kind==='reference'){
        try{$checked=vp3_profile_image_owner_notice_reference_v1($pdo,$user,$fresh,$referenceId);if(!hash_equals(hash('sha256',$file['bytes']),$checked['sha256']))vp3_profile_image_owner_notice_error_v1();}
        catch(DomainException|InvalidArgumentException|VP3ProfileAgentPublicException){vp3_profile_image_owner_notice_error_v1();}
    }
    vp3_profile_image_owner_notice_owner_v1($pdo,$owner,$publicCid);return $file;
}

/** Discovery is independent of the ordinary latest-twenty conversation list. */
function vp3_profile_image_owner_notice_pending_turns_v1(PDO $pdo,int $owner,int $limit=20): array
{
    vp3_profile_image_owner_notice_owner_v1($pdo,$owner);if(!vp3_profile_image_owner_notice_ready_v1($pdo))return [];$limit=max(1,min(100,$limit));
    $out=[];foreach(vp3_profile_image_owner_notice_candidates_v1($pdo,$owner,0,400) as $request){
        $source=vp3_profile_image_owner_notice_source_v1($pdo,$owner,$request);if(!$source)continue;$a=vp3_profile_image_owner_notice_attention_v1($pdo,$source);if(!$a||($a['status']==='snoozed'&&!vp3_profile_attention_due_pa4b($a)))continue;
        $cid=$source['public_conversation_id'];if(isset($out[$cid]))continue;$q=$pdo->prepare('SELECT * FROM profile_agent_handoff_turns_pa3 WHERE owner_user_id=? AND conversation_id=? ORDER BY id DESC LIMIT 1');$q->execute([$owner,$cid]);$turn=$q->fetch(PDO::FETCH_ASSOC);if($turn)$out[$cid]=$turn;if(count($out)>=$limit)break;
    }
    vp3_profile_image_owner_notice_owner_v1($pdo,$owner);return array_values($out);
}

function vp3_profile_image_owner_notice_native_delivery_v1(PDO $pdo,array $user,array $turn,array $delivery,int $chatCid,int $chatAid): array
{
    if(!$pdo->inTransaction())throw new RuntimeException('Image notice delivery requires the native delivery transaction.');
    $owner=(int)$user['id'];vp3_profile_handoff_owner_pa3($pdo,$user,$chatCid,$chatAid);$cid=(int)$turn['conversation_id'];
    $q=$pdo->prepare('SELECT id FROM profile_agent_handoff_turns_pa3 WHERE owner_user_id=? AND conversation_id=? ORDER BY id DESC LIMIT 1');$q->execute([$owner,$cid]);if((int)$q->fetchColumn()!==(int)$turn['id'])vp3_profile_handoff_error_pa3();
    $q=$pdo->prepare('SELECT * FROM profile_agent_handoff_deliveries_pa3 WHERE delivery_id=? AND owner_user_id=? AND turn_id=? AND chat_conversation_id=? AND chat_agent_id=? AND chat_message_id=?'.vp3_profile_handoff_lock_pa3($pdo));$q->execute([(string)($delivery['delivery_id']??''),$owner,(int)$turn['id'],$chatCid,$chatAid,(int)($delivery['chat_message_id']??0)]);$stored=$q->fetch(PDO::FETCH_ASSOC);if(!$stored)vp3_profile_handoff_error_pa3();
    if((int)$stored['turn_version']!==(int)$turn['version'])vp3_profile_handoff_error_pa3();
    $q=$pdo->prepare("SELECT 1 FROM chat_messages WHERE id=? AND conversation_id=? AND role='assistant' AND user_id IS NULL AND message='Profile visitor conversation.'");$q->execute([(int)$stored['chat_message_id'],$chatCid]);if(!$q->fetchColumn())vp3_profile_handoff_error_pa3();
    vp3_profile_handoff_card_identity_pa3($pdo,$owner,$chatCid,(int)$stored['chat_message_id'],(int)$turn['id'],$cid);return $stored;
}
/** Save exact delivery before returning it; visibility acknowledgement is separate. */
function vp3_profile_image_owner_notice_delivered_v1(PDO $pdo,array $user,array $turn,array $delivery,int $chatCid,int $chatAid): array
{
    $stored=vp3_profile_image_owner_notice_native_delivery_v1($pdo,$user,$turn,$delivery,$chatCid,$chatAid);$owner=(int)$user['id'];$cid=(int)$turn['conversation_id'];
    $out=vp3_profile_image_owner_notices_v1($pdo,$owner,$cid);
    foreach($out['items'] as &$item){if(!$item['presentation_needed'])continue;$source=vp3_profile_image_owner_notice_source_v1($pdo,$owner,$item['request_id'],$cid);if(!$source||!hash_equals($item['source_hash'],$source['source_hash']))vp3_profile_handoff_error_pa3();$a=vp3_profile_image_owner_notice_attention_v1($pdo,$source,true);if(!$a)vp3_profile_handoff_error_pa3();
        $context=$a['_context'];$marker=['delivery_id'=>$stored['delivery_id'],'chat_conversation_id'=>$chatCid,'chat_agent_id'=>$chatAid,'chat_message_id'=>(int)$stored['chat_message_id'],'turn_id'=>(int)$turn['id'],'turn_version'=>(int)$turn['version'],'source_hash'=>$source['source_hash'],'wake_generation'=>(int)$a['wake_generation'],'presented_at_ms'=>null];$key=vp3_profile_image_owner_notice_card_key_v1($marker);$map=vp3_profile_image_owner_notice_delivery_map_v1($a);
        if(!isset($map[$key])||!vp3_profile_image_owner_notice_one_delivery_valid_v1($pdo,$source,$a,$map[$key])){
            // Tabs sharing a native Chat card share this proof. Other private
            // Chat cards retain their own represented-image proof until ACK.
            foreach($map as $savedKey=>$saved)if(!is_array($saved)||!vp3_profile_image_owner_notice_one_delivery_valid_v1($pdo,$source,$a,$saved))unset($map[$savedKey]);
            if(count($map)>=64)vp3_profile_handoff_error_pa3('HANDOFF_UNAVAILABLE',409);
            $map[$key]=$marker;$context['profile_image_notice']['deliveries']=$map;
            $q=$pdo->prepare('UPDATE agent_attention_items SET context_json=?,state_revision=state_revision+1,state_changed_at_ms=? WHERE id=? AND owner_user_id=? AND state_revision=? AND wake_generation=?');$q->execute([json_encode($context,JSON_THROW_ON_ERROR),vp3_profile_handoff_now_pa3(),(int)$a['id'],$owner,(int)$a['state_revision'],(int)$a['wake_generation']]);if($q->rowCount()!==1)vp3_profile_handoff_error_pa3();$item['state_revision']++;}
        $item['delivery_needed']=false;
    }unset($item);
    vp3_profile_handoff_owner_pa3($pdo,$user,$chatCid,$chatAid);return $out;
}

/** A late ACK can consume only the exact render identities that were visible. */
function vp3_profile_image_owner_notice_ack_v1(PDO $pdo,array $user,array $turn,array $delivery,int $chatCid,int $chatAid,array $shown): void
{
    $stored=vp3_profile_image_owner_notice_native_delivery_v1($pdo,$user,$turn,$delivery,$chatCid,$chatAid);$owner=(int)$user['id'];$cid=(int)$turn['conversation_id'];
    if(!array_is_list($shown)||count($shown)>20)vp3_profile_handoff_error_pa3('HANDOFF_INVALID',422);$seen=[];
    foreach($shown as $item){if(!is_array($item)||array_diff(array_keys($item),['request_id','source_hash','attention_id','wake_generation'])||count($item)!==4
        ||!is_string($item['request_id'])||!preg_match('/\A[a-f0-9]{32}\z/D',$item['request_id'])||isset($seen[$item['request_id']])
        ||!is_string($item['source_hash'])||!preg_match('/\A[a-f0-9]{64}\z/D',$item['source_hash'])||!is_int($item['attention_id'])||$item['attention_id']<1||!is_int($item['wake_generation'])||$item['wake_generation']<1)vp3_profile_handoff_error_pa3('HANDOFF_INVALID',422);
        $seen[$item['request_id']]=true;$source=vp3_profile_image_owner_notice_source_v1($pdo,$owner,$item['request_id'],$cid);if(!$source||!hash_equals($item['source_hash'],$source['source_hash']))vp3_profile_handoff_error_pa3();
        $a=vp3_profile_image_owner_notice_attention_v1($pdo,$source,true);$key=vp3_profile_image_owner_notice_card_key_v1($stored);$map=$a?vp3_profile_image_owner_notice_delivery_map_v1($a):[];$d=$map[$key]??null;
        if(!$a||(int)$a['id']!==$item['attention_id']||(int)$a['wake_generation']!==$item['wake_generation']||!is_array($d)
            ||!vp3_profile_image_owner_notice_one_delivery_valid_v1($pdo,$source,$a,$d))vp3_profile_handoff_error_pa3();
        if((int)$a['read_generation']>=(int)$a['wake_generation'])continue;
        $context=$a['_context'];$context['profile_image_notice']['deliveries'][$key]['presented_at_ms']=vp3_profile_handoff_now_pa3();
        $q=$pdo->prepare("UPDATE agent_attention_items SET status=CASE WHEN status IN ('pending','seen','snoozed') THEN 'seen' ELSE status END,context_json=?,read_generation=wake_generation,state_revision=state_revision+1,state_changed_at_ms=? WHERE id=? AND owner_user_id=? AND state_revision=? AND wake_generation=?");$q->execute([json_encode($context,JSON_THROW_ON_ERROR),vp3_profile_handoff_now_pa3(),(int)$a['id'],$owner,(int)$a['state_revision'],(int)$a['wake_generation']]);if($q->rowCount()!==1)vp3_profile_handoff_error_pa3();
        $pdo->prepare('UPDATE notifications SET is_read=1,read_at=? WHERE id=? AND user_id=?')->execute([gmdate('Y-m-d H:i:s'),(int)$a['_notification']['id'],$owner]);
    }
    vp3_profile_handoff_owner_pa3($pdo,$user,$chatCid,$chatAid);
}
