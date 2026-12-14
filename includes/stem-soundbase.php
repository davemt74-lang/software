<?php
declare(strict_types=1);
require_once __DIR__.'/stem-soundbase-schema.php';
require_once __DIR__.'/stem-astra.php';
require_once __DIR__.'/stem-agent-continuity-v235.php';

function stem_soundbase_query(PDO $pdo,string $sql,array $args=[]): PDOStatement
{
    $q=$pdo->prepare($sql);$q->execute($args);return $q;
}

function stem_soundbase_consent(PDO $pdo,int $uid): array
{
    $row=stem_soundbase_query($pdo,'SELECT enabled,version FROM stem_listening_consent WHERE user_id=?',[$uid])->fetch(PDO::FETCH_ASSOC);
    return ['enabled'=>(bool)($row['enabled']??false),'version'=>(int)($row['version']??0)];
}

function stem_soundbase_switch(PDO $pdo,int $uid,int $version,bool $on): array
{
    if($version===0){
        try{stem_soundbase_query($pdo,'INSERT INTO stem_listening_consent(user_id,enabled,version,updated_at) VALUES (?,?,1,?)',[$uid,(int)$on,time()]);}
        catch(PDOException $e){
            if($e->getCode()!=='23000')throw $e;
            throw new DomainException('Listening settings changed. Refresh before trying again.',409);
        }
    }else{
        $q=stem_soundbase_query($pdo,'UPDATE stem_listening_consent SET enabled=?,version=version+1,updated_at=? WHERE user_id=? AND version=?',[(int)$on,time(),$uid,$version]);
        if(!$q->rowCount())throw new DomainException('Listening settings changed. Refresh before trying again.',409);
    }
    return stem_soundbase_consent($pdo,$uid);
}

/** A production grant, admin role or previous upload does not grant disclosure rights. */
function stem_soundbase_artist(PDO $pdo,int $track,array $user): int
{
    $uid=(int)($user['id']??0);
    if($uid<1||$track<1)return 0;
    $row=stem_soundbase_query($pdo,'SELECT t.* FROM tracks t
        JOIN artist_workspaces_v181 w ON w.id=t.workspace_id
        JOIN users u ON u.id=w.artist_user_id AND u.is_active=1
        WHERE t.id=? AND w.artist_user_id=? AND (t.owner_user_id IS NULL OR t.owner_user_id=0 OR t.owner_user_id=w.artist_user_id)',
        [$track,$uid])->fetch(PDO::FETCH_ASSOC);
    if(!$row||!can_manage_track_production($row,$user))return 0;
    return (int)$row['workspace_id'];
}

function stem_owned_sources(PDO $pdo,int $track,int $workspace): array
{
    $sources=stem_soundbase_query($pdo,'SELECT s.id,s.file_path,s.updated_at,s.rpp_fx_summary,s.workspace_id,p.workspace_id AS project_workspace
        FROM track_stems s LEFT JOIN track_projects p ON p.id=s.project_id AND p.track_id=s.track_id
        WHERE s.track_id=? AND s.is_active=1 ORDER BY s.id',[$track])->fetchAll(PDO::FETCH_ASSOC);
    foreach($sources as $source){
        if((int)$source['workspace_id']!==$workspace||(int)$source['project_workspace']!==$workspace
            ||preg_match('/Library tempo:\s*[0-9.]+\s*BPM/i',(string)$source['rpp_fx_summary']))
            throw new DomainException('Only stems belonging to this artist workspace can be reviewed.',403);
    }
    return $sources;
}

// Request-local cache only. Revalidate the source of a learned preference as
// well as its destination, including after a transfer or a project import.
function stem_learning_access(PDO $pdo,array $user): Closure
{
    $checked=[];
    return static function(int $track,int $workspace=0)use($pdo,$user,&$checked): bool{
        if(!isset($checked[$track])){
            $owner=stem_soundbase_artist($pdo,$track,$user);
            if($owner){
                try{stem_owned_sources($pdo,$track,$owner);}
                catch(DomainException $e){if($e->getCode()!==403)throw $e;$owner=0;}
            }
            $checked[$track]=$owner;
        }
        return $checked[$track]>0&&(!$workspace||$checked[$track]===$workspace);
    };
}

function stem_soundbase_revision(PDO $pdo,int $track,array $user,?array $loaded=null): string
{
    $workspace=stem_soundbase_artist($pdo,$track,$user);
    if(!$workspace)throw new DomainException('Only the artist who owns this recording can use AI listening.',403);
    $sources=stem_owned_sources($pdo,$track,$workspace);
    $media=stem_media_evidence($sources,['loader'=>['stems'=>$loaded??[]]]);
    if($loaded!==null&&!$media['complete'])throw new DomainException('Load the current audio before preparing a passage.',409);
    if(!$media['expected'])throw new DomainException('Load the project audio first.',409);
    return $media['revision'];
}

// Fixed stereo PCM only. Comparing the entire header rules out extra tags,
// hidden chunks, codec substitutions and trailing bytes.
function stem_soundbase_header(int $bytes): string
{
    return 'RIFF'.pack('V',$bytes+36).'WAVEfmt '.pack('VvvVVvv',16,1,2,48000,192000,4,16).'data'.pack('V',$bytes);
}

function stem_soundbase_frames(string $wav): int
{
    $bytes=strlen($wav)-44;
    if($bytes<76800||$bytes>5760000||$bytes%4||substr($wav,0,44)!==stem_soundbase_header($bytes))
        throw new DomainException('Choose a 0.4 to 30 second stereo passage.',422);
    return intdiv($bytes,4);
}

function stem_soundbase_submit(PDO $pdo,array $user,int $track,array $data,string $wav,?callable $transport=null): int
{
    $uid=(int)$user['id'];$version=$data['version']??0;
    $revision=stem_soundbase_revision($pdo,$track,$user);
    if(stem_soundbase_consent($pdo,$uid)!==['enabled'=>true,'version'=>$version])
        throw new DomainException('AI listening is off or your choice changed. Refresh the selection.',409);
    $frames=stem_soundbase_frames($wav);
    if($revision!==($data['revision']??null))throw new DomainException('Audio changed. Select a new passage.',409);
    $request=$data['request']??'';$variant=$data['variant']??'';$from=$data['from_ms']??null;
    if(!is_string($request)||!preg_match('/\A[a-f0-9]{32}\z/D',$request)||!in_array($variant,['mix','A','B'],true)
        ||!is_int($from)||$from<0||$from>86400000||($data['confirmed']??false)!==true)
        throw new DomainException('Confirm the selected passage first.',422);
    $digest=hash('sha256',$wav);
    $old=stem_soundbase_query($pdo,'SELECT * FROM stem_listening_reviews WHERE user_id=? AND request_id=?',[$uid,$request])->fetch(PDO::FETCH_ASSOC);
    if($old){
        if((int)$old['track_id']!==$track||$old['media_revision']!==$revision||$old['input_sha256']!==$digest
            ||$old['variant']!==$variant||(int)$old['from_ms']!==$from)throw new DomainException('Selection changed.',409);
        return (int)$old['id'];
    }
    [$funding,$key]=stem_astra_route($pdo,$user);
    try{
        stem_soundbase_query($pdo,"INSERT INTO stem_listening_reviews
            (request_id,user_id,track_id,media_revision,consent_version,input_sha256,from_ms,frames,variant,model,state,created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,'preparing',?)",[$request,$uid,$track,$revision,$version,$digest,$from,$frames,$variant,STEM_ASTRA_MODEL,time()]);
    }catch(PDOException $e){
        if($e->getCode()==='23000')throw new DomainException('This review is already recorded. Refresh history.',409);
        throw $e;
    }
    $id=(int)$pdo->lastInsertId();
    $ticket=null;$usage=[];$result=null;$providerId='';$state='not_sent';$started=microtime(true);
    try{
        // Reserve against the user's funding choice and service limits. No alternate model or retry.
        $ticket=vp3_ai_service_usage_begin_v1($pdo,$user,'stem_listening','openai',STEM_ASTRA_MODEL,$funding,
            640+(int)ceil($frames/2400),1600,['stage'=>'passage_review','attempt_key'=>'passage:'.$request,'required'=>true]);
        $body=stem_astra_request($wav,(int)$ticket['max_output_tokens']);
        if(stem_soundbase_revision($pdo,$track,$user)!==$revision)throw new RuntimeException('Changed audio.');
        $fence=stem_soundbase_query($pdo,"UPDATE stem_listening_reviews SET state='sending',sent_at=?,execution_id=?
            WHERE id=? AND state='preparing' AND EXISTS (SELECT 1 FROM stem_listening_consent WHERE user_id=? AND enabled=1 AND version=?)",
            [time(),$ticket['id'],$id,$uid,$version]);
        if($fence->rowCount()!==1)throw new RuntimeException('Changed consent.');
        $state='unconfirmed';
        [$code,$reply]=($transport??'stem_astra_post')($key,$body);
        if($code>=400&&$code<500)$state='rejected';
        if($code!==200||!is_array($reply))throw new RuntimeException('Provider unavailable.');
        $usage=is_array($reply['usage']??null)?$reply['usage']:[];
        $providerId=(string)($reply['id']??'');
        $state='unusable';
        $result=stem_astra_parse($reply);
        $state='completed';
    }catch(Throwable $error){
        // No raw provider error, secret or content is copied to a log or client.
    }
    try{
        if($ticket){
            $settlement=match($state){'completed'=>'completed','not_sent'=>'aborted','unconfirmed'=>'unknown',default=>'failed'};
            $receipt=vp3_ai_service_usage_finish_v1($pdo,$ticket,$usage,$settlement,[
                'confirmed_no_charge'=>$state==='rejected','unit'=>'audio_ms','units'=>(int)round($frames/48),
                'provider_request_id'=>$providerId,'latency_ms'=>(int)round((microtime(true)-$started)*1000)]);
            if($settlement!=='aborted'&&($receipt['id']??null)!==$ticket['id'])throw new RuntimeException('Unconfirmed usage.');
        }
    }catch(Throwable){
        $state=$state==='not_sent'?'not_sent':'unconfirmed';$result=null;
    }
    stem_soundbase_query($pdo,'UPDATE stem_listening_reviews SET state=?,finished_at=?,family=?,energy=?,concern=?,recipe=?,assessment=? WHERE id=?',
        [$state,time(),$result['family']??null,$result['energy']??null,$result['concern']??null,$result['recipe']??null,$result['assessment']??null,$id]);
    return $id;
}

// Memory is private to the submitting account. A vote applies to a saved
// reference, never to a mere AI response or an unplayed suggestion.
function stem_soundbase_plan(PDO $pdo,array $review,?Closure $access=null): array
{
    $access??=stem_learning_access($pdo,['id'=>(int)$review['user_id']]);
    $candidates=stem_soundbase_query($pdo,"SELECT r.id,r.feedback,r.track_id,a.recipe FROM stem_listening_reviews r
        JOIN stem_soundbase_assets a ON a.review_id=r.id AND a.removed_at IS NULL
        LEFT JOIN stem_reference_pauses h ON h.review_id=r.id
        WHERE r.user_id=? AND r.family=? AND r.concern=? AND r.feedback IN (-1,1) AND r.id<>?
        AND r.state='completed' AND h.review_id IS NULL ORDER BY r.feedback_at DESC,r.id DESC",
        [$review['user_id'],$review['family'],$review['concern'],$review['id']]);
    while(($row=$candidates->fetch(PDO::FETCH_ASSOC))&&!$access((int)$row['track_id'])){}
    $candidates->closeCursor();
    $recipe=$review['recipe'];$source=null;
    if($row&&(int)$row['feedback']===1){
        $recipe=$row['recipe'];$source=(int)$row['id'];
    }elseif($row&&$recipe===$row['recipe']){
        $recipe=$recipe==='neutral'?'headroom':'neutral';$source=(int)$row['id'];
    }
    return ['recipe'=>$recipe,'learned_from'=>$source];
}

function stem_soundbase_history(PDO $pdo,int $uid,int $track,int $before=0): array
{
    $rows=stem_soundbase_query($pdo,'SELECT r.id,r.user_id,r.request_id,r.from_ms,r.frames,r.input_sha256,r.variant,
        r.state,r.created_at,r.sent_at,r.finished_at,r.model,r.family,r.energy,r.concern,r.recipe,r.assessment,r.feedback,
        a.asset_id,a.recipe AS applied,a.learned_from,a.output_sha256,a.created_at AS made_at,a.removed_at,h.paused_at
        FROM stem_listening_reviews r LEFT JOIN stem_soundbase_assets a ON a.review_id=r.id
        LEFT JOIN stem_reference_pauses h ON h.review_id=r.id
        WHERE r.user_id=? AND r.track_id=? AND r.id<? ORDER BY r.id DESC LIMIT 13',
        [$uid,$track,$before?:PHP_INT_MAX])->fetchAll(PDO::FETCH_ASSOC);
    $more=count($rows)>12;if($more)array_pop($rows);
    $access=stem_learning_access($pdo,['id'=>$uid]);
    foreach($rows as &$row){
        if($row['state']==='completed'&&!$row['asset_id'])$row['plan']=stem_soundbase_plan($pdo,$row,$access);
        if(in_array($row['state'],['preparing','sending'],true)&&time()-(int)$row['created_at']>180)
            $row['state']=$row['sent_at']?'unconfirmed':'not_sent';
        unset($row['user_id']);
    }
    return ['reviews'=>$rows,'more'=>$more];
}

// Local DSP only. There is no executable model output. Preserve duration,
// smooth the boundaries and head off clipping on the reference copy.
function stem_soundbase_render(string $wav,string $recipe): string
{
    $frames=stem_soundbase_frames($wav);
    if(!in_array($recipe,STEM_ASTRA_RECIPES,true))throw new DomainException('Invalid reference treatment.',422);
    $out=stem_soundbase_header($frames*4);
    $lpf=$rpf=0.0;
    $gain=match($recipe){'headroom'=>10**(-1.5/20),'presence'=>.84,default=>1.0};
    $shelf=match($recipe){'soften'=>-.22,'presence'=>.14,default=>0.0};
    for($offset=0;$offset<$frames;$offset+=4096){
        $count=min(4096,$frames-$offset);
        $samples=unpack('v*',substr($wav,44+$offset*4,$count*4));
        for($n=0;$n<$count;$n++){
            $k=1+2*$n;
            $l=$samples[$k];if($l>=32768)$l-=65536;
            $r=$samples[$k+1];if($r>=32768)$r-=65536;
            if($recipe==='center'){
                $difference=.10*($l-$r);$l-=$difference;$r+=$difference;
            }elseif($shelf!==0.0){
                $lpf+=.35*($l-$lpf);$rpf+=.35*($r-$rpf);
                $l+=$shelf*($l-$lpf);$r+=$shelf*($r-$rpf);
            }
            $i=$offset+$n;
            $scale=$gain*min(1,$i/480,($frames-1-$i)/480);
            $samples[$k]=(int)round($l*$scale);$samples[$k+1]=(int)round($r*$scale);
        }
        $out.=pack('v*',...$samples);
    }
    return $out;
}

function stem_soundbase_generate(PDO $pdo,array $user,int $track,array $input,string $wav): string
{
    $uid=(int)$user['id'];$id=(int)($input['review']??0);
    $row=stem_soundbase_query($pdo,"SELECT * FROM stem_listening_reviews WHERE id=? AND user_id=? AND track_id=? AND state='completed'",
        [$id,$uid,$track])->fetch(PDO::FETCH_ASSOC);
    if(!$row||!hash_equals($row['input_sha256'],hash('sha256',$wav))||stem_soundbase_revision($pdo,$track,$user)!==$row['media_revision'])
        throw new DomainException('Use the exact passage from this review.',409);
    $plan=stem_soundbase_plan($pdo,$row);
    if(($input['plan']??null)!==$plan)throw new DomainException('Your sound preferences changed. Refresh first.',409);
    $asset=bin2hex(random_bytes(16));
    $content=stem_soundbase_render($wav,$plan['recipe']);
    $pdo->beginTransaction();
    try{
        vp3_ai_service_usage_lock_owner_v1($pdo,$uid);
        if(stem_soundbase_revision($pdo,$track,$user)!==$row['media_revision']||stem_soundbase_plan($pdo,$row)!==$plan)
            throw new DomainException('The source or preference changed. Try again.',409);
        $existing=stem_soundbase_query($pdo,'SELECT asset_id FROM stem_soundbase_assets WHERE review_id=?',[$id])->fetchColumn();
        if(!$existing){
            $q=$pdo->prepare('INSERT INTO stem_soundbase_assets(asset_id,review_id,recipe,learned_from,output_sha256,created_at,content) VALUES (?,?,?,?,?,?,?)');
            foreach([$asset,$id,$plan['recipe'],$plan['learned_from'],hash('sha256',$content),time(),$content] as $i=>$value)
                $q->bindValue($i+1,$value,$i===6?PDO::PARAM_LOB:($value===null?PDO::PARAM_NULL:PDO::PARAM_STR));
            $q->execute();
        }
        $pdo->commit();return $existing?:$asset;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function stem_soundbase_asset(PDO $pdo,int $uid,int $track,string $asset,string $action,int $vote=0): ?string
{
    $pdo->beginTransaction();
    try{
        vp3_ai_service_usage_lock_owner_v1($pdo,$uid);
        if(!stem_learning_access($pdo,['id'=>$uid])($track))throw new DomainException('Reference unavailable.',404);
        $field=$action==='download'?',a.content':'';
        $row=stem_soundbase_query($pdo,"SELECT r.id,a.output_sha256 $field FROM stem_soundbase_assets a
            JOIN stem_listening_reviews r ON a.review_id=r.id WHERE r.user_id=? AND r.track_id=? AND a.asset_id=? AND a.removed_at IS NULL",
            [$uid,$track,$asset])->fetch(PDO::FETCH_ASSOC);
        if(!$row)throw new DomainException('Reference unavailable.',404);
        if($action==='download'){
            if(!hash_equals($row['output_sha256'],hash('sha256',$row['content'])))throw new DomainException('Reference failed verification.',409);
        }elseif($action==='remove'||($action==='vote'&&in_array($vote,[-1,0,1],true))){
            if($action==='remove'){
                stem_soundbase_query($pdo,'UPDATE stem_soundbase_assets SET removed_at=?,content=NULL WHERE asset_id=?',[time(),$asset]);
                $vote=0;
            }
            stem_soundbase_query($pdo,'DELETE FROM stem_reference_pauses WHERE review_id=?',[$row['id']]);
            stem_soundbase_query($pdo,'UPDATE stem_listening_reviews SET feedback=?,feedback_at=? WHERE id=?',[$vote,time(),$row['id']]);
        }else throw new DomainException('Invalid feedback.',422);
        $pdo->commit();return $row['content']??null;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
