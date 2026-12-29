<?php
declare(strict_types=1);

/** Re-read the active owner's approved cue at private drafting time. A plan
 * does not transfer authority, an old preference, or another role's style. */
function vp3_initiative_style_prompt_v2(PDO $db,array $user,array $binding,Vp3SpecialistRuntimeV1 $runtime,string $prompt,string $protocol):string
{
    if(!in_array($protocol,['vp3.initiative-draft.v1','vp3.initiative-office-report.v1'],true)
        ||$runtime->owner()!==(int)$user['id']||!table_exists('agent_personal_settings_v1'))return $prompt;
    $id=$runtime->specialist();
    $access=vp3_specialist_runtime_access_v1($db,$user,$id,true);
    if(empty($access['allowed'])||empty($access['ready'])||$access['activity_mode']!=='proactive'
        ||$runtime->stamp()!==vp3_specialist_runtime_stamp_v1($access))return $prompt;
    require_once __DIR__.'/agent-discovery-learning-v1.php';
    $cue=vp3_response_planner_v1($db,$user,$binding,[$id=>$access],time(),$id)[$id]??null;
    if($cue===null)return $prompt;
    $json=trim($prompt);
    $obj=json_decode($json,false,64);
    if(!$obj instanceof stdClass||property_exists($obj,'private_response_style'))return $prompt;
    if(!in_array($obj->response_kind??null,[null,'private_preparation','coordination_work','coordination_review',
        'chat.check_in','office_review','office_entry_review','office_agent_task'],true))return $prompt;
    // Preserve original JSON types and numeric precision. Never trim the
    // evidence or relax the tool envelope to accommodate an advisory cue.
    $field='"private_response_style":'.json_encode($cue,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $styled='{'.$field.((array)$obj?',':'').substr($json,1);
    return strlen($styled)<=200000?$styled:$prompt;
}
