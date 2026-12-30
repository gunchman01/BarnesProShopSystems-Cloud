'use strict';
const token=location.hash.slice(1);
history.replaceState(null,'',location.pathname);
const file=document.querySelector('#photo'),preview=document.querySelector('#preview'),status=document.querySelector('#status'),button=document.querySelector('#upload'),form=document.querySelector('#capture');
let photo='',generation=0;
const valid=/^[a-f0-9]{64}$/.test(token);
status.textContent=valid?'Choose or take a photo.':'Open a new capture link from BPS.';
file.disabled=!valid;
file.addEventListener('change',async()=>{
 const key=++generation;photo='';button.disabled=true;preview.hidden=true;
 const f=file.files[0];if(!f)return;
 status.textContent='Preparing photo…';
 let url;
 try{
  if(f.size>20*1024*1024)throw Error('Choose an image smaller than 20 MB.');
  url=URL.createObjectURL(f);const img=new Image();img.src=url;await img.decode();
  if(Math.min(img.width,img.height)<100)throw Error('Photo is too small.');
  const scale=Math.min(1,2200/Math.max(img.width,img.height)),canvas=document.createElement('canvas');
  canvas.width=Math.round(img.width*scale);canvas.height=Math.round(img.height*scale);
  const ctx=canvas.getContext('2d');ctx.fillStyle='white';ctx.fillRect(0,0,canvas.width,canvas.height);ctx.drawImage(img,0,0,canvas.width,canvas.height);
  let result=canvas.toDataURL('image/jpeg',0.91);if(result.length>2795000)result=canvas.toDataURL('image/jpeg',0.76);
  if(result.length>2795000)throw Error('Photo is too large. Crop to the drill sheet and retry.');
  if(key!==generation)return;photo=result.split(',')[1];preview.src=result;preview.hidden=false;button.disabled=!valid;status.textContent='Review the photo, then send it to BPS.';
 }catch(e){if(key===generation)status.textContent=e.message||'Unable to read photo. Use a JPEG image.';}
 finally{if(url)URL.revokeObjectURL(url);}
});
form.addEventListener('submit',async e=>{
 e.preventDefault();if(!valid||!photo||button.disabled)return;
 button.disabled=true;file.disabled=true;status.textContent='Sending photo…';
 try{
  const r=await fetch(location.pathname,{method:'POST',cache:'no-store',headers:{'Content-Type':'application/json'},body:JSON.stringify({token,photo})});
  const d=await r.json();
  if(!r.ok||!d.uploaded)throw Error(d.error==='bad_photo'?'Photo may be too large or invalid.':'This capture link may have expired or already been used.');
  photo='';preview.removeAttribute('src');preview.hidden=true;file.value='';form.hidden=true;status.textContent='Photo received. Return to BPS on the computer to review and extract it.';
 }catch(e){status.textContent=e.message+' If the upload was interrupted, check BPS before creating another link.';file.disabled=false;}
});
