<?php
declare(strict_types=1);
require __DIR__.'/agent-education-v1.php';
require_once dirname(__DIR__).'/includes/agent-education-build-v1.php';
$begin=$checks;
$catalog=vp3_specialist_catalog_v1();
canvas_pipeline_check(count($catalog)>=27&&!array_diff_key($catalog,vp3_education_tracks_v1())
    &&!array_diff_key(vp3_education_tracks_v1(),$catalog),'Every registered teaching track maps to a real specialist');
$sources=$edu('sources');
$families=array_column($sources['tracks'],'id');
canvas_pipeline_check(in_array('coding',$families,true)&&!in_array('production',$families,true)&&!in_array('development',$families,true),
    'Disabled and admin-only specialists stay out of the learning picker');
$labels=array_column($sources['sources'],'type');
canvas_pipeline_check(in_array('Recent owner Chat',$labels,true)&&in_array('Tasks & Lists activity',$labels,true),
    'Authorized owner Chat and current Tasks both provide learning options');
$forbidden=vp3_education_activity_picks_v1([
    'chat-history:12'=>['kind'=>'chat_history','revision'=>'A','title'=>'Different Chat'],
    'a'=>['kind'=>'email_capture_finding','specialist'=>'gmail','revision'=>'A','title'=>'A private email'],
    'b'=>['kind'=>'task','title'=>'Private summary','revision'=>'B','private_summary_only'=>true],
    'c'=>['kind'=>'order','title'=>'Buyer details','revision'=>'C'],
    'd'=>['kind'=>'task','title'=>'Public','revision'=>'D','public_evidence_untrusted'=>true],
],$binding,array_column($sources['tracks'],null,'id'));
canvas_pipeline_check(!$forbidden,'Other Chats, correspondence, orders, sensitive and untrusted sources stay out');
$now=time();
$pdo->exec("CREATE TABLE vp3_ad_offers(placement INT PRIMARY KEY,shopper INT,product_name VARCHAR(80),brand_name VARCHAR(80),saved_at INT);
    CREATE TABLE vp3_ad_placements(id INT PRIMARY KEY,shopper INT,campaign INT);
    CREATE TABLE vp3_ad_events(placement INT,kind VARCHAR(30));
    CREATE TABLE vp3_ad_holds(campaign INT);
    CREATE TABLE vp3_aff_orders(placement INT,eligible INT,returned INT);
    INSERT INTO vp3_ad_offers VALUES(1,1,'Studio interface','Fiction',1),(2,1,'Saved only','Fiction',2),(3,1,'Held','Fiction',3),
        (4,2,'Other owner','Fiction',4),(5,1,'Returned','Fiction',5),(6,1,'Considering','Fiction',NULL);
    INSERT INTO vp3_ad_placements VALUES(1,1,1),(2,1,2),(3,1,3),(4,2,4),(5,1,5),(6,1,6);
    INSERT INTO vp3_ad_events VALUES(1,'purchase'),(2,'click'),(3,'purchase'),(4,'purchase'),(5,'purchase'),(6,'click'),(1,'purchase');
    INSERT INTO vp3_ad_holds VALUES(3);
    INSERT INTO vp3_aff_orders VALUES(1,100,0),(5,100,100)");
$purchases=vp3_education_purchases_v1($pdo,$owner);
canvas_pipeline_check(array_column($purchases,'title')===['Studio interface']&&!str_contains(json_encode($purchases),'placement'),
    'A real recorded purchase is offered once, excluding clicks, saves, holds, refunds and other shoppers');
$make=static fn($args,$infer)=>vp3_initiative_in_scope_v1($owner,7,static fn()=>vp3_education_create_v1(
    $pdo,$owner,$binding,vp3_discovery_read_v1($pdo,$owner,$binding),$args,$infer));
$args=['family'=>'commerce','pick'=>$purchases[0]['key'],'kind'=>'snippet','topic'=>'Signal flow'];
$json=json_encode(['draft'=>'Worked example','lesson'=>$demoLesson,'discovery'=>$program],JSON_THROW_ON_ERROR);
$noCall=static function(){throw new LogicException('Inference must not run');};
$reject(static fn()=>$make(['family'=>'production','topic'=>'Storyboard'],$noCall),403,'Cannot request a disabled track');
$reject(static fn()=>$make(['topic'=>'<img>','family'=>'media'],$noCall),422,'Markup cannot be used as a learning goal');
$reject(static fn()=>$make(['family'=>'tasks']+$args,$noCall),409,'A purchase key cannot be used as another source type');
$reject(static fn()=>$edu('create',['revision'=>0,'scope'=>'old']+$args),409,'The API rejects stale page requests before inference');
$reject(static fn()=>$make($args,static fn()=>'{"draft":"a plain reply"}'),503,'An incomplete provider result never becomes a Chat post');
$reject(static fn()=>$make(['kind'=>'lab']+$args,static fn()=>$json),503,'A requested format cannot silently change');
$prior=canvas_pipeline_count('chat_messages');
$reject(static fn()=>$make($args,static function($prompt,$validate)use($pdo,$json){
    $validate();
    $pdo->exec('UPDATE vp3_aff_orders SET returned=eligible WHERE placement=1');
    return $json;
}),409,'Refund during generation invalidates the exercise at commit');
canvas_pipeline_check(canvas_pipeline_count('chat_messages')===$prior&&empty($read()['trial']),'A superseded generation leaves no invitation or trial');
$pdo->exec('UPDATE vp3_aff_orders SET returned=0 WHERE placement=1');
$made=$make($args,static function($prompt,$validate)use($pdo,$json,$args){
    $validate();$data=json_decode($prompt,true,16,JSON_THROW_ON_ERROR);
    canvas_pipeline_check(!$pdo->inTransaction()&&$data['reference']['title']==='Studio interface'
        &&!str_contains($prompt,$args['pick'])&&count($data['curiosity_questions'])===4&&!isset($data['reference']['resource']),
        'Only the selected bounded example reaches the provider, outside an SQL transaction');
    return $json;
});
$current=$read();
canvas_pipeline_check($current['trial']['message_id']===$made['created']&&$made['presentation']==='inline'
    &&$current['trial']['material']['title']==='Studio interface'&&!isset($current['trial']['education'])
    &&canvas_pipeline_count('chat_messages')===$prior+1,'One owner request posts one interactive exercise with a current source');
$reject(static fn()=>$make($args,$noCall),409,'An outstanding exercise blocks duplicate requests');
$pdo->exec('UPDATE vp3_aff_orders SET returned=eligible WHERE placement=1');
canvas_pipeline_check(!isset($read()['trial']['material']),'A later refund removes the reference from Chat');
$shared=$write($current,['action'=>'answer','id'=>$current['trial']['id'],'choice'=>0,'answer'=>'more','values'=>[4,120]]);
$progress=static fn()=>vp3_education_direction_v1($pdo,$owner,$binding,vp3_discovery_read_v1($pdo,$owner,$binding));
$context=$progress();$practice=$context['learning_progress'][0]??[];
canvas_pipeline_check($practice['stage']==='practice'&&$practice['from']===['commerce']&&!str_contains(json_encode($context),'Studio interface')
    &&!isset($practice['reflection'],$practice['url']),'Shared progress carries a next step without the product, source or private reflection');
$item=$edu('home')['items'][0];$ref=['scope'=>$shared['scope'],'revision'=>$shared['revision'],'knowledge'=>$item['id']];
$edu('practice',$ref+['version'=>$item['version'],'values'=>[6,120],'choice'=>1]);
canvas_pipeline_check($progress()['learning_progress'][0]['stage']==='check','A new verified practice attempt changes the review direction');
$write($shared,['action'=>'forget','id'=>$current['trial']['id']]);
canvas_pipeline_check(empty($progress()['learning_progress']),'Forget removes the lesson from subsequent specialist coordination');
require_once dirname(__DIR__).'/includes/agent-connection-youtube-owner-history-v1.php';
// The compact Canvas fixture uses signed IDs. Match the Cloud chat_messages foreign key.
if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->exec('ALTER TABLE chat_messages MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT');
agent_connection_youtube_consent_schema_v1($pdo);
agent_connection_youtube_results_schema_v1($pdo);
vp3_youtube_playback_install_v1($pdo);
$pdo->prepare('INSERT INTO agent_connection_youtube_consent_v1 VALUES (1,?,?)')->execute([VP3_YOUTUBE_CONSENT_POLICY_V1,time()-10]);
$pdo->exec("INSERT INTO chat_messages(conversation_id,user_id,role,message) VALUES(11,1,'user','Search YouTube for microphone placement')");
$turn=(int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(11,NULL,'assistant','Two videos',?)")
    ->execute([json_encode(['chat_user_message_id'=>$turn,'youtube_search_results_v1'=>true])]);
$message=(int)$pdo->lastInsertId();
$vid='abc_def-123';
agent_connection_youtube_results_save_v1($pdo,1,11,$message,['query'=>'microphone placement','expires_at'=>time()+300,'videos'=>[
    ['title'=>'Mic placement','video_id'=>$vid,'channel_title'=>'Studio','made_for_kids'=>false],
    ['title'=>'A second option','video_id'=>'def_ghi-456','channel_title'=>'Film','made_for_kids'=>false],
    ['title'=>'Excluded','video_id'=>'ghi_jkl-111','channel_title'=>'Other','made_for_kids'=>true]]]);
$videos=vp3_education_videos_v1($pdo,$owner,$binding);
canvas_pipeline_check(count($videos)===2&&$videos[0]['type']==='YouTube · search result'
    &&$videos[0]['resource']['source_message_id']===$message,'YouTube search is distinct from playing and preserves the original authorization target');
$pdo->prepare('INSERT INTO vp3_youtube_playback_v1(owner_user_id,play_id,message_id,video_id,played_at) VALUES(1,?,?,?,?)')
    ->execute(['00000000-0000-4000-8000-000000000002',$message,$vid,time()]);
$videos=vp3_education_videos_v1($pdo,$owner,$binding);
canvas_pipeline_check(array_column($videos,'type')===['YouTube · played','YouTube · search result'],'Only the actual play changes its label, without duplicating the video');
$fixture=$edu('sources');
$media=['family'=>'media','pick'=>$videos[0]['key'],'kind'=>'snippet','topic'=>''];
$res=$make($media,static function($prompt,$validate)use($json){
    $validate();
    canvas_pipeline_check(!str_contains($prompt,'abc_def-123')&&str_contains($prompt,'Mic placement'),'Use the public topic without sharing the video ID or playback history');
    return $json;
});
$inChat=$read();
canvas_pipeline_check($inChat['trial']['material']['resource']['videos'][0]['video_id']===$vid,'The activity reopens the selected video through the native player');
if(in_array('--emit-signals',$argv,true))echo 'SIGNALS_JSON='.json_encode(['sources'=>$fixture,'video'=>$inChat,'home'=>$edu('home'),'receipt'=>$res+array_intersect_key($fixture,array_flip(['owner','agent','cid','scope','available','name']))],JSON_THROW_ON_ERROR).PHP_EOL;
$pdo->exec('DELETE FROM agent_connection_youtube_consent_v1 WHERE owner_user_id=1');
canvas_pipeline_check(empty($read()['trial']['material'])&&$edu('sources')['coverage']['media']!=='ready',
    'Revocation drops the video immediately on the next authorized read');
$write($inChat,['action'=>'skip','id'=>$inChat['trial']['id']]);
$reject(static fn()=>$make($media,$noCall),409,'Revoked video cannot be used to build another activity');
echo "EDUCATION_SIGNALS=PASS (".($checks-$begin)." checks)\n";
