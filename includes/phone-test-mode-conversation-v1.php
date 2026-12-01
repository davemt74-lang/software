<?php
declare(strict_types=1);
require_once __DIR__.'/phone-test-mode-native-v1.php';
require_once __DIR__.'/phone-voice-conversation-v140.php';

function vp3_phone_test_voice_event_v1(string $event): bool
{
    return in_array($event,['answer','status'],true)||preg_match('/\A(?:turn|reply)[1-3]\z/D',$event)===1;
}
function vp3_phone_test_voice_wait_v1(string $id,int $step,bool $first=false): string
{
    $url=htmlspecialchars(vp3_phone_test_callback_url_v1($id,'reply'.$step),ENT_XML1|ENT_QUOTES,'UTF-8');
    return '<Response>'.($first?vp3_phone_voice_say_v140('One moment.'):'').'<Pause length="2"/><Redirect method="POST">'.$url.'</Redirect></Response>';
}
function vp3_phone_test_voice_gather_v1(string $id,string $spoken,int $step): string
{
    $url=htmlspecialchars(vp3_phone_test_callback_url_v1($id,'turn'.$step),ENT_XML1|ENT_QUOTES,'UTF-8');
    return '<Response><Gather input="speech" action="'.$url.'" method="POST" timeout="6" speechTimeout="auto" actionOnEmptyResult="true">'
        .vp3_phone_voice_say_v140($spoken).'</Gather><Hangup/></Response>';
}
/** This grant is for one exact carrier call, never a browser or account login. */
function vp3_phone_test_voice_current_v1(PDO $pdo,array $row,int $now,string $sid): array
{
    $live=vp3_phone_test_current_v1($pdo,$row,$now);$r=json_decode($row['result_json'],true,32,JSON_THROW_ON_ERROR);
    vp3_phone_test_need_v1(($live['config']['conversation']??false)===true&&($r['call']??null)==='answered'
        &&is_string($r['provider_sid']??null)&&hash_equals($r['provider_sid'],$sid),'The test conversation ended or its permission changed.');
    return $live;
}
function vp3_phone_test_voice_signed_v1(PDO $pdo,string $id,string $event,array $form,string $signature,int $now): array
{
    vp3_phone_test_need_v1(vp3_phone_test_voice_event_v1($event),'Invalid test callback.',422);
    $sid=vp3_phone_browser_verify_v1($form,$signature,vp3_phone_test_callback_url_v1($id,$event));
    $q=$pdo->prepare('SELECT owner_user_id FROM vp3_phone_test_runs_v1 WHERE test_id=?');$q->execute([$id]);$owner=(int)$q->fetchColumn();
    vp3_phone_test_need_v1($owner>0,'Test unavailable.',404);
    $row=vp3_phone_test_row_v1($pdo,$owner,$id);$live=vp3_phone_test_voice_current_v1($pdo,$row,$now,$sid);
    vp3_phone_test_need_v1(($form['To']??null)===$live['phone']['phone_e164']&&($form['From']??null)===$live['line']['phone_e164'],'Test call binding changed.');
    return ['owner'=>$owner,'sid'=>$sid,'row'=>$row,'live'=>$live];
}
/** Queue speech promptly. No model inference runs in a time-limited Voice webhook. */
function vp3_phone_test_voice_turn_v1(PDO $pdo,array $ctx,int $step,array $form,int $now): string
{
    $speech=trim((string)($form['SpeechResult']??''));$id=$ctx['row']['test_id'];$ended=$speech===''||preg_match('/\A(?:goodbye|bye|stop|hang up)[.!]?\z/iD',$speech)===1;
    vp3_phone_test_need_v1(mb_strlen($speech)<=1600,'Test speech is too long.',422);
    vp3_phone_test_patch_v1($pdo,$ctx['owner'],$id,static function(array $r)use($pdo,$ctx,$id,$step,$speech,$ended,$now):array{
        vp3_phone_test_voice_current_v1($pdo,vp3_phone_test_row_v1($pdo,$ctx['owner'],$id),$now,$ctx['sid']);
        $turns=$r['voice_turns']??[];$old=$turns[$step]??null;
        if($old){vp3_phone_test_need_v1(hash_equals($old['speech_hash'],hash('sha256',$speech)),'The test speech changed.');return [];}
        vp3_phone_test_need_v1($step===count($turns)+1&&($step===1||($turns[$step-1]['state']??null)==='ready'),'Test turn is out of order.');
        $turns[$step]=['speech'=>$speech,'speech_hash'=>hash('sha256',$speech),'state'=>$ended?'ended':'queued','queued_epoch'=>$now];
        return ['voice_turns'=>$turns,'conversation'=>$ended?'ended':'queued','conversation_turn'=>$step];
    });
    return $ended?vp3_phone_voice_end_v140('Thank you for testing your VP3 Agent. Goodbye.'):vp3_phone_test_voice_wait_v1($id,$step,true);
}
function vp3_phone_test_voice_reply_v1(PDO $pdo,array $ctx,int $step,int $now): string
{
    $row=vp3_phone_test_row_v1($pdo,$ctx['owner'],$ctx['row']['test_id']);$r=json_decode($row['result_json'],true,32,JSON_THROW_ON_ERROR);
    $turn=$r['voice_turns'][$step]??null;vp3_phone_test_need_v1(is_array($turn),'Test turn unavailable.');
    if(($turn['state']??null)==='ready')return $step===3
        ?vp3_phone_voice_end_v140($turn['reply'].' Thank you for testing your VP3 Agent. Goodbye.')
        :vp3_phone_test_voice_gather_v1($row['test_id'],$turn['reply'],$step+1);
    if(in_array($turn['state']??null,['queued','processing'],true)&&$now-(int)$turn['queued_epoch']<75)
        return vp3_phone_test_voice_wait_v1($row['test_id'],$step);
    return vp3_phone_voice_end_v140('Your Agent could not finish this test reply. Please check the test report. Goodbye.');
}
/** Only the CLI worker may turn queued speech into a model request. */
function vp3_phone_test_conversation_tick_v1(PDO $pdo,int $now,?callable $generator=null): void
{
    if(PHP_SAPI!=='cli')throw new LogicException('Test conversation inference requires the server worker.');
    $q=$pdo->prepare("SELECT owner_user_id,test_id,result_json FROM vp3_phone_test_runs_v1 WHERE state IN ('running','finished') AND expires_epoch>? ORDER BY created_epoch DESC LIMIT 20");$q->execute([$now]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $hint){
        $observed=json_decode($hint['result_json'],true);$eligible=false;foreach($observed['voice_turns']??[] as $t)if(($t['state']??null)==='queued'||(($t['state']??null)==='processing'&&$now-(int)$t['queued_epoch']>=75))$eligible=true;
        if(!$eligible)continue;
        $owner=(int)$hint['owner_user_id'];$id=$hint['test_id'];$claim=null;
        vp3_phone_test_patch_v1($pdo,$owner,$id,static function(array $r)use($pdo,$owner,$id,$now,&$claim):array{
            $turns=$r['voice_turns']??[];
            foreach($turns as $step=>$turn){
                if(($turn['state']??null)==='processing'&&$now-(int)$turn['queued_epoch']>=75){$turns[$step]['state']='failed';return ['voice_turns'=>$turns,'conversation'=>'timed_out'];}
                if(($turn['state']??null)!=='queued')continue;
                try{$row=vp3_phone_test_row_v1($pdo,$owner,$id);$live=vp3_phone_test_voice_current_v1($pdo,$row,$now,(string)($r['provider_sid']??''));}
                catch(RuntimeException){$turns[$step]['state']='withheld';return ['voice_turns'=>$turns,'conversation'=>'withheld'];}
                if($now-(int)$turn['queued_epoch']>=75){$turns[$step]['state']='failed';return ['voice_turns'=>$turns,'conversation'=>'timed_out'];}
                $turns[$step]['state']='processing';$claim=['row'=>$row,'live'=>$live,'step'=>(int)$step,'turn'=>$turn,'history'=>array_slice($turns,0,(int)$step-1)];
                return ['voice_turns'=>$turns,'conversation'=>'processing'];
            }return [];
        });
        if(!$claim)continue;
        $sid=json_decode($claim['row']['result_json'],true)['provider_sid'];$reply=null;$failure='';
        try{
            $guard=static function()use($pdo,$owner,$id,$sid,$claim):void{
                $fresh=vp3_phone_test_row_v1($pdo,$owner,$id);vp3_phone_test_voice_current_v1($pdo,$fresh,time(),$sid);
                $turn=json_decode($fresh['result_json'],true)['voice_turns'][$claim['step']]??null;
                vp3_phone_test_need_v1(($turn['state']??null)==='processing'&&hash_equals($claim['turn']['speech_hash'],(string)($turn['speech_hash']??'')),'Test turn changed.');
            };
            $guard();
            $name=$pdo->prepare('SELECT display_name FROM user_agents WHERE id=? AND owner_user_id=? AND is_active=1');
            $name->execute([(int)$claim['live']['line']['agent_id'],$owner]);$agentName=(string)($name->fetchColumn()?:'your Agent');
            $prompt=json_encode(['mode'=>'TEST MODE','agent_name'=>$agentName,'speech'=>$claim['turn']['speech'],
                'history'=>array_map(static fn(array $t):array=>['speech'=>$t['speech'],'reply'=>$t['reply']??''],$claim['history'])],JSON_THROW_ON_ERROR);
            require_once __DIR__.'/agent-initiative-v1.php';require_once __DIR__.'/agent-initiative-model-v1.php';
            $answer=$generator?$generator($prompt,$guard):vp3_ai_with_budget_v1(45,static fn()=>vp3_initiative_model_v1($pdo,$claim['live']['user'],$prompt,
                'vp3.phone-test-conversation.v1',(int)$claim['live']['config']['agent_id'],true,$guard,['background'=>true]));
            $value=vp3_tool_json_object_v1($answer,['message'],4000);$reply=$value['message']??null;
            vp3_phone_test_need_v1(is_string($reply)&&trim($reply)!==''&&mb_strlen($reply)<=600,'Invalid test conversation reply.');$reply=trim($reply);$guard();
        }catch(Throwable $error){$reply=null;$failure=get_class($error);}
        vp3_phone_test_patch_v1($pdo,$owner,$id,static function(array $r)use($pdo,$owner,$id,$sid,$claim,$reply,$failure):array{
            $turns=$r['voice_turns']??[];$step=$claim['step'];if(($turns[$step]['state']??null)!=='processing')return [];
            try{vp3_phone_test_voice_current_v1($pdo,vp3_phone_test_row_v1($pdo,$owner,$id),time(),$sid);$allowed=true;}catch(RuntimeException){$allowed=false;}
            $turns[$step]['state']=$allowed?($reply!==null?'ready':'failed'):'withheld';
            if($allowed&&$reply!==null)$turns[$step]['reply']=$reply;
            $patch=['voice_turns'=>$turns,'conversation'=>$allowed?($reply!==null?'reply_ready':'failed'):'withheld'];
            if($failure!=='')$patch['conversation_failure']=['class'=>$failure];return $patch;
        });
    }
}
function vp3_phone_test_webhook_v1(PDO $pdo,string $id,string $event,array $form,string $signature,int $now): array
{
    if(in_array($event,['answer','status'],true)){
        $speak=vp3_phone_test_callback_v1($pdo,$id,$event,$form,$signature,$now);
        if($event==='status')return ['status'=>204,'xml'=>''];
        if(!$speak)return ['status'=>200,'xml'=>'<Response><Hangup/></Response>'];
        $q=$pdo->prepare('SELECT * FROM vp3_phone_test_runs_v1 WHERE test_id=?');$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
        $config=json_decode($row['config_json'],true);$r=json_decode($row['result_json'],true);$conversation=($config['conversation']??false)===true;
        $xml=$conversation?vp3_phone_test_voice_gather_v1($id,'Hello, this is your VP3 Agent on a TEST MODE call. We can talk for three short turns. What would you like to say?',1)
            :vp3_phone_voice_end_v140('VP3 TEST MODE. This test call was started by the server. Your background check is running. This is the greeting-only test. Goodbye.');
        if($conversation&&!empty($r['voice_turns'])){$last=(int)array_key_last($r['voice_turns']);$xml=vp3_phone_test_voice_reply_v1($pdo,['owner'=>(int)$row['owner_user_id'],'row'=>$row],$last,$now);}
        vp3_phone_test_patch_v1($pdo,(int)$row['owner_user_id'],$id,['call_audio'=>'greeting_prepared','conversation'=>$conversation?'listening':'off']);
        return ['status'=>200,'xml'=>$xml];
    }
    $ctx=vp3_phone_test_voice_signed_v1($pdo,$id,$event,$form,$signature,$now);$step=(int)substr($event,-1);
    return ['status'=>200,'xml'=>str_starts_with($event,'turn')?vp3_phone_test_voice_turn_v1($pdo,$ctx,$step,$form,$now):vp3_phone_test_voice_reply_v1($pdo,$ctx,$step,$now)];
}
