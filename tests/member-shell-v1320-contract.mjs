import assert from 'node:assert/strict';
import fs from 'node:fs';

const read = path => fs.readFileSync(new URL(`../${path}`, import.meta.url), 'utf8');
const navigation = read('includes/member-navigation.php');
const sidebar = read('includes/main-sidebar.php');
const memberHeader = read('includes/member-header.php');
const memberUserMenu = read('includes/member-user-menu.php');
const memberShell = read('member-shell-v77.js');
const agentVoiceMenu = read('member-agent-voice-menu.js');
const agentVoiceCss = read('member-agent-voice-menu.css');
const voiceProfileApi = read('api/studio-voice-profile.php');
const userAgentApi = read('api/user-agent-system-v236.php');
const products = read('profile-commerce-products.php');
const homeserverPage = read('settings-homeserver.php');
const homeserverCss = read('homeserver-settings-v1200.css');
const builderShell = read('includes/vp3-builder-shell.php');
const chatPage = read('chat.php');

assert.match(navigation, /\$add\(\$links,'calendar','My Calendar',url\('\/calendar\.php'\),'agent'\)/, 'My Calendar must be an account-level navigation destination');
const calendarIndex = navigation.indexOf("$add($links,'calendar','My Calendar'");
const schedulingGateIndex = navigation.indexOf("agent_scheduling_schema_ready_v430");
assert.ok(calendarIndex > 0 && schedulingGateIndex > calendarIndex, 'My Calendar must not depend on legacy scheduling schema readiness');

assert.match(navigation, /\$add\(\$links,'knowledge','My Knowledge',url\('\/knowledge\.php'\),'identity'\)/, 'My Knowledge must remain a canonical destination');
assert.match(navigation, /\$add\(\$links,'messages','Messages',url\('\/messages\.php'\),'identity'\)/, 'Messages must remain a canonical destination');
assert.match(navigation, /\$add\(\$links,'profile_agent','Profile Agent',url\('\/profile-agent\.php'\),'identity'\)/, 'Profile Agent must remain a canonical destination');
assert.match(navigation, /\$add\(\$links,'memory','My Memory',url\('\/memory\.php'\),'identity'\)/, 'My Memory must remain available from the secondary account menu');
assert.match(navigation, /\$add\(\$links,'transcriptions','My Transcriptions',url\('\/artist-listening\.php'\),'identity'\)/, 'My Transcriptions must remain a canonical destination');

assert.match(builderShell, /require __DIR__\.'\/main-sidebar\.php'/);
assert.match(builderShell, /require __DIR__\.'\/member-header\.php'/);
assert.match(builderShell, /\$mainSidebarActive = \$memberHeaderActiveKey = 'vp3_builder'/);
assert.match(builderShell, /\$mainSidebarBuilderWorkspaceId = \$ctx\['workspaceId'\]/);
assert.match(builderShell, /\$memberHeaderPhoneWindowOnly = true/);
assert.match(memberHeader, /empty\(\$memberHeaderPhoneWindowOnly\) && function_exists\('vp3_phone_workspace_runtime_v1'\)/);
assert.match(builderShell, /vp3-builder-navigation\.js/);
assert.match(sidebar, /'vp3_builder'=>\['VP3 Builder','\/vp3-builder\.php'/);
assert.match(sidebar, /if\(\$key==='vp3_builder'\)\{\s+if\(!isset\(\$mainSidebarLinkIndex\[\$key\]\)\)continue;/,
  'Music must respect the Builder permission gate');

// Phase 2 consolidated the authenticated shell: primary destinations are keyed and
// rendered from canonical navigation instead of duplicated hard-coded anchors.
assert.match(sidebar, /\$mainSidebarPrimaryOrder = \['home','chat','profile_agent','messages','contacts','connections','knowledge','media_library','canvases','transcriptions','calendar','scheduling','profile_commerce','campaigns','advertising','rewards','team'\]/, 'Primary VP3 destinations must remain consolidated');
for (const [key, label] of [
  ['home', 'Home'],
  ['profile_agent', 'Profile Agent'],
  ['messages', 'Messages'],
  ['knowledge', 'Knowledge'],
  ['transcriptions', 'Transcriptions'],
  ['calendar', 'Calendar'],
]) {
  assert.ok(sidebar.includes(`'${key}'=>'${label}'`), `Canonical sidebar label missing for ${key}`);
}
assert.match(sidebar, /member_navigation_menu_links\(\$mainSidebarUser\)/, 'Sidebar must consume canonical member navigation');
assert.match(sidebar, /\$mainSidebarPrimaryKeys = array_fill_keys\(\$mainSidebarPrimaryOrder, true\)/, 'Primary destinations must be excluded from the footer through the canonical key set');
assert.match(sidebar, /!isset\(\$mainSidebarPrimaryKeys\[\(string\)\(\$link\['key'\] \?\? ''\)\]\)/, 'Footer filtering must use the canonical primary key set');
assert.match(sidebar, /data-vp3-nav-key=/, 'Rendered primary links must expose canonical navigation keys');
assert.match(sidebar, /aria-current="page"/, 'Current primary destination must expose aria-current');
assert.doesNotMatch(sidebar, /\$mainSidebarCalendarActive|\$mainSidebarProductsActive|\$mainSidebarTranscriptionsActive/, 'Legacy page-specific active-state booleans must not return');
assert.doesNotMatch(sidebar, /href="<\?= e\(url\('\/approvals\.php'\)\) \?>"/, 'Approvals must not remain in the primary sidebar');
assert.doesNotMatch(sidebar, /<strong>Approvals<\/strong>/, 'Approvals label must be removed from the primary sidebar');

assert.doesNotMatch(memberUserMenu, /foreach\s*\(\s*\$memberMenuLinks/, 'Upper-right member menu must not render the general navigation list');
assert.match(memberUserMenu, /data-vp3-agent-voice-dashboard/, 'Upper-right member menu must render the Agent Voice dashboard');
assert.match(memberUserMenu, /data-vp3-agent-name/, 'Agent Voice dashboard must expose the editable agent name field');
assert.match(memberUserMenu, /My ElevenLabs voice clone/, 'Agent Voice dashboard must expose the existing ElevenLabs clone as a real voice source');
assert.match(memberUserMenu, /Manage clone/, 'Agent Voice dashboard must link to the canonical Voice Profile clone manager');
assert.match(memberUserMenu, /data-vp3-global-agent-voice/, 'Agent Voice dashboard must expose the existing persistent Agent Voice preference');

assert.match(agentVoiceMenu, /api\/user-agent-system-v236\.php/, 'Agent Voice runtime must reuse the canonical user-agent settings API');
assert.match(agentVoiceMenu, /api\/studio-voice-profile\.php/, 'Agent Voice runtime must reuse the canonical Voice Profile API');
assert.match(agentVoiceMenu, /api\/chat-settings-v237\.php/, 'Agent Voice runtime must reuse the existing Agent Voice preference API');
assert.match(agentVoiceMenu, /update_agent/, 'Agent name and per-agent clone selection must save through the existing agent update action');
assert.match(agentVoiceMenu, /voice_enabled/, 'Voice source selection must reuse the existing per-agent voice_enabled setting');
assert.match(agentVoiceMenu, /has_clone_binding/, 'ElevenLabs clone selection must be backed by the real Voice Profile binding state');
assert.doesNotMatch(agentVoiceMenu, /ELEVENLABS_API_KEY|xi-api-key|ai_elevenlabs_api_key|ai_decrypt_secret/i, 'Browser Agent Voice runtime must never receive ElevenLabs credentials');
assert.match(voiceProfileApi, /studio_voice_profile_elevenlabs_key/, 'ElevenLabs credential ownership must remain server-side in the canonical Voice Profile API');
assert.match(voiceProfileApi, /https:\/\/api\.elevenlabs\.io\/v1\/voices\/add/, 'Voice clone creation must remain owned by the existing ElevenLabs server integration');
assert.match(userAgentApi, /if \(\$action === 'update_agent'\)/, 'Canonical agent API must retain the update action reused by the compact menu');
assert.match(memberUserMenu, /class="chat-top-dropdown chat-profile-dropdown vp3-agent-voice-menu"\s+id="chatProfileDropdown"/);
assert.match(agentVoiceCss, /#chatProfileDropdown\.vp3-agent-voice-menu/, 'Compact Agent Voice dropdown must own its responsive menu sizing');

assert.match(products, /includes\/member-header\.php/, 'Profile Commerce products must render the shared member header');
assert.match(memberHeader, /data-member-shell-runtime[^>]*member-shell-v77\.js/, 'Shared member header must load the runtime that owns its avatar dropdown');
assert.match(memberHeader, /member-agent-voice-menu\.js/, 'Shared member header must load the Agent Voice dashboard runtime when the sidebar has not already loaded it');
assert.match(sidebar, /member-agent-voice-menu\.js/, 'Canonical sidebar must load the Agent Voice runtime for Chat and legacy account-header surfaces');
assert.match(memberShell, /window\.__VP3_MEMBER_SHELL_V77__/, 'Member shell runtime must guard against duplicate execution');
assert.match(memberShell, /profileButton\?\.addEventListener\('click'/, 'Member shell runtime must wire the profile dropdown button');
assert.match(memberShell, /profileDropdown\.hidden = !opening/, 'Member shell runtime must toggle the profile dropdown');

// The floating chat settings gear/rail belongs to the main Agent Chat surface,
// not the shared member header used by Messages, account and settings pages.
assert.doesNotMatch(memberHeader, /chat-settings-v237\.(?:css|js)/, 'Shared member header must not load the Agent Chat settings rail');
assert.doesNotMatch(memberHeader, /STONEFELLOW_CHAT_SETTINGS/, 'Shared member header must not publish Agent Chat settings configuration');
assert.match(memberHeader, /chat-notifications-drawer-v240/, 'Removing the settings rail must not remove the shared notification drawer');
assert.match(chatPage, /chat-settings-v237\.css/, 'Agent Chat must retain its settings rail stylesheet');
assert.match(chatPage, /chat-settings-v237\.js/, 'Agent Chat must retain its settings rail runtime');
assert.match(chatPage, /STONEFELLOW_CHAT_SETTINGS/, 'Agent Chat must retain its settings configuration');

assert.match(homeserverPage, /class="chat-main account-chat-main"/, 'HomeServer settings must use the fixed account shell');
assert.match(homeserverPage, /class="hs-settings"/, 'HomeServer settings must expose its dedicated scroll surface');
assert.match(homeserverCss, /\.account-chat-main\{[^}]*grid-template-rows:58px minmax\(0,1fr\);[^}]*overflow:hidden/s, 'HomeServer main shell must constrain the viewport rows');
assert.match(homeserverCss, /\.account-chat-main>\.hs-settings\{[^}]*min-height:0;[^}]*overflow-x:hidden;[^}]*overflow-y:auto/s, 'HomeServer settings surface must own vertical scrolling');
assert.match(homeserverCss, /-webkit-overflow-scrolling:touch/, 'HomeServer scrolling must retain touch momentum behavior');

console.log('Member Shell v13.20 + Agent Voice menu contract OK');
