import {CFB} from 'xlsx'
function inflate(bytes,pos){
 if(bytes[pos++]!==1)throw Error()
 const a=[]
 while(pos<bytes.length){
 const h=bytes[pos]|bytes[pos+1]<<8,end=pos+3+(h&4095),start=a.length
 if((h&0x7000)!==0x3000||end>bytes.length||a.length>500000)throw Error()
 pos+=2
 if(!(h&32768)){if(end-pos!==4096)throw Error();a.push(...bytes.slice(pos,end));pos=end;continue}
 while(pos<end){
 const flags=bytes[pos++]
 for(let i=0;i<8&&pos<end;i++){
 if(!(flags&(1<<i)))a.push(bytes[pos++])
 else{
 if(pos+2>end)throw Error()
 const token=bytes[pos]|bytes[pos+1]<<8;pos+=2
 const bits=Math.max(4,Math.ceil(Math.log2(a.length-start))),off=(token>>>(16-bits))+1,len=(token&(65535>>>bits))+3
 if(off>a.length-start||a.length+len>start+4096)throw Error()
 for(let j=0;j<len;j++)a.push(a[a.length-off])
 }
 if(a.length>start+4096)throw Error()
 }
 }
 }
 return Uint8Array.from(a)
}
export function macros(bytes){
 const f=CFB.read(bytes,{type:'array'}),out=[]
 const idx=f.FullPaths.findIndex(s=>/\/VBA\/dir$/i.test(s))
 const dir=inflate(f.FileIndex[idx].content,0)
 const dv=new DataView(dir.buffer),offsets=[]
 for(let i=0;i+10<=dir.length;i++)if(dv.getUint16(i,true)===49&&dv.getUint32(i+2,true)===4)offsets.push(dv.getUint32(i+6,true))
 let total=0
 f.FullPaths.forEach((s,i)=>{
 if(!/\/VBA\/[^/]+$/i.test(s)||/\/(dir|_VBA_PROJECT|__SRP_\d+)$/i.test(s))return
 const b=f.FileIndex[i].content
 if(!b||offsets.length>128||b.length>2e6)throw Error()
 let found=false
 for(const n of new Set(offsets)){
 if(b[n]!==1||b[n+3]!==0)continue
 try{
 const t=new TextDecoder('windows-1252').decode(inflate(b,n))
 if(!/^Attribute VB_Name = /i.test(t))continue
 total+=t.length
 if(total>2e6)throw Error()
 found=true
 for(const x of t.matchAll(/^\s*(?:(?:Private|Public|Static|Friend)\s+)?(Sub|Function)\s+([^\s(]+)\s*(\([^\r\n]*\))?([^\r\n]*)[\r\n]+([\s\S]*?)^\s*End \1\s*$/gim)){
 out.push({name:x[2],body:x[5],simple:/^sub$/i.test(x[1])&&/^\(\s*\)$/.test(x[3]||'()')&&!x[4].trim()})
 }
 break
 }catch{}
 }
 if(!found)out.push({name:'وحدة تعذّر تحليلها',simple:false})
 })
 return out
}
