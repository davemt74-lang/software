<?php
declare(strict_types=1);
require_once __DIR__.'/section12-data.php';

function vp3_remote_uuid(mixed $v):string
{
    if(!is_string($v)||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$v))throw new RuntimeException('Reopen the player.',422);
    return $v;
}
function vp3_remote_seconds(mixed $v):float
{
    if(!(is_int($v)||is_float($v))||!is_finite((float)$v)||$v<0||$v>604800)throw new RuntimeException('Invalid playback time.',422);
    return (float)$v;
}
function vp3_remote_state(PDO $db,int $owner,string $action,array $in,int $now,?array $grant=null):array
{
    $fetch=function()use($db,$owner){
        $s=$db->prepare('SELECT * FROM vp3_companion_players WHERE owner_id=?');$s->execute([$owner]);return $s->fetch(PDO::FETCH_ASSOC);
    };
    if($action==='remote_read'){
        $r=$fetch();
        if(!$r||(int)$r['seen']<$now-18)return ['player'=>null];
        $player=json_decode($r['snapshot'],true)+['media'=>$r['media_key'],'seq'=>(int)$r['seq'],'waiting'=>$r['pending']!==''&&(int)$r['sent']>$now-8];
        if(!empty($player['queue_revision'])&&($in['known_queue']??null)!==$player['queue_revision']){
            $q=$db->prepare('SELECT titles FROM vp3_companion_queue_views WHERE owner_id=? AND revision=?');
            $q->execute([$owner,$player['queue_revision']]);
            $titles=$q->fetchColumn();
            if($titles!==false)$player['upcoming']=json_decode($titles,true);
        }
        return ['player'=>$player];
    }
    return section12_owner_transaction($db,$owner,function()use($db,$owner,$action,$in,$now,$fetch,$grant){
        $r=$fetch();$active=$r&&(int)$r['seen']>=$now-18;
        if($action==='remote_close'){
            $db->prepare('DELETE FROM vp3_companion_players WHERE owner_id=? AND host_key=?')->execute([$owner,vp3_remote_uuid($in['host']??null)]);
            return [];
        }
        $media=vp3_remote_uuid($in['media']??null);
        if($action==='remote_command'){
            if(!$grant)throw new RuntimeException('Connect this phone first.',403);
            if(!$active||$media!==$r['media_key']||($in['seq']??null)!==(int)$r['seq']||($r['pending']!==''&&(int)$r['sent']>$now-8))throw new RuntimeException('The player changed. Try again.',409);
            $command=$in['command']??null;
            if(!in_array($command,['play','pause','next','seek','queue_next','queue_end'],true))throw new RuntimeException('Unknown playback control.',422);
            $snapshot=json_decode($r['snapshot'],true);
            $instruction=['command'=>$command,'grant'=>$grant];
            if(in_array($command,['queue_next','queue_end'],true)){
                if(empty($snapshot['editable']))throw new RuntimeException('Open the VP3 Music player to edit its queue.',409);
                $track=$in['track_id']??null;
                if(!is_int($track)||$track<1)throw new RuntimeException('Choose a catalog track.',422);
                $instruction['track_id']=$track;
            }
            $position=$command==='seek'?vp3_remote_seconds($in['position']??null):0;
            if(($command==='seek'&&(!$snapshot['duration']||$position>$snapshot['duration']))||($command==='next'&&!$snapshot['next']))throw new RuntimeException('This control is unavailable.',409);
            $q=$db->prepare('UPDATE vp3_companion_players SET seq=seq+1,pending=?,sent=? WHERE owner_id=?');
            $q->execute([json_encode($instruction+['position'=>$position]),$now,$owner]);return [];
        }
        if($action!=='remote_publish')throw new RuntimeException('Unknown player action.',422);
        $host=vp3_remote_uuid($in['host']??null);
        if($active&&$host!==$r['host_key'])return ['occupied'=>true];
        $title=$in['title']??null;$cover=$in['cover']??null;
        if(!is_string($title)||mb_strlen($title)>240||!is_bool($in['paused']??null)||!is_bool($in['next']??null))throw new RuntimeException('Invalid player state.',422);
        if($cover===null)$cover=$r&&$media===$r['media_key']?json_decode($r['snapshot'],true)['cover']:'';
        elseif(is_string($cover)&&str_starts_with($cover,'data:image/jpeg;base64,')&&strlen($cover)<48000){
            $bytes=base64_decode(substr($cover,23),true);$size=$bytes?@getimagesizefromstring($bytes):null;
            if(!$size||$size[2]!==IMAGETYPE_JPEG||max($size[0],$size[1])>160)$cover='';
        }elseif(!is_string($cover)||!preg_match('~^https://i\.ytimg\.com/vi/[A-Za-z0-9_-]{11}/hqdefault\.jpg$~D',$cover))$cover='';
        $revision=isset($in['queue_revision'])?vp3_remote_uuid($in['queue_revision']):null;
        $titles=$in['upcoming']??null;
        if($titles!==null&&(!is_array($titles)||!array_is_list($titles)||count($titles)>5000||!$revision))throw new RuntimeException('Invalid queue.',422);
        foreach($titles??[] as $label){
            if(!is_string($label)||mb_strlen($label)>240)throw new RuntimeException('Invalid queue title.',422);
        }
        $snapshot=json_encode(['queue_revision'=>$revision,'editable'=>($in['editable']??false)===true,'queue_notice'=>mb_substr((string)($in['queue_notice']??''),0,160),'title'=>$title,'cover'=>$cover,'paused'=>$in['paused'],'next'=>$in['next'],'duration'=>vp3_remote_seconds($in['duration']??0),'position'=>vp3_remote_seconds($in['position']??0)],JSON_THROW_ON_ERROR);
        $pending=$active&&$media===$r['media_key']&&$host===$r['host_key']&&(int)$r['sent']>$now-8&&($in['ack']??null)!==(int)$r['seq']?$r['pending']:'';
        $instruction=null;
        if($pending!==''){
            $instruction=json_decode($pending,true,512,JSON_THROW_ON_ERROR);
            $authority=$instruction['grant'];unset($instruction['grant']);
            $q=$db->prepare("SELECT 1 FROM vp3_phone_agent_enrollments_v1 e JOIN vp3_phone_devices_v1 d ON d.id=e.device_id AND d.owner_user_id=e.owner_user_id JOIN users u ON u.id=e.owner_user_id WHERE e.owner_user_id=? AND e.device_id=? AND e.grant_id=? AND e.revision=? AND e.enabled=1 AND e.credential_hash=d.token_hash AND d.device_status='approved' AND d.expires_at>? AND u.is_active=1");
            $q->execute([$owner,$authority['device'],$authority['grant'],$authority['revision'],$now]);
            if(!$q->fetchColumn()){$instruction=null;$pending='';}
        }
        if($r)$db->prepare('UPDATE vp3_companion_players SET host_key=?,media_key=?,seen=?,snapshot=?,pending=? WHERE owner_id=?')->execute([$host,$media,$now,$snapshot,$pending,$owner]);
        else $db->prepare("INSERT INTO vp3_companion_players(owner_id,host_key,media_key,seen,snapshot,seq,pending,sent) VALUES(?,?,?,?,?,0,'',0)")->execute([$owner,$host,$media,$now,$snapshot]);
        if($titles!==null){
            $db->prepare('DELETE FROM vp3_companion_queue_views WHERE owner_id=?')->execute([$owner]);
            $db->prepare('INSERT INTO vp3_companion_queue_views(owner_id,revision,titles) VALUES(?,?,?)')->execute([$owner,$revision,json_encode($titles,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
        }
        return ['seq'=>(int)($r['seq']??0),'instruction'=>$instruction];
    });
}
