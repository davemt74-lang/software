/* Reviewed, local photo updates for an explicitly selected participant. */
(function(root,factory){
  const api=factory();
  if(typeof module==='object'&&module.exports)module.exports=api;
  if(root)root.VP3EyesProfileGuide=api;
})(typeof window==='undefined'?null:window,()=>{
  'use strict';
  const poses=[
    {label:'Forward',prompt:'Look straight at the camera.'},
    {label:'Left',prompt:'Turn your head slightly to your left.'},
    {label:'Right',prompt:'Turn your head slightly to your right.'}
  ];

  function assessLighting(pixels){
    if(!pixels||pixels.length<4)return {ok:false,message:'Wait for a clear camera frame.'};
    const histogram=new Uint32Array(256);
    let count=0,total=0;
    for(let i=0;i+3<pixels.length;i+=16){
      const light=Math.round(.2126*pixels[i]+.7152*pixels[i+1]+.0722*pixels[i+2]);
      histogram[light]++;total+=light;count++;
    }
    const mean=total/count;
    if(mean<42)return {ok:false,message:'The face area is too dark. Add light facing you and try again.'};
    if(mean>222)return {ok:false,message:'The face area is very bright. Reduce glare or move away from the light.'};
    function percentile(fraction){
      let seen=0;
      for(let i=0;i<histogram.length;i++){
        seen+=histogram[i];
        if(seen>=count*fraction)return i;
      }
      return 255;
    }
    if(percentile(.9)-percentile(.1)<18)return {ok:false,message:'Facial detail is unclear. Adjust the lighting and camera focus.'};
    return {ok:true};
  }

  function open(host,{participant,signal,capture,save,onSaved,onCancel}){
    const make=(tag,value)=>{
      const el=document.createElement(tag);
      if(value!==undefined)el.textContent=value;
      return el;
    };
    const button=(text,action)=>{
      const el=make('button',text);el.type='button';el.addEventListener('click',()=>void action());return el;
    };
    const root=make('section');root.className='vp3-eyes-photo-guide';root.setAttribute('aria-label','Improve face recognition');
    const consent=document.createElement('input');consent.type='checkbox';consent.dataset.guidedPhotoConsent='';
    const label=make('label');label.append(consent,document.createTextNode(' This participant agrees to take and save new local visual samples.'));
    const prompt=make('p'),status=make('p'),gallery=make('div'),actions=make('div');
    status.setAttribute('role','status');prompt.dataset.guidedPhotoPrompt='';gallery.className='vp3-eyes-portraits';gallery.setAttribute('aria-label','Photos to review');
    actions.className='vp3-eyes-actions';
    const heading=make('strong','Improve face recognition for '+participant.name);
    root.append(heading,label,prompt,status,gallery,actions);
    host.replaceChildren(root);
    let accepted=[],preview=null,busy=false,disposed=false;
    const current=()=>!disposed&&!signal.aborted&&root.isConnected&&consent.checked;
    function cleanup(){
      disposed=true;accepted=[];preview=null;gallery.replaceChildren();
      signal.removeEventListener('abort',cleanup);
    }
    signal.addEventListener('abort',cleanup,{once:true});
    function renderGallery(){
      gallery.replaceChildren();
      const items=preview?[...accepted,preview]:accepted;
      items.forEach((sample,index)=>{
        const figure=make('figure'),image=make('img'),caption=make('figcaption',poses[index].label+(sample===preview?' · review':' · accepted'));
        image.src=sample.portrait.image;image.alt=poses[index].label+' photo';image.width=image.height=80;
        figure.append(image,caption);gallery.append(figure);
      });
    }
    function show(message=''){
      if(disposed)return;
      renderGallery();
      const step=poses[accepted.length];
      prompt.textContent=step?'Photo '+(accepted.length+1)+' of 3 · '+step.prompt:'Review your three photos, then save the updated visual profile.';
      actions.replaceChildren();
      if(!busy&&preview){
        actions.append(button('Use this photo',()=>{
          if(!current()||!preview)return;
          accepted.push(preview);preview=null;show(accepted.length===3?'Three photos ready to save.':'Photo accepted.');
        }),button('Retake photo',()=>{if(!current())return;preview=null;show();}));
      }else if(!busy&&step){
        const take=button('Capture photo',async()=>{
          if(!current()||busy)return;
          busy=true;show('Checking the current camera frame…');
          try{
            const sample=await capture(accepted,()=>current());
            if(!current())return;
            preview=sample;busy=false;show('Image is ready. Check the pose and choose Use this photo.');
          }catch(error){if(current()){busy=false;show(String(error.message||'Try the photo again.'));}}
        });
        take.disabled=!consent.checked;actions.append(take);
      }else if(!busy){
        const commit=button('Save and retest face',async()=>{
          if(!current()||busy||accepted.length!==3)return;
          busy=true;show('Saving the three reviewed photos…');
          try{
            const result=await save(accepted,()=>current());
            if(!current())return;
            cleanup();onSaved(result);
          }catch(error){if(current()){busy=false;show(String(error.message||'Photos could not be saved.'));}}
        });
        commit.disabled=!consent.checked;actions.append(commit,button('Retake photos',()=>{
          if(!current())return;accepted=[];preview=null;show('Capture three new photos.');
        }));
      }
      actions.append(button('Cancel improvement',()=>{cleanup();onCancel();}));
      status.textContent=message||(!consent.checked?'Confirm consent to start taking photos.':'');
    }
    consent.addEventListener('change',()=>{
      if(!consent.checked&&(busy||accepted.length||preview)){
        cleanup();onCancel();return;
      }
      show();
    });
    if(signal.aborted){cleanup();return;}
    show();
  }
  return {open,assessLighting};
});
