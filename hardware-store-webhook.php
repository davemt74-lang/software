<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/hardware-store-payments-v1.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
try {
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST') { header('Allow: POST');throw new RuntimeException('Use POST.',405); }
    $raw=file_get_contents('php://input',false,null,0,262145);
    if ($raw===false) throw new RuntimeException('Unreadable webhook.',400);
    $pdo=db();
    if (!$pdo) throw new RuntimeException('Payment storage is unavailable.',503);
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    $result=vp3_hardware_store_webhook_v1($pdo,$raw,(string)($_SERVER['HTTP_STRIPE_SIGNATURE']??''));
    echo json_encode(['ok'=>true]+$result,JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    $status=in_array($error->getCode(),[400,405,413],true)?$error->getCode():503;
    http_response_code($status);
    error_log('VP3 hardware webhook pending ['.get_class($error).'].');
    echo json_encode(['ok'=>false,'error'=>$status===503?'Payment reconciliation will be retried.':'Webhook request rejected.']);
}
