window.VP3AdOfferActions = function (csrf, isOwnChat) {
  'use strict';
  const savedAdOffers = new Map();
  document.addEventListener('click', async event => {
    const button = event.target.closest?.('button[data-ad-offer]');
    if (!button || button.disabled) return;
    if (!isOwnChat()) return;
    const token = button.dataset.adOffer;
    const status = button.nextElementSibling;
    const endpoint = new URL('ad-offer.php', location.href);
    endpoint.searchParams.set('p', token);
    button.disabled = true;
    status.textContent = '';
    try {
      const response = await fetch(endpoint, {method:'POST', credentials:'same-origin', redirect:'error',
        body:new URLSearchParams({csrf_token:csrf})});
      if (!response.ok) throw new Error('Save failed');
      const {label} = await response.json();
      if (!['In Inbox','In Considering'].includes(label)) throw new Error('Unknown offer state');
      savedAdOffers.set(token, label);
      button.textContent = label;
      window.dispatchEvent(new Event('vp3-ad-offer-saved'));
    } catch (_) {
      button.disabled = false;
      status.textContent = 'Could not save this offer. Try again.';
    }
  });

  return function offerButton(endpoint, action) {
    const token = endpoint.searchParams.get('p') || '';
    if (!/^[a-f0-9]{32}$/.test(token) || !isOwnChat()) return '';
    const label = action.label === 'In Inbox' ? action.label : savedAdOffers.get(token) || action.label;
    const saved = label === 'In Inbox' || label === 'In Considering';
    const buttonLabel=saved || label==='Save to Considering' ? label : 'Save offer to Inbox';
    return '<button type="button" class="chat-agent-action-button" data-ad-offer="'+token+'"'+(saved?' disabled':'')+'>'+buttonLabel+'</button><span role="status"></span>';
  };
};
