<?php
declare(strict_types=1);

/** Operator's first versioned lesson. Training never originates a phone call. */
function vp3_training_install_v1(PDO $pdo): void
{
    require_once __DIR__.'/schema-metadata.php';
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $suffix=$sqlite?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $pdo->exec("CREATE TABLE IF NOT EXISTS specialist_training_runs_v1 (
        run_id CHAR(32) PRIMARY KEY,owner_user_id BIGINT NOT NULL,lesson VARCHAR(64) NOT NULL,
        number_id BIGINT NOT NULL,line_key CHAR(64) NOT NULL,mode VARCHAR(8) NOT NULL,browser VARCHAR(20) NOT NULL,
        stage INTEGER NOT NULL,revision INTEGER NOT NULL,started_epoch BIGINT NOT NULL,updated_epoch BIGINT NOT NULL,
        browser_floor BIGINT NOT NULL,legacy_floor BIGINT NOT NULL,evidence TEXT NOT NULL
    )".$suffix);
    schema_metadata_ensure_index($pdo,'specialist_training_runs_v1','idx_training_owner_lesson_v1',['owner_user_id','lesson','number_id','started_epoch']);
}

const VP3_TRAINING_INCOMING_V1='operator.incoming.v1';

function vp3_training_line_key_v1(array $line): string
{
    return hash('sha256',$line['id'].'/'.$line['agent_id'].'/'.$line['phone_e164']);
}

function vp3_training_browser_v1(string $ua): string
{
    foreach(['Edge'=>'Edg','Firefox'=>'Firefox|FxiOS','Chrome'=>'Chrome|CriOS','Safari'=>'Safari'] as $name=>$pattern)
        if(preg_match('~(?:'.$pattern.')/~',$ua))return $name;
    return 'Other browser';
}

function vp3_training_floors_v1(PDO $pdo): array
{
    return [(int)$pdo->query('SELECT MAX(id) FROM phone_browser_calls_v1')->fetchColumn(),
        (int)$pdo->query('SELECT MAX(id) FROM phone_voice_calls_v130')->fetchColumn()];
}

function vp3_training_history_v1(PDO $pdo,array $scope,array $line): array
{
    vp3_phone_voicemail_require_private_v1();
    $q=$pdo->prepare('SELECT run_id,browser,mode,stage,started_epoch,updated_epoch FROM specialist_training_runs_v1 WHERE owner_user_id=? AND lesson=? AND number_id=? AND line_key=? ORDER BY started_epoch DESC,run_id DESC LIMIT 20');
    $q->execute([$scope['owner_user_id'],VP3_TRAINING_INCOMING_V1,$line['id'],vp3_training_line_key_v1($line)]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function vp3_training_run_v1(PDO $pdo,array $scope,array $line,string $id): array
{
    vp3_phone_voicemail_require_private_v1();
    if(!preg_match('/^[0-9a-f]{32}$/D',$id))throw new RuntimeException('Training attempt unavailable.',404);
    $q=$pdo->prepare('SELECT * FROM specialist_training_runs_v1 WHERE run_id=? AND owner_user_id=? AND lesson=? AND number_id=? AND line_key=?');
    $q->execute([$id,$scope['owner_user_id'],VP3_TRAINING_INCOMING_V1,$line['id'],vp3_training_line_key_v1($line)]);
    $run=$q->fetch(PDO::FETCH_ASSOC);
    if(!$run)throw new RuntimeException('Training attempt unavailable.',404);
    $run['evidence']=json_decode($run['evidence'],true,32,JSON_THROW_ON_ERROR);
    return $run;
}

function vp3_training_candidates_v1(array $state,array $run): array
{
    $out=[];
    foreach($state['calls'] as $call){
        $id=$call['public_id'];$floor=$call['source_kind']==='legacy'?$run['legacy_floor']:$run['browser_floor'];
        if($call['direction']!=='inbound'||(int)$call['number_id']!==(int)$run['number_id']||vp3_training_line_key_v1(['id'=>$call['number_id'],'agent_id'=>$call['agent_id'],'phone_e164'=>$call['phone_e164']])!==$run['line_key']||(int)$call['id']<=(int)$floor||!isset($state['delivery_timelines'][$id]))continue;
        // A delayed browser record can refer to a carrier call already present at the checkpoint.
        $legacyParent=$state['delivery_timelines'][$id]['legacy_call_id']??null;
        if($legacyParent!==null&&(int)$legacyParent<=(int)$run['legacy_floor'])continue;
        $out[$id]=$call;
    }
    return $out;
}

function vp3_training_change_v1(PDO $pdo,array $user,array $input,string $ua): string
{
    vp3_phone_voicemail_require_private_v1();
    return vp3_phone_workspace_atomic_v1($pdo,function()use($pdo,$user,$input,$ua){
        if (table_exists('specialist_training_reminders_v1')) {
            require_once __DIR__.'/section12-data.php';
            section12_lock_owner($pdo,(int)$user['id']);
        }
        $scope=vp3_phone_workspace_scope_v1($pdo,$user,[]);
        $line=vp3_phone_workspace_number_v1($pdo,$scope,vp3_phone_workspace_id_v1($input['number_id']??null),false,true);
        $id=$input['run_id']??null;
        if(!is_string($id))throw new RuntimeException('Invalid training attempt.',422);
        $action=$input['action']??'';$now=time();
        if($action==='start'){
            $mode=$input['mode']??'';
            if(!in_array($mode,['learn','test'],true)||!preg_match('/^[a-f0-9]{32}$/D',$id))throw new RuntimeException('Invalid training request.',422);
            $q=$pdo->prepare('SELECT run_id FROM specialist_training_runs_v1 WHERE run_id=?');
            $q->execute([$id]);if($q->fetchColumn()){vp3_training_run_v1($pdo,$scope,$line,$id);return $id;}
            [$browser,$legacy]=vp3_training_floors_v1($pdo);
            $pdo->prepare('INSERT INTO specialist_training_runs_v1 (run_id,owner_user_id,lesson,number_id,line_key,mode,browser,stage,revision,started_epoch,updated_epoch,browser_floor,legacy_floor,evidence) VALUES (?,?,?,?,?,?,?,0,0,?,?,?,?,?)')
                ->execute([$id,$scope['owner_user_id'],VP3_TRAINING_INCOMING_V1,$line['id'],vp3_training_line_key_v1($line),$mode,vp3_training_browser_v1($ua),$now,$now,$browser,$legacy,'{}']);
            return $id;
        }
        $run=vp3_training_run_v1($pdo,$scope,$line,$id);
        if(vp3_phone_workspace_id_v1($input['revision']??null,true)!==(int)$run['revision'])throw new RuntimeException('This attempt changed. Reload it to continue.',409);
        $stage=(int)$run['stage'];$ev=$run['evidence'];$browser=$run['browser_floor'];$legacy=$run['legacy_floor'];
        if($run['mode']==='test'&&$stage<4&&$action==='end_test'){
            $stage=5;
        }elseif($run['mode']==='test'&&$stage===0&&isset($ev['voice_on'])&&$action==='continue_test'){
            $stage=1;[$browser,$legacy]=vp3_training_floors_v1($pdo);
        }elseif(($stage===0&&$action==='voice_on')||($stage===1&&$action==='voice_off')){
            $state=vp3_phone_workspace_state_v1($pdo,$user,[]);$calls=vp3_training_candidates_v1($state,$run);
            $callId=$input['call_id']??null;
            $call=is_string($callId)?($calls[$callId]??null):null;$heard=$input['heard']??'';
            if(!$call||!in_array($heard,['yes','no','unsure'],true))throw new RuntimeException('Choose your new incoming call and what you heard.',422);
            $callId=$call['public_id'];$timeline=$state['delivery_timelines'][$callId];
            $record=['call'=>$callId,'chat'=>!empty($timeline['chat']['message_id']),'voice'=>$timeline['voice'],'heard'=>$heard,'at'=>$now];
            if($stage===0)$record['setting_on']=$timeline['voice_enabled_at_arrival']??null;
            if($stage===1){
                $record['setting_off']=isset($timeline['voice_enabled_at_arrival'])?!$timeline['voice_enabled_at_arrival']:null;
                $record['voicemail']=$timeline['voicemail_id']??null;
            }
            $ev[$action]=$record;
            $ok=$record['chat']&&($stage===0?($record['setting_on']!==false&&$record['voice']==='spoken'&&$heard==='yes'):
                ($record['setting_off']&&$record['voice']==='off'&&$heard==='no'&&$record['voicemail']));
            if($ok||($stage===1&&$run['mode']==='test'&&$record['voicemail'])){$stage++;if($stage===1)[$browser,$legacy]=vp3_training_floors_v1($pdo);}
        }elseif($stage===2&&$action==='review'){
            $state=vp3_phone_workspace_state_v1($pdo,$user,[]);$record=$ev['voice_off'];
            $vm=$state['delivery_timelines'][$record['call']]['voicemail_id']??null;
            $source=array_column($state['voicemails'],null,'id')[$vm??'']??null;
            if(!$vm||$vm!==$record['voicemail']||($source['state']??'')!=='ready'||empty($source['audio_url'])||($input['opened']??'')!=='yes')throw new RuntimeException('Open the matching voicemail before callback review.',409);
            $ev['review_opened']=$now;$stage=3;
        }elseif($stage===3&&$action==='finish'){
            if(($input['line_answer']??null)!==substr($line['phone_e164'],-4))throw new RuntimeException('Check the original assigned line and try again.',422);
            $ev['line_reviewed']=$now;$stage=4;
        }else throw new RuntimeException('Choose the current training step.',409);
        $q=$pdo->prepare('UPDATE specialist_training_runs_v1 SET stage=?,revision=revision+1,updated_epoch=?,browser_floor=?,legacy_floor=?,evidence=? WHERE run_id=? AND revision=? AND owner_user_id=?');
        $q->execute([$stage,$now,$browser,$legacy,json_encode($ev,JSON_THROW_ON_ERROR),$id,$run['revision'],$scope['owner_user_id']]);
        if($q->rowCount()!==1)throw new RuntimeException('This attempt changed. Reload it to continue.',409);
        if (($stage===4 && $run['mode']==='learn') && table_exists('specialist_training_reminders_v1')) {
            require_once __DIR__.'/specialist-training-calendar-v1.php';
            vp3_training_clear_reminder_v1($pdo,(int)$scope['owner_user_id'],'incoming',$id);
        }
        return $id;
    });
}

function vp3_training_results_v1(array $run): array
{
    $ev=$run['evidence'];$on=$ev['voice_on']??[];$off=$ev['voice_off']??[];
    $status=static fn(bool $passed,bool $contrary=false)=>$passed?'Passed':($contrary?'Needs attention':'Unconfirmed');
    return [
        'First call card in Chat'=>$status(!empty($on['chat'])),
        'Agent Voice enabled for first call'=>$status(($on['setting_on']??null)===true||(($on['setting_on']??null)===null&&($on['voice']??'')==='spoken'),($on['setting_on']??null)===false),
        'Browser reported announcement played'=>$status(($on['voice']??'')==='spoken',in_array($on['voice']??'',['off','deferred'],true)),
        'User heard the announcement'=>$status(($on['heard']??'')==='yes',($on['heard']??'')==='no'),
        'Second call card in Chat'=>$status(!empty($off['chat'])),
        'Voice off and user heard no announcement'=>$status(!empty($off['setting_off'])&&($off['voice']??'')==='off'&&($off['heard']??'')==='no',($off['heard']??'')==='yes'||($off['voice']??'')==='spoken'||($off['setting_off']??null)===false),
        'Matching voicemail saved'=>$status(!empty($off['voicemail'])),
        'User confirmed opening voicemail'=>$status(!empty($ev['review_opened'])),
        'Original callback line identified'=>$status(!empty($ev['line_reviewed'])),
    ];
}
