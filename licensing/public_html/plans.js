for(const select of document.querySelectorAll('select[name=package_name]')){
 const f=select.form,fields=f.elements,cycle=fields.cycle,out=f.querySelector('output')
 function update(){
  const founding=cycle.value==='founding',trial=cycle.value==='trial'
  if(founding) select.value='complete'
  const item=select.selectedOptions[0],bits=item.dataset.modules
  ;['pos','inventory','marketing'].forEach((name,i)=>{
   fields[name].disabled=!!bits
   if(bits)fields[name].checked=bits[i]==='1'
  })
  if(fields.confirm_founder){
   fields.confirm_founder.closest('label').hidden=!founding
   fields.confirm_founder.required=founding
   if(!founding)fields.confirm_founder.checked=false
  }
  fields.expires.disabled=trial
  fields.expires.required=!trial&&cycle.value!=='manual'
  const price=item.dataset[cycle.value]
  out.textContent=trial?'Free trial through '+out.dataset.end+' UTC. Saving again keeps this end date.':
   founding?'Complete · $39.99/month · Enter the last paid day.':
   cycle.value==='manual'?'Manual access · Leave the date blank for no expiration.':
   price?'$'+price+(cycle.value==='annual'?'/year':'/month')+' · Enter the last paid day.':'Choose a standard package for paid access.'
 }
 select.onchange=cycle.onchange=update
 update()
}

// The owner portal redirects to ?fresh=... after a POST. Remember only layout
// and routing identifiers in this tab, never credentials or user-entered text.
;(()=>{
 const key='bps.portal.position.v1'
 const op=f=>f.querySelector('input[type=hidden][name=op]')?.value
 const shop=f=>f.querySelector('input[type=hidden][name=id]')?.value
 const device=f=>f.querySelector('input[type=hidden][name=device]')?.value
 const sectionKey=d=>{
  const label=d.querySelector('summary')?.textContent.trim().split(/ ·| \(/)[0]
  return [label,d.closest('section')?.querySelector('input[name=id]')?.value||''].join('/')
 }
 const sections=Array.from(document.querySelectorAll('details'))
 let prior
 try{
  const raw=sessionStorage.getItem(key)
  sessionStorage.removeItem(key)
  if(raw)prior=JSON.parse(raw)
 }catch{}
 if(document.querySelector('.login'))return
 // Enhance the active shop list only. Without JS all controls remain accessible.
 const cards=new Map()
 for(const section of document.querySelectorAll('main > section[id^="shop-"]')){
  const header=section.querySelector(':scope > header')
  const name=header?.querySelector('h2')
  if(!name)continue
  const panel=document.createElement('div')
  panel.id=section.id+'-settings'
  while(header.nextSibling)panel.append(header.nextSibling)
  section.append(panel)
  const toggle=document.createElement('button')
  toggle.type='button'
  toggle.className='quiet'
  toggle.setAttribute('aria-controls',panel.id)
  header.append(toggle)
  const summary=panel.querySelector('.shop-summary')
  const refresh=summary?.querySelector('button')
  async function loadSummary(){
   if(!refresh||refresh.disabled)return
   const status=summary.querySelector('[role=status]')
   refresh.disabled=true
   status.setAttribute('aria-busy','true')
   if(!status.children.length)status.textContent='Checking shop data…'
   try{
    const body=new URLSearchParams({shop:summary.dataset.shop,csrf:section.querySelector('input[name=csrf]').value})
    const response=await fetch('./index.php?summary=1',{method:'POST',body,cache:'no-store',redirect:'error',signal:AbortSignal.timeout(20000)})
    if(response.status===403){status.textContent='Refresh the page and sign in again.';return}
    if(!response.ok)throw Error()
    const html=await response.text()
    if(!html.includes('shop-times'))throw Error()
    status.innerHTML=html
   }catch{
    status.textContent='Summary unavailable. Refresh to retry.'
   }finally{
    status.removeAttribute('aria-busy')
    refresh.disabled=false
   }
  }
  refresh?.addEventListener('click',loadSummary)
  const setOpen=open=>{
   if(open&&panel.hidden)loadSummary()
   panel.hidden=!open
   toggle.textContent=open?'▾ Collapse':'▸ Expand'
   toggle.setAttribute('aria-expanded',String(open))
   toggle.setAttribute('aria-label',(open?'Collapse ':'Expand ')+name.textContent)
  }
  cards.set(section.id,{section,setOpen,panel})
  setOpen(false)
  header.addEventListener('click',()=>setOpen(panel.hidden))
 }
 if(cards.size){
  const bar=document.createElement('header')
  const title=document.createElement('h2')
  title.textContent='Shops ('+cards.size+')'
  bar.append(title)
  for(const open of [false,true]){
   const button=document.createElement('button')
   button.type='button'
   button.className='quiet'
   button.textContent=open?'Expand all':'Collapse all'
   button.onclick=()=>cards.forEach(card=>card.setOpen(open))
   bar.append(button)
  }
  cards.values().next().value.section.before(bar)
  const reveal=hash=>{
   const card=cards.get(hash.slice(1))
   if(card){card.setOpen(true);card.section.scrollIntoView({block:'start'})}
  }
  for(const link of document.querySelectorAll('.alerts a[href^="#shop-"]')){
   link.addEventListener('click',event=>{
    if(!event.ctrlKey&&!event.metaKey&&!event.shiftKey&&!event.altKey)reveal(link.hash)
   })
  }
  window.addEventListener('hashchange',()=>reveal(location.hash))
  reveal(location.hash)
 }
 document.addEventListener('submit',event=>{
  const f=event.target
  if(event.defaultPrevented||!op(f)||op(f)==='logout')return
  const anchor=event.submitter||f.querySelector('button')||f
  const data={op:op(f),shop:shop(f),device:device(f),time:Date.now(),
   expanded:[...cards.keys()].filter(id=>!cards.get(id).panel.hidden),
   y:scrollY,offset:anchor.getBoundingClientRect().top,
   open:sections.filter(d=>d.open).map(sectionKey)}
  try{sessionStorage.setItem(key,JSON.stringify(data))}catch{}
 })
 if(!prior||Date.now()-prior.time>120000||!new URLSearchParams(location.search).has('fresh')||
    !Array.isArray(prior.open))return
 if(Array.isArray(prior.expanded))for(const id of prior.expanded)cards.get(id)?.setOpen(true)
 cards.get('shop-'+prior.shop)?.setOpen(true)
 const notices=Array.from(document.querySelectorAll('main > aside:not(.alerts)'))
 if(!notices.length)return
 for(const d of sections)if(prior.open.includes(sectionKey(d)))d.open=true
 const forms=Array.from(document.forms).filter(f=>shop(f)===prior.shop)
 const form=forms.find(f=>op(f)===prior.op&&device(f)===prior.device)
 const shopSection=document.getElementById('shop-'+prior.shop)
 const archived=forms.find(f=>op(f)==='restoreShop')?.closest('section')
 const archiveList=sections.find(d=>sectionKey(d)==='Archived shops/')
 // Actions such as preparing a database or revoking a device replace the form.
 const destination=form?.closest('article')||form||
  (prior.op==='revoke'?shopSection?.querySelector('form input[value=issue]')?.closest('details'):null)||
  (['provision','enableCloud','pauseCloud'].includes(prior.op)?shopSection?.querySelector('details'):null)||
  shopSection||archived||archiveList
 if(!destination){scrollTo(0,prior.y);return}
 for(let node=destination;node;node=node.parentElement)if(node.tagName==='DETAILS')node.open=true
 const anchor=form?.querySelector('button')||destination
 const before=prior.offset>innerHeight/2&&destination.getBoundingClientRect().height<innerHeight/3
 const block=document.createElement('div')
 block.setAttribute('role','status')
 block.append(...notices)
 if(before)destination.before(block)
 else destination.after(block)
 const align=()=>{
  const target=form?prior.offset:Math.min(prior.offset,100)
  scrollBy(0,anchor.getBoundingClientRect().top-target)
  const rect=block.getBoundingClientRect()
  if(rect.top<0||rect.bottom>innerHeight)block.scrollIntoView({block:'nearest'})
 }
 align()
})()
