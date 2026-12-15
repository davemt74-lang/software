<?php
declare(strict_types=1);
require_once __DIR__.'/try-on-looks-v1.php';
require_once __DIR__.'/ad-shopping-v1.php';

/** The shopper's preference is separate from a brand's campaign and the creative portrait grant. */
function vp3_ad_shopper_install(PDO $db):void
{
    vp3_looks_install($db);
    vp3_shopping_install($db);
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_ad_shoppers (
        owner_user_id INT UNSIGNED PRIMARY KEY, enabled INT NOT NULL DEFAULT 0,
        version CHAR(32) NOT NULL)");
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_ad_muted_campaigns (
        shopper BIGINT NOT NULL, campaign CHAR(32) NOT NULL, created_at BIGINT NOT NULL,
        PRIMARY KEY(shopper,campaign))");
}

function vp3_ad_shopper_setting(PDO $db,int $owner,bool $lock=false):array
{
    $ready=table_exists('vp3_ad_shoppers')&&table_exists('vp3_ad_muted_campaigns');
    $r=$ready?ad_row($db,'SELECT enabled,version FROM vp3_ad_shoppers WHERE owner_user_id=?'.($lock?ad_lock($db):''),[$owner]):[];
    return ['ready'=>$ready,'enabled'=>!empty($r['enabled']),'version'=>$r['version']??''];
}

/** The preference transaction already holds the owner lock. Leave claimed jobs to the
 *  worker's dispatch and delivery guards so any provider usage is still accounted for. */
function vp3_ad_cancel_pending_placements(PDO $db,int $owner):void
{
    if(!table_exists('agent_image_generations_v1')||!table_exists('agent_workflow_runs'))return;
    require_once __DIR__.'/agent-image-generation-v1.php';
    require_once __DIR__.'/agent-job-engine-v1900.php';
    $jobs=ad_query($db,"SELECT g.config_json,g.run_id,g.generation_id,r.status,r.source_key FROM agent_image_generations_v1 g
        JOIN agent_workflow_runs r ON r.id=g.run_id AND r.owner_user_id=g.owner_user_id
        WHERE g.owner_user_id=? AND g.provider_started_at='' AND r.source_kind='image_generation'
        AND r.status IN ('approved','paused') AND r.current_action_id IS NULL",[$owner])->fetchAll(PDO::FETCH_ASSOC);
    foreach($jobs as $job){
        // These identifier columns can inherit different collations on existing installations.
        if($job['generation_id']!==$job['source_key'])continue;
        if(vp3_image_try_on_role_v1(json_decode($job['config_json'],true)?:[])!=='automatic_ad')continue;
        $id=(int)$job['run_id'];
        $updated=ad_query($db,"UPDATE agent_workflow_runs SET status='cancelled',cancelled_at=UTC_TIMESTAMP(),
            next_attempt_at=NULL,progress_message='Sponsored matching turned off'
            WHERE id=? AND owner_user_id=? AND source_key=? AND status=? AND current_action_id IS NULL",
            [$id,$owner,$job['generation_id'],$job['status']]);
        if(!$updated->rowCount())continue;
        ad_query($db,"UPDATE agent_workflow_actions SET status='cancelled',completed_at=UTC_TIMESTAMP()
            WHERE run_id=? AND owner_user_id=? AND status='queued'",[$id,$owner]);
        agent_job_clear_control_state_v1900($db,$owner,$id);
        agent_workflow_event_v1400($db,$owner,$id,'cancelled',$job['status'],'cancelled','user','Sponsored matching turned off before dispatch.');
    }
}

function vp3_ad_shopper_save(PDO $db,array $user,int $agent,int $chat,array $input):array
{
    if(!is_bool($input['enabled']??null)||!is_string($input['version']??null))throw new InvalidArgumentException('Review sponsored ads.');
    require_once __DIR__.'/private-owner-chat-v1.php';
    return ad_tx($db,static function()use($db,$user,$agent,$chat,$input){
        $owner=(int)$user['id'];
        vp3_private_owner_chat_scope_v1($db,$user,$agent,$chat,true);
        $prior=vp3_ad_shopper_setting($db,$owner,true);
        if(!$prior['ready'])throw new DomainException('Run Database Upgrade for sponsored ads.',409);
        if(!hash_equals($prior['version'],$input['version']))throw new DomainException('Your ad settings changed. Reopen Try this on.',409);
        if($input['enabled'])vp3_specialist_runtime_assert_v1($db,$user,'advertising');
        if($prior['enabled']!==$input['enabled']){
            ad_query($db,'DELETE FROM vp3_ad_shoppers WHERE owner_user_id=?',[$owner]);
            ad_query($db,'INSERT INTO vp3_ad_shoppers(owner_user_id,enabled,version) VALUES(?,?,?)',[$owner,(int)$input['enabled'],ad_id()]);
            if(!$input['enabled'])vp3_ad_cancel_pending_placements($db,$owner);
        }
        return ['sponsored'=>vp3_ad_shopper_setting($db,$owner,true)];
    });
}

function vp3_ad_owner_portrait(PDO $db,int $owner,array $photo,bool $lock=false):bool
{
    if(($photo['kind']??null)==='media')return true;
    if(($photo['kind']??null)!=='portrait'||!table_exists('agent_participant_settings_v1'))return false;
    $self=ad_row($db,'SELECT self_participant_id FROM agent_participant_settings_v1 WHERE owner_user_id=?'.($lock?ad_lock($db):''),[$owner]);
    return (int)($self['self_participant_id']??0)>0&&(int)$self['self_participant_id']===($photo['id']??null);
}

/** Capture both permissions before observation. Changing either invalidates all prior automatic work. */
function vp3_ad_shopper_scope(PDO $db,array $user,int $agent,int $chat,?array $expected=null,bool $demo=false):array
{
    require_once __DIR__.'/private-owner-chat-v1.php';
    $lock=ad_tx_active($db);
    vp3_private_owner_chat_scope_v1($db,$user,$agent,$chat,$lock);
    $state=vp3_specialist_runtime_assert_v1($db,$user,'advertising');
    $setting=vp3_ad_shopper_setting($db,(int)$user['id'],$lock);
    if(!$demo&&(!$setting['ready']||!$setting['enabled']))throw new DomainException('Sponsored ads are off.',409);
    $stamp=['version'=>$setting['version'],'specialist'=>vp3_specialist_runtime_stamp_v1($state),'demo'=>$demo];
    if($expected!==null&&$expected!==$stamp)throw new DomainException('Advertising permission changed.',409);
    return $stamp;
}

function vp3_ad_muted(PDO $db,int $owner,string $campaign,bool $lock=false):bool
{
    return table_exists('vp3_ad_muted_campaigns')&&(bool)ad_row($db,'SELECT campaign FROM vp3_ad_muted_campaigns WHERE shopper=? AND campaign=?'.($lock?ad_lock($db):''),[$owner,$campaign]);
}

/** Shopper-wide rolling limit. A retry of the original product in the same Chat resolves its existing card. */
function vp3_ad_recent_campaigns(PDO $db,int $owner,string $parent,int $now,?string $campaign=null):array
{
    $args=[$owner,$now-86400,$parent];
    $sql='SELECT p.campaign FROM vp3_ad_offers o JOIN vp3_ad_placements p ON p.id=o.placement AND p.shopper=o.shopper
          WHERE o.shopper=? AND o.message_id IS NOT NULL AND p.created_at>? AND p.parent_key<>?';
    if($campaign!==null){
        $sql.=' AND p.campaign=? LIMIT 1';
        $args[]=$campaign;
        // Use a current read under the owner lock. Another Chat could have posted while this request waited.
        if(ad_tx_active($db))$sql.=ad_lock($db);
    }
    return array_fill_keys(ad_query($db,$sql,$args)->fetchAll(PDO::FETCH_COLUMN),true);
}

/** Use only a few matched campaign terms, never the photo description or the complete observation. */
function vp3_ad_why(array $meta):string
{
    $terms=[];
    foreach((array)($meta['match_terms']??[]) as $term){
        if(is_string($term)&&$term!==''&&mb_strlen($term)<=80&&vp3_ad_term($term)===$term)$terms[]=$term;
        if(count($terms)===3)break;
    }
    $reason=$terms?'Your product photo matched the campaign terms “'.implode('”, “',$terms).'”.':'This campaign matched the type of product you selected.';
    if(!empty($meta['brand_matched']))$reason.=' The same brand was visible in your photo.';
    if(!empty($meta['personalized']))$reason.=' This image used your approved portrait.';
    return $reason;
}

function vp3_ad_delivery_scope(PDO $db,array $user,array $row,array $match):array
{
    $campaign=$match['winner']??$match['campaign']??'';
    $live=str_starts_with($campaign,'ad-');
    if(!isset($match['ad_scope']))throw new DomainException('Review the new advertising settings.',409);
    $scope=vp3_ad_shopper_scope($db,$user,(int)$row['agent_id'],(int)$row['conversation_id'],$match['ad_scope'],!$live);
    if($live&&vp3_ad_muted($db,(int)$user['id'],substr($campaign,3,32),ad_tx_active($db)))
        throw new DomainException('This campaign was dismissed.',409);
    if(isset($match['interest'])){
        $product=vp3_try_on_reference($db,$user,(int)$row['agent_id'],(int)$row['conversation_id'],$match['interest'],false,ad_tx_active($db));
        if(!hash_equals($match['interest']['sha256'],$product['sha256']))throw new DomainException('The selected product changed.',409);
    }
    return $scope;
}

/** Only an existing owner-scoped live placement can supply phone actions or an advertised product. */
function vp3_ad_message_offer(PDO $db,int $owner,int $chat,int $message,bool $lock=false):array
{
    if(!table_exists('vp3_ad_offers')||!table_exists('vp3_ad_muted_campaigns'))return [];
    $row=ad_row($db,"SELECT p.id,p.campaign,p.revision,p.brand,p.parent_key,p.decision,o.brand_name,o.product_name,o.requires_checkout,o.saved_at,o.considered_at,m.context_json
        FROM vp3_ad_offers o JOIN vp3_ad_placements p ON p.id=o.placement AND p.shopper=o.shopper
        JOIN chat_messages m ON m.id=o.message_id JOIN chat_conversations c ON c.id=m.conversation_id AND c.user_id=o.shopper
        WHERE o.shopper=? AND m.conversation_id=? AND m.id=? AND m.role='assistant' AND m.user_id IS NULL".($lock?ad_lock($db):''),[$owner,$chat,$message]);
    if(!$row)return [];
    $meta=json_decode($row['context_json'],true);
    if(($meta['source']??null)!=='try_on_sample_ad'||($meta['test_ad_parent']??null)!==$row['parent_key']
        ||($meta['campaign']??null)!=='ad-'.$row['campaign'].'-'.$row['revision']
        ||ad_row($db,'SELECT campaign FROM vp3_ad_holds WHERE campaign=?'.($lock?ad_lock($db):''),[$row['campaign']]))return [];
    if($row['considered_at']!==null&&$row['saved_at']===null&&ad_offer_archived($db,$owner,$row['id']))$row['considered_at']=null;
    $row['creative']=(int)($meta['creative_asset']??0);
    // Older cards predate match_terms. Recover only the exact terms from our recorded ranking sentence.
    if(!isset($meta['match_terms'])&&preg_match('/\A(Product brand matched\. )?Matched ([a-z0-9 ,]{1,600})\. Relevance ranks first\./D',$row['decision'],$parts)){
        $meta['match_terms']=explode(', ',$parts[2]);
        $meta['brand_matched']=$parts[1]!=='';
    }
    $row['why']=vp3_ad_why($meta);
    $row['muted']=vp3_ad_muted($db,$owner,$row['campaign'],$lock);
    return $row;
}

function vp3_ad_offer_controls(array $offer):array
{
    return ['muted'=>$offer['muted'],'can_try'=>$offer['creative']>0,'why'=>$offer['why'],
        'saved'=>$offer['saved_at']!==null?'In Inbox':($offer['considered_at']!==null?'In Considering':'')];
}

/** Re-resolve the persisted offer in the current private Chat before any desktop action. */
function vp3_ad_chat_action(PDO $db,array $user,int $agent,int $chat,int $message,string $token,string $operation):array
{
    require_once __DIR__.'/private-owner-chat-v1.php';
    return ad_tx($db,static function()use($db,$user,$agent,$chat,$message,$token,$operation){
        $owner=(int)$user['id'];
        vp3_private_owner_chat_scope_v1($db,$user,$agent,$chat,true);
        return vp3_ad_offer_action($db,$owner,$chat,$message,$operation,$token);
    });
}

/** The caller has authenticated and locked the owner and source. Resolve every destination from the saved message. */
function vp3_ad_offer_action(PDO $db,int $owner,int $chat,int $message,string $operation,?string $expectedToken=null):array
{
    $offer=vp3_ad_message_offer($db,$owner,$chat,$message,true);
    if(!$offer||($expectedToken!==null&&!hash_equals($offer['id'],$expectedToken)))throw new RuntimeException('Offer unavailable.',404);
    if($operation==='view')return ['offer'=>vp3_ad_offer_controls($offer)];
    if($offer['muted']&&!in_array($operation,['mute','undo'],true))throw new RuntimeException('Offer unavailable.',404);
    $result=[];
    switch($operation){
        case 'shop':
            $to=ad_visit($db,$owner,$offer['id'],true);
            if(!preg_match('~^https?://~i',$to))throw new RuntimeException('Destination unavailable.',409);
            $_SESSION['vp3_ad_checkout_click']=$offer['id'];
            $result=['destination'=>$to];
            break;
        case 'try':
            if(!$offer['creative'])throw new RuntimeException('Product unavailable.',404);
            $result=['message'=>$message];
            break;
        case 'save':
            ad_save_offer($db,$owner,$offer['id']);
            $offer=vp3_ad_message_offer($db,$owner,$chat,$message,true);
            break;
        case 'mute':
            if(!$offer['muted'])ad_query($db,'INSERT INTO vp3_ad_muted_campaigns(shopper,campaign,created_at) VALUES(?,?,?)',[$owner,$offer['campaign'],time()]);
            $offer['muted']=true;
            break;
        case 'undo':
            ad_query($db,'DELETE FROM vp3_ad_muted_campaigns WHERE shopper=? AND campaign=?',[$owner,$offer['campaign']]);
            $offer['muted']=false;
            break;
        default:throw new InvalidArgumentException('Choose an offer action.');
    }
    return $result+['offer'=>vp3_ad_offer_controls($offer)];
}
