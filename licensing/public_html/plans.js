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
