<?php
declare(strict_types=1);

// Real private Chat pairs, the owner controller and production scoring code.
// Each section has ten independently asserted acceptance criteria.
(static function()use($pdo,$owner,$learn,$step,$write,$full,$stored){
    $scores=[];
    $check=static function(string $section,bool $ok,string $message)use(&$scores){
        canvas_pipeline_check($ok,'Workflow / '.$section.' / '.$message);
        $scores[$section]=($scores[$section]??0)+1;
    };
    $blocked=static function(callable $f,int $code=409){
        try{$f();return false;}catch(Throwable $e){if($e->getCode()!==$code)throw $e;return true;}
    };
    $read=static fn($kind='coding',$focus='debug')=>$write($full,['action'=>'specialist_learning','kind'=>$kind,
        'operation'=>'open','focus'=>$focus])['learning'];
    $change=static fn($l,$decision,$more=[])=>$step($l,'workflow',$more+['focus'=>$l['focus'],'decision'=>$decision,'token'=>$l['workflow']['token']]);
    $rate=static fn($l,$reply,$choice)=>$change($l,'rate',compact('reply','choice'));
    $principal=vp3_initiative_principal_v1($pdo,$owner,7);
    $docs=[['source'=>'cloud','item_id'=>4,'title'=>'First','excerpt'=>'Other text'],
        ['source'=>'cloud','item_id'=>9,'title'=>'Cobalt notes','excerpt'=>'Compact'],
        ['source'=>'cloud','item_id'=>7,'title'=>'Journal','excerpt'=>'Cobalt']];
    $record=static function(string $text,array $extras=[],?array $execution=null,bool $song=false)use($pdo,$owner,$principal,$docs){
        $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,created_at)
            VALUES(11,1,'user',?,CURRENT_TIMESTAMP)")->execute([$text]);
        $mid=(int)$pdo->lastInsertId();
        $turn=vp3_everyday_turn_v1($pdo,$owner,$principal,7,11,$mid,$text,[],$song);
        $probe=$turn['workflow']??null;
        $result=$docs;
        if($song){
            $info=['source'=>'vp3','intent'=>'play','autoplay'=>true,'exact'=>true,'query'=>substr($text,5),'requested_count'=>1];
            $result=$probe->catalog($info,[['source'=>'vp3','source_id'=>9,'title'=>'Earth Girl']],[],false);
            $extras+=['skip_brain_archive'=>true,'music_chat_v1'=>['result_id'=>'r'.$mid,'owner_user_id'=>1,'agent_id'=>7,'conversation_id'=>11]];
        }elseif($probe)$result=$probe->knowledge($text,$docs);
        $ctx=$extras+['chat_user_message_id'=>$mid,'everyday_learning_v1'=>$turn,'execution'=>$execution];
        $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at)
            VALUES(11,NULL,'assistant','Test reply',?,CURRENT_TIMESTAMP)")->execute([json_encode($ctx,JSON_THROW_ON_ERROR)]);
        return ['reply'=>(int)$pdo->lastInsertId(),'question'=>$mid,'turn'=>$turn,'result'=>$result,'facts'=>$probe?->jsonSerialize()];
    };
    $look=static fn($i)=>$record('Coding, debug cobalt '.$i);
    $song=static fn($q)=>$record('play '.$q,[],null,true);
    $s='learning';
    $start=$read();
    $check($s,$start['workflow']['active']==='normal'&&!$start['workflow']['cases'],'Existing profile starts with the usual order');
    $a=$record('Coding, debug cobalt one',[],['latency_ms'=>124,'cloud_tokens_debited'=>12]);
    $check($s,$a['result']===$docs,'Observation leaves the results intact');
    $check($s,$a['facts']===['plan'=>'normal','facts'=>[[0,0],[1,0],[0,1]]],'Records the actual strategy and bounded evidence');
    $check($s,!str_contains(json_encode($a['facts']),'Cobalt'),'A probe stores no document text');
    $check($s,count($read()['workflow']['cases'])===1,'Owner can review the recorded workflow');
    $check($s,!$read('coding','write')['workflow']['cases'],'Different work does not inherit examples');
    $check($s,!$learn('coding')['workflow']['cases'],'No duplicate examples at the specialist default');
    $b=$record('Coding, debug cobalt two',[],['latency_ms'=>176,'cloud_tokens_debited'=>19]);
    $l=$rate($read(),$a['reply'],'k2');
    $check($s,$l['workflow']['samples']===1,'Owner can identify the right citation');
    $check($s,$read()['workflow']['cases'][1]['choice']==='k2','Feedback persists across sessions');
    $check($s,!str_contains(json_encode($stored('coding')),'cobalt'),'The settings row has no prompt or source body');

    $s='diagnosis';
    $check($s,$l['workflow']['causes']===['ranking'=>1],'Distinguishes a result-order problem');
    $l=$rate($l,$b['reply'],'k2');
    $check($s,$l['workflow']['causes']['ranking']===2,'Counts repeated selection errors');
    $check($s,$l['workflow']['winner']===null,'Two examples alone cannot change behavior');
    $c=$look(3);$l=$rate($read(),$c['reply'],'retry');
    $check($s,$l['workflow']['causes']['retry']===1,'Retries have their own cause');
    $l=$rate($l,$c['reply'],'unfinished');
    $check($s,$l['workflow']['causes']['unfinished']===1&&!isset($l['workflow']['causes']['retry']),'A corrected outcome replaces the old one');
    $l=$rate($l,$c['reply'],'wrong');
    $check($s,$l['workflow']['causes']['wrong']===1,'An incorrect answer is distinct from an unfinished task');
    $l=$rate($l,$c['reply'],'');
    $check($s,$l['workflow']['stats']['normal']['known']===0,'Removing an outcome restores unknown status');
    $msc=static fn($facts)=>vp3_flow_outcome_v1(['facts'=>$facts,'mark'=>'','pick'=>0,'confirmed'=>false],true)['cause'];
    $check($s,$msc([0,1,0,1])==='spelling','Finds unique spelling variants');
    $check($s,$msc([0,2,0,2])==='ambiguous','A collision is ambiguous');
    $check($s,$msc([0,0,0,0])==='missing','Missing titles remain unresolved');

    $s='strategies';
    $l=$rate($l,$c['reply'],'k2');$v=$l['workflow'];
    $check($s,$v['winner']==='title','A measurable winner is offered for approval');
    $check($s,count($v['stats'])===4,'Compares baseline and three alternatives');
    $check($s,vp3_flow_pick_v1($a['facts']['facts'],'excerpt',false)===3,'Passage matching selects a different source');
    $check($s,vp3_flow_pick_v1([[1,0],[1,1]],'both',false)===2,'Joint evidence breaks a title tie');
    $check($s,vp3_flow_pick_v1([[1,1],[1,1]],'both',false)===1,'A full tie preserves the original order');
    $check($s,vp3_flow_pick_v1([2,1,0,1],'compact',true)===0,'Ambiguity in the original search cannot be bypassed');
    $check($s,vp3_flow_pick_v1([0,0,1,1],'and',true)===1,'A conjunction variant can be considered');
    $check($s,vp3_flow_pick_v1([0,1,1,2],'both',true)===0,'Conflicting combined matches are never played');
    $check($s,$blocked(fn()=>$change($l,'approve',['plan'=>'injected']),422),'No client-supplied strategies');
    $check($s,!vp3_flow_valid_v1(['active'=>'compact']+vp3_flow_initial_v1(),false),'A music plan is invalid in a Knowledge profile');

    $s='replay';
    $before=$stored('coding');$fence=vp3_response_fence_v1($pdo,11);
    $check($s,$read()['workflow']===$v,'Repeat replay is deterministic');
    $check($s,$before===$stored('coding')&&$fence===vp3_response_fence_v1($pdo,11),'Replay produces neither settings changes nor Chat posts');
    $check($s,$blocked(fn()=>$rate($l,$c['reply'],'k8'),422),'Rejects a nonexistent citation');
    $check($s,$blocked(fn()=>$rate($l,99999999,'done')),'Rejects a fabricated reply');
    $record('Coding, debug cobalt hidden',['skip_brain_archive'=>true]);
    $record('Coding, debug cobalt partial',['stream_partial'=>true]);
    $record('Coding, debug cobalt guest',['participant_id'=>4]);
    $check($s,$read()['workflow']===$v,'Private exclusions, partial and participant turns cannot enter replay');
    $altered=$look(4);
    $check($s,$blocked(fn()=>$change($l,'approve')),'Changed evidence invalidates a proposal');
    $pdo->exec('UPDATE chat_messages SET user_id=2 WHERE id='.$altered['question']);
    $check($s,$read()['workflow']===$v,'Cross-owner input is excluded');
    $check($s,$blocked(fn()=>$change($l,'approve',['token'=>'wrong'])),'Wrong evidence digest rejected');
    $external=$docs;$external[1]['source']='homeserver';
    $probe=new VP3WorkflowProbeV1('title',false);
    $check($s,$probe->knowledge('Cobalt',$external)===$external&&$probe->jsonSerialize()===null,'Mixed-source results cannot be reranked');
    $check($s,!vp3_flow_facts_valid_v1([[1,0],[1000,0]],false)&&!vp3_flow_facts_valid_v1([0,'1',0,1],true),'Malformed features are rejected');

    $s='comparison';
    $check($s,$v['stats']['normal']['hits']===0&&$v['stats']['title']['hits']===3,'Same three lookups, zero versus three correct first choices');
    $check($s,$v['stats']['normal']['known']===0,'Citation feedback never implies completion');
    $check($s,$v['stats']['normal']['ms']===150.0&&$v['stats']['normal']['time_samples']===2,'Average timing uses observed samples only');
    $check($s,$v['stats']['normal']['cost']===31&&$v['stats']['normal']['cost_samples']===2,'Totals only recorded Cloud debits');
    $check($s,$v['stats']['title']['ms']===null&&$v['stats']['title']['cost']===null,'Untried strategy costs and latency stay unknown');
    $d=$look(5);$l=$rate($read(),$d['reply'],'done');
    $check($s,$l['workflow']['stats']['normal']['completed']===1,'Confirmed task completion counts');
    $check($s,$l['workflow']['stats']['title']['lost']===1&&!$l['workflow']['winner'],'One lost success blocks a higher aggregate score');
    $l=$rate($l,$d['reply'],'retry');
    $check($s,$l['workflow']['stats']['normal']['retries']===1,'Counts explicitly reported retries');
    $check($s,$l['workflow']['stats']['normal']['tries']===4&&$l['workflow']['samples']===3,'Separates observed attempts and replayable cases');
    $l=$rate($l,$d['reply'],'k2');
    $check($s,$l['workflow']['winner']==='title'&&$l['workflow']['stats']['title']['lost']===0,'Corrected evidence can reopen a comparison');

    $s='optimization';
    $decline=$change($l,'decline');
    $check($s,!$decline['workflow']['winner']&&$decline['workflow']['blocked']==='title'&&$decline['workflow']['active']==='normal','A declined strategy stays inactive');
    $check($s,$blocked(fn()=>$change($l,'approve')),'Stale cross-device approval rejected');
    $l=$change($change($decline,'reconsider'),'approve');
    $check($s,$l['workflow']['active']==='title'&&$read()['workflow']['previous']==='normal','Approved strategy persists with its fallback');
    $e=$look(6);
    $check($s,array_column($e['result'],'item_id')===[9,4,7],'Real retrieval changes while preserving authorized items');
    $check($s,$record('Coding, write a cobalt function')['result']===$docs,'Approval is task-specific');
    $l=$rate($read(),$e['reply'],'wrong');
    $check($s,$l['workflow']['active']==='title','One bad outcome does not undo approval');
    $f=$look(7);$l=$rate($read(),$f['reply'],'retry');
    $check($s,$l['workflow']['reason']==='regression'&&$look(8)['result']===$docs,'Two consecutive failures restore the actual prior order');
    $l=$change($read(),'reconsider');$l=$change($change($l,'approve'),'undo');
    $check($s,$l['workflow']['active']==='normal'&&$l['workflow']['reason']==='undo','Manual undo is durable');
    $paused=$step($l,'pause',['focus'=>'debug']);
    $check($s,$paused['workflow']===null&&$look(9)['turn']===null,'Pause disables observation and changes');
    $forgot=$step($step($paused,'resume',['focus'=>'debug']),'forget',['focus'=>'debug']);
    $check($s,!$forgot['workflow']['cases']&&!$forgot['workflow']['blocked'],'Forget fences earlier cases and clears decisions');

    require_once dirname(__DIR__).'/includes/music-chat-v1.php';
    $step($learn('media'),'forget');
    for($i=0;$i<3;$i++)$song('EarthGirl');
    $media=$read('media','play');
    canvas_pipeline_check($media['workflow']['winner']==='compact'&&$media['workflow']['stats']['compact']['completed']===0,
        'Recoverable title misses support an offer without inventing listening history');
    $change($media,'approve');
    canvas_pipeline_check(count($song('EarthGirl')['result'])===1,'Live catalog fallback runs only once approved');
    $song('Never matched');$song('Still missing');
    canvas_pipeline_check($read('media','play')['workflow']['regressed'],'Catalog misses stop a deployed strategy without manual ratings');
    canvas_pipeline_check(!$song('EarthGirl')['result']&&$read('media','play')['workflow']['reason']==='regression','The next request latches rollback before searching');
    $pdo->exec("DELETE FROM agent_personal_settings_v1 WHERE setting_name='response_learning'");
    foreach($scores as $key=>$score)canvas_pipeline_check($score===10,'Ten workflow checks for '.$key);
    canvas_pipeline_check(count($scores)===6,'Six workflow sections');
    echo 'SPECIALIST_WORKFLOW=PASS '.json_encode($scores)."\n";
})();
