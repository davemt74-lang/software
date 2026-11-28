<?php
declare(strict_types=1);
$source=getenv('VP3_CANVAS_IMAGES_SOURCE');$root=getenv('VP3_CANVAS_IMAGES_ROOT');
if(!$source||!$root)throw new RuntimeException('Missing isolated Canvas images HTTP setup.');
putenv('VP3_IMAGE_TEST_DSN=sqlite:'.$root.'/images.sqlite');
require $source.'/tests/fixtures/coding-canvas-images-v1.php';
if(PHP_SAPI==='cli'){
    $app=canvas_images_fixture_app();$other=canvas_images_fixture_app(true,8,12);$draft=canvas_images_fixture_app(false);
    echo json_encode(['app'=>$app,'other'=>$other,'draft'=>$draft],JSON_THROW_ON_ERROR);
}
