<?php
declare(strict_types=1);
require_once __DIR__.'/agent-discovery-workflows-v1.php';

/**
 * A task is a bounded presentation scope, never a new tool or a saved prompt.
 * Keys are versioned here. Keep at most three per role in the personal setting.
 */
function vp3_adapt_activities_v1(string $kind): array
{
    return match($kind){
        'media'=>['play'=>'Playing songs','discover'=>'Discovering music','mix'=>'Mixes and production'],
        'tasks'=>['create'=>'Creating tasks','list'=>'Reviewing lists','remind'=>'Reminders'],
        'planning'=>['book'=>'Booking meetings','review'=>'Reviewing the calendar'],
        'research'=>['sources'=>'Finding sources','compare'=>'Comparing options'],
        'brainstorm'=>['ideas'=>'Generating ideas','test'=>'Testing an idea'],
        'education'=>['practice'=>'Practice questions','teach'=>'Explaining a topic'],
        'curiosity'=>['explore'=>'Exploring topics','ask'=>'Personal questions'],
        'operator'=>['callback'=>'Returning calls','voicemail'=>'Voicemail'],
        'gmail'=>['summarize'=>'Reviewing email','draft'=>'Drafting replies'],
        'github'=>['reviews'=>'Reviewing changes','checks'=>'Build checks'],
        'coding'=>['debug'=>'Debugging','write'=>'Writing code'],
        'production'=>['shots'=>'Shot lists','schedule'=>'Scheduling production'],
        'profile'=>['intro'=>'Profile introduction','visitor'=>'Visitor questions'],
        'app-suggestions'=>['ideas'=>'App ideas','test'=>'Evaluating apps'],
        'transcripts'=>['summary'=>'Summaries','actions'=>'Follow-up actions'],
        'video'=>['edit'=>'Editing footage','export'=>'Export settings'],
        'image-generator'=>['create'=>'Image concepts','edit'=>'Image edits'],
        'annotation'=>['highlight'=>'Highlighting text','explain'=>'Interpretation'],
        'canvas'=>['build'=>'Creating projects','edit'=>'Revising projects'],
        'mission'=>['plan'=>'Planning milestones','review'=>'Checking progress'],
        'connected-sites'=>['connect'=>'Connecting sites','review'=>'Reviewing changes'],
        'advertising'=>['budget'=>'Budget planning','creative'=>'Ad concepts'],
        'marketing'=>['audience'=>'Choosing an audience','messaging'=>'Campaign messaging'],
        'fitness'=>['progress'=>'Comparing workouts','movement'=>'Practicing a movement'],
        'hardware'=>['parts'=>'Choosing components','test'=>'Testing builds'],
        'commerce'=>['orders'=>'Managing orders','listings'=>'Product listings'],
        'eyes'=>['screen'=>'Shared screens','camera'=>'Camera observations'],
        'location'=>['arrival'=>'Arrival alerts','share'=>'Location sharing'],
        'development'=>['diagnose'=>'Diagnosing issues','improve'=>'Proposing changes'],
        default=>[],
    };
}

/** Prefer a real result over the words of a question. Do not guess between tasks. */
function vp3_adapt_task_v1(string $kind,string $query,array $tool=[]): string
{
    if(isset($tool['music_chat_v1'])&&$kind==='media'){
        $music=$tool['music_chat_v1'];
        return ($music['intent']??(empty($music['autoplay'])?'':'play'))==='play'&&empty($music['playlist'])&&count($music['items']??[])===1?'play':'discover';
    }
    if(isset($tool['tool_receipt'])){
        $r=vp3_tool_receipt_normalize_v1($tool['tool_receipt']);
        if(!$r)return '';
        $task=match($r['capability']){
            'tasks.lists','tasks.manage'=>$r['operation']==='create_task'?'create':'list',
            'reminders.manage'=>'remind',
            'calendar.manage','team_scheduling.manage','scheduling.manage'=>'book',
            'calendar.read'=>'review','music.playlists.manage','music.sessions'=>'discover',
            default=>'',
        };
        if(isset(vp3_adapt_activities_v1($kind)[$task]))return $task;
    }
    if(strlen($query)>650||str_contains($query,"\n"))return '';
    // A role name is an address. In "Brainstorm, test this idea", neither
    // "Brainstorm" nor the object of "test" is a second request for ideas.
    $label=vp3_specialist_catalog_v1()[$kind]['label']??$kind;
    $query=preg_replace('~\A\s*(?:ask\s+|@)?(?:'.preg_quote($label,'~').'|'.preg_quote($kind,'~').')\s*[:,]\s*~iu','',$query);
    if(in_array($kind,['brainstorm','app-suggestions'],true)){
        $query=preg_replace('~\b(test|evaluate|validate) (?:(?:this|the|my|an?|that|these) )?(?:app )?ideas?\b~iu','$1',$query);
    }
    $rules=match($kind){
        'media'=>['play'=>'play(?!list)|playback|song requests?|start the song','discover'=>'discover|recommend|similar|like this|playlist|find|search|suggest|more like','mix'=>'mix(?:es|ing)?|mixdown|mastering|stems?|audio production|eq|vocals?'],
        'tasks'=>['create'=>'(?:add|create|save|make|new) (?:.+ )?(?:tasks?|to-do)|add to my tasks','list'=>'lists?|tasks? (?:are|remain)|review|show my tasks|open tasks','remind'=>'remind(?:ers?| me)'],
        'planning'=>['book'=>'book|reschedule|schedule|appointments?|create a meeting','review'=>'availability|free time|check|show|review|agenda'],
        'research'=>['sources'=>'sources?|references?|citations?|fact[- ]check|verify','compare'=>'compare|comparison|pros and cons|options|versus|vs'],
        'brainstorm','app-suggestions'=>['ideas'=>'ideas?|suggestions?|brainstorm|suggest','test'=>'evaluate|validate|test|experiment'],
        'education'=>['practice'=>'quiz|practice|test me','teach'=>'teach|explain|lesson|how does'],
        'curiosity'=>['explore'=>'explore|discover','ask'=>'ask|question'],
        'operator'=>['callback'=>'call ?backs?|call back|missed call[s]?','voicemail'=>'voicemail[s]?'],
        'gmail'=>['summarize'=>'summari[sz]e|inbox|unread|digest','draft'=>'draft|compose|reply|respond'],
        'github'=>['reviews'=>'review|pull requests?|diff','checks'=>'checks?|workflow|build|ci'],
        'coding'=>['debug'=>'debug|diagnose|error|fix','write'=>'implement|write|generate|create'],
        'production'=>['shots'=>'shots?|scenes?','schedule'=>'schedule|timeline|dates?'],
        'profile'=>['intro'=>'introduction|intro|bio','visitor'=>'visitor|guests?'],
        'transcripts'=>['summary'=>'summarize|summaries|summary|recap','actions'=>'actions?|follow[- ]ups?|decisions?'],
        'video'=>['edit'=>'edit|cut|trim','export'=>'export|render|encode'],
        'image-generator'=>['create'=>'create|generate|design|draw|concept','edit'=>'modify|edit|replace|remove|retouch'],
        'annotation'=>['highlight'=>'highlight|mark','explain'=>'explain|interpret|meaning'],
        'canvas'=>['build'=>'create|build|new','edit'=>'edit|revise|update|modify'],
        'mission'=>['plan'=>'plan|milestones?','review'=>'review|progress|status'],
        'connected-sites'=>['connect'=>'connect|setup|link','review'=>'review|changes?|status'],
        'advertising'=>['budget'=>'spend|budget|cost','creative'=>'creative|copy|concepts?|design'],
        'marketing'=>['audience'=>'audience|segment|target','messaging'=>'message|messaging|copy|slogan'],
        'fitness'=>['progress'=>'compare|progress|tracked time|calories|workout history','movement'=>'practice|form|technique|movement cues?'],
        'hardware'=>['parts'=>'parts?|components?|bill of materials','test'=>'test|diagnose|check|inspect'],
        'commerce'=>['orders'=>'orders?|shipments?|returns?','listings'=>'listings?|descriptions?|catalog'],
        'eyes'=>['screen'=>'screen|screenshots?','camera'=>'camera|feed|live stream'],
        'location'=>['arrival'=>'arrival|arrive|geofence','share'=>'share|sharing'],
        'development'=>['diagnose'=>'diagnose|debug|failure|problem','improve'=>'improve|upgrade|propose'],
        default=>[],
    };
    $found='';
    foreach($rules as $id=>$rx){
        if(!preg_match('~\b(?:'.$rx.')\b~iu',$query))continue;
        if($found!=='')return '';
        $found=$id;
    }
    return $found;
}

/** Parse an entire, single feedback utterance. Never interpolate its text in a cue. */
function vp3_adapt_language_v1(string $text,?string $kind): ?array
{
    $q=str_replace(['’','‘'],["'","'"],$text);
    if(str_contains($q,"\n")||strpbrk($q,'<>"{};/')!==false)return null;
    if(preg_match('~^(?:what (?:should|do|can) i do|where did|next step$|(?:the )?sources?$|just play (?:it|the song|the music)$)~u',$q))return null;
    $task='';
    $scopes=[
        'media:play'=>'(?:i ask (?:you )?to )?play (?:a song|songs|music)|song requests?|playing (?:songs|music)|playback',
        'media:discover'=>'music recommendations|discovering music|finding songs',
        'media:mix'=>'mix(?:es|ing)?|production advice|mix (?:reviews|feedback)|mastering|i ask (?:you )?about (?:my |a )?mix(?:es)?|(?:you )?review(?:ing)? (?:my |a )?mix(?:es)?',
        'tasks:create'=>'creating tasks|task creation|(?:i )?add a task',
        'tasks:list'=>'my lists|reviewing (?:my )?lists',
        'research:sources'=>'sources|finding sources|source requests',
        'gmail:draft'=>'drafting (?:email )?replies|email drafts',
        'planning:book'=>'booking meetings|calendar bookings',
    ];
    foreach($scopes as $key=>$pattern){
        if(!preg_match('~^(?:(?:when|for|whenever) (?:'.$pattern.')[, ]+(.+)|(.+?) (?:when|for|whenever) (?:'.$pattern.'))$~uD',$q,$m))continue;
        [$k,$task]=explode(':',$key);
        if($kind!==null&&$kind!==$k)return null;
        $kind=$k;$q=$m[1]?:$m[2];break;
    }
    $q=preg_replace("~^(?:please[, ]+)?(?:(?:can|could|would|will) you (?:please )?|i(?:'d| would) (?:like|prefer) (?:you to |to see )?|i (?:prefer|need|want) (?:you to |to see )?|next time[, ]+|from now on[, ]+)?~u",'',$q);
    $q=preg_replace('~[, ]+(?:please|next time|from now on)$~u','',$q);
    if(preg_match("~^(?:(?:skip (?:the )?(?:long )?explanations?|(?:don't|do not) explain|no (?:more )?explanations?)(?:[,. ]+(?:and )?just play (?:it|the song|the music))?|just play (?:it|the song|the music)(?: without (?:an? )?explanation)?)$~uD",$q)
        &&($task==='play'||($kind==='media'&&str_starts_with($q,'just play'))))return ['media','short','play'];
    $patterns=[
        'detail'=>"(?:go|dig) (?:a (?:bit|little) )?deeper|(?:explain (?:it|this|that) in |give me |include |use |provide )?(?:more |much more |a (?:bit|little) more )detail(?:s|ed (?:advice|answers?|feedback))?|(?:give me )?(?:a )?(?:deeper|more detailed) (?:explanation|analysis|review)|(?:that|this|it) (?:was|is) too (?:brief|short|shallow)",
        'short'=>"(?:(?:make|keep) (?:that|it|this|(?:your |the )?(?:answer|reply|response)s?) |(?:be |give me |use )?)(?:(?:a (?:bit|little|lot) |much )?(?:more )?(?:concise|shorter|short|brief|briefer|succinct))(?: (?:answers?|replies|responses?|version))?|(?:get|go) (?:straight|right) to the point|(?:just )?(?:give me |show me )?(?:the )?(?:bottom line|short version|key points|answer only)|(?:that|this|it) (?:was|is) (?:way |much )?too (?:long|wordy)|less detail|fewer words|cut (?:out )?the explanation",
        'proof'=>"(?:show|give|include|cite|add|link|provide|use|back (?:it|that) up with)(?: me)? (?:the |your |some |reliable |actual |supporting )?(?:sources?|evidence|references|proof|citations|links)(?: (?:for (?:that|this)|you used))?|(?:some |more )?(?:evidence|citations|references|sources)|where did (?:that|this) (?:come from|information come from)",
        'next'=>"(?:show |give |tell )?(?:me )?(?:what (?:i should |to )do (?:next|first)|(?:the |one |a )?(?:specific |practical |actionable |clear |concrete )?(?:next step|first step))|what (?:do|should|can) i do (?:next|first)",
        'example'=>"(?:walk me through|give me|show me|illustrate (?:it|that) with|include|use|add|provide) (?:a |an |one |me )?(?:simple |worked |practical |real[- ]world |concrete )?(?:examples?|sample)|(?:a |an |one )?(?:worked |concrete |practical )?example",
    ];
    foreach($patterns as $style=>$rx)if(preg_match('~^(?:'.$rx.')$~uD',$q))
        return $task!==''?[$kind,$style,$task]:[$kind,$style];
    return null;
}

function vp3_adapt_styles_v1(string $kind,string $focus): array
{
    $styles=vp3_response_styles_v1($kind);
    if($kind==='media'&&$focus==='play'){
        $styles['short']['cue']='For a playable song, show the player and a brief start message. Keep errors and unavailable tracks visible.';
        $styles['next']['cue']='Suggest the closest playable match and explain any uncertainty in one sentence.';
    }
    if($kind==='media'&&$focus==='mix'){
        $styles['detail']['cue']='Give a detailed mix review covering balance, dynamics and space. Explain each recommendation and a level-matched listening test. Be explicit about any missing audio.';
        $styles['example']['cue']='Walk through an example mix adjustment, why it helps and how to compare it at equal volume. Label hypothetical details.';
        $styles['proof']['cue']='Explain what you can verify about the mix, what is uncertain and how to check it by listening. Never claim to have heard unavailable audio.';
        $styles['next']['cue']='Suggest one reversible mix adjustment, what to listen for and how to compare before and after.';
    }
    return $styles;
}

/** A single revision and owner lock cover the default and its overrides.
 * Old profiles have no optional keys and remain valid without a migration. */
function vp3_adapt_valid_v1(string $kind,array &$b,bool $child): bool
{
    if(array_key_exists('workflow',$b)){
        if(!vp3_flow_valid_v1($b['workflow'],$kind==='media'&&($b['focus']??null)==='play'))return false;
        unset($b['workflow']);
    }
    if($child){
        if(!is_string($b['focus']??null)||!isset(vp3_adapt_activities_v1($kind)[$b['focus']])
            ||!is_bool($b['follow']??null)||!is_bool($b['undo_follow']??null)
            ||!empty($b['monitor']['notify'])||!empty($b['progress']['shared']))return false;
        unset($b['focus'],$b['follow'],$b['undo_follow']);
    }
    if(array_key_exists('activities',$b)){
        if($child||!is_array($b['activities'])||count($b['activities'])>3)return false;
        foreach($b['activities'] as $id=>$a){
            if(!is_string($id)||!is_array($a)||($a['focus']??null)!==$id||($a['stamp']??null)!==($b['stamp']??null)
                ||!vp3_response_valid_v1($kind,$a,true))return false;
        }
        unset($b['activities']);
    }
    if(array_key_exists('quiet_idea',$b)){
        if(!is_string($b['quiet_idea'])||!preg_match('/^[0-9a-f]{64}$/D',$b['quiet_idea']))return false;
        unset($b['quiet_idea']);
    }
    if(array_key_exists('recovered',$b)){
        if(empty($b['test']['ended'])||!in_array($b['recovered'],['ratings','corrections','failures','decline'],true))return false;
        unset($b['recovered']);
    }
    return true;
}

function vp3_adapt_select_v1(array $root,string $focus): array
{
    if($focus==='')return $root;
    if(isset($root['activities'][$focus]))return $root['activities'][$focus];
    $child=vp3_response_initial_v1($root['stamp'],$root['after']);
    $child['style']=$root['style'];
    // Only evidence matching this activity survives the pair check on open.
    $child['ratings']=$root['ratings'];
    foreach(['seen','starts'] as $key)if(isset($root[$key]))$child[$key]=$root[$key];
    return $child+['focus'=>$focus,'follow'=>true,'undo_follow'=>false];
}

function vp3_adapt_stamp_v1(string $stamp,string $focus): string
{
    return $focus===''?$stamp:hash('sha256',$stamp."\0".$focus);
}

/** A task-specific trial never trains the default, or another task.
 * Baseline turns from before the first override keep their original marker. */
function vp3_adapt_matches_v1(array $profile,array $marker): bool
{
    $focus=$profile['focus']??'';
    $activity=$marker['activity']??'';
    return $focus!==''?$activity===$focus:empty($marker['local']);
}

function vp3_adapt_options_v1(string $kind,array $root,int $now): array
{
    $options=[];
    foreach(vp3_adapt_activities_v1($kind) as $key=>$title){
        $a=$root['activities'][$key]??null;
        $options[$key]=['label'=>$title,'phase'=>$a?vp3_response_phase_v1($a,$now):'learning',
            'override'=>$a&&!$a['follow'],'style'=>$a?vp3_response_effective_v1($a,$now):$root['style']];
    }
    return $options;
}

/** Only visible, validated pairs contribute. Hash comparisons are temporary.
 * A retry requires the same request after an unsuccessful action. No elapsed
 * time, passive browsing or silence is used to infer rejection. */
function vp3_adapt_signals_v1(array $pairs,array $notes,array $ratings,array $outcomes): array
{
    $signals=['corrections'=>0,'retries'=>0,'completed'=>0,'unused'=>0];
    $styles=[];$evidence=[];$last=null;
    foreach(array_reverse($pairs) as $p){
        $hash=$notes['requests'][$p['question']]??null;
        if($hash&&$last&&$last['hash']===$hash&&$last['metric']===($p['signal']['metric']??null)){
            $signals['retries']++;$evidence[]=['retry',$last['id'],$p['reply']];
        }
        $last=$hash&&in_array($p['signal']['state']??null,['failed','clarification'],true)
            ?['hash'=>$hash,'metric'=>$p['signal']['metric'],'id'=>$p['reply']]:null;
    }
    foreach($notes['changes']??[] as $reply=>$v){
        if(!isset($pairs[$v['question']]))continue;
        $styles[$reply]=$v['style'];$evidence[]=['change',$v['id'],$reply,$v['style']];
    }
    foreach($ratings as $r){
        if(!isset($pairs[$r['question']])||($pairs[$r['question']]['hash']??null)!==$r['hash'])continue;
        if($r['choice']==='unused'){
            $signals['unused']++;$evidence[]=['unused',$r['reply']];
        }elseif($r['choice']!=='helpful'){
            $styles[$r['reply']]=$r['choice'];$evidence[]=['rating',$r['reply'],$r['choice']];
        }
    }
    $signals['corrections']=count($styles);
    foreach($outcomes['groups'] as $g)$signals['completed']+=$g['before'][0]+$g['during'][0];
    return ['counts'=>$signals,'choices'=>array_count_values($styles),'evidence'=>$evidence];
}

/** Propose a concrete presentation change, never an action. There is no
 * provider call here. The only configurable output is a fixed style key. */
function vp3_adapt_proposal_v1(string $kind,array $b,array $signals,array $outcomes): ?array
{
    if($b['paused']||($b['test']&&!isset($b['recovered'])))return null;
    $counts=$signals['counts'];$votes=$signals['choices'];
    arsort($votes);$top=array_key_first($votes);
    $focus=$b['focus']??'';
    $task=vp3_adapt_activities_v1($kind)[$focus]??vp3_specialist_catalog_v1()[$kind]['label'];
    $why='';$wanted=null;
    if(isset($b['recovered'])){
        $why=match($b['recovered']){
            'ratings'=>'Two consecutive ratings indicated the trial was unhelpful.',
            'corrections'=>'You corrected two consecutive replies during the trial.',
            'decline'=>'Comparable results fell below the previous completion rate.',
            default=>'Two consecutive attempts at the same operation failed.',
        };
        $wanted=$top??'next';
    }elseif($top&&$top!==$b['style']&&$votes[$top]>=2&&count(array_keys($votes,$votes[$top],true))===1){
        $why='You requested the same change on '.$votes[$top].' separate replies.';$wanted=$top;
    }elseif($counts['retries']>=2){
        $why='You retried '.$counts['retries'].' requests after an unsuccessful attempt.';$wanted='example';
    }elseif($counts['unused']>=2){
        $why='You marked '.$counts['unused'].' suggestions as unused.';$wanted='next';
    }elseif(!empty($outcomes['proposal'])){
        $why=$outcomes['proposal']['reason'];$wanted=$outcomes['proposal']['style'];
    }else return null;
    $blocked=vp3_everyday_avoid_v1($b);
    $blocked[$b['style']]=true;
    if($b['test'])$blocked[$b['test']['style']]=true;
    if(($b['history'][0]['decision']??'')==='dismissed')$blocked[$b['history'][0]['to']]=true;
    $choice=null;
    foreach([$wanted,'next','example','proof','short','detail'] as $style){
        if(!isset($blocked[$style])){$choice=$style;break;}
    }
    if(!$choice)return null;
    $cue=vp3_adapt_styles_v1($kind,$focus)[$choice]['cue'];
    $token=hash('sha256',json_encode([$kind,$focus,$b['stamp'],$b['after'],$choice,$why,$signals['evidence'],
        $outcomes['proposal']?array_column($outcomes['rows'],'reply'):[]],JSON_THROW_ON_ERROR));
    return ($b['quiet_idea']??null)===$token?null:['token'=>$token,'style'=>$choice,'label'=>$task,'why'=>$why,'cue'=>$cue];
}

/** A stopped trial is a review, never an automatic adoption. Fixed server
 * evidence is checked again before any new request uses the overlay. */
function vp3_adapt_guard_v1(PDO $pdo,array $user,int $agent,int $cid,string $kind,array $b,int $now): array
{
    $trial=$b['test'];
    if(!$trial||!$trial['started']||$trial['ended']||$now>=$trial['until']||$b['paused'])return $b;
    $uid=(int)$user['id'];$links=$b['progress']['links']??[];$notes=[];
    $pairs=vp3_response_pairs_v1($pdo,$uid,$agent,$cid,$kind,$trial['style'],$trial['after'],
        [...$trial['ratings'],...$links],0,$trial['until'],$b,$user,$notes);
    $why=null;
    $votes=array_values(array_filter($trial['ratings'],static fn($r)=>($pairs[$r['question']]['hash']??null)===$r['hash']));
    if(count($votes)>1&&$votes[0]['choice']!=='helpful'&&$votes[1]['choice']!=='helpful')$why='ratings';
    $priorCorrection=false;
    foreach($pairs as $p){
        $corrected=isset($notes['changes'][$p['reply']]);
        if($priorCorrection&&$corrected){$why='corrections';break;}
        $priorCorrection=$corrected;
    }
    // Skip task and baseline lookups for presentation-only conversations.
    if(!$why&&($links||array_filter(array_column($pairs,'signal')))){
        $tasks=vp3_outcome_tasks_v1($pdo,$user,$agent,$cid,array_column($links,'task'));
        $seen=[];$prev=[];
        $original=vp3_response_pairs_v1($pdo,$uid,$agent,$cid,$kind,$b['style'],$b['after'],
            [...$b['ratings'],...$links],$trial['after'],0,$b,$user);
        $before=vp3_outcome_summary_v1($original,$links,$tasks,$seen);
        $during=vp3_outcome_summary_v1($pairs,$links,$tasks,$seen);
        foreach($during['rows'] as $r){
            if(in_array($r['state'],['pending','clarification'],true))continue;
            $key=$r['metric'];$failed=$r['state']==='failed';
            if($failed&&($prev[$key]??false)){$why='failures';break;}
            $prev[$key]=$failed;
        }
        foreach($during['series'] as $key=>[$success,$count]){
            [$prior,$total]=$before['series'][$key]??[0,0];
            if($total>=3&&$count>=3&&$count-$success>=2&&$success*$total<$prior*$count)$why='decline';
        }
    }
    if($why){$b['test']['ended']=true;$b['recovered']=$why;}
    return $b;
}
