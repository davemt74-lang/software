<?php
declare(strict_types=1);
require_once __DIR__.'/agent-github-repairs-v1.php';
require_once __DIR__.'/agent-github-repair-tracking-v1.php';

function vp3_github_repair_publication_enabled_v1():bool
{return vp3_dev_setting_v1('VP3_AGENT_DEVELOPMENT_GITHUB_PUBLICATION','agent_development_github_publication')==='1';}

function vp3_github_repair_publication_hash_v1(array $row,array $native):string
{
    return hash('sha256',json_encode([$row['id'],$row['grant_stamp'],$row['evidence_revision'],$native['epoch'],
        $native['base_sha'],$native['head_sha'],$native['artifact_sha'],$native['bundle_sha'],$native['stage_expires_at']],JSON_THROW_ON_ERROR));
}

function vp3_github_repair_publication_review_v1(PDO $pdo,array $scope,string $id):array
{
    $public=vp3_github_repair_public_v1($pdo,$scope,$id);if(!$public['available'])throw new DomainException('Current private repair access is unavailable.',403);
    $row=vp3_github_repair_row_v1($pdo,(int)$scope['user']['id'],$id);$native=$public['native_revision'];
    if(!$native)throw new DomainException('The native candidate is unavailable.',409);
    $control=vp3_dev_control_v1($pdo,(int)$row['owner_user_id']);$candidate=$native;$candidate['status']='staged';
    $ready=vp3_github_repair_publication_enabled_v1()&&in_array($native['status'],['staged','approved','uncertain'],true)
        &&in_array($row['state'],['awaiting_approval','approved','uncertain','publishing'],true)
        &&vp3_dev_stage_current_v1($candidate)&&$native['bundle_sha']!==''&&$control===['mode'=>'code_stage','epoch'=>$native['epoch']];
    return ['assignment'=>$public,'ready'=>$ready,'review_revision'=>vp3_github_repair_publication_hash_v1($row,$native),
        'reason'=>!vp3_github_repair_publication_enabled_v1()?'publication_not_configured':($ready?'ready':'candidate_not_available'),
        'effect'=>'Publish this exact staged commit as a draft repair PR on its dedicated branch. Merge and deployment require separate authorization.'];
}

/** This exact-candidate consent is independent of investigation and stage approval. */
function vp3_github_repair_publication_approve_v1(PDO $pdo,array $scope,string $id,string $revision,?callable $http=null,?callable $currentAuthority=null):array
{
    require_once __DIR__.'/chat-github-watches-v1.php';vp3_chat_github_watch_current_v1($currentAuthority);
    $review=vp3_github_repair_publication_review_v1($pdo,$scope,$id);
    if(!$review['ready']||!hash_equals($review['review_revision'],$revision))throw new DomainException('Review the current staged candidate and configure the reviewed publisher before approving publication.',409);
    $owner=(int)$scope['user']['id'];$proof=vp3_dev_repair_proof_v1($pdo,$owner,$id,$http);
    vp3_chat_github_watch_browser_atomic_v1($pdo,$owner,static function()use($pdo,$scope,$id,$revision,$proof,$currentAuthority):void{
        vp3_chat_github_watch_current_v1($currentAuthority);$current=vp3_github_repair_publication_review_v1($pdo,$scope,$id);
        if(!$current['ready']||!hash_equals($current['review_revision'],$revision))throw new DomainException('The reviewed publication changed.',409);
        $native=$current['assignment']['native_revision'];$row=vp3_dev_repair_fence_v1($pdo,(int)$scope['user']['id'],$id,$proof);
        if($row['publication_hash']===$revision&&$native['status']==='approved')return;
        if($native['status']==='uncertain'){
            // Only a new explicit reviewed approval may resume an uncertain
            // attempt. The publisher first recovers the same fixed branch/PR.
            $pdo->prepare("UPDATE agent_development_revisions_v1 SET status='staged',lease_hash=NULL,lease_expires_at=0 WHERE id=? AND owner_user_id=? AND (status='uncertain' OR (status='publishing' AND lease_expires_at<=?))")->execute([$id,$scope['user']['id'],time()]);
            $native['status']='staged';
        }
        if($native['status']==='staged')vp3_dev_approve_v1($pdo,$scope['user'],$id,$native['head_sha'],$native['artifact_sha'],null,$proof);
        $pdo->prepare('UPDATE agent_github_repairs_v1 SET publication_hash=? WHERE id=? AND owner_user_id=?')->execute([$revision,$id,$scope['user']['id']]);
        vp3_github_repair_event_v1($pdo,$row,'approved');
    },$currentAuthority);
    return vp3_github_repair_public_v1($pdo,$scope,$id);
}

function vp3_github_repair_publication_lease_v1(PDO $pdo,string $id,string $lease):array
{
    if(!preg_match('/\A[a-f0-9]{32}\z/D',$id)||!preg_match('/\A[a-f0-9]{64}\z/D',$lease))throw new DomainException('The publication lease is unavailable.',409);
    $q=$pdo->prepare('SELECT * FROM agent_development_revisions_v1 WHERE id=?');$q->execute([$id]);$native=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if(!$native||$native['status']!=='publishing'||(int)$native['lease_expires_at']<=time()||!hash_equals((string)$native['lease_hash'],hash('sha256',$lease)))
        throw new DomainException('The publication lease is unavailable.',409);
    $row=vp3_dev_repair_row_v1($pdo,(int)$native['owner_user_id'],$id);
    if(!$row||$row['state']!=='publishing'||!vp3_github_repair_publication_enabled_v1())throw new DomainException('GitHub publication is unavailable.',409);
    $authority=vp3_github_repair_authority_v1($pdo,$row);$public=vp3_dev_public_v1($native);
    $candidate=$public;$candidate['status']='staged';
    if(!vp3_dev_stage_current_v1($candidate)||$public['bundle_sha']===''||!hash_equals($row['publication_hash'],vp3_github_repair_publication_hash_v1($row,$public))
        ||vp3_dev_control_v1($pdo,(int)$row['owner_user_id'])!==['mode'=>'code_stage','epoch'=>(int)$native['epoch']])throw new DomainException('The exact publication approval is no longer current.',409);
    return ['row'=>$row,'native'=>$native,'public'=>$public,'authority'=>$authority];
}

function vp3_github_repair_publication_claim_v1(PDO $pdo,?callable $http=null):?array
{
    if(!vp3_github_repair_publication_enabled_v1()||!vp3_github_repairs_ready_v1($pdo))return null;
    $q=$pdo->query("SELECT d.id,d.owner_user_id FROM agent_development_revisions_v1 d INNER JOIN agent_github_repairs_v1 g ON g.id=d.id AND g.owner_user_id=d.owner_user_id
        WHERE d.status='approved' AND g.state='approved' AND g.publication_hash<>'' ORDER BY d.updated_at,d.id LIMIT 10");$candidates=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
    foreach($candidates as $candidate){
        $owner=(int)$candidate['owner_user_id'];$id=$candidate['id'];
        try{$proof=vp3_dev_repair_proof_v1($pdo,$owner,$id,$http);}
        catch(Throwable $error){if($error instanceof PDOException)throw $error;continue;}
        $job=section12_owner_transaction($pdo,$owner,static function()use($pdo,$owner,$id,$proof):?array{
            $native=vp3_dev_row_v1($pdo,$owner,$id);$row=vp3_dev_repair_row_v1($pdo,$owner,$id);
            if(!$native||!$row||$native['status']!=='approved'||$row['state']!=='approved')return null;
            $public=vp3_dev_public_v1($native);
            if(!vp3_dev_stage_current_v1($public)||$public['bundle_sha']===''||!hash_equals($row['publication_hash'],vp3_github_repair_publication_hash_v1($row,$public))
                ||vp3_dev_control_v1($pdo,$owner)!==['mode'=>'code_stage','epoch'=>(int)$native['epoch']])return null;
            vp3_dev_repair_fence_v1($pdo,$owner,$id,$proof);$authority=vp3_github_repair_authority_v1($pdo,$row);$evidence=vp3_github_repair_decode_v1($row);
            $account=(int)$authority['grant']['row']['external_account_id'];if($account<1)return null;
            $lease=bin2hex(random_bytes(32));
            $pdo->prepare("UPDATE agent_development_revisions_v1 SET status='publishing',lease_hash=?,lease_expires_at=?,updated_at=? WHERE owner_user_id=? AND id=? AND status='approved'")
                ->execute([hash('sha256',$lease),time()+300,time(),$owner,$id]);
            vp3_github_repair_event_v1($pdo,$row,'publishing');
            return ['id'=>$id,'lease'=>$lease,'repository'=>$evidence['repository'],'repository_id'=>$evidence['repository_id'],
                'github_account_id'=>$account,'pr_number'=>$evidence['pr_number'],'base_sha'=>$native['base_sha'],'head_sha'=>$public['head_sha'],
                'source_base_sha'=>$evidence['base_sha'],'source_branch'=>$evidence['source_branch'],
                'artifact_sha'=>$public['artifact_sha'],'bundle_sha'=>$public['bundle_sha']];
        });
        if($job)return $job;
    }
    return null;
}

function vp3_github_repair_publication_current_v1(PDO $pdo,string $id,string $lease,?callable $http=null):void
{
    $bound=vp3_github_repair_publication_lease_v1($pdo,$id,$lease);$owner=(int)$bound['row']['owner_user_id'];
    $proof=vp3_dev_repair_proof_v1($pdo,$owner,$id,$http);
    section12_owner_transaction($pdo,$owner,static function()use($pdo,$owner,$id,$lease,$proof):void{
        vp3_github_repair_publication_lease_v1($pdo,$id,$lease);vp3_dev_repair_fence_v1($pdo,$owner,$id,$proof);
    });
}

function vp3_github_repair_publication_uncertain_v1(PDO $pdo,string $id,string $lease):void
{
    $bound=vp3_github_repair_publication_lease_v1($pdo,$id,$lease);$owner=(int)$bound['row']['owner_user_id'];
    section12_owner_transaction($pdo,$owner,static function()use($pdo,$owner,$id,$lease):void{
        $bound=vp3_github_repair_publication_lease_v1($pdo,$id,$lease);
        $pdo->prepare("UPDATE agent_development_revisions_v1 SET status='uncertain',lease_hash=NULL,lease_expires_at=0,updated_at=? WHERE owner_user_id=? AND id=?")->execute([time(),$owner,$id]);
        vp3_github_repair_event_v1($pdo,$bound['row'],'uncertain',null,'publication_unavailable');
    });
}

/** Verify publication through the owner's existing GitHub read connection. */
function vp3_github_repair_publication_receipt_v1(PDO $pdo,array $row,int $number,?callable $http=null):array
{
    if($pdo->inTransaction())throw new LogicException('Read a publication receipt outside a transaction.');
    if($number<1||$number>2147483647)throw new DomainException('Choose an exact repair PR.',422);
    $authority=vp3_github_repair_authority_v1($pdo,$row);$evidence=vp3_github_repair_decode_v1($row);
    $native=vp3_dev_revision_v1($pdo,(int)$row['owner_user_id'],$row['id']);
    $ctx=vp3_github_repo_access_v1($pdo,$authority['scope']['user'],$evidence['repository_id'],false,$http);
    $pr=$ctx['client']->get('/repos/'.$evidence['repository'].'/pulls/'.$number);
    if(!$native||$number===$evidence['pr_number']||($pr['number']??null)!==$number
        ||($pr['head']['sha']??'')!==$native['head_sha']||($pr['head']['ref']??'')!=='vp3-repair/'.$row['id']
        ||($pr['head']['repo']['id']??null)!==$evidence['repository_id']||($pr['base']['repo']['id']??null)!==$evidence['repository_id']
        ||($pr['base']['ref']??null)!==$evidence['source_branch']
        ||(string)($pr['user']['id']??'')!==(string)$ctx['row']['external_account_id'])throw new DomainException('The repair PR does not match the approved candidate and repository.',409);
    return ['pr_number'=>$number,'merged'=>!empty($pr['merged'])||!empty($pr['merged_at']),'grant_stamp'=>$ctx['stamp'],
        'head_sha'=>$native['head_sha'],'artifact_sha'=>$native['artifact_sha'],'evidence_revision'=>$row['evidence_revision']];
}

function vp3_github_repair_publication_finish_v1(PDO $pdo,string $id,string $lease,int $number,?callable $http=null):void
{
    $bound=vp3_github_repair_publication_lease_v1($pdo,$id,$lease);$owner=(int)$bound['row']['owner_user_id'];
    $receipt=vp3_github_repair_publication_receipt_v1($pdo,$bound['row'],$number,$http);
    section12_owner_transaction($pdo,$owner,static function()use($pdo,$owner,$id,$lease,$receipt):void{
        $bound=vp3_github_repair_publication_lease_v1($pdo,$id,$lease);$row=$bound['row'];
        if(!hash_equals($row['grant_stamp'],$receipt['grant_stamp'])||!hash_equals($row['evidence_revision'],$receipt['evidence_revision'])
            ||$bound['public']['head_sha']!==$receipt['head_sha']||$bound['public']['artifact_sha']!==$receipt['artifact_sha'])throw new DomainException('Publication authority changed during receipt verification.',409);
        $pdo->prepare("UPDATE agent_development_revisions_v1 SET status='published',lease_hash=NULL,lease_expires_at=0,updated_at=? WHERE owner_user_id=? AND id=?")->execute([time(),$owner,$id]);
        $pdo->prepare('UPDATE agent_github_repairs_v1 SET repair_number=?,repair_merged=? WHERE owner_user_id=? AND id=?')->execute([$receipt['pr_number'],$receipt['merged']?1:0,$owner,$id]);
        vp3_github_repair_track_v1($pdo,$row,$receipt['pr_number'],time());
        vp3_github_repair_event_v1($pdo,$row,'published');
    });
}

/** Recovery only reads the fixed publication identity; it never invokes a writer. */
function vp3_github_repair_publication_recover_v1(PDO $pdo,array $scope,string $id,?callable $http=null,?callable $currentAuthority=null):array
{
    require_once __DIR__.'/chat-github-watches-v1.php';vp3_chat_github_watch_current_v1($currentAuthority);
    $public=vp3_github_repair_public_v1($pdo,$scope,$id);$owner=(int)$scope['user']['id'];$row=vp3_github_repair_row_v1($pdo,$owner,$id);
    if(!$public['available']||$row['publication_hash']===''||!in_array($public['state'],['publishing','uncertain','published','superseded'],true))throw new DomainException('Choose a saved publication request to check.',409);
    $authority=vp3_github_repair_authority_v1($pdo,$row);$evidence=vp3_github_repair_decode_v1($row);
    $ctx=vp3_github_repo_access_v1($pdo,$authority['scope']['user'],$evidence['repository_id'],false,$http);
    $query=http_build_query(['state'=>'all','head'=>explode('/',$evidence['repository'])[0].':vp3-repair/'.$id,'base'=>$evidence['source_branch'],'per_page'=>10,'page'=>1],'','&',PHP_QUERY_RFC3986);
    $prs=$ctx['client']->get('/repos/'.$evidence['repository'].'/pulls?'.$query);
    if(!array_is_list($prs)||count($prs)>1)throw new DomainException('The saved repair PR could not be uniquely verified.',409);
    if(!$prs)return ['assignment'=>$public,'confirmed'=>false];
    if(!is_int($prs[0]['number']??null))throw new DomainException('The publication receipt is incomplete.',409);
    $receipt=vp3_github_repair_publication_receipt_v1($pdo,$row,$prs[0]['number'],$http);
    vp3_chat_github_watch_browser_atomic_v1($pdo,$owner,static function()use($pdo,$scope,$owner,$id,$row,$receipt,$currentAuthority):void{
        vp3_chat_github_watch_current_v1($currentAuthority);$current=vp3_github_repair_row_v1($pdo,$owner,$id,true);
        if(!$current||!hash_equals($current['publication_hash'],$row['publication_hash'])||!hash_equals($current['grant_stamp'],$receipt['grant_stamp']))throw new DomainException('Publication authority changed.',409);
        vp3_github_repair_authority_v1($pdo,$current);$native=vp3_dev_revision_v1($pdo,$owner,$id);
        if(!$native||$native['head_sha']!==$receipt['head_sha']||$native['artifact_sha']!==$receipt['artifact_sha'])throw new DomainException('The approved candidate changed.',409);
        $pdo->prepare("UPDATE agent_development_revisions_v1 SET status='published',lease_hash=NULL,lease_expires_at=0,updated_at=? WHERE owner_user_id=? AND id=?")->execute([time(),$owner,$id]);
        $pdo->prepare('UPDATE agent_github_repairs_v1 SET repair_number=?,repair_merged=? WHERE owner_user_id=? AND id=?')->execute([$receipt['pr_number'],$receipt['merged']?1:0,$owner,$id]);
        vp3_github_repair_track_v1($pdo,$current,$receipt['pr_number'],time());
        vp3_github_repair_event_v1($pdo,$current,'published');
    },$currentAuthority);
    return ['assignment'=>vp3_github_repair_public_v1($pdo,$scope,$id),'confirmed'=>true];
}
