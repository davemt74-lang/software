<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/advertising-campaigns-v1.php';
require_once __DIR__.'/includes/participant-updates-v1.php';
require_permission('chat.access');
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
if (vp3_participant_scope_v1() !== null) { http_response_code(403); exit; }
try {
    $shopper = (int)current_user()['id'];
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['promo'])) {
        $target = ad_inbox_promotion(db(), $shopper, (string)$_GET['promo']);
        header('Location: '.$target, true, 302);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); header('Allow: POST'); exit; }
    if (!verify_csrf()) { http_response_code(403); exit; }
    $label=ad_save_offer(db(), $shopper, (string)($_GET['p'] ?? ''));
    header('Content-Type: application/json');
    echo json_encode(['label'=>$label], JSON_THROW_ON_ERROR);
} catch (DomainException $e) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo $e->getMessage();
}
