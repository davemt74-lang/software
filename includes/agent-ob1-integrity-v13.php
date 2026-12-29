<?php
declare(strict_types=1);

/** A material revision stops the old continuation. It grants no new authority.
 * The classifier handles free-form requests. Explicit withdrawals/restrictions
 * remain protective even if the model describes a mixed reply as discussion. */
function vp3_ob1_revision_v13(string $text,array $decision,bool $bound):bool
{
    if(!$bound)return false;
    $intent=$decision['intent']??'';
    if($intent==='correct')return true;
    if(!in_array($intent,['discuss','advance','none'],true))return false;
    if(in_array($decision['action_decision']??'none',['revise','cancel'],true))return false;
    return (bool)preg_match("~(?:^|[\\p{Z}\\n,?!;.]|\\b(?:but|and)\\s+)(?:correction\\b|I meant\\b|instead\\b|scratch that\\b|(?:do not|don[’']t|never|must not|no longer)\\s+(?!forget\\b)|(?:please\\s+)?(?:remove|exclude|replace|withdraw|retract|omit|cancel|stop)\\b)~iu",trim($text));
}

/** Keep only owner message IDs and hashes in the proposal state. Re-read them
 * under the original Chat authority. Never send an abbreviated command. */
function vp3_ob1_instructions_v13(PDO $db,int $owner,int $chat,array $state,string $reply):string
{
    $list=$state['instruction_chain_v13']??[];
    if(!is_array($list)||count($list)>12||mb_strlen($reply)>6000)
        throw new RuntimeException('Owner instructions need a fresh review.',409);
    if(!$list)return $reply;
    $read=$db->prepare("SELECT message FROM chat_messages WHERE id=? AND conversation_id=? AND user_id=? AND role='user'");
    $parts=[];$last=0;
    foreach($list as $entry){
        $id=$entry['id']??0;
        if(!is_int($id)||$id<=$last||$id>=$state['continuation_reply_message_id'])throw new RuntimeException('Instruction history changed.',409);
        $read->execute([$id,$chat,$owner]);$text=$read->fetchColumn();
        if(!is_string($text)||!hash_equals(hash('sha256',$text),(string)($entry['digest']??'')))
            throw new RuntimeException('Owner correction is unavailable.',409);
        $parts[]=$text;$last=$id;
    }
    $parts[]=$reply;
    $text="Owner instructions in order. Later corrections override conflicting details. No earlier approval transfers.\n".
        json_encode($parts,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    if(mb_strlen($text)>12000)throw new RuntimeException('Reconfirm the combined instructions in a fresh proposal.',409);
    return $text;
}

/** Relative to a verified preparation receipt, keep the first time each
 * delivery transition occurred. Legacy receipts have no inferred history. */
function vp3_ob1_delivery_v13(array $prior,string $status,?string $reason,int $at,bool $prepared=false):array
{
    if(!$prior&&!$prepared)return [];
    if($prepared)$prior['prepared']??=$at;
    if($status==='pending'||$status==='withheld'){
        $prior['held']??=$at;
        $prior['initial_hold']??=$reason?:'delivery_held';
    }
    if(isset($prior['held'])&&in_array($status,['private','delivered'],true))$prior['released']??=$at;
    if(in_array($status,['private','delivered','withheld'],true))$prior[$status]??=$at;
    return $prior;
}
function vp3_ob1_delivery_at_v13(array $result,int $end):array
{
    $t=$result['ob1_delivery_v13']??[];
    if(!$t||empty($t['held'])||$t['held']>=$end)return $result;
    if(($t['released']??PHP_INT_MAX)>=$end&&($t['withheld']??PHP_INT_MAX)>=$end){
        $result['initiative_delivery']='pending';
        $result['initiative_delivery_reason']=$t['initial_hold']??'delivery_held';
        $result['initiative_message_id']=0;
    }
    return $result;
}

// Match an entire owner reply only, scoped to the verified primary case.
function vp3_ob1_repeat_rule_v14(string $reply,string $zone,int $now):?array
{
    $value=mb_strtolower(trim(str_replace('’',"'",$reply)," \t\n\r.!"));
    if(in_array($value,['skip today','skip this today','not today'],true)){
        $local=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone($zone));
        return ['type'=>'today','intent'=>'defer','until'=>$local->modify('tomorrow midnight')->getTimestamp()];
    }
    if(in_array($value,['do not suggest this again',"don't suggest this again",'never suggest this again'],true))
        return ['type'=>'standing','intent'=>'decline'];
    if(in_array($value,['ask when the evidence changes','ask again when the evidence changes'],true))
        return ['type'=>'changed','intent'=>'defer'];
    return null;
}
