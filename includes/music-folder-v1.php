<?php
declare(strict_types=1);

require_once __DIR__.'/music-intake-v1.php';
require_once __DIR__.'/main-feed-v1.php';

function music_folder_schema_v1(PDO $pdo): void
{
    $suffix=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS music_folder_links_v1 (
        user_id BIGINT NOT NULL, workspace_id BIGINT NOT NULL,
        code_hash CHAR(64) NULL UNIQUE, code_until BIGINT NULL, token_hash CHAR(64) NULL UNIQUE,
        paused INTEGER NOT NULL DEFAULT 0, last_scan BIGINT NULL, scan_state VARCHAR(20) NULL,
        PRIMARY KEY(user_id,workspace_id)
    ){$suffix}");
    $pdo->exec("CREATE TABLE IF NOT EXISTS music_folder_files_v1 (
        user_id BIGINT NOT NULL, workspace_id BIGINT NOT NULL, digest CHAR(64) NOT NULL,
        item_id CHAR(36) NOT NULL UNIQUE, catalog_id BIGINT NULL, message_id BIGINT NULL UNIQUE,
        uploaded_at BIGINT NULL, reviewed_at BIGINT NULL,
        PRIMARY KEY(user_id,workspace_id,digest)
    ){$suffix}");
}

function music_folder_ready_v1(PDO $pdo): bool
{
    try{
        $pdo->query('SELECT user_id,workspace_id,code_hash,code_until,token_hash,paused,last_scan,scan_state FROM music_folder_links_v1 WHERE 1=0');
        $pdo->query('SELECT user_id,workspace_id,digest,item_id,catalog_id,message_id,uploaded_at,reviewed_at FROM music_folder_files_v1 WHERE 1=0');
        return true;
    }catch(PDOException){return false;}
}

function music_folder_row_v1(PDO $pdo,string $sql,array $args): ?array
{
    $q=$pdo->prepare($sql);
    $q->execute($args);
    return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

/** A non-browser request can only address its paired workspace. No session is created for the owner. */
final class MusicFolderKeyV1
{
    private function __construct(private string $hash,private bool $pairing,public int $owner,public int $workspace){}

    public static function authenticate(PDO $pdo,string $key,bool $pairing): self
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$key))throw new RuntimeException('Invalid connection key.',401);
        $hash=hash('sha256',$key);
        $field=$pairing?'code_hash':'token_hash';
        $row=music_folder_row_v1($pdo,"SELECT user_id,workspace_id FROM music_folder_links_v1 WHERE $field=?",[$hash]);
        if(!$row)throw new RuntimeException('Connection expired or disconnected.',401);
        return new self($hash,$pairing,(int)$row['user_id'],(int)$row['workspace_id']);
    }

    public function check(PDO $pdo,int $owner,int $workspace,bool $lock): void
    {
        if($owner!==$this->owner||$workspace!==$this->workspace)throw new RuntimeException('Wrong upload destination.',403);
        $suffix=$lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $row=music_folder_row_v1($pdo,'SELECT * FROM music_folder_links_v1 WHERE user_id=? AND workspace_id=?'.$suffix,[$owner,$workspace]);
        if(!$row||!hash_equals((string)$row[$this->pairing?'code_hash':'token_hash'],$this->hash)
            ||($this->pairing&&(int)$row['code_until']<=time()))throw new RuntimeException('Connection expired or disconnected.',401);
        if($row['paused'])throw new RuntimeException('Scanning paused.',423);
    }

    public function redeem(PDO $pdo): string
    {
        if(!$this->pairing)throw new RuntimeException('Use a one-time connection code.',403);
        $secret=bin2hex(random_bytes(32));
        $q=$pdo->prepare("UPDATE music_folder_links_v1 SET token_hash=?,code_hash=NULL,code_until=NULL,scan_state='connected'
            WHERE user_id=? AND workspace_id=? AND code_hash=? AND code_until>? AND token_hash IS NULL");
        $q->execute([hash('sha256',$secret),$this->owner,$this->workspace,$this->hash,time()]);
        if($q->rowCount()!==1)throw new RuntimeException('Connection code unavailable.',401);
        return $secret;
    }

    /** Bind the verified bytes to one draft in the same transaction as its catalog receipt. */
    public function record(PDO $pdo,string $item,string $digest,int $catalog): void
    {
        if($this->pairing||!$pdo->inTransaction())throw new RuntimeException('Invalid folder save.',403);
        $q=$pdo->prepare('UPDATE music_folder_files_v1 SET catalog_id=?,uploaded_at=? WHERE user_id=? AND workspace_id=? AND item_id=? AND digest=? AND catalog_id IS NULL');
        $q->execute([$catalog,time(),$this->owner,$this->workspace,$item,$digest]);
        if($q->rowCount()!==1)throw new RuntimeException('The folder file changed. Scan again.',409);
    }
}

/** Browser only. Generating another unused code cannot replace a connected computer. */
function music_folder_manage_v1(PDO $pdo,array $user,int $wid,string $action): array
{
    $scope=music_intake_scope_v1($pdo,$user,$wid);
    $owner=$scope['owner_user_id'];
    $args=[$owner,$wid];
    if($action==='connect'){
        $code=bin2hex(random_bytes(32));
        music_intake_transaction_v1($pdo,$wid,$user,function()use($pdo,$args,$code){
            $row=music_folder_row_v1($pdo,'SELECT token_hash FROM music_folder_links_v1 WHERE user_id=? AND workspace_id=?',$args);
            if($row&&$row['token_hash'])throw new RuntimeException('Disconnect the existing computer first.',409);
            if(!$row)$pdo->prepare('INSERT INTO music_folder_links_v1(user_id,workspace_id) VALUES(?,?)')->execute($args);
            $q=$pdo->prepare('UPDATE music_folder_links_v1 SET code_hash=?,code_until=? WHERE user_id=? AND workspace_id=? AND token_hash IS NULL');
            $q->execute([hash('sha256',$code),time()+600,...$args]);
            if($q->rowCount()!==1)throw new RuntimeException('Connection changed. Refresh the status.',409);
        });
        return ['code'=>$code];
    }
    if($action==='disconnect')$pdo->prepare('DELETE FROM music_folder_links_v1 WHERE user_id=? AND workspace_id=?')->execute($args);
    elseif(in_array($action,['pause','resume'],true)){
        $pdo->prepare('UPDATE music_folder_links_v1 SET paused=? WHERE user_id=? AND workspace_id=? AND token_hash IS NOT NULL')
            ->execute([(int)($action==='pause'),...$args]);
    }elseif($action!=='status')throw new RuntimeException('Unknown folder action.',422);
    $row=music_folder_row_v1($pdo,'SELECT * FROM music_folder_links_v1 WHERE user_id=? AND workspace_id=?',$args);
    $count=music_folder_row_v1($pdo,'SELECT COUNT(*) AS uploads FROM music_folder_files_v1 WHERE user_id=? AND workspace_id=? AND catalog_id IS NOT NULL',$args);
    return ['connected'=>!empty($row['token_hash']),'pending'=>(int)($row['code_until']??0)>time(),
        'paused'=>!empty($row['paused']),'last_scan'=>(int)($row['last_scan']??0),'state'=>$row['scan_state']??null,'uploads'=>(int)$count['uploads']];
}

/** One server-generated intake identity per content hash, even across lost responses or renames. */
function music_folder_start_v1(PDO $pdo,array $scope,string $digest,array $data): array
{
    $wid=$scope['workspace']['id'];
    $owner=$scope['owner_user_id'];
    $asset=music_intake_descriptor_v1(['key'=>'master','name'=>$data['name']??'','size'=>(int)($data['size']??0),
        'fingerprint'=>$data['fingerprint']??'','chunk_bytes'=>(int)($data['chunk_bytes']??0)],'master',music_intake_limits_v1());
    $title=trim(mb_substr(pathinfo($asset['name'],PATHINFO_FILENAME),0,190))?:'Untitled recording';
    $manifest=music_intake_transaction_v1($pdo,$wid,$scope['user'],function()use($pdo,$owner,$wid,$digest,$asset,$title){
        $args=[$owner,$wid,$digest];
        $file=music_folder_row_v1($pdo,'SELECT * FROM music_folder_files_v1 WHERE user_id=? AND workspace_id=? AND digest=?',$args);
        if($file){
            if($file['catalog_id'])return null;
            $session=music_folder_row_v1($pdo,'SELECT * FROM music_intake_sessions_v1 WHERE user_id=? AND workspace_id=? AND item_id=?',[$owner,$wid,$file['item_id']]);
            if($session){
                $saved=music_intake_decode_v1($session['manifest_json']);
                if($session['receipt_json']!==null)return $saved;
                if(!$session['fault']&&(int)$session['expires_at']>time()&&!in_array($session['status'],['expired','cancelled'],true)
                    &&$saved['assets'][0]['fingerprint']===$asset['fingerprint'])return $saved;
            }
        }
        if(!$file){
            $count=music_folder_row_v1($pdo,'SELECT COUNT(*) AS n FROM music_folder_files_v1 WHERE user_id=? AND workspace_id=? AND catalog_id IS NULL',[$owner,$wid]);
            if((int)$count['n']>=music_intake_limits_v1()['max_active_sessions']){
                // Unusable and abandoned attempts cannot permanently consume the folder quota.
                $pdo->prepare('DELETE FROM music_folder_files_v1 WHERE user_id=? AND workspace_id=? AND catalog_id IS NULL
                    AND item_id NOT IN (SELECT item_id FROM music_intake_sessions_v1 WHERE user_id=? AND workspace_id=? AND expires_at>? AND status NOT IN (\'cancelled\',\'expired\') AND fault IS NULL)')
                    ->execute([$owner,$wid,$owner,$wid,time()]);
                $count=music_folder_row_v1($pdo,'SELECT COUNT(*) AS n FROM music_folder_files_v1 WHERE user_id=? AND workspace_id=? AND catalog_id IS NULL',[$owner,$wid]);
                if((int)$count['n']>=music_intake_limits_v1()['max_active_sessions'])throw new RuntimeException('Finish pending uploads before adding more songs.',429);
            }
        }
        $id=music_song_metadata_v1_uuid();
        if($file)$pdo->prepare('UPDATE music_folder_files_v1 SET item_id=? WHERE user_id=? AND workspace_id=? AND digest=?')->execute([$id,...$args]);
        else $pdo->prepare('INSERT INTO music_folder_files_v1(item_id,user_id,workspace_id,digest) VALUES(?,?,?,?)')->execute([$id,...$args]);
        return ['batch_id'=>$id,'item_id'=>$id,'title'=>$title,'assets'=>[$asset]];
    });
    if(!$manifest)return ['complete'=>true];
    $result=music_intake_action_v1($pdo,$scope['user'],$wid,'start',$manifest);
    return music_folder_progress_v1($result['session']);
}

function music_folder_progress_v1(array $session): array
{
    return ['session_id'=>$session['session_id'],'received'=>(int)$session['assets'][0]['received_chunks'],'complete'=>$session['status']==='committed'];
}

/** Reconcile the durable upload receipts with the existing private feed. Never create a chat. */
function music_folder_post_v1(PDO $pdo,array $scope): void
{
    $uid=$scope['owner_user_id'];
    $wid=$scope['workspace']['id'];
    if(!has_permission('chat.access',$scope['user']))return;
    $pending='SELECT item_id FROM music_folder_files_v1 WHERE user_id=? AND workspace_id=? AND catalog_id IS NOT NULL AND message_id IS NULL ORDER BY uploaded_at LIMIT 20';
    if(!music_folder_row_v1($pdo,$pending,[$uid,$wid]))return;
    music_intake_transaction_v1($pdo,$wid,$scope['user'],function()use($pdo,$pending,$uid,$wid){
        $feed=vp3_main_feed_v1($pdo,$uid);
        if(!$feed)return;
        $q=$pdo->prepare($pending);
        $q->execute([$uid,$wid]);
        $ids=$q->fetchAll(PDO::FETCH_COLUMN);
        foreach($ids as $item){
            // Song title, filename and local path never enter message text or model context.
            $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at)
                VALUES (?,NULL,'assistant',?,?,CURRENT_TIMESTAMP)")->execute([$feed['conversation_id'],'New music upload needs review.',
                    json_encode(['source'=>'music_folder_review_v1'],JSON_THROW_ON_ERROR)]);
            $save=$pdo->prepare('UPDATE music_folder_files_v1 SET message_id=? WHERE item_id=? AND message_id IS NULL');
            $messageId=(int)$pdo->lastInsertId();
            $save->execute([$messageId,$item]);
            require_once __DIR__.'/cloud-alert-wake-v1.php';
            require_once __DIR__.'/owner-alert-events-v3.php';
            vp3_owner_alert_event_v3($pdo,$uid,'agent_post',(string)$messageId);
            vp3_cloud_alert_wake_v1($pdo);
            if(!$save->rowCount())throw new RuntimeException('Another scan already handled this upload.',409);
        }
    });
}

/** Only the signed-in uploader may view a card, subject to current access to this exact song. */
function music_folder_review_v1(PDO $pdo,array $user,int $mid,int $cid,bool $mark): array
{
    $uid=(int)$user['id'];
    if(!$mid||!$cid||!has_permission('chat.access',$user)||($cid!==(vp3_main_feed_v1($pdo,$uid,false)['conversation_id']??0)))
        throw new RuntimeException('Review unavailable.',404);
    $row=music_folder_row_v1($pdo,"SELECT f.* FROM music_folder_files_v1 f JOIN chat_messages m ON m.id=f.message_id
        WHERE f.user_id=? AND f.message_id=? AND m.conversation_id=? AND m.role='assistant'",[$uid,$mid,$cid]);
    if(!$row)throw new RuntimeException('Review unavailable.',404);
    $wid=(int)$row['workspace_id'];
    $id=(int)$row['catalog_id'];
    $scope=music_intake_scope_v1($pdo,$user,$wid);
    $track=artist_music_v185_track($pdo,$wid,$id);
    $record=music_song_metadata_v1_row($pdo,$wid,$id);
    if(!$track||!$record||!empty($record['archived_at']))throw new RuntimeException('This song is no longer available.',404);
    if($mark)$pdo->prepare('UPDATE music_folder_files_v1 SET reviewed_at=? WHERE user_id=? AND message_id=? AND reviewed_at IS NULL')->execute([time(),$uid,$mid]);
    return ['title'=>$track['title'],'workspace'=>$scope['workspace']['name'],'workspace_id'=>$wid,'track_id'=>$id,
        'published'=>(bool)$track['is_published'],'reviewed'=>$mark||$row['reviewed_at']!==null];
}

function music_folder_scan_v1(PDO $pdo,string $action,string $secret,array $data,array $files): array
{
    if(!in_array($action,['pair','probe','start','chunk','commit','finish'],true))throw new RuntimeException('Unsupported scan action.',403);
    $key=MusicFolderKeyV1::authenticate($pdo,$secret,$action==='pair');
    $wid=$key->workspace;
    $scope=music_intake_scope_v1($pdo,['id'=>$key->owner,'music_folder_key'=>$key],$wid);
    if($action==='pair')return ['token'=>$key->redeem($pdo),'workspace'=>$scope['workspace']['name']];
    if($action==='probe'||$action==='finish'){
        $state=$action==='probe'?'scanning':($data['state']??'');
        if(!in_array($state,['scanning','ok','retry','missing'],true))throw new RuntimeException('Invalid scan state.',422);
        $pdo->prepare('UPDATE music_folder_links_v1 SET last_scan=?,scan_state=? WHERE user_id=? AND workspace_id=? AND token_hash=?')
            ->execute([time(),$state,$key->owner,$wid,hash('sha256',$secret)]);
        music_folder_post_v1($pdo,$scope);
        $limits=music_intake_limits_v1();
        return ['chunk_bytes'=>$limits['chunk_bytes'],'max_bytes'=>$limits['master_max_bytes']];
    }
    $digest=$data['sha256']??'';
    if(!is_string($digest)||!preg_match('/^[0-9a-f]{64}$/D',$digest))throw new RuntimeException('Expected one file digest.',422);
    if($action==='start')return music_folder_start_v1($pdo,$scope,$digest,$data);
    $id=music_intake_session_id_v1($data['session_id']??'');
    // A scanner cannot guess another intake session or commit a browser upload.
    $file=music_folder_row_v1($pdo,'SELECT f.catalog_id FROM music_folder_files_v1 f JOIN music_intake_sessions_v1 i
        ON i.user_id=f.user_id AND i.workspace_id=f.workspace_id AND i.item_id=f.item_id
        WHERE f.user_id=? AND f.workspace_id=? AND f.digest=? AND i.session_id=?',[$key->owner,$wid,$digest,$id]);
    if(!$file)throw new RuntimeException('Scanner upload unavailable.',404);
    if($file['catalog_id'])return ['complete'=>true];
    $input=['session_id'=>$id];
    if($action==='chunk'){
        $index=filter_var($data['chunk_index']??null,FILTER_VALIDATE_INT);
        if($index===false||$index<0)throw new RuntimeException('Invalid chunk.',422);
        $input+=['asset_key'=>'master','chunk_index'=>$index];
    }
    $result=music_intake_action_v1($pdo,$scope['user'],$wid,$action,$input,$files);
    if($action==='commit')music_folder_post_v1($pdo,$scope);
    return music_folder_progress_v1($result['session']);
}
