<?php
declare(strict_types=1);
require_once __DIR__.'/gmail-email-capture-source-v1.php';

/** Production email routing uses the production owner's existing native inbox. */
function vp3_desk_email_owner_v1(array $s): void
{
    if ($s['actor']!==(int)$s['production']['owner_user_id']) throw new RuntimeException('Only the production owner can select incoming email or manage sender rules.',403);
}
function vp3_desk_email_active_v1(PDO $pdo,int $actor,string $pid,callable $authority,bool $lock=false): array
{
    $authority();$s=vp3_desk_scope_v1($pdo,$actor,$pid,$lock);vp3_desk_email_owner_v1($s);
    if ($s['production']['state']!=='active') throw new RuntimeException('This production is archived. Its email routing is read-only.',409);
    return $s;
}
function vp3_desk_email_incoming_v1(array $m): bool
{ return !array_intersect(['SENT','DRAFT','SPAM','TRASH'],(array)($m['labels']??[])); }
function vp3_desk_email_metadata_v1(array $m): array
{
    $out=[];foreach(['message_id','thread_id','subject','from','to','received_at_ms','snippet'] as $key)$out[$key]=$m[$key]??($key==='received_at_ms'?0:'');return $out;
}
function vp3_desk_email_selection_v1(array $s,string $kind,array $data): string
{
    $clear=json_encode(['version'=>'production-email-v1','owner'=>$s['actor'],'production'=>$s['production']['id'],
        'production_revision'=>(int)$s['production']['revision'],'kind'=>$kind,'data'=>$data,'expires'=>time()+900],JSON_THROW_ON_ERROR);
    $encrypted=ai_encrypt_secret($clear);if($encrypted==='')throw new RuntimeException('Email selection encryption is unavailable.',503);
    return bin2hex($encrypted);
}
function vp3_desk_email_selection_open_v1(array $s,string $kind,mixed $token): array
{
    if(!is_string($token)||strlen($token)>12000||strlen($token)%2||!preg_match('/\A[a-f0-9]+\z/D',$token))throw new RuntimeException('Choose an email from the current picker.',422);
    $saved=json_decode(ai_decrypt_secret(hex2bin($token)),true,16);
    if(!is_array($saved)||($saved['version']??null)!=='production-email-v1'||($saved['owner']??null)!==$s['actor']
        ||($saved['production']??null)!==$s['production']['id']||($saved['production_revision']??null)!==(int)$s['production']['revision']
        ||($saved['kind']??null)!==$kind||!is_array($saved['data']??null)||!is_int($saved['expires']??null)||$saved['expires']<=time()||$saved['expires']>time()+900)
        throw new RuntimeException('This email selection changed or expired. Select the email again.',409);
    return $saved['data'];
}
function vp3_desk_email_connection_v1(PDO $pdo,int $actor,int $id,?array $source=null): array
{
    if(!agent_connection_gmail_enabled_v1())throw new RuntimeException('Gmail is paused for this installation.',403);
    $lock=vp3_phone_transaction_active_v1($pdo)&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $c=agent_connections_require_grant_v1($pdo,$actor,$id,'read',$source['grant']??null,$lock);
    if($source!==null&&($c['client_fingerprint']!==($source['fingerprint']??null)||$c['account_email']!==($source['account']??null)))
        throw new RuntimeException('The connected inbox changed. Select the email again.',409);
    return $c;
}
function vp3_desk_email_origin_v1(array $c,array $m): array
{
    return ['connection'=>(int)$c['id'],'grant'=>$c['authorization_key'],'fingerprint'=>$c['client_fingerprint'],'account'=>$c['account_email'],
        'message'=>$m['message_id'],'thread'=>$m['thread_id'],'metadata_hash'=>gmail_email_capture_hash_v1(vp3_desk_email_metadata_v1($m))];
}
function vp3_desk_email_picker_access_v1(PDO $pdo,int $actor,array $c,?callable $http): string
{
    return vp3_desk_email_access_v1($pdo,['source_owner_id'=>$actor,'source_grant'=>$c['authorization_key'],
        'payload_json'=>json_encode(['connection_id'=>(int)$c['id']],JSON_THROW_ON_ERROR)],$http);
}
function vp3_desk_email_fields_v1(array $in,array $fields): void
{if(array_diff(array_keys($in),$fields))throw new RuntimeException('Unsupported production email fields.',422);}

/** No provider I/O: only active productions owned by this account and their native stories. */
function vp3_desk_email_destinations_v1(PDO $pdo,int $actor,array $in,callable $authority): array
{
    vp3_desk_email_fields_v1($in,['production_id','after']);
    return vp3_desk_transaction_v1($pdo,static function()use($pdo,$actor,$in,$authority):array{
        $authority();vp3_desk_user_v1($pdo,$actor);$after=$in['after']??'';if($after!=='')vp3_desk_id_v1($after);
        if(isset($in['production_id'])){
            $s=vp3_desk_email_active_v1($pdo,$actor,vp3_desk_id_v1($in['production_id']),$authority);
            $rows=vp3_desk_q_v1($pdo,'SELECT id,title FROM vp3_production_stories_v1 WHERE production_id=? AND owner_user_id=? AND id>? ORDER BY id LIMIT 31',[$s['production']['id'],$actor,$after])->fetchAll(PDO::FETCH_ASSOC);
            $key='stories';
        }else{
            $rows=vp3_desk_q_v1($pdo,"SELECT id,title FROM vp3_productions_v1 WHERE owner_user_id=? AND state='active' AND id>? ORDER BY id LIMIT 31",[$actor,$after])->fetchAll(PDO::FETCH_ASSOC);$key='productions';
        }
        $more=count($rows)>30;$rows=array_slice($rows,0,30);return ['ok'=>true,$key=>$rows,'next'=>$more?end($rows)['id']:''];
    });
}
/** Metadata-only search is explicit and never called by an ordinary desk read. */
function vp3_desk_email_picker_v1(PDO $pdo,int $actor,array $in,callable $authority,?callable $http=null): array
{
    vp3_desk_email_fields_v1($in,['production_id','connection_id','query','cursor']);
    $pid=vp3_desk_id_v1($in['production_id']??null);$cid=vp3_desk_int_v1($in['connection_id']??null,1);
    $query=$in['query']??'';if(!is_string($query)||mb_strlen($query)>500||preg_match('/[\x00-\x1f\x7f]/',$query))throw new RuntimeException('Use an email search up to 500 characters.',422);$query=trim($query);
    $p=vp3_desk_transaction_v1($pdo,static function()use($pdo,$actor,$pid,$cid,$query,$in,$authority):array{
        $s=vp3_desk_email_active_v1($pdo,$actor,$pid,$authority);$c=vp3_desk_email_connection_v1($pdo,$actor,$cid);$page='';
        if(($in['cursor']??'')!==''){
            $v=vp3_desk_email_selection_open_v1($s,'page',$in['cursor']);
            if(($v['query']??null)!==$query||($v['connection']??null)!==$cid||!is_string($v['page']??null)||strlen($v['page'])>2000)throw new RuntimeException('Restart this email search.',409);
            vp3_desk_email_connection_v1($pdo,$actor,$cid,$v);$page=$v['page'];
        }
        return ['scope'=>$s,'connection'=>$c,'page'=>$page];
    });
    $access=vp3_desk_email_picker_access_v1($pdo,$actor,$p['connection'],$http);
    $params=['q'=>'-in:sent -in:drafts -in:spam -in:trash'.($query!==''?' ('.$query.')':''),'maxResults'=>10];
    if($p['page']!=='')$params['pageToken']=$p['page'];
    $listed=agent_connection_gmail_api_v1($access,'/messages?'.http_build_query($params,'','&',PHP_QUERY_RFC3986),null,$http);$items=[];$seen=[];$partial=false;
    foreach(array_slice((array)($listed['messages']??[]),0,10)as$row){
        $id=agent_connection_gmail_id_v1($row['id']??'');if($id===''||isset($seen[$id])){$partial=true;continue;}$seen[$id]=true;
        try{$m=agent_connection_gmail_message_v1(agent_connection_gmail_get_v1($access,$id,false,$http));
            if(!vp3_desk_email_incoming_v1($m)){$partial=true;continue;}$items[]=$m;
        }catch(AgentConnectionGmailExceptionV1 $e){if($e->getCode()!==404)throw $e;$partial=true;}
    }
    $next=$listed['nextPageToken']??'';if(!is_string($next)||strlen($next)>2000)throw new RuntimeException('Gmail returned an invalid result page.',502);
    return vp3_desk_transaction_v1($pdo,static function()use($pdo,$actor,$pid,$cid,$query,$p,$items,$next,$partial,$authority):array{
        $s=vp3_desk_email_active_v1($pdo,$actor,$pid,$authority);
        if((int)$s['production']['revision']!==(int)$p['scope']['production']['revision'])throw new RuntimeException('The production changed during this search. Search again.',409);
        $c=vp3_desk_email_connection_v1($pdo,$actor,$cid,['grant'=>$p['connection']['authorization_key'],'fingerprint'=>$p['connection']['client_fingerprint'],'account'=>$p['connection']['account_email']]);$out=[];
        foreach($items as$m)$out[]=vp3_desk_email_metadata_v1($m)+['ref'=>vp3_desk_email_selection_v1($s,'candidate',vp3_desk_email_origin_v1($c,$m))];
        return ['ok'=>true,'items'=>$out,'partial'=>$partial,'next'=>$next===''?'':vp3_desk_email_selection_v1($s,'page',
            ['connection'=>$cid,'grant'=>$c['authorization_key'],'fingerprint'=>$c['client_fingerprint'],'account'=>$c['account_email'],'query'=>$query,'page'=>$next])];
    });
}
function vp3_desk_email_selected_mail_v1(PDO $pdo,int $actor,array $source,array $c,?callable $http): array
{
    $access=vp3_desk_email_picker_access_v1($pdo,$actor,$c,$http);
    $raw=agent_connection_gmail_get_v1($access,$source['message'],true,$http);$m=agent_connection_gmail_read_message_v1($raw);
    if(!vp3_desk_email_incoming_v1($m)||$m['thread_id']!==$source['thread']
        ||isset($source['metadata_hash'])&&!hash_equals($source['metadata_hash'],gmail_email_capture_hash_v1(vp3_desk_email_metadata_v1($m)))
        ||isset($source['revision'])&&!hash_equals($source['revision'],gmail_email_capture_mail_hash_v1($m)))
        throw new RuntimeException('The selected incoming email changed. Open it again before adding it.',409);
    return $m;
}
function vp3_desk_email_preview_v1(PDO $pdo,int $actor,array $in,callable $authority,?callable $http=null): array
{
    vp3_desk_email_fields_v1($in,['production_id','ref']);$pid=vp3_desk_id_v1($in['production_id']??null);
    $p=vp3_desk_transaction_v1($pdo,static function()use($pdo,$actor,$pid,$in,$authority):array{
        $s=vp3_desk_email_active_v1($pdo,$actor,$pid,$authority);$v=vp3_desk_email_selection_open_v1($s,'candidate',$in['ref']??null);
        return ['source'=>$v,'connection'=>vp3_desk_email_connection_v1($pdo,$actor,$v['connection'],$v)];
    });
    $m=vp3_desk_email_selected_mail_v1($pdo,$actor,$p['source'],$p['connection'],$http);
    return vp3_desk_transaction_v1($pdo,static function()use($pdo,$actor,$pid,$in,$m,$authority):array{
        $s=vp3_desk_email_active_v1($pdo,$actor,$pid,$authority);$v=vp3_desk_email_selection_open_v1($s,'candidate',$in['ref']);
        vp3_desk_email_connection_v1($pdo,$actor,$v['connection'],$v);$v['revision']=gmail_email_capture_mail_hash_v1($m);
        return ['ok'=>true,'message'=>array_intersect_key($m,array_flip(['subject','from','to','body','received_at_ms'])),
            'ref'=>vp3_desk_email_selection_v1($s,'ready',$v)];
    });
}
function vp3_desk_email_story_v1(PDO $pdo,array $s,mixed $story): ?array
{
    if($story===null)return null;vp3_desk_id_v1($story);
    $r=vp3_desk_q_v1($pdo,'SELECT id,title FROM vp3_production_stories_v1 WHERE id=? AND production_id=? AND owner_user_id=?',[$story,$s['production']['id'],$s['actor']])->fetch(PDO::FETCH_ASSOC);
    if(!$r)throw new RuntimeException('Choose a current story in this production.',409);return $r;
}
function vp3_desk_email_existing_v1(PDO $pdo,array $s,array $source): ?array
{
    $rows=vp3_desk_q_v1($pdo,"SELECT * FROM vp3_desk_nodes_v1 WHERE production_id=? AND source_owner_id=? AND kind='email' AND source_grant=? AND source_id=? ORDER BY deleted,created_epoch,id",[$s['production']['id'],$s['actor'],$source['grant'],$source['message']])->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as$n)if((int)(json_decode($n['payload_json'],true)['connection_id']??0)===$source['connection'])return $n;return null;
}
/** A nonce receipt and the production lock cover retries, concurrent saves and duplicate references. */
function vp3_desk_email_attach_v1(PDO $pdo,int $actor,array $in,callable $authority,?callable $http=null): array
{
    vp3_desk_email_fields_v1($in,['production_id','selection_ref','reader_source','operation_id','shared','story_id']);
    $pid=vp3_desk_id_v1($in['production_id']??null);$op=vp3_desk_id_v1($in['operation_id']??null);$shared=vp3_desk_bool_v1($in['shared']??null);
    if(isset($in['selection_ref'])===isset($in['reader_source']))throw new RuntimeException('Choose exactly one current email selection.',422);
    $signature=gmail_email_capture_hash_v1($in);
    $prepare=static function(bool $lock=false)use($pdo,$actor,$pid,$in,$authority,$op,$signature):array{
        $s=vp3_desk_email_active_v1($pdo,$actor,$pid,$authority,$lock);
        if(isset($in['reader_source'])){
            if(!is_string($in['reader_source']))throw new RuntimeException('Reopen the selected email.',422);
            try{$v=gmail_email_capture_source_open_v1(['id'=>$actor],$in['reader_source']);}
            catch(DomainException $e){throw new RuntimeException('This email selection changed or expired. Reopen the email.',(int)$e->getCode(),$e);}
            unset($v['contract'],$v['owner'],$v['expires']);
        }else $v=vp3_desk_email_selection_open_v1($s,'ready',$in['selection_ref']);
        $c=vp3_desk_email_connection_v1($pdo,$actor,$v['connection'],$v);$story=vp3_desk_email_story_v1($pdo,$s,$in['story_id']??null);
        $r=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_operations_v1 WHERE user_id=? AND operation_id=?',[$actor,$op])->fetch(PDO::FETCH_ASSOC);
        if($r){if($r['production_id']!==$pid||!hash_equals($r['signature'],$signature))throw new RuntimeException('This saved email action has different contents.',409);
            $saved=json_decode($r['result_json'],true,16,JSON_THROW_ON_ERROR);$n=vp3_desk_row_v1($pdo,$s,'nodes',$saved['id']);
            if((int)$n['deleted'])throw new RuntimeException('This email was removed. Restore it from Removed contributions.',409);
            $changed=(bool)$saved['shared']!==(bool)$n['shared']||$saved['folder_id']!==$n['folder_id'];
            return ['done'=>['ok'=>true,'replayed'=>true,'id'=>$n['id'],'already_added'=>$changed||$saved['already_added'],
                'shared'=>(bool)$n['shared'],'folder_id'=>$n['folder_id']]];}
        return ['scope'=>$s,'source'=>$v,'connection'=>$c,'story'=>$story];
    };
    $p=vp3_desk_transaction_v1($pdo,static fn()=>$prepare(true));if(isset($p['done']))return $p['done'];
    $m=vp3_desk_email_selected_mail_v1($pdo,$actor,$p['source'],$p['connection'],$http);
    $original=$p;
    return vp3_desk_transaction_v1($pdo,static function()use($pdo,$actor,$pid,$op,$shared,$signature,$prepare,$m,$original):array{
        $p=$prepare(true);if(isset($p['done']))return $p['done'];$s=$p['scope'];
        if((int)$s['production']['revision']!==(int)$original['scope']['production']['revision'])throw new RuntimeException('The production changed while adding this email. Select it again.',409);
        $source=$p['source'];$existing=vp3_desk_email_existing_v1($pdo,$s,$source);
        if($existing){if((int)$existing['deleted'])throw new RuntimeException('This email was removed. Restore it from Removed contributions.',409);
            $result=['id'=>$existing['id'],'already_added'=>true,'shared'=>(bool)$existing['shared'],'folder_id'=>$existing['folder_id']];
        }else{
            $parent=null;
            if($p['story']){
                $parents=vp3_desk_q_v1($pdo,"SELECT * FROM vp3_desk_nodes_v1 WHERE production_id=? AND kind='story' AND source_id=? AND deleted=0 ORDER BY created_epoch,id",[$pid,$p['story']['id']])->fetchAll(PDO::FETCH_ASSOC);
                foreach($parents as$n)if(vp3_desk_node_visible_v1($pdo,$s,$n)){$parent=$n['id'];break;}
                if($parent===null){$parent=substr(hash('sha256','production-email-story:'.$pid.':'.$p['story']['id']),0,32);
                    if(vp3_desk_q_v1($pdo,'SELECT id FROM vp3_desk_nodes_v1 WHERE id=?',[$parent])->fetchColumn())throw new RuntimeException('Restore the story card before assigning this email.',409);
                    // Selecting an email never grants access to the rest of a native story.
                    vp3_desk_insert_node_v1($pdo,$s,['id'=>$parent,'kind'=>'story','source_id'=>$p['story']['id'],'source_owner_id'=>$actor,'source_grant'=>'','title'=>'','note'=>'','payload'=>[],'shared'=>false,'folder_id'=>null]);}
            }
            $id=substr(hash('sha256','production-email:'.$pid.':'.$source['connection'].':'.$source['grant'].':'.$source['message']),0,32);
            $metadata=ai_encrypt_secret(json_encode(vp3_desk_email_metadata_v1($m),JSON_THROW_ON_ERROR));if($metadata==='')throw new RuntimeException('Email metadata encryption is unavailable.',503);
            vp3_desk_insert_node_v1($pdo,$s,['id'=>$id,'kind'=>'email','source_id'=>$source['message'],'source_owner_id'=>$actor,'source_grant'=>$source['grant'],'title'=>'','note'=>'',
                'payload'=>['connection_id'=>$source['connection'],'metadata_enc'=>$metadata],'shared'=>$shared,'folder_id'=>$parent]);
            $result=['id'=>$id,'already_added'=>false,'shared'=>$shared,'folder_id'=>$parent];
        }
        vp3_desk_q_v1($pdo,'INSERT INTO vp3_desk_operations_v1(user_id,operation_id,production_id,signature,result_json,created_epoch) VALUES(?,?,?,?,?,?)',[$actor,$op,$pid,$signature,json_encode($result,JSON_THROW_ON_ERROR),time()]);
        return ['ok'=>true]+$result;
    });
}
