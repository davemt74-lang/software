<?php
declare(strict_types=1);

require_once __DIR__.'/music-analytics-v1.php';
require_once __DIR__.'/music-listening-totals-v1.php';

/** One explicit first-page selector grammar for API, snapshots and native links. */
function vp3_music_performance_selectors_v1(string $view,array $selectors,?int $nowMs=null): array
{
    $nowMs??=(int)floor(microtime(true)*1000);
    $common=['workspace_id','channel','traffic'];
    $allowed=$view==='dated'?[...$common,'period','start_date','end_date','timezone','recording_id','album_id','site_id']:$common;
    if(!in_array($view,['dated','totals'],true)||array_diff(array_keys($selectors),$allowed)
        ||array_diff($common,array_keys($selectors)))music_analytics_v1_error('invalid_request',422,'Choose exact supported report selectors.');
    if($view==='totals'){
        $f=music_listening_totals_v1_filters(['protocol'=>MUSIC_LISTENING_TOTALS_V1_PROTOCOL,'action'=>'report','scope'=>'workspace','group'=>'tracks','limit'=>20,'offset'=>0]+$selectors);
        return array_intersect_key($f,array_flip($common));
    }
    if(($selectors['period']??null)!=='custom'||array_diff(['start_date','end_date','timezone'],array_keys($selectors)))
        music_analytics_v1_error('invalid_period',422,'Choose an absolute reporting period and timezone.');
    $f=music_analytics_v1_filters(['protocol'=>MUSIC_ANALYTICS_V1_PROTOCOL,'action'=>'report','limit'=>20,'offset'=>0]+$selectors,$nowMs);
    return array_intersect_key($f,array_flip(['workspace_id','period','start_date','end_date','timezone','channel','traffic','recording_id','album_id','site_id']));
}

function vp3_music_performance_report_input_v1(string $view,array $selectors): array
{
    return $view==='dated'
        ?['protocol'=>MUSIC_ANALYTICS_V1_PROTOCOL,'action'=>'report']+$selectors+['limit'=>20,'offset'=>0]
        :['protocol'=>MUSIC_LISTENING_TOTALS_V1_PROTOCOL,'action'=>'report','scope'=>'workspace','group'=>'tracks']+$selectors+['limit'=>20,'offset'=>0];
}

/** Read raw pairs: PHP's parsed query has already discarded duplicate selectors. */
function vp3_music_performance_destination_parse_v1(string $rawQuery): ?array
{
    if(strlen($rawQuery)>8192)music_analytics_v1_error('invalid_request',422,'The music report link is too long.');
    $pairs=[];$report=false;
    foreach(explode('&',$rawQuery) as $pair){
        if($pair==='')continue;
        [$key,$value]=array_pad(explode('=',$pair,2),2,'');
        $key=urldecode($key);$value=urldecode($value);
        if($key==='performance'||str_starts_with($key,'mp_')||str_starts_with($key,'performance['))$report=true;
        $pairs[]=[$key,$value,$pair];
    }
    if(!$report)return null;
    $allowed=['workspace','performance','mp_start_date','mp_end_date','mp_timezone','mp_channel','mp_traffic','mp_recording_id','mp_album_id','mp_site_id'];
    $values=[];
    foreach($pairs as [$key,$value,$raw]){
        if(preg_match('/%(?![0-9a-f]{2})/i',$raw)||!mb_check_encoding($key.$value,'UTF-8')||preg_match('/[\x00-\x1f\x7f]/',$key.$value))
            music_analytics_v1_error('invalid_request',422,'The music report link is invalid.');
        $reserved=in_array($key,['workspace','performance'],true)||str_starts_with($key,'mp_')||str_starts_with($key,'workspace[')||str_starts_with($key,'performance[');
        if(!$reserved)continue;
        if(!in_array($key,$allowed,true)||array_key_exists($key,$values))music_analytics_v1_error('invalid_request',422,'The music report link has duplicate or unsupported selectors.');
        $values[$key]=$value;
    }
    if(!isset($values['workspace'],$values['performance'],$values['mp_channel'],$values['mp_traffic'])
        ||!preg_match('/\A[1-9][0-9]{0,9}\z/D',$values['workspace'])||(float)$values['workspace']>2147483647)
        music_analytics_v1_error('invalid_request',422,'The music report link needs an explicit workspace and filters.');
    $view=$values['performance'];$selectors=['workspace_id'=>(int)$values['workspace'],'channel'=>$values['mp_channel'],'traffic'=>$values['mp_traffic']];
    foreach($values as $key=>$value){
        if(!str_starts_with($key,'mp_')||in_array($key,['mp_channel','mp_traffic'],true))continue;
        $field=substr($key,3);
        if($field==='album_id'){
            if(!preg_match('/\A[1-9][0-9]{0,9}\z/D',$value)||(float)$value>2147483647)music_analytics_v1_error('invalid_request',422,'Choose a valid report release.');
            $value=(int)$value;
        }
        $selectors[$field]=$value;
    }
    if($view==='dated')$selectors['period']='custom';
    $selectors=vp3_music_performance_selectors_v1($view,$selectors);
    return ['view'=>$view,'workspace_id'=>$selectors['workspace_id'],'input'=>vp3_music_performance_report_input_v1($view,$selectors)];
}

function vp3_music_performance_destination_href_v1(string $view,array $selectors): string
{
    $selectors=vp3_music_performance_selectors_v1($view,$selectors);
    $query=['workspace'=>$selectors['workspace_id'],'performance'=>$view];
    foreach(['start_date','end_date','timezone','channel','traffic','album_id','recording_id','site_id'] as $field){
        if(!array_key_exists($field,$selectors)||$selectors[$field]===''||$selectors[$field]===0)continue;
        $query['mp_'.$field]=$selectors[$field];
    }
    $path='/music-workspace.php?'.http_build_query($query,'','&',PHP_QUERY_RFC3986).($view==='dated'?'#musicOverview':'#musicListeningTotals');
    return function_exists('url')?url($path):$path;
}
