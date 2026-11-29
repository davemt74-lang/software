<?php
declare(strict_types=1);

/** Literal, saved-source image areas. No selector, URL or worker-supplied declaration is accepted. */
function vp3_coding_canvas_image_areas_v1(string $html): array
{
    $html=preg_replace('~<!--[\s\S]*?-->~','',$html);$areas=[];
    preg_match_all('~<([a-z][a-z0-9]*)\b((?:[^>\x22\x27]|\x22[^\x22]*\x22|\x27[^\x27]*\x27)*)>~i',$html,$tags,PREG_SET_ORDER|PREG_OFFSET_CAPTURE);
    foreach($tags as $tag){
        $attributes=[];$offset=0;$raw=$tag[2][0];
        while($offset<strlen($raw)){
            if(preg_match('~\G\s*/?\s*\z~',$raw,$end,0,$offset))break;
            if(!preg_match('~\G\s+([^\s=<>/\x22\x27`]+)(?:\s*=\s*(?:\x22([^\x22]*)\x22|\x27([^\x27]*)\x27|([^\s<>\x22\x27`=]+)))?~',$raw,$m,PREG_UNMATCHED_AS_NULL,$offset)){
                if(stripos($raw,'data-canvas-image-slot')!==false)throw new InvalidArgumentException('Use ordinary attributes for each saved image area.',422);
                continue 2;
            }
            $offset+=strlen($m[0]);$name=strtolower($m[1]);
            if(array_key_exists($name,$attributes)&&in_array($name,['data-canvas-image-slot','data-canvas-image-label'],true))throw new InvalidArgumentException('Use one name and label per image area.',422);
            $attributes[$name]=html_entity_decode($m[2]??$m[3]??$m[4]??'',ENT_QUOTES|ENT_HTML5,'UTF-8');
        }
        if(!array_key_exists('data-canvas-image-slot',$attributes))continue;
        if(!in_array(strtolower($tag[1][0]),['div','section'],true)||array_key_exists('data-canvas-library-image',$attributes)||!preg_match('~\G\s*</'.strtolower($tag[1][0]).'\s*>~i',$html,$closing,0,$tag[0][1]+strlen($tag[0][0])))throw new InvalidArgumentException('Use an empty, explicitly closed div or section dedicated to each saved image area.',422);
        $name=$attributes['data-canvas-image-slot'];$label=trim($attributes['data-canvas-image-label']??ucfirst(str_replace(['-','_'],' ',$name)));
        if(!preg_match('/\A[a-z][a-z0-9_-]{0,39}\z/D',$name)||$label===''||mb_strlen($label)>80||preg_match('/[\x00-\x1f\x7f]/',$label)||isset($areas[$name])||count($areas)>=4){
            throw new InvalidArgumentException('Declare up to four uniquely named image areas with short readable labels.',422);
        }
        $areas[$name]=['name'=>$name,'label'=>$label];
    }
    return array_values($areas);
}
