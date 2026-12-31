<?php
declare(strict_types=1);

require_once __DIR__.'/agent-customization-v1.php';
require_once __DIR__.'/agent-specialist-runtime-v1.php';
require_once __DIR__.'/agent-discovery-outcomes-v1.php';
require_once __DIR__.'/agent-discovery-monitor-v1.php';
require_once __DIR__.'/agent-discovery-everyday-v1.php';

/** Only these versioned instructions can enter a private plan. No model text, owner
 * content, ratings, question IDs or history are forwarded to the planner. */
function vp3_response_styles_v1(string $kind): array
{
    $next=match($kind){
        'tasks'=>'Name the first unfinished task to tackle and its smallest useful step.',
        'planning'=>'Suggest one feasible time window and flag any conflict or missing time zone.',
        'research'=>'Name the most important unanswered question and how to check it.',
        'brainstorm'=>'Pick the most promising idea and give one inexpensive test with a success criterion.',
        'education'=>'Give one practice question and explain how to check the answer.',
        'curiosity'=>'Ask one focused question and suggest a small way to investigate it.',
        'operator'=>'Identify the unresolved call objective and suggest a follow-up for review.',
        'gmail'=>'Identify who owes the next reply and suggest a draft opening for review.',
        'github'=>'Name the blocking check or review and the next verification step.',
        'media'=>'Suggest one listening choice and explain how it relates to the request.',
        'production'=>'Identify the next missing shot or production decision and its dependency.',
        'profile'=>'Suggest one specific improvement to the introduction and explain its audience.',
        'coding'=>'Name one small implementation change and a regression test for it.',
        'app-suggestions'=>'Suggest the smallest useful workflow and a way to measure time saved.',
        'transcripts'=>'Identify an agreed follow-up and give its owner only if explicitly stated.',
        'video'=>'Suggest one cut or transition and say what to check on playback.',
        'image-generator'=>'Describe one focal point and why it serves this particular use.',
        'annotation'=>'Point to one supported interpretation and one question to check.',
        'canvas'=>'Suggest one reversible edit and how to verify it in the preview.',
        'mission'=>'Name the next milestone and the evidence needed to mark it complete.',
        'connected-sites'=>'Identify one observed change and the next read-only check.',
        'advertising'=>'Suggest one audience test with a success metric and a spending limit to review.',
        'marketing'=>'Recommend one audience, one message and one measure of response.',
        'fitness'=>'Offer one movement cue or compare tracked time for the same exercise in shared workouts. Label calorie estimates and flag missing data.',
        'hardware'=>'For this build, separate confirmed components from substitutions, SDK requirements and the next physical check.',
        'commerce'=>'Identify one product or order issue and the next owner decision.',
        'eyes'=>'Describe one observation from explicitly shared material and a way to verify it.',
        'location'=>'Identify the relevant place or event and any missing timing or accuracy detail.',
        'development'=>'Give one reproducible improvement and the acceptance check it should pass.',
        default=>isset(vp3_specialist_catalog_v1()[$kind])?'Give one practical next step for this specialist and explain how to check it.':
            throw new InvalidArgumentException('Unknown specialist.',422),
    };
    return [
        'standard'=>['label'=>'Standard','cue'=>'Use your usual approach.'],
        'short'=>['label'=>'Shorter answers','cue'=>'Lead with the answer. Keep supporting detail to at most three short points unless more is needed for accuracy.'],
        'next'=>['label'=>'A concrete next step','cue'=>$next],
        'proof'=>['label'=>'Show the evidence','cue'=>'Separate verified facts from assumptions. Name the available evidence and what is still unknown.'],
        'detail'=>['label'=>'More detail','cue'=>'Explain the reasoning, tradeoffs and practical checks in enough detail to apply the answer. Distinguish known facts from assumptions.'],
        'example'=>['label'=>'A worked example','cue'=>'Show one small worked example with a way to check the result. Clearly label any illustrative details.'],
    ];
}

function vp3_response_stamp_v1(string $scope,array $access): string
{
    return hash('sha256',json_encode([$scope,vp3_specialist_runtime_stamp_v1($access)],JSON_THROW_ON_ERROR));
}

function vp3_response_prefix_v1(string $kind,string $style): string
{
    $label=vp3_specialist_catalog_v1()[$kind]['label'];
    return "Help me with ".$label.". ".vp3_response_styles_v1($kind)[$style]['cue']."\n\n";
}

function vp3_response_initial_v1(string $stamp,int $after=0): array
{
    return ['format'=>1,'stamp'=>$stamp,'style'=>'standard','previous'=>null,'after'=>$after,
        'paused'=>false,'ratings'=>[],'test'=>null,'history'=>[]];
}

function vp3_response_valid_v1(string $kind,mixed $b,bool $child=false): bool
{
    if(!is_array($b)||!vp3_adapt_valid_v1($kind,$b,$child))return false;
    if(is_array($b)&&array_key_exists('seen',$b)){
        if(!is_int($b['seen'])||$b['seen']<1)return false;
        unset($b['seen']);
    }
    if(is_array($b)&&array_key_exists('starts',$b)){
        $starts=$b['starts'];unset($b['starts']);
        if($kind!=='media'||!is_array($starts)||!array_is_list($starts)||count($starts)>10)return false;
        foreach($starts as $s)if(!is_array($s)||array_keys($s)!==[0,1]||!is_int($s[0])||$s[0]<1||!is_int($s[1])||$s[1]<1)return false;
    }
    if(is_array($b)&&array_key_exists('monitor',$b)){
        if(!vp3_monitor_valid_v1($b['monitor'],$b))return false;
        unset($b['monitor']);
    }
    if(is_array($b)&&array_key_exists('progress',$b)){
        if(!vp3_outcome_progress_valid_v1($b['progress']))return false;
        unset($b['progress']);
    }
    if(!isset(vp3_specialist_catalog_v1()[$kind])||!is_array($b)||($b['format']??null)!==1
        ||array_keys($b)!==array_keys(vp3_response_initial_v1('')))return false;
    $styles=vp3_response_styles_v1($kind);
    $style=static fn($s)=>is_string($s)&&isset($styles[$s]);
    $hash=static fn($s)=>is_string($s)&&preg_match('/^[a-f0-9]{64}$/D',$s);
    $count=static fn($i)=>is_int($i)&&$i>=0;
    $score=static fn($a)=>is_array($a)&&array_is_list($a)&&count($a)===2&&$count($a[0])&&$count($a[1])&&$a[0]<=$a[1]&&$a[1]<=5;
    if(!$hash($b['stamp'])||!$style($b['style'])||($b['previous']!==null&&!$style($b['previous']))
        ||!$count($b['after'])||!is_bool($b['paused'])||!is_array($b['history'])||!array_is_list($b['history'])
        ||count($b['history'])>8)return false;
    foreach($b['history'] as $h){
        if(is_array($h)&&array_key_exists('recovered',$h)){
            if(!in_array($h['recovered'],['ratings','corrections','failures','decline'],true))return false;
            unset($h['recovered']);
        }
        if(is_array($h)&&array_key_exists('measure',$h)){
            if(!vp3_outcome_measure_valid_v1($h['measure']))return false;
            unset($h['measure']);
        }
        if(!is_array($h)||array_keys($h)!==['at','decision','from','to','before','during']||!$count($h['at'])
            ||!in_array($h['decision'],['kept','restored','stopped','revised','undo','dismissed'],true)
            ||!$style($h['from'])||!$style($h['to'])||!$score($h['before'])||!$score($h['during']))return false;
    }
    $t=$b['test'];
    if($t!==null&&(!is_array($t)||$b['paused']||array_keys($t)!==['style','after','started','until','ended','ratings']
        ||!$style($t['style'])||$t['style']===$b['style']||!$count($t['after'])||$t['after']<$b['after']
        ||!$count($t['started'])||!$count($t['until'])||($t['started']?$t['until']!==$t['started']+VP3_PERSONAL_WEEK_V1:$t['until']!==0)
        ||!is_bool($t['ended'])||(!$t['started']&&($t['ended']||$t['ratings']!==[]))))return false;
    foreach([$b['ratings'],$t['ratings']??[]] as $set){
        if(!is_array($set)||!array_is_list($set)||count($set)>5)return false;
        $seen=[];
        foreach($set as $r){
            if(!is_array($r)||array_keys($r)!==['question','reply','hash','choice']||!$count($r['question'])||$r['question']<1
                ||isset($seen[$r['question']])||!$count($r['reply'])||$r['reply']<=$r['question']||!$hash($r['hash'])
                ||!in_array($r['choice'],['helpful','short','next','proof','example','detail','unused'],true))return false;
            $seen[$r['question']]=true;
        }
    }
    return true;
}

function vp3_response_score_v1(array $ratings): array
{
    return [count(array_filter($ratings,static fn($r)=>$r['choice']==='helpful')),count($ratings)];
}

/** Stop on two consecutive corrections or after five reviews. A trial overlays the
 * current preference, so even an offline client cannot permanently adopt it. */
function vp3_response_phase_v1(array $b,int $now): string
{
    if($b['paused'])return 'paused';
    $t=$b['test'];
    if(!$t)return 'learning';
    if(!$t['started'])return 'preview';
    $r=$t['ratings'];
    if($t['ended']||$now>=$t['until']||count($r)>=5||(count($r)>=2&&$r[0]['choice']!=='helpful'&&$r[1]['choice']!=='helpful'))return 'review';
    return 'trial';
}

function vp3_response_effective_v1(array $b,int $now): string
{
    return match(vp3_response_phase_v1($b,$now)){
        'paused'=>'standard','trial'=>$b['test']['style'],default=>$b['style'],
    };
}

function vp3_response_recommend_v1(array $ratings,string $current): ?array
{
    $votes=[];
    foreach($ratings as $r){
        $key=$r['choice'];
        if($key!=='helpful'&&$key!=='unused'&&$key!==$current)$votes[$key]=($votes[$key]??0)+1;
    }
    if(!$votes||max($votes)<2)return null;
    $winners=array_keys($votes,max($votes));
    return count($winners)===1?['style'=>$winners[0],'count'=>max($votes)]:null;
}

function vp3_response_comparison_v1(array $b): array
{
    [$a,$n]=vp3_response_score_v1($b['ratings']);
    [$c,$m]=vp3_response_score_v1($b['test']['ratings']??[]);
    $delta=$m>=3&&$n>=3?(int)round(100*($c/$m-$a/$n)):null;
    return ['before'=>[$a,$n],'during'=>[$c,$m],'delta'=>$delta,
        'can_keep'=>$m>=3&&$c*2>$m&&($delta===null||$delta>0)];
}

/** Recheck active trials in private. Only the approved default cue can enter a
 * general plan. No activity override, Chat content or rating leaves the guard. */
function vp3_response_planner_v1(PDO $pdo,array $user,array $binding,array $permissions,int $now,?string $draftRole=null,string $activity=''): array
{
    $owner=(int)$user['id'];$agent=vp3_initiative_binding_agent_v1($binding);
    if(empty($binding['enabled'])||empty($binding['revision'])||empty($binding['conversation_id'])||!table_exists('agent_personal_settings_v1'))return [];
    $scope=hash('sha256',json_encode([$binding['revision'],$owner,$agent,$binding['conversation_id']],JSON_THROW_ON_ERROR));
    $out=[];
    try{
        $q=$pdo->prepare("SELECT specialist,body_json FROM agent_personal_settings_v1
            WHERE owner_user_id=? AND agent_id=? AND setting_name='response_learning' LIMIT 32");
        $q->execute([$owner,$agent]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            $k=$row['specialist'];$access=$permissions[$k]??null;
            if(empty($access['allowed'])||empty($access['ready'])||$access['activity_mode']!=='proactive')continue;
            $b=json_decode($row['body_json'],true,10);
            if(!vp3_response_valid_v1($k,$b)||$b['stamp']!==vp3_response_stamp_v1($scope,$access))continue;
            $local=$draftRole===$k&&$activity!==''&&isset($b['activities'][$activity]);
            if($local)$b=$b['activities'][$activity];
            $b=vp3_adapt_guard_v1($pdo,$user,$agent,(int)$binding['conversation_id'],$k,$b,$now);
            // A specialist trial applies only while drafting its own response.
            // A shared OB1 plan sees the approved setting, never the overlay.
            $style=$draftRole===$k?vp3_response_effective_v1($b,$now):($b['paused']?'standard':$b['style']);
            if($style!=='standard')$out[$k]=vp3_adapt_styles_v1($k,$local?$activity:'')[$style]['cue'];
        }
    }catch(PDOException){return [];}
    return $out;
}

/** A guided request needs its exact prefix. An ordinary turn needs a server
 * marker matching the live specialist, period and immutable prompt. */
function vp3_response_pairs_v1(PDO $pdo,int $owner,int $agent,int $cid,string $kind,string $style,int $after,array $ratings,int $through=0,int $until=0,array $b=[],array $user=[],array &$notes=[]): array
{
    $prefix=vp3_response_prefix_v1($kind,$style);
    $recent="SELECT id FROM chat_messages WHERE conversation_id=? AND role='assistant' AND id>?"
        .($through?' AND id<='.(int)$through:'').' ORDER BY id DESC LIMIT 100';
    $prior=array_unique(array_column($ratings,'reply'));
    $extra=$prior?' OR a.id IN ('.implode(',',array_fill(0,count($prior),'?')).')':'';
    $phone=table_exists('vp3_paired_phone_turns_v1')?
        'AND NOT EXISTS(SELECT 1 FROM vp3_paired_phone_turns_v1 p WHERE p.conversation_id=u.conversation_id AND p.user_message_id=u.id)':'';
    $q=$pdo->prepare("SELECT a.id,a.created_at,a.context_json,a.message,u.id AS question,u.message AS prompt,u.context_json AS input_context
        FROM chat_messages a JOIN chat_conversations c ON c.id=a.conversation_id
        JOIN chat_messages u ON u.id=CAST(JSON_EXTRACT(CASE WHEN JSON_VALID(a.context_json) THEN a.context_json ELSE '{}' END,'$.chat_user_message_id') AS SIGNED)
        AND u.conversation_id=a.conversation_id
        WHERE (a.id IN (SELECT id FROM ($recent) batch)$extra)
          AND c.user_id=? AND CAST(COALESCE(c.user_agent_id,0) AS CHAR)=? AND c.id=?
          AND u.user_id=? AND u.role='user' AND u.id>? AND u.id<a.id AND (u.message LIKE ? OR a.context_json LIKE '%\"everyday_learning_v1\"%')
          AND a.role='assistant' AND a.user_id IS NULL AND TRIM(a.message)<>'' $phone
        ORDER BY a.id DESC LIMIT 110");
    $q->execute([$cid,$after,...array_values($prior),$owner,(string)$agent,$cid,$owner,$after,$prefix.'%']);
    $out=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $id=(int)$row['question'];$ctx=json_decode($row['context_json'],true,32);
        $input=json_decode($row['input_context']??'{}',true,16);
        if(!is_array($ctx)||!is_array($input)||($ctx['chat_user_message_id']??null)!==$id||isset($out[$id])
            ||trim($row['message'])===''||!vp3_everyday_clean_v1($ctx,$input))continue;
        $marker=$ctx['everyday_learning_v1']??null;
        if($marker!==null){
            // A transferred comparison has its own ratings and control group.
            if(isset($marker['strategy_v1']))continue;
            if(!is_array($marker)||!isset($b['stamp'])||($marker['stamp']??null)!==$b['stamp']
                ||($marker['kind']??null)!==$kind||($marker['style']??null)!==$style||($marker['floor']??null)!==$after
                ||!vp3_adapt_matches_v1($b,$marker)
                ||!in_array($marker['source']??null,['receipt','named','request','correction'],true)
                ||($marker['request']??null)!==hash('sha256',$row['prompt']))continue;
        }elseif(!empty($b['focus'])||!str_starts_with($row['prompt'],$prefix)||trim(substr($row['prompt'],strlen($prefix)))==='')continue;
        if(($through&&(int)$row['id']>$through)||($until&&strtotime($row['created_at'].' UTC')>=$until))continue;
        if(($marker['source']??null)==='correction'){
            if(!empty($marker['explicit'])&&empty($b['focus']))continue;
            $target=$marker['target']??0;
            if($target>0&&isset(vp3_response_styles_v1($kind)[$marker['change']??''])){
                $notes['changes'][$target]=['id'=>(int)$row['id'],'style'=>$marker['change'],'after'=>$id,
                    'activity'=>$marker['activity']??''];
            }
            continue;
        }
        if($marker!==null)$notes['requests'][$id]=$marker['request'];
        if(!empty($notes['preference_review'])&&$marker!==null&&in_array($marker['source'],['named','request'],true)){
            $notes['presentation'][$id]=vp3_pref_explicit_v1($row['prompt']);
        }
        $out[$id]=['question'=>$id,'reply'=>(int)$row['id'],'signal'=>vp3_outcome_receipt_v1($ctx['tool_receipt']??null),
            'hash'=>hash('sha256',json_encode([$id,$row['id'],$row['prompt'],$row['message']],JSON_THROW_ON_ERROR)),
            'at'=>str_replace(' ','T',(string)$row['created_at']).'Z'];
        if($marker!==null)$out[$id]['source']=$marker['source'];
    }
    if($kind==='media'&&!empty($b['starts'])){
        $out+=vp3_everyday_starts_v1($pdo,$user,$agent,$cid,$b,$style,$after,$through,$until);
        krsort($out,SORT_NUMERIC);
    }
    // Recheck the original adjacent pair and ignore orphaned corrections.
    $byReply=array_column($out,'question','reply');
    foreach($notes['changes']??[] as $reply=>$change){
        $prev=isset($byReply[$reply])?vp3_everyday_previous_v1($pdo,$owner,$cid,$change['after']):null;
        if(!$prev||$prev['reply']!==$reply||($prev['activity']??'')!==$change['activity']){
            unset($notes['changes'][$reply]);continue;
        }
        $notes['changes'][$reply]['question']=$byReply[$reply];
    }
    return $out;
}

function vp3_response_fence_v1(PDO $pdo,int $cid): int
{
    $q=$pdo->prepare('SELECT MAX(id) FROM chat_messages WHERE conversation_id=?');
    $q->execute([$cid]);
    return (int)$q->fetchColumn();
}

function vp3_response_record_v1(array &$b,string $decision,string $to,int $now,?array $measure=null): void
{
    $event=['at'=>$now,'decision'=>$decision,'from'=>$b['style'],'to'=>$to,
        'before'=>vp3_response_score_v1($b['ratings']),'during'=>vp3_response_score_v1($b['test']['ratings']??[])];
    if(isset($b['recovered']))$event['recovered']=$b['recovered'];
    if($measure)$event['measure']=array_intersect_key($measure,array_flip(['metric','before','during']));
    $b['history']=array_slice([$event,...$b['history']],0,8);
}

function vp3_response_learning_v1(PDO $pdo,array $user,int $agent,int $cid,string $scope,array $input,?array &$reviewSignals=null): array
{
    $kind=$input['kind']??null;$op=$input['operation']??null;
    if(!is_string($kind)||!isset(vp3_specialist_catalog_v1()[$kind])||!in_array($op,
        ['open','check','rate','remove','preview','start','dismiss','keep','restore','revise','pause','resume','undo','forget',
            'tasks','track','untrack','share','offers','borrow','correct','acknowledge','revisit','notify','accept_feedback','skip_feedback',
            'preview_idea','skip_idea','settle','workflow'],true))
        throw new InvalidArgumentException('Choose a specialist and action.',422);
    $mutate=!in_array($op,['open','check','tasks','offers'],true);
    $focus=$input['focus']??'';
    if(!is_string($focus)||($focus!==''&&(!isset(vp3_adapt_activities_v1($kind)[$focus])
        ||in_array($op,['check','share','borrow','offers','notify'],true))))throw new InvalidArgumentException('Choose a type of work.',422);
    $keys=['action','owner','agent','cid','scope','csrf_token','operation','kind','focus'];
    if(in_array($op,['preview_idea','skip_idea'],true))$keys[]='token';
    if($op!=='open')array_push($keys,'stamp','learning_revision','phase');
    if(in_array($op,['rate','remove'],true))array_push($keys,'reply','hash');
    if($op==='workflow'){
        array_push($keys,'decision','token');
        if(($input['decision']??null)==='rate')array_push($keys,'reply','choice');
    }
    if($op==='track')array_push($keys,'reply','hash','task','key');
    if($op==='untrack')$keys[]='reply';
    if($op==='share')$keys[]='shared';
    if($op==='notify')$keys[]='enabled';
    if(in_array($op,['correct','acknowledge','revisit'],true))$keys[]='token';
    if($op==='borrow')array_push($keys,'donor','token');
    if(in_array($op,['preview','revise','start','keep','track','preview_idea'],true))$keys[]='outcome_revision';
    if(in_array($op,['accept_feedback','skip_feedback'],true))$keys[]='feedback';
    if($op==='rate')$keys[]='choice';
    if(in_array($op,['preview','revise','preview_idea'],true))$keys[]='style';
    if(array_diff(array_keys($input),$keys))throw new InvalidArgumentException('Unexpected learning field.',422);
    $access=vp3_specialist_runtime_access_v1($pdo,$user,$kind);
    if(!$access['allowed']||!$access['ready']||empty($access['rail_visible']))throw new RuntimeException('Unavailable specialist.',403);
    if(!table_exists('agent_personal_settings_v1'))throw new RuntimeException('Run Database Upgrade.',503);
    $owner=(int)$user['id'];$stamp=vp3_response_stamp_v1($scope,$access);
    try{
        $row=vp3_personal_setting_read_v1($pdo,$owner,$agent,$kind,'response_learning',$mutate);
    }catch(JsonException){throw new RuntimeException('Check for an update.',409);}
    $revision=$row['revision'];$now=time();
    $b=$revision?$row['body']:vp3_response_initial_v1($stamp);
    if(!vp3_response_valid_v1($kind,$b))throw new RuntimeException('Check for an update.',409);
    $rebound=$b['stamp']!==$stamp;
    if($rebound)$b=vp3_response_initial_v1($stamp,vp3_response_fence_v1($pdo,$cid));
    $root=$b;
    if($focus!==''&&($root['paused']||$rebound))throw new RuntimeException('Review the specialist default first.',409);
    $publicStamp=vp3_adapt_stamp_v1($stamp,$focus);
    $b=vp3_adapt_select_v1($root,$focus);
    $b=vp3_adapt_guard_v1($pdo,$user,$agent,$cid,$kind,$b,$now);
    $phase=vp3_response_phase_v1($b,$now);
    $require=static function(bool $ok): void{if(!$ok)throw new RuntimeException('Refresh your learning review.',409);};
    if($op!=='open')$require(($input['learning_revision']??null)===$revision&&($input['stamp']??null)===$publicStamp&&($input['phase']??null)===$phase);
    if($op==='workflow'){
        $require(!$rebound&&$phase!=='paused');
        vp3_flow_change_v1($pdo,$user,$agent,$cid,$kind,$b,$input);
        if($focus!=='')$root['activities'][$focus]=$b;
        else $root=$b;
        vp3_personal_setting_store_v1($pdo,$owner,$agent,$kind,'response_learning',$revision,$root);
        return vp3_response_learning_v1($pdo,$user,$agent,$cid,$scope,['kind'=>$kind,'operation'=>'open','focus'=>$focus]);
    }
    $styles=vp3_adapt_styles_v1($kind,$focus);
    $during=in_array($phase,['trial','review'],true);
    $source=$during?$b['test']:$b;
    $notes=[];$pairs=[];$original=[];$progress=$b['progress']??vp3_outcome_empty_v1();
    $links=$progress['links'];
    if(!$rebound&&$phase!=='paused'){
        $pairs=vp3_response_pairs_v1($pdo,$owner,$agent,$cid,$kind,$source['style'],$source['after'],
            [...$source['ratings'],...$links],0,$during?$source['until']:0,$b,$user,$notes);
        // A correction cannot keep counting after a source disappears or is edited.
        $prune=static fn($ratings,$found)=>array_values(array_filter($ratings,static fn($r)=>
            ($found[$r['question']]['hash']??null)===$r['hash']));
        if($during){
            $b['test']['ratings']=$prune($b['test']['ratings'],$pairs);
            $original=vp3_response_pairs_v1($pdo,$owner,$agent,$cid,$kind,$b['style'],$b['after'],
                [...$b['ratings'],...$links],$source['after'],0,$b,$user);
            $b['ratings']=$prune($b['ratings'],$original);
        }else $b['ratings']=$prune($b['ratings'],$pairs);
    }
    $decision=vp3_response_comparison_v1($b);
    $outcomes=vp3_outcome_snapshot_v1($pdo,$user,$agent,$cid,$during?$original:$pairs,$during?$pairs:[],
        $phase==='paused'?vp3_response_initial_v1($stamp):$b,$during,$decision);
    if(isset($b['recovered']))$outcomes['can_keep']=false;
    if($focus!=='')$outcomes['can_share']=false;
    $decision['can_keep']=$outcomes['can_keep'];
    $signals=vp3_adapt_signals_v1($pairs,$notes,$during?$b['test']['ratings']:$b['ratings'],$outcomes);
    if($reviewSignals!==null)$reviewSignals=$signals;
    $idea=vp3_adapt_proposal_v1($kind,$b,$signals,$outcomes);
    $monitor=$outcomes['monitor'];
    if(isset($b['recovered']))$outcomes['assessment']='The trial ended early. The saved approach is in use again.';
    if($monitor){
        $monitor['can_notify']=$focus===''&&$access['activity_mode']==='proactive'&&vp3_monitor_feed_v1($pdo,$owner,$agent,$cid);
        $outcomes['monitor']=$monitor;
    }
    if(in_array($op,['tasks','offers','track','untrack','share','borrow'],true))$require(!$rebound&&$phase!=='paused');
    if($op==='tasks'){
        $require(in_array($phase,['learning','trial'],true));
        $used=array_column($links,'task');
        $outcomes['options']=array_values(array_filter(vp3_outcome_tasks_v1($pdo,$user,$agent,$cid),
            static fn($task)=>!in_array($task['id'],$used,true)));
    }
    if($op==='offers'){
        $require($phase==='learning');
        $outcomes['offers']=array_values(array_filter(vp3_outcome_roster_v1($pdo,$user,$agent,$scope,$cid,true),
            static fn($offer)=>$offer['kind']!==$kind&&$offer['style']!==$b['style']));
    }
    $feedback=!$rebound&&$phase==='learning'?(vp3_everyday_recent_v1($pdo,$user,$agent,$cid,$scope,$kind,$b)[0]??null):null;
    if($mutate){
        $require(!$rebound||$op==='forget');
        $t=$b['test'];$wanted=$input['style']??null;
        // Promote the prior release's benchmark on the first explicit change.
        // A read never updates settings, and history rollover cannot erase a saved benchmark.
        if(!isset($b['monitor'])&&($legacy=vp3_monitor_saved_v1($b)))$b['monitor']=$legacy;
        if(isset($input['outcome_revision'])||($op==='keep'&&($outcomes['groups']||$links))||$op==='track')
            $require(($input['outcome_revision']??null)===$outcomes['revision']);
        if(in_array($op,['correct','acknowledge','revisit','notify'],true)){
            $require($phase==='learning'&&$monitor!==null);
            if($op==='notify'){
                $require(is_bool($input['enabled']??null)&&(!$input['enabled']||$monitor['can_notify']));
            }else{
                $require($monitor['token']!==null&&$monitor['token']===($input['token']??null));
                if($op==='correct'){$require(!empty($monitor['suggested']));$wanted=$monitor['suggested'];}
            }
        }
        if(in_array($op,['preview_idea','skip_idea'],true)){
            $require($idea!==null&&$idea['token']===($input['token']??null));
            if($op==='skip_idea')$b['quiet_idea']=$idea['token'];
            else $wanted??=$idea['style'];
            if($feedback&&$feedback['change']===$idea['style']&&$feedback['focus']===$focus)$b['seen']=$feedback['reply'];
        }
        if(in_array($op,['accept_feedback','skip_feedback'],true)){
            $require($feedback!==null&&($input['feedback']??null)===$feedback['reply']);
            $require($op==='skip_feedback'||$feedback['focus']===$focus);
            $b['seen']=$feedback['reply'];
            $wanted=$feedback['change'];
        }
        if($op==='borrow'){
            $require($phase==='learning');
            $offer=vp3_outcome_offer_v1($pdo,$user,$agent,$scope,$cid,$kind,$input['donor']??null,$input['token']??null);
            $wanted=$offer['style'];$progress['from']=['kind'=>$offer['kind'],'token'=>$offer['token']];
        }
        switch($op){
            case 'notify':
                $b['monitor']['notify']=$input['enabled'];break;
            case 'acknowledge':case 'revisit':
                $require($monitor['attention']===($op==='acknowledge'));
                $b['monitor']['quiet']=$op==='acknowledge'?$monitor['token']:null;break;
            case 'track':
                $require(in_array($phase,['learning','trial'],true)&&count($outcomes['tracked'])<5);
                $id=$input['task']??null;$reply=$input['reply']??null;
                $require(is_int($id)&&is_int($reply)&&!in_array($id,array_column($links,'task'),true)
                    &&!in_array($reply,array_column($links,'reply'),true));
                $pair=array_column($pairs,null,'reply')[$reply]??null;
                $require($pair!==null&&$pair['hash']===($input['hash']??null)&&!$pair['signal']);
                $task=vp3_outcome_tasks_v1($pdo,$user,$agent,$cid,[$id])[$id]??null;
                $require($task!==null&&$task['key']===($input['key']??null)&&in_array($task['status'],['open','in_progress','waiting'],true));
                $progress['links'][]=['reply'=>$reply,'hash'=>$pair['hash'],'task'=>$id,'key'=>$task['key'],'period'=>$during?'during':'before'];
                break;
            case 'untrack':
                $idx=array_search($input['reply']??null,array_column($links,'reply'),true);
                $require($idx!==false);
                array_splice($progress['links'],$idx,1);
                break;
            case 'share':
                $require(is_bool($input['shared']??null)&&(!$input['shared']||$outcomes['can_share']));
                $progress['shared']=$input['shared'];
                break;
            case 'rate':case 'remove':
                $require(in_array($phase,['learning','trial','review'],true));
                $entry=null;
                foreach($pairs as $pair)if($pair['reply']===($input['reply']??null)&&$pair['hash']===($input['hash']??null))$entry=$pair;
                $require($entry!==null);
                $ratings=$during?$t['ratings']:$b['ratings'];
                $pos=array_search($entry['question'],array_column($ratings,'question'),true);
                if($op==='remove'){
                    $require($pos!==false);
                    array_splice($ratings,$pos,1);
                }else{
                    $require($phase!=='review'||$pos!==false);
                    $choice=$input['choice']??null;
                    if(!in_array($choice,['helpful','short','next','proof','example','detail','unused'],true))throw new InvalidArgumentException('Choose a rating.',422);
                    unset($entry['private_play'],$entry['at'],$entry['signal'],$entry['source']);$entry['choice']=$choice;
                    if($pos===false){
                        if(!$during&&count($ratings)>=5)$require($entry['question']>min(array_column($ratings,'question')));
                        $ratings[]=$entry;
                    }else $ratings[$pos]=$entry;
                    usort($ratings,static fn($a,$b)=>$b['question']<=>$a['question']);
                    $ratings=array_slice($ratings,0,5);
                }
                if(!$during&&$focus===''){
                    require_once __DIR__.'/agent-preferences-v1.php';
                    vp3_pref_rate_v1($pdo,$owner,$agent,$cid,$scope,$entry,$op==='remove'?null:$choice);
                }
                if($during){
                    $b['test']['ratings']=$ratings;
                    if($phase==='trial'&&count($ratings)>=2&&$ratings[0]['choice']!=='helpful'&&$ratings[1]['choice']!=='helpful')
                        $b['recovered']='ratings';
                    // Withdrawing a rating cannot silently restart a stopped experiment.
                    $b['test']['ended']=$phase==='review'||vp3_response_phase_v1($b,$now)==='review';
                }else $b['ratings']=$ratings;
                break;
            case 'settle':$require(isset($b['recovered']));break;
            case 'skip_feedback':case 'skip_idea':break;
            case 'preview_idea':
            case 'accept_feedback':case 'correct':case 'preview':case 'revise':case 'borrow':
                $require($op==='revise'?$during:($phase==='learning'||($op==='preview_idea'&&isset($b['recovered']))));
                if(!is_string($wanted)||!isset($styles[$wanted])||$wanted===$b['style']||$wanted===($t['style']??null))
                    throw new InvalidArgumentException('Choose a different approach.',422);
                if($during)vp3_response_record_v1($b,'revised',$t['style'],$now,$outcomes['basis']);
                if($monitor&&$monitor['token']){
                    $b['monitor']['repair']=['metric'=>$monitor['metric'],'token'=>$monitor['token']];
                }elseif(isset($b['monitor']))$b['monitor']['repair']=null;
                $b['test']=['style'=>$wanted,'after'=>vp3_response_fence_v1($pdo,$cid),'started'=>0,'until'=>0,'ended'=>false,'ratings'=>[]];
                break;
            case 'start':
                $require($phase==='preview');
                // A preview cannot silently turn into a repair or start after the concern has gone away.
                $require(($b['monitor']['repair']['token']??null)===($monitor['token']??null));
                if($progress['from']){
                    $from=$progress['from'];
                    $offer=vp3_outcome_offer_v1($pdo,$user,$agent,$scope,$cid,$kind,$from['kind'],$from['token']);
                    $require($offer['style']===$t['style']);$progress['from']=null;
                }
                $b['test']['after']=vp3_response_fence_v1($pdo,$cid);
                $b['test']['started']=$now;$b['test']['until']=$now+VP3_PERSONAL_WEEK_V1;
                break;
            case 'dismiss':
                $require($phase==='preview');
                vp3_response_record_v1($b,'dismissed',$t['style'],$now);
                if(isset($b['monitor']['repair']))$b['monitor']['quiet']=$b['monitor']['repair']['token'];
                $b['test']=null;break;
            case 'restore':case 'keep':
                $require($during&&($op==='restore'||$decision['can_keep']));
                vp3_response_record_v1($b,$op==='keep'?'kept':'restored',$t['style'],$now,$outcomes['basis']);
                if($op==='keep'){
                    if($focus!==''){$b['undo_follow']=$b['follow'];$b['follow']=false;}
                    $b['previous']=$b['style'];$b['style']=$t['style'];
                    $next=vp3_monitor_benchmark_v1($b['history'][0],$outcomes['groups']);
                    if($next){
                        if(isset($b['monitor']))$next['previous']=array_intersect_key($b['monitor'],array_flip(['at','style','bench']));
                        $next['notify']=$b['monitor']['notify']??false;
                        $next['sent']=$b['monitor']['sent']??null;
                        $b['monitor']=$next;
                    }else unset($b['monitor']);
                }
                $b['test']=null;$b['ratings']=[];$b['after']=vp3_response_fence_v1($pdo,$cid);
                break;
            case 'undo':
                $require($phase==='learning'&&$b['previous']!==null);
                vp3_response_record_v1($b,'undo',$b['previous'],$now);
                $prior=$b['monitor']['previous']??null;
                if($prior){
                    $b['monitor']=$prior+['quiet'=>null,'notify'=>false,'sent'=>null,'repair'=>null,'previous'=>null];
                }else unset($b['monitor']);
                if($focus!==''){$b['follow']=$b['undo_follow'];$b['undo_follow']=false;}
                $b['style']=$b['previous'];$b['previous']=null;$b['ratings']=[];$b['after']=vp3_response_fence_v1($pdo,$cid);
                break;
            case 'pause':case 'resume':
                $require(($op==='pause')!==$b['paused']);
                if($t)vp3_response_record_v1($b,'stopped',$t['style'],$now);
                $b['test']=null;$b['paused']=$op==='pause';break;
            case 'forget':
                $b=vp3_response_initial_v1($stamp,vp3_response_fence_v1($pdo,$cid));break;
        }
        if(in_array($op,['forget','keep','restore','undo'],true))$progress=vp3_outcome_empty_v1();
        if(in_array($op,['dismiss','revise','preview_idea','pause'],true)){
            $progress['from']=null;
            $progress['links']=array_values(array_filter($progress['links'],static fn($l)=>$l['period']==='before'));
        }
        if(isset($b['monitor'])&&in_array($op,['pause','dismiss','restore'],true))$b['monitor']['repair']=null;
        if(in_array($op,['keep','restore','undo'],true))unset($b['starts']);
        if($op==='pause'){
            $progress['shared']=false;
            if(isset($b['monitor']))$b['monitor']['notify']=false;
        }
        if($progress!==vp3_outcome_empty_v1())$b['progress']=$progress;
        else unset($b['progress']);
        if(empty($b['test']['ended']))unset($b['recovered']);
        if($focus!==''){
            if($op==='forget')$b+=['focus'=>$focus,'follow'=>true,'undo_follow'=>false];
            if($b['follow']&&!$b['test'])$b['style']=$root['style'];
            $root['activities'][$focus]=$b;
            $b=$root;
        }elseif(isset($b['activities'])){
            foreach($b['activities'] as $key=>$a){
                if($op==='pause'){
                    if($a['test'])vp3_response_record_v1($a,'stopped',$a['test']['style'],$now);
                    $a['test']=null;unset($a['recovered']);
                    if(isset($a['monitor']))$a['monitor']['repair']=null;
                    if(isset($a['progress']))$a['progress']['links']=array_values(array_filter($a['progress']['links'],static fn($l)=>$l['period']==='before'));
                }
                if($a['follow']&&!$a['test'])$a['style']=$b['style'];
                $b['activities'][$key]=$a;
            }
        }
        if($focus===''&&($op==='forget'||(!empty($root['progress']['shared'])&&empty($b['progress']['shared'])))){
            require_once __DIR__.'/agent-strategy-library-v1.php';
            vp3_strategy_detach_v1($pdo,$owner,$agent,$scope,$kind,$root,$op==='forget');
        }
        if($b!==$row['body'])vp3_personal_setting_store_v1($pdo,$owner,$agent,$kind,'response_learning',$revision,$b);
        return vp3_response_learning_v1($pdo,$user,$agent,$cid,$scope,['kind'=>$kind,'operation'=>'open','focus'=>$focus]);
    }
    $t=$b['test'];$phase=vp3_response_phase_v1($b,$now);
    $effective=vp3_response_effective_v1($b,$now);
    $rated=$during?$t['ratings']:$b['ratings'];
    $rec=vp3_response_recommend_v1($rated,$during?$t['style']:$b['style']);
    $rec??=$outcomes['proposal'];
    if(!$idea&&isset($b['quiet_idea']))$rec=null;
    $avoid=vp3_everyday_avoid_v1($b);
    if(isset($b['recovered']))$avoid[$t['style']]='recovered';
    if($rec&&isset($avoid[$rec['style']]))$rec=null;
    $last=$b['history'][0]??null;
    if($rec&&(($phase==='learning'&&($last['decision']??'')==='dismissed'&&$last['to']===$rec['style'])
        ||($during&&$rec['style']===$b['style'])))$rec=null;
    if(!$during&&!empty($monitor['token']))$rec=null;
    $replies=[];$map=array_column($rated,'choice','question');
    // Reserve room for every rating that still counts so the owner can change
    // or withdraw it even after a long series of unanswered review requests.
    $unratedSlots=8-count($map);
    foreach($pairs as $pair){
        $choice=$map[$pair['question']]??null;
        if($choice===null){
            if(!$unratedSlots||$phase==='review'||(count($rated)>=5&&$pair['question']<min(array_keys($map))))continue;
            $unratedSlots--;
        }
        $pair['trackable']=!$pair['signal']&&!in_array($pair['reply'],array_column($links,'reply'),true);
        unset($pair['private_play'],$pair['question'],$pair['signal']);$replies[]=$pair+['choice'=>$choice];
        if(count($replies)>=8)break;
    }
    if($focus!=='')$root['activities'][$focus]=$b;
    return ['kind'=>$kind,'stamp'=>$publicStamp,'focus'=>$focus,'default'=>$root['style'],
        'workflow'=>!$rebound&&$phase!=='paused'&&$op==='open'?vp3_flow_view_v1($pdo,$user,$agent,$cid,$kind,$b):null,
        'activities'=>$root['paused']?[]:vp3_adapt_options_v1($kind,$root,$now),
        'signals'=>$signals['counts'],'idea'=>$idea,'recovered'=>$b['recovered']??null,'revision'=>$revision,'phase'=>$phase,'styles'=>$styles,
        'current'=>$b['style'],'effective'=>$effective,'undo'=>$b['previous'],'candidate'=>$t['style']??null,
        'until'=>$t['until']??0,'remaining'=>max(0,($t['until']??0)-$now),
        'floor'=>$op==='check'?vp3_response_fence_v1($pdo,$cid):null,'recommendation'=>$rec,'comparison'=>$decision,'history'=>$b['history'],
        'feedback'=>$feedback,'avoid'=>$avoid,'outcomes'=>$outcomes,'replies'=>$replies,'rebound'=>$rebound,'prefix'=>vp3_response_prefix_v1($kind,$effective)];
}
