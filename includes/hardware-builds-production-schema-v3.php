<?php
declare(strict_types=1);

function vp3_production_schema_v3(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_batches_v3 (
        id CHAR(36) NOT NULL PRIMARY KEY,
        owner_user_id INT UNSIGNED NOT NULL,
        build_id CHAR(36) NOT NULL,
        build_revision BIGINT NOT NULL,
        plan_revision BIGINT NOT NULL,
        request_hash CHAR(64) NOT NULL,
        name VARCHAR(100) NOT NULL,
        units INT NOT NULL,
        revision BIGINT NOT NULL,
        stage VARCHAR(20) NOT NULL,
        specification_json LONGTEXT NOT NULL,
        work_json LONGTEXT NOT NULL,
        created_at BIGINT NOT NULL,updated_at BIGINT NOT NULL,
        UNIQUE(id,owner_user_id),
        FOREIGN KEY (build_id,owner_user_id) REFERENCES vp3_hardware_builds_v1(id,owner_user_id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_quality_v3 (
        batch_id CHAR(36) NOT NULL,owner_user_id INT UNSIGNED NOT NULL,
        serial VARCHAR(64) NOT NULL, result VARCHAR(16) NOT NULL,
        report_json TEXT NOT NULL, product_id CHAR(36) NULL, released_at BIGINT NULL, updated_at BIGINT NOT NULL,
        PRIMARY KEY(owner_user_id,serial),
        FOREIGN KEY (batch_id,owner_user_id) REFERENCES vp3_hardware_batches_v3(id,owner_user_id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_batch_events_v3 (
        batch_id CHAR(36) NOT NULL,owner_user_id INT UNSIGNED NOT NULL,
        revision BIGINT NOT NULL, event_id CHAR(36) NOT NULL, request_hash CHAR(64) NOT NULL,
        operation VARCHAR(32) NOT NULL, detail_json LONGTEXT NOT NULL, created_at BIGINT NOT NULL,
        PRIMARY KEY(batch_id,revision), UNIQUE(batch_id,event_id),
        FOREIGN KEY (batch_id,owner_user_id) REFERENCES vp3_hardware_batches_v3(id,owner_user_id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_supplier_limits_v3 (
        owner_user_id INT UNSIGNED NOT NULL PRIMARY KEY,window_start BIGINT NOT NULL,used_count INT NOT NULL
    )".$options);
}

function vp3_production_ready_v3(PDO $pdo):bool
{
    try{
        foreach([
            'vp3_hardware_batches_v3'=>'id,owner_user_id,build_id,build_revision,plan_revision,request_hash,name,units,revision,stage,specification_json,work_json,created_at,updated_at',
            'vp3_hardware_quality_v3'=>'batch_id,owner_user_id,serial,result,report_json,product_id,released_at,updated_at',
            'vp3_hardware_batch_events_v3'=>'batch_id,owner_user_id,revision,event_id,request_hash,operation,detail_json,created_at',
            'vp3_hardware_supplier_limits_v3'=>'owner_user_id,window_start,used_count'
        ] as $table=>$columns)if($pdo->query("SELECT ".$columns." FROM ".$table." WHERE 1=0")===false)return false;
        return true;
    }catch(PDOException){return false;}
}

/** Restrict managed stock to serialized releases. No owner, supplier or inspection details enter the catalog. */
function vp3_production_inventory_v3(PDO $pdo,array $ids):array
{
    if(!$ids||!vp3_hardware_builds_ready_v1($pdo,true,false))return [];
    $slots=implode(',',array_fill(0,count($ids),'?'));
    $q=$pdo->prepare('SELECT product_id FROM vp3_hardware_plans_v2 WHERE product_id IN ('.$slots.')');
    $q->execute(array_values($ids));$managed=array_fill_keys($q->fetchAll(PDO::FETCH_COLUMN),0);
    if($managed&&vp3_production_ready_v3($pdo)){
        $q=$pdo->prepare("SELECT product_id,COUNT(*) AS n FROM vp3_hardware_quality_v3 WHERE result='pass' AND released_at IS NOT NULL AND product_id IN (".$slots.') GROUP BY product_id');
        $q->execute(array_values($ids));
        while($row=$q->fetch(PDO::FETCH_ASSOC))if(isset($managed[$row['product_id']]))$managed[$row['product_id']]=(int)$row['n'];
    }
    return $managed;
}
