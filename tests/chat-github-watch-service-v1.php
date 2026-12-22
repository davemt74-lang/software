<?php
declare(strict_types=1);
require_once __DIR__.'/fixtures/chat-sources-github-native-v1.php';

function cgs_created(array $fixture,array $source):array
{
    $input=csg_watch_input($source,$fixture['scope']);
    $result=vp3_chat_github_watch_create_v1(db(),$fixture['scope'],$input,'csg_http',$fixture['now']);
    if($result['request']['status']!=='completed')throw new RuntimeException('Service setup did not create its exact card: '.$result['request']['reason']);
    return $result+['input'=>$input];
}
function cgs_count(string $table,string $where='1=1'):int
{return (int)db()->query('SELECT COUNT(*) FROM '.$table.' WHERE '.$where)->fetchColumn();}

$f=csg_fixture(true);$pdo=$f['pdo'];csg_load_groups();vp3_chat_github_watches_install_v1($pdo);
csg_check(vp3_chat_github_watches_ready_v1($pdo),'durable watch-card storage can be explicitly installed twice');
$source=csg_group([17]);$cards=[];
for($i=0;$i<30;$i++)$cards[]=cgs_created($f,$source);
csg_check(cgs_count('agent_github_watches_v1')===1&&cgs_count('chat_github_watch_groups_v1')===30&&cgs_count('chat_messages')===30,
    'thirty explicit selections retain thirty cards and reuse one canonical watch');
csg_check(cgs_count('chat_source_sets_v1')===1&&$GLOBALS['csgDispatches']===0,'watch binding never clones frozen evidence or dispatches analysis');
$watch=$cards[0]['group']['members'][0]['watch'];$initial=$cards[0]['group']['projection_version'];
$paused=vp3_chat_github_watch_control_v1($pdo,$f['scope'],$cards[0]['group']['id'],$watch['id'],$watch['revision'],'pause',null,$f['now']);
$resumed=vp3_chat_github_watch_control_v1($pdo,$f['scope'],$cards[0]['group']['id'],$watch['id'],$paused['members'][0]['watch']['revision'],'resume',$f['github_revision'],$f['now']);
csg_check($paused['projection_version']>$initial&&$resumed['projection_version']>$paused['projection_version'],
    'two same-second watch controls produce strictly ordered public projections');
$reads=count($GLOBALS['csgHttpReads']);$round=vp3_chat_github_watch_drain_v1($pdo,$f['now'],7);
csg_check($round['queued']===25&&$round['projected']===7,'one outbox cursor batch and projection pass remain independently bounded');
csg_check(cgs_count('chat_github_watch_outbox_v1','pending=1')===1,'a partial fanout retains its durable cursor for the remaining original cards');
for($i=0;$i<6;$i++)vp3_chat_github_watch_drain_v1($pdo,$f['now'],7);
$generation=vp3_chat_github_watch_generation_v1($pdo,1,$watch['id']);
csg_check(cgs_count('chat_github_watch_outbox_v1','pending=1')===0&&cgs_count('chat_github_watch_groups_v1','delivered_version='.$generation)===30,
    'later bounded drains reach every original card without losing an earlier cursor batch');
csg_check(cgs_count('chat_github_watch_members_v1','applied_generation='.$generation)===30&&cgs_count('chat_messages')===30,
    'all per-binding receipts advance without appending replacement messages');
csg_check(count($GLOBALS['csgHttpReads'])===$reads&&$GLOBALS['csgDispatches']===0,'fanout and receipt recovery perform no provider or model I/O');

// Rendering current successful polls must not keep moving an otherwise quiet
// watched conversation above the owner's actual conversations.
$f=csg_fixture(true);$source=csg_group([17]);$created=cgs_created($f,$source);$id=$created['group']['id'];$watch=$created['group']['members'][0]['watch'];
vp3_github_watch_tick_v1($pdo,$f['now'],'csg_http');vp3_chat_github_watch_drain_v1($pdo,$f['now']);
$first=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$id,$f['now']);
$pdo->exec("UPDATE chat_conversations SET updated_at='2001-01-01 00:00:00' WHERE id=11");
vp3_github_watch_tick_v1($pdo,$f['now']+120,'csg_http');vp3_chat_github_watch_drain_v1($pdo,$f['now']+120);
$second=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$id,$f['now']+120);
csg_check($second['projection_version']>$first['projection_version']&&$second['projection_revision']===$first['projection_revision']
    &&$second['members'][0]['watch']['last_success_epoch']===$f['now']+120,
    'identical fresh polls advance generation and freshness without changing material evidence');
csg_check($pdo->query('SELECT updated_at FROM chat_conversations WHERE id=11')->fetchColumn()==='2001-01-01 00:00:00',
    'an identical successful poll does not reorder the original Chat');
$GLOBALS['csgPrStates'][17]='failure';vp3_github_watch_tick_v1($pdo,$f['now']+240,'csg_http');vp3_chat_github_watch_drain_v1($pdo,$f['now']+240);
$failed=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$id,$f['now']+240);
csg_check($failed['projection_revision']!==$second['projection_revision']&&$failed['members'][0]['watch']['record']['state']==='failure'
    &&$pdo->query('SELECT updated_at FROM chat_conversations WHERE id=11')->fetchColumn()!=='2001-01-01 00:00:00',
    'a material new failure updates the original card and conversation timestamp');
csg_check(cgs_count('chat_messages')===1,'a bound milestone never appends a default-Chat fallback message');
$before=cgs_count('chat_github_watch_outbox_v1');$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');
vp3_github_watch_tick_v1($pdo,$f['now']+360,'csg_http');$blocked=vp3_github_watch_row_v1($pdo,1,$watch['id']);
csg_check($blocked['status']==='blocked'&&$blocked['record_enc']===''&&(int)$blocked['last_success_epoch']===0,
    'inactive-owner cleanup withdraws canonical evidence without retaining false freshness');
csg_check(vp3_chat_github_watch_generation_v1($pdo,1,$watch['id'])>$failed['projection_version']&&cgs_count('chat_github_watch_outbox_v1')===$before,
    'inactive-owner cleanup preserves one retained outbox identity and advances its projection generation');
$drain=vp3_chat_github_watch_drain_v1($pdo,$f['now']+360);
csg_check($drain['blocked']===1&&cgs_count('chat_messages')===1,'unavailable-owner delivery remains deferred without redirecting or deleting history');

$f=csg_fixture(true);$source=csg_group([17]);$input=csg_watch_input($source);$reads=count($GLOBALS['csgHttpReads']);
$expired=vp3_chat_github_watch_create_v1($pdo,$f['scope'],$input,'csg_http',$f['now'],microtime(true)-1);
csg_check(in_array($expired['request']['status'],['rejected','expired'],true)&&count($GLOBALS['csgHttpReads'])===$reads
    &&cgs_count('agent_github_watches_v1')===0&&cgs_count('chat_github_watch_groups_v1')===0,
    'an exhausted shared deadline records a conclusive failure before any provider read or partial enrollment');
$again=vp3_chat_github_watch_create_v1($pdo,$f['scope'],$input,static function():array{throw new LogicException('Recovery attempted HTTP.');},$f['now']);
csg_check($again['replayed']&&$again['request']['status']===$expired['request']['status'],'an expired or rejected request key cannot start a later provider pass');

$f=csg_fixture(true);$source=csg_group([17]);$input=csg_watch_input($source);$GLOBALS['csgHttpReads']=[];
$veto=vp3_chat_github_watch_create_v1($pdo,$f['scope'],$input,'csg_http',$f['now'],null,static fn():bool=>count($GLOBALS['csgHttpReads'])===0);
csg_check($veto['request']['status']==='rejected'&&$veto['request']['reason']==='chat_unavailable'
    &&cgs_count('chat_messages')===0&&cgs_count('agent_github_watches_v1')===0,
    'a browser authority loss after provider verification finalizes rejection and prevents every watch/card write');

// Section 4: use real watch persistence, private projection and coordination,
// with bounded synthetic provider responses and an explicit owner opt-in.
$f=csg_fixture(true);$pdo=$f['pdo'];$now=$f['now'];
$grant=vp3_github_policy_save_v1($pdo,$f['owner'],['revision'=>$f['github_revision'],'repositories'=>[7],'updates'=>true,'agent_read'=>true,'code_read'=>false,'investigation_read'=>true],'csg_http');
$f['github_revision']=$grant['revision'];$f['scope']=csg_scope();
csg_check($grant['investigation_read']===true&&$grant['code_read']===false,'investigation opt-in is independent of source-code preview');
$created=cgs_created($f,csg_group([17]));$id=$created['group']['id'];$watch=$created['group']['members'][0]['watch'];$head=csg_pr(17)['head']['sha'];
$GLOBALS['csgPrStates'][17]='failure';$investigationReads=0;
$http=static function(string $path,string $token,int $timeout)use($head,&$investigationReads):array{
    $base='/repos/fixture/private-repo';
    $body=match($path){
        $base.'/actions/runs/102/attempts/1'=>['id'=>102,'head_sha'=>$head,'run_attempt'=>1,'repository'=>['id'=>7],'status'=>'completed','conclusion'=>'failure'],
        $base.'/actions/runs/102/attempts/1/jobs?per_page=100&page=1'=>['total_count'=>1,'jobs'=>[['id'=>201,'run_id'=>102,'head_sha'=>$head,'run_attempt'=>1,'status'=>'completed','conclusion'=>'failure','steps'=>[['conclusion'=>'failure']],'check_run_url'=>'https://api.github.com'.$base.'/check-runs/301']]],
        $base.'/actions/jobs/201/logs'=>vp3_github_investigation_log_sample_v1('##[error] SyntaxError: PRIVATE_FIXTURE_LOG',false),
        $base.'/check-runs/301'=>['id'=>301,'head_sha'=>$head,'output'=>['annotations_count'=>1]],
        $base.'/check-runs/301/annotations?per_page=30&page=1'=>[['annotation_level'=>'failure','message'=>'Syntax error PRIVATE_FIXTURE_ANNOTATION','path'=>'src/app.php']],
        $base.'/pulls/17/files?per_page=100&page=1'=>[['filename'=>'src/app.php']],
        default=>null
    };
    if($body===null)return csg_http($path,$token,$timeout);
    if(db()->inTransaction())throw new LogicException('Investigation read inside owner transaction.');
    $investigationReads++;return ['status'=>200,'headers'=>['x-ratelimit-remaining'=>'4990'],'body'=>$body];
};
$tick=vp3_github_watch_tick_v1($pdo,$now,$http);vp3_chat_github_watch_drain_v1($pdo,$now);
$group=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$id,$now);
$report=$group['members'][0]['watch']['record']['investigation']??null;
csg_check($tick['updated']===1&&$investigationReads===6&&is_array($report)&&$report['classification']==='code_hint'&&$report['raw_logs_read']&&$report['candidate_files']===['src/app.php'],'a failed watch automatically investigates the exact job and projects its report into the original private card');
csg_check(!str_contains(json_encode($group),'PRIVATE_FIXTURE_LOG')&&!str_contains(json_encode($group),'PRIVATE_FIXTURE_ANNOTATION')&&cgs_count('chat_messages')===1,'the native projection excludes raw error text and duplicate messages');
// The provider records its observation during the tick, after the fixture clock was sampled.
$items=vp3_coordination_github_sources_v1($pdo,$f['scope'],null,new DateTimeImmutable('@'.time()))['items'];
csg_check(count($items)===1&&str_contains(reset($items)['summary'],'Possible code defect'),'Top of Mind receives the provisional finding through existing coordination');
$row=vp3_github_watch_row_v1($pdo,1,$watch['id']);$decoded=json_decode(ai_decrypt_secret($row['record_enc']),true,32,JSON_THROW_ON_ERROR);
csg_check(isset($decoded['investigation'])&&!str_contains(json_encode($decoded),'PRIVATE_FIXTURE_LOG')&&!str_contains(json_encode($decoded),'PRIVATE_FIXTURE_ANNOTATION'),'saved encrypted observation contains bounded findings and no raw log or annotation');
$hash=$row['evidence_revision'];$reads=$investigationReads;$stable=$group['projection_revision'];
vp3_github_watch_tick_v1($pdo,$now+120,$http);vp3_chat_github_watch_drain_v1($pdo,$now+120);
$repeat=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$id,$now+120);
csg_check($investigationReads===$reads&&$repeat['projection_revision']===$stable&&vp3_github_watch_row_v1($pdo,1,$watch['id'])['evidence_revision']===$hash,'same failure reuses the saved report without extra provider calls or changing owner-call evidence');
vp3_github_watch_tick_v1($pdo,$now+721,$http);vp3_chat_github_watch_drain_v1($pdo,$now+721);
$recheck=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$id,$now+721);
csg_check($investigationReads===$reads+6&&$recheck['projection_revision']===$stable&&$recheck['members'][0]['watch']['record']['investigation']['epoch']>$report['epoch'],'refreshing identical investigation evidence does not change material Chat revision');
$GLOBALS['csgPrStates'][17]='passed';vp3_github_watch_tick_v1($pdo,$now+841,$http);
$passed=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$id,$now+841);
csg_check($passed['members'][0]['watch']['record']['state']==='passed'&&!isset($passed['members'][0]['watch']['record']['investigation']),'successful checks clear the old failure report');
$GLOBALS['csgPrStates'][17]='failure';vp3_github_watch_tick_v1($pdo,$now+961,$http);
$grant=vp3_github_policy_save_v1($pdo,$f['owner'],['revision'=>$grant['revision'],'repositories'=>[7],'updates'=>true,'agent_read'=>true,'code_read'=>false,'investigation_read'=>false],'csg_http');
$revoked=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$id,$now+961);
csg_check(!$grant['investigation_read']&&!isset($revoked['members'][0]['watch']['record']['investigation']),'revocation withdraws saved investigation from the original private card immediately');

foreach([401,429] as $optionalStatus){
    $f=csg_fixture(true);$now=$f['now'];
    $grant=vp3_github_policy_save_v1($pdo,$f['owner'],['revision'=>$f['github_revision'],'repositories'=>[7],'updates'=>true,'agent_read'=>true,'code_read'=>false,'investigation_read'=>true],'csg_http');
    $f['github_revision']=$grant['revision'];$f['scope']=csg_scope();
    $created=cgs_created($f,csg_group([17,18]));$id=$created['group']['id'];
    $GLOBALS['csgPrStates'][17]='failure';$GLOBALS['csgPrStates'][18]='failure';$optionalReads=0;
    $http=static function(string $path,string $token,int $timeout)use($optionalStatus,&$optionalReads):array{
        if(str_contains($path,'/attempts/')){$optionalReads++;return ['status'=>$optionalStatus,'headers'=>$optionalStatus===429?['retry-after'=>'300']:[],'body'=>['message'=>'PRIVATE_OPTIONAL_FAILURE']];}
        return csg_http($path,$token,$timeout);
    };
    $tick=vp3_github_watch_tick_v1($pdo,$now,$http,1);vp3_chat_github_watch_drain_v1($pdo,$now);
    $group=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$id,$now);
    $observed=array_values(array_filter($group['members'],static fn($m)=>($m['watch']['last_success_epoch']??0)>0));
    $saved=$observed[0]['watch']??[];$report=$saved['record']['investigation']??[];
    csg_check($tick['updated']===1&&$tick['blocked']===0&&$tick['errors']===0&&count($observed)===1&&$optionalReads===1
        &&$saved['status']==='active'&&$saved['record']['state']==='failure'&&$report['classification']==='unknown'&&$report['coverage']==='partial',
        'optional investigation HTTP '.$optionalStatus.' retains the verified observation and active watch');
    csg_check(!str_contains(json_encode($group),'PRIVATE_OPTIONAL_FAILURE')&&cgs_count('chat_messages')===1,
        'optional investigation HTTP '.$optionalStatus.' retains a private bounded report without provider text or duplicate Chat');
    if($optionalStatus===429){
        $grantCtx=vp3_github_grant_v1($pdo,$f['owner']);
        csg_check(vp3_github_watch_backoff_v1($pdo,1,$grantCtx['stamp'])===$now+300
            &&cgs_count('agent_github_watches_v1','retry_until='.($now+300))===2,
            'optional investigation rate limiting applies the provider delay to every sibling watch without deleting current evidence');
        $reads=count($GLOBALS['csgHttpReads']);$next=vp3_github_watch_tick_v1($pdo,$now+120,$http);
        csg_check($next['claimed']===0&&count($GLOBALS['csgHttpReads'])===$reads,'no provider request occurs during the investigation credential backoff');
    }
}

echo 'CHAT_GITHUB_WATCH_SERVICE_V1=PASS ('.($GLOBALS['csgChecks']??0).' cases; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).')'.PHP_EOL;
