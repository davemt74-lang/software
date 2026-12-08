<?php
declare(strict_types=1);
require_once __DIR__.'/cloud-mission-web-v1.php';

function vp3_phone_recipe_ingredients(string $html):array
{
    $doc=new DOMDocument();
    $previous=libxml_use_internal_errors(true);
    try{$doc->loadHTML('<?xml encoding="utf-8" ?>'.$html,LIBXML_NONET);}finally{libxml_clear_errors();libxml_use_internal_errors($previous);}
    $xp=new DOMXPath($doc);$lines=[];
    foreach($xp->query('//script[@type="application/ld+json"]') as $node){
        $queue=[json_decode($node->textContent,true,48)];
        while($queue){
            $part=array_pop($queue);
            if(!is_array($part))continue;
            if(in_array('Recipe',(array)($part['@type']??[]),true)&&is_array($part['recipeIngredient']??null)){
                $lines=$part['recipeIngredient'];break 2;
            }
            foreach(array_reverse($part) as $value)if(is_array($value))$queue[]=$value;
        }
    }
    if(!$lines)foreach($xp->query('//*[@itemprop="recipeIngredient" or @itemprop="ingredients"]') as $node)$lines[]=$node->textContent;
    $result=[];
    foreach($lines as $line){
        if(!is_string($line))continue;
        $line=trim(html_entity_decode(strip_tags($line),ENT_QUOTES|ENT_HTML5,'UTF-8'));
        if($line!=='')$result[]=mb_substr($line,0,180);
    }
    return array_values(array_unique($result));
}

function vp3_phone_shared_recipe(PDO $pdo,string $token,array $input):array
{
    $url=$input['url']??null;unset($input['url']);
    if(!is_string($url)||array_diff(array_keys($input),['device_id','generation','share_ref']))throw new InvalidArgumentException('Invalid recipe preview.');
    $check=static function()use($pdo,$token,$input){
        $r=vp3_task_phone_holder_v3($pdo,$token,'task_list_read',$input);
        if(!$r['list']['can_add'])throw new RuntimeException('Adding items is unavailable.',403);
    };
    $check();$url=cloud_mission_web_url_v1($url);
    try{
        if(!cloud_mission_web_ready_v1())throw new RuntimeException('Public page reader unavailable.');
        for($i=0;$i<3;$i++){
            $page=cloud_mission_web_request_v1($url,[],static function(){},null,4);
            if(!in_array($page['status'],[301,302,303,307,308],true))break;
            $url=cloud_mission_web_redirect_v1($url,$page['location'],[]);
        }
        if($page['status']!==200||!preg_match('~^(text/html|application/xhtml\+xml)\b~i',$page['content_type']))throw new RuntimeException('Recipe page unavailable.');
        $items=vp3_phone_recipe_ingredients($page['body']);
    }catch(Throwable $e){throw new RuntimeException('Could not read this recipe. Paste the ingredient lines to continue.',422);}
    $check();
    return ['ingredients'=>array_slice($items,0,30),'omitted'=>max(0,count($items)-30)];
}
