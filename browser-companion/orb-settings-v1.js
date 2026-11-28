(() => {
  'use strict';
  const root=document.querySelector('[data-orb-settings]');if(!root)return;
  const status=document.createElement('p');status.setAttribute('role','status');root.append(status);
  const enabled=document.createElement('input');enabled.type='checkbox';const label=document.createElement('label');label.append(enabled,document.createTextNode(' Show the Agent on enabled websites'));root.append(label);
  const all=document.createElement('button');all.type='button';all.textContent='Allow Agent on all websites';root.append(all);
  const sites=document.createElement('div');root.append(sites);
  const info=document.createElement('p');info.textContent='The orb opens your Agent and selected-page actions. Page analysis starts when you ask. You can hide it on individual sites.';root.append(info);
  const message=async(type,extra={})=>{const r=await chrome.runtime.sendMessage({type,...extra});if(!r?.ok)throw Error(r?.error||'Orb settings are unavailable.');return r.value;};
  async function render(){const p=await message('orb_preferences');enabled.checked=p.enabled;sites.replaceChildren();for(const site of [...new Set([...p.sites,...p.hidden])]){const row=document.createElement('p');const name=document.createElement('span');name.textContent=site+(p.hidden.includes(site)?' · hidden':'');const button=document.createElement('button');button.type='button';button.textContent=p.hidden.includes(site)?'Show again':'Remove';button.onclick=async()=>{try{await message('orb_configure',{preferences:p.hidden.includes(site)?{site}:{remove:site}});await render();}catch(e){status.textContent=e.message;}};row.append(name,button);sites.append(row);}status.textContent=p.all?'Allowed sites: all websites permitted in Chrome.':'Enable a website using the VP3 toolbar menu.';}
  enabled.onchange=async()=>{try{await message('orb_configure',{preferences:{enabled:enabled.checked}});await render();}catch(e){status.textContent=e.message;}};
  all.onclick=async()=>{try{const allowed=await chrome.permissions.request({origins:['https://*/*','http://*/*']});if(!allowed){status.textContent='Website access was not granted.';return;}await message('orb_configure',{preferences:{all:true}});await render();}catch(e){status.textContent=e.message;}};
  render().catch(e=>{status.textContent=e.message;});
})();
