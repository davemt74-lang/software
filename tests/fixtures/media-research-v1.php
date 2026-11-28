<?php
declare(strict_types=1);

/**
 * Disposable, canonical research records. Only the public search/page/model
 * transport is controlled; policy, source grants, workflow claims, receipts,
 * result validation and delivery use the production services.
 */
require_once dirname(__DIR__,2).'/includes/agent-initiative-v1.php';
require_once dirname(__DIR__,2).'/includes/agent-artist-research-v1.php';
require_once dirname(__DIR__,2).'/includes/agent-initiative-research-canvas-v1.php';
require_once dirname(__DIR__,2).'/includes/agent-initiative-research-status-v1.php';

function media_research_fixture_context_v1(PDO $pdo,int $owner,int $agent,int $cid): array
{
    if(!table_exists('settings'))$pdo->exec('CREATE TABLE settings(setting_key VARCHAR(190) PRIMARY KEY,setting_value TEXT)');
    agent_connection_youtube_consent_schema_v1($pdo);
    agent_connection_youtube_results_schema_v1($pdo);
    agent_connection_youtube_set_consent_v1($pdo,$owner,true);
    vp3_youtube_research_save_v1($pdo,$owner,'topic',true);
    vp3_youtube_research_save_v1($pdo,$owner,'artist',true);
    $user=['id'=>$owner,'is_active'=>1];
    $resolved=vp3_agent_chat_resolve_agent_v380($pdo,$user,$agent);
    $principal=vp3_agent_chat_principal_v380($user,$resolved);
    $policy=vp3_initiative_policy_v1($user,$agent);
    if(($policy['conversation_id']??null)!==$cid||empty($policy['enabled'])){
        vp3_initiative_chat_v1($pdo,$user,$principal,['conversation_id'=>$cid],'off',null);
        $out=vp3_initiative_chat_v1($pdo,$user,$principal,['conversation_id'=>$cid],'on',null);
        if(!str_contains($out['answer']??'','Initiative is on'))throw new RuntimeException('Research fixture policy did not bind.');
        $policy=vp3_initiative_policy_v1($user,$agent);
    }
    return ['user'=>$user,'agent_id'=>$agent,'conversation_id'=>$cid,'principal'=>$principal,'policy'=>$policy];
}

function media_research_fixture_interest_v1(PDO $pdo,array $scope,string $title,string $kind='topic'): array
{
    $owner=(int)$scope['user']['id'];$cid=$scope['conversation_id'];$now=time();
    $message=$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,created_at) VALUES(?,NULL,'assistant','Research interest fixture',?)");
    $count=$kind==='artist'?3:2;
    for($index=0;$index<$count;$index++){
        $message->execute([$cid,gmdate('Y-m-d H:i:s',$now-1800+$index*600)]);
        $query=$kind==='artist'?$title.' live':($index===0?$title:$title.' guide');
        agent_connection_youtube_results_save_v1($pdo,$owner,$cid,(int)$pdo->lastInsertId(),[
            'query'=>$query,'expires_at'=>$now+3600,
            'videos'=>[['video_id'=>'abc_def-123','title'=>$kind==='artist'?$title.' – Live':'Public tutorial for '.$title,
                'channel_title'=>$kind==='artist'?$title.' - Topic':'Public topic guide',
                'music_category'=>$kind==='artist','made_for_kids'=>false]],
        ]);
    }
    $ref=$kind.'-interest:'.hash('sha256',mb_strtolower($title));$coverage=[];
    $sources=vp3_initiative_research_evidence_v1($pdo,$scope,new DateTimeImmutable('now'),[$ref],$coverage);
    if(!isset($sources[$ref]))throw new RuntimeException('Research fixture interest missing: '.$ref.' '.json_encode($coverage));
    return ['ref'=>$ref,'source'=>$sources[$ref],'title'=>$title,'kind'=>$kind];
}

/** Exact public artist identity from two independently qualified listening episodes. */
function media_research_fixture_native_interest_v1(PDO $pdo,array $scope): array
{
    require_once dirname(__DIR__,2).'/includes/agent-initiative-native-music-v1.php';
    if(!function_exists('get_track_by_id')){
        function get_track_by_id(int $id): ?array
        {
            $q=db()->prepare('SELECT * FROM tracks WHERE id=?');$q->execute([$id]);
            return $q->fetch(PDO::FETCH_ASSOC)?:null;
        }
    }
    if(!function_exists('can_view_track')){
        function can_view_track(array $track,?array $user=null): bool
        {
            return ($track['visibility']??null)==='public'||(int)($track['listener_id']??0)===(int)($user['id']??-1);
        }
    }
    if(!column_exists('users','display_name'))$pdo->exec('ALTER TABLE users ADD COLUMN display_name VARCHAR(190)');
    $pdo->exec("INSERT INTO users(id,is_active,display_name) VALUES(303,1,'Dawn Ensemble');
        CREATE TABLE user_profiles(user_id INT PRIMARY KEY,username VARCHAR(190),is_public INT);
        INSERT INTO user_profiles VALUES(303,'dawn-ensemble',1);
        CREATE TABLE artist_workspaces_v181(id INT PRIMARY KEY,artist_user_id INT);
        INSERT INTO artist_workspaces_v181 VALUES(330,303),(339,303);
        CREATE TABLE tracks(id INT PRIMARY KEY,workspace_id INT,owner_user_id INT,title VARCHAR(190),visibility VARCHAR(30),listener_id INT);
        INSERT INTO tracks VALUES(331,330,303,'Private demo metadata','restricted',1),(332,330,303,'Public recording','public',NULL);
        CREATE TABLE artist_catalog_tracks_v181(id INT PRIMARY KEY,workspace_id INT,source_track_id INT);
        INSERT INTO artist_catalog_tracks_v181 VALUES(331,330,331),(332,330,332);
        CREATE TABLE track_play_sessions(id INT PRIMARY KEY,track_id INT,user_id INT,started_at DATETIME,last_event_at DATETIME,
            listened_seconds DOUBLE,source_context VARCHAR(40),qualified_play INT)");
    $q=$pdo->prepare("INSERT INTO track_play_sessions VALUES(?,?,?,?,?,65,'player',1)");$now=time();
    foreach([331=>3000,332=>1200] as $track=>$age)$q->execute([$track,$track,(int)$scope['user']['id'],gmdate('Y-m-d H:i:s',$now-$age),gmdate('Y-m-d H:i:s',$now-$age+65)]);
    vp3_native_music_research_save_v1($pdo,(int)$scope['user']['id'],true);
    $ref='native-artist-interest:'.hash('sha256','dawn ensemble');$coverage=[];
    $sources=vp3_initiative_research_evidence_v1($pdo,$scope,new DateTimeImmutable('now'),[$ref],$coverage);
    if(!isset($sources[$ref]))throw new RuntimeException('Native archive fixture interest missing: '.json_encode($coverage));
    return ['ref'=>$ref,'source'=>$sources[$ref],'kind'=>'artist','title'=>'Dawn Ensemble'];
}

function media_research_fixture_run_v1(PDO $pdo,array $scope,array $interest,string $key,string $delivery='private',bool $empty=false,int $age=0): array
{
    $user=$scope['user'];$owner=(int)$user['id'];$agent=$scope['agent_id'];$cid=$scope['conversation_id'];
    $ref=$interest['ref'];$source=$interest['source'];$kind=$interest['kind'];
    $goal=['binding'=>$scope['policy'],'tool'=>$kind.'.research','primary'=>$ref,
        'sources'=>[$ref=>$source['revision']],'focus'=>$kind==='artist'?'overview':'Public practical findings',
        'report'=>$delivery!=='private'];
    $hash=hash('sha256','media-research-fixture:'.$key);
    if(!vp3_initiative_enqueue_v1($pdo,$user,'initiative.prepare',$goal,$hash))throw new RuntimeException('Research fixture enqueue failed.');
    $q=$pdo->prepare('SELECT id FROM agent_workflow_runs WHERE owner_user_id=? AND dedupe_key=?');
    $q->execute([$owner,hash('sha256','initiative.prepare|'.$hash)]);$run=(int)$q->fetchColumn();
    $claim=agent_job_claim_run_v1900($pdo,$user,$run,'cloud',agent_worker_cloud_worker_id_v1910($owner));
    if(!$claim)throw new RuntimeException('Research fixture claim failed.');
    $url='https://research.example/'.rawurlencode($key);
    $quote='The public guide recommends checking the latest published details before making plans.';
    $transport=[
        'search'=>static function(string $query)use($url,$empty):array{
            $GLOBALS['mediaResearchFixtureSearches']=($GLOBALS['mediaResearchFixtureSearches']??0)+1;
            return ['ok'=>true,'results'=>$empty?[]:[['url'=>$url,'title'=>'Public research guide'],
                ['url'=>$url.'/listing','title'=>'Related public listing']]];
        },
        'request'=>static function()use($quote):array{
            $GLOBALS['mediaResearchFixtureReads']=($GLOBALS['mediaResearchFixtureReads']??0)+1;
            return ['status'=>200,'content_type'=>'text/plain','body'=>$quote.' This page is a controlled public source fixture.'];
        },
        'model'=>static function(string $prompt)use($quote):string{
            $GLOBALS['mediaResearchFixtureModels']=($GLOBALS['mediaResearchFixtureModels']??0)+1;
            $input=json_decode($prompt,true,32,JSON_THROW_ON_ERROR);
            return json_encode(['findings'=>[['source'=>$input['sources'][0]['source'],'quote'=>$quote]]],JSON_THROW_ON_ERROR);
        },
    ];
    // Public synthesis uses the leased model argument, not the transport bag.
    $done=vp3_initiative_execute_v1($pdo,$user,$claim,$transport['model'],$transport,allowDelivery:false);
    if(empty($done['ok']))throw new RuntimeException('Research fixture worker failed: '.json_encode($done));
    $q=$pdo->prepare('SELECT id,result_json FROM agent_workflow_actions WHERE run_id=? AND sequence_no=1');$q->execute([$run]);$action=$q->fetch(PDO::FETCH_ASSOC);
    $result=json_decode($action['result_json'],true,512,JSON_THROW_ON_ERROR);$message=0;
    if($delivery==='delivered'){
        $message=vp3_initiative_in_scope_v1($user,$agent,static fn():int=>
            vp3_initiative_report_v1($pdo,$user,$cid,$result['initiative_draft'],[$ref=>$source],$run,$result['initiative_tool_result']));
        $result['initiative_delivery']='delivered';$result['initiative_message_id']=$message;
    }
    if($age>0){
        $checked=gmdate('Y-m-d\TH:i:s\Z',time()-$age);
        $result['initiative_tool_result']['output']['checked_at']=$checked;
        if(is_array($result['initiative_tool_result']['output']['brief_v1']??null))
            $result['initiative_tool_result']['output']['brief_v1']['checked_at']=$checked;
        foreach($result['initiative_tool_result']['sources'] as &$entry)$entry['checked_at']=$checked;
        unset($entry);
        if($message>0){
            $m=$pdo->prepare('SELECT context_json FROM chat_messages WHERE id=?');$m->execute([$message]);
            $context=json_decode((string)$m->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
            $context['initiative_output']=$result['initiative_tool_result']['output'];
            $pdo->prepare('UPDATE chat_messages SET context_json=?,created_at=? WHERE id=?')
                ->execute([json_encode($context,JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s',time()-$age),$message]);
        }
    }
    $stored=agent_workflow_json_v1400($result);
    $pdo->prepare('UPDATE agent_workflow_actions SET result_json=?,completed_at=?,updated_at=? WHERE id=?')
        ->execute([$stored,gmdate('Y-m-d H:i:s',time()-$age),gmdate('Y-m-d H:i:s',time()-$age),(int)$action['id']]);
    $pdo->prepare('UPDATE agent_workflow_receipts SET result_json=? WHERE run_id=? AND action_id=?')
        ->execute([$stored,$run,(int)$action['id']]);
    return ['reference'=>['kind'=>'initiative','run_id'=>$run],'run_id'=>$run,'message_id'=>$message,
        'interest'=>$interest,'result'=>$result,'goal'=>$goal,'action_id'=>(int)$action['id']];
}

function media_research_fixture_counts_v1(PDO $pdo): array
{
    $out=[];
    foreach(['agent_workflow_runs','agent_workflow_actions','agent_workflow_receipts','chat_messages','agent_reminders_v1'] as $table)
        if(table_exists($table))$out[$table]=(int)$pdo->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
    return $out+['searches'=>$GLOBALS['mediaResearchFixtureSearches']??0,'reads'=>$GLOBALS['mediaResearchFixtureReads']??0,
        'models'=>$GLOBALS['mediaResearchFixtureModels']??0];
}
