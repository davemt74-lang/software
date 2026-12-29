<?php
declare(strict_types=1);
// Run in the VP3 checkout: php tests/vp3-orders.php /path/to/stoneward
// Each store loads its own PHP implementation in a fresh process. All private
// rows, readbacks and merchant events belong to a disposable test register.
if (PHP_SAPI!=='cli') exit;
$mode = $argv[1]??'';
$project = in_array($mode,['--store','--event'],true) ? $argv[2] : dirname(__DIR__);
require_once $project.'/includes/vp3-dispatch.php';

function ok(bool $condition): void {
    if (!$condition) throw new LogicException('Unexpected result at line '.debug_backtrace()[0]['line']);
}
function reject(callable $call): void {
    try { $call(); } catch (Vp3BuilderProblem $e) {
        ok(in_array($e->getCode(),[403,404,409,422],true));
        return;
    }
    throw new LogicException('Expected rejection at line '.debug_backtrace()[0]['line']);
}
function act(Vp3Dispatch $d,string $action,array $params=[]): array {
    $out = $d->atomic(fn()=>Vp3Orders::execute($d,$action,$params));
    ok($out['test']===true);
    return $out['order']??$out;
}
function runStock(Vp3Dispatch $d,string $action,array $b): array {
    return $d->atomic(fn()=>Vp3Production::execute($d,$action,$b));
}
function reserveLine(string $kind='digital',int $quantity=1,array $units=[]): array {
    return ['request'=>vp3b_id(),'lines'=>[compact('kind','quantity','units')]];
}
if ($mode==='--event') {
    [$dir,$store,$edition,$offer,$action,$b] = json_decode(fgets(STDIN),true,18,JSON_THROW_ON_ERROR);
    $worker = new Vp3Dispatch($dir,$store,$edition,$offer);
    echo "ready\n";
    fgets(STDIN);
    try { echo vp3b_encode(act($worker,$action,$b)); }
    catch (Vp3BuilderProblem $e) { echo '{"rejected":true}'; }
    exit;
}
function raceOrders(Vp3Dispatch $d,array $actions): array {
    global $project;
    $workers = [];
    foreach ($actions as [$action,$b]) {
        $proc = proc_open([PHP_BINARY,__FILE__,'--event',$project],[['pipe','r'],['pipe','w'],STDERR],$pipes);
        $workers[] = [$proc,$pipes];
        fwrite($pipes[0],vp3b_encode([$d->dir,$d->store,$d->edition,$d->offer,$action,$b])."\n");
    }
    foreach ($workers as [$proc,$pipes]) ok(trim(fgets($pipes[1]))==='ready');
    foreach ($workers as [$proc,$pipes]) { fwrite($pipes[0],"go\n"); fclose($pipes[0]); }
    $replies = [];
    foreach ($workers as [$proc,$pipes]) {
        $replies[]=json_decode(stream_get_contents($pipes[1]),true,18,JSON_THROW_ON_ERROR);
        fclose($pipes[1]);
        ok(proc_close($proc)===0);
    }
    return $replies;
}

function inventory(Vp3Dispatch $d,string $kind,int $quantity): array {
    $r = runStock($d,'create',compact('kind','quantity')+['approved'=>true,'collectorTerms'=>true,'request'=>vp3b_id()]);
    $run = $r['run']['id'];
    $station = vp3b_id();
    $work = [];
    if ($kind==='qr') {
        $job = runStock($d,'print',compact('run','station')+['slots'=>range(1,$quantity),'request'=>vp3b_id(),'proof'=>true]);
        runStock($d,'confirm',array_intersect_key($job,array_flip(['job','station','signature']))+['matched'=>true,'custody'=>true]);
        return array_column($job['cards'],'unit');
    }
    foreach (range(1,$quantity) as $slot) {
        $job = runStock($d,'start',compact('run','slot','station')+['request'=>vp3b_id()]);
        $card = $job['cards'][0];
        $id = $card['unit'];
        $work[] = $id;
        // Simulate a presealed collector profile for the commerce-only test.
        if ($kind==='collector') $d->sql('UPDATE units SET listener=?, recipient=? WHERE id=?',
            [vp3b_id(),vp3b_hash($id),$id]);
        $confirm = array_intersect_key($job,array_flip(['job','station','signature']));
        ok(runStock($d,'verify',$confirm+['bytes'=>32,'digest'=>vp3b_hash($id)])['verified']);
        runStock($d,'finish',$confirm+['insert'=>$card['insert'],'ejected'=>true,'custody'=>true,'collectorSealed'=>true]);
    }
    return $work;
}

$dir = sys_get_temp_dir().'/vp3-orders-'.vp3b_id();
$brand = basename($project);
$store = substr(vp3b_hash(['test',$brand]),0,32);
$edition = vp3b_id();
$offer = ['title'=>'Studio','kind'=>'album','tracks'=>3,'bytes'=>23456,'artist'=>'Local artist',
    'digest'=>vp3b_hash(['A','B','A']),'revision'=>vp3b_hash('evidence v1'),'seller'=>vp3b_id(),
    'merchant'=>'test-'.$store,'currency'=>'USD','amount'=>1599];
$factory = static fn(string $unit)=>['bytes'=>32,'digest'=>vp3b_hash($unit),
    'rootId'=>substr(vp3b_hash(['root',$unit]),0,32),'children'=>array_map(fn($n)=>substr(vp3b_hash([$unit,$n]),0,32),[1,2,3])];
$options = ['factory'=>$factory,'collector'=>$factory];
try {
    $d = new Vp3Dispatch($dir,$store,$edition,$offer,$options);
    $disconnected = new Vp3Dispatch($dir,$store,$edition,$offer,['sell'=>false,'manufacture'=>false]);
    $drift = new Vp3Dispatch($dir,$store,$edition,$offer,['current'=>false]);
    $other = new Vp3Dispatch($dir,vp3b_id(),$edition,$offer);
    $stale = new Vp3Dispatch($dir,$store,$edition,['revision'=>vp3b_hash('changed')]+$offer);
    $do = static fn(string $action,array $b=[])=>act($d,$action,$b);
    reject(fn()=>new Vp3Dispatch($dir,$store,$edition,$offer,['environment'=>'live']));
    reject(fn()=>act($disconnected,'reserve',reserveLine()));
    reject(fn()=>act($drift,'reserve',reserveLine()));
    foreach (['print','collectible','nft','vinyl','mp3','album','subscription'] as $kind) {
        reject(fn()=>$do('reserve',reserveLine($kind)));
    }
    foreach ([0,101] as $count) reject(fn()=>$do('reserve',reserveLine('digital',$count)));
    foreach (['price'=>0,'item_type'=>'other','recipient'=>'owner','quantity'=>'2','quantity_override'=>1] as $k=>$v) {
        $bad = reserveLine();
        $bad['lines'][0][$k] = $v;
        reject(fn()=>$do('reserve',$bad));
    }
    foreach (['single','ep'] as $type) {
        $api = new Vp3Dispatch($dir,$store,vp3b_id(),['kind'=>$type,'tracks'=>$type==='single'?1:2]+$offer);
        $q = act($api,'reserve',reserveLine());
        $paid = act($api,'simulate',['order'=>$q['id'],'result'=>'cleared']);
        ok($paid['units'][0]['state']==='delivered');
        reject(fn()=>$do('get',['order'=>$q['id']]));
    }
    ok($do('list')['orders']===[]);
    echo "PASS $brand isolated test merchant, single/EP lines and no legacy rights\n";

    $batch = new Vp3Dispatch($dir,$store,vp3b_id(),$offer,$options);
    $pause = new Vp3Dispatch($dir,$store,$batch->edition,$offer,['claimsPaused'=>true]+$options);
    $oldest=act($batch,'reserve',reserveLine());
    for ($n=0;$n<100;++$n) act($batch,'reserve',reserveLine());
    $first=act($batch,'list');
    $last=act($batch,'list',['page'=>1]);
    ok(count($first['orders'])===100 && $first['more'] && $last['orders']===[$oldest] && !$last['more']);
    reject(fn()=>act($batch,'list',['page'=>-1]));
    echo "PASS $brand 101 orders, earlier unfulfilled positions still accessible\n";

    $qr=inventory($batch,'qr',1);
    $usb=inventory($batch,'usb',1);
    $kit=inventory($batch,'collector',1);
    reject(fn()=>act($pause,'reserve',reserveLine()));
    reject(fn()=>act($pause,'reserve',reserveLine('qr',1,$qr)+['delayed'=>true]));
    $q=act($batch,'reserve',reserveLine('qr',1,$qr));
    $charge=['order'=>$q['id'],'result'=>'cleared'];
    reject(fn()=>act($pause,'simulate',$charge));
    act($batch,'simulate',$charge);
    $ship=['order'=>$q['id'],'unit'=>$qr[0],'method'=>'pickup'];
    reject(fn()=>act($pause,'handoff',$ship+['delayed'=>true]));
    act($batch,'handoff',$ship);
    ok(act($pause,'handoff',$ship)['units'][0]['state']==='delivered');
    $cart=reserveLine('usb',1,$usb);
    reject(fn()=>act($pause,'reserve',$cart));
    $consent=['delayed'=>true];
    $u=act($pause,'reserve',$cart+$consent);
    $pay=['order'=>$u['id'],'result'=>'cleared'];
    reject(fn()=>act($pause,'simulate',$pay));
    act($pause,'simulate',$pay+$consent);
    $deliver=['order'=>$u['id'],'unit'=>$usb[0],'method'=>'pickup'];
    reject(fn()=>act($pause,'handoff',$deliver));
    ok(act($pause,'handoff',$deliver+$consent)['units'][0]['state']==='delivered');
    try {
        $pause->challenge(['unit'=>$usb[0],'recipient'=>vp3b_hash('test'),'listener'=>vp3b_id(),'code'=>$pause->code($usb[0],1)]);
        throw new LogicException('Expected paused activation');
    } catch (Vp3BuilderProblem $e) {ok($e->getCode()===503);}
    $sealed=act($pause,'reserve',reserveLine('collector',1,$kit));
    act($pause,'simulate',['order'=>$sealed['id'],'result'=>'cleared']);
    ok(act($pause,'handoff',['order'=>$sealed['id'],'unit'=>$kit[0],'method'=>'pickup'])['units'][0]['state']==='delivered');
    echo "PASS $brand interrupted activation, delayed USB consent, QR hold and sealed kits\n";

    $multi=act($batch,'reserve',reserveLine('digital',2));
    $changed=new Vp3Dispatch($dir,$store,$batch->edition,$offer,['current'=>false]);
    $event=['order'=>$multi['id'],'result'=>'cleared','event'=>vp3b_id()];
    act($changed,'simulate',$event);
    $r=act($changed,'refund',['order'=>$multi['id'],'unit'=>$multi['units'][0]['id']]);
    ok($r['status']==='review' && $r['refunded']===1599);
    $r=act($batch,'simulate',$event);
    ok($r['status']==='partial_refund' && $r['units'][0]['refund'] && !isset($r['units'][0]['url'])
        && isset($r['units'][1]['url']) && act($batch,'simulate',$event)===$r);
    echo "PASS $brand paid source review resumes only remaining copies after partial refund\n";

    $accepted = $do('reserve',reserveLine());
    $settlement = ['order'=>$accepted['id'],'result'=>'cleared','event'=>vp3b_id()];
    $held = act($drift,'simulate',$settlement);
    ok($held['status']==='review' && $held['settled'] && !isset($held['units'][0]['url']));
    ok(act($drift,'simulate',$settlement)===$held);
    $restored = act($disconnected,'simulate',$settlement);
    ok($restored['status']==='paid' && $restored['units'][0]['id']===$held['units'][0]['id'] &&
        isset($restored['units'][0]['url']));
    $unpaid = $do('reserve',reserveLine());
    $obligation = act($drift,'simulate',['order'=>$unpaid['id'],'result'=>'cleared']);
    $remedy = act($drift,'refund',['order'=>$unpaid['id'],'unit'=>$obligation['units'][0]['id']]);
    ok($remedy['status']==='refunded' && !isset($remedy['units'][0]['url']));
    echo "PASS $brand source drift after reserve, paid review, original-term restoration and refund\n";

    $usb = inventory($d,'usb',2);
    $qr = inventory($d,'qr',100);
    $kit = inventory($d,'collector',1);
    $counter = $d->sql('SELECT count(*) FROM units')->fetchColumn();
    $duplicate = reserveLine('digital');
    $duplicate['lines'][] = ['kind'=>'usb','quantity'=>2,'units'=>[$usb[0],$usb[0]]];
    reject(fn()=>$do('reserve',$duplicate));
    $wrong = reserveLine();
    $wrong['lines'][] = ['kind'=>'qr','quantity'=>1,'units'=>[$usb[1]]];
    reject(fn()=>$do('reserve',$wrong));
    ok($d->sql('SELECT count(*) FROM units')->fetchColumn()===$counter);

    $request = reserveLine('usb',2,$usb);
    $request['lines'][] = ['kind'=>'digital','quantity'=>1,'recipient'=>'gift'];
    $replies = raceOrders($d,array_fill(0,3,['reserve',$request]));
    $reserved = $replies[0];
    ok($replies[0]===$replies[1] && $replies[1]===$replies[2]);
    ok($reserved['total']===4797 && count($reserved['units'])===3 &&
        array_column($reserved['units'],'ordinal')===[1,2,1] && array_column($reserved['units'],'line')===['1','1','2']);
    ok($d->sql('SELECT count(*) FROM units')->fetchColumn()===$counter+1);
    $changed = $request;
    $changed['lines'][1]['recipient'] = 'guest';
    reject(fn()=>$do('reserve',$changed));
    $order = $reserved['id'];
    $target = compact('order');
    $digital = $reserved['units'][2]['id'];
    $payment = $target+['result'=>'cleared','event'=>vp3b_id()];
    $ship = $target+['unit'=>$usb[0],'method'=>'ship','parcel'=>'A-001'];
    reject(fn()=>act($other,'get',$target));
    reject(fn()=>act($stale,'simulate',$payment));
    foreach (['merchant'=>'test-wrong','seller'=>vp3b_id(),'currency'=>'EUR','amount'=>1598,
              'digest'=>vp3b_hash('changed'),'tracks'=>4] as $field=>$value) {
        $changedMerchant = new Vp3Dispatch($dir,$store,$edition,[$field=>$value]+$offer);
        reject(fn()=>act($changedMerchant,'simulate',$payment));
    }
    ok($do('get',$target)===$reserved);
    reject(fn()=>$do('handoff',$ship));
    foreach (['amount'=>4797,'currency'=>'USD','merchant'=>$offer['merchant'],'paid'=>true,
        'verified'=>true,'environment'=>'live','provider'=>'live','signature'=>'bogus'] as $key=>$value) {
        reject(fn()=>$do('simulate',$payment+[$key=>$value]));
    }
    $event = vp3b_id();
    foreach (['pending','failed','partial','review'] as $result) {
        $state = $do('simulate',compact('order','result','event'));
        ok($state['status']===$result && !isset($state['units'][2]['code']));
        reject(fn()=>$do('simulate',['order'=>$order,'event'=>$event,'result'=>'cleared']));
        $event = vp3b_id();
    }
    reject(fn()=>$do('cancel',$target));
    ok(act($disconnected,'reserve',$request)['id']===$order);
    $paid = act($disconnected,'simulate',$payment);
    ok($paid['status']==='paid' && array_column($paid['units'],'state')===['paid','paid','delivered']);
    ok(array_filter(array_column($paid['units'],'code'))===[$d->code($digital,1)]);
    $repeat = $payment;
    $repeat['event'] = vp3b_id();
    foreach (raceOrders($d,[['simulate',$payment],['simulate',$repeat],['simulate',$payment]]) as $retry) ok($retry===$paid);
    ok($d->sql("SELECT COUNT(*) FROM dispatch_events WHERE ref=? AND event='order.cleared'",[$order])->fetchColumn()===1);
    reject(fn()=>act($drift,'handoff',$ship));
    $box = act($disconnected,'handoff',$ship);
    ok($box['units'][0]['state']==='delivered' && $box['units'][1]['state']==='paid');
    ok($do('handoff',$ship)===$box);
    reject(fn()=>$do('handoff',['parcel'=>'replacement']+$ship));
    reject(fn()=>$do('handoff',['unit'=>$digital]+$ship));
    $box = $do('handoff',['unit'=>$usb[1],'parcel'=>'B-002']+$ship);
    ok($box['units'][1]['parcel']==='B-002');
    $lost = $do('hold',$target+['unit'=>$usb[1],'reason'=>'lost']);
    ok($lost['units'][1]['state']==='delivered' && $lost['units'][1]['hold']==='lost');
    echo "PASS $brand atomic reservation, split shipment, loss, callbacks and disconnected replay\n";

    $held = $do('hold',$target+['unit'=>$digital,'reason'=>'damaged']);
    ok($held['units'][2]['state']==='held' && !isset($held['units'][2]['code']));
    $repair = $target+['unit'=>$digital,'confirm'=>true,'request'=>vp3b_id()];
    reject(fn()=>$do('resume',['confirm'=>false]+$repair));
    reject(fn()=>act($disconnected,'resume',$repair));
    reject(fn()=>act($drift,'resume',$repair));
    $resume = $do('resume',$repair);
    ok($do('resume',$repair)===$resume && $resume['units'][2]['code']!==$paid['units'][2]['code']);
    $do('hold',$target+['unit'=>$digital,'reason'=>'lost']);
    $next = $do('resume',['request'=>vp3b_id()]+$repair);
    ok($do('resume',$repair)===$next && $d->unit($digital)['generation']===3);
    // The guest suite exercises the actual owner proof. Here mark its winning
    // transaction and check the result after a billing callback.
    $listener = vp3b_id();
    $d->sql("UPDATE units SET state='claimed',listener=?,recipient=?,claimed=? WHERE id=?",
        [$listener,vp3b_hash('guest'),time(),$digital]);
    $refund = $target+['line'=>'2','ordinal'=>1];
    reject(fn()=>$do('refund',$refund+['unit'=>$usb[0]]));
    $partial = $do('refund',$refund);
    ok($partial['refunded']===1599 && $partial['status']==='partial_refund' && $do('refund',$refund)===$partial);
    ok($d->unit($digital)['listener']===$listener && $partial['units'][2]['state']==='claimed');
    reject(fn()=>$do('resume',['request'=>vp3b_id()]+$repair));
    $return = $do('hold',$target+['unit'=>$usb[0],'reason'=>'return']);
    $refundUsb = $do('refund',$target+['unit'=>$usb[0]]);
    ok($return['units'][0]['state']==='delivered' && $refundUsb['units'][0]['state']==='delivered');
    ok($refundUsb['refunded']===3198 && !$refundUsb['units'][1]['refund']);
    $pending = $do('reserve',reserveLine('digital',2));
    $pending = $do('simulate',['order'=>$pending['id'],'result'=>'cleared']);
    $before = $do('refund',['order'=>$pending['id'],'unit'=>$pending['units'][0]['id']]);
    ok($before['units'][0]['state']==='refunded' && !isset($before['units'][0]['code']) && isset($before['units'][1]['code']));
    echo "PASS $brand exact position refund, invitation rotation, preserved gift and assigned rights\n";

    $free = reserveLine('qr',1,[$qr[36]])+['free'=>true];
    $free['lines'][0]['recipient'] = 'gift';
    reject(fn()=>$do('reserve',$free));
    $gift = $do('reserve',$free+['confirmFree'=>true]);
    $g = ['order'=>$gift['id']];
    ok($gift['total']===0 && $gift['units'][0]['slot']===37);
    reject(fn()=>$do('simulate',$g+['result'=>'cleared']));
    $granted = $do('simulate',$g+['result'=>'free']);
    ok($granted['free'] && $granted['status']==='paid' && !isset($granted['units'][0]['code']));
    ok($d->sql('SELECT COUNT(charge) FROM test_orders WHERE free=1')->fetchColumn()===0);
    $withdrawn = $do('reserve',reserveLine()+['free'=>true,'confirmFree'=>true]);
    $do('cancel',['order'=>$withdrawn['id']]);
    reject(fn()=>$do('simulate',['order'=>$withdrawn['id'],'result'=>'free']));
    $sent = $do('handoff',$g+['unit'=>$qr[36],'method'=>'gift']);
    ok($sent['units'][0]['state']==='delivered');
    reject(fn()=>$do('refund',$g+['unit'=>$qr[36]]));
    $print = ['run'=>$d->unit($qr[36])['run'],'slots'=>[37],'station'=>vp3b_id(),
        'request'=>vp3b_id(),'proof'=>true,'custody'=>true];
    reject(fn()=>runStock($d,'reprint',$print));
    $replace = runStock($d,'reprint',['slots'=>[41],'request'=>vp3b_id()]+$print);
    runStock($d,'confirm',['job'=>$replace['job'],'station'=>$replace['station'],'signature'=>$replace['signature'],
        'custody'=>true,'matched'=>true]);
    ok($d->unit($qr[40])['generation']===2 && $d->unit($qr[36])['generation']===1);
    $run = runStock($d,'report',['run'=>$print['run']]);
    ok(count($run['slots'])===100 && array_sum($run['run']['counts'])===100);
    $kitOriginal = $d->unit($kit[0]);
    $kitOrder = $do('reserve',reserveLine('collector',1,$kit));
    $kitId = ['order'=>$kitOrder['id']];
    $do('simulate',$kitId+['result'=>'cleared']);
    $handed = $do('handoff',$kitId+['method'=>'pickup','unit'=>$kit[0]]);
    ok(!isset($handed['units'][0]['code']) && $d->unit($kit[0])['recipient']===$kitOriginal['recipient']);
    echo "PASS $brand 100 units, grant 37, selective replacement 41, collector separation\n";

    $slot = $qr[55];
    $attempts = raceOrders($d,[['reserve',reserveLine('qr',1,[$slot])],['reserve',reserveLine('qr',1,[$slot])]]);
    ok(count(array_column($attempts,'rejected'))===1);
    $cancelled = ['order'=>array_column($attempts,'id')[0]];
    $cancel = $do('cancel',$cancelled);
    ok($cancel['status']==='cancelled' && $do('cancel',$cancelled)===$cancel);
    $next = $do('reserve',reserveLine('qr',1,[$slot]));
    $late = $do('simulate',$cancelled+['result'=>'cleared']);
    ok($late['status']==='late' && $late['units'][0]['state']==='cancelled');
    $remedy = $do('refund',$cancelled+['unit'=>$slot]);
    ok($remedy['status']==='refunded' && $d->unit($slot)['order_id']===$next['id']);
    ok($d->unit($slot)['state']==='reserved');
    $do('simulate',['order'=>$next['id'],'result'=>'cleared']);
    $do('refund',['order'=>$next['id'],'unit'=>$slot]);
    ok($d->unit($slot)['state']==='held');
    reject(fn()=>$do('reserve',reserveLine('qr',1,[$slot])));
    echo "PASS $brand concurrent last card, late payment, unshipped refund and no double sale\n";

    $venue = ['register'=>'Stand-1'];
    $assign = $venue+['units'=>[$qr[2],$qr[3]]];
    $assigned = $do('register',$assign);
    ok($assigned['registers'][0]['available']===2 && $assigned===$do('register',$assign));
    reject(fn()=>$do('register',['register'=>'Stand-2']+$assign));
    reject(fn()=>runStock($d,'reprint',['slots'=>[3],'request'=>vp3b_id()]+$print));
    reject(fn()=>$do('reserve',reserveLine('qr',1,[$qr[2]])));
    $table = $do('reserve',$venue+reserveLine('qr',1,[$qr[2]]));
    $close = $venue+['confirm'=>true];
    reject(fn()=>$do('reconcile',$close));
    $do('simulate',['order'=>$table['id'],'result'=>'cleared']);
    reject(fn()=>$do('reconcile',$close));
    $do('handoff',['order'=>$table['id'],'unit'=>$qr[2],'method'=>'pickup']);
    $closed = $do('reconcile',$close);
    ok($closed['registers'][0]['state']==='closed' && $closed['registers'][0]['handed']===1 &&
        $closed['registers'][0]['available']===0 && $closed===$do('reconcile',$close));
    reject(fn()=>$do('register',$assign));
    $web = $do('reserve',reserveLine('qr',1,[$qr[3]]));
    ok($web['units'][0]['id']===$qr[3]);
    ok(array_sum(runStock($d,'report',['run'=>$print['run']])['run']['counts'])===100);
    echo "PASS $brand segregated venue registers and reconciliation of unused stock\n";
    $slots=array_map(fn($i)=>['id'=>vp3b_id(),'title'=>'Repeated'],range(1,40));
    $album=['tracks'=>40,'trackSlots'=>$slots,'quality'=>'MP3','includedExtras'=>['Lyrics']]+$offer;
    foreach ([['tracks'=>41],['kind'=>'single'],['trackSlots'=>[$slots[0],...array_slice($slots,0,39)]]] as $invalid) {
        $bad=new Vp3Dispatch($dir,$store,vp3b_id(),$invalid+$album);
        reject(fn()=>act($bad,'reserve',reserveLine()));
    }
    $shop=new Vp3Dispatch($dir,$store,vp3b_id(),$album,$options);
    $sku=['product'=>'merch','medium'=>'qr','sku'=>'TEE-QR','title'=>'Tee + printed card','amount'=>2999,
        'limit'=>2,'approved'=>true];
    $buy=['kind'=>'qr','quantity'=>2,'sku'=>'TEE-QR','price'=>2999];
    $merch=['request'=>vp3b_id(),'lines'=>[$buy,['kind'=>'digital','quantity'=>1]]];
    $restricted=new Vp3Dispatch($dir,$store,$shop->edition,$album,['publish'=>false]+$options);
    reject(fn()=>act($restricted,'define',$sku));
    foreach ([['approved'=>false],['amount'=>0],['product'=>'stream'],['medium'=>'mp3'],['limit'=>0]] as $bad)
        reject(fn()=>act($shop,'define',$bad+$sku));
    ok(act($shop,'define',$sku)===act($shop,'define',$sku));
    reject(fn()=>act($shop,'define',['amount'=>100]+$sku));
    reject(fn()=>act($shop,'reserve',$merch));
    $ready=inventory($shop,'qr',4);
    foreach ([['kind'=>'digital'],['price'=>1],['quantity'=>3],['sku'=>'UNKNOWN'],['rights'=>3]] as $bad)
        reject(fn()=>act($shop,'reserve',['request'=>vp3b_id(),'lines'=>[$bad+$buy]]));
    reject(fn()=>act($shop,'reserve',['request'=>vp3b_id(),'lines'=>[$buy,$buy]]));
    reject(fn()=>act($shop,'reserve',['free'=>true,'confirmFree'=>true]+$merch));
    $result=raceOrders($shop,[['reserve',$merch],['reserve',['request'=>vp3b_id()]+$merch]]);
    $winner=array_values(array_filter($result,fn($r)=>!isset($r['rejected'])));
    ok(count($winner)===1);
    $sale=$winner[0];
    ok(act($shop,'reserve',['request'=>$sale['request']]+$merch)===$sale);
    ok($sale['total']===7597 && count($sale['units'])===3 && count($sale['included'])===40);
    ok(array_column($sale['included'],'id')===array_column($slots,'id'));
    ok($sale['includedExtras']===['Lyrics'] && $sale['quality']==='MP3');
    ok($sale['units'][0]['package']['physicalSlots']===1 && $sale['units'][0]['package']['rawGrants']===0);
    ok(act($shop,'list')['catalog'][0]['remaining']===0);
    $goods=['order'=>$sale['id'],'unit'=>$sale['units'][0]['id'],'method'=>'ship','parcel'=>'Box-1'];
    reject(fn()=>act($shop,'goods',$goods));
    act($shop,'simulate',['order'=>$sale['id'],'result'=>'cleared']);
    $sent=act($shop,'goods',$goods);
    ok($sent===act($shop,'goods',$goods) && $sent['units'][0]['goods']['parcel']==='Box-1');
    reject(fn()=>act($shop,'goods',['parcel'=>'Box-2']+$goods));
    $refund=act($shop,'refund',['order'=>$sale['id'],'unit'=>$sale['units'][1]['id']]);
    ok($refund['refunded']===2999 && $refund['units'][2]['state']==='delivered');
    ok(act($shop,'list')['catalog'][0]['remaining']===0);
    reject(fn()=>act($shop,'goods',['unit'=>$sale['units'][1]['id']]+$goods));
    echo "PASS $brand 40/41 boundary, duplicate titles, isolated stock race, two merch cards plus download, partial SKU refund\n";
} finally {
    vp3b_remove($dir);
}
if ($mode!=='' && $mode!=='--store') {
    $peer = realpath($argv[1]);
    ok($peer!==false);
    foreach (['vp3-dispatch','vp3-orders','vp3-production','vp3-bundles','vp3-edition-history'] as $file) {
        ok(hash_file('sha256',$project.'/includes/'.$file.'.php')===hash_file('sha256',$peer.'/includes/'.$file.'.php'));
    }
    $proc = proc_open([PHP_BINARY,__FILE__,'--store',$peer],[STDIN,STDOUT,STDERR],$pipes);
    ok(proc_close($proc)===0);
}
