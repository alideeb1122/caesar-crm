import Excel from 'exceljs'
export const el=id=>document.getElementById(id)
export function node(tag,text,parent=el('content')){
 const x=document.createElement(tag);x.textContent=text;parent.append(x);return x
}
export function modal(title){
 el('heading').textContent=title;el('content').replaceChildren()
 if(!el('modal').open)el('modal').showModal()
}
// The lab page has the dialog; the CRM workspace imports only the export helpers and has none.
if(el('close'))el('close').onclick=()=>el('modal').close()
function area(r){const {endRow,endColumn}=r.getRange();return (endRow+1)*(endColumn+1)}
function table(rows,parent){
 const t=node('table','',parent)
 rows.forEach((row,i)=>{const tr=node('tr','',t);row.forEach(a=>node(i?'td':'th',a??'',tr))})
}
export function summarize(ws){
 modal('تلخيص • '+ws.getSheetName())
 const r=ws.getDataRange()
 if(area(r)>250000)throw Error('الورقة كبيرة جداً للتلخيص')
 const v=r.getValues(),h=r.getDisplayValues()
 if(!v.length)throw Error('الورقة فارغة')
 node('p','اختر صف العناوين وعمود التصنيف وعمود المبلغ. افصل العملات واستبعد صفوف الإجمالي قبل الجمع. النتيجة للمعاينة فقط.')
 node('label','صف العناوين')
 const start=node('input','');start.type='number';start.min=1;start.max=v.length;start.value=1
 const by=node('select',''),amount=node('select','')
 const fill=()=>{for(const [i,s] of [by,amount].entries()){
 s.replaceChildren();(h[start.value-1]||[]).forEach((a,j)=>node('option',(i?'المبلغ':'التصنيف')+' • '+(j+1)+' '+String(a??'').slice(0,35),s).value=j)
 s.selectedIndex=i
 }}
 start.oninput=fill;fill()
 const run=node('button','احسب'),out=node('div','')
 run.onclick=()=>{
 out.replaceChildren()
 if(!start.checkValidity()||!start.value||!amount.value||by.value===amount.value)return node('p','اختر صفاً صالحاً وعمودين مختلفين.',out)
 const sums=new Map();let skipped=0
 for(let i=Number(start.value);i<v.length;i++){
 const key=h[i][by.value],n=v[i][amount.value]
 if(!key||!Number.isFinite(n)){skipped++;continue}
 const group=sums.get(key)||[key,0,0];group[1]++;group[2]+=n;sums.set(key,group)
 }
 node('p','صفوف مستبعدة لقيم ناقصة أو غير رقمية: '+skipped+' • عدد المجموعات: '+sums.size,out)
 if(sums.size>1500)return node('p','عدد المجموعات كبير للعرض.',out)
 table([['التصنيف','عدد الصفوف','المجموع'],...sums.values()],out)
 }
}
export function printSheet(ws){
 const r=ws.getDataRange()
 if(area(r)>30000)throw Error('الورقة كبيرة للطباعة التجريبية')
 const p=el('print');p.replaceChildren();node('h2',ws.getSheetName(),p)
 node('p','معاينة محلية • القيم الظاهرة فقط • راجع تنبيهات الاستيراد قبل الاعتماد',p)
 table(r.getDisplayValues(),p);window.print();p.replaceChildren()
}
export async function exportBook(wb){
 const data=wb.save(),out=new Excel.Workbook()
 for(const id of data.sheetOrder){
 const s=data.sheets[id],ws=out.addWorksheet(s.name,{state:s.hidden?'hidden':'visible'})
 if(ws.name!==s.name)throw Error('تغيّر اسم ورقة أثناء التصدير، أُلغي التصدير لحماية الروابط')
 for(const [j,col] of Object.entries(s.columnData||{})){
 const dest=ws.getColumn(+j+1);dest.width=col.w?Math.max(1,(col.w-5)/7):12;dest.hidden=!!col.hd
 }
 for(const [i,row] of Object.entries(s.cellData||{})){
 const rr=ws.getRow(+i+1),rd=s.rowData?.[i];if(rd?.h)rr.height=rd.h*.75;rr.hidden=!!rd?.hd
 for(const [j,c] of Object.entries(row)){
 if(!c)continue
 const to=rr.getCell(+j+1),style=typeof c.s==='string'?data.styles[c.s]:c.s
 if(c.si&&!c.f)throw Error('يوجد نطاق بمعادلات مشتركة غير قابلة للتصدير')
 if(c.f){
 if(/\b(WEBSERVICE|HYPERLINK|RTD|DDE|GETPIVOTDATA|IMAGE)\s*\(|\||\[[^\]]+\][^!]*!/i.test(c.f))throw Error('الملف يحوي معادلة خارجية أو محورية. استخدم تصدير القيم فقط.')
 to.value={formula:c.f.replace(/^=/,'')}
 }else if(c.v!=null)to.value=c.t===3?!!c.v:c.v
 else if(c.p?.body)to.value=c.p.body.dataStream.trimEnd()
 if(style?.n?.pattern)to.numFmt=style.n.pattern
 if(style?.bl)to.font={bold:true}
 if(style?.bg?.rgb)to.fill={type:'pattern',pattern:'solid',fgColor:{argb:'FF'+style.bg.rgb.replace('#','')}}
 }}
 for(const m of s.mergeData||[])ws.mergeCells(m.startRow+1,m.startColumn+1,m.endRow+1,m.endColumn+1)
 }
 out.calcProperties.fullCalcOnLoad=true
 return out
}
export async function download(wb,values,name='Caesar'){
 let out
 if(values){
 out=new Excel.Workbook()
 for(const src of wb.getSheets()){
 const r=src.getDataRange();if(area(r)>250000)throw Error('نطاق التصدير كبير')
 const ws=out.addWorksheet(src.getSheetName())
 ws.addRows(r.getValues().map(row=>row.map(v=>v==null?null:typeof v==='object'?String(v):v)))
 }
 }else out=await exportBook(wb)
 const buf=await out.xlsx.writeBuffer()
 const base=name.replace(/\.[^.\s]+$/,'').replace(/[\\/:*?"<>|\u0000-\u001f]+/g,'_').slice(0,80)||'Caesar'
 const a=document.createElement('a');a.href=URL.createObjectURL(new Blob([buf]));a.download='Caesar-'+base+(values?'-values.xlsx':'-formulas.xlsx');a.click();setTimeout(()=>URL.revokeObjectURL(a.href),30000)
}
export async function store(mode,value){
 const db=await new Promise((ok,no)=>{const r=indexedDB.open('CaesarFinanceLocalV2',1);r.onupgradeneeded=()=>r.result.createObjectStore('history',{autoIncrement:true});r.onsuccess=()=>ok(r.result);r.onerror=()=>no(r.error)})
 return new Promise((ok,no)=>{
 const tx=db.transaction('history','readwrite'),os=tx.objectStore('history')
 if(mode==='save'){os.add(value);const keys=os.getAllKeys();keys.onsuccess=()=>keys.result.slice(0,-8).forEach(k=>os.delete(k))}
 if(mode==='clear')os.clear()
 const q=mode==='list'?os.getAll():os.count()
 tx.oncomplete=()=>{db.close();ok(q.result)};tx.onabort=()=>{db.close();no(tx.error)}
 })
}
