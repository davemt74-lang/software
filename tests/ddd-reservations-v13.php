<?php
declare(strict_types=1);
// Isolated SQLite. Measure prepared statement executions, rows consumed through
// PDO and time spent in the serialized reservation, including its lock wait.
if(PHP_SAPI!=='cli'||function_exists('db'))exit(64);
require __DIR__.'/fixtures/autonomous-owner-v7.php';
require_once dirname(__DIR__).'/includes/agent-initiative-runtime-v1.php';
final class DddSliceProbeV13 extends PDOStatement {
    public static int $queries=0,$rows=0;
    protected function __construct(){}
    public function execute(?array $params=null):bool{++self::$queries;return parent::execute($params);}
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0):mixed{
        $x=parent::fetch($mode,$cursorOrientation,$cursorOffset);if($x!==false)++self::$rows;return $x;
    }
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args):array{
        $x=parent::fetchAll($mode,...$args);self::$rows+=count($x);return $x;
    }
    public function fetchColumn(int $column=0):mixed{
        $x=parent::fetchColumn($column);if($x!==false)++self::$rows;return $x;
    }
}
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[DddSliceProbeV13::class,[]]);
$seen=[];$samples=[];
for($i=0;$i<6;$i++){
    DddSliceProbeV13::$queries=DddSliceProbeV13::$rows=0;
    $t=hrtime(true);
    $items=$i===5?vp3_initiative_runtime_runs_v1($pdo,1,17,$binding,true,false,false,false,true):
        vp3_review_reserve_v2($pdo,$one,$binding,[],[],true);
    $samples[]=['kind'=>$i===5?'empty_foreground':'reserve','count'=>count($items),
        'elapsed_us'=>intdiv(hrtime(true)-$t,1000),'prepared'=>DddSliceProbeV13::$queries,'rows_read'=>DddSliceProbeV13::$rows];
    scope_check(!$pdo->inTransaction()&&!array_intersect_key($seen,$items)&&count($items)===[6,6,6,6,4,0][$i],
        'No lock leak, duplicate or skipped work in slice '.$i);
    $seen+=$items;
}
scope_check(count($seen)===28&&!array_diff_key(vp3_specialist_catalog_v1(),$seen),'Every specialist reserved by OB1 exactly once');
echo 'DDD_SLICE_V13=PASS '.json_encode($samples)."\n";
