<?php
declare(strict_types=1);
require __DIR__.'/fixtures/github-release-native-v1.php';
$f=r10_fixture();
$policy=$f['build']['policy'];
$peer='.github/workflows/homeserver-runtime-journey.yml';
$workspace='.github/workflows/cloud-workspace.yml';
$baseline=$policy['required_workflows'];
if(!in_array($workspace,$baseline,true)||in_array($peer,$baseline,true))throw new LogicException('Cloud release scope drifted.');
$proof=static function(array $files)use($f){
    return vp3_github_release_inspect_v1($f['release_context'],static function(string $path)use($files){
        $result=r10_get($path);
        if(preg_match('~/commits/[a-f0-9]{40}$~D',$path))$result['files']=$files;
        return $result;
    });
};
$cloud=[['filename'=>'chat-coding-canvas-v1.js'],['filename'=>'includes/github-release-proof-v1.php']];
$shared=[...$cloud,['filename'=>'includes/homeserver-runtime.php']];
$deny=static function(array $files)use($proof){
    try{$proof($files);}catch(DomainException $e){
        if($e->getCode()===409&&str_contains($e->getMessage(),'required release workflow'))return;
        throw $e;
    }
    throw new LogicException('Missing workflow was accepted.');
};
$proof($cloud);
$deny($shared);
$deny([['filename'=>'VP3_LINKED_RELEASE.json']]);
$deny([['filename'=>'chat.php','status'=>'renamed','previous_filename'=>'api/transfer.php']]);
$deny([]);
$deny(array_fill(0,300,$cloud[0]));
$original=$GLOBALS['r10Runs'];
$index=array_search($workspace,array_column($original,'path','id'),true);
unset($GLOBALS['r10Runs'][$index]);
$deny($cloud);
$GLOBALS['r10Runs']=$original;
$GLOBALS['r10Runs'][450]=array_replace($original[$index],['id'=>450,'workflow_id'=>450,'path'=>$peer,'check_suite_id'=>8450]);
$proof($shared);
$GLOBALS['r10Runs'][450]['conclusion']='failure';
try{$proof($shared);throw new LogicException('Failed paired workflow accepted.');}
catch(DomainException $e){if($e->getCode()!==409)throw $e;}
$old=array_replace($policy,['required_workflows'=>[$peer]]);
if(vp3_github_release_required_runs_v1($old,['files'=>$cloud])!==[$peer])throw new LogicException('Legacy policy changed.');
echo "CLOUD_RELEASE_SCOPE=PASS 10 checks\n";
