(() => {
  const report=document.querySelector('main[data-catch-up]');
  if(!report)return;
  const key='vp3.engagements.reviewed.'+report.dataset.catchUp;
  const label=report.querySelector('[data-visit-label]');
  function show(since){
    for(const row of report.querySelectorAll('[data-activity-time]'))row.hidden=since>0&&Number(row.dataset.activityTime)<since;
    label.textContent=since?'Changes since '+new Date(since*1000).toLocaleString():'Recent activity in this Chat';
  }
  try{show(Number(localStorage.getItem(key))||0);}catch{show(0);}
  report.querySelector('[data-show-history]').addEventListener('click',()=>show(0));
  report.querySelector('[data-reviewed]').addEventListener('click',()=>{
    const now=Number(report.dataset.observed);
    try{localStorage.setItem(key,String(now));}catch{}
    show(now);
  });
})();
