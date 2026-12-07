'use strict';
document.getElementById('copy-report')?.addEventListener('click',async()=>{
  const report=document.getElementById('report'),status=document.getElementById('copy-status');
  try{await navigator.clipboard.writeText(report.value);status.textContent='Report copied.';}
  catch{report.focus();report.select();status.textContent='Report selected. Use your device’s Copy command.';}
});
