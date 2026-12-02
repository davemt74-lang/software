<?php
declare(strict_types=1);
require_once __DIR__.'/agent-connection-github-v1.php';
require_once __DIR__.'/agent-github-webhooks-schema-v1.php';

function vp3_github_webhook_secret_v1(mixed $secret):string
{
    if(!is_string($secret)||strlen($secret)<32||strlen($secret)>500||preg_match('/[^\x21-\x7e]/',$secret))
        throw new Vp3DevelopmentGitHubErrorV1('Use a random webhook secret of 32 to 500 characters, without spaces.',422);
    return $secret;
}

function vp3_github_webhook_config_v1(PDO $pdo,bool $lock=false):array
{
    $q=$pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=?'.($lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
    $q->execute(['connections_github_webhook_v1']);$raw=$q->fetchColumn();$raw=$raw===false?'':(string)$raw;
    $config=$raw===''?[]:json_decode(ai_decrypt_secret($raw),true);
    if(!is_array($config))$config=[];
    $app=vp3_github_app_v1();
    $ready=$app&&is_string($config['secret']??null)&&strlen($config['secret'])>=32
        &&hash_equals((string)($config['app_fingerprint']??''),vp3_github_fingerprint_v1($app));
    return ['ready'=>(bool)$ready,'revision'=>hash('sha256',$raw),'config'=>$ready?$config:[]];
}

function vp3_github_webhook_state_v1(PDO $pdo):array
{
    $state=vp3_github_webhook_config_v1($pdo);unset($state['config']);
    $state['storage_ready']=vp3_github_webhooks_ready_v1($pdo);
    return $state;
}

/** Called inside the administrator's credential/settings transaction. */
function vp3_github_webhook_store_v1(PDO $pdo,array $app,string $secret):void
{
    if(!$pdo->inTransaction())throw new LogicException('Save the webhook secret with its current App transaction.');
    $value=ai_encrypt_secret(json_encode(['secret'=>vp3_github_webhook_secret_v1($secret),
        'app_fingerprint'=>vp3_github_fingerprint_v1($app)],JSON_THROW_ON_ERROR));
    $sql='INSERT INTO settings(setting_key,setting_value) VALUES(?,?) '.($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ?'ON CONFLICT(setting_key) DO UPDATE SET setting_value=excluded.setting_value':'ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
    $pdo->prepare($sql)->execute(['connections_github_webhook_v1',$value]);
}

function vp3_github_webhook_save_v1(PDO $pdo,array $actor,mixed $secret,string $expected,string $appRevision):void
{
    vp3_dev_pr_authorize_v1($pdo,$actor);$secret=vp3_github_webhook_secret_v1($secret);
    section12_owner_transaction($pdo,(int)$actor['id'],static function()use($pdo,$actor,$secret,$expected,$appRevision):void{
        vp3_dev_pr_authorize_v1($pdo,$actor);$state=vp3_github_webhook_config_v1($pdo,true);$app=vp3_github_app_v1();
        if(!$app||!hash_equals(vp3_github_app_state_v1()['revision'],$appRevision)||!hash_equals($state['revision'],$expected))
            throw new Vp3DevelopmentGitHubErrorV1('GitHub App settings changed. Reload before saving the webhook secret.',409);
        vp3_github_webhook_store_v1($pdo,$app,$secret);
    });
}

/** A signed event only expedites a fresh API read; no payload can certify PR status. */
function vp3_github_webhook_receive_v1(PDO $pdo,string $raw,array $headers,?int $now=null):array
{
    $now??=time();
    if(strlen($raw)>1048576)throw new Vp3DevelopmentGitHubErrorV1('Webhook payload too large.',413);
    $state=vp3_github_webhook_config_v1($pdo);
    if(!$state['ready'])throw new Vp3DevelopmentGitHubErrorV1('GitHub webhooks are not configured.',503);
    $signature=$headers['signature']??'';
    if(!is_string($signature)||!preg_match('/\Asha256=[a-f0-9]{64}\z/D',$signature)
        ||!hash_equals('sha256='.hash_hmac('sha256',$raw,$state['config']['secret']),$signature))
        throw new Vp3DevelopmentGitHubErrorV1('Invalid webhook signature.',403);
    $delivery=$headers['delivery']??'';$event=$headers['event']??'';
    if(!is_string($delivery)||!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/Di',$delivery)
        ||!is_string($event)||!preg_match('/\A[a-z_]{1,32}\z/D',$event))
        throw new Vp3DevelopmentGitHubErrorV1('Invalid webhook delivery headers.',422);
    $delivery=strtolower($delivery);
    try{$payload=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}catch(JsonException){throw new Vp3DevelopmentGitHubErrorV1('Invalid webhook JSON.',422);}
    if(!is_array($payload)||array_is_list($payload))throw new Vp3DevelopmentGitHubErrorV1('Invalid webhook payload.',422);
    $supported=in_array($event,['pull_request','pull_request_review','check_run','check_suite','workflow_run','status'],true);
    $installation=$payload['installation']['id']??null;$repository=$payload['repository']['id']??null;$number=null;
    if($supported){
        if(!is_int($installation)||$installation<1||!is_int($repository)||$repository<1)
            throw new Vp3DevelopmentGitHubErrorV1('Webhook repository identity is missing.',422);
        if(in_array($event,['pull_request','pull_request_review'],true)){
            $number=$payload['pull_request']['number']??$payload['number']??null;
            if(!is_int($number)||$number<1||$number>2147483647)throw new Vp3DevelopmentGitHubErrorV1('Webhook PR identity is missing.',422);
        }
    }
    require_once __DIR__.'/agent-github-watches-v1.php';
    if(!vp3_github_webhooks_ready_v1($pdo)||!vp3_github_watches_ready_v1($pdo))throw new Vp3DevelopmentGitHubErrorV1('Install the GitHub watches Database Upgrade.',503);
    if($pdo->inTransaction())throw new LogicException('Webhook receipts require their own transaction.');
    $fingerprint=$state['config']['app_fingerprint'];$bodyHash=hash('sha256',$raw);
    $pdo->beginTransaction();
    try{
        // Lock the shared secret before recording a delivery, fencing concurrent rotation.
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$pdo->exec("UPDATE settings SET setting_value=setting_value WHERE setting_key='connections_github_webhook_v1'");
        $current=vp3_github_webhook_config_v1($pdo,true);
        if(!$current['ready']||!hash_equals($current['revision'],$state['revision']))throw new Vp3DevelopmentGitHubErrorV1('Webhook configuration changed. Retry delivery.',409);
        $q=$pdo->prepare('SELECT body_hash,event_type FROM agent_github_webhook_deliveries_v1 WHERE app_fingerprint=? AND delivery_id=?');$q->execute([$fingerprint,$delivery]);$prior=$q->fetch(PDO::FETCH_ASSOC);
        if($prior){
            if(!hash_equals($prior['body_hash'],$bodyHash)||$prior['event_type']!==$event)throw new Vp3DevelopmentGitHubErrorV1('Webhook delivery identity was reused.',409);
            $pdo->commit();return ['accepted'=>true,'duplicate'=>true];
        }
        $count=$supported?vp3_github_watch_wake_v1($pdo,$installation,$repository,$number,$now):0;
        $pdo->prepare('INSERT INTO agent_github_webhook_deliveries_v1(app_fingerprint,delivery_id,body_hash,event_type,received_epoch,affected_watches) VALUES(?,?,?,?,?,?)')
            ->execute([$fingerprint,$delivery,$bodyHash,$event,$now,$count]);
        $pdo->commit();return ['accepted'=>true,'duplicate'=>false];
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

/** Bounded maintenance performed by the server worker, never on a webhook request. */
function vp3_github_webhook_prune_v1(PDO $pdo,int $now):int
{
    if(!vp3_github_webhooks_ready_v1($pdo))return 0;
    $q=$pdo->prepare('SELECT app_fingerprint,delivery_id FROM agent_github_webhook_deliveries_v1 WHERE received_epoch<? ORDER BY received_epoch LIMIT 500');$q->execute([$now-604800]);
    $drop=$pdo->prepare('DELETE FROM agent_github_webhook_deliveries_v1 WHERE app_fingerprint=? AND delivery_id=?');$count=0;
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){$drop->execute([$row['app_fingerprint'],$row['delivery_id']]);$count+=$drop->rowCount();}
    return $count;
}
