<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(64);
require_once dirname(__DIR__).'/includes/stoneward-operations-v1.php';
require_once dirname(__DIR__).'/includes/music-provider-catalog-sync-v1.php';
function album_check(bool $ok,string $message):void {
    if(!$ok)throw new RuntimeException($message);
    echo "PASS $message\n";
}
$db=new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
sw_ops_install($db);
$now=time();$until=intdiv($now,86400)*86400-86400;
$start=$until-1209600;$mid=$until-604800;
$row=['site_id'=>'site','workspace_id'=>12,'site_revision'=>7,'grant_id'=>'grant','approved'=>$start-1,
    'scopes'=>'music','access_state'=>'active','seq'=>5,'last_seen'=>$now,'verified_to'=>$now];
$source=hash('sha256','release');$ref=hash('sha256','grant release');
$db->exec("CREATE TABLE artist_catalog_albums_v181(id INT,workspace_id INT,source_album_id INT,title TEXT,is_published INT,visibility TEXT,release_date TEXT,created_at TEXT);
    CREATE TABLE music_provider_catalog_map_v1(site_id TEXT,workspace_id INT,kind TEXT,source_key TEXT,catalog_id INT,native_revision TEXT);
    CREATE TABLE music_provider_publish_grants_v1(site_id TEXT,site_revision INT,enabled INT,updated_ms INT);
    CREATE TABLE albums(id INT,workspace_id INT,is_published INT,visibility TEXT);
    CREATE TABLE tracks(id INT,workspace_id INT,is_published INT,visibility TEXT);
    CREATE TABLE artist_catalog_tracks_v181(id INT,workspace_id INT,source_track_id INT,album_id INT,is_published INT,visibility TEXT);
    CREATE TABLE music_provider_sessions_v1(site_id TEXT,site_revision INT,workspace_id INT,catalog_track_id INT,recording_id TEXT,
        asset_id TEXT,metadata_revision INT,created_ms INT,expires_ms INT,started_ms INT,accepted_played_ms INT,
        listen_class TEXT,clipped INT,muted_seen INT,loop_seen INT,state TEXT);
    CREATE TABLE music_provider_selections_v1(site_id TEXT,recording_id TEXT,selected_ms INT);
    CREATE TABLE music_recordings_v1(recording_id TEXT,workspace_id INT,catalog_track_id INT,archived_at INT,current_asset_id TEXT,revision INT);
    INSERT INTO artist_catalog_albums_v181 VALUES(4,12,44,'Public release',1,'public','2020-01-01','2020-01-01');
    INSERT INTO albums VALUES(44,12,1,'public');
    INSERT INTO tracks VALUES(100,12,1,'public');
    INSERT INTO artist_catalog_tracks_v181 VALUES(10,12,100,4,1,'public');
    INSERT INTO music_provider_publish_grants_v1 VALUES('site',7,1,1000);
    INSERT INTO music_provider_selections_v1 VALUES('site','selected',1000);
    INSERT INTO music_recordings_v1 VALUES('selected',12,10,NULL,'asset',5)");
$album=$db->query('SELECT * FROM artist_catalog_albums_v181')->fetch(PDO::FETCH_ASSOC);
$db->prepare("INSERT INTO music_provider_catalog_map_v1 VALUES('site',12,'album',?,4,?)")
    ->execute([$source,music_publish_native_stamp($album)]);
$add=$db->prepare('INSERT INTO music_provider_sessions_v1 VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
$play=static function(int $sec,array $change=[])use($add):void{
    $defaults=['site',7,12,10,'selected','asset',5,$sec*1000,$sec*1000+1000,$sec*1000,10000,'public_anonymous_unclassified',0,0,0,'ended'];
    $add->execute(array_replace($defaults,$change));
};
for($i=0;$i<5;$i++)$play($start+$i);
for($i=0;$i<14;$i++)$play($mid+$i);
foreach([[0=>'other'],[1=>8],[2=>13],[4=>'unselected'],[5=>'other'],[6=>4],[9=>null],[10=>9999],
    [11=>'site_test'],[11=>'hosted_preview'],[11=>'staging_test'],[12=>1],[13=>1],[14=>1],[15=>'revoked'],[8=>($until+86401)*1000]] as $change)$play($mid,$change);
$play($until);$play($start-1);
album_check(!sw_ops_album_trends($db,$row,$until),'Tests, previews, other grants, incomplete and out-of-window plays do not reach the threshold');
$play($until-1);
$trends=sw_ops_album_trends($db,$row,$until);
album_check(count($trends)===1&&$trends[0]['prior']===5&&$trends[0]['current']===15,'Equal UTC periods meet the inclusive five plus ten play boundary');
foreach([['site_id'=>'other'],['site_revision'=>8],['workspace_id'=>13],['scopes'=>'vinyl'],['access_state'=>'pending'],['approved'=>$start+1]] as $other)
    album_check(!sw_ops_album_trends($db,$other+$row,$until),'Consent and scope guard '.array_key_first($other));
$snap=['metrics'=>[],'run_source'=>'worker','pending'=>0,'incomplete'=>[]];
$control=[];$body=['through'=>$now,'events'=>[],'seq'=>6];
sw_ops_record($db,$row,$body,$snap,$control,$now,0);
$cases=sw_ops_current_cases($db,$row,$snap,$control,$now);
$trend=reset($cases);
album_check(count($cases)===1&&$trend['kind']==='album_trend'&&str_contains($trend['summary'],'Public release')
    &&str_contains($trend['summary'],'15 qualified public plays'),'Current authorized album resolves on read, independently of vinyl scope');
album_check(!str_contains(json_encode($control),'Public release')&&!str_contains(json_encode($control),'selected'),
    'No title, raw session or recording is persisted in the control state');
foreach([['albums','visibility',"'private'"],['tracks','is_published',0],['artist_catalog_tracks_v181','visibility',"'members'"],
    ['music_provider_selections_v1','selected_ms',$now*1000],['music_recordings_v1','revision',6],
    ['music_provider_publish_grants_v1','enabled',0],['music_provider_publish_grants_v1','updated_ms',$now*1000],
    ['artist_catalog_albums_v181','title',"'Unsynced'"],['music_provider_catalog_map_v1','native_revision',"'bad'"]] as [$table,$column,$value]){
    $db->beginTransaction();$db->exec("UPDATE $table SET $column=$value");
    album_check(!sw_ops_current_cases($db,$row,$snap,$control,$now),"Read-time withdrawal check $table.$column");
    $db->rollBack();
}
$db->beginTransaction();
$db->exec("UPDATE artist_catalog_albums_v181 SET release_date='".gmdate('Y-m-d',$mid)."'");
$changed=$db->query('SELECT * FROM artist_catalog_albums_v181')->fetch(PDO::FETCH_ASSOC);
$db->prepare("UPDATE music_provider_catalog_map_v1 SET native_revision=?")->execute([music_publish_native_stamp($changed)]);
album_check(!sw_ops_album_trends($db,$row,$until),'Recent albums are excluded even when the mapping and counts match');
$db->rollBack();
$safe=$row;$safe['snapshot']=json_encode($snap);
sw_ops_restrict($db,$safe,$control,[]);
album_check(!isset($control['trend'])&&!$control['cases'],'Removing music permission purges cached comparisons');

$vinyl=['scopes'=>'music,vinyl']+$row;
$group=['ref'=>$ref,'label'=>'Sender title','album_source'=>$source,'open'=>20,'paid'=>3,'blocked'=>0];
$demand=['metrics'=>['vinyl_threshold'=>20],'releases'=>[$group]];
$initial=sw_ops_cases($vinyl,$demand,[]);$key=array_key_first($initial);
$demand['releases'][0]['open']=21;
$next=sw_ops_cases($vinyl,$demand,$initial);
album_check($initial[$key]['intent']===$next[$key]['intent']&&$initial[$key]['revision']!==$next[$key]['revision']
    &&str_contains($next[$key]['question'],'capacity and target date'),'Incremented demand retains the same capacity decision');
$mapped=sw_ops_current_cases($db,$vinyl,$demand,['cases'=>$next],$now);
album_check($mapped[$key]['intent']!==$next[$key]['intent'],'Binding the corresponding album is a material decision change');
$demand['metrics']['vinyl_threshold']=18;
$threshold=sw_ops_cases($vinyl,$demand,$next);
album_check($threshold[$key]['intent']!==$next[$key]['intent'],'Changing the artist threshold invalidates the old decision');
$demand['releases'][0]['blocked']=1;
$demand['releases'][0]['block_set']=hash('sha256','first');
$held=sw_ops_cases($vinyl,$demand,$threshold);
$blocked=array_key_first(array_diff_key($held,$next));
$demand['releases'][0]['block_set']=hash('sha256','replacement');
$replaced=sw_ops_cases($vinyl,$demand,$held);
album_check($held[$key]['hold_question']&&$held[$key]['intent']!==$threshold[$key]['intent']
    &&$held[$blocked]['episode']!==$replaced[$blocked]['episode'],'Same-count replacement renews the pressing hold and defers demand questions');
album_check(sw_ops_cases($vinyl,$demand,$replaced)===$replaced,'Identical evidence is idempotent');
$partial=$demand;$partial['incomplete']=['vinyl'];$partial['metrics']['requests_verified']=1;
$pending=sw_ops_cases($vinyl,$partial,$replaced);
album_check($pending[$blocked]['uncertain']&&$pending[$key]['hold_question']&&!isset($pending[$key]['question'])
    &&$pending[$key]['provisional']&&str_contains($pending[$key]['summary'],'unverified'),'Only direct demand remains visible during archive reconciliation');
$partial['pending']=1;$partial['pending_by_scope']=['vinyl'=>1];
album_check(!sw_ops_cases($vinyl,$partial,[]),'Pending vinyl events cannot be treated as confirmed requests');

$raw=['stream_attempts'=>7,'stream_mature'=>5,'stream_missing'=>1,'stream_progress'=>8];
$missing=sw_ops_cases($row,['metrics'=>$raw],[]);
$mkey=array_key_first($missing);
album_check(count($missing)===1&&$missing[$mkey]['kind']==='playback_evidence','One of five mature attempts missing opens a measurement case only');
album_check(sw_ops_cases($row,['metrics'=>[]],$missing)[$mkey]['uncertain'],'Expired samples cannot prove recovery');
$raw['stream_missing']=0;
album_check(sw_ops_cases($row,['metrics'=>$raw],$missing)[$mkey]['uncertain'],'A changed denominator without fresh confirmed starts is not a recovery');
$raw['stream_progress']++;
album_check(sw_ops_cases($row,['metrics'=>$raw],$missing)[$mkey]['state']==='resolved','Fresh confirmed outcomes resolve a missing-evidence case');

$groups=[];
for($i=0;$i<65;$i++)$groups[]=['open'=>100-$i,'blocked'=>0,'paid'=>0,'ref'=>hash('sha256','pressing-'.$i)];
$set=hash('sha256',music_provider_v1_json($groups));
$inventory=[];
for($n=0;$n<4;$n++){
    $page=array_slice($groups,0,16);
    for($i=0;$i<16;$i++)$page[]=$groups[16+(($n*16+$i)%49)];
    $wire=['releases'=>$page,'release_set'=>$set,'metrics'=>['releases_omitted'=>33,'vinyl_threshold'=>20],'ops_version'=>2,'run_source'=>'worker'];
    $new=sw_ops_inventory($inventory,sw_ops_v2_fields($wire,['vinyl'])+$wire);
    $inventory=json_decode(music_provider_v1_json($inventory),true);
    album_check(count($new['releases'])===min(65,32+$n*16)&&($new['metrics']['releases_omitted']===0)===($n===3),
        'Correctly acknowledge rotation page '.($n+1));
}
album_check(count(sw_ops_cases($vinyl,$new,[]))===65,'All releases become eligible after full coverage');
$wire['release_set']=hash('sha256','changed');
album_check(count(sw_ops_inventory($inventory,$wire)['releases'])===32,'Changing the inventory cannot merge across snapshots');
foreach([['release_set'=>'bad'],['metrics'=>['stream_missing'=>9,'stream_mature'=>5,'stream_attempts'=>7,'releases_omitted'=>33]],
    ['releases'=>[['block_set'=>hash('sha256','x')]+$group,...array_slice($page,1)]]] as $override){
    try{sw_ops_v2_fields($override+$wire,['music','vinyl']);throw new RuntimeException('Malformed evidence accepted');}
    catch(MusicProviderV1Exception $e){album_check($e->httpStatus===422,'Malformed proof rejected');}
}
echo "STONEWARD_ALBUM_EVIDENCE_V1=PASS\n";
