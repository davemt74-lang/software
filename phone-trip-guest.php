<?php
declare(strict_types=1);

header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'");
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');

require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/phone-tracking-v1.php';
require_once __DIR__.'/includes/phone-tracking-http-v1.php';

if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
    header('Content-Type: application/json; charset=utf-8');
    try{
        if(($_SERVER['HTTP_X_VP3_TRIP_GUEST']??'')!=='1'|| !in_array($_SERVER['HTTP_SEC_FETCH_SITE']??'same-origin',['same-origin','none'],true))
            throw new RuntimeException('Trip link unavailable.',404);
        $input=vp3_phone_http_json_v1();
        $pdo=db();
        if(!$pdo)throw new RuntimeException('Trip temporarily unavailable.',503);
        if(array_key_exists('choice',$input)){
            if(count($input)!==3||!array_key_exists('revision',$input))throw new RuntimeException('Invalid reply.',422);
            $reply=vp3_phone_trip_guest_read_v1($pdo,$input['capability']??null,time(),['choice'=>$input['choice'],'revision'=>$input['revision']]);
            if(!$reply)throw new RuntimeException('Trip link unavailable.',404);
            vp3_phone_http_send_v1($reply);
            exit;
        }
        $view=count($input)===1?vp3_phone_trip_guest_read_v1($pdo,$input['capability']??null,time()):null;
        if(!$view)throw new RuntimeException('Trip link unavailable.',404);
        vp3_phone_http_send_v1(['trip'=>$view]);
    }catch(Throwable $error){
        $status=$error instanceof RuntimeException&&!($error instanceof PDOException)?(int)$error->getCode():503;
        http_response_code(in_array($status,[403,409,429],true)?$status:(in_array($status,[400,404,413,415,422],true)?404:503));
        echo '{"ok":false,"error":"Trip link unavailable."}';
    }
    exit;
}
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){http_response_code(405);exit;}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Shared trip | VP3</title>
  <link rel="stylesheet" href="<?= e(url('/assets/phone-map/leaflet.css')) ?>">
  <link rel="stylesheet" href="<?= e(url('/phone-trip-guest-v1.css')) ?>">
  <script defer src="<?= e(url('/assets/phone-map/leaflet.js')) ?>"></script>
  <script defer src="<?= e(url('/phone-trip-status-v1.js')) ?>?v=<?= substr(hash_file('sha256',__DIR__.'/phone-trip-status-v1.js'),0,12) ?>"></script>
  <script defer src="<?= e(url('/phone-trip-guest-v1.js')) ?>?v=<?= substr(hash_file('sha256',__DIR__.'/phone-trip-guest-v1.js'),0,12) ?>"></script>
</head>
<body>
  <main class="trip-guest" data-trip-view data-basemap="<?= e(url('/assets/phone-map/world.json')) ?>">
    <h1>Shared trip</h1>
    <p data-trip-eta hidden></p>
    <p data-trip-message role="status">Opening trip link…</p>
    <section data-pickup-replies aria-label="Pickup replies" hidden>
      <h2>Pickup reply</h2>
      <?php foreach(VP3_TRIP_PICKUP_LABELS_V1 as $choice=>$label): ?>
      <button type="button" data-pickup-choice="<?= e($choice) ?>"><?= e($label) ?></button>
      <?php endforeach; ?>
    </section>
    <p data-pickup-feedback role="status"></p>
    <section data-trip-map hidden aria-label="Live trip map"></section>
  </main>
</body>
</html>
