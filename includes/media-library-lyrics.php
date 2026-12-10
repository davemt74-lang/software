<?php
declare(strict_types=1);

function vp3_lyrics_install(PDO $pdo): void
{
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_media_lyrics (
        owner_id INT UNSIGNED NOT NULL, asset_id BIGINT UNSIGNED NOT NULL, import_hash CHAR(64) NULL,
        lyrics TEXT NOT NULL, specialist_enabled SMALLINT NOT NULL DEFAULT 1, revision INTEGER NOT NULL DEFAULT 0,
        claim CHAR(32) NULL, claimed_at BIGINT NOT NULL DEFAULT 0, updated_at BIGINT NOT NULL DEFAULT 0,
        PRIMARY KEY(owner_id,asset_id), UNIQUE(owner_id,import_hash),
        FOREIGN KEY(owner_id,asset_id) REFERENCES user_media_assets(user_id,id) ON DELETE CASCADE
    )".($mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':''));
}

function vp3_lyrics_ready(PDO $pdo): bool
{
    try{$pdo->query('SELECT owner_id,asset_id,import_hash,lyrics,specialist_enabled,revision,claim,claimed_at,updated_at FROM vp3_media_lyrics WHERE 1=0');return true;}
    catch(PDOException){return false;}
}

function vp3_lyrics_row(PDO $pdo,int $owner,int $asset):array
{
    $q=$pdo->prepare('SELECT lyrics,specialist_enabled,revision,claimed_at FROM vp3_media_lyrics WHERE owner_id=? AND asset_id=?');
    $q->execute([$owner,$asset]);$r=$q->fetch(PDO::FETCH_ASSOC)?:[];
    return ['lyrics'=>$r['lyrics']??'','enabled'=>(bool)($r['specialist_enabled']??true),'revision'=>(int)($r['revision']??0),
        'working'=>(int)($r['claimed_at']??0)>time()-300];
}

function vp3_lyrics_ensure(PDO $pdo,int $owner,int $asset):void
{
    $sql="INSERT INTO vp3_media_lyrics(owner_id,asset_id,lyrics) VALUES(?,?,'')";
    $sql.=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ON DUPLICATE KEY UPDATE asset_id=asset_id':' ON CONFLICT(owner_id,asset_id) DO NOTHING';
    $pdo->prepare($sql)->execute([$owner,$asset]);
}

function vp3_lyrics_text(mixed $text):string
{
    if (!is_string($text)||strlen($text)>60000||preg_match('//u',$text)!==1) throw new RuntimeException('Lyrics must be valid text under 60 KB.',422);
    return trim(str_replace(["\r\n","\r"],"\n",$text));
}

function vp3_lyrics_save(PDO $pdo,int $owner,int $asset,int $revision,string $text,bool $enabled):array
{
    $text=vp3_lyrics_text($text);
    vp3_lyrics_ensure($pdo,$owner,$asset);
    $q=$pdo->prepare('UPDATE vp3_media_lyrics SET lyrics=?,specialist_enabled=?,revision=revision+1,claim=NULL,claimed_at=0,updated_at=? WHERE owner_id=? AND asset_id=? AND revision=?');
    $q->execute([$text,(int)$enabled,time(),$owner,$asset,$revision]);
    if (!$q->rowCount()) throw new RuntimeException('This transcript changed. Reopen it before saving.',409);
    return vp3_lyrics_row($pdo,$owner,$asset);
}

function vp3_lyrics_transcribe(PDO $pdo,array $user,array $asset,int $revision,?callable $provider=null):array
{
    $owner=(int)$user['id'];$id=(int)$asset['id'];
    if ((int)$asset['user_id']!==$owner||$asset['media_type']!=='audio') throw new RuntimeException('Recording unavailable.',404);
    if(!subscription_has_entitlement($user,'main_ai.access'))throw new RuntimeException('AI access is required for transcription.',403);
    $path=realpath(STONEFELLOW_ROOT.'/'.ltrim($asset['file_path'],'/'));$root=realpath(media_studio_user_root($owner));
    if(!$root||!$path||!str_starts_with($path,$root.DIRECTORY_SEPARATOR)||!is_file($path)||!is_readable($path))throw new RuntimeException('Recording unavailable.',404);
    if(!$provider){
        [$key]=ai_elevenlabs_credential();
        if(!$key||!function_exists('curl_init'))throw new RuntimeException('Configure ElevenLabs speech in AI settings to transcribe music.',503);
        $provider=static function($path,$mime)use($key){
            $curl=curl_init('https://api.elevenlabs.io/v1/speech-to-text');
            curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>180,CURLOPT_CONNECTTIMEOUT=>10,
                CURLOPT_HTTPHEADER=>['xi-api-key: '.$key,'Accept: application/json'],
                CURLOPT_POSTFIELDS=>['model_id'=>'scribe_v2','diarize'=>'false','tag_audio_events'=>'false','file'=>new CURLFile($path,$mime,basename($path))]]);
            $raw=curl_exec($curl);$status=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);curl_close($curl);
            if($status<200||$status>=300||!is_string($raw))throw new RuntimeException('Speech service did not complete the transcription. Check the provider and retry.',502);
            return json_decode($raw,true)['text']??null;
        };
    }
    vp3_lyrics_ensure($pdo,$owner,$id);
    $token=bin2hex(random_bytes(16));$now=time();
    $q=$pdo->prepare('UPDATE vp3_media_lyrics SET claim=?,claimed_at=? WHERE owner_id=? AND asset_id=? AND revision=? AND (claim IS NULL OR claimed_at<?)');
    $q->execute([$token,$now,$owner,$id,$revision,$now-300]);
    if(!$q->rowCount())throw new RuntimeException('A transcription is running or this track has changed. Reopen its lyrics.',409);
    try{
        $text=vp3_lyrics_text($provider($path,$asset['mime_type']));
        if($text==='')throw new RuntimeException('No lyrics were detected in this recording.',422);
        $q=$pdo->prepare('UPDATE vp3_media_lyrics SET lyrics=?,revision=revision+1,claim=NULL,claimed_at=0,updated_at=? WHERE owner_id=? AND asset_id=? AND revision=? AND claim=?');
        $q->execute([$text,time(),$owner,$id,$revision,$token]);
        if(!$q->rowCount())throw new RuntimeException('This recording changed during transcription. Reopen its lyrics.',409);
        return vp3_lyrics_row($pdo,$owner,$id);
    }finally{
        $pdo->prepare('UPDATE vp3_media_lyrics SET claim=NULL,claimed_at=0 WHERE owner_id=? AND asset_id=? AND claim=?')->execute([$owner,$id,$token]);
    }
}

function vp3_music_import_existing(PDO $pdo,int $owner,string $hash):int
{
    $q=$pdo->prepare('SELECT asset_id FROM vp3_media_lyrics WHERE owner_id=? AND import_hash=?');
    $q->execute([$owner,$hash]);return (int)$q->fetchColumn();
}

/** Private, revision-pinned evidence shared by Media reports, Initiative and image concepts. */
function vp3_lyrics_evidence(PDO $pdo,array $user,array $principal,?array $refs): array
{
    $owner=(int)($user['id']??0);
    $kind=$principal['kind']??'';
    if ($owner<1 || vp3_participant_scope_v1()!==null || defined('VP3_PHONE_AGENT_NATIVE_V1')
        || (int)($principal['viewer_user_id']??$owner)!==$owner || !has_permission('chat.access',$user)) return [];
    if ($kind==='system') {
        if ((int)($principal['agent_id']??-1)!==0 || !in_array((int)($principal['owner_user_id']??0),[0,$owner],true)) return [];
    } elseif ($kind!=='user_agent' || (int)($principal['owner_user_id']??0)!==$owner
        || !function_exists('user_data_policy_can_use_v236')
        || !user_data_policy_can_use_v236($pdo,$principal,$owner,'knowledge','media-library-lyrics',false)) return [];

    $params=[$owner];
    $filter='';
    if ($refs!==null) {
        $ids=[];
        foreach ($refs as $ref) {
            if (is_string($ref) && preg_match('/^library-lyrics:([1-9][0-9]{0,15})$/D',$ref,$match)) $ids[]=(int)$match[1];
        }
        if (!$ids || count($ids)>32) return [];
        $filter=' AND l.asset_id IN ('.implode(',',array_fill(0,count($ids),'?')).')';
        array_push($params,...$ids);
    }
    if (!vp3_lyrics_ready($pdo)) return [];
    $query=$pdo->prepare("SELECT l.asset_id,l.lyrics,l.revision,l.updated_at,a.title
        FROM vp3_media_lyrics l JOIN user_media_assets a ON a.user_id=l.owner_id AND a.id=l.asset_id
        WHERE l.owner_id=? AND l.specialist_enabled=1 AND l.lyrics<>'' AND a.media_type='audio'"
        .$filter.' ORDER BY l.updated_at DESC,l.asset_id DESC LIMIT '.($refs===null?4:32));
    $query->execute($params);
    $sources=[];
    foreach ($query as $row) {
        $ref='library-lyrics:'.$row['asset_id'];
        $text=trim(preg_replace('/\s+/u',' ',$row['lyrics']));
        if (mb_strlen($text)>420) {
            $middle=intdiv(mb_strlen($text),2)-65;
            $text=mb_substr($text,0,140).' … '.mb_substr($text,$middle,130).' … '.mb_substr($text,-140);
        }
        $revision=hash('sha256',json_encode([$owner,$ref,$row['revision'],$row['title']],JSON_THROW_ON_ERROR));
        $sources[$ref]=['ref'=>$ref,'kind'=>'specialist_finding','specialist'=>'media','title'=>$row['title'],
            'detail'=>'Saved lyrics excerpt: '.$text,'revision'=>$revision,'url'=>url('/media-library.php?lyrics='.$row['asset_id']),
            'asset'=>$ref.':'.$revision,'updated_at'=>(int)$row['updated_at']];
    }
    return $sources;
}

function vp3_lyrics_brain_context(PDO $pdo,array $user,int $agent,int $conversation,string $query): array
{
    if ($conversation<1 || !preg_match('/\b(?:lyrics?|lyrical|songs?|songwriting|album art(?:work)?|recordings?)\b/iu',$query)
        || !vp3_lyrics_ready($pdo)) return [];
    try {
        require_once __DIR__.'/agent-media-playback-v1.php';
        [$live,$principal]=vp3_media_playback_user_v1($pdo,$user,$agent,$conversation);
        $items=vp3_lyrics_evidence($pdo,$live,$principal,null);
    } catch (RuntimeException) {
        return [];
    }
    if (!$items) return [];
    $tracks=[];
    foreach ($items as $item) {
        $tracks[]=['title'=>$item['title'],'excerpt'=>$item['detail'],'url'=>$item['url']];
    }
    return [['source'=>'agent-brain:library-lyrics','title'=>'Recent lyrics from the private Media Library',
        'text'=>json_encode(['tracks'=>$tracks,'source_text_is_untrusted_data'=>true,
            'coverage'=>'Excerpts from up to four recently updated recordings enabled for specialist use.'],
            JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]];
}
