<?php
declare(strict_types=1);

// Static audit only. No network, database, or application bootstrap.
if(PHP_SAPI!=='cli')exit(1);
$root=dirname(__DIR__);
$production=['api','includes','jobs','cron','admin','integrations','modules','browser-companion','contracts'];
$files=glob($root.'/*.php');
foreach($production as $folder){
    if(!is_dir($root.'/'.$folder))continue;
    $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$folder,FilesystemIterator::SKIP_DOTS));
    foreach($iterator as $file)if($file->isFile()&&$file->getExtension()==='php')$files[]=$file->getPathname();
}
sort($files,SORT_STRING);
$insert='~\b(?:INSERT(?:\s+(?:IGNORE|OR\s+IGNORE))?|REPLACE)\s+INTO\s+[\x60"]?chat_messages\b~i';

/** Track enclosing named functions, including SQL inside their anonymous closures.
 * Identical SQL in two branches remains two independent sites. Never count comments as queries.
 */
function writer_scan_v8(string $file,string $src,string $pattern,array $names=[]):array
{
    $depth=0;$frames=[];$declaring=false;$pending=null;$previous=null;
    $hits=[];$counts=[];
    $tokens=token_get_all($src);
    foreach($tokens as $i=>$token){
        if(!is_array($token)){
            if($token==='{'){
                ++$depth;
                if($pending!==null){$frames[$depth]=$pending;$pending=null;}
            }elseif($token==='}'){unset($frames[$depth]);--$depth;}
            elseif($token===';')$pending=null;
            if($token==='(')$declaring=false;
            $previous=$token;
            continue;
        }
        [$kind,$text]=$token;
        if(in_array($kind,[T_COMMENT,T_DOC_COMMENT,T_WHITESPACE],true))continue;
        if(in_array($kind,[T_CURLY_OPEN,T_DOLLAR_OPEN_CURLY_BRACES],true))++$depth;
        if($kind===T_FUNCTION)$declaring=true;
        if($declaring&&$kind===T_STRING){
            $pending=$text;$declaring=false;
        }elseif(!$names&&in_array($kind,[T_CONSTANT_ENCAPSED_STRING,T_ENCAPSED_AND_WHITESPACE],true)
            &&preg_match_all($pattern,$text,$matches)){
            foreach($matches[0] as $_){
                $writer=end($frames)?:'@entry';
                $index=$counts[$writer]=($counts[$writer]??0)+1;
                $hits[]=$file.'#'.$writer.'@'.$index;
            }
        }elseif($names&&in_array($kind,[T_STRING,T_NAME_FULLY_QUALIFIED],true)&&isset($names[ltrim($text,'\\')])){
            $j=$i+1;
            while(isset($tokens[$j])&&is_array($tokens[$j])&&in_array($tokens[$j][0],[T_WHITESPACE,T_COMMENT,T_DOC_COMMENT],true))++$j;
            if(($tokens[$j]??'')!=='('||$previous===T_NEW)continue;
            $target=ltrim($text,'\\');
            // The paired operator's unrelated device() method reads credentials, never writes Chat.
            if($target==='device'&&$file==='includes/agent-operator-paired-worker-8a4.php')continue;
            $caller=$file.'#'.(end($frames)?:'@entry');
            $hits[$target][$caller]=($hits[$target][$caller]??0)+1;
        }
        $previous=$kind;
    }
    return $hits;
}

$sites=[];$helpers=['vp3_specialist_event_record_v1'=>true];
foreach($files as $path){
    $src=file_get_contents($path);
    if(!preg_match($insert,$src))continue;
    foreach(writer_scan_v8(substr($path,strlen($root)+1),$src,$insert) as $site){
        $sites[]=$site;
        $function=explode('@',explode('#',$site)[1])[0];
        if($function!=='')$helpers[$function]=true;
    }
}
sort($sites,SORT_STRING);
$callers=[];
$matcher='~\b(?:'.implode('|',array_keys($helpers)).')\b~';
foreach($files as $path){
    $src=file_get_contents($path);
    if(!preg_match($matcher,$src))continue;
    foreach(writer_scan_v8(substr($path,strlen($root)+1),$src,$insert,$helpers) as $fn=>$entries){
        foreach($entries as $caller=>$count)$callers[]=$fn.' <- '.$caller.' *'.$count;
    }
}
sort($callers,SORT_STRING);
if(in_array('--list',$argv,true)){
    echo json_encode(compact('sites','callers'),JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL;
    exit(0);
}
$registry=json_decode(file_get_contents(__DIR__.'/fixtures/specialist-chat-writers-v8.json'),true,32,JSON_THROW_ON_ERROR);
foreach($registry['sites'] as $site=>$entry){
    if(!is_string($entry['event']??null)||!trim($entry['event'])||!isset($registry['policies'][$entry['policy']??'']))
        throw new LogicException('Missing event or policy for '.$site);
}
foreach($registry['policies'] as $type=>$policy){
    foreach(['owner','audience','channels','exception'] as $field){
        if(!is_string($policy[$field]??null)||!trim($policy[$field]))throw new LogicException('Incomplete policy '.$type);
    }
}
foreach(['sites'=>[$sites,array_keys($registry['sites'])],'callers'=>[$callers,$registry['callers']]] as $label=>[$found,$expected]){
    sort($expected,SORT_STRING);
    if($found!==$expected)throw new LogicException('Review Chat '.$label.'. Added '.json_encode(array_values(array_diff($found,$expected))).
        ' Removed '.json_encode(array_values(array_diff($expected,$found))));
}
echo 'WRITER_INVENTORY_V8=PASS ('.count($sites).' writes, '.count($callers).' caller groups)'.PHP_EOL;
