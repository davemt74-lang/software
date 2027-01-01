<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/homeserver-approvals-v028.php';
require_once dirname(__DIR__) . '/includes/homeserver-policy-v035.php';
require_login();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

$user = current_user();
$userId = (int)($user['id'] ?? 0);
if ($userId < 1) {
    http_response_code(401);
    echo json_encode(['ok'=>false,'error'=>'Authentication required.']);
    exit;
}

// A restored tab must not read or review another signed-in account's queue.
if (($_SERVER['HTTP_X_VP3_APPROVAL_OWNER'] ?? '') !== (string)$userId
    || (function_exists('vp3_participant_scope_v1') && vp3_participant_scope_v1() !== null)) {
    http_response_code(403);
    echo json_encode(['ok'=>false,'error'=>'Approval access expired.']);
    exit;
}

function homeserver_approvals_v028_api_error(Throwable $e, int $status=400): never
{
    $message = trim($e->getMessage());
    if ($message === '' || preg_match('/(?:credential key|decrypt|database|sql|openssl|curl)/i', $message)) {
        $message = 'HomeServer approvals could not be updated. Refresh the connection and try again.';
    }
    http_response_code($status);
    echo json_encode(['ok'=>false,'error'=>mb_substr($message, 0, 500)], JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verify_csrf()) {
            http_response_code(419);
            echo json_encode(['ok'=>false,'error'=>'Session expired. Refresh the page and try again.']);
            exit;
        }
        $action = trim((string)($_POST['action'] ?? ''));
        if (in_array($action,['approve','deny','receipt'],true)) {
            $requestId=$_POST['request_id']??null;
            $decision=$action==='receipt'?($_POST['decision']??null):$action;
            $keys=['action','csrf_token','request_id'];
            if ($action==='receipt') $keys[]='decision';
            if ($_GET || array_diff(array_keys($_POST),$keys) || !is_string($requestId)
                || !preg_match('/^[A-Za-z0-9_-]{8,160}$/D',$requestId)
                || ($decision!==null&&!in_array($decision,['approve','deny'],true))) {
                http_response_code(422);
                echo json_encode(['ok'=>false,'error'=>'Invalid approval request.']);
                exit;
            }
            // Receipt checks must not queue behind an interrupted relay wait.
            if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
            if ($action==='receipt') {
                $receipt=homeserver_decision_r7_receipt($userId,$requestId,
                    static fn($actor,$request)=>homeserver_governed_v233_status($actor,$request),$decision);
                echo json_encode(['ok'=>true]+$receipt);
            } else {
                echo json_encode(homeserver_approvals_v028_review($userId,$requestId,$action), JSON_UNESCAPED_SLASHES);
            }
            exit;
        }
        if ($action === 'upgrade_permission') {
            echo json_encode(homeserver_approvals_v028_begin_permission_upgrade($userId), JSON_UNESCAPED_SLASHES);
            exit;
        }
        if ($action === 'check_permission') {
            echo json_encode(homeserver_approvals_v028_check_permission_upgrade($userId), JSON_UNESCAPED_SLASHES);
            exit;
        }
        http_response_code(400);
        echo json_encode(['ok'=>false,'error'=>'Unsupported approvals action.']);
        exit;
    }

    $status = trim((string)($_GET['status'] ?? 'pending'));
    $limit = max(1, min(200, (int)($_GET['limit'] ?? 100)));
    $response=homeserver_approvals_v028_list($userId, $status, $limit);
    if (!empty($response['items']) && homeserver_https_v1300_has_session($userId)) {
        $response['items']=homeserver_decision_r7_mark_held(db(),$userId,$response['items']);
    }
    $response['policy']=homeserver_policy_v035_snapshot($userId,false);
    echo json_encode($response, JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    homeserver_approvals_v028_api_error($e);
}
