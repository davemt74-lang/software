<?php
declare(strict_types=1);

if(!column_exists('users','role'))$pdo->exec('ALTER TABLE users ADD COLUMN role TEXT');
$pdo->exec("UPDATE users SET role='admin' WHERE id=1");
if(!function_exists('user_has_role')){
    function user_has_role(string $role,?array $user=null,bool $fresh=false):bool{
        $q=db()->prepare('SELECT role FROM users WHERE id=?');$q->execute([(int)($user['id']??0)]);
        return $q->fetchColumn()===$role;
    }
}

function delivery_setup_v5(PDO $pdo):void
{
    // Grant one fixture repository to the same owner without provisioning a token or calling a service.
    require_once dirname(__DIR__,2).'/includes/agent-github-watches-v1.php';
    $pdo->exec('CREATE TABLE agent_connections_v1(id INTEGER PRIMARY KEY,owner_user_id INTEGER,provider TEXT,status TEXT,
        authorization_key TEXT,client_fingerprint TEXT,access_token_enc TEXT,refresh_token_enc TEXT,access_expires_at INTEGER,read_enabled INTEGER)');
    $app=['client_id'=>'local-fixture','client_secret'=>'local-fixture'];
    $GLOBALS['imageSettings']['connections_github_app_v1']=ai_encrypt_secret(json_encode($app));
    $pdo->prepare("INSERT INTO agent_connections_v1 VALUES(81,1,'github','connected','fixture',?,'','',0,1)")
        ->execute([vp3_github_fingerprint_v1($app)]);
    vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(1),['connection_id'=>81,'grant'=>hash('sha256','fixture'),
        'agent_read'=>true,'code_read'=>false,'updates'=>true,'revision'=>str_repeat('a',32),
        'repositories'=>[['id'=>81,'full_name'=>'fixture/private-source','installation_id'=>22]]]);
    vp3_github_watches_install_v1($pdo);
    require_once dirname(__DIR__,2).'/includes/cloud-missions-v1.php';
    cloud_mission_schema_v1($pdo);
}

function delivery_sources_v5(PDO $pdo,array $one):array
{
    $grant=vp3_github_grant_v1($pdo,$one);
    $pdo->beginTransaction();
    $watched=vp3_github_watch_create_verified_v1($pdo,$grant,81,21,time());
    $pdo->commit();
    $planned=cloud_mission_prepare_v1($pdo,$one,['thread_id'=>170,'agent_id'=>17,'request_id'=>'delivery-review-170',
        'objective'=>'Check the release after the evidence is available.']);
    return [$watched,$planned];
}
