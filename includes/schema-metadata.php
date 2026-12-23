<?php
declare(strict_types=1);

/** Request-local positive metadata only. Missing columns/tables remain retryable after DDL. */
function schema_metadata_state(PDO $pdo): object
{
    static $connections;
    $connections ??= new WeakMap();
    return $connections[$pdo] ??= (object)['tables'=>[], 'columns'=>[], 'review'=>null];
}

/**
 * A scheduled review uses the installed schema and does not perform upgrades.
 * Limit repeated optional-source misses and positive memory index checks to
 * one owner pass. Normal reads and upgrade paths still retry missing tables.
 */
function schema_metadata_review_v1(PDO $pdo,callable $read):mixed
{
    $state=schema_metadata_state($pdo);
    $previous=$state->review;
    $state->review=(object)['missing'=>[],'indexes'=>[]];
    try{return $read();}
    finally{$state->review=$previous;}
}

function schema_metadata_table_exists(PDO $pdo, string $table): bool
{
    $state = schema_metadata_state($pdo);
    if (isset($state->tables[$table])) return true;
    if (isset($state->review->missing[$table])) return false;
    $start=hrtime(true);
    try {
        $sql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? "SELECT name FROM sqlite_master WHERE type='table' AND name=?"
            : 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$table]);
        if ($stmt->fetchColumn() !== false) return $state->tables[$table] = true;
        // Only an authoritative empty result can be reused, never a failed probe.
        if ($state->review && $stmt->errorCode()==='00000') $state->review->missing[$table]=true;
    } catch (Throwable $e) {}
    finally{if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::duration('db.schema',$start);}
    return false;
}

function schema_metadata_column_exists(PDO $pdo, string $table, string $column): bool
{
    $state = schema_metadata_state($pdo);
    if (isset($state->columns[$table][$column])) return true;
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $rows = $pdo->query('PRAGMA table_info("'.str_replace('"','""',$table).'")')->fetchAll(PDO::FETCH_ASSOC);
            $columns = array_column($rows, 'name');
        } else {
            $stmt = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
            $stmt->execute([$table]);
            $columns = $stmt->fetchAll(PDO::FETCH_COLUMN);
        }
        foreach ($columns as $name) $state->columns[$table][(string)$name] = true;
        return isset($state->columns[$table][$column]);
    } catch (Throwable $e) { return false; }
}

function schema_metadata_index_exists(PDO $pdo,string $table,string $index):bool
{
    $sql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ? "SELECT 1 FROM sqlite_master WHERE type='index' AND tbl_name=? AND name=?"
        : 'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? LIMIT 1';
    $check=$pdo->prepare($sql);
    $check->execute([$table,$index]);
    return (bool)$check->fetchColumn();
}

/** Install an index from an internal schema declaration, including on existing tables. */
function schema_metadata_ensure_index(PDO $pdo,string $table,string $index,array $columns):void
{
    foreach([$table,$index,...$columns] as $identifier){
        if(!preg_match('/^[a-z][a-z0-9_]*$/D',$identifier))throw new InvalidArgumentException('Invalid schema identifier.');
    }
    $definition=$index.' ON '.$table.'('.implode(',',$columns).')';
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
        $pdo->exec('CREATE INDEX IF NOT EXISTS '.$definition);
        return;
    }
    if(schema_metadata_index_exists($pdo,$table,$index))return;
    try{$pdo->exec('CREATE INDEX '.$definition);}
    catch(PDOException $error){if((int)($error->errorInfo[1]??0)!==1061)throw $error;}
}
