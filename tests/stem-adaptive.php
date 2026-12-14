<?php
declare(strict_types=1);

// Reuse the owner, artist, grant, admin and prior revision fixture on both DBs.
function test_stem_adaptive(PDO $pdo,array $owner,Closure $send,array $sample,array $reading): void
{
    $scores=[];
    $check=static function(int $area,string $name,bool $ok)use(&$scores):void{
        inspection_check($ok,$name);$scores[$area][]=$name;
    };
    $denied=static function(Closure $op,int $code):bool{inspection_denied($op,$code);return true;};
    $admin=['id'=>9];$report=static fn()=>stem_correction_totals($pdo,$admin)['trials'];
    $rev=stem_inspection_context($pdo,$owner,11)['revision'];
    $vocal=array_replace($sample,['key'=>'stem-111','bands'=>[5,5,60,20,10],'peak'=>-2,'crest'=>15,'fullScale'=>0,
        'events'=>[['code'=>'peak','from'=>1200,'to'=>1201,'value'=>-2],['code'=>'balance','from'=>1500,'to'=>2600,'value'=>15]]]);
    $guitar=array_replace($vocal,['key'=>'stem-112','fingerprint'=>str_repeat('c',64)]);
    $mix=array_replace($sample,['key'=>'mix']);
    $save=['action'=>'save','revision'=>$rev,'version'=>1,'skipped'=>0];
    $run=$send($save+['sources'=>[$vocal,$guitar,$mix]])['id'];
    $base=['action'=>'correction_proposal','id'=>$run,'marker'=>0,'key'=>$guitar['key'],'fingerprint'=>$guitar['fingerprint']];
    $eq=$base+['strategy'=>'eq3'];$comp=$base+['strategy'=>'compression'];
    $space=$base+['strategy'=>'space3','vocal'=>'stem-111'];$pan=['marker'=>1]+$base;
    $clean=stem_correction_reading($reading);
    $vote=static function(array $target,string $outcome='personal',string $scope='workspace',bool $blind=true,?int $adjust=null)
        use($send,$clean):array{
        $hint=$send($target);
        $choice=$adjust!==null?'adjust':match($outcome){'standard'=>'adjust','personal'=>'accept','original'=>'reject'};
        $n=$adjust??($outcome==='standard'?$hint['base']:$hint['amount']);
        $standard=['peak'=>-3.0]+$clean;$personal=['peak'=>-4.0]+$clean;
        $data=['action'=>'correction_review','nonce'=>bin2hex(random_bytes(16)),'mode'=>'mix','from'=>0,'to'=>3000,
            'before'=>$clean,'after'=>$outcome==='standard'?$standard:$personal,'amount'=>$n,
            'scope'=>$scope,'stamp'=>$hint['stamp'],'choice'=>$choice]+$target;
        if($adjust===null)$data['trial']=compact('blind','standard','personal');
        return $data;
    };
    $check(2,'Level starts at the technical baseline',$send($base)['amount']===10);
    $check(2,'Pan strength follows the measured imbalance',$send($pan)['amount']===23);
    $check(2,'EQ is restricted to the dominant band',$send($eq)['base']===14&&$denied(fn()=>$send(['strategy'=>'eq1']+$eq),422));
    $check(2,'Compression derives its threshold offset from crest',$send($comp)['base']===26);
    $check(2,'Vocal space needs another verified vocal in this scan',$send($space)['base']===15
        &&$denied(fn()=>$send(['vocal'=>'stem-112']+$space),422)&&$denied(fn()=>$send(['vocal'=>'stem-222']+$space),422));
    $check(2,'Vocal changes require full mix playback',$denied(fn()=>$send(['mode'=>'solo']+$vote($space,adjust:26)),422));
    $check(2,'Effect bounds and unknown strategies are enforced',$denied(fn()=>$send($vote($eq,adjust:31)),422)
        &&$denied(fn()=>$send($vote($comp,adjust:9)),422)&&$denied(fn()=>$send($base+['strategy'=>'unbounded']),422));
    $seed=$vote($eq,adjust:30);$first=$send($seed);
    $check(2,'Prior EQ adjustments personalize the next preview',$send($eq)['amount']===22&&$send($comp)['count']===0);
    $send($vote($comp,adjust:54));$send($vote($space,adjust:29));
    $check(2,'Vocal and compression choices stay independent',$send($comp)['amount']===40&&$send($space)['amount']===22&&$send($eq)['count']===1);
    $send($vote($pan,adjust:55));$send($vote($base,adjust:56));
    $check(2,'Pan and level recall distinct values and units',$send($pan)['amount']===39&&$send($base)['amount']===33
        &&in_array('% pan',array_column(stem_learning_patterns($pdo,$owner),'unit'),true));
    $stale=$vote($base);
    $a=$send($stale);
    $check(4,'Accepted choices are linked once even after retry',$send($stale)===$a&&$send($base)['count']===2);
    $check(4,'Adjusted strengths change later recommendations',$send($eq)['amount']!==$send($eq)['base']);
    $n=$send($base)['amount'];$rejected=$send($vote($base,'original'));
    $check(4,'Keeping the original softens later suggestions',$send($base)['amount']<$n);
    $send(['action'=>'correction_undo']+$a);
    $check(4,'Undo excludes the approved edit',$send($base)['count']===2);
    $send(['action'=>'correction_redo']+$a);
    $check(4,'Redo reinstates that exact edit',$send($base)['count']===3);
    $before=$send($eq);$send($vote($eq,'personal','history'));
    $check(4,'History alone never teaches',$send($eq)===$before);
    $check(4,'Stale proposals fail before teaching',$denied(fn()=>$send(['nonce'=>bin2hex(random_bytes(16))]+$stale),409));
    $bad=$vote($eq);$bad['trial']['personal']['peak']=1;
    $check(4,'False treatment claims and inconsistent readings fail',$denied(fn()=>$send($bad),422)
        &&$denied(fn()=>$send(['amount'=>30]+$vote($eq,'standard')),422));
    $loss1=$send($vote($eq,'standard'));$loss2=$send($vote($eq,'standard'));
    $check(4,'Two losses still allow a third comparison',!$send($eq)['suspended']&&$send($eq)['amount']!==$send($eq)['base']);
    $loss3=$send($vote($eq,'standard'));
    $check(4,'Three matching losses return only that strategy to standard',$send($eq)['suspended']&&$send($eq)['count']===0
        &&$send($eq)['amount']===$send($eq)['base']&&!$send($comp)['suspended']);
    $compare=['action'=>'compare_revisions','first'=>$run];
    $mix2=array_replace($mix,['fingerprint'=>str_repeat('d',64),'peak'=>-2,'fullScale'=>0,'lufs'=>-15.1,'correlation'=>null]);
    $new=$send(['skipped'=>2,'sources'=>[$mix2,$vocal,$sample]]+$save)['id'];
    $cmd=$compare+['second'=>$new];$delta=$send($cmd);$items=array_column($delta['items'],null,'key');$m=$items['mix']['metrics'];
    $check(5,'Matched mix settings are distinguished from source files',$items['mix']['state']==='changed settings'&&$items['stem-111']['state']==='same file');
    $check(5,'Fewer full-scale samples show improvement',$m['fullScale']['delta']==-120&&$m['fullScale']['direction']==='improved');
    $reverse=$send(['first'=>$new,'second'=>$run]+$cmd);
    $check(5,'Reversing reports identifies worsening peaks',array_column($reverse['items'],null,'key')['mix']['metrics']['peak']['direction']==='worse');
    $check(5,'Unchanged sources stay neutral',$items['stem-111']['metrics']['peak']['direction']==='unchanged');
    $check(5,'Loudness changes have no artistic verdict',$m['lufs']['delta']==2.1&&$m['lufs']['direction']==='measured');
    $check(5,'Missing readings are never interpreted as zeros',$m['correlation']['delta']===null&&$m['correlation']['direction']==='unavailable');
    $check(5,'Missing and skipped inputs remain explicit',$delta['skipped']===[0,2]&&$items['master']['state']==='second only'
        &&$items['stem-112']['state']==='first only'&&!isset($items['stem-112']['metrics']));
    $short=$send(['sources'=>[['duration'=>230000]+$mix]]+$save)['id'];
    $check(5,'Mismatched spans suppress misleading deltas',!isset($send($compare+['second'=>$short])['items'][0]['metrics']));
    $check(5,'Owner, project and distinct report IDs are mandatory',$denied(fn()=>$send($cmd,9),403)
        &&$denied(fn()=>$send($cmd,2),403)&&$denied(fn()=>$send($cmd,1,12),404)&&$denied(fn()=>$send($compare+['second'=>$run]),422));
    $pdo->exec("UPDATE tracks SET updated_at='phase9-new' WHERE id=11");
    $next=$send(['revision'=>stem_inspection_context($pdo,$owner,11)['revision'],'sources'=>[$mix2]]+$save)['id'];
    $check(5,'Earlier revisions remain read only and labeled',!$send($compare+['second'=>$next])['sameMedia']&&$denied(fn()=>$send($eq),409));
    $pdo->exec("UPDATE tracks SET updated_at='changed' WHERE id=11");
    $t=$report()['blind'];
    $check(6,'Only eligible paired choices enter win counts',$t['total']===5&&$t['personal']===1&&$t['standard']===3);
    $check(6,'Original is separate from the head-to-head rate',$t['original']===1&&$t['decisive']===4&&$t['rate']===25.0);
    $check(6,'Small samples show the Wilson interval',$t['range']===[4.6,69.9]&&$t['signal']==='Small sample');
    $check(6,'Empty rates remain unavailable',$report()['labeled']['rate']===null&&$report()['labeled']['range']===null);
    $send($vote($comp,'personal','workspace',false));$send($vote($pan,'personal','song'));
    $check(6,'Blind and labeled results stay separate and song-only is private',$report()['blind']===$t&&$report()['labeled']['personal']===1);
    $send(['action'=>'correction_undo']+$loss3);
    $check(6,'Reversed choices leave the totals and suspension lifts',$report()['blind']['standard']===2&&!$send($eq)['suspended']);
    $send(['action'=>'correction_redo']+$loss3);
    $row=stem_library_page($pdo,$owner,['view'=>'decisions','item'=>$loss1['decision']])['items'][0];
    stem_learning_change($pdo,$owner,['action'=>'pause','kind'=>'decisions','id'=>$loss1['decision'],'stamp'=>stem_learning_stamp($row)]);
    $send(['action'=>'correction_forget']+$loss2);
    $check(6,'Paused and forgotten votes leave all paired totals',$report()['blind']['standard']===1);
    $check(6,'No artist drill-down, source IDs, audio or assessments',!isset(stem_correction_totals($pdo,$admin,1)['trials'])
        &&!preg_match('/Secret|artist|stem-|fingerprint|assessment|audio|[a-f0-9]{32}/i',json_encode($report()))
        &&$denied(fn()=>stem_correction_totals($pdo,$owner),403));
    $pdo->exec('UPDATE tracks SET owner_user_id=3 WHERE id=11');
    $check(6,'Transferred recordings stop contributing',$report()['blind']['total']===0&&$denied(fn()=>$send($eq),403));
    $pdo->exec('UPDATE tracks SET owner_user_id=1 WHERE id=11');
    $summary=$send(['action'=>'prepare_report','scope'=>'inspection','id'=>$run]);
    $record=$send(['action'=>'prepare_report','scope'=>'production','id'=>$run]);
    inspection_check(!str_contains($summary['document'],'"trial"')&&str_contains($record['document'],'"trial"')
        &&str_contains($record['document'],'"eq3"'),'private export retains strategies without public exposure');
    foreach([$run,$new,$short,$next] as $remove)$send(['action'=>'remove','id'=>$remove]);
    $check(6,'Deleting reports removes totals without enabling Astra',$report()['blind']['total']===0&&!stem_soundbase_consent($pdo,1)['enabled']);
    foreach($scores as $area=>$cases){
        inspection_check(count($cases)===10,'ten checks per area');
        echo "PHASE9_$area=".json_encode($cases,JSON_THROW_ON_ERROR)."\n";
    }
}
test_stem_adaptive($pdo,$owner,$send,$sample,$reading);
