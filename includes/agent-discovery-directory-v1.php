<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-runtime-v1.php';
require_once __DIR__.'/agent-customization-v1.php';

/** These three apps already own their dashboards. Other registered specialists
 * use the shared home. A user-supplied label never determines a destination. */
function vp3_shared_specialist_home_v1(string $id): bool
{
    return isset(vp3_specialist_catalog_v1()[$id])&&!in_array($id,['education','curiosity','operator'],true);
}

function vp3_directory_pins_valid_v1(array $body): bool
{
    $pins=$body['pins']??null;
    if(($body['format']??null)!==1||count($body)!==2||!is_array($pins)||!array_is_list($pins))return false;
    $catalog=vp3_specialist_catalog_v1();$seen=[];
    foreach($pins as $id){
        if(!is_string($id)||!isset($catalog[$id])||isset($seen[$id]))return false;
        $seen[$id]=true;
    }
    return true;
}

/** Reads are on demand. Pin changes run under the same owner lock as layout
 * changes. Keep disabled favorites private, so reenabling an app is reversible. */
function vp3_discovery_directory_v1(PDO $pdo,array $user,int $aid,string $scope,array $input): array
{
    $op=$input['operation']??null;
    if(!in_array($op,['list','pin'],true))throw new InvalidArgumentException('Choose a directory action.',422);
    if(!table_exists('agent_personal_settings_v1'))throw new RuntimeException('Run Database Upgrade.',503);
    $roster=vp3_specialist_management_state_v1($pdo,$user);
    if(!$roster['ready'])throw new RuntimeException('Specialist settings unavailable.',503);
    $items=[];$permissions=[];
    foreach($roster['specialists'] as $row){
        if(!$row['allowed']||!$row['rail_visible'])continue;
        $id=$row['id'];
        $items[$id]=['id'=>$id,'label'=>$row['label'],'name'=>$row['display_name'],
            'description'=>$row['description'],'mode'=>$row['activity_mode']];
        $permissions[]=vp3_specialist_runtime_stamp_v1($row);
    }
    $uid=(int)$user['id'];
    $stamp=hash('sha256',json_encode([$scope,$permissions],JSON_THROW_ON_ERROR));
    try{
        $record=vp3_personal_setting_read_v1($pdo,$uid,$aid,'directory','pinned_specialists',$op==='pin');
        $revision=$record['revision'];
        $editable=!$revision||(is_array($record['body'])&&vp3_directory_pins_valid_v1($record['body']));
        $pins=$editable?($record['body']['pins']??[]):[];
    }catch(JsonException){
        $revision=0;$editable=false;$pins=[];
    }
    if($op==='pin'){
        $id=$input['kind']??null;
        if(!is_string($id)||!is_bool($input['pinned']??null)||array_diff(array_keys($input),
            ['action','operation','owner','agent','cid','scope','csrf_token','kind','pinned','directory_revision','stamp']))
            throw new InvalidArgumentException('Choose a specialist to pin or unpin.',422);
        if(!isset($items[$id]))throw new RuntimeException('Specialist unavailable.',403);
        if(!$editable||($input['directory_revision']??null)!==$revision||($input['stamp']??null)!==$stamp)
            throw new RuntimeException('Your specialist list changed.',409);
        if(in_array($id,$pins,true)!==$input['pinned']){
            $pins=$input['pinned']?[...$pins,$id]:array_values(array_diff($pins,[$id]));
            $revision=vp3_personal_setting_store_v1($pdo,$uid,$aid,'directory','pinned_specialists',$revision,
                ['format'=>1,'pins'=>$pins]);
        }
    }
    return ['items'=>array_values($items),'pins'=>array_values(array_intersect($pins,array_keys($items))),
        'revision'=>$revision,'stamp'=>$stamp,'editable'=>$editable];
}
