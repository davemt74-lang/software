<?php
declare(strict_types=1);

// Reuse an actual completed action, receipt and saved Chat message. Only
// the SQL session time zone changes. Chat posts are written in UTC.
if(getenv('VP3_TEST_MYSQL_DSN')){
    $sql=new PDO(getenv('VP3_TEST_MYSQL_DSN'),getenv('VP3_TEST_MYSQL_USER')?:'root',(string)getenv('VP3_TEST_MYSQL_PASS'),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $name='vp3_clock_'.bin2hex(random_bytes(6));
    $sql->exec("CREATE DATABASE $name");
    try{
        $sql->exec("USE $name");
        foreach(['chat_messages','chat_conversations','agent_workflow_actions','agent_workflow_receipts'] as $table){
            $fields=[];
            foreach($pdo->query("PRAGMA table_info($table)") as $column){
                $type=str_contains(strtoupper($column['type']),'INT')?'BIGINT':'LONGTEXT';
                $fields[]='`'.$column['name'].'` '.$type;
            }
            $sql->exec("CREATE TABLE $table (".implode(',',$fields).')');
            foreach($pdo->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_NUM) as $data){
                $sql->prepare("INSERT INTO $table VALUES (".implode(',',array_fill(0,count($data),'?')).')')->execute($data);
            }
        }
        $jobs=vp3_initiative_runtime_runs_v1($pdo,1,17,vp3_initiative_policy_v1($one,17));
        foreach(['+00:00','-07:00','+05:30'] as $tz){
            $sql->exec("SET time_zone='$tz'");
            $rows=array_column(vp3_response_timeline_v1($sql,1,17,170,$jobs,time()),null,'run_id');
            scope_check(($rows[$pass['child']]['message_id']??0)===$sent['message_id'],
                "same committed Chat message verified with session zone $tz");
        }
    }finally{$sql->exec("DROP DATABASE $name");}
}
