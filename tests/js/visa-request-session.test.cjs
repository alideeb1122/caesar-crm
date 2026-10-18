const {test}=require('node:test');
const assert=require('node:assert/strict');
const {readFileSync}=require('node:fs');
const {join}=require('node:path');
const {runInNewContext}=require('node:vm');

for (const scenario of [401,419,'idle','absolute']) for (const preserveDraft of [false,true]) {
 test(`session expiry ${scenario}: ${preserveDraft?'draft handler keeps page':'normal pages still redirect'}`, async()=>{
  const warning={hidden:true,dataset:{statusUrl:'/staff/session-status',activityUrl:'/staff/activity',loginUrl:'/login?lang=ar'}};
  const button=new EventTarget();
  const feedback={textContent:''};
  const document=new EventTarget();
  document.getElementById=id=>({'idle-warning':warning,'stay-active':button,'session-feedback':feedback})[id];
  const redirects=[];
  let expiryEvents=0;
  document.addEventListener('workspace:session-expired',event=>{
   expiryEvents++;
   if(preserveDraft)event.preventDefault();
  });
  runInNewContext(readFileSync(join(__dirname,'../../public/js/owner-session.js'),'utf8'),{
   document,Event,window:{setInterval(){},location:{assign:url=>redirects.push(url)}},
   fetch:async()=>({status:typeof scenario==='number'?scenario:200,ok:typeof scenario!=='number',json:async()=>({
    idle_seconds:scenario==='idle'?0:1000,absolute_seconds:scenario==='absolute'?0:5000,warning:false,
   })}),
  });
  await new Promise(resolve=>setImmediate(resolve));
  assert.equal(expiryEvents,1);
  assert.equal(warning.hidden,false);
  assert.deepEqual(redirects,preserveDraft?[]:['/login?lang=ar']);
  assert.equal(button.disabled,false);
 });
}
