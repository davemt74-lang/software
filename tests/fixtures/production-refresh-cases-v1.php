<?php
declare(strict_types=1);

final class DeskRefreshTestStatement extends PDOStatement {
    protected function __construct() {}
    public function execute(?array $params=null): bool {
        DeskRefreshTestPDO::$calls++; return parent::execute($params);
    }
}
final class DeskRefreshTestPDO extends PDO {
    public static int $calls=0;
    public function exec(string $statement): int|false { self::$calls++;return parent::exec($statement); }
    public function query(string $query,?int $fetchMode=null,mixed ...$args): PDOStatement|false {
        self::$calls++;return $fetchMode===null?parent::query($query):parent::query($query,$fetchMode,...$args);
    }
}
$profile=new DeskRefreshTestPDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:'root',(string)getenv('VP3_TEST_MYSQL_PASS'),[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_STATEMENT_CLASS=>[DeskRefreshTestStatement::class,[]],
]);
$board=$id();
vp3_production_owner_v1($pdo,1,'production_save',['id'=>$board,'expected_revision'=>0,'operation_id'=>$id(),'title'=>'Refresh benchmark','brief'=>'','project_id'=>0],static fn()=>true);
$readBoard=static fn(array $args=[])=>vp3_desk_call_v1($profile,1,'read',['production_id'=>$board]+$args,static fn()=>true);
$inserted=0;$pollCalls=[];
foreach ([25,500] as $count) {
    while ($inserted<$count) {
        ++$inserted;
        vp3_desk_call_v1($pdo,1,'series_create',['production_id'=>$board,'id'=>$id(),'operation_id'=>$id(),'title'=>'Series '.$inserted,'note'=>'','shared'=>true,'folder_id'=>null],static fn()=>true);
    }
    DeskRefreshTestPDO::$calls=0;$full=$readBoard();$fullCalls=DeskRefreshTestPDO::$calls;
    DeskRefreshTestPDO::$calls=0;$same=$readBoard(['if_snapshot'=>$full['snapshot']]);$pollCalls[]=DeskRefreshTestPDO::$calls;
    ok(count($full['nodes'])===$count&&$fullCalls<=200,'full projection remains under 10% of the former 500-card statement count');
    ok($same===['ok'=>true,'unchanged'=>true,'snapshot'=>$full['snapshot']]&&strlen(json_encode($same))<140,'unchanged check returns a compact response without card bodies');
    echo 'REFRESH_BENCH cards='.$count.' full_sql='.$fullCalls.' poll_sql='.end($pollCalls).' poll_bytes='.strlen(json_encode($same)).PHP_EOL;
}
ok($pollCalls[0]===$pollCalls[1],'unchanged SQL count is independent of Series card count');
$older=vp3_desk_call_v1($pdo,1,'activity_page',['production_id'=>$board,'activity_after'=>$full['activity_next']],static fn()=>true);
ok(count($older['activity'])===50&&!isset($older['nodes'])&&$older['activity'][0]['id']!==$full['activity'][0]['id'],'activity pagination returns only the next page of history');
$node=$full['nodes'][0];
vp3_desk_call_v1($pdo,1,'node_edit',['production_id'=>$board,'id'=>$node['id'],'expected_revision'=>$node['revision'],'operation_id'=>$id(),'title'=>'Updated series','note'=>'','shared'=>true],static fn()=>true);
ok(count($readBoard(['if_snapshot'=>$full['snapshot']])['nodes'])===500,'a changed board invalidates its conditional read');
