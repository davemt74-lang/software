<?php
declare(strict_types=1);

// Read-only source-based hypotheses. Require an explicit request and a later A/B choice.
function stem_engineering_intent(string $message): string
{
    if(!preg_match('/\b(suggest|recommend|preview|check|improve|find|compare|analy[sz]e|help|what|which|how|is|are|make)\b/i',$message))return '';
    return match(true){
        (bool)preg_match('/\b(vocal clarity|clearer vocals?|vocals? (?:sound )?clearer|make (?:room|space) for (?:the )?vocals?)\b/i',$message)=>'clarity',
        (bool)preg_match('/\bmasking\b/i',$message)=>'masking',
        (bool)preg_match('/\b(stereo placement|panning|pan position)\b/i',$message)=>'pan',
        (bool)preg_match('/\b(compression|compressor)\b/i',$message)=>'compression',
        (bool)preg_match('/\b(eq|equalization)\b/i',$message)=>'eq',
        default=>''
    };
}

function stem_mix_revision(array $state): string
{
    $rows=[];
    foreach($state['stems']??[] as $row){
        $rows[]=array_intersect_key($row,array_flip(['id','volume','trim','pan','muted','solo','plugins','automation','route']));
    }
    return hash('sha256',json_encode([$rows,$state['clips']??[],$state['buses']??[]],JSON_THROW_ON_ERROR));
}

function stem_overlap(array $a,array $b): bool
{
    foreach($a as [$start,$end]){
        foreach($b as [$other,$stop]){
            if(min($end,$stop)-max($start,$other)>=.1)return true;
        }
    }
    return false;
}

function stem_engineering_plan(string $intent,array $sources,array $media,array $measurements,array $state,string $message,array $learning): array
{
    $answer=static fn($text,$preview=null)=>['commands'=>[],'answer'=>$text,'preview'=>$preview];
    if(empty($media['complete'])||!empty($state['recording'])||!empty($state['live_mix']))return $answer('Finish recording and load the current audio before comparing changes.');
    $valid=[];
    stem_analysis_report($sources,$media,$measurements,'',$valid);
    $tracks=array_column($state['stems']??[],null,'id');
    $solo=(bool)array_filter($tracks,static fn($row)=>!empty($row['solo']));
    $ranges=[];
    foreach($state['clips']??[] as $clip){
        if(($clip['kind']??'')!=='stem'||!empty($clip['muted'])||($clip['duration']??0)<=0)continue;
        $start=(float)($clip['start']??0);
        $ranges[(int)$clip['stem_id']][]=[$start,$start+(float)$clip['duration']];
    }
    $audible=[];
    foreach($sources as $index=>$source){
        $id=(int)$source['id'];$m=$valid[$id]??null;$row=$tracks[$id]??[];
        if(!$m||$m['peak']===null||$m['peak']< -60||!empty($row['muted'])||($solo&&empty($row['solo']))||($row['volume']??0)<=0||empty($ranges[$id]))continue;
        $role=strtolower($source['stem_role'].' '.$source['stem_name']);
        $instrument=match(true){
            (bool)preg_match('/vocal|vox|sing(er|ing)/',$role)=>'vocal',
            (bool)preg_match('/bass|kick|subwoofer/',$role)=>'bass',
            (bool)preg_match('/drum|snare|percussion|cymbal/',$role)=>'drums',
            (bool)preg_match('/guitar|piano|synth|keys|strings/',$role)=>'instrument',
            default=>'other'
        };
        $audible[$id]=$m+['instrument'=>$instrument,'number'=>$index+1];
    }
    preg_match('/\b(?:track|stem)\s*#?(\d+)\b/i',$message,$target);
    $pair=in_array($intent,['masking','clarity'],true);
    $best=null;$score=-INF;
    foreach($audible as $id=>$m){
        $row=$tracks[$id];$role=$m['instrument'];$bands=$m['bands'];
        $focus=isset($target[1])&&(int)$target[1]!==$m['number'];
        if(!$pair&&$focus)continue;
        $peer=null;$weight=0;
        if($pair){
            if($intent==='clarity'&&$role==='vocal')continue;
            foreach($audible as $ref=>$other){
                if($ref===$id||($focus&&$other['number']!==(int)$target[1]))continue;
                if($intent==='clarity'&&$other['instrument']!=='vocal')continue;
                if($intent==='masking'&&$m['lufs']!==null&&$other['lufs']!==null&&$m['lufs']<$other['lufs'])continue;
                if(!stem_overlap($ranges[$id],$ranges[$ref]))continue;
                foreach($intent==='clarity'?[3,2]:[1,2,3,0,4] as $i){
                    $shared=min($bands[$i],$other['bands'][$i]);
                    if($shared<20||$shared<=$weight)continue;
                    $weight=$shared;$band=$i;$peer=$ref;
                }
            }
            if(!$peer)continue;
            $reason="Possible masking with {$audible[$peer]['name']}. Their clips overlap and each source has at least $weight% of its energy in this band. Audition the cut where they play together.";
        }elseif($intent==='eq'){
            // Avoid removing the fundamental from bass and kick.
            $options=match($role){
                'bass'=>[1=>35,2=>40],
                'vocal'=>[0=>12,1=>32,3=>48,4=>32],
                'drums'=>[1=>38,4=>38],
                default=>[0=>30,1=>40,2=>55,3=>48,4=>38]
            };
            foreach($options as $i=>$limit)if($bands[$i]-$limit>$weight){$weight=$bands[$i]-$limit;$band=$i;}
            if(!$weight)continue;
            $reason="This $role source has {$bands[$band]}% of its measured energy in this band. Compare a small cut for tonal balance.";
        }
        $plan=['stem_id'=>$id,'version'=>$m['version'],'peak'=>$m['peak'],'name'=>$m['name'],'intent'=>$intent];
        if($intent==='pan'){
            if(!empty($row['automation']['pan']))continue;
            $previous=(float)($row['pan']??0);
            $center=in_array($role,['vocal','bass'],true);
            $imbalance=($m['rightPct']??50)-50;
            if($center&&abs($previous)>=.05){
                $value=$previous-max(-.2,min(.2,$previous));
                $reason="Try bringing the $role closer to center.";
            }elseif(!$center&&abs($imbalance)>=15&&abs($previous)<.01){
                $value=$imbalance>0?-.12:.12;
                $reason="The right channel carries {$m['rightPct']}% of source energy. Try moving slightly toward the weaker side.";
            }else continue;
            $weight=abs($value-$previous);
            $control='pan';$label='Stereo pan';$min=min($previous,$value);$max=max($previous,$value);
        }else{
            $compress=$intent==='compression';
            $type=$compress?'compressor':'eq5';
            $plugins=$row['plugins']??[];
            $matches=array_keys(array_filter($plugins,static fn($p)=>($p['type']??'')===$type));
            $index=$matches[0]??count($plugins);
            if(count($matches)>1||$index>=6||($matches&&empty($plugins[$index]['enabled'])))continue;
            $params=$plugins[$index]['params']??[];
            if($compress){
                if($m['lufs']===null)continue;
                $weight=round($m['peak']-$m['lufs'],1);
                if($weight<($role==='drums'?14:10))continue;
                $param='threshold';$label='Compressor threshold';
                $peak=$m['peak']+(float)($row['trim']??0)+20*log10((float)$row['volume']);
                $value=round(max(-36,min(-4,$peak-($role==='vocal'?6:4))),1);
                if($value>=$peak)continue;
                $min=max(-40,$value-3);$max=min(-1,$value+3);
                $reason="The $role source has a $weight dB peak-to-loudness gap. Compare gentle compression on the louder passages.";
            }else{
                $param='b'.($band+1);$hz=[80,250,1000,4000,12000][$band];
                if($matches&&($params['f'.($band+1)]??null)!=$hz)continue;
                $label="EQ at $hz Hz";$min=-3;$max=-.5;$value=$pair?-2:-1.5;
            }
            $previous=$params[$param]??null;
            if($matches&&(!is_numeric($previous)||$previous<=$value))continue;
            if($matches)$max=min($max,round($previous-.1,1));
            if($max<$min||$max<$value)continue;
            $control=$type.'.'.$param;
            $plan+=['plugin_index'=>$index,'insert'=>!$matches];
        }
        if($weight<=$score)continue;
        $memory=$learning[$id.'.'.$control]??null;
        if($memory){
            $plan['learning_revision']=$memory['revision'];
            if(!$memory['pause']&&$memory['target']>=$min&&$memory['target']<=$max){
                $plan['baseline']=$value;$value=$memory['target'];
                $plan['learned_from']=['id'=>$memory['id'],'version'=>$memory['version']];
                $reason.=' Using your saved setting. '.$memory['summary'];
            }elseif($memory['pause'])$reason.=' Using the default after less accurate suggestions.';
        }
        if($previous!==null&&abs($value-$previous)<.001)continue;
        $score=$weight;
        $best=$plan+['control'=>$control,'label'=>$label,'min'=>$min,'max'=>$max,'previous'=>$previous,'value'=>round($value,2),'reason'=>$reason];
    }
    if(!$best)return $answer('No supported adjustment found. Check the analysis, overlapping audible clips, automation and available insert slots.');
    $best['mix_revision']=stem_mix_revision($state);
    $setting=stem_setting_text($best['control'],$best['value']);
    return $answer("{$best['name']} · {$best['label']} · $setting. {$best['reason']}",$best);
}

function stem_setting_text(string $control,float $value): string
{
    if($control==='pan')return $value==0?'center':round(abs($value)*100,1).'% '.($value<0?'left':'right');
    return $control==='volume'?round($value*100,2).'%':$value.' dB';
}

// The edit ledger records a plugin array as one change. Verify the full delta,
// including every untouched slot and every other parameter.
function stem_effect_candidate(array $binding,array $changes): ?array
{
    $plan=$binding['preview_source']??null;
    $cmd=$binding['commands'][0];
    if(!isset($plan['plugin_index'])||($binding['media']['states'][$plan['stem_id']]??'')!=='ready'||$plan['stem_id']!==$cmd['stem_id']||$plan['control']!==$cmd['control'])return null;
    $id=$plan['stem_id'];$index=$plan['plugin_index'];
    [$type,$param]=explode('.',$plan['control']);
    $only=array_values(array_filter($changes,static fn($v)=>!in_array($v['path']??'',['playhead','playing','selectedStemId'],true)));
    if(count($only)!==1||$only[0]['path']!=="stems.$id.plugins")return null;
    $before=$only[0]['before']??null;$after=$only[0]['after']??null;
    if(!is_array($before)||!is_array($after)||!array_is_list($before)||!array_is_list($after))return null;
    if($plan['insert']){
        if(count($before)!==$index)return null;
        $params=$type==='eq5'?['f1'=>80,'f2'=>250,'f3'=>1000,'f4'=>4000,'f5'=>12000,'b1'=>0,'b2'=>0,'b3'=>0,'b4'=>0,'b5'=>0]
            :['threshold'=>-18,'ratio'=>2,'knee'=>12,'attack'=>.012,'release'=>.24,'makeup'=>0];
        $before[]=['type'=>$type,'enabled'=>true,'params'=>$params];
    }elseif(($before[$index]['type']??'')!==$type||empty($before[$index]['enabled'])
        ||($before[$index]['params'][$param]??null)!=$plan['previous'])return null;
    $before[$index]['params'][$param]=$cmd['value'];
    if($before!=$after||!stem_review_valid_value($plan['control'],$cmd['value']))return null;
    return ['stem_id'=>$id,'control'=>$plan['control'],'plugin_index'=>$index,'value'=>$cmd['value'],'previous'=>$plan['previous'],'label'=>$plan['label']];
}
