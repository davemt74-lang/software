<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(64);
require __DIR__.'/stoneward-album-v3.php';

$copy=static fn($value)=>json_decode(music_provider_v1_json($value),true,32,JSON_THROW_ON_ERROR);
$base=['metrics'=>[],'run_source'=>'worker','pending'=>0,'incomplete'=>[]];
foreach(['open','closed'] as $state){
    $db->beginTransaction();
    $db->exec("DELETE FROM music_provider_sessions_v1");
    $time=$now;$wire=['seq'=>901,'through'=>$time,'events'=>[]];
    $context=$row;
    $m=static function(int $from,int $n)use($play){for($i=0;$i<$n;$i++)$play($from+$i);};
    $m($start+2*86400,10);$m($mid+2*86400,20);
    $current=$base;$checkpoint=[];
    $record=static function()use(&$context,&$current,&$checkpoint,&$wire,$copy,$db,$time,$state){
        $context['seq']=$wire['seq']++;
        sw_ops_record($db,$context,$wire,$current,$checkpoint,$time,0);
        if($state==='closed')$checkpoint=$copy($checkpoint);
        return sw_ops_current_cases($db,$context,$current,$checkpoint,$time);
    };
    $first=$record();$case=reset($first);$id=$case['key'];
    album_check($case['state']==='open'&&$case['period_end']===$until
        &&str_contains($case['summary'],'20 qualified public plays'),"$state G25 settled 10 to 20");
    $episode=$case['episode'];
    $current['incomplete']=['music'];
    $record();
    album_check(!empty($checkpoint['cases'][$id]['uncertain'])&&$checkpoint['cases'][$id]['state']==='open',
        "$state G25 incomplete input cannot prove a decline");
    $current=$base;
    $record();
    $db->exec("UPDATE music_provider_catalog_map_v1 SET native_revision='other'");
    $record();
    album_check(!empty($checkpoint['cases'][$id]['uncertain'])&&$checkpoint['cases'][$id]['state']==='open',
        "$state G25 unavailable grant or map cannot clear a trend");
    $db->prepare('UPDATE music_provider_catalog_map_v1 SET native_revision=?')->execute([$t['stamp']]);
    $db->exec("UPDATE music_provider_sessions_v1 SET state='revoked' WHERE rowid=(SELECT max(rowid) FROM music_provider_sessions_v1)");
    $decline=$record();
    album_check($decline[$id]['state']==='resolved'&&$decline[$id]['closure_reason']==='below_threshold'
        &&$decline[$id]['episode']===$episode&&!isset($decline[$id]['album_title'],$decline[$id]['question']),
        "$state G25 attributable closure is projected once and cannot ask for work");
    $m($mid+3*86400,1);
    album_check(!sw_ops_current_cases($db,$row,$current,$checkpoint,$time),"$state G25 late correction invalidates previous closure");
    $renew=$record();
    album_check($renew[$id]['state']==='open'&&$renew[$id]['episode']!==$episode
        &&$record()[$id]['episode']===$renew[$id]['episode'],"$state G25 one distinct subsequent episode");
    $db->rollBack();

    $db->beginTransaction();
    $db->exec('DELETE FROM music_provider_sessions_v1');
    // 32 level tracks and the only gain on number 33.
    for($i=1;$i<=33;$i++){
        $tid=1000+$i;
        $db->exec("INSERT INTO artist_catalog_tracks_v181 VALUES($tid,12,100,4,1,'public');
            INSERT INTO music_provider_selections_v1 VALUES('site','s$tid',1000);
            INSERT INTO music_recordings_v1 VALUES('s$tid',12,$tid,NULL,'asset',5)");
        foreach([[$start+2*86400,1],[$mid+2*86400,$i===33?34:1]] as [$offset,$count])
            for($j=0;$j<$count;$j++)$play($offset+$j,[3=>$tid,4=>"s$tid"]);
    }
    for($i=1;$i<=128;$i++){
        $db->prepare("INSERT INTO music_provider_catalog_map_v1 VALUES('site',12,'album',?,?,'ineligible')")
            ->execute([sprintf('%064x',$i),2000+$i]);
    }
    $prior=sw_album_scan_v3($db,$row,$until,[]);
    $later=sw_album_scan_v3($db,$row,$until+86400,$copy($prior));
    $last=$later['items'][0];
    album_check(!$later['complete']&&$later['examined']===128&&$later['deferred']===1
        &&$last['until']===$until+86400&&$last['prior']===33&&$last['current']===66
        &&count($last['tracks'])===32&&$last['rising']===1&&$last['gains']===33,
        "$state 07.4 release 129 gets first turn after rollover and track 33 counts");
    $tail=sw_album_scan_v3($db,$row,$until+86400,$copy($later));
    album_check($tail['complete']&&$tail['examined']===129&&count($tail['items'])===1
        &&$tail['settlement_end']===$until+172800,"$state 07.4 wrap completes once at new period");
    $db->rollBack();

    $A=['ref'=>hash('sha256','A'),'album_source'=>$source,'open'=>0,'paid'=>2,'blocked'=>0];
    $B=['ref'=>hash('sha256','B'),'album_source'=>hash('sha256','B-album'),'open'=>2,'paid'=>3,'blocked'=>1];
    $groups=['releases'=>[$A,$B],'metrics'=>['paid_blocked'=>1]];
    $inspect=static fn($e)=>sw_album_insight_v3($granted,$e,$t);
    album_check($inspect($groups)['hold']===''&&!isset($inspect([])['evidence']['marketing'])
        &&!isset($inspect([])['evidence']['commerce']),"$state 07.2 and 07.3 no unrelated hold or empty commerce proof");
    $unknown=$groups;unset($unknown['releases'][1]['album_source']);
    album_check($inspect($unknown)['hold']==='unattributed pressing issue'&&$inspect(['fulfillment_hold'=>true]+$groups)['hold']==='shared fulfillment',
        "$state 07.3 unknown and shared holds protect commitments");
    $page=['version'=>1,'until'=>$until,'sales_page'=>['manifest'=>hash('sha256','manifest'),'omitted'=>[]]];
    $entry=['gross'=>2,'net'=>2]+$sale;
    $page['sales']=[$entry];
    $packet=['releases'=>[$A],'album_v3'=>$page,'through'=>$now,'ops_version'=>2]+$base;
    sw_album_validate_v3($packet,$scopes);
    $store=[];
    $merge=static function(array $wire,int $end)use(&$store,$copy,$granted){
        sw_album_sales_inventory_v1($store,$wire,$granted,$end);
        $store=$copy($store);
        return sw_ops_projection($wire,$store);
    };
    $sales=$merge($packet,$until);
    album_check($sales['sales_status'][$source]==='complete',"$state G24 complete commercial row");
    $omit=$packet;unset($omit['album_v3']['sales']);
    try{sw_album_validate_v3($omit,$scopes);throw new RuntimeException('Unmarked omission allowed');}
    catch(MusicProviderV1Exception $e){album_check($e->httpStatus===422,"$state G24 missing sales row needs an explicit reason");}
    $omit['album_v3']['sales_page']['omitted']=[$source=>'limit'];
    sw_album_validate_v3($omit,$scopes);
    album_check($merge($omit,$until)['album_v3']['sales']===$sales['album_v3']['sales'],"$state G24 same authenticated archive preserves a rotated group");
    $omit['album_v3']['sales_page']['manifest']=hash('sha256','refund');
    $excluded=$merge($omit,$until);
    album_check(!$excluded['album_v3']['sales']&&$excluded['sales_status'][$source]==='limit'
        &&$inspect($excluded)['decision']===$inspect($sales)['decision'],"$state G24 changed archive with no current number keeps the question stable");
    $merge($packet,$until);
    $omit['album_v3']['sales_page']['manifest']=$page['sales_page']['manifest'];
    $omit['album_v3']['until']+=86400;
    album_check(!$merge($omit,$until+86400)['album_v3']['sales'],"$state G24 new cutoff cannot reuse a cached sale");
    $merge($packet,$until);
    sw_album_sales_inventory_v1($store,$packet,$vinyl,$until);
    album_check(!$store,"$state G24 loss of store permission retires aggregate sales history");
}
if(in_array('--pages',$argv,true)){
    $wire=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
    album_check(count($wire)===12,'Actual sender supplies six pages per state');
    foreach(['open','closed'] as $idx=>$state){
        $store=[];
        foreach(array_slice($wire,$idx*6,6) as $page){
            sw_ops_v2_fields($page,$scopes);$end=$page['album_v3']['until'];
            sw_album_sales_inventory_v1($store,$page,$granted,$end);
            $projected=sw_ops_inventory($store,$page);
            $store=$copy($store);
        }
        album_check($store['release_inventory']['complete']&&count($projected['album_v3']['sales'])===66
            &&count($projected['releases'])===33,"$state G24 cross-repository 33 paid releases with 66 complete currency groups");
    }
}
echo "STONEWARD_LEADERSHIP_V1=PASS\n";
