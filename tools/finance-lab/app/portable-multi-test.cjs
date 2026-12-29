// Portable single-file build: built-in sample plus two synthetic files picked together, switcher labels and switching. Run after portable.cjs: node portable-multi-test.cjs
const {chromium}=require('playwright'),fs=require('fs'),path=require('path'),assert=require('node:assert/strict'),Excel=require('exceljs')
const dir=fs.mkdtempSync(path.join(require('os').tmpdir(),'Finance-')),file=path.join(dir,'Caesar-Finance.html')
fs.copyFileSync('../dist/Caesar-Finance.html',file)
async function run(channel,extra){
const b=await chromium.launch({channel})
try{
const ctx=await b.newContext({offline:true}),p=await ctx.newPage();p.setDefaultTimeout(15000)
p.on('pageerror',e=>console.log(e.message.slice(0,100)))
await p.goto(require('url').pathToFileURL(file).href)
await p.waitForFunction(()=>!!document.querySelector('#sample').onclick)
await p.click('#sample')
await p.waitForFunction(()=>document.querySelector('#status').textContent.includes('مطابقة'))
const x='application/octet-stream'
await p.setInputFiles('#file',[{name:'Example.xlsx',mimeType:x,buffer:extra},{name:'Second.csv',mimeType:x,buffer:Buffer.from('Item,Amount\nA,3')}])
await p.waitForFunction(()=>document.querySelectorAll('#files .tab').length===3&&!document.querySelector('#pick').disabled)
assert.deepEqual(await p.locator('#files .tab').allTextContents(),['Example.xlsx','Example (2).xlsx','Second.csv'])
assert.equal(await p.locator('#files .file.active .tab').textContent(),'Example (2).xlsx')
await p.locator('#files .tab').filter({hasText:/^Example\.xlsx$/}).click()
await p.waitForFunction(()=>document.querySelector('#status').textContent.startsWith('Example.xlsx •')&&!document.querySelector('#pick').disabled)
assert.ok((await p.innerText('#status')).includes('مطابقة'),'sample keeps its own import result')
assert.ok((await p.innerText('#files .scope')).includes('Example.xlsx'))
console.log(channel,'PORTABLE MULTI OK',await p.innerText('#status'))
}finally{await b.close()}}
;(async()=>{
const wb=new Excel.Workbook();wb.addWorksheet('Other').addRows([['Item','Amount'],['A',1],['Total',{formula:'B2*2',result:2}]])
const extra=Buffer.from(await wb.xlsx.writeBuffer())
await Promise.all([run('chrome',extra),run('msedge',extra)])
})().catch(e=>{console.error(e.message.slice(0,150));process.exitCode=1})
