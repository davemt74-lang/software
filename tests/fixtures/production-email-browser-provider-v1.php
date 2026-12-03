<?php
declare(strict_types=1);
// The only substituted boundary is Gmail HTTP. The shipped PHP/JS, sessions and SQL remain native.
$productionEmailHttp=static function(string $method,string $url):array{
    if($method!=='GET')throw new LogicException('The email picker must never send mail.');
    if(function_exists('vp3_phone_transaction_active_v1')&&vp3_phone_transaction_active_v1(db()))throw new LogicException('Gmail messages are read outside the desk transaction.');
    $dir=STONEFELLOW_ROOT.'/private';$path=$dir.'/production-email-provider-calls.json';$calls=is_file($path)?json_decode(file_get_contents($path),true):[];
    parse_str((string)parse_url($url,PHP_URL_QUERY),$query);$calls[]=['method'=>$method,'path'=>(string)parse_url($url,PHP_URL_PATH),'query'=>$query];file_put_contents($path,json_encode($calls));
    if(is_file($dir.'/provider-failed'))return ['status'=>503,'json'=>['error'=>'SECRET provider internals']];
    if(str_contains($url,'/messages?')){
        if(str_contains($query['q']??'','nomatch'))return ['status'=>200,'json'=>['messages'=>[]]];
        if(($query['pageToken']??'')==='browser-page-2'||str_contains($query['q']??'','equipment'))return ['status'=>200,'json'=>['messages'=>[['id'=>'second']]]];
        return ['status'=>200,'json'=>['messages'=>[['id'=>'first'],['id'=>'sent']],'nextPageToken'=>'browser-page-2']];
    }
    if(!preg_match('~/messages/([^?]+)~',$url,$m))throw new LogicException('Only a fixed Gmail message URL is allowed.');$id=$m[1];
    $subject=match($id){'first'=>'Location agreement <b>literal</b>','second'=>'Equipment list','reader'=>'Opened incoming email','lost'=>'Recoverable incoming email',default=>'Incoming '.$id};
    $body='Production email body <img src=x onerror=alert(1)> · '.$id;
    if(is_file($dir.'/changed-message')&&trim(file_get_contents($dir.'/changed-message'))===$id)$body='Changed email body';
    $raw=['id'=>$id,'threadId'=>'thread_'.$id,'labelIds'=>$id==='sent'?['SENT']:['INBOX'],'internalDate'=>'1796364000000','snippet'=>'Production details · '.$id,
        'payload'=>['mimeType'=>'text/plain','headers'=>[['name'=>'From','value'=>'Vendor <vendor@example.test>'],['name'=>'To','value'=>'member1@example.test'],['name'=>'Subject','value'=>$subject]],
        'body'=>['data'=>rtrim(strtr(base64_encode($body),'+/','-_'),'=')]]];
    if(($query['format']??'')!=='full')unset($raw['payload']['body']);
    return ['status'=>200,'json'=>$raw];
};
