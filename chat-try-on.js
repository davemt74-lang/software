(() => {
  'use strict';
  const cfg=window.VP3_IMAGE_COMPOSER_V1, tools=document.querySelector('#chatToolsContent');
  if(!cfg||!tools||window.VP3TryOn)return;
  const requestedCampaign=new URL(location.href).searchParams.get('vp3_campaign_test');
  const campaignKey=/^ad-[a-f0-9]{32}-[1-9][0-9]*$/.test(requestedCampaign||'')?requestedCampaign:null;
  const sampleTest=!campaignKey&&new URL(location.href).searchParams.get('vp3_ppr_test')==='1';
  const offerId=Number(new URL(location.href).searchParams.get('vp3_offer'));
  const linkedOffer=!campaignKey&&!sampleTest&&Number.isSafeInteger(offerId)&&offerId>0;
  const dialog=document.createElement('dialog');dialog.className='vp3-try-on';dialog.setAttribute('aria-labelledby','vp3-try-title');
  dialog.innerHTML=`<header><h2 id="vp3-try-title">Try this on</h2><button data-close aria-label="Close try-on">×</button></header>
    <details data-compare>
      <summary>Compare private previews</summary>
      <p role="status" data-compare-status></p>
      <div data-pair hidden>
        <label>Left preview<select data-left></select><small data-when-left></small><img data-look-left alt="Left try-on preview"></label>
        <label>Right preview<select data-right></select><small data-when-right></small><img data-look-right alt="Right try-on preview"></label>
      </div>
    </details>
    <div class="try-pair"><section><h3>Product</h3><img data-product alt="Product to try on" hidden>
    <div><button data-camera>Take product photo</button> <button data-upload>Upload product photo</button> <button data-screen>Use shared screen</button></div>
    <input data-file type="file" accept="image/*" hidden><input data-native type="file" accept="image/*" capture="environment" hidden></section>
    <section data-subject><h3>Your portrait</h3><img data-portrait alt="Portrait for this preview" hidden>
    <label>Agent Eyes participant portrait<select data-grants><option value="">Choose a portrait</option></select></label>
    <p>Participants appear here after they approve a portrait for creative images in this Chat.</p>
    <button data-load>Add photo</button> <button data-selfie>Take selfie</button><input data-face type="file" accept="image/*" hidden>
    <input data-native-face type="file" accept="image/*" capture="user" hidden>
    <label><input data-remember type="checkbox"> Reuse this portrait in this Chat</label></section></div>
    <label data-recent-label hidden>Recent Try This On images<select data-recent></select></label>
    <label data-outfit-label hidden><input type="checkbox" data-outfit> This photo shows me. Use my likeness for this test.</label>
    <section data-camera-box hidden><video autoplay muted playsinline></video><button data-snap>Take photo</button> <button data-stop>Cancel camera</button></section>
    <section data-crop hidden><p>Frame the product using the four edges, or drag across the image.</p>
    <canvas aria-label="Frozen screen for selecting a product"></canvas><div data-edges></div><button data-use>Use selected area</button> <button data-discard>Cancel selection</button></section>
    <label>Product details (optional)<input data-details maxlength="500" placeholder="Add a detail you want in the try-on"></label>
    <section data-sponsor-box>
    <label><input data-placement type="checkbox"> <strong>Show matching sponsored ads in my private Chat</strong></label>
    <p data-policy></p>
    <p data-ad-status role="status" hidden></p>
    <label data-personal-label><input data-personal type="checkbox"> This is me. Allow this portrait in ads shown to me.</label>
    <p data-portrait-policy></p>
    <button data-revoke hidden>Turn off saved ad likeness permission</button></section>
    <details data-testing><summary>Sponsored ad testing</summary>
    <label>Match scenario<select data-scenario>
    <option value="photo">Analyze my product photo</option><option value="striped">Navy striped shirt</option><option value="competing">Shirt with no other details</option>
    <option value="eyewear">Sunglasses keywords</option><option value="none">Ceramic bowl with no matching ad</option>
    <option value="details">Use the product details I entered</option><option value="brand">Simulate a known catalog product</option></select></label>
    <p data-live-only>Photo analysis compares your product with published campaigns. The other scenarios use sample ads.</p>
    <button data-match>Preview ad match</button><p data-observation hidden></p><p data-keywords hidden></p><p data-reason role="status"></p><img data-creative alt="Selected campaign artwork" hidden>
    <a data-destination hidden target="_blank" rel="noopener"></a>
    <p data-live-only>Matching uses no ad funds. Personalizing a matched ad runs one additional image generation.</p></details>
    <section data-trial hidden><h3>Private campaign test</h3><p data-test-title></p><button data-approved hidden>Use approved ad portrait</button>
    <p>Use a centered apparel photo on a plain background. The on-device fitting places the product over your portrait. The test uses no paid AI.</p>
    <label>Horizontal position<input data-fit-x type="range" min="0" max="100" value="50"></label>
    <label>Vertical position<input data-fit-y type="range" min="0" max="95" value="43"></label>
    <label>Product width<input data-fit-size type="range" min="10" max="120" value="65"></label>
    <button data-adjust>Preview fit</button><p><a data-trace hidden>Open private purchase trace</a></p>
    <p data-retest-note hidden>Opening Marketing saves the tested product photo privately for side-by-side retests.</p><button data-marketing hidden>Review creative with Marketing</button> <a href="chat.php">Exit test</a></section>
    <p data-provider-note>Generating saves uploaded photos in your private Media Library and sends both references to your configured image provider.</p>
    <button data-generate>Generate preview</button><p role="status" data-status></p><img data-output alt="Generated try-on preview" hidden>`;
  document.body.append(dialog);
  const el=n=>dialog.querySelector('[data-'+n+']'),runtime=()=>window.STONEFELLOW_CHAT_CONTINUITY_V87;
  const owner=String(cfg.ownerKey),agent=Number(cfg.agentId);
  const chat=()=>Number(runtime()?.conversationId?.()||0);
  const privateChat=()=>!window.VP3ParticipantContinuity?.selectedContext?.()&&String(window.STONEFELLOW_CHAT?.userId)===owner
    &&Number(window.STONEFELLOW_CHAT?.agentId||0)===agent&&runtime()?.isReady?.()&&!runtime()?.isRestoring?.();
  let session=null;
  const say=text=>{el('status').textContent=text;};
  function adStatus(text){
    if(sampleTest){say(text);return;}
    const status=el('ad-status');status.textContent=text;status.hidden=!text;
  }
  const defaultProviderNote=el('provider-note').textContent;
  function clearComparison(){
    el('pair').hidden=true;el('compare-status').textContent='';
    for(const side of ['left','right']){
      el(side).replaceChildren();el('when-'+side).textContent='';
      el('look-'+side).removeAttribute('src');
    }
  }
  function showComparison(s){
    const items=s.previews;
    for(const side of ['left','right']){
      const pick=el(side),other=el(side==='left'?'right':'left').value;
      for(const option of pick.options)option.disabled=option.value===other;
      const image=el('look-'+side);
      const selected=items[Number(pick.value)];
      const selectedOption=pick.selectedOptions[0];
      el('when-'+side).textContent=selectedOption.dataset.when;
      image.alt=selectedOption.textContent+' try-on preview';
      if(image.getAttribute('src')!==selected.url)image.src=selected.url;
    }
  }
  async function compare(s){
    const version=s.comparison=(s.comparison||0)+1;
    clearComparison();
    el('compare-status').textContent='Loading private previews…';
    try{
      const {previews}=await api(s,'try_on_history');
      if(!current(s)||s.comparison!==version||!el('compare').open)return;
      if(previews.length<2){
        el('compare-status').textContent='Save two previews in this Chat to compare them here.';
        return;
      }
      s.previews=previews;
      el('compare-status').textContent='Compare saved previews from this Chat without generating new images.';
      for(const side of ['left','right']){
        const pick=el(side);
        previews.forEach((item,i)=>{
          const date=new Date(item.created_at.replace(' ','T').replace(/^(.*T\d\d:\d\d:\d\d)$/,'$1Z'));
          const when=isNaN(date)?'':date.toLocaleString(undefined,{month:'short',day:'numeric',hour:'numeric',minute:'2-digit'});
          const option=new Option(i===0?'Latest':'Preview '+(i+1),String(i));
          option.dataset.when=when;
          pick.add(option);
        });
        pick.selectedIndex=side==='left'?0:1;
      }
      showComparison(s);el('pair').hidden=false;
    }catch(error){
      if(current(s)&&s.comparison===version)el('compare-status').textContent='Could not load your previews. Close and reopen Compare to try again.';
    }
  }
  el('compare').ontoggle=()=>{
    const s=session;
    if(!s||!current(s)||el('compare').hidden)return;
    if(el('compare').open)void compare(s);
    else {s.previews=null;clearComparison();}
  };
  for(const side of ['left','right']){
    el(side).onchange=()=>{if(session?.previews&&current(session))showComparison(session);};
    el('look-'+side).onerror=()=>{if(session?.previews&&!el('pair').hidden)el('compare-status').textContent='A preview is no longer available. Reopen Compare to refresh.';};
  }
  const busy=s=>s.busy||s.fitting;
  function current(s){return s===session&&dialog.open&&privateChat()&&chat()===s.cid&&!s.controller.signal.aborted;}
  function check(s){if(!current(s))throw new DOMException('Chat changed.','AbortError');}
  const savedKey=s=>['vp3:try-on',owner,agent,s.cid].join(':');
  function approvedPortrait(s){
    const a=s.likeness?.portrait,b=s.portrait?.choice;
    return Boolean(a&&b&&a.kind===b.kind&&a.id===b.id&&a.revision===b.revision);
  }
  function update(s){
    if(!current(s))return;
    for(const name of ['product','portrait']){
      const img=el(name),url=s[name]?.preview;
      img.hidden=!url;if(url)img.src=url;else img.removeAttribute('src');
    }
    const chosen=s.portrait?.choice,approved=s.likeness?.portrait,matches=approvedPortrait(s);
    const live=s.sponsored?.enabled&&s.sponsored.available,guest=chosen?.kind==='portrait'&&chosen.id!==s.self;
    el('sponsor-box').hidden=sampleTest||!!campaignKey||s.offerId;
    el('placement').checked=s.changingAds??!!s.sponsored?.enabled;
    el('personal').checked=s.changingLikeness??matches;el('revoke').hidden=!approved||matches;
    el('policy').textContent=!s.sponsored?'Loading preferences…':!s.sponsored.ready?'Run Database Upgrade to enable matching.':
      !s.sponsored.available?'Matching is paused. Enable the Advertising Specialist to resume.':
      live?'Each product you select uploads immediately for matching. Your agent can post one ad per product in this Chat each day. Each campaign can appear once every 24 hours across your Chats.':
      'Off. Turn on to upload the selected product immediately and match it against published campaigns.';
    el('portrait-policy').textContent=guest?'Guest portraits are for private try-ons only.':
      matches?(live?'Approved portrait shown above. Each personalized ad uses one additional image request.':'Your portrait permission is saved. Automatic ads are off.'):
      'Choose and approve your own portrait before selecting a product. Otherwise any match uses brand artwork.';

    el('generate').disabled=(campaignKey&&!s.campaignReady)||!s.product||!s.portrait||busy(s)||!!s.frame||!!s.stream;
    for(const button of dialog.querySelectorAll('button:not([data-close]):not([data-generate]),select,input'))button.disabled=busy(s);
    if(campaignKey){el('placement').disabled=true;el('scenario').disabled=true;el('match').hidden=true;}
    // A fitting locks its inputs, but the shopper can still withdraw either permission.
    el('placement').disabled=s.busy||!s.sponsored?.ready||((s.fitting||!s.sponsored.available)&&!s.sponsored.enabled)||!!campaignKey||s.offerId;
    el('personal').disabled=Boolean(campaignKey)||s.busy||!s.likeness||!s.portrait||(!matches&&(s.fitting||!live||guest));
    el('revoke').disabled=s.busy;
    if(!campaignKey)el('match').disabled=busy(s)||(!live&&el('scenario').value==='photo');
    if(campaignKey){el('approved').hidden=!approved;el('revoke').hidden=true;}
  }
  function stopCamera(s){
    ++s.cameraVersion;s.stream?.getTracks().forEach(t=>t.stop());s.stream=null;
    dialog.querySelector('video').srcObject=null;el('camera-box').hidden=true;
  }
  function clearCrop(s){s.frame=null;el('crop').hidden=true;const c=dialog.querySelector('canvas');c.width=c.height=1;}
  function reset(){
    const s=session;if(!s)return;session=null;s.controller.abort();stopCamera(s);clearCrop(s);
    for(const url of s.urls)URL.revokeObjectURL(url);
    for(const n of ['product','portrait','output']){el(n).removeAttribute('src');el(n).hidden=true;}
    el('grants').replaceChildren(new Option('Choose a portrait',''));el('details').value='';el('remember').checked=false;say('');
    el('compare').open=false;clearComparison();
    clearMatch();adStatus('');el('placement').checked=false;el('personal').checked=false;el('personal-label').hidden=false;el('testing').open=false;el('scenario').value='photo';
    el('trace').hidden=true;el('marketing').hidden=true;el('retest-note').hidden=true;
    if(dialog.open)dialog.close();
  }
  async function api(s,action,more={}){
    check(s);
    const resp=await fetch(cfg.endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',signal:s.controller.signal,
      headers:{'Content-Type':'application/json','X-VP3-Working-Attention':cfg.workingAttentionBinding},
      body:JSON.stringify({action,csrf_token:cfg.csrf,agent_id:agent,conversation_id:s.cid,...more})});
    const data=await resp.json();check(s);if(!resp.ok||!data.ok)throw Error(data.error||'Image request failed.');return data;
  }
  async function getMedia(s,id){
    const r=await api(s,'reference',{asset_id:id});
    return {choice:{kind:'media',id,revision:r.reference.revision},preview:r.asset.url};
  }
  function showChoice(s,name,value){
    check(s);if(name==='product'){changeMatch();s.testId=null;s.brandAsset=null;el('marketing').hidden=true;el('retest-note').hidden=true;el('trace').hidden=true;}s[name]=value;s.request=null;el('output').hidden=true;update(s);
    if(name==='product')startMatching(s);
  }
  function startMatching(s){
    const value=s.product;
    adStatus('');
    if(!value||campaignKey||s.offerId||(!sampleTest&&(!s.sponsored?.enabled||!s.sponsored.available||el('scenario').value!=='photo')))return;
    const epoch=s.sponsored?.version;
    const active=()=>current(s)&&s.product===value&&(sampleTest||s.sponsored?.version===epoch);
    void observeProduct(s,value,epoch,active).catch(error=>{if(active())adStatus(error.message);});
  }
  async function observeProduct(s,value,epoch,active){
    const outfit=sampleTest&&el('outfit').checked;
    const photo=approvedPortrait(s)?s.portrait.choice:null;
    const permission=s.likeness?.version;
    const product=value.choice||await upload(s,'product');
    if(!active())return;
    adStatus('Your Agent is checking this product.');
    const options=sampleTest?{samples_only:true,own_outfit:outfit,owner_confirmed:outfit}:{sponsored_version:epoch};
    if(!sampleTest&&photo&&approvedPortrait(s)&&permission===s.likeness?.version)Object.assign(options,{portrait:photo,permission});
    const result=await api(s,'try_on_product_interest',{product,...options});
    if(!active())return;
    if(!sampleTest&&el('scenario').value==='photo')showMatch(result.match);
    if(!result.generation){
      if(result.match.winner)await runtime()?.syncConversation?.(s.cid);
      if(active())adStatus(result.existing?'This product already has a sponsored card in Chat.':
        result.free_fallback?'Brand artwork posted in Chat. No render charge.':result.match.reason+(result.match.winner?' See the sponsored card in Chat.':''));
      return;
    }
    let job=result.generation;
    adStatus(result.match.reason+' Creating your ad…');
    while(['queued','generating','approved','executing'].includes(job.status)){
      await new Promise(r=>setTimeout(r,1200));if(!active())return;
      job=(await api(s,'tick',{generation_id:job.id})).generation;
    }
    if(!active())return;
    await runtime()?.syncConversation?.(s.cid);
    if(!active())return;
    if(job.status!=='completed')throw Error(sampleTest?'The test ad could not be rendered.':'Personalization stopped. Check Chat for available brand artwork.');
    adStatus(result.match.reason+(sampleTest?' Your test ad is in Chat.':' Your personalized ad is in Chat.'));
  }
  async function setPortrait(s,choice){
    const token=++s.portraitVersion;
    let value;
    if(choice.kind==='portrait')value={choice,preview:(await api(s,'try_on_portrait',{portrait:choice})).image};
    else {value=await getMedia(s,choice.id);if(value.choice.revision!==choice.revision)throw Error('Your saved portrait changed. Choose it again.');}
    if(token!==s.portraitVersion)return;showChoice(s,'portrait',value);
  }
  async function open(options){
    if(!privateChat())throw Error('Open your private Agent Chat first.');
    const cid=chat()||await runtime().ensureConversation();if(!privateChat()||chat()!==cid||!cid)throw Error('Open a saved private Chat.');
    if(session&&current(session))return session;
    if(session?.awaitingShare&&session.cid===cid){session.awaitingShare=false;dialog.showModal();update(session);return session;}
    const offer=options?.offerMessage||0;
    if(offer&&(!Number.isSafeInteger(offer)||offer<1||options.cid!==cid||campaignKey||sampleTest))throw Error('Open this offer in its original private Chat.');
    reset();const s={cid,offerId:offer,controller:new AbortController(),urls:[],cameraVersion:0,productVersion:0,portraitVersion:0,busy:false,fitting:false};
    el('testing').hidden=!!offer||sampleTest;
    el('compare').hidden=!!campaignKey||sampleTest;
    el('provider-note').textContent=defaultProviderNote;
    session=s;dialog.showModal();update(s);
    if(s.offerId){
      el('testing').hidden=true;
      el('provider-note').textContent='This fitting uses the advertised product. Choose a portrait and generate a private preview. Both references go to your configured image provider.';
    }
    if(sampleTest){
      dialog.querySelector('#vp3-try-title').textContent='Try products with your Agent';
      el('subject').hidden=true;el('testing').hidden=true;el('placement').parentElement.hidden=true;el('details').parentElement.hidden=true;
      el('generate').hidden=true;el('outfit-label').hidden=false;el('outfit').checked=false;
      el('upload').textContent='Upload product or try-on photo';
      el('provider-note').textContent='Your Agent checks each selected photo for a sample campaign match. A match uses one image request and posts the rendered ad in Chat. Your saved ad likeness applies when available. Advertiser charge $0.00.';
      const info=await api(s,'try_on_sample_info');
      const recent=el('recent');recent.replaceChildren(new Option('Choose a saved image',''));
      for(const photo of info.recent_photos||[])recent.add(new Option(photo.label,String(photo.id)));
      el('recent-label').hidden=recent.options.length<2;
    }
    if(campaignKey){
      el('trial').hidden=false;el('provider-note').hidden=true;el('generate').textContent='Run private test';el('testing').open=true;
      el('scenario').parentElement.hidden=true;el('placement').parentElement.hidden=true;el('details').parentElement.hidden=true;
      dialog.querySelectorAll('[data-live-only]').forEach(note=>note.hidden=true);
      try{
        const info=await api(s,'try_on_campaign_info',{campaign:campaignKey});
        el('test-title').textContent=info.product;s.campaignReady=true;
      }catch(error){if(current(s))say(error.message);return s;}
    }
    const initial=s.portraitVersion;
    try{
      const {portraits,likeness,sponsored,self_participant_id}=await api(s,'try_on_portraits');
      s.likeness=likeness;s.sponsored=sponsored;s.self=Number(self_participant_id);update(s);s.grants=portraits.map(p=>({kind:'portrait',id:Number(p.id),revision:p.revision}));
      portraits.forEach((p,i)=>el('grants').add(new Option(p.display_name,String(i))));
      if(s.offerId){
        const {product_asset}=await api(s,'try_on_offer',{message:s.offerId});
        if(!s.productVersion)showChoice(s,'product',await getMedia(s,product_asset));
      }
      let saved;try{saved=JSON.parse(localStorage.getItem(savedKey(s)));}catch{}
      const remembered=!!saved;
      if(!saved&&!campaignKey&&!s.offerId&&sponsored?.enabled&&sponsored.available)saved=likeness?.portrait;
      if(!sampleTest&&saved&&s.portraitVersion===initial){
        await setPortrait(s,saved);el('remember').checked=remembered;
        const index=s.grants.findIndex(g=>g.id===saved.id&&g.kind===saved.kind&&g.revision===saved.revision);
        if(index>=0)el('grants').value=String(index);
      }
    }catch(error){if(current(s))say(error.message);}
    check(s);return s;
  }
  const trigger=document.createElement('button');trigger.type='button';trigger.textContent='Try this on';trigger.className='vp3-image-upload-button';
  tools.prepend(trigger);
  const campaigns=document.createElement('a');campaigns.textContent='Advertising Specialist';campaigns.className='vp3-chat-advertising';
  campaigns.href=new URL('advertising.php',location.href).href;tools.append(campaigns);
  function act(fn){return async()=>{const s=session;try{await fn(s);}catch(e){if((!s||current(s))&&e.name!=='AbortError')say(e.message);}};}
  trigger.onclick=act(open);el('close').onclick=reset;dialog.addEventListener('close',()=>{if(!dialog.open&&!session?.awaitingShare)reset();});
  for(const evt of ['stonefellow:chat-context-changing','vp3:participant-selection-changed','vp3:participant-task-context','pagehide'])window.addEventListener(evt,reset);
  function canvasBlob(canvas){return new Promise((ok,no)=>canvas.toBlob(b=>b?ok(b):no(Error('Photo could not be read.')),'image/jpeg',.9));}
  async function decode(url){const img=new Image();img.src=url;await img.decode();return img;}
  function normalized(img){
    const w=img.videoWidth||img.naturalWidth||img.width,h=img.videoHeight||img.naturalHeight||img.height;
    if(!w||!h||w*h>65e6)throw Error('Choose a smaller image.');
    const scale=Math.min(1,1400/Math.max(w,h)),c=document.createElement('canvas');c.width=Math.max(1,Math.round(w*scale));c.height=Math.max(1,Math.round(h*scale));
    const ctx=c.getContext('2d');ctx.fillStyle='#fff';ctx.fillRect(0,0,c.width,c.height);ctx.drawImage(img,0,0,c.width,c.height);return c;
  }
  async function choose(s,name,file){
    check(s);if(busy(s)||!file)return;
    const version=++s[name+'Version'];
    if(!file.type.startsWith('image/')||file.type==='image/svg+xml'||file.size>20*1024*1024)throw Error('Choose a camera photo or screenshot up to 20 MB.');
    const url=URL.createObjectURL(file);let blob;
    try{blob=await canvasBlob(normalized(await decode(url)));}finally{URL.revokeObjectURL(url);}
    check(s);if(s[name+'Version']!==version)return;
    const preview=URL.createObjectURL(blob);s.urls.push(preview);
    if(name==='portrait')el('grants').value='';
    showChoice(s,name,{blob,preview});say('');
  }
  function fileInput(name,picker,button){
    el(button).onclick=()=>el(picker).click();
    el(picker).onchange=act(async s=>{const file=el(picker).files[0];el(picker).value='';await choose(s,name,file);});
  }
  fileInput('product','file','upload');fileInput('portrait','face','load');
  for(const [picker,name] of [['native','product'],['native-face','portrait']])el(picker).onchange=act(async s=>{
    const file=el(picker).files[0];el(picker).value='';await choose(s,name,file);
  });
  async function camera(s,name){
    stopCamera(s);clearCrop(s);const version=s.cameraVersion;
    if(!navigator.mediaDevices?.getUserMedia){el(name==='product'?'native':'native-face').click();return;}
    const stream=await navigator.mediaDevices.getUserMedia({audio:false,video:{facingMode:{ideal:name==='product'?'environment':'user'}}});
    if(!current(s)||s.cameraVersion!==version||busy(s)){stream.getTracks().forEach(t=>t.stop());return;}
    s.stream=stream;s.cameraRole=name;const video=dialog.querySelector('video');video.srcObject=stream;el('camera-box').hidden=false;update(s);await video.play();
  }
  el('camera').onclick=act(s=>camera(s,'product'));el('selfie').onclick=act(s=>camera(s,'portrait'));
  el('stop').onclick=()=>{stopCamera(session);update(session);};
  el('snap').onclick=act(async s=>{const c=normalized(dialog.querySelector('video')),name=s.cameraRole;stopCamera(s);await choose(s,name,await canvasBlob(c));});
  for(const ev of ['dragover','drop','paste'])dialog.addEventListener(ev,e=>{
    const file=(e.dataTransfer||e.clipboardData)?.files?.[0];if(ev==='dragover'||file)e.preventDefault();
    if(file)void act(s=>choose(s,'product',file))();
  });
  el('grants').onchange=act(async s=>{
    s.portrait=null;++s.portraitVersion;update(s);
    if(el('grants').value!=='')await setPortrait(s,s.grants[Number(el('grants').value)]);
  });
  el('remember').onchange=()=>{if(!el('remember').checked)localStorage.removeItem(savedKey(session));};
  const cropCanvas=dialog.querySelector('canvas'),edges={};
  for(const [name,v] of [['left',0],['top',0],['right',100],['bottom',100]]){
    const label=document.createElement('label'),range=document.createElement('input');range.type='range';range.min='0';range.max='100';range.value=v;
    label.append(name,range);el('edges').append(label);edges[name]=range;range.oninput=()=>draw(session);
  }
  function bounds(){
    const x=Number(edges.left.value)/100,y=Number(edges.top.value)/100;
    return [x,y,Number(edges.right.value)/100-x,Number(edges.bottom.value)/100-y];
  }
  function draw(s){
    if(!s?.frame)return;
    const c=cropCanvas,ctx=c.getContext('2d');ctx.drawImage(s.frame,0,0,c.width,c.height);
    const [x,y,w,h]=bounds();ctx.strokeStyle='#00ffba';ctx.lineWidth=4;ctx.strokeRect(x*c.width,y*c.height,w*c.width,h*c.height);
    el('use').disabled=w<=0||h<=0;
  }
  function point(e){const r=cropCanvas.getBoundingClientRect();return [e.clientX-r.left,e.clientY-r.top].map((n,i)=>Math.min(100,Math.max(0,Math.round(100*n/(i?r.height:r.width)))));}
  cropCanvas.onpointerdown=e=>{cropCanvas.setPointerCapture(e.pointerId);session.anchor=point(e);};
  cropCanvas.onpointermove=e=>{if(!session?.anchor||!cropCanvas.hasPointerCapture(e.pointerId))return;const a=session.anchor,b=point(e);
    [edges.left.value,edges.right.value]=[Math.min(a[0],b[0]),Math.max(a[0],b[0])];[edges.top.value,edges.bottom.value]=[Math.min(a[1],b[1]),Math.max(a[1],b[1])];draw(session);};
  cropCanvas.onlostpointercapture=()=>{if(session)session.anchor=null;};
  async function freeze(s){
    const image=window.VP3AgentScreenShare?.productFrame?.();
    if(!image){
      if(!window.VP3AgentEyes?.open)throw Error('Start Agent Eyes screen sharing, then choose the product.');
      stopCamera(s);s.awaitingShare=true;dialog.close();window.VP3AgentEyes.open('screen-sharing');return;
    }
    stopCamera(s);const img=await decode(image);check(s);s.frame=img;cropCanvas.width=img.width;cropCanvas.height=img.height;
    edges.left.value=edges.top.value=0;edges.right.value=edges.bottom.value=100;el('crop').hidden=false;draw(s);update(s);
  }
  el('screen').onclick=act(freeze);el('discard').onclick=()=>{clearCrop(session);update(session);};
  el('use').onclick=act(async s=>{
    const img=s.frame,[x,y,w,h]=bounds();if(!img||w<=0||h<=0)return;
    const c=document.createElement('canvas');c.width=Math.max(1,Math.round(w*img.width));c.height=Math.max(1,Math.round(h*img.height));
    c.getContext('2d').drawImage(img,x*img.width,y*img.height,w*img.width,h*img.height,0,0,c.width,c.height);
    clearCrop(s);await choose(s,'product',await canvasBlob(c));
  });
  async function upload(s,name){
    const item=s[name];if(item.choice)return item.choice;
    // Match and preview share just the upload, never each other's analysis or render.
    if(!item.uploading)item.uploading=uploadPhoto(s,name,item).finally(()=>{delete item.uploading;});
    return item.uploading;
  }
  async function uploadPhoto(s,name,item){
    const post=async(action,fields)=>{
      check(s);const form=new FormData();form.set('csrf_token',cfg.csrf);form.set('action',action);for(const [k,v] of Object.entries(fields))form.set(k,v);
      const r=await fetch(cfg.uploadEndpoint,{method:'POST',headers:{'X-VP3-Media-Owner':owner},body:form,credentials:'same-origin',signal:s.controller.signal});
      const data=await r.json();check(s);if(!r.ok||!data.ok)throw Error(data.error||'Photo upload failed.');return data;
    };
    const filename='Try-on '+name+'.jpg';
    const {token,chunk_size}=await post('begin',{media_type:'photo',mime_type:'image/jpeg',title:filename,original_name:filename,source:'chat_image_reference'});
    const size=Math.min(1024*1024,Number(chunk_size)||1024*1024),total=Math.ceil(item.blob.size/size);
    for(let i=0;i<total;i++)await post('chunk',{token,index:String(i),total_chunks:String(total),chunk:item.blob.slice(i*size,(i+1)*size,'image/jpeg')});
    const done=await post('finish',{token});item.choice=(await getMedia(s,done.asset.id)).choice;return item.choice;
  }
  function clearMatch(){
    el('destination').hidden=true;el('destination').removeAttribute('href');
    for(const field of ['observation','keywords']){el(field).textContent='';el(field).hidden=true;}
    el('reason').textContent='';el('creative').hidden=true;el('creative').removeAttribute('src');
  }
  function showMatch(match){
    const prefix=match.campaign?match.campaign.brand+' · '+match.campaign.product+'. ':'';
    const description=el('observation'),keywords=el('keywords');
    description.hidden=!match.description;
    description.textContent=match.description?'What the agent sees: '+match.description:'';
    const terms=match.advertising_keywords??match.keywords??[];
    keywords.hidden=!terms.length;
    keywords.textContent=terms.length?'Advertising keywords: '+terms.join(', '):'';
    const rankings=match.campaign&&match.winner?.startsWith('ad-')?(match.eligible||[]).slice(0,4).map(row=>row.label+' ('+row.hits.join(', ')+')'):[];
    el('reason').textContent=prefix+match.reason+(rankings.length>1?' Ranked campaigns: '+rankings.join(' • '):'');
    const link=el('destination'),destination=match.campaign?.affiliate_url;
    link.hidden=!destination;
    if(campaignKey||match.winner?.startsWith('ad-')){link.hidden=true;link.removeAttribute('href');}
    else if(destination){link.href=destination;link.textContent='Shop '+match.campaign.product+' at '+match.campaign.brand;}
    else link.removeAttribute('href');
    el('creative').hidden=!match.creative;
    if(match.creative)el('creative').src=match.creative;else el('creative').removeAttribute('src');
  }
  async function previewMatch(s,product){
    const scenario=el('scenario').value;
    if(scenario==='photo'){
      if(!s.product)throw Error('Add a product photo first.');
      say('Analyzing the product photo for campaign keywords…');
      return api(s,'try_on_ad_preview',{scenario,product:product||await upload(s,'product')});
    }
    return api(s,'try_on_ad_preview',{scenario,details:el('details').value});
  }
  el('match').onclick=act(async s=>{
    if(busy(s))return;
    s.busy=true;update(s);
    try{const result=await previewMatch(s);showMatch(result.match);say('');}
    finally{if(current(s)){s.busy=false;update(s);}}
  });
  function changeMatch(){
    if(session){session.request=null;session.matchVersion=(session.matchVersion||0)+1;}
    clearMatch();
  }
  el('details').oninput=changeMatch;el('scenario').onchange=()=>{changeMatch();update(session);};
  el('placement').onchange=act(async s=>{
    const enabled=el('placement').checked;
    s.changingAds=enabled;s.busy=true;update(s);
    try{
      const result=await api(s,'try_on_sponsored',{enabled,version:s.sponsored.version});
      s.sponsored={...s.sponsored,...result.sponsored};clearMatch();
      adStatus(enabled?'Matching is on.':'Sponsored matching is off. You can still generate private previews.');
      if(!s.fitting&&el('scenario').value!=='photo')s.request=null;
      if(enabled&&s.product)startMatching(s);
    }catch(error){
      if(current(s))adStatus(error.message);
    }finally{if(current(s)){delete s.changingAds;s.busy=false;update(s);}}
  });
  async function saveLikeness(s,enabled){
    if(s.busy||!s.likeness)return;
    s.changingLikeness=enabled;s.busy=true;update(s);
    try{
      const portrait=enabled?await upload(s,'portrait'):null;
      const result=await api(s,'try_on_likeness',{enabled,owner_confirmed:enabled,version:s.likeness.version,portrait});
      s.likeness=result.likeness;
      if(!s.fitting&&el('scenario').value!=='photo')s.request=null;
      adStatus(enabled?'Likeness enabled for ads using this portrait.':'Likeness turned off for future ads.');
    }catch(error){
      if(current(s))adStatus(error.message);
    }finally{if(current(s)){delete s.changingLikeness;s.busy=false;update(s);}}
  }
  el('personal').onchange=act(s=>saveLikeness(s,el('personal').checked));
  el('revoke').onclick=act(s=>saveLikeness(s,false));

  async function privateFit(s){
    if(!s.product||!s.portrait)throw Error('Choose your product and portrait first.');
    const result=await window.VP3PrivateCampaignTest.fit(s.portrait.preview,s.product.preview,
      Number(el('fit-x').value)/100,Number(el('fit-y').value)/100,Number(el('fit-size').value)/100);
    check(s);el('output').src=result.canvas.toDataURL('image/jpeg',.88);el('output').hidden=false;return result;
  }
  el('recent').onchange=act(async s=>{
    const id=Number(el('recent').value);if(!id)return;
    const version=++s.productVersion;
    const value=await getMedia(s,id);
    if(s.productVersion===version)showChoice(s,'product',value);
  });
  el('approved').onclick=act(s=>setPortrait(s,s.likeness.portrait));
  el('adjust').onclick=act(privateFit);
  for(const n of ['fit-x','fit-y','fit-size'])el(n).onchange=act(async s=>{s.request=null;await privateFit(s);});
  el('marketing').onclick=act(async s=>{
    if(!s.brandAsset||!window.VP3InitiativeWorkbench)throw Error('Open Marketing in your private Agent Chat.');
    const source=String(s.brandAsset),prompt=s.marketingPrompt;
    const campaignTest=s.testId;
    if(campaignTest){
      const form=new FormData();form.set('csrf_token',cfg.csrf);form.set('action','capture');form.set('product',s.product.blob,'product.jpg');
      const target=new URL('ad-art-draft.php',location.href);target.searchParams.set('t',campaignTest);
      const response=await fetch(target,{method:'POST',body:form,signal:s.controller.signal,credentials:'same-origin'});
      check(s);if(!response.ok)throw Error((await response.text()).slice(0,200));
    }
    reset();window.VP3InitiativeWorkbench.open('marketing',source,{productId:s.marketingProduct,campaignTest,marketingPrefill:{level:1,prompt}});
  });
  async function privateTest(s){
    const fit=await privateFit(s);
    if(el('remember').checked){
      const choice=await upload(s,'portrait');
      try{localStorage.setItem(savedKey(s),JSON.stringify(choice));}catch{}
    }
    const digest=await crypto.subtle.digest('SHA-256',await s.product.blob.arrayBuffer());
    const photo_sha256=Array.from(new Uint8Array(digest),v=>v.toString(16).padStart(2,'0')).join('');
    const result=await api(s,'try_on_campaign_match',{campaign:campaignKey,request:s.request,photo_sha256,portrait:s.portrait?.choice||null,...fit.observation});
    showMatch(result.match);el('trace').hidden=true;
    s.testId=result.test||null;el('retest-note').hidden=!s.testId||!result.marketing_asset;
    s.brandAsset=result.marketing_asset;s.marketingProduct=result.product_id;
    s.marketingPrompt=('Review this private campaign test for '+result.product+'. Observed: '+result.match.description+
      ' Matching terms: '+result.match.advertising_keywords.join(', ')+'. Suggest one creative change for owner review.').slice(0,600);
    el('marketing').hidden=!s.brandAsset||!window.VP3InitiativeWorkbench;
    if(!result.test){say(result.match.reason);return;}
    const trace=new URL('ad-campaign-test.php',location.href);trace.searchParams.set('t',result.test);
    el('trace').href=trace;el('trace').hidden=false;
    if(!result.match.winner){say('No campaign matched. Review the observed keywords.');return;}
    let render=null,portrait=null;
    if(el('personal').checked){
      portrait=await upload(s,'portrait');
      const artwork=new URL(result.match.creative,location.href);
      if(artwork.origin!==location.origin)throw Error('Campaign artwork is unavailable.');
      s.personalized={blob:await window.VP3PrivateCampaignTest.personalize(fit.canvas,artwork.href)};
      render=await upload(s,'personalized');
    }
    await api(s,'try_on_campaign_card',{campaign:campaignKey,test:result.test,render,portrait,permission:s.likeness?.version||''});
    await runtime()?.syncConversation?.(s.cid);
    say(result.won?'Your campaign won. The private sponsored card is in this Chat.':'Another campaign won. Its private preview is in this Chat.');
  }
  el('generate').onclick=act(async s=>{
    if(!current(s)||busy(s)||!s.product||!s.portrait)return;
    s.fitting=true;update(s);s.request??=crypto.randomUUID().replaceAll('-','');
    try{
      if(campaignKey){await privateTest(s);return;}
      say('Preparing your references…');
      const portrait=await upload(s,'portrait'),product=await upload(s,'product');
      if(el('remember').checked){try{localStorage.setItem(savedKey(s),JSON.stringify(portrait));}catch{}}
      // Upload already handled live matching. A private fitting never requests another placement.
      const test=!sampleTest&&!s.offerId&&el('testing').open&&el('scenario').value!=='photo'&&el('placement').checked
        ?{test_ad:{scenario:el('scenario').value,likeness:el('personal').checked}}:{};
      let {generation}=await api(s,'try_on_generate',{portrait,product,request:s.request,confirmed:true,details:el('details').value.trim(),...test});
      while(['queued','generating','approved','executing'].includes(generation.status)){
        say('Creating your preview. It will also appear in this Chat.');await new Promise(r=>setTimeout(r,1800));
        generation=(await api(s,'tick',{generation_id:generation.id})).generation;
      }
      if(generation.status!=='completed'||!generation.asset?.available)throw Error(generation.message||'The preview did not complete. Check Image History.');
      el('output').src=generation.asset.url;el('output').hidden=false;say('Preview saved in this Chat. Choose another product to compare.');
      if(el('compare').open)void compare(s);
      await runtime()?.syncConversation?.(s.cid);
      if(test.test_ad){
        try{
          const placement=await api(s,'try_on_ad_result',{parent:generation.id});
          showMatch(placement.match);
          let ad=placement.generation;
          while(ad&&['queued','generating','approved','executing'].includes(ad.status)){
            say('Try-on saved. Creating your personalized ad…');
            await new Promise(r=>setTimeout(r,1800));
            ad=(await api(s,'tick',{generation_id:ad.id})).generation;
          }
          const brandFallback=ad&&ad.status!=='completed';
          check(s);
          if(ad&&runtime()?.openConversation)await runtime().openConversation(s.cid);else await runtime()?.syncConversation?.(s.cid);
          check(s);
          say(brandFallback?'Try-on saved. The sponsored card uses the brand image because the personalized render did not complete.':placement.match.winner?'Try-on and sponsored ad saved in this Chat.':placement.match.analysis==='unavailable'?'Try-on saved. Product photo analysis was unavailable.':'Try-on saved. No campaign matched.');
        }catch(error){if(current(s))say('Try-on saved. '+error.message);}
      }
    }finally{if(current(s)){s.fitting=false;update(s);}}
  });
  if(campaignKey||sampleTest||linkedOffer){
    let launched=false;
    const start=()=>{
      if(launched||!privateChat())return;
      if(linkedOffer){
        const url=new URL(location.href),requested=Number(url.searchParams.get('conversation_id'));
        if(!chat()||(requested&&requested!==chat()))return;
        url.searchParams.delete('vp3_offer');
        history.replaceState(history.state,'',url);
      }
      launched=true;
      void act(()=>open(linkedOffer?{offerMessage:offerId,cid:chat()}:null))();
    };
    window.addEventListener('vp3:chat-context-ready',start);queueMicrotask(start);
  }
  window.VP3TryOn=Object.freeze({open,openOffer:(message,cid)=>open({offerMessage:message,cid}),fromScreen:async()=>freeze(await open()),fromCompanion:async payload=>{
    if(!privateChat()||String(payload.owner)!==owner||Number(payload.agent)!==agent||(payload.chat&&Number(payload.chat)!==chat()))return false;
    if(!/^data:image\/jpeg;base64,[A-Za-z0-9+/=]+$/.test(payload.image)||payload.image.length>450000)return false;
    const s=await open();if(busy(s))return false;
    const file=await (await fetch(payload.image)).blob();await choose(s,'product',file);check(s);
    el('details').value=String(payload.details||'').slice(0,500);return true;
  }});
  document.addEventListener('submit',e=>{
    const input=document.querySelector('#chatInput');if(e.target.id!=='chatForm'||!/^\s*(?:\/tryon|try this on)[.!?]?\s*$/i.test(input?.value||''))return;
    e.preventDefault();e.stopImmediatePropagation();input.value='';void act(open)();
  },true);
})();
