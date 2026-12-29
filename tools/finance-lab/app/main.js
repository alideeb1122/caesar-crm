import ExcelForTest from 'exceljs'
if(location.hash==='#test')window.excelForTest=ExcelForTest
import {manage,stop} from './connect.js'
let procs=[]
import {createUniver,LocaleType} from '@univerjs/presets'
import {UniverSheetsCorePreset} from '@univerjs/preset-sheets-core'
import ar from '@univerjs/preset-sheets-core/locales/ar-SA'
import '@univerjs/preset-sheets-core/lib/index.css'
import {load} from './load.js'
import {el,modal,node,store,summarize,download,printSheet} from './tools.js'
import {LIMIT,stamp,number,label,twin,open,mark,clean,neighbour} from './files.mjs'
// One live Univer instance for the active file only; other open files are parked as snapshots so nothing is shared between them.
let api,wb,meta,current=null,joining=false,busy=false,saving=false,seq=0,stage=0
const files=[]
const test=location.hash==='#test'
const status=t=>el('status').textContent=t,saveState=t=>el('saveState').textContent=t
const reason=e=>/[ء-ي]/.test(e.message)?e.message:'راجع نوع الملف وحجمه وإعدادات المتصفح. لم يتغير الملف الأصلي.'
const handle=fn=>async()=>{try{await fn()}catch(e){modal('تعذّر إكمال العملية');node('p',reason(e));if(test)console.warn(e.name,e.stack?.split('\n')[1])}}
const action=(text,fn)=>node('button',text).onclick=handle(fn)
const keyOf=()=>JSON.stringify(wb.save().sheets)
function lock(on){busy=on;el('pick').disabled=el('open').disabled=on;render()}
async function save(force=false){
 const rec=current
 if(!wb||saving||busy||(!force&&!rec.auto))return
 saving=true
 try{
 const snapshot=wb.save(),key=JSON.stringify(snapshot.sheets)
 if(!force&&key===rec.previous)return
 await store('save',{snapshot,meta,time:Date.now()});rec.previous=key
 if(rec===current)clean(rec,key)
 rec.note='حُفظ محلياً '+new Date().toLocaleTimeString('ar')
 }catch{rec.auto=false;rec.note='فشل الحفظ المحلي • صدّر نسخة قبل الإغلاق'}
 finally{saving=false;render()}
}
setInterval(()=>{save();if(current&&!current.watched&&!busy){mark(current,keyOf());render()}},6000)
async function history(){
 modal('سجل الحفظ المحلي')
 node('p','آخر ٨ نقاط حفظ لكل الملفات معاً في هذا المتصفح. يمكن لمستخدمي نفس ملف المتصفح الوصول إليها، وقد تختفي عند مسح بياناته. صدّر نسخة مستقلة للاحتفاظ بها.')
 if(wb){
 const rec=current
 node('p','الملف الحالي: '+label(rec))
 action(rec.auto?'إيقاف الحفظ التلقائي':'حفظ تلقائي كل ٦ ثوانٍ',async()=>{rec.auto=!rec.auto;if(rec.auto)await save(true);else{rec.note='الحفظ التلقائي متوقف';render()}el('modal').close()})
 action('حفظ الآن',async()=>{await save(true);el('modal').close()})
 }
 const rows=await store('list')
 if(rows.length)action('مسح السجل',async()=>{if(confirm('مسح كل المسودات المحلية؟')){for(const x of files)x.auto=false;await store('clear');el('restore').hidden=true;if(current)current.note='تم مسح السجل';saveState('تم مسح السجل');render();el('modal').close()}})
 for(const item of rows.reverse()){
 node('p',item.meta.name+' • '+new Date(item.time).toLocaleString('ar'))
 action('استعادة',async()=>{el('modal').close();await add([{name:item.meta.name+' • مسودة',read:async()=>({...item.meta,snapshot:item.snapshot,checks:[],restored:true})}])})
 }
}
el('history').onclick=el('restore').onclick=handle(history)
store('count').then(n=>el('restore').hidden=!n).catch(()=>saveState('التخزين المحلي غير متاح'))
el('connect').onclick=handle(()=>manage(wb,meta,procs))
el('group').onclick=handle(()=>summarize(wb.getActiveSheet()))
el('pdf').onclick=handle(()=>printSheet(wb.getActiveSheet()))
el('export').onclick=()=>{
 const rec=current
 modal('تنزيل ملف XLSX جديد • '+label(rec))
 node('p','نسخة تجريبية من الملف الحالي فقط بكل أوراقه، بما فيها المخفية. لا تحفظ الماكرو أو الرسوم أو الجداول المحورية أو كامل التنسيق. راجع الأخطاء أولاً. خيار القيم فقط يزيل المعادلات ويحتفظ بالقيم الخام، وقد تظهر التواريخ كأرقام.')
 action('القيم فقط',()=>download(wb,true,label(rec)))
 if(!meta.macro&&!meta.pivots)action('معادلات • يُعاد حسابها في Excel',async()=>{const key=keyOf();await download(wb,false,label(rec));if(rec===current){clean(rec,key);render()}})
 else node('p','تصدير المعادلات متوقف لهذا الملف لوجود ماكرو أو جداول محورية.')
}
function choose(join){if(!busy){joining=join;el('file').multiple=!join;el('file').click()}}
el('pick').onclick=el('open').onclick=()=>choose(false)
el('join').onclick=()=>choose(true)
function combine(data){
 const snapshot=structuredClone(wb.save()),names=new Set(Object.values(snapshot.sheets).map(s=>s.name.toLowerCase()))
 for(const sheet of Object.values(data.snapshot.sheets)){
 if(names.has(sheet.name.toLowerCase()))throw Error('اسم ورقة مكرر. غيّر الاسم في نسخة المصدر قبل الضم لتفادي كسر المراجع.')
 if(snapshot.sheetOrder.length>=50)throw Error('الحد الأقصى للضم ٥٠ ورقة')
 const old=sheet.id,id='add'+crypto.randomUUID().replaceAll('-','')
 for(const x of data.checks)if(x.sheet===old)x.sheet=id
 sheet.id=id;snapshot.sheetOrder.push(id);snapshot.sheets[id]=sheet
 }
 return {...data,snapshot,plans:[...(meta.plans||[]),...(data.plans||[])],procs:[...procs,...(data.procs||[])],name:meta.name+' + '+data.name,macro:meta.macro||data.macro,pivots:meta.pivots+data.pivots,issues:[...meta.issues,...data.issues,'تم ضم الأوراق محلياً. الفحص للملف المضاف فقط، ولا توجد مزامنة مع الملفات الأصلية.']}
}
el('file').onchange=handle(async()=>{
 const list=[...el('file').files],join=joining;el('file').value='';joining=false;el('file').multiple=true
 if(!list.length||busy)return
 if(saving)throw Error('الحفظ جارٍ، أعد اختيار الملف بعد اكتماله')
 if(join&&wb)return await merge(list[0])
 await add(list.map(file=>({name:file.name,size:file.size,stamp:stamp(file),read:()=>load(file)})))
})
// Opens each selected file as its own entry. A failure stays on its own entry and never touches the other files.
async function add(items){
 if(busy)return
 lock(true)
 const failed=[],seen=[];let target
 try{
 for(const item of items){
 const known=twin(files,item.stamp)
 if(known){target??=known;seen.push(known);continue}
 const rec={id:++seq,name:item.name,size:item.size,stamp:item.stamp,n:number(files,item.name),state:'loading',dirty:false,auto:false,previous:'',note:'الحفظ التلقائي متوقف'}
 files.push(rec);render()
 try{
 if(open(files)>LIMIT)throw Error('الحد الأقصى '+LIMIT+' ملفات مفتوحة معاً. أغلق ملفاً ثم أعد المحاولة.')
 status('جاري قراءة '+label(rec)+' محلياً…')
 rec.data=await item.read();rec.data.name=item.name;rec.state='ready'
 if(!target){target=rec;await show(rec)}
 }catch(e){rec.state='error';rec.error=reason(e);rec.data=null;failed.push(rec);if(target===rec)target=undefined}
 render()
 }
 if(target&&target!==current)await show(target)
 }finally{lock(false);if(!current&&failed.length)status('تعذّر الفتح • لم يتغيّر الملف الأصلي')}
 if(!failed.length&&!seen.length)return
 modal(failed.length?'تعذّر فتح '+(failed.length>1||items.length>1?'بعض الملفات':label(failed[0])):'ملفات مفتوحة مسبقاً')
 for(const rec of failed)node('p',label(rec)+' — '+rec.error)
 for(const rec of seen)node('p',label(rec)+' — مفتوح مسبقاً، انتقلنا إليه دون فتح نسخة ثانية.')
 if(failed.length)node('p','بقية الملفات المفتوحة لم تتأثر. أغلق العنصر الأحمر من علامة × عند الانتهاء.')
}
async function merge(file){
 const rec=current,old=el('status').textContent
 lock(true)
 try{
 status('جاري قراءة الملف محلياً…')
 const data=await load(file);data.name=file.name
 swap(rec,await prepare(combine(data)));rec.dirty=true
 }catch(e){status(old);throw e}
 finally{lock(false)}
}
async function build(snapshot,calc,sheet){
 const host=document.createElement('div')
 host.dir='ltr';host.id='stage'+(++stage);host.style.cssText='position:absolute;inset:0;visibility:hidden'
 el('grid').hidden=false;el('grid').append(host)
 let next
 try{
 snapshot.locale=LocaleType.AR_SA
 next=createUniver({locale:LocaleType.AR_SA,locales:{[LocaleType.AR_SA]:ar},presets:[UniverSheetsCorePreset({container:host.id})]}).univerAPI
 const book=next.createWorkbook(snapshot)
 if(sheet&&book.getSheetBySheetId(sheet))book.setActiveSheet(sheet)
 if(calc){status('جاري إعادة الحساب…');const engine=next.getFormula();engine.executeCalculation();await engine.onCalculationResultApplied(12000)}
 return {next,book,host}
 }catch(e){next?.dispose();host.remove();if(!wb)el('grid').hidden=true;throw e}
}
// First view of a loaded file: recalculate and compare with the values Excel saved.
async function prepare(data){
 const {snapshot,checks,issues,pivots,macro,name,restored}=data
 const ready=await build(snapshot,checks.length||restored)
 try{
 const book=ready.book
 let same=0,errors=0,other=0
 const notes=new Set(issues)
 for(const x of checks){
 const sheet=book.getSheetBySheetId(x.sheet),r=sheet.getRange(x.row,x.col),a=r.getValue(),b=x.expected
 const loc=sheet.getSheetName()+' • '+r.getA1Notation()
 if(x.error||typeof b==='string'&&/^#(REF!|N\/A|VALUE!|DIV\/0!|NAME\?|NUM!|NULL!)/.test(b)){errors++;notes.add(loc+' — خطأ محفوظ بالأصل '+b)}
 else if(b!=null && a!=null && (a===b||typeof a==='number'&&typeof b==='number'&&Math.abs(a-b)<1e-8))same++
 else{other++;if(other<=100)notes.add(loc+' — نتيجة مختلفة أو غير متاحة')}
 }
 ready.info={data:null,same,errors,other,procs:data.procs||[],meta:{name,plans:data.plans||[],issues:[...notes],pivots,macro},
 status:'عدد الأوراق '+snapshot.sheetOrder.length+' • '+(restored?'مسودة مستعادة بدون مقارنة':checks.length?'عند الفتح: '+same+' مطابقة من '+checks.length+' | أخطاء الأصل '+errors+' | للمراجعة '+other:'دون مقارنة معادلات')+(pivots?' | جداول محورية '+pivots:'')+(macro?' | الماكرو معطّل':'')}
 return ready
 }catch(e){ready.next.dispose();ready.host.remove();if(!wb)el('grid').hidden=true;throw e}
}
// Keeps edits, formulas and the active sheet of the file being left.
function park(rec){
 clearTimeout(rec.timer)
 const snapshot=structuredClone(wb.save())
 rec.snapshot=snapshot;rec.sheet=wb.getActiveSheet()?.getSheetId();mark(rec,JSON.stringify(snapshot.sheets))
}
async function show(rec){
 if(rec===current||rec.state!=='ready')return
 if(current)park(current)
 try{swap(rec,rec.data?await prepare(rec.data):await build(structuredClone(rec.snapshot),true,rec.sheet))}
 catch(e){if(rec.data){rec.state='error';rec.error=reason(e);rec.data=null;render()}throw e}
}
function swap(rec,{next,book,host,info}){
 stop();if(api)api.dispose()
 for(const child of [...el('grid').children])if(child!==host)child.remove()
 api=next;wb=book;current=rec;Object.assign(rec,info);meta=rec.meta;procs=rec.procs
 rec.snapshot=null;rec.key=keyOf()
 host.style.visibility='visible'
 try{next.addEvent(next.Event.CommandExecuted,e=>{if(e.type!==2||rec!==current)return;clearTimeout(rec.timer);rec.timer=setTimeout(()=>{if(rec===current&&!busy){mark(rec,keyOf());render()}},1500)});rec.watched=true}catch{rec.watched=false}
 el('start').hidden=true;el('actions').hidden=false
 el('issues').textContent=meta.issues.join('\n');el('details').hidden=!meta.issues.length
 render()
 window.dispatchEvent(new Event('resize'))
 if(test)window.lab={wb,api,same:rec.same,errors:rec.errors,other:rec.other,meta,procs,files,current:rec,label:label(rec)}
}
async function go(rec){
 if(busy||rec===current||rec.state!=='ready')return
 if(saving)throw Error('الحفظ جارٍ، أعد المحاولة بعد لحظة')
 lock(true)
 try{await show(rec)}finally{lock(false)}
}
async function close(rec){
 if(busy||rec.state==='loading')return
 if(saving)throw Error('الحفظ جارٍ، أعد المحاولة بعد لحظة')
 if(rec===current)mark(rec,keyOf())
 if(rec.dirty&&!confirm('«'+label(rec)+'» فيه تعديلات لم تُحفظ محلياً ولم تُصدَّر بالمعادلات. الإغلاق يحذفها من هذه الجلسة، ويبقى الملف الأصلي كما هو. إغلاق دون حفظ؟'))return
 if(rec===current){
 const next=neighbour(files,rec.id)
 if(next){lock(true);try{await show(next)}finally{lock(false)}}
 else{stop();api.dispose();api=wb=meta=current=null;procs=[];el('grid').replaceChildren();el('grid').hidden=true;el('start').hidden=false;el('actions').hidden=true;el('details').hidden=true;status('الملف الأصلي يبقى على جهازك دون تعديل');saveState('');if(test)window.lab=null}
 }
 clearTimeout(rec.timer);files.splice(files.indexOf(rec),1);render()
}
function explain(rec){
 modal('تعذّر فتح '+label(rec))
 node('p',rec.error)
 node('p','لم يتغيّر الملف الأصلي ولا بقية الملفات المفتوحة. أغلق هذا العنصر من علامة ×.')
}
// Compact switcher: one chip per file with its own state; sheet tabs below always belong to the active chip.
function render(){
 const bar=el('files');bar.hidden=!files.length;bar.replaceChildren()
 for(const rec of files){
 const chip=node('span','',bar),name=label(rec),tab=node('button',name,chip)
 chip.className=['file',rec.state,rec===current&&'active',rec.dirty&&'dirty'].filter(Boolean).join(' ')
 tab.className='tab';tab.disabled=busy;if(rec===current)tab.setAttribute('aria-current','true')
 tab.title=[rec.name,rec.size?Math.ceil(rec.size/1024)+' ك.ب':'',rec.state==='error'?rec.error:rec.status||'لم يُعرض بعد • يُقارن عند فتحه',rec.dirty?'تعديلات غير محفوظة':''].filter(Boolean).join('\n')
 tab.onclick=handle(()=>rec.state==='error'?explain(rec):go(rec))
 const tag=rec.state==='loading'?'جارٍ القراءة…':rec.state==='error'?'تعذّر الفتح':rec.dirty?'غير محفوظ':''
 if(tag)node('small',tag,chip)
 const shut=node('button','×',chip);shut.className='shut';shut.title='إغلاق '+name;shut.setAttribute('aria-label',shut.title);shut.disabled=busy||rec.state==='loading';shut.onclick=handle(()=>close(rec))
 }
 if(!current)return
 node('span','الأوراق في الأسفل تخص: '+label(current),bar).className='scope'
 saveState((current.dirty?'تعديلات غير محفوظة • ':'')+current.note)
 if(!busy)status(label(current)+' • '+current.status)
}
window.addEventListener('beforeunload',e=>{if(wb&&!busy)mark(current,keyOf());if(files.some(x=>x.dirty)){e.preventDefault();e.returnValue=''}})
