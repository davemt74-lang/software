<?php
declare(strict_types=1);

// Playwright clients share one isolated database. No network or live account.
if(PHP_SAPI!=='cli')exit;
define("VP3_DIRECTORY_BROWSER",true);
ob_start();
require __DIR__.'/agent-education-order-v1.php';
ob_end_clean();
echo json_encode($full['directory']['items'],JSON_THROW_ON_ERROR)."\n";
while(($raw=fgets(STDIN))!==false){
    $params=json_decode($raw,true,10,JSON_THROW_ON_ERROR);
    if(isset($params['fixture_turn'])){
        $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message) VALUES(11,1,'user',?)")->execute([$params['fixture_turn']]);
        $context=['chat_user_message_id'=>(int)$pdo->lastInsertId()];
        $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(11,NULL,'assistant','Test response',?)")
            ->execute([json_encode($context)]);
        echo json_encode(['id'=>(int)$pdo->lastInsertId()])."\n";
        continue;
    }
    try{
        if(($params['owner']??null)!==1||($params['csrf_token']??null)!=='fixture')throw new RuntimeException('Session changed.',403);
        $s=vp3_discovery_controls_v1($pdo,$owner,$params['agent'],$params['cid'],$params);
        $response=['ok'=>true,'state'=>$s];
    }catch(Throwable $e){$response=['ok'=>false,'status'=>$e->getCode(),'error'=>$e->getMessage()];}
    echo json_encode($response,JSON_THROW_ON_ERROR)."\n";
}
