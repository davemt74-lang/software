(() => {
  const form=document.getElementById('art-editor');
  if(!form)return;
  const preview=document.getElementById('preview-design'), image=document.getElementById('design-image');
  const save=document.getElementById('save-design'), status=document.getElementById('design-status');
  let artwork=null, url='', version=0, busy=false;
  function invalidate(){
    ++version;artwork=null;
    if(url)URL.revokeObjectURL(url);
    url='';image.hidden=true;save.disabled=true;
    status.textContent='Preview the revised design before saving.';
  }
  if(preview){
    for(const name of ['headline','copy','level','style'])form.elements[name].addEventListener('input',invalidate);
    preview.onclick=async()=>{
      const ticket=++version;
      save.disabled=true;preview.disabled=true;
      try{
        const graphic=await window.VP3MarketingCreativeRender.render({originalUrl:form.dataset.source,level:Number(form.elements.level.value),
          style:form.elements.style.value,headline:form.elements.headline.value,copy:form.elements.copy.value});
        let blob=graphic.blob;
        if(blob.size>2097152){
          const bitmap=await createImageBitmap(blob);
          const canvas=Object.assign(document.createElement('canvas'),{width:bitmap.width,height:bitmap.height});
          canvas.getContext('2d').drawImage(bitmap,0,0);bitmap.close();
          blob=await new Promise(resolve=>canvas.toBlob(resolve,'image/jpeg',.85));
        }
        if(ticket!==version)return;
        if(!blob||blob.size>2097152)throw Error('Choose a smaller design within the 2 MB advertising limit.');
        artwork=blob;if(url)URL.revokeObjectURL(url);
        url=URL.createObjectURL(blob);image.src=url;image.hidden=false;save.disabled=false;status.textContent='Ready to save privately.';
      }catch(error){status.textContent=error.message;}finally{preview.disabled=false;}
    };
  }
  form.onsubmit=async event=>{
    event.preventDefault();if(busy||save.disabled)return;
    busy=true;save.disabled=true;
    try{
      const body=new FormData(form);body.set('response','json');
      if(artwork)body.set('artwork',artwork,'campaign-artwork');
      const response=await fetch(form.getAttribute('action'),{method:'POST',body,credentials:'same-origin',cache:'no-store'});
      if(!response.ok)throw Error((await response.text()).slice(0,250));
      location.assign((await response.json()).url);
    }catch(error){status.textContent=error.message;save.disabled=false;}finally{busy=false;}
  };
})();
