<?php
declare(strict_types=1);

$memberMenuUser = $memberMenuUser ?? current_user();
if (!$memberMenuUser) return;

$memberMenuRoleSummary = implode(' · ', user_role_labels($memberMenuUser));
$memberMenuVoiceToggle = member_agent_voice_toggle_html($memberMenuUser);
$memberMenuAutoGreetAllowed = $memberMenuVoiceToggle !== '' && function_exists('chat_settings_agent_auto_greet_allowed_v237')
    && chat_settings_agent_auto_greet_allowed_v237($memberMenuUser);
$memberMenuVoicePdo = $memberMenuAutoGreetAllowed ? db() : null;
$memberMenuAutoGreetReady = $memberMenuVoicePdo && function_exists('chat_settings_agent_auto_greet_schema_ready_v237')
    && chat_settings_agent_auto_greet_schema_ready_v237($memberMenuVoicePdo);
$memberMenuAutoGreetEnabled = $memberMenuAutoGreetReady
    && chat_settings_agent_auto_greet_enabled_v237($memberMenuVoicePdo, $memberMenuUser);
$memberMenuAutoGreetHelp = !$memberMenuAutoGreetAllowed ? 'Auto Greet is not available for this account'
    : ($memberMenuAutoGreetReady ? 'Start Listen when private Agent Chat opens, with Agent Voice on and microphone access already granted.' : 'Run Database Upgrade to use Auto Greet');
?>
<div
  class="chat-top-menu member-profile-menu"
  id="chatProfileMenu"
  data-agent-voice-menu-config
  data-user-id="<?= (int)($memberMenuUser['id'] ?? 0) ?>"
  data-agent-endpoint="<?= e(url('/api/user-agent-system-v236.php')) ?>"
  data-voice-endpoint="<?= e(url('/api/studio-voice-profile.php')) ?>"
  data-tts-endpoint="<?= e(url('/api/agent-voice-v117.php')) ?>"
  data-chat-settings-endpoint="<?= e(url('/api/chat-settings-v237.php')) ?>"
  data-voice-profile-url="<?= e(url('/voice-profile.php')) ?>"
  data-profile-agent-url="<?= e(url('/profile-agent.php')) ?>"
  data-account-agents-url="<?= e(url('/account.php#agents-data')) ?>"
  data-phone-endpoint="<?= e(url('/api/phone-cloud-v100.php')) ?>"
  data-cart-endpoint="<?= e(url('/api/hardware-store-v1.php')) ?>"
  data-store-cart-url="<?= e(url('/chat.php?hardware_store=1&hardware_store_tab=cart')) ?>"
  data-phone-register-url="<?= e(url('/phone.php')) ?>"
  data-pricing-url="<?= e(url('/pricing.php')) ?>"
  data-csrf="<?= e(csrf_token()) ?>"
>
  <button
    type="button"
    class="chat-top-avatar"
    id="chatProfileButton"
    aria-label="User menu"
    aria-expanded="false"
    aria-controls="chatProfileDropdown"
  >
    <?php if (user_avatar_url($memberMenuUser) !== ''): ?>
      <img src="<?= e(user_avatar_url($memberMenuUser)) ?>" alt="">
    <?php else: ?>
      <?= e(user_initials($memberMenuUser)) ?>
    <?php endif; ?>
  </button>

  <div
    class="chat-top-dropdown chat-profile-dropdown vp3-agent-voice-menu"
    id="chatProfileDropdown"
    hidden
  >
    <div class="chat-profile-summary">
      <span class="chat-avatar">
        <?php if (user_avatar_url($memberMenuUser) !== ''): ?>
          <img src="<?= e(user_avatar_url($memberMenuUser)) ?>" alt="">
        <?php else: ?>
          <span><?= e(user_initials($memberMenuUser)) ?></span>
        <?php endif; ?>
      </span>
      <div class="chat-profile-summary-copy">
        <strong><?= e((string)($memberMenuUser['display_name'] ?? '')) ?></strong>
        <?php if ($memberMenuRoleSummary !== ''): ?><small><?= e($memberMenuRoleSummary) ?></small><?php endif; ?>
      </div>
      <div class="member-agent-voice-toggles" role="group" aria-label="Agent voice preferences"<?= $memberMenuVoiceToggle === '' ? ' hidden' : '' ?>>
        <?php /* data-vp3-global-agent-voice: one canonical upper toggle */ ?>
        <?= $memberMenuVoiceToggle ?>
        <?php if ($memberMenuVoiceToggle !== ''): ?>
          <label class="member-agent-voice-toggle" title="<?= e($memberMenuAutoGreetHelp) ?>">
            <span class="member-agent-voice-label">Auto Greet</span>
            <input type="checkbox" data-vp3-agent-auto-greet aria-label="Auto Greet"<?= $memberMenuAutoGreetEnabled ? ' checked' : '' ?><?= $memberMenuAutoGreetReady ? '' : ' disabled' ?>>
            <span class="member-agent-voice-switch" aria-hidden="true"><span></span></span>
          </label>
        <?php endif; ?>
      </div>
    </div>

    <div class="vp3-member-menu-tabs" role="tablist" aria-label="User menu" data-vp3-member-menu-tabs>
      <button type="button" id="vp3MemberMenuAccountTab" role="tab" aria-controls="vp3MemberMenuAccountPanel" aria-selected="true" data-vp3-menu-tab="account">Account</button>
      <button type="button" id="vp3MemberMenuCartTab" role="tab" aria-controls="vp3MemberMenuCartPanel" aria-selected="false" tabindex="-1" data-vp3-menu-tab="cart">Shopping cart</button>
    </div>
    <section class="vp3-member-menu-panel" id="vp3MemberMenuAccountPanel" role="tabpanel" aria-labelledby="vp3MemberMenuAccountTab" data-vp3-menu-panel="account" tabindex="0">
    <section class="vp3-agent-voice-dashboard" data-vp3-agent-voice-dashboard aria-label="Agent and voice controls">
      <div class="vp3-agent-voice-status" data-vp3-agent-voice-status role="status" aria-live="polite">Loading agent and voice settings…</div>
      <div class="vp3-agent-voice-body" data-vp3-agent-voice-body hidden>
        <label class="vp3-agent-voice-field" data-vp3-agent-selector-wrap hidden><span>Default agent</span><select data-vp3-agent-selector aria-label="Choose agent"></select></label>
        <label class="vp3-agent-voice-field" data-vp3-agent-name-wrap><span>Agent name</span><div class="vp3-agent-name-row"><input type="text" maxlength="190" data-vp3-agent-name autocomplete="off" aria-label="Agent name"><button type="button" data-vp3-save-agent-name>Save</button></div></label>
        <label class="vp3-agent-voice-field"><span>Voice source</span><select data-vp3-agent-voice-source aria-label="Agent voice source"><option value="default">VP3 default voice</option><option value="clone">My ElevenLabs voice clone</option></select></label>
        <label class="vp3-agent-voice-field"><span>ElevenLabs system voice</span><select data-vp3-system-voice aria-label="ElevenLabs system voice"><option value="">VP3 configured default</option></select><small data-vp3-system-voice-status role="status"></small></label>
        <div class="vp3-agent-voice-clone-card"><div><small>Voice clone</small><strong data-vp3-clone-state>Checking ElevenLabs…</strong><span data-vp3-clone-detail>Your existing Voice Profile remains the source of truth.</span></div><a data-vp3-manage-voice href="<?= e(url('/voice-profile.php')) ?>">Manage clone</a></div>
        <div class="vp3-agent-menu-phone-card" data-vp3-agent-phone-card hidden><div><small>Agent phone number</small><strong data-vp3-agent-phone-label>Checking assigned number…</strong><span data-vp3-agent-phone-detail>Calls and texts are managed with your agent.</span></div><a data-vp3-agent-phone-link href="<?= e(url('/phone.php')) ?>">Open Phone</a></div>
        <div class="vp3-agent-voice-actions"><a href="<?= e(url('/profile-agent.php')) ?>">Open My Agent</a><a href="<?= e(url('/account.php#agents-data')) ?>">Agent settings</a></div>
      </div>
    </section>
    </section>
    <section class="vp3-member-menu-panel" id="vp3MemberMenuCartPanel" role="tabpanel" aria-labelledby="vp3MemberMenuCartTab" data-vp3-menu-panel="cart" tabindex="0" hidden></section>
  </div>
</div>
