export async function references(zip,book,checks){
 const xml=async path=>new DOMParser().parseFromString(await zip.file(path).async("string"),"application/xml")
 const wb=await xml("xl/workbook.xml"),rel=await xml("xl/_rels/workbook.xml.rels")
 const paths=new Map(Array.from(rel.getElementsByTagNameNS('*','Relationship'),e=>[e.getAttribute("Id"),e.getAttribute("Target")]))
 for(const sheet of wb.getElementsByTagNameNS('*','sheet')){
 const path=paths.get(sheet.getAttribute('r:id'))
 const doc=await xml(path.startsWith('/')?path.slice(1):'xl/'+path)
 const cells=new Map(Array.from(doc.getElementsByTagNameNS('*','c'),e=>[e.getAttribute('r'),e]))
 const ws=book.getWorksheet(sheet.getAttribute('name'))
 for(const x of checks.filter(x=>x.sheet==='sheet'+ws.id)){
 const c=cells.get(ws.getCell(x.row+1,x.col+1).address)
 const v=c?.getElementsByTagNameNS('*','v')[0]?.textContent,t=c?.getAttribute('t')
 if(v==null)x.expected=null
 else if(t==='str'||t==='e')x.expected=v
 else if(!t||t==='n')x.expected=v===''?null:Number(v)
 else if(t==='b')x.expected=v==='1'
 x.error=t==='e'
 }
 }
}
