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

echo 'CHAT_GITHUB_WATCH_SERVICE_V1=PASS ('.($GLOBALS['csgChecks']??0).' cases; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).')'.PHP_EOL;
