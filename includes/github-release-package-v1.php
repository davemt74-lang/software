<?php
declare(strict_types=1);

const VP3_GITHUB_RELEASE_ZIP_MAX_V1=134217728;
const VP3_GITHUB_RELEASE_CONTENT_MAX_V1=268435456;
function vp3_github_release_path_v1(mixed $path):string
{
    if(!is_string($path)||$path===''||strlen($path)>500||!mb_check_encoding($path,'UTF-8')||preg_match('~[\\\\:\x00-\x1f\x7f]|[\p{Cc}\p{Cf}]~u',$path)||str_starts_with($path,'/')||str_ends_with($path,'/'))throw new DomainException('Package paths must be exact safe relative file paths.',422);
    foreach(explode('/',$path) as $part)if(in_array($part,['','.','..'],true))throw new DomainException('Package paths cannot traverse directories.',422);
    return $path;
}
function vp3_github_release_eligible_v1(string $path):bool
{
    $parts=explode('/',$path);$directories=array_slice($parts,0,-1);
    if(array_intersect($directories,['.git','.github','private','uploads','tests','tools','artifacts','_deploy']))return false;
    foreach($parts as $part)if(in_array($part,['.git','.gitignore','config.php','.env'],true)||str_starts_with($part,'.env.')||str_ends_with($part,'.md')||str_ends_with($part,'.zip'))return false;
    return true;
}
function vp3_github_release_policy_v1(array $value):array
{
    if(array_diff(array_keys($value),['contract','product','artifact_kind','branch','packager_workflow','artifact_name','required_workflows','required_checks','packaging_rules','required_files','requires_database_upgrade','upgrade_notes','database_rollback_verified'])
        ||($value['contract']??null)!=='vp3.release.policy.v1'||!in_array($value['product']??null,['cloud','homeserver'],true)
        ||!is_string($value['branch']??null)||!preg_match('~\A[A-Za-z0-9][A-Za-z0-9_./-]{0,149}\z~D',$value['branch'])||str_contains($value['branch'],'..')
        ||!is_string($value['artifact_name']??null)||!preg_match('/\A[A-Za-z0-9_.-]{1,100}\z/D',$value['artifact_name'])||!is_bool($value['requires_database_upgrade']??null)||!is_bool($value['database_rollback_verified']??null))throw new DomainException('The committed release policy is incomplete or unsupported.',422);
    if($value['product']==='cloud'&&(($value['artifact_kind']??null)!=='full_source_zip'||($value['packaging_rules']??null)!=='vp3-cloud-rsync-v1')
        ||$value['product']==='homeserver'&&(!in_array($value['artifact_kind']??null,['installer_zip','portable_zip'],true)||($value['packaging_rules']??null)!=='native-homeserver-build-v1'))throw new DomainException('Cloud source ZIPs and native HomeServer packages require distinct policies.',422);
    foreach(['required_workflows'=>30,'required_checks'=>100,'required_files'=>100,'upgrade_notes'=>20] as $field=>$limit){
        if(!is_array($value[$field]??null)||!array_is_list($value[$field])||count($value[$field])>$limit||count(array_unique($value[$field],SORT_REGULAR))!==count($value[$field]))throw new DomainException('Release policy lists are invalid or exceed their bounds.',422);
        foreach($value[$field] as $entry)if(!is_string($entry)||$entry===''||strlen($entry)>180||preg_match('/[\x00-\x1f\x7f]/',$entry))throw new DomainException('Release policy entries must be exact bounded names.',422);
    }
    if(!$value['required_workflows']||!$value['required_checks']||!$value['required_files']||$value['requires_database_upgrade']&&!$value['upgrade_notes'])throw new DomainException('The release policy must retain required workflow, check, file and upgrade evidence.',422);
    foreach(array_merge([$value['packager_workflow']??''],$value['required_workflows']) as $path)if(!is_string($path)||!preg_match('~\A\.github/workflows/[A-Za-z0-9_.-]+\.ya?ml\z~D',$path))throw new DomainException('Release workflow paths must name committed workflow files.',422);
    foreach(array_merge($value['required_files'],$value['upgrade_notes']) as $path)vp3_github_release_path_v1($path);
    return $value;
}
function vp3_github_release_tree_v1(array $tree,string $sha):array
{
    if(($tree['sha']??null)!==$sha||($tree['truncated']??null)!==false||!is_array($tree['tree']??null)||!array_is_list($tree['tree'])||count($tree['tree'])>20000)throw new DomainException('The complete source tree could not be verified.',409);
    $files=[];
    foreach($tree['tree'] as $entry){
        if(($entry['type']??null)==='tree')continue;$path=vp3_github_release_path_v1($entry['path']??null);
        if(isset($files[$path]))throw new DomainException('Source tree paths must be unique.',409);
        if(($entry['type']??null)!=='blob'||!in_array($entry['mode']??null,['100644','100755'],true)||!preg_match('/\A[a-f0-9]{40}\z/D',$entry['sha']??''))throw new DomainException('Release source contains unsupported symlinks, submodules or file identities.',409);
        $files[$path]=$entry['sha'];
    }
    ksort($files,SORT_STRING);return $files;
}
/** Never extract or execute a package. Hash actual decompressed file streams and compare the full declared source set. */
function vp3_github_release_verify_zip_v1(string $path,array $proof,array $policy,array $sourceFiles):array
{
    if(!class_exists('ZipArchive'))throw new RuntimeException('PHP ZipArchive is required to verify a deployment archive.',503);
    $size=is_file($path)?filesize($path):false;if(!is_int($size)||$size<1||$size>VP3_GITHUB_RELEASE_ZIP_MAX_V1||isset($proof['artifact_bytes'])&&$proof['artifact_bytes']!==$size||!is_string($proof['package_sha256']??null)||!hash_equals($proof['package_sha256'],hash_file('sha256',$path)))throw new DomainException('The retained archive does not match its verified artifact size and digest.',409);
    $zip=new ZipArchive();if($zip->open($path,ZipArchive::RDONLY|ZipArchive::CHECKCONS)!==true)throw new DomainException('The deployment archive is invalid.',422);
    try{
        if($zip->numFiles<2||$zip->numFiles>40000)throw new DomainException('The deployment archive file count is outside its limits.',422);
        $entries=[];$folded=[];$total=0;
        for($i=0;$i<$zip->numFiles;$i++){
            $stat=$zip->statIndex($i);if(!is_array($stat)||!is_string($stat['name']??null))throw new DomainException('Archive entries could not be verified.',422);
            $name=$stat['name'];$directory=str_ends_with($name,'/');$safe=vp3_github_release_path_v1($directory?substr($name,0,-1):$name);
            if($zip->getExternalAttributesIndex($i,$opsys,$attributes)&&$opsys===ZipArchive::OPSYS_UNIX){$mode=($attributes>>16)&0170000;if($mode!==0&&!in_array($mode,[0100000,0040000],true))throw new DomainException('Archive links and special files are unsupported.',422);}
            $fold=mb_strtolower($safe,'UTF-8');if(isset($folded[$fold]))throw new DomainException('Archive paths contain duplicate or case-conflicting entries.',422);$folded[$fold]=true;
            if(($stat['encryption_method']??0)!==0)throw new DomainException('Encrypted archive entries cannot be verified.',422);
            if($directory)continue;
            if(!is_int($stat['size']??null)||$stat['size']<0||$stat['size']>67108864)throw new DomainException('An archive entry exceeds the verification limit.',422);
            $entries[$safe]=['index'=>$i,'bytes'=>$stat['size'],'crc'=>$stat['crc']??null];$total+=$stat['size'];if($total>VP3_GITHUB_RELEASE_CONTENT_MAX_V1||count($entries)>20001)throw new DomainException('Archive contents exceed the verification budget.',422);
        }
        if(!isset($entries['VP3_RELEASE_MANIFEST.json'])||$entries['VP3_RELEASE_MANIFEST.json']['bytes']>4194304)throw new DomainException('A bounded full release manifest is required.',422);
        $raw=$zip->getFromIndex($entries['VP3_RELEASE_MANIFEST.json']['index']);$manifest=is_string($raw)?json_decode($raw,true,32,JSON_THROW_ON_ERROR):null;
        if(!is_array($manifest)||($manifest['contract']??null)!=='vp3.release.package.v1'||($manifest['repository']??null)!==$proof['repository']||($manifest['commit']??null)!==$proof['commit']||($manifest['tree_sha']??null)!==$proof['tree_sha']
            ||($manifest['producer_run_id']??null)!==$proof['producer']['id']||($manifest['producer_run_attempt']??null)!==$proof['producer']['attempt']||!is_int($manifest['file_count']??null)||!is_int($manifest['total_bytes']??null)
            ||($manifest['policy_blob_sha1']??null)!==($sourceFiles['VP3_RELEASE_POLICY.json']??null)||($manifest['product']??null)!==$policy['product']||($manifest['artifact_kind']??null)!==$policy['artifact_kind']
            ||($manifest['requires_database_upgrade']??null)!==$policy['requires_database_upgrade']||($manifest['database_rollback_verified']??null)!==$policy['database_rollback_verified']
            ||!is_array($manifest['files']??null)||!array_is_list($manifest['files'])||count($manifest['files'])>20000)throw new DomainException('The package manifest does not match the exact reviewed source and product policy.',409);
        $expected=[];if($policy['product']==='cloud')foreach($sourceFiles as $name=>$sha)if(!in_array($name,['VP3_RELEASE_MANIFEST.json','VP3_RELEASE.json'],true)&&vp3_github_release_eligible_v1($name))$expected[$name]=$sha;
        if($policy['product']==='cloud')$expected['VP3_RELEASE.json']=null;
        $listed=[];$seenBytes=0;$nativeExecutable=false;
        foreach($manifest['files'] as $file){
            if(!is_array($file)||array_diff(array_keys($file),['path','bytes','sha256','git_blob_sha1']))throw new DomainException('A package manifest file entry is unsupported.',422);
            $name=vp3_github_release_path_v1($file['path']??null);
            if($name==='VP3_RELEASE_MANIFEST.json'||isset($listed[$name])||!isset($entries[$name])||!is_int($file['bytes']??null)||$file['bytes']!==$entries[$name]['bytes']||!preg_match('/\A[a-f0-9]{64}\z/D',$file['sha256']??''))throw new DomainException('Manifest files must be unique and match actual archive entries.',409);
            if($policy['product']==='cloud'&&(!array_key_exists($name,$expected)||($file['git_blob_sha1']??null)!==$expected[$name]))throw new DomainException('The ZIP does not contain the exact complete deploy source.',409);
            $stream=$zip->getStream($name);if(!is_resource($stream))throw new DomainException('An archive file could not be streamed.',422);
            $crc=hash_init('crc32b');$digest=hash_init('sha256');$blob=hash_init('sha1');hash_update($blob,'blob '.$file['bytes']."\0");$read=0;$prefix='';
            try{while(!feof($stream)){$chunk=fread($stream,65536);if($chunk===false||$chunk===''&&!feof($stream))throw new DomainException('An archive file stream was interrupted.',422);$read+=strlen($chunk);if($read>$file['bytes'])throw new DomainException('An archive file expanded beyond its declared size.',422);if(strlen($prefix)<1048576)$prefix.=substr($chunk,0,1048576-strlen($prefix));hash_update($digest,$chunk);hash_update($blob,$chunk);hash_update($crc,$chunk);}}
            finally{fclose($stream);}
            if($read!==$file['bytes']||!is_int($entries[$name]['crc'])||!hash_equals(sprintf('%08x',$entries[$name]['crc']),hash_final($crc))||!hash_equals($file['sha256'],hash_final($digest))||$policy['product']==='cloud'&&$expected[$name]!==null&&!hash_equals($expected[$name],hash_final($blob))||str_starts_with($prefix,'version https://git-lfs.github.com/spec/v1'))throw new DomainException('Archive file bytes differ from the committed release manifest.',409);
            if($name==='VP3_RELEASE.json'&&$policy['product']==='cloud'){$marker=json_decode($prefix,true,32,JSON_THROW_ON_ERROR);if(($marker['commit']??null)!==$proof['commit'])throw new DomainException('The installed release marker identifies another commit.',409);}
            if(str_ends_with(strtolower($name),'.exe')&&substr($prefix,0,2)==='MZ'&&strlen($prefix)>=64){$offset=unpack('V',substr($prefix,60,4))[1];if($offset>=64&&$offset<1048500&&substr($prefix,$offset,4)==="PE\0\0")$nativeExecutable=true;}
            $listed[$name]=true;$seenBytes+=$read;
        }
        if($manifest['file_count']!==count($listed)||$manifest['total_bytes']!==$seenBytes||count($entries)!==count($listed)+1||array_diff($policy['required_files'],array_keys($listed))||$policy['product']==='cloud'&&array_diff(array_keys($expected),array_keys($listed)))throw new DomainException('The archive is a partial package or contains undeclared files.',409);
        if($policy['product']==='homeserver'&&!$nativeExecutable)throw new DomainException('HomeServer packages must contain a native Windows executable, not a Cloud ZIP.',409);
        return ['contract'=>'vp3.release.verified-package.v1','product'=>$policy['product'],'artifact_kind'=>$policy['artifact_kind'],'commit'=>$proof['commit'],'tree_sha'=>$proof['tree_sha'],
            'package_sha256'=>$proof['package_sha256'],'package_bytes'=>$size,'manifest_sha256'=>hash('sha256',$raw),'file_count'=>count($listed),'total_bytes'=>$seenBytes,
            'complete_source_verified'=>$policy['product']==='cloud','native_executable_observed'=>$nativeExecutable,'native_signature_verified'=>false,
            'requires_database_upgrade'=>$policy['requires_database_upgrade'],'database_rollback_verified'=>$policy['database_rollback_verified']];
    }finally{$zip->close();}
}
