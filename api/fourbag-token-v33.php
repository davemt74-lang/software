<?php
declare(strict_types=1);
header('Cache-Control: private, no-store');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header_remove('Access-Control-Allow-Origin');
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||($_SERVER['QUERY_STRING']??'')!==''||
       isset($_SERVER['HTTP_ORIGIN'])||isset($_SERVER['HTTP_SEC_FETCH_SITE'])||
       ($_SERVER['HTTP_X_FOURBAG_CLIENT']??'')!=='Fourbag/33'||
       trim(strtolower(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json'){
        http_response_code(403);exit('{}');
    }
    $body=file_get_contents('php://input',false,null,0,1025);
    if(!$body||strlen($body)>1024){http_response_code(400);exit('{}');}
    require dirname(__DIR__).'/includes/bootstrap.php';
    require_once dirname(__DIR__).'/includes/fourbag-v33.php';
    $row=vp3_fb33_exchange(db(),json_decode($body,true,3,JSON_THROW_ON_ERROR));
    echo json_encode($row,JSON_THROW_ON_ERROR);
}catch(VP3FourbagException33 $e){http_response_code(409);echo '{}';}
catch(Throwable $e){http_response_code(503);echo '{}';}
