<?php
declare(strict_types=1);
require_once __DIR__.'/phone-test-mode-native-v1.php';

/** One native post per test step in the originating private conversation. */
function vp3_phone_test_chat_publish_v1(PDO $pdo,int $owner,string $id,int $now): void
{
    vp3_phone_test_patch_v1($pdo,$owner,$id,static function(array $r)use($pdo,$owner,$id,$now):array{
        $row=vp3_phone_test_row_v1($pdo,$owner,$id);$live=vp3_phone_test_current_v1($pdo,$row,$now);$c=$live['config'];$cid=(int)$c['conversation_id'];
        $posts=[];$label='connected phone #'.substr((string)($c['recipient']['device_id']??''),0,8);
        if(isset($c['recipient']['device_id'])){
            $d=vp3_phone_row_v1($pdo,$owner,$c['recipient']['device_id']);
            if($d['device_status']==='approved'&&(int)$d['expires_at']>$now&&hash_equals($d['token_hash'],$c['recipient']['token_hash']))
                $label=trim($d['device_name'])?:$label;
        }
        if(!in_array($r['call']??'waiting',['waiting','off'],true))$posts['call']=['text'=>'Outgoing TEST MODE call · '.str_replace('_',' ',$r['call']),
            'context'=>['phone_test_v1'=>['kind'=>'call','test_id'=>$id,'status'=>$r['call'],'conversation_enabled'=>(bool)($c['conversation']??false)]]];
        if(($r['request']??null)==='sent')$posts['request']=['text'=>'Sent a TEST MODE confirmation request to '.$label.'.',
            'context'=>['phone_test_v1'=>['kind'=>'request','test_id'=>$id,'status'=>'sent']]];
        if(isset($r['generation_id'])){
            $text=match($r['image']??'queued'){'inbox'=>'Created the TEST MODE image and sent it to '.$label.'’s Agent Inbox.',
                'blocked'=>'Created the TEST MODE image. Delivery to the companion is blocked; check the test report.',
                'failed'=>'The TEST MODE image could not be completed.',default=>'Creating the TEST MODE image for '.$label.'’s Agent Inbox.'};
            $posts['image']=['text'=>$text,'context'=>['phone_test_v1'=>['kind'=>'image','test_id'=>$id,'status'=>$r['image']??'queued'],
                'canvas_media'=>['asset_ids'=>[],'generation_ids'=>[$r['generation_id']]]]];
        }
        $patch=[];
        foreach($posts as $kind=>$post){
            $context=['source'=>'phone_test_mode','owner_user_id'=>$owner]+$post['context'];$key='chat_'.$kind.'_message_id';$mid=(int)($r[$key]??0);
            if($mid){
                $q=$pdo->prepare('SELECT context_json FROM chat_messages WHERE id=? AND conversation_id=? AND role=\'assistant\'');$q->execute([$mid,$cid]);$saved=$q->fetchColumn();
                $old=is_string($saved)?json_decode($saved,true):null;
                vp3_phone_test_need_v1(($old['source']??null)==='phone_test_mode'&&($old['owner_user_id']??null)===$owner&&($old['phone_test_v1']['test_id']??null)===$id,'The saved test post changed.');
                $pdo->prepare('UPDATE chat_messages SET message=?,context_json=? WHERE id=? AND conversation_id=?')->execute([$post['text'],json_encode($context,JSON_THROW_ON_ERROR),$mid,$cid]);
            }else{
                $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,NULL,'assistant',?,?)")->execute([$cid,$post['text'],json_encode($context,JSON_THROW_ON_ERROR)]);
                $patch[$key]=(int)$pdo->lastInsertId();
            }
        }
        if($posts)$pdo->prepare('UPDATE chat_conversations SET updated_at=CURRENT_TIMESTAMP WHERE id=? AND user_id=?')->execute([$cid,$owner]);
        return $patch;
    });
}
