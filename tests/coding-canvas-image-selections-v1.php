<?php
declare(strict_types=1);
require __DIR__.'/fixtures/coding-canvas-images-v1.php';
$owner=['id'=>1,'is_active'=>1];$checks=0;$calls=0;
function choice_check(bool $yes,string $label):void{if(!$yes)throw new RuntimeException($label);$GLOBALS['checks']++;echo "PASS $label\n";}
function choice_deny(int $code,callable $fn,string $label):void{try{$fn();}catch(Throwable $e){if($e instanceof PDOException||$e->getCode()!==$code)throw $e;choice_check(true,$label);return;}throw new RuntimeException('Expected denial: '.$label);}
function choice_read(array $app,array $grant):array{return vp3_coding_canvas_image_selections_v1(db(),$GLOBALS['owner'],7,11,$app['canvas']['id'],$app['revision']['id'],$grant['revision_token']);}
function choice_save(array $app,array $grant,string $expected,?string $image,?string $request=null,string $operation='select',mixed $automatic=null,string $area='cover'):array{return vp3_coding_canvas_image_selection_save_v1(db(),$GLOBALS['owner'],7,11,$app['canvas']['id'],$app['revision']['id'],$grant['revision_token'],$expected,$request??agent_event_uuid_v1920(),$area,$operation,$image,$automatic);}
function choice_pixels(array $app,array $grant,array $view):array{return vp3_coding_canvas_image_selection_pixels_v1(db(),$GLOBALS['owner'],7,11,$app['canvas']['id'],$app['revision']['id'],$grant['revision_token'],$view['revision_token'],'cover');}
function choice_job(array $app,array $grant,string $prompt,bool $complete=true):array{
    $job=vp3_coding_canvas_images_generate_v1(db(),$GLOBALS['owner'],7,11,$app['canvas']['id'],$app['revision']['id'],$grant['revision_token'],agent_event_uuid_v1920(),['prompt'=>$prompt]);
    return $complete?vp3_coding_canvas_images_view_v1(db(),$GLOBALS['owner'],7,11,$app['canvas']['id'],$app['revision']['id'],$grant['revision_token'],$job['id'],true,static function($url,$body,$key):array{$GLOBALS['calls']++;return image_fixture_response_v1($body['size']);}):$job;
}
class ChoiceObservedStatement extends PDOStatement{
    protected function __construct(){}
    public function execute(?array $params=null):bool{if(($observer=$GLOBALS['choiceBeforeSql']??null) instanceof Closure)$observer($this->queryString);return parent::execute($params);}
}
if(($argv[1]??'')==='--race'){
    $app=vp3_coding_canvas_read_v1($pdo,$owner,7,$argv[2],1);$grant=vp3_coding_canvas_images_settings_v1($pdo,$app['canvas'],$app['revision']);
    try{choice_save($app,$grant,$argv[3],$argv[4]);echo '200';}catch(RuntimeException $e){if($e->getCode()!==409)throw $e;echo '409';}exit;
}
try{
    $source=['html'=>'<h1>Saved image choices</h1><div data-canvas-image-slot="cover" data-canvas-image-label="Cover image"></div><section data-canvas-image-slot="character"></section>','css'=>'','js'=>''];
    choice_check(vp3_coding_canvas_image_areas_v1('<!-- <div data-canvas-image-slot="fake"> --><div title="data-canvas-image-slot=pretend"></div>')===[],'Comments and quoted attribute text cannot declare an image area');
    choice_check(vp3_coding_canvas_image_areas_v1('<DIV title="a > b" DATA-CANVAS-IMAGE-SLOT="hero" data-canvas-image-label="Cover &amp; art"></DIV>')[0]['label']==='Cover & art','Area declarations respect quoted attributes, case and text entities');
    foreach(['<span data-canvas-image-slot="cover"></span>','<div data-canvas-image-slot="bad name"></div>','<div data-canvas-image-slot="cover" data-canvas-image-slot="other"></div>','<div data-canvas-image-slot="a"></div><div data-canvas-image-slot="a"></div>',implode('',array_map(fn($n)=>'<div data-canvas-image-slot="area'.$n.'"></div>',range(1,5)))] as $invalid)choice_deny(422,fn()=>vp3_coding_canvas_artifact_v1(['html'=>$invalid,'css'=>'','js'=>'']),'Saved-source validation rejects invalid image area declarations');
    foreach(['<div data-canvas-image-slot="cover"><button>Keep this control</button></div>','<section data-canvas-image-slot="outer"><div data-canvas-image-slot="inner"></div></section>','<div data-canvas-image-slot="cover"/>'] as $invalid)choice_deny(422,fn()=>vp3_coding_canvas_artifact_v1(['html'=>$invalid,'css'=>'','js'=>'']),'Nonempty, nested and unclosed image areas cannot swallow app controls');
    choice_deny(422,fn()=>vp3_coding_canvas_artifact_v1(['html'=>'<div data-canvas-image-slot="cover" data-canvas-library-image></div>','css'=>'','js'=>'']),'A saved image area cannot share its container with the separate attached-photo host');
    $id=agent_event_uuid_v1920();$app=vp3_coding_canvas_save_draft_v1($pdo,$owner,7,11,$id,'Saved choices',$source,[]);
    $app=vp3_coding_canvas_mark_tested_v1($pdo,$owner,7,$id,1,$app['state']['revision']);$app=vp3_coding_canvas_activate_v1($pdo,$owner,7,$id,1,null);
    $grant=canvas_images_fixture_settings($app,['daily_limit'=>20]);$initial=choice_read($app,$grant);
    choice_check(count($initial['areas'])===2&&$initial['areas'][0]['image_id']===null,'A newly applied app starts with its declared empty areas');
    $a=choice_job($app,$grant,'Original cover image');$b=choice_job($app,$grant,'Replacement cover image');$count=$calls;
    $request=agent_event_uuid_v1920();$first=choice_save($app,$grant,$initial['revision_token'],$a['id'],$request);
    choice_check($first['areas'][0]['image_id']===$a['id']&&$first['applied']&&!$first['duplicate'],'A saved selection becomes the exact active image without requiring edit permission');
    choice_check(choice_read($app,$grant)['areas'][0]['image_id']===$a['id'],'Reopening restores the durable image selection');
    $replayed=choice_save($app,$grant,$initial['revision_token'],$a['id'],$request);
    choice_check($replayed['duplicate']&&$replayed['applied']&&$replayed['revision_token']===$first['revision_token'],'Lost-response recovery keeps one selection receipt and one version');
    choice_deny(409,fn()=>choice_save($app,$grant,$initial['revision_token'],$b['id'],$request),'The same request cannot substitute a different image');
    choice_deny(409,fn()=>choice_save($app,$grant,$initial['revision_token'],$b['id']),'Another stale browser cannot overwrite the saved choice');
    $second=choice_save($app,$grant,$first['revision_token'],$b['id']);
    choice_check($second['areas'][0]['image_id']===$b['id']&&$second['areas'][0]['previous_image_id']===$a['id'],'Replacement preserves the previous image for undo');
    $replayed=choice_save($app,$grant,$initial['revision_token'],$a['id'],$request);
    choice_check($replayed['duplicate']&&!$replayed['applied']&&$replayed['areas'][0]['image_id']===$b['id'],'Replaying an earlier request never undoes a later user choice');
    $undo=choice_save($app,$grant,$second['revision_token'],null,null,'undo');
    choice_check($undo['areas'][0]['image_id']===$a['id']&&$undo['areas'][0]['previous_image_id']===$b['id'],'Undo restores the previous immutable output');
    $empty=choice_save($app,$grant,$undo['revision_token'],null);
    choice_check(!$empty['areas'][0]['has_selection']&&$empty['areas'][0]['can_undo'],'Clearing an area retains a restorable previous image');
    choice_deny(409,fn()=>choice_save($app,$grant,$initial['revision_token'],$b['id']),'An empty-to-selected-to-empty cycle still rejects an old revision');
    $restored=choice_save($app,$grant,$empty['revision_token'],null,null,'undo');
    choice_check(choice_pixels($app,$grant,$restored)['id']===$a['id'],'The active image uses the existing trusted pixel path');
    choice_deny(409,fn()=>choice_pixels($app,$grant,$second),'A stale selection cannot disclose a different active image');
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[ChoiceObservedStatement::class]);$observed=0;
    $GLOBALS['choiceBeforeSql']=static function(string $sql)use(&$observed,$app,$grant,$restored,$b):void{
        if(!str_contains($sql,'SELECT * FROM vp3_coding_canvas_image_selections_v1')||++$observed<2)return;
        $GLOBALS['choiceBeforeSql']=null;choice_save($app,$grant,$restored['revision_token'],$b['id']);
    };
    choice_deny(409,fn()=>choice_pixels($app,$grant,$restored),'A selection changed after pixel I/O is rechecked before releasing the old image');
    choice_check(choice_read($app,$grant)['areas'][0]['image_id']===$b['id'],'The racing later choice is retained');
    $restored=choice_save($app,$grant,choice_read($app,$grant)['revision_token'],$a['id']);
    choice_deny(422,fn()=>choice_save($app,$grant,$restored['revision_token'],$a['id'],null,'select',null,'not-declared'),'App code cannot invent an image area');
    $pending=choice_job($app,$grant,'An unfinished replacement',false);
    choice_deny(409,fn()=>choice_save($app,$grant,$restored['revision_token'],$pending['id']),'An unfinished image cannot replace the current image');
    agent_job_cancel_v1900($pdo,$owner,(int)vp3_image_row_v1($pdo,$owner,$pending['id'])['run_id']);
    choice_check(choice_read($app,$grant)['areas'][0]['image_id']===$a['id'],'A failed selection leaves the current completed image intact');
    choice_deny(403,fn()=>choice_save($app,$grant,$restored['revision_token'],$b['id'],null,'select',['trigger'=>'event','key'=>'scene:1']),'Automatic selection requires the owner’s trigger permission');
    $grant=canvas_images_fixture_settings($app,['daily_limit'=>20,'automatic_triggers'=>['event']]);$state=choice_read($app,$grant);
    $auto=['trigger'=>'event','key'=>'scene:1'];$selected=choice_save($app,$grant,$state['revision_token'],$b['id'],null,'select',$auto);
    $manual=choice_save($app,$grant,$selected['revision_token'],$a['id']);
    $duplicate=choice_save($app,$grant,$manual['revision_token'],$b['id'],null,'select',$auto);
    choice_check($duplicate['duplicate']&&!$duplicate['applied']&&$duplicate['areas'][0]['image_id']===$a['id'],'Reopened automatic code cannot replay an old event over a later manual choice');
    choice_deny(409,fn()=>choice_save($app,$grant,$manual['revision_token'],$a['id'],null,'select',$auto),'A stable automatic key cannot change its selected image');
    $other=canvas_images_fixture_app();$otherGrant=canvas_images_fixture_settings($other);$foreign=choice_job($other,$otherGrant,'Another private app image');
    choice_deny(404,fn()=>choice_save($app,$grant,$manual['revision_token'],$foreign['id']),'Another app’s image cannot be selected');
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
        $state=choice_read($app,$grant);$workers=[];putenv('VP3_CANVAS_IMAGES_ROOT='.STONEFELLOW_ROOT);
        foreach([$a['id'],$b['id']] as $target){$process=proc_open([PHP_BINARY,__FILE__,'--race',$id,$state['revision_token'],$target],[1=>['pipe','w'],2=>['pipe','w']],$pipes);$workers[]=[$process,$pipes];}
        $codes=[];foreach($workers as [$process,$pipes]){$codes[]=trim(stream_get_contents($pipes[1]));$error=stream_get_contents($pipes[2]);foreach($pipes as $pipe)fclose($pipe);if(proc_close($process)!==0)throw new RuntimeException($error);}
        sort($codes);choice_check($codes===['200','409'],'Native MySQL admits one competing selection and rejects the other stale save');
    }
    $app=vp3_coding_canvas_save_draft_v1($pdo,$owner,7,11,$id,'New version',$source,[],0,null,1);$app=vp3_coding_canvas_mark_tested_v1($pdo,$owner,7,$id,2,$app['state']['revision']);$app=vp3_coding_canvas_activate_v1($pdo,$owner,7,$id,2,1);
    $grant=canvas_images_fixture_settings($app,['daily_limit'=>20]);$state=choice_read($app,$grant);
    choice_check($state['areas'][0]['image_id']===null,'A new version never silently inherits the previous version’s choices');
    choice_deny(404,fn()=>choice_save($app,$grant,$state['revision_token'],$a['id']),'An earlier-version image still requires explicit owner approval');
    $catalog=vp3_coding_canvas_image_reuse_catalog_v1($pdo,$owner,7,11,$id,2,$grant['revision_token']);
    vp3_coding_canvas_image_reuse_save_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],$catalog['revision_token'],[$a['id']]);
    $selected=choice_save($app,$grant,$state['revision_token'],$a['id']);choice_check($selected['areas'][0]['image_id']===$a['id'],'The new version can explicitly choose its reviewed earlier image');
    $catalog=vp3_coding_canvas_image_reuse_catalog_v1($pdo,$owner,7,11,$id,2,$grant['revision_token']);vp3_coding_canvas_image_reuse_save_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],$catalog['revision_token'],[]);
    $unavailable=choice_read($app,$grant);choice_check(!$unavailable['areas'][0]['available']&&$unavailable['areas'][0]['image_id']===null,'Removing reuse approval conceals the revoked selected source');
    choice_deny(404,fn()=>choice_pixels($app,$grant,$unavailable),'A revoked selected source cannot release pixels');
    $catalog=vp3_coding_canvas_image_reuse_catalog_v1($pdo,$owner,7,11,$id,2,$grant['revision_token']);vp3_coding_canvas_image_reuse_save_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],$catalog['revision_token'],[$a['id']]);
    choice_check(!choice_read($app,$grant)['areas'][0]['available'],'Reapproving a source cannot revive an old saved selection');
    $selected=choice_save($app,$grant,$unavailable['revision_token'],$a['id']);choice_check($selected['areas'][0]['available'],'A deliberate new selection binds the new approval identity');
    $q=$pdo->prepare('SELECT output_asset_id FROM vp3_coding_canvas_image_requests_v1 WHERE generation_id=?');$q->execute([$a['id']]);$asset=media_studio_asset((int)$q->fetchColumn(),$owner);$file=STONEFELLOW_ROOT.'/'.$asset['file_path'];$original=file_get_contents($file);file_put_contents($file,$original.'changed');
    choice_deny(409,fn()=>choice_pixels($app,$grant,$selected),'Changed private image bytes cannot enter a selected area');file_put_contents($file,$original);
    choice_check($calls===$count+1,'Selection, replacement, undo, recovery and reuse make no provider calls');
    $off=canvas_images_fixture_settings($app,['enabled'=>false]);choice_deny(403,fn()=>choice_read($app,$off),'Revoking image permissions blocks saved selection reads');
    echo "Canvas image selections: $checks checks passed (".$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).").\n";
}finally{if(is_dir(STONEFELLOW_ROOT)){$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $file)$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());rmdir(STONEFELLOW_ROOT);}}
