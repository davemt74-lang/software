<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/phone-agent-workspace-v1.php';
require_once __DIR__.'/includes/phone-tracking-http-v1.php';
require_once __DIR__.'/includes/production-desk-v1.php';
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
try {
    vp3_phone_http_transport_v1();
    if (!in_array($_SERVER['REQUEST_METHOD']??'',['GET','HEAD'],true)) throw new RuntimeException('Use GET or HEAD.',405);
    $pdo=db();$u=current_user();
    if (!$pdo||!$u) throw new RuntimeException('Sign in.',401);
    if (!vp3_desk_ready_v1($pdo)) throw new RuntimeException('Upgrade required.',503);
    $pid=vp3_desk_id_v1($_GET['production']??null);$id=vp3_desk_id_v1($_GET['node']??null);
    $file=vp3_desk_transaction_v1($pdo,static function() use($pdo,$u,$pid,$id): array {
        vp3_phone_agent_workspace_owner_v1($pdo,$u,true);
        $s=vp3_desk_scope_v1($pdo,(int)$u['id'],$pid);$n=vp3_desk_row_v1($pdo,$s,'nodes',$id);
        if ($n['kind']!=='media'||!vp3_desk_node_visible_v1($pdo,$s,$n)||!vp3_desk_source_safe_v1($pdo,$s,$n)['available']) throw new RuntimeException('Media unavailable.',404);
        $row=vp3_desk_source_row_v1($pdo,$n);
        $root=realpath(media_studio_user_root((int)$n['source_owner_id']));
        $path=realpath(STONEFELLOW_ROOT.'/'.ltrim((string)$row['file_path'],'/'));
        if (!$root||!$path||!str_starts_with($path,$root.DIRECTORY_SEPARATOR)||!is_file($path)||!media_studio_mime_allowed($row['media_type'],$row['mime_type'])) throw new RuntimeException('Media unavailable.',404);
        $handle=fopen($path,'rb');
        if (!$handle) throw new RuntimeException('Media unavailable.',404);
        return ['handle'=>$handle,'size'=>(int)fstat($handle)['size'],'mime'=>$row['mime_type'],'id'=>$n['id']];
    });
    $size=$file['size'];$start=0;$end=$size-1;$status=200;$range=$_SERVER['HTTP_RANGE']??'';
    if ($range!=='') {
        if (!is_string($range)||!preg_match('/\Abytes=([0-9]*)-([0-9]*)\z/D',$range,$m)||($m[1]===''&&$m[2]==='')) throw new RuntimeException('Invalid range.',416);
        if ($m[1]==='') {$length=min($size,(int)$m[2]);$start=$size-$length;}
        else {$start=(int)$m[1];$end=$m[2]!==''?min($end,(int)$m[2]):$end;}
        if ($start<0||$start>$end||$start>=$size) {header('Content-Range: bytes */'.$size);throw new RuntimeException('Invalid range.',416);}
        $status=206;
    }
    header('Content-Type: '.$file['mime']);header('Accept-Ranges: bytes');header('Content-Disposition: inline; filename="production-media-'.$id.'"');
    header('Content-Length: '.($end-$start+1));http_response_code($status);
    if ($status===206) header('Content-Range: bytes '.$start.'-'.$end.'/'.$size);
    if (($_SERVER['REQUEST_METHOD']??'')==='HEAD') {fclose($file['handle']);exit;}
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    fseek($file['handle'],$start);$remaining=$end-$start+1;
    while ($remaining>0&&!feof($file['handle'])) {
        $chunk=fread($file['handle'],min(1048576,$remaining));if ($chunk===false||$chunk==='') break;
        echo $chunk;$remaining-=strlen($chunk);if (connection_aborted()) break;
    }
    fclose($file['handle']);
} catch (Throwable $e) {
    if (isset($file['handle'])&&is_resource($file['handle'])) fclose($file['handle']);
    $code=$e instanceof RuntimeException&&!($e instanceof PDOException)&&in_array((int)$e->getCode(),[401,403,404,405,416,422,503],true)?(int)$e->getCode():503;
    http_response_code($code);header('Content-Type: text/plain; charset=UTF-8');echo 'Production media unavailable.';
}
