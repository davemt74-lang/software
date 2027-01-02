<?php
declare(strict_types=1);

require_once __DIR__.'/fitness-connection-v2.php';
require_once __DIR__.'/connection-main-feed-v1.php';

const VP3_FITNESS_FEED_MARKER_V1='VP3 Fitness connected.';
const VP3_FITNESS_FEED_CONTEXT_V1=['source'=>'fitness_connection_v1'];

/** Announce the confirmed account only. Specialist activation and sharing are independent choices. */
function vp3_fitness_feed_sync_v1(PDO $db,array $user,array $grant):?array
{
    if(!vp3_fitness_private_v2($user)||empty($grant['linked'])||($grant['status']??'')!=='active'
        ||(int)($grant['id']??0)<1||!has_permission('account.access',$user)||!has_permission('chat.access',$user))return null;
    $owner=(int)$user['id'];
    $meta=json_decode((string)($grant['metadata_json']??''),true);
    // Existing confirmed links have no generation. Re-signing in keeps their original receipt.
    $link=hash('sha256',$grant['id'].':'.($meta['fitness_feed_link_v1']??'legacy'));
    $current=static fn(bool $lock):bool=>vp3_fitness_grant_v2($db,$owner,$lock)===$grant;
    return vp3_connection_feed_sync_v1($db,$user,'vp3_fitness_feed_v1_'.$owner,$link,
        VP3_FITNESS_FEED_MARKER_V1,VP3_FITNESS_FEED_CONTEXT_V1,$current);
}
