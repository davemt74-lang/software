<?php
declare(strict_types=1);
require_once __DIR__.'/hardware-builds-config-v1.php';
require_once __DIR__.'/hardware-device-contract-v1.php';

/** The owner register shares the existing Chat canvas, composer and Agent. */
function vp3_hardware_owned_chat_runtime_v1(array $user,int $agentId,string $pageBinding): string
{
    if (!vp3_hardware_builds_enabled_v1() || !has_permission('account.access',$user) || !has_permission('chat.access',$user)
        || (function_exists('vp3_participant_scope_v1') && vp3_participant_scope_v1()!==null)) return '';
    $id=$_GET['hardware_unit_id']??null;
    if (!is_string($id) || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/iD',$id)!==1) $id=null;
    // Optional device diagnostics cannot interrupt the canonical Chat shell
    // during an incomplete deployment. Device operations still fail closed.
    try{$deviceProfiles=vp3_device_contract_v1()['profiles'];}
    catch(Vp3DeviceExceptionV1){$deviceProfiles=[];}
    $cfg=['endpoint'=>url('/api/hardware-owned-v1.php'),'buildEndpoint'=>url('/api/hardware-builds-v1.php'),
        'deviceEndpoint'=>url('/api/hardware-owned-devices-v1.php'),'deviceWireEndpoint'=>url('/api/device-link-v1.php'),
        'connectedProducts'=>(!function_exists('setting')||(string)setting('vp3_hardware_connected_enabled_v5','1')==='1'),
        'deviceProfiles'=>$deviceProfiles,
        'csrf'=>csrf_token(),'ownerId'=>(int)$user['id'],'agentId'=>$agentId,'pageBinding'=>$pageBinding,
        'autoOpen'=>($_GET['hardware_owned']??null)==='1','id'=>$id,'trackyUrl'=>url('/tracky.php')];
    ob_start();require __DIR__.'/hardware-owned-view-v1.php';$view=(string)ob_get_clean();
    $version=static fn(string $file):string=>substr(hash_file('sha256',dirname(__DIR__).'/'.$file),0,12);
    return '<template id="vp3HardwareOwnedTemplate">'.$view.'</template>'
        .'<link rel="stylesheet" href="'.e(url('/hardware-owned-v1.css?v='.$version('hardware-owned-v1.css'))).'">'
        .'<link rel="stylesheet" href="'.e(url('/hardware-device-v1.css?v='.$version('hardware-device-v1.css'))).'">'
        .'<script src="'.e(url('/hardware-device-guide-v1.js?v='.$version('hardware-device-guide-v1.js'))).'" defer></script>'
        .'<script src="'.e(url('/hardware-device-products-v5.js?v='.$version('hardware-device-products-v5.js'))).'" defer></script>'
        .'<script src="'.e(url('/hardware-device-v1.js?v='.$version('hardware-device-v1.js'))).'" defer></script>'
        .'<script>window.VP3_HARDWARE_OWNED_V1='.json_encode($cfg,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).';</script>'
        .'<link rel="stylesheet" href="'.e(url('/hardware-store-dispatch-v4.css?v='.$version('hardware-store-dispatch-v4.css'))).'">'
        .'<script src="'.e(url('/hardware-store-dispatch-v4.js?v='.$version('hardware-store-dispatch-v4.js'))).'" defer></script>'
        .'<script src="'.e(url('/hardware-owned-v1.js?v='.$version('hardware-owned-v1.js'))).'" defer></script>';
}
