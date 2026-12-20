<?php
declare(strict_types=1);

function vp3_gmail_push_server_v1(): array
{
    global $config;
    $settings = $config['connections']['gmail']['push'] ?? [];
    $values=[];
    foreach (['topic','subscription','audience','service_account'] as $key) {
        $values[$key] = trim((string)(getenv('VP3_GMAIL_PUSH_'.strtoupper($key)) ?: ($settings[$key] ?? '')));
    }
    return $values;
}

function vp3_gmail_push_validate_v1(array $input): ?array
{
    $values=[];
    foreach (['topic','subscription','audience','service_account'] as $key) {
        if (!is_string($input[$key]??null) || strlen($input[$key])>512) return null;
        $values[$key]=trim($input[$key]);
    }
    if (!preg_match('#^projects/([a-z0-9-]+)/topics/[A-Za-z][A-Za-z0-9._%~+\-]{2,254}$#D',$values['topic'],$match)
        || !preg_match('#^projects/([a-z0-9-]+)/subscriptions/[A-Za-z][A-Za-z0-9._%~+\-]{2,254}$#D',$values['subscription'],$sub)
        || $sub[1]!==$match[1]
        || !filter_var($values['audience'],FILTER_VALIDATE_URL) || !str_starts_with($values['audience'],'https://')
        || !filter_var($values['service_account'],FILTER_VALIDATE_EMAIL) || !str_ends_with($values['service_account'],'.gserviceaccount.com')) return null;
    return $values;
}

function vp3_gmail_push_endpoint_v1(string $callback): string
{
    $suffix='/connection-oauth.php';
    if (!str_ends_with($callback,$suffix) || !str_starts_with($callback,'https://')) return '';
    return substr($callback,0,-strlen($suffix)).'/api/gmail-push-v1.php';
}

/** Never combine a partial environment override with an admin-saved subscription. */
function vp3_gmail_push_config_v1(): ?array
{
    $server=vp3_gmail_push_server_v1();
    if (array_filter($server)) return vp3_gmail_push_validate_v1($server);
    if (!function_exists('setting')) return null;
    try {
        $saved=json_decode((string)setting('connections_gmail_push_v1',''),true,4);
        if (!is_array($saved) || ($saved['audience']??null)!==vp3_gmail_push_endpoint_v1(agent_connections_callback_v1())) return null;
        return vp3_gmail_push_validate_v1($saved);
    } catch (Throwable) { return null; }
}

/** Admin Connections supplies the verified callback. No private keys are accepted. */
function vp3_gmail_push_admin_v1(PDO $pdo,array $input,bool $clear):void
{
    if (!user_has_role('admin') || (function_exists('vp3_participant_scope_v1') && vp3_participant_scope_v1()!==null)) {
        throw new DomainException('Only an administrator can manage Gmail delivery.');
    }
    if (array_filter(vp3_gmail_push_server_v1())) throw new DomainException('Gmail push is managed by the server configuration.');
    if ($clear) {
        save_setting('connections_gmail_push_v1','');
        return;
    }
    if (!vp3_gmail_push_storage_ready_v1($pdo)) throw new DomainException('Run Database Upgrade before enabling Gmail push.');
    $input['audience']=vp3_gmail_push_endpoint_v1(agent_connections_callback_v1());
    $valid=vp3_gmail_push_validate_v1($input);
    if (!$valid) throw new DomainException('Use full topic and subscription names in the same Google project and a service account email.');
    save_setting('connections_gmail_push_v1',json_encode($valid,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
}

function vp3_gmail_push_install_v1(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS vp3_gmail_watches_v1 (
        owner_user_id INT UNSIGNED PRIMARY KEY, watch_key CHAR(64) NOT NULL,
        renew_at BIGINT NOT NULL, expires_at BIGINT NOT NULL, last_signal_at BIGINT NULL, watch_error VARCHAR(32) NULL,
        FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )'.(agent_commerce_sqlite_pa2($pdo) ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'));
}

function vp3_gmail_push_storage_ready_v1(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT owner_user_id,watch_key,renew_at,expires_at,last_signal_at,watch_error FROM vp3_gmail_watches_v1 WHERE 1=0');
        $pdo->query('SELECT phone_arrival_agent_id FROM agent_connection_gmail_inbox_receipts_v1 WHERE 1=0');
        $pdo->query('SELECT scan_failure,last_scan_attempt_at,last_scan_trigger FROM agent_connection_gmail_inbox_v1 WHERE 1=0');
        return true;
    } catch (PDOException) {
        return false;
    }
}

function vp3_gmail_watch_key_v1(array $policy,array $config): string
{
    return agent_connection_gmail_inbox_key_v1($policy,'watch:'.$config['topic']);
}

function vp3_gmail_watch_row_v1(PDO $pdo,array $policy,array $config): ?array
{
    $q=$pdo->prepare('SELECT * FROM vp3_gmail_watches_v1 WHERE owner_user_id=? AND watch_key=?');
    $q->execute([$policy['owner_user_id'],vp3_gmail_watch_key_v1($policy,$config)]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** The caller holds the existing per-mailbox scan lease. Watch historyId is never a scan checkpoint. */
function vp3_gmail_watch_renew_v1(PDO $pdo,array $policy,string $access,?callable $http): void
{
    $config=vp3_gmail_push_config_v1();
    if ($config===null) return;
    $row=vp3_gmail_watch_row_v1($pdo,$policy,$config);
    $now=time();
    if ((int)($row['renew_at']??0)>$now) return;
    $expires=(int)($row['expires_at']??0);
    $error=null;
    try {
        $watch=agent_connection_gmail_api_v1($access,'/watch',['topicName'=>$config['topic'],'labelIds'=>['INBOX'],
            'labelFilterBehavior'=>'INCLUDE'],$http);
        $expiration=intdiv(agent_email_matters_received_ms_v1($watch['expiration']??null),1000);
        if ($expiration<=$now || agent_connection_gmail_inbox_history_id_v1($watch['historyId']??null)==='') {
            throw new UnexpectedValueException('Invalid Gmail watch receipt.');
        }
        $expires=$expiration;
        $renew=min($now+86400,max($now+60,$expires-3600));
    } catch (Throwable $e) {
        $error=$e instanceof AgentConnectionGmailExceptionV1 ? 'provider_'.(int)$e->getCode() : 'watch_failed';
        $renew=$now+900;
    }
    $sql=agent_commerce_sqlite_pa2($pdo)
        ? ' ON CONFLICT(owner_user_id) DO UPDATE SET last_signal_at=CASE WHEN watch_key=excluded.watch_key THEN last_signal_at END,
            watch_key=excluded.watch_key,renew_at=excluded.renew_at,expires_at=excluded.expires_at,watch_error=excluded.watch_error'
        : ' ON DUPLICATE KEY UPDATE last_signal_at=IF(watch_key=VALUES(watch_key),last_signal_at,NULL),
            watch_key=VALUES(watch_key),renew_at=VALUES(renew_at),expires_at=VALUES(expires_at),watch_error=VALUES(watch_error)';
    $pdo->prepare('INSERT INTO vp3_gmail_watches_v1 (owner_user_id,watch_key,renew_at,expires_at,watch_error)
        VALUES (?,?,?,?,?)'.$sql)->execute([$policy['owner_user_id'],vp3_gmail_watch_key_v1($policy,$config),$renew,$expires,$error]);
}

function vp3_gmail_push_auth_v1(string $header,array $config,int $now,?callable $loadCerts=null): bool
{
    if (strlen($header)>8192 || !preg_match('/^Bearer ([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)$/D',$header,$parts)) return false;
    $decode=static fn(string $part)=>base64_decode(strtr($part,'-_','+/'),true);
    $head=json_decode((string)$decode($parts[1]),true,8);
    $claims=json_decode((string)$decode($parts[2]),true,8);
    if (($head['alg']??null)!=='RS256'||!is_string($head['kid']??null)
        || !in_array($claims['iss']??null,['accounts.google.com','https://accounts.google.com'],true)
        || ($claims['aud']??null)!==$config['audience'] || ($claims['email']??null)!==$config['service_account']
        || ($claims['email_verified']??null)!==true || !is_int($claims['exp']??null) || $claims['exp']<=$now
        || !is_int($claims['iat']??null) || $claims['iat']>$now+60) return false;
    if ($loadCerts!==null) $certs=$loadCerts();
    else {
        $cacheKey='vp3.gmail.google-signing-certs.v1';
        $certs=function_exists('apcu_fetch') ? apcu_fetch($cacheKey) : false;
        if (!is_array($certs)) {
            $reply=agent_connection_gmail_http_v1('GET','https://www.googleapis.com/oauth2/v1/certs',[],null,false);
            if ($reply['status']!==200 || !is_array($reply['json'])) throw new RuntimeException('Signing keys unavailable.',503);
            $certs=$reply['json'];
            if (function_exists('apcu_store')) apcu_store($cacheKey,$certs,300);
        }
    }
    $cert=$certs[$head['kid']]??null;
    $sig=$decode($parts[3]);
    return is_string($cert) && is_string($sig) && openssl_verify($parts[1].'.'.$parts[2],$sig,$cert,OPENSSL_ALGO_SHA256)===1;
}

function vp3_gmail_push_receive_v1(PDO $pdo,array $input,array $config,?callable $http=null): int
{
    if (($input['subscription']??null)!==$config['subscription']) return 403;
    $encoded=$input['message']['data']??null;
    if (!is_string($encoded)||strlen($encoded)>8192) return 400;
    $hint=json_decode((string)base64_decode(strtr($encoded,'-_','+/'),true),true,8,JSON_BIGINT_AS_STRING);
    $mailbox=$hint['emailAddress']??null;
    $id=$hint['historyId']??null;
    $history=agent_connection_gmail_inbox_history_id_v1(is_int($id)?(string)$id:$id);
    if (!is_string($mailbox)||!filter_var($mailbox,FILTER_VALIDATE_EMAIL)||$history==='') return 400;
    $q=$pdo->prepare("SELECT p.* FROM agent_connection_gmail_inbox_v1 p JOIN agent_connections_v1 c
        ON c.id=p.connection_id AND c.owner_user_id=p.owner_user_id AND c.authorization_key=p.authorization_key
        JOIN users u ON u.id=p.owner_user_id AND u.is_active=1
        WHERE LOWER(c.account_email)=? AND p.enabled=1 AND c.provider='gmail' AND c.status='connected' AND c.read_enabled=1");
    $q->execute([strtolower($mailbox)]);
    $status=204;
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $policy) {
        $pdo->prepare('UPDATE vp3_gmail_watches_v1 SET last_signal_at=? WHERE owner_user_id=? AND watch_key=?')
            ->execute([time(),$policy['owner_user_id'],vp3_gmail_watch_key_v1($policy,$config)]);
        if (agent_connection_gmail_inbox_compare_cursor_v1((string)$policy['history_id'],$history)>=0
            || $policy['next_check_at']===null) continue;
        try { vp3_specialist_runtime_assert_v1($pdo,['id'=>$policy['owner_user_id']],'gmail',true); }
        catch (Vp3SpecialistUnavailableV1) { continue; }
        $policy['_scan_trigger']='google_push';
        agent_connection_gmail_inbox_run_due_v1($pdo,$policy,$http,true,true);
        $live=agent_connection_gmail_inbox_policy_v1($pdo,(int)$policy['owner_user_id']);
        if (!empty($live['enabled']) && $live['authorization_key']===$policy['authorization_key'] && $live['next_check_at']!==null
            && agent_connection_gmail_inbox_compare_cursor_v1((string)$live['history_id'],$history)<0) {
            // Request redelivery and keep a local retry if the provider
            // hasn't exposed the hinted changes yet. Never steal a lease,
            // advance a cursor from a hint, or shorten provider backoff.
            $status=503;
            $retry=gmdate('Y-m-d H:i:s',time()+15);
            $pdo->prepare("UPDATE agent_connection_gmail_inbox_v1 SET next_check_at=?
                WHERE owner_user_id=? AND connection_id=? AND authorization_key=? AND revision=?
                  AND enabled=1 AND COALESCE(claim_key,'')='' AND last_status<>'retrying'
                  AND history_id=? AND next_check_at>?")
                ->execute([$retry,$policy['owner_user_id'],$policy['connection_id'],$policy['authorization_key'],
                    $policy['revision'],$live['history_id'],$retry]);
        }
    }
    return $status;
}
