<?php
declare(strict_types=1);
require_once __DIR__.'/agent-strategy-library-v1.php';

function vp3_strategy_view_v1(PDO $pdo,array $ctx,array $b,array $roles,array $sources):array
{
    $cards=$trials=[];
    $outgoing=array_column($b['trials'],'source');
    foreach($b['trials'] as $kind=>$t){
        $v=vp3_strategy_status_v1($pdo,$ctx,$kind,$t,$roles,$sources);
        $v['token']=vp3_strategy_hash_v1([$t,$v]);
        if(isset($v['pending']))unset($v['pending']['hash']);
        $trials[]=$v;
    }
    foreach($sources as $id=>$s){
        if(in_array($id,$b['dismissed'],true))continue;
        $targets=[];$saved=in_array($id,$b['saved'],true);
        // A recipient cannot simultaneously teach its own method onward.
        // No recipient may participate in overlapping comparisons.
        if($saved&&($s['project']||!isset($b['trials'][$s['origin']]))){
            foreach($roles as $k=>$role){
                if(isset($b['trials'][$k])||$role['busy'])continue;
                foreach($outgoing as $ref){
                    if(isset($sources[$ref])&&!$sources[$ref]['project']&&$sources[$ref]['origin']===$k)continue 2;
                }
                $choice=vp3_strategy_adapt_v1($s,$k,$role);
                if($choice)$targets[]=$choice;
            }
        }
        usort($targets,static fn($a,$b)=>$b['score']<=>$a['score']?:strcmp($a['name'],$b['name']));
        $token=vp3_strategy_hash_v1([$s,$targets,$saved]);
        foreach($targets as &$option)unset($option['binding'],$option['score']);
        unset($option);
        $cards[]=$s+compact('targets','saved','token');
    }
    foreach(array_diff($b['saved'],array_keys($sources)) as $id){
        $cards[]=['id'=>$id,'saved'=>true,'unavailable'=>true,'targets'=>[],'token'=>vp3_strategy_hash_v1([$id,'unavailable'])];
    }
    usort($cards,static fn($a,$b)=>(int)$b['saved']<=>(int)$a['saved']);
    return ['methods'=>$cards,'trials'=>$trials,'dismissed'=>count($b['dismissed'])];
}

function vp3_strategy_board_v1(PDO $pdo,array $user,int $aid,int $cid,string $scope,array $input):array
{
    $uid=(int)$user['id'];$ctx=[$uid,$aid,$cid];
    vp3_strategy_need_v1(vp3_monitor_feed_v1($pdo,$uid,$aid,$cid),403);
    $decision=$input['decision']??'review';
    $choices=['review','save','dismiss','restore','remove','start','rate','keep','stop','inspect','draft','forget'];
    vp3_strategy_need_v1(in_array($decision,$choices,true),422);
    $write=!in_array($decision,['review','inspect','draft'],true);
    $keys=['action','operation','owner','agent','cid','scope','csrf_token','decision'];
    if($decision!=='review')$keys[]='revision';
    if($write)$keys[]='confirmed';
    if(in_array($decision,['save','dismiss','remove','start'],true))array_push($keys,'id','token');
    if($decision==='start')$keys[]='targets';
    if(in_array($decision,['inspect','draft','rate','keep','stop'],true))array_push($keys,'kind','token');
    if($decision==='rate')$keys[]='helpful';
    vp3_strategy_need_v1(!array_diff(array_keys($input),$keys),422);
    vp3_strategy_need_v1(!$write||($pdo->inTransaction()&&($input['confirmed']??null)===true),403);
    $row=vp3_strategy_read_v1($pdo,$uid,$aid,$scope,$write);$b=$row['body'];$revision=$row['revision'];
    vp3_strategy_need_v1($decision==='review'||($input['revision']??null)===$revision);
    [$roles,$sources]=vp3_strategy_catalog_v1($pdo,$user,$aid,$cid,$scope);
    $view=vp3_strategy_view_v1($pdo,$ctx,$b,$roles,$sources);
    if($decision==='review')return $view+compact('revision');
    if($decision==='forget')$b=vp3_strategy_empty_v1($scope);
    elseif($decision==='restore')$b['dismissed']=[];
    elseif(in_array($decision,['save','dismiss','remove','start'],true)){
        $id=$input['id']??null;vp3_strategy_need_v1(is_string($id),422);
        $card=array_column($view['methods'],null,'id')[$id]??null;
        vp3_strategy_need_v1($card&&$card['token']===($input['token']??null));
        vp3_strategy_need_v1($card['saved']===in_array($decision,['remove','start'],true));
        if($decision==='save'){
            vp3_strategy_need_v1(count($b['saved'])<32);
            $b['saved'][]=$id;
        }elseif($decision==='dismiss'){
            $b['dismissed']=array_slice([...$b['dismissed'],$id],-32);
        }elseif($decision==='remove'){
            $b['saved']=array_values(array_diff($b['saved'],[$id]));
            foreach($b['trials'] as $k=>$t)if($t['source']===$id)unset($b['trials'][$k]);
        }else{
            $targets=$input['targets']??null;
            vp3_strategy_need_v1(is_array($targets)&&array_is_list($targets)&&count($targets)>=1&&count($targets)<=3,422);
            vp3_strategy_need_v1(count($b['trials'])+count($targets)<=10);
            $options=array_column($card['targets'],null,'kind');
            $floor=vp3_response_fence_v1($pdo,$cid);
            foreach($targets as $k){
                vp3_strategy_need_v1(is_string($k)&&isset($options[$k])&&!isset($b['trials'][$k]));
                $adapt=vp3_strategy_adapt_v1($sources[$id],$k,$roles[$k]);
                $b['trials'][$k]=['source'=>$id,'id'=>bin2hex(random_bytes(32)),'binding'=>$adapt['binding'],
                    'floor'=>$floor,'until'=>time()+2*VP3_PERSONAL_WEEK_V1,'kept'=>false,'votes'=>[],'watch'=>[],'offset'=>0];
            }
        }
    }else{
        $kind=$input['kind']??null;vp3_strategy_need_v1(is_string($kind),422);
        $trial=array_column($view['trials'],null,'kind')[$kind]??null;
        vp3_strategy_need_v1($trial&&$trial['token']===($input['token']??null));
        $t=$b['trials'][$kind];
        if($decision==='stop')unset($b['trials'][$kind]);
        elseif($decision==='draft'){
            vp3_strategy_need_v1(!empty($trial['available']));
            return ['prefix'=>$trial['prefix']];
        }elseif($decision==='keep'){
            vp3_strategy_need_v1($trial['stage']==='review');
            $b['trials'][$kind]['kept']=true;
        }else{
            vp3_strategy_need_v1(in_array($trial['stage'],['rate','kept'],true)&&!empty($trial['pending']));
            [$ok,$answer]=vp3_strategy_evidence_v1($pdo,$ctx,$kind,$t);
            vp3_strategy_need_v1($ok&&$answer&&$trial['pending']['id']===$answer['id']);
            if($decision==='inspect'){
                $q=$pdo->prepare("SELECT message FROM chat_messages WHERE conversation_id=? AND role='assistant' AND user_id IS NULL AND id=?");
                $q->execute([$cid,$answer['id']]);
                return ['answer'=>mb_substr((string)$q->fetchColumn(),0,2400)];
            }
            vp3_strategy_need_v1(is_bool($input['helpful']??null),422);
            $v=[$answer['id'],$answer['hash'],$input['helpful']];
            if($t['kept']){
                if(count($t['watch'])===8){array_shift($t['watch']);$t['offset']++;}
                $t['watch'][]=$v;
            }else $t['votes'][]=$v;
            $b['trials'][$kind]=$t;
        }
    }
    $revision=vp3_personal_setting_store_v1($pdo,$uid,$aid,'directory','strategy_library',$revision,$b);
    return vp3_strategy_view_v1($pdo,$ctx,$b,$roles,$sources)+compact('revision');
}

/** Worker shares the existing Main Feed consent, owner lock, delivery budget
 * and deduplication history. Do not disclose a disabled or on-request role. */
function vp3_strategy_summaries_v1(PDO $pdo,array $user,int $aid,int $cid,string $scope):array
{
    $uid=(int)$user['id'];$b=vp3_strategy_read_v1($pdo,$uid,$aid,$scope)['body'];
    if(!$b['trials'])return [];
    [$roles,$sources]=vp3_strategy_catalog_v1($pdo,$user,$aid,$cid,$scope,true);
    $rows=[];
    foreach($b['trials'] as $k=>$t){
        $s=$sources[$t['source']]??null;
        if(!$s||!isset($roles[$k]))continue;
        $v=vp3_strategy_status_v1($pdo,[$uid,$aid,$cid],$k,$t,$roles,$sources);
        if($v['stage']==='suspended')continue;
        [$a,$n]=$v['counts']['A'];[$bWins,$m]=$v['counts']['B'];
        $diff=$n&&$m&&$n===$m?sprintf(' Change %+.0f percentage points.',100*($bWins/$m-$a/$n)):'';
        $text=$v['from'].' → '.$v['name'].' · '.$v['title'].'. Helpful replies · A '.$a.'/'.$n.', B '.$bWins.'/'.$m.'.'.$diff
            .' '.$v['confidence'].' confidence from '.$v['pairs'].' pairs.';
        if($v['watch'][1])$text.=' Since approval, '.implode('/',$v['watch']).' helpful.';
        if(!$n&&!$m)$text=$v['from'].' → '.$v['name'].' · '.$v['title'].'. Comparison approved. No results yet.';
        $rows[]=['id'=>$t['id'],'token'=>vp3_strategy_hash_v1([$t['id'],$text]),'stage'=>$v['stage'],'summary'=>$text.' '.$v['next'],'strategy'=>true,
            'priority'=>match($v['stage']){'restored'=>0,'review','ended'=>1,'rate'=>2,default=>3}];
    }
    usort($rows,static fn($a,$b)=>$a['priority']<=>$b['priority']);
    return $rows;
}
