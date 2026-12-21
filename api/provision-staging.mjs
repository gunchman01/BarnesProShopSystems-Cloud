// Run on a trusted admin machine. Do not ship in the application.
import {createHash,randomBytes,randomUUID} from 'node:crypto'
import {writeFileSync,mkdirSync} from 'node:fs'
import {join} from 'node:path'
import {pathToFileURL} from 'node:url'
export function provision(location,write=false){
 if(!['sheridan','broken-arrow'].includes(location))throw Error('Use sheridan or broken-arrow')
 const device=randomBytes(32).toString('hex'),staff=randomBytes(32).toString('hex')
 const digest=t=>createHash('sha256').update(t).digest('hex')
 const d=randomUUID(),s=randomUUID()
 const sql=`USE barnesps_staging;
START TRANSACTION;
UPDATE businesses b JOIN business_identity i ON i.business_id=b.id JOIN bps_registry r ON r.singleton=1
SET b.enabled=1 WHERE b.id='demo' AND b.database_key='barnesps_staging'
 AND i.environment_name='staging' AND r.environment_name='staging';
INSERT INTO licenses (business_id,plan_name,expires_utc,enabled)
SELECT id,'staging test',UTC_TIMESTAMP()+INTERVAL 7 DAY,1 FROM businesses WHERE id='demo' AND enabled=1
ON DUPLICATE KEY UPDATE expires_utc=UTC_TIMESTAMP()+INTERVAL 7 DAY,enabled=1;
INSERT INTO devices (id,business_id,location_id,label,token_hash)
VALUES ('${d}','demo','${location}','Desktop staging',UNHEX('${digest(device)}'));
INSERT INTO api_staff (id,business_id,token_hash,expires_utc,enabled,can_write)
VALUES ('${s}','demo',UNHEX('${digest(staff)}'),UTC_TIMESTAMP()+INTERVAL 7 DAY,1,${write?1:0});
COMMIT;
`
 const revoke=`USE barnesps_staging;
UPDATE devices SET revoked_utc=UTC_TIMESTAMP() WHERE id='${d}' AND business_id='demo';
UPDATE api_staff SET enabled=0 WHERE id='${s}' AND business_id='demo';`
 return {sql,revoke,device,staff}
}
if(process.argv[1]&&import.meta.url===pathToFileURL(process.argv[1]).href){
 const [location,directory,mode]=process.argv.slice(2)
 if(!directory||!['read','write'].includes(mode))throw Error('Usage: node provision-staging.mjs sheridan NEW_PRIVATE_FOLDER read|write')
 const p=provision(location,mode==='write')
 mkdirSync(directory,{mode:0o700})
 for(const [name,body] of Object.entries({'activate.sql':p.sql,'revoke.sql':p.revoke,
  'PRIVATE.txt':'Device token\n'+p.device+'\nStaff token\n'+p.staff+'\n'})){
   writeFileSync(join(directory,name),body,{flag:'wx',mode:0o600})
 }
 console.log('Created staging SQL and private credentials. Keep the folder outside websites and source control.')
}
