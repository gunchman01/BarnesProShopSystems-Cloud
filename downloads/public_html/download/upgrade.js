const ticket=location.hash.slice(1)
history.replaceState(null,'',location.pathname)
if(/^\d+\.manual\.\d+\.[a-f0-9]{24}\.[a-f0-9]{64}$/.test(ticket)){
 document.querySelector('input[name=ticket]').value=ticket
 document.querySelectorAll('button').forEach(b=>b.disabled=false)
 document.querySelector('[role=status]').textContent='This private download link expires 24 hours after issue. No activation key is needed.'
}
