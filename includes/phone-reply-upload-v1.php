<?php
declare(strict_types=1);

function vp3_reply_caption_v1(array $input):string
{
    $value=$input['caption']??'';
    return $value===''?'':vp3_phone_information_text_v1($value);
}

// The canonical information exchange owns the final attachment and receipt.
// Parts are private to a holder. They cannot be viewed, announced or analyzed.
const VP3_PHONE_REPLY_PART_V1=196608;
function vp3_reply_install_v1(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_reply_parts_v1(
        owner_user_id INT UNSIGNED NOT NULL,device_id CHAR(32) NOT NULL,exchange_id CHAR(32) NOT NULL,
        part_no INTEGER NOT NULL,version BIGINT NOT NULL,credential_hash CHAR(64) NOT NULL,
        digest CHAR(64) NOT NULL,total_bytes INTEGER NOT NULL,part_digest CHAR(64) NOT NULL,
        payload MEDIUMBLOB NOT NULL,expires_epoch BIGINT NOT NULL,
        PRIMARY KEY(owner_user_id,device_id,exchange_id,part_no),
        FOREIGN KEY(owner_user_id,device_id,exchange_id) REFERENCES vp3_phone_information_v1(owner_user_id,device_id,exchange_id) ON DELETE CASCADE
    )".$options);
    // A review record exists only if the holder explicitly allowed analysis of this photo.
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_reply_reviews_v1(
        owner_user_id INT UNSIGNED NOT NULL,device_id CHAR(32) NOT NULL,exchange_id CHAR(32) NOT NULL,
        digest CHAR(64) NOT NULL, lease CHAR(32) NULL, started_epoch BIGINT NOT NULL DEFAULT 0,
        analysis TEXT NOT NULL, expires_epoch BIGINT NOT NULL,
        PRIMARY KEY(owner_user_id,device_id,exchange_id),
        FOREIGN KEY(owner_user_id,device_id,exchange_id) REFERENCES vp3_phone_information_files_v1(owner_user_id,device_id,exchange_id) ON DELETE CASCADE
    )".$options);
}

function vp3_reply_ready_v1(PDO $pdo):bool
{
    try{
        return (bool)$pdo->query('SELECT p.owner_user_id,p.device_id,p.exchange_id,p.part_no,p.version,p.credential_hash,
            p.digest,p.total_bytes,p.part_digest,p.payload,p.expires_epoch,
            r.owner_user_id,r.device_id,r.exchange_id,r.digest,r.lease,r.started_epoch,r.analysis,r.expires_epoch
            FROM vp3_phone_reply_parts_v1 p, vp3_phone_reply_reviews_v1 r WHERE 1=0');
    }catch(PDOException){return false;}
}

function vp3_reply_clear_v1(PDO $pdo,array $scope):void
{
    if(!vp3_reply_ready_v1($pdo))return;
    $where=count($scope)===3?' AND exchange_id=?':'';
    vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_reply_parts_v1 WHERE owner_user_id=? AND device_id=?'.$where,$scope);
}

function vp3_reply_prune_v1(PDO $pdo,int $now):void
{
    if(!vp3_reply_ready_v1($pdo))return;
    foreach(['vp3_phone_reply_parts_v1','vp3_phone_reply_reviews_v1'] as $table)
        vp3_phone_sql_v1($pdo,"DELETE FROM $table WHERE expires_epoch<=?",[$now]);
}

/** Called inside the normal account, device and request locks. The read-only
 * probe sends a digest only. Never publish until the complete bytes validate. */
function vp3_reply_transfer_v1(PDO $pdo,array $d,array $p,array $r,string $action,array $input,int $now):array
{
    $scope=vp3_phone_file_scope_v1($r);
    $isFile=vp3_phone_file_request_kind_v1($r['kind']);
    $checking=$action==='information_verify';
    $bytes=$input['total_bytes']??null;
    $digest=$input['digest']??null;
    $version=$input['version']??null;
    vp3_phone_information_need_v1(is_string($digest)&&preg_match('/^[a-f0-9]{64}$/D',$digest)===1
        &&is_int($bytes)&&$bytes>0&&$bytes<=($isFile?VP3_PHONE_FILE_MAX_V1:1000)
        &&is_int($version)&&$version>0);
    vp3_phone_information_need_v1($isFile||($checking&&in_array($r['kind'],['question','availability','task'],true)),403);
    vp3_phone_information_need_v1((int)$r['profile_revision']===(int)$p['revision']&&$r['created_epoch']>$now-VP3_PHONE_INFO_RETENTION_V1,409);
    $discard=$action==='information_discard';
    if($discard)vp3_phone_information_need_v1(($input['confirmed']??null)===true&&$r['state']==='accepted',409);
    elseif(!$checking)vp3_phone_information_need_v1(($input['share_confirmed']??null)===true,403);
    $proof=static fn(string $state,int $offset,array $extra=[])=>['transfer'=>[
        'exchange_id'=>$r['exchange_id'],'version'=>$version,'digest'=>$digest,'total_bytes'=>$bytes,
        'state'=>$state,'offset'=>$offset,'part_bytes'=>VP3_PHONE_REPLY_PART_V1]+$extra];
    if($r['state']==='completed'&&(int)$r['version']===$version+1){
        if($isFile){
            $meta=vp3_phone_file_metadata_v1($pdo,$scope);
            $captionHash=$checking?($input['caption_digest']??hash('sha256','')):hash('sha256',vp3_reply_caption_v1($input));
            $same=is_string($captionHash)&&hash_equals(hash('sha256',$r['response']),$captionHash)&&$meta&&(int)$meta['expires_epoch']>$now&&(int)$meta['byte_count']===$bytes&&hash_equals($meta['digest'],$digest);
        }else $same=strlen($r['response'])===$bytes&&hash_equals(hash('sha256',$r['response']),$digest);
        vp3_phone_information_need_v1((bool)$same,409);
        return $proof('complete',$bytes);
    }
    vp3_phone_information_need_v1($r['state']==='accepted'&&(int)$r['version']===$version&&(int)$r['expires_epoch']>$now,409);
    if(!$isFile)return $proof('ready',0);
    vp3_phone_information_need_v1(vp3_phone_file_available_v1($pdo),503);
    $from=' FROM vp3_phone_reply_parts_v1 WHERE owner_user_id=? AND device_id=? AND exchange_id=? ORDER BY part_no';
    $parts=vp3_phone_sql_v1($pdo,'SELECT part_no,version,credential_hash,digest,total_bytes,part_digest'.$from,$scope)->fetchAll(PDO::FETCH_ASSOC);
    $previous=$parts[0]['digest']??null;
    if($discard){
        vp3_phone_information_need_v1($previous===null||hash_equals($previous,$digest),409);
        vp3_reply_clear_v1($pdo,$scope);
        return $proof('discarded',0);
    }
    if($previous!==null&&!hash_equals($previous,$digest)){
        if($checking)return $proof('replace',0,['previous'=>$previous]);
        // Replacing unfinished bytes requires a new explicit selection and approval.
        vp3_phone_information_need_v1(($input['offset']??null)===0&&($input['replace_digest']??null)===$previous,409);
        vp3_reply_clear_v1($pdo,$scope);
        $parts=[];
    }
    foreach($parts as $n=>$part){
        vp3_phone_information_need_v1((int)$part['part_no']===$n&&(int)$part['version']===$version
            &&hash_equals($part['credential_hash'],$d['token_hash'])&&hash_equals($part['digest'],$digest)
            &&(int)$part['total_bytes']===$bytes,409);
    }
    $next=count($parts)*VP3_PHONE_REPLY_PART_V1;
    if($checking)return $proof('ready',$next);
    $offset=$input['offset']??null;
    $data=$input['chunk']??null;
    $partHash=$input['part_digest']??null;
    vp3_phone_information_need_v1(is_int($offset)&&$offset>=0&&$offset<$bytes&&$offset%VP3_PHONE_REPLY_PART_V1===0);
    vp3_phone_information_need_v1($offset<=$next,409);
    vp3_phone_information_need_v1(is_string($data)&&strlen($data)<=262144&&is_string($partHash));
    $raw=base64_decode($data,true);
    vp3_phone_information_need_v1(is_string($raw)&&strlen($raw)===min(VP3_PHONE_REPLY_PART_V1,$bytes-$offset)
        &&hash_equals(base64_encode($raw),$data)&&hash_equals(hash('sha256',$raw),$partHash));
    if($offset<$next){
        vp3_phone_information_need_v1(hash_equals($parts[intdiv($offset,VP3_PHONE_REPLY_PART_V1)]['part_digest'],$partHash),409);
        return $proof('ready',$next);
    }
    if($offset+strlen($raw)<$bytes){
        $insert=$pdo->prepare('INSERT INTO vp3_phone_reply_parts_v1
            (owner_user_id,device_id,exchange_id,part_no,version,credential_hash,digest,total_bytes,part_digest,payload,expires_epoch)
            VALUES(?,?,?,?,?,?,?,?,?,?,?)');
        $values=[...$scope,count($parts),$version,$d['token_hash'],$digest,$bytes,$partHash,$raw,(int)$r['expires_epoch']];
        foreach($values as $i=>$v)$insert->bindValue($i+1,$v,$i===9?PDO::PARAM_LOB:(is_int($v)?PDO::PARAM_INT:PDO::PARAM_STR));
        $insert->execute();
        return $proof('ready',$offset+strlen($raw));
    }
    if(isset($input['caption_digest']))vp3_phone_information_need_v1(
        hash('sha256',vp3_reply_caption_v1($input))===$input['caption_digest'],409);
    $content='';
    foreach(vp3_phone_sql_v1($pdo,'SELECT payload'.$from,$scope) as $part){
        $payload=$part['payload'];
        if(is_resource($payload))$payload=stream_get_contents($payload,VP3_PHONE_REPLY_PART_V1+1);
        vp3_phone_information_need_v1(is_string($payload)&&strlen($payload)===VP3_PHONE_REPLY_PART_V1,409);
        $content.=$payload;
    }
    $content.=$raw;
    vp3_phone_information_need_v1(strlen($content)===$bytes&&hash_equals(hash('sha256',$content),$digest),409);
    // The ordinary attachment path owns type checks, quotas, version, notification
    // and deletion of all staging. A rejected final piece rolls back as a unit.
    vp3_phone_information_action_v1($pdo,$d,'information_attach_file',['file_base64'=>base64_encode($content)]+$input,$now,true);
    if($r['kind']==='photo_request'&&($input['allow_analysis']??null)===true){
        vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_reply_reviews_v1
            (owner_user_id,device_id,exchange_id,digest,analysis,expires_epoch) VALUES(?,?,?,?,'',?)",
            [...$scope,$digest,$now+VP3_PHONE_FILE_TTL_V1]);
    }
    return $proof('complete',$bytes);
}
