<?php
declare(strict_types=1);

// Check actual device identities before treating any value as an opaque reference.
// The fixture's address and answers also occur by chance inside random hex IDs.
function learning_fixture_private_v1(mixed $value, array $devices, bool $ownerHistory=false): bool
{
    $encoded=json_encode($value,JSON_THROW_ON_ERROR);
    foreach($devices as $device){
        if($device===''||stripos($encoded,$device)!==false)return false;
    }
    if(preg_match('/Mike|Dara|Chris|Dave|Private answer|Private response|Private Way/i',$encoded))return false;
    if(!$ownerHistory&&preg_match('/Inspection|Availability|Private|repair budget/i',$encoded))return false;
    $check=static function(mixed $node,string $path)use(&$check):bool{
        if(is_array($node)){
            foreach($node as $key=>$item){
                $key=(string)$key;
                $ref=(preg_match('~^/(?:active|retired|goals|failures)$~D',$path)&&preg_match('/^[a-f0-9]{64}$/D',$key))
                    ||(str_ends_with($path,'/proof')&&preg_match('/^[a-f0-9]{32}$/D',$key));
                if(!$ref&&preg_match('/1927|47287|46324/',$key))return false;
                if(!$check($item,$path.'/'.($ref?'ref':$key)))return false;
            }
            return true;
        }
        if(!preg_match('/1927|47287|46324/',(string)$node))return true;
        // The owner sees an integer completion time. The same digits in
        // answers, other numbers or arbitrary strings are still private.
        if(is_int($node)&&$node>=1000000000&&$node<=4102444800
            &&preg_match('~^/groups/\d+/observations/\d+/finish$~D',$path))return true;
        if(!is_string($node))return false;
        if(preg_match('/^[a-f0-9]{32}$/D',$node)){
            return (bool)preg_match('~^/(?:groups/\d+/observations/\d+/id|active/ref/(?:nonce|(?:trials|finished)/\d+|test/(?:watch/\w+/\d+|runs/\w+/\d+/0))|\d+/last/\d+)$~D',$path);
        }
        return preg_match('/^[a-f0-9]{64}$/D',$node)
            &&preg_match('~^/(?:token|groups/\d+/key|active/ref/proof/ref|\d+/method)$~D',$path);
    };
    return $check($value,'');
}
