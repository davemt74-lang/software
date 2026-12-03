<?php
declare(strict_types=1);
require_once __DIR__.'/github-release-native-v1.php';require_once __DIR__.'/../../includes/github-release-coordination-v1.php';
function rc_fixture():array
{
    if(isset($GLOBALS['csgPdo']))foreach(['agent_github_linked_plans_v1','homeserver_linked_release_evidence_v1','homeserver_https_sessions','homeserver_releases'] as $table)$GLOBALS['csgPdo']->exec('DROP TABLE IF EXISTS '.$table);
    $f=r10_service();$pdo=$f['pdo'];vp3_github_linked_install_v1($pdo);$v=r10_approve($f,r10_prepare($f,r10_review($f)));
    $pdo->exec('CREATE TABLE homeserver_releases(id INTEGER PRIMARY KEY,version VARCHAR(64),channel VARCHAR(20),portable_sha256 CHAR(64),is_published INTEGER)');
    $pdo->exec('CREATE TABLE homeserver_https_sessions(user_id INTEGER PRIMARY KEY,device_id VARCHAR(100),status VARCHAR(20),session_token_hash CHAR(64),capabilities_json TEXT,last_seen_at DATETIME)');
    $cloud=json_decode(file_get_contents(dirname(__DIR__,2).'/VP3_LINKED_RELEASE.json'),true);$home=$cloud;$home['product']='homeserver';$home['peer']='cloud';$id=['contract'=>'vp3.release.identity.v1','product'=>'homeserver','commit'=>str_repeat('b',40),'tree_sha'=>str_repeat('c',40),'policy_sha256'=>vp3_github_linked_policy_digest_v1($home)];
    $e=['contract'=>'vp3.linked-release-evidence.v1','product'=>'homeserver','release_commit'=>$id['commit'],'tree_sha'=>$id['tree_sha'],'compiled_identity'=>$id,'protocols'=>$home,'running_binary_sha256'=>str_repeat('d',64),'signature_verified'=>false,'required_schema_version'=>83];
    $pdo->prepare('INSERT INTO homeserver_releases(id,version,channel,portable_sha256,is_published) VALUES(7,?,?,?,1)')->execute(['2.4.0','stable',$e['running_binary_sha256']]);$pdo->prepare('INSERT INTO homeserver_linked_release_evidence_v1(release_id,evidence_json) VALUES(7,?)')->execute([json_encode($e)]);
    $report=['state'=>'reported','identity'=>$id,'protocols'=>$home,'mode'=>'frozen','running_build_sha256'=>$e['running_binary_sha256'],'provenance'=>'paired_device_report','signature_verified'=>false,'runtime_health_verified'=>false,'schema_version'=>83];
    $pdo->prepare('INSERT INTO homeserver_https_sessions(user_id,device_id,status,session_token_hash,capabilities_json,last_seen_at) VALUES(1,?,?,?, ?,?)')->execute(['fixture-home','active',str_repeat('e',64),json_encode(['linked_release'=>$report]),gmdate('Y-m-d H:i:s')]);
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($f['build']['directory'],FilesystemIterator::SKIP_DOTS)) as $file){if(!$file->isFile())continue;$relative=substr($file->getPathname(),strlen($f['build']['directory'])+1);$to=STONEFELLOW_ROOT.'/'.$relative;if(!is_dir(dirname($to)))mkdir(dirname($to),0700,true);copy($file->getPathname(),$to);}
    return $f+['cloud_release'=>$v,'native_evidence'=>$e,'native_report'=>$report];
}
function rc_scope(array $f):array{return [$f['pdo'],$f['owner'],7,11,$f['group']['id']];}
function rc_review(array $f,?string $request=null):array{return vp3_github_linked_review_v1(...array_merge(rc_scope($f),[$f['cloud_release']['id'],7,$request??bin2hex(random_bytes(16))]));}
function rc_approve(array $f,array $v):array{return vp3_github_linked_approve_v1(...array_merge(rc_scope($f),[$v['id'],$v['revision'],$v['review_revision']]));}
function rc_observe(array $f,array $v):array{return vp3_github_linked_observe_v1(...array_merge(rc_scope($f),[$v['id'],$v['revision']]));}

function rc_publish_report(array $f,array $report,int $id=8):void
{
    $e=['contract'=>'vp3.linked-release-evidence.v1','product'=>'homeserver','release_commit'=>$report['identity']['commit'],'tree_sha'=>$report['identity']['tree_sha'],'compiled_identity'=>$report['identity'],'protocols'=>$report['protocols'],'running_binary_sha256'=>$report['running_build_sha256'],'signature_verified'=>false,'required_schema_version'=>83];
    $f['pdo']->prepare('INSERT INTO homeserver_releases(id,version,channel,portable_sha256,is_published) VALUES(?,?,?,?,1)')->execute([$id,'2.5.0','stable',$e['running_binary_sha256']]);$f['pdo']->prepare('INSERT INTO homeserver_linked_release_evidence_v1(release_id,evidence_json) VALUES(?,?)')->execute([$id,json_encode($e)]);
}
