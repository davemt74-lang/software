// A neutral server message identifies each connection. Keep the revocable projection
// in the current private Chat only, never in message text, storage, or the activity hub.
window.VP3ConnectionCardV1 = function (options) {
  'use strict';
  const {config, key, role, prefix, label, dialogId, detail, status,
    changeEvent, activationKey, marker, present} = options;
  const rail = window.VP3ChatSpecialists;
  const thread = document.getElementById('chatThread');
  if (!config?.endpoint || !config.csrf || !rail || !thread || document.getElementById(dialogId)) return;

  const continuity = () => window.STONEFELLOW_CHAT_CONTINUITY;
  const owner = config.ownerId, agent = config.agentId;
  let participant = 0, suspended = false, revoked = false, away = false;
  let connected = config.connected === true;
  const roleActive = state => state?.ready === true && state.specialists?.some(
    entry => entry.id === role && entry.active === true && entry.rail_visible === true);
  const initialRoster = window.VP3SpecialistManagement?.snapshot?.();
  let roleVisible = !initialRoster || roleActive(initialRoster.state);
  let current = null, card = null, opener = null, request = null, timer, recovered = 0;
  let intersecting = false, scopeId = null;

  // All account data is written as text. Only server-configured URLs are links.
  function node(tag, className, text) {
    const el = document.createElement(tag);
    if (className) el.className = prefix + className + ' vp3-cc-' + className;
    if (text != null) el.textContent = String(text);
    return el;
  }
  function button(label, action, handler) {
    const el = node('button', action, label);
    el.type = 'button';
    el.setAttribute('data-' + key + '-' + action, '');
    el.addEventListener('click', handler);
    return el;
  }
  function link(label, href) {
    const el = node('a', 'link', label);
    el.href = href;
    el.target = '_blank';
    el.rel = 'noopener noreferrer';
    return el;
  }
  function timestamp(seconds, short = false) {
    const date = new Date(seconds * 1000);
    if (!seconds || !Number.isFinite(+date)) return '';
    return date.toLocaleString(undefined, {month:short ? undefined : 'short', day:short ? undefined : 'numeric',
      hour:'numeric', minute:'2-digit'});
  }

  const display = present({node,button,link,timestamp,settings});
  const dialog = node('dialog','dialog');
  dialog.id = dialogId;
  dialog.setAttribute('aria-labelledby', dialogId + 'Title');
  const bar = node('div', 'bar');
  const title = node('h2', '', label);
  title.id = dialogId + 'Title';
  const refresh = button('Refresh', 'refresh', () => sync());
  const close = button('×', 'close', () => dialog.close());
  close.setAttribute('aria-label', 'Close ' + label);
  bar.append(title, refresh, close);
  const content = node('div', 'content');
  const notice = node('div', 'notice');
  notice.setAttribute('role', 'status');
  dialog.append(bar, notice, content);
  document.body.append(dialog);
  const launcher = () => document.querySelector('[data-chat-specialist="'+key+'"]');
  function publish() {
    if (!roleVisible) return;
    rail.update(key,{type:key,label,presence:true,inline:false,keepLauncher:true,dialogId,
      state:'idle',status:status(connected),detail,viewLabel:'Open ' + label,onView:open});
  }
  function open(trigger, focusReturn) {
    if (!roleVisible || activeScope() === null || activeScope() !== scopeId) return false;
    opener = focusReturn || trigger || document.activeElement;
    if (!dialog.open) dialog.showModal();
    launcher()?.setAttribute('aria-expanded','true');
    drawDialog();
    void sync();
    return true;
  }
  dialog.addEventListener('click', event => {
    if (event.target !== dialog) return;
    const box = dialog.getBoundingClientRect();
    if (event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom) dialog.close();
  });
  dialog.addEventListener('close', () => {
    launcher()?.setAttribute('aria-expanded','false');
    content.replaceChildren();
    if (opener?.isConnected) opener.focus();
    opener = null;
    schedule();
  });
  function settings() {
    opener = null;
    if (dialog.open) dialog.close();
    window.VP3SpecialistManagement?.open?.(role);
  }
  function drawDialog() {
    if (!dialog.open) return;
    content.replaceChildren();
    const nav = node('div', 'nav');
    display.dialog(current,content,nav);
    content.append(nav);
  }

  // Only the server identifies the persisted assistant post for the current link.
  const observer = new IntersectionObserver(entries => {
    for (const entry of entries) if (entry.target === card) intersecting = entry.isIntersecting;
    schedule();
  });
  function removeCard() {
    if (!card) return;
    observer.unobserve(card);
    card.remove();
    card = null;
    intersecting = false;
  }
  function drawCard(update = false) {
    const feed = current?.feed, cid = activeScope();
    if (!current?.linked || current.state !== 'linked' || (current.enabled && !display.ready(current)) || !feed || cid !== scopeId || cid == null ||
        feed.agent_id !== agent || feed.conversation_id !== cid || !Number.isSafeInteger(feed.message_id) || feed.message_id < 1) {
      removeCard();
      return;
    }
    const host = thread.querySelector('.message.assistant[data-chat-message-role="assistant"][data-chat-conversation-id="' +
      cid + '"][data-chat-message-id="' + feed.message_id + '"] .message-body');
    if (!host) {
      removeCard();
      if (recovered !== feed.message_id && continuity()?.recoverSavedPost) {
        recovered = feed.message_id;
        continuity().recoverSavedPost(cid, feed.message_id).then(ok => { if (ok) drawCard(); }).catch(() => {});
      }
      return;
    }
    // Hydration can extend the final message below the composer. Follow only
    // readers already at the end and preserve the position of anyone catching up.
    const atEnd = thread.dataset.view === 'chat' && thread.scrollHeight - thread.scrollTop - thread.clientHeight <= 32;
    if (card?.parentElement !== host || card.dataset.enabled !== String(current.enabled)) {
      removeCard();
      card = node('section','card');
      card.setAttribute('data-' + key + '-card','');
      card.setAttribute('aria-label',label);
      card.dataset.enabled = String(current.enabled);
      if (current.enabled) {
        const view = button('Open ' + label, 'open', event => open(event.currentTarget));
        view.setAttribute('aria-haspopup','dialog');
        view.setAttribute('aria-controls',dialog.id);
        card.append(display.summary(current,false), view);
      } else display.inactive(card,current);
      host.append(card);
      observer.observe(card);
    } else if (update && current.enabled) card.firstElementChild.replaceWith(display.summary(current,false));
    if (atEnd) thread.scrollTop = thread.scrollHeight;
  }
  function schedule() {
    clearTimeout(timer);
    if (connected && roleVisible && current?.enabled !== false && !away && !document.hidden && (dialog.open || (card?.isConnected && intersecting))) {
      timer = setTimeout(() => sync(),45000);
    }
  }
  function activeScope() {
    const chat = window.STONEFELLOW_CHAT, context = continuity();
    if (suspended || revoked || participant || window.VP3ParticipantContinuity?.selectedContext?.()
      || !context || context.isPrivateOwner?.() === false || context.isRestoring?.() || context.isReady?.() === false
      || Number(chat?.userId) !== owner || Number(chat?.agentId || 0) !== agent
      || context.agentId?.() !== agent) return null;
    const id = context.conversationId();
    return Number.isSafeInteger(id) && id >= 0 ? id : null;
  }
  function clear() {
    clearTimeout(timer);
    request?.abort();
    request = null;
    current = null;
    removeCard();
    content.replaceChildren();
    notice.textContent = '';
    refresh.disabled = false;
  }
  function reset() {
    clear();
    if (dialog.open) {
      opener = null;
      dialog.close();
    }
    rail.remove(key);
    scopeId = null;
    recovered = 0;
  }
  async function sync() {
    const cid = activeScope();
    if (cid == null || cid !== scopeId || away || document.hidden || request) return;
    clearTimeout(timer);
    const token = request = new AbortController();
    refresh.disabled = true;
    notice.textContent = 'Checking ' + label + '…';
    try {
      const response = await fetch(config.endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',
        signal:token.signal, body:new URLSearchParams({action:'sync',csrf_token:config.csrf,owner_id:owner,agent_id:agent,conversation_id:cid})});
      if ([401,403,419].includes(response.status)) {
        if (request === token) reset();
        return;
      }
      const data = await response.json();
      if (request !== token) return;
      if (cid !== activeScope()) { reset(); return; }
      if (!response.ok || data?.ok !== true || data.owner_id !== owner || data.agent_id !== agent || data.conversation_id !== cid) {
        throw new Error('Could not verify connection.');
      }
      const enabled = data[activationKey] === true;
      connected = data.linked === true && data.state === 'linked';
      if (!roleVisible && enabled) {
        // A linked specialist may just have been activated in a different tab.
        // Do not present any private details until the roster agrees.
        if (role === key) void window.VP3SpecialistManagement?.refresh?.({quiet:true});
        return;
      }
      current = connected && enabled ? {...data,enabled} : {
        linked:connected, state:data.state, enabled, feed:connected ? data.feed : null,
        can_enable:data.can_enable === true, reason:data.reason
      };
      publish();
      notice.textContent = '';
      drawDialog();
      drawCard(true);
    } catch {
      if (request !== token) return;
      current = null;
      removeCard();
      notice.textContent = 'Unable to check ' + label + '. Refresh to try again.';
      drawDialog();
    } finally {
      if (request === token) {
        refresh.disabled = false;
        request = null;
        schedule();
      }
    }
  }
  function enter() {
    const id = activeScope();
    if (id === scopeId) return;
    reset();
    if (id == null) return;
    scopeId = id;
    publish();
    if (connected) void sync();
  }
  function revalidate() {
    if (activeScope() !== scopeId) return enter();
    clear();
    void sync();
  }
  function pause() {
    away = true;
    clear();
  }
  function resume() {
    if (document.hidden || !away) return;
    away = false;
    revalidate();
  }
  window.addEventListener('vp3:chat-context-ready',enter);
  window.addEventListener('vp3:chat-conversation-bound',enter);
  window.addEventListener('stonefellow:chat-context-changing',reset);
  window.addEventListener('vp3:chat-access-changed',() => { revoked = true; reset(); });
  window.addEventListener('vp3:participant-selection-changed',enter);
  window.addEventListener('vp3:participant-task-context',event => { participant = Number(event.detail?.participant_id)||0; enter(); });
  window.addEventListener(changeEvent,revalidate);
  window.addEventListener('vp3:chat-history-updated',() => drawCard());
  window.addEventListener('vp3:chat-message-persisted',event => {
    const el = event.detail?.element;
    if (current?.feed && Number(el?.dataset.chatMessageId) === current.feed.message_id) queueMicrotask(() => drawCard());
    else if (marker && el?.querySelector('.message-text')?.textContent === marker) {
      // A fresh confirmation can arrive while this page stays open. This hint
      // triggers a read only. It never authorizes a card or selects its target.
      queueMicrotask(() => void sync());
    }
  });
  window.addEventListener('vp3:specialist-management-updated',event => {
    if (event.detail?.ownerBinding !== window.STONEFELLOW_SPECIALIST_MANAGEMENT?.ownerBinding) return;
    const visible = roleActive(event.detail?.state);
    if (visible !== roleVisible) {
      roleVisible = visible;
      reset();
      enter();
    }
  });
  window.addEventListener('pagehide',() => { suspended = true; reset(); });
  window.addEventListener('pageshow',() => { suspended = false; away = false; enter(); });
  window.addEventListener('blur',pause);
  window.addEventListener('focus',resume);
  document.addEventListener('visibilitychange',() => document.hidden ? pause() : resume());
  enter();
};
