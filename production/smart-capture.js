'use strict';
const token=location.hash.slice(1);
history.replaceState(null,'',location.pathname);
const el=id=>document.querySelector('#'+id);
const file=el('photo'),nativeFile=el('camera-file'),preview=el('preview'),status=el('status'),button=el('upload'),form=el('capture');
const take=el('take'),choose=el('choose'),native=el('native'),panel=el('camera-panel'),video=el('camera'),snap=el('snap'),cancel=el('cancel');
let photo='',generation=0,stream=null,opening=false,sending=false;
const valid=/^[a-f0-9]{64}$/.test(token);
status.textContent=valid?'Take a photo or upload an existing one.':'Open a new capture link from BPS.';
take.disabled=choose.disabled=file.disabled=nativeFile.disabled=!valid;

function stopCamera(){
 if(stream){for(const track of stream.getTracks())track.stop();stream=null;}
 video.srcObject=null;panel.hidden=true;snap.disabled=true;opening=false;
}
function resetPhoto(){
 photo='';button.disabled=true;preview.hidden=true;preview.removeAttribute('src');
}
function cameraError(){
 native.hidden=false;
 status.textContent="Live camera unavailable. Allow camera access in your browser, try your phone's camera picker, or take a picture in the Camera app and upload it.";
}
function jpeg(source,width,height){
 if(Math.min(width,height)<100)throw Error('Photo is too small.');
 const scale=Math.min(1,2200/Math.max(width,height)),canvas=document.createElement('canvas');
 canvas.width=Math.round(width*scale);canvas.height=Math.round(height*scale);
 const ctx=canvas.getContext('2d');ctx.fillStyle='white';ctx.fillRect(0,0,canvas.width,canvas.height);ctx.drawImage(source,0,0,canvas.width,canvas.height);
 let result=canvas.toDataURL('image/jpeg',0.91);if(result.length>2795000)result=canvas.toDataURL('image/jpeg',0.76);
 if(result.length>2795000)throw Error('Photo is too large. Crop to the drill sheet and retry.');
 return result;
}
function showPhoto(result){
 photo=result.split(',')[1];preview.src=result;preview.hidden=false;button.disabled=!valid;
 status.textContent='Review the photo, then send it to BPS.';
}
take.addEventListener('click',async()=>{
 if(!valid||sending||opening)return;
 const key=++generation;stopCamera();resetPhoto();
 if(!navigator.mediaDevices?.getUserMedia){native.hidden=false;cameraError();nativeFile.click();return;}
 opening=true;panel.hidden=false;status.textContent='Allow camera access when prompted…';
 let candidate;
 try{
  candidate=await navigator.mediaDevices.getUserMedia({audio:false,video:{facingMode:{ideal:'environment'},width:{ideal:1920},height:{ideal:1080}}});
  if(key!==generation){for(const track of candidate.getTracks())track.stop();return;}
  stream=candidate;video.srcObject=stream;await video.play();
  if(key!==generation)return;
  opening=false;snap.disabled=video.videoWidth<100||video.videoHeight<100;
  status.textContent='Fit the entire drill sheet inside the camera preview.';
 }catch(e){
  if(key!==generation)return;
  stopCamera();cameraError();
 }
});
video.addEventListener('loadedmetadata',()=>{if(stream&&!sending)snap.disabled=video.videoWidth<100||video.videoHeight<100;});
snap.addEventListener('click',()=>{
 if(!valid||!stream||sending||snap.disabled)return;
 try{const result=jpeg(video,video.videoWidth,video.videoHeight);++generation;stopCamera();showPhoto(result);}
 catch(e){status.textContent=e.message||'Unable to capture photo.';}
});
cancel.addEventListener('click',()=>{++generation;stopCamera();status.textContent='Take a photo or upload an existing one.';});
choose.addEventListener('click',()=>{if(!valid||sending)return;++generation;stopCamera();file.click();});
native.addEventListener('click',()=>{if(!valid||sending)return;++generation;stopCamera();nativeFile.click();});
async function loadFile(input){
 if(!valid||sending)return;
 const f=input.files[0];if(!f)return;
 const key=++generation;stopCamera();resetPhoto();input.value='';
 status.textContent='Preparing photo…';
 let url;
 try{
  if(f.size>20*1024*1024)throw Error('Choose an image smaller than 20 MB.');
  url=URL.createObjectURL(f);const img=new Image();img.src=url;await img.decode();
  if(key!==generation)return;
  showPhoto(jpeg(img,img.width,img.height));
 }catch(e){if(key===generation)status.textContent=e.message||'Unable to read photo. Use a JPEG image.';}
 finally{if(url)URL.revokeObjectURL(url);}
}
file.addEventListener('change',()=>loadFile(file));
nativeFile.addEventListener('change',()=>loadFile(nativeFile));
addEventListener('pagehide',()=>{++generation;stopCamera();});
document.addEventListener('visibilitychange',()=>{if(document.hidden&&(stream||opening)){++generation;stopCamera();status.textContent='Camera stopped. Tap Take photo to reopen it.';}});
form.addEventListener('submit',async e=>{
 e.preventDefault();if(!valid||!photo||button.disabled||sending)return;
 sending=true;button.disabled=take.disabled=choose.disabled=native.disabled=file.disabled=nativeFile.disabled=true;stopCamera();status.textContent='Sending photo…';
 try{
  const r=await fetch(location.pathname,{method:'POST',cache:'no-store',headers:{'Content-Type':'application/json'},body:JSON.stringify({token,photo})});
  const d=await r.json();
  if(!r.ok||!d.uploaded)throw Error(d.error==='bad_photo'?'Photo may be too large or invalid.':'This capture link may have expired or already been used.');
  resetPhoto();file.value=nativeFile.value='';form.hidden=true;status.textContent='Photo received. Return to BPS on the computer to review and extract it.';
 }catch(e){status.textContent=e.message+' If the upload was interrupted, check BPS before creating another link.';take.disabled=choose.disabled=native.disabled=file.disabled=nativeFile.disabled=false;button.disabled=false;}
 finally{sending=false;}
});
