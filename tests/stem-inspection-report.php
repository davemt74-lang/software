<?php
declare(strict_types=1);

// Continue the real three-source inspection fixture with stored choices, mixed
// source types, a second artist, role checks and a reference that was removed.
$pdo->exec("ALTER TABLE tracks ADD COLUMN title TEXT");
$title='Glass & Steel · 試聴 <script>alert(1)</script>';
stem_soundbase_query($pdo,'UPDATE tracks SET title=? WHERE id=11',[$title]);
$makeReport=['action'=>'prepare_report','scope'=>'inspection','id'=>$run];
$privateReport=array_replace($makeReport,['scope'=>'production']);
foreach([2,3,9] as $uid)inspection_denied(fn()=>$send($privateReport,$uid),403);
inspection_denied(fn()=>$send($makeReport,1,12),404);
inspection_denied(fn()=>$send($privateReport,2,22),404);
foreach([['scope'=>'public'],['id'=>9],['actor'=>3],['document'=>'Secret'],['evidence_json'=>[]],['sha256'=>str_repeat('1',64)]] as $change)
    inspection_denied(fn()=>$send(array_replace($makeReport,$change)),422);
$reportRows=static fn()=>stem_soundbase_query($pdo,"SELECT evidence_json FROM stem_inspection_events
    WHERE run_id=? AND phase=7 AND kind='report' AND actor_user_id=1 AND asset_id IS NULL",[$run])->fetchAll(PDO::FETCH_COLUMN);
inspection_check(!$reportRows(),'no writes on rejected export');
$publicCopy=$send($makeReport);$privateCopy=$send($privateReport);
inspection_check($send($makeReport)===$publicCopy&&$send($privateReport)===$privateCopy&&count($reportRows())===2,'stable and deduplicated reports');
$summaryReport=json_decode($publicCopy['document'],true,16,JSON_THROW_ON_ERROR);
$productionReport=json_decode($privateCopy['document'],true,16,JSON_THROW_ON_ERROR);
foreach([$publicCopy,$privateCopy] as $file){
    inspection_check($file['sha256']===hash('sha256',$file['document']),'digest covers exact bytes');
    foreach(['Secret','Private song','Casey','stem-111','stem-222','request_text','media_revision','workspace_id','actor_user_id',
        'based_on','file_path','device','audio_url','assessment','parent_event',$run] as $excluded)
        inspection_check(!str_contains($file['document'],$excluded),'redaction '.$excluded);
}
inspection_check(!isset($summaryReport['production'])&&!isset($summaryReport['title'])&&
    !str_contains($publicCopy['document'],'fingerprint')&&!str_contains($publicCopy['document'],'Vocal')&&
    !str_contains($publicCopy['document'],'Astra'),'summary excludes private details');
inspection_check(count($summaryReport['sources'])===3&&$summaryReport['sources'][0]['screening']['sections'][0]['score']===975&&
    $summaryReport['sources'][1]['screening']['reason']==='short'&&$summaryReport['sources'][2]['markers'][0]['from']===1000,'inspected sources and exact intervals');
$prod=$productionReport['production'];
inspection_check($productionReport['title']===$title&&$productionReport['sources'][2]['savedSource']['parent']==='Stem 1'
    &&$prod['atInspection']['edits']===4&&$prod['atInspection']['reviews']===1,'snapshot links and totals');
inspection_check(count($prod['decisions'])===4&&array_sum(array_map(static fn($d)=>$d['status']==='forgotten'?1:0,$prod['decisions']))===2&&
    in_array(str_repeat('d',64),array_column($prod['decisions'],'wavSha256'),true),'comparison scope, statuses and copy');
$reviewRows=array_values(array_filter($prod['timeline'],static fn($e)=>$e['kind']==='review'));
inspection_check($reviewRows[0]['source']==='Session mix','uninspected mix retains a distinct timeline label');
inspection_check(count($reviewRows)===3&&$reviewRows[0]['from']===5200&&in_array('removed',array_column($prod['timeline'],'kind'),true),'Astra and reference history');
$verifyReport=['action'=>'verify_report','id'=>$run,'sha256'=>$privateCopy['sha256']];
inspection_check($send($verifyReport)['matched']&&$send($verifyReport)['scope']==='production','exact file verification');
inspection_check(!$send(array_replace($verifyReport,['sha256'=>hash('sha256',trim($privateCopy['document']))]))['matched'],'modified bytes fail comparison');
inspection_denied(fn()=>$send($verifyReport,3),403);
inspection_denied(fn()=>$send($verifyReport+['file'=>'Secret']),422);
inspection_check(count($reportRows())===2&&!str_contains(implode('',$reportRows()),'Steel'),'minimal receipts and read-only verification');
$pdo->beginTransaction();
foreach(range(20,225) as $n)$edit->execute([$n,1,11,'stem','manual','[{"path":"masterVolume"}]']);
$many=stem_report_timeline($pdo,$owner,$ctx,stem_report_labels(array_keys($ctx['keys'])));
inspection_check(count(array_filter($many['timeline'],static fn($e)=>$e['kind']==='manual'))===207&&!$many['earlierItemsOmitted'],'includes older history pages');
$pdo->rollBack();
if(getenv('VP3_TEST_REPORT_FIXTURE')==='1')echo 'REPORT_FIXTURE='.json_encode([$publicCopy,$privateCopy],JSON_THROW_ON_ERROR)."\n";
echo "STEM_REPORT=PASS owner, scope, saved evidence, cross-track isolation, private history, exact bytes and redaction\n";
