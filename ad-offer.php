<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/advertising-campaigns-v1.php';
require_once __DIR__.'/includes/participant-updates-v1.php';
require_permission('chat.access');
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
if (vp3_participant_scope_v1() !== null) { http_response_code(403); exit; }
try {
    $shopper = (int)current_user()['id'];
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['promo'])) {
        $target = ad_inbox_promotion(db(), $shopper, (string)$_GET['promo']);
        header('Location: '.$target, true, 302);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); header('Allow: POST'); exit; }
    if (!verify_csrf()) { http_response_code(403); exit; }
    if(($_POST['remove_considering']??'')==='1'){
        ad_remove_considering(db(),$shopper,(string)($_GET['p']??''));
        header('Content-Type: application/json');
        echo json_encode(['removed'=>true]);
        exit;
    }
    if(isset($_POST['operation'])){
        header('Content-Type: application/json');
        try{
            $agent=filter_var($_POST['agent_id']??null,FILTER_VALIDATE_INT);
            $chat=filter_var($_POST['conversation_id']??null,FILTER_VALIDATE_INT);
            $message=filter_var($_POST['message_id']??null,FILTER_VALIDATE_INT);
            if($agent===false||$agent<0||!$chat||$chat<1||!$message||$message<1
                ||!is_string($_GET['p']??null)||!is_string($_POST['operation']))throw new InvalidArgumentException();
            $result=vp3_ad_chat_action(db(),current_user(),$agent,$chat,$message,$_GET['p'],$_POST['operation']);
            echo json_encode($result,JSON_THROW_ON_ERROR);
        }catch(Throwable $error){
            http_response_code($error instanceof PDOException?503:($error instanceof InvalidArgumentException?422:
                (in_array($error->getCode(),[403,404,409],true)?$error->getCode():503)));
            echo json_encode(['error'=>'This offer is unavailable.']);
        }
        exit;
    }
    $label=ad_save_offer(db(), $shopper, (string)($_GET['p'] ?? ''));
    header('Content-Type: application/json');
    echo json_encode(['label'=>$label], JSON_THROW_ON_ERROR);
} catch (DomainException $e) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo $e->getMessage();
}
