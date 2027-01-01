<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/homeserver-scheduling-connector-v620.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);echo json_encode(['ok'=>false,'error'=>'POST required.']);exit;}
try{
    $auth=(string)($_SERVER['HTTP_AUTHORIZATION']??'');
    if(!preg_match('/^Bearer\s+(.+)$/i',$auth,$m)){http_response_code(401);echo json_encode(['ok'=>false,'error'=>'Authentication required.']);exit;}
    $userId=homeserver_scheduling_v620_authenticate(trim($m[1]));
    if(!$userId){http_response_code(401);echo json_encode(['ok'=>false,'error'=>'Invalid scheduling connector credential.']);exit;}
    $raw=file_get_contents('php://input',false,null,0,65537);
    if(!is_string($raw)||strlen($raw)>65536){http_response_code(413);echo json_encode(['ok'=>false,'error'=>'Scheduling request is too large.']);exit;}
    $input=json_decode($raw,true);
    if(!is_array($input)||!is_string($input['operation']??null)
        ||array_diff(array_keys($input),['operation','arguments','idempotency_key'])
        ||(array_key_exists('arguments',$input)&&!is_array($input['arguments']))){
        throw new InvalidArgumentException('Invalid scheduling request.');
    }
    if(array_key_exists('idempotency_key',$input)&&!is_string($input['idempotency_key'])){
        throw new InvalidArgumentException('The idempotency_key must be a string.');
    }
    $operation=trim($input['operation']);
    $args=$input['arguments']??[];
    $key=trim($input['idempotency_key']??'');
    $result=homeserver_scheduling_v620_execute($userId,$operation,$args,$key,trim($m[1]));
    echo json_encode(['ok'=>true,'version'=>'v6.20','result'=>$result],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
}catch(InvalidArgumentException $e){http_response_code(422);echo json_encode(['ok'=>false,'error'=>mb_substr($e->getMessage(),0,300)]);}
catch(PDOException $e){http_response_code(503);echo json_encode(['ok'=>false,'error'=>'Scheduling data is unavailable.']);}
catch(RuntimeException $e){http_response_code(409);echo json_encode(['ok'=>false,'error'=>mb_substr($e->getMessage(),0,300)]);}
catch(Throwable $e){http_response_code(500);echo json_encode(['ok'=>false,'error'=>'Scheduling connector request failed.']);}
