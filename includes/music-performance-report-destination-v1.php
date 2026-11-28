<?php
declare(strict_types=1);

require_once __DIR__.'/music-listening-totals-v1.php';

/** Parse the raw query, before PHP's duplicate/bracket coercions can hide selectors. */
function vp3_music_performance_destination_parse_v1(string $rawQuery): ?array
{
    if(strlen($rawQuery)>4096)throw new RuntimeException('This report link is too long.',422);
    $pairs=[];$seen=[];
    foreach(explode('&',$rawQuery) as $part){
        if($part==='')continue;
        [$name,$value]=array_pad(explode('=',$part,2),2,'');$name=urldecode($name);$value=urldecode($value);
        $pairs[]=[$name,$value];$seen[$name]=true;
    }
    $reportKeys=['music_report','period','start_date','end_date','timezone','channel','traffic','recording_id','album_id','site_id','report_breakdown'];
    $reportIntent=false;
    foreach(array_keys($seen) as $key){
        // PHP can coerce bracketed selectors into arrays. A malformed report
        // selector must still enter strict validation before ambient navigation.
        $base=strtolower((string)preg_replace('/[\[\x00].*/s','',$key));
        if(in_array($base,$reportKeys,true)){$reportIntent=true;break;}
    }
    if(!$reportIntent)return null;
    $values=[];
    foreach($pairs as [$key,$value]){
        if(!in_array($key,['workspace',...$reportKeys],true)||array_key_exists($key,$values))throw new RuntimeException('This report link contains unsupported or repeated selectors.',422);
        $values[$key]=$value;
    }
    if(!preg_match('/\A[1-9][0-9]{0,9}\z/D',$values['workspace']??'')||(int)$values['workspace']>2147483647)
        throw new RuntimeException('Choose the exact Music Workspace for this report.',422);
    $workspace=(int)$values['workspace'];$view=$values['music_report']??'';
    $selectors=$values;unset($selectors['workspace'],$selectors['music_report'],$selectors['report_breakdown']);
    $selectors['workspace_id']=$workspace;
    if(isset($selectors['album_id'])){
        if(!preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/D',$selectors['album_id'])||(float)$selectors['album_id']>2147483647)
            throw new RuntimeException('Choose a valid album for this report.',422);
        $selectors['album_id']=(int)$selectors['album_id'];
    }
    if($view==='dated'){
        if(($selectors['period']??null)!=='custom'||!isset($selectors['start_date'],$selectors['end_date'],$selectors['timezone']))
            throw new RuntimeException('This dated report needs exact dates and timezone.',422);
        $input=['protocol'=>MUSIC_ANALYTICS_V1_PROTOCOL,'action'=>'report']+$selectors+['limit'=>20,'offset'=>0];
        music_analytics_v1_filters($input,(int)floor(microtime(true)*1000));
        $breakdown=$values['report_breakdown']??'tracks';
        if(!in_array($breakdown,['tracks','albums','pages','surfaces'],true))throw new RuntimeException('Choose a supported listening breakdown.',422);
    }elseif($view==='totals'){
        if(array_diff(array_keys($selectors),['workspace_id','channel','traffic'])||isset($values['report_breakdown']))
            throw new RuntimeException('All-retained totals do not accept dated report selectors.',422);
        $input=['protocol'=>MUSIC_LISTENING_TOTALS_V1_PROTOCOL,'action'=>'report','scope'=>'workspace','group'=>'tracks']+$selectors+['limit'=>20,'offset'=>0];
        music_listening_totals_v1_filters($input);$breakdown='tracks';
    }else throw new RuntimeException('Choose a supported music report.',422);
    return ['view'=>$view,'workspace_id'=>$workspace,'input'=>$input,'breakdown'=>$breakdown];
}

function vp3_music_performance_destination_href_v1(string $view,array $selectors,string $breakdown='tracks'): string
{
    $query=['workspace'=>$selectors['workspace_id']??0,'music_report'=>$view];
    foreach($selectors as $key=>$value)if($key!=='workspace_id')$query[$key]=$value;
    if($view==='dated'&&$breakdown!=='tracks')$query['report_breakdown']=$breakdown;
    $raw=http_build_query($query,'','&',PHP_QUERY_RFC3986);
    vp3_music_performance_destination_parse_v1($raw);
    $path='/music-workspace.php?'.$raw.($view==='totals'?'#musicListeningTotals':($breakdown==='tracks'?'#musicOverview':'#musicListening'));
    return function_exists('url')?url($path):$path;
}
