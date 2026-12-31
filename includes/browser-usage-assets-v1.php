<?php
declare(strict_types=1);

// Shared member shell, sidebar and admin pages can render in the same response.
if (empty($_SESSION['vp3_web_login']) || empty($_SESSION['user_id'])
    || (defined('VP3_SPECIALIST_USAGE_READ_ONLY') && VP3_SPECIALIST_USAGE_READ_ONLY)
    || (defined('VP3_SPECIALIST_PRICING_REQUEST') && VP3_SPECIALIST_PRICING_REQUEST)) return;
if (session_status() === PHP_SESSION_ACTIVE) csrf_token();
if (empty($_SESSION['csrf_token'])) return;
$vp3ReturnNonce = bin2hex(random_bytes(16));
$vp3ReturnProof = $vp3ReturnNonce.'.'.hash_hmac('sha256',$vp3ReturnNonce,$_SESSION['vp3_web_login']).'.'.hash_hmac('sha256',$vp3ReturnNonce,$_SESSION['csrf_token']);
?>
<script defer src="<?= e(url('/browser-return-v1.js?v=2')) ?>"
  data-return-url="<?= e(url('/api/browser-return-v1.php')) ?>"
  data-return-proof="<?= e($vp3ReturnProof) ?>"></script>
<?php
unset($vp3ReturnNonce,$vp3ReturnProof);
if (!site_config('web_usage_enabled', true)) return;
require_once __DIR__.'/browser-usage-v1.php';
if (vp3_usage_binding_v1() === '') return;
?>
<script defer src="<?= e(url('/browser-usage-v1.js?v=2')) ?>"
  data-usage-api="<?= e(url('/api/browser-usage-v1.php')) ?>"
  data-usage-scope="<?= e(vp3_usage_binding_v1()) ?>"
  data-usage-issued="<?= time() ?>"
  data-usage-csrf="<?= e(csrf_token()) ?>"></script>
