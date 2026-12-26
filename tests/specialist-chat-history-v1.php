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
