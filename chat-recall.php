<?php
declare(strict_types=1);

require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/chat-archive-recall-v1.php';
require_once __DIR__.'/includes/knowledge.php';
require_once __DIR__.'/includes/user-calendar-v1300.php';
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','POST'],true)){http_response_code(405);header('Allow: GET, POST');exit;}
try{
    $user=current_user();
    if(!$user)throw new RuntimeException('Sign in to your private Chat.',403);
    $agent=filter_var($_GET['agent']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    $chat=filter_var($_GET['chat']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if($agent===false||$chat===false)throw new InvalidArgumentException('Open recall from a private Chat.',422);
    $db=db();$scope=vp3_chat_recall_scope_v1($db,$user,$agent,$chat);
    $zone=new DateTimeZone(user_calendar_default_timezone_v1300($db,$user));
    $filters=vp3_chat_recall_filters_v1($_GET);
    $kind=($_POST['kind']??$_GET['kind']??'decision')==='summary'?'summary':'decision';
    $kindLabel=$kind==='summary'?'Project summary':'Decision';
    $params=['agent'=>$agent,'chat'=>$chat,'kind'=>$kind]+$filters;
    $folderName=$_GET['folder_name']??'';
    if(!is_string($folderName)||mb_strlen($folderName)>80)throw new InvalidArgumentException('Invalid folder name.',422);
    if($folderName!=='')$params['folder_name']=$folderName;
    $target=url('/chat-recall.php?'.http_build_query($params));
    $manage=personal_knowledge_available($user)&&personal_capability_has_v242('personal_knowledge.manage',$user);
    $csrf=csrf_token();$posts=[];$preview=false;$next='';
    if($method==='POST'){
        if(!verify_csrf()||!$manage)throw new RuntimeException('Knowledge write access is required.',403);
        $selection=$_POST['source']??null;
        if(!is_array($selection))throw new InvalidArgumentException('Choose at least one source post.',422);
        if(($_POST['action']??'')==='save'){
            $folder=filter_var($_POST['folder']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
            $title=$_POST['title']??null;$body=$_POST['body']??null;$new=$_POST['new_folder']??'';
            if($folder===false||!is_string($title)||!is_string($body)||!is_string($new))throw new InvalidArgumentException('Invalid Knowledge note.',422);
            $id=vp3_chat_recall_save_v1($db,$user,$agent,$chat,$selection,$zone,$kind,$folder,$title,$body,$new);
            header('Location: '.url('/knowledge.php?edit='.$id).'#chat-recall-citations',true,303);exit;
        }
        if(($_POST['action']??'')!=='review')throw new InvalidArgumentException('Unknown action.',422);
        $posts=vp3_chat_recall_selection_v1($db,$scope,$selection,$zone);
        $draft=vp3_chat_recall_draft_v1($posts,$kind);$preview=true;
        $suggestedName=$folderName?:$filters['project'];
        $folders=personal_knowledge_folders($db,$user);$suggested=0;
        foreach($folders as $f)if(mb_strtolower($f['folder_name'])===mb_strtolower($suggestedName))$suggested=(int)$f['id'];
    }else{
        $cursor=$_GET['cursor']??'';
        if(!is_string($cursor))throw new InvalidArgumentException('Invalid page position.',422);
        $posts=vp3_chat_recall_posts_v1($db,$scope,$filters,$zone,$cursor);
        if(count($posts)>20){array_pop($posts);$end=end($posts);$next=$end['created_at'].'|'.$end['archive_id'];}
    }
}catch(Throwable $e){
    $code=(int)$e->getCode();$known=in_array($code,[403,404,409,422],true);
    http_response_code($known?$code:503);
    echo e($known?$e->getMessage():'Chat recall is unavailable right now.');exit;
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Recall Chat posts</title><link rel="stylesheet" href="<?=e(url('/personal-knowledge.css'))?>"></head>
<body><main class="personal-knowledge-wrap"><header><a href="<?=e(url('/chat.php?agent='.($agent?:'system').'&conversation_id='.$chat))?>">Back to Chat</a><h1><?= $preview?'Review Knowledge note':'Recall Chat posts' ?></h1></header>
<?php if(!$preview):?>
<form method="get"><input type="hidden" name="agent" value="<?=$agent?>"><input type="hidden" name="chat" value="<?=$chat?>">
<input type="hidden" name="folder_name" value="<?=e($folderName)?>"><input type="hidden" name="kind" value="<?=e($kind)?>">
<label><input type="checkbox" name="here" value="1" <?=isset($filters['here'])?'checked':''?>> This conversation only</label>
<label>Project name <input name="project" maxlength="140" value="<?=e($filters['project'])?>"></label>
<label>Topic <input name="topic" maxlength="240" value="<?=e($filters['topic'])?>"></label>
<label>From <input type="date" name="from" value="<?=e($filters['from'])?>"></label>
<label>Through <input type="date" name="through" value="<?=e($filters['through'])?>"></label>
<button>Search archive</button><p>Dates use <?=e($zone->getName())?>. Project names include private Chats assigned to an accessible research project and mentions in conversation titles or post text.</p></form>
<?php if(!$posts):?><p><?=array_filter($filters)?'No matching archived posts.':'Enter a project, topic or date to search.'?></p><?php else:?>
<form method="post" action="<?=e($target)?>"><input type="hidden" name="csrf_token" value="<?=e($csrf)?>">
<?php foreach($posts as $p):?><article><h2><?php if($manage):?><input type="checkbox" name="source[]" aria-label="<?=e('Select post '.$p['id'])?>" value="<?=e($p['id'].'.'.$p['revision'])?>"><?php endif;?> <a href="<?=e($p['url'])?>"><?=e($p['title'])?> · Post <?=(int)$p['id']?></a></h2>
<small><?=e($p['role'].' · '.$p['created_at'].' UTC')?></small><p><?=nl2br(e(mb_strimwidth($p['message'],0,900,'…')))?></p></article><?php endforeach;?>
<?php if($manage):?><label>Save as <select name="kind"><option value="decision">Decision</option><option value="summary" <?=$kind==='summary'?'selected':''?>>Project summary</option></select></label><button name="action" value="review">Review selected posts</button><?php endif;?></form>
<?php if($next!==''):?><a href="<?=e(url('/chat-recall.php?'.http_build_query($params+['cursor'=>$next])))?>">Load older matches</a><?php endif;endif;?>
<?php else:?>
<form method="post" action="<?=e($target)?>"><input type="hidden" name="csrf_token" value="<?=e($csrf)?>"><input type="hidden" name="kind" value="<?=e($kind)?>">
<label class="personal-knowledge-field">Title <input required name="title" maxlength="180" value="<?=e(mb_strimwidth($kindLabel.' · '.($filters['project']?:($filters['topic']?:$posts[0]['title'])),0,180,'…'))?>"></label>
<label class="personal-knowledge-field"><?=e($kindLabel)?> <textarea required rows="6" name="body" maxlength="12000"><?=e($draft)?></textarea></label>
<label class="personal-knowledge-field">Knowledge folder <select name="folder"><option value="0">Choose a folder or enter a new name below</option><?php foreach($folders as $f):?><option value="<?=(int)$f['id']?>" <?=$suggested===(int)$f['id']?'selected':''?>><?=e($f['folder_name'])?></option><?php endforeach;?></select></label>
<label class="personal-knowledge-field">New folder <input name="new_folder" maxlength="80"></label>
<h2>Source posts</h2><ol><?php foreach($posts as $p):?><li><input type="hidden" name="source[]" value="<?=e($p['id'].'.'.$p['revision'])?>"><a href="<?=e($p['url'])?>"><?=e($p['title'].' · '.$p['created_at'].' UTC')?></a></li><?php endforeach;?></ol>
<button name="action" value="save">Save to Knowledge</button> <a href="<?=e($target)?>">Change source posts</a></form><?php endif;?></main></body></html>
