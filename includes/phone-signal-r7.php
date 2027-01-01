<?php
declare(strict_types=1);

// A single, expiring rendezvous per owner. Only opaque descriptions are
// exchanged. The test key, peer fingerprints and measurements stay at the ends.
require_once __DIR__.'/phone-diagnostics-r7.php';
require_once __DIR__.'/homeserver-health-r7.php';

function phone_signal_assert_r7(bool $ok): void
{
    if (!$ok) throw new RuntimeException('Diagnostic unavailable.');
}

function phone_signal_home_r7(PDO $db, int $owner, string $session='', string $device=''): array
{
    $sql="SELECT s.user_id, s.device_id, c.device_id AS connected_device, s.session_token_hash, s.last_seen_at
        FROM homeserver_https_sessions s
        JOIN users u ON u.id=s.user_id AND u.is_active=1
        JOIN homeserver_connections c ON c.user_id=s.user_id AND c.device_id=s.device_id
        WHERE s.status='active' AND c.status IN ('paired','connected')
        AND LENGTH(c.homeserver_token_enc)>0 AND COALESCE(LENGTH(c.relay_token_enc),0)=0 AND ";
    if ($owner>0) {
        $query=$db->prepare($sql.'s.user_id=? LIMIT 2');
        $query->execute([$owner]);
    } else {
        phone_signal_assert_r7(strlen($session)>=32 && strlen($session)<=512
            && preg_match('/^hs-[a-f0-9]{24}$/D',$device)===1);
        $query=$db->prepare($sql.'s.session_token_hash=? AND s.device_id=? LIMIT 2');
        $query->execute([hash('sha256',$session),$device]);
    }
    $rows=$query->fetchAll(PDO::FETCH_ASSOC);
    phone_signal_assert_r7(count($rows)===1);
    $row=$rows[0];
    phone_signal_assert_r7((int)$row['user_id']>0 && $row['device_id']===$row['connected_device']
        && preg_match('/^hs-[a-f0-9]{24}$/D',$row['device_id'])===1
        && preg_match('/^[a-f0-9]{64}$/D',$row['session_token_hash'])===1);
    if ($owner===0) {
        phone_signal_assert_r7($row['device_id']===$device && hash_equals($row['session_token_hash'],hash('sha256',$session)));
    }
    $now=time();
    $seen=homeserver_health_time_r7($row['last_seen_at'],$now);
    phone_signal_assert_r7($seen!==null && $now-$seen<VP3_HOMESERVER_HTTPS_ONLINE_SECONDS);
    return ['owner'=>(int)$row['user_id'],'home'=>$row['device_id'],
        'binding'=>hash('sha256',"health-r7\0".$row['device_id']."\0".$row['session_token_hash'])];
}

function phone_signal_shape_r7(array $in, bool $holder): string
{
    $action=$in['action']??'';
    $shapes=$holder ? ['review'=>[], 'answer'=>['sid','box'], 'poll'=>['sid'], 'close'=>['sid']]
        : ['list'=>[], 'open'=>['device','revision','sid','box'], 'poll'=>['sid'], 'close'=>['sid']];
    phone_signal_assert_r7(is_string($action) && isset($shapes[$action]));
    $fields=$shapes[$action];
    phone_signal_assert_r7(count($in)===1+count($fields));
    foreach ($fields as $name) {
        $value=$in[$name]??null;
        phone_signal_assert_r7(is_string($value) && match($name) {
            'device'=>preg_match('/^[a-z0-9._:-]{1,128}$/iD',$value)===1,
            'revision'=>preg_match('/^[a-f0-9]{64}$/D',$value)===1,
            'sid'=>preg_match('/^[a-f0-9]{32}$/D',$value)===1,
            'box'=>strlen($value)>=64 && strlen($value)<=24576 && strlen($value)%4===0
                && base64_decode($value,true)!==false,
        });
    }
    return $action;
}

// Pure state transition. No request can renew the review or media deadline.
function phone_signal_step_r7(?array &$slot, array $in, array $home, ?array $phone, int $now): array
{
    $holder=$phone!==null;
    $action=phone_signal_shape_r7($in,$holder);
    $me=$holder?'phone':'home';
    $peer=$holder?'home':'phone';
    $expired=!$slot || $now<max($slot['born'],$slot['home'],$slot['phone']) || $now>=$slot['until']
        || $now-$slot['home']>=9 || ($slot['phone'] && $now-$slot['phone']>=9);
    if ($action==='open') {
        phone_signal_assert_r7(($slot['sid']??null)!==$in['sid']);
        phone_signal_assert_r7($expired || ($slot['stopped'] && (!$slot['phone'] || count($slot['stopped'])===2))
            || $slot['binding']!==$home['binding']);
        // Retain a bounded list of used session IDs across rapid restarts.
        // Replacing a stopped run must not make its earlier invitation reusable.
        $recent=array_filter($slot['recent']??[],static fn($expiry)=>$expiry>$now);
        phone_signal_assert_r7(!isset($recent[$in['sid']]) && count($recent)<64);
        $recent[$in['sid']]=$now+250;
        $slot=['binding'=>$home['binding'],'target'=>hash('sha256',$in['device']),
            'revision'=>$in['revision'],'sid'=>$in['sid'],'offer'=>$in['box'],'answer'=>null,
            'home'=>$now,'phone'=>0,'born'=>$now,'until'=>$now+180,'stopped'=>[],'recent'=>$recent];
        return ['remaining'=>180];
    }
    phone_signal_assert_r7(!$expired && hash_equals($slot['binding'],$home['binding']));
    if ($holder) {
        phone_signal_assert_r7(hash_equals($slot['target'],hash('sha256',$phone['device']))
            && hash_equals($slot['revision'],$phone['revision']) && $phone['owner']===$home['owner']);
    }
    if ($action!=='review') phone_signal_assert_r7(hash_equals($slot['sid'],$in['sid']));
    if ($action==='close') {
        $slot['stopped'][$me]=true;
        $slot['offer']=$slot['answer']=null;
        $slot['until']=min($now+9,$slot['until']);
        return ['closed'=>true,'confirmed'=>isset($slot['stopped'][$peer])];
    }
    if ($slot['stopped']) return ['closed'=>true,'confirmed'=>isset($slot['stopped'][$peer])];
    if ($action==='review') {
        phone_signal_assert_r7(!$slot['answer']);
        return ['sid'=>$slot['sid'],'box'=>$slot['offer'],'home'=>$home['home'],
            'device'=>$phone['device'],'revision'=>$phone['revision'],'remaining'=>$slot['until']-$now];
    }
    if ($action==='answer') {
        phone_signal_assert_r7(!$slot['answer']);
        $slot['answer']=$in['box'];
        $slot['offer']=null;
        $slot['until']=$now+65;
    } elseif ($holder) {
        phone_signal_assert_r7($slot['phone']>0);
    }
    $slot[$me]=$now;
    return ['remaining'=>$slot['until']-$now] + (!$holder && $slot['answer'] ? ['box'=>$slot['answer']] : []);
}

function phone_signal_caller_r7(PDO $db, bool $holder): array
{
    $phone=$holder ? phone_diagnostics_authority_r7($db) : null;
    $home=phone_signal_home_r7($db,$phone['owner']??0,
        $_SERVER['HTTP_X_VP3_HOMESERVER_SESSION']??'',$_SERVER['HTTP_X_HOMESERVER_DEVICE']??'');
    return [$phone,$home];
}

// A pending file may be an interrupted stop. Never serve the previous
// invitation or response if it is unclear which state was committed.
function phone_signal_discard_r7(string $path): void
{
    foreach ([$path,$path.'.new'] as $part) {
        if (file_exists($part)) phone_signal_assert_r7(@unlink($part));
    }
}

// Keep short-lived ciphertext outside the web root and all application data.
// A private directory and a single advisory lock serialize opens and cleanup.
function phone_signal_exchange_r7(PDO $db, array $in, bool $holder): array
{
    $action=phone_signal_shape_r7($in,$holder);
    [$phone,$home]=phone_signal_caller_r7($db,$holder);
    if ($action==='list') return ['home'=>$home['home'],'devices'=>phone_diagnostics_devices_r7($db,$home['owner'])];
    $temp=realpath(sys_get_temp_dir());
    $root=realpath(dirname(__DIR__));
    phone_signal_assert_r7($temp!==false && $root!==false && !str_starts_with($temp.DIRECTORY_SEPARATOR,$root.DIRECTORY_SEPARATOR));
    $dir=$temp.'/vp3-r7-'.substr(hash('sha256',$root),0,24);
    if (!is_dir($dir)) @mkdir($dir,0700);
    phone_signal_assert_r7(is_dir($dir) && !is_link($dir) && (fileperms($dir)&0077)===0
        && (!function_exists('posix_geteuid') || fileowner($dir)===posix_geteuid()));
    $id=hash('sha256',(string)$home['owner']);
    $path=$dir.'/'.$id;
    $lock=fopen($dir.'/lock-'.substr($id,0,1),'c');
    phone_signal_assert_r7($lock!==false);
    try {
        $deadline=hrtime(true)+200000000;
        while (!flock($lock,LOCK_EX|LOCK_NB,$blocked)) {
            phone_signal_assert_r7($blocked===1 && hrtime(true)<$deadline);
            usleep(5000);
        }
        if ($action==='open') {
            foreach (glob($dir.'/'.substr($id,0,1).str_repeat('?',63).'*')?:[] as $old) {
                if (preg_match('/^[a-f0-9]{64}(?:\.new)?$/D',basename($old)) && filemtime($old)<time()-250) {
                    @unlink($old);
                }
            }
        }
        if (is_file($path.'.new')) phone_signal_discard_r7($path);
        $slot=null;
        if (is_file($path)) {
            try {
                $slot=json_decode((string)file_get_contents($path),true,8,JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                phone_signal_discard_r7($path);
            }
        }
        // A caller can lose its grant while waiting on another request.
        phone_signal_assert_r7(phone_signal_caller_r7($db,$holder)===[$phone,$home]);
        $devices=$holder ? [] : phone_diagnostics_devices_r7($db,$home['owner']);
        if (!$holder && $action!=='close') {
            $matches=array_filter($devices,static fn($d)=>
                $action==='open' ? ($d['device']===$in['device'] && $d['revision']===$in['revision'])
                    : (hash('sha256',$d['device'])===($slot['target']??null) && $d['revision']===($slot['revision']??null)));
            phone_signal_assert_r7(count($matches)===1);
        }
        $out=phone_signal_step_r7($slot,$in,$home,$phone,time());
        if ($action!=='review') {
            $bytes=json_encode($slot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
            $pending=$path.'.new';
            if (@file_put_contents($pending,$bytes)!==strlen($bytes) || !@rename($pending,$path)) {
                phone_signal_discard_r7($path);
                throw new RuntimeException('Diagnostic unavailable.');
            }
        }
        return $out;
    } finally {
        fclose($lock);
    }
}

function phone_signal_request_r7(bool $holder): never
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    try {
        vp3_phone_http_transport_v1();
        phone_signal_assert_r7(($_SERVER['REQUEST_METHOD']??'')==='POST' && ($holder || !$_GET)
            && explode(';',$_SERVER['CONTENT_TYPE']??'')[0]==='application/json'
            && (int)($_SERVER['CONTENT_LENGTH']??0)<=28672);
        $raw=file_get_contents('php://input',false,null,0,28673);
        phone_signal_assert_r7(is_string($raw) && strlen($raw)<=28672);
        $in=json_decode($raw,true,4,JSON_THROW_ON_ERROR);
        if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
        $result=phone_signal_exchange_r7(db(),$in,$holder);
        echo json_encode(['ok'=>true]+$result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
    } catch (Throwable) {
        http_response_code(409);
        echo '{"ok":false}';
    }
    exit;
}

function phone_signal_holder_r7(): never
{
    phone_signal_request_r7(true);
}
