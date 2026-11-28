<?php
declare(strict_types=1);
require __DIR__.'/fixtures/profile-webmcp-discovery-v110.php';
require dirname(__DIR__).'/includes/profile-webmcp-v100.php';
require dirname(__DIR__).'/includes/profile-webmcp-external-v120.php';
require dirname(__DIR__).'/includes/profile-webmcp-tool-router-v191.php';
set_error_handler(static function($n,$m,$f,$l){throw new ErrorException($m,0,$n,$f,$l);});
$dsn=(string)getenv('VP3_TEST_MYSQL_DSN');$server=null;$database=null;
if(str_starts_with($dsn,'mysql:')){
    $server=new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:'root',(string)getenv('VP3_TEST_MYSQL_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $database='vp3_discovery_'.bin2hex(random_bytes(6));$server->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $pdo=new PDO(preg_replace('/;dbname=[^;]+/','',$dsn).';dbname='.$database,getenv('VP3_TEST_MYSQL_USER')?:'root',(string)getenv('VP3_TEST_MYSQL_PASS'));
}else $pdo=new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);$GLOBALS['discovery_pdo']=$pdo;
$root=sys_get_temp_dir().'/vp3-discovery-'.bin2hex(random_bytes(6));define('STONEFELLOW_ROOT',$root);$checks=0;
function dc(bool $ok,string $why): void{if(!$ok)throw new RuntimeException($why);$GLOBALS['checks']++;}
function dd(callable $read,int $code,string $why): void{try{$read();}catch(RuntimeException $e){if($e instanceof PDOException)throw $e;dc($e->getCode()===$code,$why);return;}throw new RuntimeException($why);}
function discovery_dump(PDO $pdo): string{$out=[];foreach(['users','user_profiles','user_agents','role_permissions','vp3_radar_properties'] as $t)$out[$t]=$pdo->query('SELECT * FROM '.$t.' ORDER BY 1,2')->fetchAll();return json_encode($out,JSON_THROW_ON_ERROR);}
try{
    discovery_fixture_schema_v110($pdo);discovery_fixture_media_v110($root);
    $profile=profile_for_user($pdo,1,false);$property=vp3_radar_external_property_by_key($pdo,str_repeat('a',40));
    $before=discovery_dump($pdo);$catalog=vp3_profile_webmcp_tool_catalog_v100();
    foreach(['native_profile','external_site'] as $surface){
        $manifest=$surface==='native_profile'?vp3_profile_webmcp_manifest_v100($pdo,$profile,null):vp3_profile_webmcp_external_manifest_v120($pdo,$property,$profile);
        $transport=$surface==='external_site'?['property'=>$property,'origin'=>'https://site.example']:[];
        foreach(VP3_PROFILE_WEBMCP_DISCOVERY_TOOLS_V110 as $tool){
            dc(in_array($tool,$manifest['allowed_tools'],true)&&$catalog[$tool]['annotations']['readOnlyHint']&&!$catalog[$tool]['annotations']['consequentialHint'],'all four discovery tools use read-only catalog and surface policy');
            $payload=vp3_profile_webmcp_discover_v110($pdo,$profile,null,$manifest,$surface,$tool,$transport);
            dc(!str_contains(json_encode($payload),'SECRET')&&!str_contains(json_encode($payload),'instructions'),'operational/private/domain data never projects');
            if($tool==='vp3.profile.links.list')dc($payload['links']===[['label'=>'website','url'=>'https://public.example']],'safe links reuse canonical public projection');
            if($tool==='vp3.profile.media.get')dc(str_contains($payload['media']->avatar_url,'/api/profile-media.php?')&&str_contains($payload['media']->cover_url,'bucket=profile-covers'),'media uses canonical public resolver for current and legacy paths');
            if($tool==='vp3.agent.get')dc($payload['agent']['ai_representative']===true&&$payload['agent']['id']===11,'Agent discovery is explicitly AI and needs no chat creation');
            if($tool==='vp3.profile.public_state.get')foreach($payload['public_state'] as $flag)dc(is_bool($flag),'public state contains booleans only');
        }
    }
    dc(discovery_dump($pdo)===$before,'discovery preserves every canonical fixture row');
    $manifest=vp3_profile_webmcp_manifest_v100($pdo,$profile,null);$tool='vp3.profile.links.list';
    foreach([null,['id'=>1],['id'=>2,'role'=>'admin']] as $viewer){
        $pdo->exec('UPDATE user_profiles SET is_public=0 WHERE user_id=1');
        dd(fn()=>vp3_profile_webmcp_discover_v110($pdo,$profile,$viewer,$manifest,'native_profile',$tool),404,'private profiles stay private for guests, owners and admins');
        $pdo->exec('UPDATE user_profiles SET is_public=1 WHERE user_id=1');
    }
    $pdo->exec('UPDATE users SET is_active=0 WHERE id=1');dd(fn()=>vp3_profile_webmcp_discover_v110($pdo,$profile,null,$manifest,'native_profile',$tool),404,'inactive accounts fail closed');$pdo->exec('UPDATE users SET is_active=1 WHERE id=1');
    $GLOBALS['discovery_profile_race']=static fn()=>$pdo->exec('UPDATE user_profiles SET is_public=0 WHERE user_id=1');
    dd(fn()=>vp3_profile_webmcp_discover_v110($pdo,$profile,null,$manifest,'native_profile',$tool),404,'unpublishing during projection withholds stale data');$pdo->exec('UPDATE user_profiles SET is_public=1 WHERE user_id=1');
    $GLOBALS['discovery_profile_race']=static fn()=>$pdo->exec("UPDATE user_profiles SET website_url='https://changed.example' WHERE user_id=1");
    dd(fn()=>vp3_profile_webmcp_discover_v110($pdo,$profile,null,$manifest,'native_profile',$tool),409,'changed public data requires a new read');$pdo->exec("UPDATE user_profiles SET website_url='https://public.example' WHERE user_id=1");
    $transport=['property'=>$property,'origin'=>'https://site.example'];$external=vp3_profile_webmcp_external_manifest_v120($pdo,$property,$profile);
    foreach(['is_active=0','owner_user_id=2',"domain='changed.example'"] as $change){
        $GLOBALS['discovery_profile_race']=static fn()=>$pdo->exec('UPDATE vp3_radar_properties SET '.$change.' WHERE id=101');
        try{vp3_profile_webmcp_discover_v110($pdo,$profile,null,$external,'external_site',$tool,$transport);throw new LogicException('Scope changes must fail.');}catch(RuntimeException $e){dc(true,'connected site pause/transfer/origin change cannot release stale data');}
        $pdo->exec("UPDATE vp3_radar_properties SET is_active=1,owner_user_id=1,domain='site.example' WHERE id=101");
    }
    $GLOBALS['discovery_agent_race']=static fn()=>$pdo->exec("DELETE FROM role_permissions WHERE permission_key='profile_chat.access'");
    dd(fn()=>vp3_profile_webmcp_discover_v110($pdo,$profile,null,$manifest,'native_profile','vp3.agent.get'),404,'mid-read Agent permission revocation withholds the identity result');$pdo->exec("INSERT INTO role_permissions VALUES('member','profile_chat.access')");
    $pdo->exec('UPDATE user_profiles SET share_visit_identity=1 WHERE user_id=2');
    foreach([false,true] as $disclose){
        $pdo->exec('UPDATE user_profiles SET share_visit_identity='.(int)$disclose.' WHERE user_id=2');
        $viewer=profile_user_row($pdo,2);$m=vp3_profile_webmcp_manifest_v100($pdo,$profile,$viewer);
        $state=vp3_profile_webmcp_discover_v110($pdo,$profile,$viewer,$m,'native_profile','vp3.profile.public_state.get')['public_state'];
        dc($state['viewer_authenticated']&&$state['viewer_identity_disclosed']===$disclose,'visitor identity follows canonical disclosure choice without identity data');
        $state=vp3_profile_webmcp_discover_v110($pdo,$profile,$viewer,$external,'external_site','vp3.profile.public_state.get',$transport)['public_state'];
        dc(!$state['viewer_authenticated']&&!$state['viewer_identity_disclosed']&&!$state['rewards_available'],'external discovery never borrows signed-in personal scope');
    }
    $pdo->exec('UPDATE users SET is_active=0 WHERE id=2');
    $inactive=vp3_profile_webmcp_discover_v110($pdo,$profile,['id'=>2],$manifest,'native_profile','vp3.profile.public_state.get')['public_state'];
    dc(!$inactive['viewer_authenticated']&&!$inactive['viewer_identity_disclosed']&&!$inactive['rewards_available'],'suspended viewers cannot retain authenticated discovery flags');$pdo->exec('UPDATE users SET is_active=1 WHERE id=2');
    foreach(['/private/SECRET.png','/uploads/avatars/../SECRET.png','https://example.com/image.png','/uploads/avatars/missing.png'] as $bad)dc(vp3_profile_webmcp_media_v110(['avatar_path'=>$bad])===[],'private, traversed, remote and missing media paths stay absent');
    mkdir($root.'/private');file_put_contents($root.'/private/SECRET.png','private');symlink($root.'/private/SECRET.png',$root.'/uploads/avatars/escape.png');
    dc(vp3_profile_webmcp_media_v110(['avatar_path'=>'/uploads/avatars/escape.png'])===[],'media symlink cannot escape the approved bucket');
    dc(json_encode(vp3_profile_webmcp_discover_v110($pdo,$profile,null,$manifest,'native_profile','vp3.profile.media.get'))!==false,'media payload remains JSON serializable');
    $pdo->beginTransaction();dd(fn()=>vp3_profile_webmcp_discover_v110($pdo,$profile,null,$manifest,'native_profile',$tool),503,'inherited snapshots cannot serve current publication authority');$pdo->rollBack();
    foreach(['agent_brain','invalid'] as $bad)dd(fn()=>vp3_profile_webmcp_discover_v110($pdo,$profile,null,$manifest,$bad,$tool),403,'observation surfaces cannot execute discovery');
    echo 'PROFILE_WEBMCP_DISCOVERY_V110=PASS ('.$checks.' checks, '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).')'.PHP_EOL;
}finally{
    if(is_dir($root)){foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $f){if($f->isDir()&&!$f->isLink())rmdir($f->getPathname());else unlink($f->getPathname());}rmdir($root);}
    if($server&&$database)$server->exec('DROP DATABASE '.$database);
}
