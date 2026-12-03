<?php
declare(strict_types=1);
require __DIR__.'/fixtures/github-release-native-v1.php';
if(!class_exists('ZipArchive'))throw new RuntimeException('Native ZIP acceptance requires ZipArchive; do not skip this release gate.');
$f=r10_fixture();$GLOBALS['r10Mode']='normal';$proof=vp3_github_release_inspect_v1($f['release_context'],'r10_get');$data=$f['build'];
$verified=vp3_github_release_verify_zip_v1($data['archive'],$proof,$proof['policy'],$proof['source_files']);
csg_check($verified['complete_source_verified']&&$verified['product']==='cloud'&&$verified['file_count']>5,'the real ZIP verifies every eligible tracked source file against its Git blob and SHA-256 manifest');
csg_check($verified['package_sha256']===$data['package_sha256']&&$verified['package_bytes']===filesize($data['archive']),'actual archive bytes and length bind the verified official artifact');
csg_check($verified['requires_database_upgrade']&&!$verified['database_rollback_verified']&&!$verified['native_signature_verified'],'file integrity does not certify a database rollback or native installer signature');
function r10_variant(array $data,callable $change):string
{
    $path=dirname($data['archive']).'/variant-'.bin2hex(random_bytes(5)).'.zip';copy($data['archive'],$path);$zip=new ZipArchive();if($zip->open($path)!==true)throw new RuntimeException('Cannot open variant.');$change($zip);$zip->close();return $path;
}
function r10_manifest_change(ZipArchive $zip,callable $change):void
{
    $manifest=json_decode($zip->getFromName('VP3_RELEASE_MANIFEST.json'),true,64,JSON_THROW_ON_ERROR);$change($manifest,$zip);$zip->addFromString('VP3_RELEASE_MANIFEST.json',json_encode($manifest,JSON_THROW_ON_ERROR));
}
function r10_reject_zip(array $data,array $proof,string $path,string $label):void
{
    // Rebind the outer digest as a malicious/broken producer could. This must
    // exercise inner source/manifest verification rather than the outer checksum.
    $proof['package_sha256']=hash_file('sha256',$path);$proof['artifact_bytes']=filesize($path);csg_reject(fn()=>vp3_github_release_verify_zip_v1($path,$proof,$proof['policy'],$proof['source_files']),$label,[409,422]);
}
foreach(['../escape.php','/absolute.php','directory\\file.php','C:/escape.php','index.php/../escape','private/extra.php'] as $name){$path=r10_variant($data,static fn($zip)=>$zip->addFromString($name,'not source'));r10_reject_zip($data,$proof,$path,'archive validation refuses unsafe or undeclared source paths');}
$path=r10_variant($data,static fn($zip)=>$zip->addFromString('INDEX.php','case conflict'));r10_reject_zip($data,$proof,$path,'case-conflicting archive entries cannot be deployed ambiguously');
$path=r10_variant($data,static function($zip):void{$zip->addFromString('linked.php','index.php');$zip->setExternalAttributesName('linked.php',ZipArchive::OPSYS_UNIX,0120777<<16);});r10_reject_zip($data,$proof,$path,'archive symlinks are rejected without extraction');
$path=r10_variant($data,static fn($zip)=>$zip->deleteName('VP3_RELEASE_MANIFEST.json'));r10_reject_zip($data,$proof,$path,'an old or partial package without the full-source manifest cannot qualify');
foreach(['commit'=>str_repeat('a',40),'tree_sha'=>str_repeat('b',40),'repository'=>'foreign/private-repo','producer_run_id'=>99,'producer_run_attempt'=>1,'product'=>'homeserver','policy_blob_sha1'=>str_repeat('c',40)] as $field=>$value){$path=r10_variant($data,static function($zip)use($field,$value):void{r10_manifest_change($zip,static function(&$m)use($field,$value):void{$m[$field]=$value;});});r10_reject_zip($data,$proof,$path,'manifest rejects changed '.$field);}
$path=r10_variant($data,static fn($zip)=>$zip->addFromString('index.php','tampered application'));r10_reject_zip($data,$proof,$path,'changed file bytes cannot match the committed file hashes');
$path=r10_variant($data,static function($zip):void{r10_manifest_change($zip,static function(&$m,$z):void{$content='forged but self-consistent manifest';$z->addFromString('index.php',$content);foreach($m['files'] as &$row)if($row['path']==='index.php'){$m['total_bytes']+=strlen($content)-$row['bytes'];$row['bytes']=strlen($content);$row['sha256']=hash('sha256',$content);}$m['file_count']=count($m['files']);});});r10_reject_zip($data,$proof,$path,'forged SHA-256 manifest cannot replace the independently verified Git blob');
$path=r10_variant($data,static function($zip):void{r10_manifest_change($zip,static function(&$m,$z):void{$z->deleteName('chat.php');foreach($m['files'] as $i=>$row)if($row['path']==='chat.php'){$m['total_bytes']-=$row['bytes'];unset($m['files'][$i]);}$m['files']=array_values($m['files']);$m['file_count']=count($m['files']);});});r10_reject_zip($data,$proof,$path,'a self-consistent patch ZIP still fails complete-source inclusion');
$path=r10_variant($data,static function($zip):void{r10_manifest_change($zip,static function(&$m):void{$m['files'][]=$m['files'][0];$m['file_count']++;$m['total_bytes']+=$m['files'][0]['bytes'];});});r10_reject_zip($data,$proof,$path,'manifest duplicates cannot hide omitted deployment files');
$wrong=$proof;$wrong['package_sha256']=str_repeat('f',64);csg_reject(fn()=>vp3_github_release_verify_zip_v1($data['archive'],$wrong,$proof['policy'],$proof['source_files']),'a changed outer archive digest fails before source acceptance',[409]);
$native=$proof['policy'];$native['product']='homeserver';$native['artifact_kind']='installer_zip';$native['packaging_rules']='native-homeserver-build-v1';csg_reject(fn()=>vp3_github_release_verify_zip_v1($data['archive'],$proof,$native,$proof['source_files']),'Cloud source bytes cannot be presented as a HomeServer installer',[409]);
csg_reject(fn()=>vp3_github_release_verify_zip_v1($data['archive'],array_replace($proof,['artifact_bytes'=>1]),$proof['policy'],$proof['source_files']),'provider artifact byte length must match the actual archive',[409]);
echo 'GITHUB_RELEASE_PACKAGE_V1=PASS '.($GLOBALS['csgChecks']??0).' checks'.PHP_EOL;
