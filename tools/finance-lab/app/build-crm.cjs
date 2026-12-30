// FIN-V5-29: builds the CRM Finance workspace bundle into public/build/finance-workspace (ignored by Git, refused by CI if
// tracked). Run from this directory after `npm ci --ignore-scripts`: `npm run build:crm`. Same locked dependencies give the
// same bytes; no timestamp is written. Everything is bundled locally: no CDN, no runtime download, fonts inlined.
const esbuild=require('esbuild'),fs=require('node:fs'),path=require('node:path'),crypto=require('node:crypto')
const out=path.resolve(__dirname,'../../../public/build/finance-workspace')
// The release bundle refuses files above 16 MB (tools/deploy/ReleaseBundle.php MAX_FILE_BYTES) and these path characters.
const MAX=16*1024*1024,SAFE=/^[A-Za-z0-9_.@+-]+$/
fs.mkdirSync(out,{recursive:true})
for(const name of fs.readdirSync(out))if(/^(workspace\.(js|css)|manifest\.json)$/.test(name))fs.unlinkSync(path.join(out,name))
esbuild.buildSync({
 absWorkingDir:__dirname,entryPoints:{workspace:'crm/workspace.js'},bundle:true,minify:true,format:'iife',target:'es2020',
 outdir:out,define:{'process.env.NODE_ENV':'"production"'},loader:{'.woff2':'dataurl','.ttf':'dataurl'},legalComments:'eof',logLevel:'warning',
})
const files={}
for(const name of ['workspace.js','workspace.css']){
 const file=path.join(out,name)
 if(!fs.existsSync(file))throw Error('Missing build output '+name)
 const bytes=fs.readFileSync(file)
 if(bytes.length>MAX||!SAFE.test(name))throw Error(name+' does not fit the release bundle rules')
 files[name]={sha256:crypto.createHash('sha256').update(bytes).digest('hex'),bytes:bytes.length}
}
const extra=fs.readdirSync(out).filter(n=>!['workspace.js','workspace.css','manifest.json'].includes(n))
if(extra.length)throw Error('Unexpected build output: '+extra.join(', '))
fs.writeFileSync(path.join(out,'manifest.json'),JSON.stringify({schema:'caesar-finance-workspace.v1',files},null,1)+'\n')
console.log('Built',Object.entries(files).map(([n,f])=>n+' '+f.bytes+' bytes').join(', '))
