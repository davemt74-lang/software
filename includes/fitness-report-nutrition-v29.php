<?php
declare(strict_types=1);

// Optional storage. Settings installs this outside a transaction. An upgrade
// must not reinterpret a workout approval or a phone invitation as consent.
function vp3_nutrition_install_v29(PDO $db):void
{
    if (vp3_nutrition_ready_v29($db)) return;
    if ($db->inTransaction()) throw new LogicException('Install nutrition outside a transaction.');
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $engine=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
    $index=$mysql?', INDEX idx_fit_digest_v29(next_check,owner_id)':'';
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_fit_nutrition_v29 (
        owner_id INT UNSIGNED PRIMARY KEY, approval CHAR(48) NOT NULL, revision CHAR(32) NOT NULL,
        policy_stamp CHAR(64) NOT NULL DEFAULT '', zone_name VARCHAR(80) NOT NULL DEFAULT 'UTC',
        clock_time CHAR(5) NOT NULL DEFAULT '09:00', digest_start BIGINT NOT NULL DEFAULT 0,
        next_check BIGINT NOT NULL DEFAULT 0,
        FOREIGN KEY(owner_id) REFERENCES users(id) ON DELETE CASCADE".$index.")".$engine);
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_fit_days_v29 (
        owner_id INT UNSIGNED NOT NULL, meal_day CHAR(10) NOT NULL, revision BIGINT NOT NULL,
        summary TEXT NULL, PRIMARY KEY(owner_id,meal_day),
        FOREIGN KEY(owner_id) REFERENCES vp3_fit_nutrition_v29(owner_id) ON DELETE CASCADE)".$engine);
}

function vp3_nutrition_ready_v29(PDO $db):bool
{
    return schema_metadata_table_exists($db,'vp3_fit_nutrition_v29') && schema_metadata_table_exists($db,'vp3_fit_days_v29');
}

function vp3_nutrition_settings_v29(PDO $db,int $owner,bool $lock=false):array
{
    if (!vp3_nutrition_ready_v29($db)) return [];
    $suffix=$lock && $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $q=$db->prepare('SELECT * FROM vp3_fit_nutrition_v29 WHERE owner_id=?'.$suffix);
    $q->execute([$owner]);
    return $q->fetch(PDO::FETCH_ASSOC)?:[];
}

function vp3_nutrition_grant_v29(PDO $db,int $owner,bool $lock=false):string
{
    $grant=vp3_nutrition_settings_v29($db,$owner,$lock)['approval']??'';
    return preg_match('/^[a-f0-9]{48}$/D',$grant)?$grant:'';
}

function vp3_nutrition_clear_v29(PDO $db,int $owner):void
{
    if (!vp3_nutrition_ready_v29($db)) return;
    $db->prepare('DELETE FROM vp3_fit_days_v29 WHERE owner_id=?')->execute([$owner]);
    $db->prepare('DELETE FROM vp3_fit_nutrition_v29 WHERE owner_id=?')->execute([$owner]);
    if (schema_metadata_table_exists($db,'vp3_fit_post_v28')) {
        $db->prepare("DELETE FROM vp3_fit_post_v28 WHERE owner_id=? AND post_key LIKE 'diet-%'")->execute([$owner]);
    }
}

function vp3_nutrition_choice_v29(PDO $db,array $user,string $op,string $revision):bool
{
    if (!vp3_fitness_private_v2($user)||!in_array($op,['nutrition-allow','nutrition-pause','nutrition-clear'],true)) return false;
    $owner=(int)$user['id'];
    $db->beginTransaction();
    try {
        if ($op==='nutrition-allow' && vp3_fit_access_v1($db,$user)!=='available') {
            $db->rollBack();
            return false;
        }
        $old=vp3_nutrition_settings_v29($db,$owner,true);
        if (!hash_equals($old['revision']??'',$revision) || ($op==='nutrition-allow' && !empty($old['approval']))) {
            $db->rollBack();
            return false;
        }
        // A paused copy can be stale. Never make it visible again on a new approval.
        if ($op==='nutrition-pause') {
            $db->prepare("UPDATE vp3_fit_nutrition_v29 SET approval='',revision=?,digest_start=0,next_check=0,policy_stamp='' WHERE owner_id=?")
                ->execute([bin2hex(random_bytes(16)),$owner]);
        } else {
            vp3_nutrition_clear_v29($db,$owner);
            if ($op==='nutrition-allow') {
                $db->prepare('INSERT INTO vp3_fit_nutrition_v29(owner_id,approval,revision) VALUES(?,?,?)')
                    ->execute([$owner,bin2hex(random_bytes(24)),bin2hex(random_bytes(16))]);
            }
        }
        $db->commit();
        return true;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

const VP3_NUTRIENTS_V29=['kcal'=>'kcal','protein'=>'g protein','carbs'=>'g carbs','fat'=>'g fat',
    'fiber'=>'g fiber','sugar'=>'g sugar','sodium'=>'mg sodium'];

function vp3_nutrition_valid_v29(mixed $s,bool $remove=false):bool
{
    if (!is_array($s)||!is_string($s['day']??null)||!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$s['day'],$m)
        || !checkdate((int)$m[2],(int)$m[3],(int)$m[1]) || !is_int($s['revision']??null)
        || $s['revision']<1 || $s['revision']>9007199254740991) return false;
    if ($remove) return count($s)===2;
    if (count($s)!==8 || !is_string($s['zone']??null) || strlen($s['zone'])>80
        || !in_array($s['zone'],DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC),true)
        || !is_array($s['totals']??null) || count($s['totals'])!==count(VP3_NUTRIENTS_V29)) return false;
    foreach (['meals'=>100,'items'=>10000,'waterMl'=>1000000,'drinkMl'=>1000000] as $field=>$max) {
        if (!is_int($s[$field]??null)||$s[$field]<0||$s[$field]>$max) return false;
    }
    if (!$s['meals']) return false;
    foreach (VP3_NUTRIENTS_V29 as $key=>$unit) {
        $v=$s['totals'][$key]??null;
        if (!is_array($v)||count($v)!==3||!is_int($v['known']??null)||$v['known']<0||$v['known']>$s['items']
            || !is_bool($v['partial']??null) || !array_key_exists('value',$v)) return false;
        $n=$v['value'];
        if ($n===null) {
            if ($v['known']!==0) return false;
        } elseif (!$v['known'] || (!is_float($n)&&!is_int($n))||!is_finite($n)||$n<0||$n>1e11
            || ($v['known']<$s['items']&&!$v['partial'])) return false;
    }
    return true;
}

// Signed transport only. Reject out-of-order replacements, including delayed
// retries after deletion. A tombstone contains no totals, zone or meal details.
function vp3_nutrition_receive_v29(PDO $db,array $u,array $m):array
{
    $owner=(int)$u['id'];
    // A local unlink carries the same signed identity as a report plus the
    // settings revision. A delayed unlink cannot clear a fresh authorization.
    if ($m['op']==='nutrition-detach') {
        if (count($m)!==4 || !is_string($m['revision']??null) || !preg_match('/^[a-f0-9]{32}$/D',$m['revision']))
            throw new InvalidArgumentException('Invalid unlink request.');
        return ['state'=>vp3_nutrition_choice_v29($db,$u,'nutrition-clear',$m['revision'])?'removed':'stale'];
    }
    $remove=$m['op']==='nutrition-remove';
    $check=$m['op']==='nutrition-check';
    if ($check?count($m)!==3:(count($m)!==5||!is_string($m['approval']??null)||!vp3_nutrition_valid_v29($m['summary']??null,$remove))) {
        throw new InvalidArgumentException('Invalid nutrition report.');
    }
    if (!vp3_nutrition_ready_v29($db)) return ['state'=>'consent'];
    if ($check) {
        $settings=vp3_nutrition_settings_v29($db,$owner);
        $grant=$settings['approval']??'';
        $result=$grant===''?['state'=>'consent']:['state'=>'ready','approval'=>$grant];
        if ($settings) $result['revision']=$settings['revision'];
        return $result;
    }
    $s=$m['summary'];
    $db->beginTransaction();
    try {
        $state=vp3_fit_access_v1($db,$u);
        $grant=vp3_nutrition_grant_v29($db,$owner,true);
        if ($state!=='available'||$grant===''||!hash_equals($grant,$m['approval'])) {
            $db->rollBack();
            return ['state'=>$state==='available'?'consent':$state];
        }
        $args=[$owner,$s['day']];
        $q=$db->prepare('SELECT revision,summary FROM vp3_fit_days_v29 WHERE owner_id=? AND meal_day=?'
            .($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
        $q->execute($args);
        $old=$q->fetch(PDO::FETCH_ASSOC);
        $raw=$remove?null:json_encode($s,JSON_THROW_ON_ERROR);
        if ($old && (int)$old['revision']>=$s['revision']) {
            $db->rollBack();
            return ['state'=>(int)$old['revision']===$s['revision'] && $old['summary']===$raw?'sent':'stale'];
        }
        $db->prepare('DELETE FROM vp3_fit_days_v29 WHERE owner_id=? AND meal_day=?')->execute($args);
        $db->prepare('INSERT INTO vp3_fit_days_v29(owner_id,meal_day,revision,summary) VALUES(?,?,?,?)')
            ->execute([$owner,$s['day'],$s['revision'],$raw]);
        $db->commit();
        return ['state'=>'sent'];
    } catch(Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

// Only private, deterministic views read these facts. Never append nutrition
// totals to generic connected evidence, cached prompts or persisted Chat text.
function vp3_nutrition_days_v29(PDO $db,array $user,string $grant,?string $end=null,int $length=7):array
{
    $owner=(int)$user['id'];
    if (!$grant || vp3_fit_access_v1($db,$user)!=='available' || !hash_equals($grant,vp3_nutrition_grant_v29($db,$owner))) return [];
    if ($end===null) {
        $q=$db->prepare('SELECT MAX(meal_day) FROM vp3_fit_days_v29 WHERE owner_id=? AND summary IS NOT NULL');
        $q->execute([$owner]);
        $end=$q->fetchColumn();
        if (!$end) return [];
    }
    $from=(new DateTimeImmutable($end,new DateTimeZone('UTC')))->modify('-'.(min(31,max(1,$length))-1).' days')->format('Y-m-d');
    $q=$db->prepare('SELECT meal_day,revision,summary FROM vp3_fit_days_v29
        WHERE owner_id=? AND meal_day BETWEEN ? AND ? AND summary IS NOT NULL ORDER BY meal_day DESC');
    $q->execute([$owner,$from,$end]);
    $days=[];
    while ($row=$q->fetch(PDO::FETCH_ASSOC)) {
        $day=json_decode($row['summary'],true,6);
        if (vp3_nutrition_valid_v29($day) && $day['day']===$row['meal_day'] && $day['revision']===(int)$row['revision']) $days[]=$day;
    }
    return hash_equals($grant,vp3_nutrition_grant_v29($db,$owner))?$days:[];
}

function vp3_nutrition_lines_v29(array $days,int $length=7):array
{
    if (!$days) return [];
    $last=$days[0]['day'];
    $zones=implode(', ',array_unique(array_column($days,'zone')));
    $lines=[count($days)." of $length diary days shared through $last ($zones). Missing days are unknown."];
    $known=[];$missing=[];
    foreach (VP3_NUTRIENTS_V29 as $key=>$unit) {
        $value=0;$n=0;$incomplete=0;
        foreach ($days as $s) {
            $v=$s['totals'][$key];
            if ($v['value']!==null) {$value+=$v['value'];$n++;}
            if ($v['value']===null || $v['partial']) $incomplete++;
        }
        if ($n) $known[]=round($value,2)." $unit".($incomplete?' (partial)':'');
        if ($incomplete) $missing[]="$key $incomplete";
    }
    $lines[]='Logged totals · '.($known?implode(', ',$known):'no known nutrients').'.';
    if ($missing) $lines[]='Days with incomplete or missing values · '.implode(', ',$missing).'.';
    $lines[]='Recorded water · '.array_sum(array_column($days,'waterMl')).' ml. Other drinks · '.array_sum(array_column($days,'drinkMl')).' ml.';
    if ($length>1 && count($days)>1) {
        $lines[]='Daily breakdown · '.implode(' · ',array_map(static function($d){
            $v=$d['totals']['kcal'];
            return $d['day'].' '.($v['value']===null?'unknown':$v['value'].' kcal'.($v['partial']?' (partial)':''));
        },$days));
    }
    return $lines;
}
