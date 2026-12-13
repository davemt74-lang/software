<?php
declare(strict_types=1);

function vp3_phone_http_headers_v1(): void
{
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: private, no-store, max-age=0');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
}

function vp3_phone_http_secure_v1(): bool
{
    $https = strtolower((string)($_SERVER['HTTPS'] ?? ''));
    return $https !== '' && $https !== 'off' && $https !== '0';
}

function vp3_phone_http_transport_v1(): void
{
    $host = strtolower((string)parse_url('http://'.($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
    $local = in_array($host, ['localhost','127.0.0.1','[::1]'], true)
        && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true);
    if (!vp3_phone_http_secure_v1() && !$local) {
        throw new RuntimeException('Open Phone Tracking over HTTPS.', 403);
    }
}

function vp3_phone_http_json_v1(array $largeActions=[],array $actionLimits=[]): array
{
    $type = strtolower(trim(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]));
    if ($type !== 'application/json') throw new RuntimeException('Use a JSON request.', 415);
    $limit = max([$largeActions ? 65536 : 4096,...array_values($actionLimits)]);
    $raw = file_get_contents('php://input', false, null, 0, $limit + 1);
    if ($raw === false || strlen($raw) > $limit) throw new RuntimeException('Request too large.', 413);
    $object = json_decode($raw, true, 6);
    if (!is_array($object) || !str_starts_with(ltrim($raw), '{')) throw new RuntimeException('Invalid request.', 422);
    $action = is_string($object['action']??null) ? $object['action'] : '';
    if (strlen($raw) > ($actionLimits[$action] ?? (in_array($action,$largeActions,true) ? 65536 : 4096))) {
        throw new RuntimeException('Request too large.', 413);
    }
    return $object;
}

function vp3_phone_http_send_v1(array $result): void
{
    echo json_encode(['ok'=>true] + $result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

function vp3_phone_http_error_v1(Throwable $error): void
{
    $status = (int)$error->getCode();
    if (!($error instanceof RuntimeException) || $error instanceof PDOException ||
        !in_array($status, [400,401,403,404,405,409,413,415,419,422,429,503], true)) $status = 503;
    http_response_code($status);
    $message = match ($status) {
        401,419 => 'Your session changed. Refresh before continuing.',
        403,404 => 'This phone connection or request is unavailable. Check the connection and permissions.',
        409 => 'The device or invitation changed. Refresh its status before trying again.',
        413,415,400,422 => 'Check the phone request and try again.',
        405 => 'Use the correct method for this phone action.',
        429 => 'Please wait before trying again.',
        default => 'Phone Tracking is unavailable. Check the database upgrade and try again.',
    };
    // These fixed instructions contain no device, account, place name or position.
    if ($error::class === RuntimeException::class && in_array($error->getMessage(),[
        'A saved place already uses that name.', 'Choose a place name using up to 80 characters.',
        'Wait for a fresh location from this phone.', 'Enable Allow saved places on this phone while sharing.',
        'This saved place was deleted.', 'History settings changed. Refresh this phone.',
        'Start sharing location on this phone before requesting location history.',
        'Run Database Upgrade for media reviews.', 'Run Database Upgrade for retakes.',
        'Submitted media unavailable.', 'Private media receipt unavailable.', 'Media source changed.',
        'Private media context changed.', 'Review operation changed.',
        'This review changed. Refresh it before choosing an action.',
        'Enable Editor uploads for this same phone before requesting a retake.',
        'The phone moved to another private conversation. Open its current Chat.',
        'Review the current take or cancel the pending request first.',
        'Review the newest take or cancel the pending retake first.', 'No pending retake to cancel.',
        'Enter retake instructions up to 1,000 characters.', 'Editor uploads are disabled for this phone.',
        'Editor permission changed. Save a copy or discard this draft.',
        'Retake request unavailable.', 'Retake media or source changed.', 'Retake conversation changed.',
        'A replacement was already received for this request. Save a copy of this take.',
        'This retake request was cancelled. Save a copy of this take.',
        'This retake request expired. Ask the owner for another request.',
        'The owner already reviewed another take. Save a copy of this take.',
        'This retake upload was discarded or changed.', 'Another take is already uploading for this request.',
        'Too many discarded uploads for this request. Ask the owner for another request.',
        'Approve the new take before replacing a timeline clip.',
        'Timeline changed. Preview the replacement again.', 'The original has no replaceable project clip.',
        'The original timeline clip is no longer available for replacement.',
        'The original timeline clip changed. Review it in the editor.', 'The original clip changed or is locked.',
        'The original clip needs review in the editor.',
        'Confirm the new video duration in the editor before replacing this clip.',
        'Replacement duration needs review in the editor.',
        'This stop now exceeds the selected detour limit.'
    ],true)) $message=$error->getMessage();
    $result = ['ok'=>false, 'error'=>$message];
    // Only the explicit, public migration condition gets a machine-readable code.
    // Never forward arbitrary exception messages or database details.
    if ($status === 503 && $error::class === RuntimeException::class && $error->getMessage() === 'Upgrade required.') {
        $result['code'] = 'upgrade_required';
    }
    if($error::class===RuntimeException::class){
        $code=match($error->getMessage()){
            'Phone chat unavailable.'=>'chat_unavailable',
            'Phone unavailable.','Phone connection unavailable.','This phone is unavailable.'=>'connection_changed',
            'The account owner must create Main Feed with + in Chats.'=>'main_feed_required',
            'Run Database Upgrade to route phone messages to Main Feed.'=>'upgrade_required',
            default=>null,
        };
        if($code!==null)$result['code']=$code;
    }
    echo json_encode($result);
}
