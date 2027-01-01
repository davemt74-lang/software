<?php
declare(strict_types=1);

// Included only from the existing HttpOnly credential's path.
if (!defined('VP3_PHONE_DIAGNOSTICS_HOLDER_R7')) {
    http_response_code(404);
    header('Cache-Control: private, no-store');
    exit;
}
define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
require_once dirname(__DIR__).'/includes/phone-diagnostics-bootstrap-r7.php';
require_once dirname(__DIR__).'/includes/phone-diagnostics-r7.php';

vp3_phone_http_headers_v1();
if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
try {
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST') {
        header('Allow: POST');
        throw new RuntimeException('POST required.',405);
    }
    vp3_phone_http_send_v1(phone_diagnostics_check_r7(db(),vp3_phone_http_json_v1()));
} catch (Throwable $e) {
    $status=$e::class===RuntimeException::class ? (int)$e->getCode() : 503;
    http_response_code(in_array($status,[403,405,413,415,422],true) ? $status : 503);
    echo '{"ok":false}';
}
