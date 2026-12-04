<?php
declare(strict_types=1);
require_once __DIR__.'/agent-connections-v1.php';
require_once __DIR__.'/production-desk-email-picker-v1.php';

/** The account owner alone binds an email reference to the current native grant. */
function vp3_desk_email_reference_v1(PDO $pdo, int $owner, mixed $ref): array
{
    if (!is_string($ref)||!preg_match('/\A([1-9][0-9]{0,14}):([A-Za-z0-9_-]{1,150})\z/D',$ref,$m))
        throw new RuntimeException('Choose a connected Gmail account and message ID.',422);
    $c=agent_connections_require_grant_v1($pdo,$owner,(int)$m[1],'read',null,false);
    return ['source_id'=>$m[2],'grant'=>$c['authorization_key'],'payload'=>['connection_id'=>(int)$c['id']]];
}
function vp3_desk_email_grant_v1(PDO $pdo, array $n): array
{
    if (!agent_connection_gmail_enabled_v1()) throw new RuntimeException('Gmail is paused for this installation.',403);
    $p=json_decode($n['payload_json'],true,512,JSON_THROW_ON_ERROR);
    return agent_connections_require_grant_v1($pdo,(int)$n['source_owner_id'],(int)($p['connection_id']??0),'read',$n['source_grant'],vp3_phone_transaction_active_v1($pdo)&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql');
}
function vp3_desk_filter_config_v1(array $n): array
{
    $p=json_decode($n['payload_json'],true,512,JSON_THROW_ON_ERROR);
    $clear=ai_decrypt_secret($p['config_enc']??'');
    if ($clear==='') throw new RuntimeException('Email filter configuration is unavailable.',503);
    return json_decode($clear,true,512,JSON_THROW_ON_ERROR);
}
function vp3_desk_filter_input_v1(array $in): array
{
    $addresses=$in['addresses']??null;
    if (!is_array($addresses)||!array_is_list($addresses)||!$addresses||count($addresses)>20) throw new RuntimeException('Choose 1 to 20 exact email addresses.',422);
    $clean=[];
    foreach ($addresses as $address) {
        if (!is_string($address)||strlen($address)>254||!filter_var($address,FILTER_VALIDATE_EMAIL)||str_contains($address,'"')||preg_match('/[\s\\\\]/',$address))
            throw new RuntimeException('Enter bare, exact email addresses.',422);
        $clean[]=strtolower($address);
    }
    $direction=$in['direction']??'';
    if (!in_array($direction,['from','to_cc','any'],true)) throw new RuntimeException('Choose sender or recipient matching.',422);
    $subject=vp3_production_text_v1($in['subject']??'',120);$label=vp3_production_text_v1($in['label']??'',80);
    $after=$in['after_date']??'';$before=$in['before_date']??'';
    foreach ([$after,$before] as $date) if (!is_string($date)||($date!==''&&(!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D',$date,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]))))
        throw new RuntimeException('Use valid calendar dates for the UTC email range.',422);
    if ($after!==''&&$before!==''&&$after>=$before) throw new RuntimeException('The end date must follow the start date.',422);
    $out=['addresses'=>array_values(array_unique($clean)),'direction'=>$direction,'subject'=>$subject,'label'=>$label,'after_date'=>$after,'before_date'=>$before,
        'watch'=>vp3_desk_bool_v1($in['watch']??null),'share_matches'=>vp3_desk_bool_v1($in['share_matches']??null)];
    if (strlen(vp3_desk_filter_query_v1($out))>4000) throw new RuntimeException('Use fewer addresses in this email filter.',422);
    return $out;
}
function vp3_desk_filter_query_v1(array $c): string
{
    $quote=static fn($s)=>'"'.str_replace(['\\','"'],['\\\\','\\"'],$s).'"';
    $terms=[];
    foreach ($c['addresses'] as $a) {
        foreach (match($c['direction']){'from'=>['from'],'to_cc'=>['to','cc'],default=>['from','to','cc']} as $field) $terms[]=$field.':'.$quote($a);
    }
    $q='{'.implode(' ',$terms).'}';
    if ($c['subject']!=='') $q.=' subject:'.$quote($c['subject']);
    if ($c['label']!=='') $q.=' label:'.$quote($c['label']);
    if ($c['after_date']!=='') $q.=' after:'.(new DateTimeImmutable($c['after_date'],new DateTimeZone('UTC')))->getTimestamp();
    if ($c['before_date']!=='') $q.=' before:'.(new DateTimeImmutable($c['before_date'],new DateTimeZone('UTC')))->getTimestamp();
    return $q;
}
function vp3_desk_filter_save_v1(PDO $pdo, array $s, array $in): array
{
    vp3_desk_email_owner_v1($s);
    $id=vp3_desk_id_v1($in['id']??null);$connection=vp3_desk_int_v1($in['connection_id']??null,1);
    $c=agent_connections_require_grant_v1($pdo,$s['actor'],$connection,'read',null,false);
    $config=vp3_desk_filter_input_v1($in);$title=vp3_production_text_v1($in['title']??null,190,true);
    if($config['direction']!=='from')throw new RuntimeException('Production sender rules match incoming From addresses only.',422);
    $old=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_nodes_v1 WHERE id=?',[$id])->fetch(PDO::FETCH_ASSOC);
    if ($old&&($old['production_id']!==$s['production']['id']||(int)$old['contributor_id']!==$s['actor']||$old['kind']!=='email_filter'||(int)$old['deleted']))
        throw new RuntimeException('Only the filter contributor can change this email filter.',403);
    vp3_desk_revision_v1($old?:['revision'=>0],$in['expected_revision']??null);
    $payload=['connection_id'=>$connection,'config_enc'=>ai_encrypt_secret(json_encode($config,JSON_THROW_ON_ERROR))];
    if ($payload['config_enc']==='') throw new RuntimeException('Configure application encryption before saving filters.',503);
    if ($old) {
        vp3_desk_q_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET title=?,payload_json=?,source_grant=?,revision=revision+1,updated_epoch=? WHERE id=?',
            [$title,json_encode($payload,JSON_THROW_ON_ERROR),$c['authorization_key'],time(),$id]);
        vp3_desk_event_v1($pdo,$s,'email_filter_updated',$id);
    } else {
        vp3_desk_insert_node_v1($pdo,$s,['id'=>$id,'kind'=>'email_filter','source_id'=>$id,'source_owner_id'=>$s['actor'],'source_grant'=>$c['authorization_key'],
            'title'=>$title,'note'=>'','payload'=>$payload,'shared'=>false,'folder_id'=>null]);
    }
    vp3_desk_q_v1($pdo,'DELETE FROM vp3_desk_email_watch_v1 WHERE node_id=?',[$id]);
    vp3_desk_q_v1($pdo,'INSERT INTO vp3_desk_email_watch_v1(node_id,enabled,next_epoch,lease_id,lease_until) VALUES(?,?,?, ?,0)',[$id,(int)$config['watch'],time()+300,'']);
    // Turning off automatic sharing withdraws the references generated by this filter.
    if (!$config['share_matches']) {
        foreach (vp3_desk_q_v1($pdo,"SELECT id,payload_json FROM vp3_desk_nodes_v1 WHERE production_id=? AND contributor_id=? AND kind='email'",[$s['production']['id'],$s['actor']])->fetchAll(PDO::FETCH_ASSOC) as $n) {
            $p=json_decode($n['payload_json'],true);
            if (($p['filter_id']??'')===$id) vp3_desk_q_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET shared=0,revision=revision+1 WHERE id=?',[$n['id']]);
        }
    }
    return ['id'=>$id,'revision'=>(int)($old['revision']??0)+1];
}
function vp3_desk_email_result_v1(array $row): array
{
    $clear=$row['result_enc']!==''?ai_decrypt_secret($row['result_enc']):'';
    return $clear!==''?json_decode($clear,true,512,JSON_THROW_ON_ERROR):[];
}
/** Stopping a watch never requires a working provider or a renewed grant. */
function vp3_desk_filter_pause_v1(PDO $pdo,array $s,array $in): array
{
    $n=vp3_desk_row_v1($pdo,$s,'nodes',vp3_desk_id_v1($in['id']??null));
    if ($n['kind']!=='email_filter'||(int)$n['contributor_id']!==$s['actor']||(int)$n['deleted']) throw new RuntimeException('Only the filter owner can stop these checks.',403);
    vp3_desk_revision_v1($n,$in['expected_revision']??null);$config=vp3_desk_filter_config_v1($n);$config['watch']=false;
    $payload=json_decode($n['payload_json'],true,512,JSON_THROW_ON_ERROR);$payload['config_enc']=ai_encrypt_secret(json_encode($config,JSON_THROW_ON_ERROR));
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET payload_json=?,revision=revision+1,updated_epoch=? WHERE id=?',[json_encode($payload,JSON_THROW_ON_ERROR),time(),$n['id']]);
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_email_watch_v1 SET enabled=0,lease_id=?,lease_until=0 WHERE node_id=?',['',$n['id']]);
    vp3_desk_event_v1($pdo,$s,'email_filter_paused',$n['id']);return ['id'=>$n['id'],'revision'=>(int)$n['revision']+1];
}
function vp3_desk_filter_view_v1(PDO $pdo, array $n): array
{
    $config=vp3_desk_filter_config_v1($n);
    $enabled=vp3_desk_q_v1($pdo,'SELECT enabled FROM vp3_desk_email_watch_v1 WHERE node_id=?',[$n['id']])->fetchColumn();
    $config['watch']=(bool)$enabled&&$config['watch'];
    $rows=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_email_checks_v1 WHERE node_id=? ORDER BY check_number DESC,id DESC LIMIT 20',[$n['id']])->fetchAll(PDO::FETCH_ASSOC);
    $history=[];$latest=[];$more=false;
    foreach ($rows as $i=>$r) {
        $result=vp3_desk_email_result_v1($r);
        $current=(int)$r['node_revision']===(int)$n['revision'];
        $history[]=['id'=>$r['id'],'state'=>$r['state']==='running'&&(int)$r['created_epoch']<time()-120?'interrupted':$r['state'],
            'reason'=>$r['reason'],'created_epoch'=>(int)$r['created_epoch'],'finished_epoch'=>(int)$r['finished_epoch'],
            'count'=>count($result),'current'=>$current];
        if ($i===0&&$r['state']==='complete'&&$current) {$latest=$result;$more=$r['next_page_enc']!=='';}
    }
    return ['connection_id'=>(int)json_decode($n['payload_json'],true)['connection_id'],'config'=>$config,
        'history'=>$history,'results'=>$latest,'more'=>$more,'check_id'=>$rows[0]['id']??''];
}
function vp3_desk_email_cached_v1(PDO $pdo, array $n): ?array
{
    $p=json_decode($n['payload_json'],true);
    if(!empty($p['metadata_enc'])){
        $clear=ai_decrypt_secret($p['metadata_enc']);return $clear!==''?json_decode($clear,true,16,JSON_THROW_ON_ERROR):null;
    }
    if (empty($p['cache_check'])) return null;
    $r=vp3_desk_q_v1($pdo,"SELECT * FROM vp3_desk_email_checks_v1 WHERE id=? AND owner_user_id=? AND state='complete'",[$p['cache_check'],(int)$n['source_owner_id']])->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    foreach (vp3_desk_email_result_v1($r) as $m) if ($m['message_id']===$n['source_id']) return $m+['checked_epoch'=>(int)$r['finished_epoch']];
    return null;
}
function vp3_desk_mailboxes_v1(string $header): array
{
    $out=[];$token='';$address='';$quote=false;$escape=false;$comment=0;$angle=false;$seen=false;$closed=false;
    $flush=static function()use(&$out,&$token,&$address,&$seen,&$closed):void{
        $candidate=trim($seen?$address:$token);
        if($candidate!==''&&filter_var($candidate,FILTER_VALIDATE_EMAIL))$out[]=strtolower($candidate);
        $token=$address='';$seen=$closed=false;
    };
    for($i=0,$length=strlen($header);$i<$length;$i++){
        $c=$header[$i];
        if($escape){if(!$comment){if($angle)$address.=$c;else $token.=$c;}$escape=false;continue;}
        if($c==='\\'&&($quote||$comment)){$escape=true;continue;}
        if($comment){if($c==='('){if(++$comment>12)return [];}elseif($c===')')$comment--;continue;}
        if(!$quote&&$c==='('){$comment=1;continue;}
        if($c==='"'){$quote=!$quote;if($angle)$address.=$c;else $token.=$c;continue;}
        if(!$quote){
            if($c==='<'){if($angle||$seen||$closed)return [];$angle=$seen=true;continue;}
            if($c==='>'){if(!$angle)return [];$angle=false;$closed=true;continue;}
            if(!$angle&&($c===','||$c===';')){$flush();continue;}
            if(!$angle&&$c===':'){if($seen||str_contains($token,'@'))return [];$token='';continue;}
            if($closed&&!ctype_space($c))return [];
        }
        if($angle)$address.=$c;else $token.=$c;
    }
    if($quote||$escape||$comment||$angle)return [];
    $flush();return array_values(array_unique($out));
}
/** Search terms are a provider prefilter. Exact addresses are verified again from headers. */
function vp3_desk_filter_match_v1(array $c, array $m, string $cc): bool
{
    $header=match($c['direction']){'from'=>$m['from'],'to_cc'=>$m['to'].','.$cc,default=>$m['from'].','.$m['to'].','.$cc};
    if (!array_intersect($c['addresses'],vp3_desk_mailboxes_v1($header))) return false;
    if ($c['subject']!==''&&mb_stripos($m['subject'],$c['subject'])===false) return false;
    $seconds=(int)floor($m['received_at_ms']/1000);
    if ($c['after_date']!==''&&$seconds<(new DateTimeImmutable($c['after_date'],new DateTimeZone('UTC')))->getTimestamp()) return false;
    if ($c['before_date']!==''&&$seconds>=(new DateTimeImmutable($c['before_date'],new DateTimeZone('UTC')))->getTimestamp()) return false;
    return true;
}
function vp3_desk_email_access_v1(PDO $pdo, array $n, ?callable $http): string
{
    $result=vp3_desk_transaction_v1($pdo,static function() use($pdo,$n,$http): array {
        vp3_phone_agent_workspace_user_v1($pdo,(int)$n['source_owner_id'],true);
        $p=json_decode($n['payload_json'],true,512,JSON_THROW_ON_ERROR);
        $r=agent_connections_require_grant_v1($pdo,(int)$n['source_owner_id'],(int)$p['connection_id'],'read',$n['source_grant'],$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql');
        return ['token'=>agent_connections_token_v1($pdo,$r,$http)];
    });
    return $result['token'];
}
/** Provider work is outside the desk transaction; finalize fences config/grant/team changes. */
function vp3_desk_email_check_v1(PDO $pdo, int $actor, array $in, callable $authority, ?callable $http=null, bool $background=false): array
{
    if (array_diff(array_keys($in),['production_id','id','check_id','previous_check'])) throw new RuntimeException('Unsupported email check fields.',422);
    $id=vp3_desk_id_v1($in['id']??null);$check=vp3_desk_id_v1($in['check_id']??null);$pid=vp3_desk_id_v1($in['production_id']??null);
    $prepared=vp3_desk_transaction_v1($pdo,static function() use($pdo,$actor,$id,$check,$pid,$in,$authority,$background): array {
        $authority();$s=vp3_desk_scope_v1($pdo,$actor,$pid,true);vp3_desk_email_owner_v1($s);
        $n=vp3_desk_row_v1($pdo,$s,'nodes',$id);
        if (!$s['write']||(int)$n['contributor_id']!==$actor||$n['kind']!=='email_filter'||(int)$n['deleted']||$s['production']['state']!=='active')
            throw new RuntimeException('Only the filter owner can check an active email filter.',403);
        $config=vp3_desk_filter_config_v1($n);vp3_desk_email_grant_v1($pdo,$n);
        if($config['direction']!=='from')throw new RuntimeException('Review this legacy rule and choose incoming From addresses before checking it.',409);
        $stamp=null;
        if ($background) {
            require_once __DIR__.'/agent-specialist-runtime-v1.php';
            $stamp=vp3_specialist_runtime_stamp_v1(vp3_specialist_runtime_assert_v1($pdo,vp3_desk_user_v1($pdo,$actor),'gmail',true));
        }
        $requestHash=hash('sha256',json_encode([$pid,$id,$in['previous_check']??''],JSON_THROW_ON_ERROR));
        $existing=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_email_checks_v1 WHERE id=?',[$check])->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            if ($existing['node_id']!==$id||(int)$existing['owner_user_id']!==$actor) throw new RuntimeException('Email check identity changed.',409);
            if (!hash_equals($existing['request_hash'],$requestHash)) throw new RuntimeException('This email check has a different page.',409);
            if ((int)$existing['node_revision']!==(int)$n['revision']) throw new RuntimeException('The filter changed. Start a fresh check.',409);
            if ($existing['state']!=='running') return ['done'=>true,'check_id'=>$check,'state'=>$existing['state'],'reason'=>$existing['reason']];
            if ((int)$existing['created_epoch']>time()-120) throw new RuntimeException('This check is still running. Refresh its result history.',409);
            vp3_desk_q_v1($pdo,'UPDATE vp3_desk_email_checks_v1 SET state=?,reason=?,finished_epoch=? WHERE id=?',['interrupted','check_interrupted',time(),$check]);
            return ['done'=>true,'check_id'=>$check,'state'=>'interrupted','reason'=>'check_interrupted'];
        }
        $w=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_email_watch_v1 WHERE node_id=?',[$id])->fetch(PDO::FETCH_ASSOC);
        if ($w&&(int)$w['lease_until']>time()) throw new RuntimeException('An email check is already running.',409);
        if ($background&&(!$w||!(int)$w['enabled']||!$config['watch'])) throw new RuntimeException('Automatic email checks are disabled.',403);
        $page='';
        if (!empty($in['previous_check'])) {
            $prior=vp3_desk_q_v1($pdo,"SELECT * FROM vp3_desk_email_checks_v1 WHERE id=? AND node_id=? AND state='complete'",[vp3_desk_id_v1($in['previous_check']),$id])->fetch(PDO::FETCH_ASSOC);
            if (!$prior||(int)$prior['node_revision']!==(int)$n['revision']||$prior['next_page_enc']==='') throw new RuntimeException('This email result page expired. Check again.',409);
            $page=ai_decrypt_secret($prior['next_page_enc']);
            if ($page==='') throw new RuntimeException('Email continuation could not be read.',503);
        }
        $number=1+(int)vp3_desk_q_v1($pdo,'SELECT MAX(check_number) FROM vp3_desk_email_checks_v1 WHERE node_id=?',[$id])->fetchColumn();
        vp3_desk_q_v1($pdo,"INSERT INTO vp3_desk_email_checks_v1(id,node_id,owner_user_id,node_revision,check_number,request_hash,state,reason,result_enc,next_page_enc,created_epoch,finished_epoch) VALUES(?,?,?,?,?,?,'running','','','',?,0)",[$check,$id,$actor,(int)$n['revision'],$number,$requestHash,time()]);
        vp3_desk_q_v1($pdo,'UPDATE vp3_desk_email_watch_v1 SET lease_id=?,lease_until=?,next_epoch=? WHERE node_id=?',[$check,time()+120,time()+300,$id]);
        return ['node'=>$n,'config'=>$config,'page'=>$page,'stamp'=>$stamp];
    });
    if (isset($prepared['done'])) return ['ok'=>true,'replayed'=>true]+$prepared;
    $n=$prepared['node'];$config=$prepared['config'];$messages=[];$next='';$reason='';
    try {
        $access=vp3_desk_email_access_v1($pdo,$n,$http);
        $params=['q'=>'-in:sent -in:drafts -in:spam -in:trash '.vp3_desk_filter_query_v1($config),'maxResults'=>25];
        if ($prepared['page']!=='') $params['pageToken']=$prepared['page'];
        $listed=agent_connection_gmail_api_v1($access,'/messages?'.http_build_query($params,'','&',PHP_QUERY_RFC3986),null,$http);
        $next=$listed['nextPageToken']??'';
        if (!is_string($next)||strlen($next)>2000) throw new RuntimeException('Invalid email result page.',502);
        foreach (array_slice((array)($listed['messages']??[]),0,25) as $row) {
            $mid=agent_connection_gmail_id_v1($row['id']??'');if ($mid==='') continue;
            try {
                $raw=agent_connection_gmail_api_v1($access,'/messages/'.rawurlencode($mid).'?'.agent_connection_gmail_metadata_query_v1().'&metadataHeaders=Cc',null,$http);
                if (($raw['id']??'')!==$mid) throw new RuntimeException('Wrong email source.',502);
                $m=agent_connection_gmail_message_v1($raw);if(!vp3_desk_email_incoming_v1($m))continue;$headers=['from'=>'','to'=>'','cc'=>''];
                foreach ($raw['payload']['headers']??[] as $h) {
                    $name=strtolower((string)($h['name']??''));
                    if(array_key_exists($name,$headers)&&is_string($h['value']??null))$headers[$name].=($headers[$name]!==''?',':'').$h['value'];
                }
                // Match full headers; native presentation remains bounded to its existing preview limits.
                $match=array_replace($m,['from'=>$headers['from'],'to'=>$headers['to']]);
                if (vp3_desk_filter_match_v1($config,$match,$headers['cc'])) $messages[]=['message_id'=>$m['message_id'],'thread_id'=>$m['thread_id'],'subject'=>$m['subject'],'from'=>$m['from'],'to'=>$m['to'],'received_at_ms'=>$m['received_at_ms'],'snippet'=>$m['snippet']];
            } catch (AgentConnectionGmailExceptionV1 $e) { if ($e->getCode()!==404) throw $e; }
        }
    } catch (Throwable $e) {
        $reason=in_array((int)$e->getCode(),[401,403],true)?'gmail_access_denied':'gmail_provider_unavailable';
    }
    return vp3_desk_transaction_v1($pdo,static function() use($pdo,$actor,$pid,$id,$check,$n,$messages,$next,$reason,$config,$authority,$background,$prepared): array {
        $valid=true;$s=null;
        try {
            $authority();$s=vp3_desk_scope_v1($pdo,$actor,$pid,true);vp3_desk_email_owner_v1($s);$current=vp3_desk_row_v1($pdo,$s,'nodes',$id);
            vp3_desk_email_grant_v1($pdo,$current);
            if ($background) vp3_specialist_runtime_assert_v1($pdo,vp3_desk_user_v1($pdo,$actor),'gmail',true,$prepared['stamp']);
            $w=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_email_watch_v1 WHERE node_id=?',[$id])->fetch(PDO::FETCH_ASSOC);
            if ((int)$current['revision']!==(int)$n['revision']||(int)$current['deleted']||$s['production']['state']!=='active'||($w['lease_id']??'')!==$check) $valid=false;
        } catch (RuntimeException) { $valid=false; }
        $state=$valid&&$reason===''?'complete':'failed';$finalReason=$valid?$reason:'filter_or_permission_changed';
        $enc=$state==='complete'?ai_encrypt_secret(json_encode($messages,JSON_THROW_ON_ERROR)):'';
        if ($state==='complete'&&$enc==='') throw new RuntimeException('Email results could not be encrypted.',503);
        vp3_desk_q_v1($pdo,'UPDATE vp3_desk_email_checks_v1 SET state=?,reason=?,result_enc=?,next_page_enc=?,finished_epoch=? WHERE id=?',
            [$state,$finalReason,$enc,$state==='complete'&&$next!==''?ai_encrypt_secret($next):'',time(),$check]);
        vp3_desk_q_v1($pdo,'UPDATE vp3_desk_email_watch_v1 SET lease_id=?,lease_until=0 WHERE node_id=? AND lease_id=?',['',$id,$check]);
        if ($state==='complete'&&$config['share_matches']) {
            foreach ($messages as $m) {
                if(vp3_desk_email_existing_v1($pdo,$s,['grant'=>$n['source_grant'],'message'=>$m['message_id'],'connection'=>(int)json_decode($n['payload_json'],true)['connection_id']]))continue;
                $nid=substr(hash('sha256','desk-email:'.$id.':'.$n['source_grant'].':'.$m['message_id']),0,32);
                if (vp3_desk_q_v1($pdo,'SELECT id FROM vp3_desk_nodes_v1 WHERE id=?',[$nid])->fetchColumn()) continue;
                if ((int)vp3_desk_q_v1($pdo,'SELECT COUNT(*) FROM vp3_desk_nodes_v1 WHERE production_id=? AND deleted=0',[$pid])->fetchColumn()>=500) {
                    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_email_checks_v1 SET reason=? WHERE id=?',['desk_capacity_reached',$check]);break;
                }
                vp3_desk_insert_node_v1($pdo,$s,['id'=>$nid,'kind'=>'email','source_id'=>$m['message_id'],'source_owner_id'=>$actor,'source_grant'=>$n['source_grant'],
                    'title'=>'','note'=>'','payload'=>['connection_id'=>json_decode($n['payload_json'],true)['connection_id'],'filter_id'=>$id,'cache_check'=>$check],'shared'=>true,'folder_id'=>null]);
            }
        }
        return ['ok'=>true,'check_id'=>$check,'state'=>$state,'reason'=>$finalReason,'count'=>$state==='complete'?count($messages):0];
    });
}
/** Full text is fetched only on explicit open, then reauthorized after provider I/O. */
function vp3_desk_email_read_v1(PDO $pdo, int $actor, array $in, callable $authority, ?callable $http=null): array
{
    if (array_diff(array_keys($in),['production_id','id'])) throw new RuntimeException('Unsupported email preview fields.',422);
    $pid=vp3_desk_id_v1($in['production_id']??null);$id=vp3_desk_id_v1($in['id']??null);
    $prepared=vp3_desk_transaction_v1($pdo,static function() use($pdo,$actor,$pid,$id,$authority): array {
        $authority();$s=vp3_desk_scope_v1($pdo,$actor,$pid);$n=vp3_desk_row_v1($pdo,$s,'nodes',$id);
        if ($n['kind']!=='email'||(int)$n['source_owner_id']!==(int)$s['production']['owner_user_id']||!vp3_desk_node_visible_v1($pdo,$s,$n)) throw new RuntimeException('Email contribution unavailable.',404);
        vp3_desk_email_grant_v1($pdo,$n);return $n;
    });
    $access=vp3_desk_email_access_v1($pdo,$prepared,$http);
    $raw=agent_connection_gmail_get_v1($access,$prepared['source_id'],true,$http);
    $message=agent_connection_gmail_read_message_v1($raw);if(!vp3_desk_email_incoming_v1($message))throw new RuntimeException('This incoming email is no longer available for the production.',409);$attachments=[];
    $walk=static function(array $part,int $depth=0) use(&$walk,&$attachments): void {
        if ($depth>12||count($attachments)>=30) return;
        if (!empty($part['filename'])&&is_string($part['filename'])) $attachments[]=mb_substr($part['filename'],0,200);
        foreach ($part['parts']??[] as $child) if (is_array($child)) $walk($child,$depth+1);
    };$walk($raw['payload']??[]);
    return vp3_desk_transaction_v1($pdo,static function() use($pdo,$actor,$pid,$id,$authority,$prepared,$message,$attachments): array {
        $authority();$s=vp3_desk_scope_v1($pdo,$actor,$pid);$n=vp3_desk_row_v1($pdo,$s,'nodes',$id);
        if ((int)$n['revision']!==(int)$prepared['revision']||!vp3_desk_node_visible_v1($pdo,$s,$n)) throw new RuntimeException('Email sharing changed while opening the source.',409);
        vp3_desk_email_grant_v1($pdo,$n);
        return ['ok'=>true,'message'=>array_intersect_key($message,array_flip(['subject','from','to','body','received_at_ms','thread_id'])),'attachments'=>$attachments,
            'revision'=>(int)$n['revision'],'can_create_task'=>(int)$n['shared']&&$actor===(int)$s['production']['owner_user_id']
                &&$s['production']['state']==='active'&&vp3_desk_tasks_ready_v1($pdo)];
    });
}
/** Opt-in filters join the existing Cloud agent worker; no new cron is required. */
function vp3_desk_email_sweep_v1(PDO $pdo, int $limit=3, ?callable $http=null): array
{
    if (!vp3_desk_ready_v1($pdo)||!agent_connection_gmail_enabled_v1()) return ['checked'=>0,'failed'=>0];
    $rows=vp3_desk_q_v1($pdo,"SELECT n.id,n.production_id,n.contributor_id FROM vp3_desk_email_watch_v1 w JOIN vp3_desk_nodes_v1 n ON n.id=w.node_id
        JOIN vp3_productions_v1 p ON p.id=n.production_id
        WHERE w.enabled=1 AND w.next_epoch<=? AND w.lease_until<=? AND n.deleted=0 AND p.state='active' AND n.contributor_id=p.owner_user_id AND n.source_owner_id=p.owner_user_id ORDER BY w.next_epoch,w.node_id LIMIT ".max(1,min(10,$limit)),[time(),time()])->fetchAll(PDO::FETCH_ASSOC);
    $out=['checked'=>0,'failed'=>0];
    foreach ($rows as $r) {
        try {
            $node=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_nodes_v1 WHERE id=?',[$r['id']])->fetch(PDO::FETCH_ASSOC);
            if(!$node)continue;
            if(vp3_desk_filter_config_v1($node)['direction']!=='from'){
                vp3_desk_q_v1($pdo,'UPDATE vp3_desk_email_watch_v1 SET enabled=0 WHERE node_id=?',[$r['id']]);continue;
            }
            $v=vp3_desk_email_check_v1($pdo,(int)$r['contributor_id'],['production_id'=>$r['production_id'],'id'=>$r['id'],'check_id'=>bin2hex(random_bytes(16))],
                static fn()=>vp3_desk_user_v1($pdo,(int)$r['contributor_id']),$http,true);
            $out[$v['state']==='complete'?'checked':'failed']++;
        } catch (Throwable) {
            $out['failed']++;
            vp3_desk_q_v1($pdo,'UPDATE vp3_desk_email_watch_v1 SET next_epoch=? WHERE node_id=?',[time()+300,$r['id']]);
        }
    }
    return $out;
}
