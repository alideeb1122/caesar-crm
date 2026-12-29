// files.mjs — bookkeeping for several open workbooks: stable labels, identity, unsaved state, next active file. No DOM, testable in Node.
export const LIMIT=8
export const stamp=file=>[file.name,file.size,file.lastModified].join('|')
const same=(a,b)=>a.toLowerCase()===b.toLowerCase()
// Smallest free number among open files with the same name, so labels never shift when another file closes.
export function number(list,name){
 const used=new Set(list.filter(x=>same(x.name,name)).map(x=>x.n))
 let n=1;while(used.has(n))n++;return n
}
export function label(rec){
 if(rec.n<2)return rec.name
 const m=/^(.+?)(\.[^.]+)?$/.exec(rec.name)
 return m[1]+' ('+rec.n+')'+(m[2]||'')
}
// The very same file (name, size, modified time) picked again: switch to it instead of opening a confusing copy.
export const twin=(list,s)=>s?list.find(x=>x.stamp===s&&x.state!=='error'):undefined
export const open=list=>list.filter(x=>x.state!=='error').length
// Unsaved state is sticky: any difference from the last mount or save keeps it until the next save.
export function mark(rec,key){if(key!==rec.key)rec.dirty=true;return rec.dirty}
export function clean(rec,key){rec.key=key;rec.dirty=false}
// After closing, prefer the ready file before it, then the next one.
export function neighbour(list,id){
 const i=list.findIndex(x=>x.id===id),ok=x=>x.id!==id&&x.state==='ready'
 return list.slice(0,Math.max(i,0)).filter(ok).pop()||list.slice(i+1).find(ok)
}
