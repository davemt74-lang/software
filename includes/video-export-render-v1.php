<?php
declare(strict_types=1);

require_once __DIR__.'/video-export-v1.php';
require_once __DIR__.'/phone-agent-workspace-v1.php';

const VP3_VIDEO_EXPORT_FORMATS_V1 = 'mov,mp4,m4a,3gp,3g2,mj2,matroska,webm,mp3,aac,wav,flac,ogg,image2,jpeg_pipe,png_pipe,webp_pipe';

function vp3_video_export_binary_v1(string $name): ?string
{
    $configured = getenv('VP3_VIDEO_'.strtoupper($name));
    $paths = $configured ? [$configured] : ['/usr/local/bin/'.$name,'/usr/bin/'.$name,'/opt/homebrew/bin/'.$name];
    foreach ($paths as $path) if (str_starts_with($path,'/') && is_file($path) && is_executable($path)) return $path;
    return null;
}

/** Runs only on the CLI worker. Paths are argv values and no shell is involved. */
function vp3_video_export_process_v1(array $args, string $directory, float $deadline, callable $pulse,
    string $failure): string
{
    $pipes = [];
    $process = proc_open($args,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,$directory,null,['bypass_shell'=>true]);
    if (!is_resource($process)) throw new RuntimeException($failure);
    fclose($pipes[0]);
    stream_set_blocking($pipes[1],false);
    stream_set_blocking($pipes[2],false);
    $output = $error = '';
    $exit = -1;
    try {
        do {
            $status = proc_get_status($process);
            $out = (string)stream_get_contents($pipes[1]);
            $output = substr($output.$out,-1048576);
            $error = substr($error.(string)stream_get_contents($pipes[2]),-4096);
            $pulse($out);
            if (!$status['running']) { $exit = $status['exitcode']; break; }
            if (microtime(true)>=$deadline) throw new RuntimeException('The export exceeded the worker time limit. Try a shorter timeline.');
            usleep(100000);
        } while (true);
    } catch (Throwable $exception) {
        proc_terminate($process,9);
        throw $exception;
    } finally {
        fclose($pipes[1]);
        fclose($pipes[2]);
        $result = proc_close($process);
        if ($exit===-1) $exit=$result;
    }
    if ($exit!==0) throw new RuntimeException($failure,0,new RuntimeException($error));
    return $output;
}

function vp3_video_export_probe_v1(string $ffprobe, string $path, string $directory, float $deadline, callable $pulse): array
{
    $raw = vp3_video_export_process_v1([$ffprobe,'-v','error','-protocol_whitelist','file','-format_whitelist',VP3_VIDEO_EXPORT_FORMATS_V1,
        '-show_entries','stream=codec_type,codec_name,width,height,r_frame_rate,nb_frames,duration:format=duration','-of','json',$path],
        $directory,$deadline,$pulse,'A media file could not be read by the export renderer.');
    $probe = json_decode($raw,true,16,JSON_THROW_ON_ERROR);
    if (!is_array($probe['streams']??null)) throw new RuntimeException('A timeline file has no playable streams.');
    return $probe;
}

function vp3_video_export_clock_v1(float $value): string
{
    return sprintf('%.9F',max(0,$value));
}

/** Same top visual lane and clip order as timeline preview. Adjacent spans share a render. */
function vp3_video_export_spans_v1(array $plan): array
{
    $visual = array_values(array_filter($plan['clips'],static fn(array $clip):bool=>$clip['group']==='visual'));
    usort($visual,static fn(array $a,array $b):int=>[$b['lane'],$b['order']]<=>[$a['lane'],$a['order']]);
    $points = [0=>true,$plan['frames']=>true];
    foreach ($visual as $clip) { $points[$clip['from']]=true; $points[$clip['to']]=true; }
    $points = array_keys($points);
    sort($points,SORT_NUMERIC);
    $spans = [];
    for ($index=1;$index<count($points);$index++) {
        $start=$points[$index-1];$end=$points[$index];
        $active=null;
        foreach ($visual as $clip) {
            if ($clip['from']<=$start && $clip['to']>$start) { $active=$clip;break; }
        }
        $last=array_key_last($spans);
        if ($last!==null && $spans[$last]['clip']===$active) $spans[$last]['to']=$end;
        else $spans[]=['from'=>$start,'to'=>$end,'clip'=>$active];
    }
    return $spans;
}

function vp3_video_export_fade_v1(array $clip, float $offset, int $fps, string $clock): string
{
    $position = '('.$clock.'+'.vp3_video_export_clock_v1($offset).')';
    $length = vp3_video_export_clock_v1(($clip['to']-$clip['from'])/$fps);
    $gain = '1';
    if ($clip['fade_in']>0) $gain='min('.$gain.','.$position.'/'.vp3_video_export_clock_v1($clip['fade_in']).')';
    if ($clip['fade_out']>0) $gain='min('.$gain.',('.$length.'-'.$position.')/'.vp3_video_export_clock_v1($clip['fade_out']).')';
    return 'max(0,'.$gain.')';
}

function vp3_video_export_video_span_v1(array $span, array $plan, array $sources, array $command, string $file,
    string $directory, float $deadline, callable $pulse): void
{
    [$width,$height,$fps] = [$plan['width'],$plan['height'],$plan['fps']];
    $count = $span['to']-$span['from'];
    $length = vp3_video_export_clock_v1($count/$fps);
    $black = "color=c=black:s={$width}x{$height}:r={$fps}:d={$length}";
    $clip = $span['clip'];
    $offset = $clip ? ($span['from']-$clip['from'])/$fps : 0;
    if ($clip) {
        $seek = $clip['type']==='photo' ? 0 : $clip['trim']+$offset;
        $args = [...$command,'-ss',vp3_video_export_clock_v1($seek),'-threads','1','-protocol_whitelist','file',
            '-format_whitelist',VP3_VIDEO_EXPORT_FORMATS_V1,'-i',$sources[$clip['input']]['absolute']];
        $fitWidth = "if(gte(dar,{$width}/{$height}),{$width},max(2,2*trunc({$height}*dar/2)))";
        $fitHeight = "if(gte(dar,{$width}/{$height}),max(2,2*trunc({$width}/dar/2)),{$height})";
        $filters = "scale=w='{$fitWidth}':h='{$fitHeight}',pad={$width}:{$height}:(ow-iw)/2:(oh-ih)/2:black,setsar=1,"
            ."fps={$fps},format=yuv420p,tpad=stop_mode=clone:stop_duration={$length},trim=end_frame={$count},setpts=PTS-STARTPTS";
        if ($clip['opacity']<1 || $clip['fade_in']>0 || $clip['fade_out']>0) {
            $alpha=vp3_video_export_clock_v1($clip['opacity']).'*'.vp3_video_export_fade_v1($clip,$offset,$fps,'T');
            $args=[...$args,'-filter_complex',"[0:v:0]{$filters}[take];{$black}[base];[base][take]blend=all_expr='A+(B-A)*{$alpha}':shortest=1[v]",
                '-map','[v]'];
        } else {
            $args=[...$args,'-map','0:v:0','-vf',$filters];
        }
    } else {
        $args=[...$command,'-f','lavfi','-i',$black,'-map','0:v:0'];
    }
    vp3_video_export_process_v1([...$args,'-frames:v',(string)$count,'-an','-c:v','libx264','-preset','veryfast',
        '-crf','21','-bf','0','-threads','2','-pix_fmt','yuv420p','-map_metadata','-1','-map_chapters','-1',$file],
        $directory,$deadline,$pulse,'A video clip could not be rendered. Check its file and trim range.');
}

function vp3_video_export_mix_v1(array $audio, array $plan, array $sources, array $command, string $directory,
    float $deadline, callable $pulse): void
{
    $fps = $plan['fps'];
    $length = vp3_video_export_clock_v1($plan['frames']/$fps);
    $args=[...$command,'-f','concat','-safe','1','-protocol_whitelist','file','-i','segments.txt'];
    $mix=[];
    $labels=[];
    foreach ($audio as $index=>$span) {
        $clip=$span['clip'];
        $offset=($span['from']-$clip['from'])/$fps;
        $duration=($span['to']-$span['from'])/$fps;
        $count=(int)round($duration*48000);
        $delay=(int)round($span['from']*48000/$fps);
        $args=[...$args,'-ss',vp3_video_export_clock_v1($clip['trim']+$offset),'-t',vp3_video_export_clock_v1($duration),
            '-threads','1','-protocol_whitelist','file','-format_whitelist',VP3_VIDEO_EXPORT_FORMATS_V1,
            '-i',$sources[$clip['input']]['absolute']];
        $gain=vp3_video_export_clock_v1($clip['gain']);
        $fade=vp3_video_export_fade_v1($clip,$offset,$fps,'t');
        $label='audio'.$index;
        $mix[]='['.($index+1).":a:0]aresample=48000,aformat=sample_fmts=fltp:channel_layouts=stereo,"
            ."asetpts=PTS-STARTPTS,atrim=end_sample={$count},volume='min(1,{$gain}*{$fade})':eval=frame,adelay={$delay}S:all=1[{$label}]";
        $labels[]='['.$label.']';
    }
    if ($mix) {
        $mix[]=implode('',$labels).'amix=inputs='.count($labels).":duration=longest:dropout_transition=0:normalize=0,apad=whole_dur={$length}[mix]";
        $args=[...$args,'-filter_complex',implode(';',$mix),'-map','0:v:0','-map','[mix]'];
    } else {
        $args=[...$args,'-f','lavfi','-i','anullsrc=r=48000:cl=stereo','-map','0:v:0','-map','1:a:0'];
    }
    vp3_video_export_process_v1([...$args,'-t',$length,'-c:v','copy','-c:a','aac','-b:a','192k','-ar','48000','-ac','2',
        '-movflags','+faststart','-map_metadata','-1','-map_chapters','-1','export.mp4'],
        $directory,$deadline,$pulse,'The final MP4 could not be encoded. Check the worker and available disk space.');
}

function vp3_video_export_render_v1(array $plan, array $sources, string $directory, string $ffmpeg, string $ffprobe,
    float $deadline, callable $update): float
{
    $audio=[];
    $command=[$ffmpeg,'-hide_banner','-loglevel','error','-nostdin','-y','-filter_threads','1','-filter_complex_threads','1',
        '-progress','pipe:1','-nostats'];
    $probePulse=static fn(string $out)=>$update(2);
    foreach ($sources as &$source) {
        $probe=vp3_video_export_probe_v1($ffprobe,$source['absolute'],$directory,$deadline,$probePulse);
        $types=array_column($probe['streams'],'codec_type');
        $source['audio']=in_array('audio',$types,true);
        if (!in_array($source['type']==='audio'?'audio':'video',$types,true)) throw new RuntimeException('A timeline source has no matching media stream.');
    }
    unset($source);
    $spans=vp3_video_export_spans_v1($plan);
    $segments='';
    $fps=$plan['fps'];
    $total=$plan['frames'];
    foreach ($spans as $index=>$span) {
        $file=sprintf('segment-%04d.mp4',$index);
        $pulse=static function(string $out) use ($update,$span,$fps,$total): void {
            preg_match_all('/^out_time_us=([0-9]+)$/m',$out,$matches);
            $frames = $matches[1] ? (int)round((int)end($matches[1])*$fps/1000000) : 0;
            $update(3+(int)floor(80*min($span['to'],$span['from']+$frames)/$total));
        };
        vp3_video_export_video_span_v1($span,$plan,$sources,$command,$file,$directory,$deadline,$pulse);
        $segments.="file '{$file}'\nduration ".vp3_video_export_clock_v1(($span['to']-$span['from'])/$fps)."\n";
        $clip=$span['clip'];
        if ($clip && $clip['type']==='video' && $clip['gain']>0 && $sources[$clip['input']]['audio']) $audio[]=$span;
    }
    foreach ($plan['clips'] as $clip) {
        if ($clip['type']==='audio' && $clip['gain']>0) $audio[]=['from'=>$clip['from'],'to'=>$clip['to'],'clip'=>$clip];
    }
    if (file_put_contents($directory.'/segments.txt',$segments)===false) throw new RuntimeException('Could not stage the export timeline.');
    vp3_video_export_mix_v1($audio,$plan,$sources,$command,$directory,$deadline,static fn(string $out)=>$update(85));
    $update(97);
    $result=vp3_video_export_probe_v1($ffprobe,$directory.'/export.mp4',$directory,$deadline,static fn(string $out)=>$update(97));
    $video=$result['streams'][0]??[];
    $duration=(float)($result['format']['duration']??0);
    [$numerator,$denominator]=array_map('intval',array_pad(explode('/',(string)($video['r_frame_rate']??''),2),2,'1'));
    if (($video['codec_name']??'')!=='h264'||($result['streams'][1]['codec_name']??'')!=='aac'
        ||(int)($video['width']??0)!==$plan['width']||(int)($video['height']??0)!==$plan['height']
        ||$denominator<1||$numerator!==$fps*$denominator||(int)($video['nb_frames']??0)!==$total
        ||abs($duration-$total/$fps)>max(0.04,1/$fps)) {
        throw new RuntimeException('The rendered MP4 did not match the saved duration and project format.');
    }
    return $duration;
}

function vp3_video_export_worker_seen_v1(PDO $pdo, string $state): void
{
    $upsert=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ? ' ON CONFLICT(setting_key) DO UPDATE SET setting_value=excluded.setting_value'
        : ' ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)';
    $pdo->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?)'.$upsert)
        ->execute([VP3_VIDEO_EXPORT_HEARTBEAT_V1,json_encode(['at'=>time(),'state'=>$state],JSON_THROW_ON_ERROR)]);
}

function vp3_video_export_check_inputs_v1(PDO $pdo, array $job, array $user, array $plan): array
{
    if (!vp3_video_project_row_v1($pdo,(int)$user['id'],(int)$job['project_id'])) {
        throw new RuntimeException('The source project was deleted before the export finished.');
    }
    vp3_cut_check_plan_v5($pdo,(int)$user['id'],(int)$job['project_id'],$plan);
    $sources=[];
    foreach ($plan['inputs'] as $key=>$saved) {
        $current=vp3_video_export_input_v1($pdo,$user,$saved['kind'],$saved['id']);
        if ($current!==$saved) throw new RuntimeException('A source file changed after the export was queued. Export the project again.');
        $sources[$key]=$current+['absolute'=>STONEFELLOW_ROOT.'/'.$current['path']];
    }
    return $sources;
}

function vp3_video_export_publish_v1(PDO $pdo, array $job, array $plan, float $duration, string $file): void
{
    $owner=(int)$job['owner_user_id'];
    $name='video-export-'.$job['id'].'-'.$job['lease_id'].'.mp4';
    $relative='private/user-media/'.$owner.'/'.$name;
    $folder=realpath(media_studio_ensure_user_root($owner));
    $private=realpath(STONEFELLOW_ROOT.'/private/user-media');
    if (!$folder||!$private||$folder!==$private.DIRECTORY_SEPARATOR.$owner) throw new RuntimeException('Private library storage is unavailable.');
    $target=$folder.'/'.$name;
    $placed=false;
    try {
        vp3_phone_transaction_v1($pdo,static function() use ($pdo,$owner,$job,$plan,$duration,$file,$target,$relative,&$placed):array{
            $user=vp3_phone_agent_workspace_user_v1($pdo,$owner,true);
            vp3_video_export_progress_v1($pdo,$job,99);
            vp3_video_export_check_inputs_v1($pdo,$job,$user,$plan);
            $size=filesize($file);
            if (!$size||!rename($file,$target)) throw new RuntimeException('Could not place the MP4 in your private library.');
            $placed=true;
            chmod($target,0600);
            $title=mb_substr((string)$plan['title'],0,183).' · MP4';
            $asset=media_studio_create_asset($user,'video','video/mp4',$relative,$size,$title,'video_export',$duration,
                ['project_id'=>(int)$job['project_id'],'project_revision'=>$job['revision'],'export_id'=>$job['id']]);
            $pdo->prepare("UPDATE vp3_video_exports_v1 SET state='ready',progress=100,asset_id=?,lease_id=NULL,lease_until=0,updated_epoch=?
                WHERE id=? AND lease_id=?")->execute([$asset,time(),$job['id'],$job['lease_id']]);
            return [];
        });
    } catch (Throwable $error) {
        if ($placed) {
            // A lost commit acknowledgement can still have published the MP4.
            try {
                $query=$pdo->prepare('SELECT state,lease_id FROM vp3_video_exports_v1 WHERE id=?');
                $query->execute([$job['id']]);
                $row=$query->fetch(PDO::FETCH_ASSOC);
                if (($row['state']??null)==='ready') return;
                if (($row['lease_id']??null)===$job['lease_id'] && is_file($target)) unlink($target);
            } catch (Throwable) { /* A later lease can clean its predecessor's files. */ }
        }
        throw $error;
    }
}

function vp3_video_export_clean_v1(string $directory): void
{
    if (!is_dir($directory)||is_link($directory)) return;
    foreach (new FilesystemIterator($directory,FilesystemIterator::SKIP_DOTS) as $file) {
        if ($file->isFile()||$file->isLink()) unlink($file->getPathname());
    }
    rmdir($directory);
}

function vp3_video_export_tick_v1(PDO $pdo, string $root, string $ffmpeg, string $ffprobe): string
{
    $job=vp3_video_export_claim_v1($pdo);
    if (!$job) return 'idle';
    $prior=$job['expired']??$job;
    $oldLease=isset($job['expired']) ? $prior['lease_id'] : $job['prior_lease'];
    if (is_string($oldLease)&&preg_match('/^[a-f0-9]{32}$/D',$oldLease)) {
        vp3_video_export_clean_v1($root.'/'.$prior['id'].'-'.$oldLease);
        $orphan=media_studio_user_root((int)$prior['owner_user_id']).'/video-export-'.$prior['id'].'-'.$oldLease.'.mp4';
        if (is_file($orphan)) unlink($orphan);
    }
    if (isset($job['expired'])) return 'failed';
    $work=$root.'/'.$job['id'].'-'.$job['lease_id'];
    try {
        if (!mkdir($work,0700)) throw new RuntimeException('The worker could not reserve private temporary storage.');
        $plan=json_decode($job['plan_json'],true,32,JSON_THROW_ON_ERROR);
        $user=vp3_phone_agent_workspace_user_v1($pdo,(int)$job['owner_user_id']);
        $sources=vp3_video_export_check_inputs_v1($pdo,$job,$user,$plan);
        $last=0;$previous=0;
        $update=static function(int $progress)use($pdo,$job,&$last,&$previous):void{
            $now=time();
            if ($now-$last<5 && $progress-$previous<4) return;
            vp3_video_export_progress_v1($pdo,$job,$progress);
            if ($now-$last>=5) vp3_video_export_worker_seen_v1($pdo,'ready');
            $last=$now;$previous=max($previous,$progress);
        };
        $limit=max(60,min(3600,(int)(getenv('VP3_VIDEO_EXPORT_TIME_LIMIT')?:1800)));
        $duration=vp3_video_export_render_v1($plan,$sources,$work,$ffmpeg,$ffprobe,microtime(true)+$limit,$update);
        vp3_video_export_publish_v1($pdo,$job,$plan,$duration,$work.'/export.mp4');
        return 'ready';
    } catch (Vp3VideoExportLeaseV1) {
        return 'superseded';
    } catch (Throwable $error) {
        $message=$error::class===RuntimeException::class ? $error->getMessage() : 'The worker could not finish this export. Try again.';
        $pdo->prepare("UPDATE vp3_video_exports_v1 SET state='failed',error_message=?,lease_id=NULL,lease_until=0,updated_epoch=?
            WHERE id=? AND lease_id=? AND state='rendering'")
            ->execute([mb_substr($message,0,190),time(),$job['id'],$job['lease_id']]);
        return 'failed';
    } finally {
        vp3_video_export_clean_v1($work);
    }
}
