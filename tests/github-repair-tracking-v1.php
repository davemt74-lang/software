<?php
declare(strict_types=1);
require __DIR__.'/fixtures/github-repair-native-v1.php';
function gr_count(string $table):int{return (int)db()->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();}

function gr_candidate():array
{
    $f=gr_fixture();$pdo=$f['pdo'];$scope=$f['scope'];
    $review=vp3_github_repair_review_v1($pdo,$scope,$f['watch']['id']);
    $repair=vp3_github_repair_assign_v1($pdo,$scope,$f['watch']['id'],$review['review_revision'],'gr_http');
    $job=vp3_dev_claim_v1($pdo,'gr_http');$head=str_repeat('e',40);
    vp3_dev_finish_v1($pdo,$repair['id'],$job['lease'],['head_sha'=>$head,'artifact_sha'=>str_repeat('f',64),
        'preview_url'=>vp3_dev_preview_origin_v1().'/revisions/'.$head.'/','summary'=>'Fixture repair verified.',
        'checks'=>['Assigned failure reproduced.','Affected regression passed.'],'bundle_sha'=>str_repeat('8',64)],'gr_http');
    return $f+['assignment_id'=>$repair['id'],'head'=>$head];
}
function gr_published():array
{
    $f=gr_candidate();$pdo=$f['pdo'];$scope=$f['scope'];$id=$f['assignment_id'];putenv('VP3_AGENT_DEVELOPMENT_GITHUB_PUBLICATION=1');
    $review=vp3_github_repair_publication_review_v1($pdo,$scope,$id);
    vp3_github_repair_publication_approve_v1($pdo,$scope,$id,$review['review_revision'],'gr_http');
    $job=vp3_github_repair_publication_claim_v1($pdo,'gr_http');
    $GLOBALS['csgHeads'][99]=$f['head'];$GLOBALS['csgPrStates'][99]='passed';
    $GLOBALS['grPublishedPr']=['number'=>99,'head'=>['sha'=>$f['head'],'ref'=>'vp3-repair/'.$id,'repo'=>['id'=>7]],
        'base'=>['ref'=>'feature/17','repo'=>['id'=>7]],'user'=>['id'=>1234],'state'=>'open','merged'=>false,'merged_at'=>null];
    vp3_github_repair_publication_finish_v1($pdo,$id,$job['lease'],99,'gr_http');
    return $f;
}
function gr_poll(array $f,string $watchId,int $now):void
{
    $pdo=$f['pdo'];$pdo->prepare('UPDATE agent_github_watches_v1 SET next_due_epoch=CASE WHEN id=? THEN 0 ELSE ? END,retry_until=0')->execute([$watchId,$now+1000]);
    $tick=vp3_github_watch_tick_v1($pdo,$now,'gr_http');
    csg_check($tick['updated']===1&&$tick['errors']===0,'canonical repair/source observation verifies without another worker or model');
}

$f=gr_published();$pdo=$f['pdo'];$scope=$f['scope'];$id=$f['assignment_id'];$row=vp3_github_repair_row_v1($pdo,1,$id);$now=time();
csg_check($row['repair_watch_id']!==''&&gr_count('agent_github_watches_v1')===2,'verified publication creates one canonical watch for the exact repair PR');
csg_check(vp3_chat_github_watch_bound_v1($pdo,1,$row['repair_watch_id'])&&vp3_chat_github_watch_bound_v1($pdo,1,null,7,99),'repair milestones remain bound to the original card instead of a new Chat bubble');
$group=vp3_chat_github_watch_group_v1($pdo,$scope,$f['group']['id']);
csg_check($group['members'][0]['repair']['id']===$id&&$group['message_id']===$f['group']['message_id'],'the exact assignment is projected into its existing original Chat card');
csg_check(vp3_github_repair_for_watch_v1($pdo,csg_scope(7,12),$f['watch']['id'])===null,'a different private conversation cannot inherit repair progress');
$feed=vp3_coordination_github_sources_v1($pdo,$scope,null,new DateTimeImmutable());
csg_check(count(array_filter($feed['items'],static fn($item)=>$item['title']==='Repair for PR #17'))===1,'OB1 and Top of Mind receive one current original-Chat repair progress source');
$other=vp3_coordination_github_sources_v1($pdo,csg_scope(7,12),null,new DateTimeImmutable());
csg_check(!array_filter($other['items'],static fn($item)=>str_starts_with($item['title'],'Repair for')),'repair progress is excluded from an unrelated Chat coordination feed');

gr_poll($f,$row['repair_watch_id'],$now+1);
csg_check(vp3_github_repair_public_v1($pdo,$scope,$id)['state']==='published','passed repair checks alone do not resolve the failed source assignment');
$GLOBALS['csgHeads'][17]=str_repeat('9',40);$GLOBALS['csgPrStates'][17]='passed';
gr_poll($f,$f['watch']['id'],$now+2);
csg_check(vp3_github_repair_public_v1($pdo,$scope,$id)['state']==='published','an advancing passing source alone cannot substitute for an observed repair merge');
$GLOBALS['csgPrStates'][99]='merged';$GLOBALS['grPublishedPr']['merged']=true;$GLOBALS['grPublishedPr']['state']='closed';$GLOBALS['grPublishedPr']['merged_at']=gmdate(DATE_ATOM,$now+3);
gr_poll($f,$row['repair_watch_id'],$now+3);
$public=vp3_github_repair_public_v1($pdo,$scope,$id);
csg_check($public['repair_merged']&&$public['state']==='published','a source observation preceding the exact repair merge cannot resolve the assignment');
gr_poll($f,$f['watch']['id'],$now+4);
csg_check(vp3_github_repair_public_v1($pdo,$scope,$id)['state']==='resolved','only the exact repair merge followed by a later passing source commit resolves the assignment');
vp3_chat_github_watch_drain_v1($pdo,$now+5,20);
csg_check(gr_count('chat_messages')===1&&gr_count('agent_development_revisions_v1')===1&&$GLOBALS['csgDispatches']===0,'all progress and resolution retain one card and coding job without inference');

$f=gr_published();$pdo=$f['pdo'];$id=$f['assignment_id'];$row=vp3_github_repair_row_v1($pdo,1,$id);
$GLOBALS['grPublishedPr']['head']['sha']=str_repeat('7',40);$GLOBALS['csgHeads'][99]=str_repeat('7',40);
gr_poll($f,$row['repair_watch_id'],time()+1);
csg_check(vp3_github_repair_public_v1($pdo,$f['scope'],$id)['state']==='blocked','a changed repair head cannot satisfy the exact tested-candidate receipt');

$f=gr_fixture();$pdo=$f['pdo'];$scope=$f['scope'];$review=vp3_github_repair_review_v1($pdo,$scope,$f['watch']['id']);
$assigned=vp3_github_repair_assign_v1($pdo,$scope,$f['watch']['id'],$review['review_revision'],'gr_http');$id=$assigned['id'];$job=vp3_dev_claim_v1($pdo,'gr_http');
vp3_dev_progress_v1($pdo,$id,$job['lease'],'testing');$pdo->exec("UPDATE agent_development_revisions_v1 SET lease_expires_at=1 WHERE id='$id'");
csg_check(vp3_github_repair_public_v1($pdo,$scope,$id)['state']==='failed','an expired coding lease cannot leave the original Chat card claiming testing is active');
csg_reject(fn()=>vp3_dev_progress_v1($pdo,$id,$job['lease'],'testing'),'an expired worker cannot extend or fabricate progress');

$f=gr_candidate();$pdo=$f['pdo'];$scope=$f['scope'];$id=$f['assignment_id'];
$pdo->beforeStatement=static function(string $sql,array $params,CsgPDO $db):void{
    if(str_contains($sql,'FROM agent_development_revisions_v1')){$db->beforeStatement=null;$db->exec("UPDATE agent_connections_v1 SET read_enabled=0 WHERE owner_user_id=1");}
};
$public=vp3_github_repair_public_v1($pdo,$scope,$id);
csg_check(!$public['available']&&!isset($public['evidence'],$public['native_revision']),'mid-read permission revocation withdraws both evidence and candidate details');

$f=gr_candidate();$pdo=$f['pdo'];$scope=$f['scope'];$id=$f['assignment_id'];
$GLOBALS['csgHeads'][17]=str_repeat('9',40);
gr_poll($f,$f['watch']['id'],time()+1);
csg_check(vp3_github_repair_row_v1($pdo,1,$id)['state']==='superseded'&&vp3_dev_row_v1($pdo,1,$id)['status']==='cancelled','source advancement cancels the obsolete queued or staged repair through the canonical worker');

$f=gr_fixture();$pdo=$f['pdo'];$scope=$f['scope'];$review=vp3_github_repair_review_v1($pdo,$scope,$f['watch']['id']);$live=true;
$current=static function()use(&$live):void{if(!$live)throw new DomainException('Fixture browser authority changed.',403);};
$GLOBALS['csgHttpHook']=static function()use(&$live):void{$live=false;};
csg_reject(fn()=>vp3_github_repair_assign_v1($pdo,$scope,$f['watch']['id'],$review['review_revision'],'gr_http',$current),'browser authority loss after source verification rejects the assignment commit');
csg_check(gr_count('agent_github_repairs_v1')===0&&gr_count('agent_development_revisions_v1')===0,'late browser revocation leaves neither a repair receipt nor a coding job');

$f=gr_fixture();$pdo=$f['pdo'];$scope=$f['scope'];$review=vp3_github_repair_review_v1($pdo,$scope,$f['watch']['id']);
$assigned=vp3_github_repair_assign_v1($pdo,$scope,$f['watch']['id'],$review['review_revision'],'gr_http');$id=$assigned['id'];$job=vp3_dev_claim_v1($pdo,'gr_http');
vp3_dev_progress_v1($pdo,$id,$job['lease'],'testing');vp3_dev_set_mode_v1($pdo,$f['owner'],'off',1);
csg_check(vp3_github_repair_public_v1($pdo,$scope,$id)['state']!=='testing','switching Development off immediately withdraws active testing status');

$f=gr_fixture();$pdo=$f['pdo'];$pdo->exec('DROP TABLE agent_github_repairs_v1');
csg_check(!vp3_github_repairs_ready_v1($pdo),'missing repair migration is detected without installation');
csg_reject(fn()=>vp3_github_repair_review_v1($pdo,$f['scope'],$f['watch']['id']),'a missing migration blocks repair review without a read-side install');
csg_check(!table_exists('agent_github_repairs_v1'),'a read does not create repair storage');vp3_github_repairs_install_v1($pdo);vp3_github_repairs_install_v1($pdo);
csg_check(vp3_github_repairs_ready_v1($pdo),'the explicit repair migration is idempotent');

$f=gr_published();$pdo=$f['pdo'];$row=vp3_github_repair_row_v1($pdo,1,$f['assignment_id']);$now=time();
$GLOBALS['grPublishedPr']['merged']=true;$GLOBALS['grPublishedPr']['state']='closed';$GLOBALS['grPublishedPr']['merged_at']=gmdate(DATE_ATOM,$now);
gr_poll($f,$row['repair_watch_id'],$now+1);
$GLOBALS['csgHeads'][17]=str_repeat('6',40);$GLOBALS['csgPrStates'][17]='merged';
gr_poll($f,$f['watch']['id'],$now+2);
csg_check(vp3_github_repair_public_v1($pdo,$f['scope'],$f['assignment_id'])['state']==='resolved','a source merged before its passing observation still resolves from complete later-head CI evidence');
$source=vp3_github_watch_public_v1($pdo,vp3_github_watch_row_v1($pdo,1,$f['watch']['id']),vp3_github_grant_v1($pdo,$f['owner']),$now+2)['record'];
foreach(['failure','cancelled','running','queued','unknown'] as $state){$bad=$source;$bad['counts'][$state]=1;csg_check(!vp3_github_repair_source_passed_v1($bad),'a merged source with '.$state.' checks cannot resolve a repair');}
$bad=$source;$bad['workflows'][0]['state']='failure';csg_check(!vp3_github_repair_source_passed_v1($bad),'a merged source with a failed workflow cannot resolve a repair');
$bad=$source;$bad['workflows']=array_fill(0,40,$source['workflows'][0]);csg_check(!vp3_github_repair_source_passed_v1($bad),'potentially truncated merged-source workflows cannot establish complete CI');

echo 'GITHUB_REPAIR_TRACKING_V1=PASS '.($GLOBALS['csgChecks']??0).' checks; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).PHP_EOL;
