<?php
declare(strict_types=1);

function music_connect_install(PDO $pdo): void {
    $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $tail=$driver==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
    $pdo->exec('CREATE TABLE IF NOT EXISTS music_provider_progress_v1 (
        progress_key CHAR(64) PRIMARY KEY,phase VARCHAR(18) NOT NULL,observed_at BIGINT NOT NULL,
        expires_at BIGINT NOT NULL)'.$tail);
    $pdo->exec('CREATE TABLE IF NOT EXISTS music_provider_artist_v1 (
        site_id CHAR(36) PRIMARY KEY,site_revision INTEGER NOT NULL,version INTEGER NOT NULL,
        approved INTEGER NOT NULL,snapshot TEXT NOT NULL,updated_at BIGINT NOT NULL)'.$tail);
    foreach(music_provider_campaign_schema_statements($driver) as $sql)$pdo->exec($sql);
    music_edition_install($pdo);
}
function music_connect_ready(PDO $pdo): bool {
    try {
        foreach([
            'music_provider_progress_v1'=>'progress_key,phase,observed_at,expires_at',
            'music_provider_artist_v1'=>'site_id,site_revision,version,approved,snapshot,updated_at',
            'music_provider_units_v1'=>'unit_id,edition,merchant,unit_state,claim_generation',
            'music_film_grants_v1'=>'grant_id,held_cents,settled_cents',
            'music_film_receipts_v1'=>'opportunity,state,charged_cents'
        ] as $table=>$columns)if(!$pdo->query("SELECT $columns FROM $table WHERE 1=0"))return false;
        return true;
    } catch(Throwable){return false;}
}

// Diagnostics never authorize access. A public pair commitment cannot be used as the polling reference.
function music_connect_progress_write(?PDO $pdo,array $request,string $phase):void {
    $k=$request['progress_key']??'';$now=time();
    if(!$pdo||!preg_match('/^[a-f0-9]{64}$/D',$k)||($request['expires_at']??0)<=$now)return;
    try {
        if($phase==='arrived'){
            $pdo->prepare('DELETE FROM music_provider_progress_v1 WHERE expires_at<=?')->execute([$now]);
            if((int)$pdo->query('SELECT COUNT(*) FROM music_provider_progress_v1')->fetchColumn()>=5000)return;
            $pdo->prepare('INSERT INTO music_provider_progress_v1(progress_key,phase,observed_at,expires_at) VALUES(?,?,?,?)')
                ->execute([$k,$phase,$now,$request['expires_at']]);
        }else{
            $pdo->prepare("UPDATE music_provider_progress_v1 SET phase=?,observed_at=? WHERE progress_key=? AND expires_at>? AND phase NOT IN ('approved','cancelled')")
                ->execute([$phase,$now,$k,$now]);
        }
    }catch(Throwable){} // Reopening or using an earlier schema must not interrupt sign-in.
}
function music_connect_progress(PDO $pdo,array $input):array {
    $key=$input['progress_key']??null;
    if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)||array_diff(array_keys($input),['protocol','action','progress_key']))
        music_provider_v1_error('invalid_request',422,'Use a current sign-in reference.');
    $q=$pdo->prepare('SELECT phase,observed_at FROM music_provider_progress_v1 WHERE progress_key=? AND expires_at>?');
    $q->execute([$key,time()]);$r=$q->fetch(PDO::FETCH_ASSOC);
    return ['ok'=>true,'phase'=>$r['phase']??'unconfirmed','observed_at'=>(int)($r['observed_at']??0)];
}
