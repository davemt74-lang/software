<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/stem-learning.php';
require_login();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
$soundbaseNonce=base64_encode(random_bytes(18));
header("Content-Security-Policy: default-src 'none'; script-src 'self' 'nonce-{$soundbaseNonce}'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; media-src 'self' blob:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
header('X-Robots-Tag: noindex, nofollow');
$user=current_user();$pdo=db();
$base=url('/my-soundbase.php');
$href=static fn(array $args):string=>e($base.'?'.http_build_query(array_filter($args)));
$preview=null;$error=null;$notice=flash('soundbase');
$tabs=['listening'=>'Passages','references'=>'Reference WAVs','inspections'=>'Inspections','decisions'=>'Corrections','learning'=>'Learning'];
try{
    if(!$user||!$pdo)throw new DomainException('Sign in to open your Soundbase.',403);
    if(!stem_soundbase_ready($pdo))throw new DomainException('Run Database Upgrade to use My Soundbase.',503);
    $query=stem_library_query($_GET);
    ['view'=>$view,'page'=>$page,'track'=>$track,'id'=>$id,'source'=>$source]=$query;
    $nav=['view'=>$view,'track'=>$track,'source'=>$source,'item'=>$id];
    $back=$base.'?'.http_build_query(array_filter($nav+['page'=>$page]));
    if($_SERVER['REQUEST_METHOD']==='POST'){
        if(!verify_csrf())throw new DomainException('Session expired. Reload My Soundbase.',419);
        if(($_POST['action']??'')==='download'){
            require_once __DIR__.'/includes/ai-service-usage-v1.php';
            if(!is_string($_POST['id']??null)||$_POST['id']==='')stem_library_invalid();
            $ref=stem_library_page($pdo,$user,['view'=>'references','item'=>$_POST['id']])['items'][0];
            $wav=stem_soundbase_asset($pdo,(int)$user['id'],(int)$ref['track_id'],$ref['asset_id'],'download');
            // This POST is a file download. WebKit can hand audio/wav to its media player even with attachment set.
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="VP3-reference-'.(int)$ref['id'].'.wav"');
            echo $wav;exit;
        }
        if(($_POST['kind']??null)==='revision'){
            require_once __DIR__.'/includes/stem-mastering.php';
            if(!in_array($_POST['action']??null,['resume','pause','forget'],true))stem_library_invalid();
            $result=vp3_phone_transaction_v1($pdo,static fn()=>stem_master_owner($pdo,$user,[
                'track'=>(int)($_POST['song']??0),'action'=>'revision_change','op'=>$_POST['action'],
                'revision'=>$_POST['revision']??null,'version'=>(int)($_POST['version']??0),'edit'=>$_POST['id']??null
            ]));
        }else $result=stem_learning_change($pdo,$user,$_POST);
        if(isset($result['confirm']))$preview=$result;
        else{
            $message=match($_POST['action']){
                'pause'=>'Preference paused. It will be skipped in future suggestions.',
                'resume'=>'Preference resumed. VP3 can use it for matching suggestions.',
                'forget'=>'Preference forgotten. Your production history is unchanged.',
                'reset'=>'Matching preferences reset. Your recordings and history are unchanged.'
            };
            flash('soundbase',$message);
            header('Location: '.$back, true,303);exit;
        }
    }elseif($_SERVER['REQUEST_METHOD']!=='GET')throw new DomainException('Open My Soundbase again.',405);
    if(!$preview)$library=stem_library_page($pdo,$user,$_GET);
    $moves=$view==='learning'?stem_revision_preferences($pdo,$user):[];
    $listening=stem_soundbase_consent($pdo,(int)$user['id'])['enabled'];
}catch(Throwable $ex){
    $known=$ex instanceof DomainException&&in_array($ex->getCode(),[403,404,405,409,419,422,503],true);
    http_response_code($known?$ex->getCode():503);
    $error=$known?$ex->getMessage():'Soundbase is unavailable. Please try again.';
}
require_once __DIR__.'/includes/stem-learning-view.php';
?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>My Soundbase · VP3 Studio</title>
<link rel="stylesheet" href="<?= e(url('/chat.css?v=82')) ?>">
<link rel="stylesheet" href="<?= e(url('/assets/css/music-soundbase-v1.css?v='.filemtime(__DIR__.'/assets/css/music-soundbase-v1.css'))) ?>">
</head><body>
<div class="chat-app">
<?php
// Keep the shared shell's JSON configuration separate from the private history.
// Only known, data-only assignments receive this response's script nonce.
ob_start();
$mainSidebarUser=$memberHeaderUser=$user;
$mainSidebarActive='music_soundbase';
$memberHeaderSection='Music';
$memberHeaderTitle='My Soundbase';
$memberHeaderSubtitle='Private artist history';
require __DIR__.'/includes/main-sidebar.php';
?>
<div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div>
<main class="chat-main sb-main">
<?php
require __DIR__.'/includes/member-header.php';
$shell=(string)ob_get_clean();
echo preg_replace_callback(
    '~<script( data-chat-notification-drawer-config)?>(window\.VP3_(?:ORB_CONFIG|FOOTER_MEDIA_V1|PHONE_WORKSPACE_V1|PHONE_TEST_MODE_V1|CHAT_SIDEBAR_UNREAD_V1|AGENT_PHONE_SHELL_V1|RECORDINGS_V198_CONFIG|GITHUB_ADMIN_UPDATES_V1|NOTIFICATION_DRAWER))=(\{[^<]*\});(window\.STONEFELLOW_NOTIFICATION_DRAWER=window\.VP3_NOTIFICATION_DRAWER;)?</script>~',
    static function(array $match)use($soundbaseNonce):string{
        if(!is_object(json_decode($match[3])))return $match[0];
        return '<script'.$match[1].' nonce="'.e($soundbaseNonce).'">'.$match[2].'='.$match[3].';'.($match[4]??'').'</script>';
    },$shell
);
?>
<div class="sb-scroll"><div class="sb-page">
<div class="title"><div><span class="kicker">Private artist history</span><h1>My Soundbase</h1></div>
<?php if(!$error): ?><span class="pill">AI Listening · <?= $listening?'On':'Off' ?></span><?php endif; ?></div>
<?php if($error): ?>
<section role="alert"><h2><?= e($error) ?></h2><a href="<?= e($base) ?>">Open My Soundbase</a></section>
<?php elseif($preview): ?>
<section><span class="kicker">Review reset</span><h2><?= e(stem_learning_label($preview['item'])) ?></h2>
<p>This resets <?= $preview['count'] ?> matching <?= $preview['count']===1?'preference':'preferences' ?> across <?= $preview['songs'] ?> <?= $preview['songs']===1?'song':'songs' ?>, including paused choices in this scope. This cannot be undone. It only stops future use of these choices. Your audio, past decisions and receipts stay in VP3.</p>
<form method="post" action="<?= e($back) ?>"><?= csrf_field() ?>
<?php foreach(['id','kind','stamp'] as $field): ?><input type="hidden" name="<?= $field ?>" value="<?= e($_POST[$field]) ?>"><?php endforeach; ?>
<input type="hidden" name="confirm" value="<?= e($preview['confirm']) ?>">
<div class="buttons"><a href="<?= e($back) ?>">Cancel</a><button class="danger" name="action" value="reset">Confirm reset</button></div></form></section>
<?php else: ?>
<p class="intro">Trace your recordings and control which choices shape future suggestions. Learning stays in VP3. Opening this page sends no audio.</p>
<nav aria-label="Soundbase history"><?php foreach($tabs as $key=>$label): ?>
<a <?= $key===$view?'aria-current="page"':'' ?> href="<?= $href(['view'=>$key,'track'=>$key==='learning'?0:$track]) ?>"><?= $label ?></a>
<?php endforeach; ?></nav>
<?php if($notice): ?><p role="status"><?= e($notice) ?></p><?php endif; ?>
<?php if($id||$track||$source): ?><div class="filter">
<span><?= $source?'References influenced by review #'.$source:($id?'Linked record':'One song') ?></span>
<a href="<?= $href(['view'=>$view]) ?>">Show all <?= e(strtolower($tabs[$view])) ?></a></div><?php endif; ?>
<?php if($view==='learning'): ?>
<h2>What guides your suggestions</h2>
<p>VP3 uses your latest eligible reference vote for each sound and concern. Correction patterns summarize your last 512 decisions across songs. A suggestion can use up to 12 matching choices. Only active preferences appear here.</p>
<?php if($moves): ?>
<h3>Passage revisions</h3>
<p>For a matching move in the same song, Studio suggests the latest active amount on that stem. Pause or forget a move to stop using it.</p>
<?php foreach($moves as $move): ?>
<section><span class="kicker"><?= (int)$move['learning']===1?'Active':'Paused' ?><?= isset($move['mix_version'])?' · Mix version '.e(substr($move['mix_version'],0,8)):'' ?> · Edit <?= e(substr($move['edit_id'],0,8)) ?></span>
<h3><?= e($move['title']) ?> · <?= e(stem_library_time((int)$move['start'])) ?></h3>
<p>Stem #<?= (int)$move['stem_id'] ?> · <?= e($move['control']==='volume'?sprintf('%+.1f dB',$move['amount']/10):sprintf('%+d%% pan',$move['amount'])) ?> · This song only</p>
<form method="post" action="<?= e($back) ?>"><?= csrf_field() ?>
<input type="hidden" name="kind" value="revision">
<input type="hidden" name="id" value="<?= e($move['edit_id']) ?>">
<input type="hidden" name="version" value="<?= (int)$move['version'] ?>">
<input type="hidden" name="revision" value="<?= e($move['media_revision']) ?>">
<input type="hidden" name="song" value="<?= (int)$move['track_id'] ?>">
<div class="buttons">
<?php if((int)$move['learning']===1): ?><button name="action" value="pause">Pause learning</button>
<?php else: ?><button name="action" value="resume">Resume learning</button><?php endif; ?>
<button name="action" class="danger" value="forget">Forget preference</button>
</div></form></section>
<?php endforeach;endif; ?>
<?php if(!$library['items']&&!$moves): ?><section><h3>No active preferences</h3><p>Choose a learning scope when saving a correction, or vote on a WAV in Studio. You can resume paused preferences in Corrections or Reference WAVs.</p></section><?php endif; ?>
<?php foreach($library['items'] as $pattern)stem_learning_pattern($pattern,$href); ?>
<?php else: ?>
<?php if(!$library['items']): ?>
<section><h2><?= $source?'No references used this feedback.':'No matching records yet.' ?></h2>
<p><?= $view==='decisions'?'Save a comparison in the Stem Editor to see its influence here.':
    ($view==='inspections'?'Choose Inspect song, then Save report in the Stem Editor.':'Only passages you choose to send from Studio appear here. Local inspections stay separate.') ?></p></section>
<?php endif; ?>
<?php foreach($library['items'] as $row): $song=(int)$row['track_id']; ?>
<article>
<div class="meta"><span class="kicker"><?= e(stem_library_heading($view,$row)) ?></span><time><?= e(stem_library_date($row['created_at'])) ?></time></div>
<h2><?= e((string)($row['title']?:'Untitled song')) ?></h2>
<?php if($view==='decisions')stem_learning_decision($row,$library['parents'],$href);
elseif($view==='inspections')stem_learning_inspection($row,$href);
else stem_learning_passage($row,$library['parents'],$href); ?>
<?php if(($view==='decisions'||isset($row['asset_id']))&&stem_learning_group($row))stem_learning_controls($row,$back); ?>
<footer><a href="<?= e(url('/admin/stems.php?track='.$song)) ?>">Open Studio →</a>
<?php if(!$track): ?><a href="<?= $href(['view'=>$view,'track'=>$song]) ?>">Only this song</a><?php endif; ?></footer>
</article>
<?php endforeach; ?>
<div class="pages"><?php if($page>1): ?><a href="<?= $href($nav+['page'=>$page-1]) ?>">← Newer</a><?php endif; ?>
<?php if($page>1||$library['more']): ?><span>Page <?= $page ?></span><?php endif; ?>
<?php if($library['more']): ?><a href="<?= $href($nav+['page'=>$page+1]) ?>">Older →</a><?php endif; ?></div>
<?php endif; ?>
<?php endif; ?>
</div></div></main></div></body></html>
