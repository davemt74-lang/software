(() => {
  const click = new URL(location.href).searchParams.get('vp3_click');
  if (!/^[a-f0-9]{32}$/.test(click || '')) return;
  const root = window.Shopify?.routes?.root || '/';
  const write = () => fetch(root+'cart/update.js', {
    method:'POST', credentials:'same-origin', keepalive:true,
    headers:{'Content-Type':'application/json'}, body:JSON.stringify({attributes:{vp3_click:click}})
  }).then(response => { if (!response.ok) throw new Error('Cart update failed'); });
  write().catch(() => setTimeout(() => write().catch(() => {}), 800));
})();
