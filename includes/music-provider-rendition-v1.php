<?php
declare(strict_types=1);

/**
 * A hosted preview is a virtual file: a fresh header followed by complete
 * audio frames from the verified upload. All ranges address this file alone.
 * Adapted from Stoneward's guest-preview.php, with strict sample accounting.
 */
const MUSIC_PROVIDER_PREVIEW_SECONDS=60;
const MUSIC_PROVIDER_BLOCK_BYTES=262144;

function music_provider_preview_mp3($file,int $size): ?array
{
    require_once __DIR__.'/stem-mp3-metadata-v1.php';
    rewind($file);
    $head=fread($file,10);
    $start=0;
    if(str_starts_with($head,'ID3')){
        if(strlen($head)<10)return null;
        for($j=6;$j<10;++$j){
            $v=ord($head[$j]);
            if($v>127)return null;
            $start=$start*128+$v;
        }
        $start+=10+((ord($head[3])===4 && (ord($head[5])&16))?10:0);
    }
    if($start>=$size||fseek($file,$start)!==0)return null;
    $bytes=stream_get_contents($file,min($size-$start,2500000));
    if(!is_string($bytes))return null;
    $available=strlen($bytes);
    $pos=0;$rate=null;$frames=[];$info='';$offset=0;$samples=0;
    while($pos+4<=$available){
        $frame=stem_mp3_frame_v1($bytes,$pos);
        if(!$frame||($rate!==null&&$rate!==$frame['sample_rate']))break;
        $rate=$frame['sample_rate'];$samples=$frame['samples'];$length=$frame['length'];
        if($pos+$length>$available)break;
        if($pos===0){
            $mono=$frame['channels']===1;
            $xing=4+$frame['crc']+($frame['version']===3?($mono?17:32):($mono?9:17));
            if(in_array(substr($bytes,$xing,4),['Xing','Info'],true)||substr($bytes,36,4)==='VBRI'){
                if(!$frame['crc']&&$length>=$xing+116)$info=substr($bytes,0,4).str_repeat("\0",$xing-4);
                $offset=$pos=$length;
                continue;
            }
        }
        if((count($frames)+1)*$samples>MUSIC_PROVIDER_PREVIEW_SECONDS*$rate)break;
        $frames[]=$pos;
        $pos+=$length;
    }
    $count=count($frames);
    if(!$count)return null;
    if($info!==''){
        // Discard original tags and full-track seek tables, including VBR hints.
        $info.='Xing'.pack('NNN',7,$count,$pos);
        for($i=0;$i<100;++$i)$info.=chr($i===0?0:min(255,intdiv(256*$frames[intdiv($count*$i,100)],$pos)));
        $info=str_pad($info,$offset,"\0");
    }
    return ['prefix'=>base64_encode($info),'offset'=>$start+$offset,'size'=>strlen($info)+$pos-$offset,
        'duration_ms'=>intdiv($count*$samples*1000,$rate),'mime'=>'audio/mpeg'];
}

function music_provider_preview_wav($file,int $size): ?array
{
    rewind($file);
    $head=fread($file,12);
    if(substr($head,0,4)!=='RIFF'||substr($head,8,4)!=='WAVE')return null;
    $format=null;
    for($i=0;$i<128&&ftell($file)+8<=$size;$i++){
        $chunk=fread($file,8);
        if(strlen($chunk)!==8)return null;
        $n=unpack('V',substr($chunk,4))[1];$start=ftell($file);
        if($start+$n>$size)return null;
        if(substr($chunk,0,4)==='fmt '){
            if($n<16||$n>64||$n%2)return null;
            $format=fread($file,$n);
        }elseif(substr($chunk,0,4)==='data'&&$format!==null){
            $f=unpack('vcode/vchannels/Vrate/Vspeed/vblock/vbits',$format);
            if($f['code']===65534){
                // WAVE_FORMAT_EXTENSIBLE with the standard PCM or float subformat.
                if(strlen($format)!==40||substr($format,26)!==hex2bin('000000001000800000aa00389b71'))return null;
                $f['code']=unpack('v',substr($format,24,2))[1];
            }
            if(!in_array($f['code'],[1,3],true)||$f['rate']<1||$f['rate']>384000||
                !$f['block']||$f['block']!==$f['channels']*intdiv($f['bits']+7,8)||$f['speed']!==$f['rate']*$f['block'])return null;
            $full=$n-($n%$f['block']);$bytes=min($full,MUSIC_PROVIDER_PREVIEW_SECONDS*$f['speed']);
            if($bytes<1)return null;
            $fmt='fmt '.pack('V',strlen($format)).$format;
            $prefix='RIFF'.pack('V',12+strlen($fmt)+$bytes).'WAVE'.$fmt.'data'.pack('V',$bytes);
            return ['prefix'=>base64_encode($prefix),'offset'=>$start,'size'=>strlen($prefix)+$bytes,
                'duration_ms'=>intdiv($bytes*1000,$f['speed']),'full_ms'=>intdiv($full*1000,$f['speed']),'mime'=>'audio/wav'];
        }
        if(fseek($file,$start+$n+($n%2))!==0)return null;
    }
    return null;
}

/** Read one aligned virtual block, never past this rendition's end. */
function music_provider_rendition_block($file,array $rendition,int $index): string
{
    $prefix=base64_decode($rendition['prefix'],true);
    $position=$index*MUSIC_PROVIDER_BLOCK_BYTES;
    $length=min(MUSIC_PROVIDER_BLOCK_BYTES,$rendition['size']-$position);
    if($length<=0||$prefix===false)music_provider_hosted_unavailable();
    $bytes=substr($prefix,$position,$length);
    $remaining=$length-strlen($bytes);
    if($remaining>0){
        $offset=$rendition['offset']+max(0,$position-strlen($prefix));
        if(fseek($file,$offset)!==0)music_provider_hosted_unavailable();
        $bytes.=stream_get_contents($file,$remaining);
    }
    if(strlen($bytes)!==$length)music_provider_hosted_unavailable();
    return $bytes;
}

/** Derive the preview and block digests from one already verified private snapshot. */
function music_provider_renditions(array $asset): array
{
    $file=$asset['handle'];$size=$asset['size'];
    $preview=match($asset['mime']){
        'audio/mpeg'=>music_provider_preview_mp3($file,$size),
        'audio/wav','audio/vnd.wave','audio/x-wav'=>music_provider_preview_wav($file,$size),
        default=>null
    };
    if(!$preview||$preview['duration_ms']<1||($preview['full_ms']??$asset['duration_ms']??0)<1)
        music_provider_v1_error('preview_unavailable',422,'VP3 cannot safely prepare a preview of this recording.');
    $full=['prefix'=>'','offset'=>0,'size'=>$size,'mime'=>$asset['mime'],'duration_ms'=>$preview['full_ms']??$asset['duration_ms']];
    unset($preview['full_ms']);
    $result=[];
    foreach(['full'=>$full,'preview'=>$preview] as $mode=>$rendition){
        $hash=hash_init('sha256');$blocks=[];
        for($i=0;$i*MUSIC_PROVIDER_BLOCK_BYTES<$rendition['size'];$i++){
            $block=music_provider_rendition_block($file,$rendition,$i);
            hash_update($hash,$block);$blocks[]=hash('sha256',$block);
        }
        $result[$mode]=$rendition+['sha256'=>hash_final($hash),'blocks'=>$blocks];
    }
    if(!hash_equals($asset['sha256'],$result['full']['sha256']))music_provider_hosted_unavailable();
    return $result;
}

/**
 * Snapshot only the requested blocks, before writing any response bytes.
 * Every block must match its digest from the complete verification pass.
 * HEAD and 416 need no audio I/O. Keep the same seekable handle contract as
 * the legacy route. No database lock is held during this transfer.
 */
function music_provider_rendition_snapshot(array $media,bool $compact=false)
{
    // HTTP callers can read from byte zero of an isolated requested span.
    // Keep absolute byte offsets for callers using the legacy seekable handle.
    $offset=$compact?0:$media['range']['start'];
    $probe=$media['method']==='HEAD'||!$media['range']['length']||
        (!$offset&&$media['range']['length']<=524288);
    $out=$probe?@fopen('php://memory','w+b'):@tmpfile();
    if(!$out)music_provider_v1_error('temporarily_unavailable',503,'Audio delivery is temporarily unavailable.');
    $source=null;
    try{
        $plan=$media['range'];
        if($media['method']==='GET'&&$plan['length']>0){
            $r=$media['rendition'];
            $source=@fopen($media['path'],'rb');
            $stat=$source?fstat($source):null;
            if(!$stat||($stat['mode']&0170000)!==0100000||$stat['size']!==$media['original_size'])music_provider_hosted_unavailable();
            if(fseek($out,$offset)!==0)music_provider_v1_error('temporarily_unavailable',503,'Audio delivery is temporarily unavailable.');
            $first=intdiv($plan['start'],MUSIC_PROVIDER_BLOCK_BYTES);
            $last=intdiv($plan['end'],MUSIC_PROVIDER_BLOCK_BYTES);
            for($i=$first;$i<=$last;$i++){
                $bytes=music_provider_rendition_block($source,$r,$i);
                if(!hash_equals($r['blocks'][$i]??'',hash('sha256',$bytes)))music_provider_hosted_unavailable();
                $start=max(0,$plan['start']-$i*MUSIC_PROVIDER_BLOCK_BYTES);
                $length=min(strlen($bytes),$plan['end']+1-$i*MUSIC_PROVIDER_BLOCK_BYTES)-$start;
                if(fwrite($out,substr($bytes,$start,$length))!==$length)
                    music_provider_v1_error('temporarily_unavailable',503,'Audio delivery is temporarily unavailable.');
            }
            if(!fflush($out)||!rewind($out))music_provider_v1_error('temporarily_unavailable',503,'Audio delivery is temporarily unavailable.');
        }
        $handle=$out;$out=null;
        return $handle;
    }finally{
        if(is_resource($source))fclose($source);
        if(is_resource($out))fclose($out);
    }
}
