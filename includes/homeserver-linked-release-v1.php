<?php
declare(strict_types=1);
require_once __DIR__.'/github-release-coordination-schema-v1.php';require_once __DIR__.'/github-release-compatibility-v1.php';
function vp3_homeserver_linked_evidence_v1(array $raw,string $portableHash):array
{
    $e=$raw['linked_release']??null;$identity=$e['compiled_identity']??null;
    if(!is_array($e)||array_diff(array_keys($e),['contract','product','release_commit','tree_sha','compiled_identity','protocols','running_binary_sha256','signature_verified'])||($e['contract']??null)!=='vp3.linked-release-evidence.v1'||($e['product']??null)!=='homeserver'||($e['signature_verified']??null)!==false||!is_array($identity)||array_diff(array_keys($identity),['contract','product','commit','tree_sha','policy_sha256'])||($identity['contract']??null)!=='vp3.release.identity.v1'||($identity['product']??null)!=='homeserver')throw new DomainException('Native build identity evidence is invalid.',422);
    foreach([$e['release_commit']??null,$e['tree_sha']??null,$identity['commit']??null,$identity['tree_sha']??null] as $sha)if(!is_string($sha)||!preg_match('/\A[a-f0-9]{40}\z/D',$sha))throw new DomainException('Native exact source identity is required.',422);
    foreach([$portableHash,$identity['policy_sha256']??null,$e['running_binary_sha256']??null] as $sha)if(!is_string($sha)||!preg_match('/\A[a-f0-9]{64}\z/D',$sha))throw new DomainException('Native binary and policy digests are required.',422);
    if($e['release_commit']!==($raw['source_commit']??null)||$e['tree_sha']!==($raw['source_tree']??null)||$identity['tree_sha']!==$e['tree_sha']||($raw['files']['HomeServer.exe']??null)!==$portableHash||$e['running_binary_sha256']!==$portableHash||!is_int($raw['current_schema_version']??null)||$raw['current_schema_version']<1||$raw['current_schema_version']>1000000)throw new DomainException('Native evidence does not match this uploaded portable binary and source.',422);
    if($identity['commit']!==$e['release_commit']&&(($raw['certification_reused_without_source_changes']??null)!==true||($raw['certified_build_commit']??null)!==$identity['commit']))throw new DomainException('Reused native build lacks exact-tree certification.',422);
    $e['compiled_identity']=vp3_github_linked_identity_v1($identity);$e['protocols']=vp3_github_linked_contract_v1($e['protocols']??null,'homeserver');if($identity['policy_sha256']!==vp3_github_linked_policy_digest_v1($e['protocols']))throw new DomainException('Native protocol declarations differ from the compiled identity.',422);$e['required_schema_version']=$raw['current_schema_version'];return $e;
}
function vp3_homeserver_linked_upload_v1(array $file,string $portableHash):?array
{
    if(($file['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE)return null;
    if(($file['error']??-1)!==UPLOAD_ERR_OK||!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name'])||filesize($file['tmp_name'])>32768)throw new DomainException('Choose the bounded certified native RELEASE.json file.',422);
    $bytes=file_get_contents($file['tmp_name']);if(str_starts_with($bytes,"\xEF\xBB\xBF"))$bytes=substr($bytes,3);$raw=json_decode($bytes,true,32,JSON_THROW_ON_ERROR);if(!is_array($raw)||array_is_list($raw))throw new DomainException('Choose valid native release evidence.',422);return vp3_homeserver_linked_evidence_v1($raw,$portableHash);
}
function vp3_homeserver_linked_public_v1(PDO $pdo,array $release):?array
{
    if(empty($release['is_published'])||!vp3_github_linked_ready_v1($pdo))return null;
    $q=$pdo->prepare('SELECT evidence_json FROM homeserver_linked_release_evidence_v1 WHERE release_id=?');$q->execute([(int)$release['id']]);$raw=$q->fetchColumn();$q->closeCursor();if(!is_string($raw)||strlen($raw)>32768)return null;
    try{
        $e=json_decode($raw,true,32,JSON_THROW_ON_ERROR);$keys=['contract','product','release_commit','tree_sha','compiled_identity','protocols','running_binary_sha256','signature_verified','required_schema_version'];
        if(!is_array($e)||count($e)!==count($keys)||array_diff(array_keys($e),$keys)||($e['contract']??null)!=='vp3.linked-release-evidence.v1'||($e['product']??null)!=='homeserver'||($e['signature_verified']??null)!==false||($e['running_binary_sha256']??null)!==($release['portable_sha256']??null)||!is_int($e['required_schema_version']??null)||$e['required_schema_version']<1||$e['required_schema_version']>1000000)return null;
        foreach(['release_commit'=>40,'tree_sha'=>40,'running_binary_sha256'=>64] as $field=>$length)if(!is_string($e[$field]??null)||!preg_match('/\A[a-f0-9]{'.$length.'}\z/D',$e[$field]))return null;
        $e['compiled_identity']=vp3_github_linked_identity_v1($e['compiled_identity']??null);$e['protocols']=vp3_github_linked_contract_v1($e['protocols']??null,'homeserver');
        if($e['compiled_identity']['tree_sha']!==$e['tree_sha']||$e['compiled_identity']['policy_sha256']!==vp3_github_linked_policy_digest_v1($e['protocols']))return null;
        return array_intersect_key($e,array_flip($keys));
    }catch(Throwable){return null;}
}
