const VP3_DEFAULT_BASE = 'https://vp3.me';
const VP3_CONTRACT_VERSION = '1';
const VP3_EXTENSION_VERSION = '22.26.1';
const VP3_MEDIA_CLIP_MAX_SECONDS = 90;
importScripts('screenshots-store.js', 'screenshots-worker.js', 'chat-research-worker.js', 'page-reading-v1.js', 'on-page-orb-worker-v1.js', 'automatic-reading-worker-v1.js');

const storage = {
  async get(keys = null) { return chrome.storage.local.get(keys); },
  async set(values) { return chrome.storage.local.set(values); },
  async remove(keys) { return chrome.storage.local.remove(keys); }
};

// Serialize only local credential mutations, never an interactive login/network wait.
let connectionMutation = Promise.resolve();
let connectionGeneration = 0;
let connectionFlowActive = false;
function withConnectionMutation(action) {
  const result = connectionMutation.then(action, action);
  connectionMutation = result.catch(() => {});
  return result;
}
async function connectionContext() {
  const state = await storage.get(['device_token', 'base_url']);
  const token = String(state.device_token || '').trim().toLowerCase();
  if (!/^[a-f0-9]{64}$/.test(token)) throw new Error('Connect this browser to VP3 first.');
  return {token, base_url: cleanBaseUrl(state.base_url || VP3_DEFAULT_BASE)};
}
async function connectionStillCurrent(context) {
  const state = await storage.get(['device_token', 'base_url']);
  return state.device_token === context.token && cleanBaseUrl(state.base_url || VP3_DEFAULT_BASE) === context.base_url;
}

function cleanBaseUrl(value) {
  const raw = String(value || VP3_DEFAULT_BASE).trim().replace(/\/+$/, '');
  let parsed;
  try { parsed = new URL(raw); } catch { throw new Error('Enter a valid VP3 URL.'); }
  const local = parsed.hostname === 'localhost' || parsed.hostname === '127.0.0.1';
  if (parsed.protocol !== 'https:' && !(local && parsed.protocol === 'http:')) {
    throw new Error('VP3 must use HTTPS. HTTP is allowed only for localhost development.');
  }
  if (parsed.username || parsed.password || parsed.search || parsed.hash) throw new Error('VP3 URL must contain only the site origin and installation folder.');
  const path = parsed.pathname.replace(/\/+$/, '');
  let decoded;try{decoded=decodeURIComponent(path);}catch(_){throw new Error('VP3 site path is invalid.');}
  if (/%2f|%5c|%00/i.test(path) || /[\\\x00-\x1f]/.test(decoded)) throw new Error('VP3 site path is invalid.');
  return parsed.origin + path;
}

function apiUrl(base, path) { return `${cleanBaseUrl(base)}${path}`; }
function uuid() { return crypto.randomUUID(); }
function utf8Limit(value, maxBytes) {
  const text = String(value || '');
  const encoder = new TextEncoder();
  if (encoder.encode(text).length <= maxBytes) return text;
  let bytes = 0;
  let result = '';
  for (const character of text) {
    const size = encoder.encode(character).length;
    if (bytes + size > maxBytes) break;
    bytes += size;
    result += character;
  }
  return result;
}

function secondsLabel(value) {
  const seconds = Math.max(0, Math.floor(Number(value || 0)));
  const minutes = Math.floor(seconds / 60);
  return `${minutes}:${String(seconds % 60).padStart(2, '0')}`;
}

function base64UrlJson(value) {
  const bytes = new TextEncoder().encode(JSON.stringify(value || {}));
  let binary = '';
  for (const byte of bytes) binary += String.fromCharCode(byte);
  return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
}

function dataUrlBytes(dataUrl) {
  const match = /^data:([^;,]+);base64,(.+)$/i.exec(String(dataUrl || ''));
  if (!match) throw new Error('Captured media is invalid.');
  const binary = atob(match[2]);
  const bytes = new Uint8Array(binary.length);
  for (let i = 0; i < binary.length; i += 1) bytes[i] = binary.charCodeAt(i);
  return { mime: match[1].toLowerCase(), bytes };
}

async function ensureInstallation() {
  const state = await storage.get(['installation_id']);
  if (state.installation_id) return state.installation_id;
  const installation_id = uuid();
  await storage.set({ installation_id });
  return installation_id;
}

async function config() {
  const state = await storage.get(['base_url']);
  return { base_url: cleanBaseUrl(state.base_url || VP3_DEFAULT_BASE) };
}

async function ensureOriginPermission(baseUrl, request = false) {
  const origin = `${new URL(cleanBaseUrl(baseUrl)).origin}/*`;
  if (origin === 'https://vp3.me/*') return true;
  const has = await chrome.permissions.contains({ origins: [origin] });
  if (has) return true;
  return request ? chrome.permissions.request({ origins: [origin] }) : false;
}

async function fetchJson(path, options = {}, boundBase = null) {
  const { base_url } = boundBase ? {base_url: cleanBaseUrl(boundBase)} : await config();
  const allowed = await ensureOriginPermission(base_url);
  if (!allowed) {const error=new Error('Chrome site permission is missing. Open extension Settings and save the VP3 site to grant access.');error.code='site_permission_required';throw error;}
  const headers = new Headers(options.headers || {});
  headers.set('X-VP3-Extension-Version', VP3_EXTENSION_VERSION);
  headers.set('X-VP3-Contract-Version', VP3_CONTRACT_VERSION);
  if (options.json !== undefined) {
    headers.set('Content-Type', 'application/json');
    options.body = JSON.stringify(options.json);
  }
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), 125000);
  try {
  const response = await fetch(apiUrl(base_url, path), { ...options, headers, signal: controller.signal, cache: 'no-store', redirect: 'error' });
  let payload = null;
  try { payload = await response.json(); } catch {
    const error = new Error('The Cloud endpoint returned a page instead of JSON. Check the VP3 site URL, installation folder, login redirects, and deployed API files.');
    error.status=response.status;error.code='invalid_cloud_response';throw error;
  }
  if (!response.ok || !payload?.ok) {
    const message = payload?.error?.message || (typeof payload?.error==='string'?payload.error:'') || payload?.message || `VP3 request failed (${response.status}).`;
    const error = new Error(message);
    error.status = response.status;
    error.code = payload?.error?.code || payload?.error || 'request_failed';
    throw error;
  }
  return payload;
  } catch (error) {
    if(error.name==='AbortError'){const failure=new Error('Cloud connection timed out. Check the site and HomeServer relay status, then retry.');failure.code='connection_timeout';throw failure;}
    if(error instanceof TypeError){const failure=new Error('Chrome could not reach the Cloud API. Check the VP3 site URL, HTTPS certificate, Chrome site permission, server CORS, and redirects.');failure.code='network_or_cors';throw failure;}
    throw error;
  } finally { clearTimeout(timer); }
}

async function clearRevokedConnection(expectedToken = null) {
  return withConnectionMutation(async () => {
  const current = await storage.get(['device_token']);
  if (expectedToken !== null && String(current.device_token || '') !== expectedToken) return false;
  await storage.remove([
    'device_token',
    // Remove v20.x connection state during upgrade/disconnect.
    'device_id','device_credential','connected_user','approved_capabilities','pending_connection','session',
    'last_share', 'pending_capture'
  ]);
  return true;
  });
}

async function deviceToken() {
  const state = await storage.get(['device_token']);
  const token = String(state.device_token || '').trim();
  if (!/^[a-f0-9]{64}$/i.test(token)) throw new Error('Connect this browser to VP3 first.');
  return token.toLowerCase();
}

async function authorizedFetch(path, options = {}, capability = '', expectedContext = null) {
  const context = expectedContext || await connectionContext();
  if(expectedContext&&!await connectionStillCurrent(context))throw new Error('Browser connection changed.');
  const token = context.token;
  try {
    const result = await fetchJson(path, {
      ...options,
      headers: { ...(options.headers || {}), Authorization: `Bearer ${token}` }
    }, context.base_url);
    if (!(await connectionStillCurrent(context))) throw new Error('Browser connection changed. Retry using the current connection.');
    return result;
  } catch (error) {
    if (error.status !== 401) throw error;
    await clearRevokedConnection(token);
    const revoked = new Error('This browser connection was revoked. Reconnect to VP3.');
    revoked.status = 401;
    revoked.code = 'reconnect_required';
    throw revoked;
  }
}

async function authorizedMediaDataUrl(path) {
  const context = await connectionContext();
  const {token, base_url} = context;
  const response = await fetch(apiUrl(base_url, path), {
    method: 'GET',
    headers: {
      Authorization: `Bearer ${token}`,
      'X-VP3-Extension-Version': VP3_EXTENSION_VERSION,
      'X-VP3-Contract-Version': VP3_CONTRACT_VERSION
    },
    cache: 'no-store',
    credentials: 'omit'
  });
  if (response.status === 401) {
    await clearRevokedConnection(token);
    const revoked = new Error('This browser connection was revoked. Reconnect to VP3.');
    revoked.status = 401;
    revoked.code = 'reconnect_required';
    throw revoked;
  }
  if (!response.ok) {
    const error = new Error('Browser Share media could not be loaded.');
    error.status = response.status;
    throw error;
  }
  if (!(await connectionStillCurrent(context))) throw new Error('Browser connection changed. Retry using the current connection.');
  const blob = await response.blob();
  if (blob.size > 16 * 1024 * 1024) throw new Error('Browser Share media is too large to preview.');
  const bytes = new Uint8Array(await blob.arrayBuffer());
  let binary = '';
  for (let offset = 0; offset < bytes.length; offset += 0x8000) {
    binary += String.fromCharCode(...bytes.subarray(offset, offset + 0x8000));
  }
  return `data:${blob.type || 'application/octet-stream'};base64,${btoa(binary)}`;
}

async function currentAccount() {
  return authorizedFetch('/api/extension-me.php', { method: 'GET' });
}

async function browserMemoryActionV2170(action, payload = {}) {
  const normalizedAction=String(action || 'list');
  const request={ ...payload };
  if(['candidates','approve'].includes(normalizedAction)&&request.context){
    request.context=browserContextPayload(request.context);
  }
  return authorizedFetch('/api/extension-memory-v2170.php', {
    method:'POST',
    json:{ action:normalizedAction, ...request }
  }, 'agent.message');
}

async function browserExecutionActionV2180(action, payload = {}) {
  const normalizedAction=String(action || 'list');
  const request={ ...payload };
  if(['candidates','propose','execute'].includes(normalizedAction)&&request.context){
    request.context=browserContextPayload(request.context);
  }
  return authorizedFetch('/api/extension-execution-v2180.php', {
    method:'POST',
    json:{ action:normalizedAction, ...request }
  }, 'agent.message');
}

const runtimeMultiSiteTabsV2220=new Map();
let runtimeMultiSiteContextV2220=null;

function normalizeRuntimeDomainV2220(value){
  return String(value||'').trim().toLowerCase().replace(/^www\./,'');
}
async function sha256HexV2220(value){
  const digest=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(String(value||'')));
  return [...new Uint8Array(digest)].map(byte=>byte.toString(16).padStart(2,'0')).join('');
}
async function browserMultiSiteApiV2220(action,payload={}){
  return authorizedFetch('/api/extension-multisite-v2220.php',{
    method:'POST',
    json:{action:String(action||'state'),...payload}
  },'agent.message');
}
function runtimeMultiSitePolicyV2220(state,domain){
  const normalized=normalizeRuntimeDomainV2220(domain);
  return (Array.isArray(state&&state.domains)?state.domains:[]).find(item=>normalizeRuntimeDomainV2220(item&&item.domain)===normalized)||null;
}
function runtimeMultiSiteAllowedDomainsV2220(state){
  return new Set((Array.isArray(state&&state.domains)?state.domains:[])
    .filter(item=>String(item&&item.policy_mode||'')!=='blocked')
    .map(item=>normalizeRuntimeDomainV2220(item&&item.domain)).filter(Boolean));
}
function runtimeMultiSiteTabKeyV2220(tabId,openedByRuntime=false,domain=''){
  const id=Number(tabId||0);
  if(id<1)return null;
  let row=runtimeMultiSiteTabsV2220.get(id);
  if(!row){
    row={client_tab_key:crypto.randomUUID(),opened_by_runtime:Boolean(openedByRuntime),domain:normalizeRuntimeDomainV2220(domain)};
    runtimeMultiSiteTabsV2220.set(id,row);
  }else{
    if(openedByRuntime)row.opened_by_runtime=true;
    if(domain)row.domain=normalizeRuntimeDomainV2220(domain);
  }
  return row;
}
async function browserMultiSiteRegisterTabV2220(tabId,domain,openedByRuntime=false,role='runtime'){
  if(!runtimeMultiSiteContextV2220||!runtimeMultiSiteContextV2220.runtime_id)return null;
  const row=runtimeMultiSiteTabKeyV2220(tabId,openedByRuntime,domain);
  if(!row)return null;
  const response=await browserMultiSiteApiV2220('tab_register',{
    runtime_id:runtimeMultiSiteContextV2220.runtime_id,
    agent_id:Number(runtimeMultiSiteContextV2220.agent_id||0),
    client_tab_key:row.client_tab_key,domain:normalizeRuntimeDomainV2220(domain),
    tab_role:String(role||'runtime').slice(0,40),opened_by_runtime:Boolean(row.opened_by_runtime)
  });
  if(response&&response.state)runtimeMultiSiteContextV2220.state=response.state;
  return response&&response.state||null;
}
async function browserMultiSiteReleaseTabV2220(tabId){
  const row=runtimeMultiSiteTabsV2220.get(Number(tabId||0));
  runtimeMultiSiteTabsV2220.delete(Number(tabId||0));
  if(!row||!runtimeMultiSiteContextV2220||!runtimeMultiSiteContextV2220.runtime_id)return;
  try{
    const response=await browserMultiSiteApiV2220('tab_release',{
      runtime_id:runtimeMultiSiteContextV2220.runtime_id,
      agent_id:Number(runtimeMultiSiteContextV2220.agent_id||0),
      client_tab_key:row.client_tab_key
    });
    if(response&&response.state)runtimeMultiSiteContextV2220.state=response.state;
  }catch(_error){}
}
async function browserMultiSiteAttachV2220(payload={}){
  const [tab]=await chrome.tabs.query({active:true,currentWindow:true});
  if(!tab?.id||!/^https?:/i.test(String(tab.url||'')))throw new Error('Open an approved web page before attaching Multi-Site Runtime.');
  const identity=await browserWebPageIdentityV2210(tab.id);
  const response=await browserMultiSiteApiV2220('attach',{
    runtime_id:String(payload.runtime_id||''),agent_id:Number(payload.agent_id||0),
    current_domain:normalizeRuntimeDomainV2220(identity.domain)
  });
  const state=response&&response.state||null;
  if(!state||!state.attached)throw new Error('Multi-Site Runtime could not be attached.');
  runtimeMultiSiteContextV2220={
    runtime_id:String(payload.runtime_id||''),agent_id:Number(payload.agent_id||0),state
  };
  await browserMultiSiteRegisterTabV2220(tab.id,identity.domain,false,'source');
  return {state:runtimeMultiSiteContextV2220.state,tab_id:tab.id,page_fingerprint:identity.page_fingerprint};
}
async function browserMultiSiteStateV2220(payload={}){
  const response=await browserMultiSiteApiV2220('state',{
    runtime_id:String(payload.runtime_id||''),agent_id:Number(payload.agent_id||0)
  });
  const state=response&&response.state||null;
  if(state){
    runtimeMultiSiteContextV2220={runtime_id:String(payload.runtime_id||''),agent_id:Number(payload.agent_id||0),state};
  }
  return state;
}
async function browserMultiSiteSetPolicyV2220(payload={}){
  const response=await browserMultiSiteApiV2220('set_policy',{
    runtime_id:String(payload.runtime_id||''),agent_id:Number(payload.agent_id||0),
    domain:normalizeRuntimeDomainV2220(payload.domain),policy_mode:String(payload.policy_mode||'browse')
  });
  if(response&&response.state){
    runtimeMultiSiteContextV2220={runtime_id:String(payload.runtime_id||''),agent_id:Number(payload.agent_id||0),state:response.state};
  }
  return response&&response.state||null;
}
async function ensureRuntimeOriginPermissionV2220(rawUrl){
  const url=new URL(String(rawUrl||''));
  if(!/^https?:$/.test(url.protocol))throw new Error('Multi-site navigation supports HTTP(S) pages only.');
  const origin=url.origin+'/*';
  const has=await chrome.permissions.contains({origins:[origin]});
  if(has)return true;
  const granted=await chrome.permissions.request({origins:[origin]});
  if(!granted)throw new Error('Chrome site access is required before the Agent can inspect this approved domain.');
  return true;
}
async function waitForGuardedNavigationV2220(tabId,targetDomain,targetFingerprint,openedByRuntime,timeoutMs=15000){
  const normalizedTarget=normalizeRuntimeDomainV2220(targetDomain);
  return new Promise(resolve=>{
    let settled=false;
    const finish=async result=>{
      if(settled)return;settled=true;chrome.tabs.onUpdated.removeListener(onUpdated);clearTimeout(timer);resolve(result);
    };
    const inspect=async()=>{
      const tab=await chrome.tabs.get(tabId).catch(()=>null);
      const raw=String(tab&&tab.url||'');
      if(!raw)return finish({verified:false,result_code:'tab_unavailable',tab:null});
      let host='';try{host=normalizeRuntimeDomainV2220(new URL(raw).hostname);}catch(_error){}
      if(host&&host!==normalizedTarget){
        try{await chrome.scripting.executeScript({target:{tabId},func:()=>window.stop()});}catch(_error){}
        if(openedByRuntime){try{await chrome.tabs.remove(tabId);}catch(_error){}}
        return finish({verified:false,result_code:'redirect_outside_scope',tab});
      }
      if(tab&&tab.status==='complete'){
        const fingerprint=await sha256HexV2220(raw);
        const ok=host===normalizedTarget;
        return finish({verified:ok,result_code:ok?(fingerprint===targetFingerprint?'handoff_verified':'handoff_verified_redirect'):'target_changed',tab,target_url_fingerprint:targetFingerprint});
      }
    };
    const onUpdated=(id,changeInfo)=>{
      if(id!==tabId)return;
      if(changeInfo.url||changeInfo.status==='complete')inspect().catch(()=>finish({verified:false,result_code:'navigation_error',tab:null}));
    };
    const timer=setTimeout(()=>inspect().catch(()=>finish({verified:false,result_code:'navigation_timeout',tab:null})),timeoutMs);
    chrome.tabs.onUpdated.addListener(onUpdated);
    inspect().catch(()=>{});
  });
}
async function browserMultiSiteHandoffV2220(payload={}){
  const runtimeId=String(payload.runtime_id||'');
  const targetUrlRaw=String(payload.target_url||'');
  if(!runtimeId||!targetUrlRaw)throw new Error('Runtime and target link are required for a cross-domain handoff.');
  const targetUrl=new URL(targetUrlRaw);
  if(!/^https?:$/.test(targetUrl.protocol))throw new Error('Only HTTP(S) links can be used for multi-site handoff.');
  const targetDomain=normalizeRuntimeDomainV2220(targetUrl.hostname);
  let state=runtimeMultiSiteContextV2220&&runtimeMultiSiteContextV2220.runtime_id===runtimeId?runtimeMultiSiteContextV2220.state:null;
  if(!state)state=await browserMultiSiteStateV2220(payload);
  const targetPolicy=runtimeMultiSitePolicyV2220(state,targetDomain);
  if(!targetPolicy||String(targetPolicy.policy_mode||'')==='blocked')throw new Error('That link is outside the approved multi-site domain scope.');

  const [sourceTab]=await chrome.tabs.query({active:true,currentWindow:true});
  if(!sourceTab?.id||!/^https?:/i.test(String(sourceTab.url||'')))throw new Error('Open the approved source page before moving to another domain.');
  const sourceIdentity=await browserWebPageIdentityV2210(sourceTab.id);
  const sourceDomain=normalizeRuntimeDomainV2220(sourceIdentity.domain);
  if(sourceDomain===targetDomain)throw new Error('Use Controlled Web Interaction for same-domain navigation.');
  const targetFingerprint=await sha256HexV2220(targetUrl.href);

  const preview=await browserMultiSiteApiV2220('handoff_preview',{
    runtime_id:runtimeId,agent_id:Number(payload.agent_id||0),
    source_domain:sourceDomain,target_domain:targetDomain,
    source_page_fingerprint:String(sourceIdentity.page_fingerprint||''),
    target_url_fingerprint:targetFingerprint
  });
  const handoff=preview&&preview.handoff||null;
  if(!handoff)throw new Error('VP3 did not create a cross-domain handoff preview.');

  const claim=await browserMultiSiteApiV2220('handoff_claim',{
    runtime_id:runtimeId,agent_id:Number(payload.agent_id||0),
    handoff_id:String(handoff.handoff_id||''),source_domain:sourceDomain,
    source_page_fingerprint:String(sourceIdentity.page_fingerprint||''),target_url_fingerprint:targetFingerprint
  });
  const contract=claim&&claim.contract||null,permitToken=String(claim&&claim.permit_token||'');
  if(!contract||!permitToken)throw new Error('The cross-domain handoff permit could not be claimed.');

  const fail=async code=>{
    try{
      const done=await browserMultiSiteApiV2220('handoff_complete',{
        runtime_id:runtimeId,agent_id:Number(payload.agent_id||0),handoff_id:String(handoff.handoff_id||''),
        permit_token:permitToken,verified:false,result_code:String(code||'handoff_failed'),
        target_domain:targetDomain,target_url_fingerprint:targetFingerprint
      });
      if(done&&done.state)runtimeMultiSiteContextV2220.state=done.state;
    }catch(_error){}
  };
  if(normalizeRuntimeDomainV2220(contract.target_domain)!==targetDomain||String(contract.target_url_fingerprint||'')!==targetFingerprint){
    await fail('permit_contract_mismatch');throw new Error('The handoff no longer matches the server-authorized destination.');
  }

  await ensureRuntimeOriginPermissionV2220(targetUrl.href);

  let targetTab=null,openedByRuntime=false;
  for(const [tabId,row] of runtimeMultiSiteTabsV2220.entries()){
    if(row&&row.opened_by_runtime&&normalizeRuntimeDomainV2220(row.domain)===targetDomain){
      const existing=await chrome.tabs.get(tabId).catch(()=>null);
      if(existing){targetTab=existing;break;}
      runtimeMultiSiteTabsV2220.delete(tabId);
    }
  }
  if(targetTab){
    await chrome.tabs.update(targetTab.id,{active:true,url:targetUrl.href});
  }else{
    targetTab=await chrome.tabs.create({active:true,url:targetUrl.href});
    openedByRuntime=true;
    if(!targetTab?.id){await fail('tab_open_failed');throw new Error('Chrome could not open the approved destination tab.');}
    runtimeMultiSiteTabKeyV2220(targetTab.id,true,targetDomain);
  }

  const nav=await waitForGuardedNavigationV2220(targetTab.id,targetDomain,targetFingerprint,openedByRuntime);
  const done=await browserMultiSiteApiV2220('handoff_complete',{
    runtime_id:runtimeId,agent_id:Number(payload.agent_id||0),handoff_id:String(handoff.handoff_id||''),
    permit_token:permitToken,verified:Boolean(nav.verified),result_code:String(nav.result_code||'handoff_unverified'),
    target_domain:targetDomain,target_url_fingerprint:String(nav.target_url_fingerprint||targetFingerprint)
  });
  if(done&&done.state)runtimeMultiSiteContextV2220.state=done.state;
  if(nav.verified&&targetTab?.id){
    await browserMultiSiteRegisterTabV2220(targetTab.id,targetDomain,openedByRuntime,'handoff');
  }else if(openedByRuntime&&targetTab?.id){
    runtimeMultiSiteTabsV2220.delete(targetTab.id);
  }
  return {handoff:done&&done.handoff||handoff,state:runtimeMultiSiteContextV2220.state,tab_id:targetTab&&targetTab.id||0,outcome:nav};
}
async function browserMultiSiteFactAddV2220(payload={}){
  const [tab]=await chrome.tabs.query({active:true,currentWindow:true});
  if(!tab?.id||!/^https?:/i.test(String(tab.url||'')))throw new Error('Open an approved source page before adding a structured fact.');
  const identity=await browserWebPageIdentityV2210(tab.id);
  const response=await browserMultiSiteApiV2220('fact_add',{
    runtime_id:String(payload.runtime_id||''),agent_id:Number(payload.agent_id||0),
    fact_key:String(payload.fact_key||'').slice(0,120),value:String(payload.value||'').slice(0,500),
    source_domain:normalizeRuntimeDomainV2220(identity.domain),page_fingerprint:String(identity.page_fingerprint||'')
  });
  if(response&&response.state){
    runtimeMultiSiteContextV2220={runtime_id:String(payload.runtime_id||''),agent_id:Number(payload.agent_id||0),state:response.state};
  }
  return response&&response.state||null;
}
async function browserMultiSiteRecordDownloadV2220(item){
  const ctx=runtimeMultiSiteContextV2220;
  if(!ctx||!ctx.runtime_id||!ctx.state||String(ctx.state.status||'')==='closed')return;
  const source=String(item&&item.referrer||item&&item.finalUrl||item&&item.url||'');
  let domain='';try{domain=normalizeRuntimeDomainV2220(new URL(source).hostname);}catch(_error){}
  if(!domain||!runtimeMultiSiteAllowedDomainsV2220(ctx.state).has(domain))return;
  const filename=String(item&&item.filename||'');
  const filenameHash=await sha256HexV2220(filename);
  const leaf=filename.split(/[\\/]/).pop()||'';
  const ext=(leaf.includes('.')?leaf.split('.').pop():'').toLowerCase().replace(/[^a-z0-9]/g,'').slice(0,20);
  const response=await browserMultiSiteApiV2220('artifact_add',{
    runtime_id:ctx.runtime_id,agent_id:Number(ctx.agent_id||0),source_domain:domain,
    filename_hash:filenameHash,file_ext:ext,mime_type:String(item&&item.mime||'').slice(0,120),
    byte_size:Math.max(0,Number(item&&item.totalBytes||0))
  });
  if(response&&response.state)ctx.state=response.state;
}
function browserMultiSiteGuardTabV2220(tabId,changeInfo,tab){
  const ctx=runtimeMultiSiteContextV2220,row=runtimeMultiSiteTabsV2220.get(Number(tabId||0));
  if(!ctx||!ctx.state||!row)return;
  const raw=String(changeInfo&&changeInfo.url||tab&&tab.url||'');
  if(!/^https?:/i.test(raw))return;
  let domain='';try{domain=normalizeRuntimeDomainV2220(new URL(raw).hostname);}catch(_error){}
  const allowed=runtimeMultiSiteAllowedDomainsV2220(ctx.state);
  if(domain&&!allowed.has(domain)){
    chrome.scripting.executeScript({target:{tabId},func:()=>window.stop()}).catch(()=>{});
    if(row.opened_by_runtime)chrome.tabs.remove(tabId).catch(()=>{});
    browserMultiSiteReleaseTabV2220(tabId).catch(()=>{});
    return;
  }
  if(domain&&domain!==row.domain){
    row.domain=domain;
    browserMultiSiteRegisterTabV2220(tabId,domain,Boolean(row.opened_by_runtime),'popup').catch(()=>{});
  }
}
async function browserResearchApiV2230(action,payload={}){
  return authorizedFetch('/api/extension-research-agent-v2230.php',{
    method:'POST',json:{action:String(action||'list'),...payload}
  },'agent.message');
}
async function browserResearchCaptureV2230(reviewedTabId=null){
  const tab=reviewedTabId===null?(await chrome.tabs.query({active:true,currentWindow:true}))[0]:await chrome.tabs.get(reviewedTabId);
  if(!tab?.id||!/^https?:/i.test(String(tab.url||'')))throw new Error('Open an approved web page before analyzing research evidence.');
  const injected=await chrome.scripting.executeScript({
    target:{tabId:tab.id},
    func:async()=>{
      const sha=async value=>{
        const digest=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(String(value||'')));
        return [...new Uint8Array(digest)].map(byte=>byte.toString(16).padStart(2,'0')).join('');
      };
      const clip=(value,max)=>String(value||'').replace(/\s+/g,' ').trim().slice(0,max);
      const selected=clip(String(getSelection?.()||''),4000);
      const root=document.querySelector('main,article,[role="main"]')||document.body;
      const clone=root?root.cloneNode(true):null;
      if(clone)clone.querySelectorAll('script,style,noscript,svg,canvas,nav,footer,form,input,textarea,select,button').forEach(node=>node.remove());
      let text=clip(clone?clone.innerText||clone.textContent:'',12000);
      if(selected&&text&&!text.includes(selected))text=clip(selected+'\n\n'+text,12000);
      else if(selected&&!text)text=selected;
      const canonical=document.querySelector('link[rel="canonical"]')?.href||'';
      const meta=name=>document.querySelector('meta[name="'+name+'"]')?.content||document.querySelector('meta[property="'+name+'"]')?.content||'';
      const url=String(location.href||'');
      return {
        url,
        canonical_url:String(canonical||''),
        title:clip(document.title,512),
        page_text:text,
        page_fingerprint:await sha(url),
        content_hash:await sha(text),
        metadata:{
          description:clip(meta('description')||meta('og:description'),1000),
          author:clip(meta('author'),240),
          site_name:clip(meta('og:site_name'),240),
          language:clip(document.documentElement.lang,32)
        }
      };
    }
  });
  const page=injected?.[0]?.result;
  if(!page?.url||!/^[a-f0-9]{64}$/.test(String(page.page_fingerprint||'')))throw new Error('The active page could not be captured for Browser Research.');
  return page;
}
async function browserResearchAnalyzeCurrentV2230(payload={}){
  const page=await browserResearchCaptureV2230();
  return browserResearchApiV2230('analyze_page',{
    mission_id:String(payload.mission_id||''),agent_id:Number(payload.agent_id||0),page
  });
}

async function browserTransactionApiV2240(action,payload={}){
  return authorizedFetch('/api/extension-transaction-safety-v2240.php',{
    method:'POST',json:{action:String(action||'list'),...payload}
  },'agent.message');
}

async function browserTransactionCaptureV2240(tabId,payload={}){
  const injected=await chrome.scripting.executeScript({
    target:{tabId},
    args:[{
      element_key:String(payload.element_key||''),
      element_fingerprint:String(payload.element_fingerprint||'')
    }],
    func:async args=>{
      const sha=async value=>{
        const digest=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(String(value||'')));
        return [...new Uint8Array(digest)].map(byte=>byte.toString(16).padStart(2,'0')).join('');
      };
      const clip=(value,max=180)=>String(value||'').replace(/\s+/g,' ').trim().slice(0,max);
      const labelFor=el=>{
        const aria=clip(el.getAttribute('aria-label'));if(aria)return aria;
        if(el.id){try{const l=document.querySelector('label[for="'+CSS.escape(el.id)+'"]');if(l)return clip(l.innerText||l.textContent);}catch(_error){}}
        const parent=el.closest('label');if(parent)return clip(parent.innerText||parent.textContent);
        return clip(el.getAttribute('placeholder')||el.getAttribute('title')||el.getAttribute('name')||el.innerText||el.textContent);
      };
      const elementFingerprint=async el=>{
        const tag=String(el.tagName||'').toLowerCase();
        const inputType=tag==='input'?String(el.getAttribute('type')||'text').toLowerCase():'';
        const role=String(el.getAttribute('role')||'').toLowerCase();
        let host='',formHost='';
        if(tag==='a'&&el.href){try{host=new URL(el.href,location.href).hostname.toLowerCase();}catch(_error){}}
        if(el.form){try{formHost=new URL(el.form.action||location.href,location.href).hostname.toLowerCase();}catch(_error){}}
        return sha([tag,inputType,role,clip(el.getAttribute('name'),120),clip(el.getAttribute('autocomplete'),80).toLowerCase(),labelFor(el),clip(el.getAttribute('placeholder'),160),clip(el.getAttribute('aria-label'),160),host,formHost].join('|').toLowerCase());
      };
      const state=globalThis.__vp3WebRuntimeV2210||(globalThis.__vp3WebRuntimeV2210={epoch:0,keys:new WeakMap(),observer:null});
      const controls=[...document.querySelectorAll('button,input,[role="button"]')].slice(0,500);
      let submit=controls.find(node=>state.keys.get(node)===args.element_key)||null;
      if(submit&&(await elementFingerprint(submit))!==args.element_fingerprint)submit=null;
      if(!submit){
        const matches=[];
        for(const node of controls){if((await elementFingerprint(node))===args.element_fingerprint)matches.push(node);if(matches.length>1)break;}
        if(matches.length!==1)throw new Error(matches.length>1?'Submission control is ambiguous. Rescan the page.':'Submission control changed. Rescan the page.');
        submit=matches[0];
      }
      const form=submit.form||submit.closest('form');
      if(!form)throw new Error('Final Submission Safety requires a standard form. This control must remain a manual checkpoint.');
      const formAction=new URL(form.action||location.href,location.href);
      if(!/^https?:$/.test(formAction.protocol))throw new Error('This form target is not an HTTP(S) destination.');
      const method=String(form.method||'get').toUpperCase();
      const fields=[];
      const structural=[];
      const reviewFields=[];
      let sensitiveCount=0;
      const all=[...form.elements].slice(0,80);
      for(let index=0;index<all.length;index++){
        const el=all[index];
        if(!el||el.disabled)continue;
        const tag=String(el.tagName||'').toLowerCase();
        const type=tag==='input'?String(el.getAttribute('type')||'text').toLowerCase():tag;
        if(['submit','button','reset','image'].includes(type)||tag==='button')continue;
        const name=clip(el.getAttribute('name'),120);
        const label=labelFor(el)||name||('Field '+(index+1));
        const autocomplete=clip(el.getAttribute('autocomplete'),80).toLowerCase();
        const semantic=[type,name,label,autocomplete].join(' ').toLowerCase();
        const hiddenSecret=type==='hidden'&&/\b(?:csrf|xsrf|token|nonce|secret|signature|session|auth|client[_ -]?secret|payment[_ -]?intent|credential)\b/i.test(semantic);
        const sensitive=type==='password'||hiddenSecret
          ||/(?:current-password|new-password|one-time-code|cc-(?:number|csc|exp|name)|transaction-|webauthn)/i.test(autocomplete)
          ||/\b(?:password|passcode|pin|security code|verification code|one[- ]time|otp|2fa|mfa|credit card|card number|cvv|cvc|social security|ssn|access token|api key|secret key|private key|bank account|routing number)\b/i.test(semantic);
        if(sensitive)sensitiveCount++;
        let exactValue=null,displayValue='';
        if(type==='checkbox'||type==='radio'){
          exactValue={checked:Boolean(el.checked),value:String(el.value||'')};
          displayValue=el.checked?'Selected':'Not selected';
        }else if(tag==='select'){
          const selected=[...el.selectedOptions].map(option=>({value:String(option.value||''),label:clip(option.textContent,160)}));
          exactValue=selected;
          displayValue=selected.map(x=>x.label||x.value).join(', ')||'No selection';
        }else if(type==='file'){
          const files=[...(el.files||[])].map(file=>({name:String(file.name||''),size:Number(file.size||0),type:String(file.type||''),lastModified:Number(file.lastModified||0)}));
          exactValue=files;
          displayValue=files.length?files.map(file=>file.name).join(', '):'No file selected';
        }else{
          exactValue=String(el.value??'');
          if(sensitive)displayValue=exactValue?'•••••• · value entered':'No value entered';
          else displayValue=clip(exactValue,220)||'Empty';
        }
        fields.push({index,name,type,tag,value:exactValue});
        structural.push({index,name,type,tag,label:clip(label,180),autocomplete});
        reviewFields.push({label:clip(label,180),name,type,value:displayValue,sensitive});
      }
      if(!fields.length)throw new Error('No reviewable form fields were found.');
      const submitFingerprint=await elementFingerprint(submit);
      if(submitFingerprint!==args.element_fingerprint)throw new Error('Submission control changed. Rescan and preview again.');
      const pageFingerprint=await sha(String(location.href||''));
      const formFingerprint=await sha(JSON.stringify({
        method,action_origin:formAction.origin,action_path:formAction.pathname,fields:structural
      }));
      const reviewHash=await sha(JSON.stringify({
        page:String(location.href||''),method,action:String(formAction.href||''),submit_fingerprint:submitFingerprint,fields
      }));
      const heading=clip(form.getAttribute('aria-label')||form.querySelector('legend,h1,h2,h3')?.textContent||'',240);
      return {
        domain:String(location.hostname||'').toLowerCase(),
        page_fingerprint:pageFingerprint,
        form_fingerprint:formFingerprint,
        submit_fingerprint:submitFingerprint,
        review_hash:reviewHash,
        method,
        target_host:String(formAction.hostname||'').toLowerCase(),
        target_label:formAction.origin+formAction.pathname,
        field_count:fields.length,
        sensitive_field_count:sensitiveCount,
        semantic_text:clip([labelFor(submit),heading,clip(form.getAttribute('name'),120)].filter(Boolean).join(' '),600),
        fields:reviewFields
      };
    }
  });
  const review=injected?.[0]?.result;
  if(!review||!/^[a-f0-9]{64}$/.test(String(review.review_hash||'')))throw new Error('Chrome could not create the final submission review.');
  return review;
}

async function browserTransactionReviewV2240(payload={}){
  const [tab]=await chrome.tabs.query({active:true,currentWindow:true});
  if(!tab?.id||!/^https?:/i.test(String(tab.url||'')))throw new Error('Open the approved form before reviewing the final submission.');
  const review=await browserTransactionCaptureV2240(tab.id,payload);
  const response=await browserTransactionApiV2240('preview',{
    runtime_id:String(payload.runtime_id||''),agent_id:Number(payload.agent_id||0),
    web_interaction_id:String(payload.web_interaction_id||''),
    domain:String(review.domain||''),target_host:String(review.target_host||''),page_fingerprint:String(review.page_fingerprint||''),
    form_fingerprint:String(review.form_fingerprint||''),submit_fingerprint:String(review.submit_fingerprint||''),
    review_hash:String(review.review_hash||''),field_count:Number(review.field_count||0),
    sensitive_field_count:Number(review.sensitive_field_count||0),semantic_text:String(review.semantic_text||'')
  });
  return {intent:response&&response.intent||null,review_contract:response&&response.review_contract||null,review};
}

async function browserTransactionContinuityApiV2260(action,payload={}){
  return authorizedFetch('/api/extension-transaction-continuity-v2260.php',{
    method:'POST',json:{action:String(action||'list'),...payload}
  },'agent.message');
}

async function browserTransactionIntelligenceApiV2270(action,payload={}){
  return authorizedFetch('/api/extension-transaction-intelligence-v2270.php',{
    method:'POST',json:{action:String(action||'inbox'),...payload}
  },'agent.message');
}

async function browserTransactionControlApiV2280(action,payload={}){
  return authorizedFetch('/api/extension-transaction-control-v2280.php',{
    method:'POST',json:{action:String(action||'status'),...payload}
  },'agent.message');
}

const browserTransactionNextScanByDomainV2280=new Map();

async function browserTransactionContinuityEnsureV2260(payload={}){
  return browserTransactionContinuityApiV2260('ensure',{
    runtime_id:String(payload.runtime_id||''),agent_id:Number(payload.agent_id||0),intent_id:String(payload.intent_id||'')
  });
}

async function browserTransactionContinuityCaptureV2260(tabId){
  const injected=await chrome.scripting.executeScript({
    target:{tabId},
    func:async()=>{
      const sha=async value=>{
        const digest=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(String(value||'')));
        return [...new Uint8Array(digest)].map(byte=>byte.toString(16).padStart(2,'0')).join('');
      };
      const clip=(value,max=16000)=>String(value||'').replace(/\s+/g,' ').trim().slice(0,max);
      const host=String(location.hostname||'').toLowerCase();
      const bodyText=clip(document.body?.innerText||document.documentElement?.innerText||'',16000);
      const lower=bodyText.toLowerCase();
      const pageFingerprint=await sha(String(location.href||''));
      const contentHash=await sha(bodyText);

      const referenceCandidates=[];
      const maskedReferences=[];
      const refPatterns=[
        ['order',/(?:order)\s*(?:number|no\.?|#|id)?\s*[:#-]?\s*([a-z0-9][a-z0-9-]{3,30})/ig],
        ['confirmation',/(?:confirmation)\s*(?:number|no\.?|#|id)?\s*[:#-]?\s*([a-z0-9][a-z0-9-]{3,30})/ig],
        ['booking',/(?:booking)\s*(?:number|no\.?|#|id)?\s*[:#-]?\s*([a-z0-9][a-z0-9-]{3,30})/ig],
        ['reservation',/(?:reservation)\s*(?:number|no\.?|#|id)?\s*[:#-]?\s*([a-z0-9][a-z0-9-]{3,30})/ig],
        ['application',/(?:application)\s*(?:number|no\.?|#|id)?\s*[:#-]?\s*([a-z0-9][a-z0-9-]{3,30})/ig],
        ['reference',/(?:reference)\s*(?:number|no\.?|#|id)?\s*[:#-]?\s*([a-z0-9][a-z0-9-]{3,30})/ig],
        ['receipt',/(?:receipt)\s*(?:number|no\.?|#|id)?\s*[:#-]?\s*([a-z0-9][a-z0-9-]{3,30})/ig],
        ['ticket',/(?:ticket)\s*(?:number|no\.?|#|id)?\s*[:#-]?\s*([a-z0-9][a-z0-9-]{3,30})/ig]
      ];
      const seen=new Set();
      for(const [kind,re] of refPatterns){
        let match;let count=0;
        while((match=re.exec(bodyText))&&count<4){
          const value=String(match[1]||'').trim();
          if(value){
            const hash=await sha(kind+'|'+value);
            const key=kind+'|'+hash;
            if(!seen.has(key)){
              seen.add(key);referenceCandidates.push({kind,hash});
              maskedReferences.push({kind,masked:'••••'+value.slice(-4)});
            }
          }
          count++;
        }
        if(referenceCandidates.length>=12)break;
      }

      const stateCandidates=[];
      const add=(state,evidence,re)=>{if(re.test(lower))stateCandidates.push({state,evidence_code:evidence});};
      add('cancelled','cancelled_phrase',/(?:cancelled|canceled|has been cancelled|has been canceled)/i);
      add('refunded','refunded_phrase',/(?:refunded|refund issued|refund complete)/i);
      add('returned','returned_phrase',/(?:returned|return received|return complete)/i);
      add('delivered','delivered_phrase',/(?:delivered|was delivered|delivery complete)/i);
      add('out_for_delivery','out_for_delivery_phrase',/(?:out for delivery|with courier|on the way today)/i);
      add('shipped','shipped_phrase',/(?:shipped|has shipped|in transit|dispatched)/i);
      add('exception','exception_phrase',/(?:delivery exception|shipment exception|problem with your order|unable to deliver)/i);
      add('processing','processing_phrase',/(?:processing|preparing your order|order is being prepared)/i);
      add('ordered','order_confirmed',/(?:order confirmed|order placed|we received your order)/i);

      add('changed','schedule_changed_phrase',/(?:rescheduled|schedule changed|time changed|date changed|reservation changed|booking changed)/i);
      add('upcoming','upcoming_phrase',/(?:upcoming appointment|upcoming reservation|upcoming booking|see you on|scheduled for)/i);
      add('no_show','no_show_phrase',/(?:no[- ]show|missed appointment|did not attend)/i);
      add('confirmed','booking_confirmed',/(?:booking confirmed|reservation confirmed|appointment confirmed)/i);
      add('completed','completed_phrase',/(?:completed|appointment complete|visit complete|service completed)/i);

      add('approved','approved_phrase',/(?:approved|application approved|request approved)/i);
      add('rejected','rejected_phrase',/(?:rejected|application rejected|request denied|not approved)/i);
      add('needs_action','needs_action_phrase',/(?:action required|needs your attention|additional documents|required document|more information required|complete the following)/i);
      add('under_review','under_review_phrase',/(?:under review|being reviewed|in review|review in progress)/i);
      add('submitted','application_submitted',/(?:application submitted|submission received|we received your application)/i);
      add('withdrawn','withdrawn_phrase',/(?:withdrawn|application withdrawn)/i);

      add('replied','replied_phrase',/(?:replied|new reply|response received|has responded)/i);
      add('acknowledged','acknowledged_phrase',/(?:acknowledged|received your message|request received)/i);
      add('resolved','resolved_phrase',/(?:resolved|issue resolved|case resolved)/i);
      add('closed','closed_phrase',/(?:closed|case closed|account closed)/i);
      add('sent','sent_phrase',/(?:message sent|request sent|successfully sent)/i);

      add('active','account_active_phrase',/(?:account active|subscription active|membership active)/i);
      add('changed','account_changed_phrase',/(?:account updated|changes saved|plan changed|subscription changed)/i);
      add('pending','pending_phrase',/(?:pending|awaiting|waiting for|verification required)/i);

      const scheduleNodes=[...document.querySelectorAll('time[datetime],[data-date],[data-time]')].slice(0,30);
      const scheduleTokens=scheduleNodes.map(el=>
        String(el.getAttribute('datetime')||el.getAttribute('data-date')||el.getAttribute('data-time')||'').trim()
      ).filter(Boolean).sort();
      const scheduleHash=scheduleTokens.length?await sha(JSON.stringify(scheduleTokens)):'';
      const scheduleCandidates=[];
      for(const el of scheduleNodes){
        const raw=String(el.getAttribute('datetime')||el.getAttribute('data-date')||el.getAttribute('data-time')||'').trim();
        const ts=Date.parse(raw);if(!raw||!Number.isFinite(ts))continue;
        const context=String(el.closest('[class],[role],section,article,li,div')?.innerText||el.parentElement?.innerText||'').toLowerCase().slice(0,500);
        const transactionScheduleContext=/(?:booking|reservation|appointment|scheduled|check[- ]?in|flight|departure|arrival|delivery|arrives?|deadline|due by|complete by|respond by|cancel by|expires?)/i.test(context);
        if(!transactionScheduleContext)continue;
        const kind=/(?:deadline|due by|complete by|respond by|cancel by|expires?)/i.test(context)?'deadline':/(?:delivery|arrives?|estimated delivery)/i.test(context)?'delivery':'event';
        scheduleCandidates.push({kind,at:new Date(ts).toISOString()});
        if(scheduleCandidates.length>=8)break;
      }

      const amountNodes=[...document.querySelectorAll('[data-total],[data-amount],[class*="order-total"],[class*="grand-total"],[class*="total-amount"],[aria-label*="total" i]')];
      const amountText=amountNodes.slice(0,20).map(el=>String(el.innerText||el.textContent||el.getAttribute('data-total')||el.getAttribute('data-amount')||'')).join(' ');
      const amountTokens=[...new Set((amountText.match(/(?:[$€£]\s?\d{1,7}(?:[,.]\d{2})?|\b\d{1,7}(?:[,.]\d{2})\s?(?:USD|EUR|GBP)\b)/gi)||[])
        .map(x=>String(x).replace(/\s+/g,' ').trim().toUpperCase()))].sort().slice(0,12);
      const amountHash=amountTokens.length?await sha(JSON.stringify(amountTokens)):'';
      const exposureCandidates=[];
      for(const node of amountNodes.slice(0,12)){
        const raw=String(node.innerText||node.textContent||node.getAttribute('data-total')||node.getAttribute('data-amount')||'').replace(/\s+/g,' ').trim();
        const match=raw.match(/([$€£])\s?(\d{1,7}(?:[,.]\d{2})?)|\b(\d{1,7}(?:[,.]\d{2}))\s?(USD|EUR|GBP)\b/i);
        if(!match)continue;
        const symbol=match[1]||'';const numberText=String(match[2]||match[3]||'').replace(/,/g,'');
        const value=Number(numberText);if(!Number.isFinite(value)||value<=0)continue;
        const currency=(match[4]||({$: 'USD','€':'EUR','£':'GBP'}[symbol])||'').toUpperCase();
        if(!['USD','EUR','GBP'].includes(currency))continue;
        const context=raw.toLowerCase();
        const kind=/(?:refund)/i.test(context)?'refund_expected':/(?:deposit)/i.test(context)?'deposit':/(?:due|outstanding|balance)/i.test(context)?'outstanding':'current_total';
        exposureCandidates.push({kind,currency,minor:Math.round(value*100)});
        if(exposureCandidates.length>=8)break;
      }

      const observationFingerprint=await sha(JSON.stringify({
        domain:host,page_fingerprint:pageFingerprint,content_hash:contentHash,
        references:referenceCandidates,state_candidates:stateCandidates,schedule_hash:scheduleHash,amount_hash:amountHash
      }));
      return {
        domain:host,page_fingerprint:pageFingerprint,content_hash:contentHash,
        observation_fingerprint:observationFingerprint,reference_candidates:referenceCandidates,
        masked_references:maskedReferences,state_candidates:stateCandidates,
        schedule_hash:scheduleHash,amount_hash:amountHash,
        schedule_candidates:scheduleCandidates,exposure_candidates:exposureCandidates
      };
    }
  });
  const result=injected?.[0]?.result;
  if(!result||!result.domain||!/^[a-f0-9]{64}$/.test(String(result.observation_fingerprint||''))){
    throw new Error('Chrome could not create the transaction continuity observation.');
  }
  return result;
}

async function browserTransactionContinuityScanV2260(){
  const [tab]=await chrome.tabs.query({active:true,currentWindow:true});
  if(!tab?.id||!/^https?:/i.test(String(tab.url||'')))return {ok:true,matched:false,reason:'unsupported_page',continuities:[]};
  let domain='';
  try{domain=new URL(tab.url).hostname.toLowerCase();}catch(_error){}
  if(!domain)return {ok:true,matched:false,reason:'unsupported_page',continuities:[]};

  const localNext=Number(browserTransactionNextScanByDomainV2280.get(domain)||0);
  if(localNext>Date.now())return {ok:true,matched:false,reason:'local_scan_cooldown',retry_after_seconds:Math.max(1,Math.ceil((localNext-Date.now())/1000)),continuities:[]};
  const permit=await browserTransactionControlApiV2280('scan_permit',{domain}).catch(()=>({allowed:false,reason:'control_unavailable',retry_after_seconds:30}));
  if(!permit||!permit.allowed){
    const retry=Math.max(1,Number(permit&&permit.retry_after_seconds||30));
    browserTransactionNextScanByDomainV2280.set(domain,Date.now()+retry*1000);
    return {ok:true,matched:false,reason:String(permit&&permit.reason||'control_unavailable'),retry_after_seconds:retry,continuities:[],control:permit};
  }
  const nextScan=Math.max(30,Number(permit.next_scan_after_seconds||120));
  browserTransactionNextScanByDomainV2280.set(domain,Date.now()+nextScan*1000);
  const scopeKey=String(permit&&permit.scope_key||'');
  let resultCode='unknown';
  try{
    const preflight=await browserTransactionContinuityApiV2260('list',{domain});
    const entries=Array.isArray(preflight&&preflight.continuities)?preflight.continuities:[];
    const activeReference=entries.some(entry=>{
      const tracker=entry&&entry.continuity||{};
      return String(tracker.tracking_status||'')==='active'&&String(tracker.match_mode||'')==='reference'&&Boolean(tracker.reference_present);
    });
    if(!activeReference){
      resultCode=entries.length?'tracking_inactive_or_manual':'no_tracked_transactions';
      return {...preflight,matched:false,reason:resultCode,control:permit};
    }

    const local=await browserTransactionContinuityCaptureV2260(tab.id);
    const response=await browserTransactionContinuityApiV2260('observe',{
      domain:String(local.domain||''),page_fingerprint:String(local.page_fingerprint||''),
      content_hash:String(local.content_hash||''),observation_fingerprint:String(local.observation_fingerprint||''),
      reference_candidates:Array.isArray(local.reference_candidates)?local.reference_candidates:[],
      state_candidates:Array.isArray(local.state_candidates)?local.state_candidates:[],
      schedule_hash:String(local.schedule_hash||''),amount_hash:String(local.amount_hash||'')
    });
    let intelligence=null;
    if(response&&response.matched&&response.continuity&&response.continuity.continuity_id){
      intelligence=await browserTransactionIntelligenceApiV2270('observe_facts',{
        continuity_id:String(response.continuity.continuity_id||''),
        event_id:String(response.event&&response.event.event_id||''),
        schedule_candidates:Array.isArray(local.schedule_candidates)?local.schedule_candidates:[],
        exposure_candidates:Array.isArray(local.exposure_candidates)?local.exposure_candidates:[]
      }).catch(()=>null);
    }
    resultCode=response&&response.matched?'matched':'no_match';
    return {...response,intelligence,control:permit,local:{masked_references:Array.isArray(local.masked_references)?local.masked_references:[]}};
  }catch(error){
    resultCode=/auth|reconnect/i.test(String(error&&error.message||''))?'auth_error':/capture|page/i.test(String(error&&error.message||''))?'capture_error':'api_error';
    throw error;
  }finally{
    if(scopeKey)await browserTransactionControlApiV2280('scan_result',{scope_key:scopeKey,result_code:resultCode}).catch(()=>{});
  }
}

async function browserTransactionContinuityListV2260(){
  const [tab]=await chrome.tabs.query({active:true,currentWindow:true});
  let domain='';
  if(tab?.url&&/^https?:/i.test(String(tab.url))){
    try{domain=new URL(tab.url).hostname.toLowerCase();}catch(_error){}
  }
  return browserTransactionContinuityApiV2260('list',{domain});
}

async function browserTransactionOutcomeApiV2250(action,payload={}){
  return authorizedFetch('/api/extension-transaction-outcome-v2250.php',{
    method:'POST',json:{action:String(action||'list'),...payload}
  },'agent.message');
}

async function browserTransactionOutcomeCaptureV2250(tabId,payload={}){
  const expectedDomain=String(payload.expected_domain||'').toLowerCase();
  const injected=await chrome.scripting.executeScript({
    target:{tabId},
    args:[{expected_domain:expectedDomain}],
    func:async args=>{
      const sha=async value=>{
        const digest=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(String(value||'')));
        return [...new Uint8Array(digest)].map(byte=>byte.toString(16).padStart(2,'0')).join('');
      };
      const clip=(value,max=12000)=>String(value||'').replace(/\s+/g,' ').trim().slice(0,max);
      const host=String(location.hostname||'').toLowerCase();
      const pageFingerprint=await sha(String(location.href||''));
      if(!args.expected_domain||host!==String(args.expected_domain||'').toLowerCase()){
        const observedDomainHash=await sha(host);
        const contentHash=await sha('');
        const evidence=['domain_changed_after_dispatch'];
        const observationFingerprint=await sha(JSON.stringify({
          state:'external_redirect',page_fingerprint:pageFingerprint,domain_hash:observedDomainHash,evidence
        }));
        return {
          domain_matches:false,domain:'',observed_domain_hash:observedDomainHash,
          page_fingerprint:pageFingerprint,content_hash:contentHash,observation_fingerprint:observationFingerprint,
          outcome_state:'external_redirect',evidence_strength:'weak',evidence_codes:evidence,
          reference_kind:'',reference_hash:'',masked_reference:''
        };
      }

      const bodyText=clip(document.body?.innerText||document.documentElement?.innerText||'',12000);
      const lower=bodyText.toLowerCase();
      const headingText=clip([...document.querySelectorAll('h1,h2,h3,[role="status"],[aria-live]')]
        .slice(0,24).map(el=>el.innerText||el.textContent||'').join(' '),2400).toLowerCase();
      const alertText=clip([...document.querySelectorAll('[role="alert"],.error,.errors,.alert-error,.validation-error')]
        .slice(0,20).map(el=>el.innerText||el.textContent||'').join(' '),1800).toLowerCase();
      const path=String(location.pathname||'').toLowerCase();

      const confirmationRe=/(?:thank you|order (?:is )?confirmed|booking (?:is )?confirmed|reservation (?:is )?confirmed|application (?:was )?submitted|message (?:was )?sent|payment (?:was )?successful|purchase (?:is )?complete|successfully submitted|submission (?:was )?received|we received your (?:order|application|submission)|your (?:order|booking|reservation) is confirmed)/i;
      const pendingRe=/(?:processing|pending|under review|being reviewed|verification required|awaiting confirmation|we are reviewing|we'll review|we will review|pending approval)/i;
      const rejectionRe=/(?:declined|payment failed|transaction failed|submission failed|unable to process|could not (?:process|complete|submit)|not submitted|was not submitted|order failed|booking failed|reservation failed|application rejected)/i;
      const receiptRe=/(?:order|confirmation|reservation|booking|application|reference|receipt|ticket)\s*(?:number|no\.?|#|id)?\s*[:#-]?\s*[a-z0-9][a-z0-9-]{3,30}/i;

      const evidence=[];
      if(confirmationRe.test(headingText))evidence.push('confirmation_heading');
      if(confirmationRe.test(lower))evidence.push('confirmation_phrase');
      if(/(?:confirm|success|thank|receipt|complete|submitted)/i.test(path))evidence.push('confirmation_url_hint');
      if(receiptRe.test(bodyText))evidence.push('receipt_keyword');
      if(pendingRe.test(lower))evidence.push('pending_phrase');
      if(rejectionRe.test(lower))evidence.push('rejection_phrase');
      if(rejectionRe.test(alertText))evidence.push('error_role');
      const statusNodes=[...document.querySelectorAll('[role="status"],[aria-live]')].slice(0,20);
      if(statusNodes.some(el=>confirmationRe.test(String(el.innerText||el.textContent||''))))evidence.push('status_region');
      if(document.querySelectorAll('form').length===0)evidence.push('form_absent');

      let referenceKind='',referenceValue='';
      const refPatterns=[
        ['order',/(?:order)\s*(?:number|no\.?|#|id)?\s*[:#-]?\s*([a-z0-9][a-z0-9-]{3,30})/i],
        ['confirmation',/(?:confirmation)\s*(?:number|no\.?|#|id)?\s*[:#-]?\s*([a-z0-9][a-z0-9-]{3,30})/i],
        ['booking',/(?:booking)\s*(?:number|no\.?|#|id)?\s*[:#-]?\s*([a-z0-9][a-z0-9-]{3,30})/i],
        ['reservation',/(?:reservation)\s*(?:number|no\.?|#|id)?\s*[:#-]?\s*([a-z0-9][a-z0-9-]{3,30})/i],
        ['application',/(?:application)\s*(?:number|no\.?|#|id)?\s*[:#-]?\s*([a-z0-9][a-z0-9-]{3,30})/i],
        ['reference',/(?:reference)\s*(?:number|no\.?|#|id)?\s*[:#-]?\s*([a-z0-9][a-z0-9-]{3,30})/i],
        ['receipt',/(?:receipt)\s*(?:number|no\.?|#|id)?\s*[:#-]?\s*([a-z0-9][a-z0-9-]{3,30})/i],
        ['ticket',/(?:ticket)\s*(?:number|no\.?|#|id)?\s*[:#-]?\s*([a-z0-9][a-z0-9-]{3,30})/i]
      ];
      for(const [kind,re] of refPatterns){
        const match=bodyText.match(re);
        if(match&&match[1]){referenceKind=kind;referenceValue=String(match[1]);break;}
      }
      let referenceHash='',maskedReference='';
      if(referenceValue){
        referenceHash=await sha(referenceKind+'|'+referenceValue);
        maskedReference='••••'+referenceValue.slice(-4);
        evidence.push('reference_present');
      }

      const unique=[...new Set(evidence)];
      const explicit=unique.includes('confirmation_heading')||unique.includes('confirmation_phrase');
      const auxiliary=unique.filter(code=>['confirmation_url_hint','reference_present','receipt_keyword','form_absent'].includes(code));
      let outcomeState='ambiguous',strength='weak';
      if(unique.includes('rejection_phrase')||unique.includes('error_role')){
        outcomeState='rejected';strength=unique.includes('error_role')?'strong':'moderate';
      }else if(unique.includes('pending_phrase')&&auxiliary.length<1){
        outcomeState='pending';strength='moderate';
      }else if(explicit&&auxiliary.length>=1){
        outcomeState='confirmed';strength='strong';
      }else if(unique.includes('pending_phrase')){
        outcomeState='pending';strength='moderate';
      }

      const contentHash=await sha(bodyText);
      const observationFingerprint=await sha(JSON.stringify({
        state:outcomeState,strength,evidence:unique,page_fingerprint:pageFingerprint,
        content_hash:contentHash,reference_hash:referenceHash
      }));
      return {
        domain_matches:true,domain:host,observed_domain_hash:'',
        page_fingerprint:pageFingerprint,content_hash:contentHash,observation_fingerprint:observationFingerprint,
        outcome_state:outcomeState,evidence_strength:strength,evidence_codes:unique,
        reference_kind:referenceKind,reference_hash:referenceHash,masked_reference:maskedReference
      };
    }
  });
  const result=injected?.[0]?.result;
  if(!result||!/^[a-f0-9]{64}$/.test(String(result.observation_fingerprint||''))){
    throw new Error('Chrome could not create the destination outcome fingerprint.');
  }
  return result;
}

async function browserTransactionOutcomeObserveV2250(payload={}){
  const [tab]=await chrome.tabs.query({active:true,currentWindow:true});
  if(!tab?.id||!/^https?:/i.test(String(tab.url||'')))throw new Error('Open the transaction destination before checking its outcome.');
  const local=await browserTransactionOutcomeCaptureV2250(tab.id,payload);
  const response=await browserTransactionOutcomeApiV2250('observe',{
    runtime_id:String(payload.runtime_id||''),agent_id:Number(payload.agent_id||0),intent_id:String(payload.intent_id||''),
    domain_matches:Boolean(local.domain_matches),domain:String(local.domain||''),observed_domain_hash:String(local.observed_domain_hash||''),
    page_fingerprint:String(local.page_fingerprint||''),content_hash:String(local.content_hash||''),
    observation_fingerprint:String(local.observation_fingerprint||''),outcome_state:String(local.outcome_state||'ambiguous'),
    evidence_strength:String(local.evidence_strength||'weak'),evidence_codes:Array.isArray(local.evidence_codes)?local.evidence_codes:[],
    reference_kind:String(local.reference_kind||''),reference_hash:String(local.reference_hash||'')
  });
  if(String(response&&response.outcome&&response.outcome.outcome_state||'')==='confirmed'){
    try{await browserTransactionContinuityEnsureV2260({
      runtime_id:String(payload.runtime_id||''),agent_id:Number(payload.agent_id||0),intent_id:String(payload.intent_id||'')
    });}catch(_error){}
  }
  return {...response,local:{masked_reference:String(local.masked_reference||'')}};
}

async function browserTransactionOutcomeResolveV2250(payload={}){
  const response=await browserTransactionOutcomeApiV2250('resolve',{
    runtime_id:String(payload.runtime_id||''),agent_id:Number(payload.agent_id||0),intent_id:String(payload.intent_id||''),
    resolution:String(payload.resolution||''),acknowledgement:String(payload.acknowledgement||'')
  });
  if(String(payload.resolution||'')==='confirmed_completed'){
    try{await browserTransactionContinuityEnsureV2260({
      runtime_id:String(payload.runtime_id||''),agent_id:Number(payload.agent_id||0),intent_id:String(payload.intent_id||'')
    });}catch(_error){}
  }
  return response;
}

async function browserTransactionExecuteV2240(payload={}){
  const runtimeId=String(payload.runtime_id||''),intentId=String(payload.intent_id||''),reviewHash=String(payload.review_hash||'');
  const [tab]=await chrome.tabs.query({active:true,currentWindow:true});
  if(!tab?.id||!runtimeId||!intentId)throw new Error('Final submission review is incomplete.');
  await browserTransactionApiV2240('approve',{
    runtime_id:runtimeId,agent_id:Number(payload.agent_id||0),intent_id:intentId,
    review_hash:reviewHash,acknowledgement:'reviewed_exact_submission'
  });
  let current=await browserTransactionCaptureV2240(tab.id,payload);
  const claim=await browserTransactionApiV2240('claim',{
    runtime_id:runtimeId,agent_id:Number(payload.agent_id||0),intent_id:intentId,
    domain:String(current.domain||''),page_fingerprint:String(current.page_fingerprint||''),
    form_fingerprint:String(current.form_fingerprint||''),submit_fingerprint:String(current.submit_fingerprint||''),
    review_hash:String(current.review_hash||'')
  });
  const permitToken=String(claim&&claim.permit_token||''),contract=claim&&claim.contract||null;
  if(!permitToken||!contract)throw new Error('Final-submission permit could not be claimed.');
  const complete=async(dispatched,verified,code)=>{
    try{return await browserTransactionApiV2240('complete',{
      runtime_id:runtimeId,agent_id:Number(payload.agent_id||0),intent_id:intentId,permit_token:permitToken,
      dispatched:Boolean(dispatched),verified:Boolean(verified),result_code:String(code||'submission_failed')
    });}catch(_error){return null;}
  };
  current=await browserTransactionCaptureV2240(tab.id,payload);
  for(const key of ['page_fingerprint','form_fingerprint','submit_fingerprint','review_hash']){
    if(String(current[key]||'')!==String(contract[key]||'')){
      await complete(false,false,'review_state_changed_after_permit');
      throw new Error('The reviewed form changed after authorization. Nothing was submitted.');
    }
  }
  let dispatchStarted=false;
  try{
    dispatchStarted=true;
    const webResult=await browserWebInteractionExecuteV2210({
      runtime_id:runtimeId,agent_id:Number(payload.agent_id||0),
      interaction_id:String(payload.web_interaction_id||''),action_key:String(payload.web_action_key||'submit'),
      element_key:String(payload.element_key||''),element_fingerprint:String(payload.element_fingerprint||''),value:''
    });
    const verified=Boolean(webResult&&webResult.outcome&&webResult.outcome.verified);
    await complete(true,verified,verified?'submission_verified':'submission_dispatch_uncertain');
    let outcomeVerification=null;
    try{
      await new Promise(resolve=>setTimeout(resolve,450));
      outcomeVerification=await browserTransactionOutcomeObserveV2250({
        runtime_id:runtimeId,agent_id:Number(payload.agent_id||0),intent_id:intentId,expected_domain:String(current.domain||'')
      });
    }catch(_error){}
    const outcomeConfirmed=String(outcomeVerification?.outcome?.outcome_state||'')==='confirmed';
    return {
      intent_id:intentId,outcome:webResult&&webResult.outcome||null,dispatched:true,verified,
      uncertain:!verified&&!outcomeConfirmed,outcome_confirmed:outcomeConfirmed,outcome_verification:outcomeVerification
    };
  }catch(error){
    await complete(dispatchStarted,false,dispatchStarted?'submission_dispatch_uncertain':'submission_not_dispatched');
    if(dispatchStarted){
      let outcomeVerification=null;
      try{
        await new Promise(resolve=>setTimeout(resolve,650));
        outcomeVerification=await browserTransactionOutcomeObserveV2250({
          runtime_id:runtimeId,agent_id:Number(payload.agent_id||0),intent_id:intentId,expected_domain:String(current.domain||'')
        });
      }catch(_error){}
      const outcomeConfirmed=String(outcomeVerification?.outcome?.outcome_state||'')==='confirmed';
      return {
        intent_id:intentId,outcome:null,dispatched:true,verified:false,uncertain:!outcomeConfirmed,
        outcome_confirmed:outcomeConfirmed,outcome_verification:outcomeVerification,
        execution_error:'Submission dispatch may have started but could not be verified. '+String(error&&error.message||'Review the destination before any retry.')
      };
    }
    const wrapped=new Error(String(error&&error.message||'Submission was not dispatched.'));
    wrapped.code=String(error&&error.code||'submission_not_dispatched');
    throw wrapped;
  }
}

async function browserWebInteractionApiV2210(action, payload = {}) {
  return authorizedFetch('/api/extension-web-interaction-v2210.php', {
    method:'POST',
    json:{ action:String(action || 'actions'), ...payload }
  }, 'agent.message');
}

async function browserWebPageIdentityV2210(tabId) {
  const injected=await chrome.scripting.executeScript({
    target:{tabId},
    func:async()=>{
      const sha=async value=>{
        const digest=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(String(value||'')));
        return [...new Uint8Array(digest)].map(byte=>byte.toString(16).padStart(2,'0')).join('');
      };
      return {
        domain:String(location.hostname||'').toLowerCase(),
        page_fingerprint:await sha(String(location.href||''))
      };
    }
  });
  const identity=injected?.[0]?.result;
  if(!identity?.domain||!/^[a-f0-9]{64}$/.test(String(identity.page_fingerprint||'')))throw new Error('The active page could not be identified for controlled interaction.');
  return identity;
}

async function browserWebInteractionObserveV2210(payload = {}) {
  const [tab]=await chrome.tabs.query({active:true,currentWindow:true});
  if(!tab?.id||!/^https?:/i.test(String(tab.url||'')))throw new Error('Open a normal web page before scanning controls.');
  const injected=await chrome.scripting.executeScript({
    target:{tabId:tab.id},
    func:async()=>{
      const sha=async value=>{
        const digest=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(String(value||'')));
        return [...new Uint8Array(digest)].map(byte=>byte.toString(16).padStart(2,'0')).join('');
      };
      const clip=(value,max=180)=>String(value||'').replace(/\s+/g,' ').trim().slice(0,max);
      const visible=el=>{
        if(!(el instanceof Element))return false;
        const style=getComputedStyle(el);
        if(style.display==='none'||style.visibility==='hidden'||Number(style.opacity||1)===0)return false;
        const rect=el.getBoundingClientRect();
        return rect.width>1&&rect.height>1&&rect.bottom>=0&&rect.right>=0&&rect.top<=innerHeight&&rect.left<=innerWidth;
      };
      const labelFor=el=>{
        const aria=clip(el.getAttribute('aria-label'));
        if(aria)return aria;
        if(el.id){
          try{
            const label=document.querySelector('label[for="'+CSS.escape(el.id)+'"]');
            if(label)return clip(label.innerText||label.textContent);
          }catch(_error){}
        }
        const parent=el.closest('label');
        if(parent)return clip(parent.innerText||parent.textContent);
        return clip(el.innerText||el.textContent||el.getAttribute('placeholder')||el.getAttribute('title')||el.getAttribute('name'));
      };
      const state=globalThis.__vp3WebRuntimeV2210||(globalThis.__vp3WebRuntimeV2210={epoch:0,keys:new WeakMap(),observer:null});
      if(!state.observer){
        state.observer=new MutationObserver(()=>{state.epoch+=1;});
        state.observer.observe(document.documentElement,{subtree:true,childList:true,attributes:true,characterData:true});
      }
      const selector='a[href],button,input,textarea,select,[role="button"],[role="link"],[role="checkbox"],[role="radio"],[contenteditable="true"],[tabindex]';
      const nodes=[...document.querySelectorAll(selector)].filter(visible).slice(0,240);
      const elements=[];
      const fingerprints=[];
      for(const el of nodes){
        if(elements.length>=80)break;
        const tag=String(el.tagName||'').toLowerCase();
        const inputType=tag==='input'?String(el.getAttribute('type')||'text').toLowerCase():'';
        const role=String(el.getAttribute('role')||'').toLowerCase();
        let kind='control';
        if(tag==='a'&&el.href)kind='link';
        else if(tag==='button'||role==='button'||['submit','button','reset'].includes(inputType))kind='button';
        else if(inputType==='checkbox'||role==='checkbox')kind='checkbox';
        else if(inputType==='radio'||role==='radio')kind='radio';
        else if(tag==='select')kind='select';
        else if(tag==='textarea')kind='textarea';
        else if(tag==='input')kind='input';
        const label=labelFor(el);
        const name=clip(el.getAttribute('name'),120);
        const placeholder=clip(el.getAttribute('placeholder'),160);
        const ariaLabel=clip(el.getAttribute('aria-label'),160);
        const autocomplete=clip(el.getAttribute('autocomplete'),80).toLowerCase();
        let targetHost='',targetUrl='',formActionHost='';
        if(tag==='a'&&el.href){try{const parsed=new URL(el.href,location.href);targetHost=parsed.hostname.toLowerCase();targetUrl=parsed.href;}catch(_error){}}
        if(el.form){try{formActionHost=new URL(el.form.action||location.href,location.href).hostname.toLowerCase();}catch(_error){}}
        const semantic=[tag,inputType,role,name,autocomplete,label,placeholder,ariaLabel,targetHost,formActionHost].join('|').toLowerCase();
        const fingerprint=await sha(semantic);
        let key=state.keys.get(el);
        if(!key){key=crypto.randomUUID();state.keys.set(el,key);}
        const sensitive=inputType==='password'
          ||/(?:current-password|new-password|one-time-code|cc-(?:number|csc|exp|name)|transaction-|webauthn)/i.test(autocomplete)
          ||/\b(?:password|passcode|pin|security code|verification code|one[- ]time|otp|2fa|mfa|credit card|card number|cvv|cvc|social security|ssn|access token|api key|secret key|private key|medical|diagnosis|prescription|insurance member|bank account|routing number)\b/i.test(semantic);
        const submitLike=(tag==='button'&&String(el.getAttribute('type')||'submit').toLowerCase()==='submit')||inputType==='submit';
        const dangerous=submitLike||/\b(?:submit|send|publish|post|delete|remove|destroy|purchase|buy|order|checkout|pay|book|reserve|confirm|transfer|wire|sign|accept|agree|save changes|update account|create account|close account|cancel subscription|unsubscribe|invite|share)\b/i.test(semantic);
        const options=kind==='select'?[...el.options].slice(0,30).map(option=>({value:clip(option.value,160),label:clip(option.textContent,160)})):[];
        elements.push({
          element_key:key,element_fingerprint:fingerprint,kind,tag,input_type:inputType,role,
          label,name,placeholder,aria_label:ariaLabel,autocomplete,target_host:targetHost,target_url:targetUrl,form_action_host:formActionHost,
          disabled:Boolean(el.disabled)||el.getAttribute('aria-disabled')==='true',
          checked:'checked'in el?Boolean(el.checked):null,
          sensitive,submit_like:submitLike,dangerous,options
        });
        fingerprints.push(fingerprint);
      }
      return {
        domain:String(location.hostname||'').toLowerCase(),
        page_fingerprint:await sha(String(location.href||'')),
        dom_fingerprint:await sha(fingerprints.sort().join('|')),
        mutation_epoch:Number(state.epoch||0),
        elements
      };
    }
  });
  const observation=injected?.[0]?.result;
  if(!observation?.domain||!Array.isArray(observation.elements))throw new Error('Chrome could not inspect interactive controls on this page.');
  const authority=await browserWebInteractionApiV2210('observe',{
    runtime_id:String(payload.runtime_id||''),
    agent_id:Number(payload.agent_id||0),
    domain:String(observation.domain||''),
    page_fingerprint:String(observation.page_fingerprint||''),
    dom_fingerprint:String(observation.dom_fingerprint||''),
    mutation_epoch:Number(observation.mutation_epoch||0),
    element_count:observation.elements.length
  });
  return {
    tab_id:tab.id,title:String(tab.title||'').slice(0,180),
    domain:observation.domain,page_fingerprint:observation.page_fingerprint,
    dom_fingerprint:observation.dom_fingerprint,mutation_epoch:observation.mutation_epoch,
    elements:observation.elements,authority:authority?.observation||null,
    actions:authority?.actions||null
  };
}

async function browserWebWaitForTabV2210(tabId, beforeUrl, timeoutMs=6000) {
  return new Promise(resolve=>{
    let settled=false;
    const finish=async()=>{
      if(settled)return;settled=true;chrome.tabs.onUpdated.removeListener(onUpdated);clearTimeout(timer);
      const tab=await chrome.tabs.get(tabId).catch(()=>null);
      resolve(tab);
    };
    const onUpdated=(id,changeInfo)=>{
      if(id!==tabId)return;
      if(changeInfo.url&&changeInfo.url!==beforeUrl)return finish();
      if(changeInfo.status==='complete')return finish();
    };
    const timer=setTimeout(finish,timeoutMs);
    chrome.tabs.onUpdated.addListener(onUpdated);
  });
}

async function browserWebInteractionExecuteV2210(payload = {}) {
  const [tab]=await chrome.tabs.query({active:true,currentWindow:true});
  if(!tab?.id||!/^https?:/i.test(String(tab.url||'')))throw new Error('Open the approved web page before running this interaction.');
  const identity=await browserWebPageIdentityV2210(tab.id);
  const claim=await browserWebInteractionApiV2210('claim',{
    runtime_id:String(payload.runtime_id||''),agent_id:Number(payload.agent_id||0),
    interaction_id:String(payload.interaction_id||''),
    domain:String(identity.domain||''),page_fingerprint:String(identity.page_fingerprint||'')
  });
  const contract=claim?.contract||null,permitToken=String(claim?.permit_token||'');
  if(!contract||!permitToken)throw new Error('The Web interaction permit could not be claimed.');
  const requestedAction=String(payload.action_key||'');
  const requestedFp=String(payload.element_fingerprint||'');
  const failClaim=async code=>{
    try{
      await browserWebInteractionApiV2210('complete',{
        runtime_id:String(payload.runtime_id||''),agent_id:Number(payload.agent_id||0),
        interaction_id:String(payload.interaction_id||''),permit_token:permitToken,verified:false,result_code:String(code||'permit_contract_mismatch')
      });
    }catch(_error){}
  };
  if(requestedAction!==String(contract.action_key||'')||requestedFp!==String(contract.element_fingerprint||'')){
    await failClaim('permit_contract_mismatch');
    throw new Error('The local interaction no longer matches the server-authorized permit.');
  }
  const rawValue=String(payload.value??'').slice(0,4000);
  if(Number(contract.value_length||0)!==rawValue.length&&['type','select','toggle'].includes(requestedAction)){
    await failClaim('value_changed_after_preview');
    throw new Error('The interaction value changed after preview. Preview it again.');
  }
  const beforeUrl=String(tab.url||'');
  let outcome={verified:false,result_code:'unverified'};
  try{
    const injected=await chrome.scripting.executeScript({
      target:{tabId:tab.id},
      args:[{
        element_key:String(payload.element_key||''),element_fingerprint:requestedFp,
        action_key:requestedAction,value:rawValue,
        requires_checkpoint:Boolean(contract.requires_checkpoint),target_host:String(contract.target_host||'')
      }],
      func:async args=>{
        const sha=async value=>{
          const digest=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(String(value||'')));
          return [...new Uint8Array(digest)].map(byte=>byte.toString(16).padStart(2,'0')).join('');
        };
        const clip=(value,max=180)=>String(value||'').replace(/\s+/g,' ').trim().slice(0,max);
        const labelFor=el=>{
          const aria=clip(el.getAttribute('aria-label'));if(aria)return aria;
          if(el.id){try{const l=document.querySelector('label[for="'+CSS.escape(el.id)+'"]');if(l)return clip(l.innerText||l.textContent);}catch(_error){}}
          const parent=el.closest('label');if(parent)return clip(parent.innerText||parent.textContent);
          return clip(el.innerText||el.textContent||el.getAttribute('placeholder')||el.getAttribute('title')||el.getAttribute('name'));
        };
        const state=globalThis.__vp3WebRuntimeV2210||(globalThis.__vp3WebRuntimeV2210={epoch:0,keys:new WeakMap(),observer:null});
        if(!state.observer){state.observer=new MutationObserver(()=>{state.epoch+=1;});state.observer.observe(document.documentElement,{subtree:true,childList:true,attributes:true,characterData:true});}
        const nodes=[...document.querySelectorAll('a[href],button,input,textarea,select,[role="button"],[role="link"],[role="checkbox"],[role="radio"],[contenteditable="true"],[tabindex]')].slice(0,320);
        const fingerprint=async el=>{
          const tag=String(el.tagName||'').toLowerCase();
          const inputType=tag==='input'?String(el.getAttribute('type')||'text').toLowerCase():'';
          const role=String(el.getAttribute('role')||'').toLowerCase();
          let host='',formHost='';if(tag==='a'&&el.href){try{host=new URL(el.href,location.href).hostname.toLowerCase();}catch(_error){}}
          if(el.form){try{formHost=new URL(el.form.action||location.href,location.href).hostname.toLowerCase();}catch(_error){}}
          return sha([tag,inputType,role,clip(el.getAttribute('name'),120),clip(el.getAttribute('autocomplete'),80).toLowerCase(),labelFor(el),clip(el.getAttribute('placeholder'),160),clip(el.getAttribute('aria-label'),160),host,formHost].join('|').toLowerCase());
        };
        let el=nodes.find(node=>state.keys.get(node)===args.element_key)||null;
        if(el&&(await fingerprint(el))!==args.element_fingerprint)el=null;
        let reacquired=false;
        if(!el){
          const matches=[];
          for(const node of nodes){if((await fingerprint(node))===args.element_fingerprint)matches.push(node);if(matches.length>1)break;}
          if(matches.length!==1)return {verified:false,result_code:matches.length>1?'stale_ambiguous':'stale_missing'};
          el=matches[0];state.keys.set(el,args.element_key||crypto.randomUUID());reacquired=true;
        }
        if(el.disabled||el.getAttribute('aria-disabled')==='true')return {verified:false,result_code:'control_disabled',reacquired};
        const tag=String(el.tagName||'').toLowerCase();
        const inputType=tag==='input'?String(el.getAttribute('type')||'text').toLowerCase():'';
        const autocomplete=clip(el.getAttribute('autocomplete'),80).toLowerCase();
        const semantic=[tag,inputType,String(el.getAttribute('role')||''),clip(el.getAttribute('name'),120),autocomplete,labelFor(el),clip(el.getAttribute('placeholder'),160),clip(el.getAttribute('aria-label'),160)].join(' ').toLowerCase();
        const sensitive=inputType==='password'||/(?:current-password|new-password|one-time-code|cc-(?:number|csc|exp|name)|transaction-|webauthn)/i.test(autocomplete)||/\b(?:password|passcode|pin|security code|verification code|one[- ]time|otp|2fa|mfa|credit card|card number|cvv|cvc|social security|ssn|access token|api key|secret key|private key|medical|diagnosis|prescription|insurance member|bank account|routing number)\b/i.test(semantic);
        const submitLike=(tag==='button'&&String(el.getAttribute('type')||'submit').toLowerCase()==='submit')||inputType==='submit';
        const dangerous=submitLike||/\b(?:submit|send|publish|post|delete|remove|destroy|purchase|buy|order|checkout|pay|book|reserve|confirm|transfer|wire|sign|accept|agree|save changes|update account|create account|close account|cancel subscription|unsubscribe|invite|share)\b/i.test(semantic);
        if(sensitive&&['type','clear','select','toggle','submit'].includes(args.action_key))return {verified:false,result_code:'sensitive_manual_only',reacquired};
        if(dangerous&&!args.requires_checkpoint)return {verified:false,result_code:'checkpoint_mismatch',reacquired};
        const beforeEpoch=Number(state.epoch||0),beforeExpanded=el.getAttribute('aria-expanded'),beforePressed=el.getAttribute('aria-pressed'),beforeAriaChecked=el.getAttribute('aria-checked'),beforeChecked='checked'in el?Boolean(el.checked):null;
        const setValue=value=>{
          const proto=tag==='textarea'?HTMLTextAreaElement.prototype:HTMLInputElement.prototype;
          const desc=Object.getOwnPropertyDescriptor(proto,'value');
          if(desc?.set)desc.set.call(el,value);else el.value=value;
          el.dispatchEvent(new InputEvent('input',{bubbles:true,inputType:'insertText',data:null}));
          el.dispatchEvent(new Event('change',{bubbles:true}));
        };
        if(args.action_key==='focus'){
          el.scrollIntoView({block:'center',inline:'nearest'});el.focus({preventScroll:true});
          return {verified:document.activeElement===el,result_code:document.activeElement===el?'focus_verified':'focus_unverified',reacquired};
        }
        if(args.action_key==='scroll'){
          el.scrollIntoView({block:'center',inline:'nearest'});await new Promise(r=>setTimeout(r,80));
          const rect=el.getBoundingClientRect(),ok=rect.bottom>=0&&rect.top<=innerHeight&&rect.right>=0&&rect.left<=innerWidth;
          return {verified:ok,result_code:ok?'viewport_verified':'viewport_unverified',reacquired};
        }
        if(args.action_key==='type'||args.action_key==='clear'){
          if(!['input','textarea'].includes(tag)||['password','file','hidden','checkbox','radio','submit','button','reset'].includes(inputType))return {verified:false,result_code:'field_not_typable',reacquired};
          const value=args.action_key==='clear'?'':String(args.value||'');setValue(value);
          const ok=String(el.value||'')===value;
          return {verified:ok,result_code:ok?(args.action_key==='clear'?'clear_verified':'value_verified'):'value_unverified',reacquired};
        }
        if(args.action_key==='select'){
          if(tag!=='select')return {verified:false,result_code:'control_not_select',reacquired};
          el.value=String(args.value||'');el.dispatchEvent(new Event('input',{bubbles:true}));el.dispatchEvent(new Event('change',{bubbles:true}));
          const ok=String(el.value||'')===String(args.value||'');
          return {verified:ok,result_code:ok?'option_verified':'option_unverified',reacquired};
        }
        if(args.action_key==='toggle'){
          const toggleRole=String(el.getAttribute('role')||'').toLowerCase();
          const nativeToggle=('checked'in el)&&['checkbox','radio'].includes(inputType);
          const ariaToggle=['checkbox','radio'].includes(toggleRole);
          if(!nativeToggle&&!ariaToggle)return {verified:false,result_code:'control_not_toggle',reacquired};
          const desired=String(args.value||'')==='true';
          if((inputType==='radio'||toggleRole==='radio')&&!desired)return {verified:false,result_code:'radio_uncheck_unsupported',reacquired};
          const current=nativeToggle?Boolean(el.checked):el.getAttribute('aria-checked')==='true';
          if(current!==desired)el.click();
          await new Promise(r=>setTimeout(r,120));
          const after=nativeToggle?Boolean(el.checked):el.getAttribute('aria-checked')==='true';
          const ok=after===desired;
          return {verified:ok,result_code:ok?'checked_verified':'checked_unverified',reacquired};
        }
        if(args.action_key==='open_link'){
          if(tag!=='a'||!el.href)return {verified:false,result_code:'control_not_link',reacquired};
          let url;try{url=new URL(el.href,location.href);}catch(_error){return {verified:false,result_code:'link_invalid',reacquired};}
          if(!/^https?:$/.test(url.protocol))return {verified:false,result_code:'link_protocol_blocked',reacquired};
          return {verified:false,result_code:'navigation_ready',navigate_url:url.href,target_host:url.hostname.toLowerCase(),reacquired};
        }
        if(args.action_key==='submit'){
          if(!submitLike)return {verified:false,result_code:'control_not_submit',reacquired};
          let submitHost=String(location.hostname||'').toLowerCase();
          if(el.form){try{submitHost=new URL(el.form.action||location.href,location.href).hostname.toLowerCase();}catch(_error){return {verified:false,result_code:'submission_target_invalid',reacquired};}}
          if(submitHost!==String(location.hostname||'').toLowerCase()||(args.target_host&&submitHost!==String(args.target_host||'').toLowerCase()))return {verified:false,result_code:'submission_domain_blocked',reacquired};
          if(el.form&&typeof el.form.requestSubmit==='function')el.form.requestSubmit(el);else el.click();
          await new Promise(r=>setTimeout(r,450));
          const changed=Number(state.epoch||0)>beforeEpoch;
          return {verified:changed,result_code:changed?'submission_verified':'submission_unverified',reacquired};
        }
        if(args.action_key==='click'){
          if(tag==='a'&&el.href)return {verified:false,result_code:'use_open_link',reacquired};
          el.scrollIntoView({block:'center',inline:'nearest'});el.click();await new Promise(r=>setTimeout(r,350));
          const changed=Number(state.epoch||0)>beforeEpoch||el.getAttribute('aria-expanded')!==beforeExpanded||el.getAttribute('aria-pressed')!==beforePressed||el.getAttribute('aria-checked')!==beforeAriaChecked||('checked'in el&&Boolean(el.checked)!==beforeChecked);
          return {verified:changed,result_code:changed?'click_verified':'click_unverified',reacquired};
        }
        return {verified:false,result_code:'action_unsupported',reacquired};
      }
    });
    outcome=injected?.[0]?.result||outcome;
    if(outcome?.navigate_url){
      const url=new URL(String(outcome.navigate_url));
      const currentHost=String(identity.domain||'').toLowerCase();
      if(url.hostname.toLowerCase()!==currentHost||url.hostname.toLowerCase()!==String(contract.target_host||'').toLowerCase()){
        outcome={verified:false,result_code:'navigation_domain_blocked'};
      }else{
        await chrome.tabs.update(tab.id,{url:url.href});
        const after=await browserWebWaitForTabV2210(tab.id,beforeUrl);
        outcome={
          verified:Boolean(after?.url)&&String(after.url)===url.href,
          result_code:Boolean(after?.url)&&String(after.url)===url.href?'navigation_verified':'navigation_unverified'
        };
      }
    }else if(!outcome?.verified&&['click','submit'].includes(requestedAction)){
      const after=await browserWebWaitForTabV2210(tab.id,beforeUrl,1800);
      if(after?.url&&String(after.url)!==beforeUrl){
        let afterHost='';try{afterHost=new URL(String(after.url)).hostname.toLowerCase();}catch(_error){}
        outcome=afterHost===String(identity.domain||'').toLowerCase()
          ?{verified:true,result_code:'navigation_verified'}
          :{verified:false,result_code:'navigation_outside_scope'};
      }
    }
  }catch(error){
    if(['click','submit'].includes(requestedAction)){
      const after=await browserWebWaitForTabV2210(tab.id,beforeUrl,1800);
      if(after?.url&&String(after.url)!==beforeUrl){
        let afterHost='';try{afterHost=new URL(String(after.url)).hostname.toLowerCase();}catch(_error){}
        outcome=afterHost===String(identity.domain||'').toLowerCase()
          ?{verified:true,result_code:'navigation_verified'}
          :{verified:false,result_code:'navigation_outside_scope'};
      }else outcome={verified:false,result_code:'execution_context_lost'};
    }else outcome={verified:false,result_code:'execution_error'};
  }
  let completion=null;
  try{
    completion=await browserWebInteractionApiV2210('complete',{
      runtime_id:String(payload.runtime_id||''),agent_id:Number(payload.agent_id||0),
      interaction_id:String(payload.interaction_id||''),permit_token:permitToken,
      verified:Boolean(outcome?.verified),result_code:String(outcome?.result_code||'unverified')
    });
  }catch(error){
    const wrapped=new Error('The browser interaction ran, but VP3 could not record its verification result. '+error.message);
    wrapped.code='verification_record_failed';throw wrapped;
  }
  return {outcome,proposal:completion?.proposal||null,remaining_interactions:completion?.remaining_interactions};
}

async function browserAgentRuntimeActionV2200(action, payload = {}) {
  const normalizedAction=String(action || 'list');
  const request={ ...payload };
  if(['tick','observe','verify_navigation','replan'].includes(normalizedAction)&&request.context){
    request.context=browserContextPayload(request.context);
  }
  return authorizedFetch('/api/extension-agent-runtime-v2200.php', {
    method:'POST',
    json:{ action:normalizedAction, ...request }
  }, 'agent.message');
}

async function browserAgentRuntimeNavigateV2200(rawUrl) {
  const { base_url }=await config();
  const base=new URL(cleanBaseUrl(base_url));
  const url=new URL(String(rawUrl || ''),base.origin+'/');
  if(!/^https?:$/.test(url.protocol)||url.origin!==base.origin){
    throw new Error('Browser Agent Runtime navigation is limited to the connected VP3 installation.');
  }
  return browserDelegationNavigateV2190(url.toString());
}

async function browserAgentRuntimeCloseTabsV2200(tabIds) {
  const ids=[...new Set((Array.isArray(tabIds)?tabIds:[]).map(Number).filter(id=>Number.isInteger(id)&&id>0))].slice(0,24);
  if(!ids.length)return {closed:[]};
  const closed=[];
  for(const id of ids){
    try{await chrome.tabs.remove(id);closed.push(id);}catch(_error){}
  }
  return {closed};
}

async function browserDelegationActionV2190(action, payload = {}) {
  const normalizedAction=String(action || 'list');
  const request={ ...payload };
  if(['preview','create','verify_navigation'].includes(normalizedAction)&&request.context){
    request.context=browserContextPayload(request.context);
  }
  return authorizedFetch('/api/extension-delegation-v2190.php', {
    method:'POST',
    json:{ action:normalizedAction, ...request }
  }, 'agent.message');
}

async function browserDelegationNavigateV2190(rawUrl) {
  const { base_url }=await config();
  const base=new URL(cleanBaseUrl(base_url));
  const url=new URL(String(rawUrl || ''),base.origin+'/');
  if(!/^https?:$/.test(url.protocol)||url.origin!==base.origin){
    throw new Error('Delegated navigation is limited to the authorized VP3 installation in v21.90.');
  }
  const tab=await chrome.tabs.create({url:url.toString(),active:true});
  if(!tab?.id)throw new Error('Delegated navigation could not open a VP3 tab.');
  await new Promise(resolve=>{
    let settled=false;
    const finish=()=>{if(settled)return;settled=true;chrome.tabs.onUpdated.removeListener(onUpdated);clearTimeout(timer);resolve();};
    const onUpdated=(tabId,changeInfo)=>{if(tabId===tab.id&&changeInfo.status==='complete')finish();};
    const timer=setTimeout(finish,12000);
    chrome.tabs.onUpdated.addListener(onUpdated);
  });
  const finalTab=await chrome.tabs.get(tab.id).catch(()=>tab);
  return {ok:true,tab_id:tab.id,source_url:String(finalTab?.url||url.toString()),title:String(finalTab?.title||'').slice(0,512)};
}

async function activeTabIdentity() {
  const [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
  if (!tab?.id || !/^https?:/i.test(String(tab.url || ''))) return { available: false, source_url: '' };
  return {
    available: true,
    tab_id: tab.id,
    window_id: tab.windowId,
    source_url: String(tab.url || ''),
    title: String(tab.title || '').slice(0, 512)
  };
}

async function activeCapture(tabHint = null) {
  let tab = tabHint;
  if (!tab?.id) [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
  if (!tab?.id || !/^https?:/i.test(String(tab.url || ''))) return { available: false, reason: 'Open a normal web page to capture content.' };
  let result = { selected_text: '', canonical_url: '', media: null };
  try {
    const injected = await chrome.scripting.executeScript({
      target: { tabId: tab.id },
      func: async () => {
        const selected_text = String(window.getSelection?.() || '').trim();
        const canonical_url = document.querySelector('link[rel="canonical"]')?.href || '';
        const description = document.querySelector('meta[name="description"]')?.content || document.querySelector('meta[property="og:description"]')?.content || '';
        const author = document.querySelector('meta[name="author"]')?.content || '';
        const site_name = document.querySelector('meta[property="og:site_name"]')?.content || '';
        const language = document.documentElement?.lang || '';
        const pageText = String(document.body?.innerText || '').replace(/\s+/g, ' ').trim().slice(0, 1000000);
        let page_text_sha256 = '';
        if (pageText) {
          const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(pageText));
          page_text_sha256 = [...new Uint8Array(digest)].map(byte => byte.toString(16).padStart(2, '0')).join('');
        }
        const candidate = document.querySelector('video, audio');
        let media = null;
        if (candidate) {
          const pageUrl = location.href;
          const rawSrc = candidate.currentSrc || candidate.src || '';
          const sourceUrl = /^https?:/i.test(rawSrc) ? rawSrc : pageUrl;
          const isYoutube = /(^|\.)youtube\.com$/i.test(location.hostname) || /(^|\.)youtu\.be$/i.test(location.hostname);
          const tag = candidate.tagName.toLowerCase();
          media = {
            kind: isYoutube ? 'youtube_clip' : (tag === 'audio' ? 'audio_reference' : 'video_reference'),
            source_media_url: isYoutube ? pageUrl : sourceUrl,
            source_media_title: document.title || '',
            source_media_kind: isYoutube ? 'youtube' : tag,
            current_time: Number.isFinite(candidate.currentTime) ? candidate.currentTime : 0,
            duration: Number.isFinite(candidate.duration) ? candidate.duration : 0,
            paused: Boolean(candidate.paused)
          };
        }
        return { selected_text, canonical_url, page_text_sha256, media, metadata:{ description, author, site_name, language } };
      }
    });
    result = injected?.[0]?.result || result;
  } catch {
    // Chrome blocks injection on privileged pages. Tab metadata remains usable.
  }
  return {
    available: true,
    tab_id: tab.id,
    window_id: tab.windowId,
    source_url: tab.url || '',
    canonical_url: result.canonical_url || tab.url || '',
    title: String(tab.title || '').slice(0, 512),
    selected_text: utf8Limit(String(result.selected_text || ''), 32768),
    page_text_sha256: /^[a-f0-9]{64}$/i.test(String(result.page_text_sha256 || '')) ? String(result.page_text_sha256).toLowerCase() : '',
    media: result.media || null,
    metadata: result.metadata || { description:'', author:'', site_name:'', language:'' },
    captured_at: new Date().toISOString()
  };
}

async function selectScreenshotRegion() {
  const [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
  if (!tab?.id || !/^https?:/i.test(String(tab.url || ''))) throw new Error('Open a normal web page before capturing a screenshot.');
  const injected = await chrome.scripting.executeScript({
    target: { tabId: tab.id },
    func: () => new Promise((resolve) => {
      document.getElementById('vp3-region-capture-overlay')?.remove();
      const overlay = document.createElement('div');
      overlay.id = 'vp3-region-capture-overlay';
      Object.assign(overlay.style, { position:'fixed', inset:'0', zIndex:'2147483647', cursor:'crosshair', background:'rgba(0,0,0,.18)', userSelect:'none' });
      const hint = document.createElement('div');
      hint.textContent = 'Drag to capture a region · Esc to cancel';
      Object.assign(hint.style, { position:'fixed', top:'16px', left:'50%', transform:'translateX(-50%)', background:'#111', color:'#fff', padding:'8px 12px', borderRadius:'8px', font:'13px system-ui', pointerEvents:'none' });
      const box = document.createElement('div');
      Object.assign(box.style, { position:'fixed', border:'2px solid #fff', background:'rgba(255,255,255,.10)', boxShadow:'0 0 0 9999px rgba(0,0,0,.18)', display:'none', pointerEvents:'none' });
      overlay.append(hint, box);
      document.documentElement.append(overlay);
      let startX = 0, startY = 0, dragging = false;
      const cleanup = (value) => { window.removeEventListener('keydown', onKey, true); overlay.remove(); resolve(value); };
      const onKey = (event) => { if (event.key === 'Escape') { event.preventDefault(); cleanup(null); } };
      window.addEventListener('keydown', onKey, true);
      overlay.addEventListener('pointerdown', (event) => {
        dragging = true; startX = event.clientX; startY = event.clientY; box.style.display = 'block'; overlay.setPointerCapture(event.pointerId);
      });
      overlay.addEventListener('pointermove', (event) => {
        if (!dragging) return;
        const x = Math.min(startX, event.clientX), y = Math.min(startY, event.clientY);
        const width = Math.abs(event.clientX - startX), height = Math.abs(event.clientY - startY);
        Object.assign(box.style, { left:`${x}px`, top:`${y}px`, width:`${width}px`, height:`${height}px` });
      });
      overlay.addEventListener('pointerup', (event) => {
        if (!dragging) return;
        dragging = false;
        const x = Math.max(0, Math.min(startX, event.clientX));
        const y = Math.max(0, Math.min(startY, event.clientY));
        const width = Math.abs(event.clientX - startX);
        const height = Math.abs(event.clientY - startY);
        if (width < 8 || height < 8) return cleanup(null);
        cleanup({ x, y, width, height, device_pixel_ratio: window.devicePixelRatio || 1, viewport_width: innerWidth, viewport_height: innerHeight });
      });
    })
  });
  const rect = injected?.[0]?.result;
  if (!rect) return { cancelled: true };
  await vp3ScreenshotThrottle();
  const dataUrl = await chrome.tabs.captureVisibleTab(tab.windowId, { format: 'png' });
  const source = await fetch(dataUrl);
  const bitmap = await createImageBitmap(await source.blob());
  const viewportWidth = Math.max(1, Number(rect.viewport_width || 0));
  const viewportHeight = Math.max(1, Number(rect.viewport_height || 0));
  const fallbackScale = Math.max(0.5, Number(rect.device_pixel_ratio || 1));
  const scaleX = Number.isFinite(bitmap.width / viewportWidth) ? bitmap.width / viewportWidth : fallbackScale;
  const scaleY = Number.isFinite(bitmap.height / viewportHeight) ? bitmap.height / viewportHeight : fallbackScale;
  const sx = Math.min(bitmap.width - 1, Math.max(0, Math.round(rect.x * scaleX)));
  const sy = Math.min(bitmap.height - 1, Math.max(0, Math.round(rect.y * scaleY)));
  const sw = Math.min(bitmap.width - sx, Math.max(1, Math.round(rect.width * scaleX)));
  const sh = Math.min(bitmap.height - sy, Math.max(1, Math.round(rect.height * scaleY)));
  const canvas = new OffscreenCanvas(sw, sh);
  const context = canvas.getContext('2d');
  context.drawImage(bitmap, sx, sy, sw, sh, 0, 0, sw, sh);
  bitmap.close();
  const blob = await canvas.convertToBlob({ type: 'image/png' });
  if (blob.size > 8 * 1024 * 1024) throw new Error('Captured screenshot is larger than 8 MB. Select a smaller region.');
  const array = new Uint8Array(await blob.arrayBuffer());
  let binary = '';
  for (let i = 0; i < array.length; i += 0x8000) binary += String.fromCharCode(...array.subarray(i, Math.min(i + 0x8000, array.length)));
  return {
    cancelled: false,
    data_url: `data:image/png;base64,${btoa(binary)}`,
    metadata: { width: sw, height: sh, device_pixel_ratio: Number(rect.device_pixel_ratio || 1), capture_scale_x: scaleX, capture_scale_y: scaleY, x: rect.x, y: rect.y }
  };
}

async function beginConnect(deviceName) {
  if (connectionFlowActive) throw new Error('A browser connection is already in progress.');
  connectionFlowActive = true;
  const generation = ++connectionGeneration;
  try {
  const installation_id = await ensureInstallation();
  const { base_url } = await config();
  if (!(await ensureOriginPermission(base_url, true))) throw new Error('VP3 site permission was not granted.');

  const redirect_uri = chrome.identity.getRedirectURL('vp3-connect');
  const state = uuid();
  const authorization = new URL(apiUrl(base_url, '/extension-connect.php'));
  authorization.searchParams.set('installation_id', installation_id);
  authorization.searchParams.set('device_name', String(deviceName || 'Chrome Browser').slice(0, 120));
  authorization.searchParams.set('extension_version', VP3_EXTENSION_VERSION);
  authorization.searchParams.set('redirect_uri', redirect_uri);
  authorization.searchParams.set('state', state);

  const callback = await chrome.identity.launchWebAuthFlow({
    url: authorization.toString(),
    interactive: true
  });
  if (!callback) throw new Error('VP3 connection was cancelled.');

  const result = new URL(callback);
  const expected = new URL(redirect_uri);
  if (result.origin !== expected.origin || result.pathname !== expected.pathname || result.hash || result.username || result.password) throw new Error('VP3 connection callback did not match this browser.');
  if (generation !== connectionGeneration) throw new Error('Browser connection was cancelled or changed.');
  if (result.searchParams.get('state') !== state) throw new Error('VP3 connection state did not match.');
  if (result.searchParams.get('error')) throw new Error('VP3 connection was cancelled.');
  const code = String(result.searchParams.get('code') || '');
  if (!/^[a-f0-9]{64}$/i.test(code)) throw new Error('VP3 did not return a valid connection code.');

  const payload = await fetchJson('/api/extension-token.php', {
    method: 'POST',
    json: { code, installation_id }
  }, base_url);
  if (!/^[a-f0-9]{64}$/i.test(String(payload.device_token || ''))) {
    throw new Error('VP3 did not return a valid device token.');
  }

  await withConnectionMutation(async () => {
    if (generation !== connectionGeneration || (await config()).base_url !== base_url) throw new Error('Browser connection was cancelled or changed.');
    await storage.set({ device_token: String(payload.device_token).toLowerCase() });
  });
  await storage.remove(['device_id','device_credential','connected_user','approved_capabilities','pending_connection','session']);
  await ensureProactiveNotificationAlarm();
  void pollProactiveNotifications();
  return currentAccount();
  } finally { connectionFlowActive = false; }
}

async function pollConnect() {
  // v21 connects synchronously through chrome.identity.launchWebAuthFlow().
  // Keep this message as a no-op compatibility surface for an older side panel.
  return publicState();
}

async function destinations() {
  return authorizedFetch('/api/extension-share-destinations.php', { method: 'GET' }, 'team.destinations.read');
}

async function thisPage(capture, cursor = '') {
  if (!capture?.available || !/^https?:\/\//i.test(String(capture.source_url || ''))) {
    return { source: null, items: [], next_cursor: '', has_more: false };
  }
  const query = new URLSearchParams({
    action: 'this_page',
    url: String(capture.source_url || ''),
    canonical_url: String(capture.canonical_url || ''),
    title: String(capture.title || '').slice(0, 512),
    source_version_hash: String(capture.page_text_sha256 || ''),
    limit: '25'
  });
  if (cursor) query.set('cursor', cursor);
  return (await authorizedFetch('/api/browser-source-feed-v2050.php?' + query.toString(), { method: 'GET' }, 'team.chat.read')).feed;
}

async function followingFeed(cursor = '') {
  const query = new URLSearchParams({ action: 'following', limit: '20' });
  if (cursor) query.set('cursor', cursor);
  return (await authorizedFetch('/api/browser-source-feed-v2050.php?' + query.toString(), { method: 'GET' }, 'team.chat.read')).feed;
}

async function sourceFeedAction(action, payload = {}) {
  const capability = ['save', 'research'].includes(action)
    ? 'knowledge.write'
    : ['publish', 'share_team'].includes(action)
      ? 'team.share.create'
      : 'team.chat.read';
  return authorizedFetch('/api/browser-source-feed-v2050.php', {
    method: 'POST',
    json: { action, ...payload }
  }, capability);
}

async function researchContext(browserShareId) {
  const query = new URLSearchParams({
    action: 'placements',
    browser_share_id: String(browserShareId || '')
  });
  return (await authorizedFetch('/api/research-projects-v2060.php?' + query.toString(), { method: 'GET' }, 'team.chat.read')).context;
}

async function researchAction(action, payload = {}) {
  return authorizedFetch('/api/research-projects-v2060.php', {
    method: 'POST',
    json: { action, ...payload }
  }, 'knowledge.write');
}

async function liveRoomsForSource(capture) {
  if (!capture?.available || !/^https?:\/\//i.test(String(capture.source_url || ''))) {
    return { source: null, rooms: [] };
  }
  const query = new URLSearchParams({
    action: 'source_rooms',
    url: String(capture.source_url || ''),
    canonical_url: String(capture.canonical_url || ''),
    title: String(capture.title || '').slice(0, 512)
  });
  return authorizedFetch('/api/live-rooms-v2070.php?' + query.toString(), { method: 'GET' }, 'team.chat.read');
}

async function liveRoomPoll(roomId, after = 0) {
  const query = new URLSearchParams({
    action: 'poll',
    room: String(roomId || ''),
    after: String(Math.max(0, Number(after || 0)))
  });
  return authorizedFetch('/api/live-rooms-v2070.php?' + query.toString(), { method: 'GET' }, 'team.chat.read');
}

async function liveRoomAction(action, payload = {}) {
  const capability = ['create', 'send', 'end'].includes(action) ? 'team.share.create' : 'team.chat.read';
  return authorizedFetch('/api/live-rooms-v2070.php', {
    method: 'POST',
    json: { action, ...payload }
  }, capability);
}


async function browserTrustGet(action, params = {}) {
  const query = new URLSearchParams({ action, ...Object.fromEntries(Object.entries(params).map(([k,v]) => [k, String(v ?? '')])) });
  return authorizedFetch('/api/browser-trust-v2080.php?' + query.toString(), { method: 'GET' }, 'team.chat.read');
}

async function browserTrustAction(action, payload = {}) {
  const capability = ['claim_create', 'claim_status'].includes(action) ? 'team.share.create' : 'team.chat.read';
  return authorizedFetch('/api/browser-trust-v2080.php', {
    method: 'POST',
    json: { action, ...payload }
  }, capability);
}

async function observeSource(capture) {
  if (!capture?.available || !/^https?:\/\//i.test(String(capture.source_url || '')) || !/^[a-f0-9]{64}$/i.test(String(capture.page_text_sha256 || ''))) {
    return { changed: false, source: null, changes: [] };
  }
  return browserTrustAction('observe_source', {
    url: String(capture.source_url || ''),
    canonical_url: String(capture.canonical_url || capture.source_url || ''),
    title: String(capture.title || '').slice(0, 512),
    source_version_hash: String(capture.page_text_sha256 || '').toLowerCase()
  });
}


async function browserSearchGet(action, params = {}) {
  const query = new URLSearchParams({ action, ...Object.fromEntries(Object.entries(params).filter(([,v]) => v !== undefined && v !== null && v !== '').map(([k,v]) => [k, String(v)])) });
  return authorizedFetch('/api/search-v2090.php?' + query.toString(), { method: 'GET' }, 'team.chat.read');
}

async function browserSearchAction(action, payload = {}) {
  return authorizedFetch('/api/search-v2090.php', { method: 'POST', json: { action, ...payload } }, 'team.chat.read');
}

function fallbackSelection(capture, rich = {}) {
  const selected = utf8Limit(String(capture?.selected_text || '').trim(), 32768);
  if (selected) return selected;
  const title = String(capture?.title || 'this page').trim() || 'this page';
  if (rich.screenshot?.data_url) return `Screenshot captured from ${title}.`;
  if (rich.media_reference?.kind) {
    const start = Number(rich.media_reference.metadata?.start_seconds || 0);
    const end = Number(rich.media_reference.metadata?.end_seconds || start);
    return `Media clip ${secondsLabel(start)}–${secondsLabel(end)} captured from ${title}.`;
  }
  if (rich.commentary?.data_url) return `Voice commentary captured from ${title}.`;
  return '';
}

async function createShare(input) {
  const capture = input?.capture || {};
  const rich = input?.rich_media || {};
  const selection = fallbackSelection(capture, rich);
  if (!selection) throw new Error('Highlight text or add a rich capture before sharing.');
  const destination = input?.destination || {};
  if (!['team_general', 'conversation'].includes(destination.kind) || !Number(destination.id)) throw new Error('Choose a VP3 destination.');
  const sourceUrl = String(capture.source_url || '');
  const canonicalUrl = String(capture.canonical_url || sourceUrl);
  if (!/^https?:\/\//i.test(sourceUrl) || !/^https?:\/\//i.test(canonicalUrl)) throw new Error('This page cannot be shared.');
  const idempotencyKey = input.idempotency_key || uuid();
  const payload = await authorizedFetch('/api/browser-share.php', {
    method: 'POST',
    headers: { 'X-VP3-Idempotency-Key': idempotencyKey },
    json: {
      schema_version: 1,
      share_type: 'selection',
      destination: { kind: destination.kind, id: Number(destination.id) },
      source: {
        url: sourceUrl,
        canonical_url: canonicalUrl,
        title: String(capture.title || '').slice(0, 512)
      },
      snapshot: {
        selected_text: selection,
        captured_at: capture.captured_at || new Date().toISOString()
      },
      message: { note: utf8Limit(String(input.note || ''), 4096) }
    }
  }, 'team.share.create');
  const lastShare = {
    browser_share: payload.browser_share || null,
    chat_message: payload.chat_message || null,
    idempotent_replay: Boolean(payload.idempotent_replay),
    created_at: new Date().toISOString()
  };
  await storage.set({ last_share: lastShare });
  await storage.remove('pending_capture');
  return payload;
}

async function uploadBinaryMedia(browserShareId, kind, dataUrl, metadata = {}, name = '') {
  const { mime, bytes } = dataUrlBytes(dataUrl);
  return authorizedFetch(`/api/browser-share-media-v2040.php?browser_share_id=${encodeURIComponent(browserShareId)}`, {
    method: 'POST',
    headers: {
      'Content-Type': mime,
      'X-VP3-Media-Kind': kind,
      'X-VP3-Media-Name': encodeURIComponent(String(name || '').slice(0, 180)),
      'X-VP3-Media-Metadata': base64UrlJson(metadata)
    },
    body: bytes
  }, 'team.share.create');
}

async function createMediaReference(browserShareId, reference) {
  return authorizedFetch('/api/browser-share-media-v2040.php', {
    method: 'POST',
    json: {
      browser_share_id: browserShareId,
      kind: reference.kind,
      metadata: reference.metadata || {}
    }
  }, 'team.share.create');
}

async function createRichShare(input) {
  const payload = await createShare(input);
  const browserShareId = String(payload?.browser_share?.id || '');
  if (!browserShareId) return { ...payload, media: [], media_errors: ['Browser Share media could not resolve the new share ID.'] };
  const media = [];
  const media_errors = [];
  const rich = input?.rich_media || {};
  if (rich.screenshot?.data_url) {
    try {
      const result = await uploadBinaryMedia(browserShareId, 'screenshot', rich.screenshot.data_url, rich.screenshot.metadata || {}, 'browser-share-screenshot.png');
      if (result.media) media.push(result.media);
    } catch (error) { media_errors.push(`Screenshot: ${error.message}`); }
  }
  if (rich.media_reference?.kind) {
    try {
      const result = await createMediaReference(browserShareId, rich.media_reference);
      if (result.media) media.push(result.media);
    } catch (error) { media_errors.push(`Media reference: ${error.message}`); }
  }
  if (rich.commentary?.data_url) {
    try {
      const extension = /ogg/i.test(rich.commentary.mime_type || '') ? 'ogg' : /mp4/i.test(rich.commentary.mime_type || '') ? 'm4a' : 'webm';
      const result = await uploadBinaryMedia(browserShareId, 'commentary_audio', rich.commentary.data_url, rich.commentary.metadata || {}, `browser-share-commentary.${extension}`);
      if (result.media) media.push(result.media);
    } catch (error) { media_errors.push(`Commentary: ${error.message}`); }
  }
  const visibility = ['private', 'team', 'public'].includes(String(input?.visibility || ''))
    ? String(input.visibility)
    : 'private';
  const teamId = visibility === 'team' ? Number(input?.visibility_team_id || 0) : 0;
  const publication = await sourceFeedAction('publish', {
    browser_share_id: browserShareId,
    visibility,
    team_id: teamId,
    source_version_hash: String(input?.capture?.page_text_sha256 || '')
  });
  return { ...payload, media, media_errors, annotation: publication.annotation || null };
}

async function browserShareAction(action, browserShareId, folderId = 0) {
  if (!['ask_agent', 'save_knowledge', 'create_task'].includes(action)) throw new Error('Unsupported Browser Share action.');
  const capability = action === 'save_knowledge' ? 'knowledge.write' : action === 'create_task' ? 'task.propose' : 'agent.message';
  return authorizedFetch('/api/extension-browser-share-actions-v2030.php', {
    method: 'POST',
    json: { action, browser_share_id: String(browserShareId || ''), folder_id: Number(folderId || 0) }
  }, capability);
}

async function captureRoutingR4(action, payload = {}) {
  if(!['options','send'].includes(action))throw new Error('Unknown annotation action.');
  const request={...payload,action};
  if(action==='send'){
    if(payload.confirmed!==true)throw new Error('Review the annotation before sending.');
    // The exact frozen capture/destination payload generates the same retry identity,
    // including after a service-worker restart. Captured text is not cached in Chrome.
    const hash=await sha256HexV2220(JSON.stringify(request));
    request.idempotency_key=hash.slice(0,8)+'-'+hash.slice(8,12)+'-4'+hash.slice(13,16)+'-8'+hash.slice(17,20)+'-'+hash.slice(20,32);
  }
  return authorizedFetch('/api/extension-capture-routing-r4.php',{method:'POST',json:request},'agent.message');
}

async function cognitiveNow() {
  const payload = await authorizedFetch('/api/extension-cognitive-now-v2120.php', { method: 'GET' }, 'agent.message');
  return payload.feed || null;
}

async function cognitiveAction(action, payload = {}) {
  return authorizedFetch('/api/extension-cognitive-now-v2120.php', {
    method: 'POST',
    json: { action, ...payload }
  }, 'agent.message');
}

function browserContextPayload(capture) {
  const x = capture && typeof capture === 'object' ? capture : {};
  return {
    source_url:String(x.source_url || ''),
    canonical_url:String(x.canonical_url || ''),
    title:String(x.title || '').slice(0,512),
    selected_text:utf8Limit(String(x.selected_text || ''),12000),
    page_text_sha256:/^[a-f0-9]{64}$/i.test(String(x.page_text_sha256 || '')) ? String(x.page_text_sha256).toLowerCase() : '',
    metadata:{
      description:String(x.metadata?.description || '').slice(0,1000),
      author:String(x.metadata?.author || '').slice(0,240),
      site_name:String(x.metadata?.site_name || '').slice(0,240),
      language:String(x.metadata?.language || '').slice(0,32)
    },
    media:x.media || null
  };
}

function browserAgentContextV2160(capture) {
  const page = browserContextPayload(capture);
  if (!page.source_url) return null;
  return {
    browser_context:{
      contract:'browser-context-v2130',
      ephemeral:true,
      page:{
        url:page.source_url,
        canonical_url:page.canonical_url,
        title:page.title,
        selected_text:page.selected_text,
        metadata:page.metadata,
        media:page.media
      },
      relationships:[],
      prompt:''
    }
  };
}

async function agentWorkspaceV2160(action, payload = {}) {
  const request = { action:String(action || 'list'), ...payload };
  if (request.use_context) {
    const capture = request.capture || await activeCapture();
    delete request.capture;
    delete request.use_context;
    const agentContext = browserAgentContextV2160(capture);
    if (agentContext) request.agent_context = agentContext;
  } else {
    delete request.capture;
    delete request.use_context;
  }
  return authorizedFetch('/api/extension-agent-chat-v2160.php', {
    method:'POST',
    json:request
  }, 'agent.message');
}

async function contextualNow(capture, prompt = '') {
  return authorizedFetch('/api/extension-cognitive-now-v2120.php', {
    method:'POST',
    json:{ action:'context_feed', context:browserContextPayload(capture), prompt:String(prompt || '').slice(0,1200) }
  }, 'agent.message');
}

async function contextHandoff(payload, prompt = '') {
  if (!payload || payload.contract !== 'browser-context-v2130' || !payload.page) throw new Error('Current page context is unavailable.');
  const safe = {
    contract:'browser-context-v2130',
    ephemeral:true,
    page:payload.page,
    relationships:Array.isArray(payload.relationships) ? payload.relationships.slice(0,15) : [],
    prompt:String(prompt || payload.prompt || '').slice(0,1200)
  };
  const encoded = base64UrlJson(safe);
  if (encoded.length > 24000) throw new Error('Current page context is too large to hand off safely.');
  const { base_url } = await config();
  return { url:`${cleanBaseUrl(base_url)}/chat.php#vp3-browser-context=${encoded}` };
}

const VP3_NOTIFICATION_ALARM_V2140 = 'vp3-proactive-notifications-v2140';
const VP3_NOTIFICATION_PREFIX_V2140 = 'vp3-notify:';
let proactivePollPromiseV2140 = null;
let proactiveVoicePromiseV2140 = null;

function notificationIdForEvent(eventKey) {
  return VP3_NOTIFICATION_PREFIX_V2140 + String(eventKey || '');
}

function eventKeyFromNotificationId(notificationId) {
  const value = String(notificationId || '');
  return value.startsWith(VP3_NOTIFICATION_PREFIX_V2140)
    ? value.slice(VP3_NOTIFICATION_PREFIX_V2140.length)
    : '';
}

async function proactiveNotificationApi(action, payload = {}) {
  return authorizedFetch('/api/extension-notifications-v2140.php', {
    method:'POST',
    json:{ action, ...payload }
  }, 'notifications.read');
}

async function proactiveNotificationContext() {
  try {
    const tab = await activeTabIdentity();
    return tab?.available ? { source_url:String(tab.source_url || ''), title:String(tab.title || '').slice(0,512) } : {};
  } catch (_error) {
    return {};
  }
}

async function ensureProactiveNotificationAlarm() {
  if (!chrome.alarms) return;
  const existing = await chrome.alarms.get(VP3_NOTIFICATION_ALARM_V2140);
  if (!existing) {
    chrome.alarms.create(VP3_NOTIFICATION_ALARM_V2140, { delayInMinutes:0.2, periodInMinutes:1 });
  }
}

async function createProactiveNotification(candidate) {
  if (!candidate?.event_key || !candidate?.claim_token) return null;
  const id = notificationIdForEvent(candidate.event_key);
  const message = String(candidate.body || '').trim() || 'Open VP3 to review this update.';
  const options = {
    type:'basic',
    iconUrl:chrome.runtime.getURL('notification-icon.png'),
    title:String(candidate.title || 'VP3 update').slice(0,190),
    message:message.slice(0,420),
    contextMessage:candidate.context_related ? 'Related to the page you are viewing' : '',
    buttons:[
      { title:String(candidate.action_label || 'Open VP3').slice(0,80) },
      { title:'Snooze 15 min' }
    ],
    priority:Number(candidate.priority || 0) >= 90 ? 2 : 1,
    requireInteraction:Number(candidate.priority || 0) >= 100
  };
  let created = false;
  try {
    await chrome.notifications.create(id, options);
    created = true;
  } catch (error) {
    try {
      await proactiveNotificationApi('release', {
        event_key:candidate.event_key,
        claim_token:candidate.claim_token
      });
    } catch (_releaseError) {}
    throw error;
  }
  if (!created) return null;
  // Once Chrome has shown the interruption, never release the server claim on
  // an acknowledgement network failure. Releasing would allow another browser
  // to display a duplicate while this one is already visible.
  const delivered = await proactiveNotificationApi('visual_delivered', {
    event_key:candidate.event_key,
    claim_token:candidate.claim_token
  });
  return delivered?.voice || null;
}

async function authorizedVoiceAudioDataUrl(eventKey) {
  const token = await deviceToken();
  const { base_url } = await config();
  if (!(await ensureOriginPermission(base_url))) throw new Error('VP3 site permission was not granted.');
  const response = await fetch(apiUrl(base_url, '/api/extension-agent-voice-v2140.php'), {
    method:'POST',
    headers:{
      Authorization:`Bearer ${token}`,
      'Content-Type':'application/json',
      'X-VP3-Extension-Version':VP3_EXTENSION_VERSION,
      'X-VP3-Contract-Version':VP3_CONTRACT_VERSION,
      Accept:'audio/mpeg,application/json'
    },
    body:JSON.stringify({ event_key:String(eventKey || '') }),
    cache:'no-store',
    credentials:'omit'
  });
  if (response.status === 401) {
    await clearRevokedConnection();
    const revoked = new Error('This browser connection was revoked. Reconnect to VP3.');
    revoked.status = 401;
    revoked.code = 'reconnect_required';
    throw revoked;
  }
  const contentType = String(response.headers.get('Content-Type') || '').toLowerCase();
  if (!response.ok || !contentType.startsWith('audio/')) {
    let message = 'Premium Agent Voice is temporarily unavailable.';
    try {
      const data = await response.json();
      if (data?.error?.message) message = String(data.error.message);
    } catch (_error) {}
    throw new Error(message);
  }
  const blob = await response.blob();
  if (!blob.size || blob.size > 4 * 1024 * 1024) throw new Error('Agent Voice audio is invalid.');
  const bytes = new Uint8Array(await blob.arrayBuffer());
  let binary = '';
  for (let offset = 0; offset < bytes.length; offset += 0x8000) {
    binary += String.fromCharCode(...bytes.subarray(offset, offset + 0x8000));
  }
  return `data:${blob.type || 'audio/mpeg'};base64,${btoa(binary)}`;
}

async function ensureVoiceOffscreenDocument() {
  if (!chrome.offscreen) throw new Error('Offscreen Agent Voice playback is unavailable.');
  let exists = false;
  if (typeof chrome.runtime.getContexts === 'function') {
    const contexts = await chrome.runtime.getContexts({
      contextTypes:['OFFSCREEN_DOCUMENT'],
      documentUrls:[chrome.runtime.getURL('offscreen.html')]
    });
    exists = Array.isArray(contexts) && contexts.length > 0;
  } else if (typeof chrome.offscreen.hasDocument === 'function') {
    exists = await chrome.offscreen.hasDocument();
  }
  if (exists) return;
  try {
    await chrome.offscreen.createDocument({
      url:'offscreen.html',
      reasons:['AUDIO_PLAYBACK'],
      justification:'Play VP3 Agent Voice proactive notifications.'
    });
  } catch (error) {
    if (!/single offscreen document|already exists/i.test(String(error?.message || error || ''))) throw error;
  }
}

async function vp3AgentVoiceBusy() {
  const { base_url } = await config();
  const base = new URL(cleanBaseUrl(base_url));
  const [activeTabs,audibleTabs] = await Promise.all([
    chrome.tabs.query({ active:true }),
    chrome.tabs.query({ audible:true })
  ]);
  const isVp3Chat = tab => {
    try {
      const url = new URL(String(tab.url || ''));
      return url.origin === base.origin && /\/chat(?:\.php)?\/?$/i.test(url.pathname);
    } catch (_error) {
      return false;
    }
  };
  if (activeTabs.some(isVp3Chat)) return true;
  // Do not talk over an existing VP3 voice response even when its tab is not
  // foregrounded. Ignore unrelated audible tabs such as music/video sites.
  return audibleTabs.some(tab => {
    try { return new URL(String(tab.url || '')).origin === base.origin; }
    catch (_error) { return false; }
  });
}

async function playProactiveVoice(candidate) {
  if (!candidate?.event_key || !candidate?.text) return false;
  if (proactiveVoicePromiseV2140) return proactiveVoicePromiseV2140;
  proactiveVoicePromiseV2140 = (async () => {
    if (await vp3AgentVoiceBusy()) return false;
    try {
      const dataUrl = await authorizedVoiceAudioDataUrl(candidate.event_key);
      await ensureVoiceOffscreenDocument();
      const result = await chrome.runtime.sendMessage({ type:'vp3_voice_play_v2140', data_url:dataUrl });
      if (!result?.ok) throw new Error(result?.error || 'Agent Voice playback failed.');
      await proactiveNotificationApi('voice_delivered', { event_key:candidate.event_key });
      return true;
    } catch (error) {
      try { await proactiveNotificationApi('voice_failed', { event_key:candidate.event_key }); } catch (_error) {}
      return false;
    }
  })();
  try { return await proactiveVoicePromiseV2140; }
  finally { proactiveVoicePromiseV2140 = null; }
}

async function pollProactiveNotifications() {
  if (proactivePollPromiseV2140) return proactivePollPromiseV2140;
  proactivePollPromiseV2140 = (async () => {
    const state = await storage.get(['device_token']);
    if (!state.device_token) return { visual:false, voice:false };
    try {
      const current_context = await proactiveNotificationContext();
      const payload = await proactiveNotificationApi('poll', { current_context });
      let voice = payload?.voice || null;
      if (payload?.visual) {
        const immediateVoice = await createProactiveNotification(payload.visual);
        if (immediateVoice) voice = immediateVoice;
      }
      if (voice) await playProactiveVoice(voice);
      return { visual:Boolean(payload?.visual), voice:Boolean(voice) };
    } catch (error) {
      if (error?.code === 'reconnect_required' || error?.status === 401) return { visual:false, voice:false };
      return { visual:false, voice:false, error:String(error?.message || error || '') };
    }
  })();
  try { return await proactivePollPromiseV2140; }
  finally { proactivePollPromiseV2140 = null; }
}

async function handleProactiveNotificationAction(eventKey, action) {
  if (!eventKey) return;
  if (action === 'open') {
    const result = await proactiveNotificationApi('open', { event_key:eventKey });
    const target = String(result?.target_url || '/chat.php');
    const { base_url } = await config();
    await chrome.tabs.create({ url:new URL(target, cleanBaseUrl(base_url) + '/').toString() });
  } else if (action === 'snooze') {
    await proactiveNotificationApi('snooze', { event_key:eventKey });
  } else if (action === 'dismiss') {
    await proactiveNotificationApi('dismiss', { event_key:eventKey });
  }
  try { await chrome.notifications.clear(notificationIdForEvent(eventKey)); } catch (_error) {}
}

const VP3_QUICK_ACTIONS_V2150 = Object.freeze({
  ask_page:{ suggestion:'ask_page', title:'Ask VP3 Agent' },
  summarize:{ suggestion:'summarize', title:'Summarize with VP3' },
  compare_knowledge:{ suggestion:'compare_knowledge', title:'Compare with Knowledge' },
  prepare_meeting:{ suggestion:'prepare_meeting', title:'Prepare for related meeting' },
  add_research:{ suggestion:'add_research', title:'Draft Research note' },
  save_knowledge:{ suggestion:'save_knowledge', title:'Draft Knowledge entry' },
  create_task:{ suggestion:'create_task', title:'Propose Task' },
  share_team:{ flow:'share_team', title:'Share with Team' },
  annotate:{ flow:'annotate', title:'Annotate / Capture' },
  send_chat:{ flow:'send_chat', title:'Send highlighted annotation to Agent Chat' }
});

function quickActionMenuIdV2150(action) {
  return 'vp3-quick-' + String(action || '');
}

async function registerQuickActionMenusV2150() {
  await new Promise(resolve => chrome.contextMenus.removeAll(() => resolve()));
  chrome.contextMenus.create({
    id:'vp3-quick-root',
    title:'VP3',
    contexts:['page','selection','link','image','video','audio']
  });
  chrome.contextMenus.create({id:'vp3-more-tools',parentId:'vp3-quick-root',title:'More tools',contexts:['page','selection','link','image','video','audio']});
  if(typeof vp3OrbRegisterMenusV1==='function')vp3OrbRegisterMenusV1();
  for (const [action,config] of Object.entries(VP3_QUICK_ACTIONS_V2150)) {
    chrome.contextMenus.create({
      id:quickActionMenuIdV2150(action),
      parentId:'vp3-more-tools',
      title:config.title,
      contexts:['page','selection','link','image','video','audio']
    });
  }
}

async function quickActionCaptureV2150(info, tab) {
  const capture = await activeCapture(tab);
  if (info?.selectionText) capture.selected_text = utf8Limit(String(info.selectionText).trim(), 12000);

  const safeContextUrl = value => {
    try {
      const url = new URL(String(value || '').trim());
      return /^https?:$/.test(url.protocol) ? url.href : '';
    } catch (_error) { return ''; }
  };
  const linkUrl = safeContextUrl(info?.linkUrl);
  const srcUrl = safeContextUrl(info?.srcUrl);
  const mediaType = String(info?.mediaType || '').toLowerCase();
  if (linkUrl && !capture.selected_text) {
    capture.selected_text = utf8Limit('Link: ' + linkUrl, 12000);
  }
  if (srcUrl) {
    const label = mediaType === 'image' ? 'Image' : mediaType === 'video' ? 'Video' : mediaType === 'audio' ? 'Audio' : 'Media';
    if (!capture.selected_text) capture.selected_text = utf8Limit(label + ': ' + srcUrl, 12000);
    if (mediaType === 'video' || mediaType === 'audio') {
      capture.media = {
        kind:mediaType === 'audio' ? 'audio_reference' : 'video_reference',
        source_media_kind:mediaType,
        source_media_url:srcUrl,
        source_media_title:String(capture.title || '').slice(0,300),
        current_time:0,
        duration:0
      };
    }
    capture.quick_target_v2150 = { kind:mediaType || 'media', url:srcUrl.slice(0,2048) };
  } else if (linkUrl) {
    capture.quick_target_v2150 = { kind:'link', url:linkUrl.slice(0,2048) };
  }
  capture.captured_at = new Date().toISOString();
  return capture;
}

async function openQuickActionComposerV2150(capture, flow, tab) {
  const pendingCapture = {
    ...capture,
    selected_text:utf8Limit(String(capture?.selected_text || ''),32768),
    title:String(capture?.title || '').slice(0,512),
    captured_at:new Date().toISOString()
  };
  await chrome.storage.session.set({
    pending_quick_action_v2150:{
      action:String(flow || 'annotate'),
      capture:pendingCapture,
      created_at:Date.now()
    }
  });
  if (tab?.id) {
    try { await chrome.sidePanel.open({ tabId:tab.id }); } catch (_error) {}
  }
  return { mode:'sidepanel', action:flow };
}

async function resolveQuickActionV2150(action, capture, tab) {
  const config = VP3_QUICK_ACTIONS_V2150[action];
  if (!config) throw new Error('Unknown VP3 quick action.');
  if (!capture?.available || !/^https?:\/\//i.test(String(capture.source_url || ''))) {
    throw new Error('Open a normal web page to use VP3 quick actions.');
  }
  // Composer-only quick actions still require a live VP3 connection and
  // the same live capability as the canonical annotation/Team publish flow.
  // This avoids leaving a transient selection stranded behind a hidden composer.
  const account = await currentAccount();
  const liveCapabilities = new Set(Array.isArray(account?.capabilities) ? account.capabilities : []);
  if (config.flow) {
    if (!liveCapabilities.has('team.share.create')) {
      const error = new Error('This VP3 account cannot publish Browser annotations or Team shares.');
      error.code = 'capability_denied';
      throw error;
    }
    return openQuickActionComposerV2150(capture, config.flow, tab);
  }

  const contextual = await contextualNow(capture);
  const suggestion = (Array.isArray(contextual?.suggestions) ? contextual.suggestions : [])
    .find(item => item && item.id === config.suggestion);
  if (!suggestion) throw new Error(config.title + ' is not available for this page or account.');

  if (suggestion.kind === 'agent_prompt') {
    const handoff = await contextHandoff(contextual.agent_payload, suggestion.prompt || '');
    await chrome.tabs.create({ url:handoff.url });
    return { mode:'agent', action, suggestion_id:suggestion.id };
  }
  if (suggestion.kind === 'open' && suggestion.url) {
    const { base_url } = await config();
    await chrome.tabs.create({ url:new URL(String(suggestion.url), cleanBaseUrl(base_url) + '/').toString() });
    return { mode:'open', action, suggestion_id:suggestion.id };
  }
  if (suggestion.kind === 'manual_flow') {
    return openQuickActionComposerV2150(capture, suggestion.target === 'this_page' ? 'share_team' : action, tab);
  }
  throw new Error(config.title + ' requires review in VP3.');
}

async function consumeQuickActionV2150() {
  const state = await chrome.storage.session.get(['pending_quick_action_v2150']);
  const pending = state.pending_quick_action_v2150;
  await chrome.storage.session.remove('pending_quick_action_v2150');
  if (!pending || typeof pending !== 'object') return null;
  const age = Date.now() - Number(pending.created_at || 0);
  if (!Number.isFinite(age) || age < 0 || age > 5 * 60 * 1000) return null;
  return pending;
}

async function quickActionFailureV2150(error) {
  const message = String(error?.message || error || 'VP3 quick action is unavailable.').slice(0,240);
  try {
    await chrome.notifications.create('vp3-quick-error', {
      type:'basic',
      iconUrl:chrome.runtime.getURL('notification-icon.png'),
      title:'VP3 quick action',
      message,
      priority:0
    });
  } catch (_error) {}
}

async function disconnect() {
  const state = await withConnectionMutation(async () => {
    ++connectionGeneration;
    return storage.get(['device_token', 'base_url']);
  });
  if (state.device_token) {
    try {
      await fetchJson('/api/extension-device-disconnect-v2030.php', {
        method: 'POST', json: {}, headers: {Authorization: `Bearer ${state.device_token}`}
      }, state.base_url || VP3_DEFAULT_BASE);
    } catch (error) {
      if (error.status !== 401) throw error;
    }
  }
  await clearRevokedConnection(state.device_token || '');
  return { ok: true };
}

async function publicState() {
  const state = await storage.get(['base_url','installation_id','device_token','last_share','pending_capture']);
  const base = {
    base_url: cleanBaseUrl(state.base_url || VP3_DEFAULT_BASE),
    installation_id: state.installation_id || '',
    connected: false,
    local_paired: Boolean(state.device_token),
    device_id: '',
    user: null,
    capabilities: [],
    release: null,
    pending_connection: null,
    last_share: state.last_share || null,
    pending_capture: state.pending_capture || null
  };
  if (!state.device_token) return base;

  try {
    const account = await currentAccount();
    return {
      ...base,
      connected: true,
      device_id: account.device_id || '',
      user: account.user || null,
      capabilities: Array.isArray(account.capabilities) ? account.capabilities : [],
      release: account.release || null
    };
  } catch (error) {
    return {...base,connection_error:{code:String(error.code||'connection_failed').slice(0,80),status:Number(error.status)||0,message:String(error.message||'Connection failed. Open Settings and run the integration diagnostic.').slice(0,500)}};
  }
}

async function integrationDiagnostics() {
  const context=await connectionContext();
  const report=await authorizedFetch('/api/extension-integration-diagnostics-v1.php',{method:'GET'});
  if(!(await connectionStillCurrent(context)))throw new Error('Browser connection changed. Run the diagnostic again.');
  return {...report.diagnostics,extension:{version:VP3_EXTENSION_VERSION,origin:'chrome-extension://'+chrome.runtime.id,cloud_base:context.base_url,connected:true}};
}

async function resetLocalConnection(confirmed) {
  if(confirmed!==true)throw new Error('Confirm removal of this browser’s local pairing first.');
  ++connectionGeneration;connectionFlowActive=false;
  await clearRevokedConnection();
  return {local_only:true,server_revocation:false};
}

chrome.runtime.onInstalled.addListener(() => {
  void registerQuickActionMenusV2150();
  chrome.sidePanel.setPanelBehavior({ openPanelOnActionClick: false }).catch(() => {});
  void ensureProactiveNotificationAlarm();
});

chrome.contextMenus.onClicked.addListener(async (info, tab) => {
  if(String(info.menuItemId||'').startsWith('vp3-page-')){
    const opening=chrome.sidePanel.open({tabId:tab.id});
    vp3OrbOpenV1(info.mediaType==='image'?'region':String(info.menuItemId).slice(9),tab,String(info.selectionText||''),opening).catch(quickActionFailureV2150);return;
  }
  const menuId = String(info?.menuItemId || '');
  if (!menuId.startsWith('vp3-quick-') || menuId === 'vp3-quick-root' || !tab?.id) return;
  const action = menuId.slice('vp3-quick-'.length);
  try {
    const capture = await quickActionCaptureV2150(info, tab);
    await resolveQuickActionV2150(action, capture, tab);
  } catch (error) {
    await quickActionFailureV2150(error);
  }
});

chrome.runtime.onStartup.addListener(() => {
  chrome.sidePanel.setPanelBehavior({ openPanelOnActionClick: false }).catch(() => {});
  void registerQuickActionMenusV2150();
  void ensureProactiveNotificationAlarm();
  void pollProactiveNotifications();
});

chrome.alarms.onAlarm.addListener(alarm => {
  if (alarm?.name === VP3_NOTIFICATION_ALARM_V2140) void pollProactiveNotifications();
});

chrome.notifications.onClicked.addListener(notificationId => {
  const eventKey = eventKeyFromNotificationId(notificationId);
  if (eventKey) void handleProactiveNotificationAction(eventKey, 'open');
});

chrome.notifications.onButtonClicked.addListener((notificationId, buttonIndex) => {
  const eventKey = eventKeyFromNotificationId(notificationId);
  if (!eventKey) return;
  void handleProactiveNotificationAction(eventKey, buttonIndex === 1 ? 'snooze' : 'open');
});

chrome.notifications.onClosed.addListener((notificationId, byUser) => {
  if (!byUser) return;
  const eventKey = eventKeyFromNotificationId(notificationId);
  if (eventKey) void handleProactiveNotificationAction(eventKey, 'dismiss');
});

chrome.runtime.onMessage.addListener((message, sender, sendResponse) => {
  const pageSender=!!(sender?.tab&&!String(sender.url||'').startsWith(chrome.runtime.getURL('')));
  const orbOpening=message?.type==='orb_action'&&pageSender&&sender.id===chrome.runtime.id&&sender.frameId===0
    ?chrome.sidePanel.open({tabId:sender.tab.id}):null;
  const run = async () => {
    if(pageSender||String(message?.type||'').startsWith('orb_')){
      if(typeof vp3OrbMessageV1!=='function')throw new Error('Reload Browser Companion.');
      return vp3OrbMessageV1(message,sender,orbOpening);
    }
    if(String(message?.type||'').startsWith('auto_'))return vp3AutoMessageV1(message,sender);
    switch (message?.type) {
      case 'page_capture': if(!vp3OrbInternalV1(sender))throw new Error('Use page actions from Browser Companion.');return authorizedFetch('/api/extension-page-capture-v1.php',{method:'POST',json:message.payload||{}},'agent.message');
      case 'state': return publicState();
      case 'integration_diagnostics': return integrationDiagnostics();
      case 'annotation_progress':
        if (!vp3OrbInternalV1(sender)) throw new Error('Review annotation progress in Settings.');
        return authorizedFetch('/api/annotated-onboarding-v1.php', {
          method:'POST', body:new URLSearchParams({action:'review'}), credentials:'omit'
        }, 'team.chat.read');
      case 'reset_local_connection': return resetLocalConnection(message.confirmed);
      case 'capture': return activeCapture();
      case 'tab_identity': return activeTabIdentity();
      case 'capture_region': return selectScreenshotRegion();
      case 'local_screenshot_start': return vp3LocalScreenshotStart(message.mode, sender);
      case 'local_screenshot_status': return vp3LocalScreenshotStatus(message.job_id);
      case 'local_screenshot_cancel': return vp3LocalScreenshotCancel(message.job_id);
      case 'clear_pending_capture': await storage.remove('pending_capture'); return { ok: true };
      case 'connect': return beginConnect(message.device_name);
      case 'poll_connect': return pollConnect();
      case 'destinations': return destinations();
      case 'this_page': return thisPage(message.capture || await activeCapture(), message.cursor || '');
      case 'following': return followingFeed(message.cursor || '');
      case 'source_action': return sourceFeedAction(message.action, message.payload || {});
      case 'research_context': return researchContext(message.browser_share_id);
      case 'research_action': return researchAction(message.action, message.payload || {});
      case 'live_rooms': return liveRoomsForSource(message.capture || await activeCapture());
      case 'live_poll': return liveRoomPoll(message.room, message.after || 0);
      case 'live_action': return liveRoomAction(message.action, message.payload || {});
      case 'trust_observe': return observeSource(message.capture || await activeCapture());
      case 'trust_notifications': return browserTrustGet('notifications', { limit: message.limit || 50 });
      case 'trust_history': return browserTrustGet('source_history', { source_id: message.source_id || '', limit: message.limit || 25 });
      case 'trust_claims': return browserTrustGet('claims_for_source', { source_id: message.source_id || '' });
      case 'trust_action': return browserTrustAction(message.action, message.payload || {});
      case 'search_query': return browserSearchGet('search', message.params || {});
      case 'search_discover': return browserSearchGet('discover', message.params || {});
      case 'search_recent': return browserSearchGet('recent', {});
      case 'search_saved': return browserSearchGet('saved', {});
      case 'search_action': return browserSearchAction(message.action, message.payload || {});
      case 'media_data': return authorizedMediaDataUrl(String(message.path || ''));
      case 'share': return createRichShare(message);
      case 'capture_r4': return captureRoutingR4(message.action, message.payload || {});
      case 'knowledge_actions_r8': {
        const input=message.payload||{};
        if(!['options','suggest','prepare','get','decide','converse','validate_draft','destination'].includes(input.action))throw new Error('Unknown Knowledge action.');
        if(input.action==='decide'&&input.confirmed!==true)throw new Error('Confirm the exact Knowledge action.');
        const allowed=['action','conversation_id','agent_id','references','state_revision','operation','target_key','fields','instruction','request_id','id','expected_hash','decision','confirmed','draft_fingerprint','target_revision','revision_root_id'];
        const payload=Object.fromEntries(allowed.filter(k=>Object.hasOwn(input,k)).map(k=>[k,input[k]]));
        return authorizedFetch('/api/knowledge-actions-r8.php',{method:'POST',json:payload},payload.action==='decide'?'task.propose':'agent.message');
      }
      case 'project_knowledge_r7': {
        const input=message.payload||{};
        if(!['list','prepare','get','start','apply','cancel'].includes(input.action))throw new Error('Unknown reviewed refresh action.');
        if(['start','apply','cancel'].includes(input.action)&&input.confirmed!==true)throw new Error('Confirm the exact reviewed refresh action.');
        const allowed=['action','conversation_id','agent_id','reference','state_revision','review_days','runtime_id','request_id','project_id','folder_id','id','expected_hash','confirmed'];
        const payload=Object.fromEntries(allowed.filter(k=>Object.hasOwn(input,k)).map(k=>[k,input[k]]));
        return authorizedFetch('/api/project-knowledge-r7.php',{method:'POST',json:payload},payload.action==='apply'?'knowledge.write':'agent.message');
      }
      case 'project_knowledge_r6': {
        const payload=message.payload||{};
        if(!['options','set_context','resolve'].includes(payload.action))throw new Error('Unknown conversation Knowledge action.');
        return authorizedFetch('/api/project-knowledge-r6.php',{method:'POST',json:payload},'agent.message');
      }
      case 'project_knowledge_r5': {
        const payload=message.payload||{};
        if(!['list','edit'].includes(payload.action))throw new Error('Unknown Knowledge action.');
        if(payload.action==='edit'&&payload.confirmed!==true)throw new Error('Review annotation changes before saving.');
        return authorizedFetch('/api/project-knowledge-r5.php',{method:'POST',json:payload},payload.action==='edit'?'knowledge.write':'agent.message');
      }
      case 'share_action': return browserShareAction(message.action, message.browser_share_id, message.folder_id);
      case 'cognitive_now': return cognitiveNow();
      case 'cognitive_action': return cognitiveAction(message.action, message.payload || {});
      case 'context_now': return contextualNow(message.capture || await activeCapture(), message.prompt || '');
      case 'context_handoff': return contextHandoff(message.payload || null, message.prompt || '');
      case 'agent_workspace': return agentWorkspaceV2160(message.action, message.payload || {});
      case 'memory_action': return browserMemoryActionV2170(message.action, message.payload || {});
      case 'execution_action': return browserExecutionActionV2180(message.action, message.payload || {});
      case 'delegation_action': return browserDelegationActionV2190(message.action, message.payload || {});
      case 'delegation_navigate': return browserDelegationNavigateV2190(message.url || '');
      case 'runtime_action': return browserAgentRuntimeActionV2200(message.action, message.payload || {});
      case 'runtime_navigate': return browserAgentRuntimeNavigateV2200(message.url || '');
      case 'runtime_close_tabs': return browserAgentRuntimeCloseTabsV2200(message.tab_ids || []);
      case 'web_interaction_observe': return browserWebInteractionObserveV2210(message.payload || {});
      case 'web_interaction_action': return browserWebInteractionApiV2210(message.action, message.payload || {});
      case 'web_interaction_execute': return browserWebInteractionExecuteV2210(message.payload || {});
      case 'multisite_attach': return browserMultiSiteAttachV2220(message.payload || {});
      case 'multisite_state': return browserMultiSiteStateV2220(message.payload || {});
      case 'multisite_policy': return browserMultiSiteSetPolicyV2220(message.payload || {});
      case 'multisite_handoff': return browserMultiSiteHandoffV2220(message.payload || {});
      case 'multisite_fact_add': return browserMultiSiteFactAddV2220(message.payload || {});
      case 'research_runtime_action': return browserResearchApiV2230(message.action, message.payload || {});
      case 'chat_research_action': return chatResearchApi(message.action,message.payload||{});
      case 'chat_research_run': return chatResearchRun(message.payload||{});
      case 'research_analyze_current': return browserResearchAnalyzeCurrentV2230(message.payload || {});
      case 'transaction_review': return browserTransactionReviewV2240(message.payload || {});
      case 'transaction_execute': return browserTransactionExecuteV2240(message.payload || {});
      case 'transaction_action': return browserTransactionApiV2240(message.action, message.payload || {});
      case 'transaction_outcome_recheck': return browserTransactionOutcomeObserveV2250(message.payload || {});
      case 'transaction_outcome_resolve': return browserTransactionOutcomeResolveV2250(message.payload || {});
      case 'transaction_outcome_action': return browserTransactionOutcomeApiV2250(message.action, message.payload || {});
      case 'transaction_continuity_scan': return browserTransactionContinuityScanV2260();
      case 'transaction_continuity_list': return browserTransactionContinuityListV2260();
      case 'transaction_continuity_action': return browserTransactionContinuityApiV2260(message.action, message.payload || {});
      case 'transaction_intelligence_action': return browserTransactionIntelligenceApiV2270(message.action, message.payload || {});
      case 'transaction_intelligence_inbox': return browserTransactionIntelligenceApiV2270('inbox', message.payload || {});
      case 'transaction_control_action': return browserTransactionControlApiV2280(message.action, message.payload || {});
      case 'transaction_control_status': return browserTransactionControlApiV2280('status', message.payload || {});
      case 'notification_poll': return pollProactiveNotifications();
      case 'quick_action_consume': return consumeQuickActionV2150();
      case 'quick_action_run': {
        const action = String(message.action || '');
        const capture = message.capture || await activeCapture();
        return resolveQuickActionV2150(action, capture, null);
      }
      case 'disconnect': return disconnect();
      case 'open_url': {
        const url = String(message.url || '');
        if (!/^https?:\/\//i.test(url)) throw new Error('Only HTTP(S) links can be opened.');
        await chrome.tabs.create({ url });
        return { ok: true };
      }
      case 'set_base_url': {
        const base_url = cleanBaseUrl(message.base_url);
        return withConnectionMutation(async () => {
        const current = await config();
        if (base_url !== current.base_url) {
          const connection = await storage.get(['device_token']);
          if (connection.device_token) {
            throw new Error('Disconnect this browser from the current VP3 site before changing the VP3 site.');
          }
        }
        if (!(await ensureOriginPermission(base_url, true))) throw new Error('VP3 site permission was not granted.');
        ++connectionGeneration;
        await storage.set({ base_url });
        return { base_url };
        });
      }
      default: throw new Error('Unsupported Browser Companion request.');
    }
  };
  run().then(value => sendResponse({ ok: true, value })).catch(error => sendResponse({ ok: false, error: error.message, code: error.code || '' }));
  return true;
});
chrome.tabs.onUpdated.addListener((tabId,changeInfo,tab)=>{
  chatResearchGuard(tabId,changeInfo,tab).catch(()=>{});
  browserMultiSiteGuardTabV2220(tabId,changeInfo,tab);
});
chrome.tabs.onRemoved.addListener(tabId=>{
  browserMultiSiteReleaseTabV2220(tabId).catch(()=>{});
});
chrome.tabs.onCreated.addListener(tab=>{
  const opener=Number(tab&&tab.openerTabId||0);
  if(!opener||!runtimeMultiSiteTabsV2220.has(opener)||!runtimeMultiSiteContextV2220)return;
  const openerRow=runtimeMultiSiteTabsV2220.get(opener);
  runtimeMultiSiteTabKeyV2220(tab.id,true,openerRow&&openerRow.domain||'');
});
if(chrome.downloads&&chrome.downloads.onCreated){
  chrome.downloads.onCreated.addListener(item=>{
    browserMultiSiteRecordDownloadV2220(item).catch(()=>{});
  });
}
chrome.alarms.create('vp3-chat-research',{periodInMinutes:0.5});
chrome.alarms.onAlarm.addListener(alarm=>{if(alarm.name==='vp3-chat-research')void chatResearchPoll();});
