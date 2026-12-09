<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/contact-card-events.php';
require_once __DIR__.'/includes/phone-agent-workspace-v1.php';
require_permission('account.access');
header('Cache-Control: private, no-store');
$db=db();
$user=vp3_phone_agent_workspace_owner_v1($db,current_user());
$owner=(int)$user['id'];
$event=(int)($_GET['event']??0);
$recent=($_GET['recent']??'')==='1';
if($recent){$event=null;$name='Recent card scans';}
else{
    $q=$db->prepare('SELECT name FROM vp3_card_events WHERE owner_id=? AND id=?');
    $q->execute([$owner,$event]);$name=$q->fetchColumn();
    if($name===false){http_response_code(404);exit('Event unavailable.');}
}
$page=vp3_card_event_encounters($db,$owner,$event,(int)($_GET['before']??0));
?><!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=e($name)?> · Event meetings</title><link rel="stylesheet" href="<?=e(url('/companion-tools.css'))?>">
<main><nav><a href="companion-tools.php?mode=scan">Card scanner</a> · <a href="contacts.php">Contacts</a></nav>
<h1><?=e($name)?></h1><?php if(!$page['rows']):?><p>No meetings on this page.</p><?php endif;?>
<?php foreach($page['rows'] as $row):?><article><h2><?=e($row['name'])?></h2>
<?php if($recent && $row['event_name']):?><p><?=e($row['event_name'])?></p><?php endif;?><time><?=e(gmdate('M j, Y · H:i',(int)$row['created_epoch']))?> UTC</time>
<?php foreach($row['notes'] as $note):?><p><?=nl2br(e($note))?></p><?php endforeach;?>
<p><a href="contacts.php?edit_cloud=<?=(int)$row['contact_id']?>&amp;event_scan=<?=(int)$row['id']?>">Open card from this meeting</a> · <a href="contact-email-followup.php?contact=<?=(int)$row['contact_id']?>&amp;scan=<?=(int)$row['id']?>">Follow up</a></p></article><?php endforeach;?>
<?php if($page['before']):?><a href="?<?=$recent?'recent=1':'event='.$event?>&amp;before=<?=$page['before']?>">Earlier meetings</a><?php endif;?></main></html>
