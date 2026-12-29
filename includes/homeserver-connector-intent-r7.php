<?php
declare(strict_types=1);

require_once __DIR__.'/homeserver-connector-grants-r7.php';

/**
 * The canonical booking/fulfillment services may independently commit, enqueue
 * mail, or call a provider. A reservation must survive their failure and must
 * also be recognizable as occupied by the pre-upgrade workers.
 */
function homeserver_intent_r7_authority(PDO $pdo, int $actor, string $connector): array
{
    $grant=homeserver_grant_r7_row($pdo,$actor,$connector);
    if(!homeserver_grant_r7_active($grant)||(int)$grant['revision']<1){
        throw new RuntimeException('Connector access changed.');
    }
    return ['actor'=>$actor,'connector'=>$connector,'expected_revision'=>(int)$grant['revision'],
        'route'=>hash('sha256',$grant['binding'])];
}

function homeserver_intent_r7_run(PDO $pdo, int $actor, string $connector, string $operation, string $key,
    array $args, bool $lookup, callable $dispatch, callable $authorized): array
{
    if($pdo->inTransaction()||!(int)$pdo->getAttribute(PDO::ATTR_AUTOCOMMIT)){
        throw new RuntimeException('An independent action receipt is required.');
    }
    [$table,$field]=match($connector){
        'scheduling'=>['homeserver_scheduling_idempotency','booking'],
        'commerce'=>['homeserver_commerce_agent_idempotency','order'],
    };
    $authority=homeserver_intent_r7_authority($pdo,$actor,$connector);
    $sameGrant=static function() use ($authorized,$pdo,$actor,$connector,$authority): void {
        if(!$authorized()||homeserver_intent_r7_authority($pdo,$actor,$connector)!==$authority){
            throw new RuntimeException('Connector access changed.');
        }
    };
    ksort($args,SORT_STRING);
    // Keep the old digest for mixed-version readers. Also bind the exact
    // operation, original key (including case) and the active grant revision.
    $digest=hash('sha256',json_encode($args,JSON_THROW_ON_ERROR));
    $intent=$authority+['operation'=>$operation,'id'=>hash('sha256',$key),
        'fingerprint'=>hash('sha256',json_encode($args,JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR))];
    $check="Check the original $connector action before retrying.";
    $hold=static function() use ($lookup,$check): array {
        if($lookup)return ['state'=>'review_required'];
        throw new RuntimeException($check);
    };
    $read=$pdo->prepare("SELECT operation,response_json FROM $table WHERE user_id=? AND idempotency_key=? LIMIT 2");
    $read->execute([$actor,$key]);
    $rows=$read->fetchAll(PDO::FETCH_ASSOC);
    if($rows){
        $receipt=json_decode((string)$rows[0]['response_json'],true);
        if(count($rows)!==1||!is_array($receipt['intent']??null))return $hold();
        if($rows[0]['operation']!==$operation||($receipt['request_digest']??null)!==$digest
           ||($receipt['intent']['fingerprint']??null)!==$intent['fingerprint']
           ||($receipt['intent']['id']??null)!==$intent['id']){
            throw new InvalidArgumentException("The action key was used for a different $connector request.");
        }
        if($receipt['intent']!==$intent||isset($receipt['pending'])||!is_array($receipt[$field]??null))return $hold();
        $sameGrant();
        unset($receipt['request_digest'],$receipt['intent']);
        return $lookup ? ['state'=>'confirmed','receipt'=>$receipt] : $receipt;
    }
    // A missing row, even after a network timeout, is never an invitation to
    // send the original request from this read-only path.
    if($lookup)return $hold();
    $identity=[$actor,$operation,$key];
    $proof=['request_digest'=>$digest,'intent'=>$intent];
    $pending=json_encode(['pending'=>true,'error'=>$check]+$proof,JSON_THROW_ON_ERROR);
    $pdo->prepare("INSERT INTO $table(user_id,operation,idempotency_key,response_json) VALUES(?,?,?,?)")
        ->execute([...$identity,$pending]);
    $sameGrant();
    $result=$dispatch();
    if(!is_array($result[$field]??null)||$pdo->inTransaction())throw new RuntimeException($check);
    $json=json_encode($result+$proof,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    $write=$pdo->prepare("UPDATE $table SET response_json=? WHERE user_id=? AND operation=? AND idempotency_key=? AND BINARY response_json=?");
    $write->execute([$json,...$identity,$pending]);
    if($write->rowCount()!==1)throw new RuntimeException($check);
    $sameGrant();
    return $result;
}
