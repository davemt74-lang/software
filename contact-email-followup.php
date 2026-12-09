<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/agent-chat-runtime-v2160.php';
require_once __DIR__.'/includes/contact-email-followup.php';
require_once __DIR__.'/includes/phone-agent-workspace-v1.php';
require_permission('account.access');
require_permission('chat.access');
header('Cache-Control: private, no-store');
header('Referrer-Policy: same-origin');
$db=db();
$contact=(int)($_GET['contact']??0);
$requested=isset($_GET['scan'])?(int)$_GET['scan']:null;
$before=max(0,(int)($_GET['before']??0));
$edit=($_GET['edit']??'')==='1';
$error='';$draft=$link=$source=$priority=null;$history=[];$older=0;
try{
    $user=vp3_phone_agent_workspace_owner_v1($db,current_user());
    $owner=(int)$user['id'];$csrf=csrf_token();
    $key=$_SESSION['agent_connection_email_review_v1']??=bin2hex(random_bytes(32));
    $source=vp3_contact_followup_source($db,$owner,$contact,$requested);
    $scan=$source['scan'];
    $url='contact-email-followup.php?contact='.$contact.'&scan='.$scan;
    $link=vp3_contact_followup_link($db,$owner,$contact,$scan);
    $priority=vp3_contact_followup_priority($db,$user,(string)$source['person']['email']);
    $q=$db->prepare('SELECT s.id,s.created_epoch,v.name FROM vp3_contact_cards s LEFT JOIN vp3_event_card_scans e ON e.scan_id=s.id
        LEFT JOIN vp3_card_events v ON v.id=e.event_id AND v.owner_id=s.owner_id WHERE s.owner_id=? AND s.contact_id=?'.($before?' AND s.id<?':'').' ORDER BY s.id DESC LIMIT 16');
    $q->execute($before?[$owner,$contact,$before]:[$owner,$contact]);$history=$q->fetchAll(PDO::FETCH_ASSOC);
    if(count($history)>15){array_pop($history);$older=(int)end($history)['id'];}
    if($link)$draft=vp3_contact_followup_draft($db,$user,$link,['action'=>'review'],$key);
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
        if(!is_string($_POST['csrf']??null)||!hash_equals($csrf,$_POST['csrf'])||(int)($_POST['owner']??0)!==$owner || $requested===null)throw new DomainException('Refresh this page before continuing.',419);
        $action=$_POST['action']??'';
        if(in_array($action,['priority_add','priority_remove'],true))vp3_contact_followup_set_priority($db,$user,$contact,$_POST);
        elseif($action==='create'){
            $link=vp3_contact_followup_create($db,$user,$contact,$scan,(string)($_POST['kind']??''),$key);
            $edit=true;
        }elseif($link && $draft && in_array($action,['save','send'],true)){
            if(($draft['id']??'')!==($_POST['draft_id']??''))throw new DomainException('Reload the original draft.',409);
            $input=['review_token'=>$_POST['review_token']??''];
            if($action==='save'){
                $input+=['action'=>'compose_save','to'=>$_POST['to']??'','subject'=>$_POST['subject']??'','body'=>$_POST['body']??'',
                    'attachment_ids'=>array_column($draft['attachments']??[],'asset_id')];
            }else{
                $input+=['action'=>'confirm','confirmed'=>true,'watch_replies'=>false];
            }
            vp3_contact_followup_draft($db,$user,$link,$input,$key);
            $edit=false;
        }else throw new DomainException('Choose an available contact action.',422);
        header('Location: '.$url.($edit?'&edit=1':''),true,303);exit;
    }
}catch(Throwable $ex){
    $code=(int)$ex->getCode();
    if($ex instanceof PDOException || !in_array($code,[400,401,403,404,409,419,422,429,502,503],true)){
        $code=503;$error='Contact email is unavailable. Check Database Upgrade.';
    }else $error=$ex->getMessage();
    http_response_code($code);
    if(in_array($code,[401,403,404],true)){$source=$draft=$priority=null;}
}
function follow_hidden(string $name,string $value):string{return '<input type="hidden" name="'.e($name).'" value="'.e($value).'">';}
$tokens=isset($csrf,$owner)?follow_hidden('csrf',$csrf).follow_hidden('owner',(string)$owner):'';
?><!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Follow up · VP3</title>
<link rel="stylesheet" href="companion-tools.css"><main id="contact-follow-up" <?php if($draft && $draft['status']!=='sent'):?>data-watch="<?=e(json_encode(['owner'=>$owner,'csrf'=>$csrf,'contact_id'=>$contact,'scan_id'=>$scan,'status'=>$draft['status'],'revision'=>$draft['edit_revision']],JSON_THROW_ON_ERROR))?>"<?php endif;?>>
<nav><a href="contacts.php?edit_cloud=<?=$contact?>">Contacts</a><?php if($source && $scan):?> · <a href="contacts.php?edit_cloud=<?=$contact?>&amp;event_scan=<?=$scan?>">Open scanned card</a><?php endif;?></nav>
<h1>Follow up<?= $source?' with '.e($source['person']['name']):'' ?></h1>
<?php if($error):?><p role="alert"><?=e($error)?></p><?php endif;?>
<?php if($source && isset($url)):?>
<?php if($m=$source['meeting']):?><section><h2><?=e($m['event']?:'Card scan')?></h2><time><?=e(gmdate('M j, Y · H:i',(int)$m['created_epoch']))?> UTC</time>
<?php foreach($source['notes'] as $note):?><p class="follow-note"><?=e($note)?></p><?php endforeach;?>
<?php if(!$source['notes']):?><p>No note saved for this meeting.</p><?php endif;?></section><?php endif;?>
<?php if($history):?><details <?=$before?'open':''?>><summary>Choose a meeting</summary><ul><?php foreach($history as $row):?><li><a href="?contact=<?=$contact?>&amp;scan=<?=(int)$row['id']?>"><?=e($row['name']?:'Card scan')?> · <?=e(gmdate('M j, Y H:i:s',(int)$row['created_epoch']))?> UTC · #<?=(int)$row['id']?></a></li><?php endforeach;?></ul>
<?php if($older):?><a href="<?=e($url.'&before='.$older)?>">Earlier scans</a><?php endif;?> <a href="?contact=<?=$contact?>&amp;scan=0">Contact only</a></details><?php endif;?>
<section><h2><?= $link?($link['kind']==='introduction'?'Introduction email':'Meeting follow-up email'):'Write an email' ?></h2>
<?php if(!$link):?>
<p><?= ($m['email']??'')!==''?'Address from this card':'Current contact email' ?> · <?=e($source['recipient']?:'Enter a recipient in the draft')?></p>
<form method="post" action="<?=e($url)?>"><?=$tokens?><?=follow_hidden('action','create')?><div class="actions"><button name="kind" value="introduction">Introduction</button><button name="kind" value="followup">Meeting follow-up</button></div></form>
<?php elseif($draft):?>
<?php if($draft['status']==='sent'):?><p role="status"><strong>Sent</strong><?=!empty($draft['sent_at'])?' · '.e(gmdate('M j, Y H:i:s',$draft['sent_at'])).' UTC':''?></p><?php endif;?>
<?php if($edit && $draft['can_edit']):?><form method="post" action="<?=e($url.'&edit=1')?>" data-email-edit><?=$tokens?><?=follow_hidden('action','save').follow_hidden('draft_id',$draft['id']).follow_hidden('review_token',$draft['review_token'])?>
<label>To<input type="email" name="to" maxlength="254" value="<?=e($draft['to'])?>"></label><label>Subject<input name="subject" maxlength="200" value="<?=e($draft['subject'])?>"></label>
<label for="follow-body">Message</label><textarea id="follow-body" name="body" rows="9" maxlength="6000"><?=e($draft['body'])?></textarea><?php if($source['notes']):?><button type="button" id="insert-note">Insert meeting note into email</button><?php endif;?> <button>Save and review</button></form>
<?php else:?><p>From <?=e($draft['from'])?><br>To <?=e($draft['to']?:'No recipient')?></p><strong><?=e($draft['subject'])?></strong><p class="follow-note"><?=e($draft['body'])?></p>
<?php if(!empty($draft['attachments'])):?><p>Attachments · <?=e(implode(', ',array_column($draft['attachments'],'name')))?></p><?php endif;?>
<?php if($draft['can_edit']):?><a href="<?=e($url.'&edit=1')?>">Continue draft</a><?php endif;?>
<?php if($draft['can_send'] || ($draft['status']==='sending' && !empty($draft['review_token']))):?><form method="post" action="<?=e($url)?>"><?=$tokens?><?=follow_hidden('action','send').follow_hidden('draft_id',$draft['id']).follow_hidden('review_token',$draft['review_token'])?><button><?=$draft['status']==='sending'?'Check send status':'Send email'?></button></form>
<?php elseif($draft['status']!=='sent' && !$draft['can_edit']):?><p><?=e($draft['connection_changed']??false?'Check your Gmail connection.':'Draft status · '.$draft['status'])?></p><?php endif;?>
<?php endif;endif;?></section>
<?php if($priority):?><section><h2>High-priority email list</h2><p><?=e($source['person']['email']?:'Add an email address in Contacts.')?></p>
<?php if($priority['available']):?><form method="post" data-priority-form action="<?=e($url)?>"><?=$tokens?><?=follow_hidden('address',(string)$source['person']['email']).follow_hidden('binding',$priority['binding'])?>
<?php if($priority['listed']):?><p>On the high-priority email list.</p><button name="action" value="priority_remove">Remove from high-priority list</button><?php else:?><button name="action" value="priority_add">Add to high-priority list</button><?php endif;?></form>
<?php if(!$priority['active']):?><p>Turn on Inbox Review in Connections to review incoming matches.</p><?php endif;elseif($source['person']['email']):?><p>Connect Gmail with read access to manage priority senders.</p><?php endif;?></section><?php endif;?>
<a href="connections.php">Gmail connections and Inbox Review</a>
<?php endif;?></main><script>
(()=>{let dirty=false;const edit=document.querySelector('[data-email-edit]');edit?.addEventListener('input',()=>dirty=true);
document.getElementById('insert-note')?.addEventListener('click',()=>{
  const body=edit.elements.body,notes=[...document.querySelectorAll('section:first-of-type .follow-note')].map(n=>n.textContent).join('\n\n');
  const end=body.value.lastIndexOf('\n\nBest,');body.setRangeText('\n\n'+notes,end<0?body.value.length:end,end<0?body.value.length:end,'end');
  dirty=true;body.focus();
});
document.addEventListener('visibilitychange',()=>{if(!document.hidden&&!dirty)location.reload();});
document.querySelector('[data-priority-form]')?.addEventListener('submit',async ev=>{
  if(!dirty)return;
  ev.preventDefault();
  const form=ev.currentTarget,button=ev.submitter;
  if(!button||button.disabled)return;
  const payload=new FormData(form);payload.set(button.name,button.value);button.disabled=true;
  let message=form.querySelector('[role=status]');
  if(!message){message=document.createElement('p');message.setAttribute('role','status');form.append(message);}
  try{
    const res=await fetch(form.action,{method:'POST',body:payload});
    const doc=new DOMParser().parseFromString(await res.text(),'text/html'),next=doc.querySelector('[data-priority-form]');
    if(!res.ok||!next)throw Error(doc.querySelector('[role=alert]')?.textContent||'Could not update priority. Refresh after saving your draft.');
    const updated=next.querySelector('button');button.value=updated.value;button.textContent=updated.textContent;
    message.textContent=updated.value==='priority_remove'?'Added to high-priority email.':'Removed from high-priority email.';
  }catch(e){message.textContent=e.message;}finally{button.disabled=false;}
});
const packet=document.getElementById('contact-follow-up').dataset.watch;
if(packet){
  const watch=JSON.parse(packet);let checking=false;
  async function refresh(){
    if(document.hidden||dirty||checking)return;
    checking=true;
    try{
      const res=await fetch('api/companion-tools-v1.php',{method:'POST',cache:'no-store',headers:{'Content-Type':'application/json'},
        body:JSON.stringify({action:'contact_draft_status',owner:watch.owner,csrf:watch.csrf,contact_id:watch.contact_id,scan_id:watch.scan_id})});
      if(!res.ok){if(!dirty && [401,403,419].includes(res.status))location.reload();return;}
      const result=await res.json();if(!dirty && (result.status!==watch.status || result.revision!==watch.revision))location.reload();
    }catch{}finally{checking=false;}
  }
  window.addEventListener('focus',refresh);setInterval(refresh,15000);
}
window.addEventListener('pageshow',event=>{if(event.persisted&&!dirty)location.reload();});})();
</script></html>
