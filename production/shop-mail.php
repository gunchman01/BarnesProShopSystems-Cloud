<?php
declare(strict_types=1);
function mailDefaults():array{return ['mode'=>'managed','host'=>'','port'=>587,'sender'=>'','login'=>'','name'=>'','replyTo'=>''];}
function mailInput(array $in):array {
 $c=mailDefaults();
 foreach(['mode'=>10,'host'=>253,'sender'=>254,'login'=>254,'name'=>120,'replyTo'=>254] as $k=>$max){
  $v=$in[$k]??'';
  if(!is_string($v)||strlen($v)>$max||preg_match('/[[:cntrl:]]/',$v))throw new DomainException('mail_fields');
  $c[$k]=trim($v);
 }
 if(!in_array($c['mode'],['managed','custom'],true))throw new DomainException('mail_fields');
 if($c['replyTo']!==''&&!filter_var($c['replyTo'],FILTER_VALIDATE_EMAIL))throw new DomainException('mail_fields');
 if($c['mode']==='managed')return array_replace(mailDefaults(),['name'=>$c['name'],'replyTo'=>$c['replyTo']]);
 $c['host']=strtolower($c['host']);
 $c['port']=filter_var($in['port']??null,FILTER_VALIDATE_INT);
 // DNS host only; no URL, numeric address, host list, socket path or arbitrary port.
 if(!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',$c['host'])
 ||!in_array($c['port'],[465,587],true)||!filter_var($c['sender'],FILTER_VALIDATE_EMAIL)||$c['login']==='')throw new DomainException('mail_fields');
 return $c;
}
function mailPublicIp(string $ip):bool{
 if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE))return false;
 if(defined('FILTER_FLAG_GLOBAL_RANGE')&&!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|constant('FILTER_FLAG_GLOBAL_RANGE')))return false;
 $a=explode('.',$ip);$x=(int)$a[0];$y=(int)$a[1];$z=(int)$a[2];
 return !($x===0||$x===10||$x===127||$x>=224||($x===100&&$y>=64&&$y<=127)||($x===169&&$y===254)||($x===172&&$y>=16&&$y<=31)||($x===192&&($y===168||($y===0&&in_array($z,[0,2],true))||($y===88&&$z===99)))||($x===198&&($y===18||$y===19||($y===51&&$z===100)))||($x===203&&$y===0&&$z===113));
}
function mailResolve(string $host,?callable $resolver=null):string{
 $ips=($resolver??static fn($h)=>gethostbynamel($h))($host.'.');
 if(!is_array($ips)||!$ips)throw new DomainException('mail_host');
 foreach($ips as $ip)if(!is_string($ip)||!mailPublicIp($ip))throw new DomainException('mail_host');
 return $ips[0]; // Pin the validated IPv4 in the transport; TLS still verifies the original DNS hostname.
}
function mailKey(string $private):string{
 $path=$private.'shop-mail-key.php';if(!is_readable($path))throw new DomainException('mail_key');
 ob_start();try{$key=require $path;}catch(Throwable $e){throw new DomainException('mail_key');}finally{ob_end_clean();}
 if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)||!function_exists('openssl_encrypt'))throw new DomainException('mail_key');
 return hex2bin($key);
}
function mailSeal(string $password,string $key,int $shop,string $biz):string{
 $iv=random_bytes(12);$tag='';$c=openssl_encrypt($password,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,"bps-mail:$shop:$biz",16);
 if($c===false||strlen($tag)!==16)throw new DomainException('mail_key');
 return $iv.$tag.$c;
}
function mailOpen(string $cipher,string $key,int $shop,string $biz):string{
 if(strlen($cipher)<29)throw new DomainException('mail_key');
 $v=openssl_decrypt(substr($cipher,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($cipher,0,12),substr($cipher,12,16),"bps-mail:$shop:$biz");
 if($v===false)throw new DomainException('mail_key');return $v;
}
function mailRow(PDO $db,int $shop,string $biz,bool $allowMissing=false):?array{
 try{$q=$db->prepare('SELECT * FROM shop_mail_settings WHERE shop=? AND business_id=?');$q->execute([$shop,$biz]);return $q->fetch(PDO::FETCH_ASSOC)?:null;}
 catch(PDOException $e){if((int)($e->errorInfo[1]??0)===1146){if($allowMissing)return null;throw new DomainException('mail_schema');}throw $e;}
}
function mailConfig(?array $row):array{
 return $row?mailInput(json_decode($row['config_json'],true,8,JSON_THROW_ON_ERROR)):mailDefaults();
}
function mailView(?array $row):array{
 $c=mailConfig($row);return $c+['revision'=>(int)($row['revision']??0),'hasPassword'=>!empty($row['secret']),'verified'=>$c['mode']==='managed'||($row&&$row['verified_revision']!==null&&(int)$row['verified_revision']===(int)$row['revision'])];
}
function mailSave(PDO $db,string $private,int $shop,string $biz,array $in):array{
 $c=mailInput($in);$password=$in['password']??'';
 if(!is_string($password)||strlen($password)>1024||strpbrk($password,"\r\n\0")!==false)throw new DomainException('mail_fields');
 $db->beginTransaction();
 try{
  if(!rows($db,'SELECT id FROM pilot_shops WHERE id=? AND enabled=1 AND (expires IS NULL OR expires>=UTC_DATE()) FOR UPDATE',[$shop]))throw new DomainException('mail_denied');
  $old=mailRow($db,$shop,$biz);
  if(!is_int($in['revision']??null)||$in['revision']!==(int)($old['revision']??0))throw new DomainException('mail_changed');
  $secret=null;
  if($c['mode']==='custom'){
   $key=mailKey($private);
   // Resolve now as well as on every connection. Never store a private/invalid SMTP destination.
   mailResolve($c['host']);
   $previous=mailConfig($old);
   if($password!=='')$secret=mailSeal($password,$key,$shop,$biz);
   elseif($old&&!empty($old['secret'])&&$previous['mode']==='custom'&&$previous['host']===$c['host']&&$previous['port']===$c['port']&&$previous['login']===$c['login'])$secret=$old['secret'];
   else throw new DomainException('mail_password');
  }
  $json=json_encode($c,JSON_THROW_ON_ERROR);
  if($old)$db->prepare('UPDATE shop_mail_settings SET config_json=?,secret=?,revision=revision+1,verified_revision=NULL,updated_utc=UTC_TIMESTAMP() WHERE shop=? AND business_id=?')->execute([$json,$secret,$shop,$biz]);
  else $db->prepare('INSERT INTO shop_mail_settings(shop,business_id,config_json,secret) VALUES(?,?,?,?)')->execute([$shop,$biz,$json,$secret]);
  $row=mailRow($db,$shop,$biz);$db->commit();return mailView($row);
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function mailReserveTest(PDO $db,int $shop):void{
 $db->beginTransaction();
 try{
  if(!rows($db,'SELECT id FROM pilot_shops WHERE id=? AND enabled=1 AND (expires IS NULL OR expires>=UTC_DATE()) FOR UPDATE',[$shop]))throw new DomainException('mail_denied');
  $n=(int)(rows($db,'SELECT attempts FROM shop_mail_tests WHERE shop=? AND day_utc=UTC_DATE()',[$shop])[0]['attempts']??0);
  if($n>=10)throw new DomainException('mail_test_limit');
  $db->prepare('INSERT INTO shop_mail_tests(shop,day_utc,attempts) VALUES(?,UTC_DATE(),1) ON DUPLICATE KEY UPDATE attempts=attempts+1')->execute([$shop]);$db->commit();
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function mailTransportOptions(array $c,?callable $resolver=null):array{
 return ['ip'=>mailResolve($c['host'],$resolver),'port'=>$c['port'],'encryption'=>$c['port']===465?'ssl':'tls','ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false,'peer_name'=>$c['host'],'SNI_enabled'=>true]];
}
function shopMailer(PDO $db,string $private,int $shop,string $biz,string $name,bool $test=false,?array $row=null){
 $row=$row??mailRow($db,$shop,$biz,true);$c=mailConfig($row);
 $name=$c['name']!==''?$c['name']:trim(preg_replace('/[[:cntrl:]]/',' ',$name));
 if($c['mode']==='managed'){
  require_once $private.'signup-smtp.php';$m=signupMailer();$m->setFrom($m->From,$name);
 }else{
  if(!$test&&!mailView($row)['verified'])throw new DomainException('mail_unverified');
  $transport=mailTransportOptions($c);
  $password=mailOpen($row['secret']??'',mailKey($private),$shop,$biz);
  foreach(['Exception','SMTP','PHPMailer'] as $file)require_once $private.'join-mailer/'.$file.'.php';
  $m=new \PHPMailer\PHPMailer\PHPMailer(true);
  $m->isSMTP();$m->Host=$transport['ip'];$m->Port=$transport['port'];$m->SMTPSecure=$transport['encryption'];
  $m->SMTPAutoTLS=false;$m->SMTPAuth=true;$m->Username=$c['login'];$m->Password=$password;
  $m->Timeout=8;$m->getSMTPInstance()->Timelimit=12;$m->SMTPDebug=0;$m->CharSet='UTF-8';$m->Encoding='base64';
  $m->SMTPOptions=['ssl'=>$transport['ssl']];
  $m->setFrom($c['sender'],$name);
 }
 if($c['replyTo']!=='')$m->addReplyTo($c['replyTo'],$name);
 return $m;
}
function shopMailRoute(PDO $db,string $private,array $user,array $in):never{
 $shop=(int)$user['shop'];$biz=$user['business_id'];$op=$in['op']??'';
 // The surrounding production API already authenticates an active shop device and staff assignment.
 // SMTP is available to Core; marketing campaign routes retain their own license gate.
 if(!rows($db,'SELECT id FROM pilot_shops WHERE id=? AND enabled=1 AND (expires IS NULL OR expires>=UTC_DATE())',[$shop]))reply(403,['error'=>'mail_denied']);
 try{
  if($op==='read')reply(200,mailView(mailRow($db,$shop,$biz)));
  if($op==='save')reply(200,mailSave($db,$private,$shop,$biz,$in));
  if(!in_array($op,['connection','test'],true))reply(400,['error'=>'bad_request']);
  $row=mailRow($db,$shop,$biz);$c=mailConfig($row);
  if(!is_int($in['revision']??null)||$in['revision']!==(int)($row['revision']??0))throw new DomainException('mail_changed');
  $target=$c['sender'];
  if($op==='test'&&$c['mode']==='managed'){
   $file=$private.'campaign-test.php';$targets=is_readable($file)?require $file:[];
   $target=$targets[$biz]??'';
  }
  if($op==='test'&&!filter_var($target,FILTER_VALIDATE_EMAIL))throw new DomainException('mail_test_address');
  mailReserveTest($db,$shop);
  $m=shopMailer($db,$private,$shop,$biz,$user['business_name'],true,$row);
  if($op==='connection'){
   try{if(!$m->smtpConnect())throw new RuntimeException();}finally{$m->smtpClose();}
   reply(200,['connected'=>true]);
  }
  $m->addAddress($target);$m->Subject='BPS email settings test';$m->Body='Your pro shop email delivery test. No marketing messages were sent.';
  if(!$m->send())throw new RuntimeException();
  if($c['mode']==='custom')$db->prepare('UPDATE shop_mail_settings SET verified_revision=revision WHERE shop=? AND business_id=? AND revision=?')->execute([$shop,$biz,$row['revision']]);
  reply(200,['accepted'=>true,'target'=>$target,'settings'=>mailView(mailRow($db,$shop,$biz))]);
 }catch(DomainException $e){
  $code=$e->getMessage();$known=['mail_fields','mail_key','mail_host','mail_password','mail_schema','mail_denied','mail_changed','mail_test_limit','mail_test_address','mail_unverified'];
  reply(match($code){'mail_denied'=>403,'mail_changed'=>409,'mail_test_limit'=>429,'mail_key','mail_schema'=>503,default=>422},['error'=>in_array($code,$known,true)?$code:'mail_failed']);
 }catch(Throwable $e){reply(502,['error'=>'mail_failed']);}
}
