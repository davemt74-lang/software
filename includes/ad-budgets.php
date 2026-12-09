<?php
declare(strict_types=1);

final class AdRenderBudgetUnavailable extends DomainException {}

/** Replay only local placement or click work when the database rolls back a competing writer. */
function ad_placement_tx(PDO $db,callable $action): mixed
{
    if($db->inTransaction())return $action();
    for($attempt=1;;$attempt++){
        try{return ad_tx($db,$action);}
        catch(PDOException $e){
            if($attempt>=3||!in_array((int)($e->errorInfo[1]??0),[1020,1213],true))throw $e;
        }
    }
}

function ad_budget_install(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_ad_budgets (
        campaign CHAR(32) PRIMARY KEY, version INT NOT NULL DEFAULT 0, paused INT NOT NULL DEFAULT 0,
        daily_cap BIGINT NULL, lifetime_cap BIGINT NULL, spent BIGINT NOT NULL DEFAULT 0,
        day_start BIGINT NOT NULL DEFAULT 0, day_spent BIGINT NOT NULL DEFAULT 0)");
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_ad_budget_notices (campaign CHAR(32) NOT NULL,
        scope_kind VARCHAR(8) NOT NULL, period BIGINT NOT NULL, tier INT NOT NULL, PRIMARY KEY(campaign,scope_kind))");
    $day=ad_utc_day(time());
    // Seed only missing rows from posted spend. A repeated upgrade must preserve caps and current balances.
    ad_query($db,"INSERT INTO vp3_ad_budgets(campaign,spent,day_start,day_spent)
        SELECT c.id,COALESCE(SUM(e.gross),0),?,COALESCE(SUM(CASE WHEN e.created_at>=? THEN e.gross ELSE 0 END),0)
        FROM vp3_ad_campaigns_v1 c LEFT JOIN vp3_ad_budgets b ON b.campaign=c.id
        LEFT JOIN vp3_ad_events e ON e.campaign=c.id AND e.kind IN ('render','click')
        WHERE b.campaign IS NULL GROUP BY c.id",[$day,$day]);
}
function ad_utc_day(int $now): int {return intdiv($now,86400)*86400;}

function ad_budget_read(PDO $db,string $campaign,bool $lock=false): array
{
    $row=ad_row($db,'SELECT * FROM vp3_ad_budgets WHERE campaign=?'.($lock?ad_lock($db):''),[$campaign]);
    return $row+['daily_cap'=>null,'lifetime_cap'=>null,'paused'=>0,'version'=>0,'spent'=>0,'day_start'=>0,'day_spent'=>0];
}

function ad_budget_save(PDO $db,int $owner,string $id,array $input): void
{
    $cap=static function(string $name)use($input):?int{
        if(!isset($input[$name])||!is_string($input[$name]))throw new InvalidArgumentException('Enter both limits, or leave them blank for unlimited.');
        $v=trim($input[$name]);return $v===''?null:vp3_ad_cents($v);
    };
    $daily=$cap('daily_cap');$lifetime=$cap('lifetime_cap');
    $version=filter_var($input['budget_version']??null,FILTER_VALIDATE_INT);
    if($version===false||$version<0)throw new InvalidArgumentException('Reopen the campaign budget.');
    ad_tx($db,static function()use($db,$owner,$id,$input,$daily,$lifetime,$version){
        if(!ad_row($db,'SELECT id FROM vp3_ad_campaigns_v1 WHERE id=? AND owner_user_id=?'.ad_lock($db),[$id,$owner]))
            throw new DomainException('Campaign unavailable.',404);
        $prior=ad_budget_read($db,$id,true);
        foreach(['daily'=>$daily,'lifetime'=>$lifetime] as $kind=>$limit){
            $old=$prior[$kind.'_cap'];
            if(($old===null?null:(int)$old)!==$limit)ad_query($db,'DELETE FROM vp3_ad_budget_notices WHERE campaign=? AND scope_kind=?',[$id,$kind]);
        }
        $q=ad_query($db,'UPDATE vp3_ad_budgets SET daily_cap=?,lifetime_cap=?,paused=?,version=version+1 WHERE campaign=? AND version=?',
            [$daily,$lifetime,isset($input['budget_paused'])?1:0,$id,$version]);
        if($q->rowCount()!==1)throw new DomainException('Budget settings changed. Reopen this campaign before saving.',409);
    });
}

function ad_delivery_cost(int $render, int $click): int
{
    return $render > 0 ? $render : $click;
}

/** Return every budget rule that prevents this charge, including an independent delivery pause. */
function ad_budget_blockers(array $budget, int $cost, int $day): array
{
    $blocked = [];
    if ((int)$budget['paused']) $blocked[] = 'budget_pause';
    if ($cost === 0) return $blocked;

    $today = (int)$budget['day_start'] === $day ? (int)$budget['day_spent'] : 0;
    if ($budget['daily_cap'] !== null && $cost > (int)$budget['daily_cap'] - $today) $blocked[] = 'daily';
    if ($budget['lifetime_cap'] !== null && $cost > (int)$budget['lifetime_cap'] - (int)$budget['spent']) $blocked[] = 'lifetime';
    return $blocked;
}

function ad_budget_fits(array $b,int $cost,int $day): bool
{
    return ad_budget_blockers($b, $cost, $day) === [];
}

/** The caller holds the delivery/click transaction. A locking read sees charges committed by competing shoppers. */
function ad_budget_authorize(PDO $db,string $id,int $cost,bool $post,int &$now,int $brand,string $kind,string $placement): bool
{
    if(!$db->inTransaction())throw new LogicException('Budget authorization requires a transaction.');
    $budget=ad_budget_read($db,$id,true);
    $now=time();$day=ad_utc_day($now);
    if(!ad_budget_fits($budget,$cost,$day))return false;
    if($cost>0 && !ad_funds_entry($db,$brand,$kind,-$cost,$placement,$post))return false;
    if($post && $cost>0){
        // Normal publication and migration both create this row before the first live placement.
        if(!isset($budget['campaign']))ad_query($db,'INSERT INTO vp3_ad_budgets(campaign) VALUES(?)',[$id]);
        $today=(int)$budget['day_start']===$day?(int)$budget['day_spent']:0;
        ad_query($db,'UPDATE vp3_ad_budgets SET spent=spent+?,day_start=?,day_spent=? WHERE campaign=?',[$cost,$day,$today+$cost,$id]);
        require_once __DIR__.'/specialist-events-v1.php';
        if(schema_metadata_table_exists($db,'vp3_specialist_events_v1')){
            require_once __DIR__.'/ad-budget-alerts.php';
            $funds=ad_funds_alert($db,$brand,true);
            if($funds)vp3_specialist_event_record_v1($db,$brand,'advertising','budget','funds-'.$brand,$kind.':'.$placement.':wallet');
            $latest=ad_row($db,'SELECT b.*,c.brief,c.ppr FROM vp3_ad_budgets b JOIN vp3_ad_campaigns_v1 c ON c.id=b.campaign WHERE b.campaign=?',[$id]);
            if($latest&&ad_budget_alert_item($latest,$day))vp3_specialist_event_record_v1($db,$brand,'advertising','budget',$id,$kind.':'.$placement.':budget');
        }
    }
    return true;
}
