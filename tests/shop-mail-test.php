<?php
declare(strict_types=1);
require __DIR__.'/../production/shop-mail.php';
function check($ok,$label){if(!$ok)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";}
function denied(callable $fn,string $expected):void{try{$fn();throw new RuntimeException('Unexpected success');}catch(DomainException $e){check($e->getMessage()===$expected,$expected);}}
$c=mailInput(['mode'=>'custom','host'=>'SMTP.example.com','port'=>587,'sender'=>'shop@example.com','login'=>'user','replyTo'=>'reply@example.com','name'=>'Test Shop']);
check($c['host']==='smtp.example.com'&&$c['port']===587,'Host and port normalization');
foreach(['127.0.0.1','smtp.example.com:25','smtp.example.com;other.example.com','https://smtp.example.com','localhost','123.123.123.123'] as $host)denied(fn()=>mailInput(array_replace($c,['host'=>$host])),'mail_fields');
denied(fn()=>mailInput(array_replace($c,['port'=>25])),'mail_fields');
denied(fn()=>mailInput(array_replace($c,['sender'=>"shop@example.com\r\nBcc:bad@example.com"])),'mail_fields');
foreach(['127.0.0.1','10.1.2.3','169.254.169.254','192.168.1.1','172.18.1.2','100.64.0.1','192.0.2.1','198.18.0.1','198.51.100.8','203.0.113.1','224.2.1.3','::1','::ffff:8.8.8.8'] as $ip)check(!mailPublicIp($ip),'Blocked non-public IP '.$ip);
denied(fn()=>mailResolve($c['host'],fn()=>['8.8.8.8','127.0.0.1']),'mail_host');
$t=mailTransportOptions($c,fn()=>['8.8.8.8']);check($t['ip']==='8.8.8.8'&&$t['ssl']['peer_name']===$c['host']&&$t['ssl']['verify_peer']&&$t['ssl']['verify_peer_name']&&!$t['ssl']['allow_self_signed']&&$t['encryption']==='tls','Pinned public IPv4, certificate hostname and STARTTLS');
check(mailTransportOptions(array_replace($c,['port'=>465]),fn()=>['8.8.4.4'])['encryption']==='ssl','Implicit TLS');
$key=random_bytes(32);$secret=mailSeal('fictional SMTP secret',$key,5,'fixture');check($secret!=='fictional SMTP secret'&&mailOpen($secret,$key,5,'fixture')==='fictional SMTP secret','Encrypted password roundtrip');
denied(fn()=>mailOpen($secret,$key,6,'fixture'),'mail_key');denied(fn()=>mailOpen($secret,$key,5,'other'),'mail_key');denied(fn()=>mailOpen($secret,random_bytes(32),5,'fixture'),'mail_key');
$row=['config_json'=>json_encode($c),'secret'=>$secret,'revision'=>2,'verified_revision'=>1];
$v=mailView($row);check($v['hasPassword']&&!$v['verified']&&!isset($v['secret'])&&!isset($v['password']),'Only password-present flag returned; stale verification rejected');
$row['verified_revision']=2;check(mailView($row)['verified'],'Verified revision accepted');
check(mailView(null)['mode']==='managed','Existing shops default to managed');
check(mailInput(['mode'=>'managed','host'=>'127.0.0.1','port'=>25])['host']==='','Managed mode discards custom credentials');
