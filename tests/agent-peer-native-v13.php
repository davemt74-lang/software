<?php
declare(strict_types=1);

// Disposable synthetic database. No web bootstrap, call, media bytes, provider or live mailbox.
require __DIR__.'/agent-peer-native-v12.php';
require_once dirname(__DIR__).'/includes/agent-review-native-v13.php';
require_once dirname(__DIR__).'/includes/agent-ob1-next-steps-v10.php';
$day=gmdate('Y-m-d',$now+86400);
$pdo->prepare('UPDATE artist_transcript_segments_v172 SET transcript_text=? WHERE id=940202')
    ->execute(['Tentative rehearsal on '.$day.' in Room A if the deposit arrives.']);
$evidence=vp3_initiative_evidence_v1($pdo,$one,new DateTimeImmutable(),false,[],$coverage,null,17,false);
$transcript=$evidence['transcript:940201'];
$catalog=vp3_initiative_specialist_plan_context_v1($pdo,$one,$binding,[],$evidence,[],$epochs,$revision);
$primaryReports=[$capture,$order,$hardware];
$primaryVersions=['planning'=>$calendar['revision'],'transcripts'=>$transcript['revision'],'production'=>$capture['source_revision'],
    'commerce'=>$order['source_revision'],'hardware'=>$hardware['source_revision']];
$window=$calendar['review_window'];
$event=vp3_role_hash_v3(['exercise',53]);
$room=vp3_role_hash_v3(['A']);
$measurement=['device'=>$hardware['device_ref'],'revision'=>$hardware['device_revision'],'method'=>'multimeter','result'=>'fail'];
$mailRef=coordination_fixture_gmail_observe($pdo,$one,1,'Conditional rehearsal on '.$day.' in Room B.');
$thread=substr($mailRef,6);
$turn=vp3_coordination_gmail_sources_v1($pdo,$scope,$binding,[$thread])['items'][$mailRef]['source_action']['item_ref'];
$call=str_repeat('a',32);
$pdo->exec("ALTER TABLE phone_cloud_numbers_v100 ADD COLUMN voice_enabled INTEGER DEFAULT 1;
    INSERT INTO phone_browser_calls_v1(public_id,owner_user_id,agent_id,phone_number_id,phone_e164,direction,conversation_id,state,duration_seconds,created_epoch,updated_epoch,ended_epoch)
    VALUES('$call',1,17,1,'+15555550000','inbound',170,'initiated',0,$now-60,$now,NULL);
    CREATE TABLE vp3_phone_chat_turns_v1(owner_user_id INTEGER,agent_id INTEGER,conversation_id INTEGER,assistant_message_id INTEGER,map_link TEXT,map_device_id TEXT);
    INSERT INTO vp3_phone_chat_turns_v1 VALUES(1,17,170,50205,'phone_media','80243');
    INSERT INTO chat_messages(id,user_id,conversation_id,role,message) VALUES(50205,1,170,'assistant','Private sample received');
    INSERT INTO user_media_assets(id,user_id,media_type,title,file_size,duration_seconds,source)
        VALUES(80243,1,'video','Metadata fixture',1234,5.2,'phone_companion');");
$pdo->prepare("INSERT INTO vp3_phone_media_submissions_v1(id,owner_user_id,device_id,generation,agent_id,conversation_id,signature,total_bytes,hashes,asset_id,receipt_id,expires_at)
    SELECT ?,1,id,generation,17,170,?,1234,'[]',80243,50205,? FROM vp3_phone_devices_v1 WHERE owner_user_id=1 LIMIT 1")
    ->execute([str_repeat('e',32),str_repeat('c',64),$now+300]);
$fields=[
    'planning'=>['occurrence'=>vp3_role_hash_v3([$calendar['ref'],$window['start_at_utc'],$window['end_at_utc']]),
        'arrival'=>$location['case_ref'],'setup_minutes'=>15,'delay_minutes'=>16],
    'transcripts'=>['event'=>$event,'mail_event'=>$event,'date'=>$day,'mail_date'=>$day,'room'=>$room,'mail_room'=>vp3_role_hash_v3(['B']),
        'conditional'=>true,'segment'=>940202,'speaker'=>vp3_role_hash_v3([$transcript['ref'],940202,'Venue',1000,5000]),
        'thread'=>$thread,'turn'=>$turn],
    'production'=>['shot'=>$capture['shot_key'],'call'=>$call,'requested'=>true,'offer_verified'=>true],
    'commerce'=>['order'=>$order['case_key'],'order_revision'=>$order['source_revision'],
        'record'=>$appId.':'.hash('sha256','tasks:s1'),'resolution_verified'=>true],
    'hardware'=>['clip'=>80243,'in_ms'=>100,'out_ms'=>4000,'measurement'=>$measurement,'requested'=>true],
];
$reader=static fn(string $role)=>vp3_peer_advisor_v13($pdo,$scope,$binding,$role,$fields[$role],$now);
scope_check($reader('production')===null&&$reader('commerce')===null,'Attempted callback and draft cannot supply receipts');
$pdo->exec("UPDATE phone_browser_calls_v1 SET state='completed',duration_seconds=30,ended_epoch=$now WHERE public_id='$call'");
$current=vp3_coding_canvas_command_settings_v1($pdo,$app);
vp3_coding_canvas_commands_save_v1($pdo,$one,17,170,$appId,[
    'app_data'=>['app_access'=>true,'specialist_review'=>true],
    'gmail'=>['app_access'=>false,'specialist_review'=>false,'scope'=>null]],$current['revision']);
vp3_coding_canvas_save_state_v1($pdo,$one,17,$appId,1,vp3_coding_canvas_state_v1($pdo,$app)['revision'],
    ['tasks'=>[['id'=>'s1','title'=>'Review order','status'=>'completed','priority'=>'normal']]]);
$records=$versions=[];
foreach($fields as $role=>$f){
    $advisor=$reader($role);
    scope_check(is_string($advisor),$role.' has an independent scoped current source');
    $records[$role]=['primary'=>$primaryVersions[$role],'advisor'=>$advisor,'fields'=>$f,'observed'=>$now,'expires'=>$now+300];
}
$base=['owner'=>1,'agent'=>17,'chat'=>170,'policy'=>$binding['revision']];
$save=static function(string $role,?array $entry)use($pdo,$base,&$versions):void{
    $input=$base+['role'=>$role,'version'=>$versions[$role]??0];
    if($entry!==null)$input['record']=$entry;
    $versions[$role]=vp3_peer_import_v13($pdo,$entry===null?'--withdraw':'--publish',json_encode($input,JSON_THROW_ON_ERROR));
};
$reject=static function(array $changes,string $operation='--publish')use($pdo,$base,$records):void{
    $args=$changes+$base+['role'=>'planning','version'=>0,'record'=>$records['planning']];
    $blocked=false;
    try{vp3_peer_import_v13($pdo,$operation,json_encode($args,JSON_THROW_ON_ERROR));}
    catch(Throwable){$blocked=true;}
    scope_check($blocked&&!$pdo->inTransaction(),'Invalid, stale or unauthorized import is rejected atomically');
};
foreach([['owner'=>2],['chat'=>171],['agent'=>18],['policy'=>str_repeat('e',32)],['version'=>1],['role'=>'ob1'],
    ['private_text'=>'rejected'],['record'=>['expires'=>$now]+$records['planning']],
    ['record'=>['advisor'=>str_repeat('e',64)]+$records['planning']]] as $bad)$reject($bad);
$reject([],'--withdraw');
$read=static fn(?int $at=null)=>vp3_peer_native_v13($pdo,$one,$binding,$epochs,$catalog,$evidence,$primaryReports,$at??time());
$compare=static function(string $role,string $expected)use($pdo,$read,$catalog,$evidence,$primaryReports,$epochs,$revision,$now):void{
    $native=$read();
    scope_check(isset($native[$role]),$role.' both revisions matched');
    $packet=['specialists'=>$catalog,'specialist_reports'=>$primaryReports,'evidence'=>array_values($evidence),'budget'=>['max_jobs'=>3]];
    vp3_peer_packet_v13($packet,[$role=>$native[$role]]);
    $inputs=vp3_review_inputs_v8($catalog,$evidence,$packet['specialist_reports']);
    $packet['review_contract']=vp3_review_contract_v8($inputs);
    $peer=VP3_NATIVE_PEERS_V13[$role];
    $steps=vp3_ob1_next_steps_v10($packet,$evidence,$now);
    $source=$native[$role]['source'];
    $advisor='@report:'.count($packet['specialist_reports']);
    $pair=array_column($steps['compare']??[],null,'reviewer')[$role]??null;
    scope_check(($pair['peer']??null)===$peer&&$pair['source']===$source&&$pair['peer_source']===$advisor
        &&$pair['check']===$expected,$role.' planner recommends '.$expected);
    $wire=vp3_review_prompt_v8($packet);
    scope_check(!str_contains($wire,'peer_proofs')&&!str_contains($wire,$native[$role]['report']['source_revision']),
        $role.' private proof excluded from wire');
    $answer=json_encode(['jobs'=>[],'role_reviews'=>[$role=>['routine','new_fact','default','none','review',$source,$peer],
        $peer=>['routine','new_fact','default','none','review',$advisor,null]]],JSON_THROW_ON_ERROR);
    [, $checks]=vp3_review_split_v8($answer,$packet,$now,$now);
    $row=$checks[$role];
    scope_check($row['peer']===$peer&&$row['inspection']['observations']===2&&$row['comparison']['effect']===$expected,
        $role.' exact persisted source pair, '. $expected);
    $saved=json_encode(vp3_review_receipts_v8($inputs,$checks,[],$epochs,$revision),JSON_THROW_ON_ERROR);
    $pdo->exec('CREATE TABLE IF NOT EXISTS replay(body TEXT)');
    $pdo->prepare('INSERT INTO replay VALUES(?)')->execute([$saved]);
    $raw=$pdo->query('SELECT body FROM replay ORDER BY rowid DESC LIMIT 1')->fetchColumn();
    $again=vp3_review_safe_v8(json_decode($raw,true,32,JSON_THROW_ON_ERROR))[$role];
    scope_check($again['comparison']['effect']===$expected&&($expected!=='measured_failure'
        ||($again['comparison']['measurement']['result']==='fail'&&$again['comparison']['measurement']['method']==='multimeter'
            &&$again['comparison']['outcome']==='dissent')),$role.' receipt survives storage and revalidation');
};
$effects=['planning'=>'setup_margin','transcripts'=>'venue_conflict','production'=>'replacement_choice',
    'commerce'=>'verify_resolution','hardware'=>'measured_failure'];
foreach($records as $role=>$r){
    $save($role,$r);
    $compare($role,$effects[$role]);
    $wrong=$r;
    $wrong['fields'][match($role){'planning'=>'occurrence','transcripts'=>'mail_event','production'=>'shot',
        'commerce'=>'order_revision','hardware'=>'out_ms'}]=$role==='hardware'?5500:str_repeat('d',64);
    if($role==='hardware'){
        $reject(['role'=>$role,'version'=>$versions[$role],'record'=>$wrong]);
        $wrong=$r;$wrong['fields']['measurement']['device']=str_repeat('d',64);
    }
    $save($role,$wrong);
    scope_check(!isset($read()[$role]),$role.' wrong source, range or revision rejected');
    $save($role,$r);
    $save($role,null);
    scope_check(!isset($read()[$role]),$role.' withdrawal takes effect immediately');
}
foreach([14,15] as $minutes){
    $r=$records['planning'];$r['fields']['delay_minutes']=$minutes;
    $save('planning',$r);$compare('planning','related');
}
$r=$records['transcripts'];$r['fields']['mail_room']=$room;
$reject(['role'=>'transcripts','version'=>$versions['transcripts'],'record'=>$r]);
coordination_fixture_gmail_observe($pdo,$one,2,'Conditional rehearsal on '.$day.' in Room A.');
$r['fields']['turn']=vp3_coordination_gmail_sources_v1($pdo,$scope,$binding,[$thread])['items'][$mailRef]['source_action']['item_ref'];
$r['advisor']=vp3_peer_advisor_v13($pdo,$scope,$binding,'transcripts',$r['fields'],$now);
$records['transcripts']=$r;
$save('transcripts',$r);$compare('transcripts','related');
$r=$records['hardware'];$r['fields']['measurement']['revision']++;
$save('hardware',$r);$compare('hardware','separate_revisions');
foreach($records as $role=>$r)$save($role,$r);
scope_check(count($read())===5&&!$read($now+300),'All five current links expire at their boundary');
$denied=$epochs;$denied['video']=str_repeat('e',64);
scope_check(!isset(vp3_peer_native_v13($pdo,$one,$binding,$denied,$catalog,$evidence,$primaryReports,$now)['hardware']),
    'Changed authority removes the previous evidence');
$scopeCases=$catalog;
$scopeCases['production']['review_access']['review']='on_request_only';
$scopeCases['video']['review_access']['review']='on_request_only';
vp3_peer_native_v13($pdo,$one,$binding,$epochs,$scopeCases,$evidence,$primaryReports,$now,$matrix);
scope_check($matrix['production']['state']==='restricted'&&$matrix['hardware']['state']==='restricted'
    &&$matrix['commerce']['state']==='available'&&$matrix['commerce']['received']>0,
    'On-request defaults restrict two paths without invalidating a supplied observation');
vp3_peer_native_v13($pdo,$one,$binding,$epochs,$catalog,$evidence,$primaryReports,$now+300,$matrix);
scope_check(count(array_filter($matrix,static fn($cell)=>$cell['state']==='expired'))===5,
    'Corresponding expiration is reported independently for the five suppliers');
// A case-aware producer may replace its legacy observation once. A subsequent
// withdrawal must not reactivate the old row, erase B, or permit an old write.
$caseA=$order['case_key'];$caseB=hash('sha256','separate-order-b');
$reportB=['case_key'=>$caseB,'source_revision'=>hash('sha256','revision-b')]+$order;
$recordB=$records['commerce'];
$recordB['primary']=$recordB['fields']['order_revision']=$reportB['source_revision'];
$recordB['fields']['order']=$caseB;
$publishCase=static function(string $case,int $version,?array $record)use($base,$pdo):int{
    $req=$base+['role'=>'commerce','case'=>$case,'version'=>$version];
    if($record!==null)$req['record']=$record;
    return vp3_peer_import_v13($pdo,$record===null?'--withdraw':'--publish',json_encode($req,JSON_THROW_ON_ERROR));
};
$reverse=($argv[1]==='--closed');
$publishCase($reverse?$caseB:$caseA,0,$reverse?$recordB:$records['commerce']);
$publishCase($reverse?$caseA:$caseB,0,$reverse?$records['commerce']:$recordB);
$cases=static fn()=>vp3_peer_native_v13($pdo,$one,$binding,$epochs,$catalog,$evidence,
    $reverse?[$reportB,...$primaryReports]:[...$primaryReports,$reportB],$now);
$current=$cases();
scope_check(isset($current['commerce:'.$caseA],$current['commerce:'.$caseB])&&!isset($current['commerce']),
    'Two distinct orders coexist without a legacy duplicate');
$publishCase($caseA,1,null);
$withdrawn=$cases();
scope_check(!isset($withdrawn['commerce:'.$caseA])&&!isset($withdrawn['commerce'])&&isset($withdrawn['commerce:'.$caseB]),
    'Withdrawal targets A only even after reversing the read order');
foreach([[$caseA,1,null],[$caseA,1,$records['commerce']],[$caseB,1,$records['commerce']]] as $attempt){
    $rejected=false;
    try{$publishCase(...$attempt);}catch(RuntimeException|InvalidArgumentException $error){$rejected=true;}
    scope_check($rejected&&$cases()===$withdrawn,'A stale replacement, replay or wrong case cannot affect B');
}
$pdo->exec("UPDATE vp3_phone_devices_v1 SET allow_location=0 WHERE owner_user_id=1;
    UPDATE phone_browser_calls_v1 SET state='cancelled' WHERE public_id='$call';
    UPDATE user_media_assets SET file_size=file_size+1 WHERE id=80243;
    UPDATE vp3_coding_canvas_command_grants_v1 SET app_data_review=0 WHERE owner_user_id=1");
coordination_fixture_gmail_observe($pdo,$one,3,'A later turn supersedes the room.');
scope_check(!$read(),'Revoked fix, superseding turn, cancelled call, revoked app and revised clip remove every stale comparison');
echo 'PEER_NATIVE_V13=PASS mode='.substr($argv[1],2)." pairs=5\n";
