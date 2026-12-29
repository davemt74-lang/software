<?php
declare(strict_types=1);

// Render the player waveform for Home Screen icons without requiring GD.
function vp3_music_icon(int $size): string {
    $chunk=static fn($tag,$data)=>pack('N',strlen($data)).$tag.$data.pack('N',crc32($tag.$data));
    $bar=(int)($size/16);
    $pixels='';
    $background="\x0d\x11\x12";
    $signal="\xc4\xf5\xa3";
    for ($row=0;$row<$size;$row++) {
        $y=abs(($row+.5)/$bar-8);
        $line=str_repeat($background,3*$bar);
        foreach ([1,3,5,2,4] as $height) {
            $line.=str_repeat($background,intdiv($bar,2));
            $line.=str_repeat($y<$height?$signal:$background,$bar);
            $line.=str_repeat($background,intdiv($bar,2));
        }
        $pixels.="\0".$line.str_repeat($background,3*$bar);
    }
    return "\x89PNG\r\n\x1a\n".$chunk('IHDR',pack('NNCCCCC',$size,$size,8,2,0,0,0)).
        $chunk('IDAT',gzcompress($pixels,9)).$chunk('IEND','');
}
if (defined('VP3_MUSIC_WORKER')) return;
header('Content-Type: image/png');
header('X-Content-Type-Options: nosniff');
echo vp3_music_icon(($_SERVER['QUERY_STRING']??'')==='size=512'?512:192);
