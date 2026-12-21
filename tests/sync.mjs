import {replica} from '../api/replica.mjs'
import assert from 'node:assert/strict'
const {A,B,STAFF,TMP}=process.env
let drop=false
function client(id){
 const device=id==='a'?A:B
 return replica(TMP+'/'+id+'.sqlite',JSON.stringify(['demo',id,'worker']),async(route,body)=>{
   const r=await fetch('http://127.0.0.1:18991/v1.php?resource='+route,{method:body?'POST':'GET',body,
    headers:{'X-CI-TLS':'1','X-BPS-Device':device,'X-BPS-Staff':STAFF,'Content-Type':'application/json'}})
   const data=await r.json()
   if(!r.ok)throw Object.assign(Error(data.error),{status:r.status})
   if(body&&drop){drop=false;throw Error('Lost response')}
   return data
 })
}
let a=client('a'),b=client('b')
await a.sync();await b.sync()
assert.equal(a.read('layout','sheet').remote.hand,'right')
a.edit('customer','bowler',{full_name:'Example'})
a.edit('ball','newball',{customer_id:'bowler',model_name:'Example 15'})
a.edit('layout','newlayout',{ball_id:'newball',hand:'left',measurements:{pitch:0}})
a.close();a=client('a')
drop=true
await assert.rejects(a.sync(),/Lost response/)
await a.sync();await b.sync()
assert.equal(b.read('layout','newlayout').remote.measurements.pitch,0)
assert.equal(b.read('customer','bowler').remote.revision,1)
a.edit('customer','bowler',{notes:'A'})
b.edit('customer','bowler',{notes:'B'})
b.edit('ball','newball',{weight_label:'15 lb'})
b.edit('layout','newlayout',{measurements:{pitch:'1/8'}})
await a.sync();await b.sync()
const conflict=b.read('customer','bowler')
assert.equal(conflict.problem,'revision_conflict')
assert.equal(conflict.remote.notes,'A')
assert.equal(conflict.draft.notes,'B')
b.resolve(b.queue()[0].seq,2,{notes:'A and B'})
await b.sync();await a.sync()
assert.equal(a.read('customer','bowler').remote.notes,'A and B')
assert.equal(a.read('ball','newball').remote.weight_label,'15 lb')
assert.equal(a.read('layout','newlayout').remote.measurements.pitch,'1/8')
a.edit('ball','orphan',{model_name:'Bad',customer_id:'missing'})
await a.sync()
assert.equal(a.queue()[0].problem,'invalid_parent')
a.close();b.close()
console.log('Offline restart, lost reply, updates, conflict review and parent checks passed')
