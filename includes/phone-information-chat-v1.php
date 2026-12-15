<?php
declare(strict_types=1);

require_once __DIR__.'/phone-reply-chat-v1.php';

/** A test request belongs to the private Chat chosen when that test was armed. */
function vp3_phone_information_test_origin_v1(PDO $pdo,int $owner,string $exchange): ?array
{
    try{$q=$pdo->prepare('SELECT config_json FROM vp3_phone_test_runs_v1 WHERE owner_user_id=? AND test_id=?');$q->execute([$owner,$exchange]);$json=$q->fetchColumn();}
    catch(PDOException $error){
        if($error->getCode()==='42S02'||str_contains($error->getMessage(),'no such table: vp3_phone_test_runs_v1'))return null;
        throw $error;
    }
    return is_string($json)?json_decode($json,true,32,JSON_THROW_ON_ERROR):null;
}
function vp3_phone_information_chat_scope_v1(PDO $pdo,int $uid,int $aid,int $cid,array $row): bool
{
    $test=vp3_phone_information_test_origin_v1($pdo,$uid,$row['exchange_id']);
    if($test!==null)return ($test['mode']??null)==='TEST MODE'&&($test['request']??false)===true
        &&($test['agent_id']??null)===$aid&&($test['conversation_id']??null)===$cid
        &&($test['recipient']['device_id']??null)===$row['device_id']
        &&hash_equals((string)($test['recipient']['token_hash']??''),(string)$row['token_hash'])
        &&($test['recipient']['profile_id']??null)===$row['profile_id']
        &&($test['recipient']['profile_revision']??null)===(int)$row['profile_revision'];
    return (bool)vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_paired_phone_threads_v1 WHERE owner_user_id=? AND device_id=? AND agent_id=? AND conversation_id=?',[$uid,$row['device_id'],$aid,$cid])->fetchColumn();
}
/** Rehydrate actual text only after the normal private owner Chat gate. */
function vp3_phone_information_chat_source_v1(PDO $pdo,int $uid,int $aid,int $cid,string $device,string $exchange): ?array
{
    if(!preg_match('/\A[a-f0-9]{32}\z/D',$exchange)||!vp3_phone_information_ready_v1($pdo))return null;
    $now=time();$q=$pdo->prepare("SELECT i.*,d.device_name,d.token_hash FROM vp3_phone_information_v1 i
        JOIN vp3_phone_communication_profiles_v1 p ON p.owner_user_id=i.owner_user_id AND p.device_id=i.device_id
          AND p.profile_id=i.profile_id AND p.revision=i.profile_revision AND p.owner_requests=1 AND p.holder_requests=1
        JOIN vp3_phone_devices_v1 d ON d.owner_user_id=i.owner_user_id AND d.id=i.device_id AND d.device_status='approved' AND d.expires_at>?
        WHERE i.owner_user_id=? AND i.device_id=? AND i.exchange_id=? AND i.state='completed' AND i.created_epoch>?");
    $q->execute([$now,$uid,$device,$exchange,$now-VP3_PHONE_INFO_RETENTION_V1]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||(!vp3_reply_destination_v1($pdo,$uid,$aid,$cid,$row)&&!vp3_phone_information_chat_scope_v1($pdo,$uid,$aid,$cid,$row)))return null;
    if(schema_metadata_table_exists($pdo,'phone_call_shares_v1'))
        $row['call_companion']=(bool)vp3_phone_sql_v1($pdo,'SELECT 1 FROM phone_call_shares_v1 WHERE owner_user_id=? AND device_id=? AND exchange_id=?',[$uid,$device,$exchange])->fetchColumn();
    return $row;
}
function vp3_phone_information_chat_reply_v1(PDO $pdo,int $uid,int $aid,int $cid,string $device,string $exchange): ?array
{
    $row=vp3_phone_information_chat_source_v1($pdo,$uid,$aid,$cid,$device,$exchange);
    if(!$row)return null;
    $name=mb_substr(trim($row['device_name'])?:'Connected phone #'.substr($device,0,8),0,120);
    $message=$row['response'];$speech='Reply from '.$name.': '.$message;
    if(vp3_phone_file_request_kind_v1($row['kind'])){
        $message=($row['kind']==='photo_request'?'Photo':'File').' submitted for request #'.substr($exchange,0,8).'.';
        $speech=$name.' responded to an information request. '.$message;
    }
    return trim($message)===''?null:['sender_name'=>$name,'device_id'=>$device,'message'=>$message,'speech'=>$speech,'reply'=>null];
}
function vp3_phone_information_chat_message_v1(PDO $pdo,int $uid,int $aid,int $cid,int $mid): ?array
{
    $q=$pdo->prepare("SELECT map_device_id,query_hash FROM vp3_phone_chat_turns_v1 WHERE owner_user_id=? AND agent_id=? AND conversation_id=? AND assistant_message_id=? AND map_link='information'");
    $q->execute([$uid,$aid,$cid,$mid]);$row=$q->fetch(PDO::FETCH_ASSOC);
    return $row?vp3_phone_information_chat_reply_v1($pdo,$uid,$aid,$cid,(string)$row['map_device_id'],(string)$row['query_hash']):null;
}
