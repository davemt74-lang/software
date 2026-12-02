(() => {
  'use strict';
  const config=window.VP3_CALENDAR_TIMEZONE_V1;
  if(!config||!Number.isSafeInteger(config.owner_id)||config.owner_id<1)return;
  const valid=value=>{try{return typeof value==='string'&&value.length>0&&value.length<=80&&Boolean(new Intl.DateTimeFormat('en-US',{timeZone:value}).resolvedOptions().timeZone);}catch{return false;}};
  const key='vp3-calendar-timezone.'+config.owner_id;
  if(config.explicit===true){
    if(valid(config.timezone))try{localStorage.setItem(key,config.timezone);}catch{}
    return;
  }
  let zone='';
  try{zone=localStorage.getItem(key)||'';}catch{}
  if(!valid(zone))try{zone=Intl.DateTimeFormat().resolvedOptions().timeZone;}catch{}
  if(!valid(zone)||zone===config.timezone)return;
  const url=new URL(location.href);
  url.searchParams.set('timezone',zone);
  location.replace(url.href);
})();
