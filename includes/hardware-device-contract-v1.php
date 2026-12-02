<?php
declare(strict_types=1);

final class Vp3DeviceExceptionV1 extends RuntimeException
{
    public function __construct(public readonly string $reason,string $message,int $status=422)
    {parent::__construct($message,$status);}
}

function vp3_device_contract_v1(): array
{
    static $contract=null;
    if($contract!==null)return $contract;
    $path=dirname(__DIR__).'/contracts/connected-devices/v1.json';
    $raw=is_readable($path)?@file_get_contents($path):false;
    if($raw===false)throw new Vp3DeviceExceptionV1('UNAVAILABLE','Device connections need the complete reviewed deployment.',503);
    try{$decoded=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}
    catch(JsonException){throw new Vp3DeviceExceptionV1('UNAVAILABLE','The device connection contract is unavailable.',503);}
    if(!is_array($decoded)||($decoded['protocol']??null)!=='vp3.device.v1'||!is_array($decoded['profiles']??null)
        ||($decoded['report_sources']??null)!==['device_report','usb_driver','simulation']
        ||($decoded['board_links']??null)!==['connected','disconnected','unverified'])
        throw new Vp3DeviceExceptionV1('UNAVAILABLE','The device connection contract is unavailable.',503);
    return $contract=$decoded;
}

/** json_decode validates syntax/UTF-8 first; this walk also rejects decoded duplicate keys. */
function vp3_device_json_v1(string $raw): stdClass
{
    if(strlen($raw)>vp3_device_contract_v1()['max_control_bytes'])throw new Vp3DeviceExceptionV1('RESOURCE_LIMIT','Keep device requests under 16 KiB.',413);
    $decoded=json_decode($raw,false,24,JSON_THROW_ON_ERROR);
    if(!$decoded instanceof stdClass)throw new Vp3DeviceExceptionV1('INVALID_MESSAGE','A device request must be a JSON object.');
    preg_match_all('/"(?:[^"\\\\\x00-\x1f]|\\\\(?:["\\\\\/bfnrt]|u[0-9a-fA-F]{4}))*"|[{}\[\]:,]|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?|true|false|null/',$raw,$matches);
    $tokens=$matches[0];$position=0;
    $walk=static function()use(&$walk,&$tokens,&$position):void{
        $token=$tokens[$position++]??'';
        if($token==='{'){
            $keys=[];
            while(($tokens[$position]??'')!=='}'){
                $key=json_decode($tokens[$position++],true,4,JSON_THROW_ON_ERROR);
                if(isset($keys[$key]))throw new Vp3DeviceExceptionV1('INVALID_MESSAGE','Duplicate JSON fields are not accepted.');
                $keys[$key]=true;$position++;$walk();
                if(($tokens[$position]??'')!==',')break;$position++;
            }
            $position++;
        }elseif($token==='['){
            while(($tokens[$position]??'')!==']'){$walk();if(($tokens[$position]??'')!==',')break;$position++;}
            $position++;
        }
    };
    $walk();return $decoded;
}

function vp3_device_fields_v1(mixed $value,array $required,array $optional=[]): array
{
    if(!$value instanceof stdClass)throw new Vp3DeviceExceptionV1('INVALID_MESSAGE','Use a JSON object with the documented fields.');
    $data=(array)$value;
    if(array_diff($required,array_keys($data))||array_diff(array_keys($data),[...$required,...$optional]))
        throw new Vp3DeviceExceptionV1('INVALID_MESSAGE','Missing or unsupported device fields.');
    return $data;
}

function vp3_device_id_v1(mixed $value): string
{
    if(!is_string($value)||preg_match('/\A[A-Za-z0-9_-]{16,80}\z/D',$value)!==1)
        throw new Vp3DeviceExceptionV1('INVALID_MESSAGE','Use a valid device reference.');
    return $value;
}

function vp3_device_text_v1(mixed $value,int $max=80): string
{
    if(!is_string($value)||$value===''||strlen($value)>$max*4||preg_match('//u',$value)!==1
        ||preg_match('/[\x00-\x1f\x7f]/',$value)||preg_match_all('/./us',$value)>$max)
        throw new Vp3DeviceExceptionV1('INVALID_MESSAGE','Device text is missing or too long.');
    return $value;
}

function vp3_device_integer_v1(mixed $value,int $min,int $max): int
{
    if(!is_int($value)||$value<$min||$value>$max)throw new Vp3DeviceExceptionV1('INVALID_MESSAGE','A device number is out of range.');
    return $value;
}

function vp3_device_canonical_v1(mixed $value): string
{
    $sort=static function(mixed $item)use(&$sort):mixed{
        if($item instanceof stdClass){$keys=(array)$item;ksort($keys,SORT_STRING);return (object)array_map($sort,$keys);}
        return is_array($item)?array_map($sort,$item):$item;
    };
    return json_encode($sort($value),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}

function vp3_device_stamp_v1(mixed $value,int $now): int
{
    if(!is_string($value)||preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,3})?Z\z/D',$value)!==1)
        throw new Vp3DeviceExceptionV1('INVALID_MESSAGE','Use a UTC device timestamp.');
    try{$date=new DateTimeImmutable($value);}catch(Throwable){throw new Vp3DeviceExceptionV1('INVALID_MESSAGE','Use a valid device timestamp.');}
    if($date->format('Y-m-d\TH:i:s')!==substr($value,0,19)||abs($now-$date->getTimestamp())>vp3_device_contract_v1()['clock_skew_seconds'])
        throw new Vp3DeviceExceptionV1('INVALID_MESSAGE','The device clock or message timestamp needs review.');
    return min($now,$date->getTimestamp());
}
