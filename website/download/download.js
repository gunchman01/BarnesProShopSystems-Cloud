const nav=document.querySelector('#nav'),toggle=document.querySelector('#toggle')
function menu(open){
 nav.classList.toggle('open',open)
 toggle.setAttribute('aria-expanded',String(open))
}
toggle.onclick=()=>menu(!nav.classList.contains('open'))
nav.onclick=()=>menu(false)
document.addEventListener('keydown',e=>{if(e.key==='Escape')menu(false)})
const email=window.BARNES_EMAIL
if(typeof email==='string'&&/^[^\s?&]+@[^\s?&]+$/.test(email)){
 document.querySelector('.support').href='mailto:'+email+'?subject=Barnes%20download%20help'
}
async function check(){
 const response=await fetch('https://updates.barnesproshopsystems.com/download/?availability=1',{credentials:'omit',cache:'no-store',redirect:'error',signal:AbortSignal.timeout(8000)})
 if(!response.ok)return
 const data=await response.json()
 for(const id of ['windows','apple','intel']){
  const item=data.platforms[id]
  if(!item||typeof item.available!=='boolean'||!Number.isSafeInteger(item.bytes))continue
  const card=document.getElementById(id)
  const link=card.querySelector('a')
  card.querySelector('.release').textContent='v'+item.version+' · '+(id==='windows'?'EXE':'DMG')+' · '+(item.available?Math.round(item.bytes/1e6)+' MB':'Unavailable')
  if(!item.available){
   link.href=document.querySelector('.support').href
   link.removeAttribute('aria-label')
   link.textContent='Ask about availability'
  }
 }
 if(data.notes){
  document.querySelector('.note strong').textContent='New in v'+data.version
  document.querySelector('.note p').textContent=data.notes
 }
}
check().catch(()=>{})
