<?php
declare(strict_types=1);
require_once __DIR__.'/agent-discovery-home-v1.php';

// A prompt is private draft text. It carries no routing, tool or execution authority.
// Two stable IDs customize the supplied starters. Removing an override restores the starter.
function vp3_dashboard_prompt_valid_v1(mixed $entry): bool
{
    return is_array($entry) && count($entry)===3 && is_string($entry['id']??null)
        && preg_match('/\A(?:starter-[12]|[a-f0-9]{32})\z/D',$entry['id'])
        && is_string($entry['title']??null) && is_string($entry['text']??null)
        && trim($entry['title'])===$entry['title'] && trim($entry['text'])===$entry['text']
        && mb_strlen($entry['title'])<=56 && mb_strlen($entry['text'])<=1200
        && preg_match('/[^\p{Z}\p{C}\s]/u',$entry['title']) && preg_match('/[^\p{Z}\p{C}\s]/u',$entry['text'])
        && !preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u',$entry['title'])
        && !preg_match('/[\x00-\x08\x0b-\x1f\x7f-\x{9f}]/u',$entry['text']);
}

function vp3_dashboard_prompts_valid_v1(string $kind,array $body): bool
{
    if(!vp3_shared_specialist_home_v1($kind)||($body['format']??null)!==1||count($body)!==2
        ||!is_array($body['items']??null)||!array_is_list($body['items'])||count($body['items'])>12)return false;
    $seen=[];$custom=0;
    foreach($body['items'] as $entry){
        if(!vp3_dashboard_prompt_valid_v1($entry)||isset($seen[$entry['id']]))return false;
        $seen[$entry['id']]=true;
        if(!str_starts_with($entry['id'],'starter-') && ++$custom>10)return false;
    }
    return strlen(json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))<=64000;
}

function vp3_dashboard_prompts_v1(PDO $pdo,int $uid,int $aid,string $kind,array $input): array
{
    $op=$input['operation'];
    $write=in_array($op,['save_prompt','remove_prompt'],true);
    try{
        $row=vp3_personal_setting_read_v1($pdo,$uid,$aid,$kind,'chat_prompts',$write);
        $revision=$row['revision'];
        $body=$revision?$row['body']:['format'=>1,'items'=>[]];
        if(!is_array($body)||!vp3_dashboard_prompts_valid_v1($kind,$body))throw new JsonException();
    }catch(JsonException){
        if($write)throw new RuntimeException('Prompt format changed.',409);
        return ['editable'=>false,'revision'=>0,'items'=>[]];
    }
    if($write){
        if(($input['prompt_revision']??null)!==$revision)throw new RuntimeException('Saved prompts changed.',409);
        $id=$input['prompt_id']??null;
        if(!is_string($id))throw new InvalidArgumentException('Choose a prompt.',422);
        $index=array_search($id,array_column($body['items'],'id'),true);
        $next=$body;
        if($op==='remove_prompt'){
            if($index===false)throw new InvalidArgumentException('Unknown prompt.',422);
            array_splice($next['items'],$index,1);
        }else{
            if($id==='')$id=bin2hex(random_bytes(16));
            elseif($index===false&&!in_array($id,['starter-1','starter-2'],true))throw new InvalidArgumentException('Unknown prompt.',422);
            $item=['id'=>$id,'title'=>$input['title']??null,'text'=>$input['text']??null];
            if($index===false)$next['items'][]=$item;
            else $next['items'][$index]=$item;
        }
        if(!vp3_dashboard_prompts_valid_v1($kind,$next))throw new InvalidArgumentException('Check the prompt and available space.',422);
        if($body!==$next){
            $revision=vp3_personal_setting_store_v1($pdo,$uid,$aid,$kind,'chat_prompts',$revision,$next);
            $body=$next;
        }
    }
    return ['editable'=>true,'revision'=>$revision,'items'=>$body['items']];
}

// Called only from the authenticated Discovery controller, under its owner lock for mutations.
function vp3_specialist_dashboard_v1(PDO $pdo,array $user,int $aid,int $cid,array $policy,array $input): array
{
    $kind=$input['kind']??null;$op=$input['operation']??null;
    if(!is_string($kind)||!vp3_shared_specialist_home_v1($kind)
        ||!in_array($op,['open','source','prompts','save_prompt','remove_prompt'],true))
        throw new InvalidArgumentException('Unknown dashboard action.',422);
    $keys=['action','operation','owner','agent','cid','scope','csrf_token','kind'];
    if($op!=='open')$keys[]='stamp';
    if(in_array($op,['save_prompt','remove_prompt'],true))array_push($keys,'prompt_revision','prompt_id');
    if($op==='save_prompt')array_push($keys,'title','text');
    if(array_diff(array_keys($input),$keys))throw new InvalidArgumentException('Invalid dashboard request.',422);
    $home=vp3_discovery_home_v1($pdo,$user,$aid,$kind,['operation'=>'load']);
    if($op!=='open'&&($input['stamp']??null)!==$home['stamp'])throw new RuntimeException('Specialist changed.',409);
    $out=['kind'=>$kind,'stamp'=>$home['stamp']];
    if($op==='source'){
        require_once __DIR__.'/agent-discovery-sources-v1.php';
        try{
            $out['source']=vp3_dashboard_source_v1($pdo,$user,$aid,$cid,$kind,$policy);
        }catch(RuntimeException $e){
            if(!in_array($e->getCode(),[401,403],true))throw $e;
            $out['source']=['groups'=>[vp3_dashboard_group_v1('Recent activity',[],'forbidden')],'as_of'=>gmdate(DATE_ATOM)];
        }
        $fresh=vp3_discovery_home_v1($pdo,$user,$aid,$kind,['operation'=>'load']);
        if($fresh['stamp']!==$home['stamp'])throw new RuntimeException('Specialist changed.',409);
    }else{
        if($op==='open'){
            $out['home']=$home;
            $out['tools_version']=substr(hash_file('sha256',dirname(__DIR__).'/agent-discovery-tools-v1.js'),0,16);
        }
        $out['prompts']=vp3_dashboard_prompts_v1($pdo,(int)$user['id'],$aid,$kind,$input);
    }
    return $out;
}
