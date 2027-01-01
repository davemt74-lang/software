<?php
declare(strict_types=1);
if(!isset($user,$fb33Row,$provider)&&!isset($fb33Message))return;
if($provider!=='fourbag'||!vp3_fb33_private($user))return;
$fbState=$fb33Row['link_state']??'off';
?>
<?php if($fb33Message!==''): ?>
<p class="connections-notice" role="status"><?=e($fb33Message)?></p>
<?php endif; ?>
<?php if($fbState==='off'): ?>
<p class="connections-muted">On a private device, choose your player in Fourbag Connect and select Connect with VP3. Authorize the permissions you want in the VP3 window. You can link one player to this VP3 account at a time.</p>
<?php if($fbState==='off'): ?><a class="connections-button" href="<?=e(vp3_fb33_origin().'/connect.php#agent')?>" target="_blank" rel="noopener noreferrer">Open Fourbag</a><?php endif; ?>
<?php elseif($fbState==='removing'): ?>
<p class="connections-muted">Access is suspended. Retry disconnect or remove the link directly in Fourbag.</p>
<?php elseif($fbState==='paused'): ?>
<p class="connections-muted">Fourbag requests are paused. Resume to check your player’s current permissions.</p>
<?php else: ?>
<p class="connections-muted">With Connected Sites enabled, ask “Fourbag stats” or “Fourbag help” in your private Agent Chat. Control access and approve requests in Fourbag. The commands you type stay in VP3 Chat. For sensitive messages use Fourbag directly.</p>
<?php endif; ?>
<?php if($fbState!=='off'): ?>
<form method="post"  class="connections-actions" autocomplete="off" action="<?=e(url('/connections.php?app=fourbag#connections-app-fourbag'))?>">
    <?=csrf_field()?>
    <input type="hidden" name="action" value="fourbag_connection">
    <input type="hidden" name="fourbag_owner" value="<?=(int)$user['id']?>">
    <input type="hidden" name="fourbag_ref" value="<?=e($fb33Row['link_ref']??'')?>">
    <?php if($fbState!=='off'): ?>
      <?php if($fbState!=='removing'): ?>
        <button class="connections-button" name="choice" value="<?=$fbState==='paused'?'resume':'verify'?>"><?=$fbState==='paused'?'Resume agent':'Check connection'?></button>
      <?php endif; ?>
      <?php if($fbState==='linked'): ?>
        <button class="connections-button" name="choice" value="chat"><?=vp3_main_feed_v1($pdo,(int)$user['id'],false)?'Open private Main Feed':'+ Start private chat'?></button>
        <button class="connections-button connections-secondary" name="choice" value="pause">Pause agent</button>
      <?php endif; ?>
      <button class="connections-button connections-secondary" name="choice" value="disconnect"><?=$fbState==='removing'?'Retry disconnect':'Disconnect'?></button>
    <?php endif; ?>
    <a class="connections-button connections-secondary" href="<?=e(vp3_fb33_origin().'/connect.php#agent')?>" target="_blank" rel="noopener noreferrer">Open Fourbag</a>
</form>
<?php endif; ?>
