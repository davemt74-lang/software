<?php
declare(strict_types=1);

$mainSidebarUser = $mainSidebarUser ?? $workspaceSidebarUser ?? current_user();
$mainSidebarActive = trim((string)($mainSidebarActive ?? $workspaceSidebarActive ?? ''));
if ($mainSidebarActive === '' && function_exists('member_navigation_active_key')) {
    $mainSidebarActive = member_navigation_active_key();
}
$mainSidebarUseNewChatButton = !empty($mainSidebarUseNewChatButton);
$mainSidebarHistoryRows = isset($mainSidebarHistoryRows) && is_array($mainSidebarHistoryRows) ? $mainSidebarHistoryRows : [];
$mainSidebarMenuLinks = $mainSidebarUser ? member_navigation_menu_links($mainSidebarUser) : [];
// HomeServer data is accessible outside the sidebar.
$mainSidebarMenuLinks = array_filter($mainSidebarMenuLinks, static fn(array $link): bool => $link['key'] !== 'workspace_data');
$mainSidebarScript = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
$mainSidebarIsChat = $mainSidebarActive === 'chat' || $mainSidebarScript === 'chat.php';
$mainSidebarCanChat = $mainSidebarUser && has_permission('chat.access', $mainSidebarUser);
$mainSidebarCodingCanvas = $mainSidebarIsChat && $mainSidebarCanChat && personal_knowledge_available($mainSidebarUser);
$mainSidebarCurrentSection = function_exists('member_navigation_section_label') ? member_navigation_section_label($mainSidebarActive) : 'Workspace';

$mainSidebarPrimaryOrder = ['home','chat','profile_agent','messages','contacts','connections','knowledge','media_library','canvases','transcriptions','calendar','scheduling','profile_commerce','campaigns','advertising','rewards','team'];
$mainSidebarPrimaryKeys = array_fill_keys($mainSidebarPrimaryOrder, true);
$mainSidebarPrimaryKeys['hosting']=true;
$mainSidebarPrimaryKeys['apps']=true;
$mainSidebarPrimaryKeys['specialist_training']=true;
$mainSidebarPrimaryLabels = [
    'home'=>'Home',
    'chat'=>'Agent Chat',
    'profile_agent'=>'Profile Agent',
    'messages'=>'Messages',
    'contacts'=>'Contacts',
    'connections'=>'Connections',
    'knowledge'=>'Knowledge',
    'media_library'=>'Media Library',
    'productions'=>'Productions',
    'phone_tracking'=>'Phone Tracking',
    'canvases'=>'Canvases',
    'hardware_builds'=>'Hardware Builds',
    'hardware_store'=>'VP3 Store',
    'transcriptions'=>'Transcriptions',
    'calendar'=>'Calendar',
    'scheduling'=>'Scheduling',
    'profile_commerce'=>'Products',
    'hosting'=>'Hosting & Subdomains',
    'apps'=>'Apps',
    'specialist_training'=>'Specialist Training',
    'campaigns'=>'Campaigns',
    'advertising'=>'Advertising',
    'rewards'=>'Rewards',
    'team'=>'Team',
];
$mainSidebarPrimaryIcons = [
    'home'=>'⌂',
    'chat'=>'✦',
    'profile_agent'=>'◉',
    'messages'=>'✉',
    'contacts'=>'●',
    'connections'=>'⇄',
    'knowledge'=>'◇',
    'media_library'=>'▧',
    'productions'=>'▤',
    'phone_tracking'=>'⌖',
    'canvases'=>'▣',
    'hardware_builds'=>'◈',
    'hardware_store'=>'▦',
    'transcriptions'=>'▤',
    'calendar'=>'▣',
    'scheduling'=>'◷',
    'profile_commerce'=>'▦',
    'hosting'=>'⌁',
    'apps'=>'▦',
    'specialist_training'=>'▤',
    'campaigns'=>'◆',
    'advertising'=>'◉',
    'rewards'=>'◇',
    'team'=>'◎',
];
$mainSidebarPrimarySections = [
    'home'=>'Agent',
    'chat'=>'Agent',
    'profile_agent'=>'Agent',
    'messages'=>'Workspace',
    'contacts'=>'Workspace',
    'connections'=>'Workspace',
    'knowledge'=>'Workspace',
    'media_library'=>'Workspace',
    'productions'=>'Workspace',
    'phone_tracking'=>'Workspace',
    'canvases'=>'Workspace',
    'hardware_builds'=>'Workspace',
    'hardware_store'=>'Workspace',
    'transcriptions'=>'Workspace',
    'calendar'=>'Plan & Sell',
    'scheduling'=>'Plan & Sell',
    'profile_commerce'=>'Plan & Sell',
    'hosting'=>'Build & Host',
    'apps'=>'Build & Host',
    'specialist_training'=>'Build & Host',
    'campaigns'=>'Plan & Sell',
    'advertising'=>'Plan & Sell',
    'rewards'=>'Plan & Sell',
    'team'=>'Team',
];
$mainSidebarLinkIndex = [];
foreach ($mainSidebarMenuLinks as $link) {
    $key = (string)($link['key'] ?? '');
    if ($key !== '') $mainSidebarLinkIndex[$key] = $link;
}
if (isset($mainSidebarLinkIndex['phone_tracking'])) {
    $afterConnections = array_search('connections', $mainSidebarPrimaryOrder, true) + 1;
    array_splice($mainSidebarPrimaryOrder, $afterConnections, 0, ['phone_tracking']);
    $mainSidebarPrimaryKeys['phone_tracking'] = true;
}
if(isset($mainSidebarLinkIndex['hardware_builds'])){
    $afterCanvases=array_search('canvases',$mainSidebarPrimaryOrder,true)+1;
    array_splice($mainSidebarPrimaryOrder,$afterCanvases,0,['hardware_builds']);
    $mainSidebarPrimaryKeys['hardware_builds']=true;
}
if(isset($mainSidebarLinkIndex['hardware_store'])){
    $afterHardware=array_search(isset($mainSidebarLinkIndex['hardware_builds'])?'hardware_builds':'canvases',$mainSidebarPrimaryOrder,true)+1;
    array_splice($mainSidebarPrimaryOrder,$afterHardware,0,['hardware_store']);
    $mainSidebarPrimaryKeys['hardware_store']=true;
}
if(isset($mainSidebarLinkIndex['productions'])){
    array_splice($mainSidebarPrimaryOrder,array_search('canvases',$mainSidebarPrimaryOrder,true)+1,0,['productions']);
    $mainSidebarPrimaryKeys['productions']=true;
}
if ($mainSidebarActive === 'phone_tracking' && isset($phoneChatUrl, $mainSidebarLinkIndex['chat'])) {
    $mainSidebarLinkIndex['chat']['url'] = $phoneChatUrl;
}
if ($mainSidebarIsChat && isset($mainSidebarLinkIndex['hardware_builds'])) {
    $hardwareAgent=$_GET['agent']??null;
    if(is_string($hardwareAgent)&&preg_match('/\A(?:system|[1-9][0-9]{0,18})\z/iD',$hardwareAgent)===1){
        $mainSidebarLinkIndex['hardware_builds']['url']=url('/chat.php?hardware_builds=1&agent='.rawurlencode(strtolower($hardwareAgent)));
    }
}
if ($mainSidebarIsChat && isset($mainSidebarLinkIndex['hardware_store'])) {
    $hardwareStoreAgent=$_GET['agent']??null;
    if(is_string($hardwareStoreAgent)&&preg_match('/\A(?:system|[1-9][0-9]{0,18})\z/iD',$hardwareStoreAgent)===1){
        $mainSidebarLinkIndex['hardware_store']['url']=url('/chat.php?hardware_store=1&agent='.rawurlencode(strtolower($hardwareStoreAgent)));
    }
}
if(isset($mainSidebarLinkIndex['music_workspace'])){
    $musicLinks=[
        'music_workspace'=>['Music Workspace','/music-workspace.php','♫'],
        'music_library'=>['Music Library','/music-library.php','♪'],
        'music_soundbase'=>['My Soundbase','/my-soundbase.php','≋'],
        'music_releases'=>['Releases','/music-releases.php','◈'],
        'vp3_builder'=>['VP3 Builder','/vp3-builder.php','◉'],
        'music_player'=>['Music Player','/player.php','▶'],
        'vp3_player'=>['Open .vp3','/vp3-player.php','♫'],
    ];
    foreach($musicLinks as $key=>[$label,$path,$icon]){
        if($key==='vp3_builder'){
            if(!isset($mainSidebarLinkIndex[$key]))continue;
        }else{
            $mainSidebarLinkIndex[$key]=['key'=>$key,'label'=>$label,'url'=>url($path),'group'=>'creator'];
        }
        // A direct Builder link may select a different authorized studio than
        // the active session. Preserve that context only after the menu gate.
        if($mainSidebarActive==='vp3_builder' && ($mainSidebarBuilderWorkspaceId??0)>0
            && in_array($key,['vp3_builder','music_workspace','music_library','music_releases'],true)){
            $mainSidebarLinkIndex[$key]['url']=url($path.'?workspace='.(int)$mainSidebarBuilderWorkspaceId);
        }
        $mainSidebarPrimaryOrder[]=$key;$mainSidebarPrimaryKeys[$key]=true;
        $mainSidebarPrimaryLabels[$key]=$label;$mainSidebarPrimaryIcons[$key]=$icon;$mainSidebarPrimarySections[$key]='Music';
    }
}
$mainSidebarPrimaryLinks = [];
foreach ($mainSidebarPrimaryOrder as $key) {
    if (isset($mainSidebarLinkIndex[$key])) $mainSidebarPrimaryLinks[] = $mainSidebarLinkIndex[$key];
}
if (isset($mainSidebarLinkIndex['hosting'])) $mainSidebarPrimaryLinks[] = $mainSidebarLinkIndex['hosting'];
if (isset($mainSidebarLinkIndex['apps'])) $mainSidebarPrimaryLinks[] = $mainSidebarLinkIndex['apps'];
if (isset($mainSidebarLinkIndex['specialist_training'])) $mainSidebarPrimaryLinks[] = $mainSidebarLinkIndex['specialist_training'];
$mainSidebarFooterLinks = array_values(array_filter(
    $mainSidebarMenuLinks,
    static fn(array $link): bool => !isset($mainSidebarPrimaryKeys[(string)($link['key'] ?? '')])
));
// Campaigns and Rewards are intentionally available in both Plan & Sell and
// the bottom user menu. The personal Reward Wallet is not a sidebar destination.
foreach (array_reverse(['campaigns','rewards']) as $dualKey) {
    if (!isset($mainSidebarLinkIndex[$dualKey])) continue;
    $dualFooterLink=$mainSidebarLinkIndex[$dualKey];
    $dualFooterLink['group']='agent';
    array_unshift($mainSidebarFooterLinks,$dualFooterLink);
}
$mainSidebarRoleSummary = $mainSidebarUser ? implode(' · ', user_role_labels($mainSidebarUser)) : '';
$mainSidebarRenderAgentVoiceAssets = empty($GLOBALS['VP3_MEMBER_AGENT_VOICE_MENU_ASSETS_RENDERED']);
if ($mainSidebarRenderAgentVoiceAssets) $GLOBALS['VP3_MEMBER_AGENT_VOICE_MENU_ASSETS_RENDERED'] = true;
$mainSidebarAgentVoiceMenuBuild = 'agent-voice-menu-v244-20260922-voice-v1352-phone-ph2';
if ($mainSidebarRenderAgentVoiceAssets) $mainSidebarAgentVoiceMenuBuild .= '-'.substr(hash('sha256',
    hash_file('sha256',dirname(__DIR__).'/member-agent-voice-menu.css')
    .hash_file('sha256',dirname(__DIR__).'/member-agent-voice-menu.js')),0,12);
?>
<link rel="stylesheet" data-workspace-header-ui href="<?= e(url('/chat-header-ui.css?v=white-tech-20260904')) ?>">
<link rel="stylesheet" href="<?= e(url('/site-branding.css?v=1')) ?>">
<link rel="stylesheet" href="<?= e(url('/homeserver-vp3.css?v=r7-health-2')) ?>">
<link rel="stylesheet" href="<?= e(url('/agent-policy-v035.css?v=agent-policy-v035-20260909')) ?>">
<link rel="stylesheet" href="<?= e(url('/agent-ui-v034.css?v=compact-sidebar-20261110')) ?>">
<link rel="stylesheet" href="<?= e(url('/coding-canvas-sidebar-v1.css?v='.substr(hash_file('sha256', __DIR__.'/../coding-canvas-sidebar-v1.css'), 0, 12))) ?>">
<?php if ($mainSidebarCodingCanvas): ?>
<link rel="stylesheet" href="<?= e(url('/chat-coding-canvas-v1.css?v='.substr(hash_file('sha256', __DIR__.'/../chat-coding-canvas-v1.css'), 0, 12))) ?>">
<?php endif; ?>
<?php if ($mainSidebarIsChat): ?><script defer src="<?= e(url('/phone-tracking-nav-v1.js?v=1')) ?>"></script><link rel="stylesheet" data-chat-rail-controls-v132 href="<?= e(url('/chat-rail-controls-v132.css?v=20260911-1')) ?>"><?php endif; ?>
<link rel="stylesheet" href="<?= e(url('/profile-commerce-products-shell-v1310.css?v=1310')) ?>">
<?php if ($mainSidebarRenderAgentVoiceAssets): ?><link rel="stylesheet" data-member-agent-voice-menu href="<?= e(url('/member-agent-voice-menu.css?v=' . $mainSidebarAgentVoiceMenuBuild)) ?>"><?php endif; ?>
<aside
  class="chat-sidebar workspace-main-sidebar"
  id="chatSidebar"
  data-shell-active="<?= e($mainSidebarActive) ?>"
  data-shell-section="<?= e($mainSidebarCurrentSection) ?>"
  data-runtime-url="<?= e(url('/api/agent-runtime-status-v034.php')) ?>"
  data-rename-url="<?= e(url('/api/chat-conversation-rename-v034.php')) ?>"
  data-agent-endpoint="<?= e(url('/api/user-agent-system-v236.php')) ?>"
  data-voice-endpoint="<?= e(url('/api/studio-voice-profile.php')) ?>"
  data-chat-settings-endpoint="<?= e(url('/api/chat-settings-v237.php')) ?>"
  data-voice-profile-url="<?= e(url('/voice-profile.php')) ?>"
  data-profile-agent-url="<?= e(url('/profile-agent.php')) ?>"
  data-account-agents-url="<?= e(url('/account.php#agents-data')) ?>"
  data-csrf="<?= e(csrf_token()) ?>"
>
  <div class="chat-sidebar-top">
    <a class="chat-brand" href="<?= e(url('/home.php')) ?>" aria-label="VP3 Home">VP3</a>
    <?php if ($mainSidebarIsChat && $mainSidebarCanChat): ?>
      <div class="vp3-chat-mobile-tabs" role="tablist" aria-label="Chat menu" hidden>
        <button id="chatMobileHomeTab" type="button" role="tab" data-chat-mobile-tab="home" aria-label="Home menu" title="Home menu" aria-selected="true" aria-controls="chatMobileHomePanel">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7H9v7H4a1 1 0 0 1-1-1z"/></svg>
        </button>
        <button id="chatMobileSpecialistsTab" type="button" role="tab" data-chat-mobile-tab="specialists" aria-label="Specialists" title="Specialists" aria-selected="false" aria-controls="chatMobileSpecialistsPanel" tabindex="-1">
          <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="7" width="16" height="13" rx="3"/><path d="M12 7V3m-2 0h4M1 12v3m22-3v3M9 12h.01M15 12h.01M9 16h6"/></svg>
        </button>
      </div>
    <?php endif; ?>
    <div class="vp3-homeserver-head-actions">
      <button class="vp3-homeserver-status" id="vp3HomeServerStatus" type="button" data-state="checking" data-wait-for-chat="<?= $mainSidebarIsChat ? '1' : '0' ?>" data-status-url="<?= e(url('/api/homeserver-status.php')) ?>" data-health-url="<?= e(url('/api/homeserver-health-r7.php')) ?>" data-health-owner="<?= (int)($mainSidebarUser['id'] ?? 0) ?>" data-csrf="<?= e(csrf_token()) ?>" aria-haspopup="dialog" aria-controls="vp3HomeServerModal" title="HomeServer status">
        <span class="vp3-homeserver-dot" aria-hidden="true"></span><span class="vp3-homeserver-status-label">HomeServer</span>
      </button>
      <button class="chat-icon-button mobile-only" id="closeChatSidebar" type="button" aria-label="Close menu">×</button>
    </div>
  </div>

  <div class="chat-sidebar-sections"<?= $mainSidebarIsChat && $mainSidebarCanChat ? ' id="chatMobileHomePanel"' : '' ?>>
    <section class="chat-sidebar-nav-section" aria-label="VP3 workspace navigation">
      <nav class="chat-sidebar-nav agent-primary-nav" data-agent-primary-nav>
        <?php $lastPrimarySection=''; foreach ($mainSidebarPrimaryLinks as $link):
          $key=(string)($link['key']??'');
          $section=(string)($mainSidebarPrimarySections[$key]??'Workspace');
          $isActive=$mainSidebarActive===$key;
        ?>
          <?php if ($section !== $lastPrimarySection): ?><div class="agent-nav-group-label"><?= e($section) ?></div><?php endif; ?>
          <a class="chat-sidebar-nav-link<?= $isActive ? ' active' : '' ?>" href="<?= e((string)$link['url']) ?>" data-vp3-nav-key="<?= e($key) ?>"<?= $key==='vp3_player'?' data-open-vp3 rel="noreferrer"':'' ?><?= $isActive ? ' aria-current="page"' : '' ?>><span><?= e((string)($mainSidebarPrimaryIcons[$key]??'•')) ?></span><strong><?= e((string)($mainSidebarPrimaryLabels[$key]??$link['label']??$key)) ?></strong></a>
        <?php $lastPrimarySection=$section; endforeach; ?>
      </nav>
    </section>

    <?php if ($mainSidebarCanChat || $mainSidebarHistoryRows): ?>
      <section class="chat-sidebar-history-section" aria-label="Recent chats">
        <div class="chat-history-heading">
          <div class="chat-history-label">Chats</div>
          <?php if ($mainSidebarCanChat && !empty($mainSidebarPrivateDraft)): ?>
            <a data-home-draft-r7 href="<?= e(url('/chat.php?chat_storage=home')) ?>"
               aria-label="Open a private draft in this tab for Main Feed"><small>Private draft</small></a>
          <?php endif; ?>
          <?php if ($mainSidebarCanChat): ?>
            <?php if ($mainSidebarUseNewChatButton): ?>
              <button class="chat-history-new" id="newChatButton" type="button" data-chat-view-target="chat" aria-label="New chat" title="New chat">+</button>
            <?php else: ?>
              <a class="chat-history-new" href="<?= e(url('/chat.php')) ?>" aria-label="New chat" title="New chat">+</a>
            <?php endif; ?>
          <?php endif; ?>
        </div>
        <nav class="chat-history" id="chatHistory">
          <?php foreach ($mainSidebarHistoryRows as $conversation): $conversationId=(int)($conversation['id'] ?? 0); $isMainFeed=!empty($conversation['is_main_feed']); $conversationTitle=$isMainFeed?'Main Feed':(string)($conversation['title'] ?? 'Untitled chat'); ?>
            <div class="chat-history-row" data-conversation-row="<?= $conversationId ?>"<?= $isMainFeed?' data-main-feed':'' ?>>
              <button class="chat-history-item" type="button" data-conversation-id="<?= $conversationId ?>">
                <span><?= e($conversationTitle) ?></span>
                <small><?= !empty($conversation['updated_at']) ? e(date('M j', strtotime((string)$conversation['updated_at']))) : '' ?></small>
              </button>
              <?php if(!$isMainFeed): ?><button class="chat-history-rename" type="button" data-rename-conversation="<?= $conversationId ?>" aria-label="Rename <?= e($conversationTitle) ?>" title="Rename chat">⋯</button>
              <button class="chat-history-delete" type="button" data-delete-conversation="<?= $conversationId ?>" aria-label="Delete <?= e($conversationTitle) ?>" title="Delete chat">×</button><?php endif; ?>
            </div>
          <?php endforeach; ?>
        </nav>
      </section>
    <?php endif; ?>
  </div>

  <?php if ($mainSidebarIsChat && $mainSidebarCanChat): ?>
    <section class="vp3-chat-mobile-specialists" id="chatMobileSpecialistsPanel" data-chat-mobile-specialists role="tabpanel" aria-labelledby="chatMobileSpecialistsTab" hidden>
      <h2>Specialists</h2>
      <p data-chat-specialist-mobile-empty>No specialist activity in this chat.</p>
      <ul data-chat-specialist-mobile-list></ul>
    </section>
  <?php endif; ?>

  <?php if ($mainSidebarUser): ?>
    <footer class="agent-sidebar-footer" data-agent-user-footer>
      <button class="agent-sidebar-user-button" id="vp3AgentUserMenuButton" type="button" aria-expanded="false" aria-controls="vp3AgentUserMenu">
        <span class="agent-sidebar-user-copy"><strong><?= e((string)($mainSidebarUser['display_name'] ?? 'Account')) ?></strong><?php if ($mainSidebarRoleSummary !== ''): ?><small><?= e($mainSidebarRoleSummary) ?></small><?php endif; ?></span>
        <span class="agent-sidebar-user-chevron" aria-hidden="true">⌃</span>
      </button>
      <?php if ($mainSidebarCanChat): ?>
        <?php if($mainSidebarIsChat): ?>
          <div class="vp3-chat-model" hidden data-chat-model-owner="<?= (int)$mainSidebarUser['id'] ?>">
            <span>Agent Chat</span>
            <button type="button" aria-haspopup="dialog" id="vp3AgentChatModel" aria-label="Agent Chat model">Automatic</button>
          </div>
        <?php endif; ?>
        <section class="coding-sidebar-control" aria-label="Coding Agent and token balance" data-coding-sidebar="<?= e(url('/api/coding-canvas-settings-v1.php')) ?>" data-coding-owner="<?= (int)$mainSidebarUser['id'] ?>" data-coding-auto-endpoint="<?= e(url('/api/initiative-canvas-settings-v1.php')) ?>">
          <div class="coding-sidebar-model">
            <label for="vp3CodingAgentModel">Coding</label>
            <select id="vp3CodingAgentModel" aria-label="Coding Agent model" aria-describedby="vp3CodingSidebarStatus" title="Coding Agent model" disabled>
              <option>Checking…</option>
            </select>
          </div>
          <a class="coding-sidebar-balance" href="<?= e(url('/ai-usage.php')) ?>" aria-label="AI usage and token balance">
            <span data-coding-balance-label>Tokens</span>
            <meter data-coding-token-meter min="0" max="1" value="0" aria-label="Monthly plan tokens remaining" hidden></meter>
            <strong data-coding-balance>—</strong>
          </a>
          <p id="vp3CodingSidebarStatus" role="status" class="coding-sidebar-announcement" hidden></p>
        </section>
      <?php endif; ?>
      <nav class="agent-sidebar-user-menu" id="vp3AgentUserMenu" aria-label="User menu" hidden>
        <?php if ($mainSidebarCanChat && $mainSidebarIsChat): ?>
          <div data-coding-auto-controls>
            <label class="coding-sidebar-auto"><input type="checkbox" data-coding-auto-drafts aria-describedby="vp3CodingAutoStatus" title="Save private drafts using your coding model and tokens" disabled><span>Auto Build drafts</span></label>
            <p id="vp3CodingAutoStatus" data-coding-auto-status role="status" class="coding-sidebar-status" hidden></p>
          </div>
        <?php endif; ?>
        <?php $lastGroup=''; foreach ($mainSidebarFooterLinks as $link): $group=(string)($link['group'] ?? '');$footerKey=(string)($link['key']??'');$footerActive=$mainSidebarActive===$footerKey; ?>
          <?php if ($group !== $lastGroup): ?>
            <?php if ($lastGroup !== ''): ?><div class="agent-menu-divider" aria-hidden="true"></div><?php endif; ?>
            <div class="agent-menu-group-label"><?= e(function_exists('member_navigation_group_label') ? member_navigation_group_label($group) : ucfirst($group)) ?></div>
          <?php endif; ?>
          <?php if (($link['group'] ?? '') === 'session' && function_exists('vp3_web_logout_form_v1')): ?><?= vp3_web_logout_form_v1((string)$link['label'],'agent-menu-link logout') ?><?php else: ?><a class="agent-menu-link<?= $footerActive ? ' active' : '' ?><?= !empty($link['danger']) ? ' logout' : '' ?>" data-vp3-nav-key="<?= e($footerKey) ?>" href="<?= e((string)$link['url']) ?>"<?= $footerActive ? ' aria-current="page"' : '' ?>><span><?= e((string)$link['label']) ?></span><span>↗</span></a><?php endif; ?>
        <?php $lastGroup=$group; endforeach; ?>
      </nav>
    </footer>
  <?php endif; ?>
</aside>

<div class="vp3-homeserver-modal" id="vp3HomeServerModal" hidden>
  <div class="vp3-homeserver-backdrop" data-homeserver-close></div>
  <section class="vp3-homeserver-dialog" role="dialog" aria-modal="true" aria-labelledby="vp3HomeServerModalTitle">
    <header class="vp3-homeserver-modal-head"><div><small>Private Compute</small><h2 id="vp3HomeServerModalTitle">HomeServer Connection</h2></div><button class="vp3-homeserver-close" id="vp3HomeServerClose" type="button" aria-label="Close HomeServer connection">×</button></header>
    <div class="vp3-homeserver-body">
      <div class="vp3-homeserver-summary" id="vp3HomeServerSummary" data-state="unpaired"><span class="vp3-homeserver-dot" aria-hidden="true"></span><div><strong id="vp3HomeServerSummaryTitle">Checking HomeServer…</strong><span id="vp3HomeServerSummaryDetail">Loading connection status.</span></div></div>
      <div class="vp3-homeserver-error" id="vp3HomeServerError" hidden></div>
      <section class="vp3-homeserver-panel vp3-health-r7" aria-labelledby="vp3HealthTitle">
        <div class="vp3-health-heading">
          <h3 id="vp3HealthTitle">System Health <span>Cloud view</span></h3>
          <button class="vp3-homeserver-button" id="vp3HealthRefresh" type="button">Check contact</button>
        </div>
        <p id="vp3HealthContact" role="status">Checking the last contact recorded by VP3 Cloud…</p>
        <dl>
          <div><dt>Last Cloud check</dt><dd id="vp3HealthChecked">Unknown</dd></div>
          <div><dt>Browser round trip</dt><dd id="vp3HealthResponse">Unknown</dd></div>
          <div><dt>Data protection</dt><dd>Unknown</dd></div>
          <div><dt>Backup coverage</dt><dd>Private</dd></div>
          <div><dt>Restore controls</dt><dd>Local owner only</dd></div>
        </dl>
        <p><strong>Connected phone</strong> · On the HomeServer PC, <a href="http://127.0.0.1:4377/assets/phone-check-r7.html" target="_blank" rel="noopener noreferrer">open the phone check</a> to test camera and microphone delivery. Approve each input on the phone.</p>
        <p>On your HomeServer, open <strong>Setup &amp; Diagnostics → System Health</strong> to check the hardware, saved changes, independent copies, backup age and last verified restore.</p>
      </section>
      <div class="vp3-homeserver-grid">
        <div class="vp3-homeserver-field"><small>Connection record</small><strong id="vp3HomeServerSaved">—</strong></div>
        <div class="vp3-homeserver-field"><small>Availability</small><strong id="vp3HomeServerAvailability">—</strong></div>
        <div class="vp3-homeserver-field"><small>Capability readiness</small><strong id="vp3HomeServerReadiness">—</strong></div>
        <div class="vp3-homeserver-field"><small>Last verified round trip</small><strong id="vp3HomeServerVerified">—</strong></div>
        <div class="vp3-homeserver-field"><small>Blocker</small><strong id="vp3HomeServerBlocker">—</strong></div>
        <div class="vp3-homeserver-field"><small>Cloud Connection</small><strong id="vp3HomeServerRelay">—</strong></div>
        <div class="vp3-homeserver-field"><small>Last Seen</small><strong id="vp3HomeServerLastSeen">—</strong></div>
        <div class="vp3-homeserver-field"><small>Installed</small><strong id="vp3HomeServerInstalled">—</strong></div>
        <div class="vp3-homeserver-field"><small>Latest VP3 Release</small><strong id="vp3HomeServerLatest">—</strong></div>
        <div class="vp3-homeserver-field"><small>Update Status</small><strong id="vp3HomeServerUpdate">—</strong></div>
        <div class="vp3-homeserver-field"><small>Agent Brain</small><strong id="vp3HomeServerBrain">—</strong></div>
        <div class="vp3-homeserver-field" data-home-detail hidden><small>Compute Source</small><strong id="vp3HomeServerCompute">—</strong></div>
        <div class="vp3-homeserver-field" data-home-detail hidden><small>Provider</small><strong id="vp3HomeServerProvider">—</strong></div>
        <div class="vp3-homeserver-field" data-home-detail hidden><small>Model</small><strong id="vp3HomeServerModel">—</strong></div>
      </div>
      <div class="vp3-homeserver-panel" id="vp3HomeServerConnectPanel" hidden>
        <h3>Connect HomeServer</h3>
        <p>Use the single pairing flow in Settings → HomeServer. Generate the one-time VP3 pairing token there, then paste it into the local HomeServer.</p>
        <div><a class="vp3-homeserver-download primary" href="<?= e(url('/settings-homeserver.php')) ?>">Open HomeServer Settings</a></div>
      </div>
      <div class="vp3-homeserver-panel" data-home-detail hidden><h3>Capabilities</h3><p>Only capabilities reported by the connected HomeServer are shown. VP3 does not receive other apps’ raw private history.</p><div class="vp3-homeserver-capabilities" id="vp3HomeServerCapabilities"><span class="vp3-homeserver-capability">Checking…</span></div></div>
      <section class="vp3-homeserver-panel agent-policy-panel" id="vp3HomeServerPolicy" data-home-detail hidden aria-labelledby="vp3HomeServerPolicyTitle">
        <div class="agent-policy-heading"><div><h3 id="vp3HomeServerPolicyTitle">Agent permissions</h3><p>HomeServer decides what this VP3 Agent may run automatically, what requires approval, and what stays local-only.</p></div><span class="agent-policy-owner-badge">Managed on HomeServer</span></div>
        <div class="agent-policy-summary" id="vp3HomeServerPolicySummary" aria-live="polite"><span>Checking effective policy…</span></div>
        <div class="agent-policy-list" id="vp3HomeServerPolicies"><div class="agent-policy-empty">Open this panel while HomeServer is connected to view effective tool permissions.</div></div>
      </section>
      <div class="vp3-homeserver-actions"><button class="vp3-homeserver-button" id="vp3HomeServerRefresh" type="button">Load details and permissions</button><a class="vp3-homeserver-download primary" id="vp3HomeServerDownload" href="#" hidden>Download HomeServer</a><button class="vp3-homeserver-button danger" id="vp3HomeServerDisconnect" type="button" hidden>Disconnect</button></div>
    </div>
  </section>
</div>
<script src="<?= e(url('/homeserver-status-r7.js?v=3')) ?>" defer></script>
<script src="<?= e(url('/homeserver-vp3.js?v=homeserver-v1305-final-20260924-r7-health-2')) ?>" defer></script>
<script src="<?= e(url('/agent-ui-v034.js?v=compact-sidebar-20261110')) ?>" defer></script>
<?php if ($mainSidebarCanChat): ?><script src="<?= e(url('/coding-canvas-sidebar-v1.js?v='.substr(hash_file('sha256', __DIR__.'/../coding-canvas-sidebar-v1.js'), 0, 12))) ?>" defer></script><?php endif; ?>
<?php if ($mainSidebarCodingCanvas): ?>
<script>window.VP3_CODING_CANVAS_V1=<?= json_encode([
    'endpoint' => url('/api/coding-canvas-v1.php'), 'csrf' => csrf_token(),
    'usageUrl' => url('/ai-usage.php'),
    'artworkEndpoint' => url('/api/coding-canvas-artwork-v1.php'),
    'iconEndpoint' => url('/api/coding-canvas-icon-v1.php'),
], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES) ?>;</script>
<script src="<?= e(url('/coding-canvas-thumbnail-v1.js?v='.substr(hash_file('sha256', __DIR__.'/../coding-canvas-thumbnail-v1.js'), 0, 12))) ?>" defer></script>
<script src="<?= e(url('/coding-canvas-icon-v1.js?v='.substr(hash_file('sha256', __DIR__.'/../coding-canvas-icon-v1.js'), 0, 12))) ?>" defer></script>
<script src="<?= e(url('/coding-canvas-runtime-v1.js?v='.substr(hash_file('sha256', __DIR__.'/../coding-canvas-runtime-v1.js'), 0, 12))) ?>" defer></script>
<script src="<?= e(url('/coding-canvas-workflow-runtime-v1.js?v='.substr(hash_file('sha256', __DIR__.'/../coding-canvas-workflow-runtime-v1.js'), 0, 12))) ?>" defer></script>
<script src="<?= e(url('/coding-canvas-workflow-editor-v1.js?v='.substr(hash_file('sha256', __DIR__.'/../coding-canvas-workflow-editor-v1.js'), 0, 12))) ?>" defer></script>
<script src="<?= e(url('/coding-canvas-diff-v1.js?v='.substr(hash_file('sha256', __DIR__.'/../coding-canvas-diff-v1.js'), 0, 12))) ?>" defer></script>
<script src="<?= e(url('/assets/vendor/acorn-8.19.0.js?v='.substr(hash_file('sha256', __DIR__.'/../assets/vendor/acorn-8.19.0.js'), 0, 12))) ?>" defer></script>
<script src="<?= e(url('/coding-canvas-source-editor-v1.js?v='.substr(hash_file('sha256', __DIR__.'/../coding-canvas-source-editor-v1.js'), 0, 12))) ?>" defer></script>
<script src="<?= e(url('/coding-canvas-live-source-v1.js?v='.substr(hash_file('sha256', __DIR__.'/../coding-canvas-live-source-v1.js'), 0, 12))) ?>" defer></script>
<script src="<?= e(url('/coding-canvas-image-selections-v1.js?v='.substr(hash_file('sha256', __DIR__.'/../coding-canvas-image-selections-v1.js'), 0, 12))) ?>" defer></script>
<script src="<?= e(url('/coding-canvas-images-v1.js?v='.substr(hash_file('sha256', __DIR__.'/../coding-canvas-images-v1.js'), 0, 12))) ?>" defer></script>
<link rel="stylesheet" href="<?= e(url('/coding-canvas-image-gallery-v1.css?v='.substr(hash_file('sha256', __DIR__.'/../coding-canvas-image-gallery-v1.css'), 0, 12))) ?>">
<script src="<?= e(url('/coding-canvas-image-gallery-v1.js?v='.substr(hash_file('sha256', __DIR__.'/../coding-canvas-image-gallery-v1.js'), 0, 12))) ?>" defer></script>
<script src="<?= e(url('/chat-coding-canvas-v1.js?v='.substr(hash_file('sha256', __DIR__.'/../chat-coding-canvas-v1.js'), 0, 12))) ?>" defer></script>
<?php endif; ?>
<?php if ($mainSidebarIsChat): ?><script data-chat-rail-controls-v132 src="<?= e(url('/chat-rail-controls-v132.js?v='.substr(hash_file('sha256', __DIR__.'/../chat-rail-controls-v132.js'), 0, 12))) ?>" defer></script><?php endif; ?>
<?php if ($mainSidebarRenderAgentVoiceAssets): ?><script data-member-agent-voice-menu src="<?= e(url('/member-agent-voice-menu.js?v=' . $mainSidebarAgentVoiceMenuBuild)) ?>" defer></script><?php endif; ?>

<?php if ($mainSidebarShowAgentOrb ?? true) require __DIR__.'/agent-orb.php'; ?>
