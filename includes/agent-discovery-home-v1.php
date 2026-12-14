<?php
declare(strict_types=1);
require_once __DIR__.'/agent-discovery-directory-v1.php';

/** Stable destinations, never tool names or user-supplied code. The live
 * specialist still owns every section and all permissions on its actions. */
const VP3_DISCOVERY_HOMES_V1=[
    'education'=>['continue','examples','exercises','delivery'],
    'curiosity'=>['focus','activities','goal','feedback'],
];

function vp3_discovery_home_sections_v1(string $kind): array
{
    return VP3_DISCOVERY_HOMES_V1[$kind]??(vp3_shared_specialist_home_v1($kind)
        ?['workspace','activity','drafts','preferences']:[]);
}

function vp3_discovery_home_layout_v1(string $kind,mixed $layout): array
{
    $allowed=vp3_discovery_home_sections_v1($kind);
    $order=$layout['order']??null;$fold=$layout['collapsed']??null;
    if(!$allowed||!is_array($layout)||count($layout)!==3||!is_bool($layout['compact']??null)
        ||!is_array($order)||!array_is_list($order)||count($order)!==count($allowed)
        ||!is_array($fold)||!array_is_list($fold)||count($fold)>=count($allowed))
        throw new InvalidArgumentException('Choose an available home layout.',422);
    foreach([$order,$fold] as $ids){
        $seen=[];
        foreach($ids as $id){
            if(!is_string($id)||!in_array($id,$allowed,true)||isset($seen[$id]))
                throw new InvalidArgumentException('Use each section once.',422);
            $seen[$id]=true;
        }
    }
    return ['order'=>$order,'collapsed'=>array_values(array_intersect($order,$fold)),'compact'=>$layout['compact']];
}

/** Only the authenticated owner can write. A layout revision is independent of
 * exercises, reactions and seven-day trials. The caller locks the owner first. */
function vp3_discovery_home_v1(PDO $pdo,array $user,int $aid,string $kind,?array $input=null): ?array
{
    $sections=vp3_discovery_home_sections_v1($kind);
    if(!$sections)throw new InvalidArgumentException('Unknown home.',422);
    $op=$input['operation']??'load';
    if(!in_array($op,['load','save','reset','undo'],true))throw new InvalidArgumentException('Unknown layout action.',422);
    if(!table_exists('agent_personal_settings_v1')){
        if($input!==null)throw new RuntimeException('Run Database Upgrade.',503);
        return null;
    }
    $access=vp3_specialist_runtime_access_v1($pdo,$user,$kind);
    if(!$access['allowed']||(!isset(VP3_DISCOVERY_HOMES_V1[$kind])&&!$access['ready'])){
        if($input!==null)throw new RuntimeException('This specialist is unavailable.',403);
        return null;
    }
    $uid=(int)$user['id'];
    $stamp=hash('sha256',json_encode([$uid,$aid,$kind,vp3_specialist_runtime_stamp_v1($access)],JSON_THROW_ON_ERROR));
    $defaults=['order'=>$sections,'collapsed'=>[],'compact'=>false];
    try{
        $row=vp3_personal_setting_read_v1($pdo,$uid,$aid,$kind,'home_layout',$op!=='load');
        $body=$row['body'];$revision=$row['revision'];
        if($revision&&(($body['format']??null)!==1||!isset($body['layout'])))throw new InvalidArgumentException();
        $layout=vp3_discovery_home_layout_v1($kind,$body['layout']??$defaults);
        $previous=isset($body['previous'])?vp3_discovery_home_layout_v1($kind,$body['previous']):null;
    }catch(InvalidArgumentException|JsonException){
        // A newer format must not block the underlying app or get overwritten.
        if($input===null)return null;
        throw new RuntimeException('Update this app before saving your layout.',409);
    }
    if($op!=='load'){
        if(($input['home_revision']??null)!==$revision||($input['stamp']??null)!==$stamp)
            throw new RuntimeException('This layout or specialist has changed.',409);
        $next=match($op){
            'save'=>vp3_discovery_home_layout_v1($kind,$input['layout']??null),
            'reset'=>$defaults,
            'undo'=>$previous??throw new RuntimeException('No earlier layout is available.',409),
        };
        if($layout!==$next){
            $previous=$layout;$layout=$next;
            $revision=vp3_personal_setting_store_v1($pdo,$uid,$aid,$kind,'home_layout',$revision,
                ['format'=>1,'layout'=>$layout,'previous'=>$previous]);
        }
    }
    return compact('kind','revision','layout','previous','defaults','stamp');
}
