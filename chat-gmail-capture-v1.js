(() => {
  'use strict';
  if (window.VP3GmailCaptureChatV1) return;
  const id = value => typeof value === 'string' && /^[a-f0-9]{32}$/.test(value);
  const text = (value, max = 6000) => typeof value === 'string' ? Array.from(value).slice(0, max).join('') : '';
  const node = (tag, value = '', className = '') => {
    const el = document.createElement(tag); el.textContent = value;
    if (className) el.className = className;
    return el;
  };
  function button(label, run) {
    const el = node('button', label); el.type = 'button';
    el.addEventListener('click', event => { if (event.isTrusted) run?.(event, el); });
    return el;
  }
  function safeHref(value) {
    if (typeof value !== 'string' || value.length > 1800) return null;
    try {
      const url = new URL(value, location.href);
      return url.origin === location.origin && !url.username && !url.password && ['http:', 'https:'].includes(url.protocol) ? url.href : null;
    } catch { return null; }
  }
  function passage(parent, label, value) {
    if (!value) return;
    const section = node('div', '', 'vp3-gmail-capture-passage');
    section.append(node('strong', label), node('p', value)); parent.append(section);
  }
  const labels = {calendar:'Calendar',reminder:'Reminder',task:'Task',chat:'Finding',agent:'Agent',reply:'Reply email',research:'Research',amazon:'Amazon search'};
  const states = {completed:'Completed',created:'Created',saved:'Saved',open:'Open',active:'Active',scheduled:'Scheduled',
    cancelled:'Cancelled',canceled:'Cancelled',done:'Completed',deleted:'Deleted',failed:'Failed',pending:'Waiting',processing:'Processing',
    prepared:'Prepared',opened:'Search opened',unavailable:'Unavailable',answered:'Answered',unconfirmed:'Unconfirmed',not_verified:'Not verified'};
  const replyStates={write_queued:'Preparing reply',writing:'Writing reply',prepared:'Reply draft ready',write_failed:'Reply writing needs review',
    sending:'Reply send not yet confirmed',sent:'Reply sent',discarded:'Reply discarded',answered:'Already answered',stale:'New email needs review',
    source_check:'Email thread needs checking',drafting:'Preparing reply',failed:'Reply send needs review',expired:'Reply review expired',unavailable:'Reply unavailable'};
  function actionNode(action, options) {
    const row = node('li', '', 'vp3-gmail-capture-action');
    row.dataset.gmailCaptureAction = text(action.kind, 24);
    const head = node('div', '', 'vp3-gmail-capture-action-heading'), status = node('span'), title = node('p');
    const showHeading = value => {
      status.textContent = value.available === false ? 'Unavailable' : action.kind==='reply'
        ? value.manual_only&&value.status==='prepared'?'Manual reply draft':replyStates[value.status]||text(value.status,60)||'Reply needs review'
        : states[value.status] || text(value.status, 60) || 'Saved';
      title.textContent = text(value.title, 250); title.hidden = !title.textContent;
    };
    head.append(node('strong', labels[action.kind] || 'Action'), status); row.append(head, title); showHeading(action);
    const exactNative = ['task','reminder'].includes(action.kind) && Number.isSafeInteger(action.record_id) && action.record_id > 0;
    if (exactNative && action.available !== false && options.onRead && typeof action.id === 'string') {
      const details = node('details'), body = node('div', '', 'vp3-gmail-capture-native-detail');
      const heading = node('summary', action.kind === 'task' ? 'View task' : 'View reminder');
      details.append(heading,body); row.append(details); let revision = 0;
      details.addEventListener('toggle', async () => {
        const ticket = ++revision; if (!details.open) return;
        body.replaceChildren(node('p','Loading current details…'));
        try {
          const card = await options.onRead(options.captureId);
          if (ticket !== revision || !details.open || !details.isConnected) return;
          const current = card?.available !== false && card?.capture_id === options.captureId && Array.isArray(card.actions)
            ? card.actions.find(value => value?.id === action.id && value.kind === action.kind && value.record_id === action.record_id) : null;
          if (!current || current.available === false) {
            showHeading({available:false,title:action.kind === 'task' ? 'Task unavailable' : 'Reminder unavailable'});
            body.replaceChildren(node('p','This saved record is no longer available.')); return;
          }
          showHeading(current); body.replaceChildren(node('p',text(current.title,250)));
          body.append(node('p',states[current.status] || text(current.status,60) || 'Saved','vp3-gmail-capture-hint'));
          if (current.detail) body.append(node('p',text(current.detail,10000)));
        } catch {
          if (ticket !== revision || !details.open || !details.isConnected) return;
          showHeading({status:'not_verified',title:action.kind === 'task' ? 'Task not verified' : 'Reminder not verified'});
          body.replaceChildren(node('p','The current record could not be verified. Close and reopen these details to try again.'));
        }
      });
    } else if (action.detail) {
      const details = node('details'); details.append(node('summary', action.kind === 'chat' ? 'View finding' : 'View details'), node('p', text(action.detail,10000))); row.append(details);
    }
    if (action.kind!=='reply' && ['failed','unconfirmed'].includes(action.status) && options.onOpen) {
      row.append(button('Review and retry', event => options.onOpen(options.captureId,event)));
    }
    if (action.kind==='reply'&&action.available!==false&&id(action.draft_id)&&options.onReplyDraft) {
      row.append(button(action.status==='sent'?'View sent reply':'Open reply',event=>options.onReplyDraft(action,options.card,event)));
      return row;
    }
    if (action.available !== false) {
      const targetId = Number(action.assistant_message_id || action.message_id || (['agent','research','chat'].includes(action.kind) && !(action.kind === 'chat' && action.record_id === options.cardMessageId) ? action.record_id : 0));
      const href = safeHref(action.href);
      if (Number.isSafeInteger(targetId) && targetId > 0 && options.onMessage) {
        row.append(button(action.kind === 'research' ? 'View result' : action.kind === 'chat' ? 'View finding' : 'View response', (_, trigger) => options.onMessage(targetId, trigger)));
      } else if (href && !(action.kind === 'chat' && action.record_id === options.cardMessageId)) {
        const link = node('a', action.kind === 'calendar' ? 'Open event' : 'Open result');
        link.href = href; link.target = '_blank'; link.rel = 'noopener noreferrer'; row.append(link);
      }
    }
    return row;
  }
  function mount(host, card, options = {}) {
    if (!(host instanceof Element) || !card || !id(card.capture_id)) return false;
    const root = node('section', '', 'vp3-gmail-capture-card');
    root.dataset.gmailCaptureCard = card.capture_id;
    root.setAttribute('aria-label', options.draft ? 'Attached email capture' : 'Email capture and actions');
    const heading = node('div', '', 'vp3-gmail-capture-heading');
    heading.append(node('strong', options.draft ? 'Attached email capture' : 'Email capture'));
    if (options.draft && options.onRemove) heading.append(button('Remove capture', options.onRemove));
    root.append(heading);
    if (card.available === false) {
      root.append(node('p', card.loading ? 'Restoring the attached email capture…' : 'This email capture is no longer available in this Chat.'));
      host.replaceChildren(root); return true;
    }
    root.append(node('h4', text(card.subject, 500) || '(No subject)'));
    if (card.from) root.append(node('p', 'From: ' + text(card.from, 500), 'vp3-gmail-capture-from'));
    const selected = text(card.selected_text), extracted = text(card.extracted_text, 12000), note = text(card.note, 4096), summary = text(card.summary, 6000);
    const preview = selected || extracted || note;
    if (preview) root.append(node('p', text(preview,220) + (Array.from(preview).length > 220 ? '…' : ''), 'vp3-gmail-capture-excerpt'));
    const fillSelection = target => {
      passage(target, 'Selected email text', selected);
      if (extracted && extracted.trim() !== selected.trim()) passage(target, 'Text read from the captured area', extracted);
      passage(target, 'Your annotation', note); passage(target, 'Saved interpretation', summary);
      if (!selected && !extracted && !note && !summary) target.append(node('p', 'The saved area has no readable text. Open the email to review the selection.'));
    };
    if (options.draft) {
      const dialog = node('dialog','','vp3-gmail-capture-selection-dialog'); dialog.setAttribute('aria-label','Captured email selection');
      const header = node('header'); header.append(node('h3','Captured email selection'),button('Close selection',()=>dialog.close()));
      dialog.append(header,node('h4',text(card.subject,500)||'(No subject)'));if(card.from)dialog.append(node('p','From: '+text(card.from,500)));fillSelection(dialog);
      root.append(button('View selection',()=>{ if(root.isConnected&&!dialog.open)dialog.showModal(); }),dialog);
    } else {
      const details = node('details', '', 'vp3-gmail-capture-selection');
      details.append(node('summary', 'View selection')); fillSelection(details); root.append(details);
    }
    if (options.route === 'research') root.append(node('p', 'Research uses your reviewed public search topic.', 'vp3-gmail-capture-hint'));
    const controls = node('div', '', 'vp3-gmail-capture-controls');
    if (options.onOpen) controls.append(button('Open email', event => options.onOpen(card.capture_id, event)));
    if (!options.draft && options.onAsk) controls.append(button('Ask about this capture', event => options.onAsk(card, event)));
    if (!options.draft && options.onReply) controls.append(button('Draft reply about this capture', event => options.onReply(card,event)));
    if (!options.draft && options.onRefresh) controls.append(button('Refresh results', (_, trigger) => options.onRefresh(card.capture_id, trigger)));
    root.append(controls);
    if (!options.draft && Array.isArray(card.actions) && card.actions.length) {
      const list = node('ul', '', 'vp3-gmail-capture-actions');
      for (const action of card.actions.slice(0, 40)) if (action && typeof action === 'object') list.append(actionNode(action, {...options,card,captureId:card.capture_id,cardMessageId:card.chat_message_id}));
      root.append(list);
    }
    host.replaceChildren(root); return true;
  }
  function reference(host, ref, options = {}) {
    if (!(host instanceof Element) || !ref || !id(ref.capture_id)) return false;
    const root = node('div', '', 'vp3-gmail-capture-reference'); root.dataset.gmailCaptureRef = ref.capture_id;
    if (ref.available === false) root.append(node('span', 'Email capture unavailable'));
    else {
      root.append(button('View email capture', event => options.onView?.(ref, event)));
      if (ref.subject) root.append(node('span', text(ref.subject, 140)));
    }
    host.replaceChildren(root); return true;
  }
  window.VP3GmailCaptureChatV1 = Object.freeze({mount,reference});
  window.dispatchEvent(new Event('vp3:gmail-capture-chat-ready'));
})();
