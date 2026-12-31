// crm/workspace.js — FIN-V5-29 Finance workspace inside Caesar CRM (resources/views/finance/workspace). Built by build-crm.cjs.
// Reuses the lab's tested importer (load.js: formats, limits, XLSM/VBA stripping, external-link and unsafe-function refusal),
// its multi-file bookkeeping (files.mjs) and its XLSX export (tools.js). Not the lab page: no local drafts, no live links to
// local files, no VBA preview. The server is the only store; nothing is written to browser storage, so nothing outlives the
// page for the next user of the device. One live editor exists, for the active file; other open files are parked snapshots.
import {createUniver,LocaleType} from '@univerjs/presets'
import {UniverSheetsCorePreset} from '@univerjs/preset-sheets-core'
import arSA from '@univerjs/preset-sheets-core/locales/ar-SA'
import enUS from '@univerjs/preset-sheets-core/locales/en-US'
import '@univerjs/preset-sheets-core/lib/index.css'
import {load} from '../load.js'
import {download} from '../tools.js'
import {LIMIT,mark,clean,neighbour} from '../files.mjs'
import {format,labels,search,recent,step,extension,baseName,SOURCES,blank,compare,status,translate,mb,untitled,visible} from './state.mjs'

const root=document.getElementById('finance-workspace'),settings=document.getElementById('finance-workspace-config')
if(root&&settings)start(JSON.parse(settings.textContent))

function start(cfg){
 const S=cfg.strings||{},lang=cfg.locale==='en'?'en':'ar',t=(k,v)=>format(S[k]??k,v)
 const q=s=>root.querySelector(s)
 const ui={list:q('[data-fw-list]'),open:q('[data-fw-open]'),active:q('[data-fw-active]'),scope:q('[data-fw-scope]'),state:q('[data-fw-state]'),
  alert:q('[data-fw-alert]'),notes:q('[data-fw-notes]'),grid:q('[data-fw-grid]'),empty:q('[data-fw-empty]'),main:q('[data-fw-main]'),
  save:q('[data-fw-save]'),rename:q('[data-fw-rename]'),exp:q('[data-fw-export]'),full:q('[data-fw-fullscreen]'),
  add:q('[data-fw-new]'),imp:q('[data-fw-import]'),input:q('[data-fw-input]'),search:q('[data-fw-search]')}
 const locale=lang==='ar'?LocaleType.AR_SA:LocaleType.EN_US,locales={[LocaleType.AR_SA]:arSA,[LocaleType.EN_US]:enUS}
 const files=cfg.files||[],open=[]
 let api=null,wb=null,current=null,stage=0,uid=0,switching=Promise.resolve(),notice=null
 const clock=iso=>iso?new Date(iso).toLocaleString(lang==='ar'?'ar':'en-GB',{dateStyle:'medium',timeStyle:'short'}):''
 const keyOf=()=>JSON.stringify(wb.save().sheets)
 const name=rec=>rec.wid?labels(files).get(rec.wid)??rec.title:rec.title
 const el=(tag,cls,text)=>{const x=document.createElement(tag);if(cls)x.className=cls;if(text!=null)x.textContent=text;return x}
 const tooLarge=need=>t('too_large_local',{need:need?mb(need,true):'?',size:mb(cfg.maxBytes)})
 // The editor draws to the size of its box; whenever the box changes (full screen in or out, window, banners) it redraws.
 // The live editor is kept as it is, so edits, selection and the active sheet stay.
 let resizing=0
 if(ui.grid&&window.ResizeObserver)new ResizeObserver(()=>{cancelAnimationFrame(resizing);resizing=requestAnimationFrame(()=>window.dispatchEvent(new Event('resize')))}).observe(ui.grid)

 // --- server ---------------------------------------------------------------------------------------------------------
 async function call(method,url,body){
  const init={method,credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'}}
  if(body){
   const form=new FormData();form.append('_token',cfg.csrf);form.append('lang',lang)
   for(const [k,v] of Object.entries(body))if(Array.isArray(v))v.forEach(x=>form.append(k+'[]',x));else if(v!=null)form.append(k,v)
   init.body=form
  }
  let res,data=null
  try{res=await fetch(method==='GET'?url+(url.includes('?')?'&':'?')+'lang='+lang:url,init)}catch{return {status:0,body:{error:'network',message:t('failed')}}}
  try{data=await res.json()}catch{}
  // An ended session is redirected to the sign-in page, which is not JSON.
  if(res.redirected||!data)return {status:res.redirected||res.status===200?401:res.status,body:{error:res.redirected?'signed_out':'failed',message:t(res.redirected?'signed_out':'failed')}}
  return {status:res.status,body:data}
 }
 const upsert=w=>{const i=files.findIndex(f=>f.id===w.id);if(i<0)files.push(w);else files[i]=w;renderList()}

 // --- editor ---------------------------------------------------------------------------------------------------------
 async function build(snapshot,sheet){
  const host=el('div');host.dir='ltr';host.id='fw-stage'+(++stage);host.style.cssText='position:absolute;inset:0;visibility:hidden'
  ui.grid.append(host)
  let next
  try{
   snapshot.locale=locale
   next=createUniver({locale,locales,presets:[UniverSheetsCorePreset({container:host.id})]}).univerAPI
   const book=next.createWorkbook(snapshot),target=sheet&&book.getSheetBySheetId(sheet)
   if(target)book.setActiveSheet(target)
   const engine=next.getFormula();engine.executeCalculation();await engine.onCalculationResultApplied(12000)
   return {next,book,host}
  }catch(e){next?.dispose();host.remove();throw e}
 }
 function park(rec){
  clearTimeout(rec.watch)
  rec.snapshot=structuredClone(wb.save());rec.sheet=wb.getActiveSheet()?.getSheetId()
  mark(rec,JSON.stringify(rec.snapshot.sheets))
 }
 function swap(rec,{next,book,host}){
  if(api)api.dispose()
  for(const child of [...ui.grid.children])if(child!==host&&child!==ui.empty)child.remove()
  api=next;wb=book;current=rec;rec.snapshot=null
  host.style.visibility='visible';if(ui.empty)ui.empty.hidden=true
  if(rec.checks){
   rec.compare=compare(rec.checks,x=>{try{return book.getSheetBySheetId(x.sheet)?.getRange(x.row,x.col).getValue()}catch{return null}})
   rec.checks=null
  }
  if(!rec.dirty)rec.key=keyOf()
  if(cfg.mode==='edit')try{next.addEvent(next.Event.CommandExecuted,e=>{
   if(e.type!==2||rec!==current)return
   clearTimeout(rec.watch)
   rec.watch=setTimeout(()=>{if(rec===current&&mark(rec,keyOf())){later(rec,3000)}render()},1200)
  })}catch{}
  window.dispatchEvent(new Event('resize'))
  if(location.hash==='#test')window.financeWorkspace={wb,api,current:rec,open,files,label:name(rec)}
 }
 // Every editor switch runs one after another; loading and saving of other files go on meanwhile.
 const show=rec=>switching=switching.then(async()=>{
  if(rec===current||rec.state!=='ready'||!open.includes(rec))return
  if(current){park(current);if(current.dirty)save(current)}
  if(notice?.rec&&notice.rec!==rec)notice=null
  rec.hush=null
  try{swap(rec,await build(structuredClone(rec.snapshot),rec.sheet))}
  catch(e){rec.state='error';rec.error=t('failed');if(current&&!api)current=null}
  render()
 }).catch(()=>{})

 // --- saving ---------------------------------------------------------------------------------------------------------
 const later=(rec,ms)=>{clearTimeout(rec.timer);rec.timer=setTimeout(()=>save(rec),ms)}
 function saveNow(){
  if(!current)return
  current.hush=null
  renderAlert()
  return save(current)
 }
 function save(rec){
  if(cfg.mode!=='edit'||rec.state!=='ready'||!rec.wid||['conflict','too_large','signed_out'].includes(rec.save))return Promise.resolve()
  if(rec.inflight){rec.again=true;return rec.inflight}
  clearTimeout(rec.timer)
  if(rec===current)mark(rec,keyOf())
  if(!rec.dirty)return Promise.resolve()
  const snap=rec===current?wb.save():rec.snapshot,sheet=rec===current?wb.getActiveSheet()?.getSheetId():rec.sheet
  const key=JSON.stringify(snap.sheets),json=JSON.stringify(snap)
  rec.need=new Blob([json]).size
  if(rec.need>cfg.maxBytes){rec.save='too_large';render();return Promise.resolve()}
  rec.save='saving';rec.refused=null;render()
  rec.inflight=(async()=>{
   const r=await call('POST',cfg.routes.files+'/'+rec.wid,{revision:String(rec.revision),snapshot:json,sheet})
   if(r.status===200){
    const w=r.body.workbook;rec.revision=w.revision;rec.savedAt=w.updated_at;rec.save='saved';rec.hush=null;upsert(w)
    if(notice?.rec===rec)notice=null
    clean(rec,key)
    if(rec===current&&mark(rec,keyOf()))later(rec,3000)
   }else if(r.status===409){rec.save='conflict'}
   else if(r.status===401){rec.save='signed_out';rec.refused=r.body.message}
   else if(r.status===413){rec.save='too_large'}
   else if(r.status===422||r.status===404){rec.save='failed';rec.refused=r.body.message}
   else{rec.save='failed';later(rec,15000)}
  })().finally(()=>{rec.inflight=null;render();if(rec.again){rec.again=false;save(rec)}})
  return rec.inflight
 }
 async function reload(rec){
  const r=await call('GET',cfg.routes.files+'/'+rec.wid)
  if(r.status!==200)return say(r.body.message||t('failed'),'danger',rec)
  Object.assign(rec,{snapshot:r.body.snapshot,sheet:r.body.workbook.sheet,revision:r.body.workbook.revision,savedAt:r.body.workbook.updated_at,save:'saved',dirty:false})
  upsert(r.body.workbook)
  if(rec===current){current=null;if(api){api.dispose();api=wb=null};await show(rec)}else render()
 }
 async function keepMine(rec){
  const snap=rec===current?wb.save():rec.snapshot
  const r=await call('POST',cfg.routes.files,{title:(rec.title+t('copy_suffix')).slice(0,120),source:'blank',snapshot:JSON.stringify(snap),notes:rec.notes})
  if(r.status!==201)return say(r.body.message||t('failed'),'danger',rec)
  upsert(r.body.workbook)
  const mine=record(r.body.workbook,{state:'ready',save:'saved',snapshot:structuredClone(snap),sheet:rec.sheet})
  open.push(mine)
  await reload(rec)
  await show(mine)
 }

 // --- files ----------------------------------------------------------------------------------------------------------
 const record=(w,extra={})=>({id:++uid,wid:w?.id??null,title:w?.title??'',revision:w?.revision??0,notes:w?.notes??[],macro:!!w?.macro,
  savedAt:w?.updated_at,sheet:w?.sheet??null,state:'loading',save:'saved',dirty:false,key:'',...extra})
 const active=()=>open.filter(r=>r.state!=='error').length
 async function openFile(wid){
  const known=open.find(r=>r.wid===wid)
  if(known)return known.state==='error'?explain(known):show(known)
  if(active()>=LIMIT)return say(t('limit_open',{max:LIMIT}))
  const rec=record(files.find(f=>f.id===wid));open.push(rec);render()
  const r=await call('GET',cfg.routes.files+'/'+wid)
  if(r.status===200){Object.assign(rec,{snapshot:r.body.snapshot,sheet:r.body.workbook.sheet,notes:r.body.workbook.notes,revision:r.body.workbook.revision,state:'ready'});upsert(r.body.workbook);await show(rec)}
  else{rec.state='error';rec.error=r.body.message||t('failed');render()}
 }
 async function create(){
  if(active()>=LIMIT)return say(t('limit_open',{max:LIMIT}))
  const title=untitled(files,t('untitled')),snap=blank(t('sheet'),locale),rec=record(null,{title});open.push(rec);render()
  const r=await call('POST',cfg.routes.files,{title,source:'blank',snapshot:JSON.stringify(snap)})
  if(r.status!==201){rec.state='error';rec.error=r.body.message||t('failed');return render()}
  upsert(r.body.workbook);Object.assign(rec,record(r.body.workbook,{id:rec.id,state:'ready',snapshot:snap}))
  await show(rec)
 }
 // Each chosen file is read here, checked and stored on its own; a failure stays on its own tab and touches no other file.
 // A new choice replaces the page notice and the failed tabs of earlier tries of the same files (never stored, so nothing
 // is lost). XLSM files are imported only after the user has read that their macros will neither run nor be kept.
 async function importFiles(list){
  notice=null
  const names=new Set(list.map(f=>f.name))
  for(const rec of [...open])if(rec.state==='error'&&!rec.wid&&names.has(rec.title))open.splice(open.indexOf(rec),1)
  const macro=list.filter(f=>extension(f.name)==='xlsm')
  if(macro.length&&!confirm(t('macro_confirm',{names:macro.map(f=>f.name).join(lang==='ar'?'، ':', ')})))list=list.filter(f=>!macro.includes(f))
  render()
  let first=null
  for(const file of list){
   if(active()>=LIMIT){say(t('limit_open',{max:LIMIT}));break}
   const rec=record(null,{title:file.name,reading:true});open.push(rec);render()
   try{
    const data=await load(file),json=JSON.stringify(data.snapshot),need=new Blob([json]).size
    if(need>cfg.maxBytes)throw Error(tooLarge(need))
    const ext=extension(file.name)
    const r=await call('POST',cfg.routes.files,{title:file.name.slice(0,120),source:SOURCES.includes(ext)?ext:'xlsx',snapshot:json,
     notes:data.issues.map(x=>translate(x,lang).slice(0,400)).slice(0,60),macro:data.macro?'1':'0'})
    if(r.status===413)throw Error(tooLarge(need))
    if(r.status!==201)throw Error(r.body.message||t('failed'))
    upsert(r.body.workbook)
    Object.assign(rec,record(r.body.workbook,{id:rec.id,state:'ready',snapshot:data.snapshot,checks:data.checks}))
    first??=rec
   }catch(e){rec.state='error';rec.error=translate(e?.message,lang)||t('failed')}
   rec.reading=false;render()
  }
  if(first)await show(first)
 }
 async function close(rec){
  if(rec.state==='loading')return
  if(rec.state==='ready'&&cfg.mode==='edit'){
   if(rec===current)mark(rec,keyOf())
   if(rec.dirty||rec.inflight){await save(rec);await rec.inflight}
   if(rec.dirty&&!confirm(t('confirm_close',{name:name(rec)})))return
  }
  if(rec===current){
   const next=neighbour(open,rec.id)
   if(next){await show(next)}
   else{await switching;if(api)api.dispose();api=wb=current=null;for(const c of [...ui.grid.children])if(c!==ui.empty)c.remove();if(ui.empty)ui.empty.hidden=false}
  }
  if(notice?.rec===rec)notice=null
  clearTimeout(rec.timer);clearTimeout(rec.watch);open.splice(open.indexOf(rec),1);render()
 }
 // Renames the active file, or a file of the list (open or not) by its server ID.
 async function rename(wid=current?.wid){
  const f=files.find(x=>x.id===wid),rec=open.find(r=>r.wid===wid);if(!f)return
  const title=prompt(t('rename_prompt'),f.title);if(title==null||!title.trim()||title.trim()===f.title)return
  const r=await call('POST',cfg.routes.files+'/'+wid+'/rename',{title:title.trim()})
  if(r.status!==200)return say(r.body.message||t('failed'),'danger',rec)
  if(rec)rec.title=r.body.workbook.title
  upsert(r.body.workbook);render()
 }
 async function exportActive(){
  if(!wb||!current)return
  try{await download(wb,current.macro,name(current));if(current.macro)say(t('export_values'),'info',current)}
  catch(e){say(translate(e?.message,lang)||t('export_failed'),'danger',current)}
 }

 // --- view -----------------------------------------------------------------------------------------------------------
 // rec scopes the notice to one file (state.mjs visible); without it the notice is about the page.
 function say(message,kind='danger',rec=null){notice={message,kind,rec};renderAlert()}
 function explain(rec){notice={message:name(rec)+' — '+rec.error,kind:'danger',rec};renderAlert()}
 function tagOf(rec){
  if(rec.reading)return t('reading',{name:rec.title})
  const k=status(rec);return k==='saved'?'':t(k==='loading'?'loading':k)
 }
 function renderList(){
  if(!ui.list)return
  const map=labels(files),shown=search(recent(files),ui.search?.value)
  ui.list.replaceChildren()
  if(!shown.length)ui.list.append(el('li','small text-body-secondary',t(files.length?'no_match':'empty_list')))
  // One compact row per file: type badge, name without its extension, then saved time and sheets; the active file is marked.
  for(const f of shown){
   const on=current?.wid===f.id,li=el('li','fw-item'+(open.some(r=>r.wid===f.id)?' is-open':'')+(on?' is-active':''))
   const b=el('button','fw-item-open'),label=map.get(f.id),ext=extension(f.title),type=SOURCES.includes(ext)?ext:(f.source==='blank'?'':f.source)
   b.type='button';b.setAttribute('aria-label',t('open_label',{name:label}));if(on)b.setAttribute('aria-current','true')
   const text=el('span','fw-item-text'),meta=el('small'),when=el('bdi',null,clock(f.updated_at))
   meta.append(when,' · ',t('sheets',{count:f.sheets}))
   const title=el('strong',null,(type&&baseName(label))||label);title.dir='auto'
   text.append(title,meta)
   b.append(el('span','fw-item-ext'+(type?'':' is-blank'),type?type.toUpperCase():'—'),text)
   b.title=label+'\n'+t('updated',{time:clock(f.updated_at)});b.onclick=()=>openFile(f.id)
   li.append(b)
   if(cfg.mode==='edit'){
    const edit=el('button','fw-item-rename');edit.type='button';edit.setAttribute('aria-label',t('rename_label',{name:label}));edit.title=edit.getAttribute('aria-label')
    const icon=el('i','ti tabler-edit');icon.setAttribute('aria-hidden','true');edit.append(icon);edit.onclick=()=>rename(f.id)
    li.append(edit)
   }
   ui.list.append(li)
  }
 }
 function renderOpen(){
  if(!ui.open)return
  const focused=document.activeElement?.closest?.('.fw-chip')?.dataset.uid
  ui.open.replaceChildren()
  open.forEach((rec,i)=>{
   const chip=el('div','fw-chip is-'+status(rec)+(rec.dirty?' is-dirty':'')),tab=el('button','fw-chip-tab'),shut=el('button','fw-chip-close','×'),label=name(rec)
   chip.dataset.uid=rec.id;chip.setAttribute('role','presentation')
   const selected=rec===current||(!current&&i===0)
   tab.type='button';tab.setAttribute('role','tab');tab.setAttribute('aria-selected',String(rec===current));tab.tabIndex=selected?0:-1;tab.dir='auto'
   tab.append(el('span','fw-chip-name',label));const tag=tagOf(rec);if(tag)tab.append(el('span','fw-chip-tag',tag))
   tab.title=[label,tag,rec.error].filter(Boolean).join('\n')
   tab.onclick=()=>rec.state==='error'?explain(rec):show(rec)
   shut.type='button';shut.tabIndex=-1;shut.setAttribute('aria-label',t('close_label',{name:label}));shut.title=shut.getAttribute('aria-label')
   shut.disabled=rec.state==='loading';shut.onclick=()=>close(rec)
   chip.append(tab,shut);ui.open.append(chip)
   if(focused&&focused===String(rec.id))tab.focus()
  })
 }
 function renderAlert(){
  if(!ui.alert)return
  const rec=current,box=ui.alert;box.replaceChildren()
  const actions=[]
  let message=null
  if(rec?.save==='conflict'){message=t('conflict_help');actions.push([t('reload'),()=>reload(rec)],[t('save_copy'),()=>keepMine(rec)])}
  else if(rec?.save==='too_large')message=tooLarge(rec.need)
  else if(rec?.save==='signed_out')message=rec.refused||t('signed_out')
  else if(rec?.refused){message=rec.refused;actions.push([t('retry'),()=>{rec.refused=null;rec.hush=null;rec.dirty=true;save(rec)}])}
  // Closing a file's banner hides that message for that file only; its tab and status line still say it is not saved.
  if(message&&message===rec.hush){message=null;actions.length=0}
  let info=false
  if(message)actions.push([t('dismiss'),()=>{rec.hush=message;renderAlert()}])
  else if(visible(notice,rec,open)){message=notice.message;info=notice.kind==='info';actions.push([t('dismiss'),()=>{notice=null;renderAlert()}])}
  box.hidden=!message;box.classList.toggle('is-info',info)
  if(!message)return
  box.append(el('p','mb-0',message))
  const row=el('div','fw-alert-actions')
  for(const [text,fn] of actions){const b=el('button','btn btn-sm btn-outline-secondary',text);b.type='button';b.onclick=fn;row.append(b)}
  if(actions.length)box.append(row)
 }
 function renderNotes(){
  if(!ui.notes)return
  const rec=current,lines=[]
  if(rec?.compare?.total)lines.push(t('compare',rec.compare))
  if(rec?.macro)lines.push(t('macro'))
  for(const n of rec?.notes||[])lines.push(n)
  ui.notes.hidden=!lines.length
  if(!lines.length)return
  ui.notes.querySelector('summary').textContent=t('import_notes')+' ('+lines.length+')'
  const list=ui.notes.querySelector('ul');list.replaceChildren(...lines.map(x=>{const li=el('li',null,x);li.dir='auto';return li}))
 }
 function render(){
  renderOpen();renderList();renderAlert();renderNotes()
  const rec=current
  if(ui.active){ui.active.textContent=rec?name(rec):(cfg.copy?.title??t('no_file'));ui.active.dir='auto'}
  if(ui.scope)ui.scope.textContent=rec?t('sheets_of',{name:name(rec)}):''
  if(ui.state)ui.state.textContent=cfg.mode==='view'?(wb?t('read_only'):''):rec?(status(rec)==='saved'?(rec.savedAt?t('saved',{time:clock(rec.savedAt)}):''):tagOf(rec)):''
  for(const b of [ui.save,ui.rename])if(b)b.disabled=!rec||rec.state!=='ready'
  if(ui.exp)ui.exp.disabled=!wb
 }

 // --- fullscreen and keyboard ------------------------------------------------------------------------------------------
 function fullscreen(){
  if(document.fullscreenElement)return document.exitFullscreen()
  if(ui.main.classList.contains('is-expanded')){ui.main.classList.remove('is-expanded');return syncFull()}
  if(ui.main.requestFullscreen)ui.main.requestFullscreen().catch(()=>{ui.main.classList.add('is-expanded');syncFull()})
  else{ui.main.classList.add('is-expanded');syncFull()}
 }
 function syncFull(){
  const on=!!document.fullscreenElement||ui.main.classList.contains('is-expanded')
  if(ui.full){ui.full.setAttribute('aria-pressed',String(on));ui.full.textContent=t(on?'exit_fullscreen':'fullscreen')}
  setTimeout(()=>window.dispatchEvent(new Event('resize')),50)
 }
 document.addEventListener('fullscreenchange',syncFull)
 ui.full&&(ui.full.onclick=fullscreen)
 window.addEventListener('keydown',e=>{
  const mod=e.ctrlKey||e.metaKey
  if(e.key==='Escape'&&ui.main.classList.contains('is-expanded')){ui.main.classList.remove('is-expanded');syncFull();return}
  if(mod&&!e.altKey&&!e.shiftKey&&e.code==='KeyS'){e.preventDefault();saveNow();return}
  if(!(e.ctrlKey&&e.altKey))return
  if(e.code==='KeyF'){e.preventDefault();fullscreen()}
  else if(cfg.mode==='edit'&&(e.code==='PageDown'||e.code==='PageUp')){
   e.preventDefault();const ready=open.filter(r=>r.state==='ready'),i=step(Math.max(ready.indexOf(current),0),ready.length,e.code==='PageDown'?1:-1)
   if(i!=null)show(ready[i])
  }
  else if(cfg.mode==='edit'&&e.code==='KeyN'){e.preventDefault();create()}
  else if(cfg.mode==='edit'&&e.code==='KeyO'){e.preventDefault();ui.input?.click()}
 },true)
 ui.open?.addEventListener('keydown',e=>{
  const tabs=[...ui.open.querySelectorAll('[role="tab"]')],i=tabs.indexOf(document.activeElement)
  if(i<0)return
  const back=(document.dir||document.documentElement.dir)==='rtl'?'ArrowRight':'ArrowLeft',fwd=back==='ArrowRight'?'ArrowLeft':'ArrowRight'
  let j=null
  if(e.key===fwd)j=step(i,tabs.length,1);else if(e.key===back)j=step(i,tabs.length,-1);else if(e.key==='Home')j=0;else if(e.key==='End')j=tabs.length-1
  else if(e.key==='Delete'){e.preventDefault();close(open[i]);return}
  if(j!=null){e.preventDefault();tabs.forEach((x,k)=>x.tabIndex=k===j?0:-1);tabs[j].focus()}
 })
 window.addEventListener('beforeunload',e=>{
  if(current&&wb&&cfg.mode==='edit')mark(current,keyOf())
  if(open.some(r=>r.dirty||r.inflight)){e.preventDefault();e.returnValue=''}
 })
 document.addEventListener('visibilitychange',()=>{if(document.hidden&&current&&cfg.mode==='edit')save(current)})

 // --- start ----------------------------------------------------------------------------------------------------------
 if(cfg.mode==='view'){
  (async()=>{
   const r=await call('GET',cfg.routes.data)
   if(r.status!==200)return say(r.body.message||t('failed'))
   const rec=record({id:null,title:cfg.copy?.title,sheet:null},{state:'ready'})
   open.push(rec)
   try{swap(rec,await build(r.body.snapshot,null))}catch{say(t('failed'))}
   ui.exp&&(ui.exp.onclick=exportActive)
   render()
  })()
  return
 }
 ui.save&&(ui.save.onclick=saveNow)
 ui.rename&&(ui.rename.onclick=()=>rename())
 ui.exp&&(ui.exp.onclick=exportActive)
 ui.add&&(ui.add.onclick=create)
 ui.imp&&(ui.imp.onclick=()=>ui.input.click())
 ui.input&&(ui.input.onchange=()=>{const list=[...ui.input.files];ui.input.value='';if(list.length)importFiles(list)})
 ui.search&&(ui.search.oninput=renderList)
 for(const b of [ui.add,ui.imp])if(b)b.disabled=false
 setInterval(()=>{for(const rec of open)if(rec!==current&&rec.dirty&&!rec.inflight&&rec.save!=='failed')save(rec)},20000)
 render()
}
