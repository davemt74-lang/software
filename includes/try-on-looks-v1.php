<?php
declare(strict_types=1);
require_once __DIR__.'/private-owner-chat-v1.php';

function vp3_looks_install(PDO $db):void
{
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $index=$mysql?', INDEX looks_by_offer(placement,owner_user_id,removed,finished_at)':'';
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_try_on_looks (
        owner_user_id BIGINT NOT NULL, asset_id BIGINT NOT NULL, generation_id CHAR(36) NOT NULL,
        agent_id BIGINT NOT NULL, conversation_id BIGINT NOT NULL, placement CHAR(32) NULL,
        message_id BIGINT NULL, product_asset BIGINT NULL, finished_at BIGINT NOT NULL,
        name VARCHAR(80) NOT NULL DEFAULT '', notes TEXT NOT NULL, favorite INT NOT NULL DEFAULT 0,
        removed INT NOT NULL DEFAULT 0, version CHAR(32) NOT NULL,
        PRIMARY KEY(owner_user_id,asset_id), UNIQUE(generation_id) $index)");
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_try_on_pairs (
        owner_user_id BIGINT NOT NULL, agent_id BIGINT NOT NULL, conversation_id BIGINT NOT NULL,
        left_asset BIGINT NOT NULL, right_asset BIGINT NOT NULL, version CHAR(32) NOT NULL,
        PRIMARY KEY(owner_user_id,agent_id,conversation_id))");
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_shopping_preferences (
        owner_user_id BIGINT PRIMARY KEY, preferences TEXT NOT NULL, version CHAR(32) NOT NULL)");
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_ad_considering_archives (
        placement CHAR(32) PRIMARY KEY, shopper BIGINT NOT NULL)");
}

/** Bind only a product opened from its own persisted offer. Never infer attribution from similar photos. */
function vp3_look_source(PDO $db,array $user,int $agent,int $chat,array $product,mixed $message,array $in=[]):array
{
    if(!is_int($message)||$message<1)throw new InvalidArgumentException('Reopen the original offer.');
    vp3_private_owner_chat_scope_v1($db,$user,$agent,$chat,true);
    $offer=vp3_ad_message_offer($db,(int)$user['id'],$chat,$message,true);
    $extra=[];$expected=$offer['creative']??0;
    if(isset($in['option'])){
        $option=vp3_option_resolve($db,$offer,$in['option'],$in['option_version']??0,true);
        $expected=vp3_option_asset($db,(int)$user['id'],$offer,$option);
        $extra=['variant'=>$option['id'],'base_asset'=>$offer['creative'],'label'=>vp3_option_label($option)];
    }
    if(!$offer||$offer['muted']||$product['kind']!=='media'||$expected!==$product['id'])
        throw new DomainException('Reopen the original product or start a private fitting.',409);
    return $extra+['placement'=>$offer['id'],'message'=>$message];
}

/** Called inside the image worker's delivery transaction. Ad renders, samples and failed jobs never enter here. */
function vp3_look_record(PDO $db,array $row,int $asset):void
{
    if(!table_exists('vp3_try_on_looks'))return;
    $config=json_decode($row['config_json'],true,16,JSON_THROW_ON_ERROR);
    $source=$config['look_source']??null;
    $owner=(int)$row['owner_user_id'];
    $product=$source['base_asset']??$config['references'][1]['id']??0;
    if($source){
        $offer=vp3_ad_message_offer($db,$owner,(int)$row['conversation_id'],$source['message'],true);
        // Losing the campaign while rendering must never discard a paid private preview.
        if(!$offer||$offer['muted']||$offer['id']!==$source['placement']||$offer['creative']!==$product)$source=null;
    }
    ad_query($db,'INSERT INTO vp3_try_on_looks
        (owner_user_id,asset_id,generation_id,agent_id,conversation_id,placement,message_id,product_asset,finished_at,name,notes,version)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',[$owner,$asset,$row['generation_id'],$row['agent_id'],$row['conversation_id'],
        $source['placement']??null,$source['message']??null,$source?$product:null,time(),$config['look_name']??'','',ad_id()]);
    if(isset($source['variant'])){
        ad_query($db,'INSERT INTO vp3_try_on_options(shopper,asset_id,variant_id,product_asset)
            VALUES(?,?,?,?)',[$owner,$asset,$source['variant'],$config['references'][1]['id']]);
        // A shopper may have set the alert before making their first fitting.
        ad_query($db,'UPDATE vp3_shopping_watches SET asset_id=? WHERE shopper=? AND agent_id=? AND conversation_id=?
            AND message_id=? AND variant_id=? AND asset_id=0 AND active=1',
            [$asset,$owner,$row['agent_id'],$row['conversation_id'],$source['message'],$source['variant']]);
    }
}

function vp3_look_photo(array $user,int $asset):?string
{
    if($asset<1)return null;
    $row=media_studio_asset($asset,$user);
    if(!$row||$row['media_type']!=='photo'||(int)$row['user_id']!==(int)$user['id'])return null;
    $view=media_studio_asset_payload($row);
    return $view['available']?$view['url']:null;
}

/** The caller has checked private Chat scope. Include pre-upgrade previews without assigning them a product. */
function vp3_look_rows(PDO $db,array $user,int $agent,int $chat,array $ids=[],int $before=0):array
{
    if(!table_exists('agent_image_generations_v1')||!table_exists('agent_workflow_runs'))return [];
    $ready=table_exists('vp3_try_on_looks');
    $args=[(int)$user['id'],$agent,$chat];
    $fields=$ready?',l.generation_id recorded,l.name,l.notes,l.favorite,l.version,l.message_id,l.placement,l.product_asset':'';
    $join=$ready?'LEFT JOIN vp3_try_on_looks l ON l.owner_user_id=g.owner_user_id AND l.asset_id=g.asset_id':'';
    $where=$ready?' AND (l.removed IS NULL OR l.removed=0)':'';
    if($before){$where.=' AND g.run_id<?';$args[]=$before;}
    if($ids){
        $where.=' AND g.asset_id IN ('.implode(',',array_fill(0,count($ids),'?')).')';
        array_push($args,...$ids);
    }
    $sql="SELECT g.run_id,g.generation_id,g.asset_id,g.created_at,r.source_key $fields
        FROM agent_image_generations_v1 g
        JOIN agent_workflow_runs r ON r.id=g.run_id AND r.owner_user_id=g.owner_user_id $join
        WHERE g.owner_user_id=? AND g.agent_id=? AND g.conversation_id=? AND g.asset_id>0
        AND r.status='completed' AND r.origin='chat' AND r.source_kind='image_generation'
        AND JSON_EXTRACT(g.config_json,'$.mode')='try_on'
        AND JSON_EXTRACT(g.config_json,'$.ad_delivery') IS NULL AND JSON_EXTRACT(g.config_json,'$.sample_ppr') IS NULL
        $where ORDER BY g.run_id DESC LIMIT 36";
    return ad_query($db,$sql,$args)->fetchAll(PDO::FETCH_ASSOC);
}

function vp3_look_view(array $user,array $row):?array
{
    // Do not join text identifiers on installations with different historical collations.
    if($row['generation_id']!==$row['source_key']||($row['recorded']??$row['generation_id'])!==$row['generation_id'])return null;
    $id=(int)$row['asset_id'];
    $url=vp3_look_photo($user,$id);
    return $url?['id'=>$id,'url'=>$url,'created_at'=>$row['created_at']]:null;
}

function vp3_look_offer(PDO $db,array $user,int $chat,array $row,bool $lock=false):?array
{
    if(empty($row['placement']))return null;
    $offer=vp3_ad_message_offer($db,(int)$user['id'],$chat,(int)$row['message_id'],$lock);
    if(!$offer||$offer['muted']||$offer['id']!==$row['placement']||$offer['creative']!==(int)$row['product_asset'])return null;
    $variant=vp3_look_option($db,(int)$user['id'],$row,$offer);
    $canChoose=isset($variant['option'])||(!$variant&&vp3_offer_options($db,$offer));
    return $variant+['message'=>$canChoose?(int)$row['message_id']:null,'brand'=>$offer['brand_name'],'product'=>$offer['product_name'],'thumbnail'=>vp3_look_photo($user,$offer['creative']),
        'saved'=>vp3_ad_offer_controls($offer)['saved']];
}

function vp3_look_pair(PDO $db,array $scope):array
{
    $row=ad_row($db,'SELECT left_asset,right_asset,version FROM vp3_try_on_pairs WHERE owner_user_id=? AND agent_id=? AND conversation_id=?',$scope);
    return ['ids'=>$row?[(int)$row['left_asset'],(int)$row['right_asset']]:[],'version'=>$row['version']??''];
}

function vp3_look_library(PDO $db,array $user,int $agent,int $chat,int $before):array
{
    $pair=vp3_look_pair($db,[$user['id'],$agent,$chat]);
    $rows=vp3_look_rows($db,$user,$agent,$chat,[],$before);
    $next=count($rows)===36?(int)end($rows)['run_id']:0;
    // A pinned comparison must survive even if it has aged off the first page.
    $missing=array_diff($pair['ids'],array_column($rows,'asset_id'));
    if(!$before&&$missing)$rows=array_merge($rows,vp3_look_rows($db,$user,$agent,$chat,$missing));
    $items=[];
    foreach($rows as $row){
        $item=vp3_look_view($user,$row);
        if(!$item)continue;
        $items[$item['id']]=$item+['name'=>$row['name']??'','notes'=>$row['notes']??'','favorite'=>(bool)($row['favorite']??false),
            'version'=>$row['version']??'','linked'=>!empty($row['placement']),'offer'=>vp3_look_offer($db,$user,$chat,$row)];
    }
    if(!$before&&array_diff($pair['ids'],array_keys($items)))$pair['ids']=[];
    return ['previews'=>array_values($items),'pair'=>$pair,'next'=>$next];
}

function vp3_look_version(array $input,string $expected):void
{
    if(!is_string($input['version']??null)||!hash_equals($expected,$input['version']))
        throw new DomainException('This changed on another device. Reopen to refresh.',409);
}

function vp3_look_action(PDO $db,array $user,int $agent,int $chat,array $in):array
{
    $action=$in['action'];
    $owner=(int)$user['id'];$scope=[$owner,$agent,$chat];
    $read=in_array($action,['try_on_history','try_on_preferences'],true);
    $work=static function()use($db,$user,$agent,$chat,$in,$action,$scope,$owner,$read){
        vp3_private_owner_chat_scope_v1($db,$user,$agent,$chat,!$read);
        if(!table_exists('vp3_try_on_looks')||!table_exists('vp3_try_on_pairs')||!table_exists('vp3_shopping_preferences'))
            throw new DomainException('Run Database Upgrade for My Looks.',409);
        if($action==='try_on_history'){
            $before=$in['before']??0;
            if(!is_int($before)||$before<0)throw new InvalidArgumentException('Reopen My Looks.');
            return vp3_look_library($db,$user,$agent,$chat,$before);
        }
        if(in_array($action,['try_on_preferences','try_on_preferences_save','try_on_restore'],true))
            return vp3_shopping_action($db,$owner,$in);
        $compare=$action==='try_on_pair';
        $ids=$compare?($in['ids']??null):[$in['id']??null];
        if(!is_array($ids)||!array_is_list($ids)||($compare&&count($ids)!==2)
            ||array_filter($ids,static fn($id)=>!is_int($id)||$id<1)||count(array_unique($ids))!==count($ids))
            throw new InvalidArgumentException('Choose distinct private previews.');
        $rows=vp3_look_rows($db,$user,$agent,$chat,$ids);
        if(count($rows)!==count($ids))throw new DomainException('Preview unavailable.',404);
        foreach($rows as $row)if(!vp3_look_view($user,$row))throw new DomainException('Preview unavailable.',404);
        if($compare){
            vp3_look_version($in,vp3_look_pair($db,$scope)['version']);
            ad_query($db,'DELETE FROM vp3_try_on_pairs WHERE owner_user_id=? AND agent_id=? AND conversation_id=?',$scope);
            ad_query($db,'INSERT INTO vp3_try_on_pairs(owner_user_id,agent_id,conversation_id,left_asset,right_asset,version)
                VALUES(?,?,?,?,?,?)',[...$scope,...$ids,ad_id()]);
            return ['pair'=>vp3_look_pair($db,$scope)];
        }
        $row=$rows[0];$id=$ids[0];
        if(in_array($action,['try_on_shop','try_on_save_offer'],true)){
            $view=vp3_look_offer($db,$user,$chat,$row,true);
            if(!$view||!empty($view['unavailable']))throw new DomainException('Offer unavailable.',404);
            if($action==='try_on_shop'&&isset($view['option'])){
                $message=(int)$row['message_id'];
                $offer=vp3_ad_message_offer($db,$owner,$chat,$message,true);
                $option=vp3_option_resolve($db,$offer,$view['option']['id'],$in['option_version']??0,true);
                return vp3_option_checkout($db,$owner,$chat,$message,$offer,$option);
            }
            return vp3_ad_offer_action($db,$owner,$chat,(int)$row['message_id'],$action==='try_on_shop'?'shop':'save',$row['placement']);
        }
        vp3_look_version($in,$row['version']??'');
        $remove=$action==='try_on_remove';
        if(!$remove&&($action!=='try_on_edit'||!is_string($in['name']??null)||mb_strlen($in['name'])>80
            ||!is_string($in['notes']??null)||mb_strlen($in['notes'])>500||!is_bool($in['favorite']??null)))
            throw new InvalidArgumentException('Review the name, notes and favorite setting.');
        if(!isset($row['recorded'])){
            ad_query($db,"INSERT INTO vp3_try_on_looks(owner_user_id,asset_id,generation_id,agent_id,conversation_id,finished_at,notes,version)
                VALUES(?,?,?,?,?,0,'',?)",[$owner,$id,$row['generation_id'],$agent,$chat,ad_id()]);
        }
        $version=ad_id();
        ad_query($db,'UPDATE vp3_try_on_looks SET name=?,notes=?,favorite=?,removed=?,version=? WHERE owner_user_id=? AND asset_id=?',
            [$remove?'':trim($in['name']),$remove?'':trim($in['notes']),$remove?0:(int)$in['favorite'],(int)$remove,$version,$owner,$id]);
        if($remove&&table_exists('vp3_shopping_watches'))ad_query($db,
            'UPDATE vp3_shopping_watches SET active=0,alert_epoch=0,version=? WHERE shopper=? AND asset_id=?',[ad_id(),$owner,$id]);
        if($remove)ad_query($db,'DELETE FROM vp3_try_on_pairs WHERE owner_user_id=? AND agent_id=? AND conversation_id=?
            AND (left_asset=? OR right_asset=?)',[...$scope,$id,$id]);
        return ['version'=>$version];
    };
    return $read?$work():ad_tx($db,$work);
}

function vp3_shopping_preferences(PDO $db,int $owner):array
{
    $row=ad_row($db,'SELECT preferences,version FROM vp3_shopping_preferences WHERE owner_user_id=?',[$owner]);
    return ['version'=>$row['version']??'','preferences'=>$row?json_decode($row['preferences'],true,8,JSON_THROW_ON_ERROR):
        ['styles'=>[],'brands'=>[],'categories'=>[]]];
}

/** Ranking receives only a tie-break score. Never pass a shopper's interests to a provider or an advertiser. */
function vp3_shopping_score(array $preferences,array $ad,string $category):int
{
    if(!$preferences)return 0;
    return (int)in_array(vp3_ad_term($ad['brand']),$preferences['brands'],true)
        +(int)in_array($category,$preferences['categories'],true)
        +(int)(bool)array_intersect($preferences['styles'],$ad['keywords']);
}

function vp3_shopping_action(PDO $db,int $owner,array $in):array
{
    if($in['action']==='try_on_preferences_save'){
        vp3_look_version($in,vp3_shopping_preferences($db,$owner)['version']);
        $prefs=[];
        foreach(['brands','styles','categories'] as $group){
            $value=$in[$group]??null;
            if(!is_string($value)||mb_strlen($value)>240)throw new InvalidArgumentException('Use a short list of terms.');
            $terms=[];
            foreach(explode(',',$value) as $word){
                if(trim($word)==='')continue;
                $term=vp3_ad_term($word);
                if($term===''||mb_strlen($term)>80)throw new InvalidArgumentException('Use up to 80 characters per term.');
                $terms[]=$term;
            }
            $prefs[$group]=array_values(array_unique($terms));
            if(count($prefs[$group])>12)throw new InvalidArgumentException('Use up to 12 terms per list.');
        }
        ad_query($db,'DELETE FROM vp3_shopping_preferences WHERE owner_user_id=?',[$owner]);
        ad_query($db,'INSERT INTO vp3_shopping_preferences(owner_user_id,preferences,version) VALUES(?,?,?)',
            [$owner,json_encode($prefs,JSON_THROW_ON_ERROR),ad_id()]);
    }elseif($in['action']==='try_on_restore'){
        if(!is_string($in['campaign']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$in['campaign'])||!is_int($in['dismissed_at']??null))
            throw new InvalidArgumentException('Choose a dismissed campaign.');
        if(ad_query($db,'DELETE FROM vp3_ad_muted_campaigns WHERE shopper=? AND campaign=? AND created_at=?',
            [$owner,$in['campaign'],$in['dismissed_at']])->rowCount()!==1)throw new DomainException('Dismissal changed. Reopen preferences.',409);
    }
    $muted=ad_query($db,'SELECT campaign,created_at FROM vp3_ad_muted_campaigns WHERE shopper=? ORDER BY created_at DESC,campaign',[$owner]);
    $items=[];
    foreach($muted->fetchAll(PDO::FETCH_ASSOC) as $row){
        $offer=ad_row($db,'SELECT o.brand_name,o.product_name FROM vp3_ad_placements p JOIN vp3_ad_offers o ON o.placement=p.id AND o.shopper=p.shopper
            WHERE p.campaign=? AND p.shopper=? ORDER BY p.created_at DESC LIMIT 1',[$row['campaign'],$owner]);
        $items[]=['campaign'=>$row['campaign'],'dismissed_at'=>(int)$row['created_at'],
            'label'=>$offer?$offer['brand_name'].' · '.$offer['product_name']:'Unavailable campaign'];
    }
    return vp3_shopping_preferences($db,$owner)+['dismissed'=>$items];
}
