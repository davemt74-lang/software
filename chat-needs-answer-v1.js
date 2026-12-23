(() => {
  'use strict';
  const tray = document.getElementById('chatNeedsAnswer');
  if (!tray) return;
  const button = tray.querySelector('button');
  const status = tray.querySelector('[role="status"]');
  let request, participant = 0, opening = false, denied = '', retryAt = 0;

  function scope() {
    const chat = window.STONEFELLOW_CHAT;
    const nav = window.STONEFELLOW_CHAT_CONTINUITY;
    if (document.hidden || participant || window.VP3ParticipantContinuity?.selectedContext?.()
        || !nav?.isReady() || nav.isRestoring() || !window.VP3TaskWorkspaceV1
        || !chat?.userId || Number(chat.agentId || 0) !== nav.agentId()) return null;
    return {owner:chat.userId, agent:nav.agentId(), cid:nav.conversationId()};
  }
  function clear() {
    request?.abort();
    request = null;
    tray.hidden = true;
    status.textContent = '';
  }
  async function refresh(open = false) {
    if (opening && !open) return;
    const current = scope();
    if (!current) { clear(); return; }
    const key = JSON.stringify([current.owner,current.agent,current.cid]);
    // An unchanged denied Chat must not hit this endpoint every 15 seconds.
    if (!open && key === denied && Date.now() < retryAt) return;
    request?.abort();
    const controller = new AbortController();
    request = controller;
    try {
      const data = await window.VP3TaskWorkspaceV1.request(current, {action:'replacement_pending'}, controller.signal);
      const live = scope();
      if (controller.signal.aborted || !live || current.cid !== live.cid || current.owner !== live.owner || current.agent !== live.agent) return;
      denied = '';
      tray.hidden = !(data.count > 0 && data.first);
      if (tray.hidden) return;
      button.textContent = 'Needs my answer (' + data.count + ')';
      if (open) {
        const nav = window.STONEFELLOW_CHAT_CONTINUITY;
        if (nav.isBusy?.()) { status.textContent = 'Wait for the current Chat response to finish.'; return; }
        status.textContent = '';
        const loaded = await nav.openConversation(data.first.conversation_id, {messageId:data.first.message_id});
        if (!loaded && !controller.signal.aborted) status.textContent = 'Could not open the request. Try again.';
      }
    } catch (error) {
      if (controller.signal.aborted) return;
      if (error.status === 403) {
        denied = key;
        retryAt = Date.now() + 300000;
      }
      if (open && ![401,403,404,419].includes(error.status)) status.textContent = 'Could not check requests. Try again.';
      else clear();
    }
  }
  button.addEventListener('click', async () => {
    if (opening) return;
    opening = true;
    button.disabled = true;
    try { await refresh(true); }
    finally { opening = false; button.disabled = false; void refresh(); }
  });
  const reload = () => { denied = ''; void refresh(); };
  window.addEventListener('stonefellow:chat-context-changing', clear);
  window.addEventListener('pagehide', clear);
  window.addEventListener('vp3:participant-task-context', event => {
    participant = Number(event.detail?.participant_id) || 0;
    clear(); reload();
  });
  window.addEventListener('vp3:participant-selection-changed', () => { clear(); reload(); });
  for (const event of ['pageshow','focus','vp3:chat-context-ready','vp3:task-record-changed']) window.addEventListener(event,reload);
  document.addEventListener('visibilitychange', () => document.hidden ? clear() : reload());
  window.setInterval(() => void refresh(), 15000);
  reload();
})();
