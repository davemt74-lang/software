/* Keep workspace controls available without occupying the conversation canvas. */
(() => {
  'use strict';
  const shell = document.getElementById('chatComposerShell');
  const form = document.getElementById('chatForm');
  const input = document.getElementById('chatInput');
  if (!shell || !form || !input || document.getElementById('chatToolsButton')) return;

  const button = document.createElement('button');
  button.id = 'chatToolsButton';
  button.type = 'button';
  button.textContent = '+';
  button.title = 'Chat tools';
  button.setAttribute('aria-label', 'Chat tools');
  button.setAttribute('aria-expanded', 'false');
  button.setAttribute('aria-controls', 'chatToolsPanel');
  button.setAttribute('aria-haspopup', 'dialog');
  form.insertBefore(button, input);

  const panel = document.createElement('section');
  panel.id = 'chatToolsPanel';
  panel.hidden = true;
  panel.setAttribute('role', 'dialog');
  panel.setAttribute('aria-label', 'Chat tools');
  const header = document.createElement('header');
  const title = document.createElement('strong');
  title.textContent = 'Chat tools';
  const close = document.createElement('button');
  close.type = 'button';
  close.textContent = '×';
  close.setAttribute('aria-label', 'Close chat tools');
  header.append(title, close);
  const content = document.createElement('div');
  content.id = 'chatToolsContent';
  header.className = 'chat-tools-header';
  panel.append(header, content);
  shell.appendChild(panel);

  const quick = document.createElement('div');
  quick.id = 'chatToolsQuickActions';
  quick.setAttribute('role', 'group');
  quick.setAttribute('aria-label', 'Quick actions');

  function contactLink(label, path) {
    const link = document.createElement('a');
    link.textContent = label;
    link.href = path;
    link.target = '_blank';
    link.rel = 'noopener';
    return link;
  }
  const newContact = document.createElement('button');
  newContact.type = 'button';
  newContact.textContent = '+ New contact / Scan card';
  newContact.setAttribute('aria-expanded', 'false');
  newContact.setAttribute('aria-controls', 'chatContactChoices');
  quick.append(contactLink('My Contact QR code', 'my-contact-qr.php'), newContact);
  const choices = document.createElement('div');
  choices.id = 'chatContactChoices';
  choices.setAttribute('role', 'group');
  choices.setAttribute('aria-label', 'Add a contact');
  choices.hidden = true;
  choices.append(contactLink('Enter contact manually', 'contacts.php?new_contact=1'),
    contactLink('Scan a business card', 'companion-tools.php?mode=scan'));
  function showChoices(show) {
    choices.hidden = !show;
    newContact.setAttribute('aria-expanded', String(show));
    if (show) choices.firstElementChild.focus();
  }
  newContact.addEventListener('click', () => showChoices(choices.hidden));
  const team = document.createElement('div');
  team.id = 'chatTeamTools';
  const connections = document.createElement('div');
  connections.id = 'chatConnectionTools';
  const advanced = document.createElement('details');
  advanced.id = 'chatAdvancedTools';
  const summary = document.createElement('summary');
  summary.textContent = 'Knowledge & workbench';
  advanced.append(summary);
  content.append(quick, choices, team, connections, advanced);
  window.VP3CompanionRemoteHost?.mount(quick);

  function setOpen(open, restoreFocus = false) {
    panel.hidden = !open;
    button.setAttribute('aria-expanded', String(open));
    if (open) close.focus();
    else {
      panel.dispatchEvent(new Event('vp3:chat-tools-close'));
      showChoices(false);
      advanced.open = false;
      if (restoreFocus) button.focus();
    }
  }

  // These modules retain their event handlers, selected scope and review state.
  // Observe direct children only: moving a panel must not rebuild any module.
  const docks = [
    [quick, '.vp3-image-upload-button,.vp3-image-upload-tool,[data-soundcheck],.vp3-workbench-launch,.vp3-chat-advertising'],
    [team, '.vp3-agent-teams-a3,.vp3-chat-task-mode'],
    [connections, '.vp3-connected-sites,.vp3-chat-gmail'],
    [advanced, '.chat-knowledge-scope-v162,.project-knowledge-r5,.project-knowledge-r6,.project-knowledge-r7,.knowledge-actions-r8']
  ];
  function dockTools() {
    for (const child of [...shell.children, ...content.children]) {
      if (child.matches('[data-initiative-workbench-launch]')) advanced.append(child);
      else if (child.matches('.vp3-chat-research') && child.parentNode === shell) content.prepend(child);
      else {
        const dock = docks.find(([, selector]) => child.matches(selector));
        if (dock) dock[0].append(child);
      }
    }
    advanced.hidden = advanced.childElementCount === 1;
  }
  dockTools();
  const observer = new MutationObserver(dockTools);
  observer.observe(shell, {childList: true});
  observer.observe(content, {childList: true});

  button.addEventListener('click', () => setOpen(panel.hidden));
  close.addEventListener('click', () => setOpen(false, true));
  document.addEventListener('pointerdown', event => {
    if (!panel.hidden && !panel.contains(event.target) && !button.contains(event.target)) setOpen(false);
  });
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && !panel.hidden) {
      event.preventDefault();
      setOpen(false, true);
    }
  });
  form.addEventListener('submit', () => {
    // Explicit Chrome research presents its consent review inside these tools.
    const chat = window.STONEFELLOW_CHAT_CONTINUITY_V87 || window.STONEFELLOW_CHAT_CONTINUITY;
    const privateTurn = /^\s*\/(?:capture|emails|github|images|marketing|product)(?:\s|$)/i.test(input.value)
      || window.VP3ChatSources?.hasSelection?.() || window.VP3ImageComposer?.hasSelection?.() || chat?.hasGmailCaptureDraft?.();
    setOpen(!privateTurn && document.getElementById('vp3ChatTaskMode')?.value === 'chrome');
  }, true);
  window.addEventListener('vp3:initiative-workbench-open', () => setOpen(false));
  window.addEventListener('vp3:chat-route', event => {
    if (['review', 'failed'].includes(event.detail?.state)) setOpen(true);
  });
  // Keep only bounded status codes in memory; never persist message/transcript data.
  const diagnostics=[];
  function renderDiagnostics(body) {
    if(!body || !diagnostics.length)return;
    let host=body.querySelector('#chatSessionDiagnostics');
    if(!host){host=document.createElement('details');host.id='chatSessionDiagnostics';body.appendChild(host);}
    host.replaceChildren();const summary=document.createElement('summary');summary.textContent='Chat session diagnostics';host.appendChild(summary);
    for(const entry of diagnostics){const row=document.createElement('p');row.textContent=`${entry.time} · ${entry.state} · ${entry.code}`;host.appendChild(row);}
  }
  window.VP3ChatDiagnostics=Object.freeze({renderBrain:renderDiagnostics});
  window.addEventListener('stonefellow:chat-diagnostic',event=>{
    const detail=event.detail || {};
    diagnostics.unshift({time:new Date().toISOString(),state:String(detail.state||'status').slice(0,40),code:String(detail.code||'').slice(0,80)});
    diagnostics.splice(10);
    const body=document.querySelector('#chatNotificationDrawer [data-notification-tab="brain"].active')?.closest('#chatNotificationDrawer')?.querySelector('[data-notification-drawer-body]');
    if(body)renderDiagnostics(body);
  });
  window.addEventListener('pagehide', () => observer.disconnect(), {once: true});
})();
