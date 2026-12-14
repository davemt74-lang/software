<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
require_once __DIR__.'/fixtures/stem-master.php';
function expect_mix(bool $ok,string $name='master review'): void{if(!$ok)throw new RuntimeException($name);}
function blocked_mix(callable $work,int $code): bool{
    try{$work();}catch(DomainException|RuntimeException $e){if($e instanceof PDOException||$e->getCode()!==$code)throw $e;return true;}
    throw new RuntimeException("Expected rejection $code");
}
$p=db();$rev=master_seed();$d=str_repeat('a',32);$cases=[];
$pass=static function(string $label,bool $ok)use(&$cases){expect_mix($ok,$label);$cases[]=$label;};
$owner=static function(string $action,array $args=[],?string $bytes=null,int $uid=11)use($p,$rev){
    return vp3_phone_transaction_v1($p,static fn()=>stem_master_owner($p,['id'=>$uid],$args+[
        'action'=>$action,'goal'=>'natural','track'=>1,'revision'=>$rev],$bytes));
};
$phone=static function(string $action,array $args=[],string $key='a')use($p){
    return vp3_phone_transaction_v1($p,static function()use($p,$key,$args,$action){
        $scope=vp3_phone_agent_device_scope_v1($p,str_repeat($key,43),str_repeat($key,32),true,time());
        stem_master_check($scope!==null,403);
        return stem_master_holder($p,$scope,$args+['device_id'=>str_repeat($key,32),'action'=>$action,'generation'=>1]);
    });
};
$initial=$owner('summary');$auth=$initial['devices'][0];
$begin=['device'=>$d,'binding'=>$auth['binding'],'source'=>str_repeat('a',64),'stamp'=>$initial['profile']['stamp'],'from'=>48000,'frames'=>336000,'approved'=>true];
$pass('Only the artist can start a review and explicit approval is required',count($initial['devices'])===2&&
    blocked_mix(fn()=>$owner('summary',[],null,13),403)&&blocked_mix(fn()=>$owner('begin',['approved'=>false]+$begin),422));
$pass('A stale song or wrong grant cannot authorize a transfer',blocked_mix(fn()=>$owner('begin',['binding'=>'stale']+$begin),403)&&
    blocked_mix(fn()=>$owner('begin',['revision'=>'old']+$begin),409));
$id=$owner('begin',$begin)['id'];$target=['id'=>$id];
$send=static function(array $ref,int $v,int $part,string $byte)use($owner){
    $data=str_repeat($byte,$part?192000:1152000);
    return $owner('put',$ref+['variant'=>$v,'part'=>$part,'digest'=>hash('sha256',$data)],$data);
};
$send($target,0,0,'a');$send($target,0,0,'a');
$pass('Chunk retries are idempotent and corrupt or truncated PCM is refused',
    blocked_mix(fn()=>$send($target,0,0,'b'),409)&&blocked_mix(fn()=>$send($target+['digest'=>'bad'],1,0,'b'),422)&&
    blocked_mix(fn()=>$owner('put',$target+['variant'=>0,'part'=>1,'digest'=>hash('sha256','x')],'x'),422));
$pass('Unfinished uploads stay hidden and all three distinct passes are required',
    !$phone('inbox')['items']&&blocked_mix(fn()=>$owner('send',$target),409));
foreach(['a','b','c'] as $v=>$c)foreach([0,1] as $i)$send($target,$v,$i,$c);
$owner('send',$target);
$device=$p->query("SELECT * FROM vp3_phone_devices_v1 WHERE id='$d'")->fetch();
$source=vp3_phone_push_delivery_source_v1(['type'=>'mix_review','id'=>$id,'revision'=>1,'expires_epoch'=>time()+100],time());
$pass('A private alert opens this exact review on the selected phone alone',
    vp3_phone_push_source_target_v1($p,$device,$source,time())===['tab'=>'requests','mix_ref'=>$id]&&
    !$phone('inbox',[],'b')['items']&&blocked_mix(fn()=>$phone('block',$target+['slot'=>0,'part'=>0],'b'),404));
$inbox=$phone('inbox')['items'][0];
$vote=$target+['confirmed'=>true,'slot'=>1,'notes'=>[['slot'=>2,'ms'=>1850,'text'=>'Lift the vocal']]];
$pass('The blind list omits source identities and voting requires all versions',
    array_keys($inbox)===['id','from','frames','created','expires']&&blocked_mix(fn()=>$phone('vote',$vote),409));
for($i=0;$i<3;$i++)$phone('block',$target+['slot'=>$i,'part'=>1]);
expect_mix(blocked_mix(fn()=>$phone('vote',$vote),409));
$audio=[];
for($i=0;$i<3;$i++)foreach([0,1] as $part){
    $b=$phone('block',$target+['slot'=>$i,'part'=>$part]);
    expect_mix(hash('sha256',$b['pcm'])===$b['digest']);$audio[$i]=$b['pcm'][0];
}
$pass('Every block is verified and out-of-range playhead notes are rejected',
    count(array_unique($audio))===3&&blocked_mix(fn()=>$phone('vote',['notes'=>[['slot'=>0,'ms'=>7001,'text'=>'late']]]+$vote),422));
$result=$phone('vote',$vote);$done=$owner('summary');$saved=$done['reviews'][0];
$pass('The true favorite and song timestamp return to Studio and review audio is removed',
    (int)$saved['winner']===strpos('abc',$audio[1])&&$saved['notes'][0]['ms']===2850&&$saved['notes'][0]['variant']===strpos('abc',$audio[2])&&
    !$p->query('SELECT COUNT(*) FROM stem_master_blocks')->fetchColumn()&&blocked_mix(fn()=>$phone('vote',$vote),404)&&
    !vp3_phone_push_source_target_v1($p,$device,$source,time()));
$owner('learning',$target+['was'=>false,'enabled'=>true]);$profile=$owner('summary')['profile'];
expect_mix(blocked_mix(fn()=>$owner('begin',$begin),409));
$owner('learning',$target+['was'=>true,'enabled'=>false]);
expect_mix(!$owner('summary',['goal'=>'impact'])['profile']['votes']);
$receipt=['from'=>0,'winner'=>1,'learn'=>false,'wav'=>str_repeat('d',64)]+$begin;
expect_mix(blocked_mix(fn()=>$owner('approve',['wav'=>'bad']+$receipt),422));
expect_mix(blocked_mix(fn()=>$owner('summary',['offset'=>-1]),422));
$ids=[];
for($i=0;$i<20;$i++)$ids[]=$owner('approve',$receipt)['id'];
$first=$owner('summary');$next=$owner('summary',['offset'=>20]);
expect_mix($first['more']&&!$next['more']&&count($next['reviews'])===1&&count($first['reviews'])===20);
expect_mix(count(array_unique(array_column([...$first['reviews'],...$next['reviews']],'review_id')))===21);
foreach($ids as $review)$owner('delete',['id'=>$review]);
$pass('Only owner opt-in teaches this song and goal. Pausing reverses the change',
    !$done['profile']['votes']&&$profile['preferred']===$result['winner']&&$profile['votes']===1&&!$owner('summary')['profile']['votes']);
$new=['id'=>$owner('begin',$begin)['id']];$send($new,0,0,'y');
$p->exec("DELETE FROM vp3_phone_agent_device_grants_v1 WHERE device_id='$d'");
expect_mix(blocked_mix(fn()=>$send($new,1,0,'b'),403)&&blocked_mix(fn()=>$phone('inbox'),403));
stem_master_expire($p,time()+3700);$owner('delete',$target);
$pass('Revocation, expiry and deletion clear access without enabling Astra',!$owner('summary')['reviews']&&
    !$p->query('SELECT COUNT(*) FROM stem_master_blocks')->fetchColumn()&&!stem_soundbase_consent($p,11)['enabled']);
echo 'PHASE10_4='.json_encode($cases,JSON_THROW_ON_ERROR).PHP_EOL;
