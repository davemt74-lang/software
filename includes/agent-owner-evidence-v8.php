<?php
declare(strict_types=1);

/** Derived links only, never source text, preferences, source keys or a new delivery queue. */
function vp3_owner_evidence_install_v8(PDO $db):void
{
    $db->exec('CREATE TABLE IF NOT EXISTS vp3_owner_evidence_v8(
        decision_id CHAR(64) NOT NULL,fact CHAR(64) NOT NULL,primary_fact SMALLINT NOT NULL DEFAULT 0,
        PRIMARY KEY(decision_id,fact))');
    schema_metadata_ensure_index($db,'vp3_owner_evidence_v8','owner_evidence_lookup_v8',['fact','primary_fact','decision_id']);
}
function vp3_owner_evidence_ready_v8(PDO $db):bool
{
    return schema_metadata_table_exists($db,'vp3_owner_evidence_v8')&&schema_metadata_column_exists($db,'vp3_owner_evidence_v8','primary_fact');
}

function vp3_owner_link_evidence_v8(PDO $db,array $scope,string $key,array $sources,?string $primary):void
{
    if(!$sources||!vp3_owner_evidence_ready_v8($db))return;
    $args=[];$tuples=[];
    foreach($sources as $ref=>$revision){
        if(!is_string($ref)||$ref===''||!is_string($revision)||!preg_match('/^[a-f0-9]{64}$/D',$revision))continue;
        $tuples[]='(?,?,?)';
        array_push($args,$key,vp3_role_hash_v3([$scope,$ref,$revision]),(int)($ref===$primary));
    }
    if(!$args)return;
    $suffix=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ON DUPLICATE KEY UPDATE decision_id=decision_id'
        :' ON CONFLICT(decision_id,fact) DO NOTHING';
    $db->prepare('INSERT INTO vp3_owner_evidence_v8(decision_id,fact,primary_fact) VALUES '.implode(',',$tuples).$suffix)->execute($args);
}

/** An explicit correction concerns the selected fact at this version, never all related ideas.
 * Re-evaluate on each read or send. A reset or revoked source cannot leave a copied preference behind. */
function vp3_owner_corrections_v8(PDO $db,array $scope,array $user,array $keys,int $now,?array $access=null):array
{
    if(!$keys||!vp3_owner_evidence_ready_v8($db))return [];
    $slots=implode(',',array_fill(0,count($keys),'?'));
    $q=$db->prepare("SELECT link.decision_id AS affected,d.* FROM vp3_owner_evidence_v8 link
        JOIN vp3_owner_evidence_v8 root ON root.fact=link.fact AND root.primary_fact=1
        JOIN vp3_owner_decisions_v6 d ON d.decision_id=root.decision_id
        WHERE link.decision_id IN ($slots) AND d.owner_id=? AND d.agent_id=? AND d.chat_id=? AND d.policy_revision=?
        AND d.response='corrected' AND d.expiry_epoch>?");
    $q->execute([...$keys,...$scope,$now]);$hits=$q->fetchAll(PDO::FETCH_ASSOC);
    if(!$hits)return [];
    require_once __DIR__.'/agent-owner-experience-v6.php';
    $access??=vp3_specialist_cycle_access_v1($db,$user);
    $out=$epochs=$checked=[];
    foreach($hits as $hit){
        $id=$hit['decision_id'];
        if(!isset($checked[$id])){
            $row=vp3_owner_rows_v6($db,$scope,$now,$id)[0]??null;
            $checked[$id]=$row&&$row['response']==='corrected'&&vp3_owner_visible_v6($user,$row,$access,$epochs);
        }
        if($checked[$id])$out[$hit['affected']]=true;
    }
    return $out;
}

/** Actions are explicit. Silence, a successful model call and provider acceptance never imply satisfaction. */
function vp3_owner_progress_v8(PDO $db,array $rows):array
{
    if(!$rows)return [];
    $keys=array_column($rows,'decision_id');
    $slots=implode(',',array_fill(0,count($keys),'?'));
    $q=$db->prepare("SELECT decision_id,action_name,MAX(version_no) AS last_version FROM vp3_owner_feedback_v6
        WHERE decision_id IN ($slots) AND action_name IN ('seen','accept','performed','restore','forget')
        GROUP BY decision_id,action_name");
    $q->execute($keys);$by=[];
    foreach($q as $e)$by[$e['decision_id']][$e['action_name']]=(int)$e['last_version'];
    $out=[];
    if(vp3_owner_evidence_ready_v8($db)){
        $q=$db->prepare("SELECT DISTINCT decision_id FROM vp3_owner_evidence_v8 WHERE primary_fact=1 AND decision_id IN ($slots)");
        $q->execute($keys);
        foreach($q->fetchAll(PDO::FETCH_COLUMN) as $id)$out[$id]['correctable']=true;
    }
    foreach($rows as $row){
        $key=$row['decision_id'];$actions=$by[$key]??[];$reset=$actions['restore']??0;
        $out[$key]['stage']=match(true){
            ($actions['performed']??0)>$reset=>'performed',
            ($actions['accept']??0)>$reset=>'accepted',
            ($actions['seen']??0)>$reset=>'seen',
            default=>'proposed'
        };
    }
    return $out;
}
