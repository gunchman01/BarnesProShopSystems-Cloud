set -euo pipefail
[[ "${GITHUB_ACTIONS:-}" == true && "${RUNNER_ENVIRONMENT:-}" == github-hosted ]] || exit 2
MYSQL_PWD=root mysql -uroot < licensing/license.sql
MYSQL_PWD=root mysql -uroot -e "GRANT SELECT,INSERT,UPDATE ON barnesps_management.* TO 'barnesps_management'@'localhost'"
tmp=$(mktemp -d)
cp -r licensing/* "$tmp/"
cd "$tmp"
for f in */*.php;do php -l "$f";done
export testkey=$(openssl rand -hex 32)
echo '<?php return ["password"=>getenv("barnesps_management"),"seed"=>hash("sha256","ci only"),"admin_hash"=>hash("sha256",getenv("testkey"))];' > barnes-private/license-config.php
echo '<?php $_SERVER["HTTPS"]="on";require str_starts_with($_SERVER["REQUEST_URI"],"/license.php")?"license.php":"index.php";' > router.php
(cd public_html && exec php -S 127.0.0.1:18992 ../router.php) >log 2>&1 &
pid=$!
trap 'kill "$pid"; rm -r "$tmp"' EXIT
sleep 1
python3 - <<'PY'
import os,urllib.request as u,urllib.parse as p,re,json,secrets
url='http://127.0.0.1:18992/'
cookie=''
def portal(data=None):
 global cookie
 r=u.urlopen(u.Request(url,None if data==None else p.urlencode(data).encode(),{'Cookie':cookie}),timeout=5) if data==None else None
 if data!=None:
  try:r=op.open(u.Request(url,p.urlencode(data).encode(),{'Cookie':cookie}))
  except u.HTTPError as e:r=e
 if r.headers.get('Set-Cookie'):cookie=r.headers['Set-Cookie'].split(';')[0]
 if data!=None:
  assert r.status==303,r.status
  return portal()
 return r.read().decode()
class Stop(u.HTTPRedirectHandler):
 def redirect_request(self,*args):return None
op=u.build_opener(Stop)
def csrf(page):return re.search('name="csrf" value="([a-f0-9]+)"',page)[1]
page=portal(dict(csrf=csrf(portal()),op='login',key=os.environ['testkey']))
assert 'XFrames' in page
def post(action,**kw):return portal(dict(csrf=csrf(page),op=action,id=1,**kw))
text=post('issue',label='Test')
code=re.search('BPS-[0-9A-F]{32}',text)[0]
token=secrets.token_hex(32)
def session(code='',secret=token):
 body=json.dumps(dict(code=code,token=secret,version='0.6.0-beta.1',nonce=secrets.token_hex(16))).encode()
 try:r=u.urlopen(u.Request(url+'license.php',body,{'Content-Type':'application/json'}))
 except u.HTTPError as e:return e.code
 packet=json.load(r)
 open('packet.json','w').write(json.dumps(packet))
 return json.loads(packet['payload'])
assert session(code)['state']=='active'
assert session(code,secrets.token_hex(32))==403
post('save',enabled=1,seats=1,marketing=1)
assert session()['modules']==['marketing']
assert 'computer slots' in post('issue',label='Extra')
post('save',seats=1)
assert session()['state']=='suspended'
post('save',enabled=1,seats=1,expires='2001-01-01')
assert session()['state']=='expired'
post('revoke',device=1)
assert session()['state']=='revoked'
PY
node -e "const p=require('./packet.json'),c=require('crypto');if(!c.verify(null,Buffer.from(p.payload),{key:Buffer.concat([Buffer.from('302a300506032b6570032100','hex'),Buffer.from(p.key,'base64')]),format:'der',type:'spki'},Buffer.from(p.signature,'base64')))process.exit(1)"
echo 'Admin, registration, device limits, suspension, expiry, revocation and signed response passed'
