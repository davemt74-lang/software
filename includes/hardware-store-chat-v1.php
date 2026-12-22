<?php
declare(strict_types=1);
require_once __DIR__.'/hardware-builds-config-v1.php';

/** Render inside the existing owner Chat; store authorization is repeated by its API. */
function vp3_hardware_store_chat_runtime_v1(array $user, int $agentId, string $pageBinding): string
{
    if ((function_exists('setting') && (string)setting('vp3_hardware_store_enabled_v1', '1') !== '1')
        || !has_permission('account.access', $user) || !has_permission('chat.access', $user)
        || (function_exists('vp3_participant_scope_v1') && vp3_participant_scope_v1() !== null)) return '';
    $buildId = $_GET['hardware_build_id'] ?? null;
    if (!is_string($buildId) || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/iD', $buildId) !== 1) $buildId = null;
    $orderId = $_GET['hardware_order_id'] ?? null;
    if (!is_string($orderId) || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/iD', $orderId) !== 1) $orderId = null;
    $kitId = $_GET['hardware_kit_id'] ?? null;
    if ($kitId !== null && (!is_string($kitId) || preg_match('/\A[a-z0-9][a-z0-9-]{0,79}\z/D', $kitId) !== 1)) $kitId = 'invalid-kit';
    $cfg = ['endpoint'=>url('/api/hardware-store-v1.php'), 'csrf'=>csrf_token(), 'ownerId'=>(int)$user['id'],
        'storeItem'=>is_string($_GET['hardware_item']??null)&&preg_match('/\A[0-9a-f-]{36}\z/iD',$_GET['hardware_item'])?$_GET['hardware_item']:null,
        'agentId'=>$agentId, 'pageBinding'=>$pageBinding, 'autoOpen'=>($_GET['hardware_store'] ?? null) === '1',
        'buildId'=>$buildId, 'orderId'=>$orderId, 'kitId'=>$kitId,
        'kits'=>array_map(static fn(array $kit):array=>['id'=>$kit['id'],'title'=>$kit['title']],vp3_hardware_catalog_v1()['kits']),
        'readiness'=>($_GET['hardware_readiness']??null)==='1',
        'sales'=>($_GET['hardware_sales']??null)==='1','salesProduct'=>is_string($_GET['hardware_product_id']??null)?$_GET['hardware_product_id']:'',
        'insights'=>($_GET['hardware_insights']??null)==='1','chatUrl'=>url('/chat.php'),'shopUrl'=>url('/shop.php'),'initialTab'=>is_string($_GET['hardware_store_tab']??null)?$_GET['hardware_store_tab']:'shop',
        'admin'=>function_exists('user_has_role') && user_has_role('admin', $user)];
    ob_start();
    require __DIR__.'/hardware-store-view-v1.php';
    $view = (string)ob_get_clean();
    $version = static fn(string $file): string => substr(hash_file('sha256', dirname(__DIR__).'/'.$file), 0, 12);
    return '<template id="vp3HardwareStoreTemplate">'.$view.'</template>'
        .'<link rel="stylesheet" href="'.e(url('/hardware-store-v1.css?v='.$version('hardware-store-v1.css'))).'">'
        .'<script>window.VP3_HARDWARE_STORE_V1='.json_encode($cfg, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).';</script>'
        .'<link rel="stylesheet" href="'.e(url('/hardware-store-dispatch-v4.css?v='.$version('hardware-store-dispatch-v4.css'))).'">'
        .'<script src="'.e(url('/hardware-store-dispatch-v4.js?v='.$version('hardware-store-dispatch-v4.js'))).'" defer></script>'
        .'<script src="'.e(url('/assets/vendor/qrcode-generator-2.0.4.js?v='.$version('assets/vendor/qrcode-generator-2.0.4.js'))).'" defer></script>'
        .'<link rel="stylesheet" href="'.e(url('/hardware-store-sales-v7.css?v='.$version('hardware-store-sales-v7.css'))).'">'
        .'<script src="'.e(url('/hardware-store-sales-v7.js?v='.$version('hardware-store-sales-v7.js'))).'" defer></script>'
        .'<script src="'.e(url('/hardware-store-v1.js?v='.$version('hardware-store-v1.js'))).'" defer></script>';
}
