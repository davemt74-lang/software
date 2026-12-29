<?php
declare(strict_types=1);
// Local register checks. A deterministic factory fixture lets us exercise 100
// distinct physical writes without repeatedly encoding an identical master.
if (PHP_SAPI!=='cli') exit;
require_once dirname(__DIR__).'/includes/vp3-dispatch.php';
function verifyProduction(bool $ok): void {
    if (!$ok) throw new LogicException('Unexpected production state at line '.debug_backtrace()[0]['line']);
}
function mustReject(callable $f): void {
    try { $f(); } catch (Vp3BuilderProblem $e) {
        verifyProduction(in_array($e->getCode(),[403,404,409,422],true));
        return;
    }
    throw new LogicException('Unexpected approval at line '.debug_backtrace()[0]['line']);
}
function produce(Vp3Dispatch $d, string $op, array $params=[]): array {
    return $d->atomic(fn()=>Vp3Production::execute($d,$op,$params));
}
function job(array $work): array {
    return array_intersect_key($work,array_flip(['job','station','signature']));
}
$dir=sys_get_temp_dir().'/vp3-print-'.vp3b_id();
$store=vp3b_id();
$edition=vp3b_id();
$offer=['digest'=>vp3b_hash('album'),'revision'=>vp3b_hash('artist1'),'seller'=>vp3b_id(),'tracks'=>3];
$factory=static fn(string $id)=>['digest'=>hash('sha256',$id),'bytes'=>strlen($id),
    'rootId'=>substr(vp3b_hash($id),0,32),'children'=>array_map(fn($n)=>substr(vp3b_hash([$id,$n]),0,32),[1,2,3])];
$options=['factory'=>$factory,'collector'=>$factory];
$station=vp3b_id();
$make=static fn(string $kind,int $quantity)=>['request'=>vp3b_id(),'approved'=>true,'kind'=>$kind,'quantity'=>$quantity];
$ok=['matched'=>true,'custody'=>true];
try {
    $d=new Vp3Dispatch($dir,$store,$edition,$offer,$options);
    $other=new Vp3Dispatch($dir,vp3b_id(),$edition,$offer,$options);
    $retired=new Vp3Dispatch($dir,$store,$edition,$offer,['manufacture'=>false]+$options);
    $s=static fn(string $op,array $p=[])=>produce($d,$op,$p);
    mustReject(fn()=>produce($retired,'create',$make('qr',1)));
    foreach ([0,101,1.75,'3'] as $bad) mustReject(fn()=>$s('create',['quantity'=>$bad]+$make('usb',1)));
    $params=$make('qr',100);
    $result=$s('create',$params);
    $run=$result['run']['id'];
    verifyProduction($result===produce($retired,'create',$params));
    verifyProduction(count(array_unique(array_column($result['slots'],'unit')))===100);
    mustReject(fn()=>$s('create',['quantity'=>99]+$params));
    mustReject(fn()=>produce($other,'get',['run'=>$run]));
    $print=compact('run','station')+['request'=>vp3b_id(),'slots'=>range(1,100),'proof'=>true];
    mustReject(fn()=>$s('print',['slots'=>[1,1]]+$print));
    mustReject(fn()=>$s('print',['proof'=>false]+$print));
    $qr=produce($retired,'print',$print);
    verifyProduction($s('print',$print)['signature']===$qr['signature']);
    verifyProduction(count(array_unique(array_column($qr['cards'],'code')))===100);
    foreach ($qr['cards'] as $c) verifyProduction(parse_url($c['url'],PHP_URL_FRAGMENT)===$c['code']);
    mustReject(fn()=>$s('confirm',['signature'=>'invalid']+job($qr)+$ok));
    mustReject(fn()=>$s('resume',['station'=>vp3b_id()]+job($qr)));
    $confirmed=job($qr)+$ok+['spoiled'=>[41,45]];
    $first=$s('confirm',$confirmed);
    verifyProduction($first===$s('confirm',$confirmed));
    verifyProduction($first['run']['counts']['ready']===98);
    $fix=['slots'=>[41,45],'controlled'=>true,'request'=>vp3b_id()]+$print;
    $second=$s('print',$fix);
    $final=$s('confirm',job($second)+$ok);
    verifyProduction($final['run']['counts']===['ready'=>100] && $final['slots'][40]['generation']===2);
    verifyProduction(array_sum(array_column($final['slots'],'attempts'))===102);
    $unit=$qr['cards'][36]['unit'];
    verifyProduction(Vp3Production::pinned($d,$unit));
    $changed=new Vp3Dispatch($dir,$store,$edition,['revision'=>vp3b_hash('artist2')]+$offer,$options);
    verifyProduction(!Vp3Production::pinned($changed,$unit));
    $reprint=['request'=>vp3b_id(),'slots'=>[37],'custody'=>true]+$print;
    mustReject(fn()=>produce($changed,'reprint',$reprint));
    foreach (['reserved','paid','delivered','claimed','held','refunded'] as $state) {
        $d->sql('UPDATE units SET state=? WHERE id=?',[$state,$unit]);
        mustReject(fn()=>$s('reprint',$reprint));
    }
    $d->sql("UPDATE units SET state='ready',register_id='venue' WHERE id=?",[$unit]);
    mustReject(fn()=>$s('reprint',$reprint));
    $d->sql('UPDATE units SET register_id=NULL,order_id=? WHERE id=?',[vp3b_id(),$unit]);
    mustReject(fn()=>$s('reprint',['slots'=>[22,37]]+$reprint));
    verifyProduction($d->unit($qr['cards'][21]['unit'])['state']==='ready');
    $d->sql('UPDATE units SET order_id=NULL WHERE id=?',[$unit]);
    $rotation=$s('reprint',$reprint);
    verifyProduction($d->unit($unit)['generation']===1 && $d->unit($unit)['state']==='printing');
    $s('abort',job($rotation)+['destroyed'=>true]);
    verifyProduction($d->unit($unit)['generation']===1);
    $new=$s('reprint',['request'=>vp3b_id()]+$reprint);
    verifyProduction($rotation['cards'][0]['code']!==$new['cards'][0]['code']);
    $s('confirm',job($new)+$ok);
    verifyProduction($d->unit($unit)['generation']===3 && $d->unit($qr['cards'][37]['unit'])['generation']===1);
    $report=vp3b_encode($s('report',compact('run')));
    foreach ([$qr['cards'][36]['code'],$rotation['cards'][0]['code'],$new['cards'][0]['code'],$rotation['signature']] as $secret) {
        verifyProduction(!str_contains($report,$secret));
    }
    echo "PASS 100 QR units, 102 attempts before selective rotation, expired requests, custody, unsold-only reprints and report privacy\n";

    $run=$s('create',$make('usb',100))['run']['id'];
    $ids=[];
    foreach (range(1,100) as $slot) {
        $begin=compact('run','slot','station')+['request'=>vp3b_id()];
        $job=$s('start',$begin);
        $c=$job['cards'][0];
        verifyProduction(Vp3Production::writable($d,$c['unit']));
        verifyProduction(Vp3Production::station($d,$c['unit'],job($job)));
        verifyProduction(!Vp3Production::station($d,$c['unit'],[]));
        verifyProduction(!Vp3Production::station($d,$c['unit'],['station'=>vp3b_id()]+job($job)));
        verifyProduction(!Vp3Production::station($d,$c['unit'],['signature'=>vp3b_hash('wrong')]+job($job)));
        if (in_array($slot,[41,75],true)) {
            $bad=$s('verify',job($job)+['digest'=>hash('sha256','truncated'),'bytes'=>32]);
            verifyProduction(!$bad['verified'] && !Vp3Production::writable($d,$c['unit']));
            $again=['request'=>vp3b_id()]+$begin;
            mustReject(fn()=>$s('start',$again));
            $job=$s('start',['controlled'=>true]+$again);
            verifyProduction($job['cards'][0]['digest']===$c['digest'] && $job['cards'][0]['code']!==$c['code']);
            $c=$job['cards'][0];
        }
        $ids=array_merge($ids,[$c['rootId']],$c['children']);
        $finish=job($job)+['ejected'=>true,'custody'=>true,'insert'=>$c['insert']];
        if ($slot===37) {
            mustReject(fn()=>$s('start',['request'=>vp3b_id(),'station'=>vp3b_id()]+$begin));
            mustReject(fn()=>$s('resume',['station'=>vp3b_id()]+job($job)));
            mustReject(fn()=>$s('finish',$finish));
            verifyProduction($s('resume',job($job))['cards'][0]===$c);
            verifyProduction($c['voucher']!==$c['code'] && $c['code']===$d->code($c['unit'],1));
        }
        $verify=job($job)+['bytes'=>$c['bytes'],'digest'=>$c['digest']];
        verifyProduction($s('verify',$verify)['verified']);
        verifyProduction(!Vp3Production::station($d,$c['unit'],job($job)));
        if ($slot===37) {
            verifyProduction($s('resume',job($job))['verified'] && $s('verify',$verify)['verified']);
            mustReject(fn()=>$s('finish',['ejected'=>false]+$finish));
            mustReject(fn()=>$s('finish',['insert'=>'OTHER']+$finish));
        }
        $after=$s('finish',$finish);
        verifyProduction($s('finish',$finish)===$after && !Vp3Production::writable($d,$c['unit']));
    }
    verifyProduction($after['run']['counts']===['ready'=>100] && count(array_unique($ids))===400);
    verifyProduction(array_sum(array_column($after['slots'],'attempts'))===102);
    $run=$s('create',$make('usb',2))['run']['id'];
    $s('cancel',compact('run')+['slot'=>1]);
    $write=compact('run','station')+['slot'=>2,'request'=>vp3b_id()];
    $job=$s('start',$write);
    $s('hold',compact('run')+['slot'=>2,'job'=>$job['job'],'reason'=>'interrupted']);
    mustReject(fn()=>$s('resume',job($job)));
    mustReject(fn()=>$s('cancel',$write));
    verifyProduction($s('get',compact('run'))['run']['counts']===['cancelled'=>1,'quarantine'=>1]);
    echo "PASS 100 USB units, 400 File IDs, two spoiled write attempts, interruption, station exclusion, eject and insert checks\n";

    mustReject(fn()=>$s('create',$make('collector',1)));
    $run=$s('create',$make('collector',1)+['collectorTerms'=>true])['run']['id'];
    $job=$s('start',compact('run','station')+['slot'=>1,'request'=>vp3b_id()]);
    $c=$job['cards'][0];
    verifyProduction(!isset($c['code']) && !isset($c['url']));
    verifyProduction(Vp3Production::station($d,$c['unit'],job($job)));
    verifyProduction(!Vp3Production::station($d,$c['unit'],['station'=>vp3b_id()]+job($job)));
    $d->sql('UPDATE units SET recipient=?,listener=? WHERE id=?',[vp3b_hash('collector'),vp3b_id(),$c['unit']]);
    $check=$factory($c['unit']);
    $s('verify',job($job)+['bytes'=>$check['bytes'],'digest'=>$check['digest']]);
    $done=job($job)+['insert'=>$c['insert'],'custody'=>true,'ejected'=>true];
    mustReject(fn()=>$s('finish',$done));
    verifyProduction($s('finish',$done+['collectorSealed'=>true])['slots'][0]['state']==='ready');
    mustReject(fn()=>$s('reprint',['run'=>$run,'slots'=>[1]]+$reprint));
    echo "PASS isolated collector stock, sealed offline recipient, no online QR or reprint\n";
} finally {vp3b_remove($dir);}
