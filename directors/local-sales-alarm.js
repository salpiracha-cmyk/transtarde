(()=>{'use strict';
const root=document.getElementById('directorLocalSalesAlarm'),refresh=document.getElementById('refreshLocalSalesAlarm');
if(!root||!refresh)return;
async function load(){
 refresh.disabled=true;
 try{
  const r=await fetch('/api/local_sales_control.php?view=alarm&entity=TTI',{credentials:'same-origin'});
  const data=await r.json();if(!r.ok||!data.ok||data.summary?.restricted)throw Error('Local Sales control unavailable.');
  const s=data.summary,ratio=s.ratioPercent==null?'no Pakistan export sales posted':Number(s.ratioPercent).toFixed(2)+'% of Pakistan export sales';
  root.className=s.status==='CRITICAL'?'alarm critical':s.status==='WARNING'?'alarm':'empty';
  root.textContent=(s.status==='CRITICAL'?'Critical Local Sales alarm — ':s.status==='WARNING'?'Local Sales warning — ':'Local Sales within monitoring range — ')+ratio+'. Accounting posting continues normally.';
 }catch(e){root.className='empty';root.textContent='Local Sales control could not load. Select Refresh.';}
 finally{refresh.disabled=false;}
}
refresh.onclick=load;
const panel=root.closest('details');if(panel){panel.addEventListener('toggle',()=>{if(panel.open)void load();});if(panel.open)void load();}else void load();
})();
