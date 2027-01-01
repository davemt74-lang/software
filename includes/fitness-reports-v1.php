<?php
declare(strict_types=1);
require_once __DIR__.'/schema-metadata.php';
require_once __DIR__.'/agent-specialist-management-v1.php';

function vp3_fit_schema_ready_v1(PDO $db): bool
{
    return schema_metadata_table_exists($db, 'vp3_fit_consent_v1')
        && schema_metadata_table_exists($db, 'vp3_fit_reports_v1');
}

function vp3_fit_revisions_ready_v30(PDO $db):bool {
    return schema_metadata_table_exists($db,'vp3_fit_revisions_v30');
}

// Only the upgrade and owner settings page install tables. A background review
// or a signed inbound report must never run DDL or commit another transaction.
function vp3_fit_install_v1(PDO $db): void
{
    if (vp3_fit_schema_ready_v1($db)&&vp3_fit_revisions_ready_v30($db)) return;
    if ($db->inTransaction()) throw new LogicException('Install Fitness storage outside transactions.');
    $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $index = $mysql ? ', INDEX idx_vp3_fit_recent_v1(owner_id,started,session_ref)' : '';
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_fit_consent_v1(
        owner_id INT UNSIGNED NOT NULL PRIMARY KEY, approval VARCHAR(64) NOT NULL,
        FOREIGN KEY(owner_id) REFERENCES users(id) ON DELETE CASCADE)".$engine);
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_fit_reports_v1(
        owner_id INT UNSIGNED NOT NULL, session_ref CHAR(64) NOT NULL, started BIGINT NOT NULL,
        summary TEXT NOT NULL, PRIMARY KEY(owner_id,session_ref),
        FOREIGN KEY(owner_id) REFERENCES users(id) ON DELETE CASCADE".$index.")".$engine);
    // Only opaque owner-scoped keys survive a withdrawal. A negative revision
    // retires a legacy time-based reference after its first R30 replacement.
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_fit_revisions_v30(
        owner_id INT UNSIGNED NOT NULL, session_ref CHAR(64) NOT NULL, revision BIGINT NOT NULL,
        removed SMALLINT NOT NULL, digest CHAR(64) NOT NULL, PRIMARY KEY(owner_id,session_ref),
        FOREIGN KEY(owner_id) REFERENCES users(id) ON DELETE CASCADE)".$engine);
}
function vp3_fit_approval_v1(PDO $db,int $owner,bool $lock=false):string {
    $suffix=$lock && $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $q=$db->prepare('SELECT approval FROM vp3_fit_consent_v1 WHERE owner_id=?'.$suffix);
    $q->execute([$owner]);
    $grant=(string)$q->fetchColumn();
    return preg_match('/^(?:detail:)?[a-f0-9]{48}$/D',$grant)?$grant:'';
}
function vp3_fit_access_v1(PDO $db,array $user):string {
    require_once __DIR__.'/fitness-connection-v2.php';
    if (!vp3_fitness_private_v2($user)) return 'locked';
    $id=(int)$user['id'];
    // Follow the management and disconnect lock order (owner, connection, approval).
    // The initial, unlocked check also avoids policy work for unlinked accounts.
    if (!$db->inTransaction() && empty(vp3_fitness_grant_v2($db,$id)['linked'])) return 'disconnected';
    if (function_exists('vp3_specialist_catalog_v1') && !isset(vp3_specialist_catalog_v1()['fitness'])) return 'locked';
    try {
        $access=vp3_specialist_management_access_v1($db,$user,'fitness',false);
    } catch (RuntimeException $e) {
        if ($e->getCode()!==403) throw $e;
        return 'locked';
    }
    if (empty($access['ready']) || empty($access['allowed'])) return 'locked';
    if ($db->inTransaction()) {
        $lock=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        if (empty(vp3_fitness_grant_v2($db,$id,$lock)['linked'])) return 'disconnected';
    }
    return 'available';
}
// The scope lives with the approval. Revoke, unlink and slot removal already
// delete this single row. A pre-R23 approval always means summary only.
function vp3_fit_detailed23(string $grant):bool {
    return str_starts_with($grant,'detail:');
}
function vp3_fit_wire_key23(string $grant):string {
    return vp3_fit_detailed23($grant)?substr($grant,7):$grant;
}
function vp3_fit_revision_v1(int $owner,string $grant):string {
    return hash('sha256',$owner.'|'.$grant);
}
function vp3_fit_choice_v1(PDO $db,array $user,string $op,?string $expectedRevision=null):bool {
    require_once __DIR__.'/fitness-connection-v2.php';
    if (!vp3_fitness_private_v2($user)||!in_array($op,['allow','allow-detail','pause','clear'],true)) return false;
    $owner=(int)$user['id'];
    $allow=in_array($op,['allow','allow-detail'],true);
    $db->beginTransaction();
    try {
        if ($allow && vp3_fit_access_v1($db,$user)!=='available') {
            $db->rollBack();
            return false;
        }
        $current=vp3_fit_approval_v1($db,$owner,true);
        if ($expectedRevision!==null && !hash_equals(vp3_fit_revision_v1($owner,$current),$expectedRevision)) {
            $db->rollBack();
            return false;
        }
        $db->prepare('DELETE FROM vp3_fit_consent_v1 WHERE owner_id=?')->execute([$owner]);
        if ($allow) {
            $key=($op==='allow-detail'?'detail:':'').bin2hex(random_bytes(24));
            $db->prepare('INSERT INTO vp3_fit_consent_v1(owner_id,approval) VALUES(?,?)')->execute([$owner,$key]);
        }
        if ($op==='clear') {
            $db->prepare('DELETE FROM vp3_fit_reports_v1 WHERE owner_id=?')->execute([$owner]);
            // This grant is revoked in the same transaction. No request signed
            // against it can replay after a fresh opt-in.
            if(vp3_fit_revisions_ready_v30($db))
                $db->prepare('DELETE FROM vp3_fit_revisions_v30 WHERE owner_id=?')->execute([$owner]);
        }
        $db->commit();
        return true;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
function vp3_fit_moves23(bool $detail):array {
    $base=['Bicycle','Double tuck','Side shift','Bent-knee hold','Rock back','Wide recline','Single knee lift',
        'Long reach','High bicycle','Rolling tuck','Foot lift','Seated curl','Knee lift','Leg extension','Seated hold','Unclassified','Other'];
    return $detail?array_merge($base,['Dumbbell curl','Arm curl','Lateral raise','Shoulder press','Seated lateral raise',
        'Seated shoulder press','Knee drive','Side bend','Hip hinge','Squat','Lunge','Push-up','Standing','Walking',
        'Downward dog','Forward fold','Side plank','Plank','Tree pose','Warrior II','Single-leg balance','Overhead stretch',
        'Reach','Movement','Seated','Freestanding','Arm sweep','Side reach']):$base;
}
function vp3_fit_muscles23():array {
    return ['Rectus abdominis','External obliques','Hip flexors','Quadriceps','Hamstrings','Gluteals',
            'Latissimus dorsi','Pectorals','Deltoids','Biceps','Triceps','Forearms'];
}
function vp3_fit_valid_details23(mixed $d,int $seconds):bool {
    $number=static fn($v,$max)=> (is_int($v)||is_float($v))&&is_finite((float)$v)&&$v>=0&&$v<=$max;
    if(!is_array($d)||array_diff(array_keys($d),['sets','totalSets','totalReps','totalVolume','effort','muscles'])||
       !is_int($d['totalReps']??null)||!$number($d['totalReps'],1200)||
       !is_int($d['totalSets']??null)||!$number($d['totalSets'],$d['totalReps'])||
       !$number($d['totalVolume']??null,$d['totalReps']*1000)||!$number($d['effort']??null,$d['totalReps']*160)||
       !is_array($d['muscles']??null)||!array_is_list($d['muscles'])||count($d['muscles'])!==24||
       !is_array($d['sets']??null)||!array_is_list($d['sets'])||count($d['sets'])!==min($d['totalSets'],48))return false;
    foreach($d['muscles'] as $v)if(!$number($v,$seconds+.51))return false;
    $total=0;$points=0;
    $labels=['Dumbbell curl','Arm curl','Lateral raise','Shoulder press','Seated curl','Seated lateral raise',
        'Seated shoulder press','Knee drive','Side bend','Hip hinge','Squat','Lunge','Push-up',
        'Leg extension','Knee lift','Bicycle','High bicycle','Double tuck','Rolling tuck'];
    foreach($d['sets'] as $r){
        if(!is_array($r)||!array_is_list($r)||count($r)!==10||!in_array($r[0],$labels,true)||
            !is_int($r[1])||$r[1]<1||$r[1]>7||!is_int($r[4])||$r[4]<1||$r[4]>1200||
            !$number($r[5],30*$r[4]+.01)||!$number($r[6],180)||!$number($r[7],160*$r[4]))return false;
        foreach([2,3,8,9] as $i)if($r[$i]!==null&&!$number($r[$i],$i<4?500:180))return false;
        $total+=$r[4];$points+=$r[7];
    }
    if($total>$d['totalReps']-max(0,$d['totalSets']-48)||$points>$d['effort']+.051*(count($d['sets'])+1))return false;
    return $d['totalSets']>48||($total===$d['totalReps']&&abs($points-$d['effort'])<=.051*($d['totalSets']+1));
}
function vp3_fit_valid_summary_v1(array $s):bool {
    $detailed=array_key_exists('details',$s);
    $names=vp3_fit_moves23($detailed);
    if(array_diff(array_keys($s),['ref','started','seconds','moves','details'])||!is_string($s['ref']??null)||
        !preg_match('/^[a-f0-9]{64}$/D',$s['ref'])||!is_int($s['started']??null)||$s['started']<1||
        $s['started']>time()+300||!is_int($s['seconds']??null)||$s['seconds']<1||$s['seconds']>86400||
        !is_array($s['moves']??null)||!array_is_list($s['moves'])||count($s['moves'])>count($names)||!$s['moves'])return false;
    if($detailed&&!vp3_fit_valid_details23($s['details'],$s['seconds']))return false;
    $seen=[];$seconds=0;
    foreach($s['moves'] as $row){
        if(!is_array($row)||!array_is_list($row)||count($row)!==3||!is_string($row[0])||
            isset($seen[$row[0]])||!in_array($row[0],$names,true)||!is_int($row[1])||$row[1]<0||$row[1]>86400||
            ($row[2]!==null&&(!is_int($row[2])||$row[2]<0||$row[2]>$row[1]*.43+1||$row[0]==='Unclassified')))return false;
        $seen[$row[0]]=true;$seconds+=$row[1];
    }
    return abs($s['seconds']-$seconds)<=ceil(count($seen)/2);
}
// Use this scope-aware projection in every read path, including prior reports.
// After a downgrade, older detailed reports remain private until opted in again.
function vp3_fit_visible23(string $raw,string $grant):?array {
    if($grant==='')return null;
    $s=json_decode($raw,true,8);
    if(!is_array($s)||!vp3_fit_valid_summary_v1($s))return null;
    if(!isset($s['details'])||vp3_fit_detailed23($grant))return $s;
    unset($s['details']);
    $rows=[];$names=vp3_fit_moves23(false);
    foreach($s['moves'] as [$label,$time,$cal]){
        $n=in_array($label,$names,true)?$label:'Other';
        $rows[$n]??=[$n,0,null];$rows[$n][1]+=$time;
        if($cal!==null)$rows[$n][2]=($rows[$n][2]??0)+$cal;
    }
    $s['moves']=array_values($rows);
    return $s;
}
function vp3_fit_head_v30(PDO $db,int $owner,string $ref):array {
    // Use a current read even under MySQL REPEATABLE READ. Another writer
    // may have committed while this request waited for its approval lock.
    $lock=$db->inTransaction()&&$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $q=$db->prepare('SELECT revision,removed,digest FROM vp3_fit_revisions_v30 WHERE owner_id=? AND session_ref=?'.$lock);
    $q->execute([$owner,$ref]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    return ['revision'=>(int)($row['revision']??0),'removed'=>!empty($row['removed']),'digest'=>$row['digest']??''];
}
function vp3_fit_record_v30(PDO $db,int $owner,string $ref,int $revision,bool $removed,string $digest):void {
    $db->prepare('DELETE FROM vp3_fit_revisions_v30 WHERE owner_id=? AND session_ref=?')->execute([$owner,$ref]);
    $db->prepare('INSERT INTO vp3_fit_revisions_v30(owner_id,session_ref,revision,removed,digest) VALUES(?,?,?,?,?)')
        ->execute([$owner,$ref,$revision,(int)$removed,$digest]);
}

// Caller holds the current owner, connection and workout approval locks. The
// receiver accepts only the next revision or an exact retry of the current one.
// No room, joint identity or new partner field is part of this protocol.
function vp3_fit_apply_v30(PDO $db,int $owner,array $m):array {
    $op=$m['op'];
    $remove=$op==='workout-remove';
    $fields=['op','uid','ts','approval'];
    $ref=$op==='workout-send'?$m['summary']['ref']:($m['ref']??null);
    $validRef=static fn($v)=>is_string($v)&&preg_match('/^[a-f0-9]{64}$/D',$v);
    if(!$validRef($ref))throw new InvalidArgumentException('Invalid reference');
    $head=vp3_fit_head_v30($db,$owner,$ref);
    if($op==='workout-head'){
        if(array_diff(array_keys($m),[...$fields,'ref']))throw new InvalidArgumentException('Invalid request');
        return ['state'=>'ready','revision'=>$head['revision'],'removed'=>$head['removed']];
    }
    $rev=$m['revision']??null;
    $legacy=$m['legacyRef']??null;
    $allowed=$remove?['ref']:['summary','automatic'];
    if(array_diff(array_keys($m),[...$fields,'legacyRef','revision',...$allowed])||
        !is_int($rev)||$rev<1||$rev>9007199254740991||!$validRef($legacy)||$ref===$legacy||
        (!$remove&&!is_bool($m['automatic']??null)))throw new InvalidArgumentException('Invalid revision');
    $digest=$remove?'':hash('sha256',json_encode([$legacy,$m['summary']],JSON_THROW_ON_ERROR));
    $success=['state'=>$remove?'removed':'sent','revision'=>$rev];
    if($head['revision']===$rev&&$head['removed']===$remove&&hash_equals($head['digest'],$digest))return $success;
    if($head['revision']<0||$rev!==$head['revision']+1)return ['state'=>'stale'];
    $alias=vp3_fit_head_v30($db,$owner,$legacy);
    if($alias['revision']>0)return ['state'=>'stale'];
    if(!$remove&&$m['automatic']&&$head['revision']>0){
        // Automatic retries cannot restore a removed workout or overwrite a
        // correction. Allow narrowing an existing detail to its own summary.
        $lock=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$db->prepare('SELECT summary FROM vp3_fit_reports_v1 WHERE owner_id=? AND session_ref=?'.$lock);
        $q->execute([$owner,$ref]);
        $previous=(string)$q->fetchColumn();
        if($head['removed']||($digest!==$head['digest']&&
            vp3_fit_visible23($previous,'summary')!==$m['summary']))return ['state'=>'stale'];
    }
    $db->prepare('DELETE FROM vp3_fit_reports_v1 WHERE owner_id=? AND session_ref IN (?,?)')->execute([$owner,$ref,$legacy]);
    if(!$remove){
        $s=$m['summary'];
        $db->prepare('INSERT INTO vp3_fit_reports_v1(owner_id,session_ref,started,summary) VALUES(?,?,?,?)')
            ->execute([$owner,$ref,$s['started'],json_encode($s,JSON_THROW_ON_ERROR)]);
    }
    if(!$alias['revision']){
        // Retain the existing private Feed receipt on a legacy migration so
        // the next scheduled pass cannot emit another after-workout post.
        if(!$head['revision']&&schema_metadata_table_exists($db,'vp3_fit_post_v28')){
            $lock=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            $q=$db->prepare('SELECT 1 FROM vp3_fit_post_v28 WHERE owner_id=? AND post_key=?'.$lock);
            $q->execute([$owner,$ref]);
            if(!$q->fetchColumn())
                $db->prepare('UPDATE vp3_fit_post_v28 SET post_key=? WHERE owner_id=? AND post_key=?')->execute([$ref,$owner,$legacy]);
        }
        vp3_fit_record_v30($db,$owner,$legacy,-1,true,'');
    }
    vp3_fit_record_v30($db,$owner,$ref,$rev,$remove,$digest);
    return $success;
}

// Bind a dashboard withdrawal to the exact visible report, grant and
// revision. The browser never sees the underlying personal reference.
function vp3_fit_latest_v30(PDO $db,int $owner,string $grant,bool $lock=false):array {
    $suffix=$lock&&$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $q=$db->prepare('SELECT r.summary,v.revision FROM vp3_fit_reports_v1 r
        LEFT JOIN vp3_fit_revisions_v30 v ON v.owner_id=r.owner_id AND v.session_ref=r.session_ref
        WHERE r.owner_id=? ORDER BY r.started DESC,r.session_ref LIMIT 30'.$suffix);
    $q->execute([$owner]);
    $reports=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $summary=vp3_fit_visible23($row['summary'],$grant);
        if(!$summary)continue;
        $revision=(int)$row['revision'];
        $stamp=$revision>0?hash_hmac('sha256',$owner.'|'.$summary['ref'].'|'.$revision,$grant):'';
        $reports[]=[$summary,$revision,$stamp];
    }
    return $reports;
}
function vp3_fit_withdraw_v30(PDO $db,array $user,string $stamp):bool {
    if(!preg_match('/^[a-f0-9]{64}$/D',$stamp)||!vp3_fitness_private_v2($user))return false;
    $owner=(int)$user['id'];
    $db->beginTransaction();
    try{
        if(vp3_fit_access_v1($db,$user)==='available'&&($grant=vp3_fit_approval_v1($db,$owner,true))!==''){
            foreach(vp3_fit_latest_v30($db,$owner,$grant,true) as [$s,$rev,$current]){
                if(!hash_equals($current,$stamp))continue;
                $db->prepare('DELETE FROM vp3_fit_reports_v1 WHERE owner_id=? AND session_ref=?')->execute([$owner,$s['ref']]);
                vp3_fit_record_v30($db,$owner,$s['ref'],$rev+1,true,'');
                $db->commit();
                return true;
            }
        }
        $db->rollBack();
        return false;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function vp3_fit_receive_v1(PDO $db,string $secret,string $body,string $sig):array {
    if (strlen($secret)<32||strlen($body)>15360||!hash_equals(hash_hmac('sha256',"VP3-Fitness/13\n".$body,$secret),$sig))
        throw new InvalidArgumentException('Invalid request');
    $m=json_decode($body,true,8);
    if (!is_array($m)||!is_int($m['ts']??null)||abs(time()-$m['ts'])>90||!is_int($m['uid']??null)||$m['uid']<1||
        !in_array($m['op']??null,['check','send','workout-head','workout-send','workout-remove','confirm','meal','nutrition-check','nutrition-send','nutrition-remove','nutrition-detach'],true)) throw new InvalidArgumentException('Invalid request');
    $owner=$m['uid'];
    $q=$db->prepare('SELECT * FROM users WHERE id=? AND is_active=1');
    $q->execute([$owner]);$u=$q->fetch(PDO::FETCH_ASSOC);
    if (!$u)return ['state'=>'locked'];
    if ($m['op']==='confirm') {
        require_once __DIR__.'/fitness-connection-v2.php';
        return vp3_fitness_confirm_v2($db,$u,is_string($m['proof']??null)?$m['proof']:'');
    }
    if ($m['op']==='meal') {
        if (count($m)!==4 || !is_string($m['proof']??null)) return ['state'=>'locked'];
        require_once __DIR__.'/phone-meal-v1.php';
        return vp3_phone_meal_verify_v1($db,$u,$secret,$m['proof']);
    }
    $state=vp3_fit_access_v1($db,$u);
    if ($state!=='available')return ['state'=>$state];
    if (str_starts_with($m['op'],'nutrition-')) {
        require_once __DIR__.'/fitness-report-nutrition-v29.php';
        return vp3_nutrition_receive_v29($db,$u,$m);
    }
    if (!vp3_fit_schema_ready_v1($db)) return ['state'=>'consent'];
    $grant=vp3_fit_approval_v1($db,$owner);
    $key=vp3_fit_wire_key23($grant);
    if ($key==='')return ['state'=>'consent'];
    $versioned=vp3_fit_revisions_ready_v30($db);
    if ($m['op']==='check') return ['state'=>'ready','approval'=>$key,'canDetail'=>true,'detailed'=>vp3_fit_detailed23($grant),
        'workoutRevisions'=>$versioned];
    if (!$versioned&&$m['op']!=='send')return ['state'=>'unsupported'];
    if (!is_string($m['approval']??null))throw new InvalidArgumentException('Invalid approval');
    if(in_array($m['op'],['send','workout-send'],true)){
        $s=$m['summary']??[];
        if(is_array($s)&&array_key_exists('details',$s)&&!vp3_fit_detailed23($grant))return ['state'=>'consent'];
        if(!is_array($s)||!vp3_fit_valid_summary_v1($s))throw new InvalidArgumentException('Invalid summary');
    }
    $db->beginTransaction();
    try {
        $state=vp3_fit_access_v1($db,$u);
        if ($state!=='available') {
            $db->rollBack();
            return ['state'=>$state];
        }
        if (!hash_equals($key,$m['approval'])||!hash_equals($grant,vp3_fit_approval_v1($db,$owner,true))){
            $db->rollBack();return ['state'=>'consent'];
        }
        if($m['op']!=='send'){
            $result=vp3_fit_apply_v30($db,$owner,$m);
            $db->commit();
            return $result;
        }
        // A legacy sender remains valid for unversioned sessions only.
        if ($versioned&&vp3_fit_head_v30($db,$owner,$s['ref'])['revision']!==0){
            $db->rollBack();return ['state'=>'stale'];
        }
        $db->prepare('DELETE FROM vp3_fit_reports_v1 WHERE owner_id=? AND session_ref=?')->execute([$owner,$s['ref']]);
        $db->prepare('INSERT INTO vp3_fit_reports_v1 (owner_id,session_ref,started,summary) VALUES(?,?,?,?)')
           ->execute([$owner,$s['ref'],$s['started'],json_encode($s,JSON_THROW_ON_ERROR)]);
        $db->commit();
    }catch(Throwable $e){if ($db->inTransaction())$db->rollBack();throw $e;}
    return ['state'=>'sent'];
}
// Use the existing private, paged specialist evidence path. No user-entered
// text, identifiers, images or pose data are copied into the planning record.
function vp3_fitness_page_v1(PDO $db,array $scope,int $offset):array {
    if (!vp3_fit_schema_ready_v1($db)) return ['unconfigured',[],0,[]];
    require_once __DIR__.'/knowledge-retrieval-v162.php';
    if (!knowledge_retrieval_v162_owner_session($scope['user'],$scope['principal']))return ['unavailable',[],0,[]];
    $owner=(int)$scope['user']['id'];
    if (vp3_fit_access_v1($db,$scope['user'])!=='available'||vp3_fit_approval_v1($db,$owner)==='')return ['unconfigured',[],0,[]];
    [$rows,$next]=vp3_evidence_rows_v5($db,'SELECT summary FROM vp3_fit_reports_v1 WHERE owner_id=? ORDER BY started DESC,session_ref',[$owner],$offset);
    $reports=[];$grant=vp3_fit_approval_v1($db,$owner);
    foreach($rows as $row){
        $s=vp3_fit_visible23($row['summary'],$grant);
        if(!$s)continue;
        $facts=['day_utc'=>gmdate('Y-m-d',$s['started']),'tracked_seconds'=>$s['seconds'],
            'move_seconds_estimated_kcal'=>$s['moves'],'energy_is_estimate'=>true];
        if(isset($s['details']))$facts['strength']=vp3_fit_facts23($s['details']);
        if(!$offset&&!$reports)$facts['shared_progress']=vp3_fit_progress_v1($db,$scope['user']);
        $reports+=vp3_connected_observation_v5('fitness','workout_summary',[$owner,$s['ref']],[$facts],
            'tracked_workout','compare_activity_time',$facts);
    }
    if (!$reports&&!$offset)return ['unconfigured',[],0,[]];
    return vp3_evidence_page_result_v5($reports,$offset,$next,false);
}

// Manual review uses the same gated data as background review. It neither
// queues an initiative nor requests an external AI provider.
function vp3_fit_brief_v1(PDO $db,array $user):array {
    if (vp3_fit_access_v1($db,$user)!=='available'||vp3_fit_approval_v1($db,(int)$user['id'])==='')return [];
    $q=$db->prepare('SELECT summary FROM vp3_fit_reports_v1 WHERE owner_id=? ORDER BY started DESC,session_ref LIMIT 2');
    $q->execute([(int)$user['id']]);
    $sessions=[];$grant=vp3_fit_approval_v1($db,(int)$user['id']);
    foreach($q->fetchAll(PDO::FETCH_COLUMN) as $json){
        $s=vp3_fit_visible23($json,$grant);
        if($s)$sessions[]=$s;
    }
    if (!$sessions)return [];
    $now=$sessions[0];
    $timing=array_column($now['moves'],1,0);
    $seconds=$now['seconds'];
    $unknown=$timing['Unclassified']??0;
    unset($timing['Unclassified']);
    arsort($timing);
    $lines=['The latest shared workout on '.gmdate('M j, Y H:i',$now['started'])." UTC includes $seconds tracked seconds."];
    if (!empty($sessions[1])){
        $change=$seconds-$sessions[1]['seconds'];
        $lines[]=$change===0?'Your last two workouts had the same tracked time.':abs($change).' seconds '.($change>0?'more':'less').' than the shared workout on '.gmdate('M j, Y H:i',$sessions[1]['started']).' UTC. Different exercises can change the total.';
    }
    if ($unknown>0)$lines[]="$unknown seconds could not be labeled. Check the camera angle and review the clip with your coach.";
    $move=array_key_first($timing);
    if ($move!==null&&$timing[$move]>0){
        $name=$move==='Other'?'Custom or freestanding activity':$move;
        $lines[]=$name.' accounted for '.$timing[$move].' seconds.';
        $lines[]=match($move){
            'Bicycle','High bicycle'=>'For your next replay, watch where the two legs change direction. Compare the timing on each side.',
            'Double tuck','Rolling tuck'=>'Watch the return phase in slow motion. Do both knees travel together?',
            'Seated curl','Leg extension'=>'Check the start and end of each repetition in side view. Compare the outward and return phases.',
            'Bent-knee hold','Seated hold'=>'Check the length of each uninterrupted hold. The camera can lose sight of a joint during a hold.',
            default=>'Choose one movement and compare its slow replay with the guide before your next workout.'
        };
    }
    if(isset($now['details']))$lines=array_merge($lines,vp3_fit_compare23($db,$user,$now));
    return $lines;
}

// Anchor both periods to the latest shared report. Late uploads and a
// week with no shares must not look like falling activity or a missed goal.
// A scheduled review can instead supply an exclusive local-day boundary.
// Calendar subtraction respects both 23-hour and 25-hour local days.
function vp3_fit_progress_v1(PDO $db,array $user,?DateTimeImmutable $until=null):array {
    $id=(int)($user['id']??0);
    if (vp3_fit_access_v1($db,$user)!=='available'||vp3_fit_approval_v1($db,$id)==='')return [];
    if($until===null){
        $q=$db->prepare('SELECT MAX(started) FROM vp3_fit_reports_v1 WHERE owner_id=?');
        $q->execute([$id]);
        $last=(int)$q->fetchColumn();
        if (!$last)return [];
        $until=(new DateTimeImmutable('@'.$last))->setTimezone(new DateTimeZone('UTC'))->modify('+1 day');
    }
    $until=$until->setTime(0,0);
    $end=$until->getTimestamp();
    $start=$until->modify('-7 days');
    $before=$until->modify('-14 days');
    $q=$db->prepare('SELECT summary FROM vp3_fit_reports_v1 WHERE owner_id=? AND started>=? AND started<? ORDER BY started DESC,session_ref');
    $q->execute([$id,$before->getTimestamp(),$end]);
    $totals=[0,0];$counts=[0,0];$moves=[];$unlabeled=0;
    $grant=vp3_fit_approval_v1($db,$id);
    $strength=array_fill(0,2,['reports'=>0,'sets'=>0,'reps'=>0,'effort'=>0,'volume_lb'=>0]);
    while(($raw=$q->fetchColumn())!==false){
        $s=vp3_fit_visible23($raw,$grant);
        if(!$s)continue;
        $i=(int)($s['started']<$start->getTimestamp());
        if(isset($s['details'])){
            $d=$s['details'];$strength[$i]['reports']++;
            $strength[$i]['sets']+=$d['totalSets'];$strength[$i]['reps']+=$d['totalReps'];
            $strength[$i]['effort']=round($strength[$i]['effort']+$d['effort'],1);
            $strength[$i]['volume_lb']=round($strength[$i]['volume_lb']+$d['totalVolume'],1);
        }
        $totals[$i]+=$s['seconds'];$counts[$i]++;
        foreach($s['moves'] as [$move,$seconds]){
            if($move==='Unclassified'&&!$i)$unlabeled+=$seconds;
            if($seconds<1||$move==='Other'||$move==='Unclassified')continue;
            $moves[$move]??=[0,0,0];
            $moves[$move][$i]+=$seconds;
            if(!$i)$moves[$move][2]++;
        }
    }
    if(!$counts[0])return [];
    uasort($moves,static fn($a,$b)=>$b[0]<=>$a[0]);
    $lead=array_key_first($moves);
    if($lead!==null&&!$moves[$lead][0])$lead=null;
    $tip=match(true){
        $unlabeled>=.1*$totals[0]=>'review_unknown',
        $lead===null=>'review_recordings',
        $moves[$lead][2]>=2=>'compare_repeat',
        default=>'repeat_for_comparison'
    };
    return ['ending_utc'=>gmdate('Y-m-d',$end-1),'zone'=>$until->getTimezone()->getName(),
        'start_day'=>$start->format('Y-m-d'),'end_day'=>$until->modify('-1 day')->format('Y-m-d'),
        'prior_start_day'=>$before->format('Y-m-d'),'prior_end_day'=>$start->modify('-1 day')->format('Y-m-d'),
        'last_7_days_seconds'=>$totals[0],
        'prior_7_days_seconds'=>$counts[1]?$totals[1]:null,'last_7_days_reports'=>$counts[0],
        'prior_7_days_reports'=>$counts[1],'top_move'=>$lead,'move_timing'=>$moves,
        'unknown_seconds'=>$unlabeled,'suggested_review'=>$tip]+
        (($strength[0]['reports']||$strength[1]['reports'])?['detailed_weeks'=>$strength]:[]);
}

function vp3_fit_answers_v1(array $p):array {
    if(!$p)return [];
    $current=$p['last_7_days_seconds'];$previous=$p['prior_7_days_seconds'];
    $count=$p['last_7_days_reports'];$then=$p['prior_7_days_reports'];
    $summary="From {$p['start_day']} to {$p['end_day']} {$p['zone']} you shared $current seconds across $count ".($count===1?'workout.':'workouts.');
    if($previous===null)$summary.=' There are no shared workouts for the preceding week to compare.';
    else $summary.=" From {$p['prior_start_day']} to {$p['prior_end_day']} you shared $previous seconds across $then ".($then===1?'workout. ':'workouts. ').($current===$previous?'Both totals match.':'The difference is '.abs($current-$previous).' seconds '.($current>$previous?'more.':'less.'));
    $summary.=' This covers shared reports only. Unshared days are unknown.';
    $lead=$p['top_move'];$timing='I don’t have a named exercise for this week. Custom exercises are grouped under Other.';
    if($lead!==null){
        [$now,$before,$n]=$p['move_timing'][$lead];
        $timing="$lead accounts for the most named time, $now seconds across $n ".($n===1?'workout.':'workouts.');
        if($before)$timing.=" You shared $before seconds of this move the week before.";
    }
    $tip=match($p['suggested_review']){
        'review_unknown'=>$p['unknown_seconds'].' seconds were unclassified. Review those sections with your coach before using them as examples.',
        'compare_repeat'=>"Compare two $lead recordings. Watch the return phase at half speed and check whether the mesh follows each change of direction.",
        'repeat_for_comparison'=>"For a useful comparison, select $lead in your next routine and record it from the same camera angle.",
        default=>'Review a recording with your coach. Save a clear example of each new move to help the tracker recognize it.'
    };
    return [$summary,$timing,$tip];
}

function vp3_fit_pattern23(int $code):string {
    return match($code){1=>'Left',2=>'Right',3=>'Alternating',4=>'Both',default=>'Mixed'};
}
function vp3_fit_facts23(array $d):array {
    $muscles=[];
    foreach(vp3_fit_muscles23() as $i=>$name){
        [$l,$r]=[$d['muscles'][$i*2],$d['muscles'][$i*2+1]];
        if($l||$r)$muscles[$name]=['left'=>$l,'right'=>$r];
    }
    $sets=[];
    foreach(array_slice($d['sets'],-4) as $s){
        $sets[]=['exercise'=>$s[0],'pattern'=>vp3_fit_pattern23($s[1]),'assigned_lb_left'=>$s[2],
            'assigned_lb_right'=>$s[3],'reps'=>$s[4],'moving_seconds'=>$s[5],'mean_range_deg'=>$s[6],
            'effort_points'=>$s[7],'left_range_deg'=>$s[8],'right_range_deg'=>$s[9]];
    }
    return ['detected_sets'=>$d['totalSets'],'detected_reps'=>$d['totalReps'],'assigned_volume_lb'=>$d['totalVolume'],
            'estimated_effort_points'=>$d['effort'],'estimated_muscle_seconds'=>$muscles,'recent_sets'=>$sets,'estimates_only'=>true];
}
function vp3_fit_compare23(PDO $db,array $user,array $now):array {
    $owner=(int)($user['id']??0);
    if(vp3_fit_access_v1($db,$user)!=='available'||!isset($now['details']))return [];
    $grant=vp3_fit_approval_v1($db,$owner);
    if(!vp3_fit_detailed23($grant))return [];
    $d=$now['details'];
    $lines=[];
    if($d['totalReps'])$lines[]="The tracker counted {$d['totalReps']} reps across {$d['totalSets']} ".($d['totalSets']===1?'set.':'sets.');
    $muscles=vp3_fit_facts23($d)['estimated_muscle_seconds'];
    if($muscles){
        uasort($muscles,static fn($a,$b)=>max($b)<=>max($a));
        $top=array_key_first($muscles);$pair=$muscles[$top];
        $lines[]="$top had the longest estimated engagement on one side. The estimate was {$pair['left']} s left and {$pair['right']} s right.";
    }
    // Compare the latest repeatable sets. Unknown loads, mixtures of patterns
    // and single reps do not support a like-for-like comparison.
    $key=static function(array $s):?string {
        if($s[1]>4||$s[4]<3||$s[5]<=0||$s[6]<12||$s[6]>180)return null;
        if(($s[1]!==2&&$s[2]===null)||($s[1]!==1&&$s[3]===null))return null;
        return json_encode(array_slice($s,0,4));
    };
    $sets=[];
    foreach($d['sets'] as $s)if(($k=$key($s))!==null)$sets[$k]=$s;
    if(!$sets)return $lines;
    $q=$db->prepare('SELECT summary FROM vp3_fit_reports_v1 WHERE owner_id=? AND started<? ORDER BY started DESC,session_ref LIMIT 30');
    $q->execute([$owner,$now['started']]);
    foreach($q->fetchAll(PDO::FETCH_COLUMN) as $raw){
        $prior=vp3_fit_visible23($raw,$grant);
        if(!isset($prior['details'])||$prior['ref']===$now['ref'])continue;
        foreach(array_reverse($prior['details']['sets']) as $p){
            $k=$key($p);if($k===null||!isset($sets[$k]))continue;
            $n=$sets[$k];$date=gmdate('M j, Y',$prior['started']);
            $sec=round($n[5]/$n[4],2);$before=round($p[5]/$p[4],2);
            $lines[]=$n[0].' · '.vp3_fit_pattern23($n[1])." · Same assigned load as $date UTC. Moving time per rep averaged $sec s versus $before s. Mean range was {$n[6]}° versus {$p[6]}°. Only the exercise label, sides and assigned load are matched. Check station and camera coverage in Fitness before comparing performance.";
            return $lines;
        }
    }
    $lines[]='No matching set in the last 30 shared workouts. Each set needs at least three detected reps, 12–180° mean range, the same exercise label, sides and known assigned weights.';
    return $lines;
}
