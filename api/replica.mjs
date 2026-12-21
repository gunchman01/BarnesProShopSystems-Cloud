import {DatabaseSync} from 'node:sqlite'
import {randomUUID} from 'node:crypto'

// One local database per assigned staging device and worker.
export function replica(path,owner,request){
  const db=new DatabaseSync(path)
  db.exec(`PRAGMA synchronous=FULL;
    CREATE TABLE IF NOT EXISTS state(owner TEXT PRIMARY KEY,cursor TEXT);
    CREATE TABLE IF NOT EXISTS cache(k TEXT PRIMARY KEY,body TEXT);
    CREATE TABLE IF NOT EXISTS pending(seq INTEGER PRIMARY KEY,k TEXT UNIQUE,body TEXT,problem TEXT);`)
  const first=sql=>db.prepare(sql).get()
  if(!first('SELECT owner FROM state'))db.prepare('INSERT INTO state(owner) VALUES (?)').run(owner)
  if(first('SELECT owner FROM state').owner!==owner){db.close();throw Error('Wrong replica')}
  const key=(entity,id)=>entity+':'+id
  const cursor=()=>first('SELECT cursor FROM state').cursor
  const queue=()=>db.prepare('SELECT * FROM pending ORDER BY seq').all()
  const get=k=>JSON.parse(db.prepare('SELECT body FROM cache WHERE k=?').get(k)?.body??'null')
  function atomic(fn){
    db.exec('BEGIN IMMEDIATE')
    try{fn();db.exec('COMMIT')}catch(e){db.exec('ROLLBACK');throw e}
  }
  function put(k,row){db.prepare('INSERT OR REPLACE INTO cache VALUES (?,?)').run(k,JSON.stringify(row))}
  function edit(entity,id,fields){
    if(cursor()===null)throw Error('Initial download required')
    const k=key(entity,id)
    const job={entity,id,fields,mutation:randomUUID(),base:get(k)?.revision??0}
    db.prepare('INSERT INTO pending(k,body) VALUES (?,?)').run(k,JSON.stringify(job))
  }
  const remove=seq=>db.prepare('DELETE FROM pending WHERE seq=?').run(seq)
  let busy=false
  async function sync(){
    if(busy)throw Error('Sync in progress')
    busy=true
    try{
      const s=await request('session')
      if(JSON.stringify([s.business_id,s.device_id,s.staff_id])!==owner)throw Error('Identity mismatch')
      for(const row of queue()){
        if(row.problem)continue
        const job=JSON.parse(row.body)
        let result
        try{result=await request('save',row.body)}
        catch(e){
          if(![409,422].includes(e.status))throw e
          db.prepare('UPDATE pending SET problem=? WHERE seq=?').run(e.message,row.seq)
          continue
        }
        atomic(()=>{
          const old=get(row.k)
          if(!old||old.revision<result.revision)put(row.k,{...old,...job.fields,id:job.id,revision:result.revision})
          remove(row.seq)
        })
      }
      let page
      do{
        page=await request(cursor()===null?'snapshot':'changes&cursor='+cursor())
        atomic(()=>{
          for(const {entity,data} of page.records)put(key(entity,data.id),data)
          db.prepare('UPDATE state SET cursor=?').run(page.cursor)
        })
      }while(page.more)
    }finally{busy=false}
  }
  function resolve(seq,reviewedRevision,merged){
    if(busy)throw Error('Sync in progress')
    const row=queue().find(r=>r.seq===seq)
    if(!row?.problem||(get(row.k)?.revision??0)!==reviewedRevision)throw Error('Review latest copy')
    const {entity,id}=JSON.parse(row.body)
    if(merged!==null && (!merged||typeof merged!=='object'))throw Error('Supply merged fields or null to discard')
    atomic(()=>{remove(seq);if(merged!==null)edit(entity,id,merged)})
  }
  return {sync,edit,resolve,queue,read(entity,id){
    const k=key(entity,id),remote=get(k),row=queue().find(r=>r.k===k)
    return {remote,draft:row?JSON.parse(row.body).fields:null,problem:row?.problem}
  },close(){if(busy)throw Error('Sync in progress');db.close()}}
}

export function transport(url,device,staff){
  const u=new URL(url)
  if(u.protocol!=='https:'||u.search||u.hash||u.username||u.password)throw Error('Use a clean HTTPS endpoint')
  return async (route,body)=>{
    const r=await fetch(u.href+'?resource='+route,{method:body?'POST':'GET',body,redirect:'error',
      headers:{'X-BPS-Device':device,'X-BPS-Staff':staff,'Content-Type':'application/json'},signal:AbortSignal.timeout(20000)})
    const data=await r.json()
    if(!r.ok)throw Object.assign(Error(data.error),{status:r.status})
    return data
  }
}
