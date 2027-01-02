(() => {
  'use strict';
  window.VP3PhoneShellV1=({chat,openCamera,meals,refreshInbox,request,openApp})=>{
    const get=id=>document.getElementById('phone-'+id),root=get('location'),menu=get('user-menu');
    if(!root||!menu||!chat)return null;
    const summary=menu.querySelector('summary');
    async function open(view){
      menu.open=false;
      const fn={home:chat.openHome,chat:chat.openChat,requests:chat.openRequests,connection:chat.openConnection,health:chat.openConnection,notifications:chat.openConnection}[view];
      if(!fn||await fn()===false)return;
      if(view==='health'){
        const panel=get('health');
        if(panel&&!panel.hidden){
          panel.open=true;panel.scrollIntoView({block:'start'});
          panel.querySelector('summary').focus({preventScroll:true});
        }
      }
      if(view==='notifications'){
        get('notifications')?.scrollIntoView({block:'start'});
        const target=get('notification-switch');if(target&&!target.hidden&&!target.disabled)target.focus({preventScroll:true});
      }
    }
    const home=window.VP3PhoneHomeV1?.({chat,open,openCamera,meals,refreshInbox,request,openApp});
    for(const button of root.querySelectorAll('[data-phone-open]'))button.addEventListener('click',event=>{
      if(event.isTrusted)void open(button.dataset.phoneOpen);
    });
    get('tab-info')?.addEventListener('click',()=>{menu.open=false;});
    document.addEventListener('pointerdown',event=>{if(menu.open&&!menu.contains(event.target))menu.open=false;});
    menu.addEventListener('keydown',event=>{if(event.key==='Escape'){menu.open=false;summary.focus();event.preventDefault();}});
    let openNotifications = new URLSearchParams(location.search).get('notification_settings') === '1';
    let identity='';
    function bind(device,owner,confirmed){
      const next=device?.id||'';if(next!==identity){menu.open=false;identity=next;}
      get('menu-label').textContent=device?.name||'Account';
      get('menu-connection').textContent=device?.status==='approved'&&owner?'Connected to '+owner:'This phone is not connected.';
      const active=device?.status==='approved';
      if (openNotifications && active && confirmed) {
        openNotifications=false;
        queueMicrotask(()=>void open('notifications'));
      }
      const ownerPhone=active&&confirmed&&device.role==='owner'&&device.connected!==false&&device.expires_at*1000>Date.now();
      home?.bind(active?device.id:'',ownerPhone);
      const pending=device?.communication?.information_pending,known=Number.isSafeInteger(pending)&&pending>=0;
      const count=get('requests-count');count.hidden=!active||!known||pending===0;count.textContent=known&&pending>0?String(Math.min(99,pending))+(pending>99?'+':''):'';
    }
    return {bind,refreshApps:()=>home?.refreshApps?.(),show:view=>home?.show(view),launchChat:()=>home?.launchChat(),openNotifications:()=>open('notifications')};
  };
})();
