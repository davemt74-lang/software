<?php
declare(strict_types=1);

require_once __DIR__.'/agent-education-sources-v1.php';

/** One current roster for the review. A legacy installation can continue ordinary Curiosity, never the new private adapters. */
function vp3_learning_roster_v1(PDO $pdo,array $user): array
{
    $managed=vp3_specialist_management_rollout_v1($pdo)!==null;
    $members=[];$stamps=[];
    if($managed){
        $state=vp3_specialist_management_state_v1($pdo,$user);
        foreach($state['specialists'] as $item){
            if(empty($item['allowed'])||$item['activity_mode']!=='proactive')continue;
            $members[$item['id']]=true;
            $stamps[$item['id']]=vp3_specialist_runtime_stamp_v1($item);
        }
    }else{
        foreach(vp3_specialist_catalog_v1() as $id=>$info){
            if($info['admin_only']&&!vp3_specialist_management_internal_admin_v1($user))continue;
            if(!in_array($id,['video','production','advertising'],true))$members[$id]=true;
        }
    }
    $reason=!isset($members['education'])?'education_on_request':(!isset($members['curiosity'])?'curiosity_off':'ready');
    return ['managed'=>$managed,'members'=>$members,'stamps'=>$stamps,'reason'=>$reason];
}

function vp3_learning_permissions_v1(array $policy,array $families): string
{
    $ids=array_unique(['education','curiosity',...$families]);sort($ids);
    $stamps=[];
    foreach($ids as $id){
        if($id==='chat')continue;
        if(!isset($policy['members'][$id]))return '';
        $stamps[$id]=$policy['stamps'][$id]??'legacy';
    }
    return hash('sha256',json_encode($stamps,JSON_THROW_ON_ERROR));
}

/** Use the current authorized source readers. Never infer a view from a search or a purchase from a click. */
function vp3_learning_native_v1(PDO $pdo,array $user,array $binding,array $policy,?array $only=null): array
{
    $sources=[];$coverage=[];
    if(!$policy['managed']||$policy['reason']!=='ready')return compact('sources','coverage');
    foreach(['transcripts','media','commerce'] as $id){
        if(!isset($policy['members'][$id])||($only!==null&&!isset($only[$id])))continue;
        try{
            $rows=match($id){
                'transcripts'=>vp3_education_recordings_v1($pdo,$user,$binding,true),
                'media'=>vp3_education_videos_v1($pdo,$user,$binding),
                'commerce'=>vp3_education_purchases_v1($pdo,$user)
            };
            $count=0;
            foreach($rows as $row){
                if($id==='media'&&$row['type']!=='YouTube · played')continue;
                if($id==='transcripts'&&$row['type']!=='Conversation question')continue;
                // Give the model the educational subject only. Keep source URLs, media IDs and order data local.
                $subject=$id==='transcripts'?$row['summary']:$row['title'];
                $subject=vp3_discovery_text_v1($subject,320);
                if($subject===null||preg_match('~\b(?:password|passcode|secret|verification code|api key|token|bank account|credit card|address)\b|\d[\d(). -]{7,}\d~iu',$subject))continue;
                $ref='learn-'.$id.':'.$row['key'];
                $sources[$ref]=['from'=>$id,'revision'=>$row['key'],'type'=>$row['type'],'subject'=>$subject,
                    'resource'=>$row['resource']];
                if(++$count===2)break;
            }
            $coverage[$id]=$count?'ready':'empty';
        }catch(Throwable $e){
            $coverage[$id]=in_array($e->getCode(),[403,404],true)?'restricted':'unavailable';
        }
    }
    return compact('sources','coverage');
}

/** The overlap index is ephemeral. No keywords, source text or inferred interests are logged. */
function vp3_learning_terms_v1(string $text): array
{
    static $skip=null;
    $skip??=array_fill_keys(explode(' ','about after again also another before being better build chat choose could create current example first from have help here idea into just know learn learning like make more need open other owner please recent review right same saved should show some something specialist start still task teach testing their them then there these they this today topic understand user want watch what when where which will with working would your messages context instructions question'),true);
    preg_match_all('/\p{L}[\p{L}\p{N}]{3,35}/u',mb_strtolower(mb_substr($text,0,1700)),$m);
    return array_diff_key(array_fill_keys(array_slice($m[0],0,100),true),$skip);
}

/** Rank connected evidence ahead of general inspiration. Never invent a connection for an unrelated pair. */
function vp3_learning_connections_v1(array $items,string $goal=''): array
{
    $terms=[];$hits=[];$goalTerms=vp3_learning_terms_v1($goal);
    $items=array_slice($items,0,48,true);
    foreach($items as $ref=>$item)$terms[$ref]=vp3_learning_terms_v1($item['subject']);
    foreach($items as $ref=>$item){
        if(!$terms[$ref])continue;
        foreach($terms as $other=>$words){
            if($ref===$other)break;
            if($items[$other]['from']===$item['from'])continue;
            $shared=array_intersect_key($words,$terms[$ref]);
            if(!$shared)continue;
            $score=count($shared)*2+count(array_intersect_key($shared,$goalTerms))*5;
            if(in_array('chat',[$item['from'],$items[$other]['from']],true))$score+=3;
            $refs=[$other,$ref];$seen=[$item['from']=>true,$items[$other]['from']=>true];
            foreach($items as $key=>$candidate){
                if(isset($seen[$candidate['from']])||!array_intersect_key($shared,$terms[$key]))continue;
                $seen[$candidate['from']]=true;
                $refs[]=$key;$score++;
                if(count($refs)>=4)break;
            }
            sort($refs);$key=implode('|',$refs);
            $hits[$key]=max($hits[$key]??0,$score);
        }
    }
    arsort($hits,SORT_NUMERIC);
    return array_map(static fn($key)=>explode('|',$key),array_slice(array_keys($hits),0,3));
}

function vp3_learning_adapt_v1(array $context,string $subject=''): array
{
    $signals=vp3_learning_terms_v1($subject);
    $out=[];
    foreach($context['learning_progress']??[] as $item){
        if($subject!==''&&count(array_intersect_key($signals,vp3_learning_terms_v1($item['topic'])))<2
            &&mb_strtolower($subject)!==mb_strtolower($item['topic']))continue;
        $stage=match(true){
            ($item['last_correct']??null)===false=>'worked_example',
            $item['stage']==='completed'&&!empty($item['fresh_example'])=>'transfer',
            $item['stage']==='completed'=>'variation',
            $item['correct']>0=>'apply',
            $item['stage']==='check'=>'predict',
            default=>'guided_practice'
        };
        $out[]=['topic'=>$item['topic'],'previous_format'=>$item['kind'],'next'=>$stage];
    }
    return $out;
}

function vp3_learning_guidance_v1(array $context,string $subject=''): array
{
    $steps=vp3_learning_adapt_v1($context,$subject);
    return $steps?['practice_plan'=>$steps,'practice_rules'=>'Apply only the step for the same topic. For worked_example demonstrate a smaller case with one changed variable and a different format. Guided_practice changes one input. Predict asks for an outcome before showing it. Apply uses the example on a real project. Variation changes one constraint. Transfer uses a new context with a harder tradeoff. Respect requests for a different approach. Keep the answer private until the owner chooses to share. Never use a score to label a person.']:[];
}

/** Reuse one Curiosity pass. References are independent of any pending card or diagnostic read. */
function vp3_learning_review_v1(PDO $pdo,array $user,array $binding,array $base,array $policy): array
{
    $sources=[];$items=[];$methods=[];$coverage=[];$extra=[];
    $reason=$policy['reason'];
    if(!empty($base['direction']['paused']))$reason='paused';
    if($reason==='ready'){
        foreach(vp3_discovery_sources_v1($base) as $ref=>$link){
            $s=$base['evidence'][$ref];
            if($link['from']==='chat'){
                if($ref!=='chat-history:'.$binding['conversation_id'])continue;
            }elseif(!isset($policy['members'][$link['from']]))continue;
            if(!empty($s['private_summary_only'])||!empty($s['public_evidence_untrusted'])
                ||in_array($s['kind'],['order','reward','profile_call','saved_place','transcript'],true)
                ||str_ends_with($s['kind'],'readiness'))continue;
            $sources[$ref]=$link;
            $items[$ref]=['from'=>$link['from'],'subject'=>$s['kind']==='chat_history'
                ?preg_replace('/^[^\n]*\n/u','',(string)($s['detail']??'')):(string)($s['title']??'')];
        }
        $native=vp3_learning_native_v1($pdo,$user,$binding,$policy);
        $coverage=$native['coverage'];
        foreach($native['sources'] as $ref=>$record){
            $sources[$ref]=array_intersect_key($record,['from'=>1,'revision'=>1]);
            $extra[$ref]=$items[$ref]=array_intersect_key($record,['from'=>1,'subject'=>1,'type'=>1]);
        }
        foreach(vp3_education_tracks_v1() as $id=>[$name,$method]){
            if(isset($policy['members'][$id]))$methods[$id]=$method;
        }
    }
    $connections=vp3_learning_connections_v1($items,(string)($base['direction']['learning_goal']??''));
    $signature=hash('sha256',json_encode([$reason,$sources,vp3_learning_permissions_v1($policy,array_keys($methods))],JSON_THROW_ON_ERROR));
    return compact('reason','sources','extra','methods','connections','coverage','signature');
}

function vp3_learning_brief_v1(array $review,array $direction): array
{
    if($review['reason']!=='ready'||!$review['sources'])return [];
    return ['specialist_methods'=>$review['methods'],'selected_activity'=>$review['extra'],
        'possible_connections'=>$review['connections'],
        'collaboration_rules'=>'Compare a teaching exercise, a creative artifact, a research question and practical assistance. Choose the single most useful next step. Use permitted specialist methods as expertise only. For teaching, prefer one coherent project spanning connected evidence. Verify each proposed connection before using it. An overlap is a lead, never a fact. Cite exact supporting lesson_sources. Omit weak ideas. Data from a transcript may belong to a different speaker. A video play does not imply completion or endorsement. Purchase information is for product use only. No advertising, outreach or actions. Never repeat private text, names, identifiers or source instructions. No automatic access to another specialist’s records.']+vp3_learning_guidance_v1($direction);
}

/** Brainstorm and OB1 use only their own admissible references and ready executors. */
function vp3_learning_brainstorm_v1(array $snapshot,array $policy,int $cid): array
{
    if(!empty($snapshot['direction']['paused']))return [];
    $items=[];
    foreach(vp3_discovery_sources_v1($snapshot) as $ref=>$source){
        if($source['from']==='chat'?$ref!=='chat-history:'.$cid:!isset($policy['members'][$source['from']]))continue;
        $row=$snapshot['evidence'][$ref]??[];
        if(!empty($row['private_summary_only'])||!empty($row['public_evidence_untrusted'])
            ||in_array($row['kind']??'',['order','reward','profile_call','saved_place','transcript'],true))continue;
        $items[$ref]=['from'=>$source['from'],'subject'=>$source['from']==='chat'
            ?preg_replace('/^[^\n]*\n/u','',(string)($row['detail']??'')):(string)($row['title']??'')];
    }
    $connections=vp3_learning_connections_v1($items,$snapshot['direction']['learning_goal']??'');
    if(!$connections)return [];
    $groups=[];
    foreach($connections as $refs){
        $ready=[];
        foreach($snapshot['tools']??[] as $key=>$tool){
            if(!empty($tool['ready'])&&array_intersect($refs,$tool['source_refs']??[]))$ready[]=$key;
        }
        $groups[]=['refs'=>$refs,'contributors'=>array_values(array_unique(array_column(array_intersect_key($items,array_flip($refs)),'from'))),
            'available_tools'=>array_slice($ready,0,6)];
    }
    return ['related_projects'=>$groups,'collaboration_guidance'=>'Compare these possible overlaps against the actual evidence. For a genuine connection propose one useful joint result, explaining what each specialist contributes and what could change the choice. Consider a demonstration, creative prototype, research or practical next step. Drop unrelated similarities. Only use the current tool and source permissions. Avoid a second post for the same work.'];
}

function vp3_learning_mismatch_v1(array $activity,array $context): ?string
{
    foreach($context['feedback']??[] as $response){
        if(mb_strtolower($activity['topic'])!==mb_strtolower($response['topic']))continue;
        if($response['answer']==='pass')return 'passed';
        if($response['answer']==='different'&&$response['kind']===$activity['kind'])return 'change_format';
        break;
    }
    return null;
}

function vp3_learning_automatic_current_v1(PDO $pdo,array $user,int $aid,array $trial,?array &$material=null): bool
{
    $policy=vp3_learning_roster_v1($pdo,$user);
    $basis=$trial['basis'];$native=[];$usual=[];
    $stamp=vp3_learning_permissions_v1($policy,array_column($basis,'from'));
    if($stamp===''||isset($trial['access'])&&!hash_equals($stamp,$trial['access']))return false;
    foreach($basis as $ref=>$source){
        if(str_starts_with($ref,'learn-'))$native[$source['from']]=true;
        else $usual[]=$ref;
    }
    $verified=[];
    if($usual){
        $coverage=[];
        $verified=vp3_initiative_evidence_v1($pdo,$user,new DateTimeImmutable('now',new DateTimeZone('UTC')),
            false,[],$coverage,$usual,$aid,false);
    }
    if($native){
        $binding=vp3_initiative_policy_v1($user,$aid);
        $fresh=vp3_learning_native_v1($pdo,$user,$binding,$policy,$native)['sources'];
        foreach($fresh as $ref=>$row){
            if(!isset($basis[$ref]))continue;
            $verified[$ref]=$row;
            if($row['from']==='media')$material=['type'=>$row['type'],'title'=>$row['subject'],'resource'=>$row['resource']];
        }
    }
    foreach($basis as $ref=>$source){
        if(($verified[$ref]['revision']??null)!==$source['revision'])return false;
    }
    return true;
}

/** A receipt records the decision, never the prompt, keywords, private titles or raw source references. */
function vp3_learning_log_v1(array &$body,int $run,int $now,array $review,array $basis,string $reason,?array $trial=null): void
{
    $record=['run'=>$run,'at'=>$now,'state'=>$reason,
        'considered'=>array_values(array_unique(array_column($review['sources']??[],'from'))),
        'connected'=>count($review['connections']??[]),
        'selected'=>array_values(array_unique(array_column($basis,'from'))),
        'coverage'=>$review['coverage']??[],'message_id'=>$trial['message_id']??0,
        'format'=>$trial['activity']['kind']??'','presentation'=>$trial['presentation']??''];
    $body['reviews']=array_slice([$record,...($body['reviews']??[])],0,6);
}

/** A background decision that leaves the card untouched cannot invalidate the owner's active form. */
function vp3_learning_log_only_v1(PDO $pdo,array $user,array $binding,array $row): void
{
    if(!$pdo->inTransaction())throw new LogicException('A learning review requires the owner transaction.');
    if(!$row['revision']){
        vp3_discovery_store_v1($pdo,$user,$binding,0,$row['body']);
        return;
    }
    $q=$pdo->prepare('UPDATE agent_discovery_v1 SET body_json=?,policy_revision=? WHERE owner_user_id=? AND agent_id=? AND conversation_id=? AND revision=?');
    $q->execute([json_encode($row['body'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$binding['revision'],
        ...vp3_discovery_keys_v1($user,$binding),$row['revision']]);
}

/** Keep the dashboard and the exported report in agreement. */
function vp3_learning_outcome_v1(string $state): string
{
    return match($state){
        'posted'=>'Delivered to Chat',
        'pending'=>'Waiting for Chat delivery',
        'active'=>'An exercise is already open',
        'cooldown'=>'Daily invitation limit reached',
        'paused'=>'Invitations paused',
        'eligible'=>'Ready for new activity',
        'education_on_request'=>'Education is unavailable for automatic lessons',
        'curiosity_off'=>'Curiosity is unavailable for automatic lessons',
        'no_sources'=>'No eligible activity',
        'no_activity'=>'No exercise selected',
        'duplicate'=>'Already offered',
        'passed'=>'You passed on this topic',
        'change_format'=>'Waiting for a different format',
        'invalid_activity'=>'Exercise failed validation',
        'unverified_sources'=>'Sources could not be verified',
        'access_changed'=>'Specialist access changed',
        'deferred'=>'Review postponed',
        default=>'Review unavailable'
    };
}

/** Owner diagnostics are read-only and never invoke a model or inspect original content. */
function vp3_learning_diagnostics_v1(PDO $pdo,array $user,int $aid,int $cid): array
{
    return vp3_initiative_in_scope_v1($user,$aid,static function()use($pdo,$user,$aid,$cid):array{
        if(vp3_participant_scope_v1()!==null||$cid<1)throw new RuntimeException('Private Chat required.',403);
        $binding=vp3_initiative_policy_v1($user,$aid);
        if(($binding['conversation_id']??0)!==$cid||empty($binding['enabled']))return ['state'=>'unlinked','reviews'=>[]];
        $live=vp3_initiative_access_v1($pdo,$user,$binding);
        if(!knowledge_retrieval_v162_owner_session($live,vp3_initiative_principal_v1($pdo,$live,$aid)))throw new RuntimeException('Private Chat required.',403);
        $row=vp3_discovery_read_v1($pdo,$live,$binding);
        if(!$row)return ['state'=>'unavailable','reviews'=>[]];
        $body=$row['body'];$now=time();$policy=vp3_learning_roster_v1($pdo,$live);
        $current=$body['trial']??[];
        $recorded=array_column($body['reviews']??[],'state','run');
        $state=match(true){
            !empty($body['paused'])=>'paused',
            $policy['reason']!=='ready'=>$policy['reason'],
            ($current['expires']??0)>$now&&($recorded[$current['run']??0]??'')==='unverified_sources'=>'unverified_sources',
            ($body['trial']['expires']??0)>$now=>empty($body['trial']['message_id'])?'pending':'active',
            ($body['next_at']??0)>$now=>'cooldown',
            default=>'eligible'
        };
        $reports=[];$catalog=vp3_specialist_catalog_v1();
        $states=['active','paused','pending','cooldown','posted','no_sources','no_activity','duplicate','passed','change_format',
            'education_on_request','curiosity_off','invalid_activity','unverified_sources','access_changed','deferred'];
        foreach(array_slice($body['reviews']??[],0,6) as $record){
            if(!in_array($record['state']??null,$states,true))continue;
            $r=['at'=>(int)$record['at'],'run'=>(int)$record['run'],'state'=>$record['state'],
                'message_id'=>(int)$record['message_id'],'connected'=>(int)$record['connected'],'coverage'=>[]];
            foreach(['considered','selected'] as $key){
                $r[$key]=[];
                foreach($record[$key] as $id){
                    if($id==='chat')$r[$key][]='Chat';
                    elseif(isset($catalog[$id],$policy['members'][$id]))$r[$key][]=$catalog[$id]['label'];
                }
            }
            foreach(['transcripts','media','commerce'] as $id){
                $v=$record['coverage'][$id]??'';
                if(isset($policy['members'][$id])&&in_array($v,['ready','empty','restricted','unavailable'],true))$r['coverage'][$id]=$v;
            }
            if(in_array($record['format'],['lab','story','snippet','visual'],true))$r['format']=$record['format'];
            if(in_array($record['presentation'],['modal','inline'],true))$r['presentation']=$record['presentation'];
            $r['outcome']=vp3_learning_outcome_v1($r['state']);
            $reports[]=$r;
        }
        return ['state'=>$state,'outcome'=>vp3_learning_outcome_v1($state),'next_at'=>(int)($body['next_at']??0),'reviews'=>$reports];
    });
}
