<?php
declare(strict_types=1);

// Measure successful prepared SELECTs only, using the cold agent-loop-v1
// fixture. Exclude setup, diagnostic rendering and direct PDO queries.
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
define('VP3_TRIAL_RECOVERY_V7',true);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/agent-specialist-discovery-v5.php';
require_once dirname(__DIR__).'/includes/agent-loop-v1.php';
require_once dirname(__DIR__).'/includes/ddd-productivity-v1.php';
$open=in_array('--open',$argv,true);
$tick=vp3_github_watch_tick_v1($pdo,null,'trial_github_transport_v7');
scope_check($tick['updated']===1&&!$tick['errors']&&trial_exact_observation_v7($pdo,$one,$binding),'Offline repository fixture is current');
profile_analytics_period_fixture_row_v1($pdo,'profile_events',$pendingEvent7);
trial_catalog_v7($pdo);
trial_github_list_v7($pdo,$one);
if($open)$pdo->prepare("INSERT INTO agent_activity_state VALUES(1,'chat','chat:170','paused',NOW(),NULL,?)")
    ->execute([json_encode(['visible'=>true,'conversation_id'=>170,'chat_focused'=>true,'chat_busy'=>false])]);
$pdo->exec("CREATE TABLE ai_execution_ledger(id INTEGER PRIMARY KEY,user_id INTEGER,agent_id INTEGER,conversation_id INTEGER,
    run_id INTEGER,specialist_key TEXT,service_key TEXT,service_job_key TEXT,source TEXT,service_status TEXT,usage_known INTEGER,
    total_tokens INTEGER,cost_currency TEXT,estimated_cost_micros INTEGER,created_at TEXT)");
vp3_agent_loop_diagnostics_v1($pdo,$one,17,$binding['conversation_id'],time());
$messages=scope_messages();

final class Vp3ReadCostStatementV11 extends PDOStatement
{
    public static int $reads=0,$roles=0,$orders=0;
    protected function __construct(){}
    public function execute(?array $params=null):bool
    {
        $ok=parent::execute($params);
        if($ok&&preg_match('/^\s*SELECT\b/i',$this->queryString)){
            ++self::$reads;
            if($this->queryString==='SELECT role FROM users WHERE id=?')++self::$roles;
            if(str_starts_with($this->queryString,'SELECT * FROM agent_commerce_orders_v800 WHERE owner_user_id=? ORDER BY id'))++self::$orders;
        }
        return $ok;
    }
}
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[Vp3ReadCostStatementV11::class,[]]);
$results=[];
for($i=0;$i<5;++$i){
    $claims=vp3_review_reserve_v2($pdo,$one,$binding);
    $results+=vp3_review_discover_v2($pdo,$one,$binding,$claims,[]);
}
$cycle=vp3_agent_loop_pass_v1($pdo,$one,$binding,time(),'timer');
$reads=Vp3ReadCostStatementV11::$reads;
echo 'PREPARED_SELECTS_'.($open?'OPEN':'CLOSED').'='.$reads.PHP_EOL;
scope_check(count($results)===28&&count(array_filter($results,static fn(string $s):bool=>$s==='ready'))===26
    &&$results['commerce']==='limited'&&$results['brainstorm']==='limited','All 28 cold inspection statuses preserved');
scope_check($cycle['state']==='complete'&&$cycle['roles']===29&&$messages===scope_messages(),'OB1 timer pass commits with no message');
scope_check($reads>0&&$reads<=4400,'Cold inspection and timer fit the query budget (6,287 at b94c3904)');

$roleCheck=static function(bool $admin)use($pdo,$one):void{
    $before=Vp3ReadCostStatementV11::$roles;
    $state=vp3_specialist_management_state_v1($pdo,$one);
    $roles=array_column($state['specialists'],null,'id');
    scope_check(count($roles)===28&&$roles['development']['allowed']===$admin&&
        Vp3ReadCostStatementV11::$roles-$before===1,'One fresh administrator check per projection, admin '.($admin?'on':'off'));
};
$roleCheck(true);
$pdo->beginTransaction();
$pdo->exec("UPDATE users SET role='member' WHERE id=1");
$roleCheck(false);
$pdo->rollBack();
$roleCheck(true);
$pdo->beginTransaction();
$before=Vp3ReadCostStatementV11::$reads;
scope_check(vp3_profile_analytics_tables_v1($pdo,['users','user_agents','settings','users'])&&
    Vp3ReadCostStatementV11::$reads===$before+1,'One catalog read for a group');
scope_check(!vp3_profile_analytics_tables_v1($pdo,['users','absent_v11']),'Missing table remains unavailable');
$pdo->exec('CREATE TABLE absent_v11(id INTEGER)');
scope_check(vp3_profile_analytics_tables_v1($pdo,['users','absent_v11']),'Rechecking the catalog sees the new table');
$orderRows=new Vp3ProfileOrderRowsV11($pdo,1);
$before=Vp3ReadCostStatementV11::$orders;
$initial=$orderRows->read($pdo,1,'orders');
scope_check($orderRows->read($pdo,1,'orders')===$initial&&Vp3ReadCostStatementV11::$orders===$before+1,
    'An equivalent order read shares the same locked rows within one projection');
foreach([[$pdo,2],[new PDO('sqlite::memory:'),1]] as [$db,$owner]){
    try{$orderRows->read($db,$owner,'orders');$blocked=false;}catch(LogicException){$blocked=true;}
    scope_check($blocked,'An order snapshot cannot cross owners or connections');
}
unset($orderRows);
$pdo->rollBack();
$pdo->beginTransaction();
$pdo->exec('DELETE FROM agent_commerce_orders_v800 WHERE owner_user_id=1');
$orderRows=new Vp3ProfileOrderRowsV11($pdo,1);
scope_check($orderRows->read($pdo,1,'orders')===[]&&Vp3ReadCostStatementV11::$orders===$before+2,
    'A new projection re-reads the current source');
$pdo->rollBack();

// The first task in the same ten-task group used to reset every other
// inspection. Every reported completion must include the latest revision.
// A ten-row group has capacity for three reads per turn. It reaches its
// last row on turn four, then wraps to recheck task:1 if that row changed.
$pool=[];
for($n=1;$n<=10;++$n){
    $ref='task:'.$n;
    $pool[$ref]=['kind'=>'task','ref'=>$ref,'revision'=>hash('sha256',$ref)];
}
$advance=static fn(array $pool,array $previous=[]):array=>vp3_brainstorm_review_page_v5(
    $pool,$previous['positions']??[],$previous['scan']??[],'current-authority');
foreach([false,true] as $churn){
    $page=[];$verified=[];$tasks=$pool;$widths=[];
    for($i=1;$i<=12;++$i){
        if($churn)$tasks['task:1']['revision']=hash('sha256','pass '.$i);
        $page=$advance($tasks,$page);
        $widths[]=count($page['items']);
        $verified=array_replace($verified,$page['items']);
        if(!$page['limited'])break;
        if($page['scan']['counts']['tasks']!==count(array_filter($verified,static fn(array $entry):bool=>
            $tasks[$entry['ref']]['revision']===$entry['revision'])))throw new LogicException('Incorrect partial coverage');
    }
    scope_check($widths===($churn?[3,3,3,1,3]:[3,3,3,1])&&$verified===$tasks&&$page['scan']===null,
        'Ten '.($churn?'changing':'steady').' task inputs covered on pass '.$i.' without certifying an old revision');
}
$a=$advance($pool);
$b=$advance(array_diff_key($pool,['task:1'=>true]),$a);
$c=$advance($pool,$b);
scope_check($b['scan']['counts']['tasks']===5&&$c['scan']['counts']['tasks']===8&&!isset($c['items']['task:1']),
    'Removed and restored input does not revive prior credit');
$d=$b;
$d['scan']['seen'][]=hash('sha256','injected');
scope_check($advance($pool,$d)['scan']['counts']['tasks']===3,'Altered membership cannot complete a review');
$old=$b;
unset($old['scan']['seen']);
scope_check($advance($pool,$old)['scan']['counts']['tasks']===3,'Legacy count-only checkpoints retain position but earn no inherited credit');
echo "AGENT_READ_COST_V11=PASS\n";
