<?php
declare(strict_types=1);

// Runs only in the disposable specialist MySQL fixture, before other policy mutations.
if (PHP_SAPI !== 'cli' || !isset($pdo) || !function_exists('sm_mysql_check')) exit(1);
require_once dirname(__DIR__,2).'/includes/fitness-connection-v2.php';
function site_config(string $name, mixed $fallback=null): mixed { return $fallback; }
vp3_connected_sites_ensure_schema_v100($pdo);
vp3_fit_install_v1($pdo);
vp3_fit_install_v1($pdo);
sm_mysql_check(vp3_fit_schema_ready_v1($pdo),'Fitness upgrade creates both tables and tolerates repeated runs');
$pdo->exec("INSERT INTO package_entitlements VALUES(1,'specialist.fitness.access',1,NULL,NULL)");
$user=$pdo->query('SELECT * FROM users WHERE id=2')->fetch();
$app=vp3_connected_site_app_v100('fitness');
$link=vp3_fitness_link_v2($pdo,$user);
sm_mysql_check(!$link['linked'] && !empty($link['eligible']), 'Eligible account starts unlinked');
$grant=vp3_connected_site_authorize_v100($pdo,$user,$app,['account.identity.read'],$app['redirect_uri'],$link['revision']);
$proof=hash('sha256',$grant['code']);
sm_mysql_check(vp3_fitness_confirm_v2($pdo,$user,$proof)['state']==='disconnected','Unconsumed code cannot activate a specialist');
$token=vp3_connected_site_exchange_code_v100($pdo,$app,$grant['code'],$app['redirect_uri']);
sm_mysql_check($token['scope']==='account.identity.read','Fitness receives only identity access');
sm_mysql_check(vp3_fitness_confirm_v2($pdo,$user,$proof)['state']==='activated','Consumed grant activates the selected specialist');
sm_mysql_check(vp3_fitness_confirm_v2($pdo,$user,$proof)['state']==='disconnected','Link confirmation is single use');
sm_mysql_check(vp3_fitness_link_v2($pdo,$user)['active'] && vp3_fit_approval_v1($pdo,2)==='', 'Activation requires separate workout permission');
sm_mysql_check(vp3_fit_choice_v1($pdo,$user,'allow'), 'Owner allows summaries');
$body=json_encode(['op'=>'send','ts'=>time(),'uid'=>2,'approval'=>vp3_fit_approval_v1($pdo,2),
    'summary'=>['ref'=>hash('sha256','exercise'),'started'=>time()-200,'moves'=>[['Bicycle',120,9]],'seconds'=>120]],JSON_THROW_ON_ERROR);
$sign=hash_hmac('sha256',"VP3-Fitness/13\n".$body,$app['client_secret']);
for ($i=0;$i<2;$i++) {
    sm_mysql_check(vp3_fit_receive_v1($pdo,$app['client_secret'],$body,$sign)['state']==='sent','Signed workout stored');
}
vp3_fit_install_v1($pdo);
sm_mysql_check((int)$pdo->query('SELECT COUNT(*) FROM vp3_fit_reports_v1 WHERE owner_id=2')->fetchColumn()===1,
    'Resending and re-running setup preserves one workout');
vp3_connected_site_revoke_v100($pdo,2,$grant['connection_id']);
sm_mysql_check(!vp3_fitness_link_v2($pdo,$user)['enabled'] && vp3_fit_approval_v1($pdo,2)==='' &&
    vp3_fit_receive_v1($pdo,$app['client_secret'],$body,$sign)['state']==='disconnected','Disconnect frees the slot and stops future reports');
sm_mysql_check(!(int)$pdo->query('SELECT COUNT(*) FROM user_connected_site_tokens WHERE revoked_at IS NULL')->fetchColumn(),
    'Disconnect invalidates every Fitness token');
