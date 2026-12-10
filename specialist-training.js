'use strict';
document.getElementById('copy-report')?.addEventListener('click',async()=>{
  const report=document.getElementById('report'),status=document.getElementById('copy-status');
  try{await navigator.clipboard.writeText(report.value);status.textContent='Report copied.';}
  catch{report.focus();report.select();status.textContent='Report selected. Use your device’s Copy command.';}
});

const practiceHost=document.getElementById('shopping-practice');
if(practiceHost){
  window.VP3_ORB_CONFIG ??= {taskControlsEndpoint:practiceHost.dataset.endpoint,csrf:practiceHost.dataset.csrf};
  document.addEventListener('DOMContentLoaded',()=>{
    window.VP3TaskWorkspaceV1.mount({host:practiceHost,scope:{owner:Number(practiceHost.dataset.owner),agent:Number(practiceHost.dataset.agent),cid:0},
      current:()=>practiceHost.isConnected,shoppingTraining:true,practiceListId:Number(practiceHost.dataset.list)});
  },{once:true});
}
