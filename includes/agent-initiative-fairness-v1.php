<?php
declare(strict_types=1);
require_once __DIR__.'/agent-specialist-catalog-v1.php';

/** Only the server-stamped identity affects rotation. A legacy unstamped
 * preparation shares the coordinator's fallback slot. No execution authority. */
function vp3_initiative_fair_role_sql_v1(PDO $pdo,string $prefix='r.'):string
{
    $goal=$prefix.'goal';
    $value=static function(string $path)use($pdo,$goal):string{
        $sql="JSON_EXTRACT(CASE WHEN JSON_VALID($goal) THEN $goal ELSE '{}' END,'$.$path')";
        return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?$sql:"JSON_UNQUOTE($sql)";
    };
    return "COALESCE(".$value('_specialist_management.id').','.$value('_role_guard_v3.role').",'ob1')";
}

function vp3_initiative_fair_role_v1(array $run):string
{
    $goal=json_decode((string)$run['goal'],true);
    $role=$goal['_specialist_management']['id']??$goal['_role_guard_v3']['role']??null;
    return is_string($role)?$role:'ob1';
}

/** Older hosts can still rotate turns without the per-role window ranking. */
function vp3_initiative_fair_windows_v1(PDO $pdo):bool
{
    $version=(string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')return version_compare($version,'3.25.0','>=');
    $maria=stripos($version,'MariaDB')!==false;
    if($maria&&str_starts_with($version,'5.5.5-'))$version=substr($version,6);
    return preg_match('/^[0-9]+[.][0-9]+[.][0-9]+/',$version,$v)
        &&version_compare($v[0],$maria?'10.2.0':'8.0.2','>=');
}

/**
 * Before LIMIT, put one overdue preparation and one assessment at the head
 * of the regular priority band. Then show one job per role before repeats.
 * Rotate past the last specialist served, preserving age order within a role.
 * On a cold start the oldest preparation goes first. Urgent work stays ahead.
 * All SQL arguments are internal fragments, never saved job or request text.
 */
function vp3_initiative_fair_order_v1(PDO $pdo,int $owner,string $eligible,string $prefix='r.',string $within='r.created_at,r.id'):string
{
    $turn=agent_job_window_v2('initiative-fair-turn:'.$owner)>0?'initiative.plan':'initiative.prepare';
    $last=agent_job_window_v2('initiative-fair-role:'.$owner);
    $roles=array_keys(vp3_specialist_catalog_v1());
    $roles[]='ob1';
    $capability=$prefix.'capability_key';
    $kind="CASE WHEN ($eligible) THEN $capability ELSE '' END";
    $role="CASE WHEN ($eligible) AND $capability='initiative.prepare' THEN ".vp3_initiative_fair_role_sql_v1($pdo,$prefix)." ELSE '' END";
    $ring='';
    if(isset($roles[$last-1])){
        $after=$pdo->quote($roles[$last-1]);
        $ring="CASE WHEN $role>$after THEN 0 ELSE 1 END, $role, ";
    }
    $order='';
    if(vp3_initiative_fair_windows_v1($pdo)){
        $order="CASE WHEN ($eligible) AND ROW_NUMBER() OVER (PARTITION BY $kind ORDER BY $ring$within)>1 THEN 1 ELSE 0 END,
            CASE WHEN ($eligible) THEN ROW_NUMBER() OVER (PARTITION BY $kind,$role ORDER BY $within) ELSE 1 END, ";
    }
    return $order."CASE WHEN ($eligible) AND $capability<>'$turn' THEN 1 ELSE 0 END, ".$ring;
}

/** Shared browser/worker hints advance only after a successful claim. */
function vp3_initiative_fair_claim_v1(int $owner,string $capability,string $role):void
{
    if(!in_array($capability,['initiative.plan','initiative.prepare'],true))return;
    if($capability==='initiative.prepare'){
        $roles=array_keys(vp3_specialist_catalog_v1());
        $index=array_search($role,$roles,true);
        agent_job_window_v2('initiative-fair-role:'.$owner,1+($index===false?count($roles):$index));
    }
    agent_job_window_v2('initiative-fair-turn:'.$owner,$capability==='initiative.prepare'?1:0);
}

/** A native deadline can move through both bands while the queue waits.
 * Never rewrite a stored priority or let an expired hint authorize a job.
 * The caller supplies only internal aliases and priority expressions. */
function vp3_deadline_priority_sql_v9(PDO $pdo,string $prefix='r.'):string
{
    $p=$prefix.'work_priority';
    $g=$prefix.'goal';
    $raw="JSON_EXTRACT(CASE WHEN JSON_VALID($g) THEN $g ELSE '{}' END,'$._deadline_v9')";
    $epoch=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ?"CAST($raw AS INTEGER)":"CAST(JSON_UNQUOTE($raw) AS SIGNED)";
    $now=time();
    $ten=$now+600;
    $hour=$now+3600;
    // The numeric priority of an explicit owner override must survive. The
    // automatically assigned high coordination lane outranks ordinary work,
    // but a verified setup due within ten minutes takes the first free slot.
    // A fractional tie-break puts the nearest deadline first within a band.
    $tool="JSON_EXTRACT(CASE WHEN JSON_VALID($g) THEN $g ELSE '{}' END,'$.tool')";
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite')$tool="JSON_UNQUOTE($tool)";
    $auto="($p=20 AND $tool='coordination.review')";
    return "CASE WHEN ".$prefix."source_kind='agent_initiative' AND ".$prefix."execution_target='cloud'
        AND ".$prefix."capability_key IN ('initiative.plan','initiative.prepare') THEN CASE
          WHEN ($p IN (10,14,18) OR $auto) AND $epoch>$now AND $epoch<=$ten
            THEN 18+($ten-$epoch)/1000.0
          WHEN $auto THEN 17
          WHEN $p IN (10,14,18) AND $epoch>0 THEN
            CASE WHEN $epoch>$now AND $epoch<=$hour THEN 14+($hour-$epoch)/10000.0 ELSE 10 END
          ELSE $p END ELSE $p END";
}

/** Strictly supplemental work. The first round still services every task
 * family. Extra turns are only for distinct autonomous specialists and OB1.
 * Active leases count toward capacity even if they came from another runner. */
function vp3_independent_roles_v9(PDO $pdo,int $owner,array $served,bool $requireActive=false):?array
{
    if($owner<1||$pdo->inTransaction())return null;
    $q=$pdo->prepare("SELECT source_kind,capability_key,goal FROM agent_workflow_runs
        WHERE owner_user_id=? AND status='executing' AND execution_target='cloud'
        AND lease_expires_at>=UTC_TIMESTAMP() LIMIT 4");
    $q->execute([$owner]);
    $active=$q->fetchAll(PDO::FETCH_ASSOC);
    if(count($active)>=4||($requireActive&&!$active))return null;
    foreach($active as $run){
        if($run['source_kind']!=='agent_initiative'
            ||!in_array($run['capability_key'],['initiative.prepare','initiative.plan'],true))return null;
        $served[]=vp3_initiative_fair_role_v1($run);
    }
    $served=array_unique($served);
    if(!$served)return null;
    return array_values(array_diff([...array_keys(vp3_specialist_catalog_v1()),'ob1'],$served));
}
