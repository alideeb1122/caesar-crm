import {node,modal,el} from './tools.js'
import {load} from './load.js'
import {aggregate,sourceGrid,bounds} from './pivots.js'
let generation=0
const links=new Set()
function state(t){el('sync').textContent=t}
export function stop(){generation++;for(const id of links)clearInterval(id);links.clear();state('')}
function button(label,fn){
 node('button',label).onclick=async e=>{
 const b=e.currentTarget;b.disabled=true
 try{await fn()}catch(err){if(err.name!=='AbortError')node('p',/[ء-ي]/.test(err.message)?err.message:'تعذّرت العملية. راجع الملف والأذونات.')}
 finally{b.disabled=false}
 }}
const typed=v=>v==null?{v:null,f:null}:{v,t:typeof v==='string'?1:typeof v==='number'?2:3,f:null}
function read(range){return JSON.stringify([range.getValues(),range.getFormulas()])}
function attach(book,handle,plan,gen){
 if(gen!==generation)return
 button('قراءة المصدر',async()=>{
 const file=await handle.getFile(),data=await load(file)
 if(gen!==generation)return
 modal('اختيار المصدر • '+file.name)
 node('p','تُقرأ القيم المحفوظة فقط. احفظ المصدر بعد إعادة حسابه. لا يُكتب شيء في الملف الخارجي. يتوقف الربط عند إغلاق الصفحة أو تغيير المصنف.')
 if(data.issues.length)node('p',data.issues.slice(0,6).join('\n'))
 const select=node('select','')
 for(const s of Object.values(data.snapshot.sheets))node('option',s.name,select).value=s.name
 if(plan)select.value=plan.source
 const input=node('input','');input.dir='ltr';input.value=plan?.ref||'A1:D20'
 if(plan){select.disabled=true;input.disabled=true}
 button(plan?'معاينة التحديث':'إنشاء ورقة مرتبطة',async()=>{
 if(gen!==generation)return
 const name=select.value,ref=input.value,{grid,used}=sourceGrid(data,name,ref)
 let dest,range
 if(plan){
 const {r,c,h,w}=bounds(plan.dest)
 dest=book.getSheetByName(plan.sheet)
 if(!dest||w!==plan.values.length+1||h<2)throw Error('تغيرت بنية الجدول')
 range=dest.getRange(r+1,c+1,h-1,w-1)
 const labels=dest.getRange(r+1,c,h-1-Number(plan.grand),1).getValues().flat()
 if(range.getFormulas().flat().some(Boolean))throw Error('لن نستبدل معادلات موجودة')
 const sums=aggregate(plan,grid,labels)
 modal('مراجعة التحديث • '+plan.dest)
 node('p','تحديث خلايا الجمع فقط. لا يتم إصلاح GETPIVOTDATA تلقائياً.'+(used?' يشمل المصدر قيماً محسوبة محفوظة.':''))
 const old=range.getValues(),finger=read(dest.getRange(plan.dest))
 const table=node('table','')
 sums.forEach((row,i)=>{const tr=node('tr','',table);node('td',labels[i]??'الإجمالي',tr);row.forEach((v,j)=>{node('td',String(old[i][j])+' → '+v,tr).dir='ltr'})})
 button('تطبيق التحديث',()=>{
 if(gen!==generation||finger!==read(dest.getRange(plan.dest)))throw Error('تغيّر الجدول. أعد المعاينة.')
 range.setValues(sums.map(row=>row.map(typed)))
 el('modal').close();state('تم تحديث '+plan.dest+' من المصدر يدوياً')
 })
 return
 }
 const {w,h}=bounds(ref)
 if(w>200||h>5000||w*h>20000)throw Error('حد الربط ٢٠ ألف خلية و٢٠٠ عمود و٥٠٠٠ صف')
 if(!confirm('سيتم نسخ النطاق في ورقة مستقلة بدءاً من A1. '+(handle.live?'تتحدث الورقة عند حفظ الملف الخارجي ما دامت الصفحة مفتوحة.':'هذه قراءة واحدة فقط.')+' هل تريد المتابعة؟'))return
 let n=1;while(book.getSheetByName('Source'+n))n++
 dest=book.insertSheet('Source'+n)
 if(dest.getMaxRows()<h)dest.insertRowsAfter(dest.getMaxRows()-1,h-dest.getMaxRows())
 if(dest.getMaxColumns()<w)dest.insertColumnsAfter(dest.getMaxColumns()-1,w-dest.getMaxColumns())
 range=dest.getRange(0,0,h,w)
 range.setValues(grid.map(row=>row.map(typed)))
 el('modal').close()
 state(dest.getSheetName()+(handle.live?' • الربط نشط':' • نسخة ثابتة'))
 if(!handle.live)return
 let last=file.lastModified,prior=read(range),running=false
 const timer=setInterval(async()=>{
 if(running||gen!==generation)return
 running=true
 try{
 const next=await handle.getFile()
 if(next.lastModified===last)return
 const src=await load(next),fresh=sourceGrid(src,name,ref)
 if(gen!==generation)return
 if(read(range)!==prior||!book.getSheetBySheetId(dest.getSheetId()))throw Error()
 range.setValues(fresh.grid.map(row=>row.map(typed)))
 prior=read(range);last=next.lastModified;state(dest.getSheetName()+' • تحديث '+new Date().toLocaleTimeString('ar'))
 }catch{clearInterval(timer);links.delete(timer);if(gen===generation)state('توقف الربط • راجع المصدر والتعديلات المحلية')}
 finally{running=false}
 },5000);links.add(timer)
 })
 })
}
function choose(book,plan){
 const gen=generation
 modal(plan?'تحديث جدول محوري':'ربط نطاق من ملف مستقل')
 node('p',plan?'المطلوب ورقة '+plan.source+' • '+plan.ref+' بنفس ترتيب الأعمدة. اختَر المصدر الموافق.':'تُضاف ورقة Source1 أو بالرقم التالي. يمكنك استعمالها في معادلة مثل ‎=Source1!A1‎. الربط باتجاه واحد كل ٥ ثوانٍ ويتطلب إذن القراءة.')
 if(!plan&&window.showOpenFilePicker)button('اختيار ملف للربط الحي',async()=>{
 const [file]=await window.showOpenFilePicker({multiple:false})
 modal(file.name);attach(book,{getFile:()=>file.getFile(),live:true},null,gen)
 })
 node('p',plan?'ملف المصدر':'أو استيراد نطاق مرة واحدة')
 const field=node('input','');field.type='file';field.accept='.xlsx,.xlsm,.xls,.xlsb,.csv,.tsv,.ods'
 attach(book,{getFile:()=>{if(!field.files[0])throw Error('اختر ملفاً أولاً');return field.files[0]}},plan,gen)
}
export function instruction(item){
 if(!item.simple)return
 const lines=item.body.split(/\r?\n/).map(x=>x.trim()).filter(x=>x&&!x.startsWith("'"))
 if(lines.length!==1)return
 const m=/^Range\("([A-Z]{1,3}[1-9]\d{0,4})"\)\.Value\s*=\s*(?:"([^"]{0,200})"|(-?\d{1,12}(?:\.\d{1,6})?))$/i.exec(lines[0])
 if(m)return {ref:m[1],v:m[2]??Number(m[3])}
}
export function manage(book,meta,procs){
 modal('الربط والتوافق')
 button('ربط ملف مستقل',()=>choose(book))
 if(links.size)button('إيقاف الربط ('+links.size+')',()=>{stop();el('modal').close();state('تم فصل المصادر • بقيت آخر القيم')})
 if(meta.pivots){
 node('p','الجداول المحورية • تحديث يدوي من ملف مطابق، جمع حسب تصنيف واحد. أي جدول بلا زر يبقى ثابتاً.')
 for(const p of meta.plans||[])button(p.sheet+' • '+p.dest,()=>choose(book,p))
 }
 if(meta.macro){
 node('p','معاينة إجراءات VBA فقط. لا يعمل كود الملف. يمكن تطبيق تعيين قيمة ثابتة لخلية واحدة بعد مراجعتك.')
 if(!procs.length)node('p','لا توجد إجراءات قابلة للعرض. أعد فتح الأصل إذا كانت هذه مسودة.')
 for(const proc of procs.slice(0,50)){
 const op=instruction(proc)
 node('p',proc.name+' • '+(op?'تعيين قيمة':proc.body?.trim()===''?'فارغ':'غير مدعوم'))
 if(op)button('معاينة '+op.ref,()=>{
 const s=book.getActiveSheet(),range=s.getRange(op.ref)
 if(confirm('تغيير '+s.getSheetName()+'!'+op.ref+' إلى '+JSON.stringify(op.v)+' واستبدال محتواها؟'))range.setValues([[typed(op.v)]])
 })
 }
 }
 node('p','يعرض الفحص مقارنة عند الاستيراد فقط. الملفات المحمية أو المعقدة قد تحتاج مراجعة في التطبيق الأصلي.')
}
