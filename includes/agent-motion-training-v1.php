<?php
declare(strict_types=1);

/** Private sample inbox only. No model training, public contribution or reward writes. */
function vp3_motion_training_ready_v1(?PDO $pdo=null): bool
{
    $pdo??=function_exists('db')?db():null;if(!$pdo)return false;
    try{return $pdo->query('SELECT owner_user_id,agent_scope_id,sample_id,conversation_id,label,sample_json,sample_sha256,created_at FROM agent_motion_samples_v1 WHERE 1=0')!==false;}
    catch(PDOException $e){return false;}
}

function vp3_motion_training_schema_v1(PDO $pdo): void
{
    $tail=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_motion_samples_v1(owner_user_id INT UNSIGNED NOT NULL,agent_scope_id BIGINT NOT NULL,sample_id VARCHAR(36) NOT NULL,conversation_id BIGINT NOT NULL,label VARCHAR(320) NOT NULL,sample_json TEXT NOT NULL,sample_sha256 VARCHAR(64) NOT NULL,created_at BIGINT NOT NULL,PRIMARY KEY(owner_user_id,agent_scope_id,sample_id),FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE)$tail");
}

function vp3_motion_sample_v1(array $raw): array
{
    $keys=['contract','sample_id','label','source','topology','coordinates','image_aspect','extractor','consent','frames'];
    if(array_diff(array_keys($raw),$keys)||count($raw)!==count($keys))throw new InvalidArgumentException('Unsupported motion sample fields.');
    if(($raw['contract']??null)!=='vp3.motion.sample.v1'||($raw['source']??null)!=='camera'||($raw['topology']??null)!=='hand21'
        ||($raw['coordinates']??null)!=='mirrored_image_xy'||($raw['extractor']??null)!=='human-3.3.6'||($raw['consent']??null)!==true)
        throw new InvalidArgumentException('A reviewed, consented camera hand example is required.');
    if(!is_string($raw['sample_id']??null)||!preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/Di',$raw['sample_id']))throw new InvalidArgumentException('Invalid sample reference.');
    if(!is_string($raw['label']??null)||!preg_match('/\A[^\p{C}]{1,80}\z/uD',$raw['label'])||trim($raw['label'])==='')throw new InvalidArgumentException('Enter a motion name of up to 80 characters.');
    $aspect=$raw['image_aspect']??null;
    if((!is_float($aspect)&&!is_int($aspect))||!is_finite((float)$aspect)||$aspect<.25||$aspect>4)throw new InvalidArgumentException('Invalid camera image shape.');
    $frames=$raw['frames']??null;
    if(!is_array($frames)||!array_is_list($frames)||count($frames)<10||count($frames)>81)throw new InvalidArgumentException('Record two to twelve seconds of clear motion.');
    $last=-1;$safe=[];
    foreach($frames as $frame){
        if(!is_array($frame)||count($frame)!==2||!isset($frame['t_ms'],$frame['points'])||!is_int($frame['t_ms'])
            ||$frame['t_ms']<0||$frame['t_ms']>12000||$frame['t_ms']<=$last||($last<0&&$frame['t_ms']!==0)
            ||($last>=0&&($frame['t_ms']-$last<150||$frame['t_ms']-$last>600)))throw new InvalidArgumentException('Invalid or interrupted motion timing.');
        $last=$frame['t_ms'];$points=$frame['points'];
        if(!is_array($points)||!array_is_list($points)||count($points)!==21)throw new InvalidArgumentException('A hand example needs 21 points per frame.');
        $clean=[];
        foreach($points as $point){
            if(!is_array($point)||!array_is_list($point)||count($point)!==2)throw new InvalidArgumentException('Only image x/y coordinates are accepted.');
            foreach($point as $n)if((!is_float($n)&&!is_int($n))||!is_finite((float)$n)||$n<0||$n>1)throw new InvalidArgumentException('Invalid motion coordinates.');
            $clean[]=[round((float)$point[0],5),round((float)$point[1],5)];
        }
        $safe[]=['t_ms'=>$last,'points'=>$clean];
    }
    if($last<2000)throw new InvalidArgumentException('Record at least two seconds of clear motion.');
    return ['contract'=>'vp3.motion.sample.v1','sample_id'=>strtolower($raw['sample_id']),'label'=>trim($raw['label']),
        'source'=>'camera','topology'=>'hand21','coordinates'=>'mirrored_image_xy','image_aspect'=>round((float)$aspect,5),'extractor'=>'human-3.3.6','consent'=>true,'frames'=>$safe];
}

function vp3_motion_training_request_v1(PDO $pdo,array $user,array $input): array
{
    if(array_diff(array_keys($input),['action','conversation_id','agent_id','sample','sample_id']))throw new InvalidArgumentException('Unsupported training request fields.');
    $cid=$input['conversation_id']??null;$aid=$input['agent_id']??null;
    if(!is_int($cid)||$cid<1||!is_int($aid)||$aid<0)throw new InvalidArgumentException('A saved Chat is required.');
    $context=vp3_eyes_conversation_context($pdo,$user,$cid);
    if($context['agent_namespace']!==($aid?'agent:'.$aid:'system'))throw new RuntimeException('The Chat Agent changed.',403);
    if(!vp3_motion_training_ready_v1($pdo))throw new RuntimeException('Run upgrade.php to enable the personal motion inbox.',409);
    $owner=(int)$user['id'];$action=$input['action']??'';
    if($action==='list'){
        $q=$pdo->prepare('SELECT sample_id,label,created_at FROM agent_motion_samples_v1 WHERE owner_user_id=? AND agent_scope_id=? ORDER BY created_at DESC,sample_id LIMIT 20');$q->execute([$owner,$aid]);
        return ['samples'=>$q->fetchAll(PDO::FETCH_ASSOC),'training_status'=>'examples_only','shared_training_available'=>false,'rewards_available'=>false];
    }
    if($action==='save'){
        if(!is_array($input['sample']??null))throw new InvalidArgumentException('Review a sample first.');
        $sample=vp3_motion_sample_v1($input['sample']);$json=json_encode($sample,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if(strlen($json)>65536)throw new InvalidArgumentException('Motion example is too large.');
        $hash=hash('sha256',$json);$owns=!$pdo->inTransaction();if($owns)$pdo->beginTransaction();
        try{
            // Serializes quota and retry checks for this signed-in owner on MySQL.
            if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){$q=$pdo->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');$q->execute([$owner]);}
            $q=$pdo->prepare('SELECT sample_sha256 FROM agent_motion_samples_v1 WHERE owner_user_id=? AND agent_scope_id=? AND sample_id=?');$q->execute([$owner,$aid,$sample['sample_id']]);$old=$q->fetchColumn();
            if($old!==false&&$old!==$hash)throw new RuntimeException('This sample reference already contains another recording.',409);
            if($old===false){
                $q=$pdo->prepare('SELECT COUNT(*) FROM agent_motion_samples_v1 WHERE owner_user_id=? AND agent_scope_id=?');$q->execute([$owner,$aid]);
                if((int)$q->fetchColumn()>=20)throw new RuntimeException('Your motion inbox has 20 examples. Delete an example before saving another.',409);
                $q=$pdo->prepare('INSERT INTO agent_motion_samples_v1(owner_user_id,agent_scope_id,sample_id,conversation_id,label,sample_json,sample_sha256,created_at) VALUES(?,?,?,?,?,?,?,?)');
                $q->execute([$owner,$aid,$sample['sample_id'],$cid,$sample['label'],$json,$hash,time()]);
            }
            if($owns)$pdo->commit();
        }catch(Throwable $e){if($owns&&$pdo->inTransaction())$pdo->rollBack();throw $e;}
        return ['sample_id'=>$sample['sample_id'],'saved'=>true,'duplicate'=>$old!==false,'training_status'=>'examples_only','shared'=>false,'tokens_awarded'=>0];
    }
    $id=$input['sample_id']??null;
    if(!is_string($id)||!preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/Di',$id))throw new InvalidArgumentException('Choose a saved motion example.');
    if($action==='get'){
        $q=$pdo->prepare('SELECT sample_json FROM agent_motion_samples_v1 WHERE owner_user_id=? AND agent_scope_id=? AND sample_id=?');$q->execute([$owner,$aid,strtolower($id)]);$json=$q->fetchColumn();
        if($json===false)throw new RuntimeException('Motion example is unavailable.',404);
        return ['sample'=>vp3_motion_sample_v1(json_decode($json,true,16,JSON_THROW_ON_ERROR))];
    }
    if($action==='delete'){
        $q=$pdo->prepare('DELETE FROM agent_motion_samples_v1 WHERE owner_user_id=? AND agent_scope_id=? AND sample_id=?');$q->execute([$owner,$aid,strtolower($id)]);return ['deleted'=>true];
    }
    throw new InvalidArgumentException('Unsupported motion inbox action.');
}
