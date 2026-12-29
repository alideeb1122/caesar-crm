// Node-only checks for files.mjs with synthetic records. Run: node files-test.cjs
const assert=require('node:assert/strict')
;(async()=>{
 const {LIMIT,stamp,number,label,twin,open,mark,clean,neighbour}=await import('./files.mjs')
 const list=[]
 const add=(name,extra={})=>{const rec={id:list.length+1,name,n:number(list,name),state:'ready',dirty:false,...extra};list.push(rec);return rec}
 const a=add('Budget.xlsx'),b=add('budget.xlsx'),c=add('Costs.csv'),d=add('Budget.xlsx')
 assert.deepEqual(list.map(label),['Budget.xlsx','budget (2).xlsx','Costs.csv','Budget (3).xlsx'])
 assert.equal(label({name:'ملف بدون امتداد',n:2}),'ملف بدون امتداد (2)')
 assert.equal(label({name:'.csv',n:2}),'.csv (2)')
 list.splice(list.indexOf(b),1)
 assert.equal(label(d),'Budget (3).xlsx','labels stay stable after another duplicate closes')
 assert.equal(number(list,'BUDGET.xlsx'),2,'freed number is reused')
 console.log('LABELS OK')
 const s=stamp({name:'Budget.xlsx',size:1200,lastModified:5})
 assert.equal(s,'Budget.xlsx|1200|5')
 a.stamp=s
 assert.equal(twin(list,s),a)
 assert.equal(twin(list,stamp({name:'Budget.xlsx',size:1200,lastModified:6})),undefined,'same name, other file is not a twin')
 assert.equal(twin(list,undefined),undefined,'restored drafts have no stamp')
 a.state='error';assert.equal(twin(list,s),undefined,'failed entries never capture a new pick');a.state='ready'
 console.log('IDENTITY OK')
 const rec={key:'k0',dirty:false}
 assert.equal(mark(rec,'k0'),false)
 assert.equal(mark(rec,'k1'),true)
 assert.equal(mark(rec,'k0'),true,'unsaved stays until saved, even if values return')
 clean(rec,'k2');assert.equal(rec.dirty,false);assert.equal(mark(rec,'k2'),false)
 console.log('UNSAVED STATE OK')
 const e=add('Broken.xlsx',{state:'error'}),f=add('Last.xlsx')
 assert.equal(neighbour(list,c.id),a,'prefers the file before')
 assert.equal(neighbour(list,a.id),c,'falls back to the next file')
 assert.equal(neighbour(list,f.id),d,'skips error entries')
 assert.equal(neighbour([e,f],f.id),undefined)
 assert.equal(open(list),list.length-1)
 assert.ok(LIMIT>=2)
 console.log('NEXT ACTIVE OK')
})().catch(e=>{console.error(e.message);process.exitCode=1})
