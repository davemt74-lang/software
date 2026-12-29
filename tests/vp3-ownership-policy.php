<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;

use VP3\Ownership\Policy;
require_once dirname(__DIR__).'/includes/vp3-ownership-policy.php';

$count = 0;
$check = static function(bool $condition, string $label) use (&$count): void {
    if (!$condition) throw new RuntimeException('FAILED '.$label);
    $count++;
};
$id = static fn(): string => bin2hex(random_bytes(16));
$availability = Policy::availability();
foreach (['sales_enabled','manufacturing_enabled','issuance_enabled'] as $key) {
    $check($availability[$key] === false, $key);
}
foreach (['type','kind','sku','item_type','product_type','format','delivery','delivery_mode',
          'purchase_type','product','asset_type'] as $key) {
    $check(Policy::protectedLine([$key => ' VP3-Edition ']), 'reserved item field '.$key);
}
foreach (['release','album_vinyl','track','merch','vinyl_license_pack','other','digital'] as $kind) {
    $check(!Policy::protectedLine(['type'=>$kind,'title'=>'My .vp3 recording']), 'legacy '.$kind);
}

$check(!Policy::protectedLine(['type'=>'merch','sku'=>'VP3']), 'legacy branded merchandise');
$check(!Policy::protectedLine(['kind'=>'vp3','site_id'=>$id()]), 'legacy streaming descriptor');
// Four public paths for one recording, plus a verified installation with no dependency on any of them.
$profile = ['listener'=>$id(),'player'=>$id(),'credential'=>$id(),'version'=>1];
$copy = ['unit'=>$id(),'root'=>$id(),'edition'=>$id(),'license'=>$id(),'item_type'=>Policy::ITEM,'verified'=>true];
$grant = ['rights'=>3,'issuer'=>'vp3','verified'=>true,'version'=>1] + $profile + $copy;
$local = compact('profile','copy','grant');
foreach (['public_stream','preview_clip','subscription','venue'] as $kind) {
    $check(Policy::access([$kind=>true])['source'] === $kind, 'independent public path');
    $check(Policy::access([$kind=>true], $local)['source'] === 'local_full', 'no public cutoff');
}
foreach ([0,-1,91,366,36500] as $days) {
    $rights = Policy::access(['days'=>$days,'account_closed'=>true,'connected'=>false,
        'paired'=>false,'history'=>false,'deleted_from_catalog'=>true], $local);
    $check($rights === ['source'=>'local_full','backup'=>true,'renewal'=>false,'raw_download'=>false,
        'vinyl'=>false,'print_credits'=>0,'source_master'=>false], 'no clock or subscription gate');
}
$legacy = ['raw_download'=>true,'vinyl'=>true,'print_credits'=>7,'source_master'=>false];
foreach ([null, $local] as $case) {
    $rights = Policy::access($legacy, $case);
    $check(array_intersect_key($rights, $legacy) === $legacy, 'existing purchase unchanged');
}
$check(Policy::access(['stream_link'=>true,'payer'=>true,'email'=>'shared@example.invalid'])['source']==='none', 'no implied rights');
foreach (['player','listener','credential','unit','license','root','edition','issuer','verified','rights','version'] as $key) {
    $wrong = $local;
    $wrong['grant'][$key] = $id();
    $check(Policy::access(['public_stream'=>true], $wrong)['source'] === 'locked', 'wrong '.$key);
    unset($wrong['grant'][$key]);
    $check(Policy::access([], $wrong)['source'] === 'locked', 'absent '.$key);
}
foreach ([0,2,null,'1'] as $version) {
    $wrong=$local;
    $wrong['profile']['version']=$version;
    $check(Policy::access([], $wrong)['source'] === 'locked', 'invalid local credential version');
}
$check(Policy::access([], [])['source'] === 'locked', 'no proof');
$backup = ['listener'=>$profile['listener'],'credential'=>$profile['credential'],'version'=>1,'unlocked'=>true];
$check(Policy::restorable($grant,$backup), 'complete proof');
foreach (['unlocked'=>false,'version'=>2,'credential'=>$id(),'listener'=>null] as $k=>$v) {
    $check(!Policy::restorable($grant, [$k=>$v]+$backup), 'invalid recovery '.$k);
}
$check(!Policy::restorable($grant,['listener'=>$id()]+$backup), 'wrong existing local listener');
$portable=$grant;
unset($portable['listener'],$portable['player']);
$check(Policy::restorable($portable,$backup),'clean restore has no preexisting profile');
$check(!Policy::restorable($grant,['service_code'=>$id()]), 'service code alone');

foreach (['vp3','stoneward'] as $store) {
    $target = ['environment'=>'test','store'=>$store,'origin'=>'https://artist.example',
        'merchant'=>$id(),'seller'=>$id(),'publisher'=>$id(),'artist'=>$id(),'installation'=>$id(),
        'site'=>$id(),'workspace'=>'7','edition'=>$id(),'grant_revision'=>'15','offer_digest'=>hash('sha256','frozen')];
    $approval = $target + ['issuer'=>'vp3','active'=>true,'verified_site'=>true,'seller_approved'=>true,
        'operations'=>['sell'],'valid_from'=>100,'valid_until'=>200];
    foreach (['sell','publish','manufacture'] as $op) {
        $check(Policy::authorized($target, ['operations'=>[$op]]+$approval, $op, 150), 'exact '.$op);
        $check(!Policy::authorized($target, ['operations'=>['connect','stream']]+$approval, $op, 150), 'no inherited '.$op);
    }
    foreach (array_keys($target) as $field) {
        $check(!Policy::authorized([$field=>'changed']+$target, $approval, 'sell', 150), 'scope '.$field);
        $bad = $approval;
        unset($bad[$field]);
        $check(!Policy::authorized($target, $bad, 'sell', 150), 'missing scope '.$field);
    }
    foreach (['active','verified_site','seller_approved'] as $field) {
        $check(!Policy::authorized($target, [$field=>false]+$approval, 'sell', 150), 'revoked '.$field);
    }
    foreach (['publish','manufacture','sign','issue','approve_performance','stream'] as $op) {
        $check(!Policy::authorized($target, $approval, $op, 150), 'sale cannot '.$op);
    }
    $check(!Policy::authorized($target,$approval,'sell',99) && !Policy::authorized($target,$approval,'sell',200), 'business time');
    $check(!Policy::authorized($target,['issuer'=>'stoneward']+$approval,'sell',130), 'single issuer');
}

// One contributor can approve a role on a limited interval without allowing a name, an
// external listen, a second take, another performer or any automatic endorsement.
$take = ['performer'=>$id(),'edition'=>$id(),'take'=>$id(),'revision'=>$id(),'part'=>$id(),
    'role'=>'vocal','start'=>10,'end'=>80];
$consent = $take + ['confirmed'=>true,'actor_role'=>'performer','uses'=>['role_credit'=>true]];
$check(Policy::permitted($take,$consent,'role_credit'), 'permitted role');
$check(Policy::permitted(['start'=>30,'end'=>60]+$take,$consent,'role_credit'), 'authorized subset');
foreach (['name_credit','external_listening','declaration','human_verified'] as $use) {
    $check(!Policy::permitted($take,$consent,$use), 'reject '.$use);
}
foreach (['actor_role'=>'seller','confirmed'=>false,'start'=>11,'end'=>79,'role'=>'guitar','part'=>$id(),
          'edition'=>$id(),'take'=>$id(),'revision'=>$id(),'performer'=>$id()] as $field=>$value) {
    $check(!Policy::permitted($take,[$field=>$value]+$consent,'role_credit'), 'wrong consent '.$field);
}
echo "PASS ownership policy $count checks\n";
