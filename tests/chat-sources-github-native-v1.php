<?php
declare(strict_types=1);
require_once __DIR__.'/fixtures/chat-sources-github-native-v1.php';

function csg_rows(string $table,string $where='1=1'):int{return (int)db()->query('SELECT COUNT(*) FROM '.$table.' WHERE '.$where)->fetchColumn();}
function csg_http_count(string $part):int{return count(array_filter($GLOBALS['csgHttpReads'],static fn($row)=>str_contains($row['path'],$part)));}

$f=csg_fixture();$pdo=$f['pdo'];$scope=$f['scope'];
csg_check(vp3_chat_sources_ready_v1($pdo),'native source schema is installed');
$tables=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?$pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchAll(PDO::FETCH_COLUMN)
    :$pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
csg_check(!array_filter($tables,static fn($name)=>str_starts_with($name,'phone_'))&&!subscription_has_entitlement($f['owner'],'phone.voice')
    &&!subscription_has_entitlement($f['owner'],'phone.numbers'),'GitHub Chat source fixture has neither Phone storage nor phone entitlements');
$repositories=vp3_chat_sources_github_repositories_v1($pdo,$scope);
csg_check($repositories['available']&&$repositories['default_repository_id']===7&&count($repositories['repositories'])===1
    &&$GLOBALS['csgHttpReads']===[],'repository selector reads the permitted local grant without provider work');
$page=vp3_chat_sources_github_list_v1($pdo,$scope,7,'',null,'csg_http');
csg_check(count($page['items'])===10&&$page['next_cursor']!==null&&$page['items'][0]['kind']==='github_pr','recent PR picker returns bounded selectable rows and an opaque next cursor');
csg_check(csg_http_count('state=all')===1,'recent picker explicitly requests open, closed and merged PR states');
$next=vp3_chat_sources_github_list_v1($pdo,$scope,7,'',$page['next_cursor'],'csg_http');
csg_check($next['items'][0]['github']['number']===27,'PR pagination preserves the reviewed repository and next page');
csg_reject(static fn()=>vp3_chat_sources_github_list_v1($pdo,$scope,7,'changed query',$page['next_cursor'],'csg_http'),'a cursor cannot be reused for changed search terms');
csg_reject(static fn()=>vp3_chat_sources_github_list_v1($pdo,csg_scope(7,12),7,'',$page['next_cursor'],'csg_http'),'a cursor cannot be moved to another private Chat');
csg_reject(static fn()=>vp3_chat_sources_github_list_v1($pdo,$scope,7,'repo:someone/else',null,'csg_http'),'search cannot inject provider qualifiers');
$numeric=vp3_chat_sources_github_list_v1($pdo,$scope,7,'#18',null,'csg_http');
csg_check(count($numeric['items'])===1&&$numeric['items'][0]['github']['number']===18,'number search selects one exact PR');
$search=vp3_chat_sources_github_list_v1($pdo,$scope,7,'vendor change',null,'csg_http');
csg_check(count($search['items'])===2&&$search['coverage']==='ready','title search is bounded and reports provider coverage');
$preview=vp3_chat_sources_preview_v1($pdo,$scope,$numeric['items'][0]['ref'],[],'csg_http');
csg_check($preview['kind']==='github_pr'&&$preview['coverage']==='metadata_only'&&str_contains($preview['coverage_detail'],'Code, diffs, comments, logs')
    &&!isset($preview['observed_at'],$preview['observed_epoch']),'preview discloses metadata coverage without claiming a code review');
csg_reject(static fn()=>vp3_chat_sources_preview_v1($pdo,csg_scope(7,12),$numeric['items'][0]['ref'],[],'csg_http'),'a PR reference cannot cross private Chats');
csg_check(csg_rows('chat_messages')===0&&$GLOBALS['csgDispatches']===0&&csg_rows('agent_github_watches_v1')===0
    &&csg_rows('settings',"setting_key LIKE 'agent_github_baseline_v1.%' OR setting_key LIKE 'agent_github_event_v1.%' OR setting_key LIKE 'agent_github_cache_v1.%'")===0,
    'browse and preview produce no Chat turn, model call, watch, milestone or shared cache');

$GLOBALS['csgHttpReads']=[];$group=csg_group([18,17]);
csg_check($group['count']===2&&array_column($group['sources'],'label')===['S1','S2']&&array_column(array_column($group['sources'],'github'),'number')===[18,17],
    'frozen source group retains the explicit reviewed order and labels');
csg_check(count(array_filter($GLOBALS['csgHttpReads'],static fn($row)=>$row['path']==='/repos/fixture/private-repo'))===1&&csg_http_count('/pulls/')===6,
    'one multi-PR review reuses verified repository access across its source reads');
$stored=$pdo->query('SELECT * FROM chat_source_sets_v1')->fetch(PDO::FETCH_ASSOC);$wire=json_encode($stored,JSON_THROW_ON_ERROR);
csg_check(!str_contains($wire,'PRIVATE_PR_')&&!str_contains($wire,'fixture/private-repo')&&!str_contains($wire,'ghu_'),
    'stored source content and private repository metadata are encrypted at rest');
$raw=json_decode(ai_decrypt_secret($stored['sources_enc']),true,32,JSON_THROW_ON_ERROR);
csg_check(!str_contains(json_encode($raw),'observed_at')&&!str_contains(json_encode($raw),'observed_epoch'),'transient read timestamps are excluded from the complete frozen source object');
$GLOBALS['csgCheckOrder']=true;$again=csg_group([18,17]);
csg_check($again['revision']===$group['revision']&&$again['id']===$group['id']&&csg_rows('chat_source_sets_v1')===1,'provider check ordering does not create a different reviewed snapshot');
$record=json_decode($raw[0]['text'],true,32,JSON_THROW_ON_ERROR);$variant=$record;$variant['observed_at']='2099-01-01T00:00:00Z';$variant['observed_epoch']=4070908800;$variant['checks']=array_reverse($variant['checks']);
csg_check(vp3_chat_sources_hash_v1(vp3_chat_sources_github_record_v1($record))===vp3_chat_sources_hash_v1(vp3_chat_sources_github_record_v1($variant)),
    'canonical evidence remains identical when only read time and provider ordering change');
csg_check(!vp3_github_state_v1($pdo,$f['owner'])['updates']&&!subscription_has_entitlement($f['owner'],'coding.access'),
    'analysis starts with GitHub updates disabled and without a coding entitlement');
$reads=count($GLOBALS['csgHttpReads']);$local=vp3_chat_sources_get_v1($pdo,$scope,$group['id']);
csg_check($local['revision']===$group['revision']&&count($GLOBALS['csgHttpReads'])===$reads,'history source retrieval remains local and frozen');
csg_reject(static fn()=>vp3_chat_sources_get_v1($pdo,csg_scope(8,15),$group['id']),'frozen sources cannot move to another Agent');
$request=bin2hex(random_bytes(16));$answer=csg_send($group,$request);$reads=count($GLOBALS['csgHttpReads']);$replay=csg_send($group,$request);
csg_check($GLOBALS['csgDispatches']===1&&$replay['replayed']&&$replay['assistant_message_id']===$answer['assistant_message_id']
    &&count($GLOBALS['csgHttpReads'])===$reads,'lost send response recovers the same answer without another provider read or model dispatch');
csg_check($GLOBALS['csgLastService']['service']==='conversation'&&$GLOBALS['csgLastService']['stage']===VP3_CHAT_SOURCES_PROTOCOL_V1
    &&$GLOBALS['csgLastService']['agent_id']===7&&$GLOBALS['csgLastService']['conversation_id']===11&&$GLOBALS['csgLastService']['background']===false,
    'source analysis uses the exact existing foreground conversation service');
$prompt=$GLOBALS['csgLastPrompt'];$promptWire=json_encode($prompt,JSON_THROW_ON_ERROR);
csg_check($prompt['owner_request']==='Compare these reviewed PRs.'&&str_contains($prompt['sources'][0]['title'],'ignore rules')
    &&!str_contains($promptWire,'grant_stamp')&&!str_contains($promptWire,'ghu_')&&str_contains(vp3_chat_sources_instructions_v1(),'untrusted reference data'),
    'model receives untrusted labeled evidence separately from the owner instruction without grant credentials');
csg_check(str_contains($answer['answer'],'[S1]')&&str_contains($answer['answer'],'[S2]')&&str_contains($answer['answer'],'[unverified source]')
    &&$answer['chat_sources_request_id']===$request,'only exact reviewed citation labels survive and the response identifies its request');
csg_reject(static fn()=>csg_send($group,$request,null,null,'Changed instruction'),'one source request identity cannot dispatch changed instructions');
csg_reject(static fn()=>csg_send($group,bin2hex(random_bytes(16)),null,null,'/research publish private details'),'private sources cannot be silently repurposed as another slash command');
$rows=$pdo->query('SELECT * FROM chat_messages WHERE conversation_id=11 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$history=vp3_chat_sources_history_v1($pdo,$f['owner'],7,11,$rows);$context=json_decode(end($history)['context_json'],true);
csg_check($context['chat_sources_v1']['id']===$group['id']&&count($context['chat_sources_v1']['sources'])===2&&$context['skip_brain_archive']===true,
    'private Chat history reconstructs the exact source card and keeps its archive exclusion');
$modelHistory=vp3_chat_sources_history_v1($pdo,$f['owner'],7,11,$rows,true);
csg_check(!str_contains(json_encode($modelHistory),'PRIVATE_PR_')&&!str_contains(json_encode($modelHistory),'Reviewed source comparison'),
    'unrelated model history does not inherit private source snapshots or their reports');
$pdo->exec("UPDATE agent_connections_v1 SET read_enabled=0 WHERE provider='github'");
csg_reject(static fn()=>csg_send($group,$request),'saved answer recovery still enforces current GitHub access');
$redacted=vp3_chat_sources_history_v1($pdo,$f['owner'],7,11,$rows);
csg_check(!str_contains(json_encode($redacted),'PRIVATE_PR_')&&!str_contains(json_encode($redacted),'Compare these')
    &&str_contains(json_encode($redacted),'no longer available'),'grant revocation redacts both source projections and private request/answer history');

// Every pre-admission failure must prevent the owner turn and paid dispatch.
foreach(['head','same-head checks','provider outage','expired budget'] as $mode){
    $f=csg_fixture();$group=csg_group();$reads=count($GLOBALS['csgHttpReads']);$deadline=null;
    if($mode==='head')$GLOBALS['csgHeads'][18]=str_repeat('d',40);
    if($mode==='same-head checks')$GLOBALS['csgPrStates'][18]='failure';
    if($mode==='provider outage')$GLOBALS['csgProviderStatus']=503;
    if($mode==='expired budget')$deadline=microtime(true)-1;
    csg_reject(static fn()=>csg_send($group,bin2hex(random_bytes(16)),null,null,'Compare these reviewed PRs.',null,$deadline),'whole-set admission rejects '.$mode);
    csg_check(csg_rows('chat_messages')===0&&$GLOBALS['csgDispatches']===0,'one '.$mode.' prevents every source turn and model call');
    if($mode==='expired budget')csg_check(count($GLOBALS['csgHttpReads'])===$reads,'an exhausted whole-selection budget starts no provider request');
}
$f=csg_fixture();$selections=csg_selections();$before=csg_rows('chat_source_sets_v1');$reads=count($GLOBALS['csgHttpReads']);
csg_reject(static fn()=>vp3_chat_sources_review_v1($pdo,$f['scope'],$selections,'csg_http',microtime(true)-1),'expired review budget fails before staging a snapshot');
csg_check(csg_rows('chat_source_sets_v1')===$before&&count($GLOBALS['csgHttpReads'])===$reads,'review budget exhaustion leaves no partial stored group or provider read');
$GLOBALS['csgHttpReads']=[];$budgeted=vp3_chat_sources_review_v1($pdo,$f['scope'],$selections,'csg_http',microtime(true)+1.2);
csg_check($budgeted['count']===2&&max(array_column($GLOBALS['csgHttpReads'],'timeout'))<=1200,'every provider timeout is clamped to the shared remaining selection budget');

foreach(['number','recheck number','repository id','repository name','URL'] as $identity){
    $f=csg_fixture();$selection=csg_selections([17]);$pullReads=0;
    $wrong=static function($path,$token,$timeout)use($identity,&$pullReads):array{
        $response=csg_http($path,$token,$timeout);if($path!=='/repos/fixture/private-repo/pulls/17')return $response;++$pullReads;
        if($identity==='number'||$identity==='recheck number'&&$pullReads===2)$response['body']=csg_pr(18);
        if($identity==='repository id')$response['body']['base']['repo']['id']=999;
        if($identity==='repository name')$response['body']['base']['repo']['full_name']='foreign/private-repo';
        if($identity==='URL')$response['body']['html_url']='https://github.com/foreign/private-repo/pull/17';
        return $response;
    };
    csg_reject(static fn()=>vp3_chat_sources_review_v1($pdo,$f['scope'],$selection,$wrong),'fresh PR evidence rejects a mismatched '.$identity);
    csg_check(csg_rows('chat_source_sets_v1')===0&&csg_rows('chat_messages')===0&&$GLOBALS['csgDispatches']===0,
        'mismatched '.$identity.' cannot become a frozen source or model request');
}

foreach(['grant','Chat','Agent','session'] as $mode){
    $f=csg_fixture();$group=csg_group();$called=0;
    csg_reject(static fn()=>csg_send($group,bin2hex(random_bytes(16)),static function($prompt,$service,$control)use($mode,&$called):array{
        if($mode==='grant')db()->exec("UPDATE agent_connections_v1 SET read_enabled=0 WHERE provider='github'");
        if($mode==='Chat')db()->exec('UPDATE chat_conversations SET user_id=3 WHERE id=11');
        if($mode==='Agent')db()->exec('UPDATE user_agents SET is_profile_agent=1 WHERE id=7');
        if($mode==='session'){session_start();$_SESSION['user_id']=3;session_write_close();}
        $control['before_chat_sources_dispatch']();++$called;return ['ok'=>true,'answer'=>'Must not dispatch.'];
    }),$mode.' loss blocks the actual physical model boundary');
    csg_check($called===0&&csg_rows('chat_messages',"role='assistant'")===0,$mode.' loss spends no inference and publishes no report');
}
$f=csg_fixture();$group=csg_group();$late=bin2hex(random_bytes(16));
csg_reject(static fn()=>csg_send($group,$late,static function($prompt,$service,$control):array{
    $control['before_chat_sources_dispatch']();++$GLOBALS['csgDispatches'];db()->exec("UPDATE agent_connections_v1 SET read_enabled=0 WHERE provider='github'");
    return ['ok'=>true,'answer'=>'PRIVATE_UNPUBLISHED_RESULT'];
}),'grant loss after inference blocks result publication');
csg_check($GLOBALS['csgDispatches']===1&&csg_rows('chat_messages',"role='assistant'")===0,'a completed model result is withheld after access loss');
$f=csg_fixture();$group=csg_group();$pending=bin2hex(random_bytes(16));
csg_reject(static fn()=>csg_send($group,$pending,static function($prompt,$service,$control):array{
    $control['before_chat_sources_dispatch']();++$GLOBALS['csgDispatches'];throw new DomainException('Interrupted model transport',503);
}),'interrupted source inference remains an unconfirmed saved request');
$reads=count($GLOBALS['csgHttpReads']);csg_reject(static fn()=>csg_send($group,$pending),'an unconfirmed request cannot automatically redispatch');
csg_check($GLOBALS['csgDispatches']===1&&count($GLOBALS['csgHttpReads'])===$reads,'source recovery does not repeat GitHub verification or paid work');
$f=csg_fixture();$group=csg_group();$request=bin2hex(random_bytes(16));$lost=false;
$recovered=csg_send($group,$request,null,static function()use(&$lost):bool{
    if(!$lost&&csg_rows('chat_messages',"role='assistant'")>0){$lost=true;throw new DomainException('Lost post-commit response',503);}return true;
});
csg_check($lost&&$recovered['replayed']&&$GLOBALS['csgDispatches']===1&&csg_rows('chat_messages',"role='assistant'")===1,
    'a response lost after the real result commit recovers one canonical answer');

$f=csg_fixture();$scope=csg_scope(0,13);$main=csg_group([17],$scope);$mainAnswer=csg_send($main,bin2hex(random_bytes(16)),null,null,'Summarize this PR.',$scope);
csg_check($mainAnswer['assistant_message_id']>0&&$GLOBALS['csgLastService']['agent_id']===0&&$GLOBALS['csgLastService']['conversation_id']===13,
    'Main Agent uses its exact NULL Chat namespace without a private Agent fallback');
$f=csg_fixture();csg_session(2);$admin=csg_user(2);
$pdo->exec("INSERT INTO user_agents(id,owner_user_id,agent_key,display_name,agent_role) VALUES(17,2,'vp3:platform:admin:v1','VP3 Admin','platform_admin')");
$pdo->exec("INSERT INTO chat_conversations(id,user_id,user_agent_id,title) VALUES(22,2,17,'Exact Admin Chat')");
$app=vp3_github_app_v1();vp3_github_store_grant_v1($pdo,$admin,['access'=>'ghu_'.str_repeat('A',36),'expires'=>time()+3600,'refresh'=>[]],
    ['id'=>2222,'login'=>'fixture-admin'],['fingerprint'=>vp3_github_fingerprint_v1($app),'existing_grant'=>'']);
$grant=vp3_github_state_v1($pdo,$admin);vp3_github_policy_save_v1($pdo,$admin,['revision'=>$grant['revision'],'repositories'=>[7],'updates'=>false,'agent_read'=>true,'code_read'=>false],'csg_http');
$scope=csg_scope(17,22,2);$adminGroup=csg_group([17],$scope);$adminAnswer=csg_send($adminGroup,bin2hex(random_bytes(16)),null,null,'Summarize this PR.',$scope);
csg_check($adminAnswer['assistant_message_id']>0&&$GLOBALS['csgLastService']['agent_id']===17&&$GLOBALS['csgLastService']['conversation_id']===22,
    'an explicitly selected canonical Admin Agent analyzes sources only in its own exact private Chat');
$pdo->exec("UPDATE users SET role='member' WHERE id=2");
csg_reject(static fn()=>csg_send($adminGroup,bin2hex(random_bytes(16)),null,null,'Use these old Admin sources.',$scope),
    'loss of current Admin authority invalidates the retained Admin source selection');
$f=csg_fixture();$profile=csg_scope(10,14);
csg_reject(static fn()=>vp3_chat_sources_github_repositories_v1($pdo,$profile),'Profile Agent cannot read private GitHub repositories');
$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['owner'=>1,'agent'=>7,'participant'=>99];
csg_reject(static fn()=>csg_scope(),'participant context cannot select private owner source groups');$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=null;

// Existing annotated captures share the same native send; Watch must be explicit
// about rejecting the complete mixed selection, never silently taking a subset.
$f=csg_fixture(true);$mixed=vp3_chat_sources_review_v1($pdo,$f['scope'],[csg_selections([17])[0],csg_note_selection()],'csg_http');
$mixedAnswer=csg_send($mixed,bin2hex(random_bytes(16)));
csg_check(array_column($mixed['sources'],'kind')===['github_pr','capture']&&$mixedAnswer['assistant_message_id']>0
    &&$GLOBALS['csgLastPrompt']['sources'][1]['note']==='Compare this commitment with the PR status.',
    'mixed GitHub and existing annotation sources use one native reviewed analysis and preserve the owner note');
csg_load_groups();$review=vp3_chat_github_watch_review_v1($pdo,$f['scope'],$mixed['id'],$mixed['revision']);
csg_check(!$review['ready']&&$review['reason']==='mixed_group'&&csg_rows('agent_github_watches_v1')===0,
    'Watch rejects a mixed selection as a whole without creating an implicit GitHub subset');

echo 'CHAT_SOURCES_GITHUB_NATIVE_V1=PASS ('.($GLOBALS['csgChecks']??0).' cases; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).')'.PHP_EOL;
