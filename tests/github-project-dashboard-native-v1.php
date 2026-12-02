<?php
declare(strict_types=1);
require __DIR__.'/fixtures/github-dependencies-native-v1.php';
require __DIR__.'/../includes/github-project-dashboard-v1.php';
require __DIR__.'/../includes/admin-github-connection-status-v1.php';
function gp_read(array $f,string $cursor=''):array{return vp3_github_dashboard_v1($f['pdo'],$f['owner'],$cursor);}
function gp_snapshot(PDO $pdo):string
{
    $tables=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?$pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN):$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name<>'sqlite_sequence' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    sort($tables);$all=[];foreach($tables as $table){$rows=$pdo->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC);usort($rows,static fn($a,$b)=>strcmp(json_encode($a),json_encode($b)));$all[$table]=$rows;}return hash('sha256',json_encode($all,JSON_THROW_ON_ERROR));
}
function gp_record(array $f,int $position,array $replace):void
{
    $row=vp3_github_watch_row_v1($f['pdo'],1,$f['ids'][$position]);$record=json_decode(ai_decrypt_secret($row['record_enc']),true,32,JSON_THROW_ON_ERROR);
    $record=array_replace($record,$replace);$f['pdo']->prepare('UPDATE agent_github_watches_v1 SET record_enc=?,evidence_revision=? WHERE id=?')->execute([ai_encrypt_secret(json_encode($record,JSON_THROW_ON_ERROR)),bin2hex(random_bytes(16)),$row['id']]);
}
$f=gd_fixture();$pdo=$f['pdo'];gd_save($f,gd_review($f));$snapshot=gp_snapshot($pdo);$reads=count($GLOBALS['csgHttpReads']);$v=gp_read($f);
csg_check($v['counts']['total']===3&&$v['counts']['checks_passed']===3,'owner overview counts all current permitted saved watches');
csg_check($v['watches'][0]['head']!==''&&$v['watches'][0]['base_sha']!==''&&$v['watches'][0]['merge_authorized']===false&&!$v['merge_authorized'],'observed checks retain exact source commits and grant no merge authority');
$g=$v['groups']['items'][0];$nodes=array_column($g['dependencies']['nodes'],null,'watch_id');
csg_check($g['chat_url']==='https://cloud.example/chat.php?agent=7&conversation_id=11'&&$g['dependencies']['order']===array_reverse($f['ids']),'private project group points to its exact original Agent and Chat with stable reviewed order');
csg_check($nodes[$f['ids'][0]]['status']==='waiting_dependencies'&&$nodes[$f['ids'][2]]['status']==='observed_clear','dashboard preserves native transitive dependency blockers');
csg_check(gp_snapshot($pdo)===$snapshot&&count($GLOBALS['csgHttpReads'])===$reads&&$GLOBALS['csgDispatches']===0,'overview performs no storage writes, schema installs, provider calls or inference');
$text=json_encode($v);foreach(['access_token','refresh_token','authorization_key','client_secret','plan_enc','PRIVATE_RAW','source_context','message_body','scope_checks','fixture-owner-password','check_runs'] as $private)csg_check(!str_contains($text,$private),'projection excludes '.$private);
csg_session(2);$other=vp3_github_dashboard_v1($pdo,csg_user(2));csg_check(!$other['watches']&&!$other['groups']['items'],'administrator owner dashboard cannot see another owner’s saved sources');
csg_reject(fn()=>gp_read($f),'administrator role cannot impersonate a different owner at the service edge',[403]);csg_session(1);
$pdo->exec('UPDATE users SET account_access=0 WHERE id=1');csg_reject(fn()=>gp_read($f),'fresh account access is required',[403]);$pdo->exec('UPDATE users SET account_access=1 WHERE id=1');
$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['fixture'=>true];csg_reject(fn()=>gp_read($f),'participant sessions cannot open the private project dashboard',[403]);$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=null;
gp_record($f,0,['title'=>'<img src=x onerror=alert(1)> PRIVATE_TITLE','investigation'=>['log'=>'PRIVATE_RAW_LOG_SENTINEL']]);$v=gp_read($f);$card=array_column($v['watches'],null,'id')[$f['ids'][0]];
csg_check(str_contains($card['title'],'<img')&&!str_contains(json_encode($card),'PRIVATE_RAW_LOG_SENTINEL'),'provider title remains literal data while investigations stay out of the overview');
foreach([
    ['counts'=>['success'=>0],'state'=>'passed'],['checks_omitted'=>true],['counts'=>['success'=>2,'cancelled'=>1]],['mergeable'=>null],
] as $replace){$f=gd_fixture();gp_record($f,0,$replace);$card=array_column(gp_read($f)['watches'],null,'id')[$f['ids'][0]];csg_check($card['category']==='unverified','missing, omitted, cancelled or unknown evidence cannot become passing checks');}
foreach(['failure'=>'failing','running'=>'waiting','conflict'=>'attention','draft'=>'review','merged'=>'merged','closed'=>'closed'] as $state=>$category){$f=gd_fixture();$GLOBALS['csgPrStates'][17]=$state;gd_refresh($f);$card=array_column(gp_read($f)['watches'],null,'id')[$f['ids'][0]];csg_check($card['category']===$category,'saved '.$state.' observation maps to '.$category);}
$f=gd_fixture();$pdo->prepare('UPDATE agent_github_watches_v1 SET last_success_epoch=?')->execute([time()-301]);csg_check(gp_read($f)['counts']['unverified']===3,'stale source observations cannot remain passing');
$f=gd_fixture();$pdo->exec('UPDATE agent_github_watch_worker_v1 SET last_started_epoch=0,last_finished_epoch=0');csg_check(gp_read($f)['counts']['unverified']===3,'unobserved background worker prevents a current status claim');
$f=gd_fixture();$row=vp3_github_watch_row_v1($pdo,1,$f['ids'][0]);vp3_github_watch_control_v1($pdo,$f['owner'],$row['id'],$row['revision'],'pause');csg_check(gp_read($f)['counts']['inactive']===1,'paused watches stay visible with an explicit inactive status');
$f=gd_fixture();$grant=vp3_github_grant_v1($pdo,$f['owner']);$policy=$grant['policy'];$policy['repositories']=[];vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(1),$policy);$v=gp_read($f);
csg_check($v['counts']['unverified']===3&&!str_contains(json_encode($v['watches']),'fixture/private-repo')&&!str_contains(json_encode($v['watches']),'PRIVATE_PR'),'withdrawn repository access redacts saved source identities');
$f=gd_fixture();$policy=vp3_github_grant_v1($pdo,$f['owner'])['policy'];$policy['agent_read']=false;vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(1),$policy);csg_check(gp_read($f)['groups']['items']===[],'private Chat groups require the owner’s current Agent-read permission');
$f=gd_fixture();$pdo->exec('UPDATE chat_conversations SET is_shared=1 WHERE id=11');csg_check(gp_read($f)['groups']['items']===[],'a newly shared Chat cannot expose a formerly private watch group');
$f=gd_fixture();$pdo->exec("UPDATE chat_messages SET context_json='{}'");csg_check(gp_read($f)['groups']['items']===[],'a removed original Chat marker withdraws its project group');
// Interleave revocations after the first private source read. Final checks must fence all disclosure.
foreach(['grant','watch','plan','group','chat','account'] as $race){
    $f=gd_fixture();gd_save($f,gd_review($f));$fired=false;$seen=0;
    $pdo->beforeStatement=static function($sql,$params,$db)use($race,&$fired,&$seen):void{
        if($fired||!str_contains($sql,"SELECT context_json FROM chat_messages"))return;if(++$seen<2)return;$fired=true;
        match($race){
            'grant'=>vp3_github_save_setting_v1($db,vp3_github_policy_key_v1(1),array_replace(vp3_github_grant_v1($db,csg_user())['policy'],['agent_read'=>false])),
            'watch'=>$db->exec("UPDATE agent_github_watches_v1 SET evidence_revision='changed'"),
            'plan'=>$db->exec("UPDATE chat_github_dependencies_v1 SET revision='changed'"),
            'group'=>$db->exec('DELETE FROM chat_github_watch_groups_v1'),
            'chat'=>$db->exec('UPDATE chat_conversations SET is_shared=1 WHERE id=11'),
            'account'=>$db->exec('UPDATE users SET is_active=0 WHERE id=1'),
        };
    };
    csg_reject(fn()=>gp_read($f),'mid-projection '.$race.' change withdraws the entire response',[403,409]);$pdo->beforeStatement=null;csg_check($fired,'race hook exercised '.$race);
}
$f=gd_fixture();$pdo->exec('DROP TABLE chat_github_dependencies_v1');$v=gp_read($f);csg_check($v['counts']['total']===3&&$v['groups']['items'][0]['dependencies']['reason']==='upgrade_required'&&!vp3_github_dependencies_ready_v1($pdo),'missing optional dependency storage preserves watches without installing a migration');vp3_github_dependencies_install_v1($pdo);
// Repeated groups legitimately refer to the same bounded watch set; pagination must not lose them.
$f=gd_fixture();$row=$pdo->query('SELECT * FROM chat_github_watch_groups_v1')->fetch(PDO::FETCH_ASSOC);$keys=array_keys($row);
for($i=0;$i<12;$i++){$copy=$row;$copy['id']=bin2hex(random_bytes(16));$copy['request_id']=bin2hex(random_bytes(16));$copy['created_epoch']=time()+$i+1;
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(11,NULL,'assistant','PRIVATE_CHAT_BODY',?)")->execute([json_encode(['chat_github_watch_group_id'=>$copy['id']])]);$copy['message_id']=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO chat_github_watch_groups_v1('.implode(',',$keys).') VALUES('.implode(',',array_fill(0,count($keys),'?')).')')->execute(array_values($copy));
}
$a=gp_read($f);$b=gp_read($f,$a['groups']['next_cursor']);csg_check(count($a['groups']['items'])===10&&count($b['groups']['items'])===3&&$b['groups']['next_cursor']===null&&count(array_unique(array_column(array_merge($a['groups']['items'],$b['groups']['items']),'id')))===13,'stable bounded group pagination returns every permitted group exactly once');
csg_reject(fn()=>gp_read($f,'bad-cursor'),'malformed group cursors cannot become SQL inputs',[422]);
// Admin sees VP3 identity plus saved status, never GitHub account identity or source content.
$f=gd_fixture();csg_session(2);$snapshot=gp_snapshot($pdo);$reads=count($GLOBALS['csgHttpReads']);$admin=vp3_admin_github_connection_status_v1($pdo,csg_user(2));
csg_check($admin['users']===[['user_id'=>3,'display_name'=>'Other owner','status'=>'disconnected'],['user_id'=>2,'display_name'=>'Admin','status'=>'disconnected'],['user_id'=>1,'display_name'=>'Owner','status'=>'connected']],'Admin projection contains only VP3 user identity and a saved connection status');
csg_check(gp_snapshot($pdo)===$snapshot&&count($GLOBALS['csgHttpReads'])===$reads&&!str_contains(json_encode($admin),'fixture-owner'),'Admin status performs no writes or GitHub reads and does not disclose a GitHub login');
$pdo->exec("UPDATE agent_connections_v1 SET status='error',access_token_enc='POISON_SECRET',account_email='PRIVATE_ACCOUNT' WHERE owner_user_id=1");$admin=vp3_admin_github_connection_status_v1($pdo,csg_user(2));csg_check($admin['users'][2]['status']==='reauthorize'&&!str_contains(json_encode($admin),'POISON_SECRET')&&!str_contains(json_encode($admin),'PRIVATE_ACCOUNT'),'Admin status works without decrypting credentials and maps invalid saved grants to reconnect');
$pdo->exec("UPDATE users SET role='member' WHERE id=2");csg_reject(fn()=>vp3_admin_github_connection_status_v1($pdo,csg_user(2)),'fresh Admin role loss withdraws status access',[403]);$pdo->exec("UPDATE users SET role='admin' WHERE id=2");
$GLOBALS['csgDenied']=['users.manage'];csg_reject(fn()=>vp3_admin_github_connection_status_v1($pdo,csg_user(2)),'Admin user-list permission remains required',[403]);$GLOBALS['csgDenied']=[];
for($i=4;$i<=25;$i++)$pdo->prepare("INSERT INTO users(id,is_active,password_hash,role,display_name) VALUES(?,1,'fixture','member',?)")->execute([$i,'Owner '.$i]);
$a=vp3_admin_github_connection_status_v1($pdo,csg_user(2));$b=vp3_admin_github_connection_status_v1($pdo,csg_user(2),$a['next_before']);csg_check(count($a['users'])===20&&count($b['users'])===5&&count(array_unique(array_column(array_merge($a['users'],$b['users']),'user_id')))===25,'Admin pagination is bounded and does not lose users');
$pdo->exec('DROP TABLE agent_connections_v1');$admin=vp3_admin_github_connection_status_v1($pdo,csg_user(2));csg_check(!$admin['available']&&$admin['users']===[]&&!table_exists('agent_connections_v1'),'missing Admin status storage requests Database Upgrade without a read-side install');
echo 'GITHUB_PROJECT_DASHBOARD_NATIVE_V1=PASS '.($GLOBALS['csgChecks']??0).' checks; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).PHP_EOL;
