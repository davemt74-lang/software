<?php
declare(strict_types=1);

// Disposable local SQL fixtures. No credentials, provider or model request.
if(PHP_SAPI!=='cli')exit(64);
require __DIR__.'/fixtures/github-repair-native-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-delivery-v5.php';
require_once dirname(__DIR__).'/includes/agent-review-peers-v8.php';

$f=gr_fixture();$pdo=$f['pdo'];$scope=$f['scope'];$watch=$f['watch'];
$review=vp3_github_repair_review_v1($pdo,$scope,$watch['id']);
$assigned=vp3_github_repair_assign_v1($pdo,$scope,$watch['id'],$review['review_revision'],'gr_http');
$read=static function()use($pdo,$scope):array{
    $before=count($GLOBALS['csgHttpReads']);
    [$coding,$pins]=vp3_delivery_repair_page_v12($pdo,$scope,0);
    [$github,$checks]=vp3_delivery_github_v5($pdo,$scope,0);
    csg_check($coding==='ready'&&count($pins)===1&&$github==='ready'&&count($checks)===1
        &&count($GLOBALS['csgHttpReads'])===$before,'Independent SQL reads, no provider traffic');
    return [reset($pins),reset($checks)];
};
[$pin,$source]=$read();
csg_check(vp3_peer_relation_v8('coding','github',$pin,$source)==='related'
    &&!isset($pin['reproduced'])&&!str_contains(json_encode([$source,$pin]),'PRIVATE_'),
    'Current queue pin establishes context only and no logs are disclosed');
csg_check(!vp3_delivery_repair_page_v12($pdo,['conversation_id'=>12]+$scope,0)[1],'No receipt in a different private Chat');
$GLOBALS['csgHeads'][17]=str_repeat('9',40);
$pdo->exec("UPDATE agent_github_watches_v1 SET next_due_epoch=0");
vp3_github_watch_tick_v1($pdo,null,'gr_http');
[, $checks]=vp3_delivery_github_v5($pdo,$scope,0);$source=reset($checks);
csg_check(vp3_peer_relation_v8('coding','github',$pin,$source)==='different_build','A changed head invalidates the exact pinned build');
csg_check(!vp3_delivery_repair_page_v12($pdo,$scope,0)[1],'Retired assignment cannot support a stale observation');
echo "PEER_REPAIR_V12=PASS\n";
