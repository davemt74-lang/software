<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/music-connected-artist.php';
header('Content-Type: application/json');
header('Cache-Control: private, no-store');
if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
$pdo=db();
$username=is_string($_GET['artist']??null)?profile_username_normalize($_GET['artist']):'';
$profile=$pdo&&$username!==''?profile_by_username($pdo,$username):null;
if(!$profile||empty($profile['is_active'])||empty($profile['is_public'])){http_response_code(404);exit('{}');}
$workspace=profile_public_artist_workspace($pdo,(int)$profile['user_id']);
$artist=$workspace?music_connected_artist_public($pdo,(int)$workspace['id']):[];
unset($artist['fields']['knowledge']);
echo json_encode($artist,JSON_THROW_ON_ERROR);
