<?php
declare(strict_types=1);

if(!isset($GLOBALS['musicPerformanceNativeDatabase']))require __DIR__.'/fixtures/initiative-scope-v1.php';
require_once __DIR__.'/fixtures/music-performance-v1.php';
// Infrastructure entitlement adapters only; canonical membership and report readers remain real.
if(!function_exists('music_workspace_enabled_v320')){function music_workspace_enabled_v320(?array $user=null): bool{return !empty($user['is_active'])&&empty($GLOBALS['performancePluginDisabled']);}}
if(!function_exists('user_has_role')){function user_has_role(string $role,?array $user=null): bool{return ($user['role']??'member')===$role;}}
$GLOBALS['config']=['site'=>['base_url'=>'https://vp3.example.test','base_path'=>'']];
$performanceChecks=0;
function performance_check(bool $ok,string $label): void{if(!$ok)throw new RuntimeException('FAIL '.$label);++$GLOBALS['performanceChecks'];echo 'PASS '.$label.PHP_EOL;}
function performance_denied(callable $call,array $codes,string $label): void{
    try{$call();}catch(RuntimeException $error){performance_check(in_array((int)$error->getCode(),$codes,true),$label.' ('.$error->getCode().')');return;}
    throw new RuntimeException('FAIL '.$label.' accepted the request');
}
function performance_uuid(): string{return music_song_metadata_v1_uuid();}
$seed=music_performance_fixture_v1($pdo);$user=$seed['user'];$now=$seed['now_ms'];
$request=['view'=>'dated','selectors'=>['workspace_id'=>330,'period'=>'30d','timezone'=>'UTC','channel'=>'all','traffic'=>'audience']];
$context=['kind'=>'api','request_id'=>performance_uuid(),'requested_conversation_id'=>170,'now_ms'=>$now];
$report=vp3_music_performance_report_v1($pdo,$user,17,170,$request,$context);$p=$report['performance'];
performance_check(vp3_music_performance_ready_v1($pdo),'explicit installer makes performance ready');
vp3_music_performance_schema_v1($pdo);performance_check((int)$pdo->query('SELECT COUNT(*) FROM music_performance_snapshots_v1')->fetchColumn()===1,'installer is idempotent');
performance_check($p['summary']['qualified_plays']===3&&$p['summary']['starts']===3&&$p['summary']['listening_ms']===45000,'canonical native/provider metrics are retained');
performance_check($p['summary']['completion_percent']===50.0&&$p['summary']['completion_known_plays']===2,'completion uses known-duration starts');
performance_check($p['comparison']['summary']['qualified_plays']===0&&$p['comparison']['summary']['listening_ms']===5000,'previous equal-calendar period reads actual prior evidence');
performance_check($p['comparison']['deltas']['qualified_plays']['absolute']===3&&$p['comparison']['deltas']['qualified_plays']['relative_percent']===null,'zero baseline has an absolute delta without invented percent');
performance_check($p['comparison']['deltas']['completion_percent']['percentage_points']===50.0,'completion delta uses percentage points');
performance_check($p['comparison']['status']==='limited'&&count($p['comparison']['notes'])>=2,'partial current day and unknown durations remain visible');
performance_check($p['ranking']['metric']==='listening_ms'&&$p['ranking']['items'][0]['catalog_track_id']===331,'dated ranking follows accepted listening order');
performance_check($p['source_activity']['pages']['pagination']['total']===2,'source-page activity preserves canonical pagination');
$wire=json_encode($p,JSON_THROW_ON_ERROR);foreach(['PRIVATE RIGHTS','private@example.test','PRIVATE-QUERY','listener_hash','session_token','review_nonce'] as $secret)performance_check(!str_contains($wire,$secret),'public projection excludes '.$secret);
performance_check(count($p['observations'])>=4&&$p['recommendation']['action']['type']==='open_report','observations provide an exact next action');
performance_check(!str_contains(implode(' ',array_column($p['observations'],'text')),'caused by'),'deterministic observations do not invent a causal explanation');
$parsed=vp3_music_performance_destination_parse_v1((string)parse_url($p['actions'][0]['url'],PHP_URL_QUERY));
performance_check($parsed['view']==='dated'&&$parsed['workspace_id']===330&&$parsed['input']['period']==='custom'&&$parsed['input']['offset']===0&&$parsed['input']['limit']===20,'native destination preserves exact workspace/dates and initial page');
performance_check($parsed['input']['start_date']===$p['selectors']['start_date']&&$parsed['input']['end_date']===$p['selectors']['end_date'],'destination keeps absolute dates');
$proof=$report['music_performance_review_v1'];
performance_check(is_string($proof['generation'])&&$proof['result_hash']===$p['result_hash'],'live report carries scoped original display acknowledgment');
$read=vp3_music_performance_read_v1($pdo,$user,17,171,$p['reference'],$p['result_hash']);
performance_check($read['conversation_id']===171&&$read['origin']['conversation_id']===170&&!isset($read['music_performance_review_v1']),'authorized rediscovery preserves origin without creating proof');
performance_check(vp3_music_performance_latest_reviewed_v1($pdo,$user,17,170)===null,'unseen report is not marked reviewed');
$counts=(int)$pdo->query('SELECT COUNT(*) FROM music_performance_snapshots_v1')->fetchColumn();
$pdo->exec('UPDATE music_listening_sessions_v1 SET accepted_played_ms=0 WHERE session_id=3301');
$retry=vp3_music_performance_report_v1($pdo,$user,17,170,$request,$context);
performance_check($retry['replayed']&&$retry['performance']['summary']===$p['summary']&&$retry['performance']['reference']===$p['reference'],'exact retry preserves original snapshot after live evidence changes');
performance_check($retry['music_performance_review_v1']===$proof&&(int)$pdo->query('SELECT COUNT(*) FROM music_performance_snapshots_v1')->fetchColumn()===$counts,'retry keeps original proof and one snapshot');
performance_denied(static fn()=>vp3_music_performance_report_v1($pdo,$user,17,170,['view'=>'totals','selectors'=>['workspace_id'=>330]],$context),[409],'request UUID cannot change report input');
$ack=vp3_music_performance_review_v1($pdo,$user,17,170,$p['reference'],$p['result_hash'],$proof['token'],$proof['generation']);
performance_check(!$ack['replayed']&&is_string($ack['reviewed_at']),'valid live display marks report reviewed once');
$again=vp3_music_performance_review_v1($pdo,$user,17,170,$p['reference'],$p['result_hash'],$proof['token'],$proof['generation']);
performance_check($again['replayed']&&$again['reviewed_at']===$ack['reviewed_at'],'acknowledgment retry keeps original review time');
$latest=vp3_music_performance_latest_reviewed_v1($pdo,$user,17,171);
performance_check($latest['reference']===$p['reference']&&!isset($latest['music_performance_review_v1']),'Top of Mind uses the current authorized reviewed snapshot');
$second=vp3_music_performance_report_v1($pdo,$user,17,170,$request,array_replace($context,['request_id'=>performance_uuid()]));$s=$second['performance'];$sp=$second['music_performance_review_v1'];
performance_check($s['summary']['qualified_plays']===2&&$s['reference']!==$p['reference'],'explicit refresh produces new current evidence');
vp3_music_performance_review_v1($pdo,$user,17,170,$s['reference'],$s['result_hash'],$sp['token'],$sp['generation']);
vp3_music_performance_review_v1($pdo,$user,17,170,$p['reference'],$p['result_hash'],$proof['token'],$proof['generation']);
performance_check(vp3_music_performance_latest_reviewed_v1($pdo,$user,17,170)['reference']===$s['reference'],'late older acknowledgment cannot displace a newer generation');
performance_denied(static fn()=>vp3_music_performance_review_v1($pdo,$user,17,170,$s['reference'],$s['result_hash'],$proof['token'],$sp['generation']),[409],'another report token cannot mark this report reviewed');
$totals=vp3_music_performance_report_v1($pdo,$user,17,170,['view'=>'totals','selectors'=>['workspace_id'=>330,'channel'=>'all','traffic'=>'audience']],array_replace($context,['request_id'=>performance_uuid()]))['performance'];
performance_check($totals['comparison']===null&&$totals['source_activity']===null&&$totals['history']['complete_lifetime']===false,'all-retained totals have honest history and no invented dated pages');
performance_check($totals['ranking']['metric']==='qualified_plays'&&$totals['selectors']===['channel'=>'all','traffic'=>'audience','workspace_id'=>330],'totals selection and ranking remain separate');
$tp=vp3_music_performance_destination_parse_v1((string)parse_url($totals['actions'][0]['url'],PHP_URL_QUERY));
performance_check($tp['input']['scope']==='workspace'&&$tp['input']['group']==='tracks'&&$tp['input']['limit']===20,'totals destination never broadens to platform scope');
performance_denied(static fn()=>vp3_music_performance_normalize_v1(['view'=>'totals','selectors'=>['workspace_id'=>330,'period'=>'30d']],$now),[422],'totals refuses discarded dated selectors');
performance_denied(static fn()=>vp3_music_performance_read_v1($pdo,$user,18,180,$p['reference'],$p['result_hash']),[404],'other Agent cannot read the snapshot');
performance_denied(static fn()=>vp3_music_performance_read_v1($pdo,$user,17,180,$p['reference'],$p['result_hash']),[403],'destination must be a private Chat of this Agent');
performance_denied(static fn()=>vp3_music_performance_read_v1($pdo,$user,17,170,$p['reference'],str_repeat('0',64)),[409],'result hash binds immutable evidence');
$GLOBALS['performancePluginDisabled']=true;
performance_denied(static fn()=>vp3_music_performance_read_v1($pdo,$user,17,170,$p['reference'],$p['result_hash']),[403],'current workspace enablement is required on reopen');
performance_check(vp3_music_performance_latest_reviewed_v1($pdo,$user,17,170)===null,'revoked report is cleared from Last report');
$GLOBALS['performancePluginDisabled']=false;
$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');
performance_denied(static fn()=>vp3_music_performance_read_v1($pdo,$user,17,170,$p['reference'],$p['result_hash']),[403],'stale captured user cannot bypass current account status');
$pdo->exec('UPDATE users SET is_active=1 WHERE id=1');
$before=$pdo->query('SELECT result_json FROM music_performance_snapshots_v1 WHERE id='.$pdo->quote($p['reference']['id']))->fetchColumn();
$pdo->prepare('UPDATE music_performance_snapshots_v1 SET result_json=? WHERE id=?')->execute(['{}',$p['reference']['id']]);
performance_denied(static fn()=>vp3_music_performance_read_v1($pdo,$user,17,170,$p['reference'],$p['result_hash']),[409],'changed saved evidence cannot be relabeled ready');
$pdo->prepare('UPDATE music_performance_snapshots_v1 SET result_json=? WHERE id=?')->execute([$before,$p['reference']['id']]);
foreach(['workspace=330&music_report=dated&music_report=totals','workspace=330&music_report=totals&start_date=2026-01-01','workspace=330&music_report=totals&scope=platform','workspace=330&music_report=totals&workspace=331','workspace=330&music_report=bogus','music_report=totals','workspace=330&music_report%5B%5D=totals','workspace=330&Music_Report=totals','workspace=330&timezone%5Bbad%5D=UTC'] as $query)
    performance_denied(static fn()=>vp3_music_performance_destination_parse_v1($query),[422],'malformed exact destination rejects '.$query);
performance_check(vp3_music_performance_destination_parse_v1('workspace=330')===null,'ordinary workspace links retain ordinary navigation');
foreach([
    ['America/New_York','2026-03-08','2026-03-14','2026-03-01','2026-03-07'],
    ['America/Phoenix','2024-03-01','2024-03-01','2024-02-29','2024-02-29'],
    ['UTC','2026-11-01','2026-11-30','2026-10-02','2026-10-31'],
] as [$zone,$start,$end,$priorStart,$priorEnd]){
    $clock=(new DateTimeImmutable('2026-12-02T18:00:00Z'))->getTimestamp()*1000;
    $normalized=vp3_music_performance_normalize_v1(['view'=>'dated','selectors'=>['workspace_id'=>330,'period'=>'custom','start_date'=>$start,'end_date'=>$end,'timezone'=>$zone]],$clock);
    $previous=vp3_music_performance_previous_v1($normalized['filters'],$clock);
    performance_check($previous['start_date']===$priorStart&&$previous['end_date']===$priorEnd&&$previous['timezone']===$zone,'calendar-correct prior period for '.$zone.' '.$start);
}
$thirdContext=array_replace($context,['request_id'=>performance_uuid()]);
$third=vp3_music_performance_report_v1($pdo,$user,17,170,$request,$thirdContext);$t=$third['performance'];$tp=$third['music_performance_review_v1'];
$pdo->prepare('UPDATE music_performance_snapshots_v1 SET review_expires_at=? WHERE id=?')->execute([time()-1,$t['reference']['id']]);
performance_denied(static fn()=>vp3_music_performance_review_v1($pdo,$user,17,170,$t['reference'],$t['result_hash'],$tp['token'],$tp['generation']),[410],'expired display proof cannot create a new reviewed result');
performance_check(!isset(vp3_music_performance_report_v1($pdo,$user,17,170,$request,$thirdContext)['music_performance_review_v1']),'expired original proof is not recreated on exact retry');
$legacyRequest=['view'=>'dated','selectors'=>['workspace_id'=>330,'period'=>'30d','timezone'=>'UTC','channel'=>'legacy','traffic'=>'all']];
$legacy=vp3_music_performance_report_v1($pdo,$user,17,170,$legacyRequest,array_replace($context,['request_id'=>performance_uuid()]))['performance'];
performance_check($legacy['summary']['legacy_sessions']===1&&$legacy['summary']['legacy_listening_ms']===12000&&$legacy['summary']['qualified_plays']===0,'legacy-only selection preserves separate historical evidence');
performance_check($legacy['availability']['native']==='available'&&!vp3_music_performance_measured_v1($legacy['availability'],$legacy['selectors']),'measured selection is not inferred from unselected schema availability');
performance_check(!array_intersect(array_column($legacy['observations'],'kind'),['qualified_change','completion_change','leading_track','leading_page'])&&$legacy['recommendation']['kind']==='review_coverage','legacy-only report does not invent measured changes or a leading measured song');
performance_check($legacy['comparison']['status']==='limited'&&str_contains(implode(' ',$legacy['comparison']['notes']),'comparisons are unavailable'),'legacy comparison explicitly discloses unavailable measured evidence');
$siteRequest=$request;$siteRequest['selectors']['site_id']=$seed['site_id'];
$site=vp3_music_performance_report_v1($pdo,$user,17,170,$siteRequest,array_replace($context,['request_id'=>performance_uuid()]))['performance'];
performance_check($site['summary']['qualified_plays']===1&&$site['summary']['listening_ms']===10000&&$site['comparison']['summary']['starts']===0,'site filter is matched in current and previous real aggregates');
performance_check($site['source_activity']['pages']['pagination']['total']===1&&$site['selectors']['site_id']===$seed['site_id'],'site filter does not include unrelated native playback pages');
performance_check(!vp3_music_performance_measured_v1(['native'=>'available','provider'=>'unavailable'],['channel'=>'all','site_id'=>$seed['site_id']]),'unavailable selected provider cannot borrow native measurement availability');
performance_check(vp3_music_performance_missing_sources_v1(['native'=>'available','provider'=>'unavailable','delivery'=>'unavailable'],['channel'=>'native','traffic'=>'audience'])===[],'unselected provider gaps do not mislabel a native-only comparison');
$emptyRequest=['view'=>'dated','selectors'=>['workspace_id'=>330,'period'=>'custom','start_date'=>'2020-01-01','end_date'=>'2020-01-01','timezone'=>'UTC','channel'=>'all','traffic'=>'audience']];
$empty=vp3_music_performance_report_v1($pdo,$user,17,170,$emptyRequest,array_replace($context,['request_id'=>performance_uuid()]))['performance'];
performance_check($empty['summary']['starts']===0&&$empty['summary']['completion_percent']===null&&$empty['recommendation']['kind']==='collect_evidence','empty measured cohorts stay unknown for completion and suggest collecting evidence');
$pdo->exec("UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=330; INSERT INTO artist_team_members(artist_user_id,member_user_id,team_role) VALUES(2,1,'manager')");
performance_denied(static fn()=>vp3_music_performance_read_v1($pdo,$user,17,170,$p['reference'],$p['result_hash']),[403],'ownership transfer cannot relabel an older owner-bound snapshot');
$managed=vp3_music_performance_report_v1($pdo,$user,17,170,$request,array_replace($context,['request_id'=>performance_uuid()]))['performance'];
performance_check($managed['workspace']['id']===330,'current workspace manager can explicitly capture fresh aggregate artist evidence');
$pdo->exec("UPDATE artist_team_members SET team_role='producer' WHERE artist_user_id=2 AND member_user_id=1");
performance_denied(static fn()=>vp3_music_performance_read_v1($pdo,$user,17,170,$managed['reference'],$managed['result_hash']),[403],'producer access does not substitute for workspace track management');
$pdo->exec('DELETE FROM artist_team_members WHERE artist_user_id=2 AND member_user_id=1; UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330');
require_once dirname(__DIR__).'/includes/participant-updates-v1.php';
$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['owner'=>1,'agent'=>17,'participant'=>1];
performance_denied(static fn()=>vp3_music_performance_read_v1($pdo,$user,17,170,$p['reference'],$p['result_hash']),[403],'participant observation cannot grant access to private artist reports');
unset($GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']);
$system=vp3_music_performance_report_v1($pdo,$user,0,142,$request,['kind'=>'api','request_id'=>performance_uuid(),'requested_conversation_id'=>142,'now_ms'=>$now])['performance'];
performance_check($system['agent_id']===0&&$system['conversation_id']===142,'System Agent has its own authorized private report scope');
performance_denied(static fn()=>vp3_music_performance_read_v1($pdo,$user,17,170,$system['reference'],$system['result_hash']),[404],'System Agent snapshots cannot be borrowed by a named Agent');
echo 'MUSIC_PERFORMANCE_V1=PASS '.$performanceChecks.' checks'.PHP_EOL;
