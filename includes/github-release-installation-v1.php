<?php
declare(strict_types=1);
require_once __DIR__.'/github-release-package-v1.php';
/** Called only after the canonical migration succeeds, never from GET/readiness checks. */
function vp3_github_release_upgrade_receipt_v1(PDO $pdo,string $root):bool
{
    $file=$root.'/VP3_RELEASE_MANIFEST.json';if(!is_file($file)||is_link($file)||filesize($file)>4194304)return false;
    try{$raw=file_get_contents($file);$m=json_decode($raw,true,32,JSON_THROW_ON_ERROR);if(($m['contract']??null)!=='vp3.release.package.v1'||($m['product']??null)!=='cloud'||!preg_match('/\A[a-f0-9]{40}\z/D',$m['commit']??''))return false;
        $receipt=json_encode(['contract'=>'vp3.release.upgrade-receipt.v1','commit'=>$m['commit'],'manifest_sha256'=>hash('sha256',$raw),'completed_epoch'=>time()],JSON_THROW_ON_ERROR);
        $sql='INSERT INTO settings(setting_key,setting_value) VALUES(?,?) '.($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'ON CONFLICT(setting_key) DO UPDATE SET setting_value=excluded.setting_value':'ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
        $pdo->prepare($sql)->execute(['github_release_upgrade_v1',$receipt]);return true;
    }catch(Throwable){return false;} // Optional evidence cannot change the canonical migration result.
}
/** Compare the retained exact package with this installation. No client-supplied paths or executable code. */
function vp3_github_release_installation_v1(string $root,array $proof,array $package,string $archive,?array $receipt):array
{
    if(($package['product']??null)!=='cloud'||($package['artifact_kind']??null)!=='full_source_zip')throw new DomainException('Use the native HomeServer updater to verify its signed installation.',409);
    $manifest=$root.'/VP3_RELEASE_MANIFEST.json';$out=['state'=>'source_unverified','observed_epoch'=>time(),'expected_commit'=>$proof['commit'],'observed_commit'=>null,'manifest_matches'=>false,'source_matches'=>false,'database_upgrade_verified'=>false,'mismatch_count'=>0,'mismatches'=>[],'matched_files'=>0,'health_verified'=>false];
    if(!is_file($manifest)||is_link($manifest)||filesize($manifest)>4194304)return $out;
    $raw=file_get_contents($manifest);try{$m=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}catch(Throwable){return $out;}
    if(is_string($m['commit']??null)&&preg_match('/\A[a-f0-9]{40}\z/D',$m['commit']))$out['observed_commit']=$m['commit'];
    if(!hash_equals($package['manifest_sha256'],hash('sha256',$raw))){$out['state']='version_mismatch';return $out;}$out['manifest_matches']=true;
    // The previously verified manifest hash binds this exact declared file list to the retained ZIP and Git tree.
    $total=0;foreach($m['files'] as $file){$relative=vp3_github_release_path_v1($file['path']);$parts=explode('/',$relative);$at=rtrim($root,'/');$safe=true;foreach($parts as $part){$at.='/'.$part;if(is_link($at)){$safe=false;break;}}
        $total+=(int)$file['bytes'];if($total>VP3_GITHUB_RELEASE_CONTENT_MAX_V1)throw new DomainException('Installation verification exceeded its byte budget.',409);
        if(!$safe||!is_file($at)||filesize($at)!==$file['bytes']||!hash_equals($file['sha256'],hash_file('sha256',$at))){$out['mismatch_count']++;if(count($out['mismatches'])<20)$out['mismatches'][]=$relative;}else $out['matched_files']++;
    }
    $out['source_matches']=$out['mismatch_count']===0;
    $out['database_upgrade_verified']=!empty($receipt)&&($receipt['contract']??null)==='vp3.release.upgrade-receipt.v1'&&($receipt['commit']??null)===$proof['commit']&&($receipt['manifest_sha256']??null)===$package['manifest_sha256']&&is_int($receipt['completed_epoch']??null)&&$receipt['completed_epoch']>0;
    $out['database_upgrade_epoch']=$out['database_upgrade_verified']?$receipt['completed_epoch']:null;
    $out['state']=!$out['source_matches']?'version_mismatch':($package['requires_database_upgrade']&&!$out['database_upgrade_verified']?'upgrade_unverified':'source_and_upgrade_observed');return $out;
}
