const assert=require('node:assert/strict'),vm=require('node:vm'),fs=require('node:fs'),path=require('node:path');
const source=fs.readFileSync(path.join(__dirname,'../production/smart-capture.js'),'utf8');
function fixture({valid=true,getUserMedia,send=async()=>({ok:true,json:async()=>({uploaded:true})})}={}){
 const handlers={},elements={},events={},posts=[];
 for(const id of ['photo','camera-file','preview','status','upload','capture','take','choose','native','camera-panel','camera','snap','cancel']){
  elements[id]={id,hidden:['preview','native','camera-panel'].includes(id),disabled:['upload','snap'].includes(id),value:'',files:[],videoWidth:640,videoHeight:480,
   clicks:0,click(){this.clicks++},removeAttribute(key){delete this[key]},play:async()=>{},
   addEventListener(event,fn){handlers[id+':'+event]=fn}};
 }
 const document={querySelector:s=>elements[s.slice(1)],addEventListener:(name,fn)=>events[name]=fn,hidden:false,createElement(name){
  assert.equal(name,'canvas');return {getContext:()=>({fillRect(){},drawImage(){}}),toDataURL:()=> 'data:image/jpeg;base64,ZmFrZQ=='};
 }};
 const sandbox={document,navigator:{mediaDevices:getUserMedia?{getUserMedia}:undefined},location:{hash:valid?'#'+'a'.repeat(64):'#invalid',pathname:'/smart-capture.php'},history:{replaceState(){}},
  fetch:async(url,args)=>{posts.push({url,args});return send()},URL:{createObjectURL:()=> 'blob:fixture',revokeObjectURL(){}},
  Image:class{width=640;height=480;async decode(){}},addEventListener:(name,fn)=>events[name]=fn};
 vm.runInNewContext(source,sandbox);
 return {elements,events,posts,document,fire:(id,event='click',extra={})=>handlers[id+':'+event]({preventDefault(){},...extra})};
}
(async()=>{
 let stopped=0,settings;
 const stream={getTracks:()=>[{stop(){stopped++}}]};
 const a=fixture({getUserMedia:async x=>{settings=x;return stream}});
 await a.fire('take');
 assert.equal(settings.audio,false);assert.equal(settings.video.facingMode.ideal,'environment');
 assert.equal(a.elements['camera-panel'].hidden,false);assert.equal(a.elements.snap.disabled,false);
 await a.fire('snap');
 assert.equal(stopped,1);assert.equal(a.elements.preview.hidden,false);assert.equal(a.elements.upload.disabled,false);
 await a.fire('capture','submit');assert.equal(a.posts.length,1);assert.equal(a.posts[0].args.referrerPolicy,'same-origin');assert.equal(a.posts[0].args.mode,'same-origin');assert.equal(JSON.parse(a.posts[0].args.body).photo,'ZmFrZQ==');assert.equal(a.elements.capture.hidden,true);
 await a.fire('capture','submit');assert.equal(a.posts.length,1);
 const b=fixture({getUserMedia:async()=>{throw Error('Permission denied')}});
 await b.fire('take');assert.equal(b.elements.native.hidden,false);assert.match(b.elements.status.textContent,/Live camera unavailable/);
 await b.fire('native');assert.equal(b.elements['camera-file'].clicks,1);
 b.elements['camera-file'].files=[{size:1000}];await b.fire('camera-file','change');assert.equal(b.elements.upload.disabled,false);
 const c=fixture();await c.fire('take');assert.equal(c.elements['camera-file'].clicks,1);
 await c.fire('choose');assert.equal(c.elements.photo.clicks,1);
 c.elements.photo.files=[{size:1000}];await c.fire('photo','change');assert.equal(c.elements.preview.hidden,false);
 const d=fixture({valid:false,getUserMedia:async()=>{throw Error('must not open')}});
 assert.equal(d.elements.take.disabled,true);await d.fire('take');assert.equal(d.posts.length,0);
 let resolve;const e=fixture({getUserMedia:()=>new Promise(ok=>{resolve=ok})});
 const pending=e.fire('take');await e.fire('cancel');resolve(stream);await pending;
 assert.equal(stopped,2);assert.equal(e.elements['camera-panel'].hidden,true);
 const f=fixture({getUserMedia:async()=>stream});await f.fire('take');f.document.hidden=true;f.events.visibilitychange();assert.equal(stopped,3);assert.equal(f.elements['camera-panel'].hidden,true);
 const g=fixture({send:async()=>({ok:false,status:422,json:async()=>({error:'bad_photo'})})});await g.fire('choose');g.elements.photo.files=[{size:1000}];await g.fire('photo','change');await g.fire('capture','submit');assert.equal(g.elements.upload.disabled,false);assert.equal(g.elements.take.disabled,false);assert.match(g.elements.status.textContent,/HTTP 422; bad_photo/);
 const h=fixture({send:async()=>({ok:false,status:403,json:async()=>({error:'origin_rejected'})})});await h.fire('choose');h.elements.photo.files=[{size:1000}];await h.fire('photo','change');await h.fire('capture','submit');assert.match(h.elements.status.textContent,/HTTP 403; origin_rejected/);assert.doesNotMatch(h.elements.status.textContent,/expired/);
 const i=fixture({send:async()=>({ok:false,status:409,json:async()=>({error:'already_uploaded'})})});await i.fire('choose');i.elements.photo.files=[{size:1000}];await i.fire('photo','change');await i.fire('capture','submit');assert.equal(i.elements.capture.hidden,true);assert.match(i.elements.status.textContent,/already been received/);
 const j=fixture({send:async()=>({ok:false,status:413,json:async()=>{throw Error('non-JSON')}})});await j.fire('choose');j.elements.photo.files=[{size:1000}];await j.fire('photo','change');await j.fire('capture','submit');assert.match(j.elements.status.textContent,/HTTP 413/);
 console.log('PASS: camera preview, capture, separate file picker, permission and native fallback, one-time upload UX, cancellation, tab switch and retry');
})().catch(e=>{console.error(e);process.exitCode=1});
