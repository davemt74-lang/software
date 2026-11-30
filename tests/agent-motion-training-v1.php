<?php
declare(strict_types=1);
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function db():PDO{return $GLOBALS['pdo'];}
function table_exists(string $name):bool{$q=db()->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");$q->execute([$name]);return (bool)$q->fetchColumn();}
function user_agent_get_v236(PDO $pdo,int $owner,int $id):?array{$q=$pdo->prepare('SELECT * FROM user_agents WHERE id=? AND user_id=?');$q->execute([$id,$owner]);return $q->fetch()?:null;}
require dirname(__DIR__).'/includes/agent-eyes.php';
require dirname(__DIR__).'/includes/agent-motion-training-v1.php';
require dirname(__DIR__).'/includes/agent-live-context-v1.php';
$pdo->exec('PRAGMA foreign_keys=ON;CREATE TABLE users(id INTEGER PRIMARY KEY);INSERT INTO users VALUES(1),(2);
 CREATE TABLE user_agents(id INTEGER PRIMARY KEY,user_id INTEGER,is_active INTEGER);INSERT INTO user_agents VALUES(7,1,1),(8,1,1),(9,2,1),(10,1,0);
 CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER);INSERT INTO chat_conversations VALUES(42,1,7),(43,1,8),(44,2,9),(45,1,NULL),(46,1,10)');
$checks=0;function motion_check(bool $ok,string $name):void{if(!$ok)throw new LogicException($name);$GLOBALS['checks']++;echo "PASS $name\n";}
function motion_reject(callable $fn,string $name):void{try{$fn();}catch(InvalidArgumentException|RuntimeException $e){motion_check(true,$name);return;}throw new LogicException($name);}
$sample=['contract'=>'vp3.motion.sample.v1','sample_id'=>'11111111-1111-4111-8111-111111111111','label'=>'Pinch and release','source'=>'camera','topology'=>'hand21','coordinates'=>'mirrored_image_xy','image_aspect'=>4/3,'extractor'=>'human-3.3.6','consent'=>true,'frames'=>[]];
for($i=0;$i<16;$i++)$sample['frames'][]=['t_ms'=>$i*160,'points'=>array_fill(0,21,[.2,.3])];
$base=['agent_id'=>7,'conversation_id'=>42];$u=['id'=>1];
motion_reject(fn()=>vp3_motion_training_request_v1($pdo,$u,$base+['action'=>'list']),'missing upgrade has a recoverable response');
vp3_motion_training_schema_v1($pdo);vp3_motion_training_schema_v1($pdo);
$result=vp3_motion_training_request_v1($pdo,$u,$base+['action'=>'save','sample'=>$sample]);
motion_check($result['saved']&&$result['tokens_awarded']===0&&!$result['shared']&&$result['training_status']==='examples_only','save confirms a private example without training, contributions or rewards');
$result=vp3_motion_training_request_v1($pdo,$u,$base+['action'=>'save','sample'=>$sample]);motion_check($result['duplicate'],'lost-response retry is idempotent');
$other=$sample;$other['label']='Changed';motion_reject(fn()=>vp3_motion_training_request_v1($pdo,$u,$base+['action'=>'save','sample'=>$other]),'one sample id cannot overwrite different data');
$list=vp3_motion_training_request_v1($pdo,$u,$base+['action'=>'list']);motion_check(count($list['samples'])===1&&!isset($list['samples'][0]['sample_json']),'listing exposes metadata only');
$got=vp3_motion_training_request_v1($pdo,$u,$base+['action'=>'get','sample_id'=>$sample['sample_id']]);motion_check(count($got['sample']['frames'])===16,'review reads the actual saved frame sequence');
foreach([['id'=>2],['id'=>1]] as $idx=>$user){$foreign=$idx===0?$base:['agent_id'=>8,'conversation_id'=>43];motion_reject(fn()=>vp3_motion_training_request_v1($pdo,$user,$foreign+['action'=>'get','sample_id'=>$sample['sample_id']]),'owner and Agent isolation reject foreign sample reads');}
foreach([['agent_id'=>8,'conversation_id'=>42],['agent_id'=>7,'conversation_id'=>44],['agent_id'=>10,'conversation_id'=>46]] as $bad)motion_reject(fn()=>vp3_motion_training_request_v1($pdo,$u,$bad+['action'=>'list']),'canonical conversation rejects spoofed, foreign or inactive Agent');
foreach(['source'=>'simulated','consent'=>false,'topology'=>'body33','extractor'=>'other','coordinates'=>'world','label'=>str_repeat('a',81)] as $field=>$value){$bad=$sample;$bad[$field]=$value;motion_reject(fn()=>vp3_motion_sample_v1($bad),'reject invalid '.$field);}
foreach(['video','photo','participant_id','shared','tokens','authentication_authority'] as $field){$bad=$sample;$bad[$field]=true;motion_reject(fn()=>vp3_motion_sample_v1($bad),'reject unsupported '.$field);}
foreach([-1,NAN,INF,'0.5',1.01] as $value){$bad=$sample;$bad['frames'][0]['points'][0][0]=$value;motion_reject(fn()=>vp3_motion_sample_v1($bad),'reject non-finite, out-of-range or non-numeric coordinates');}
foreach([NAN,INF,0,10,'wide'] as $value){$bad=$sample;$bad['image_aspect']=$value;motion_reject(fn()=>vp3_motion_sample_v1($bad),'reject invalid camera image shape');}
$bad=$sample;$bad['frames'][2]['t_ms']=100;motion_reject(fn()=>vp3_motion_sample_v1($bad),'reject backwards clock');
$bad=$sample;$bad['frames'][1]['t_ms']=900;motion_reject(fn()=>vp3_motion_sample_v1($bad),'reject interrupted recordings');
$bad=$sample;$bad['frames'][0]['points'][0][]=1;motion_reject(fn()=>vp3_motion_sample_v1($bad),'reject depth or hidden payload');
for($i=2;$i<=20;$i++){$row=$sample;$row['sample_id']=sprintf('%08x-1111-4111-8111-111111111111',$i);vp3_motion_training_request_v1($pdo,$u,$base+['action'=>'save','sample'=>$row]);}
$row=$sample;$row['sample_id']='ffffffff-1111-4111-8111-111111111111';motion_reject(fn()=>vp3_motion_training_request_v1($pdo,$u,$base+['action'=>'save','sample'=>$row]),'quota bounds account storage');
motion_check(vp3_motion_training_request_v1($pdo,$u,$base+['action'=>'save','sample'=>$sample])['duplicate'],'retry still succeeds at the quota');
vp3_motion_training_request_v1($pdo,$u,['agent_id'=>8,'conversation_id'=>43,'action'=>'delete','sample_id'=>$sample['sample_id']]);
motion_check((int)$pdo->query('SELECT COUNT(*) FROM agent_motion_samples_v1')->fetchColumn()===20,'foreign Agent delete cannot remove a sample');
vp3_motion_training_request_v1($pdo,$u,$base+['action'=>'delete','sample_id'=>$sample['sample_id']]);motion_check((int)$pdo->query('SELECT COUNT(*) FROM agent_motion_samples_v1')->fetchColumn()===19,'owner deletes only the requested example');
$now=(int)round(microtime(true)*1000);$at=gmdate('Y-m-d\TH:i:s\Z',(int)floor($now/1000));
$eyes=['active'=>true,'context_allowed'=>true,'observed_at'=>$at,'participant_count'=>1,'known_count'=>0,'unknown_count'=>1,'motion'=>['kind'=>'swipe','direction'=>'left','observed_at'=>$at,'instructions'=>'act now','frames'=>['secret']]];
$safe=vp3_live_context_eyes_v1($eyes,$now);motion_check(array_keys($safe['motion'])===['kind','observed_at','direction'],'Agent context accepts only a small gesture observation');
$eyes['motion']['observed_at']=gmdate('Y-m-d\TH:i:s\Z',(int)floor($now/1000)-11);motion_check(!isset(vp3_live_context_eyes_v1($eyes,$now)['motion']),'gesture evidence expires after ten seconds');
$eyes['motion']=['kind'=>'execute_action','observed_at'=>$at];motion_check(!isset(vp3_live_context_eyes_v1($eyes,$now)['motion']),'recognition cannot become an arbitrary action');
echo "AGENT_MOTION_TRAINING_V1=PASS ($checks cases)\n";
