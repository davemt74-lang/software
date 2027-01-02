<?php
declare(strict_types=1);

require_once __DIR__.'/fourbag-main-feed-v1.php';

/** Re-check the current private surface after network I/O too. Never accept an owner or link from the browser. */
function vp3_fourbag_player_scope_v1(PDO $db,array $actor,int $agent,int $chat):array
{
    if(!vp3_fb33_private($actor)||$chat<0)throw new Vp3PrivateOwnerChatExceptionV1('private_chat_required');
    if($chat>0){
        $scope=vp3_private_owner_chat_scope_v1($db,$actor,$agent,$chat,false,true);
        $selected=$scope['agent'];
        $owner=$scope['user'];
    }else{
        // Blank private Chat before its first message. Do not create a conversation for a refresh.
        $q=$db->prepare('SELECT * FROM users WHERE id=?');
        $q->execute([(int)$actor['id']]);
        $owner=$q->fetch(PDO::FETCH_ASSOC);
        if(!$owner||!vp3_fb33_private($owner))throw new Vp3PrivateOwnerChatExceptionV1('owner_unavailable');
        $selected=vp3_private_owner_agent_v1($db,$owner,$agent);
    }
    if(in_array($selected['agent_role']??'',['profile','platform_admin'],true))
        throw new Vp3PrivateOwnerChatExceptionV1('private_chat_required');
    return $owner;
}

/** Project only the documented R33 public result lines. Unknown gateway text never becomes Chat content. */
function vp3_fourbag_player_stats_v1(array $lines):?array
{
    $summary=$lines[0]??null;
    if(!is_string($summary)||!preg_match('/^(\d+) games · (\d+) wins · (\d+) ties · (\d+) points$/D',$summary,$m))return null;
    $out=['games'=>(int)$m[1],'wins'=>(int)$m[2],'ties'=>(int)$m[3],'points'=>(int)$m[4],
        'hits_pct'=>null,'throws'=>null,'ranks'=>[],'recent'=>[]];
    foreach(array_slice($lines,1,9) as $line){
        if(!is_string($line))continue;
        if(preg_match('/^(\d+(?:\.\d+)?)% hits across (\d+) throws$/D',$line,$m)&&(float)$m[1]<=100){
            $out['hits_pct']=(float)$m[1];
            $out['throws']=(int)$m[2];
        }elseif(preg_match('/^(Ten Frame|35 High|Astro) rank #([1-9]\d*)$/D',$line,$m)&&count($out['ranks'])<3){
            $out['ranks'][]=['mode'=>$m[1],'rank'=>(int)$m[2]];
        }elseif(preg_match('/^(Ten Frame|35 High|Astro) · (\d+) points · (win|loss|tie|solo) · (\d+)\/(\d+) hits$/D',$line,$m)
            &&count($out['recent'])<5){
            $out['recent'][]=['mode'=>$m[1],'points'=>(int)$m[2],'outcome'=>$m[3],'hits'=>(int)$m[4],'bags'=>(int)$m[5]];
        }
    }
    return $out;
}

function vp3_fourbag_player_receipts_v1(array $lines):array
{
    $events=[];
    foreach(array_slice($lines,0,10) as $line){
        if(!is_string($line)||!preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d UTC) · (message|invite|schedule|rsvp|presence|register) · (pending|completed|declined|cancelled|expired)$/D',$line,$m))continue;
        $at=DateTimeImmutable::createFromFormat('!Y-m-d H:i T',$m[1]);
        if($at&&$at->format('Y-m-d H:i T')===$m[1])$events[]=['at'=>$at->getTimestamp(),'action'=>$m[2],'status'=>$m[3]];
    }
    return $events;
}

/** Appearance only. Exclude saved motion, measurements, named libraries and any new account fields. */
function vp3_fourbag_player_character_v1(mixed $character):?array
{
    if(!is_array($character)||!in_array($character['sex']??null,['male','female'],true)
        ||!in_array($character['hand']??null,['left','right'],true))return null;
    $kit=$character['kit']??null;
    if(!is_array($kit)||!in_array($kit['build']??null,['regular','lean','broad'],true)
        ||!in_array($kit['wear']??null,['mesh','jersey','track'],true)
        ||!in_array($kit['color']??null,['auto','aqua','sky','lime','gold','coral','orchid'],true))return null;
    $style=array_intersect_key($kit,array_flip(['build','wear','color']));
    if(is_array($kit['look']??null)){
        $keys='skin face eyes brows hair hairColor beard ink top shirt trim pattern number bottom pants shoe shoes hat hatColor glasses watch band chain bag '
            .'nose lips expression freckles scar makeup piercing tattoo fit layer sleeve socks crest layerColor sockColor gearColor reward';
        foreach(explode(' ',$keys) as $k){
            $v=$kit['look'][$k]??null;
            if(is_string($v)&&preg_match('/^(?:#[a-f0-9]{6}|[a-z]{1,14}|[0-9]{0,2})$/iD',$v))$style['look'][$k]=$v;
        }
    }
    return ['sex'=>$character['sex'],'hand'=>$character['hand'],'kit'=>$style];
}

/** Read-only gateway requests. R35.2 with the card extension returns one consistent snapshot.
 * Older gateways still expose the same totals and receipts under an exact permission revision. */
function vp3_fourbag_player_snapshot_v1(array $row,bool $enabled,callable $remote):array
{
    $auth=['token'=>vp3_fb33_token($row)];
    $status=$remote(['action'=>'status']+$auth+($enabled?['player_card_v1'=>true]:[]));
    if(($status['id']??null)!==$row['link_ref']||($status['active']??null)!==true
        ||!is_int($status['until']??null)||$status['until']<=time())return ['state'=>'expired'];
    if(($status['paused']??null)!==false)return ['state'=>'paused'];
    $result=['state'=>'linked','linked'=>true];
    if(!$enabled)return $result;
    $name=$status['as']??null;
    if(!is_string($name)||trim($name)===''||!is_array($status['rights']??null))return ['state'=>'unavailable'];
    $allowed=($status['rights']['results']??null)==='read';
    $data=$status['player_card_v1']??null;
    if(!is_array($data)){
        $revision=$status['revision']??null;
        if(!is_string($revision)||!preg_match('/^[a-f0-9]{24}$/D',$revision))return ['state'=>'unavailable'];
        $data=[];
        foreach($allowed?['receipts','results']:['receipts'] as $action){
            try{
                $read=$remote($auth+['action'=>$action,'revision'=>$revision]);
                if(($read['as']??null)!==$name)return ['state'=>'unavailable'];
                $data[$action]=$read['lines']??null;
            }catch(VP3FourbagException33 $e){
                if($e->getCode()<500)throw $e;
            }
        }
    }
    if($status['until']<=time())return ['state'=>'expired'];
    $stats=$allowed&&is_array($data['results']??null)?vp3_fourbag_player_stats_v1($data['results']):null;
    $receipts=is_array($data['receipts']??null)?$data['receipts']:null;
    return $result+[
        'player'=>['name'=>mb_substr(trim($name),0,64),'character'=>$allowed?vp3_fourbag_player_character_v1($data['character']??null):null],
        'results_allowed'=>$allowed,'stats'=>$stats,'activity'=>vp3_fourbag_player_receipts_v1($receipts??[]),
        'partial'=>($allowed&&!$stats)||$receipts===null
    ];
}

function vp3_fourbag_player_sync_v1(PDO $db,array $actor,int $agent,int $chat,?callable $remote=null):array
{
    if($db->inTransaction())throw new LogicException('Cannot contact Fourbag during a transaction.');
    $user=vp3_fourbag_player_scope_v1($db,$actor,$agent,$chat);
    $owner=(int)$user['id'];
    $row=vp3_fb33_row($db,$owner);
    $enabled=vp3_fb33_allowed($db,$user);
    $result=['state'=>($row['link_state']??'')==='paused'?'paused':'off'];
    if(($row['link_state']??'')==='linked'){
        try{
            $result=vp3_fourbag_player_snapshot_v1($row,$enabled,$remote??'vp3_fb33_api');
        }catch(VP3FourbagException33 $e){
            $result=['state'=>match($e->getCode()){401=>'expired',403=>'paused',default=>'unavailable'}];
        }
        $user=vp3_fourbag_player_scope_v1($db,$actor,$agent,$chat);
        $fresh=vp3_fb33_row($db,$owner);
        if($fresh!==$row)$result=['state'=>($fresh['link_state']??'')==='paused'?'paused':'off'];
        if(!empty($result['linked'])){
            $enabled=$enabled&&vp3_fb33_allowed($db,$user);
            if(!$enabled)$result=['state'=>'linked','linked'=>true];
            $result['feed']=vp3_fourbag_feed_sync_v1($db,$user,$row);
        }
    }
    return $result+['ok'=>true,'owner_id'=>$owner,'agent_id'=>$agent,'conversation_id'=>$chat,'enabled'=>$enabled,
        'linked'=>false,'player'=>null,'stats'=>null,'results_allowed'=>false,'activity'=>[],'updated_at'=>time(),
        'feed'=>null,'partial'=>false];
}
