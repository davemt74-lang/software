<?php
declare(strict_types=1);

$key=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
$loadKeys=static fn():array=>['fixture'=>openssl_pkey_get_details($key)['key']];
$now=time();
$claims=['aud'=>$pushSettings['audience'],'iss'=>'https://accounts.google.com','exp'=>$now+3600,'iat'=>$now,
    'email'=>$pushSettings['service_account'],'email_verified'=>true];
$token=static function(array $claims) use ($key):string {
    $enc=static fn(string $text):string=>rtrim(strtr(base64_encode($text),'+/','-_'),'=');
    $signed=$enc(json_encode(['alg'=>'RS256','kid'=>'fixture'])).'.'.$enc(json_encode($claims));
    openssl_sign($signed,$signature,$key,OPENSSL_ALGO_SHA256);
    return 'Bearer '.$signed.'.'.$enc($signature);
};
inbox_check(vp3_gmail_push_auth_v1($token($claims),$pushSettings,$now,$loadKeys),'authenticated Pub/Sub checks the signing key and exact service account');
foreach (['aud'=>'other','iss'=>'other','email'=>'other@example.test','email_verified'=>false,'iat'=>$now+3600,'exp'=>$now] as $keyName=>$invalid) {
    inbox_check(!vp3_gmail_push_auth_v1($token(array_replace($claims,[$keyName=>$invalid])),$pushSettings,$now,$loadKeys),
        'reject a signed delivery with invalid '.$keyName);
}
inbox_check(!vp3_gmail_push_auth_v1($token($claims).'x',$pushSettings,$now,$loadKeys),'reject a changed token signature');

// The HTTP entry point shares the bootstrap's global configuration with the Gmail client.
$entryCheck = <<<'PHP'
ob_start();
$_SERVER['REQUEST_METHOD']='POST';
require $argv[1];
ob_end_clean();
if (http_response_code()!==403 || !isset($config['db']) || vp3_gmail_push_config_v1()===null) exit(1);
PHP;
exec(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($entryCheck).' '.escapeshellarg(dirname(__DIR__,2).'/api/gmail-push-v1.php'),$entryOutput,$entryStatus);
inbox_check($entryStatus===0,'the real webhook rejects unsigned requests and preserves server database and Gmail settings');
