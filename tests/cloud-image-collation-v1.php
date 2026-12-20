<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/agent-top-of-mind-image-v1.php';
function image_join_check(PDO $pdo,bool $mysql):void
{
    $a=$mysql?'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci':'';
    $b=$mysql?'CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci':'';
    $pdo->exec("CREATE TEMPORARY TABLE agent_image_generations_v1(run_id INT, generation_id VARCHAR(50) $a,
        owner_user_id INT,agent_id INT,conversation_id INT)");
    $pdo->exec("CREATE TEMPORARY TABLE agent_workflow_runs(id INT,source_key VARCHAR(50) $b,owner_user_id INT,
        agent_id INT,source_kind VARCHAR(50),capability_key VARCHAR(50),execution_target VARCHAR(20),origin VARCHAR(20),updated_at INT)");
    $pdo->exec("CREATE TEMPORARY TABLE chat_conversations(id INT,user_id INT,user_agent_id INT)");
    $pdo->exec("INSERT INTO chat_conversations VALUES(41,1,7)");
    $q=$pdo->prepare("INSERT INTO agent_workflow_runs VALUES(?,?,?,7,'image_generation','images.generate','cloud','chat',1)");
    foreach(['exact','EXACT','exact ','wrong-owner'] as $i=>$key){
        $id=$i+1;
        $q->execute([$id,$key,$i===3?2:1]);
        $pdo->exec("INSERT INTO agent_image_generations_v1 VALUES($id,'exact',1,7,41)");
    }
    if($mysql){
        try{$pdo->query("SELECT * FROM agent_workflow_runs r JOIN agent_image_generations_v1 g ON r.source_key=g.generation_id");
            throw new RuntimeException('Expected a mixed collation error before the repair');}
        catch(PDOException $error){if(($error->errorInfo[1]??0)!==1267)throw $error;}
    }
    $rows=vp3_top_of_mind_image_jobs_v1($pdo,1,7,41);
    if(count($rows)!==1||(int)$rows[0]['run_id']!==1||vp3_top_of_mind_image_jobs_v1($pdo,2,7,41)
        ||vp3_top_of_mind_image_jobs_v1($pdo,1,8,41)||vp3_top_of_mind_image_jobs_v1($pdo,1,7,42))
        throw new RuntimeException('Image scope mismatch');
    echo 'PASS exact image join, owner, agent and conversation on '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).PHP_EOL;
}
image_join_check(new PDO('sqlite::memory:'),false);
if($dsn=getenv('VP3_MYSQL_DSN'))image_join_check(new PDO($dsn,getenv('VP3_MYSQL_USER')?:'root',getenv('VP3_MYSQL_PASSWORD')?:''),true);
