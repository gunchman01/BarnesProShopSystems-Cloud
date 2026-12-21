import {readFileSync,writeFileSync} from 'node:fs'
import assert from 'node:assert/strict'
const html=readFileSync('api/activate.html','utf8')
const provision=Function(html.split('<script>')[1].split('async function generate')[0]+';return provision')()
const dir=process.argv[2]
let sql='',revoke=''
for(const loc of ['sheridan','broken-arrow']){
 const p=await provision(loc)
 for(const value of [p.device,p.staff]){
  assert.match(value,/^[0-9a-f]{64}$/)
  assert(!p.sql.includes(value))
 }
 writeFileSync(dir+'/'+loc,p.device+' '+p.staff+'\n',{mode:0o600})
 sql+=p.sql+'\n';revoke+=p.revoke+'\n'
}
writeFileSync(dir+'/activate.sql',sql)
writeFileSync(dir+'/revoke.sql',revoke)
