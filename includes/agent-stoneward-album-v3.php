<?php
declare(strict_types=1);

/** Optional results for a single release. No public search, rendering, calendar
 * write, publication or contact. Each candidate is scoped again at use time. */
const VP3_ALBUM_LATER_V3=['research','image-generator','planning'];

function vp3_album_proof_v3(string $key,array $case,string $id):string {
    $version=isset($case['evidence'][$id])
        ?[$case['episode']??'',$case['evidence'][$id]]:$case['revision'];
    if($id==='research'&&isset($case['research_request'])&&!isset($case['evidence'][$id]))
        $version=[$case['episode']??'',$case['research_request']];
    return vp3_role_hash_v3([$key,$case['state'],$version]);
}

function vp3_album_verified_v3(array $case,array $completed,string $id):bool {
    if(!isset($case['evidence'][$id]))return false;
    $route=$id==='media'?$case['key']:vp3_role_hash_v3([$case['key'],$id]);
    return isset($completed[$id][vp3_album_proof_v3($route,$case,$id)]);
}

function vp3_album_completed_v3(array $state,int $now):array {
    $proof=[];
    // The exchange history is a diagnostic ring. An independently verified
    // receipt is current for one day under the same role authorities only.
    foreach($state['site_seen']??[] as $entry){
        $peer=$entry['peer'];$when=(int)($entry['verified_at']??0);
        if(!$when||$when<=$now-86400||$when>$now||!isset($state['roles']['connected-sites'],$state['roles'][$peer]))continue;
        $fence=vp3_role_hash_v3([$state['roles']['connected-sites']['authority'],$state['roles'][$peer]['authority']]);
        if($entry['fence']===$fence)$proof[$peer][$entry['proof']]=true;
    }
    foreach($state['exchanges']??[] as $x){
        if(!isset($x['site_proof'])||$x['from']!=='ob1'||$x['completed']<=$now-86400||$x['completed']>$now
            ||!in_array($x['outcome'],['changed','unchanged'],true))continue;
        // Only migrate older receipts if their dispatch still exists.
        if(isset($x['site_key'])&&array_key_exists('site_seen',$state)
            &&($state['site_seen'][$x['site_key']]['proof']??null)!==$x['site_proof'])continue;
        $proof[$x['to']][$x['site_proof']]=true;
    }
    return $proof;
}

/** A dated public lead must be present in a current verified excerpt for this
 * exact title. Never repurpose a related artist, search result, or model draft. */
function vp3_album_opportunity_v3(array $fact,string $title,int $now,?string $artist=null):?array {
    $quote=$fact['quote']??'';$url=$fact['source_url']??'';
    // Production cases use the exact current artist identity as well as
    // the release. An ambiguous workspace cannot establish a public lead.
    if($artist!==null){
        if($artist===''||mb_strtolower($artist)===mb_strtolower($title))return null;
        $text=preg_replace('/(?<![\pL\pN])'.preg_quote($title,'/').'(?![\pL\pN])/iu',' ',$quote);
        if(!preg_match('/(?<![\pL\pN])'.preg_quote($artist,'/').'(?![\pL\pN])/iu',$text??''))return null;
    }
    $host=parse_url($url,PHP_URL_HOST);
    if(!is_string($host)||!preg_match('/^[a-z0-9.-]{1,90}$/iD',$host)||!str_starts_with($url,'https://')
        ||mb_strlen($title)<4||!preg_match('/(?<![\pL\pN])'.preg_quote($title,'/').'(?![\pL\pN])/iu',$quote)
        ||!preg_match('/\b(submissions open|showcase|festival|playlist submissions|listening party)\b/i',$quote,$type)
        ||preg_match('/\b(closed|cancelled|canceled|postponed|withdrawn|not|no|expired)\b/i',$quote)
        ||preg_match_all('/\b(\d{4}-\d{2}-\d{2})\b/',$quote,$m)!==1)return null;
    $date=$m[1][0];$at=strtotime($date.' UTC');
    if(!$at||gmdate('Y-m-d',$at)!==$date||$at<=$now||$at>$now+90*86400)return null;
    return ['note'=>'Public lead · '.strtolower($type[1]).' on '.$date.' ('.$host.'). Verify eligibility.',
        'terms'=>[$host,$date,$type[1]],'revision'=>vp3_role_hash_v3($fact)];
}

function vp3_album_public_facts_v3(PDO $db,array $live,array $policy,int $now):array {
    require_once __DIR__.'/agent-initiative-specialist-reports-v1.php';
    require_once __DIR__.'/agent-initiative-research-status-v1.php';
    require_once __DIR__.'/agent-initiative-research-artifact-v1.php';
    $owner=(int)$live['id'];$agent=vp3_initiative_binding_agent_v1($policy);
    $rows=vp3_initiative_research_status_candidates_v1($db,$owner,$agent,$policy,$now,1800,true);
    $facts=[];
    foreach(array_slice($rows,0,12) as $row){
        $goal=json_decode((string)$row['goal'],true);$ref=$goal['primary']??null;
        if(($goal['binding']??null)!==$policy||($goal['report']??null)!==true||$row['run_status']!=='completed'
            ||($goal['tool']??null)!=='topic.research'||!is_string($ref)||!vp3_public_research_source_ref_valid_v1('topic',$ref)
            ||!isset($goal['sources'][$ref]))continue;
        $sources=vp3_initiative_specialist_research_sources_v1($db,$live,$policy,[$ref],$now);
        if(($sources[$ref]['revision']??null)!==$goal['sources'][$ref]
            ||!vp3_initiative_research_status_completion_v1($db,$owner,$agent,$policy['conversation_id'],$row,$goal,$now,true))continue;
        $tool=json_decode((string)$row['result_json'],true)['initiative_tool_result'];
        $artifact=vp3_initiative_research_artifact_v1($tool);
        $at=strtotime($artifact['checked_at']??'');
        if(!$at||$at>$now||$at<=$now-86400)continue;
        foreach($artifact['facts'] as $fact)$facts[]=$fact+['checked'=>$at,'source'=>$goal['sources'][$ref]];
    }
    return $facts;
}

function vp3_album_slot_v3(int $now,array $busy):?array {
    require_once __DIR__.'/agent-operator-calendar-v1.php';
    // Check a 30-minute private review plus a setup and travel buffer either side.
    $tomorrow=intdiv($now,86400)*86400+86400;
    foreach([16,19,22,40,43,46] as $hour){
        $slot=$tomorrow+$hour*3600;
        if(!vp3_operator_calendar_slot_free_v1($slot-1800,5400,$busy))continue;
        return ['note'=>'Calendar free for a tentative 30-minute review '.gmdate('M j H:i',$slot).' UTC.',
            'terms'=>[$slot,1800],'revision'=>vp3_role_hash_v3([$slot,1800])];
    }
    return null;
}

function vp3_album_candidates_v3(array $case,array $inputs,int $now):array {
    if(!empty($case['album_hold']))return [];
    $out=[];
    foreach($inputs['research']??[] as $fact){
        if(isset($fact['checked'])&&($fact['checked']<=$now-86400||$fact['checked']>$now))continue;
        $opportunity=vp3_album_opportunity_v3($fact,$case['album_title']??'',$now,$case['album_artist']??null);
        if($opportunity){$out['research']=$opportunity;break;}
    }
    // Only the owner's private image-concept permission covers this brief.
    // It uses an original abstract motif and requests no artist assets or likeness.
    if(!empty($inputs['image-generator'])){
        $up=$case['rising_tracks']??count(array_filter($case['tracks'],static fn($r)=>$r[2]>$r[1]));
        if($up)$out['image-generator']=['note'=>'Private concept · '.$up.' rising bands on a plain field. No existing artwork or likeness.',
            'terms'=>['private_abstract',$up],'revision'=>vp3_role_hash_v3([$up,$inputs['image-generator']])];
    }
    if(($inputs['planning']['terms'][0]??0)>$now)$out['planning']=$inputs['planning'];
    return $out;
}

function vp3_album_project_v3(array &$case,array $completed,array $inputs,int $now):void {
    // Preserve owner choice identity across optional reviewer updates. A
    // materially different action, release, hold or episode is a new choice.
    $case['decision_intent']??=$case['intent'];
    $later=[];
    if(!empty($case['album_hold']))$case['hold_question']=true;
    if(vp3_album_verified_v3($case,$completed,'media')){
        $later=vp3_album_candidates_v3($case,$inputs,$now);
        if(empty($case['album_hold'])&&!empty($case['album_artist'])&&isset($inputs['research'])&&!isset($later['research'])){
            // Request one scoped private source check. An empty result cannot
            // authorize an external query or count as independent evidence.
            $case['research_request']=vp3_role_hash_v3(['check',$case['evidence']['media'],$case['album_artist']]);
        }
        foreach($later as $id=>$record)
            $case['evidence'][$id]=vp3_role_hash_v3([$case['evidence']['media'],$id,$record]);
    }
    $terms=[];$confirmed=[];
    foreach(array_keys($case['evidence']) as $id){
        if(!vp3_album_verified_v3($case,$completed,$id))continue;
        if(in_array($id,['marketing','commerce'],true)&&array_key_exists('album_claims',$case)){
            $fields=$id==='marketing'?['audience','association']:['store','vinyl','sales'];
            if(!array_intersect_key($case['album_claims'],array_flip($fields)))continue;
        }
        $confirmed[]=$id;
        if(isset($later[$id])){
            $case['summary'].=' '.$later[$id]['note'];
            $terms[$id]=$later[$id]['terms'];
        }
    }
    // Never turn a request into evidence or give authorisation to execute.
    $case['album_results']=$confirmed;
    if(!in_array('media',$confirmed,true)){
        // A settled source can support a factual track inquiry under Ask.
        // Withhold optional advice until the fresh specialist check arrives.
        $case['summary'].=' Waiting for a current Media check before proposing campaign work.';
    }elseif(!empty($case['album_hold'])){
        $case['summary'].=' Recheck the hold before proposing campaign work.';
    }else{
        $case['summary'].=isset($case['research_request'])?' Research still needs a matching dated source.':'';
        $case['summary'].=in_array('commerce',$confirmed,true)&&in_array('marketing',$confirmed,true)
            ?' Review the track gains first. A campaign brief needs a separate decision.'
            :' Review the track gains first. Wait for stronger commercial evidence before preparing a campaign.';
    }
    $case['revision']=vp3_role_hash_v3([$case['revision'],$case['evidence'],$confirmed,$case['research_request']??null]);
    $case['intent']=vp3_role_hash_v3([$case['intent'],$terms]);
}

/** Only the active private feed can request optional follow-ups. Failed optional
 * reads withdraw their own statements, keeping the primary comparison usable. */
function vp3_album_enrich_v3(PDO $db,array $user,int $agent,int $cid,array &$sites):void {
    $active=false;
    foreach($sites as $site)foreach(vp3_site_cases_v1($site) as $case)
        if(isset($case['evidence']['media']))$active=true;
    if(!$active)return;
    $now=time();$inputs=[];$completed=[];
    try{
        require_once __DIR__.'/agent-loop-v1.php';
        $policy=vp3_initiative_policy_v1($user,$agent);
        if(empty($policy['enabled'])||($policy['conversation_id']??null)!==$cid)return;
        [$live,$scope,$grants,$epochs]=vp3_loop_scope_v1($db,$user,$policy);
        $state=vp3_loop_load_v1($db,$scope,$epochs);
        $completed=vp3_album_completed_v3($state,$now);
        $needed=false;
        foreach($sites as $site)foreach(vp3_site_cases_v1($site) as $case)
            if(empty($case['album_hold'])&&vp3_album_verified_v3($case,$completed,'media'))$needed=true;
        if($needed){
            foreach(VP3_ALBUM_LATER_V3 as $id){
                if(!isset($epochs[$id]))continue;
                try{
                    if($id==='research')$inputs[$id]=vp3_album_public_facts_v3($db,$live,$policy,$now);
                    if($id==='image-generator'){
                        require_once __DIR__.'/agent-coordination-rules-v1.php';
                        $rules=vp3_coordination_rules_v1($db,$live,$agent);
                        if(($rules['rules']['media']['image_concept']??'')==='ask')
                            $inputs[$id]=[$epochs[$id],$rules['revision']??'',$rules['rules']['media']['image_concept']];
                    }
                    if($id==='planning'){
                        require_once __DIR__.'/agent-operator-calendar-v1.php';
                        if(!vp3_operator_calendar_ready_v1($db))continue;
                        $ranges=vp3_operator_calendar_conflicts_v1($db,['user'=>$live],$now,$now+259200);
                        $inputs[$id]=vp3_album_slot_v3($now,$ranges);
                    }
                }catch(Throwable){unset($inputs[$id]);}
            }
        }
    }catch(Throwable){$inputs=[];$completed=[];}
    foreach($sites as &$site){
        if(empty($site['cases']))continue;
        foreach($site['cases'] as &$case){
            if(isset($case['evidence']['media'],$case['tracks'],$case['intent']))
                vp3_album_project_v3($case,$completed,$inputs,$now);
        }
        unset($case);
    }
    unset($site);
}

/** Supplement each native inspection with a bounded, role-specific receipt.
 * Unsupported inputs never generate an assignment or count as a result. */
function vp3_album_review_v3(PDO $db,array $user,array $policy,string $id,array $claim,array &$result):void {
    if(!in_array($id,VP3_ALBUM_LATER_V3,true)||!in_array($result['coverage']??'',['ready','limited','unconfigured'],true)
        ||!schema_metadata_table_exists($db,'music_provider_ops_v1'))return;
    $agent=vp3_initiative_binding_agent_v1($policy);
    $scope=['agent_id'=>$agent,'conversation_id'=>$policy['conversation_id'],'user'=>$user];
    try{
        [, $reports]=vp3_site_case_page_v1($db,$scope,$id,['ready',[],0,[]]);
    }catch(Throwable){
        // An optional site adapter cannot invalidate unrelated native work.
        return;
    }
    if(!$reports)return;
    vp3_specialist_runtime_assert_v1($db,$user,$id,true,$claim['stamp']);
    $result['source_keys']=array_values(array_unique([...array_keys($reports),...($result['source_keys']??[])]));
    $result['source_page']??=0;
    $result['found']+=count($reports);
    if($result['coverage']==='unconfigured')$result['coverage']='limited';
    $result['evidence']=vp3_role_hash_v3([$result['evidence'],array_keys($reports)]);
}
