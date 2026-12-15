<?php
declare(strict_types=1);

// A strategy can change only the order of already authorized results. Neither
// stored preferences nor replay data can supply an instruction or tool input.
function vp3_flow_plans_v1(bool $music): array
{
    return $music?[
        'normal'=>'Usual title search',
        'compact'=>'Usual search → check spacing',
        'and'=>'Usual search → check “&” and “and”',
        'both'=>'Usual search → check both spellings'
    ]:[
        'normal'=>'Usual Knowledge order',
        'title'=>'Search → prioritize matching titles',
        'excerpt'=>'Search → prioritize matching passages',
        'both'=>'Search → weigh title and passage together'
    ];
}

function vp3_flow_initial_v1(): array
{
    return ['active'=>'normal','previous'=>null,'after'=>0,'blocked'=>null,'reason'=>null,'marks'=>[]];
}

function vp3_flow_valid_v1(mixed $state,bool $music): bool
{
    if(!is_array($state)||array_diff_key(vp3_flow_initial_v1(),$state)||array_diff_key($state,vp3_flow_initial_v1()))return false;
    $plans=vp3_flow_plans_v1($music);
    foreach(['active','previous','blocked'] as $k){
        if($k!=='active'&&$state[$k]===null)continue;
        if(!is_string($state[$k])||!isset($plans[$state[$k]]))return false;
    }
    if(!is_int($state['after'])||$state['after']<0||$state['active']===$state['previous']||$state['active']===$state['blocked']
        ||!in_array($state['reason'],[null,'declined','undo','regression'],true)
        ||!is_array($state['marks'])||count($state['marks'])>20)return false;
    foreach($state['marks'] as $id=>$v)if(!is_int($id)||$id<1||!is_string($v)
        ||!preg_match('/^(?:done|wrong|unfinished|retry|k[1-8])$/D',$v))return false;
    return true;
}

// The same pure decision function runs in live retrieval and private replay.
// A zero means no safe selection. A Knowledge selection is a one-based slot.
function vp3_flow_pick_v1(array $facts,string $plan,bool $music): int
{
    if($music){
        [$direct,$space,$and,$combined]=$facts;
        if($direct!==0)return (int)($direct===1);
        return (int)match($plan){
            'compact'=>$space===1,'and'=>$and===1,'both'=>$combined===1,default=>false
        };
    }
    $best=0;$pick=1;
    foreach($facts as $i=>[$title,$excerpt]){
        $score=match($plan){'title'=>$title,'excerpt'=>$excerpt,'both'=>2*$title+$excerpt,default=>0};
        if($score>$best){$pick=$i+1;$best=$score;}
    }
    return $pick;
}

function vp3_flow_facts_valid_v1(mixed $facts,bool $music): bool
{
    if(!is_array($facts)||!array_is_list($facts))return false;
    if($music){
        if(count($facts)!==4)return false;
        foreach($facts as $n)if(!in_array($n,[0,1,2],true))return false;
        return $facts[3]>=max($facts[1],$facts[2]);
    }
    if(count($facts)<2||count($facts)>8)return false;
    foreach($facts as $pair){
        if(!is_array($pair)||array_keys($pair)!==[0,1])return false;
        foreach($pair as $n)if(!is_int($n)||$n<0||$n>24)return false;
    }
    return true;
}

/** Shared across the in-memory copies of a single turn. Serialization is
 * deliberately limited to counts and a versioned strategy key. */
final class VP3WorkflowProbeV1 implements JsonSerializable
{
    private ?array $sample=null;

    public function __construct(private string $plan,private bool $music){}

    public function jsonSerialize(): ?array{return $this->sample;}

    private function choose(array $facts): int
    {
        $this->sample=['plan'=>$this->plan,'facts'=>$facts];
        return vp3_flow_pick_v1($facts,$this->plan,$this->music);
    }

    public function knowledge(string $query,array $results): array
    {
        if($this->music||count($results)<2||count($results)>8||!array_is_list($results))return $results;
        $words=static fn(string $s)=>array_unique(preg_split('/[^\pL\pN]+/u',mb_strtolower($s),-1,PREG_SPLIT_NO_EMPTY)?:[]);
        $terms=array_slice(array_filter($words($query),static fn($s)=>mb_strlen($s)>2),0,24);
        if(!$terms)return $results;
        $facts=[];
        foreach($results as $row){
            if(($row['source']??null)!=='cloud'||empty($row['item_id']))return $results;
            $facts[]=[count(array_intersect($terms,$words((string)($row['title']??'')))),
                count(array_intersect($terms,$words((string)($row['excerpt']??''))))];
        }
        $slot=$this->choose($facts)-1;
        if($slot>0)[$results[0],$results[$slot]]=[$results[$slot],$results[0]];
        return $results;
    }

    public function catalog(array $plan,array $items,array $ranked,bool $ambiguous): array
    {
        if(!$this->music||!vp3_flow_song_v1($plan))return $ranked;
        if($ambiguous||$ranked){
            $this->choose([$ambiguous?2:1,0,0,0]);
            return $ranked;
        }
        $key=static function(string $text,bool $join,bool $and): string{
            if($and)$text=str_replace('&',' and ',$text);
            $text=vp3_music_chat_words_v1($text);
            return $join?str_replace(' ','',$text):$text;
        };
        $artist=vp3_music_chat_words_v1((string)($plan['artist']??''));
        $sets=['compact'=>[],'and'=>[],'both'=>[]];
        $q=$plan['query'];
        if(mb_strlen($key($q,true,false))<4)return $ranked;
        $variants=[];
        foreach(array_keys($sets) as $type)$variants[$type]=$key($q,$type!=='and',$type!=='compact');
        foreach($items as $item){
            if(($item['source']??'')!=='vp3'||empty($item['source_id'])
                ||($artist!==''&&vp3_music_chat_words_v1((string)($item['artist']??''))!==$artist))continue;
            foreach($variants as $type=>$variant){
                $join=$type!=='and';$and=$type!=='compact';
                if($key($item['title'],$join,$and)===$variant){
                    $sets[$type][$item['source_id']]=$item;
                    $sets['both'][$item['source_id']]=$item;
                }
            }
        }
        $facts=[0];
        foreach($sets as $set)$facts[]=min(2,count($set));
        if(!$this->choose($facts))return $ranked;
        return array_values($sets[$this->plan]);
    }
}

function vp3_flow_song_v1(array $plan): bool
{
    return ($plan['intent']??null)==='play'&&($plan['source']??null)==='vp3'&&($plan['requested_count']??0)===1
        &&!empty($plan['exact'])&&!empty($plan['query'])&&!empty($plan['autoplay'])&&empty($plan['selection'])
        &&empty($plan['error'])&&empty($plan['requires_match']);
}

// Ignore removed replies, private exclusions, other authors and evidence from
// a different access revision. The settings row never holds message contents.
function vp3_flow_cases_v1(PDO $pdo,array $user,int $aid,int $cid,string $kind,array $b): array
{
    $owner=(int)$user['id'];$task=$b['focus']??'';$music=$kind==='media'&&$task==='play';
    $state=$b['workflow']??vp3_flow_initial_v1();
    $phone=table_exists('vp3_paired_phone_turns_v1')?
        'AND NOT EXISTS(SELECT 1 FROM vp3_paired_phone_turns_v1 p WHERE p.conversation_id=u.conversation_id AND p.user_message_id=u.id)':'';
    $q=$pdo->prepare("SELECT a.id,a.context_json,u.id AS question,u.message AS prompt,u.context_json AS input_context
        FROM (SELECT id,conversation_id,context_json,message FROM chat_messages
              WHERE conversation_id=? AND role='assistant' AND user_id IS NULL AND id>? ORDER BY id DESC LIMIT 120) a
        JOIN chat_conversations c ON c.id=a.conversation_id
        JOIN chat_messages u ON u.id=CAST(JSON_EXTRACT(CASE WHEN JSON_VALID(a.context_json) THEN a.context_json ELSE '{}' END,'$.chat_user_message_id') AS SIGNED)
          AND u.conversation_id=a.conversation_id
        WHERE c.user_id=? AND CAST(COALESCE(c.user_agent_id,0) AS CHAR)=?
          AND u.user_id=? AND u.role='user' AND u.id>? AND u.id<a.id AND TRIM(a.message)<>'' AND a.context_json LIKE '%\"workflow\"%' $phone
        ORDER BY a.id DESC");
    $q->execute([$cid,$b['after'],$owner,(string)$aid,$owner,$b['after']]);
    $starts=$music?vp3_everyday_starts_v1($pdo,$user,$aid,$cid,$b,$b['style'],$b['after'],0,0):[];
    $cases=[];$plans=vp3_flow_plans_v1($music);
    while($row=$q->fetch(PDO::FETCH_ASSOC)){
        $ctx=json_decode($row['context_json']??'',true,32);
        $input=json_decode($row['input_context']??'{}',true,16);
        $id=(int)$row['question'];$reply=(int)$row['id'];
        $marker=$ctx['everyday_learning_v1']??null;$sample=$marker['workflow']??null;
        if(!is_array($sample)||!is_array($input)||isset($cases[$id])||($ctx['chat_user_message_id']??null)!==$id
            ||($marker['kind']??null)!==$kind||($marker['stamp']??null)!==$b['stamp']||($marker['activity']??null)!==$task
            ||!is_string($sample['plan']??null)||!isset($plans[$sample['plan']])||!vp3_flow_facts_valid_v1($sample['facts']??null,$music))continue;
        if($music){
            $ref=$ctx['music_chat_v1']??[];
            if(($marker['source']??null)!=='player'||!vp3_everyday_private_pair_v1($ctx,$input)||empty($ref['result_id'])
                ||($ref['owner_user_id']??null)!==$owner||($ref['agent_id']??null)!==$aid||($ref['conversation_id']??null)!==$cid)continue;
        }elseif(!vp3_everyday_clean_v1($ctx,$input)||!in_array($marker['source']??null,['named','request'],true)
            ||($marker['request']??null)!==hash('sha256',$row['prompt']))continue;
        $facts=$sample['facts'];$plan=$sample['plan'];
        $pick=vp3_flow_pick_v1($facts,$plan,$music);
        $mark=$state['marks'][$reply]??'';
        $confirmed=($starts[$id]['reply']??null)===$reply;
        $cost=$ctx['execution']['cloud_tokens_debited']??null;$ms=$ctx['execution']['latency_ms']??null;
        $cases[$id]=['reply'=>$reply,'question'=>$id,'facts'=>$facts,'plan'=>$plan,'pick'=>$pick,'mark'=>$mark,
            'confirmed'=>$confirmed,'ms'=>is_int($ms)&&$ms>0?$ms:null,'cost'=>is_int($cost)&&$cost>=0?$cost:null];
        if(count($cases)===20)break;
    }
    return array_values($cases);
}

function vp3_flow_outcome_v1(array $c,bool $music): array
{
    $mark=$c['mark'];$pick=$c['pick'];$facts=$c['facts'];
    $done=$mark==='done'||($mark===''&&$c['confirmed']);
    $failure=in_array($mark,['retry','wrong','unfinished'],true);
    $target=$done?$pick:null;$cause=$failure?$mark:null;
    if($music){
        if(!$pick){
            $cause=$facts[0]===2||$facts[3]===2?'ambiguous':($facts[3]===1?'spelling':'missing');
            // A unique eligible normalized title is a replayable lookup.
            // It cannot establish that the owner listened to the song.
            if($facts[0]===0&&$facts[3]===1)$target=1;
        }
    }elseif(str_starts_with($mark,'k')){
        $slot=(int)substr($mark,1);
        // Convert the shown citation back to its original retrieval slot.
        $target=$slot===1?$pick:($slot===$pick?1:$slot);
        if($target!==$pick)$cause='ranking';
    }
    return ['target'=>$target,'cause'=>$cause,'done'=>$done?true:($failure||!$pick?false:null)];
}

/** Pure replay. Ignore unknown completion and missing accounting. Score every
 * candidate against the same answer key, including prior successful turns. */
function vp3_flow_review_v1(array $cases,array $state,bool $music): array
{
    $plans=vp3_flow_plans_v1($music);
    $active=$state['active'];$causes=[];$rows=[];$key=[];$watch=[];
    $stats=array_fill_keys(array_keys($plans),['hits'=>0,'lost'=>0,'tries'=>0,'completed'=>0,'known'=>0,'retries'=>0,
        'ms'=>null,'cost'=>null,'time_samples'=>0,'cost_samples'=>0]);
    foreach($cases as $c){
        $out=vp3_flow_outcome_v1($c,$music);
        $reason=$out['cause'];$plan=$c['plan'];
        if($reason!==null)$causes[$reason]=($causes[$reason]??0)+1;
        if($plan===$active&&$c['question']>$state['after']&&($reason!==null||$out['done']===true||$out['target']!==null))
            $watch[]=$reason!==null;
        $s=&$stats[$plan];
        $s['tries']++;$s['completed']+=(int)($out['done']===true);$s['known']+=(int)($out['done']!==null);
        $s['retries']+=(int)($c['mark']==='retry');
        if($c['ms']!==null){$s['ms']+=$c['ms'];$s['time_samples']++;}
        if($c['cost']!==null){$s['cost']+=$c['cost'];$s['cost_samples']++;}
        unset($s);
        $rows[]=['reply'=>$c['reply'],'plan'=>$plan,'choice'=>$c['mark'],'cause'=>$reason,'confirmed'=>$c['confirmed'],
            'found'=>$c['pick']>0,'slots'=>$music?0:count($c['facts'])];
        if($out['target']!==null)$key[]=[$c['facts'],$out['target']];
    }
    $predictions=[];
    foreach($stats as $plan=>&$s){
        foreach($key as [$facts,$target]){
            $prediction=vp3_flow_pick_v1($facts,$plan,$music);
            $predictions[$plan][]=$prediction;
            $match=$prediction===$target;
            $s['hits']+=(int)$match;
            if(!$match&&vp3_flow_pick_v1($facts,$active,$music)===$target)$s['lost']++;
        }
        if($s['time_samples'])$s['ms']=round($s['ms']/$s['time_samples']);
    }
    unset($s);
    arsort($causes);
    $regressed=$state['previous']!==null&&array_slice($watch,0,2)===[true,true];
    $winner=null;$best=$stats[$active]['hits'];
    if(!$regressed&&count($key)>=3&&max([0,...array_values($causes)])>=2){
        foreach($stats as $plan=>$v){
            // Do not re-offer an equivalent declined or rolled-back method.
            if($state['blocked']!==null&&$predictions[$plan]===$predictions[$state['blocked']])continue;
            if($v['lost']||$v['hits']<=$best||$v['hits']-$stats[$active]['hits']<2)continue;
            $winner=$plan;$best=$v['hits'];
        }
    }
    return ['plans'=>$plans,'music'=>$music,'active'=>$active,'previous'=>$state['previous'],'reason'=>$state['reason'],
        'regressed'=>$regressed,'observations'=>count($watch),'winner'=>$winner,'cases'=>$rows,'causes'=>$causes,
        'samples'=>count($key),'stats'=>$stats,'blocked'=>$state['blocked']];
}

function vp3_flow_view_v1(PDO $pdo,array $user,int $aid,int $cid,string $kind,array $b): array
{
    $state=$b['workflow']??vp3_flow_initial_v1();
    $cases=vp3_flow_cases_v1($pdo,$user,$aid,$cid,$kind,$b);
    $task=$b['focus']??'';
    $token=hash('sha256',json_encode([$b['stamp'],$kind,$task,$state,$cases],JSON_THROW_ON_ERROR));
    return ['token'=>$token]+vp3_flow_review_v1($cases,$state,$kind==='media'&&$task==='play');
}

function vp3_flow_restore_v1(array &$state,int $after,string $reason): void
{
    $state['blocked']=$state['active'];$state['active']=$state['previous'];$state['previous']=null;
    $state['after']=$after;$state['reason']=$reason;
}

function vp3_flow_change_v1(PDO $pdo,array $user,int $aid,int $cid,string $kind,array &$b,array $input): void
{
    $state=$b['workflow']??vp3_flow_initial_v1();
    $v=vp3_flow_view_v1($pdo,$user,$aid,$cid,$kind,$b);
    $decision=$input['decision']??null;
    $stale=static fn()=>throw new RuntimeException('Results changed. Refresh Workflow learning.',409);
    if(($input['token']??null)!==$v['token'])$stale();
    if($v['regressed']&&!in_array($decision,['recover','undo'],true))$stale();
    if($decision==='rate'){
        $id=$input['reply']??null;$choice=$input['choice']??null;
        $i=array_search($id,array_column($v['cases'],'reply'),true);
        if($i===false)$stale();
        $row=$v['cases'][$i];
        if(!is_string($choice)||(!in_array($choice,['','retry','unfinished','wrong'],true)
            &&!($choice==='done'&&$row['found'])&&!(preg_match('/^k[1-8]$/D',$choice)&&(int)$choice[1]<=$row['slots'])))
            throw new InvalidArgumentException('Choose a valid outcome.',422);
        $state['marks']=array_intersect_key($state['marks'],array_flip(array_column($v['cases'],'reply')));
        if($choice==='')unset($state['marks'][$id]);else $state['marks'][$id]=$choice;
        $b['workflow']=$state;
        $v=vp3_flow_view_v1($pdo,$user,$aid,$cid,$kind,$b);
    }elseif($decision==='approve'&&$v['winner']){
        $state['previous']=$state['active'];$state['active']=$v['winner'];$state['reason']=null;
        $state['after']=vp3_response_fence_v1($pdo,$cid);
    }elseif($decision==='decline'&&$v['winner']){
        $state['blocked']=$v['winner'];$state['reason']='declined';
    }elseif($decision==='undo'&&$state['previous']!==null){
        vp3_flow_restore_v1($state,vp3_response_fence_v1($pdo,$cid),'undo');
    }elseif($decision==='reconsider'&&$state['blocked']!==null){
        $state['blocked']=null;$state['reason']=null;
    }elseif($decision!=='recover'||!$v['regressed'])$stale();
    if($v['regressed']&&$state['previous']!==null)
        vp3_flow_restore_v1($state,vp3_response_fence_v1($pdo,$cid),'regression');
    $b['workflow']=$state;
}
