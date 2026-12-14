<?php
declare(strict_types=1);
require_once __DIR__.'/agent-customization-v1.php';

/** Layout only. The app can change the order and visibility of built-in panels,
 * never the actions they perform or the owner's calling permissions. */
const VP3_OPERATOR_LAYOUT_DEFAULT_V1=[
    'cards'=>['insights','practice','calls','voicemail','contacts','schedules'],
    'compact'=>false,'pinned'=>true,
];

function vp3_operator_layout_validate_v1(mixed $layout):array
{
    $cards=$layout['cards']??null;
    if(!is_array($layout)||count($layout)!==3||!is_array($cards)||!array_is_list($cards)||!$cards
        ||count($cards)>count(VP3_OPERATOR_LAYOUT_DEFAULT_V1['cards'])
        ||!is_bool($layout['compact']??null)||!is_bool($layout['pinned']??null))
        vp3_phone_workspace_error_v1('operator_layout_invalid',422,'Choose a valid layout with at least one panel.');
    $seen=[];
    foreach($cards as $card){
        if(!is_string($card)||!in_array($card,VP3_OPERATOR_LAYOUT_DEFAULT_V1['cards'],true)||isset($seen[$card]))
            vp3_phone_workspace_error_v1('operator_layout_invalid',422,'Choose each available panel at most once.');
        $seen[$card]=true;
    }
    return ['cards'=>$cards,'compact'=>$layout['compact'],'pinned'=>$layout['pinned']];
}

/** Called inside the private review transaction, with the owner and line locked. */
function vp3_operator_app_v1(PDO $pdo,array $scope,array $line,array $input):array
{
    $owner=$scope['owner_user_id'];
    $agent=(int)$line['agent_id'];
    if(($input['line_agent']??null)!==$agent||$agent<1
        ||vp3_phone_workspace_selected_v1($pdo,$scope,vp3_phone_workspace_numbers_v1($pdo,$scope))!==(int)$line['id'])
        vp3_phone_workspace_error_v1('operator_line_changed',409,'The selected line changed. Reopen Operator.');
    $op=$input['operation']??null;
    if(!in_array($op,['load','save','undo','reset','observe','preview','try','keep','restore','dismiss','file','stop','resume'],true))
        vp3_phone_workspace_error_v1('operator_layout_invalid',422,'Unknown layout action.');
    $ready=table_exists('agent_personal_settings_v1');
    if(!$ready&&$op!=='load')vp3_phone_workspace_error_v1('operator_layout_unavailable',503,'Run Database Upgrade to save layouts.');
    $saved=$ready?vp3_personal_setting_read_v1($pdo,$owner,$agent,'operator','app_layout',true):['revision'=>0,'body'=>[]];
    $revision=$saved['revision'];$body=$saved['body'];
    if($revision&&(($body['format']??null)!==1||!isset($body['layout'])))
        vp3_phone_workspace_error_v1('operator_layout_version',409,'This layout needs a newer version of Operator.');
    $layout=vp3_operator_layout_validate_v1($body['layout']??VP3_OPERATOR_LAYOUT_DEFAULT_V1);
    $previous=isset($body['previous'])?vp3_operator_layout_validate_v1($body['previous']):null;
    $history=$body['history']??[];
    $row=$ready?vp3_trial_read_v1($pdo,$owner,$agent,'operator',true):['revision'=>0,'body'=>[]];
    $t=$row['body'];$now=time();
    $phase=vp3_trial_phase_v1($t,$now);
    $cards=$layout['cards'];
    $eligible=in_array('voicemail',$cards,true)&&$cards[0]!=='voicemail';
    // Never resurrect hidden panels or change density, pins or access.
    $candidate=$layout;
    $front=array_intersect(['voicemail','calls'],$cards);
    $candidate['cards']=array_merge($front,array_diff($cards,$front));
    if(isset($t['ticket'])&&(!$eligible||$t['base']!==$revision))
        throw new RuntimeException('The original layout changed.',409);
    if($op!=='load'&&($input['revision']??null)!==$revision)
        vp3_phone_workspace_error_v1('operator_layout_changed',409,'Another device changed your layout. Reload before saving.');
    if($op==='observe'){
        $panel=$input['panel']??null;
        if(!in_array($panel,$cards,true)||($input['visit']??null)!==$row['revision'])
            vp3_phone_workspace_error_v1('operator_visit_changed',409,'Open Operator again.');
        if($phase==='trial')vp3_trial_result_v1($t,$panel==='voicemail');
        elseif($phase==='learning'&&$eligible){
            // Advance even when five consecutive choices are identical.
            $t['sequence']=$row['revision']+1;
            $t['visits']=array_slice([...($t['visits']??[]),(int)($panel==='voicemail')],-5);
            $hits=array_sum($t['visits']);
            if(count($t['visits'])===5&&$hits>=4)$t=vp3_trial_offer_v1($t,$revision,$hits,5,$now);
        }
    }elseif($op==='preview'){
        vp3_trial_require_v1($t,$input,['offer','preview'],$now);
        $t['preview']=bin2hex(random_bytes(16));$t['expires']=$now+900;
    }elseif($op==='try'){
        vp3_trial_require_v1($t,$input,['preview'],$now);
        if(!is_string($input['preview']??null)||!hash_equals($t['preview'],$input['preview']))
            throw new RuntimeException('Preview the change again.',409);
        $t=vp3_trial_begin_v1($t,$now);
    }elseif($op==='file'){
        vp3_trial_require_v1($t,$input,['review'],$now);
        vp3_trial_file_v1($pdo,$scope['user'],$agent,$scope['conversation_id'],'operator',$t);
    }elseif(in_array($op,['dismiss','restore','keep'],true)){
        vp3_trial_require_v1($t,$input,$op==='dismiss'?['offer','preview']:['trial','review'],$now);
        $t=vp3_trial_end_v1($t,$op,$now);
    }elseif($op==='stop'||$op==='resume'){
        if(($input['visit']??null)!==$row['revision']||($op==='stop'?$phase!=='learning':$phase!=='off'))
            throw new RuntimeException('Preferences changed.',409);
        $t=['format'=>1,'disabled'=>$op==='stop','history'=>$t['history']??[]];
    }
    if(in_array($op,['save','undo','reset','keep'],true)){
        if($op==='undo'&&!$previous)
            vp3_phone_workspace_error_v1('operator_layout_no_undo',409,'There is no previous layout to restore.');
        $next=match($op){
            'save'=>vp3_operator_layout_validate_v1($input['layout']??null),
            'keep'=>$candidate,
            'undo'=>$previous,
            'reset'=>VP3_OPERATOR_LAYOUT_DEFAULT_V1
        };
        if($layout!==$next||$phase==='trial'&&$op==='save'){
            if(isset($t['ticket']))$t=vp3_trial_end_v1($t,'modify',$now);
            unset($t['visits'],$t['sequence']);
            $previous=$layout;$layout=$next;
            $history=array_slice([['event'=>$op,'at'=>time(),'revision'=>$revision+1],...$history],0,8);
            $revision=vp3_personal_setting_store_v1($pdo,$owner,$agent,'operator','app_layout',$revision,
                ['format'=>1,'layout'=>$layout,'previous'=>$previous,'history'=>$history]);
        }
    }
    $app=['revision'=>$revision,'layout'=>$layout,'previous'=>$previous,'history'=>$history,
        'defaults'=>VP3_OPERATOR_LAYOUT_DEFAULT_V1,'writable'=>$ready];
    if($ready){
        $version=vp3_trial_write_v1($pdo,$owner,$agent,'operator',$row,$t);
        $view=vp3_trial_view_v1('operator',$t,$now)+['visit'=>$version,'eligible'=>in_array('voicemail',$layout['cards'],true)&&$layout['cards'][0]!=='voicemail'];
        if(in_array($view['phase'],['preview','trial','review'],true))$view['candidate']=$candidate;
        if($view['phase']==='preview')$view['preview']=$t['preview'];
        if($view['phase']==='trial')$app['layout']=$candidate;
        if($view['phase']==='review'){
            require_once __DIR__.'/agent-learning-knowledge-v1.php';
            $view['filing']=vp3_learning_can_file_v1($pdo,$scope['user']);
        }
        $app['personal']=$view;
    }
    return ['app'=>$app];
}
