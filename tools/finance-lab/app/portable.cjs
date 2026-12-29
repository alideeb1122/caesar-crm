const fs=require('fs'),path=require('path'),z=require('zlib'),crypto=require('crypto'),Excel=require('exceljs')
// Template and bundle come from this repo (../index.html, app/view.*); run build.cjs first so they match.
const root=path.resolve('..'),desktop=path.join(root,'dist')
fs.mkdirSync(desktop,{recursive:true})
const read=p=>fs.readFileSync(p,'utf8')
const hash=t=>crypto.createHash('sha256').update(t).digest('base64')
const gz=v=>z.gzipSync(Buffer.from(v),{level:9}).toString('base64')
;(async()=>{
const b=require('esbuild').buildSync({entryPoints:['main.js'],bundle:true,minify:true,outfile:'view.js',write:false,metafile:true,define:{'process.env.NODE_ENV':'"production"'},loader:{'.woff2':'dataurl','.ttf':'dataurl'}})
for(const f of b.outputFiles)if(!fs.readFileSync(path.join(root,'app',path.basename(f.path))).equals(f.contents))throw Error('version mismatch • run node build.cjs first')
const list=[...new Set(Object.keys(b.metafile.inputs).filter(k=>k.startsWith('node_modules')).map(x=>x.match(/^node_modules\/(?:@[^/]+\/)?[^/]+/)[0]))]
const notes=list.sort().map(n=>{
const p=JSON.parse(read(n+'/package.json'))
const lic=fs.readdirSync(n).filter(x=>/^(licen[cs]e|notice|copyright)/i.test(x)&&fs.statSync(n+'/'+x).isFile()).map(x=>read(n+'/'+x)).join('\n')
return [p.name,p.version,p.license,typeof p.author==='string'?p.author:p.author?.name,lic|| (p.license==='ISC'?'Copyright Joseph Gentle\nPermission to use, copy, modify, and/or distribute this software for any purpose with or without fee is hereby granted, provided that the above copyright notice and this permission notice appear in all copies.\nTHE SOFTWARE IS PROVIDED "AS IS" AND THE AUTHOR DISCLAIMS ALL WARRANTIES WITH REGARD TO THIS SOFTWARE INCLUDING ALL IMPLIED WARRANTIES OF MERCHANTABILITY AND FITNESS. IN NO EVENT SHALL THE AUTHOR BE LIABLE FOR ANY SPECIAL, DIRECT, INDIRECT, OR CONSEQUENTIAL DAMAGES OR ANY DAMAGES WHATSOEVER RESULTING FROM LOSS OF USE, DATA OR PROFITS, WHETHER IN AN ACTION OF CONTRACT, NEGLIGENCE OR OTHER TORTIOUS ACTION, ARISING OUT OF OR IN CONNECTION WITH THE USE OR PERFORMANCE OF THIS SOFTWARE.':p.license==='MIT'?read('node_modules/exceljs/LICENSE').replace(/^.*Copyright.*$/im,'Copyright Titus Wormer'):read('node_modules/@univerjs/core/LICENSE'))].join('\n')
}).join('\n\n')
const book=new Excel.Workbook(),s=book.addWorksheet('تجربة'),t=book.addWorksheet('الملخص')
s.addRows([['البند','المبلغ'],['المبلغ الأول',100],['المبلغ الثاني',50],['المجموع',{formula:'SUM(B2:B3)',result:150}]])
t.addRows([['البيان','القيمة'],['المجموع المرتبط',{formula:"'تجربة'!B4",result:150}]])
s.getCell('D3').value='غيّر 50 إلى 70، ثم راجع المجموع وورقة الملخص.'
for(const ws of [s,t]){ws.getColumn(1).width=30;ws.getColumn(2).width=22;ws.getColumn(4).width=60;ws.eachRow((row,i)=>{row.height=27;row.eachCell(c=>{c.font={size:14,bold:i===1||i===4,color:{argb:i===1?'FFFFFFFF':'FF172F46'}};c.alignment={horizontal:'center',vertical:'middle'};c.fill={type:'pattern',pattern:'solid',fgColor:{argb:i===1?'FF172F46':c.address==='B3'?'FFFFE4A1':'FFEAF2F9'}}})})}
const payload=gz(JSON.stringify([b.outputFiles[0].text,b.outputFiles[1].text,notes,(await book.xlsx.writeBuffer()).toString('base64'),process.env.FINANCE_GUIDE ? fs.readFileSync(process.env.FINANCE_GUIDE).toString('base64') : '']))
let html=read(path.join(root,'index.html')).replace('<link rel="stylesheet" href="app/view.css">','<style id="vendor"></style>').replace('اختيار ملف من الجهاز</button>','اختيار ملف من الجهاز</button> <button id="sample">جرّب مثالاً جاهزاً</button>').replace('</article>', '<p><a id="guide" download="Caesar-Finance-Guide.pdf">دليل المالية PDF</a>　<a id="credits" download="Licenses.txt">تراخيص المكتبات</a></p></article>').replace('</style><header>', '#start a{color:#17547f;cursor:pointer}#start #sample{background:white;border:1px solid #c9a249}#start{margin-top:5vh}</style><header>')
const code=String.raw+''
const boot="(async()=>{const el=id=>document.getElementById(id),bytes=x=>Uint8Array.from(atob(x),c=>c.charCodeAt(0));try{const [js,css,licenses,sample,guide]=await new Response(new Blob([bytes('"+payload+"')]).stream().pipeThrough(new DecompressionStream('gzip'))).json();el('vendor').textContent=css;el('credits').href=URL.createObjectURL(new Blob([licenses],{type:'text/plain'}));if(!guide)el('guide').remove();else el('guide').href=URL.createObjectURL(new Blob([bytes(guide)],{type:'application/pdf'}));const s=document.createElement('script');s.textContent=js;document.body.append(s);if(!el('file').onchange)throw Error();el('sample').onclick=()=>{const dt=new DataTransfer();dt.items.add(new File([bytes(sample)],'Example.xlsx'));el('file').files=dt.files;el('file').dispatchEvent(new Event('change'))}}catch{el('status').textContent='احفظ الملف على الكمبيوتر وافتحه بإصدار حديث من Chrome أو Edge.'}})()"
html=html.replace("script-src 'self' file:; style-src 'unsafe-inline' 'self' file:","script-src 'sha256-"+hash(boot)+"' 'sha256-"+hash(b.outputFiles[0].text)+"'; style-src 'unsafe-inline'").replace('<script src="app/view.js"></script>',()=>'<script>'+boot+'</script>')
const dest=path.join(desktop,'Caesar-Finance.html')
fs.writeFileSync(dest,html)
console.log(dest,fs.statSync(dest).size)
})()
