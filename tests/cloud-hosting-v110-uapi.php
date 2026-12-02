<?php
declare(strict_types=1);
$settings=['hosting_cpanel_server'=>'https://panel.example.test:2083','hosting_cpanel_username'=>'fixture',
    'hosting_cpanel_api_token'=>'fixture-token'];
function setting(string $key,string $default=''):string{global $settings;return $settings[$key]??$default;}
function ai_decrypt_secret(string $value):string{return $value;}
require dirname(__DIR__).'/includes/cloud-hosting-v100.php';
require dirname(__DIR__).'/includes/cloud-hosting-v110.php';
$checks=0;$requests=[];
function cpanel_check(bool $value,string $label):void{global $checks;if(!$value)throw new RuntimeException($label);$checks++;}
function uapi_response(array $payload,int $status=200):array{
    global $requests;
    return vp3_cloud_hosting_v110_cpanel_call('uapi','DomainInfo','list_domains',[],static function($url,$headers,$timeout)use($payload,$status){
        global $requests;$requests[]=['url'=>$url,'headers'=>$headers,'timeout'=>$timeout];
        return ['status'=>$status,'body'=>json_encode($payload,JSON_THROW_ON_ERROR)];
    });
}
$direct=['status'=>1,'data'=>['main_domain'=>'example.test'],'errors'=>null,'messages'=>null,'metadata'=>[]];
cpanel_check(uapi_response($direct)['payload']===$direct,'Direct /execute success is accepted and its data preserved');
$wrapped=['apiversion'=>3,'module'=>'DomainInfo','func'=>'list_domains','result'=>$direct];
cpanel_check(uapi_response($wrapped)['payload']===$wrapped,'Wrapped UAPI success remains accepted');
cpanel_check(uapi_response(['status'=>'1','data'=>[]])['status']===200,'Explicit numeric string success remains accepted');
foreach([['status'=>0,'errors'=>['Permission denied']],['result'=>['status'=>0,'errors'=>['Permission denied']]]] as $failure){
    try{uapi_response($failure);throw new LogicException('API failure was accepted');}
    catch(RuntimeException $e){cpanel_check(str_contains($e->getMessage(),'Permission denied'),'API errors are retained for both response formats');}
}
foreach([[],['data'=>['main_domain'=>'example.test']],['result'=>null,'status'=>1],['result'=>['status'=>0],'status'=>1],['status'=>true],['status'=>2],['status'=>'1unknown']] as $bad){
    try{uapi_response($bad);throw new LogicException('Missing, ambiguous or invalid success was accepted');}
    catch(RuntimeException){$checks++;}
}
foreach([401,403,500] as $http){
    try{uapi_response($direct,$http);throw new LogicException('HTTP failure was accepted');}
    catch(RuntimeException $e){cpanel_check(str_contains($e->getMessage(),(string)$http),'HTTP status is retained without exposing credentials');}
}
try{uapi_response(['status'=>0,'errors'=>['Rejected fixture-token']]);throw new LogicException('API failure was accepted');}
catch(RuntimeException $e){cpanel_check(!str_contains($e->getMessage(),'fixture-token')&&str_contains($e->getMessage(),'[redacted]'),'Provider errors cannot echo the saved token');}
$last=$requests[0];
cpanel_check($last['url']==='https://panel.example.test:2083/execute/DomainInfo/list_domains'
    &&in_array('Authorization: cpanel fixture:fixture-token',$last['headers'],true),'Connection test retains the token-authenticated read-only DomainInfo endpoint');
echo 'CLOUD_HOSTING_UAPI_RESPONSE_V1=PASS ('.$checks." cases)\n";
