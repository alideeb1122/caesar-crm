const all=(x,t)=>Array.from(x?.getElementsByTagNameNS('*',t)||[])
const one=(x,t)=>all(x,t)[0],a=(x,k)=>x?.getAttribute(k)
export async function inspectPivots(zip){
 const parse=async n=>new DOMParser().parseFromString(await zip.file(n)?.async('string')||'<a/>','application/xml')
 const book=await parse('xl/workbook.xml'),rels=all(await parse('xl/_rels/workbook.xml.rels'),'Relationship')
 const target=x=>a(rels.find(r=>a(r,'Id')===a(x,'r:id')),'Target')?.split('/').pop()
 const result=[]
 for(const sh of all(book,'sheet')){
 const path=target(sh)
 for(const rel of all(await parse('xl/worksheets/_rels/'+path+'.rels'),'Relationship')){
 if(!a(rel,'Type')?.endsWith('/pivotTable'))continue
 const table=await parse('xl/pivotTables/'+a(rel,'Target').split('/').pop()),root=table.documentElement
 const cache=all(book,'pivotCache').find(x=>a(x,'cacheId')===a(root,'cacheId'))
 if(!cache)continue
 const def=await parse('xl/pivotCache/'+target(cache)),source=one(def,'worksheetSource')
 const fields=all(def,'cacheField').map(e=>a(e,'name')),rows=all(one(table,'rowFields'),'field'),cols=all(one(table,'colFields'),'field'),data=all(table,'dataField')
 const idx=Number(a(rows[0],'x')),loc=one(table,'location')
 if(!source||!a(source,'ref')||!a(source,'sheet')||!a(loc,'ref')||rows.length!==1||cols.some(x=>a(x,'x')!=='-2')||!data.length||data.some(x=>!['sum',null].includes(a(x,'subtotal'))||!['normal',null].includes(a(x,'showDataAs')))||one(table,'pageField')||one(table,'filter')||one(def,'fieldGroup')||all(table,'item').some(x=>['1','true'].includes(a(x,'h')))||a(loc,'firstDataRow')!=='1'||a(loc,'firstDataCol')!=='1')continue
 result.push({sheet:a(sh,'name'),dest:a(loc,'ref'),source:a(source,'sheet'),ref:a(source,'ref'),fields,idx,values:data.map(x=>+a(x,'fld')),grand:a(all(one(table,'rowItems'),'i').at(-1),'t')==='grand'})
 }
 }
 return result
}
export function bounds(ref){
 const parts=ref.toUpperCase().replaceAll('$','').split(':')
 const point=s=>{const m=/^([A-Z]{1,3})([1-9]\d{0,5})$/.exec(s);if(!m)throw Error('حدّد نطاقاً مثل A1:C10')
 return [+m[2]-1,[...m[1]].reduce((n,c)=>26*n+c.charCodeAt(0)-64,0)-1]}
 const [r,c]=point(parts[0]),[i,j]=point(parts.at(-1))
 if(parts.length>2||i<r||j<c||i>=100000||j>=2000||(1+i-r)*(1+j-c)>100000)throw Error('النطاق غير صالح أو أكبر من ١٠٠ ألف خلية')
 return {r,c,h:i-r+1,w:j-c+1}
}
export function sourceGrid(data,name,ref){
 const s=Object.values(data.snapshot.sheets).find(x=>x.name===name)
 if(!s)throw Error('الورقة المطلوبة غير موجودة في هذا المصدر')
 const cached=new Map(data.checks.filter(x=>x.sheet===s.id).map(x=>[x.row+':'+x.col,x]))
 const {r,c,h,w}=bounds(ref)
 let used=false
 const grid=Array.from({length:h},(_,i)=>Array.from({length:w},(_,j)=>{
 const cell=s.cellData[i+r]?.[j+c],x=cached.get((i+r)+':'+(j+c))
 if(cell?.f||x){used=true;if(x?.expected==null||x.error)throw Error('هناك صيغة بلا نتيجة موثوقة في المصدر');return x.expected}
 if(typeof cell?.v==='string'&&/^#(REF!|DIV\/0!|N\/A|NAME\?|VALUE!|NUM!|NULL!)/.test(cell.v))throw Error('خطأ في خلايا المصدر')
 return cell?.v??null
 }))
 if(!grid.some(row=>row.some(v=>v!=null)))throw Error('النطاق فارغ')
 return {grid,used}
}
export function aggregate(plan,grid,labels){
 const [head,...rows]=grid
 const norm=x=>String(x??'').trim().toLowerCase()
 if(head.length!==plan.fields.length||plan.fields.some((x,i)=>norm(x)!==norm(head[i])))throw Error('عناوين الأعمدة أو ترتيبها لا يطابق المصدر الأصلي')
 const totals=plan.values.map(()=>0),groups=new Map()
 for(const row of rows){
 if(row.every(x=>x==null||x===''))continue
 const key=norm(row[plan.idx])
 if(!key)throw Error('صف بلا تصنيف. راجع مصدر الجدول.')
 const sums=groups.get(key)||totals.map(()=>0)
 plan.values.forEach((v,i)=>{const n=row[v]??0;if(!Number.isFinite(n))throw Error('قيمة غير رقمية في عمود الجمع');sums[i]+=n;totals[i]+=n})
 groups.set(key,sums)
 }
 const output=labels.map(label=>{const k=norm(label),v=groups.get(k);if(!v)throw Error('تغيّرت فئات الجدول. استخدم تلخيص الورقة لمعاينتها.');groups.delete(k);return v})
 if(groups.size)throw Error('ظهرت فئات جديدة لا تتسع لها مساحة الجدول')
 if(plan.grand)output.push(totals)
 return output
}
