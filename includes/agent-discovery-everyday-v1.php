<?php
declare(strict_types=1);

require_once __DIR__.'/agent-discovery-adaptation-v1.php';

/** Only server evidence or a single unambiguous owner request can select a
 * presentation preference. This never routes a command or grants a capability. */
function vp3_everyday_route_v1(string $query,array $tool=[]): ?array
{
    $q=trim($query);
    if($q===''||preg_match('/\AHelp me with [^\n]+\. [^\n]+\n\n/u',$q))return null;
    if(isset($tool['music_chat_v1']))return ['media','player'];
    if(isset($tool['tool_receipt'])){
        $r=vp3_tool_receipt_normalize_v1($tool['tool_receipt']);
        if(!$r)return null;
        $kind=match(explode('.',$r['capability'])[0]){
            'tasks','reminders'=>'tasks','calendar','scheduling','team_scheduling'=>'planning',
            'music','youtube','media'=>'media','transcripts'=>'transcripts','images'=>'image-generator',
            'github'=>'github','email','gmail'=>'gmail','research'=>'research','workflows'=>'mission',
            'profile'=>'profile','connected_sites'=>'connected-sites','operator'=>'operator',
            'marketing'=>'marketing','advertising'=>'advertising','commerce'=>'commerce',
            default=>null
        };
        return $kind?[$kind,'receipt']:null;
    }
    if(!empty($tool['handled']))return null;
    foreach(vp3_specialist_catalog_v1() as $kind=>$s){
        $label=preg_quote($s['label'],'~');
        if(preg_match('~\A(?:ask\s+|@)?(?:'.$label.'|'.preg_quote($kind,'~').')\s*[:,]\s*\S~iu',$q))
            return [$kind,'named'];
    }
    // No fuzzy fallback on compound requests, copied documents or bare pronouns.
    if(strlen($q)>650||str_contains($q,"\n")||preg_match('/\A[>"\x27\[\{]|https?:\/\//iu',$q))return null;
    $signals=[
        'production'=>'production (?:plan|schedule|brief)|shot list|film shoot',
        'tasks'=>'tasks?|to[- ]do(?: list)?|shopping list|remind me|reminders?',
        'planning'=>'calendar|appointments?|schedule (?:a |my |the )?(?:meeting|week|day)|time slots?',
        'research'=>'research|fact[- ]check|verify (?:this|the) claim|find sources?',
        'brainstorm'=>'brainstorm|generate ideas|give me (?:some )?ideas',
        'education'=>'teach me|quiz me|practice question|lesson plan|tutor me',
        'curiosity'=>'curiosity|what should i explore|ask me (?:a question|about)',
        'profile'=>'my (?:public )?profile|visitor chat|profile agent',
        'media'=>'songs?|playlists?|mix feedback|(?:my|the|this|a) mix(?:down)?|mixing|mastering|audio stems?|music production|listen to|play music|music library|play (?!a role\b).+',
        'gmail'=>'gmail|e-?mails?|my inbox','github'=>'github|pull requests?|pr #?\d+|failing checks?',
        'coding'=>'debug|refactor|my code|write (?:a |some )?(?:code|function|script)|php|javascript|python',
        'app-suggestions'=>'app (?:ideas?|suggestions?)|suggest an app|what app should',
        'transcripts'=>'transcripts?|transcribe|transcription',
        'video'=>'(?:edit|cut|trim) (?:this |the |my )?video|video (?:edit|clip|cut)|rough cut',
        'image-generator'=>'(?:create|make|generate|draw|design) (?:me )?(?:an? |this )?(?:image|picture|illustration|portrait|logo)|image prompt',
        'annotation'=>'annotate|annotations?|highlight this passage',
        'canvas'=>'canvas (?:apps?|projects?|preview)|my canvas|in canvas',
        'mission'=>'missions?|workflow milestones?',
        'connected-sites'=>'connected (?:sites?|websites?)|site connection',
        'advertising'=>'ad (?:budget|campaigns?|spend)|advertising|advertisements?',
        'marketing'=>'marketing|target audience|brand positioning',
        'fitness'=>'vp3 fitness|workouts?|exercise technique|exercise form|tracked workout time',
        'hardware'=>'hardware|device kit|bill of materials|circuit board',
        'commerce'=>'product listing|customer orders?|my orders|store inventory',
        'eyes'=>'agent eyes|my screen|screenshot|camera feed',
        'location'=>'location|arrival alerts?|geofences?|when i arrive',
        'operator'=>'voicemail|missed calls?|call back|phone calls?|callbacks?',
        'development'=>'agent development|improve my agent|develop my agent|\/develop',
    ];
    $one=null;
    foreach(array_intersect_key($signals,vp3_specialist_catalog_v1()) as $k=>$words){
        if(!preg_match('~(?<![\pL\pN])(?:'.$words.')(?![\pL\pN])~iu',$q))continue;
        if($one!==null)return null;
        $one=$k;
    }
    return $one!==null?[$one,'request']:null;
}

/** Deliberately small, full utterances. Never turn arbitrary user prose, a
 * quote or an assistant message into a new instruction. */
function vp3_everyday_correction_v1(string $query): ?array
{
    if(strlen($query)>250||preg_match('/[\r\n]/',$query))return null;
    $q=trim((string)preg_replace('/\s+/u',' ',mb_strtolower($query))," \t\n\r.!?");
    $q=preg_replace('/^please[, ]+/','',$q);
    if(preg_match('/^(?:(?:stop giving me explanations|don[’\x27]t explain|no explanations?)(?: when i ask (?:you )?to play (?:a song|music))?[,. ]+)?just play (?:it|the song|the music)$/u',$q)
        &&$q!=='just play it'&&$q!=='just play the song'&&$q!=='just play the music')return ['media','short','play'];
    $kind=null;
    if(preg_match('/^([a-z &-]+)[:,] (.+)$/D',$q,$matches)){
        foreach(vp3_specialist_catalog_v1() as $id=>$s)if(in_array($matches[1],[$id,mb_strtolower($s['label'])],true))$kind=$id;
        if(!$kind)return vp3_adapt_language_v1($q,null);
        $q=preg_replace('/^please /','',$matches[2]);
    }
    $choice=match($q){
        'too long','shorter please','keep it short','keep it shorter','be more concise','be brief','make it shorter','stop overexplaining','give me shorter answers','just give me the answer','keep your answers short'=>'short',
        'show the evidence','show me the evidence','cite your sources','show your sources','give me sources','i need evidence'=>'proof',
        'give me a next step','give me a concrete next step','tell me what to do next','i need a next step'=>'next',
        'show me an example','give me an example','give me a worked example','use an example','i need an example'=>'example',
        default=>null
    };
    return $choice?[$kind,$choice]:vp3_adapt_language_v1($q,$kind);
}

function vp3_everyday_profile_v1(PDO $pdo,array $user,int $aid,string $scope,string $kind): ?array
{
    $access=vp3_specialist_runtime_access_v1($pdo,$user,$kind);
    if(empty($access['allowed'])||empty($access['ready'])||empty($access['rail_visible']))return null;
    $stamp=vp3_response_stamp_v1($scope,$access);
    $row=vp3_personal_setting_read_v1($pdo,(int)$user['id'],$aid,$kind,'response_learning');
    $b=$row['revision']?$row['body']:vp3_response_initial_v1($stamp);
    return vp3_response_valid_v1($kind,$b)&&$b['stamp']===$stamp&&!$b['paused']?$b:null;
}

/** A short correction can refer only to the immediately preceding verified
 * owner turn. Intervening feed items, other speakers and stale trials break it. */
function vp3_everyday_previous_v1(PDO $pdo,int $uid,int $cid,int $mid): ?array
{
    $q=$pdo->prepare('SELECT id,role,user_id,context_json,message FROM chat_messages WHERE conversation_id=? AND id<? ORDER BY id DESC LIMIT 2');
    $q->execute([$cid,$mid]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    if(count($rows)!==2)return null;
    [$a,$u]=$rows;
    $ctx=json_decode($a['context_json']??'',true,32);
    $input=json_decode($u['context_json']??'{}',true,16);
    $m=$ctx['everyday_learning_v1']??null;
    $player=($m['source']??null)==='player'&&!empty($ctx['music_chat_v1']['result_id']);
    if($a['role']!=='assistant'||$a['user_id']!==null||$u['role']!=='user'||(int)$u['user_id']!==$uid
        ||!is_array($m)||!is_array($input)||($ctx['chat_user_message_id']??null)!==(int)$u['id']
        ||!($player?vp3_everyday_private_pair_v1($ctx,$input):vp3_everyday_clean_v1($ctx,$input))||!empty($m['change'])
        ||(!$player&&($m['request']??null)!==hash('sha256',$u['message']))||trim($a['message'])==='')return null;
    return $m+['reply'=>(int)$a['id'],'question'=>(int)$u['id']];
}

function vp3_everyday_clean_v1(array $ctx,array $input): bool
{
    return empty($ctx['skip_brain_archive'])&&empty($input['skip_brain_archive'])&&vp3_everyday_private_pair_v1($ctx,$input);
}

// Native music turns never enter the brain archive. Only a separately
// confirmed and still visible listening receipt may stand in for that pair.
function vp3_everyday_private_pair_v1(array $ctx,array $input): bool
{
    return empty($ctx['stream_partial'])
        &&!array_intersect(['participant_tasks_v1','participant_id','paired_phone_turn','participant_context'],array_keys($ctx+$input));
}

function vp3_everyday_turn_v1(PDO $pdo,array $user,array $principal,int $aid,int $cid,int $mid,string $query,array $tool=[],bool $songLookup=false): ?array
{
    try{
        if($mid<=0||$cid<=0||(int)($principal['agent_id']??0)!==$aid||vp3_participant_scope_v1()!==null
            ||!has_permission('chat.access',$user)||!knowledge_retrieval_v162_owner_session($user,$principal))return null;
        $feedback=vp3_everyday_correction_v1($query);
        $prev=null;
        if($feedback){
            $prev=vp3_everyday_previous_v1($pdo,(int)$user['id'],$cid,$mid);
            if(!$feedback[0]&&!$prev)return null;
            if($prev&&(($feedback[0]&&$feedback[0]!==$prev['kind'])
                ||(isset($feedback[2])&&$feedback[2]!==($prev['activity']??''))))$prev=null;
            $route=[$feedback[0]??$prev['kind'],'correction'];
        }else $route=$songLookup?['media','player']:vp3_everyday_route_v1($query,$tool);
        // Unrouted private prose may use owner-approved presentation defaults.
        // It does not become a specialist observation or a new tool route.
        if(!$route&&($feedback||$songLookup||!empty($tool['handled'])||isset($tool['tool_receipt'])
            ||trim($query)===''||preg_match('/\AHelp me with [^\n]+\. [^\n]+\n\n/u',trim($query))))return null;
        if(!table_exists('agent_personal_settings_v1'))return null;
        require_once __DIR__.'/agent-discovery-learning-v1.php';
        $policy=vp3_initiative_policy_v1($user,$aid);
        if(empty($policy['enabled'])||($policy['conversation_id']??null)!==$cid||vp3_initiative_binding_agent_v1($policy)!==$aid)return null;
        $user=vp3_initiative_access_v1($pdo,$user,$policy);
        if(!has_permission('chat.access',$user))return null;
        $scope=hash('sha256',json_encode([$policy['revision'],$user['id'],$aid,$cid],JSON_THROW_ON_ERROR));
        if(!$route){
            require_once __DIR__.'/agent-preferences-v1.php';
            $pref=vp3_pref_turn_v1($pdo,(int)$user['id'],$aid,$cid,$scope,$query);
            return $pref?['source'=>'personal','style'=>'standard','preferences_v1'=>$pref]:null;
        }
        [$kind,$source]=$route;
        $b=vp3_everyday_profile_v1($pdo,$user,$aid,$scope,$kind);
        if(!$b)return null;
        $activity=$feedback?($feedback[2]??$prev['activity']??''):($songLookup?'play':vp3_adapt_task_v1($kind,$query,$tool));
        $local=$activity!==''&&isset($b['activities'][$activity]);
        if($local)$b=$b['activities'][$activity];
        if($b['paused']||$mid<=$b['after'])return null;
        $wasActive=vp3_response_phase_v1($b,time())==='trial';
        $b=vp3_adapt_guard_v1($pdo,$user,$aid,$cid,$kind,$b,time());
        // Latch the stop on the next owner request, under the existing owner lock.
        // A concurrent change invalidates this write. Never override the new setting.
        if($wasActive&&isset($b['recovered'])&&!$pdo->inTransaction()){
            require_once __DIR__.'/agent-discovery-controls-v1.php';
            $row=vp3_personal_setting_read_v1($pdo,(int)$user['id'],$aid,$kind,'response_learning');
            $focus=$local?$activity:'';
            vp3_discovery_controls_v1($pdo,$user,$aid,$cid,['action'=>'specialist_learning','kind'=>$kind,
                'operation'=>'settle','scope'=>$scope,'focus'=>$focus,'stamp'=>vp3_adapt_stamp_v1($b['stamp'],$focus),
                'learning_revision'=>$row['revision'],'phase'=>'review']);
        }
        $phase=vp3_response_phase_v1($b,time());
        $style=vp3_response_effective_v1($b,time());
        $floor=$phase==='trial'?$b['test']['after']:$b['after'];
        if($mid<=$floor||($prev&&($prev['stamp']!==$b['stamp']||$prev['style']!==$style||$prev['question']<=$floor)))return null;
        if(($prev['source']??null)==='player'){
            $verified=vp3_everyday_starts_v1($pdo,$user,$aid,$cid,$b,$style,$floor,0,0);
            if(($verified[$prev['question']]['reply']??null)!==$prev['reply'])return null;
        }
        $explicit=isset($feedback[2])||($feedback&&$kind==='media'&&$activity!==''&&$phase==='learning');
        $turn=['activity'=>$activity,'local'=>$local,'explicit'=>$explicit,'kind'=>$kind,'source'=>$source,'style'=>$style,'stamp'=>$b['stamp'],'floor'=>$floor];
        if(!$feedback&&($songLookup||(in_array($source,['named','request'],true)&&!($kind==='media'&&$activity==='play')))){
            $music=$source==='player';
            $state=($local||$activity==='')?($b['workflow']??null):null;
            $plan=$state['active']??'normal';
            if(isset($state['previous'])){
                $view=vp3_flow_view_v1($pdo,$user,$aid,$cid,$kind,$b);
                if($view['regressed']){
                    $plan=$state['previous'];
                    if(!$pdo->inTransaction()){
                        require_once __DIR__.'/agent-discovery-controls-v1.php';
                        $row=vp3_personal_setting_read_v1($pdo,(int)$user['id'],$aid,$kind,'response_learning');
                        vp3_discovery_controls_v1($pdo,$user,$aid,$cid,['action'=>'specialist_learning','kind'=>$kind,
                            'operation'=>'workflow','decision'=>'recover','token'=>$view['token'],'scope'=>$scope,'focus'=>$activity,
                            'stamp'=>vp3_adapt_stamp_v1($b['stamp'],$activity),'learning_revision'=>$row['revision'],'phase'=>$phase]);
                    }
                }
            }
            $turn['workflow']=new VP3WorkflowProbeV1($plan,$music);
        }
        // Cross-specialist comparisons apply only to unambiguous private replies.
        // Existing tools, local activity preferences and recovery have precedence.
        if(!$feedback&&!$local&&!$songLookup&&empty($tool['handled'])&&in_array($source,['named','request'],true)
            &&$phase==='learning'&&($b['workflow']['active']??'normal')==='normal'){
            try{
                require_once __DIR__.'/agent-strategy-library-v1.php';
                $test=vp3_strategy_turn_v1($pdo,$user,$aid,$cid,$scope,$kind,$query,$mid);
                if($test)$turn['strategy_v1']=$test;
                elseif($style==='standard'&&!isset($b['monitor'])&&!isset($b['recovered'])){
                    require_once __DIR__.'/agent-preferences-v1.php';
                    $pref=vp3_pref_turn_v1($pdo,(int)$user['id'],$aid,$cid,$scope,$query);
                    if($pref)$turn['preferences_v1']=$pref;
                }
            }catch(Throwable $ignored){
                error_log('Shared strategy unavailable ['.get_class($ignored).'].');
            }
        }
        if($source!=='player')$turn['request']=hash('sha256',$query);
        if($feedback)$turn+=['change'=>$feedback[1],'target'=>$prev['reply']??0];
        return $turn;
    }catch(Throwable $e){
        // Unavailable learning must never interrupt the original action.
        error_log('Everyday specialist preference unavailable ['.get_class($e).'].');
        return null;
    }
}

function vp3_everyday_context_v1(array $context,?array $turn): array
{
    if(!$turn||!in_array($turn['source'],['named','request','personal'],true))return $context;
    if($turn['source']==='personal'&&!(($turn['preferences_v1']??null) instanceof VP3PreferenceTurnV1))return $context;
    $trial=$turn['strategy_v1']??null;
    $cue=$trial instanceof VP3StrategyTurnV1?$trial->instruction():'';
    $pref=$turn['preferences_v1']??null;
    if($cue===''&&$turn['style']==='standard'&&$pref instanceof VP3PreferenceTurnV1)$cue=$pref->instruction();
    if($cue===''){
        if($turn['style']==='standard')return $context;
        $cue=vp3_adapt_styles_v1($turn['kind'],!empty($turn['local'])?$turn['activity']:'')[$turn['style']]['cue'];
    }
    array_unshift($context,['source'=>'agent-context:reply-style','title'=>'Private response preference',
        'text'=>$cue.' Apply only to presentation. Respect this request and all tool, permission and accuracy rules.']);
    return $context;
}

function vp3_everyday_ack_v1(array $turn): string
{
    $label=vp3_specialist_catalog_v1()[$turn['kind']]['label'];
    if(!empty($turn['explicit'])||!empty($turn['local']))$label.=' · '.vp3_adapt_activities_v1($turn['kind'])[$turn['activity']];
    if($turn['style']===$turn['change'])return $label.' already uses this approach. You can rate the reply or try another approach in Specialists.';
    return $label.' · '.vp3_response_styles_v1($turn['kind'])[$turn['change']]['label'].'. Review the change in Specialists before starting a trial. Your saved approach is unchanged.';
}

/** Keep the action, playback controls, errors and availability checks intact. */
function vp3_everyday_player_answer_v1(string $answer,?array $turn,array $payload): string
{
    if(($turn['source']??null)!=='player'||$turn['style']!=='short'||empty($payload['autoplay'])||!empty($payload['playlist'])
        ||count($payload['items']??[])!==1||empty($payload['items'][0]['available']))return $answer;
    return 'Starting playback…';
}

/** Remember stopped approaches in the existing bounded private history.
 * A later successful explicit trial supersedes the earlier decision. */
function vp3_everyday_avoid_v1(array $b): array
{
    $seen=[];$avoid=[];
    foreach($b['history'] as $h){
        $id=$h['decision']==='undo'?$h['from']:$h['to'];
        if(isset($seen[$id])||$id==='standard'||$h['decision']==='dismissed')continue;
        if(in_array($h['decision'],['restored','revised','stopped'],true)){
            $bad=false;$tested=false;
            foreach([$h,$h['measure']??null] as $v){
                if(!$v)continue;
                [$hits,$n]=$v['during'];[$prior,$base]=$v['before'];
                if($n>=2){
                    $tested=true;
                    if($hits*2<=$n||($base>=3&&$hits*$base<=$prior*$n))$bad=true;
                }
            }
            if(empty($h['recovered'])&&(!$tested||!$bad))continue;
        }
        $seen[$id]=true;
        if(in_array($h['decision'],['restored','stopped','revised','undo'],true))$avoid[$id]=$h['decision'];
    }
    return $avoid;
}

function vp3_everyday_suggestion_v1(array $b,?string $preferred): ?string
{
    if(!$preferred)return null;
    $avoid=vp3_everyday_avoid_v1($b);
    foreach([$preferred,'next','proof','example','short','detail'] as $key)
        if($key!==$b['style']&&!isset($avoid[$key]))return $key;
    return null;
}

/** Recent turns have a server marker on the assistant side. No untagged
 * historical messages, browser-provided role IDs or background replies qualify. */
function vp3_everyday_recent_v1(PDO $pdo,array $user,int $aid,int $cid,string $scope,?string $kind=null,?array $profile=null): array
{
    $uid=(int)$user['id'];
    $phone=table_exists('vp3_paired_phone_turns_v1')?
        'AND NOT EXISTS(SELECT 1 FROM vp3_paired_phone_turns_v1 p WHERE p.conversation_id=u.conversation_id AND p.user_message_id=u.id)':'';
    $q=$pdo->prepare("SELECT a.id,a.context_json,u.id AS question,u.context_json AS extra,u.message AS prompt
        FROM (SELECT id,conversation_id,context_json FROM chat_messages WHERE conversation_id=?
          AND role='assistant' AND user_id IS NULL AND TRIM(message)<>'' ORDER BY id DESC LIMIT 100) a
        JOIN chat_messages u ON u.id=CAST(JSON_EXTRACT(CASE WHEN JSON_VALID(a.context_json) THEN a.context_json ELSE '{}' END,'$.chat_user_message_id') AS SIGNED)
        AND u.conversation_id=a.conversation_id AND u.user_id=? AND u.role='user' AND u.id<a.id
        WHERE a.context_json LIKE '%\"everyday_learning_v1\"%' $phone ORDER BY a.id DESC");
    $q->execute([$cid,$uid]);
    $profiles=$kind!==null?[$kind=>$profile]:[];
    $out=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $ctx=json_decode($row['context_json'],true,32);
        $input=json_decode($row['extra']??'{}',true,16);
        $m=$ctx['everyday_learning_v1']??null;
        $k=$m['kind']??null;
        if(!is_string($k)||!isset(vp3_specialist_catalog_v1()[$k])||($kind!==null&&$kind!==$k)
            ||!is_array($input)||!vp3_everyday_clean_v1($ctx,$input)
            ||($ctx['chat_user_message_id']??null)!==(int)$row['question']||($m['request']??null)!==hash('sha256',$row['prompt']))continue;
        if(!array_key_exists($k,$profiles)){
            if(count($profiles)>=5)break;
            $profiles[$k]=vp3_everyday_profile_v1($pdo,$user,$aid,$scope,$k);
        }
        $b=$profiles[$k];
        $focus=(!empty($m['local'])||!empty($m['explicit']))?($m['activity']??''):'';
        if($focus!==''&&!isset(vp3_adapt_activities_v1($k)[$focus]))continue;
        if($kind===null&&$focus!==''){
            if(!$b||(!empty($m['local'])&&!isset($b['activities'][$focus])))continue;
            $b=vp3_adapt_select_v1($b,$focus);
        }elseif($kind!==null){
            if(!vp3_adapt_matches_v1($b,$m)||($focus!==''&&isset($b['activities'][$focus])))continue;
            if(isset($b['focus']))$focus=$b['focus'];
        }
        if(!$b||$b['paused']||$b['stamp']!==($m['stamp']??null)||($m['style']??null)!==vp3_response_effective_v1($b,time()))continue;
        $phase=vp3_response_phase_v1($b,time());
        $floor=$phase==='trial'?$b['test']['after']:$b['after'];
        if(($m['floor']??null)!==$floor||(int)$row['question']<=$floor||$phase==='review')continue;
        $id=(int)$row['id'];$change=$m['change']??null;
        if($change){
            if($phase!=='learning'||$id<=($b['seen']??0)||$change===$b['style']||!isset(vp3_response_styles_v1($k)[$change]))continue;
            if($m['target']){
                $prev=vp3_everyday_previous_v1($pdo,$uid,$cid,(int)$row['question']);
                if(!$prev||$prev['reply']!==$m['target']||$prev['kind']!==$k||$prev['stamp']!==$b['stamp']
                    ||$prev['style']!==$m['style']||$prev['question']<=$floor||($prev['activity']??'')!==($m['activity']??''))continue;
                if(($prev['source']??null)==='player'){
                    $plays=vp3_everyday_starts_v1($pdo,$user,$aid,$cid,$b,$m['style'],$floor,0,0);
                    if(($plays[$prev['question']]['reply']??null)!==$prev['reply'])continue;
                }
            }
        }elseif($kind!==null||$phase==='preview')continue;
        $out[]=['kind'=>$k,'focus'=>$focus,'reply'=>$id,'source'=>$m['source'],'style'=>$m['style'],'change'=>$change];
        if($kind!==null||count($out)===3)break;
    }
    return $out;
}

/** The listening service has already acknowledged a native start. Verify
 * the exact automatic selection, Chat, account and track before recording
 * an opaque receipt. A claim, an autoplay request or a song title is insufficient. */
function vp3_everyday_confirm_play_v1(PDO $pdo,array $user,int $aid,int $cid,string $scope,array $input): bool
{
    $reply=$input['reply']??null;$play=$input['play']??null;$action=$input['play_action']??null;
    if(!is_int($reply)||$reply<1||!is_int($play)||$play<1||!is_string($action)||!preg_match('/^[a-f0-9]{32}$/D',$action))return false;
    $uid=(int)$user['id'];
    $profile=vp3_everyday_profile_v1($pdo,$user,$aid,$scope,'media');
    if(!$profile||!table_exists('music_chat_play_actions_v1')||!table_exists('music_listening_sessions_v1'))return false;
    $q=$pdo->prepare("SELECT a.item_id,a.claimed_at,r.items_json,r.result_id,m.context_json,s.requested_track_id,s.created_ms
      FROM music_chat_play_actions_v1 a JOIN music_chat_results_v1 r ON r.result_id=a.result_id AND r.owner_user_id=a.owner_user_id
      JOIN chat_messages m ON m.id=r.assistant_message_id AND m.conversation_id=r.conversation_id
      JOIN track_play_sessions p ON p.id=? AND p.user_id=r.owner_user_id
      JOIN music_listening_sessions_v1 s ON s.session_id=p.id
      WHERE a.action_id=? AND a.owner_user_id=? AND r.agent_id=? AND r.conversation_id=? AND r.assistant_message_id=?
       AND m.role='assistant' AND m.user_id IS NULL AND p.source_context IN ('agent_chat','agent_player')");
    $q->execute([$play,$action,$uid,$aid,$cid,$reply]);
    $r=$q->fetch(PDO::FETCH_ASSOC);
    if(!$r||!$r['claimed_at']||intdiv((int)$r['created_ms'],1000)<(int)$r['claimed_at']
        ||intdiv((int)$r['created_ms'],1000)>(int)$r['claimed_at']+300)return false;
    $ctx=json_decode($r['context_json'],true,32);
    $turn=$ctx['everyday_learning_v1']??null;
    if(($turn['source']??null)!=='player'||$turn['kind']!=='media'||$turn['stamp']!==$profile['stamp']
        ||($ctx['music_chat_v1']['result_id']??null)!==$r['result_id']||($ctx['chat_user_message_id']??0)<=$profile['after'])return false;
    $root=$profile;
    if(!empty($turn['local'])){
        $profile=$root['activities'][$turn['activity']??'']??null;
        if(!$profile||$profile['paused'])return false;
    }
    $items=json_decode($r['items_json'],true,16);
    $item=is_array($items)?(array_column($items,null,'item_id')[$r['item_id']]??null):null;
    if(($item['source']??null)!=='vp3'||(int)$item['source_id']!==(int)$r['requested_track_id'])return false;
    require_once __DIR__.'/music-history-v1.php';
    vp3_music_history_scope_v1($pdo,$user,$aid,$cid);
    $row=vp3_personal_setting_read_v1($pdo,$uid,$aid,'media','response_learning',true);
    if($row['revision']&&$row['body']!==$root)return false;
    if(!empty($turn['local'])!==isset($root['activities'][$turn['activity']??'']))return false;
    $now=time();
    $floor=vp3_response_phase_v1($profile,$now)==='trial'?$profile['test']['after']:$profile['after'];
    $question=$ctx['chat_user_message_id']??null;
    if(!is_int($question)||$question<=$floor||$question>=$reply||($turn['floor']??null)!==$floor
        ||($turn['style']??null)!==vp3_response_effective_v1($profile,$now))return false;
    $owner=$pdo->prepare("SELECT 1 FROM chat_messages WHERE id=? AND conversation_id=? AND role='user' AND user_id=?");
    $owner->execute([$question,$cid,$uid]);
    if(!$owner->fetchColumn())return false;
    $starts=$profile['starts']??[];
    foreach($starts as $s)if($s[0]===$reply||$s[1]===$play)return $s===[$reply,$play];
    $profile['starts']=array_slice([[$reply,$play],...$starts],0,10);
    if(!empty($turn['local'])){
        $root['activities'][$turn['activity']]=$profile;
        $profile=$root;
    }
    vp3_personal_setting_store_v1($pdo,$uid,$aid,'media','response_learning',$row['revision'],$profile);
    return true;
}

/** Check history visibility again on reads, including hidden and deleted plays.
 * Expose no song name, original text, playback token or history identifier. */
function vp3_everyday_starts_v1(PDO $pdo,array $user,int $aid,int $cid,array $b,string $style,int $after,int $through,int $until): array
{
    if(empty($b['starts']))return [];
    try{
        require_once __DIR__.'/music-history-v1.php';
        $scope=vp3_music_history_scope_v1($pdo,$user,$aid,$cid);
        $sources=vp3_music_history_sources_v1($pdo,$scope);
        $q=$pdo->prepare("SELECT context_json,created_at FROM chat_messages WHERE id=? AND conversation_id=? AND role='assistant' AND user_id IS NULL");
        $owner=$pdo->prepare("SELECT context_json FROM chat_messages WHERE id=? AND conversation_id=? AND role='user' AND user_id=?");
        $out=[];
        foreach($b['starts'] as [$reply,$play]){
            if($reply<=$after||($through&&$reply>$through))continue;
            $q->execute([$reply,$cid]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row||($until&&strtotime($row['created_at'].' UTC')>=$until))continue;
            $ctx=json_decode($row['context_json'],true,32);
            $m=$ctx['everyday_learning_v1']??null;
            $id=$ctx['chat_user_message_id']??null;
            if(!is_int($id)||$id<=$after||$id>=$reply||!vp3_adapt_matches_v1($b,$m??[])||($m['source']??null)!=='player'||$m['kind']!=='media'
                ||$m['stamp']!==$b['stamp']||$m['style']!==$style||$m['floor']!==$after)continue;
            $owner->execute([$id,$cid,(int)$user['id']]);
            $prompt=$owner->fetch(PDO::FETCH_ASSOC);
            $input=json_decode($prompt['context_json']??'{}',true,16);
            if(!$prompt||!is_array($input)||!vp3_everyday_private_pair_v1($ctx,$input))continue;
            $proof=vp3_music_history_project_v1($pdo,$scope,$sources,'n',(string)$play,'UTC',time());
            if(empty($proof['entry']['metadata_available']))continue;
            $out[$id]=['question'=>$id,'reply'=>$reply,'hash'=>hash('sha256',$b['stamp'].':'.$reply.':'.$play),
                'source'=>'player','private_play'=>true,'at'=>str_replace(' ','T',(string)$row['created_at']).'Z',
                'signal'=>['metric'=>'playback','record'=>$play,'state'=>'completed']];
        }
        return $out;
    }catch(Throwable){return [];}
}
