<?php
declare(strict_types=1);

/** Exact native destination; ambient workspace state never supplies a missing ID. */
function vp3_music_catalog_review_destination_parse_v1(string $rawQuery): array
{
    require_once __DIR__.'/music-catalog-review-v1.php';
    if(strlen($rawQuery)>8192)vp3_music_catalog_review_error_v1('invalid_request',422,'The catalog review link is too long.');
    $allowed=['workspace','state','review','query','album_id','work_id','party_id','preview_id','preview_hash'];$values=[];
    foreach(explode('&',$rawQuery) as $pair){
        if($pair==='')continue;
        if(preg_match('/%(?![a-f0-9]{2})/i',$pair))vp3_music_catalog_review_error_v1('invalid_request',422,'The catalog review link is invalid.');
        [$key,$value]=array_pad(explode('=',$pair,2),2,'');$key=urldecode($key);$value=urldecode($value);
        if(!in_array($key,$allowed,true)||isset($values[$key])||!mb_check_encoding($key.$value,'UTF-8')||preg_match('/[\x00-\x1f\x7f]/',$key.$value))vp3_music_catalog_review_error_v1('invalid_request',422,'The catalog review link has duplicate or unsupported fields.');
        $values[$key]=$value;
    }
    if(!isset($values['workspace'])||!preg_match('/\A[1-9][0-9]{0,9}\z/D',$values['workspace'])||(float)$values['workspace']>2147483647)vp3_music_catalog_review_error_v1('invalid_request',422,'Choose an explicit Music Workspace.');
    $filters=array_intersect_key($values,array_flip(['state','review','query','album_id','work_id','party_id']));
    if(isset($filters['album_id'])){
        if(!preg_match('/\A[1-9][0-9]{0,9}\z/D',$filters['album_id'])||(float)$filters['album_id']>2147483647)vp3_music_catalog_review_error_v1('invalid_request',422,'Choose a valid album.');
        $filters['album_id']=(int)$filters['album_id'];
    }
    $preview=null;
    if(isset($values['preview_id'])||isset($values['preview_hash'])){
        vp3_music_catalog_review_preview_identity_v1($values['preview_id']??'',$values['preview_hash']??'');
        $preview=['id'=>$values['preview_id'],'hash'=>$values['preview_hash']];
    }
    return ['workspace_id'=>(int)$values['workspace'],'filters'=>vp3_music_catalog_review_filters_v1($filters),'preview'=>$preview];
}

function vp3_music_catalog_review_destination_href_v1(int $workspaceId,array $filters=[],?array $preview=null): string
{
    require_once __DIR__.'/music-catalog-review-v1.php';
    if($workspaceId<1||$workspaceId>2147483647)throw new LogicException('Exact workspace required.');
    $filters=vp3_music_catalog_review_filters_v1($filters);$defaults=vp3_music_catalog_review_filters_v1([]);$query=['workspace'=>$workspaceId];
    foreach($filters as $key=>$value)if($value!==$defaults[$key])$query[$key]=$value;
    if($preview!==null){vp3_music_catalog_review_preview_identity_v1($preview['id']??'',$preview['hash']??'');$query['preview_id']=$preview['id'];$query['preview_hash']=$preview['hash'];}
    $path='/music-catalog-review.php?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);return function_exists('url')?url($path):$path;
}
