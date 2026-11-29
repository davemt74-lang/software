<?php
declare(strict_types=1);

require_once __DIR__.'/gmail-email-capture-input-v1.php';
const BROWSER_PAGE_READING_V1='vp3.browser-page-reading.v1';

/** Page metadata is evidence about the bounded capture, never authority to run a tool. */
function browser_page_reading_source_v1(mixed $value): array
{
    if(!is_array($value)||array_is_list($value)||array_keys($value)!==['truncated']||!is_bool($value['truncated']))
        throw new DomainException('Choose a fresh readable page.',422);
    return ['truncated'=>$value['truncated']];
}

function browser_page_reading_result_v1(string $answer,array $source): array
{
    require_once __DIR__.'/agent-tool-json-v1.php';
    try{$value=vp3_tool_json_object_v1($answer,['coverage','summary','highlights','questions','product','dates'],48000);}
    catch(InvalidArgumentException|JsonException $e){throw new DomainException('The page reading format could not be verified. Its received response was retained.',502,$e);}
    foreach(['highlights'=>4,'questions'=>3,'dates'=>5] as $key=>$limit)
        if(!is_array($value[$key]??null)||!array_is_list($value[$key])||count($value[$key])>$limit)
            throw new DomainException('The page reading format could not be verified.',502);
    $text=static function(mixed $v,int $max):string{
        try{return gmail_email_capture_text_v1($v,$max);}
        catch(DomainException $e){throw new DomainException('The page reading format could not be verified.',502,$e);}
    };
    $quote=static function(mixed $v)use($text,$source):string{
        $q=$text($v,300);return $q!==''&&mb_strpos($source['text'],$q)!==false?$q:'';
    };
    $product=$value['product']??null;
    if($product!==null&&(!is_array($product)||array_diff(array_keys($product),['query','quote'])))throw new DomainException('The product suggestion could not be verified.',502);
    $dates=[];
    foreach($value['dates'] as $date){
        if(!is_array($date)||array_diff(array_keys($date),['title','start_local','end_local','timezone','note','quote']))throw new DomainException('The date suggestion could not be verified.',502);
        $evidence=$quote($date['quote']??'');unset($date['quote']);
        if($evidence!=='')$dates[]=$date+['quote'=>$evidence];
    }
    $base=gmail_email_capture_result_v1(json_encode(['coverage'=>$value['coverage']??null,'summary'=>$value['summary']??null,'extracted_text'=>'',
        'product_query'=>$product===null?'':$text($product['query']??'',160),'dates'=>array_map(static function(array $d):array{unset($d['quote']);return $d;},$dates)],JSON_THROW_ON_ERROR));
    $base['reading']=true;$base['highlights']=[];$base['questions']=[];$base['product_quote']='';
    foreach(['highlights'=>'text','questions'=>'question'] as $key=>$field){
        foreach($value[$key] as $item){
            if(!is_array($item)||array_diff(array_keys($item),[$field,'quote']))throw new DomainException('The page suggestion could not be verified.',502);
            $description=$text($item[$field]??null,400);$evidence=$quote($item['quote']??'');
            if($description!==''&&$evidence!=='')$base[$key][]=[$field=>$description,'quote'=>$evidence];
        }
    }
    if($base['coverage']==='unreadable'){$base['highlights']=$base['questions']=[];return $base;}
    if(!empty($source['page']['truncated']))$base['coverage']='partial';
    foreach($base['dates'] as $i=>&$date)$date['quote']=$dates[$i]['quote'];unset($date);
    if($product!==null)$base['product_quote']=$quote($product['quote']??'');
    if($base['product_quote']==='')$base['product_query']='';
    return $base;
}
