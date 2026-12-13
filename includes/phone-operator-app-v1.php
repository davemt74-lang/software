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
    if(!in_array($op,['load','save','undo','reset'],true))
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
    if($op!=='load'){
        if(($input['revision']??null)!==$revision)
            vp3_phone_workspace_error_v1('operator_layout_changed',409,'Another device changed your layout. Reload before saving.');
        if($op==='undo'&&!$previous)
            vp3_phone_workspace_error_v1('operator_layout_no_undo',409,'There is no previous layout to restore.');
        $next=match($op){
            'save'=>vp3_operator_layout_validate_v1($input['layout']??null),
            'undo'=>$previous,
            'reset'=>VP3_OPERATOR_LAYOUT_DEFAULT_V1
        };
        if($layout!==$next){
            $previous=$layout;$layout=$next;
            $history=array_slice([['event'=>$op,'at'=>time(),'revision'=>$revision+1],...$history],0,8);
            $revision=vp3_personal_setting_store_v1($pdo,$owner,$agent,'operator','app_layout',$revision,
                ['format'=>1,'layout'=>$layout,'previous'=>$previous,'history'=>$history]);
        }
    }
    return ['app'=>['revision'=>$revision,'layout'=>$layout,'previous'=>$previous,'history'=>$history,
        'defaults'=>VP3_OPERATOR_LAYOUT_DEFAULT_V1,'writable'=>$ready]];
}
