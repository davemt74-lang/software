(() => {
  const status = document.getElementById('menuStatus');
  let agentSite='';
  chrome.tabs.query({active:true,currentWindow:true}).then(t=>{try{const u=new URL(t[0]?.url||'');if(/^https?:$/.test(u.protocol)&&!u.username&&!u.password){agentSite=u.origin;document.getElementById('agentSite').disabled=false;}}catch{}});
  document.getElementById('showAgent').onclick=async()=>{try{const r=await chrome.runtime.sendMessage({type:'orb_show'});if(!r?.ok)throw Error(r?.error||'Open a normal webpage first.');window.close();}catch(e){failure(e);}};
  document.getElementById('agentSite').onclick=async()=>{try{if(!agentSite)throw Error('Open a normal webpage first.');const allowed=await chrome.permissions.request({origins:[new URL(agentSite).protocol+'//'+new URL(agentSite).hostname+'/*']});if(!allowed)throw Error('Website access was not granted.');const r=await chrome.runtime.sendMessage({type:'orb_configure',preferences:{site:agentSite}});if(!r?.ok)throw Error(r?.error||'Site settings were not saved.');window.close();}catch(e){failure(e);}};
  let busy = false;
  function failure(error) {status.textContent = String(error?.message || error);status.hidden = false;busy = false;document.querySelectorAll('button').forEach(button => {button.disabled = false;});}
  document.querySelectorAll('[data-capture]').forEach(button => button.addEventListener('click', async () => {
    if (busy) return;
    busy = true;document.querySelectorAll('button').forEach(button => {button.disabled = true;});
    try {
      const response = await chrome.runtime.sendMessage({type:'local_screenshot_start',mode:button.dataset.capture});
      if (!response?.ok) throw new Error(response?.error || 'Capture could not start.');
      window.close();
    } catch (error) {failure(error);}
  }));
  document.getElementById('openCompanion').addEventListener('click', async () => {
    try {
      const [tab] = await chrome.tabs.query({active:true,currentWindow:true});
      await chrome.sidePanel.open({tabId:tab.id});
      window.close();
    } catch (error) {failure(error);}
  });
})();
