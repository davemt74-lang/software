<?php
declare(strict_types=1);

require_once __DIR__.'/fourbag-v33.php';
require_once __DIR__.'/connection-main-feed-v1.php';

const VP3_FOURBAG_FEED_MARKER_V1='Fourbag player connection.';
const VP3_FOURBAG_FEED_CONTEXT_V1=['source'=>'fourbag_connection_v1'];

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
    $current=static function(bool $lock)use($db,$owner,$row):bool{
        if(!$lock)return vp3_fb33_row($db,$owner)===$row;
        $q=$db->prepare('SELECT * FROM vp3_fourbag_v33 WHERE owner_id=?'.vp3_private_owner_chat_lock_v1($db,true));
        $q->execute([$owner]);
        return $q->fetch(PDO::FETCH_ASSOC)===$row;
    };
    return vp3_connection_feed_sync_v1($db,$user,$key,$link,VP3_FOURBAG_FEED_MARKER_V1,VP3_FOURBAG_FEED_CONTEXT_V1,$current);
}
