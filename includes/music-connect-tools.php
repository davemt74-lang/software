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
    music_connect_v2_install($pdo);
    if (!music_connect_ready($pdo) || !music_connect_v2_ready($pdo))
        music_provider_v1_error('schema_unavailable',503,'Connect tables need an integrity review. Existing data was preserved.');
}

// Include every field used by the API and every key that enforces a single
// authorization, purchase or settlement. CREATE IF NOT EXISTS alone cannot
// repair a partially restored table. Never infer or replay lost receipts.
function music_connect_ready(PDO $pdo): bool {
    $contracts=[
        'music_provider_progress_v1'=>['progress_key,phase,observed_at,expires_at',['progress_key']],
        'music_provider_artist_v1'=>['site_id,site_revision,version,approved,snapshot,updated_at',['site_id']],
        'music_provider_units_v1'=>['unit_id,merchant,workspace_id,site_id,grant_revision,edition,amount,currency,unit_state,payment_ref,issue_ref,claim_generation,updated_at',['unit_id'],['issue_ref']],
        'music_film_grants_v1'=>['grant_id,funding_ref,site_id,site_revision,workspace_id,partner_id,creative_revision,cap_cents,quote_cents,price_cents,held_cents,settled_cents,active,expires_at,created_at',['grant_id'],['funding_ref']],
        'music_film_receipts_v1'=>['site_id,opportunity,grant_id,state,quote_cents,charged_cents,vendor_credits,tokens,created_at,updated_at',['site_id','opportunity']],
    ];
    try {
        foreach($contracts as $table=>$contract){
            if(array_diff(explode(',',array_shift($contract)),music_provider_v1_columns($pdo,$table)))return false;
            $keys=music_provider_v1_unique_keys($pdo,$table);
            foreach($contract as $key)if(!in_array($key,$keys,true))return false;
        }
        return true;
    } catch(Throwable){return false;}
}

// Keep the existing progress column and public phase for earlier Stoneward clients.
// Never persist a remote header, URL or response in progress.
const MUSIC_CONNECT_PROOF_REASONS = [
    'challenge','blocked','redirect','missing','dns','tls','timeout','transport','response','mismatch','busy',
];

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
    if ($r && str_starts_with($r['phase'], 'proof_')) {
        $reason = substr($r['phase'], 6);
        $result = ['ok'=>true,'phase'=>'proof_failed','observed_at'=>(int)$r['observed_at']];
        if (in_array($reason, MUSIC_CONNECT_PROOF_REASONS, true)) $result['proof_reason'] = $reason;
        return $result;
    }
    return ['ok'=>true,'phase'=>$r['phase']??'unconfirmed','observed_at'=>(int)($r['observed_at']??0)];
}
