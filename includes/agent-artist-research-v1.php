<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-runtime-v1.php';

require_once __DIR__.'/cloud-mission-web-v1.php';
require_once __DIR__.'/agent-initiative-model-v1.php';
require_once __DIR__.'/agent-tool-receipts-v1.php';

require_once __DIR__.'/agent-public-research-plan-v1.php';

function vp3_artist_research_query_v1(array $plan,string $focus): string
{
    $artist='"'.str_replace('"','',$plan['artist']).'"';
    $local=$plan['location']!==''?' "'.str_replace('"','',$plan['location']).'"':'';
    return $artist.match($focus){
        'news'=>' latest music release news interview',
        'shows'=>' upcoming concerts tour dates'.$local,
        'merch'=>' official merchandise vinyl store',
        'videos'=>' official live performances music videos',
    };
}

function vp3_public_research_brief_labels_v1(): array
{
    return ['news'=>'News and releases','shows'=>'Upcoming shows','merch'=>'Merchandise','videos'=>'Performance videos','topic'=>'Public findings'];
}

function vp3_public_research_brief_steps_v1(array $sections): array
{
    $labels=['news'=>'Read the release or news details at the source.',
        'shows'=>'Check current dates, venue and ticket availability at the source.',
        'merch'=>'Check the seller, current stock and price before buying.',
        'videos'=>'Open the source to review the performance or video.',
        'topic'=>'Review the source details and confirm anything time-sensitive.'];
    $steps=[];
    foreach($sections as $section)if($section['source_ids'])$steps[]=['label'=>$labels[$section['key']],'source'=>$section['source_ids'][0]];
    return $steps;
}

/** A brief remains a source-bound view of the same immutable draft. It adds no
 * unsupported model claims, current-price promises or hidden action authority. */
function vp3_public_research_brief_v1(array $plan,string $checkedAt,array $groups,array $attempts,array $sources,array $findings): array
{
    $kind=array_key_exists('topic',$plan)?'topic':'artist';$focus=$kind==='topic'?'topic':$plan['focus'];
    $topics=$kind==='topic'?['topic']:($focus==='overview'?['news','shows','merch','videos']:[$focus]);
    $labels=vp3_public_research_brief_labels_v1();$byId=array_column($sources,null,'source');$sections=[];
    foreach($topics as $key){
        $ids=array_values(array_intersect(array_keys($groups[$key]??[]),array_keys($byId)));
        $quotes=array_values(array_filter($findings,static fn(array $row):bool=>in_array($row['source'],$ids,true)));
        $pages=array_filter($ids,static fn(string $id):bool=>$byId[$id]['coverage']==='page_excerpt');
        $sections[]=['key'=>$key,'title'=>$labels[$key],'coverage'=>$pages?'page_excerpt':($ids?'search_match':(($attempts[$key]??false)?'no_matches':'unavailable')),
            'source_ids'=>$ids,'findings'=>$quotes];
    }
    return ['version'=>1,'subject'=>$plan[$kind],'focus'=>$focus,'checked_at'=>$checkedAt,'sections'=>$sections,
        'next_steps'=>vp3_public_research_brief_steps_v1($sections),
        'limitations'=>['These public sources were checked at the stated time. Dates, availability and prices can change.',
            'Search-only links are leads; their page contents were not verified.']];
}

function vp3_public_research_brief_valid_v1(mixed $brief,array $result,?array $plan=null): bool
{
    if(!is_array($brief)||array_diff(array_keys($brief),['version','subject','focus','checked_at','sections','next_steps','limitations'])
        ||($brief['version']??null)!==1||!is_string($brief['subject']??null)||!vp3_topic_research_subject_valid_v1($brief['subject'])
        ||($brief['checked_at']??null)!==($result['checked_at']??null)||!is_array($brief['sections']??null)||!array_is_list($brief['sections'])
        ||!in_array($brief['focus']??null,['overview','news','shows','merch','videos','topic'],true))return false;
    if($plan!==null){
        $kind=array_key_exists('topic',$plan)?'topic':'artist';
        if($brief['subject']!==($plan[$kind]??null)||$brief['focus']!==($kind==='topic'?'topic':($plan['focus']??null)))return false;
    }
    $expected=$brief['focus']==='overview'?['news','shows','merch','videos']:[$brief['focus']];
    if(count($brief['sections'])!==count($expected)||array_column($brief['sections'],'key')!==$expected)return false;
    $sources=array_column($result['sources']??[],null,'source');$labels=vp3_public_research_brief_labels_v1();
    foreach($brief['sections'] as $section){
        if(!is_array($section)||array_diff(array_keys($section),['key','title','coverage','source_ids','findings'])
            ||($section['title']??null)!==$labels[$section['key']]||!is_array($section['source_ids']??null)
            ||!array_is_list($section['source_ids'])||count($section['source_ids'])>6
            ||!is_array($section['findings']??null)||!array_is_list($section['findings'])||count($section['findings'])>4)return false;
        $seen=[];$pages=false;
        foreach($section['source_ids'] as $id){
            if(!is_string($id)||!isset($sources[$id])||isset($seen[$id]))return false;
            $seen[$id]=true;if($sources[$id]['coverage']==='page_excerpt')$pages=true;
        }
        if($section['source_ids']){if(($section['coverage']??null)!==($pages?'page_excerpt':'search_match'))return false;}
        elseif(!in_array($section['coverage']??null,['no_matches','unavailable'],true))return false;
        foreach($section['findings'] as $finding){
            if(!is_array($finding)||array_keys($finding)!==['source','quote']||!is_string($finding['source'])||!isset($seen[$finding['source']])
                ||$sources[$finding['source']]['coverage']!=='page_excerpt'||!is_string($finding['quote'])
                ||mb_strlen($finding['quote'])<12||mb_strlen($finding['quote'])>220||vp3_artist_research_text_v1($finding['quote'],220)!==$finding['quote']
                ||preg_match('~https?://|[<>]~iu',$finding['quote'])
                ||!str_contains((string)($result['answer']??''),'“'.$finding['quote'].'” — '.$sources[$finding['source']]['title']))return false;
        }
    }
    return ($brief['next_steps']??null)===vp3_public_research_brief_steps_v1($brief['sections'])
        &&($brief['limitations']??null)===['These public sources were checked at the stated time. Dates, availability and prices can change.',
            'Search-only links are leads; their page contents were not verified.'];
}

/** Bounded public retrieval. Callers provide an exact live owner/Agent/Chat authorization check. */
function vp3_public_research_collect_v1(PDO $pdo,array $user,int $agentId,array $plan,callable $authority,?array $transport=null): array
{
    $specialistRuntime=Vp3SpecialistRuntimeV1::begin($pdo,$user,'research');
    $authority=vp3_specialist_runtime_before_dispatch_v1(['_specialist_runtime'=>$specialistRuntime],$authority);
    if(!vp3_public_research_plan_valid_v1($plan)||$plan['mode']!=='direct')throw new InvalidArgumentException('Use a public research subject.');
    if($pdo->inTransaction())throw new RuntimeException('Public research cannot hold a database transaction.',503);
    $general=array_key_exists('topic',$plan);
    $subject=$general?$plan['topic']:$plan['artist'];
    $sourceKind=$general?'topic':'artist';
    $protocol=$general?'vp3.topic-research.v1':'vp3.artist-research.v1';
    $checkedAt=gmdate('Y-m-d\TH:i:s\Z');
    $result=static fn(string $status,string $reason,string $answer,array $sources=[]): array=>[
        'status'=>$status,'reason'=>$reason,'answer'=>$answer,'sources'=>$sources,'checked_at'=>$checkedAt,
    ];
    $overview=!$general&&$plan['focus']==='overview';
    $topics=$general?['topic']:($overview?['news','shows','merch','videos']:[$plan['focus']]);
    $labels=['news'=>'news and releases','shows'=>'upcoming shows','merch'=>'merchandise','videos'=>'performance videos','topic'=>'the topic'];
    $checked=[];$unavailable=[];$groups=[];$attempts=[];$searchFailure='unverified_page';
    $primary=$transport['search']??'booking_agent_web_search_response';
    // Only a server-supplied, explicitly authorized adapter can receive a fallback
    // query. A plan, model or saved Chat message cannot select a provider or URL.
    $fallback=$transport['search_fallback']??null;
    if(!is_callable($fallback)||$fallback===$primary)$fallback=null;
    $managed=($transport['initiative_hold']??false)===true;
    $retryAfter=0;
    if($managed){
        $authority();
        $saved=agent_brain_v122_memory($user,'initiative_sweep','public-search-refusal')['metadata']['retry_after']??null;
        if(is_int($saved)&&$saved>time()&&$saved<=time()+900)$retryAfter=$saved;
        if($fallback!==null){
            $other=agent_brain_v122_memory($user,'initiative_sweep','alternate-search-refusal')['metadata']['retry_after']??null;
            if(is_int($other)&&$other>time()&&$other<=time()+900)$fallback=null;
        }
    }
    $refused=$retryAfter>0;
    foreach($topics as $focus){
        $authority();
        $query=$general?$subject:vp3_artist_research_query_v1($plan,$focus);
        $discovery=['ok'=>false,'failure'=>'provider_refused'];
        if(!$refused){
            try{$discovery=$primary($query,6,$overview?3:6);}
            catch(Throwable $e){$discovery=['ok'=>false,'failure'=>'transport'];}
            $authority();
            if(($discovery['failure']??null)==='provider_refused'){
                $refused=true;
                if($managed){
                    // One fixed window. A skipped lookup must never extend the pause.
                    $until=time()+900;
                    if(agent_brain_v122_upsert_system_memory($user,'initiative_sweep','public-search-refusal',
                        'The public search provider declined automated search.',['retry_after'=>$until]))$retryAfter=$until;
                }
            }
        }
        if($refused&&$fallback!==null){
            $authority();
            try{$discovery=$fallback($query,6,$overview?3:6);}
            catch(Throwable $e){$discovery=['ok'=>false,'failure'=>'transport'];}
            $authority();
            if(($discovery['failure']??null)==='provider_refused'){
                $fallback=null;
                if($managed)agent_brain_v122_upsert_system_memory($user,'initiative_sweep','alternate-search-refusal',
                    'The alternate public search provider declined automated search.',['retry_after'=>time()+900]);
            }
        }
        if(($discovery['ok']??false)!==true||!is_array($discovery['results']??null)){
            $searchFailure=$discovery['failure']??'unverified_page';
            $unavailable[]=$labels[$focus];continue;
        }
        $checked[]=$labels[$focus];$attempts[$focus]=true;$group=[];
        foreach(array_slice($discovery['results'],0,6) as $hit){
            if(!is_array($hit)||!is_string($hit['url']??null))continue;
            try{$url=cloud_mission_web_identity_v1(cloud_mission_web_url_v1($hit['url']));}
            catch(InvalidArgumentException $e){continue;}
            $title=vp3_artist_research_text_v1($hit['title']??null,190);
            if($title===''||preg_match('~https?://~iu',$title))continue;
            $id=$sourceKind.'-web:'.hash('sha256',$url);
            $group[$id]=['source'=>$id,'title'=>$title,'url'=>$url,'coverage'=>'search_match',
                'checked_at'=>$checkedAt,'evidence_hash'=>hash('sha256',$title)];
        }
        $groups[$focus]=$group;
    }
    if(!$checked){
        return $result('failed','provider_unavailable','Public web search is unavailable right now. I couldn’t verify any new findings.')+['search_failure'=>in_array($searchFailure,['missing_extension','timeout','transport','rate_limit','provider_refused','http_error','unverified_page'],true)?$searchFailure:'unverified_page']
            +($retryAfter>0?['search_retry_after'=>$retryAfter]:[]);
    }
    $coverage=$overview?'Checked '.implode(', ',$checked).'.':'';
    if($unavailable)$coverage.=' Search unavailable for '.implode(', ',$unavailable).'.';
    $sources=[];
    // Keep the first useful lead for each area before filling the remaining slots.
    foreach($groups as $group)$sources+=array_slice($group,0,1,true);
    foreach($groups as $group)$sources+=$group;
    $sources=array_slice($sources,0,6,true);
    if(!$sources)return $result('no_matches','',trim('The public search returned no eligible sources for '.$subject.'. '.$coverage))
        +['brief'=>vp3_public_research_brief_v1($plan,$checkedAt,$groups,$attempts,[],[])];

    $evidence=[];
    // Overview ordering above reserves one lead per requested area. Reading up
    // to four pages gives each area coverage without an unbounded web crawl.
    foreach(array_slice($sources,0,$overview?4:2,true) as $id=>$source){
        if(!isset($transport['request'])&&!cloud_mission_web_ready_v1())break;
        $authority();
        try{
            $domain=(string)parse_url($source['url'],PHP_URL_HOST);
            $response=($transport['request']??'cloud_mission_web_request_v1')($source['url'],[$domain],$authority,null,$overview?3:5);
            $page=cloud_mission_web_extract_v1($response);
        }catch(Throwable $e){$page=null;}
        $authority();
        if($page===null)continue;
        $sources[$id]['coverage']='page_excerpt';
        $sources[$id]['evidence_hash']=hash('sha256',$page['excerpt']);
        $evidence[$id]=['source'=>$id,'title'=>$source['title'],'excerpt'=>$page['excerpt']];
    }

    $findings=[];$findingRows=[];
    if($evidence){
        $request=$general?['topic'=>$subject]:['artist'=>$subject,'location'=>$plan['location'],'focus'=>$plan['focus']];
        $prompt=json_encode($request+['checked_at'=>$checkedAt,'sources'=>array_values($evidence)],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        try{
            $authority();
            $raw=isset($transport['model'])?($transport['model'])($prompt,$protocol):vp3_ai_with_budget_v1(10,
                static fn()=>vp3_initiative_infer_v1($pdo,$user,$agentId,$prompt,$protocol,false,$authority,['_specialist_runtime'=>$specialistRuntime]));
            $output=vp3_tool_json_object_v1($raw,['findings'],12000);
            if(is_array($output['findings']??null)&&array_is_list($output['findings'])){
                foreach(array_slice($output['findings'],0,4) as $finding){
                    if(!is_array($finding)||!is_string($finding['source']??null)||!isset($evidence[$finding['source']]))continue;
                    $quote=$finding['quote']??null;
                    if(!is_string($quote)||mb_strlen($quote)<12||mb_strlen($quote)>220
                        ||vp3_artist_research_text_v1($quote,220)!==$quote||preg_match('~https?://|[<>]~iu',$quote)
                        ||!str_contains($evidence[$finding['source']]['excerpt'],$quote))continue;
                    $findings[$quote]='“'.$quote.'” — '.$sources[$finding['source']]['title'];
                    $findingRows[$quote]=['source'=>$finding['source'],'quote'=>$quote];
                }
            }
        }catch(Throwable $e){/* Retain confirmed public sources if synthesis is unavailable. */}
        $authority();
    }
    $answer=$findings?'Public source excerpts for '.$subject."\n\n".implode("\n",array_values($findings))
        :($evidence?'I opened public sources for '.$subject.'. The links below show which pages were read.'
            :'I found public search leads for '.$subject.'. Open the source links to verify current details.');
    if($coverage!=='')$answer.="\n\n".trim($coverage);
    $authority();
    return $result('read_complete','',$answer,array_values($sources))
        +['brief'=>vp3_public_research_brief_v1($plan,$checkedAt,$groups,$attempts,array_values($sources),array_values($findingRows))];
}

function vp3_artist_research_collect_v1(PDO $pdo,array $user,int $agentId,array $plan,callable $authority,?array $transport=null): array
{
    if(!vp3_artist_research_plan_valid_v1($plan))throw new InvalidArgumentException('Use a public artist name and an optional city.');
    return vp3_public_research_collect_v1($pdo,$user,$agentId,$plan,$authority,$transport);
}

/** Validate the canonical worker result projection without making another provider request. */
function vp3_public_research_result_valid_v1(array $result,string $sourceKind): bool
{
    $status=$result['status']??null;$reason=$result['reason']??null;$sources=$result['sources']??null;
    if(!in_array($status,['read_complete','no_matches','failed'],true)
        ||$reason!==($status==='failed'?'provider_unavailable':'')
        ||!is_string($result['answer']??null)||$result['answer']===''||mb_strlen($result['answer'])>2600
        ||preg_match('~https?://|[<>]~iu',$result['answer'])
        ||!is_string($result['checked_at']??null)||!preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D',$result['checked_at'])
        ||!is_array($sources)||!array_is_list($sources)||count($sources)>6||($status==='read_complete')!==($sources!==[]))return false;
    $seen=[];
    foreach($sources as $source){
        if(!is_array($source)||!is_string($source['url']??null)||!is_string($source['title']??null)||$source['title']===''
            ||vp3_artist_research_text_v1($source['title'],190)!==$source['title']||preg_match('~https?://~iu',$source['title'])
            ||!in_array($source['coverage']??null,['page_excerpt','search_match'],true)
            ||($source['checked_at']??null)!==$result['checked_at']
            ||!is_string($source['evidence_hash']??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$source['evidence_hash']))return false;
        try{$url=cloud_mission_web_identity_v1(cloud_mission_web_url_v1($source['url']));}
        catch(InvalidArgumentException $e){return false;}
        $id=$sourceKind.'-web:'.hash('sha256',$url);
        if($source['url']!==$url||($source['source']??null)!==$id||isset($seen[$id])
            ||($source['coverage']==='search_match'&&!hash_equals(hash('sha256',$source['title']),$source['evidence_hash'])))return false;
        $seen[$id]=true;
    }
    return !array_key_exists('brief',$result)||vp3_public_research_brief_valid_v1($result['brief'],$result);
}

function vp3_artist_research_result_valid_v1(array $result): bool
{
    return vp3_public_research_result_valid_v1($result,'artist');
}

/** Preserve verified research evidence in private workflow storage for later delivery. */
function vp3_initiative_research_tool_result_v1(array $value): ?array
{
    $output=$value['output']??null;
    $kind=match($output['type']??null){
        'initiative_artist_research'=>'artist',
        'initiative_topic_research'=>'topic',
        default=>null,
    };
    if($kind===null||!in_array($output['status']??null,['read_complete','no_matches'],true)
        ||!is_string($output['source_ref']??null)||!vp3_public_research_source_ref_valid_v1($kind,$output['source_ref'])
        ||!is_string($output['source_revision']??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$output['source_revision']))return null;
    $transcript = vp3_public_research_transcript_ref_v1($output['source_ref']);
    $scopedTopic = $transcript || str_starts_with($output['source_ref'], 'task-research:');
    $topicUnavailable = ($output['public_topic_unavailable'] ?? null) === true;
    if (array_key_exists('public_topic_unavailable', $output)
        && (!$transcript || !$topicUnavailable || $output['status'] !== 'no_matches' || array_key_exists('public_topic', $output))) return null;
    if ($scopedTopic && !$topicUnavailable
        && (!is_string($output['public_topic'] ?? null) || !vp3_topic_research_subject_valid_v1($output['public_topic']))) return null;
    if(isset($output['playlist_run_id'])&&($scopedTopic||!is_int($output['playlist_run_id'])||$output['playlist_run_id']<1))return null;
    $receipt=vp3_tool_receipt_normalize_v1($value['tool_receipt']??null);
    $sources=$value['sources']??null;
    $draft=$value['draft']??null;
    if($receipt===null||$receipt['capability']!==$kind.'.research'||$receipt['operation']!==($topicUnavailable?'prepare':'search')
        ||$receipt['status']!==$output['status']||$receipt['record_id']!==0||!is_array($sources)||$receipt['count']!==count($sources)
        ||!vp3_public_research_result_valid_v1([
            'status'=>$output['status'],'reason'=>$output['reason']??null,'answer'=>$draft,
            'checked_at'=>$output['checked_at']??null,'sources'=>$sources,
        ],$kind))return null;
    $extended=[];
    if(array_key_exists('public_subject',$output)||array_key_exists('research_focus',$output)||array_key_exists('brief_v1',$output)){
        $subject=$output['public_subject']??null;$focus=$output['research_focus']??null;
        if(!is_string($subject)||!vp3_topic_research_subject_valid_v1($subject)
            ||!in_array($focus,$kind==='artist'?['overview','news','shows','merch','videos']:['topic'],true))return null;
        if(!$scopedTopic&&!in_array($output['source_ref'],[$kind.'-interest:'.hash('sha256',mb_strtolower($subject)),
            'native-artist-interest:'.hash('sha256',mb_strtolower($subject))],true))return null;
        if($scopedTopic&&$subject!==($output['public_topic']??null))return null;
        $plan=['mode'=>'direct',$kind=>$subject]+($kind==='artist'?['focus'=>$focus,'location'=>'']:[]);
        if(!vp3_public_research_brief_valid_v1($output['brief_v1']??null,
            ['answer'=>$draft,'sources'=>$sources,'checked_at'=>$output['checked_at']],$plan))return null;
        $extended=['public_subject'=>$subject,'research_focus'=>$focus,'brief_v1'=>$output['brief_v1']];
    }
    return [
        'draft'=>$draft,
        'sources'=>array_map(static fn(array $source): array=>array_intersect_key($source,array_flip([
            'source','title','url','coverage','checked_at','evidence_hash',
        ])),$sources),
        'tool_receipt'=>$receipt,
        'output'=>array_intersect_key($output,array_flip(['type','status','reason','checked_at','source_ref','source_revision','playlist_run_id']))
            +($topicUnavailable ? ['public_topic_unavailable' => true] : ($scopedTopic ? ['public_topic' => $output['public_topic']] : []))+$extended,
    ];
}

/** Run a direct private Chat research turn or prepare an existing specialist review. */
function vp3_public_research_chat_v1(PDO $pdo,array $user,array $principal,array $plan,int $conversationId,int $userMessageId,?callable $authority=null,?array $transport=null): array
{
    $agentId=(int)($principal['agent_id']??0);$owner=(int)($user['id']??0);
    $general=array_key_exists('topic',$plan);
    $kind=$general?'topic':'artist';
    $capability=$kind.'.research';
    $contextKey=$kind.'_research_v1';
    $check=static function()use($pdo,$user,$principal,$conversationId,$userMessageId,$owner,$agentId,$authority):array{
        if($conversationId<1||$userMessageId<1||!knowledge_retrieval_v162_owner_session($user,$principal)||vp3_participant_scope_v1()!==null){
            throw new RuntimeException('Use your private Agent Chat for public research.',403);
        }
        $live=vp3_capability_live_user_v1($pdo,$user,$principal,['conversation_id'=>$conversationId],$authority);
        if((int)$live['id']!==$owner||!has_permission('account.access',$live)
            ||!vp3_agent_chat_conversation_v380($pdo,$conversationId,$owner,$agentId>0?['id'=>$agentId]:null)){
            throw new RuntimeException('Research access changed.',403);
        }
        return $live;
    };
    $live=$check();
    if(($plan['mode']??null)==='task'){
        if(!vp3_public_research_plan_valid_v1($plan))return ['handled'=>true,
            'answer'=>'Use /research task "Task title": public topic, or /research task #42: public topic. To revoke it, use /research task #42 off.',
            'actions'=>[],'sources'=>[],'tool_receipt'=>vp3_tool_receipt_v1('tasks.manage','set_public_research','clarification_required','invalid_plan')];
        require_once __DIR__.'/agent-initiative-task-research-v1.php';
        return vp3_initiative_task_research_chat_v1($pdo,$live,$principal,$plan,$conversationId,$userMessageId,$check);
    }
    $operation=($plan['mode']??null)==='delegate'?'prepare':'search';
    if(!vp3_public_research_plan_valid_v1($plan))return ['handled'=>true,
        'answer'=>$general?'Which public topic should I research?':'Which public artist should I research? You can add a city for upcoming shows.',
        'actions'=>[],'sources'=>[],'tool_receipt'=>vp3_tool_receipt_v1($capability,$operation,'clarification_required','invalid_plan')];
    $subject=$plan[$kind];$mode=$plan['mode'];
    $context=$plan+['checked_at'=>gmdate('Y-m-d\TH:i:s\Z')];
    if($mode==='direct'){
        $read=vp3_public_research_collect_v1($pdo,$live,$agentId,$plan,$check,$transport);
        return ['handled'=>true,'answer'=>$read['answer'],'actions'=>[],'sources'=>$read['sources'],
            $contextKey=>array_replace($context,['status'=>$read['status'],'checked_at'=>$read['checked_at']])
                +(isset($read['brief'])?['brief_v1'=>$read['brief']]:[]),
            'tool_receipt'=>vp3_tool_receipt_v1($capability,'search',$read['status'],$read['reason'],0,count($read['sources']))];
    }

    require_once __DIR__.'/cloud-missions-v1.php';
    if($general){
        $objective='Research '.$subject.'. Use reviewed public sources. Link each finding to its source and distinguish confirmed details from open questions. Research and draft only.';
        $requestParts=[$owner,$agentId,$conversationId,$subject,gmdate('Y-m-d')];
    }else{
        $location=$plan['location'];$focus=$plan['focus'];
        $topic=match($focus){'news'=>'current news and releases','shows'=>'upcoming shows','merch'=>'official merchandise',
            'videos'=>'related official and live videos',default=>'current news and releases, upcoming shows, official merchandise, and related live videos'};
        $objective='Research '.$topic.' for '.$subject.($location!==''?' and focus local shows near '.$location:'').'. '
            .'Use reviewed public sources, link each finding to its source and report what was confirmed as of the check. Flag unavailable dates, prices, or stock. Research and draft only.';
        $requestParts=[$owner,$agentId,$conversationId,$subject,$location,$focus,gmdate('Y-m-d')];
    }
    $requestId=$kind.'-research:'.hash('sha256',json_encode($requestParts,JSON_THROW_ON_ERROR));
    $check();
    $mission=cloud_mission_prepare_v1($pdo,$live,['objective'=>$objective,'request_id'=>$requestId,'thread_id'=>$conversationId,'agent_id'=>$agentId]);
    $check();
    $id=(string)($mission['id']??'');
    if(!preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/D',$id)||($mission['authority_current']??false)!==true){
        throw new RuntimeException('The specialist Mission could not be verified.',503);
    }
    $pending=($mission['status']??null)==='planned';
    $status=$pending?'clarification_required':'read_complete';
    return ['handled'=>true,'answer'=>$pending?'I prepared a specialist Mission for '.$subject.'. Review the sources and assignments before starting research.':'The existing specialist Mission for '.$subject.' is available below.',
        'actions'=>[['type'=>'open_url','label'=>$pending?'Review specialist Mission':'Open specialist Mission',
            'url'=>url('/chat.php?agent='.($agentId?:'system').'&conversation_id='.$conversationId.'&mission='.$id)]],
        'sources'=>[],$contextKey=>$context+['status'=>$status,'mission_id'=>$id],
        'tool_receipt'=>vp3_tool_receipt_v1($capability,'prepare',$status,$pending?'confirmation_required':'',(int)($mission['job_id']??0))];
}

function vp3_artist_research_chat_v1(PDO $pdo,array $user,array $principal,array $plan,int $conversationId,int $userMessageId,?callable $authority=null,?array $transport=null): array
{
    return vp3_public_research_chat_v1($pdo,$user,$principal,$plan,$conversationId,$userMessageId,$authority,$transport);
}
