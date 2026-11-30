<?php
declare(strict_types=1);

const GMAIL_EMAIL_CAPTURE_PROTOCOL_V1='vp3.gmail-email-capture.v1';

function gmail_email_capture_text_v1(mixed $value,int $limit): string
{
    if (!is_string($value)||!mb_check_encoding($value,'UTF-8')||mb_strlen($value)>$limit
        ||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value)) throw new DomainException('The selected email content is not valid text.',422);
    return trim($value);
}

/** Selection anchors are display hints for one exact source revision, never authority. */
function gmail_email_capture_anchor_v1(mixed $value,string $selected): ?array
{
    if ($value===null) return null;
    if (!is_array($value)||array_is_list($value)||array_diff(array_keys($value),['version','text','region'])
        ||($value['version']??null)!==1||(!isset($value['text'])&&!isset($value['region']))) throw new DomainException('Select the email area again before saving its highlight.',422);
    $anchor=['version'=>1];
    if (isset($value['text'])) {
        $text=$value['text'];
        if (!is_array($text)||array_is_list($text)||array_diff(array_keys($text),['exact','prefix','suffix','start','end'])) throw new DomainException('Select the email text again.',422);
        $exact=gmail_email_capture_text_v1($text['exact']??null,6000);
        $normal=static fn(string $s):string=>trim((string)preg_replace('/[\s\p{Z}]+/u',' ',$s));
        if ($exact===''||$exact!==$normal($exact)||$exact!==$normal($selected)) throw new DomainException('The highlight no longer matches the selected email text.',422);
        foreach (['prefix','suffix'] as $field) gmail_email_capture_text_v1($text[$field]??null,128);
        if (!is_int($text['start']??null)||!is_int($text['end']??null)||$text['start']<0||$text['end']>5000000||$text['end']<=$text['start']
            ||$text['end']-$text['start']!==intdiv(strlen(mb_convert_encoding($exact,'UTF-16LE','UTF-8')),2)) throw new DomainException('The email highlight position is invalid.',422);
        $anchor['text']=['exact'=>$exact,'prefix'=>$text['prefix'],'suffix'=>$text['suffix'],'start'=>$text['start'],'end'=>$text['end']];
    }
    if (isset($value['region'])) {
        $region=$value['region'];$fields=['x','y','width','height','body_width','body_height'];
        if (!is_array($region)||array_is_list($region)||array_diff(array_keys($region),[...$fields,'view'])||!in_array($region['view']??null,['formatted','plain'],true)) throw new DomainException('Select the email area again.',422);
        $out=[];
        foreach ($fields as $field) {
            $number=$region[$field]??null;
            if ((!is_int($number)&&!is_float($number))||!is_finite((float)$number)||$number<0||$number>1000000
                ||(!in_array($field,['x','y'],true)&&$number<=0)) throw new DomainException('The email highlight area is invalid.',422);
            $out[$field]=$number;
        }
        if ($out['x']+$out['width']>$out['body_width']+1||$out['y']+$out['height']>$out['body_height']+1) throw new DomainException('The highlight must stay inside the email.',422);
        $anchor['region']=$out+['view'=>$region['view']];
    }
    return $anchor;
}

function gmail_email_capture_input_v1(array $input): array
{
    $text=gmail_email_capture_text_v1($input['text']??'',6000);
    $mode=$input['mode']??'text';$image=$input['image']??'';
    if (!in_array($mode,['text','photo'],true)||!is_string($image)) throw new DomainException('Choose text or photo analysis.',422);
    if ($mode==='text'&&($text===''||$image!=='')) throw new DomainException('Select readable email text to analyze.',422);
    if ($mode==='photo') {
        if (strlen($image)>420000||!preg_match('~\Adata:image/jpeg;base64,([A-Za-z0-9+/]+={0,2})\z~D',$image,$m)) throw new DomainException('Capture a JPEG area up to 1280 pixels.',422);
        $bytes=base64_decode($m[1],true);$info=$bytes===false?false:@getimagesizefromstring($bytes);
        if (!$info||$info[2]!==IMAGETYPE_JPEG||$info[0]<1||$info[1]<1||max($info[0],$info[1])>1280) throw new DomainException('The selected photo cannot be read.',422);
    }
    return ['mode'=>$mode,'text'=>$text,'image'=>$image];
}

function gmail_email_capture_result_v1(string $answer): array
{
    require_once __DIR__.'/agent-tool-json-v1.php';
    try {$v=vp3_tool_json_object_v1($answer,['coverage','summary','extracted_text','product_query','dates'],48000);}
    catch (InvalidArgumentException|JsonException $e) {throw new DomainException('The analysis format could not be verified. Its received response was retained.',502,$e);}
    if (!in_array($v['coverage']??null,['readable','partial','unreadable'],true)||!is_array($v['dates']??null)||!array_is_list($v['dates'])||count($v['dates'])>5) throw new DomainException('The analysis format could not be verified.',502);
    $readText=static function(mixed $value,int $limit):string{
        try {return gmail_email_capture_text_v1($value,$limit);}
        catch (DomainException $e) {throw new DomainException('The analysis format could not be verified. Its received response was retained.',502,$e);}
    };
    $out=['coverage'=>$v['coverage'],'summary'=>$readText($v['summary']??null,2000),
        'extracted_text'=>$readText($v['extracted_text']??null,6000),
        'product_query'=>$readText($v['product_query']??null,160),'dates'=>[]];
    if ($out['summary']==='') throw new DomainException('The analysis did not include a readable result.',502);
    // Search phrases must not carry source URLs or address/token-like strings.
    if (preg_match('~https?://|www\.|[?&=]|\b[^\s@]+@[^\s@]+\b~i',$out['product_query'])) $out['product_query']='';
    foreach ($v['dates'] as $date) {
        $limits=['title'=>190,'start_local'=>16,'end_local'=>16,'timezone'=>80,'note'=>300,'location'=>500,
            'start_date'=>10,'start_time'=>5,'end_date'=>10,'end_time'=>5];
        if (!is_array($date)||array_diff(array_keys($date),array_keys($limits))) throw new DomainException('The suggested date could not be verified.',502);
        $d=[];foreach ($limits as $field=>$limit) $d[$field]=$readText($date[$field]??'', $limit);
        try {new DateTimeZone($d['timezone']);} catch (Throwable) {$d['timezone']='';}
        $zone=new DateTimeZone($d['timezone']?:'UTC');$utc=new DateTimeZone('UTC');
        foreach (['start','end'] as $prefix) {
            $local=$prefix.'_local';$day=$prefix.'_date';$time=$prefix.'_time';
            foreach ([$day=>'Y-m-d',$time=>'H:i'] as $field=>$format) {
                $part=DateTimeImmutable::createFromFormat('!'.$format,$d[$field],$utc);
                if (!$part||$part->format($format)!==$d[$field]
                    ||($field===$day&&!checkdate((int)substr($d[$field],5,2),(int)substr($d[$field],8,2),(int)substr($d[$field],0,4)))) $d[$field]='';
            }
            $at=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$d[$local],$zone);
            if (!$at||$at->format('Y-m-d\TH:i')!==$d[$local]
                ||!checkdate((int)substr($d[$local],5,2),(int)substr($d[$local],8,2),(int)substr($d[$local],0,4))) $d[$local]='';
            if ($d[$local]!=='') {
                $localDay=substr($d[$local],0,10);$localTime=substr($d[$local],11,5);
                if (($d[$day]!==''&&$d[$day]!==$localDay)||($d[$time]!==''&&$d[$time]!==$localTime)) {
                    throw new DomainException('The suggested date contains conflicting dates or times. Its received response was retained.',502);
                }
                $d[$day]=$localDay;$d[$time]=$localTime;
            } elseif ($d[$day]!==''&&$d[$time]!=='') {
                $combined=$d[$day].'T'.$d[$time];$at=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$combined,$zone);
                if ($at&&$at->format('Y-m-d\TH:i')===$combined) $d[$local]=$combined;
                // A nonexistent wall-clock time must not be offered as a usable prefill.
                else $d[$time]='';
            }
        }
        $out['dates'][]=$d;
    }
    if ($out['coverage']==='unreadable') {$out['dates']=[];$out['product_query']='';$out['extracted_text']='';}
    return $out;
}
