<?php
declare(strict_types=1);
/** Exact protocol declarations. Version labels alone never imply compatibility. */
function vp3_github_linked_contract_v1(mixed $raw,?string $product=null):array
{
    if(!is_array($raw)||array_is_list($raw)||array_diff(array_keys($raw),['contract','product','provides','peer','requires'])||($raw['contract']??null)!=='vp3.linked-release.v1'||!in_array($raw['product']??null,['cloud','homeserver'],true)||$product!==null&&$raw['product']!==$product||($raw['peer']??null)!==($raw['product']==='cloud'?'homeserver':'cloud'))throw new DomainException('The linked release contract is unavailable or identifies another product.',409);
    foreach(['provides','requires'] as $key){if(!is_array($raw[$key]??null)||!$raw[$key]||array_is_list($raw[$key])||count($raw[$key])>8)throw new DomainException('Bounded explicit protocol declarations are required.',409);foreach($raw[$key] as $name=>$value){if(!is_string($name)||!preg_match('/\A[a-z][a-z0-9_]{0,39}\z/D',$name))throw new DomainException('Protocol identifiers must be exact names.',409);
        if($key==='provides'){if(!is_int($value)||$value<1||$value>1000000)throw new DomainException('Protocol versions must be positive bounded integers.',409);}
        elseif(!is_array($value)||count($value)!==2||array_diff(array_keys($value),['min','max'])||!is_int($value['min'])||!is_int($value['max'])||$value['min']<1||$value['max']<$value['min']||$value['max']>1000000)throw new DomainException('Peer protocol bounds must be explicit inclusive integer ranges.',409);
    }ksort($raw[$key],SORT_STRING);}
    foreach($raw['requires'] as &$range)$range=['min'=>$range['min'],'max'=>$range['max']];unset($range);
    return ['contract'=>$raw['contract'],'product'=>$raw['product'],'provides'=>$raw['provides'],'peer'=>$raw['peer'],'requires'=>$raw['requires']];
}
function vp3_github_linked_compatibility_v1(?array $cloud,?array $homeserver):array
{
    if($cloud===null||$homeserver===null)return ['state'=>'unverified','compatible'=>false,'reasons'=>['contract_missing']];
    try{$cloud=vp3_github_linked_contract_v1($cloud,'cloud');$homeserver=vp3_github_linked_contract_v1($homeserver,'homeserver');}catch(DomainException){return ['state'=>'unverified','compatible'=>false,'reasons'=>['contract_invalid']];}
    $issues=[];foreach([[$cloud,$homeserver],[$homeserver,$cloud]] as [$client,$server])foreach($client['requires'] as $name=>$range){$provided=$server['provides'][$name]??null;if($provided===null)$issues[]=$client['product'].':'.$name.':missing';elseif($provided<$range['min']||$provided>$range['max'])$issues[]=$client['product'].':'.$name.':unsupported';}
    return ['state'=>$issues?'incompatible':'declared_compatible','compatible'=>!$issues,'reasons'=>$issues,'runtime_health_verified'=>false];
}
/** Both intermediate and final pairs must be supported. Neither unknown metadata nor an owner claim authorizes an order. */
function vp3_github_linked_order_v1(?array $currentCloud,?array $currentHome,array $targetCloud,array $targetHome,bool $cloudAlready=false,bool $homeAlready=false):array
{
    $final=vp3_github_linked_compatibility_v1($targetCloud,$targetHome);$out=['state'=>'unverified','orders'=>[],'recommended_order'=>[],'final'=>$final,'automatic_execution'=>false];if(!$final['compatible']){$out['state']=$final['state']==='incompatible'?'target_incompatible':'unverified';return $out;}
    if($currentCloud===null||$currentHome===null)return $out;
    $current=vp3_github_linked_compatibility_v1($currentCloud,$currentHome);$out['current']=$current;if($current['state']==='unverified')return $out;
    if($cloudAlready&&$homeAlready){$out['state']='targets_observed';return $out;}
    $cloudFirst=vp3_github_linked_compatibility_v1($targetCloud,$currentHome);$homeFirst=vp3_github_linked_compatibility_v1($currentCloud,$targetHome);
    if($cloudAlready){if($homeFirst['compatible'])$out['orders'][]=['homeserver'];}
    elseif($homeAlready){if($cloudFirst['compatible'])$out['orders'][]=['cloud'];}
    else{if($cloudFirst['compatible'])$out['orders'][]=['cloud','homeserver'];if($homeFirst['compatible'])$out['orders'][]=['homeserver','cloud'];}
    $out['state']=$out['orders']?'order_available':'bridge_release_required';$out['recommended_order']=$out['orders'][0]??[];return $out;
}
function vp3_github_linked_policy_digest_v1(array $policy):string
{
    $policy=vp3_github_linked_contract_v1($policy);$canonical=static function(array $map)use(&$canonical):array{ksort($map,SORT_STRING);foreach($map as &$value)if(is_array($value))$value=$canonical($value);return $map;};
    return hash('sha256',json_encode($canonical($policy),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
}

function vp3_github_linked_identity_v1(mixed $raw):array
{
    if(!is_array($raw)||array_diff(array_keys($raw),['contract','product','commit','tree_sha','policy_sha256'])||($raw['contract']??null)!=='vp3.release.identity.v1'||($raw['product']??null)!=='homeserver')throw new DomainException('Native identity format is unsupported.',409);
    foreach(['commit'=>40,'tree_sha'=>40,'policy_sha256'=>64] as $field=>$length)if(!is_string($raw[$field]??null)||!preg_match('/\A[a-f0-9]{'.$length.'}\z/D',$raw[$field]))throw new DomainException('Native source identity is incomplete.',409);
    return ['contract'=>$raw['contract'],'product'=>$raw['product'],'commit'=>$raw['commit'],'tree_sha'=>$raw['tree_sha'],'policy_sha256'=>$raw['policy_sha256']];
}
