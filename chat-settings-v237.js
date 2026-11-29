(() => {
  'use strict';

  const cfg = window.STONEFELLOW_CHAT_SETTINGS;
  if (!cfg?.endpoint || !cfg?.csrf) return;

  let state = null;
  let busy = false;
  let voiceBusy = false;
  let lastFocus = null;
  let stateLoadVersion = 0;
  let selectedTab = 'general';

  const agentOrbShapes = new Set(['orbit','particle_face']);

  const esc = value => String(value ?? '').replace(/[&<>"']/g, char => ({
    '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#039;'
  }[char]));

  async function request(action, payload = null) {
    const post = payload !== null;
    const options = post ? {
      method:'POST',
      credentials:'same-origin',
      cache:'no-store',
      headers:{ 'Content-Type':'application/json' },
      body:JSON.stringify({ action, csrf_token:cfg.csrf, ...payload })
    } : { credentials:'same-origin', cache:'no-store' };
    const url = post ? cfg.endpoint : `${cfg.endpoint}?action=${encodeURIComponent(action)}`;
    const response = await fetch(url, options);
    const data = await response.json().catch(() => null);
    if (!response.ok || !data?.ok) throw new Error(data?.error || 'Chat settings request failed.');
    return data;
  }

  function installLauncher() {
    let host = document.getElementById('chatSettingsLauncher');
    if (host) return host;
    host = document.createElement('div');
    host.className = 'chat-settings-launcher chat-settings-rail-launcher';
    host.id = 'chatSettingsLauncher';
    host.innerHTML = `
      <button class="chat-settings-button" id="chatSettingsButton" type="button" aria-haspopup="dialog" aria-controls="chatSettingsModal" aria-label="Chat settings · Online" title="Chat settings · Online" data-presence="online">
        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.7 1.7 0 0 0 .34 1.88l.06.06-2.83 2.83-.06-.06a1.7 1.7 0 0 0-1.88-.34 1.7 1.7 0 0 0-1.03 1.56V21h-4v-.09A1.7 1.7 0 0 0 9 19.35a1.7 1.7 0 0 0-1.88.34l-.06.06-2.83-2.83.06-.06A1.7 1.7 0 0 0 4.63 15 1.7 1.7 0 0 0 3.07 14H3v-4h.07A1.7 1.7 0 0 0 4.63 9a1.7 1.7 0 0 0-.34-1.88l-.06-.06 2.83-2.83.06.06A1.7 1.7 0 0 0 9 4.63 1.7 1.7 0 0 0 10 3.07V3h4v.07A1.7 1.7 0 0 0 15 4.63a1.7 1.7 0 0 0 1.88-.34l.06-.06 2.83 2.83-.06.06A1.7 1.7 0 0 0 19.37 9 1.7 1.7 0 0 0 20.93 10H21v4h-.07A1.7 1.7 0 0 0 19.4 15z"></path></svg>
        <i class="chat-settings-presence-dot" aria-hidden="true"></i>
        <span class="chat-settings-presence-label" id="chatSettingsPresenceLabel">Online</span>
      </button>`;
    document.body.appendChild(host);
    return host;
  }

  function installModal() {
    let modal = document.getElementById('chatSettingsModal');
    if (modal) return modal;
    modal = document.createElement('div');
    modal.className = 'chat-settings-modal';
    modal.id = 'chatSettingsModal';
    modal.hidden = true;
    modal.setAttribute('aria-hidden', 'true');
    modal.innerHTML = `
      <button class="chat-settings-backdrop" type="button" data-close-chat-settings tabindex="-1" aria-label="Close Chat Settings"></button>
      <section class="chat-settings-dialog" role="dialog" aria-modal="true" aria-labelledby="chatSettingsTitle">
        <header class="chat-settings-head">
          <div><h2 id="chatSettingsTitle">Chat Settings</h2><p>Availability, messages and your specialist agents.</p></div>
          <button class="chat-settings-close" type="button" data-close-chat-settings aria-label="Close Chat Settings">×</button>
        </header>
        <nav class="chat-settings-tabs" role="tablist" aria-label="Chat settings sections">
          <button id="chatSettingsGeneralTab" type="button" role="tab" data-chat-settings-tab="general" aria-selected="true" aria-controls="chatSettingsForm">General</button>
          <button id="chatSettingsSpecialistsTab" type="button" role="tab" data-chat-settings-tab="specialists" aria-selected="false" aria-controls="chatSettingsSpecialistsPanel" tabindex="-1">Specialists</button>
        </nav>
        <form id="chatSettingsForm" role="tabpanel" aria-labelledby="chatSettingsGeneralTab">
          <div class="chat-settings-body">
            <section class="chat-settings-section">
              <div class="chat-settings-section-title"><strong>Availability</strong><span>Choose whether other VP3 users see you as online. Offline also turns off live-text requests from your public Profile.</span></div>
              <label class="chat-settings-field"><span>Online status</span><select name="presence_mode"><option value="online">Online</option><option value="offline">Offline</option></select></label>
              <div id="chatSettingsVisitorAvailability" hidden>
                <label class="chat-settings-field"><span>Availability for Profile visitors</span><select id="profileDoorbellAvailability" aria-describedby="profileDoorbellAvailabilityStatus" disabled><option value="available">Available</option><option value="away">Away</option><option value="dnd">Do not disturb</option></select></label>
                <small class="chat-settings-field-note" id="profileDoorbellAvailabilityStatus" role="status"></small>
              </div>
              <div id="chatSettingsAgentAssistedPhone" hidden><label class="chat-settings-toggle"><span><strong>Agent-assisted phone chat</strong><small>Your Profile Agent can listen and transcribe assisted calls. Visitors see a notice before calling.</small></span><input type="checkbox" name="agent_assisted_phone_chat_enabled" disabled></label></div>
            </section>
            <section class="chat-settings-section">
              <div class="chat-settings-section-title"><strong>Social Chat</strong><span>Control direct user messages, public Profile live-text requests and incoming message alerts.</span></div>
              <label class="chat-settings-toggle"><span><strong>Allow user-to-user chat</strong><small>Allow eligible users to message you and Profile visitors to request a live text chat. You choose whether to accept each visitor request.</small></span><input type="checkbox" name="social_chat_enabled"></label>
              <label class="chat-settings-toggle"><span><strong>Incoming message sound</strong><small>Play one notification sound when a new direct message arrives.</small></span><input type="checkbox" name="sound_enabled"></label>
              <p>Agent Voice is controlled by the upper switch in your account menu.</p>
            </section>
            <section class="chat-settings-section">
              <div class="chat-settings-section-title"><strong>Agent appearance</strong><span>Choose the shape of your Agent orb.</span></div>
              <label class="chat-settings-field"><span>Agent shape</span><select name="agent_orb_shape" aria-describedby="chatSettingsAgentShapeStatus" disabled><option value="orbit">Orb with rings</option><option value="particle_face">Original particle face</option></select></label>
              <small class="chat-settings-field-note" id="chatSettingsAgentShapeStatus" hidden></small>
            </section>
            <section class="chat-settings-section" id="chatSettingsProfileAgentSection">
              <div class="chat-settings-section-title"><strong>Profile Agent Chat</strong><span>Use the same public Profile Agent controls already owned by your profile.</span></div>
              <div id="chatSettingsProfileAgentFields"><div class="chat-settings-profile-unavailable">Loading Profile Agent settings…</div></div>
            </section>
          </div>
          <div class="chat-settings-status" id="chatSettingsStatus" role="status" aria-live="polite"></div>
          <footer class="chat-settings-actions">
            <button type="button" data-close-chat-settings>Cancel</button>
            <button class="primary" id="chatSettingsSave" type="submit">Save settings</button>
          </footer>
        </form>
        <section id="chatSettingsSpecialistsPanel" role="tabpanel" aria-labelledby="chatSettingsSpecialistsTab" hidden>
          <p class="chat-settings-specialists-loading" role="status">Loading specialist settings…</p>
        </section>
      </section>`;
    document.body.appendChild(modal);
    return modal;
  }

  const launcher = installLauncher();
  const modal = installModal();
  const button = document.getElementById('chatSettingsButton');
  const form = document.getElementById('chatSettingsForm');
  const status = document.getElementById('chatSettingsStatus');
  const saveButton = document.getElementById('chatSettingsSave');
  const profileFields = document.getElementById('chatSettingsProfileAgentFields');
  const presenceLabel = document.getElementById('chatSettingsPresenceLabel');

  function setStatus(message = '', kind = '') {
    if (!status) return;
    status.textContent = message;
    status.className = `chat-settings-status${kind ? ` ${kind}` : ''}`;
  }

  function agentOptions(profileAgent) {
    const profile = profileAgent?.profile || {};
    const statusRow = profileAgent?.public_agent_status || {};
    const selected = Number(profile.profile_agent_id || statusRow.suggested_agent_id || 0);
    const agents = Array.isArray(profileAgent?.agents) ? profileAgent.agents : [];
    return `<option value="0">Choose an agent</option>` + agents.map(agent => {
      const id = Number(agent.id || 0);
      const suffix = Number(agent.is_active) ? '' : ' · inactive';
      return `<option value="${id}"${id === selected ? ' selected' : ''}>${esc(agent.display_name || 'Agent')}${suffix}</option>`;
    }).join('');
  }

  function renderProfileAgent(profileAgent) {
    if (!profileFields) return;
    if (!profileAgent) {
      profileFields.innerHTML = '<div class="chat-settings-profile-unavailable">Profile Agent controls are not available for this account.</div>';
      return;
    }
    const profile = profileAgent.profile || {};
    profileFields.innerHTML = `
      <label class="chat-settings-field"><span>Profile Agent</span><select name="profile_agent_id">${agentOptions(profileAgent)}</select></label>
      <label class="chat-settings-toggle"><span><strong>Accept Profile Agent conversations</strong><small>Allow visitors to chat with the agent on your public profile.</small></span><input type="checkbox" name="profile_agent_enabled"${Number(profile.profile_agent_enabled) ? ' checked' : ''}></label>
      <label class="chat-settings-field"><span>Greeting</span><textarea name="profile_agent_greeting" maxlength="500">${esc(profile.profile_agent_greeting || '')}</textarea></label>
      <label class="chat-settings-field"><span>Public agent instructions</span><textarea name="profile_agent_instructions" maxlength="4000">${esc(profile.profile_agent_instructions || '')}</textarea></label>`;
  }

  function ensureAgentVoiceToggle() {
    const menu=document.getElementById('chatProfileDropdown');
    // The shared account menu owns its switch, including legacy unmarked markup.
    if(menu?.closest('[data-agent-voice-menu-config]'))return menu.querySelector('[data-agent-voice-toggle]');
    const existing = document.querySelector('[data-agent-voice-toggle]');
    if (existing?.hasAttribute('data-vp3-global-agent-voice')) return existing;
    if (state?.agent_voice_allowed === false) { existing?.closest('.member-agent-voice-toggle')?.remove(); return null; }
    if (existing) return existing;
    const summary = document.querySelector('#chatProfileDropdown .chat-profile-summary');
    if (!summary) return null;
    const host = document.createElement('label');
    host.className = 'member-agent-voice-toggle';
    host.title = 'Allow spoken Agent responses and notification announcements';
    host.innerHTML = '<span class="member-agent-voice-label">Agent Voice</span><input type="checkbox" data-agent-voice-toggle aria-label="Agent Voice"><span class="member-agent-voice-switch" aria-hidden="true"><span></span></span>';
    summary.appendChild(host);
    return host.querySelector('[data-agent-voice-toggle]');
  }

  function applyAgentVoice(enabled) {
    const allowed = state?.agent_voice_allowed !== false;
    const active = allowed && enabled !== false;
    ensureAgentVoiceToggle();
    document.querySelectorAll('[data-agent-voice-toggle]').forEach(toggle => {
      toggle.checked = active;
      toggle.closest('.member-agent-voice-toggle')?.setAttribute('data-enabled', active ? 'true' : 'false');
    });
    window.dispatchEvent(new CustomEvent('stonefellow:agent-voice', {
      detail:{enabled:active}
    }));
    return active;
  }

  function applyAgentOrbShape(chat) {
    const shape = chat?.agent_orb_shape;
    if (agentOrbShapes.has(shape)) window.dispatchEvent(new CustomEvent('vp3:agent-orb-shape', { detail:{shape} }));
  }

  function applyRuntimeSettings(chat) {
    const settings = chat || { presence_mode:'online', social_chat_enabled:true, sound_enabled:true, agent_voice_enabled:true };
    const online = String(settings.presence_mode || 'online') === 'online';
    const social = settings.social_chat_enabled !== false;
    const sound = settings.sound_enabled !== false;
    const agentVoice = applyAgentVoice(settings.agent_voice_enabled !== false);

    if (button) {
      button.dataset.presence = online ? 'online' : 'offline';
      button.setAttribute('aria-label', `Chat settings · ${online ? 'Online' : 'Offline'}`);
      button.title = `Chat settings · ${online ? 'Online' : 'Offline'}`;
    }
    if (presenceLabel) presenceLabel.textContent = online ? 'Online' : 'Offline';

    const teamCfg = window.STONEFELLOW_TEAM_CHAT;
    if (teamCfg) teamCfg.soundEnabled = sound;

    const rail = document.getElementById('sfOnlineRailV109');
    const windows = document.getElementById('sfTeamChatWindowsV109');
    const agentChatRail = rail?.hasAttribute('data-agent-chat-rail');
    if (rail && !agentChatRail) rail.hidden = !social;
    if (windows && !agentChatRail) windows.hidden = !social;
    document.body.classList.toggle('sf-team-rail-active', agentChatRail || social);

    window.dispatchEvent(new CustomEvent('stonefellow:chat-settings-updated', {
      detail:{
        presence_mode:online ? 'online' : 'offline',
        social_chat_enabled:social,
        sound_enabled:sound,
        agent_voice_enabled:agentVoice,
        agent_assisted_phone_chat_enabled:settings.agent_assisted_phone_chat_enabled === true
      }
    }));
  }

  function renderState() {
    const chat = state?.chat || { presence_mode:'online', social_chat_enabled:true, sound_enabled:true, agent_voice_enabled:true };
    const voiceAllowed = state?.agent_voice_allowed !== false;
    if (form) {
      const mode = form.elements.namedItem('presence_mode');
      const social = form.elements.namedItem('social_chat_enabled');
      const sound = form.elements.namedItem('sound_enabled');
      const voice = form.elements.namedItem('agent_voice_enabled');
      const assistedPhone = form.elements.namedItem('agent_assisted_phone_chat_enabled');
      const shape = form.elements.namedItem('agent_orb_shape');
      if (mode) mode.value = String(chat.presence_mode || 'online');
      if (social) social.checked = chat.social_chat_enabled !== false;
      if (sound) sound.checked = chat.sound_enabled !== false;
      if (voice) { voice.checked = voiceAllowed && chat.agent_voice_enabled !== false; voice.disabled = !voiceAllowed; }
      if (assistedPhone) {
        assistedPhone.checked = chat.agent_assisted_phone_chat_enabled === true;
        assistedPhone.disabled = state?.agent_assisted_phone_chat_ready !== true || (state?.agent_assisted_phone_chat_allowed !== true && !assistedPhone.checked);
        document.getElementById('chatSettingsAgentAssistedPhone').hidden = assistedPhone.disabled;
      }
      if (shape) {
        shape.value = agentOrbShapes.has(chat.agent_orb_shape) ? chat.agent_orb_shape : 'orbit';
        shape.disabled = state?.agent_orb_shape_ready !== true || !agentOrbShapes.has(chat.agent_orb_shape);
        const shapeStatus = document.getElementById('chatSettingsAgentShapeStatus');
        if (shapeStatus) {
          shapeStatus.textContent = shape.disabled ? 'Agent appearance settings require a database upgrade.' : '';
          shapeStatus.hidden = !shape.disabled;
        }
      }
    }
    renderProfileAgent(state?.profile_agent || null);
    applyRuntimeSettings({...chat, agent_voice_enabled:voiceAllowed && chat.agent_voice_enabled !== false});
  }

  async function syncState(showError = false) {
    const version = ++stateLoadVersion;
    try {
      const data = await request('state');
      if (version !== stateLoadVersion) return null;
      state = data;
      applyAgentOrbShape(data.chat);
      renderState();
      return data;
    } catch (error) {
      if (showError && version === stateLoadVersion) setStatus(error instanceof Error ? error.message : 'Could not load Chat settings.', 'error');
      return null;
    }
  }

  function selectTab(tab, focus = false) {
    selectedTab = tab === 'specialists' ? 'specialists' : 'general';
    modal.querySelectorAll('[data-chat-settings-tab]').forEach(item => {
      const selected = item.dataset.chatSettingsTab === selectedTab;
      item.setAttribute('aria-selected', String(selected));
      item.tabIndex = selected ? 0 : -1;
      if (selected && focus) item.focus();
    });
    form.hidden = selectedTab !== 'general';
    const specialistPanel = document.getElementById('chatSettingsSpecialistsPanel');
    specialistPanel.hidden = selectedTab !== 'specialists';
    const specialistPlaceholder = specialistPanel.querySelector('.chat-settings-specialists-loading');
    if (selectedTab === 'specialists' && specialistPlaceholder && !window.VP3SpecialistManagement) {
      specialistPlaceholder.textContent = window.STONEFELLOW_SPECIALIST_MANAGEMENT
        ? 'Specialist settings could not load. Reload this chat to try again.'
        : 'Specialist settings are available in your own Agent chat.';
    }
    window.dispatchEvent(new CustomEvent('vp3:chat-settings-tab', {detail:{tab:selectedTab}}));
  }

  function openModal(tab = 'general') {
    lastFocus = document.activeElement;
    modal.hidden = false;
    modal.setAttribute('aria-hidden', 'false');
    document.body.classList.add('chat-settings-open');
    selectTab(tab,tab === 'specialists');
    setStatus('');
    void syncState(true).then(() => {
      if (!modal.hidden && selectedTab === 'general') form?.elements.namedItem('presence_mode')?.focus();
    });
  }

  function closeModal() {
    if (busy || window.VP3SpecialistManagement?.isBusy?.()) return;
    modal.hidden = true;
    modal.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('chat-settings-open');
    window.VP3_PROFILE_DOORBELL_PA3_RUNTIME?.resetAvailability?.();
    setStatus('');
    if (lastFocus instanceof HTMLElement) lastFocus.focus();
  }

  async function saveSettings(event) {
    event.preventDefault();
    if (busy || !form) return;
    busy = true;
    stateLoadVersion++;
    const settingsBody = form.querySelector('.chat-settings-body');
    settingsBody?.setAttribute('inert', '');
    saveButton.disabled = true;
    saveButton.textContent = 'Saving…';
    setStatus('Saving settings…');

    const presence = form.elements.namedItem('presence_mode');
    const social = form.elements.namedItem('social_chat_enabled');
    const sound = form.elements.namedItem('sound_enabled');
    const assistedPhone = form.elements.namedItem('agent_assisted_phone_chat_enabled');
    const shape = form.elements.namedItem('agent_orb_shape');

    try {
      const chatResponse = await request('save_chat', {
        presence_mode:String(presence?.value || 'online'),
        social_chat_enabled:Boolean(social?.checked),
        sound_enabled:Boolean(sound?.checked),
        ...(assistedPhone && !assistedPhone.disabled && assistedPhone.checked !== (state?.chat?.agent_assisted_phone_chat_enabled === true)
          ? {agent_assisted_phone_chat_enabled:assistedPhone.checked}
          : {}),
        ...(shape && !shape.disabled && agentOrbShapes.has(shape.value) && shape.value !== state?.chat?.agent_orb_shape
          ? {agent_orb_shape:shape.value}
          : {})
      });
      state = { ...state, ok:true, agent_voice_allowed:chatResponse.agent_voice_allowed ?? state?.agent_voice_allowed ?? false, chat:chatResponse.chat };
      applyAgentOrbShape(chatResponse.chat);

      let profileAgent = state?.profile_agent || null;
      const agentId = form.elements.namedItem('profile_agent_id');
      if (profileAgent && agentId) {
        const enabled = form.elements.namedItem('profile_agent_enabled');
        const greeting = form.elements.namedItem('profile_agent_greeting');
        const instructions = form.elements.namedItem('profile_agent_instructions');
        const profileResponse = await request('save_profile_agent', {
          profile_agent_id:Number(agentId.value || 0),
          profile_agent_enabled:Boolean(enabled?.checked),
          profile_agent_greeting:String(greeting?.value || ''),
          profile_agent_instructions:String(instructions?.value || '')
        });
        profileAgent = profileResponse.profile_agent || profileAgent;
      }

      state = { ...state, profile_agent:profileAgent };
      await window.VP3_PROFILE_DOORBELL_PA3_RUNTIME?.saveAvailability?.();
      renderState();
      setStatus('Chat settings saved.', 'success');
      window.setTimeout(closeModal, 450);
    } catch (error) {
      setStatus(error instanceof Error ? error.message : 'Could not save Chat settings.', 'error');
    } finally {
      busy = false;
      settingsBody?.removeAttribute('inert');
      saveButton.disabled = false;
      saveButton.textContent = 'Save settings';
    }
  }

  async function saveAgentVoiceToggle(toggle) {
    if (voiceBusy) {
      toggle.checked = !toggle.checked;
      return;
    }
    voiceBusy = true;
    const host = toggle.closest('.member-agent-voice-toggle');
    host?.setAttribute('data-saving', 'true');
    const requested = Boolean(toggle.checked);
    try {
      const response = await request('save_agent_voice', {agent_voice_enabled:requested});
      state = {...(state || {}), ok:true, agent_voice_allowed:response.agent_voice_allowed ?? state?.agent_voice_allowed ?? false, chat:response.chat || state?.chat || {}};
      applyRuntimeSettings(response.chat || {agent_voice_enabled:requested});
    } catch (error) {
      applyAgentVoice(!requested);
      window.dispatchEvent(new CustomEvent('stonefellow:agent-voice-error', {
        detail:{message:error instanceof Error ? error.message : 'Could not save Agent Voice.'}
      }));
    } finally {
      host?.removeAttribute('data-saving');
      voiceBusy = false;
    }
  }

  function ensureNotificationNextToProfile() {
    const actions = document.querySelector('.chat-topbar-actions');
    const notification = document.getElementById('chatNotificationMenu');
    const profile = document.getElementById('chatProfileMenu');
    if (!actions || !notification || !profile || notification.parentElement !== actions || profile.parentElement !== actions) return;
    if (notification.nextElementSibling !== profile) actions.insertBefore(notification, profile);
  }

  function installPlayerClose() {
    const player = document.getElementById('chatNowPlaying');
    if (!player || document.getElementById('chatNowPlayingClose')) return;
    const close = document.createElement('button');
    close.id = 'chatNowPlayingClose';
    close.className = 'chat-now-playing-close';
    close.type = 'button';
    close.setAttribute('aria-label', 'Close audio player');
    close.title = 'Close player';
    close.textContent = '×';
    close.addEventListener('click', () => {
      document.querySelectorAll('audio.chat-audio-player, audio.chat-audio-native').forEach(audio => {
        try { audio.pause(); } catch (error) {}
      });
      const volumePopover = document.getElementById('chatNowPlayingVolumePopover');
      const volumeButton = document.getElementById('chatNowPlayingVolumeButton');
      if (volumePopover) volumePopover.hidden = true;
      if (volumeButton) volumeButton.setAttribute('aria-expanded', 'false');
      player.hidden = true;
    });
    player.appendChild(close);
  }

  button?.addEventListener('click', () => openModal());
  modal.querySelector('.chat-settings-tabs')?.addEventListener('click', event => {
    const tab = event.target.closest('[data-chat-settings-tab]');
    if (tab) selectTab(tab.dataset.chatSettingsTab);
  });
  modal.querySelector('.chat-settings-tabs')?.addEventListener('keydown', event => {
    if (!event.target.matches('[data-chat-settings-tab]') || !['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) return;
    event.preventDefault();
    const tab = event.key === 'Home' ? 'general' : event.key === 'End' ? 'specialists' : selectedTab === 'general' ? 'specialists' : 'general';
    selectTab(tab, true);
  });
  modal.querySelectorAll('[data-close-chat-settings]').forEach(node => node.addEventListener('click', closeModal));
  form?.addEventListener('submit', saveSettings);
  document.addEventListener('change', event => {
    const toggle = event.target.closest?.('[data-agent-voice-toggle]');
    if (toggle) void saveAgentVoiceToggle(toggle);
  });
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && !modal.hidden) closeModal();
  });

  ensureAgentVoiceToggle();
  ensureNotificationNextToProfile();
  const topbar = document.querySelector('.chat-topbar-actions');
  if (topbar) new MutationObserver(() => {
    ensureAgentVoiceToggle();
    ensureNotificationNextToProfile();
  }).observe(topbar, { childList:true, subtree:true });
  installPlayerClose();
  window.VP3ChatSettings = Object.freeze({open:openModal,selectTab});
  window.dispatchEvent(new Event('vp3:chat-settings-ready'));
  void syncState(false);
})();
