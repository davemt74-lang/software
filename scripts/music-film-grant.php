<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/includes/music-provider-bootstrap-v1.php';
try{
    $pdo=db();
    $args=json_decode(stream_get_contents(STDIN,8192),true,8,JSON_THROW_ON_ERROR);
    $action=$argv[1]??'';
    if($action==='approve')$result=['grant'=>music_film_grant($pdo,$args)];
    else{
        if(!in_array($action,['report','pause'],true))throw new InvalidArgumentException('Choose approve, report or pause.');
        $id=music_film_id($args['grant']??null);
        if($action==='pause')$pdo->prepare('UPDATE music_film_grants_v1 SET active=0 WHERE grant_id=?')->execute([$id]);
        $q=$pdo->prepare('SELECT grant_id,site_id,workspace_id,partner_id,creative_revision,active,expires_at,cap_cents,held_cents,settled_cents FROM music_film_grants_v1 WHERE grant_id=?');
        $q->execute([$id]);$result=$q->fetch(PDO::FETCH_ASSOC);
        if(!$result)throw new InvalidArgumentException('Unknown grant.');
        $q=$pdo->prepare('SELECT opportunity,state,quote_cents,charged_cents,vendor_credits,tokens,updated_at FROM music_film_receipts_v1 WHERE grant_id=? ORDER BY updated_at DESC');
        $q->execute([$id]);$result['receipts']=$q->fetchAll(PDO::FETCH_ASSOC);
    }
    echo json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
}catch(Throwable){
    fwrite(STDERR,"Could not complete this operation. Check the schema, input, original site and unique external funding receipt.\n");exit(1);
}
