<?php
declare(strict_types=1);

require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-catch-up-v1.php';
require_once dirname(__DIR__).'/includes/agent-opportunity-board.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

try {
    $user = current_user();
    if (!$user) throw new RuntimeException('Sign in to manage specialist opportunities.', 401);
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (!in_array($method,['GET','POST'],true)) {
        header('Allow: GET, POST');
        throw new RuntimeException('Use GET or POST.', 405);
    }
    $binding = (string)($_SERVER['HTTP_X_VP3_WORKING_ATTENTION'] ?? '');
    if ($binding === '' || !hash_equals(vp3_catch_up_page_binding_v1($user),$binding)) {
        throw new RuntimeException('Your Agent session changed. Refresh and try again.', 403);
    }
    $input = $_GET;
    if ($method === 'POST') {
        $raw = (string)file_get_contents('php://input',false,null,0,8193);
        if (strlen($raw) > 8192) throw new RuntimeException('The opportunity update is too large.', 413);
        $input = json_decode($raw,true,8,JSON_THROW_ON_ERROR);
        if (!is_array($input) || array_is_list($input)) throw new InvalidArgumentException('Choose a opportunity.');
        if (!is_string($input['csrf_token'] ?? null) || !hash_equals(csrf_token(),$input['csrf_token'])) {
            throw new RuntimeException('Your Agent session changed. Refresh and try again.', 419);
        }
    }
    $rawAgent = $input['agent_id'] ?? null;
    $rawChat = $input['conversation_id'] ?? null;
    foreach ([$rawAgent,$rawChat] as $id) {
        if ((!is_int($id) && !is_string($id)) || !preg_match('/\A(?:0|[1-9][0-9]{0,15})\z/D',(string)$id)
            || (int)$id > 9007199254740991) throw new InvalidArgumentException('Choose an exact Agent and saved Chat.');
    }
    if ((int)$rawChat < 1) throw new InvalidArgumentException('Choose a saved Chat.');
    $pdo = db();
    if (!$pdo) throw new RuntimeException('specialist opportunities are unavailable.', 503);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    if($method==='POST')vp3_opportunity_action($pdo,$user,(int)$rawAgent,(int)$rawChat,$input);
    $state=vp3_opportunity_public_board(vp3_opportunity_board($pdo,$user,(int)$rawAgent,(int)$rawChat));
    echo json_encode(['ok'=>true,'state'=>$state],JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $error) {
    $status = match (true) {
        $error instanceof InvalidArgumentException, $error instanceof JsonException=>422,
        in_array($error->getCode(),[401,403,405,409,413,419,422,503],true)=>(int)$error->getCode(),
        default=>503,
    };
    http_response_code($status);
    echo json_encode(['ok'=>false,'error'=>match ($status) {
        401=>'Sign in to manage specialist opportunities.',
        403=>'Your Agent session or Chat access changed.',
        405=>'Use GET or POST to manage specialist opportunities.',
        409=>'specialist opportunities changed. Refresh and try again.',
        413=>'The opportunity update is too large.',
        419=>'Your Agent session changed. Refresh and try again.',
        422=>'Choose a valid opportunity and saved Chat.',
        default=>'specialist opportunities are unavailable.',
    }],JSON_UNESCAPED_SLASHES);
}
