<?php
declare(strict_types=1);

// The canonical bootstrap supplies the native encryption functions. This adapter does not load unrelated providers.
require_once __DIR__.'/agent-development-github-v1.php';

/** GitHub App user grants reuse the native encrypted connection store. No repository write operation is exposed. */
function vp3_github_user_v1(PDO $pdo,array $actor):array
{
    $q=$pdo->prepare('SELECT * FROM users WHERE id=? AND is_active=1');$q->execute([(int)($actor['id']??0)]);$live=$q->fetch(PDO::FETCH_ASSOC);
    if(!$live||!has_permission('account.access',$live,true)||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)
        throw new Vp3DevelopmentGitHubErrorV1('Sign in to your own account to use GitHub.',403);return $live;
}
function vp3_github_app_v1():array
{
    $raw=(string)setting('connections_github_app_v1','');if($raw==='')return [];
    $plain=ai_decrypt_secret($raw);if($plain==='')return [];$app=json_decode($plain,true);
    return is_array($app)&&is_string($app['client_id']??null)&&is_string($app['client_secret']??null)?$app:[];
}
function vp3_github_fingerprint_v1(array $app):string{return hash('sha256',($app['client_id']??'')."\0".($app['client_secret']??''));}
function vp3_github_public_origin_v2(?string $value=null):string
{
    $value??=(string)setting('connections_github_public_origin_v2','');
    $base=rtrim(trim($value!==''?$value:(string)site_config('base_url','')),'/');$parts=parse_url($base);
    if(strlen($base)>500||!filter_var($base,FILTER_VALIDATE_URL)||!$parts||strtolower($parts['scheme']??'')!=='https'||empty($parts['host'])
        ||isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||isset($parts['fragment'])||!empty($parts['path'])||preg_match('/[\\\\\s]/',$base))
        throw new Vp3DevelopmentGitHubErrorV1('Set the public HTTPS site address in Admin → Connections → GitHub App before connecting GitHub.',503);
    return 'https://'.strtolower($parts['host']).(isset($parts['port'])&&$parts['port']!==443?':'.$parts['port']:'');
}
function vp3_github_callback_v1(string $path='/connection-github-callback.php'):string
{
    return vp3_github_public_origin_v2().url($path);
}
function vp3_github_public_origin_save_v2(PDO $pdo,array $actor,mixed $value,string $expected):void
{
    vp3_dev_pr_authorize_v1($pdo,$actor);
    if(!is_string($value))throw new Vp3DevelopmentGitHubErrorV1('Enter the public HTTPS site address.',422);
    $value=trim($value);
    if($value!==''){
        try{$value=vp3_github_public_origin_v2($value);}
        catch(Vp3DevelopmentGitHubErrorV1){throw new Vp3DevelopmentGitHubErrorV1('Enter an HTTPS address such as https://example.com, without a path, sign-in details or query.',422);}
    }
    section12_owner_transaction($pdo,(int)$actor['id'],static function()use($pdo,$actor,$value,$expected):void{
        vp3_dev_pr_authorize_v1($pdo,$actor);
        $q=$pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=?'.($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
        $q->execute(['connections_github_public_origin_v2']);$old=$q->fetchColumn();
        if(!hash_equals(hash('sha256',$old===false?'':(string)$old),$expected))throw new Vp3DevelopmentGitHubErrorV1('The GitHub site address changed. Reload before saving.',409);
        $sql='INSERT INTO settings(setting_key,setting_value) VALUES (?,?) '.($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'ON CONFLICT(setting_key) DO UPDATE SET setting_value=excluded.setting_value':'ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
        $pdo->prepare($sql)->execute(['connections_github_public_origin_v2',$value]);
    });
}
function vp3_github_app_state_v1():array
{
    $app=vp3_github_app_v1();return ['ready'=>!empty($app['client_id'])&&!empty($app['client_secret']),
        'revision'=>hash('sha256',(string)setting('connections_github_app_v1','')),'name'=>vp3_dev_pr_text_v1($app['name']??'GitHub'),
        'slug'=>is_string($app['slug']??null)&&preg_match('/\A[a-z0-9-]{1,100}\z/D',$app['slug'])?$app['slug']:''];
}
if(!function_exists('vp3_github_post_http_v1')){
function vp3_github_post_http_v1(string $url,array $body):array
{
        if(!function_exists('curl_init'))throw new Vp3DevelopmentGitHubErrorV1('PHP cURL is required for GitHub.',503);
        $curl=curl_init($url);$raw='';
        curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($body,'','&',PHP_QUERY_RFC3986),CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>12,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/x-www-form-urlencoded','User-Agent: VP3-GitHub-Connection/1'],
            CURLOPT_WRITEFUNCTION=>static function($c,string $chunk)use(&$raw):int{if(strlen($raw)+strlen($chunk)>131072)return 0;$raw.=$chunk;return strlen($chunk);}]);
        try{$ok=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);}finally{curl_close($curl);}
        if($ok===false)throw new Vp3DevelopmentGitHubErrorV1('The GitHub credential response could not be confirmed. Reconnect before retrying.',503);
        return ['status'=>$status,'body'=>json_decode($raw,true)];
}
}
function vp3_github_post_v1(string $url,array $body,?callable $http=null):array
{
    if($url!=='https://github.com/login/oauth/access_token'&&!preg_match('~\Ahttps://api\.github\.com/app-manifests/[A-Za-z0-9_-]{10,200}/conversions\z~D',$url))throw new LogicException('Unsupported GitHub credential operation.');
    $response=($http??'vp3_github_post_http_v1')($url,$body);
    if(($response['status']??0)!==200&&($response['status']??0)!==201||!is_array($response['body']??null)||isset($response['body']['error']))
        throw new Vp3DevelopmentGitHubErrorV1('GitHub did not authorize this connection. Reconnect or review the registered App settings.',409);
    return $response['body'];
}
function vp3_github_row_v1(PDO $pdo,int $owner,bool $lock=false):?array
{
    $q=$pdo->prepare("SELECT * FROM agent_connections_v1 WHERE owner_user_id=? AND provider='github'".($lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
    $q->execute([$owner]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
function vp3_github_policy_key_v1(int $owner):string{return 'agent_github_policy_v1.'.$owner;}
function vp3_github_setting_v1(PDO $pdo,string $key):array
{
    $q=$pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=?');$q->execute([$key]);$value=$q->fetchColumn();if($value===false)return [];
    $result=json_decode((string)$value,true,32,JSON_THROW_ON_ERROR);if(!is_array($result))throw new RuntimeException('Invalid GitHub settings.');return $result;
}
function vp3_github_save_setting_v1(PDO $pdo,string $key,array $value):void
{
    $json=json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);if(strlen($json)>60000)throw new Vp3DevelopmentGitHubErrorV1('GitHub settings exceed the saved-data limit.',422);
    $sql='INSERT INTO settings(setting_key,setting_value) VALUES (?,?) '.($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'ON CONFLICT(setting_key) DO UPDATE SET setting_value=excluded.setting_value':'ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
    $pdo->prepare($sql)->execute([$key,$json]);
}
function vp3_github_ready_v1(PDO $pdo):bool
{
    try{return $pdo->query('SELECT id,owner_user_id,provider,status,authorization_key,client_fingerprint,access_token_enc,refresh_token_enc,access_expires_at,read_enabled FROM agent_connections_v1 WHERE 1=0')!==false;}
    catch(PDOException){return false;}
}
function vp3_github_grant_v1(PDO $pdo,array $actor,?string $revision=null):array
{
    $live=vp3_github_user_v1($pdo,$actor);if(!vp3_github_ready_v1($pdo))throw new Vp3DevelopmentGitHubErrorV1('Run Database Upgrade to enable GitHub connections.',503);
    $row=vp3_github_row_v1($pdo,(int)$live['id']);$app=vp3_github_app_v1();$policy=vp3_github_setting_v1($pdo,vp3_github_policy_key_v1((int)$live['id']));
    if(!$row||$row['status']!=='connected'||!(int)$row['read_enabled']||!$app||!hash_equals($row['client_fingerprint'],vp3_github_fingerprint_v1($app))
        ||($policy['connection_id']??null)!==(int)$row['id']||!hash_equals((string)($policy['grant']??''),hash('sha256',$row['authorization_key'])))
        throw new Vp3DevelopmentGitHubErrorV1('Connect GitHub and enable repository access in Connections.',409);
    if($revision!==null&&!hash_equals((string)($policy['revision']??''),$revision))throw new Vp3DevelopmentGitHubErrorV1('GitHub permissions changed. Reopen the connection.',409);
    return ['user'=>$live,'row'=>$row,'app'=>$app,'policy'=>$policy,'stamp'=>hash('sha256',$row['authorization_key']."\0".$row['client_fingerprint']."\0".$policy['revision'])];
}
function vp3_github_token_fields_v1(array $response):array
{
    $access=$response['access_token']??null;$refresh=$response['refresh_token']??null;
    if(!is_string($access)||!preg_match('/\Aghu_[A-Za-z0-9_]{20,500}\z/D',$access)||($response['token_type']??'')!=='bearer')
        throw new Vp3DevelopmentGitHubErrorV1('GitHub did not return a valid App user token.',409);
    $expires=$response['expires_in']??null;$refreshExpires=$response['refresh_token_expires_in']??null;
    if($expires!==null&&(!is_int($expires)||$expires<60||$expires>86400||!is_string($refresh)||!preg_match('/\Aghr_[A-Za-z0-9_]{20,500}\z/D',$refresh)||!is_int($refreshExpires)||$refreshExpires<60||$refreshExpires>31536000))
        throw new Vp3DevelopmentGitHubErrorV1('GitHub token expiry could not be verified.',409);
    return ['access'=>$access,'expires'=>$expires===null?0:time()+$expires,'refresh'=>$expires===null?[]:['token'=>$refresh,'expires'=>time()+$refreshExpires]];
}
function vp3_github_store_grant_v1(PDO $pdo,array $actor,array $token,array $identity,array $pending):void
{
    $live=vp3_github_user_v1($pdo,$actor);$owner=(int)$live['id'];$app=vp3_github_app_v1();
    if(!$app||!hash_equals($pending['fingerprint']??'',vp3_github_fingerprint_v1($app)))throw new Vp3DevelopmentGitHubErrorV1('The registered GitHub App changed during sign-in.',409);
    $id=$identity['id']??null;$login=$identity['login']??null;
    if(!is_int($id)||$id<1||!is_string($login)||!preg_match('/\A[A-Za-z0-9-]{1,39}\z/D',$login))throw new Vp3DevelopmentGitHubErrorV1('The GitHub account could not be verified.',409);
    $grant=bin2hex(random_bytes(32));$access=ai_encrypt_secret($token['access']);$refresh=$token['refresh']?ai_encrypt_secret(json_encode($token['refresh'],JSON_THROW_ON_ERROR)):'';
    section12_owner_transaction($pdo,$owner,static function()use($pdo,$actor,$owner,$pending,$token,$id,$login,$grant,$access,$refresh):void{
        vp3_github_user_v1($pdo,$actor);$app=vp3_github_app_v1();if(!$app||!hash_equals($pending['fingerprint'],vp3_github_fingerprint_v1($app)))throw new Vp3DevelopmentGitHubErrorV1('GitHub App settings changed.',409);
        $old=vp3_github_row_v1($pdo,$owner,true);$expected=$pending['existing_grant']??'';
        if(!hash_equals($expected,$old?hash('sha256',$old['authorization_key']):''))throw new Vp3DevelopmentGitHubErrorV1('Another GitHub connection replaced this sign-in.',409);
        $values=[(string)$id,$login,$grant,$pending['fingerprint'],$access,$refresh,$token['expires']];
        if($old){$q=$pdo->prepare("UPDATE agent_connections_v1 SET external_account_id=?,account_email=?,authorization_key=?,client_fingerprint=?,access_token_enc=?,refresh_token_enc=?,access_expires_at=?,status='connected',read_enabled=1,send_enabled=0,followups_enabled=0 WHERE id=? AND owner_user_id=?");$q->execute([...$values,$old['id'],$owner]);$connection=(int)$old['id'];}
        else{$q=$pdo->prepare("INSERT INTO agent_connections_v1(external_account_id,account_email,authorization_key,client_fingerprint,access_token_enc,refresh_token_enc,access_expires_at,owner_user_id,provider,status,read_enabled,send_enabled,followups_enabled) VALUES(?,?,?,?,?,?,?,?,'github','connected',1,0,0)");$q->execute([...$values,$owner]);$connection=(int)$pdo->lastInsertId();}
        vp3_github_clear_derived_v1($pdo,$owner);
        vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1($owner),['connection_id'=>$connection,'grant'=>hash('sha256',$grant),'revision'=>bin2hex(random_bytes(16)),
            'repositories'=>[],'updates'=>(bool)($pending['updates']??false),'agent_read'=>(bool)($pending['agent_read']??false),'code_read'=>false,'investigation_read'=>false,'workflow_retry'=>false]);
    });
}
function vp3_github_clear_derived_v1(PDO $pdo,int $owner):void
{
    foreach(['agent_development_github_v1.'.$owner.'.','agent_github_cache_v1.'.$owner.'.','agent_github_inventory_v7.'.$owner.'.','agent_github_event_v1.'.$owner.'.','agent_github_baseline_v1.'.$owner.'.'] as $prefix){
        $escaped=str_replace(['!','_','%'],['!!','!_','!%'],$prefix).'%';$pdo->prepare("DELETE FROM settings WHERE setting_key LIKE ? ESCAPE '!'")->execute([$escaped]);
    }
}
function vp3_github_access_v1(PDO $pdo,array $actor,?string $revision=null,?callable $http=null):array
{
    $ctx=vp3_github_grant_v1($pdo,$actor,$revision);$row=$ctx['row'];$owner=(int)$ctx['user']['id'];$token=ai_decrypt_secret($row['access_token_enc']);
    if($token==='')throw new Vp3DevelopmentGitHubErrorV1('The GitHub credential cannot be opened. Reconnect in Connections.',409);
    if((int)$row['access_expires_at']===0||(int)$row['access_expires_at']>time()+60)return $ctx+['token'=>$token];
    $bundle=json_decode(ai_decrypt_secret($row['refresh_token_enc']),true);
    if(!is_array($bundle)||($bundle['expires']??0)<time()+30||!is_string($bundle['token']??null))throw new Vp3DevelopmentGitHubErrorV1('GitHub sign-in expired. Reconnect in Connections.',409);
    $leaseKey='agent_github_refresh_v1.'.$owner;$nonce=bin2hex(random_bytes(16));
    section12_owner_transaction($pdo,$owner,static function()use($pdo,$actor,$ctx,$owner,$leaseKey,$nonce):void{
        $now=vp3_github_grant_v1($pdo,$actor,$ctx['policy']['revision']);if(!hash_equals($ctx['stamp'],$now['stamp']))throw new Vp3DevelopmentGitHubErrorV1('GitHub authorization changed.',409);
        if(!hash_equals($ctx['row']['refresh_token_enc'],$now['row']['refresh_token_enc'])||!hash_equals($ctx['row']['access_token_enc'],$now['row']['access_token_enc']))throw new Vp3DevelopmentGitHubErrorV1('GitHub credentials refreshed in another request. Retry shortly.',409,2);
        $lease=vp3_github_setting_v1($pdo,$leaseKey);if(($lease['until']??0)>time())throw new Vp3DevelopmentGitHubErrorV1('GitHub is refreshing this account. Retry shortly.',503,5);
        vp3_github_save_setting_v1($pdo,$leaseKey,['nonce'=>$nonce,'until'=>time()+25]);
    });
    try{
        $next=vp3_github_token_fields_v1(vp3_github_post_v1('https://github.com/login/oauth/access_token',['client_id'=>$ctx['app']['client_id'],'client_secret'=>$ctx['app']['client_secret'],'grant_type'=>'refresh_token','refresh_token'=>$bundle['token']],$http));
        $access=ai_encrypt_secret($next['access']);$refresh=$next['refresh']?ai_encrypt_secret(json_encode($next['refresh'],JSON_THROW_ON_ERROR)):'';
        section12_owner_transaction($pdo,$owner,static function()use($pdo,$actor,$ctx,$owner,$leaseKey,$nonce,$next,$access,$refresh):void{
            $current=vp3_github_grant_v1($pdo,$actor,$ctx['policy']['revision']);$lease=vp3_github_setting_v1($pdo,$leaseKey);
            if(($lease['nonce']??'')!==$nonce||!hash_equals($ctx['stamp'],$current['stamp'])||!hash_equals($ctx['row']['refresh_token_enc'],$current['row']['refresh_token_enc']))throw new Vp3DevelopmentGitHubErrorV1('GitHub credentials changed while refreshing.',409);
            $pdo->prepare('UPDATE agent_connections_v1 SET access_token_enc=?,refresh_token_enc=?,access_expires_at=? WHERE id=? AND owner_user_id=?')->execute([$access,$refresh,$next['expires'],$current['row']['id'],$owner]);
            $pdo->prepare('DELETE FROM settings WHERE setting_key=?')->execute([$leaseKey]);
        });return vp3_github_grant_v1($pdo,$actor,$revision)+['token'=>$next['access']];
    }catch(Throwable $error){
        section12_owner_transaction($pdo,$owner,static function()use($pdo,$ctx,$leaseKey,$nonce,$owner):void{
            $lease=vp3_github_setting_v1($pdo,$leaseKey);$current=vp3_github_row_v1($pdo,$owner,true);
            if(($lease['nonce']??'')!==$nonce||!$current||!hash_equals($ctx['row']['authorization_key'],$current['authorization_key'])||!hash_equals($ctx['row']['refresh_token_enc'],$current['refresh_token_enc']))return;
            $pdo->prepare("UPDATE agent_connections_v1 SET status='reauthorize' WHERE id=? AND owner_user_id=?")->execute([$current['id'],$owner]);$pdo->prepare('DELETE FROM settings WHERE setting_key=?')->execute([$leaseKey]);vp3_github_clear_derived_v1($pdo,$owner);
        });throw new Vp3DevelopmentGitHubErrorV1('The rotating GitHub credential could not be confirmed. Reconnect in Connections.',409);
    }
}
function vp3_github_state_v1(PDO $pdo,array $actor):array
{
    $live=vp3_github_user_v1($pdo,$actor);$state=['app'=>vp3_github_app_state_v1(),'connected'=>false,'login'=>'','revision'=>'','repositories'=>[],'updates'=>false,'agent_read'=>false,'code_read'=>false,'investigation_read'=>false,'workflow_retry'=>false,'disconnect_revision'=>''];
    if(!vp3_github_ready_v1($pdo))return $state+['reason'=>'upgrade_required'];
    $row=vp3_github_row_v1($pdo,(int)$live['id']);if(!$row)return $state+['reason'=>'not_connected'];
    if($row['status']!=='disconnected')$state['disconnect_revision']=hash('sha256',$row['id'].'|'.$live['id'].'|'.$row['authorization_key']);
    try{$ctx=vp3_github_grant_v1($pdo,$actor);return array_replace($state,['connected'=>true,'login'=>$row['account_email'],'revision'=>$ctx['policy']['revision'],
        'repositories'=>$ctx['policy']['repositories'],'updates'=>$ctx['policy']['updates'],'agent_read'=>$ctx['policy']['agent_read'],'code_read'=>$ctx['policy']['code_read'],'investigation_read'=>($ctx['policy']['investigation_read']??false)===true,'workflow_retry'=>($ctx['policy']['workflow_retry']??false)===true,'reason'=>'ready']);}
    catch(Vp3DevelopmentGitHubErrorV1){return $state+['reason'=>$row['status']==='reauthorize'?'reauthorize':'connection_unavailable'];}
}
function vp3_github_repositories_v1(PDO $pdo,array $actor,?callable $http=null):array
{
    $ctx=vp3_github_access_v1($pdo,$actor);$client=new Vp3DevelopmentGitHubClientV1($ctx['token'],$http);$installations=$client->pages('/user/installations','installations');$repos=[];
    foreach(array_slice($installations,0,10) as $installation){
        $id=$installation['id']??0;if(!is_int($id)||$id<1)continue;
        foreach($client->pages('/user/installations/'.$id.'/repositories','repositories') as $repo){
            if(!is_int($repo['id']??null)||$repo['id']<1||!is_string($repo['full_name']??null))continue;
            $name=vp3_dev_pr_repository_v1($repo['full_name']);$repos[$repo['id']]=['id'=>$repo['id'],'full_name'=>$name,'installation_id'=>$id,'private'=>($repo['private']??false)===true,'default_branch'=>vp3_dev_pr_text_v1($repo['default_branch']??'',150)];
        }
    }
    if(count($installations)>10)throw new Vp3DevelopmentGitHubErrorV1('More than ten installations need review in GitHub. Connect a smaller repository selection.',422);
    $current=vp3_github_grant_v1($pdo,$actor,$ctx['policy']['revision']);if(!hash_equals($ctx['stamp'],$current['stamp']))throw new Vp3DevelopmentGitHubErrorV1('GitHub access changed.',409);
    return ['repositories'=>array_values($repos),'revision'=>$ctx['policy']['revision']];
}
function vp3_github_policy_save_v1(PDO $pdo,array $actor,array $input,?callable $http=null):array
{
    if(!is_string($input['revision']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$input['revision']))throw new Vp3DevelopmentGitHubErrorV1('Reload GitHub permissions before saving.',409);
    $ctx=vp3_github_grant_v1($pdo,$actor,$input['revision']);$ids=$input['repositories']??null;
    if(!is_array($ids)||!array_is_list($ids)||count($ids)>20||count(array_unique($ids,SORT_REGULAR))!==count($ids))throw new Vp3DevelopmentGitHubErrorV1('Select up to 20 installed repositories.',422);
    foreach($ids as $id)if(!is_int($id)||$id<1)throw new Vp3DevelopmentGitHubErrorV1('Choose repositories from this GitHub connection.',422);
    foreach(['updates','agent_read','code_read'] as $key)if(!is_bool($input[$key]??null))throw new Vp3DevelopmentGitHubErrorV1('Review the GitHub permissions.',422);
    if(array_key_exists('investigation_read',$input)&&!is_bool($input['investigation_read']))throw new Vp3DevelopmentGitHubErrorV1('Review failure investigation permission.',422);
    if(array_key_exists('workflow_retry',$input)&&!is_bool($input['workflow_retry']))throw new Vp3DevelopmentGitHubErrorV1('Review workflow retry permission.',422);
    $available=vp3_github_repositories_v1($pdo,$actor,$http)['repositories'];$selected=array_values(array_filter($available,static fn($r)=>in_array($r['id'],$ids,true)));
    if(count($selected)!==count($ids))throw new Vp3DevelopmentGitHubErrorV1('A selected repository is no longer installed or accessible.',409);
    $owner=(int)$ctx['user']['id'];$next=array_replace($ctx['policy'],['repositories'=>$selected,'updates'=>$input['updates'],'agent_read'=>$input['agent_read'],'code_read'=>$input['code_read'],'investigation_read'=>($input['investigation_read']??$ctx['policy']['investigation_read']??false)===true,'workflow_retry'=>($input['workflow_retry']??$ctx['policy']['workflow_retry']??false)===true,'revision'=>bin2hex(random_bytes(16))]);
    section12_owner_transaction($pdo,$owner,static function()use($pdo,$actor,$ctx,$owner,$next):void{
        $current=vp3_github_grant_v1($pdo,$actor,$ctx['policy']['revision']);if(!hash_equals($current['stamp'],$ctx['stamp']))throw new Vp3DevelopmentGitHubErrorV1('GitHub permissions changed.',409);
        vp3_github_clear_derived_v1($pdo,$owner);vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1($owner),$next);
    });return vp3_github_state_v1($pdo,$actor);
}
function vp3_github_repo_access_v1(PDO $pdo,array $actor,int $repositoryId,bool $code=false,?callable $http=null):array
{
    $ctx=vp3_github_access_v1($pdo,$actor);$repo=null;foreach($ctx['policy']['repositories'] as $allowed)if($allowed['id']===$repositoryId)$repo=$allowed;
    if(!$repo||$code&&!$ctx['policy']['code_read'])throw new Vp3DevelopmentGitHubErrorV1('This repository or code-reading permission is not enabled in Connections.',403);
    $client=new Vp3DevelopmentGitHubClientV1($ctx['token'],$http);
    try{$current=$client->get('/repos/'.$repo['full_name']);}
    catch(Vp3DevelopmentGitHubErrorV1 $error){
        if(in_array($error->getCode(),[401,403,404],true))vp3_github_withdraw_v1($pdo,$actor,$ctx,$repositoryId,$error->getCode()===401);
        throw $error;
    }
    if(($current['id']??null)!==$repositoryId){vp3_github_withdraw_v1($pdo,$actor,$ctx,$repositoryId,false);throw new Vp3DevelopmentGitHubErrorV1('This repository identity changed. Choose it again in Connections.',409);}
    $now=vp3_github_grant_v1($pdo,$actor,$ctx['policy']['revision']);if(!hash_equals($ctx['stamp'],$now['stamp']))throw new Vp3DevelopmentGitHubErrorV1('GitHub access changed during this read.',409);
    return $ctx+['repository'=>$repo,'client'=>$client];
}

function vp3_github_begin_v1(PDO $pdo,array $actor):array
{
    $user=vp3_github_user_v1($pdo,$actor);if(!vp3_github_ready_v1($pdo))throw new Vp3DevelopmentGitHubErrorV1('Run Database Upgrade first.',503);
    $app=vp3_github_app_v1();if(!$app)throw new Vp3DevelopmentGitHubErrorV1('The administrator must register the GitHub App first.',503);
    $callback=vp3_github_callback_v1();$state=bin2hex(random_bytes(32));$verifier=bin2hex(random_bytes(32));$row=vp3_github_row_v1($pdo,(int)$user['id']);
    $pending=['owner'=>(int)$user['id'],'state'=>$state,'verifier'=>$verifier,'expires'=>time()+600,'callback'=>$callback,
        'fingerprint'=>vp3_github_fingerprint_v1($app),'existing_grant'=>$row?hash('sha256',$row['authorization_key']):''];
    return ['pending'=>$pending,'url'=>'https://github.com/login/oauth/authorize?'.http_build_query(['client_id'=>$app['client_id'],'redirect_uri'=>$callback,
        'state'=>$state,'code_challenge'=>rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'='),'code_challenge_method'=>'S256','scope'=>'offline_access','prompt'=>'select_account'],'','&',PHP_QUERY_RFC3986)];
}
function vp3_github_complete_v1(PDO $pdo,array $actor,array $pending,array $query,?callable $post=null,?callable $get=null):void
{
    $live=vp3_github_user_v1($pdo,$actor);$state=$query['state']??null;$code=$query['code']??null;$app=vp3_github_app_v1();
    if(!is_string($state)||!is_string($pending['state']??null)||!hash_equals($pending['state'],$state)||($pending['owner']??null)!==(int)$live['id']
        ||($pending['expires']??0)<time()||($pending['callback']??'')!==vp3_github_callback_v1()||!$app||!hash_equals($pending['fingerprint']??'',vp3_github_fingerprint_v1($app)))
        throw new Vp3DevelopmentGitHubErrorV1('This GitHub sign-in expired or changed. Start again in Connections.',409);
    if(isset($query['error'])||!is_string($code)||!preg_match('/\A[A-Za-z0-9_-]{5,2048}\z/D',$code))throw new Vp3DevelopmentGitHubErrorV1('GitHub sign-in was not approved.',422);
    $token=vp3_github_token_fields_v1(vp3_github_post_v1('https://github.com/login/oauth/access_token',[
        'client_id'=>$app['client_id'],'client_secret'=>$app['client_secret'],'code'=>$code,'redirect_uri'=>$pending['callback'],'code_verifier'=>$pending['verifier']],$post));
    $client=new Vp3DevelopmentGitHubClientV1($token['access'],$get);$identity=$client->get('/user');vp3_github_store_grant_v1($pdo,$actor,$token,$identity,$pending);
}
function vp3_github_disconnect_v1(PDO $pdo,array $actor,string $revision):void
{
    $live=vp3_github_user_v1($pdo,$actor);$owner=(int)$live['id'];
    section12_owner_transaction($pdo,$owner,static function()use($pdo,$actor,$revision,$owner):void{
        vp3_github_user_v1($pdo,$actor);$row=vp3_github_row_v1($pdo,$owner,true);
        if(!$row||$row['status']==='disconnected'||!hash_equals(hash('sha256',$row['id'].'|'.$owner.'|'.$row['authorization_key']),$revision))throw new Vp3DevelopmentGitHubErrorV1('GitHub connection changed. Reload before disconnecting.',409);
        $pdo->prepare("UPDATE agent_connections_v1 SET status='disconnected',read_enabled=0,send_enabled=0,followups_enabled=0,access_token_enc='',refresh_token_enc='',access_expires_at=0,authorization_key=? WHERE id=? AND owner_user_id=?")->execute([bin2hex(random_bytes(32)),$row['id'],$owner]);
        vp3_github_clear_derived_v1($pdo,$owner);foreach([vp3_github_policy_key_v1($owner),'agent_github_refresh_v1.'.$owner] as $key)$pdo->prepare('DELETE FROM settings WHERE setting_key=?')->execute([$key]);
    });
}
function vp3_github_app_save_v1(PDO $pdo,array $actor,array $input,string $expected):void
{
    vp3_dev_pr_authorize_v1($pdo,$actor);$id=$input['client_id']??'';$secret=$input['client_secret']??'';$slug=$input['slug']??'';
    if(!is_string($id)||!preg_match('/\A[A-Za-z0-9_.-]{8,100}\z/D',$id)||!is_string($secret)||!preg_match('/\A[A-Za-z0-9_-]{20,500}\z/D',$secret)
        ||!is_string($slug)||!preg_match('/\A[a-z0-9-]{1,100}\z/D',$slug))throw new Vp3DevelopmentGitHubErrorV1('Enter the GitHub App client ID, secret and slug from its registration.',422);
    $app=['client_id'=>$id,'client_secret'=>$secret,'slug'=>$slug,'name'=>vp3_dev_pr_text_v1($input['name']??'VP3 GitHub',100)];
    $webhookSecret=null;if(array_key_exists('webhook_secret',$input)){
        require_once __DIR__.'/agent-github-webhooks-v1.php';$webhookSecret=vp3_github_webhook_secret_v1($input['webhook_secret']);
    }
    $cipher=ai_encrypt_secret(json_encode($app,JSON_THROW_ON_ERROR));
    section12_owner_transaction($pdo,(int)$actor['id'],static function()use($pdo,$actor,$expected,$cipher,$app,$webhookSecret):void{
        vp3_dev_pr_authorize_v1($pdo,$actor);$q=$pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=?'.($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));$q->execute(['connections_github_app_v1']);$old=$q->fetchColumn();
        if(!hash_equals(hash('sha256',$old===false?'':(string)$old),$expected))throw new Vp3DevelopmentGitHubErrorV1('GitHub App settings changed. Reload first.',409);
        $sql='INSERT INTO settings(setting_key,setting_value) VALUES(?,?) '.($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'ON CONFLICT(setting_key) DO UPDATE SET setting_value=excluded.setting_value':'ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
        $pdo->prepare($sql)->execute(['connections_github_app_v1',$cipher]);
        if($webhookSecret!==null)vp3_github_webhook_store_v1($pdo,$app,$webhookSecret);
    });
}
function vp3_github_manifest_v1(string $state):array
{
    return ['name'=>'VP3 GitHub '.substr($state,0,8),'url'=>vp3_github_callback_v1('/connections.php'),'redirect_url'=>vp3_github_callback_v1('/admin/github-app.php'),
        'callback_urls'=>[vp3_github_callback_v1()],'public'=>true,'description'=>'Private repository and pull-request progress in VP3.',
        'hook_attributes'=>['url'=>vp3_github_callback_v1('/api/github-webhook-v1.php'),'active'=>true],
        'default_permissions'=>['metadata'=>'read','checks'=>'read','actions'=>'read','pull_requests'=>'read','statuses'=>'read','contents'=>'read'],
        'default_events'=>['pull_request','pull_request_review','check_run','check_suite','workflow_run','status']];
}

function vp3_github_withdraw_v1(PDO $pdo,array $actor,array $expected,int $repository,bool $reauthorize):void
{
    $owner=(int)$actor['id'];
    section12_owner_transaction($pdo,$owner,static function()use($pdo,$actor,$expected,$owner,$repository,$reauthorize):void{
        $ctx=vp3_github_grant_v1($pdo,$actor,$expected['policy']['revision']);if(!hash_equals($ctx['stamp'],$expected['stamp']))throw new Vp3DevelopmentGitHubErrorV1('GitHub access changed.',409);
        if($reauthorize)$pdo->prepare("UPDATE agent_connections_v1 SET status='reauthorize' WHERE id=? AND owner_user_id=?")->execute([$ctx['row']['id'],$owner]);
        $policy=$ctx['policy'];$policy['repositories']=array_values(array_filter($policy['repositories'],static fn($r)=>$r['id']!==$repository));$policy['revision']=bin2hex(random_bytes(16));
        vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1($owner),$policy);vp3_github_clear_derived_v1($pdo,$owner);
    });
}
