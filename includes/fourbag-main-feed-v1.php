<?php
declare(strict_types=1);

require_once __DIR__.'/fourbag-v33.php';
require_once __DIR__.'/main-feed-v1.php';
require_once __DIR__.'/private-owner-chat-v1.php';
require_once __DIR__.'/request-performance.php';

const VP3_FOURBAG_FEED_MARKER_V1='Fourbag player connection.';
const VP3_FOURBAG_FEED_CONTEXT_V1=['source'=>'fourbag_connection_v1'];

/** One receipt per owner. A deleted or edited message must not trigger another announcement. */
function vp3_fourbag_feed_receipt_v1(PDO $db,string $key,bool $lock=false):?array
{
    $q=$db->prepare('SELECT setting_value FROM settings WHERE setting_key=?'.vp3_private_owner_chat_lock_v1($db,$lock));
    $q->execute([$key]);
    $raw=$q->fetchColumn();
    if($raw===false)return null;
    $receipt=json_decode((string)$raw,true,4);
    return is_array($receipt)?$receipt:[];
}

function vp3_fourbag_feed_existing_v1(PDO $db,array $feed,array $receipt):?array
{
    $id=(int)($receipt['message_id']??0);
    if($id<1||($receipt['conversation_id']??0)!==$feed['conversation_id']||($receipt['agent_id']??-1)!==$feed['agent_id'])return null;
    $q=$db->prepare("SELECT message,context_json FROM chat_messages WHERE id=? AND conversation_id=? AND role='assistant' AND user_id IS NULL");
    $q->execute([$id,$feed['conversation_id']]);
    $m=$q->fetch(PDO::FETCH_ASSOC);
    if(!$m||$m['message']!==VP3_FOURBAG_FEED_MARKER_V1||json_decode((string)$m['context_json'],true,4)!==VP3_FOURBAG_FEED_CONTEXT_V1)return null;
    return $feed+['message_id'=>$id,'created'=>false];
}

/**
 * Only call after Fourbag verified this exact active link. The saved message is
 * neutral. The private status endpoint supplies all revocable details live.
 */
function vp3_fourbag_feed_sync_v1(PDO $db,array $user,array $row):?array
{
    $owner=(int)($user['id']??0);
    if($db->inTransaction()||!vp3_fb33_private($user)||(int)($row['owner_id']??0)!==$owner
        ||($row['link_state']??'')!=='linked'||!preg_match('/^[a-f0-9]{24}$/D',(string)($row['link_ref']??'')))return null;
    $key='vp3_fourbag_feed_v1_'.$owner;
    $link=hash('sha256',$row['link_ref']);
    $feed=vp3_main_feed_v1($db,$owner,false);
    if(!$feed)return null;
    try{
        // Normal refresh is read-only. Never bind a different Chat or resurrect a deleted card.
        $receipt=vp3_fourbag_feed_receipt_v1($db,$key);
        if($receipt!==null&&(!isset($receipt['link'])||$receipt['link']===$link)){
            vp3_private_owner_chat_scope_v1($db,$user,$feed['agent_id'],$feed['conversation_id'],false,true);
            if(!isset($receipt['link'])||vp3_fb33_row($db,$owner)!==$row)return null;
            return vp3_fourbag_feed_existing_v1($db,$feed,$receipt);
        }
        return request_performance_poll_transaction_v1($db,static function()use($db,$owner,$user,$row,$key,$link,$feed):?array{
            $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
            $db->beginTransaction();
            try{
                // Serialize concurrent first loads. SQLite needs a write reservation before reads.
                if(!$mysql)$db->prepare('UPDATE settings SET setting_value=setting_value WHERE setting_key=?')->execute([$key]);
                vp3_private_owner_chat_scope_v1($db,$user,$feed['agent_id'],$feed['conversation_id'],true,true);
                $q=$db->prepare('SELECT * FROM vp3_fourbag_v33 WHERE owner_id=?'.vp3_private_owner_chat_lock_v1($db,true));
                $q->execute([$owner]);
                if($q->fetch(PDO::FETCH_ASSOC)!==$row||vp3_main_feed_v1($db,$owner)!==$feed)return null;
                $receipt=vp3_fourbag_feed_receipt_v1($db,$key,true);
                if($receipt!==null){
                    if(!isset($receipt['link']))return null;
                    if($receipt['link']===$link)return vp3_fourbag_feed_existing_v1($db,$feed,$receipt);
                }
                $now=gmdate('Y-m-d H:i:s');
                $db->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at)
                    VALUES(?,NULL,'assistant',?,?,?)")->execute([$feed['conversation_id'],VP3_FOURBAG_FEED_MARKER_V1,json_encode(VP3_FOURBAG_FEED_CONTEXT_V1),$now]);
                $id=(int)$db->lastInsertId();
                if($id<1)return null;
                $receipt=$feed+['message_id'=>$id,'link'=>$link];
                $upsert=$mysql?' ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)'
                    :' ON CONFLICT(setting_key) DO UPDATE SET setting_value=excluded.setting_value';
                $db->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?)'.$upsert)
                    ->execute([$key,json_encode($receipt,JSON_THROW_ON_ERROR)]);
                $db->prepare('UPDATE chat_conversations SET updated_at=? WHERE id=? AND user_id=?')->execute([$now,$feed['conversation_id'],$owner]);
                $db->commit();
                return $feed+['message_id'=>$id,'created'=>true];
            }finally{
                if($db->inTransaction())$db->rollBack();
            }
        });
    }catch(Vp3PrivateOwnerChatExceptionV1){
        return null;
    }catch(PDOException $e){
        if(request_performance_poll_busy_v1($e))return null;
        throw $e;
    }
}
