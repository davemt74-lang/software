<?php
declare(strict_types=1);
// Use a separate PHP process for each product. Pass software or stoneward.
if (PHP_SAPI!=='cli') exit;
$root=realpath($argv[1]??dirname(__DIR__));
require $root.'/includes/vp3-dispatch.php';
function checkCard(bool $ok): void {
    if (!$ok) throw new LogicException('Card invariant failed at line '.debug_backtrace()[0]['line']);
}
function denyCard(callable $f): void {
    try { $f(); } catch (Vp3BuilderProblem $e) {
        checkCard(in_array($e->getCode(),[403,404,409,422],true));
        return;
    }
    throw new LogicException('Card request should have failed at line '.debug_backtrace()[0]['line']);
}
function authorization(array $job): array {
    return array_intersect_key($job,array_flip(['job','station','signature']));
}
$dir=sys_get_temp_dir().'/card-service-'.vp3b_id();
$store=vp3b_id();
$edition=vp3b_id();
$offer=['title'=>'Rehearsal','artist'=>'Test','kind'=>'album','tracks'=>3,'bytes'=>23456,
    'digest'=>vp3b_hash(['A','B','A']),'revision'=>vp3b_hash('frozen'),'seller'=>vp3b_id(),
    'merchant'=>'test-'.$store,'currency'=>'USD','amount'=>1599];
$factory=static fn($unit)=>['digest'=>vp3b_hash($unit),'bytes'=>32,'rootId'=>vp3b_id(),'children'=>[]];
$options=['factory'=>static fn($unit)=>['rootId'=>$unit]+$factory($unit),'collector'=>$factory];
try {
    $d=new Vp3Dispatch($dir,$store,$edition,$offer,$options);
    $production=static fn($op,$data,$api=null)=>($api??$d)->atomic(fn()=>Vp3Production::execute($api??$d,$op,$data));
    $orders=static fn($op,$data)=>$d->atomic(fn()=>Vp3Orders::execute($d,$op,$data))['order'];
    $station=vp3b_id();
    $fresh=static fn()=>['request'=>vp3b_id()];
    $confirm=['matched'=>true,'custody'=>true];
    $before=static fn($unit)=>$d->sql('SELECT file_id FROM file_ids WHERE unit=? ORDER BY position',[$unit])->fetchAll(PDO::FETCH_COLUMN);
    foreach (['usb','qr','collector'] as $kind) {
        $run=$production('create',compact('kind')+$fresh()+['quantity'=>37,'approved'=>true,'collectorTerms'=>true])['run']['id'];
        $slot=37;
        $params=compact('station','run')+$fresh()+['proof'=>true,'slot'=>$slot,'slots'=>[$slot]];
        $job=$production($kind==='qr'?'print':'start',$params);
        $original=$job['cards'][0];
        $unit=$original['unit'];
        $ids=$before($unit);
        $auth=authorization($job);
        if ($kind==='qr') $production('confirm',$auth+$confirm);
        else {
            if ($kind==='collector') $d->sql("UPDATE units SET recipient=?,listener=? WHERE id=?",[vp3b_hash('kit'),vp3b_id(),$unit]);
            $production('verify',$auth+$factory($unit));
            $production('finish',$auth+['ejected'=>true,'custody'=>true,'insert'=>$original['insert'],'collectorSealed'=>true]);
        }
        $lines=[compact('kind')+['units'=>[$unit],'quantity'=>1,'recipient'=>'gift']];
        $order=$orders('reserve',compact('lines')+$fresh())['id'];
        $key=compact('unit','order');
        $approval=static fn()=>Vp3Production::approveRepair($d,$unit,$order);
        denyCard($approval);
        $paid=$orders('simulate',compact('order')+['result'=>'cleared']);
        denyCard($approval);
        $orders('handoff',$key+['method'=>'gift']);
        denyCard($approval);
        $orders('hold',$key+['reason'=>'damaged']);
        denyCard(fn()=>$production('reprint',$fresh()+$params+['custody'=>true]));
        if ($kind==='collector') {
            denyCard($approval);
            checkCard((bool)$d->sql("SELECT 1 FROM dispatch_events WHERE event='repair.collector-exception' AND ref=?",[$unit])->fetchColumn());
            checkCard($d->unit($unit)['state']==='delivered' && $d->unit($unit)['recipient']===vp3b_hash('kit'));
            echo "PASS sealed collector exception retains kit and disallows replacement\n";
            continue;
        }
        checkCard($production('get',compact('run'))['slots'][36]['repair']===$order);
        $maker=new Vp3Dispatch($dir,$store,$edition,$offer,['sell'=>false]+$options);
        checkCard(!isset($production('get',compact('run'),$maker)['slots'][36]['repair']));
        $claim=static fn(string $code)=>$d->challenge(['unit'=>$unit,'code'=>$code]+['listener'=>vp3b_id(),'recipient'=>vp3b_hash('other')]);
        $identity=$d->unit($unit);
        $d->sql('INSERT INTO challenges VALUES(?,?,?,?,?,?,?,0)',[vp3b_id(),$unit,$identity['generation'],vp3b_id(),vp3b_hash('x'),vp3b_hash('proof'),time()+120]);
        $expired=$approval();
        checkCard(!(bool)$d->sql('SELECT 1 FROM challenges WHERE unit=?',[$unit])->fetchColumn());
        denyCard(fn()=>$claim($original['code']));
        $d->sql('UPDATE card_service_approvals SET expires=0 WHERE unit=?',[$unit]);
        $repair=$key+compact('run','station')+$fresh()+['custody'=>true,'proof'=>true];
        denyCard(fn()=>$production('repair',$repair+['approval'=>$expired]));
        denyCard(fn()=>$production('repair',$repair+['approval'=>$original['voucher']??$original['code']]));
        $permit=$approval();
        $data=$repair+['approval'=>$permit];
        foreach (['unit'=>vp3b_id(),'run'=>vp3b_id(),'order'=>vp3b_id(),'custody'=>false,'proof'=>false] as $k=>$v) {
            denyCard(fn()=>$production('repair',[$k=>$v]+$data));
        }
        foreach (['manufacture'=>false,'sell'=>false,'current'=>false] as $k=>$v) {
            $disabled=new Vp3Dispatch($dir,$store,$edition,$offer,[$k=>$v]+$options);
            denyCard(fn()=>$production('repair',$data,$disabled));
        }
        if ($kind==='usb') {
            $changed=new Vp3Dispatch($dir,$store,$edition,$offer,['factory'=>static fn($id)=>['digest'=>vp3b_hash('wrong')]+$factory($id)]);
            denyCard(fn()=>$production('repair',$data,$changed));
        }
        $first=$production('repair',$data);
        checkCard(($first+['verified'=>false])===$production('repair',$data));
        $blocked=$first['cards'][0]['code'];
        denyCard(fn()=>$claim($blocked));
        denyCard(fn()=>$production('resume',['station'=>vp3b_id()]+authorization($first)));
        denyCard(fn()=>$production('repair',$fresh()+$data));
        if ($kind==='usb') {
            checkCard(Vp3Production::station($d,$unit,authorization($first)));
            checkCard(!$production('verify',authorization($first)+['bytes'=>32,'digest'=>vp3b_hash('damaged')])['verified']);
            checkCard(!Vp3Production::station($d,$unit,authorization($first)));
        } else $production('abort',authorization($first)+['destroyed'=>true]);
        denyCard(fn()=>$production('resume',authorization($first)));
        denyCard(fn()=>$production('repair',$fresh()+$data));
        $second=$production('repair',$fresh()+['approval'=>$approval()]+$data);
        $production('hold',compact('run','slot')+['job'=>$second['job']]);
        denyCard(fn()=>$production('resume',authorization($second)));
        $third=$production('repair',$fresh()+['approval'=>$approval()]+$data);
        $auth=authorization($third);
        $card=$third['cards'][0];
        checkCard(count(array_unique([$original['code'],$blocked,$second['cards'][0]['code'],$card['code']]))===4);
        checkCard($card['unit']===$unit && $card['serial']===$original['serial']);
        $finish=$kind==='usb'?'finish':'confirm';
        $done=$auth+$confirm+['insert'=>$card['insert'],'ejected'=>true];
        if ($kind==='usb') {
            checkCard($card['digest']===$original['digest']);
            denyCard(fn()=>$production($finish,['recipientChecked'=>true]+$done));
            checkCard($production('verify',$auth+$factory($unit))['verified']);
            checkCard($production('resume',$auth)['verified']);
        }
        denyCard(fn()=>$production($finish,$done));
        $done+=['recipientChecked'=>true];
        denyCard(fn()=>$production($finish,['signature'=>'invalid']+$done));
        $final=$production($finish,$done);
        checkCard($final===$production($finish,$done));
        denyCard(fn()=>$production('resume',$auth));
        denyCard(fn()=>$claim($original['code']));
        denyCard(fn()=>$claim($blocked));
        $u=$d->unit($unit);
        checkCard($card['code']===$d->code($unit,$u['generation']) && !$u['listener']);
        checkCard($u['state']==='delivered' && $before($unit)===$ids && count($ids)===4);
        checkCard($u['order_id']===$order && $u['slot']===37 && $u['run']===$run);
        checkCard($final['run']['counts']['delivered']===1 && $final['run']['counts']['pending']===36);
        $report=vp3b_encode($production('report',compact('run')));
        foreach ([$permit,$blocked,$original['code'],$card['code'],$auth['signature'],$station] as $secret)
            checkCard(!str_contains($report,$secret));
        $after=$orders('get',compact('order'));
        checkCard($after['total']===$paid['total'] && !$after['units'][0]['hold'] && $after['units'][0]['method']==='gift');
        checkCard($d->sql('SELECT COUNT(*) FROM test_positions WHERE unit=?',[$unit])->fetchColumn()===1);
        checkCard($d->sql('SELECT COUNT(*) FROM test_events WHERE order_id=?',[$order])->fetchColumn()===1);
        denyCard(fn()=>$orders('reserve',['lines'=>$lines]+$fresh()));
        $orders('hold',$key+['reason'=>'damaged']);
        $last=$production('repair',$fresh()+['approval'=>$approval()]+$data);
        $orders('refund',$key);
        denyCard(fn()=>$production('resume',authorization($last)));
        denyCard($approval);
        echo "PASS $kind gift 37 · two interrupted attempts, same file IDs and order, one financial event, no resale, refund cancellation\n";
    }
} finally {vp3b_remove($dir);}
