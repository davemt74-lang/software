<?php
declare(strict_types=1);

require_once __DIR__.'/music-listening-totals-v1.php';

/** Dashboard projection of the canonical, permission-checked audience report. */
function vp3_admin_music_summary_v1(?PDO $pdo,?array $user,array $context=[]):array
{
    if(!$pdo||!$user)return ['state'=>'unavailable','message'=>'Music listening measurements are temporarily unavailable.'];
    try{
        $report=music_listening_totals_v1_report($pdo,$user,[
            'protocol'=>MUSIC_LISTENING_TOTALS_V1_PROTOCOL,'action'=>'report','scope'=>'platform',
            'workspace_id'=>0,'channel'=>'all','traffic'=>'audience','group'=>'workspaces','limit'=>5,'offset'=>0,
        ],$context);
        return ['state'=>'ready','report'=>$report];
    }catch(MusicAnalyticsV1Exception $error){
        if($error->httpStatus===403)return ['state'=>'restricted','message'=>'Listening analytics access is required to view platform music totals.'];
        return ['state'=>'unavailable','message'=>in_array($error->publicCode,['schema_unavailable','source_unavailable'],true)
            ?'Music measurements need setup. Run Database Upgrade, then reopen the dashboard.'
            :'Music listening measurements are temporarily unavailable. Open Listening Analytics to review the source status.'];
    }catch(Throwable){
        return ['state'=>'unavailable','message'=>'Music listening measurements are temporarily unavailable. Try the dashboard again.'];
    }
}

function vp3_admin_music_duration_v1(int $milliseconds):string
{
    $seconds=intdiv($milliseconds,1000);
    if($seconds<60)return number_format($seconds).' s';
    if($seconds<3600)return intdiv($seconds,60).' min '.($seconds%60).' s';
    return number_format(intdiv($seconds,3600)).' h '.intdiv($seconds%3600,60).' min';
}
