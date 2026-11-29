<?php
declare(strict_types=1);
$source=getenv('VP3_CANVAS_IMAGES_SOURCE');$root=getenv('VP3_CANVAS_IMAGES_ROOT');
if(!$source||!$root)throw new RuntimeException('Missing isolated Canvas images HTTP setup.');
putenv('VP3_IMAGE_TEST_DSN=sqlite:'.$root.'/images.sqlite');
require $source.'/tests/fixtures/coding-canvas-images-v1.php';
if(PHP_SAPI==='cli'){
    $app=canvas_images_fixture_app();$other=canvas_images_fixture_app(true,8,12);$draft=canvas_images_fixture_app(false);
    $referenceApp=canvas_images_fixture_app();$grant=canvas_images_fixture_settings($referenceApp);
    $reference=vp3_coding_canvas_images_generate_v1($pdo,['id'=>1,'is_active'=>1],7,11,$referenceApp['canvas']['id'],1,$grant['revision_token'],agent_event_uuid_v1920(),['prompt'=>'A saved reference cactus']);
    $reference=vp3_coding_canvas_images_view_v1($pdo,['id'=>1,'is_active'=>1],7,11,$referenceApp['canvas']['id'],1,$grant['revision_token'],$reference['id'],true,
        static fn($url,$body,$key):array=>image_fixture_response_v1($body['size']));
    $pdo->prepare('UPDATE vp3_coding_canvas_image_requests_v1 SET created_at=? WHERE generation_id=?')->execute([gmdate('Y-m-d H:i:s',time()-3600),$reference['id']]);
    $galleryApp=canvas_images_fixture_app();$galleryGrant=canvas_images_fixture_settings($galleryApp);
    $gallerySource=vp3_coding_canvas_images_generate_v1($pdo,['id'=>1,'is_active'=>1],7,11,$galleryApp['canvas']['id'],1,$galleryGrant['revision_token'],agent_event_uuid_v1920(),['prompt'=>'An earlier gallery cover']);
    $gallerySource=vp3_coding_canvas_images_view_v1($pdo,['id'=>1,'is_active'=>1],7,11,$galleryApp['canvas']['id'],1,$galleryGrant['revision_token'],$gallerySource['id'],true,static fn($url,$body,$key):array=>image_fixture_response_v1($body['size']));
    $galleryApp=vp3_coding_canvas_save_draft_v1($pdo,['id'=>1,'is_active'=>1],7,11,$galleryApp['canvas']['id'],'Gallery version two',['html'=>'<h1>Version two</h1><div data-canvas-image-slot="cover"></div>','css'=>'','js'=>''],[],0,null,1);
    $galleryApp=vp3_coding_canvas_mark_tested_v1($pdo,['id'=>1,'is_active'=>1],7,$galleryApp['canvas']['id'],2,$galleryApp['state']['revision']);
    $galleryApp=vp3_coding_canvas_activate_v1($pdo,['id'=>1,'is_active'=>1],7,$galleryApp['canvas']['id'],2,1);
    $galleryGrant=canvas_images_fixture_settings($galleryApp,['edit_enabled'=>true]);
    echo json_encode(['app'=>$app,'other'=>$other,'draft'=>$draft,'reference_app'=>$referenceApp,'reference'=>$reference,
        'gallery_app'=>$galleryApp,'gallery_source'=>$gallerySource,'gallery_grant'=>$galleryGrant],JSON_THROW_ON_ERROR);
}
