(()=>{'use strict';
 let active=null;
 const dates=s=>window.TT_DATE?.display(s)??String(s??'').replace(/\b(\d{4})-(\d{2})-(\d{2})(?!\d)/g,'$3-$2-$1');
 function create(){
  if(active)active.remove();const frame=document.createElement('iframe');frame.title='Print document';frame.setAttribute('aria-hidden','true');frame.style.cssText='position:fixed;left:-10000px;top:0;width:800px;height:1000px;border:0';document.body.appendChild(frame);active=frame;
  const w=frame.contentWindow;w.addEventListener('afterprint',()=>{frame.remove();if(active===frame)active=null;});w.__nativePrint=w.print.bind(w);let requested=false;
  w.print=()=>{if(requested)return;requested=true;const walker=w.document.createTreeWalker(w.document.body,4);let node;while(node=walker.nextNode()){if(!node.parentElement?.closest('script,style,textarea'))node.data=dates(node.data);}setTimeout(()=>{if(!frame.isConnected)return;window.TT_DOCUMENT_NAME?.prepare(w.document);w.focus();frame.contentWindow.__nativePrint();},50);};
  // Save native print before overriding it.
  return w;
 }
 function html(content){const w=create();w.document.open();w.document.write(content);w.document.close();const doc=w.document;doc.querySelectorAll('.controls,button').forEach(el=>el.remove());Promise.resolve(doc.fonts?.ready).then(()=>w.print());return w;}
 function report({title,company='',party='',reference='',date='',metadata=[],summary=[],table}){
  const escape=value=>String(value??'').replace(/[&<>"']/g,char=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const name=window.TT_DOCUMENT_NAME?.name({title,company,party,reference,date})||[company,title,date].filter(Boolean).join(' - ');
  const grid=table?.cloneNode(true);
  if(grid){
   grid.querySelectorAll('[hidden]').forEach(element=>element.remove());
   grid.querySelectorAll('input[type=checkbox]').forEach(input=>input.replaceWith(input.checked?'Yes':'No'));
   grid.querySelectorAll('[title]').forEach(element=>element.removeAttribute('title'));
  }
  return html('<!doctype html><meta charset="utf-8"><title data-tt-filename>'+escape(name)+'</title>'+
   '<style>body{font:12px/1.4 Arial,sans-serif;color:#193229;margin:20px}h1{font-size:20px;margin-bottom:6px}p{margin:6px 0 14px}table{border-collapse:collapse;width:100%}th,td{padding:6px;border:1px solid #cbd6ce;text-align:left;overflow-wrap:anywhere}th{background:#edf3ef}thead{display:table-header-group}tr{break-inside:avoid}dl{display:grid;grid-template-columns:max-content auto;gap:3px 10px}dd{margin:0}</style>'+
   '<h1>'+escape(title)+'</h1><p>'+[company,party,reference,date,...metadata].filter(Boolean).map(escape).join(' · ')+'</p>'+
   (summary.length?'<dl>'+summary.map(([label,value])=>'<dt>'+escape(label)+'</dt><dd>'+escape(value)+'</dd>').join('')+'</dl>':'')+(grid?.outerHTML||''));
 }
 window.TT_PRINT={create,html,dates,report};
})();
