<?php
declare(strict_types=1);
require_once __DIR__.'/stem-engineering.php';

/** Private drafts use the same current production authority as the editor. */
function stem_agent_authorized_track_v235(PDO $pdo,int $trackId,array $user): ?array
{
    if($trackId<1)return null;
    $s=$pdo->prepare('SELECT * FROM tracks WHERE id=? LIMIT 1');$s->execute([$trackId]);$track=$s->fetch();
    return $track&&can_manage_track_production($track,$user)?$track:null;
}

/** Resolve only this owner's live Agent conversation; never fall across Agents. */
function stem_agent_v131_conversation(PDO $pdo,int $userId,int $requested,bool $create=false,string $title='Stem Studio',?array $agent=null): int
{
    if(!table_exists('chat_conversations')||!table_exists('chat_messages'))return 0;
    if($requested>0){
        if(!vp3_agent_chat_conversation_v380($pdo,$requested,$userId,$agent))throw new RuntimeException('Conversation access changed.',403);
        return $requested;
    }
    [$scope,$params]=vp3_agent_chat_scope_sql_v380($agent,'c');
    $s=$pdo->prepare("SELECT c.id FROM chat_conversations c WHERE c.user_id=? AND {$scope} ORDER BY c.updated_at DESC,c.id DESC LIMIT 1");
    $s->execute([$userId,...$params]);$found=(int)($s->fetchColumn()?:0);
    if($found>0||!$create)return $found;
    return 0;
}

/** A client result may reconcile only the exact proposal issued to this session. */
function stem_agent_result_binding_v235(PDO $pdo,int $userId,int $sessionId,int $historyId,int $conversationId,int $messageId,int $agentId): array
{
    $s=$pdo->prepare("SELECT command_json,status FROM agent_studio_history WHERE id=? AND session_id=? AND user_id=? AND role='assistant' LIMIT 1");
    $s->execute([$historyId,$sessionId,$userId]);$row=$s->fetch();
    $binding=json_decode((string)($row['command_json']??''),true);
    if(!$row||$row['status']!=='pending'||!is_array($binding)
        ||(int)($binding['conversation_id']??0)!==$conversationId
        ||(int)($binding['assistant_message_id']??0)!==$messageId
        ||(int)($binding['agent_id']??-1)!==$agentId){
        throw new RuntimeException('That Studio result does not match the active proposal.',409);
    }
    return $binding;
}

// Evidence from a browser can describe readiness, never what the mix sounds like.
function stem_media_evidence(array $sources,array $health): array
{
    $versions=[];
    foreach($sources as $row){
        if(str_contains((string)($row['rpp_fx_summary']??''),'Empty recording track'))continue;
        $versions[(int)$row['id']]=hash('sha256',(string)$row['file_path'].':'.(string)($row['updated_at']??''));
    }
    ksort($versions);
    $states=array_fill_keys(array_keys($versions),'unknown');
    $stale=false;
    $observed=$health['loader']['stems']??[];
    foreach(is_array($observed)?$observed:[] as $item){
        if(!is_array($item))continue;
        $id=(int)($item['id']??0);
        if(!isset($versions[$id])||($item['version']??'')!==$versions[$id]){
            $stale=true;
            continue;
        }
        if(in_array($item['state']??null,['ready','loading','failed'],true))$states[$id]=$item['state'];
    }
    foreach(is_array($health['failures']??null)?$health['failures']:[] as $failure){
        $id=(int)($failure['id']??0);
        if(isset($states[$id]))$states[$id]='failed';
    }
    $counts=array_count_values($states);
    $ready=$counts['ready']??0;
    return ['revision'=>hash('sha256',json_encode($versions,JSON_THROW_ON_ERROR)),
        'expected'=>count($states),'ready'=>$ready,'failed'=>$counts['failed']??0,
        'loading'=>$counts['loading']??0,'unknown'=>$counts['unknown']??0,
        'complete'=>!$stale && $ready>0 && $ready===count($states),'stale'=>$stale,'states'=>$states];
}

// A preference is one reviewed control value. Never include a recording,
// device identity, raw prompt, or the rest of the mix in a suggestion.
function stem_review_candidate(array $binding,array $changes): ?array
{
    if(empty($binding['media']['complete'])||empty($binding['event_id'])
        ||($binding['outcome']??'')!=='success'||count($binding['commands']??[])!==1
        ||($binding['observations'][0]['status']??'')!=='success'
        ||($binding['observations'][0]['verified']??false)!==true)return null;
    $command=$binding['commands'][0];
    if(($command['type']??'')==='studio_effect')return stem_effect_candidate($binding,$changes);
    $group=($command['type']??'')==='v159_track_state';
    if($group && count($command['stem_ids']??[])!==1)return null;
    $id=(int)($group?($command['stem_ids'][0]??0):($command['stem_id']??0));
    $control=$group?($command['action']??''):($command['type']??'');
    if($control==='track_trim')$control='trim';
    if(($binding['media']['states'][$id]??'')!=='ready'||!in_array($control,['volume','pan','trim'],true))return null;
    $match=null;
    foreach($changes as $change){
        $path=$change['path']??'';
        if(in_array($path,['playhead','playing','selectedStemId'],true))continue;
        if($match || $path!=="stems.$id.$control" || !is_numeric($change['before']??null)
            || !is_numeric($change['after']??null) || !is_numeric($command['value']??null))return null;
        $value=(float)$change['after'];
        if(abs($value-(float)$command['value'])>.001 || abs($value-(float)$change['before'])<.00001
            || !stem_review_valid_value($control,$value))return null;
        $match=['stem_id'=>$id,'control'=>$control,'value'=>$value,'previous'=>(float)$change['before']];
    }
    return $match;
}

function stem_review_valid_value(string $control,float $value): bool
{
    return is_finite($value) && match($control){
        'volume'=>$value>=0 && $value<=1.5,
        'pan'=>abs($value)<=1,
        'eq5.b1','eq5.b2','eq5.b3','eq5.b4','eq5.b5'=>$value>=-3&&$value<=-.5,
        'compressor.threshold'=>$value>=-40&&$value<=-1,
        'trim'=>abs($value)<=24,
        default=>false
    };
}

function stem_review_save(PDO $pdo,int $uid,int $trackId,int $agentId,int $conversationId,array $input,array $media): array
{
    $id=(int)($input['history_id']??0);
    $choice=$input['choice']??'';
    if(!in_array($choice,['accepted','corrected','rejected','undone','forgotten'],true))throw new RuntimeException('Unknown mix feedback.');
    $q=$pdo->prepare("SELECT h.command_json,h.id FROM agent_studio_history h JOIN agent_studio_sessions s ON s.id=h.session_id
        WHERE h.id=? AND h.user_id=? AND s.user_id=? AND s.track_id=? AND h.role='assistant' AND h.status='success'");
    $q->execute([$id,$uid,$uid,$trackId]);
    $original=$q->fetchColumn();
    $record=json_decode((string)$original,true);
    $candidate=$record['candidate']??null;
    if(!$candidate||($record['agent_id']??-1)!==$agentId||($record['conversation_id']??0)!==$conversationId)
        throw new RuntimeException('Mix feedback unavailable.');
    if(($record['feedback_version']??0)!==($input['version']??-1))throw new RuntimeException('Feedback changed. Reload Studio.');
    $review=['choice'=>$choice];
    if(in_array($choice,['accepted','corrected'],true)){
        if(empty($media['complete'])||$record['media']['revision']!==$media['revision'])throw new RuntimeException('Reload all current audio first.');
        $value=$input['value']??null;
        if(!is_numeric($value)||!stem_review_valid_value($candidate['control'],(float)$value))throw new RuntimeException('Mixer value unavailable.');
        if(($choice==='accepted')!==(abs((float)$value-$candidate['value'])<.00001))throw new RuntimeException('Check the current fader and try again.');
        $review['value']=(float)$value;
    }
    $record['feedback_version']=($record['feedback_version']??0)+1;
    $record['feedback']=$review;
    if(!isset($review['value']))$record['feedback_reset']=true;
    $u=$pdo->prepare('UPDATE agent_studio_history SET command_json=? WHERE id=? AND user_id=? AND command_json=?');
    $u->execute([json_encode($record,JSON_THROW_ON_ERROR),$id,$uid,$original]);
    if($u->rowCount()!==1)throw new RuntimeException('Feedback changed. Reload Studio.');
    return ['feedback'=>$review,'version'=>$record['feedback_version']];
}

// Rebuild from reviewed, verified edits so revoking consent needs no background job.
// Never score the first saved edit against itself. Only later previews with a
// still-approved recommendation source can contribute to the comparison.
function stem_control_learning(array $samples,string $control): array
{
    $pan=$control==='pan';
    $scale=$pan?100:1;
    $unit=$pan?' percentage points':' dB';
    $radius=$pan?.05:.5;
    $target=$samples[0]['value'];
    $corrections=0;$matches=0;$better=0;$worse=0;$ties=0;$delta=0;
    $versions=array_column($samples,'version','id');
    $evaluating=true;
    foreach($samples as $sample){
        $value=$sample['value'];
        $preview=$sample['preview'];
        if(abs($value-$target)<=$radius){
            $matches++;
            if($sample['corrected']||($preview&&abs($value-$preview['value'])>.001))$corrections++;
        }
        // A new approved default or direct edit starts a fresh comparison period.
        if(!isset($preview['learned_from'],$preview['baseline']))$evaluating=false;
        if(!$evaluating)continue;
        $prior=$preview['learned_from'];
        if($prior['id']>=$sample['id']||($versions[$prior['id']]??null)!==$prior['version'])continue;
        $improvement=abs($value-$preview['baseline'])-abs($value-$preview['value']);
        $delta+=$improvement;
        if(abs($improvement)<.001)$ties++;
        elseif($improvement>0)$better++;
        else $worse++;
    }
    $count=$better+$worse+$ties;
    $summary=$matches.' saved '.($matches===1?'choice':'choices') .' within '.($radius*$scale).$unit.' of '.stem_setting_text($control,$target);
    if($corrections>=2)$summary.=", including $corrections similar corrections";
    $summary.='.';
    if($count){
        $gain=round($scale*abs($delta)/$count,2);
        $times=static fn(int $n)=>$n.($n===1?' time':' times');
        $summary.=' Compared with the default, the personalized setting was closer to your saved choice '.$times($better).', farther '.$times($worse).' and tied '.$times($ties).'.';
        $summary.=$gain==0?' Average errors were equal.':" Average error was $gain$unit ".($delta>0?'lower.':'higher.');
    }else $summary.=' No later approved comparison yet.';
    return ['target'=>$target,'summary'=>$summary,'id'=>$samples[0]['id'],'version'=>$samples[0]['version'],
        'revision'=>hash('sha256',json_encode($versions,JSON_THROW_ON_ERROR)),
        'pause'=>$worse>=2&&$delta<-.001];
}

function stem_review_suggestions(PDO $pdo,int $uid,int $trackId,int $agentId,int $conversationId,array $media,?array &$controls=null,?array &$learning=null): array
{
    if(empty($media['complete']))return [];
    $q=$pdo->prepare("SELECT h.command_json,h.id FROM agent_studio_history h JOIN agent_studio_sessions s ON s.id=h.session_id
        WHERE h.user_id=? AND s.user_id=? AND s.track_id=? AND h.role='assistant' AND h.status='success'
        AND h.command_json LIKE '%\"feedback\"%' ORDER BY h.id DESC LIMIT 200");
    $q->execute([$uid,$uid,$trackId]);
    $seen=[];$suggestions=[];$samples=[];$closed=[];
    while($row=$q->fetch(PDO::FETCH_ASSOC)){
        $record=json_decode($row['command_json'],true);
        if(($record['agent_id']??-1)!==$agentId||($record['conversation_id']??0)!==$conversationId
            ||($record['media']['revision']??'')!==$media['revision']||empty($record['candidate']))continue;
        $candidate=$record['candidate'];$feedback=$record['feedback']??[];
        $key=$candidate['stem_id'].'.'.$candidate['control'];
        $approved=in_array($feedback['choice']??'',['accepted','corrected'],true);
        if($learning!==null&&$candidate['control']!=='volume'&&!isset($closed[$key])){
            if(!$approved||!empty($record['feedback_reset']))$closed[$key]=true;
            if($approved&&is_numeric($feedback['value']??null)&&stem_review_valid_value($candidate['control'],(float)$feedback['value'])
                &&!empty($record['event_id'])&&($record['outcome']??'')==='success'){
                $samples[$candidate['control']==='trim'?$candidate['stem_id']:$key][]=[
                    'control'=>$candidate['control'],
                    'id'=>(int)$row['id'],'version'=>(int)$record['feedback_version'],
                    'value'=>(float)$feedback['value'],'corrected'=>$feedback['choice']==='corrected',
                    'preview'=>isset($record['decision'])?($record['preview_source']??null):null,
                ];
            }elseif($approved)$closed[$key]=true;
        }
        if(isset($seen[$key]))continue;
        $seen[$key]=true;
        if(!$approved)continue;
        if($controls!==null)$controls[]=['history_id'=>(int)$row['id'],'candidate'=>$candidate,
            'feedback'=>$feedback,'version'=>$record['feedback_version']??0];
        $suggestions[]=['stem_id'=>$candidate['stem_id'],'control'=>$candidate['control'],'value'=>$feedback['value']];
        if(count($suggestions)>=12&&$learning===null)break;
    }
    if($learning!==null){
        foreach($samples as $id=>$group)$learning[$id]=stem_control_learning($group,$group[0]['control']);
    }
    return $suggestions;
}

// Browser observations are for read-only answers, never edits or preference evidence.
function stem_analysis_report(array $sources,array $media,array $input,string $message,?array &$valid=null): string
{
    $observed=[];
    foreach($input as $m){
        if(is_array($m)&&is_int($m['id']??null))$observed[$m['id']]=$m;
    }
    $number=static fn($v,$lo,$hi)=> (is_int($v)||is_float($v))&&is_finite($v)&&$v>=$lo&&$v<=$hi;
    $lines=[];$loudest=null;$clips=[];$silent=[];$total=0;
    preg_match('/\b(?:track|stem)\s*#?(\d+)\b/i',$message,$target);
    foreach($sources as $index=>$row){
        $id=(int)$row['id'];
        if(!isset($media['states'][$id])||(isset($target[1])&&$index+1!==(int)$target[1]))continue;
        $total++;
        $m=$observed[$id]??[];
        if($media['states'][$id]!=='ready'||($m['version']??null)!==hash('sha256',$row['file_path'].':'.($row['updated_at']??'')))continue;
        $bands=$m['bands']??[];
        if(!is_array($bands)||!array_is_list($bands)||count($bands)!==5
            ||count(array_filter($bands,fn($v)=>$number($v,0,100)))!==5
            ||!in_array($m['channels']??0,[1,2],true)
            ||!$number($m['duration']??null,0,700)
            ||!$number($m['quietPct']??null,0,100)
            ||!$number($m['longestQuiet']??null,0,$m['duration'])
            ||!is_int($m['fullScale']??null)||!$number($m['fullScale'],0,700*96000)
            ||($m['fullScale']&&!$number($m['firstAt']??null,0,$m['duration']))
            ||!array_key_exists('peak',$m)||!array_key_exists('lufs',$m)
            ||($m['peak']!==null&&!$number($m['peak'],-1000,100))
            ||($m['lufs']!==null&&!$number($m['lufs'],-70,100))
            ||($m['peak']===null&&($m['fullScale']||$m['lufs']!==null||$m['quietPct']!=100||array_sum($bands)!=0))
            ||($m['channels']===2&&$m['peak']!==null&&!$number($m['rightPct']??null,0,100)))continue;
        $name='Track '.($index+1).' '.mb_substr((string)$row['stem_name'],0,64);
        if($valid!==null)$valid[$id]=['name'=>$name,'peak'=>$m['peak'],'version'=>$m['version'],'bands'=>$bands,
            'lufs'=>$m['lufs'],'rightPct'=>$m['channels']===2?($m['rightPct']??null):null];
        if($m['peak']===null){$silent[]=$name;$lines[]=$name.' · silent';continue;}
        if($m['lufs']!==null&&(!$loudest||$m['lufs']>$loudest[0]))$loudest=[$m['lufs'],$name];
        $clip=$m['fullScale']?"{$m['fullScale']} full-scale samples, first at {$m['firstAt']}s":'';
        if($clip)$clips[]=$name.' · '.$clip;
        $level=$m['lufs']===null?'LUFS unavailable':$m['lufs'].' LUFS';
        $balance=$m['channels']===1?'mono':"{$m['rightPct']}% right";
        $lines[]=trim("$name · $level · peak {$m['peak']} dBFS · {$m['quietPct']}% quiet (longest {$m['longestQuiet']}s) · $balance · bands ".implode('/',$bands).'% '.$clip);
    }
    if(!$total)return 'No matching audio track.';
    $count=count($lines);
    $summary="Browser analysis before mixing · $count of $total measured.";
    if($total>$count)$summary.=' '.($total-$count).' unmeasured. Check Analyze in the toolbar.';
    if(!$count)return $summary;
    if(preg_match('/\bloudest\b/i',$message))return $summary.($loudest?" Loudest measured with integrated loudness: {$loudest[1]} ({$loudest[0]} LUFS).":' No integrated loudness available.');
    if(preg_match('/\bclipping\b/i',$message))return $summary.($clips?" Possible clipping among measured sources.\n".implode("\n",$clips):' No full-scale samples detected in measured sources.');
    if(preg_match('/\bsilent\b/i',$message))return $summary.($silent?' Silent sources include '.implode(', ',$silent).'.':' No fully silent measured sources.');
    return $summary." Bands in order from bass through low mids, mids, presence and highs.\n".implode("\n",array_slice($lines,0,12))
        .($count>12?"\nOpen Analyze for all results or ask about a track by number.":'');
}

// Offer one conservative input trim reduction. Source peaks cannot predict the master.
function stem_preview_plan(array $sources,array $media,array $measurements,array $state,string $message,array $learning=[]): array
{
    $answer=static fn($text,$preview=null)=>['commands'=>[],'answer'=>$text,'preview'=>$preview];
    if(empty($media['complete'])||!empty($state['recording']))return $answer('Finish recording and load all current audio before previewing a mix change.');
    $valid=[];
    stem_analysis_report($sources,$media,$measurements,$message,$valid);
    $tracks=array_column((array)($state['stems']??[]),null,'id');
    $solo=(bool)array_filter($tracks,static fn($row)=>!empty($row['solo']));
    $best=null;$matched=false;
    foreach($valid as $id=>$m){
        $row=$tracks[$id]??[];
        $trim=$row['trim']??null;
        if(!is_numeric($trim)||abs((float)$trim)>12||$m['peak']===null||!empty($row['muted'])
            ||($solo&&empty($row['solo']))||($row['volume']??0)<=0)continue;
        $level=$m['peak']+$trim;
        if($level<=-3||($best&&$level<=$best['level']))continue;
        $value=max(-12,$trim-6,floor((-3-$m['peak'])*10)/10);
        if($value>=$trim)continue;
        $plan=$m+['stem_id'=>$id,'previous'=>(float)$trim,'value'=>$value,'level'=>round($level,2)];
        $memory=$learning[$id]??null;
        if($memory){
            $target=$memory['target'];
            $plan['learning_revision']=$memory['revision'];
            if($memory['pause']){
                $plan['reason']='I used the default because the personalized setting was farther from your saved choices on average.';
            }elseif($m['peak']+$target> -1){
                $plan['reason']='I used the default because the saved trim would leave less than 1 dB of headroom.';
            }elseif($target>=$trim){
                // Do not keep suggesting a reduction the owner already declined.
                $matched=true;
                continue;
            }else{
                $plan['baseline']=$value;
                $plan['value']=max(-12,$trim-6,$target);
                $plan['learned_from']=['id'=>$memory['id'],'version'=>$memory['version']];
                $plan['reason']="Your saved trim is $target dB. The default would be $value dB.";
                if($plan['value']!=$target)$plan['reason'].=' This step is limited to 6 dB.';
            }
            $plan['reason'].=' '.$memory['summary'];
        }
        $best=$plan;
    }
    if(!$best&&$matched)return $answer('The eligible trim already matches or is below your saved setting. No adjustment suggested.');
    if(!$best)return $answer('No eligible measured track needs a trim reduction. Check Analyze for unavailable sources, mute and solo settings.');
    $text="{$best['name']} has a source peak of {$best['peak']} dBFS. With current trim the estimated peak is {$best['level']} dBFS. Try {$best['value']} dB trim instead of {$best['previous']} dB to leave more headroom. This cannot repair clipping in the recording.";
    if(isset($best['reason']))$text.=' '.$best['reason'];
    return $answer($text,$best);
}

// A completed recommendation may be rejected or used once to request a verified edit.
function stem_preview_take(PDO $pdo,int $uid,int $session,int $agent,int $conversation,array $input,array $media,bool $reject,array $learning=[],array $wholeMemory=[]): array
{
    $id=(int)($input['preview_id']??0);
    $q=$pdo->prepare("SELECT command_json FROM agent_studio_history WHERE id=? AND user_id=? AND session_id=? AND role='assistant' AND status='success'");
    $q->execute([$id,$uid,$session]);
    $original=$q->fetchColumn();
    $record=json_decode((string)$original,true);
    $plan=$record['preview']??null;
    if(!$plan||isset($record['decision'])||$record['agent_id']!==$agent||$record['conversation_id']!==$conversation
        ||$record['media']['revision']!==$media['revision']||!$media['complete'])throw new RuntimeException('Preview expired. Request a new suggestion.');
    if(($plan['kind']??'')==='whole'){
        $state=$input['state']??[];
        $b=stem_whole_reading((array)($input['whole_b']??[]));
        $prior=$wholeMemory[$plan['group']]??null;
        if(isset($plan['refinement'])&&$b!=$plan['b'])throw new RuntimeException('The selected pass changed. Refine the mix again.');
        if(!$b||abs($b['from']-$plan['a']['from'])>.02||abs($b['seconds']-$plan['a']['seconds'])>.25
            ||!empty($state['recording'])||!empty($state['live_mix'])||stem_whole_revision($state)!==$plan['mix_revision']
            ||($prior?[$prior['history_id'],$prior['version']]:null)!==$plan['learned_from'])
            throw new RuntimeException('Passage, mix or preferences changed. Compare again.');
        $plan['b']=$b;
        if($reject)$record['whole_review']=stem_whole_review($plan,'A');
    }elseif(!$reject){
        $key=isset($plan['control'])?$plan['stem_id'].'.'.$plan['control']:$plan['stem_id'];
        if(($plan['learning_revision']??null)!==($learning[$key]['revision']??null))
            throw new RuntimeException('Saved preferences changed. Request a new suggestion.');
        $value=$input['preview_value']??null;
        $state=$input['state']??[];
        $track=array_column((array)($state['stems']??[]),null,'id')[$plan['stem_id']]??[];
        if(isset($plan['control'])){
            if(!empty($state['recording'])||!empty($state['live_mix'])||stem_mix_revision($state)!==$plan['mix_revision']
                ||!(is_int($value)||is_float($value))||!is_finite($value)||$value<$plan['min']||$value>$plan['max']
                ||($plan['previous']!==null&&abs($value-$plan['previous'])<.001))
                throw new RuntimeException('Mix changed or value outside preview range. Request a new suggestion.');
        }elseif(!empty($state['recording'])||!is_numeric($track['trim']??null)||(float)$track['trim']!==(float)$plan['previous']
            ||!(is_int($value)||is_float($value))||!is_finite($value)||$value<max(-12,$plan['previous']-6)||$value>=$plan['previous'])
            throw new RuntimeException('Trim changed or outside preview range. Request a new suggestion.');
    }
    $record['decision']=$reject?'rejected':'requested';
    $u=$pdo->prepare('UPDATE agent_studio_history SET command_json=? WHERE id=? AND user_id=? AND command_json=?');
    $u->execute([json_encode($record,JSON_THROW_ON_ERROR),$id,$uid,$original]);
    if($u->rowCount()!==1)throw new RuntimeException('This preview has already been reviewed.');
    return $plan;
}
