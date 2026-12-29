set -euo pipefail
[[ "${GITHUB_ACTIONS:-}" == true && "${RUNNER_ENVIRONMENT:-}" == github-hosted ]] || exit 2
MYSQL_PWD=root mysql -uroot < licensing/license.sql
MYSQL_PWD=root mysql -uroot < licensing/plans.sql
MYSQL_PWD=root mysql -uroot < licensing/plans.sql
MYSQL_PWD=root mysql -uroot -e "GRANT SELECT,INSERT,UPDATE,DELETE ON barnesps_management.* TO 'barnesps_management'@'localhost'"
MYSQL_PWD=root mysql -uroot < production/management.sql
MYSQL_PWD=root mysql -uroot < licensing/lifecycle.sql
MYSQL_PWD=root mysql -uroot < licensing/lifecycle.sql
export shop01=$(openssl rand -hex 32)
MYSQL_PWD=root mysql -uroot <<SQL
CREATE DATABASE barnesps_shop01;
CREATE USER 'barnesps_shop01'@'localhost' IDENTIFIED BY '$shop01';
GRANT SELECT,INSERT,UPDATE,CREATE,ALTER ON barnesps_xframes.* TO 'barnesps_xframes'@'localhost';
GRANT SELECT,INSERT,UPDATE,CREATE,ALTER,REFERENCES ON barnesps_shop01.* TO 'barnesps_shop01'@'localhost';
SQL
MYSQL_PWD=root mysql -uroot barnesps_management < production/join.sql
MYSQL_PWD=root mysql -uroot barnesps_management < production/campaigns.sql
MYSQL_PWD=root mysql -uroot barnesps_management < production/branding.sql
MYSQL_PWD=root mysql -uroot barnesps_management < production/assistant.sql
MYSQL_PWD=root mysql -uroot barnesps_management < production/clicks.sql
MYSQL_PWD=root mysql -uroot barnesps_management < production/marketing.sql
MYSQL_PWD=root mysql -uroot barnesps_management < production/delivery.sql
MYSQL_PWD=root mysql -uroot barnesps_management < production/campaigns20.sql
MYSQL_PWD=root mysql -uroot barnesps_management < production/pickup.sql
tmp=$(mktemp -d)
cp -r downloads "$tmp/"
cp -r licensing/* "$tmp/"
cp -r production/join "$tmp/public_html/"
cp production/campaign-click.php "$tmp/public_html/"
cp production/pickup.php production/batch.php production/send-campaigns.php production/delivery.php production/campaign-policy.php production/campaign-links.php production/campaign-assistant.php production/campaign-email.php production/campaigns.php "$tmp/barnes-private/"
echo '<?php return ["xframes"=>"test@example.org"];' > "$tmp/barnes-private/campaign-test.php"
echo '<?php function signupMailer(){return new class {public $Subject,$Body,$AltBody,$From="noreply@example.org";function setFrom($a,$b){}function isHTML($x){}function addStringEmbeddedImage(...$v){if(!getimagesizefromstring($v[0]))throw new Exception();}public $recipient;function addAddress($v){if($this->recipient||!in_array($v,["test@example.org","two@example.org"],true))throw new Exception();$this->recipient=$v;}function send(){if($this->Subject==="Ready 22"){file_put_contents(__DIR__."/notice22",$this->Body,FILE_APPEND);return true;}file_put_contents(__DIR__."/test-email",$this->AltBody);if(str_contains($this->AltBody,"Advertisement"))file_put_contents(__DIR__."/log20",$this->recipient."\n",FILE_APPEND);if(str_contains($this->AltBody,"Advertisement"))return !str_starts_with($this->Subject,"[TEST] ");return str_contains($this->Body,"<html") && str_contains($this->AltBody,"Test preview") && str_starts_with($this->Subject,"[TEST] ");}};}' > "$tmp/barnes-private/signup-smtp.php"
cp production/registrations.php "$tmp/barnes-private/"
cp production/shop.php "$tmp/public_html/"
cp api/public_html/sync.php "$tmp/barnes-private/"
echo '<?php return ["barnesps_xframes"=>getenv("barnesps_xframes"),"barnesps_shop01"=>getenv("shop01")];' > "$tmp/barnes-private/shops.php"
echo '<?php return ["password"=>getenv("barnesps_management"),"writes"=>true];' > "$tmp/barnes-private/production.php"
cp tests/meter-test.php "$tmp/"
cd "$tmp"
php barnes-private/nightly.php setup
node - <<'JS'
const c=require('crypto'),salt=c.randomBytes(16),iv=c.randomBytes(12)
const cipher=c.createCipheriv('aes-256-gcm',c.pbkdf2Sync('test import only',salt,600000,32,'sha256'),iv)
const magic=Buffer.from('XFT1')
cipher.setAAD(magic)
const customers=Array.from({length:1050},(_,i)=>({id:i+1,name:'Test '+i}))
customers.push({id:2000,name:'First'})
customers[0].phone='555-1234'
customers.push({id:2001,name:'Test 0',phone:'5551234'})
const ball={id:5,serial_number:'Same',customer_id:1,ball_style:'Sample',dominant_hand:'both',grip_type:'fingertip'}
for(const side of ['right','left']){
 ball[side+'_finger_count']=1
 ball[side+'_fingers']=JSON.stringify([{name:'Middle',span:'4 1/2',reverse_pitch:'1/4'}])
}
const unnamed=Array.from({length:1735},(_,i)=>({...ball,id:i+10,ball_style:i%2?'  ':null,serial_number:''}))
const invalid={...ball,id:3,right_fingers:JSON.stringify([{name:'Ring',lateral_pitch:'1/4'}])}
const data=Buffer.concat([cipher.update(JSON.stringify({format:1,customers,balls:[ball,...unnamed,invalid,{...ball,id:6,customer_id:2000},{...ball,id:7,customer_id:2001}]})),cipher.final()])
require('fs').writeFileSync('sample.xft',Buffer.concat([magic,salt,iv,cipher.getAuthTag(),data]))
JS
for f in */*.php;do php -l "$f";done
export testkey=$(openssl rand -hex 32)
echo '<?php return ["password"=>getenv("barnesps_management"),"seed"=>hash("sha256","ci only"),"admin_hash"=>hash("sha256",getenv("testkey"))];' > barnes-private/license-config.php
echo '<?php $_SERVER["HTTPS"]="on";if(str_starts_with($_SERVER["REQUEST_URI"],"/join/")){require "join/index.php";exit;}if(str_starts_with($_SERVER["REQUEST_URI"],"/campaign-click.php")){require "campaign-click.php";exit;}if(str_starts_with($_SERVER["REQUEST_URI"],"/shop.php")){require "shop.php";exit;} require str_starts_with($_SERVER["REQUEST_URI"],"/license.php")?"license.php":"index.php";' > router.php
echo '#!/bin/sh' > capture; echo 'cat >> ../mail.log' >> capture; chmod +x capture
(cd public_html && exec php -d sendmail_path="$tmp/capture" -S 127.0.0.1:18992 ../router.php) >log 2>&1 &
pid=$!
mkdir -p downloads/barnes-private/installers/0.6.0-beta.9
printf 'demo' > downloads/barnes-private/installers/0.6.0-beta.9/BPS-Setup.exe
cd downloads/public_html
for file in download/*.php;do php -l "$file";done
cmp download/release.php ../../barnes-private/desktop-release.php
# Validate the checked-in production manifest before replacing it with the isolated CI fixture.
php -r '$r=require "download/release.php"; if($r["version"]!==$version||!preg_match("/^\d+\.\d+\.\d+(-beta\.\d+)?$/D",$version)||array_keys($r["builds"])!==["windows","apple","intel"]||$priorVersions!==[])exit(1); $expected=["windows"=>"BPS-Setup.exe","apple"=>"BPS-Setup-arm64.dmg","intel"=>"BPS-Setup-x64.dmg"]; foreach($r["builds"] as $platform=>$build){if(count($build)!==5||$build[0]!==$expected[$platform]||!is_int($build[1])||$build[1]<1||!preg_match("/^[a-f0-9]{64}$/D",$build[4]))exit(1);}'
cat > download/release.php <<'PHP'
<?php
$version='0.6.0-beta.9';
$builds=['windows'=>['BPS-Setup.exe',4,'Windows','64-bit PC',hash('sha256','demo')]];
return ['version'=>$version,'builds'=>$builds,'notes'=>'CI'];
PHP
cp download/release.php ../../barnes-private/desktop-release.php
sed -i 's|https://admin.barnesproshopsystems.com/license.php|http://127.0.0.1:18992/license.php|' download/verify.php download/installer.php
echo '<?php $_SERVER["HTTPS"]="on";require __DIR__.(str_starts_with($_SERVER["REQUEST_URI"],"/download/installer.php")?"/download/installer.php":"/download/index.php");' > router.php
php -S 127.0.0.1:18993 router.php >../../downloads.log 2>&1 &
dlpid=$!
cd ../..
trap 'kill "$pid" "$dlpid"; rm -r "$tmp"' EXIT
sleep 1
python3 - <<'PY'
import time,subprocess,os,urllib.request as u,urllib.parse as p,re,json,secrets
url='http://127.0.0.1:18992/'
cookie=''
def portal(data=None,target=url):
 global cookie
 r=u.urlopen(u.Request(target,None if data==None else p.urlencode(data).encode(),{'Cookie':cookie}),timeout=5) if data==None else None
 if data!=None:
  try:r=op.open(u.Request(url,p.urlencode(data).encode(),{'Cookie':cookie}))
  except u.HTTPError as e:r=e
 if r.headers.get('Set-Cookie'):cookie=r.headers['Set-Cookie'].split(';')[0]
 if data!=None:
  assert r.status==303,r.status
  return portal(target=p.urljoin(url,r.headers["Location"]))
 return r.read().decode()
class Stop(u.HTTPRedirectHandler):
 def redirect_request(self,*args):return None
op=u.build_opener(Stop)
def csrf(page):return re.search('name="csrf" value="([a-f0-9]+)"',page)[1]
initial=portal()
assert 'Session check 2' in initial and cookie.startswith('__Host-BPSOwner2=')
def denied(c,token,expected):
 try:op.open(u.Request(url,p.urlencode(dict(op='login',csrf=token,key='test')).encode(),{'Cookie':c}))
 except u.HTTPError as err:
  assert expected in err.read().decode()
  return
 raise AssertionError('unexpected login')
denied('',csrf(initial),'S2 -')
denied('__Host-BPSOwner2='+secrets.token_hex(16),csrf(initial),'S3 -')
denied(cookie,'stale','S5 -')
bad=portal(dict(csrf=csrf(initial),op='login',key='invalid'))
assert 'Sign-in failed.' in bad
old=cookie
page=portal(dict(csrf=csrf(bad),op='login',key=os.environ['testkey']))
assert cookie!=old
assert 'XFrames' in page
def post(action,**kw):return portal(dict(csrf=csrf(page),op=action,id=1,**kw))
text=post('issue',label='Test')
code=re.search('BPS-[0-9A-F]{32}',text)[0]
token=secrets.token_hex(32)
def session(code='',secret=token,**extra):
 body=json.dumps(dict(code=code,token=secret,version='0.6.0-beta.1',nonce=secrets.token_hex(16),**extra)).encode()
 try:r=u.urlopen(u.Request(url+'license.php',body,{'Content-Type':'application/json'}))
 except u.HTTPError as e:return e.code
 packet=json.load(r)
 open('packet.json','w').write(json.dumps(packet))
 return json.loads(packet['payload'])
assert session(code)['state']=='active'
assert session(code,secrets.token_hex(32))==403
def shop(staff,resource='session',payload=None,device=token):
 headers={'X-BPS-Device':device,'X-BPS-Staff':staff,'Content-Type':'application/json'}
 try:return json.load(u.urlopen(u.Request(url+'shop.php?resource='+resource+'&id=cachebuster',None if payload is None else json.dumps(payload).encode(),headers)))
 except u.HTTPError as e:return e.code
def enroll(shop_id,dbkey,pc,location):
 def action(op,**kw):return portal(dict(csrf=csrf(page),op=op,id=shop_id,**kw))
 assert 'Changes saved' in action('provision',database_key=dbkey,location='Test',confirm_setup=1)
 assert 'Changes saved' in action('enableCloud')
 assigned=action('assignCloud',computer=pc,location_id=location,employee='Test Staff')
 return re.search(r'readonly value="([0-9a-f]{64})"',assigned)[1]
a=enroll(1,'barnesps_xframes',1,'sheridan')
assert shop(a)['business_id']=='xframes'
worker=shop(a)['staff_id']
def expiry(days):
 subprocess.run(['mysql','-uroot','barnesps_management','-e',f'UPDATE cloud_access SET expires=UTC_TIMESTAMP()+INTERVAL {days} DAY WHERE device=1'],env=dict(os.environ,MYSQL_PWD='root'),check=True)
expiry(2)
assert shop(a)['valid_until']>time.time()+29*86400
expiry(-1)
assert shop(a)==403
print('Renewal on authenticated session and expired token denial passed')
renewed=re.search(r'readonly value="([0-9a-f]{64})"',post('assignCloud',computer=1,employee='Test Staff',location_id='sheridan'))[1]
assert shop(a)==403 and shop(renewed)['staff_id']==worker
a=renewed
assert shop(a,'stock',[['TEST',2]])['peer']==None
assert 'Second Shop' in portal(dict(csrf=csrf(page),op='create',name='Second Shop'))
def second(op,**kw):return portal(dict(csrf=csrf(page),op=op,id=2,**kw))
assert 'unassigned' in second('provision',database_key='barnesps_xframes',confirm_setup=1)
code2=re.search('BPS-[0-9A-F]{32}',second('issue',label='Second PC'))[0]
t2=secrets.token_hex(32)
assert session(code2,t2)['state']=='active'
b=enroll(2,'barnesps_shop01',2,'main')
assert shop(a,device=t2)==403 and shop(b)==403
assert shop(b,'stock',[],t2)==403
assert shop(b,device=t2)['business_id']=='shop-2'
assert 'Changes saved' in post('joinPage',slug='xframes',live=1)
assert 'Check unique' in second('joinPage',slug='xframes',live=1)
assert 'Changes saved' in second('joinPage',slug='second',live=1,maxSubscribers=1)
assert shop(a)['signup']['slug']=='xframes'
assert shop(b,'branding',dict(welcome='Test shop'),t2)['saved']
assert shop(b,'branding',dict(website='javascript:alert(1)'),t2)==400
def campaign(action,**kw):return shop(a,'campaigns',dict(action=action,**kw))
assert shop(b,'campaigns',dict(action='list'),t2)==403
assert campaign('list')['target']=='test@example.org'
subprocess.run(["php","meter-test.php"],check=True)
settings=dict(policy_revision=0,allow_ai=1,ai_day=5,ai_month=100,test_day=10,test_month=1,customer_day=0,customer_month=0)
assert 'Marketing administration' in page
assert 'Changes saved' in post('marketingPolicy',**settings)
assert 'Marketing settings changed' in post('marketingPolicy',**settings)
assert campaign('list')['budget']['test']['left']==1
assert campaign('list')['aiLimit']==0
draft=dict(subject='New release',body='Preview',location_id='sheridan')
assert campaign('save',**dict(draft,location_id='main'))==422
assert campaign('write',brief='A shop event')==403
assert campaign('save',**draft,photo='not an image')==422
assert campaign('save',**draft,button='Go',url='javascript:bad')==422
jpeg='/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAA8ADwDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDw6iiivuTmCiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKAP//Z'
saved=campaign('save',**draft,photo=jpeg,banner='League night',button='More',url='https://example.org')
assert campaign('get',**saved)['banner']=='League night'
assert campaign('get',**saved)['subject']=='New release'
updated=campaign('save',**draft,**saved)
assert campaign('save',**draft,**saved)==409
assert campaign('get',**updated)['photo']==jpeg
assert campaign('save',**draft,**updated,image='https://example.org/ball.jpg')==422
assert campaign('test',target='wrong@example.org',**updated)==403
assert campaign('test',target='test@example.org',**updated)['accepted']
assert campaign('test',target='test@example.org',**updated)==429
assert campaign('list')['budget']['test']['left']==0
assert 'Changes saved' in post('marketingPolicy',**dict(settings,policy_revision=1,test_month=310))
assert 'campaign-click.php' not in open('barnes-private/test-email').read()
assert campaign('test',track=True,target='test@example.org',**updated)['accepted']
text=open('barnes-private/test-email').read()
path=re.search(r'campaign-click.php[?]t=[a-f0-9]{48}',text).group()
import http.client
def hit(suffix='',method='GET',headers={}):
 h=http.client.HTTPConnection('127.0.0.1',18992,timeout=3)
 h.request(method,'/'+path+suffix,headers=headers)
 r=h.getresponse()
 result=r.status,r.getheader('Location')
 h.close()
 return result
assert hit('&url=x')[0]==404
assert hit(method='HEAD')[0]==302
assert hit(headers={'Sec-Purpose':'prefetch'})[0]==302
assert int(campaign('report',**updated)['totals']['clicks'])==0
assert hit()==(302,'https://example.org')
assert hit()==(302,'https://example.org')
report=campaign('report',**updated)
assert int(report['totals']['engaged'])==1 and int(report['links'][0]['clicks'])==2
for _ in range(8):assert campaign('test',target='test@example.org',**updated)['accepted']
assert campaign('test',target='test@example.org',**updated)==429
assert campaign('list')['accepted']==10
assert campaign('send',**updated)==400
clean=campaign('save',**draft,**updated,photo='')
assert campaign('get',**clean)['photo']==''
print('Campaign draft, entitlement, recipient restriction and quota tests passed')
def visit(path,body=None,status=200):
 try:r=u.urlopen(u.Request(url+'join/?path='+path,None if body is None else p.urlencode(body).encode()))
 except u.HTTPError as e:r=e
 assert r.status==status,(r.status,status,r.read()[:140])
 return r.read().decode()
def dbq(sql):
 return subprocess.check_output(['mysql','-N','-uroot','barnesps_management','-e',sql],env=dict(os.environ,MYSQL_PWD='root')).decode().strip()
assert campaign('batchHistory')==403
open('barnes-private/campaign-pilot.php','w').write('<?php return ["business"=>"xframes","additional"=>["two@example.org","two@example.org"]];')
assert campaign('batchHistory')==403
original=dbq("SELECT HEX(business_name) FROM businesses WHERE id='xframes'")
dbq("UPDATE businesses SET business_name='Barnes Test Shop' WHERE id='xframes'; UPDATE join_pages SET slug='barnes-test' WHERE shop=1")
live=campaign('save',**draft,**clean,contact='101 Test St, Example, OK 74000')
assert campaign('list')['pilot']
assert 'disabled' in campaign('batchReview',**live)['reason']
assert 'Changes saved' in post('marketingPolicy',**dict(settings,policy_revision=2,customer_allowed=1,customer_day=2,customer_month=1))
assert 'eligible' in campaign('batchReview',**live)['reason']
cid='a'*32
dbq(f"INSERT INTO barnesps_xframes.customers(id,source_id,full_name,email,phone,notes) VALUES('{cid}','pilot-test','Test','test@example.org','','');INSERT INTO join_people(shop,email,location,customer,review,profile,subscribed,verified,opted) VALUES(1,'test@example.org','sheridan','{cid}',0,'{{}}',1,NOW(),NOW())")
cid2='b'*32
dbq(f"INSERT INTO barnesps_xframes.customers(id,source_id,full_name,email,phone,notes) VALUES('{cid2}','pilot-test2','Second','two@example.org','','');INSERT INTO join_people(shop,email,location,customer,review,profile,subscribed,verified,opted) VALUES(1,'two@example.org','sheridan','{cid2}',0,'{{}}',1,NOW(),NOW())")
notice=dict(customer=cid,email='test@example.org',subject='Ready 22',body='Hi customer <tag>',location='sheridan',request='aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa')
assert shop(b,'pickup',dict(notice,location='main'),t2)==409
assert shop(a,'pickup',dict(notice,email='two@example.org'))==409
assert shop(a,'pickup',dict(notice,location='broken-arrow'))==422
dbq('UPDATE pilot_shops SET marketing=0 WHERE id=1')
assert shop(a,'pickup',notice)['accepted']
assert shop(a,'pickup',notice)['accepted']
assert open('barnes-private/notice22').read().count('&lt;tag&gt;')==1
dbq('UPDATE pilot_shops SET marketing=1 WHERE id=1')
print('Core pickup notices, isolation, escaped notes and replay passed')
assert campaign('subscription',customer=cid)['status']=='Subscribed'
assert 'allowance' in campaign('batchReview',**live)['reason']
dbq('UPDATE campaign_policy SET customer_day=5,customer_month=5 WHERE shop=1')
review=campaign('batchReview',**live,track=True)
assert len(review['people'])==2
args=dict(**live,confirm=True,track=True,token=review['token'])
assert 'Review' in campaign('batchQueue',**dict(args,token='bad'))['reason']
dbq("UPDATE join_people SET subscribed=0 WHERE shop=1 AND email='two@example.org'")
assert 'Review' in campaign('batchQueue',**args)['reason']
dbq("UPDATE join_people SET subscribed=1 WHERE shop=1")
args['token']=campaign('batchReview',**live,track=True)['token']
assert campaign('batchQueue',**args)['queued']==2
assert 'already' in campaign('batchQueue',**args)['reason']
assert 'Queued recipients: 2' in subprocess.check_output(['php','barnes-private/send-campaigns.php','--check']).decode()
assert not os.path.exists('barnes-private/log20')
def runworker():subprocess.run(['php','barnes-private/send-campaigns.php'],check=True)
runworker()
runworker()
assert open('barnes-private/log20').read().splitlines()==['test@example.org','two@example.org']
plain=open('barnes-private/test-email').read()
assert 'Advertisement' in plain and 'Unsubscribe' in plain and 'Test preview' not in plain
path=re.search(r'campaign-click.php[?]t=[a-f0-9]{48}',plain).group()
assert hit()==(302,'https://example.org')
result=campaign('batchHistory')['items'][0]
assert result['clicks']==1 and result['accepted']==2 and result['clicked']==1
assert int(campaign('report',**live)['totals']['clicks'])==2
def queue20(schedule):
 item=campaign('save',**draft,contact='Test address')
 item['schedule']=schedule
 rev=campaign('batchReview',**item)
 assert campaign('batchQueue',**item,token=rev['token'],confirm=True)['queued']==2
 return item['id']
later=queue20(time.strftime('%Y-%m-%dT%H:%M:00.000Z',time.gmtime(time.time()+3600)))
runworker()
assert campaign('batchCancel',id=later)['canceled']==2
now=queue20('')
dbq("UPDATE join_people SET subscribed=0,removed=UTC_TIMESTAMP() WHERE shop=1 AND email='two@example.org'")
assert campaign('subscription',customer=cid2)['status']=='Unsubscribed'
runworker()
assert dbq("SELECT state FROM campaign_outbox WHERE draft='"+now+"' AND recipient='two@example.org'")=='skipped'
assert open('barnes-private/log20').read().splitlines()==['test@example.org','two@example.org','test@example.org']
dbq(f"DELETE FROM barnesps_xframes.customers WHERE id='{cid2}'")
print('Batch consent, private delivery, scheduling, tracking and cancellation passed')
dbq(f"DELETE FROM join_people WHERE shop=1; DELETE FROM barnesps_xframes.customers WHERE id='{cid}';UPDATE businesses SET business_name=UNHEX('{original}') WHERE id='xframes'; UPDATE join_pages SET slug='xframes' WHERE shop=1")
os.remove('barnes-private/campaign-pilot.php')
print('Restricted delivery, rechecked consent, click separation and duplicate checks passed')
visit('second/sheridan',status=403)
assert 'Test shop' in visit('second/main')
visit('second/main',dict(email='test@example.org'))
ticket1=re.findall('key=([a-f0-9]{64})',open('mail.log').read())[-1]
visit('xframes/main&key='+ticket1,status=410)
visit('second&key='+ticket1,status=410)
target='second/main&key='+ticket1
# Disposable database migration after provisioning; never use this test on hosting.
dbq("ALTER TABLE barnesps_shop01.customers ADD COLUMN birthday VARCHAR(5) NOT NULL DEFAULT ''")
assert shop(b,device=t2)['birthday_supported'] is True
assert shop(a)['birthday_supported'] is False
visit(target)
assert dbq('SELECT COUNT(*) FROM barnesps_shop01.customers')=='0'
form1=dict(first='Example',last='Tester',location='sheridan',promo='yes',birthday='02/29')
visit(target,dict(form1,birthday='02/30'),422)
visit(target,form1)
assert dbq('SELECT birthday FROM barnesps_shop01.customers')=='02/29'
visit(target,form1,410)
assert dbq('SELECT location,subscribed FROM join_people WHERE shop=2')=='main\t1'
assert len(shop(b,'snapshot',device=t2)['records'])==1 and not shop(a,'snapshot')['records']
visit('second/main',dict(email='limit@example.org'))
limitkey=re.findall('key=([a-f0-9]{64})',open('mail.log').read())[-1]
assert 'mailing list is full' in visit('second/main&key='+limitkey,form1)
assert dbq("SELECT SUM(subscribed) FROM join_people WHERE shop=2")=='1'
dbq("DELETE FROM join_people WHERE email='limit@example.org'")
visit('second&leave=1',dict(email='test@example.org'))
ticket1=re.findall('key=([a-f0-9]{64})',open('mail.log').read())[-1]
visit('second&key='+ticket1,{})
assert dbq('SELECT subscribed FROM join_people WHERE shop=2')=='0'
visit('second/main',dict(email='test@example.org'))
key20=re.findall('key=([a-f0-9]{64})',open('mail.log').read())[-1]
assert dbq('SELECT subscribed FROM join_people WHERE shop=2')=='0'
visit('second/main&key='+key20,dict(form1,birthday=''))
assert dbq('SELECT birthday FROM barnesps_shop01.customers')=='02/29'
# Advance the disposable mail rate window before the fourth request.
dbq("UPDATE join_rates SET expires=UTC_TIMESTAMP()-INTERVAL 1 HOUR")
assert dbq('SELECT subscribed,review FROM join_people WHERE shop=2')=='1\t0'
visit('second&leave=1',dict(email='test@example.org'))
key20=re.findall('key=([a-f0-9]{64})',open('mail.log').read())[-1]
visit('second&key='+key20,{})
assert dbq('SELECT subscribed FROM join_people WHERE shop=2')=='0'
visit('second/main',dict(email='other@example.org'))
ticket1=re.findall('key=([a-f0-9]{64})',open('mail.log').read())[-1]
visit('second/main&key='+ticket1,dict(first='Example',last='Tester',birthday='12/31'))
assert dbq('SELECT SUM(review),SUM(subscribed) FROM join_people WHERE shop=2')=='1\t0'
def review(data,route='registrations'):return shop(b,route,data,t2)
assert review({})['count']==1 and shop(a,'registrations',{})['count']==0
addr='other@example.org'
assert shop(a,'registrations',dict(email=addr))==409
detail=review(dict(email=addr))
match=detail['matches'][0]
assert detail['birthday_supported'] is True and detail['profile']['birthday']=='12/31' and match['birthday']=='02/29'
def decide(action,**kw):return review(dict(action=action,email=addr,version=detail['version'],**kw),'decide')
assert decide('link',customer=match['id'],revision=55)==409
assert decide('link',customer=match['id'],revision=1,fields=['email','birthday'])['saved']
assert decide('dismiss')==409
assert dbq("SELECT email FROM barnesps_shop01.customers") == addr
assert dbq("SELECT birthday FROM barnesps_shop01.customers") == "12/31"
assert dbq("SELECT subscribed FROM join_people WHERE email='other@example.org'")=='0'
for action in ['dismiss','create']:
 dbq("UPDATE join_people SET review=1,customer=NULL WHERE email='other@example.org'")
 detail=review(dict(email=addr))
 assert decide(action)['saved']
 assert review({})['count']==0
assert dbq('SELECT COUNT(*) FROM barnesps_shop01.customers')=='2'
assert dbq('SELECT COUNT(*) FROM barnesps_shop01.change_log')=='3'
assert dbq("SELECT COUNT(*) FROM barnesps_shop01.customers WHERE birthday='12/31'")=='2'
assert all(r['data']['birthday']=='12/31' for r in shop(b,'snapshot',device=t2)['records'] if r['entity']=='customer')
# Authenticated desktop writes use the same dedicated birthday field.
birthday_row=next(r['data'] for r in shop(b,'snapshot',device=t2)['records'] if r['entity']=='customer')
birthday_update=dict(entity='customer',id=birthday_row['id'],base=birthday_row['revision'],mutation='birthday-update',fields=dict(birthday='02/30'))
assert shop(b,'save',birthday_update,t2)==422
birthday_update['fields']['birthday']='04/30'
assert shop(b,'save',birthday_update,t2)['revision']==birthday_row['revision']+1
birthday_update.update(base=birthday_row['revision']+1,mutation='birthday-clear',fields=dict(birthday=''))
assert shop(b,'save',birthday_update,t2)['revision']==birthday_row['revision']+2
assert dbq("SELECT birthday FROM barnesps_shop01.customers WHERE id='"+birthday_row['id']+"'")==''
print('Registration review tests passed')
dbq("DELETE FROM barnesps_shop01.change_log")
dbq("DELETE FROM barnesps_shop01.change_log WHERE device_id='online-signup'; DELETE FROM barnesps_shop01.customers WHERE source_id LIKE 'join:%';")
print('Verified shop signup isolation, replay, duplicate review, sync and opt-out')
for staff,device,name in [(a,token,'First'),(b,t2,'Second')]:
 data=dict(entity='customer',id='same',base=0,mutation='same',fields=dict(full_name=name))
 assert shop(staff,'save',data,device)['revision']==1
 assert shop(staff,'save',data,device)['revision']==1
for staff,device,name in [(a,token,'First'),(b,t2,'Second')]:
 records=shop(staff,'snapshot',device=device)['records']
 assert len(records)==1 and records[0]['data']['full_name']==name
def xf(mode='preview',confirm='IMPORT XFRAMES',password='test import only'):
 boundary=secrets.token_hex()
 parts=[]
 for k,v in dict(mode=mode,csrf=csrf(page),confirm=confirm,**{'pass':password}).items():
  parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode())
 parts.extend([f'--{boundary}\r\nContent-Disposition: form-data; name="snapshot"; filename="test.xft"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode(),open('sample.xft','rb').read(),f'\r\n--{boundary}--\r\n'.encode()])
 return u.urlopen(u.Request(url+'index.php?xframes_import=1',b''.join(parts),{'Cookie':cookie,'Content-Type':'multipart/form-data; boundary='+boundary})).read().decode()
assert 'Wrong passphrase' in xf(password='bad')
assert 'Preview again' in xf('commit')
preview=xf()
assert 'Included with warnings · 2' in preview and 'phone with xframes:1' in preview
assert 'Existing desktop customer shares name · 1' in preview
assert 'labeled by website ID · 1735' in preview and 'Check lateral direction (right finger 1)' in preview
assert 'Bowlers · 1051' in preview and 'Skipped for review · 3' in preview,preview[:800]
before=shop(a,'snapshot')
assert len(before['records'])==1
assert 'Preview again' in xf('commit','wrong')
xf()
out=xf('commit')
assert 'Import complete' in out,out[:800]
assert 'Preview again' in xf('commit')
snap=shop(a,'snapshot')
assert len(snap['records'])==6263
by_source={(r['entity'],r['data']['source_id']):r['data'] for r in snap['records'] if r['data'].get('source_id')}
assert by_source['ball','xframes:7']['customer_id']==by_source['customer','xframes:2001']['id']!=by_source['customer','xframes:1']['id']
assert by_source['ball','xframes:10']['model_name']=='Unnamed ball #10'
assert ('ball','xframes:3') not in by_source
assert len([r for r in snap['records'] if r['entity']=='layout' and r['data']['ball_id']==by_source['ball','xframes:10']['id']])==2
assert snap['records'][-1]['data']['measurements']['fingers'][0]['values'][2]=='1/4 Reverse'
assert len(shop(b,'snapshot',device=t2)['records'])==1
cursor=before['cursor']
total=0
while True:
 changes=shop(a,'changes&cursor='+cursor)
 total+=len(changes['records'])
 cursor=changes['cursor']
 if not changes['more']:break
assert total==6262 and cursor==snap['cursor']
customer=next(r['data'] for r in snap['records'] if r['data'].get('source_id')=='xframes:1')
assert shop(a,'save',dict(entity='customer',id=customer['id'],base=1,mutation='edit-test',fields=dict(full_name='Edited')))['revision']==2
assert 'No new eligible records' in xf()
assert any(r['data'].get('full_name')=='Edited' for r in shop(a,'snapshot')['records'])
def summary(shop_id,key=None):
 data=p.urlencode(dict(shop=shop_id,csrf=csrf(page) if key is None else key)).encode()
 try:return u.urlopen(u.Request(url+'index.php?summary=1',data,{'Cookie':cookie})).read().decode()
 except u.HTTPError as e:return e.code
assert summary(1,'wrong')==403 and summary(9999)==404
report=summary(1)
assert 'Verified' in report and '1,052' in report and '1,737' in report and '3,474' in report,report[:600]
assert '1 SKU · 2 units' in report and 'Registered computers · 1' in report and 'v0.6.0-beta.1' in report
assert 'Edited' not in report and 'xframes:10' not in report and '1,052' not in summary(2)
assert 'Update available' in report and session()['latest']=='0.6.0-beta.9'
def installer(ticket,expected,platform=''):
 payload=json.dumps(dict(ticket=ticket,platform=platform)).encode()
 try:r=u.urlopen(u.Request('http://127.0.0.1:18993/download/installer.php',payload,{'Content-Type':'application/json'}))
 except u.HTTPError as e:r=e
 assert r.status==expected,(r.status,expected)
 if expected==200:assert r.read()==b'demo'
manual=re.search(r'upgrade.php#([^"]+)',report)[1]
installer(manual,200,'windows')
installer(manual,403,'intel')
installer(manual+'x',403,'windows')
import hmac,hashlib
expired='1.manual.1.'+'a'*24
expired+='.'+hmac.new(hashlib.sha256(b'ci only').digest(),('bps-update-v1:0.6.0-beta.9:'+expired).encode(),'sha256').hexdigest()
installer(expired,403,'windows')
assert session(action='updates',file='bad')==400
assert session(secret=secrets.token_hex(32),action='updates',file='XFrames-Setup.exe')==403
release=session(action='updates',file='XFrames-Setup.exe')['release']
assert release['digest']=='sha256:'+hashlib.sha256(b'demo').hexdigest()
assert release['file']=='XFrames-Setup.exe'
branded=session(action='updates',file='BPS-Setup.exe')['release']
assert branded['file']=='BPS-Setup.exe' and branded['digest']==release['digest'] and branded['size']==release['size']
installer(branded['ticket'],200)
installer(release['ticket'],200)
installer(release['ticket'],403,'apple')
fixture='downloads/barnes-private/installers/0.6.0-beta.9/BPS-Setup.exe'
with open(fixture,'wb') as f:f.write(b'bad!')
installer(release['ticket'],503)
with open(fixture,'wb') as f:f.write(b'demo')
print('Licensed update and manual link passed')
print('XFrames import, 6263 record snapshot, incremental sync and safe replay passed')
assert 'Changes saved' in second('save',enabled=1,seats=2,inventory=1)
newcode=re.search('BPS-[0-9A-F]{32}',second('issue',label='Guided PC'))[0]
client=secrets.token_hex(32)
def wizard(action='preview',**args):return session(secret=client,action=action,setupCode=newcode,**args)
def download(expected,key=newcode,platform='windows',origin='https://updates.barnesproshopsystems.com'):
 try:
  r=u.urlopen(u.Request('http://127.0.0.1:18993/download/',p.urlencode(dict(key=key,platform=platform)).encode(),{'Origin':origin}),timeout=8)
 except u.HTTPError as e:r=e
 body=r.read()
 assert r.status==expected and key.encode() not in body,(r.status,expected)
 if expected==200:assert body==b'demo' and 'BPS-Setup.exe' in r.headers['Content-Disposition']
assert b'Choose your computer' in u.urlopen('http://127.0.0.1:18993/download/').read()
assert u.urlopen('http://127.0.0.1:18993/download/').headers['Referrer-Policy']=='same-origin'
info=json.load(u.urlopen('http://127.0.0.1:18993/download/?availability=1'))
assert info==dict(version='0.6.0-beta.9',notes='CI',platforms=dict(windows=dict(available=True,version='0.6.0-beta.9',bytes=4)))
assert b'value="windows" checked' in u.urlopen('http://127.0.0.1:18993/download/?platform=windows').read()
download(403,origin='https://unrelated.invalid')
download(403,origin='null')
download(404,platform='../other')
download(404,platform='intel')
download(400,key='bad-secret')
download(403,key='BPS-'+secrets.token_hex(16).upper())
download(200)
download(200)
assert session(secret=client)==403
preview=wizard()
assert preview['locations']==['Test'] and preview['business']=='shop-2'
assert session(secret=client)==403
newstaff=secrets.token_hex(32)
args=dict(person='Pilot',site=0,staff=newstaff,**{k:preview[k] for k in ['shop','business','locations']})
assert wizard('enroll',**dict(args,business='xframes'))==409
for _ in range(2):assert wizard('enroll',**args)['action']=='enroll'
assert wizard('enroll',**dict(args,staff=secrets.token_hex(32)))==409
download(403)
print('Private downloads passed, no activation consumed, used key denied')
assert shop(newstaff,device=client)['business_id']=='shop-2'
assert shop(newstaff,device=token)==403
assert session(secret=client,action='feedback',kind='Idea',message='<test>')['action']=='feedback'
assert '&lt;test&gt;' in portal()
assert session(secret=client,action='feedback',kind='Idea',message='z'*191)==400
def archive():
 html=second('archiveShop',archive_name='Second Shop',confirm_archive=1)
 assert 'Archived shops (1)' in html and 'id="shop-2"' not in html
 return re.search('name="receipt" value="([a-f0-9]+)"',html)[1]
assert 'Check the shop' in second('archiveShop',archive_name='Wrong',confirm_archive=1)
assert 'Archive changed' in second('deleteShop',confirm_delete=1,exact_name='Second Shop')
ticket=archive()
assert summary(2)==404
assert shop(b,device=t2)==403 and session(secret=t2)['state']=='suspended'
assert 'Restore this archived' in second('save',enabled=1,seats=2)
assert 'Restore this archived' in second('enableCloud')
assert 'Restored Second Shop' in second('restoreShop',receipt=ticket)
assert session(secret=t2)['state']=='suspended'
assert 'Changes saved' in second('save',enabled=1,seats=2,inventory=1)
assert shop(b,device=t2)==403
assert 'Changes saved' in second('enableCloud')
assert shop(b,device=t2)['business_id']=='shop-2'
assert 'Changes saved' in second('pauseCloud')
assert 'Paused' in summary(2)
assert wizard()==409
assert shop(b,device=t2)==403
assert shop(a)['business_id']=='xframes'
newticket=archive()
def delete(name='Second Shop',receipt=newticket):
 return second('deleteShop',exact_name=name,confirm_delete=1,receipt=receipt)
assert 'Archive changed' in delete(receipt=ticket)
assert 'Type the exact' in delete('second shop')
assert 'Type the exact' in second('deleteShop',exact_name='Second Shop',receipt=newticket)
def reg(sql):
 return subprocess.check_output(['mysql','-N','-uroot','barnesps_management','-e',sql],env=dict(os.environ,MYSQL_PWD='root')).decode().strip()
reg('CREATE TABLE deletion_blocker (shop INT UNSIGNED PRIMARY KEY, FOREIGN KEY(shop) REFERENCES pilot_shops(id)); INSERT INTO deletion_blocker VALUES(2)')
assert 'No changes saved' in delete()
assert session(secret=t2)['state']=='suspended'
assert reg('SELECT COUNT(*) FROM cloud_access WHERE business_id="shop-2"')=='2'
reg('DROP TABLE deletion_blocker')
assert 'Deleted registration for Second Shop' in delete()
assert session(secret=t2)==403 and shop(b,device=t2)==403
assert reg('SELECT COUNT(*) FROM barnesps_shop01.customers')=='1'
assert reg('SELECT COUNT(*) FROM pilot_shops WHERE id=2')=='0'
assert reg('SELECT COUNT(*) FROM cloud_access WHERE business_id="shop-2"')=='0'
assert reg('SELECT COUNT(*) FROM pilot_devices WHERE shop=2')=='0'
assert shop(a)['business_id']=='xframes'
assert 'Third shop' in portal(dict(csrf=csrf(page),op='create',name='Third shop'))
assert 'Database reserved' in portal(dict(csrf=csrf(page),op='provision',id=3,database_key='barnesps_shop01',confirm_setup=1,location='Test'))
print('Archive, restore, stale forms, rollback, deletion, isolation and database reservation passed')
print('Provisioning, stock permissions, staff/device binding, tenant routing, offline replay and pause passed')
from datetime import datetime,timezone,timedelta
today=datetime.now(timezone.utc).date()
def change(plan,cycle,**kw):return post('save',enabled=1,seats=1,package_name=plan,cycle=cycle,**kw)
assert 'last paid day' in change('core','monthly')
assert 'Changes saved' in change('core','monthly',expires=str(today),marketing=1)
assert session()['modules']==[]
assert 'ends today' in portal()
assert 'Changes saved' in change('professional','annual',expires=str(today+timedelta(days=365)))
assert session()['modules']==['pos','inventory']
assert str(today+timedelta(days=29)) in change('complete','trial')
assert session()['modules']==['pos','inventory','marketing']
assert 'permanent founding slot' in change('complete','founding',expires=str(today))
assert 'Founding shop #1' in change('complete','founding',expires=str(today),confirm_founder=1)
assert 'Founding shop #1' in change('complete','founding',expires=str(today))
assert 'Founding rate ends' in change('complete','founding',expires='2099-01-01')
post('save',enabled=1,seats=1,marketing=1)
assert session()['modules']==['marketing']
assert 'computer slots' in post('issue',label='Extra')
post('save',seats=1)
assert session()['state']=='suspended' and shop(a)==403
installer(release['ticket'],403)
assert session(action='updates',file='XFrames-Setup.exe')==403
post('save',enabled=1,seats=1,expires='2001-01-01')
assert session()['state']=='expired'
post('revoke',device=1)
assert session()['state']=='revoked'
PY
node -e "const p=require('./packet.json'),c=require('crypto');if(!c.verify(null,Buffer.from(p.payload),{key:Buffer.concat([Buffer.from('302a300506032b6570032100','hex'),Buffer.from(p.key,'base64')]),format:'der',type:'spki'},Buffer.from(p.signature,'base64')))process.exit(1)"
echo 'Admin, registration, device limits, suspension, expiry, revocation and signed response passed'
php barnes-private/nightly.php
MYSQL_PWD=root mysql -uroot <<SQL
CREATE DATABASE barnesps_recovery;
CREATE USER 'barnesps_recovery'@'localhost' IDENTIFIED BY '$shop01';
GRANT ALL ON barnesps_recovery.* TO 'barnesps_recovery'@'localhost';
SQL
echo '<?php return getenv("shop01");' > barnes-private/recovery-password.php
copy=$(basename "$(ls barnes-private/backups/1/*.bps | head -1)")
restore(){ php barnes-private/nightly.php restore 1 "$copy" "$1"; }
if restore RESTORE-shop-2; then exit 1; fi
restore RESTORE-xframes
if restore RESTORE-xframes; then exit 1; fi
MYSQL_PWD=root mysql -uroot -N -e "SELECT location_id FROM barnesps_recovery.shop_stock" | grep sheridan
echo 'Isolated recovery passed'

