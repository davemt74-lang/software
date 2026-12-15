<?php
declare(strict_types=1);
require_once __DIR__.'/hardware-builds-config-v1.php';

function vp3_hardware_chat_runtime_v1(array $user,int $agentId,string $pageBinding): string
{
    if (!vp3_hardware_builds_enabled_v1() || !has_permission('account.access',$user) || !has_permission('chat.access',$user)
        || (function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)) return '';
    $build=$_GET['hardware_build_id']??null;
    if (!is_string($build)||preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/iD',$build)!==1) $build=null;
    $prototype=$_GET['hardware_prototype_id']??null;
    if(!is_string($prototype)||preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/iD',$prototype)!==1)$prototype=null;
    $cfg=['endpoint'=>url('/api/hardware-builds-v1.php'),'csrf'=>csrf_token(),'ownerId'=>(int)$user['id'],'agentId'=>$agentId,'pageBinding'=>$pageBinding,
        'catalog'=>vp3_hardware_catalog_v1(),'deviceEndpoint'=>url('/api/hardware-owned-devices-v1.php'),
        'lab'=>($_GET['hardware_lab']??null)==='1','prototypeId'=>$prototype,
        'autoOpen'=>($_GET['hardware_builds']??null)==='1','buildId'=>$build];
    ob_start();require __DIR__.'/hardware-builds-view-v1.php';$view=(string)ob_get_clean();
    $version=static fn(string $file):string=>substr(hash_file('sha256',dirname(__DIR__).'/'.$file),0,12);
    return '<template id="vp3HardwareBuildsTemplate">'.$view.'</template>'
        .'<link rel="stylesheet" href="'.e(url('/hardware-builds-production-v3.css?v='.$version('hardware-builds-production-v3.css'))).'">'
        .'<link rel="stylesheet" href="'.e(url('/hardware-builds-cost-v2.css?v='.$version('hardware-builds-cost-v2.css'))).'">'
        .'<link rel="stylesheet" href="'.e(url('/hardware-builds-lab-v1.css?v='.$version('hardware-builds-lab-v1.css'))).'">'
        .'<link rel="stylesheet" href="'.e(url('/hardware-builds-v1.css?v='.$version('hardware-builds-v1.css'))).'">'
        .'<script>window.VP3_HARDWARE_BUILDS_V1='.json_encode($cfg,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).';</script>'
        .'<script src="'.e(url('/hardware-builds-explorer-v1.js?v='.$version('hardware-builds-explorer-v1.js'))).'" defer></script>'
        .'<script src="'.e(url('/hardware-builds-live-v1.js?v='.$version('hardware-builds-live-v1.js'))).'" defer></script>'
        .'<script src="'.e(url('/hardware-builds-production-v3.js?v='.$version('hardware-builds-production-v3.js'))).'" defer></script>'
        .'<script src="'.e(url('/hardware-builds-cost-v2.js?v='.$version('hardware-builds-cost-v2.js'))).'" defer></script>'
        .'<script src="'.e(url('/hardware-builds-lab-scene-v1.js?v='.$version('hardware-builds-lab-scene-v1.js'))).'" defer></script>'
        .'<script src="'.e(url('/hardware-builds-lab-v1.js?v='.$version('hardware-builds-lab-v1.js'))).'" defer></script>'
        .'<script src="'.e(url('/hardware-builds-v1.js?v='.$version('hardware-builds-v1.js'))).'" defer></script>';
}
