<?php
declare(strict_types=1);
require_once __DIR__.'/hardware-builds-lab-model-v1.php';

function vp3_lab_install_v1(PDO $pdo,string $options):void
{
    $sequence=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
        ?'BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_prototypes_v1 (
        id CHAR(36) NOT NULL PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,
        name VARCHAR(80) NOT NULL,profile VARCHAR(16) NOT NULL,revision BIGINT NOT NULL,
        archived SMALLINT NOT NULL DEFAULT 0,updated_at BIGINT NOT NULL,
        UNIQUE (id,owner_user_id),
        FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_lab_records_v1 (
        seq $sequence,project_id CHAR(36) NOT NULL,owner_user_id INT UNSIGNED NOT NULL,
        request_id CHAR(36) NOT NULL,request_hash CHAR(64) NOT NULL,revision BIGINT NOT NULL,
        kind VARCHAR(12) NOT NULL,data_json LONGTEXT NOT NULL,created_at BIGINT NOT NULL,
        UNIQUE (owner_user_id,request_id),
        UNIQUE (project_id,owner_user_id,revision,seq),
        FOREIGN KEY (project_id,owner_user_id) REFERENCES vp3_hardware_prototypes_v1(id,owner_user_id) ON DELETE CASCADE
    )".$options);
}

function vp3_lab_ready_v1(PDO $pdo):bool
{
    try{
        return $pdo->query('SELECT id,owner_user_id,name,profile,revision,archived,updated_at FROM vp3_hardware_prototypes_v1 WHERE 1=0')!==false
            &&$pdo->query('SELECT seq,project_id,owner_user_id,request_id,request_hash,revision,kind,data_json,created_at FROM vp3_hardware_lab_records_v1 WHERE 1=0')!==false;
    }catch(PDOException){return false;}
}

function vp3_lab_projects_v1(PDO $pdo,int $owner):array
{
    $q=$pdo->prepare('SELECT id,name,profile,revision,archived FROM vp3_hardware_prototypes_v1 WHERE owner_user_id=? ORDER BY archived,updated_at DESC,id');
    $q->execute([$owner]);
    return array_map(static fn($r)=>['id'=>$r['id'],'name'=>$r['name'],'profile'=>$r['profile'],
        'revision'=>(int)$r['revision'],'archived'=>(bool)$r['archived']],$q->fetchAll(PDO::FETCH_ASSOC));
}

function vp3_lab_revision_v1(PDO $pdo,int $owner,string $id,int $revision):array
{
    $q=$pdo->prepare("SELECT data_json FROM vp3_hardware_lab_records_v1 WHERE project_id=? AND owner_user_id=? AND revision=? AND kind<>'run' LIMIT 1");
    $q->execute([$id,$owner,$revision]);$data=$q->fetchColumn();
    if(!$data)throw new RuntimeException('Prototype revision unavailable.',404);
    return json_decode($data,true,24,JSON_THROW_ON_ERROR);
}

function vp3_lab_get_v1(PDO $pdo,int $owner,string $id,int $before=0):array
{
    $projects=vp3_lab_projects_v1($pdo,$owner);
    $project=array_column($projects,null,'id')[$id]??null;
    if(!$project)throw new RuntimeException('Prototype unavailable.',404);
    $project+=vp3_lab_revision_v1($pdo,$owner,$id,$project['revision']);
    $sql='SELECT seq,kind,revision,data_json,created_at FROM vp3_hardware_lab_records_v1 WHERE project_id=? AND owner_user_id=?';
    $args=[$id,$owner];
    if($before){$sql.=' AND seq<?';$args[]=$before;}
    $q=$pdo->prepare($sql.' ORDER BY seq DESC LIMIT 11');$q->execute($args);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);$history=[];
    foreach(array_slice($rows,0,10) as $r){
        $history[]=['seq'=>(int)$r['seq'],'kind'=>$r['kind'],'revision'=>(int)$r['revision'],
            'at'=>(int)$r['created_at']]+json_decode($r['data_json'],true,24,JSON_THROW_ON_ERROR);
    }
    $more=count($rows)>10;
    return compact('projects','project','history','more');
}

function vp3_lab_request_v1(PDO $pdo,array $user,array $input):array
{
    $owner=(int)$user['id'];
    if(($input['owner_id']??null)!==$owner)throw new RuntimeException('The prototype workspace changed.',403);
    if(!vp3_lab_ready_v1($pdo))throw new RuntimeException('Run Admin → Database Upgrade to enable the Prototype Lab.',503);
    $action=$input['action'];
    $fields=match($action){
        'lab_list'=>[], 'lab_get'=>['id','before'], 'lab_preview'=>['draft','steps'],
        'lab_save'=>['draft'], 'lab_run'=>['steps'], 'lab_restore'=>['source_revision'], 'lab_archive'=>['archived'],
        default=>throw new InvalidArgumentException('Unknown lab action.')
    };
    $write=in_array($action,['lab_save','lab_run','lab_restore','lab_archive'],true);
    vp3_hardware_fields_v1($input,array_merge(['action','owner_id'],$fields,$write?['id','expected_revision','request_id']:[]));
    if($action==='lab_list')return ['catalog'=>vp3_lab_catalog_v1(),'projects'=>vp3_lab_projects_v1($pdo,$owner)];
    if($action==='lab_preview'){
        $draft=vp3_lab_draft_v1($input['draft']??null);
        $review=vp3_lab_review_v1($draft);
        $run=array_key_exists('steps',$input)?vp3_lab_simulate_v1($draft,$review,$input['steps']):null;
        return compact('review','run');
    }
    $id=vp3_hardware_id_v1($input['id']??null);
    if($action==='lab_get')return vp3_lab_get_v1($pdo,$owner,$id,vp3_hardware_revision_v1($input['before']??0));
    $expected=vp3_hardware_revision_v1($input['expected_revision']??null);
    $request=vp3_hardware_id_v1($input['request_id']??null);
    $hash=hash('sha256',json_encode($input,JSON_THROW_ON_ERROR));
    return vp3_hardware_atomic_v1($pdo,$user,static function()use($pdo,$owner,$id,$action,$expected,$request,$hash,$input):array{
        $q=$pdo->prepare('SELECT request_hash FROM vp3_hardware_lab_records_v1 WHERE owner_user_id=? AND request_id=?');
        $q->execute([$owner,$request]);$seen=$q->fetchColumn();
        if($seen){
            if(!hash_equals($seen,$hash))throw new RuntimeException('That request already recorded a different change.',409);
            return vp3_lab_get_v1($pdo,$owner,$id)+['replayed'=>true];
        }
        $q=$pdo->prepare('SELECT profile,revision,archived FROM vp3_hardware_prototypes_v1 WHERE id=? AND owner_user_id=?');
        $q->execute([$id,$owner]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row&&($expected!==0||$action!=='lab_save'))throw new RuntimeException('Prototype unavailable.',404);
        if((int)($row['revision']??0)!==$expected)throw new RuntimeException('This prototype changed. Reopen it or make a copy to keep your edits.',409);
        $archived=(bool)($row['archived']??false);
        if($archived&&$action!=='lab_archive')throw new RuntimeException('Reopen this archived project first.',409);
        $kind=substr($action,4);$now=time();$source=null;
        if($action==='lab_archive'){
            if(!is_bool($input['archived']??null)||$archived===$input['archived'])throw new InvalidArgumentException('Check the archive state.');
            $archived=$input['archived'];$kind=$archived?'archive':'reopen';
        }
        if($action==='lab_restore'){
            $source=vp3_hardware_revision_v1($input['source_revision']??null);
            if(!$source||$source>=$expected)throw new InvalidArgumentException('Choose an earlier revision.');
        }
        $draft=vp3_lab_draft_v1($action==='lab_save'?($input['draft']??null):vp3_lab_revision_v1($pdo,$owner,$id,$source??$expected)['draft']);
        if($row&&$row['profile']!==$draft['profile'])throw new InvalidArgumentException('Start a new prototype to change templates.');
        $review=vp3_lab_review_v1($draft);
        $run=$action==='lab_run'?vp3_lab_simulate_v1($draft,$review,$input['steps']??null):null;
        $revision=$run?$expected:$expected+1;
        if(!$row){
            if(count(vp3_lab_projects_v1($pdo,$owner))>=200)throw new RuntimeException('This workspace has reached 200 prototypes.',409);
            $q=$pdo->prepare('SELECT 1 FROM vp3_hardware_prototypes_v1 WHERE id=?');$q->execute([$id]);
            if($q->fetchColumn())throw new RuntimeException('Start a new prototype with a new reference.',409);
            $pdo->prepare('INSERT INTO vp3_hardware_prototypes_v1(id,owner_user_id,name,profile,revision,updated_at) VALUES(?,?,?,?,?,?)')
                ->execute([$id,$owner,$draft['name'],$draft['profile'],$revision,$now]);
        }else{
            $q=$pdo->prepare('UPDATE vp3_hardware_prototypes_v1 SET name=?,revision=?,archived=?,updated_at=? WHERE id=? AND owner_user_id=? AND revision=?');
            $q->execute([$draft['name'],$revision,(int)$archived,$now,$id,$owner,$expected]);
            if(!$run&&$q->rowCount()!==1)throw new RuntimeException('Reopen the latest revision.',409);
        }
        $data=json_encode(compact('draft','review','run','source'),JSON_THROW_ON_ERROR);
        $pdo->prepare('INSERT INTO vp3_hardware_lab_records_v1(project_id,owner_user_id,request_id,request_hash,revision,kind,data_json,created_at) VALUES(?,?,?,?,?,?,?,?)')
            ->execute([$id,$owner,$request,$hash,$revision,$kind,$data,$now]);
        return vp3_lab_get_v1($pdo,$owner,$id);
    });
}
