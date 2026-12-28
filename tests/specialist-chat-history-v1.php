<?php
declare(strict_types=1);
define('VP3_IMAGE_SUGGESTION_EXPORT',true);
// The isolated pipeline already stubs the other functions in ai-settings.
define('POST_KEY',random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
function ai_encrypt_secret(string $value):string{
    $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return $nonce.sodium_crypto_secretbox($value,$nonce,POST_KEY);
}
function ai_decrypt_secret(string $value):string{
    $len=SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
    return sodium_crypto_secretbox_open(substr($value,$len),substr($value,0,$len),POST_KEY)?:'';
}
require __DIR__.'/agent-image-opportunity-v1.php';

$render=static fn(array $row)=>vp3_coordination_chat_history_v1($pdo,$owner,7,$chat,[$row],true)[0];
$shown=$render($post);
$sealed=json_decode($post['context_json'],true);
$hasDetails=static fn(array $row)=>str_contains($row['message'],$idea['objective'])&&str_contains($row['message'],$idea['rationale']);
canvas_pipeline_check(isset($sealed['specialist_copy_v1'])&&!str_contains(json_encode($post),$idea['objective'])
    &&!str_contains($shown['context_json'],'specialist_copy_v1')&&$hasDetails($shown)
    &&json_decode($shown['context_json'],true)['image_opportunity_v1']===$approval,'live display keeps the verified button and never returns the protected copy');
require_once dirname(__DIR__).'/includes/agent-initiative-engagement-status-v1.php';
$cards=static fn()=>array_column(vp3_initiative_engagement_cards_v1($pdo,$owner,7,$chat),null,'message_id')[(int)$post['id']]??null;
$status=fn($row)=>vp3_specialist_post_diagnostic_v1($pdo,$owner,7,$chat,$row);
$event=$pdo->query("SELECT * FROM vp3_specialist_events_v1 WHERE message_id=".(int)$post['id'])->fetch(PDO::FETCH_ASSOC);
canvas_pipeline_check($status($post)['copy']==='sealed'&&$status(['id'=>0]+$post)===null
    &&vp3_specialist_save_copy_v1($event,['text'=>str_repeat('a',33000)],$issue)===null&&$issue==='copy_too_large',
    'diagnostics reject mismatched rows and distinguish unreadable, protected and oversized copies');
$zone=date_default_timezone_get();
try{
    date_default_timezone_set('America/Phoenix');
    $pdo->exec('PRAGMA query_only=ON');
    $stamp=$pdo->query('SELECT created_at FROM chat_messages WHERE id='.(int)$post['id'])->fetchColumn();
    canvas_pipeline_check($cards()===['event_id'=>(int)$event['id'],'specialist'=>'brainstorm','display'=>'current_policy','copy'=>'sealed',
        'message_id'=>(int)$post['id'],'at'=>str_replace(' ','T',$stamp).'+00:00'],'specialist DDD receipt contains UTC write time, scope-safe status and IDs only');
}finally{$pdo->exec('PRAGMA query_only=OFF');date_default_timezone_set($zone);}
$pdo->exec("SAVEPOINT rotation");
$pdo->exec("UPDATE agent_memory_items SET metadata_json=json_set(metadata_json,'$.revision','".str_repeat('f',32)."') WHERE memory_type='initiative_policy' AND user_agent_id=7");
$retired=$render($post);
canvas_pipeline_check($cards()['display']==='retired'&&$status($post)['display']==='retired'&&$retired['id']===$post['id']&&$hasDetails($retired)
    &&str_starts_with($retired['message'],'Past update')&&!str_contains($retired['context_json'],'image_opportunity_v1')
    &&!$hasDetails($project()),'rotating preferences keeps authorized display without reviving model context or image approval');
$pdo->exec("SAVEPOINT event_type");
$pdo->exec("UPDATE vp3_specialist_events_v1 SET kind='finding_due' WHERE message_id=".(int)$post['id']);
$finding=$render($post);
canvas_pipeline_check(str_contains($finding['message'],'A deferred finding reached its review time.')&&!str_contains($finding['message'],'agent-finding-report.php'),
    'a delivered reminder retains wording while an old action link is retired');
$pdo->exec("UPDATE agent_memory_items SET metadata_json=json_set(metadata_json,'$.enabled',json('false')) WHERE memory_type='initiative_policy' AND user_agent_id=7");
canvas_pipeline_check(!str_contains($render($post)['message'],'A deferred finding')&&$status($post)===null,
    'a disabled policy cannot grant historical access');
$pdo->exec("ROLLBACK TO event_type; RELEASE event_type");
$pdo->exec("UPDATE vp3_specialist_events_v1 SET state='superseded' WHERE message_id=".(int)$post['id']);
canvas_pipeline_check(!$hasDetails($render($post))&&$cards()['copy']==='withheld'&&$status($post)['display']==='withdrawn','a revoked posted event cannot be restored');
$pdo->exec("ROLLBACK TO rotation; RELEASE rotation");
$legacy=$post;
unset($sealed['specialist_copy_v1']);
$legacy['context_json']=json_encode($sealed);
$count=canvas_pipeline_count('chat_messages');
vp3_opportunity_action($pdo,$owner,7,$chat,['action'=>'dismiss','id'=>$idea['id'],'revision'=>$idea['revision']]);
foreach([$post,$legacy] as $message){
    $past=$render($message);
    $info=json_decode($past['context_json'],true);
    canvas_pipeline_check($past['id']===$post['id']&&$hasDetails($past)&&str_starts_with($past['message'],'Past update')
        &&($info['specialist_history_v1']??false)===true&&count($info)===3,'dismissal keeps original wording on the same row without live actions or priority');
}
canvas_pipeline_check(!$hasDetails($project()),'expired history cannot become current context for the model or a new image approval');
$pdo->exec("UPDATE agent_memory_items SET subject='Replacement task title',metadata_json=JSON_SET(metadata_json,'$.task_status','completed') WHERE id=11001");
canvas_pipeline_check($hasDetails($render($post))&&!$hasDetails($render($legacy)),'after the source has changed only the verified saved copy can restore the post');
$wrong=['id'=>99999]+$post;
canvas_pipeline_check(!$hasDetails($render($wrong))&&!$hasDetails(vp3_coordination_chat_history_v1($pdo,$owner,7,$chat+1,[$post],true)[0])
    &&!$hasDetails(vp3_coordination_chat_history_v1($pdo,['id'=>99]+$owner,7,$chat,[$post],true)[0])
    &&!$hasDetails(vp3_coordination_chat_history_v1($pdo,$owner,8,$chat,[$post],true)[0]),'the post is bound to one owner, agent, conversation and message');
$sealed['specialist_copy_v1']='damaged';
canvas_pipeline_check(!$hasDetails($render(['context_json'=>json_encode($sealed)]+$post)),'a damaged envelope cannot supply private wording');
$pdo->exec('UPDATE agent_memory_items SET is_active=0 WHERE id=11001');
canvas_pipeline_check(!$hasDetails($render($post))&&canvas_pipeline_count('chat_messages')===$count,'revoked source access hides the private text and replay does not re-post');
echo "SPECIALIST_CHAT_HISTORY=PASS\n";
