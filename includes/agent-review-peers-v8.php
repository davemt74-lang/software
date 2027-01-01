<?php
declare(strict_types=1);

require_once __DIR__.'/agent-review-domains-v8.php';

/** A request is local to one authorized assessment, never another dispatch.
 * The parent has already selected these reports under its owner, agent, Chat
 * and policy. The commit rechecks the same sources, reports, rules and roles.
 */
const VP3_PEER_SECONDS_V8=55;
const VP3_PEER_LIMIT_V8=2;
const VP3_PEER_CONFLICTS_V8=['venue_conflict','deadline_conflict','venue_and_deadline_conflict','different_build','separate_revisions','measured_failure'];
const VP3_PEER_OUTCOMES_V8=['solo','missing','unneeded','late','denied','cycle','budget','shared','changed','qualified','dissent','unverified'];

function vp3_review_bound_sources_v8(array $sent,array $current):array
{
    $out=[];
    foreach($sent as $row){
        $ref=$row['ref']??null;
        if(is_string($ref)&&($current[$ref]['ref']??null)===$ref)$out[$ref]=$current[$ref];
    }
    return array_values($out);
}

/** Compare only a complete passage short enough to be recovered from the
 * native research receipt. Do not expose selected text or its URL to the model.
 */
function vp3_peer_excerpt_key_v12(mixed $url,mixed $text):?string
{
    if(!is_string($url)||!is_string($text)||mb_strlen($text)<12||mb_strlen($text)>220
        ||!filter_var($url,FILTER_VALIDATE_URL)||!str_starts_with($url,'https://')
        ||parse_url($url,PHP_URL_USER)!==null||parse_url($url,PHP_URL_PASS)!==null)return null;
    return vp3_role_hash_v3(['exact_excerpt_v12',$url,$text]);
}

/** A matching, independently read excerpt establishes only the quoted words,
 * never a document revision, publication date or correctness of a private note.
 * Each result can carry four facts. Match one exact selection per result.
 */
function vp3_peer_excerpts_v12(array &$items,int $now):void
{
    $notes=[];
    foreach($items as $ref=>$item){
        if(($item['specialist']??'')==='annotation'&&($item['delivery_review']??false)===true
            &&in_array($item['source_kind']??'',['saved_browser','saved_note'],true)
            &&is_string($item['selection_key']??null)&&is_int($item['captured_epoch']??null)
            &&$item['captured_epoch']>0&&$item['captured_epoch']<=$now)$notes[$item['selection_key']][]=$ref;
    }
    if(!$notes)return;
    foreach($items as $ref=>$item){
        $artifact=$item['artifact']??[];
        if(($item['kind']??'')!=='specialist_result'||($item['specialist']??'')!=='research'
            ||($artifact['artifact_type']??'')!=='public_research_excerpts'||!is_array($artifact['facts']??null)
            ||!is_string($artifact['checked_at']??null)||!preg_match('/^specialist-result:[1-9][0-9]*$/D',$ref))continue;
        $checked=strtotime($artifact['checked_at']);
        if(!$checked||gmdate('Y-m-d\TH:i:s\Z',$checked)!==$artifact['checked_at']||$checked>$now||$checked<$now-1800)continue;
        foreach(array_slice($artifact['facts'],0,4) as $fact){
            $key=vp3_peer_excerpt_key_v12($fact['source_url']??null,$fact['quote']??null);
            foreach($notes[$key]??[] as $note){
                if($items[$note]['captured_epoch']>$checked)continue;
                $items[$ref]['document_ref']=$items[$note]['document_ref']=$key;
                $items[$ref]['exact_excerpt_match']=$items[$note]['exact_excerpt_match']=true;
            }
            if(isset($items[$ref]['exact_excerpt_match']))break;
        }
    }
}

function vp3_review_observations_v8(array $packet,?int $now=null):array
{
    $items=[];
    foreach($packet['evidence']??[] as $row){
        if(!is_array($row)||!is_string($row['ref']??null)||str_starts_with($row['ref'],'@report:'))continue;
        $items[$row['ref']]=$row;
    }
    foreach(array_values($packet['specialist_reports']??[]) as $i=>$report){
        if(!is_array($report)||($report['state']??null)!=='ready')continue;
        $parent=$report['source_ref']??null;
        if(is_string($parent)&&isset($items[$parent]['revision'])){
            $report['canonical_source_revision']=$items[$parent]['canonical_source_revision']??$items[$parent]['revision'];
        }
        if(($report['source_kind']??'')==='production_capture'&&($report['specialist']??'')==='production'
            &&isset($report['shot_key']))$report['request_ref']=$report['shot_key'];
        if(($report['specialist']??'')==='commerce'&&($report['business_review']??false)===true
            &&in_array($report['source_kind']??'',['payment_review','fulfillment_terms','overdue_fulfillment','unverified_promise'],true)
            &&isset($report['case_key'],$report['source_revision'])){
            $report['order_ref']=$report['case_key'];
            $report['order_revision']=$report['source_revision'];
        }
        $items['@report:'.($i+1)]=$report;
    }
    foreach($packet['peer_proofs']??[] as $ref=>$proof){
        $primary=$proof['source'];
        if(!isset($items[$primary],$items[$ref])||$items[$ref]!==$proof['report']
            ||($items[$primary]['source_revision']??$items[$primary]['revision']??null)!==$proof['primary']
            ||$items[$ref]['expires_epoch']<=($now??time()))continue;
        $items[$primary]+=$proof['left'];
        $items[$ref]+=$proof['right'];
    }
    vp3_peer_excerpts_v12($items,$now??time());
    // Join an actual dated passage and transcript segment only at the revisions
    // compared by the native reader. This cannot be supplied in the model reply.
    foreach($packet['evidence_disagreements']??[] as $review){
        $a=$review['written']['ref']??null;$b=$review['spoken']['ref']??null;
        if(!isset($items[$a],$items[$b])||empty($review['differences'])
            ||($review['state']??null)!=='possible_conflict'
            ||($items[$a]['revision']??null)!==$review['written']['revision']
            ||($items[$b]['revision']??null)!==$review['spoken']['revision'])continue;
        $fields=$review['differences'];
        if(!is_array($fields)||(!isset($fields['room'])&&!isset($fields['deadline'])))continue;
        $reason=isset($fields['room'],$fields['deadline'])?'venue_and_deadline_conflict'
            :(isset($fields['room'])?'venue_conflict':'deadline_conflict');
        $items[$a]['disputed'][$b]=$items[$b]['disputed'][$a]=$reason;
    }
    return $items;
}

function vp3_review_accessible_v8(array $packet,string $role):bool
{
    $entry=$packet['specialists'][$role]??null;
    return is_array($entry)&&isset($packet['review_contract']['roles'][$role])
        &&($entry['review_access']['review']??null)===($role==='ob1'?'coordinator':'eligible');
}

/** The same record in two projections is one origin, even with two role labels.
 * Unbound summaries and source counts never earn a second vote.
 */
function vp3_peer_origins_v8(string $ref,array $source):array
{
    $revision=$source['canonical_source_revision']??$source['source_revision']??$source['revision']??null;
    if(!is_string($revision)||!preg_match('/^[a-f0-9]{64}$/D',$revision))return [];
    $out=['revision/'.$revision];
    if(is_string($source['material']['key']??null)&&$source['material']['key']!=='')$out[]='ref/'.$source['material']['key'];
    foreach(['revision','source_revision'] as $k){
        if(is_string($source[$k]??null)&&preg_match('/^[a-f0-9]{64}$/D',$source[$k]))$out[]='revision/'.$source[$k];
    }
    if(!str_starts_with($ref,'@report:'))$out[]='ref/'.$ref;
    foreach(['canonical_ref','parent_source','source_ref'] as $key)
        if(is_string($source[$key]??null)&&$source[$key]!=='')$out[]='ref/'.$source[$key];
    foreach(['case_ref','shot_key','case_key'] as $key)
        if(is_string($source[$key]??null)&&$source[$key]!=='')$out[]=$key.'/'.$source[$key];
    return $out;
}

/** Evaluate simultaneous replies against the immutable solo results. A reply
 * can require more verification. It cannot lift a hold or create a new job.
 */
function vp3_peer_reviews_v8(array $checks,array $packet,int $started,int $now):array
{
    $items=vp3_review_observations_v8($packet,$now);
    $solo=[];
    foreach($checks as $id=>$row){
        if(!isset(VP3_REVIEW_DOMAINS_V8[$id])||!vp3_review_accessible_v8($packet,$id))continue;
        $ref=$row['source'];
        $source=$items[$ref]??null;
        if($ref!==null){
            if(!$source)continue;
            if(str_starts_with($ref,'@report:')){
                $owner=vp3_role_report_id_v3($source);
                if(($id!=='ob1'&&$owner!==$id)||!vp3_review_accessible_v8($packet,$owner))continue;
            }elseif($id!=='ob1'){
                if(!in_array($ref,$packet['specialists'][$id]['current_sources']??[],true))continue;
            }else{
                $owner=vp3_initiative_source_specialist_v1($source);
                if($owner!==null&&$owner!=='ob1'&&!vp3_review_accessible_v8($packet,$owner))continue;
            }
        }
        $solo[$id]=vp3_review_depth_v8($id,$row,$source,$now);
    }
    $private=['fitness'=>true];
    foreach($solo as $id=>$entry){
        $item=$items[$entry['source']]??[];
        if(($item['specialist']??null)==='fitness'||in_array($item['source_kind']??null,['workout_summary','nutrition_summary'],true))$private[$id]=true;
    }
    foreach($solo as $id=>$entry){
        if(isset($private[$id])||isset($private[$entry['peer']]))$solo[$id]['peer']=null;
    }
    $result=$solo;
    $budget=VP3_PEER_LIMIT_V8;
    // Each role supplies only one independently sourced solo observation in
    // this contract. Reuse needs another current, case-specific origin.
    $credited=[];
    $requests=array_keys($solo);
    $relations=[];
    foreach($solo as $id=>$entry){
        $peer=$entry['peer'];$ref=$entry['source'];$other=$solo[$peer]['source']??null;
        $relations[$id]=$ref!==null&&$other!==null
            ?vp3_peer_relation_v8($id,$peer,$items[$ref],$items[$other]):'unlinked';
    }
    // Reserve room for dissent before supporting evidence, including contradictions
    // that appear only when comparing two individually consistent observations.
    $rank=static function(string $id)use($solo,$relations):int{
        $peer=$solo[$id]['peer'];
        if(isset($solo[$peer])&&($solo[$peer]['inspection']['gap']==='conflict'
            ||$solo[$id]['inspection']['gap']==='conflict'
            ||in_array($relations[$id],VP3_PEER_CONFLICTS_V8,true)))return 0;
        return in_array($solo[$id]['basis'],['deadline','obligation','missing','conflict'],true)?1:2;
    };
    usort($requests,static fn($a,$b)=>$rank($a)<=>$rank($b)?:strcmp($a,$b));
    foreach($requests as $id){
        $request=$solo[$id];$peer=$request['peer'];$row=&$result[$id];
        if($peer!==null)$row['requested_advisor']=$peer;
        $row['peer']=null;
        $row['comparison']=['solo'=>$request['next'],'outcome'=>'solo','deadline'=>$started+VP3_PEER_SECONDS_V8];
        if($peer===null)continue;
        $reply=$solo[$peer]??null;
        $visited=[$id=>true];$node=$peer;$cycle=false;
        while($node!==null){
            if(isset($visited[$node])){$cycle=true;break;}
            $visited[$node]=true;
            $node=$solo[$node]['peer']??null;
        }
        $ref=$request['source'];$other=$reply['source']??null;
        $left=$ref!==null?vp3_peer_origins_v8($ref,$items[$ref]):[];
        $right=$other!==null?vp3_peer_origins_v8($other,$items[$other]):[];
        $relation=$relations[$id];
        $outcome=match(true){
            $cycle=>'cycle',
            !vp3_review_accessible_v8($packet,$peer)=>'denied',
            $now<$started||$now>$started+VP3_PEER_SECONDS_V8=>'late',
            $request['basis']==='unchanged'||$request['basis']==='no_evidence'=>'unneeded',
            (!$reply||$other===null)&&$ref!==null&&vp3_peer_insufficient_v12($id,$peer,$items[$ref],[])=>'unverified',
            !$reply||$other===null=>'missing',
            in_array('withdrawn',[$request['inspection']['gap'],$reply['inspection']['gap']],true)=>'denied',
            !$left||!$right=>'unverified',
            (bool)array_intersect($left,$right)||(bool)array_intersect_key($credited,array_flip($right))=>'shared',
            $relation==='unlinked'&&vp3_peer_insufficient_v12($id,$peer,$items[$ref],$items[$other])=>'unverified',
            $relation==='unlinked'||$reply['basis']==='unchanged'=>'unneeded',
            $reply['basis']==='no_evidence'=>'unverified',
            $budget<1=>'budget',
            in_array($relation,VP3_PEER_CONFLICTS_V8,true)=>'dissent',
            $reply['inspection']['gap']==='conflict'||$request['inspection']['gap']==='conflict'=>'dissent',
            in_array($relation,['setup_margin','replacement_choice','verify_resolution'],true)=>'changed',
            in_array($reply['inspection']['gap'],['incomplete','missing','unconfirmed','stop'],true)
                ||in_array($reply['next'],['verify','hold'],true)=>'changed',
            default=>'qualified',
        };
        $row['comparison']['outcome']=$outcome;
        if(!in_array($outcome,['dissent','changed','qualified'],true))continue;
        --$budget;
        $credited+=array_fill_keys($right,true);
        $row['comparison']['effect']=$relation;
        if(in_array($relation,['measured_pass','measured_failure'],true)){
            $row['comparison']['measurement']=vp3_peer_measurement_v13($items[$other]['measurement'],$items[$ref]);
        }
        // Preserve a trace of the two versions without exposing their identifiers.
        $row['comparison']['origins']=[vp3_role_hash_v3($left),vp3_role_hash_v3($right)];
        $row['peer']=$peer;
        $row['inspection']['observations']=2;
        if($outcome==='qualified')continue;
        if($row['alternative']==='none')$row['alternative']='verify';
        $row['depth']='verify';
        if($row['next']!=='hold')$row['next']='verify';
        $row['inspection']['gap']=$outcome==='dissent'?'conflict':'peer_check';
        $row['inspection']['recheck']=min($row['inspection']['recheck'],$now+60);
        if($row['next']===$row['comparison']['solo']&&$outcome==='changed')$row['comparison']['outcome']='qualified';
    }
    unset($row);
    return $result;
}

/** Keep fixed evidence codes, spend, timing and one authority-bound advisor.
 * Source text, raw IDs, preferences and externally proposed scores are excluded.
 */
function vp3_review_detail_safe_v8(string $id,array $record):?array
{
    $i=$record['inspection']??null;$c=$record['comparison']??null;
    if(!is_array($i)||!is_array($c)||!isset(VP3_REVIEW_DOMAINS_V8[$id])
        ||($i['fact']??null)!==VP3_REVIEW_DOMAINS_V8[$id][0]
        ||!in_array($i['gap']??null,['none','unbound','withdrawn','incomplete','conflict','stop','missing','unconfirmed','peer_check'],true)
        ||!in_array($i['observations']??null,[0,1,2],true)
        ||!is_int($i['reviewed']??null)||$i['reviewed']<1||!is_int($i['recheck']??null)
        ||$i['recheck']<=$i['reviewed']||$i['recheck']>$i['reviewed']+300
        ||!in_array($c['outcome']??null,VP3_PEER_OUTCOMES_V8,true)
        ||!in_array($c['solo']??null,VP3_ROLE_REVIEW_CODES_V8['next'],true)
        ||!is_int($c['deadline']??null)||$c['deadline']<1)return null;
    $accepted=in_array($c['outcome'],['dissent','changed','qualified'],true);
    if($accepted!==($record['peer_input']??false)||$accepted!==($i['observations']===2))return null;
    $clean=['inspection'=>array_intersect_key($i,array_flip(['fact','gap','observations','reviewed','recheck'])),
        'comparison'=>array_intersect_key($c,array_flip(['solo','outcome','deadline']))];
    if($accepted){
        $peer=$c['advisor']??null;
        if(!is_string($peer)||$peer===$id||!isset(VP3_REVIEW_DOMAINS_V8[$peer])
            ||!is_string($c['authority']??null)||!preg_match('/^[a-f0-9]{64}$/D',$c['authority']))return null;
        if(!in_array($c['effect']??null,[...VP3_PEER_CONFLICTS_V8,'setup_margin','same_build','replacement_choice',
            'verify_resolution','original_passage','same_excerpt','measured_pass','related'],true))return null;
        if(in_array($c['effect'],['measured_pass','measured_failure'],true)){
            $measure=vp3_peer_measurement_v13($c['measurement']??null);
            if(!$measure||$id!=='hardware'||$peer!=='video'
                ||($measure['result']==='fail')!==($c['effect']==='measured_failure'))return null;
            $clean['comparison']['measurement']=$measure;
        }
        $origins=$c['origins']??null;
        if(!is_array($origins)||!array_is_list($origins)||count($origins)!==2||$origins[0]===$origins[1])return null;
        foreach($origins as $value)if(!is_string($value)||!preg_match('/^[a-f0-9]{64}$/D',$value))return null;
        if(is_string($c['link']??null)&&preg_match('/^[a-f0-9]{24}$/D',$c['link']))$clean['comparison']['link']=$c['link'];
        $clean['comparison']+=['advisor'=>$peer,'authority'=>$c['authority'],'effect'=>$c['effect'],'origins'=>$origins];
    }
    return $clean;
}

/** Distinguish a request for a specific comparison whose proof is incomplete
 * from two unrelated observations. Never count either as a second vote. */
const VP3_PEER_ANCHORS_V12=[
    'planning/location'=>'occurrence_id','transcripts/gmail'=>'event_ref','coding/github'=>'pull_request',
    'production/operator'=>'request_ref','commerce/canvas'=>'order_ref','annotation/research'=>'document_ref',
    'hardware/video'=>'device_ref',
];

function vp3_peer_insufficient_v12(string $owner,string $advisor,array $a,array $b):bool
{
    $anchor=VP3_PEER_ANCHORS_V12[$owner.'/'.$advisor]??VP3_PEER_ANCHORS_V12[$advisor.'/'.$owner]??null;
    if(!$anchor)return false;
    foreach([$anchor,'event_date','order_revision','document_revision','range_ref','repository'] as $key){
        if(isset($a[$key],$b[$key])&&$a[$key]!==$b[$key])return false;
    }
    return isset($a[$anchor],$b[$anchor])||isset($a['source_kind'])||isset($b['source_kind'])||isset($a['kind'])||isset($b['kind']);
}

/** A shared reference establishes relevance, not agreement. Only server-read
 * identifiers and actual measurement fields can justify a more specific check.
 * No model claim can close an order, change a date, call anyone or update a watch.
 */
function vp3_peer_relation_v8(string $owner,string $advisor,array $a,array $b):string
{
    $same=static fn(string $key):bool=>isset($a[$key],$b[$key])&&$a[$key]===$b[$key]
        &&(is_int($a[$key])?$a[$key]>0:is_string($a[$key])&&trim($a[$key])!=='');
    $pair=$owner.'/'.$advisor;
    if(isset($a['ref'],$b['ref'])){
        $reason=$a['disputed'][$b['ref']]??null;
        if(in_array($reason,VP3_PEER_CONFLICTS_V8,true)&&($b['disputed'][$a['ref']]??null)===$reason)return $reason;
    }
    $valid=static fn($value)=>is_int($value)?$value>0:is_string($value)&&trim($value)!=='';
    $reverse=VP3_PEER_ANCHORS_V12[$advisor.'/'.$owner]??null;
    // A reversed query cannot turn a failed exact check into generic support.
    if($reverse&&isset($a[$reverse],$b[$reverse]))return 'unlinked';
    $anchor=VP3_PEER_ANCHORS_V12[$pair]??null;
    if($anchor&&isset($a[$anchor],$b[$anchor])){
        if(!$same($anchor))return 'unlinked';
        if($pair==='planning/location'){
            if(($b['consent_active']??null)!==true||($b['delayed_fix']??null)!==false
                ||($b['uses_live_fix']??null)!==true||($b['accuracy']??null)!=='within_saved_zone' ||!is_int($b['delay_minutes']??null)||$b['delay_minutes']<0
                ||!is_int($a['setup_margin_minutes']??null)||$a['setup_margin_minutes']<0)return 'unlinked';
            return $b['delay_minutes']>$a['setup_margin_minutes']?'setup_margin':'related';
        }
        if($pair==='transcripts/gmail'){
            $date=$a['event_date']??null;
            if(!$same('event_date')||!is_string($date)||!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D',$date,$m)
                ||!checkdate((int)$m[2],(int)$m[3],(int)$m[1])||($a['conditional']??null)!==true
                ||($b['latest_turn']??null)!==true||!$valid($a['room']??null)||!$valid($b['room']??null))return 'unlinked';
            return $same('room')?'related':'venue_conflict';
        }
        if($pair==='coding/github'){
            if(!$same('repository')||($b['source_kind']??null)!=='watched_pull_request'||!$valid($b['head']??null))return 'unlinked';
            if(($a['source_kind']??null)==='pinned_repair'&&$valid($a['pinned_revision']??null)){
                if(!$valid($a['base']??null)||!$valid($b['base']??null))return 'unlinked';
                if($a['pinned_revision']!==$b['head']||!$same('base'))return 'different_build';
                if(array_key_exists('job',$a)||array_key_exists('job',$b)){
                    if(!$valid($a['job']??null)||!$valid($b['job']??null))return 'unlinked';
                    if(!$same('job'))return 'different_build';
                }
                return 'related';
            }
            if(($a['reproduced']??null)!==true||!$valid($a['tested_revision']??null))return 'unlinked';
            if($a['tested_revision']!==$b['head'])return 'different_build';
            foreach(['base','job'] as $key)if(!$valid($a[$key]??null)||!$valid($b[$key]??null))return 'unlinked';
            return $same('base')&&$same('job')?'same_build':'different_build';
        }
        if($pair==='production/operator')return ($a['capture_state']??'')==='unassigned'
            &&($b['callback_verified']??null)===true&&($b['replacement_offered']??null)===true?'replacement_choice':'unlinked';
        if($pair==='commerce/canvas')return $same('order_revision')&&($b['resolution_verified']??false)===true?'verify_resolution':'unlinked';
        if($pair==='annotation/research'){
            // Exact text cannot override a known edition change or a moved range.
            foreach(['document_revision','edition','range_ref'] as $field)
                if((isset($a[$field])||isset($b[$field]))&&!$same($field))return 'unlinked';
            if(($a['exact_excerpt_match']??false)===true&&($b['exact_excerpt_match']??false)===true)return 'same_excerpt';
            return $same('document_revision')&&$same('range_ref')&&($b['original_verified']??false)===true?'original_passage':'unlinked';
        }
        if($pair==='hardware/video'&&$same('device_revision')&&($a['simulated']??false)===true
            &&($b['physical']??false)===true&&vp3_peer_measurement_v13($b['measurement']??null,$a))
            return $b['measurement']['result']==='fail'?'measured_failure':'measured_pass';
        if($pair==='hardware/video'&&($a['simulated']??false)===true&&($b['physical']??false)===true
            &&$valid($a['device_revision']??null)&&$valid($b['device_revision']??null)
            &&$a['device_revision']!==$b['device_revision'])return 'separate_revisions';
        return 'unlinked';
    }
    if(($anchor||$reverse)&&(isset($a['source_kind'])||isset($b['source_kind'])))return 'unlinked';
    // Two native commercial observations can refer to the same offer without
    // being two purchases. A placement or a publication supplies context only.
    if($same('offer_key')&&!empty($a['business_review'])&&!empty($b['business_review']))return 'related';
    if($same('site_ref')&&$same('location_ref')&&$same('source_kind'))return 'related';
    foreach(['event_date','order_revision','document_revision','occurrence_id','device_revision'] as $key){
        if(isset($a[$key],$b[$key])&&!$same($key))return 'unlinked';
    }
    foreach(['event_ref','order_ref','request_ref','occasion_ref','document_ref','occurrence_id'] as $key)
        if($same($key))return 'related';
    if($same('project_ref')&&$same('decision_ref'))return 'related';
    return 'unlinked';
}

/** The device key is an owner-scoped opaque digest. No equipment label,
 * video frame, customer data or unbounded producer text reaches diagnostics. */
function vp3_peer_measurement_v13(mixed $record,?array $lab=null):?array
{
    if(!is_array($record)||!is_string($record['device']??null)||!preg_match('/^[a-f0-9]{64}$/D',$record['device'])
        ||!is_int($record['revision']??null)||$record['revision']<1
        ||!in_array($record['method']??null,['bench','multimeter','logic_analyzer','oscilloscope','power_meter','load_test'],true)
        ||!in_array($record['result']??null,['pass','fail'],true))return null;
    if($lab!==null&&(($lab['device_ref']??null)!==$record['device']||($lab['device_revision']??null)!==$record['revision']))return null;
    return array_intersect_key($record,array_flip(['device','revision','method','result']));
}
