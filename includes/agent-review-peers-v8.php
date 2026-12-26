<?php
declare(strict_types=1);

require_once __DIR__.'/agent-review-domains-v8.php';

/** A request is local to one authorized assessment, never another dispatch.
 * The parent has already selected these reports under its owner, agent, Chat
 * and policy. The commit rechecks the same sources, reports, rules and roles.
 */
const VP3_PEER_SECONDS_V8=55;
const VP3_PEER_LIMIT_V8=2;
const VP3_PEER_CONFLICTS_V8=['venue_conflict','deadline_conflict','venue_and_deadline_conflict','different_build','separate_revisions'];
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

function vp3_review_observations_v8(array $packet):array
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
        $items['@report:'.($i+1)]=$report;
    }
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
    $items=vp3_review_observations_v8($packet);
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
    $result=$solo;
    $budget=VP3_PEER_LIMIT_V8;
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
            !$reply||$other===null=>'missing',
            in_array('withdrawn',[$request['inspection']['gap'],$reply['inspection']['gap']],true)=>'denied',
            !$left||!$right=>'unverified',
            (bool)array_intersect($left,$right)=>'shared',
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
        $row['comparison']['effect']=$relation;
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
            'verify_resolution','original_passage','related'],true))return null;
        $origins=$c['origins']??null;
        if(!is_array($origins)||!array_is_list($origins)||count($origins)!==2||$origins[0]===$origins[1])return null;
        foreach($origins as $value)if(!is_string($value)||!preg_match('/^[a-f0-9]{64}$/D',$value))return null;
        if(is_string($c['link']??null)&&preg_match('/^[a-f0-9]{24}$/D',$c['link']))$clean['comparison']['link']=$c['link'];
        $clean['comparison']+=['advisor'=>$peer,'authority'=>$c['authority'],'effect'=>$c['effect'],'origins'=>$origins];
    }
    return $clean;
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
    if($pair==='planning/location'){
        if(($b['consent_active']??null)!==true||($b['delayed_fix']??null)!==false)return 'unlinked';
        if($same('occurrence_id')&&is_int($b['delay_minutes']??null)&&$b['delay_minutes']>=0
            &&is_int($a['setup_margin_minutes']??null)&&$b['delay_minutes']>$a['setup_margin_minutes'])return 'setup_margin';
    }
    if($pair==='transcripts/gmail'&&$same('event_ref')){
        if(!$same('event_date')||empty($a['conditional'])||empty($b['latest_turn'])
            ||empty($a['room'])||empty($b['room']))return 'unlinked';
        return $a['room']!==$b['room']?'venue_conflict':'related';
    }
    if($pair==='coding/github'&&$same('pull_request')&&$same('repository')&&isset($b['head'],$a['tested_revision'])
        &&($b['source_kind']??null)==='watched_pull_request'&&!empty($a['reproduced'])){
        return $a['tested_revision']===$b['head']&&$same('base')&&$same('job')?'same_build':'different_build';
    }
    if($pair==='production/operator'&&$same('request_ref')&&($a['capture_state']??null)==='unassigned'
        &&!empty($b['callback_verified'])&&!empty($b['replacement_offered']))return 'replacement_choice';
    if($pair==='commerce/canvas'&&$same('order_ref')&&$same('order_revision')
        &&($b['resolution_verified']??false)===true)return 'verify_resolution';
    if($pair==='annotation/research'&&$same('document_ref')&&$same('document_revision')&&$same('range_ref')
        &&($b['original_verified']??false)===true)return 'original_passage';
    if($pair==='hardware/video'&&$same('device_ref')&&($a['simulated']??false)===true&&($b['physical']??false)===true
        &&isset($a['device_revision'],$b['device_revision'])&&$a['device_revision']!==$b['device_revision'])return 'separate_revisions';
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
