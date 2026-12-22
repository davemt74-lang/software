<?php
declare(strict_types=1);

function vp3_canvas_recovery_schema_v1(PDO $pdo): void
{
    $options=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
        ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_canvas_recovery_v1 (
        canvas_id CHAR(36) NOT NULL, revision INT UNSIGNED NOT NULL,
        state_json LONGTEXT NULL, require_checks TINYINT NOT NULL DEFAULT 0,
        PRIMARY KEY (canvas_id,revision),
        FOREIGN KEY (canvas_id,revision) REFERENCES vp3_coding_canvas_versions_v1(canvas_id,revision) ON DELETE CASCADE
    )".$options);
}

/** Keep snapshots out of version listings, model input, and preview payloads. */
function vp3_canvas_recovery_point_v1(PDO $pdo,string $id,int $revision): ?array
{
    if(!schema_metadata_table_exists($pdo,'vp3_canvas_recovery_v1'))return null;
    $q=$pdo->prepare('SELECT state_json,require_checks FROM vp3_canvas_recovery_v1 WHERE canvas_id=? AND revision=?');
    $q->execute([$id,$revision]);
    return $q->fetch(PDO::FETCH_ASSOC)?:[];
}

/** One bounded data copy per previously active version, saved under the Canvas row lock. */
function vp3_canvas_checkpoint_v1(PDO $pdo,string $id,int $revision,?string $json,bool $requireChecks): void
{
    $point=vp3_canvas_recovery_point_v1($pdo,$id,$revision);
    if($point===null)throw new RuntimeException('Run Database Upgrade to enable safe version changes.',503);
    if($point){
        $pdo->prepare('UPDATE vp3_canvas_recovery_v1 SET state_json=? WHERE canvas_id=? AND revision=?')
            ->execute([$json,$id,$revision]);
    }else{
        $pdo->prepare('INSERT INTO vp3_canvas_recovery_v1 (state_json,canvas_id,revision,require_checks) VALUES (?,?,?,?)')
            ->execute([$json,$id,$revision,(int)$requireChecks]);
    }
}

/** Extra fields and changed values are fine. Records must retain the fields the old code saw.
 * Check each incoming row against a representative of its kind in linear time. */
function vp3_canvas_shape_matches_v1(mixed $old,mixed $next): bool
{
    if($old===null)return true;
    if(is_int($old)||is_float($old))return is_int($next)||is_float($next);
    if(gettype($old)!==gettype($next))return false;
    if($old instanceof stdClass){
        foreach($old as $key=>$value){
            if(!property_exists($next,(string)$key)||!vp3_canvas_shape_matches_v1($value,$next->$key))return false;
        }
    }elseif(is_array($old)&&$old){
        $types=[];
        $kind=static fn($v)=>is_int($v)||is_float($v)?'number':gettype($v);
        foreach($old as $item)$types[$kind($item)]??=$item;
        foreach($next as $item){
            $key=$kind($item);
            if(!array_key_exists($key,$types)||!vp3_canvas_shape_matches_v1($types[$key],$item))return false;
        }
    }
    return true;
}

function vp3_canvas_validate_preview_v1(array $version): void
{
    if($version['can_rollback']&&empty($version['compatible'])){
        throw new RuntimeException('This version needs a different data format. Create a recovery draft or edit the code for the current data.',409);
    }
    if(!empty($version['change_check'])&&vp3_canvas_change_missing_v5($version))
        throw new RuntimeException('Add a distinct workflow check for the requested change before testing.',409);
    if(empty($version['requires_checks'])||!empty($version['startup_only'])||!empty($version['sample_verified']))return;
    $checks=$version['workflow_checks'];
    if(!$checks)throw new RuntimeException('Add an action and expected result to the proposed change before using it.',409);
    if(in_array('app-data',$version['commands'],true)&&!in_array(true,array_column($checks,'persist'),true))
        throw new RuntimeException('Add a workflow check that verifies the result after reopening the app.',409);
}

function vp3_canvas_email_outcome_v1(PDO $pdo,array $user,int $agentId,array $details): bool
{
    if(!schema_metadata_table_exists($pdo,'agent_workflow_events'))return false;
    require_once __DIR__.'/coding-canvas-email-v1.php';
    $id=$details['canvas']['id'];
    $version=$details['revision']['id'];
    $origin=vp3_coding_canvas_email_binding_v1($pdo,$user,$agentId,$id,$version);
    if(!$origin)return false;
    $metadata=['canvas_id'=>$id,'revision'=>$version,'state_revision'=>$details['state']['revision']];
    $q=$pdo->prepare("SELECT 1 FROM agent_workflow_events WHERE owner_user_id=? AND event_type='email_canvas_fixture_passed' AND metadata_json=? LIMIT 1");
    $q->execute([(int)$user['id'],agent_workflow_json_v1400($metadata)]);
    return (bool)$q->fetchColumn();
}

/** Recover to a NEW private, inactive draft. No live records, links, grants or older revisions get replaced. */
function vp3_canvas_recover_copy_v1(PDO $pdo,array $user,int $aid,int $cid,string $id,int $revision,string $expected,string $copy): array
{
    vp3_coding_canvas_authority_v1($pdo,$user,$aid,true);
    $owner=(int)$user['id'];
    $id=vp3_coding_canvas_id_v1($id);
    $copy=vp3_coding_canvas_id_v1($copy);
    return vp3_coding_canvas_atomic_v1($pdo,$owner,static function()use($pdo,$owner,$user,$aid,$cid,$id,$revision,$expected,$copy):array{
        $row=vp3_coding_canvas_require_row_v1($pdo,$owner,$aid,$id,true);
        $data=vp3_coding_canvas_details_v1($pdo,$row,$revision);
        $v=$data['revision'];
        if(!$v['can_rollback']||empty($v['can_recover_copy'])||!hash_equals($data['state']['revision'],$expected))
            throw new RuntimeException('Reopen this saved version before recovering it.',409);
        require_once __DIR__.'/coding-canvas-email-v1.php';
        if(vp3_coding_canvas_email_binding_v1($pdo,$user,$aid,$id,$revision)!==null)
            throw new RuntimeException('Use the original Chat for an email-connected app.',409);
        if(vp3_coding_canvas_row_v1($pdo,$owner,$aid,$copy,true))
            throw new RuntimeException('Check your private Canvas list for the recovery draft.',409);
        $point=vp3_canvas_recovery_point_v1($pdo,$id,$revision);
        $state=json_decode($point['state_json'],false,25,JSON_THROW_ON_ERROR);
        return vp3_coding_canvas_save_draft_v1($pdo,$user,$aid,$cid,$copy,'Recovered v'.$revision.' · '.$row['title'],
            $v['artifact'],(array)$state,commands:$v['commands'],workflowChecks:$v['workflow_checks'],requireChecks:$v['requires_checks'],changeCheck:$v['change_check']??null);
    });
}
