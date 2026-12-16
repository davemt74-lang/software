<?php
declare(strict_types=1);
require_once __DIR__.'/agent-discovery-v1.php';
require_once __DIR__.'/agent-learning-knowledge-v1.php';
require_once __DIR__.'/agent-education-v1.php';
require_once __DIR__.'/agent-discovery-home-v1.php';
require_once __DIR__.'/agent-initiative-v1.php';
require_once __DIR__.'/agent-initiative-followthrough-v1.php';
require_once __DIR__.'/knowledge-retrieval-v162.php';

function vp3_discovery_require_v1(bool $ok): void
{
    if(!$ok)throw new InvalidArgumentException('Use the choices shown in the current activity.',422);
}

function vp3_discovery_change_v1(array $body,array $input,int $now): array
{
    $action=$input['action']??null;
    if($action==='focus'){
        $topic=vp3_discovery_text_v1($input['topic']??null,90);
        $seconds=$input['seconds']??null;
        vp3_discovery_require_v1($topic!==null&&in_array($seconds,[0,3600,86400,604800],true));
        $body['focus']=['topic'=>$topic,'until'=>$seconds?$now+$seconds:0];
    }elseif($action==='goal'){
        $goal=vp3_discovery_text_v1($input['topic']??null,120);
        vp3_discovery_require_v1($goal!==null);
        $body['goal']=$goal;
        unset($body['trial']);
    }elseif($action==='clear_goal'){
        unset($body['goal'],$body['trial']);
    }elseif($action==='clear_focus'){
        unset($body['focus']);
    }elseif($action==='pause'||$action==='resume'){
        $body['paused']=$action==='pause';
        if($body['paused'])unset($body['trial']);
    }elseif($action==='answer'||$action==='skip'){
        $t=$body['trial']??null;
        if(!$t||!empty($body['paused'])||$t['expires']<=$now||$t['id']!==($input['id']??null)){
            throw new RuntimeException('This activity changed.',409);
        }
        if($action==='answer'){
            $trial=$t['activity'];
            $index=$input['choice']??null;
            $answer=$input['answer']??null;
            vp3_discovery_require_v1(in_array($answer,['more','different','pass'],true));
            vp3_discovery_require_v1($index===null||(is_int($index)&&isset($trial['choices'][$index])));
            $memory=['id'=>$t['id'],'title'=>$trial['title'],'kind'=>$trial['kind'],'topic'=>$trial['topic'],'answer'=>$answer,'at'=>$now];
            if(isset($t['message_id']))$memory['message_id']=$t['message_id'];
            if($answer!=='pass'){
                if($index!==null)$memory['choice']=$trial['choices'][$index]['label'];
                $weights=$input['weights']??[];
                if($trial['kind']==='lab'){
                    vp3_discovery_require_v1(is_array($weights)&&array_is_list($weights)&&count($weights)===count($trial['axes']));
                    foreach($weights as $idx=>$value){
                        vp3_discovery_require_v1(is_int($value)&&$value>=0&&$value<=10);
                        $memory['priorities'][]=['label'=>$trial['axes'][$idx],'weight'=>$value];
                    }
                    $total=array_sum($weights);
                    if($index!==null&&$total){
                        $value=0;
                        foreach($weights as $j=>$weight)$value+=$weight*$trial['choices'][$index]['ratings'][$j];
                        $memory['result']='Illustrative fit  '.round(10*$value/$total).'%';
                    }
                }else vp3_discovery_require_v1($weights===[]);
                if($trial['kind']==='snippet'){
                    $values=$input['values']??null;
                    vp3_discovery_require_v1(is_array($values)&&array_is_list($values)&&count($values)===count($trial['inputs']));
                    foreach($trial['inputs'] as $j=>$spec){
                        $n=$values[$j];
                        vp3_discovery_require_v1(is_int($n)&&$n>=$spec['min']&&$n<=$spec['max']);
                        $memory['inputs'][]=['label'=>$spec['label'],'value'=>$n];
                    }
                    $result=vp3_learning_run_v1($trial['program'],$values);
                    vp3_discovery_require_v1($result!==null);
                    $memory['result']=$trial['output'].'  '.round($result,4);
                }
            }
            $previous=array_filter($body['responses']??[],static fn($r)=>$r['id']!==$memory['id']);
            $body['responses']=array_slice([$memory,...array_values($previous)],0,12);
        }
        unset($body['trial']);
    }elseif(in_array($action,['forget','revise'],true)){
        $found=false;
        foreach($body['responses']??[] as $i=>$item){
            if($item['id']!==($input['id']??null))continue;
            $found=true;
            if($action==='forget')unset($body['responses'][$i]);
            else{
                vp3_discovery_require_v1(in_array($input['answer']??null,['more','different','pass'],true));
                $item['answer']=$input['answer'];$item['at']=$now;
                if($item['answer']==='pass')unset($item['choice'],$item['priorities'],$item['inputs'],$item['result']);
                unset($body['responses'][$i]);array_unshift($body['responses'],$item);
            }
            break;
        }
        if(!$found)throw new RuntimeException('This response changed.',409);
        $body['responses']=array_values($body['responses']);
        // Retire any pending suggestion that may have depended on this response.
        unset($body['trial']);
    }elseif($action==='clear_feedback'){
        unset($body['responses'],$body['trial'],$body['offered'],$body['reviews'],$body['review_after']);
    }else throw new InvalidArgumentException('Unknown action.',422);
    return $body;
}

function vp3_discovery_public_v1(array $row,int $now): array
{
    $body=$row['body'];$focus=$body['focus']??null;
    $trial=empty($body['paused'])&&($body['trial']['expires']??0)>$now?$body['trial']:null;
    if($trial){
        $trial['from']=array_values(array_unique(array_column($trial['basis'],'from')));
        unset($trial['basis'],$trial['education'],$trial['access'],$trial['run']);
    }
    return ['revision'=>$row['revision'],'paused'=>!empty($body['paused']),
        'focus'=>$focus&&(!$focus['until']||$focus['until']>$now)?$focus:null,
        'trial'=>$trial,
        'goal'=>$body['goal']??null,'responses'=>$body['responses']??[],'next_at'=>$body['next_at']??0];
}

function vp3_discovery_controls_v1(PDO $pdo,array $user,int $aid,int $cid,array $input): array
{
    if($cid<1||$aid<0||vp3_participant_scope_v1()!==null||!has_permission('chat.access',$user))throw new RuntimeException('Private Chat required.',403);
    return vp3_initiative_in_scope_v1($user,$aid,static function()use($pdo,$user,$aid,$cid,$input):array{
        $write=!in_array($input['action']??null,['read','education_home','education_open','education_status','education_sources','education_create','education_workshop'],true);
        if(($input['action']??null)==='specialist_learning'&&in_array($input['operation']??null,['open','check','overview','tasks','offers','recent'],true))$write=false;
        if(($input['action']??null)==='specialist_dashboard'&&in_array($input['operation']??null,['open','source','prompts'],true))$write=false;
        if((($input['action']??null)==='home_directory'&&($input['operation']??null)==='list')
            ||(($input['action']??null)==='personal_home'&&($input['operation']??null)==='load'))$write=false;
        $work=static function()use($pdo,$user,$aid,$cid,$input,$write):array{
            if($write)vp3_initiative_owner_lock_v1($pdo,$user);
            $binding=vp3_initiative_policy_v1($user,$aid);
            if(($binding['conversation_id']??null)!==$cid||empty($binding['enabled']))throw new RuntimeException('This Agent is linked to a different Chat.',409);
            $principal=vp3_initiative_principal_v1($pdo,$user,$aid);
            if(!knowledge_retrieval_v162_owner_session($user,$principal))throw new RuntimeException('This Chat is private.',403);
            $live=vp3_initiative_access_v1($pdo,$user,$binding);
            if(!has_permission('chat.access',$live))throw new RuntimeException('Agent access changed.',403);
            $row=vp3_discovery_read_v1($pdo,$live,$binding,$write);
            if(!$row)throw new RuntimeException('Run Database Upgrade for discovery.',503);
            $scope=hash('sha256',json_encode([$binding['revision'],$user['id'],$aid,$cid],JSON_THROW_ON_ERROR));
            if(($input['action']??null)==='specialist_learning'){
                if(($input['scope']??null)!==$scope)throw new RuntimeException('This Chat changed.',409);
                require_once __DIR__.'/agent-discovery-learning-v1.php';
                if(in_array($input['operation']??null,['recent','playback'],true)){
                    $play=$input['operation']==='playback';
                    $keys=['action','owner','agent','cid','scope','csrf_token','operation'];
                    if($play)array_push($keys,'reply','play','play_action');
                    if(array_diff(array_keys($input),$keys))throw new InvalidArgumentException('Unexpected feedback field.',422);
                    $identity=['owner'=>(int)$live['id'],'agent'=>$aid,'cid'=>$cid,'scope'=>$scope];
                    if($play)return $identity+['confirmed'=>vp3_everyday_confirm_play_v1($pdo,$live,$aid,$cid,$scope,$input)];
                    return $identity+['recent'=>vp3_everyday_recent_v1($pdo,$live,$aid,$cid,$scope)];
                }
                if(($input['operation']??null)==='preferences'){
                    require_once __DIR__.'/agent-preference-board-v1.php';
                    return ['owner'=>(int)$live['id'],'agent'=>$aid,'cid'=>$cid,'scope'=>$scope,
                        'preferences_version'=>substr(hash_file('sha256',dirname(__DIR__).'/agent-preferences-v1.js'),0,16),
                        'preferences'=>vp3_pref_board_v1($pdo,$live,$aid,$cid,$scope,$input)];
                }
                if(($input['operation']??null)==='plans'){
                    require_once __DIR__.'/agent-project-board-v1.php';
                    return ['owner'=>(int)$live['id'],'agent'=>$aid,'cid'=>$cid,'scope'=>$scope,
                        'planner_version'=>substr(hash_file('sha256',dirname(__DIR__).'/agent-project-planner-v1.js'),0,16),
                        'plans'=>vp3_plan_board_v1($pdo,$live,$aid,$cid,$scope,$input)];
                }
                if(($input['operation']??null)==='strategies'){
                    require_once __DIR__.'/agent-strategy-board-v1.php';
                    return ['owner'=>(int)$live['id'],'agent'=>$aid,'cid'=>$cid,'scope'=>$scope,
                        'strategies'=>vp3_strategy_board_v1($pdo,$live,$aid,$cid,$scope,$input)];
                }
                if(($input['operation']??null)==='improvements'){
                    require_once __DIR__.'/agent-discovery-improvements-v1.php';
                    return ['owner'=>(int)$live['id'],'agent'=>$aid,'cid'=>$cid,'scope'=>$scope,
                        'improvements'=>vp3_improve_board_v1($pdo,$live,$aid,$cid,$scope,$input)];
                }
                if(($input['operation']??null)==='overview'){
                    if(array_diff(array_keys($input),['action','owner','agent','cid','scope','csrf_token','operation']))
                        throw new InvalidArgumentException('Unexpected dashboard field.',422);
                    return ['owner'=>(int)$live['id'],'agent'=>$aid,'cid'=>$cid,'scope'=>$scope,
                        'overview'=>array_values(vp3_outcome_roster_v1($pdo,$live,$aid,$scope,$cid))];
                }
                return ['owner'=>(int)$live['id'],'agent'=>$aid,'cid'=>$cid,'scope'=>$scope,
                    'learning'=>vp3_response_learning_v1($pdo,$live,$aid,$cid,$scope,$input)];
            }
            if(($input['action']??null)==='specialist_dashboard'){
                if(($input['scope']??null)!==$scope)throw new RuntimeException('This Chat changed.',409);
                require_once __DIR__.'/agent-discovery-prompts-v1.php';
                return ['owner'=>(int)$live['id'],'agent'=>$aid,'cid'=>$cid,'scope'=>$scope]
                    +vp3_specialist_dashboard_v1($pdo,$live,$aid,$cid,$binding,$input);
            }
            if(($input['action']??null)==='home_directory'){
                if(($input['scope']??null)!==$scope)throw new RuntimeException('This Chat changed.',409);
                $directory=vp3_discovery_directory_v1($pdo,$live,$aid,$scope,$input);
                return ['owner'=>(int)$live['id'],'agent'=>$aid,'cid'=>$cid,'scope'=>$scope,'directory'=>$directory];
            }
            if(($input['action']??null)==='personal_home'){
                if(($input['scope']??null)!==$scope)throw new RuntimeException('This Chat changed.',409);
                if(!is_string($input['kind']??null)||!is_string($input['operation']??null))throw new InvalidArgumentException('Choose a specialist and action.',422);
                $home=vp3_discovery_home_v1($pdo,$live,$aid,$input['kind'],$input);
                return ['owner'=>(int)$live['id'],'agent'=>$aid,'cid'=>$cid,'scope'=>$scope,'home'=>$home];
            }
            if(is_string($input['action']??null)&&str_starts_with($input['action'],'education_')){
                return vp3_education_controls_v1($pdo,$live,$binding,$row,$input,$scope,$write);
            }
            $now=time();$nativeMaterial=null;
            if(isset($row['body']['trial'])&&!vp3_learning_current_v1($pdo,$live,$aid,$row['body']['trial'],$nativeMaterial)){
                unset($row['body']['trial']);
            }
            if(!$write&&$nativeMaterial&&isset($row['body']['trial']))$row['body']['trial']['material']=$nativeMaterial;
            if(!$write&&!empty($row['body']['trial']['education']['key'])){
                require_once __DIR__.'/agent-education-build-v1.php';
                $material=vp3_education_material_v1($pdo,$live,$binding,$row['body']['trial']);
                if($material)$row['body']['trial']['material']=$material;
            }
            $notice=($input['action']??null)==='personal_notice';
            if($notice){
                if(($input['scope']??null)!==$scope||($input['revision']??null)!==$row['revision'])throw new RuntimeException('This Chat changed.',409);
                require_once __DIR__.'/agent-personal-feed-v1.php';
                vp3_personal_notices_v1($pdo,$live,$binding,$row['body'],true);
            }elseif($write){
                if(($input['scope']??null)!==$scope||($input['revision']??null)!==$row['revision']){
                    throw new RuntimeException('Another device updated this activity.',409);
                }
                $previousBody=$row['body'];
                if(($input['action']??null)==='image_reaction'){
                    if(!empty($row['body']['paused']))throw new RuntimeException('Curiosity is paused.',409);
                    require_once __DIR__.'/agent-discovery-image-v1.php';
                    $response=vp3_discovery_image_reaction_v1($pdo,$live,$aid,$cid,$input,$now);
                    $previous=array_filter($row['body']['responses']??[],static fn($r)=>$r['id']!==$response['id']);
                    $row['body']['responses']=array_slice([$response,...array_values($previous)],0,12);
                }else{
                    $row['body']=vp3_discovery_change_v1($row['body'],$input,$now);
                }
                vp3_learning_sync_v1($pdo,$live,$aid,$cid,$previousBody,$row['body'],$input);
                $row['revision']=vp3_discovery_store_v1($pdo,$live,$binding,$row['revision'],$row['body']);
            }
            vp3_learning_links_v1($pdo,$live,$row['body']);
            $personal=[];
            if(!$write||$notice){
                require_once __DIR__.'/agent-personal-feed-v1.php';
                $personal=vp3_personal_notices_v1($pdo,$live,$binding,$row['body']);
            }
            $reviews=[];$recent=[];$improvementPost=0;
            if(!$write||$notice){
                try{
                    require_once __DIR__.'/agent-discovery-learning-v1.php';
                    $reviews=vp3_monitor_attention_v1($pdo,$live,$aid,$cid,$scope);
                    $recent=vp3_everyday_recent_v1($pdo,$live,$aid,$cid,$scope);
                    if(table_exists('agent_personal_settings_v1')){
                        require_once __DIR__.'/agent-discovery-improvements-v1.php';
                        $pref=vp3_improve_state_v1($pdo,(int)$live['id'],$aid,$scope)['body'];
                        if($pref['reports'])$improvementPost=$pref['post'];
                    }
                }catch(Throwable $error){
                    error_log('Specialist review refresh unavailable ['.get_class($error).'].');
                }
            }
            return vp3_discovery_public_v1($row,$now)+['recent'=>$recent,'learning_reviews'=>$reviews,'improvement_post'=>$improvementPost,'home'=>vp3_discovery_home_v1($pdo,$live,$aid,'curiosity'),'personal'=>$personal,'filing'=>vp3_learning_can_file_v1($pdo,$live),'scope'=>$scope,'owner'=>(int)$live['id'],'agent'=>$aid,'cid'=>$cid];
        };
        return $write?vp3_initiative_followthrough_transaction_v1($pdo,$work):$work();
    });
}
