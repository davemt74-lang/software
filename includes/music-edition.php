<?php
declare(strict_types=1);
require_once __DIR__.'/music-edition-policy-v1.php';

/** Pilot units cannot create paid orders or entitlements. Amounts are simulated, in minor units. */
function music_edition_install(PDO $pdo):void {
    $tail=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
    $pdo->exec('CREATE TABLE IF NOT EXISTS music_provider_units_v1 (
        unit_id CHAR(64) PRIMARY KEY, merchant CHAR(64) NOT NULL, workspace_id BIGINT NOT NULL,
        site_id CHAR(36) NOT NULL, grant_revision INTEGER NOT NULL, edition CHAR(64) NOT NULL,
        amount INTEGER NOT NULL, currency CHAR(3) NOT NULL, unit_state VARCHAR(16) NOT NULL,
        payment_ref CHAR(64), issue_ref CHAR(64) UNIQUE, claim_generation INTEGER NOT NULL DEFAULT 1,
        updated_at BIGINT NOT NULL)'.$tail);
}

/** Trusted issuer only. Bind the original seller, price, authorization and edition before confirmation. */
function music_edition_unit(PDO $pdo,array $order,string $step,?string $evidence=null):array {
    if(\VP3\Ownership\Policy::protectedLine($order))
        music_provider_v1_error('unsupported_action',403,'Protected purchases cannot enter the edition rehearsal.');
    foreach(['merchant','unit_id','edition'] as $k)
        if(!is_string($order[$k]??null)||!preg_match('/^[a-f0-9]{64}$/D',$order[$k]))
            music_provider_v1_error('invalid_unit',422,'Invalid edition reference.');
    if(!in_array($step,['reserve','confirm','issue','replace_code','claim','refund'],true)||
        !is_int($order['amount']??null)||$order['amount']<0||!preg_match('/^[A-Z]{3}$/D',$order['currency']??''))
        music_provider_v1_error('invalid_unit',422,'Check order details.');
    $id=$order['unit_id'];
    return music_provider_v1_atomic($pdo,static function()use($pdo,$order,$step,$evidence,$id){
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        if($step==='reserve'){
            $prefix=$mysql?'INSERT INTO':'INSERT OR IGNORE INTO';
            $suffix=$mysql?' ON DUPLICATE KEY UPDATE unit_id=unit_id':'';
            $pdo->prepare("$prefix music_provider_units_v1(unit_id,merchant,workspace_id,site_id,grant_revision,edition,amount,currency,unit_state,updated_at)
                VALUES(?,?,?,?,?,?,?,?,'reserved',?)$suffix")
                ->execute([$id,$order['merchant'],$order['workspace_id'],$order['site_id'],$order['grant_revision'],$order['edition'],$order['amount'],$order['currency'],time()]);
        }
        $get=$pdo->prepare('SELECT * FROM music_provider_units_v1 WHERE unit_id=?'.($mysql?' FOR UPDATE':''));
        $get->execute([$id]);$r=$get->fetch(PDO::FETCH_ASSOC);
        foreach(['merchant','workspace_id','site_id','grant_revision','edition','amount','currency'] as $k)
            if(!$r||(string)$r[$k]!== (string)$order[$k])music_provider_v1_error('unit_conflict',409,'Use the original reservation.');
        $from=$r['unit_state'];$next=$from;
        if($step==='confirm'){
            if(!preg_match('/^[a-f0-9]{64}$/D',$evidence??'')||($r['payment_ref']!==null&&$r['payment_ref']!==$evidence))
                music_provider_v1_error('payment_conflict',409,'Verify the original payment.');
            if($from==='reserved'){$next='confirmed';$r['payment_ref']=$evidence;}
        }elseif($step==='issue'){
            if($from==='reserved')music_provider_v1_error('unit_unpaid',409,'Wait for confirmation.');
            if($from==='confirmed'){$next='issued';$r['issue_ref']=bin2hex(random_bytes(32));}
        }elseif($step==='claim'||$step==='replace_code'){
            if($from!=='issued'||!hash_equals(hash('sha256',$r['issue_ref'].':'.$r['claim_generation']),$evidence??''))
                music_provider_v1_error('unit_used',409,'This reference is no longer claimable.');
            if($step==='claim')$next='claimed';
            else $r['claim_generation']++;
        }elseif($step==='refund'){
            if(!$r['payment_ref']||$r['payment_ref']!==$evidence)music_provider_v1_error('payment_conflict',409,'Verify the original payment.');
            $next='refunded';
        }
        if($next!==$from||$step==='replace_code')
            $pdo->prepare('UPDATE music_provider_units_v1 SET unit_state=?,payment_ref=?,issue_ref=?,claim_generation=?,updated_at=? WHERE unit_id=?')
                ->execute([$next,$r['payment_ref'],$r['issue_ref'],$r['claim_generation'],time(),$id]);
        $r['unit_state']=$next;
        return $r;
    });
}

function music_edition_pilot(PDO $pdo,array $site,array $input):array {
    if(($input['site_id']??null)!==$site['site_id']||array_diff(array_keys($input),['protocol','site_id','action','edition','request_id']))
        music_provider_v1_error('invalid_request',422,'Check edition request.');
    $request=music_provider_v1_uuid($input['request_id']??null);$edition=$input['edition']??null;
    if(!is_string($edition)||!preg_match('/^[0-9a-f]{64}$/D',$edition))music_provider_v1_error('invalid_request',422,'Choose a pilot edition.');
    return music_provider_v1_atomic($pdo,static function()use($pdo,$site,$edition,$request){
        $context=music_edition_context_v1($pdo,$site,true);
        $current=$context['site'];
        music_connect_v2_require_domain($current);
        if(!$context['policy']['rehearsal_enabled'])
            music_provider_v1_error('forbidden',403,'Publishing approval required.');
        $unit=['merchant'=>hash('sha256','pilot:'.$site['origin']),'workspace_id'=>$site['workspace_id'],'site_id'=>$site['site_id'],
            'amount'=>0,'currency'=>'USD','grant_revision'=>$site['revision'],'edition'=>$edition,'unit_id'=>hash('sha256','pilot:'.$site['site_id'].':'.$request)];
        music_edition_unit($pdo,$unit,'reserve');
        music_edition_unit($pdo,$unit,'confirm',hash('sha256','simulated:'.$request));
        $receipt=music_edition_unit($pdo,$unit,'issue');
        return ['ok'=>true,'simulation'=>true,'site'=>music_provider_v1_site_projection($current),
            'installation_id'=>music_provider_v1_installation($pdo)['installation_id'],'unit'=>substr($receipt['unit_id'],0,12),
            'receipt'=>substr($receipt['issue_ref'],0,12),'state'=>$receipt['unit_state'],'charged_cents'=>0];
    });
}
