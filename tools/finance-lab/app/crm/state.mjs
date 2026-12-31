// crm/state.mjs — FIN-V5-29 helpers of the CRM workspace without DOM or editor, testable in Node (crm-test.cjs).
import {number,label} from '../files.mjs'

// ':name' placeholders of the CRM language files; longer keys first so ':sheets' never eats ':sheet'.
export function format(text,vars={}){
 let out=String(text??'')
 for(const key of Object.keys(vars).sort((a,b)=>b.length-a.length))out=out.split(':'+key).join(String(vars[key]))
 return out
}
// Stable labels for files with the same name: numbered in creation order (server ID), so a label never changes when
// another file is renamed, opened or closed, and the list and the open files always show the same label.
export function labels(files){
 const seen=[],map=new Map()
 for(const f of [...files].sort((a,b)=>a.id-b.id)){const rec={name:f.title,n:number(seen,f.title)};seen.push(rec);map.set(f.id,label(rec))}
 return map
}
export function search(files,query){
 const q=String(query??'').trim().toLowerCase()
 return q?files.filter(f=>f.title.toLowerCase().includes(q)):files
}
// Most recently saved first, then newest; the server sends this order and local saves keep it.
export const recent=files=>[...files].sort((a,b)=>b.updated_at.localeCompare(a.updated_at)||b.id-a.id)
// Next index in a list of n, wrapping around; null when the list is empty.
export const step=(i,n,delta)=>n?((i+delta)%n+n)%n:null
export const extension=name=>(/\.([a-z0-9]+)$/i.exec(name||'')?.[1]||'').toLowerCase()
export const SOURCES=['xlsx','xlsm','xls','xlsb','ods','csv','tsv']
export const baseName=name=>String(name||'').replace(/\.[a-z0-9]+$/i,'').trim()
// FIN-V5-FIX-31: megabytes with one decimal as the server words them (FinanceWorkbookSnapshot::megabytes): a limit rounds
// down and a need rounds up, so a refused workbook never reads as fitting.
export const mb=(bytes,up=false)=>((up?Math.ceil:Math.floor)(bytes/104857.6)/10).toFixed(1)
// A default name for a new blank file that none of the files has yet: "base", then "base 2", "base 3"…
export function untitled(files,base){
 const taken=new Set(files.map(f=>String(f.title).trim().toLowerCase()))
 if(!taken.has(base.toLowerCase()))return base
 for(let n=2;;n++)if(!taken.has((base+' '+n).toLowerCase()))return base+' '+n
}
// A message banner belongs to one file (rec) or to the page (no rec). A file's banner shows only while that file is the
// active one, or while its failed tab is still open; it never follows the user to another file.
export const visible=(notice,current,open)=>!!notice&&(!notice.rec||notice.rec===current||notice.rec.state==='error'&&open.includes(notice.rec))

export function blank(sheetName,locale){
 return {id:'crm',name:'crm',appVersion:'0.10.0',locale,styles:{},sheetOrder:['sheet1'],resources:[],sheets:{sheet1:{
  id:'sheet1',name:sheetName,tabColor:'',hidden:0,rowCount:1000,columnCount:26,zoomRatio:1,scrollTop:0,scrollLeft:0,
  freeze:{xSplit:0,ySplit:0,startRow:-1,startColumn:-1},defaultRowHeight:24,defaultColumnWidth:88,
  mergeData:[],cellData:{},rowData:{},columnData:{},showGridlines:1,rightToLeft:0}}}
}

// After the first recalculation of an import: how many formula results match the values the original application saved.
// read(check) returns the recalculated value of that cell.
export function compare(checks,read){
 let same=0,errors=0,other=0
 for(const x of checks){
  const a=read(x),b=x.expected
  if(x.error||typeof b==='string'&&/^#(REF!|N\/A|VALUE!|DIV\/0!|NAME\?|NUM!|NULL!)/.test(b))errors++
  else if(b!=null&&a!=null&&(a===b||typeof a==='number'&&typeof b==='number'&&Math.abs(a-b)<1e-8))same++
  else other++
 }
 return {same,errors,other,total:checks.length}
}

// One open file's state key for its tab and status line.
export function status(rec){
 if(rec.state==='loading')return 'loading'
 if(rec.state==='error')return 'open_failed'
 if(rec.save==='conflict'||rec.save==='too_large'||rec.save==='signed_out')return rec.save
 if(rec.save==='saving')return 'saving'
 if(rec.save==='failed')return 'save_failed'
 return rec.dirty?'unsaved':'saved'
}

// The importer (load.js) explains refusals and limits in Arabic; the English workspace shows them in English.
const DIMENSIONS={'حجم الملف المضغوط':'compressed size','عدد عناصر الملف المضغوط':'number of archive entries','حجم الملف بعد فك الضغط':'uncompressed size',
 'نسبة الضغط':'compression ratio','عدد الأوراق':'number of sheets','عدد الخلايا':'number of cells','مساحة الدمج':'merged area','عدد الخلايا المدمجة':'number of merged cells',
 'عدد الصفوف':'number of rows','عدد الأعمدة':'number of columns'}
const ENGLISH=[
 ['نوع الملف غير مدعوم. الأنواع المدعومة: XLSX وXLSM وCSV وTSV وXLS وXLSB وODS','The file type is not supported. Supported: XLSX, XLSM, CSV, TSV, XLS, XLSB and ODS'],
 ['حجم الملف يتجاوز 10 ميغابايت','The file is larger than 10 MB'],
 ['الملف تالف أو غير مكتمل ولا يمكن قراءته','The file is damaged or incomplete and cannot be read'],
 ['الملف محمي بكلمة مرور أو مشفّر. احفظه دون حماية ثم أعد المحاولة','The file is password-protected or encrypted. Save it without protection and try again'],
 ['الملف يحوي ارتباطات بمصنفات أو مصادر بيانات خارجية، وهي غير مدعومة','The file links to other workbooks or external data sources, which are not supported'],
 ['الملف يحوي محتوى نشطاً غير آمن (ActiveX أو كائنات OLE أو ماكرو Excel 4 أو دوال اتصال)، ولا يمكن فتحه','The file has unsafe active content (ActiveX, OLE objects, Excel 4 macros or connection functions) and cannot be opened'],
 ['مكتبة قراءة الصيغ القديمة غير متوفرة','The reader for older formats is not available'],
 ['الملف لا يحوي أوراق بيانات','The file has no data sheets'],
 ['الملف يحوي ماكرو؛ لم يُشغَّل ولم يُحتفظ به','The file had macros; they did not run and were not kept'],
 ['استيراد تقريبي من صيغة غير XLSX: القيم والصيغ فقط، وقد تختلف التنسيقات وبعض النتائج','Approximate import from a non-XLSX format: values and formulas only; formatting and some results may differ'],
 ['الأسماء المعرّفة لم تُستورد وقد تفشل الصيغ التي تستخدمها','Defined names were not imported; formulas that use them may fail'],
 ['الترميز ليس UTF-8، فقُرئ الملف بترميز Windows-1256','The encoding is not UTF-8, so the file was read as Windows-1256'],
 ['علامة اقتباس غير مغلقة؛ قُرئ ما بعدها كنص واحد','An unclosed quote: the rest was read as one text'],
 ['نصوص أطول من 32767 حرفاً قُصّت','Texts longer than 32767 characters were cut'],
 ['أسماء أوراق غير صالحة أعيدت تسميتها','Invalid sheet names were renamed'],
 ['بعض الخلايا المدمجة المتداخلة لم تُدمج','Some overlapping merged cells were not merged'],
 ['صيغ صفيف استوردت كصيغ عادية','Array formulas were imported as regular formulas'],
 ['الرسوم البيانية لم تُستورد','Charts were not imported'],
 ['أوراق الرسوم البيانية لم تُستورد','Chart sheets were not imported'],
 ['الصور والأشكال لم تُستورد','Images and shapes were not imported'],
 ['التعليقات لم تُستورد','Comments were not imported'],
 ['الجداول المنسّقة استوردت كنطاقات عادية','Formatted tables were imported as plain ranges'],
 ['مقسّمات البيانات والمخططات الزمنية لم تُستورد','Slicers and timelines were not imported'],
 ['عناصر التحكم في النماذج لم تُستورد','Form controls were not imported'],
 ['الكائنات المضمّنة لم تُستورد','Embedded objects were not imported'],
 ['قواعد التحقق من صحة البيانات لم تُستورد','Data validation rules were not imported'],
 ['التنسيق الشرطي لم يُستورد','Conditional formatting was not imported'],
 ['خطوط المؤشرات (Sparklines) لم تُستورد','Sparklines were not imported'],
 ['عوامل التصفية التلقائية لم تُستورد','Auto filters were not imported'],
 ['حماية الأوراق لم تُطبَّق','Sheet protection was not applied'],
 ['جداول "ماذا لو" قد لا تُحسب','What-if data tables may not calculate'],
 ['أسماء أوراق مكررة أعيدت تسميتها','Duplicate sheet names were renamed'],
 ['روابط تشعبية لم تُستورد أهدافها','Hyperlink targets were not imported'],
 ['صيغ مشتركة ناقصة لم تُستورد','Incomplete shared formulas were not imported'],
 ['صيغ بلا نص لم تُستورد','Formulas without text were not imported'],
 ['صيغ GETPIVOTDATA تعتمد على جداول محورية ثابتة','GETPIVOTDATA formulas depend on static pivot tables'],
 ['ملاحظات استيراد أخرى','Other import notes'],
 ['مصدر الجدول المحوري خارجي. عُرضت البيانات المحفوظة فقط دون الاتصال بالمصدر أو تحديثه.','A pivot table source is external. Only the saved data is shown; the source is never contacted or refreshed.'],
 ['تعذّر تحليل تعريف الجدول المحوري','A pivot table definition could not be read'],
 ['تعذّر فحص وحدات الماكرو، بقيت معطلة','The macro modules could not be inspected; they stay disabled'],
 ['راجع نوع الملف وحجمه وإعدادات المتصفح. لم يتغير الملف الأصلي.','Check the file type, its size and the browser settings. The original file is unchanged.'],
 ['تغيّر اسم ورقة أثناء التصدير، أُلغي التصدير لحماية الروابط','A sheet name changed during export, so the export was cancelled to protect links'],
 ['يوجد نطاق بمعادلات مشتركة غير قابلة للتصدير','A range has shared formulas that cannot be exported'],
 ['الملف يحوي معادلة خارجية أو محورية. استخدم تصدير القيم فقط.','The file has an external or pivot formula. Use the values-only download.'],
 ['نطاق التصدير كبير','The export range is too large'],
]
export function translate(text,locale){
 const s=String(text??'')
 if(locale!=='en'||!/[؀-ۿ]/.test(s))return s
 let m=/^الملف يتجاوز حدود التجربة \((.+)\)\. صغّره أو قسّمه ثم أعد المحاولة$/.exec(s)
 if(m)return 'The file exceeds the import limits ('+(DIMENSIONS[m[1]]||m[1])+'). Make it smaller or split it, then try again'
 if((m=/^(\d+) جدول محوري/.exec(s)))return m[1]+' pivot table(s) · they stay as saved values and are not refreshed'
 if((m=/^(\d+) خلية تبدأ بعلامة صيغة/.exec(s)))return m[1]+' cells starting with a formula sign (= + - @) stayed text and did not run'
 for(const [ar,en] of ENGLISH)if(s.startsWith(ar))return en+s.slice(ar.length).replace(/، /g,', ').replace(/ و(\d+) أخرى$/,' and $1 more')
 return s
}
