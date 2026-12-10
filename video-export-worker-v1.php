<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') { http_response_code(404);exit; }
ini_set('display_errors','stderr');
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/video-export-render-v1.php';
require_once __DIR__.'/includes/video-export-chat-v1.php';

$pdo=db();
if (!$pdo||!vp3_video_export_ready_v1($pdo)) { fwrite(STDERR,"Run Database Upgrade for video export.\n");exit(1); }
$root=STONEFELLOW_ROOT.'/private/video-exports-v1';
if (!is_dir($root)&&!mkdir($root,0700,true)&&!is_dir($root)) {fwrite(STDERR,"Private export storage is unavailable.\n");exit(1);}
$lock=fopen($root.'/worker.lock','c+');
if (!$lock) {fwrite(STDERR,"The export worker lock is unavailable.\n");exit(1);}
if (!flock($lock,LOCK_EX|LOCK_NB)) {fclose($lock);exit(0);}
chmod($root.'/worker.lock',0600);
$result='failed';
try {
    $ffmpeg=vp3_video_export_binary_v1('ffmpeg');
    $ffprobe=vp3_video_export_binary_v1('ffprobe');
    if (!$ffmpeg||!$ffprobe||!function_exists('proc_open')) {
        vp3_video_export_worker_seen_v1($pdo,'unavailable');
        fwrite(STDERR,"The export worker needs FFmpeg, FFprobe and PHP process support.\n");
    } else {
        $encoders=vp3_video_export_process_v1([$ffmpeg,'-hide_banner','-encoders'],$root,microtime(true)+10,static fn()=>null,
            'The worker could not start FFmpeg.');
        if (!preg_match('/\blibx264\b/',$encoders)||!preg_match('/\baac\b/',$encoders)) {
            vp3_video_export_worker_seen_v1($pdo,'unavailable');
            fwrite(STDERR,"FFmpeg needs the H.264 and AAC encoders for MP4 export.\n");
        } else {
            vp3_video_export_worker_seen_v1($pdo,'ready');
            $result=vp3_video_export_tick_v1($pdo,$root,$ffmpeg,$ffprobe);
        }
    }
    echo json_encode(['state'=>$result],JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable) {
    vp3_video_export_worker_seen_v1($pdo,'unavailable');
    fwrite(STDERR,"The video export worker could not complete its run.\n");
} finally {
    try {
        vp3_video_export_chat_flush_v1($pdo);
    } catch (Throwable) {
        fwrite(STDERR,"Chat export delivery will retry on the next worker run.\n");
    }
    try {
        require_once __DIR__.'/includes/production-video-revision-chat-v1.php';
        vp3_desk_video_revision_chat_flush_v1($pdo);
    } catch (Throwable) {
        fwrite(STDERR,"Production revision delivery will retry on the next worker run.\n");
    }
    try {
        require_once __DIR__.'/includes/production-video-review-chat-v1.php';
        vp3_desk_video_review_chat_flush_v1($pdo);
    } catch (Throwable) {
        fwrite(STDERR,"Production review delivery will retry on the next worker run.\n");
    }
    try {
        require_once __DIR__.'/includes/phone-video-scenes-v1.php';
        vp3_scene_work_v1($pdo);
    } catch (Throwable) {
        fwrite(STDERR,"Phone video analysis will retry on the next worker run.\n");
    }
    flock($lock,LOCK_UN);
    fclose($lock);
}
exit($result==='failed'?1:0);
