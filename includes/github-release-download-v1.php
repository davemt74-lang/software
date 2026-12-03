<?php
declare(strict_types=1);
require_once __DIR__.'/github-release-package-v1.php';

/** Only GitHub's signed Actions artifact stores; the account credential never follows a redirect. */
function vp3_github_release_storage_url_v1(mixed $url):bool
{
    if(!is_string($url)||strlen($url)>8192||preg_match('/[\x00-\x20\\\\]/',$url))return false;
    $p=parse_url($url);if(!is_array($p)||($p['scheme']??'')!=='https'||isset($p['user'])||isset($p['pass'])||isset($p['port'])||isset($p['fragment'])||empty($p['query']))return false;
    $host=$p['host']??'';$path=$p['path']??'';
    return preg_match('/\Aproductionresultssa[0-9]{1,3}\.blob\.core\.windows\.net\z/D',$host)===1&&str_starts_with($path,'/actions-results/')
        ||$host==='production-artifacts.actions.githubusercontent.com'&&str_starts_with($path,'/');
}
/** A single bounded streaming request. Never extract, execute or expose signed artifact URLs. */
function vp3_github_release_stream_v1(string $url,array $headers,string $target,int $timeout,callable $guard):array
{
    if(!function_exists('curl_init'))throw new DomainException('PHP cURL is required for release packages.',503);
    $out=fopen($target,'xb');if(!$out)throw new DomainException('Private package storage is unavailable.',503);@chmod($target,0600);$bytes=0;$response=[];$headerBytes=0;$last=0.0;
    $curl=curl_init($url);curl_setopt_array($curl,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_CONNECTTIMEOUT_MS=>2500,CURLOPT_TIMEOUT_MS=>$timeout,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_UNRESTRICTED_AUTH=>false,CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_HEADERFUNCTION=>static function($h,string $line)use(&$response,&$headerBytes):int{if(($headerBytes+=strlen($line))>32768)return 0;if(str_contains($line,':')){[$key,$v]=explode(':',$line,2);$key=strtolower(trim($key));if(in_array($key,['location','retry-after','x-ratelimit-remaining','x-ratelimit-reset'],true))$response[$key]=trim($v);}return strlen($line);},
        CURLOPT_WRITEFUNCTION=>static function($h,string $chunk)use($out,$guard,&$bytes,&$last):int{if(($bytes+=strlen($chunk))>VP3_GITHUB_RELEASE_ZIP_MAX_V1)return 0;if(microtime(true)-$last>=0.5){$guard();$last=microtime(true);}return fwrite($out,$chunk);}
    ]);
    try{$ok=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);}finally{curl_close($curl);fclose($out);}
    if($ok===false){@unlink($target);throw new DomainException('The bounded package download was interrupted. Recover the saved release before retrying.',503);}
    return ['status'=>$status,'headers'=>$response,'bytes'=>$bytes];
}
if(!function_exists('vp3_github_release_download_http_v1')){
function vp3_github_release_download_http_v1(array $proof,string $token,string $target,callable $guard,?callable $request=null):void
{
    $repository=vp3_dev_pr_repository_v1($proof['repository']);$artifact=$proof['artifact_id'];if(!is_int($artifact)||$artifact<1)throw new LogicException('Invalid artifact identity.');$guard();$started=microtime(true);$request??='vp3_github_release_stream_v1';
    $r=$request('https://api.github.com/repos/'.$repository.'/actions/artifacts/'.$artifact.'/zip',['Accept: application/vnd.github+json','Authorization: Bearer '.$token,'X-GitHub-Api-Version: 2022-11-28','User-Agent: VP3-Private-Release/1'],$target,45000,$guard);
    if($r['status']===200){$guard();return;}
    @unlink($target);$h=$r['headers'];if($r['status']===429||$r['status']===403&&(isset($h['retry-after'])||($h['x-ratelimit-remaining']??'')==='0'))throw new Vp3DevelopmentGitHubErrorV1('GitHub paused package downloads.',429,min(86400,max(60,(int)($h['retry-after']??60),(int)($h['x-ratelimit-reset']??time()+60)-time())));
    if(in_array($r['status'],[401,403,404],true))throw new Vp3DevelopmentGitHubErrorV1('The package is no longer accessible.',$r['status']);
    if($r['status']!==302||!vp3_github_release_storage_url_v1($h['location']??null))throw new DomainException('GitHub did not return a trusted artifact download.',503);
    $guard();$remaining=45000-(int)((microtime(true)-$started)*1000);if($remaining<150)throw new DomainException('The package download exceeded its time budget.',503);
    $r=$request($h['location'],['Accept: application/zip','User-Agent: VP3-Private-Release/1'],$target,$remaining,$guard);
    if($r['status']!==200){@unlink($target);throw new DomainException('The official package could not be downloaded completely.',503);}$guard();
}}
