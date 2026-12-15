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
    if(isset($params['fixture_monitor_delivery'])){
        $posted=vp3_learning_pending_v1($pdo,$owner,vp3_initiative_policy_v1($owner,7));
        $id=$pdo->query("SELECT MAX(id) FROM chat_messages WHERE conversation_id=11 AND context_json LIKE '%specialist_review_v1%'")->fetchColumn();
        echo json_encode(['posted'=>$posted,'id'=>(int)$id])."\n";
        continue;
    }
    if(isset($params['fixture_task'])){
        $meta=json_encode(['conversation_id'=>11,'task_status'=>$params['fixture_task']]);
        if(isset($params['id'])){
            $pdo->prepare("UPDATE agent_memory_items SET metadata_json=? WHERE id=?")->execute([$meta,$params['id']]);
            echo "{}\n";
        }else{
            $pdo->prepare("INSERT INTO agent_memory_items(user_id,user_agent_id,memory_type,subject,memory_text,memory_hash,metadata_json,is_active,first_seen_at,last_seen_at)
                VALUES(1,7,'task','Check garden lighting','Local task',?,?,1,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)")
                ->execute([bin2hex(random_bytes(22)),$meta]);
            echo json_encode(['id'=>(int)$pdo->lastInsertId()])."\n";
        }
        continue;
    }
    if(isset($params['fixture_result'])){
        require_once dirname(__DIR__).'/includes/agent-discovery-learning-v1.php';
        $params['fixture_turn']=vp3_response_prefix_v1('planning',$params['style']).'Schedule an appointment';
    }
    if(isset($params['fixture_turn'])){
        $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message) VALUES(11,1,'user',?)")->execute([$params['fixture_turn']]);
        $first=null;
        $context=['chat_user_message_id'=>(int)$pdo->lastInsertId()];
        if(isset($params['everyday'])){
            require_once dirname(__DIR__).'/includes/agent-discovery-learning-v1.php';
            $turn=vp3_everyday_turn_v1($pdo,$owner,vp3_initiative_principal_v1($pdo,$owner,7),7,11,
                $context['chat_user_message_id'],$params['fixture_turn']);
            if(!empty($params['fixture_lookup'])){
                $items=$turn['workflow']->knowledge($params['fixture_turn'],[
                    ['source'=>'cloud','item_id'=>1,'title'=>'First','excerpt'=>'notes'],
                    ['source'=>'cloud','item_id'=>2,'title'=>'Cobalt','excerpt'=>'notes']
                ]);
                $first=$items[0]['item_id'];
            }
            if($turn)$context['everyday_learning_v1']=$turn;
        }
        if(isset($params['fixture_result'])){
            $ok=$params['fixture_result']==='completed';
            $context['tool_receipt']=vp3_tool_receipt_v1('calendar.manage','create',$ok?'completed':'failed',
                $ok?'':'execution_failed',$ok?$context['chat_user_message_id']:0,1);
        }
        $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(11,NULL,'assistant','Test response',?)")
            ->execute([json_encode($context)]);
        echo json_encode(['id'=>(int)$pdo->lastInsertId(),'first'=>$first,'approach'=>$context['everyday_learning_v1']['style']??null])."\n";
        continue;
    }
    try{
        if(($params['owner']??null)!==1||($params['csrf_token']??null)!=='fixture')throw new RuntimeException('Session changed.',403);
        $s=vp3_discovery_controls_v1($pdo,$owner,$params['agent'],$params['cid'],$params);
        $response=['ok'=>true,'state'=>$s];
    }catch(Throwable $e){$response=['ok'=>false,'status'=>$e->getCode(),'error'=>$e->getMessage()];}
    echo json_encode($response,JSON_THROW_ON_ERROR)."\n";
}
