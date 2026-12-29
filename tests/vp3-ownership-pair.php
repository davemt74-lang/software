<?php
declare(strict_types=1);

// Usage: php tests/vp3-ownership-pair.php /path/to/stoneward
// Only synthetic random identifiers, separate application code and a disposable local register.
if (PHP_SAPI !== 'cli') exit;
use VP3\Ownership\Policy;
use VP3\Ownership\Rehearsal;
require_once dirname(__DIR__).'/includes/vp3-ownership-rehearsal.php';

if (($argv[1] ?? '') === '--worker') {
    $reg = new Rehearsal($argv[2]);
    echo "ready\n";
    [$op,$args] = json_decode(trim(fgets(STDIN)),true,32,JSON_THROW_ON_ERROR);
    try {
        match ($op) {
            'claim' => $reg->claim(...$args),
            'enroll' => $reg->enroll(...$args),
            'reconcile' => $reg->reconcile(...$args),
        };
        echo 'ok';
    } catch (DomainException $e) {
        echo $e->getMessage();
    }
    exit;
}

function race(string $dir, array $attempts): array
{
    $jobs = [];
    foreach ($attempts as $attempt) {
        $proc = proc_open([PHP_BINARY,__FILE__,'--worker',$dir],[['pipe','r'],['pipe','w'],STDERR],$pipes);
        $jobs[] = [$proc,$pipes,$attempt];
    }
    foreach ($jobs as [, $pipes]) {
        if (trim(fgets($pipes[1])) !== 'ready') throw new RuntimeException('worker init failed');
    }
    foreach ($jobs as [, $pipes, $attempt]) {
        fwrite($pipes[0], json_encode($attempt, JSON_THROW_ON_ERROR)."\n");
        fclose($pipes[0]);
    }
    $answers = [];
    foreach ($jobs as [$proc, $pipes]) {
        $answers[] = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($proc) !== 0) throw new RuntimeException('worker failed');
    }
    return $answers;
}

$count = 0;
function checkOwnership(bool $ok, string $case): void
{
    global $count;
    if (!$ok) throw new RuntimeException('FAIL '.$case);
    ++$count;
}
function denyOwnership(string $reason, callable $f): void
{
    try { $f(); } catch (DomainException $e) {
        checkOwnership($reason === $e->getMessage(), 'expected '.$reason.' received '.$e->getMessage());
        return;
    }
    throw new RuntimeException('Unexpected acceptance '.$reason);
}
$sw = realpath($argv[1] ?? dirname(__DIR__,2).'/stoneward');
if (!$sw || !is_file($sw.'/api/vp3-edition-store.php')) throw new RuntimeException('Stoneward checkout required');
checkOwnership(hash_file('sha256',dirname(__DIR__).'/includes/vp3-ownership-policy.php')
    === hash_file('sha256',$sw.'/api/vp3-ownership-policy.php'), 'same contract in both products');
require_once $sw.'/api/vp3-edition-store.php';
require_once dirname(__DIR__).'/includes/commerce-edition-guard-v1.php';

$id = static fn(): string => bin2hex(random_bytes(16));
$proof = static fn(): string => bin2hex(random_bytes(32));
$profile = static fn(): array => ['listener'=>$id(),'credential'=>$id(),'proof'=>$proof(),'reopened'=>true];
$guest = $profile();
$other = $profile();
$payer = $profile();
$account = $proof();
$seller = $id();
$orderNumber = $id();
$line = $id();
$root = sys_get_temp_dir().'/vp3-ownership-'.bin2hex(random_bytes(12));
umask(0077);
if (!mkdir($root,0700)) throw new RuntimeException('private fixture required');
try {
    $register = new Rehearsal($root);
    $issued = [];
    foreach (['vp3','stoneward'] as $store) {
        $scope = ['environment'=>'test','store'=>$store,'seller'=>$seller,'merchant'=>$id(),'installation'=>$id(),
            'site'=>$id(),'origin'=>'https://'.$store.'.example','workspace'=>'4','artist'=>$id(),
            'publisher'=>$id(),'edition'=>$id(),'offer_digest'=>$proof(),'grant_revision'=>'15'];
        $approval = $scope + ['issuer'=>'vp3','active'=>true,'verified_site'=>true,'seller_approved'=>true,
            'operations'=>['sell'],'valid_from'=>100,'valid_until'=>200];
        $lineItem = ['order'=>$orderNumber,'line'=>$line,'quantity'=>1,'item_type'=>Policy::ITEM,
            'amount'=>1499,'currency'=>'USD','route'=>'download','billing'=>$proof(),
            'settlement'=>$proof(),'invitations'=>[$proof()]];
        $invite = $lineItem['invitations'][0];
        $merchant = $lineItem['settlement'];
        $billing = $lineItem['billing'];
        checkOwnership(commerce_edition_requires_review_v1(['items'=>[$lineItem]])
            && sf_vp3_edition_in_quote(['items'=>[$lineItem]]), 'protected in both carts');
        $live = ['environment'=>'live'];
        denyOwnership('seller_not_approved',fn()=>$register->reserve($live+$scope,$live+$approval,$lineItem,110));
        denyOwnership('seller_not_approved',fn()=>$register->reserve($scope,['verified_site'=>false]+$approval,$lineItem,110));
        [$unit] = $register->reserve($scope,$approval,$lineItem,110);
        $duplicates=['line'=>$id()]+$lineItem;
        denyOwnership('duplicate_invite',fn()=>$register->reserve($scope,$approval,$duplicates,110));
        checkOwnership(!isset($issued[$unit]), 'store namespaces do not alias');
        checkOwnership([$unit] === $register->reserve($scope,$approval,$lineItem,112),'idempotent retry');
        denyOwnership('changed_reservation',fn()=>$register->reserve($scope,$approval,['amount'=>999]+$lineItem,110));
        denyOwnership('unavailable',fn()=>$register->claim($unit,$invite,$guest,true));
        denyOwnership('unavailable',fn()=>$register->reconcile($unit,$billing,'paid'));
        $register->reconcile($unit,$merchant,'paid');
        denyOwnership('independent_proof_required',fn()=>$register->claim($unit,$invite,['proof'=>$invite]+$guest,true));
        denyOwnership('prepare_local_profile',fn()=>$register->claim($unit,$invite,$guest,false));
        denyOwnership('prepare_local_profile',fn()=>$register->claim($unit,$invite,['reopened'=>false]+$guest,true));
        denyOwnership('unavailable',fn()=>$register->claim($unit,$billing,$payer,true));
        denyOwnership('unavailable',fn()=>$register->replaceDeclined($unit,$billing));
        $register->decline($unit,$invite);
        denyOwnership('unavailable',fn()=>$register->claim($unit,$invite,$other,true));
        denyOwnership('unavailable',fn()=>$register->replaceDeclined($unit,$merchant));
        $replacement = $register->replaceDeclined($unit,$billing);
        denyOwnership('duplicate_invite',fn()=>$register->reserve($scope,$approval,$duplicates,114));
        denyOwnership('unavailable',fn()=>$register->claim($unit,$invite,$other,true));
        checkOwnership($register->reserve($scope,$approval,$lineItem,114)===[$unit],'same unit after new invitation');
        $invite = $replacement;
        $receipt = $register->claim($unit,$invite,$guest,true);
        denyOwnership('unavailable',fn()=>$register->decline($unit,$invite));
        denyOwnership('unavailable',fn()=>$register->replaceDeclined($unit,$billing));
        $register = new Rehearsal($root); // the reply disappeared before the recipient could save
        checkOwnership($register->claim($unit,$invite,$guest,true) === $receipt,'one claim through lost reply');
        denyOwnership('unavailable',fn()=>$register->claim($unit,$invite,$other,true));
        denyOwnership('unavailable',fn()=>$register->resume($unit,$payer));
        denyOwnership('unavailable',fn()=>$register->resume($unit,['proof'=>$other['proof']]+$guest));
        $invoice = $register->invoice($unit,$billing);
        checkOwnership($invoice === ['item_type'=>Policy::ITEM,'payment'=>'paid','simulation'=>true], 'invoice only');
        denyOwnership('unavailable',fn()=>$register->invoice($unit,$invite));
        $changed = ['artist'=>$id(),'origin'=>'https://changed.example','installation'=>$id()];
        denyOwnership('seller_not_approved',fn()=>$register->reserve($changed+$scope,$approval,$lineItem,113));
        denyOwnership('changed_reservation',fn()=>$register->reserve($changed+$scope,$changed+$approval,$lineItem,113));
        denyOwnership('seller_not_approved',fn()=>$register->reserve($scope,$approval,$lineItem,201));
        checkOwnership($register->resume($unit,$guest) === $receipt, 'original assignment survives expired site');
        // Reporting projections from both products must not confer a listener entitlement.
        $projection = sf_vp3_edition_invoice(['id'=>'SF-1','user_id'=>1,'quote'=>['items'=>[$lineItem+[
            'listener'=>$guest['listener'],'delivery'=>$receipt,'price_cents'=>1499]]]]);
        foreach ([$invite,$receipt,$guest['listener'],$merchant,$billing] as $secret) {
            checkOwnership(!str_contains(json_encode($projection),$secret),'no gift material in export');
        }
        $register->reconcile($unit,$merchant,'refunded');
        denyOwnership('review_payment',fn()=>$register->reconcile($unit,$merchant,'paid'));
        checkOwnership($register->resume($unit,$guest,true)===$receipt,'refund after assignment preserves resume');
        $issued[$unit]=$receipt;
        // One digital gift plus two USB cards, one cancellation. Keep remaining lines retrievable.
        $cards = ['line'=>$id(),'route'=>'usb','quantity'=>2,'invitations'=>[$proof(),$proof()]] + $lineItem;
        [$first,$second]=$register->reserve($scope,$approval,$cards,112);
        $register->reconcile($second,$merchant,'cancelled');
        $register->reconcile($first,$merchant,'paid');
        denyOwnership('review_payment',fn()=>$register->reconcile($second,$merchant,'paid'));
        denyOwnership('unavailable',fn()=>$register->claim($second,$cards['invitations'][1],$guest,true));
        denyOwnership('unavailable',fn()=>$register->decline($first,$cards['invitations'][0]));
        $assigned = race($root,[
            ['claim',[$first,$cards['invitations'][0],$guest,true]],
            ['claim',[$first,$cards['invitations'][0],$other,true]],
        ]);
        checkOwnership(in_array($assigned,[['ok','unavailable'],['unavailable','ok']],true),'one guest won');
        $winner = $assigned[0]==='ok' ? $guest : $other;
        checkOwnership($register->resume($first,$winner,true) !== $receipt,'one new distinct unit');
        checkOwnership($register->invoice($second,$billing)['payment']==='cancelled','cancelled tracked separately');
        $extra = ['line'=>$id(),'route'=>'qr','invitations'=>[$proof()]]+$lineItem;
        [$card]=$register->reserve($scope,$approval,$extra,112);
        $register->reconcile($card,$merchant,'paid');
        $outcomes=race($root,[['claim',[$card,$extra['invitations'][0],$guest,true]],['reconcile',[$card,$merchant,'refunded']]]);
        checkOwnership($outcomes[1]==='ok' && in_array($outcomes[0],['ok','unavailable'],true),'refund race serialized');
        if ($outcomes[0]==='ok') checkOwnership(str_starts_with($register->resume($card,$guest),'practice-'),'assigned before refund');
        else denyOwnership('unavailable',fn()=>$register->resume($card,$guest));
        echo "PASS $store guest, mixed order, privacy, reconnect, simultaneous claimants and refund race\n";
    }
    denyOwnership('independent_proof_required',fn()=>$register->accountLink($guest,$guest['proof'],true,true));
    denyOwnership('consent_required',fn()=>$register->accountLink($guest,$account,false,true));
    $register->accountLink($guest,$account,true,true);
    denyOwnership('unavailable',fn()=>$register->accountLink($other,$account,true,true));
    denyOwnership('unavailable',fn()=>$register->accountLink($guest,$proof(),true,false));
    $register->accountLink($guest,$account,true,false);
    $register->accountLink($other,$account,true,true);
    denyOwnership('confirm_enrollment',fn()=>$register->enroll($guest,$id(),false));
    $players=[];
    for ($j=0;$j<4;++$j) {
        $players[]=$id();
        checkOwnership($register->enroll($guest,$players[$j],true)===$j+1,'slot count');
    }
    $final = race($root, [['enroll',[$guest,$id(),true]],['enroll',[$guest,$id(),true]]]);
    sort($final);
    checkOwnership($final===['connected_limit','ok'],'single shared fifth slot');
    $sixth=$id();
    denyOwnership('connected_limit',fn()=>$register->enroll($guest,$sixth,true));
    denyOwnership('unavailable',fn()=>$register->enroll(['proof'=>$proof()]+$guest,$sixth,true));
    $backup=['listener'=>$guest['listener'],'credential'=>$guest['credential'],'version'=>1,'unlocked'=>true];
    foreach ($issued as $unit=>$receipt) {
        denyOwnership('unavailable',fn()=>$register->resume($unit,$other));
        checkOwnership($register->resume($unit,$guest)===$receipt,'same recipient after account removal');
        $bound = ['verified'=>true,'issuer'=>'vp3','unit'=>$unit,'credential'=>$guest['credential'],'version'=>1,'rights'=>3];
        checkOwnership(Policy::restorable($bound,$backup), 'same backup on both stores at full enrollment');
        checkOwnership(!Policy::restorable(['listener'=>$other['listener']]+$bound,$backup),'wrong existing profile binding');
        checkOwnership(!Policy::restorable($bound,['credential'=>$other['credential']]+$backup),'different credential');
    }
    checkOwnership($register->enroll($guest,$sixth,true,$players[0])===5,'replace');
    checkOwnership($register->enroll($guest,$sixth,true,$players[0])===5,'lost response on swap');
    denyOwnership('stale_replacement', fn()=>$register->enroll($guest,$id(),true,$players[0]));
    echo "PASS shared slots, offline proof decisions and private account boundaries ($count checks)\n";
} finally {
    unset($register);
    foreach (glob($root.'/phase1-practice.sqlite*') as $path) unlink($path);
    rmdir($root);
}
