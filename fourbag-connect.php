<?php
declare(strict_types=1);
// The same isolated window, private login return, brand and consent card used
// by music-site-connect.php. Never invoke publishing or an artist workspace.
header('Referrer-Policy: no-referrer');
$query=$_GET;
$_GET=[];$_REQUEST=$_POST;
$_SERVER['QUERY_STRING']='';
$_SERVER['REQUEST_URI']=explode('?',$_SERVER['REQUEST_URI']??'/fourbag-connect.php',2)[0];
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/fourbag-v33.php';
require_once __DIR__.'/includes/vp3-public.php';
$nonce=bin2hex(random_bytes(16));
header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; style-src 'self' 'nonce-$nonce'; script-src 'nonce-$nonce'");
$path=url('/fourbag-connect.php');
$method=$_SERVER['REQUEST_METHOD']??'GET';
$keyName='fourbag_connect_v33';
$user=null;$state='error';$message='';$destination='';
try{
    if($method==='GET'&&$query){
        if(array_keys($query)!==['request']||!is_string($query['request'])||!preg_match('/^[a-f0-9]{64}$/D',$query['request']))
            throw new VP3FourbagException33('Start a new request in Fourbag.');
        $_SESSION[$keyName]=['state'=>$query['request'],'until'=>time()+600];
        redirect($path);
    }
    $pending=$_SESSION[$keyName]??[];
    if(($pending['until']??0)<=time())throw new VP3FourbagException33('This request expired or has already been used. Start in Fourbag Connect.');
    if(!is_logged_in()){
        vp3_funnel_capture(['return_to'=>$path]);redirect(url('/login.php'));
    }
    require_login();$user=current_user();$pdo=db();
    if(!$pdo||!vp3_fb33_private($user))throw new VP3FourbagException33('Sign in to a private VP3 account with Chat access.');
    $owner=(int)$user['id'];
    $site=vp3_fb33_origin();
    if($method==='POST'){
        if($query||!is_string($_POST['csrf_token']??null)||!verify_csrf()||($pending['user_id']??0)!==$owner||
           !is_string($_POST['form_id']??null)||!isset($pending['form_id'])||!hash_equals($pending['form_id'],$_POST['form_id']))
            throw new VP3FourbagException33('The account or request changed. Review it again from Fourbag.');
        $cancel=($_POST['action']??'')==='cancel';
        if(!$cancel&&($_POST['action']??'')!=='approve')throw new VP3FourbagException33('Choose Continue or Cancel.');
        unset($_SESSION[$keyName]);session_write_close();
        $fragment=['state'=>$pending['state']];
        if($cancel)$fragment['error']='access_denied';
        else{
            if(($_POST['enable']??'')==='1'&&isset($pending['enableRevision']))
                vp3_specialist_management_update_v1($pdo,$user,'connected-sites',$pending['enableRevision'],['enabled'=>true,'activity_mode'=>'on_request']);
            $fragment['code']=vp3_fb33_consent($pdo,$user,$pending,is_array($_POST['rights']??null)?$_POST['rights']:[]);
        }
        $destination=$site.'/vp3-return.html#'.http_build_query($fragment,'','&',PHP_QUERY_RFC3986);
        $state='return';
    }elseif($method==='GET'){
        $review=vp3_fb33_api(['action'=>'review','state'=>$pending['state']]);
        if(!preg_match('/^[a-f0-9]{24}$/D',$review['id']??'')||!preg_match('/^[a-f0-9]{64}$/D',$review['challenge']??'')
           ||!is_string($review['name']??null)||!is_int($review['until']??null)||$review['until']<=time())throw new VP3FourbagException33('Restart this connection from Fourbag.');
        $row=vp3_fb33_row($pdo,$owner);
        if($row){
            // A local Fourbag revocation invalidates the secret immediately.
            // Only clear a stale VP3 record after an authoritative rejection.
            try{vp3_fb33_api(['action'=>'status','token'=>vp3_fb33_token($row)]);}
            catch(VP3FourbagException33 $e){
                if($e->getCode()===401){
                    $pdo->prepare('DELETE FROM vp3_fourbag_v33 WHERE owner_id=? AND link_ref=?')->execute([$owner,$row['link_ref']]);
                    $row=null;
                }else throw $e;
            }
            if($row)throw new VP3FourbagException33('This VP3 account already has a player. Disconnect it in VP3 Connections before linking another.');
        }
        $pending=['state'=>$pending['state'],'user_id'=>$owner,'form_id'=>bin2hex(random_bytes(16)),
            'id'=>$review['id'],'name'=>$review['name'],'challenge'=>$review['challenge'],'until'=>$review['until']];
        $enabled=vp3_fb33_allowed($pdo,$user);
        if(!$enabled)try{
            $settings=vp3_specialist_management_state_v1($pdo,$user);
            $item=array_column($settings['specialists'],null,'id')['connected-sites']??null;
            $slots=$settings['slots'];
            if($settings['ready']&&!empty($item['available'])&&!$item['enabled']&&
              ($slots['legacy']||$slots['limit']===null||$slots['selected']<$slots['limit']))$pending['enableRevision']=$settings['revision'];
        }catch(Throwable){}
        $_SESSION[$keyName]=$pending;
        $state='review';
    }else{header('Allow: GET, POST');http_response_code(405);}
}catch(VP3FourbagException33 $e){http_response_code(409);$message=$e->getMessage();}
catch(Throwable $e){http_response_code(503);$message='VP3 could not finish the connection. Try again in Fourbag.';}
$title=match($state){'review'=>'Connect Fourbag to VP3','return'=>'Returning to Fourbag',default=>'Connection unavailable'};
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($title) ?> · VP3</title>
<link rel="stylesheet" href="<?= e(url('/assets/css/music-provider-sites-v1.css')) ?>">
<style nonce="<?= $nonce ?>">
*{box-sizing:border-box}
body{margin:0;font:15px/1.5 system-ui,sans-serif}
main{max-width:610px;margin:auto;padding:clamp(20px,5vh,68px) 16px}
header,.brand,.actions,.pair{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
header,.pair{justify-content:space-between}
header{margin-bottom:20px;padding:0 2px}
.brand{font-size:22px;letter-spacing:-.05em;color:#17263b}
.vp3-public-mark{display:grid;grid-template:repeat(2,8px)/repeat(2,8px);gap:3px;transform:rotate(45deg);margin:0 3px}
.vp3-public-mark i{background:currentColor;border-radius:1px}
.account,small,p{color:#516076;overflow-wrap:anywhere}
.account,small{font-size:13px}
article{border:1px solid #dce2ea;border-radius:20px;box-shadow:0 10px 28px #132b4908;background:white;padding:clamp(18px,4vw,32px)}
h1{font-size:clamp(26px,5vw,34px);letter-spacing:-.045em;line-height:1.12;margin:0 0 12px}
p{margin:0 0 16px}
.pair{background:#eef4fc;border:1px solid #d7e4f4;border-radius:12px;color:#163e70;padding:14px 16px;margin-bottom:16px}
.pair strong,.workspace strong{display:block;overflow-wrap:anywhere}
.workspace{margin:0 0 16px}
.policy{margin:0 0 16px;border-left:3px solid #28655e;padding:3px 0 3px 12px;overflow-wrap:anywhere}
.policy small{display:block;margin-top:4px}
.policy code{font-size:13px;letter-spacing:0}
.workspace strong{font-size:18px;color:#17263b}
code{font:bold 20px/1.25 ui-monospace,monospace;letter-spacing:.07em}
label,small{display:block}
label{font-size:14px;font-weight:650}
small{font-weight:400;margin-top:3px}
select{display:block;width:100%;border:1px solid #bcc7d6;border-radius:10px;padding:12px 8px;font:inherit;font-size:16px;color:inherit;background:white;margin:6px 0 12px}
.choice{display:flex;align-items:flex-start;gap:10px;margin:16px 0;cursor:pointer}
input{flex:none;width:18px;height:18px;accent-color:#193d68;margin:2px 0}
[hidden]{display:none}
.actions{border-top:1px solid #e1e6ed;padding-top:18px;margin-top:20px}
.actions .music-sites-button{min-height:46px;font-size:14px}
.actions .primary{flex:1}
:focus-visible{outline:3px solid #2b6cc5;outline-offset:3px}
</style>
</head>
<body class="music-provider-page">
<main>
<header><div class="brand"><?= vp3_public_brand() ?></div>
<?php if ($user): ?><span class="account">Signed in as <?= e($user['email'] ?? $user['display_name']) ?></span><?php endif; ?></header>
<article>
<p class="music-sites-kicker">VP3 Connect</p>
<h1><?= e($title) ?></h1>
<?php if ($state==='review'): ?>
<p>Only continue if you started this request in Fourbag Connect.</p>
<div class="pair"><div><small>Game site</small><strong><?= e($site) ?></strong></div><div><small>Scoreboard name</small><strong><?=e($pending['name'])?></strong></div></div>
<section class="policy"><strong>Choose what your agent can do</strong>
<small>Applies only to this player for 90 days. Ask first sends an exact proposal to Fourbag for your approval. Automatic runs a supported command when you ask in private VP3 Chat.</small>
<small>Your login details, calibration, motion recordings and controller access stay private. Revoke anytime in Fourbag or VP3 Connections.</small>
</section>
<form method="post" action="<?=e($path)?>" autocomplete="off">
<?=csrf_field()?>
<input type="hidden" name="form_id" value="<?=e($pending['form_id'])?>">
<?php if(isset($pending['enableRevision'])): ?>
<label class="choice"><input type="checkbox" name="enable" value="1"><span>Enable Connected Sites for private Chat<small>Uses one Extra Value slot. This also enables the specialist for your other connected sites.</small></span></label>
<?php elseif(!$enabled): ?>
<p>Chat requires the Connected Sites specialist. You can link now and enable it later in VP3.</p>
<?php endif; ?>
<?php foreach(vp3_fb33_scopes() as $key=>[$label,$hint,$type]): ?>
<label><?=e($label)?><small><?=e($hint)?></small>
<select name="rights[<?=e($key)?>]">
<option value="off">Off</option>
<?php if($type==='read'): ?><option value="read">Allow reading</option>
<?php else: ?><option value="ask">Ask first</option><?php if($type==='write'): ?><option value="auto">Automatic</option><?php endif; ?>
<?php endif; ?>
</select></label>
<?php endforeach; ?>
<div class="actions">
<button class="music-sites-button primary" name="action" value="approve">Authorize Fourbag</button>
<button class="music-sites-button" name="action" value="cancel" formnovalidate>Cancel</button>
</div>
</form>
<?php elseif($state==='return'): ?>
<p>Completing your request in the original browser.</p>
<script nonce="<?= $nonce ?>">window.location.replace(<?=json_encode($destination,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS)?>);</script>
<?php else: ?>
<p><?=e($message)?></p>
<a class="music-sites-button" href="<?=e(url('/connections.php?app=fourbag#connections-app-fourbag'))?>">VP3 Connections</a>
<?php endif; ?>
</article>
</main>
</body>
</html>
