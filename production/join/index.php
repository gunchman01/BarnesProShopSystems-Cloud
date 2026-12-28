<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; img-src https: data:; script-src 'self'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
header('X-Content-Type-Options: nosniff');
function endPage(string $msg,int $code=200):never{
 if(!headers_sent())http_response_code($code);
 exit('<p>'.h($msg).'</p>');
}
function h($s){return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function q($db,$sql,...$args){$st=$db->prepare($sql);$st->execute($args);return $st;}
function field($k,$max=100){
 $v=$_POST[$k]??'';
 if(!is_string($v)||strlen($v)>$max||preg_match('/[[:cntrl:]]/',$v))endPage('Please check your entries.',422);
 return trim($v);
}
set_exception_handler(function($e){error_log('Signup error at line '.$e->getLine());endPage('Registration temporarily unavailable. Please contact your pro shop.',503);});
if(!in_array($_SERVER['HTTPS']??'',['on','1'],true))endPage('HTTPS required.',403);
$private=dirname(__DIR__,2).'/barnes-private/';
require $private.'tenant.php';
require $private.'join-brand.php';
$cfg=require $private.'production.php';
$db=new PDO('mysql:host=localhost;dbname=barnesps_management;charset=utf8mb4','barnesps_management',$cfg['password'],[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$path=$_GET['path']??'';
if(!is_string($path)||!preg_match('~^([a-z0-9-]{1,54})(?:/([a-z0-9-]{1,36}))?$~D',$path,$parts))endPage('Check the signup link.',404);
$fixed=$parts[2]??'';
$post=$_SERVER['REQUEST_METHOD']==='POST';
if($post)$db->beginTransaction();
$p=q($db,"SELECT j.*,b.database_key,s.name,(s.enabled=1 AND (s.expires IS NULL OR s.expires>=UTC_DATE()) AND c.online=1 AND b.enabled=1 AND j.enabled=1) AS live
FROM join_pages j JOIN pilot_shops s ON s.id=j.shop JOIN cloud_shops c ON c.shop=s.id AND c.business_id=j.business
JOIN businesses b ON b.id=c.business_id JOIN bps_registry r ON r.singleton=1 AND r.environment_name='production' AND r.schema_version=1
WHERE j.slug=?".($post?' FOR UPDATE':''),$parts[1])->fetch();
if(!$p)endPage('Check your shop link.',404);
$id=$p['shop'];
$brand=branding(json_decode($p['brand'],true));
$places=q($db,'SELECT id,location_name FROM locations WHERE business_id=? AND enabled=1',$p['business'])->fetchAll(PDO::FETCH_KEY_PAIR);
$base='https://api.barnesproshopsystems.com/join/?path=';
$public='https://barnesproshopsystems.com/join/'.$path;
$token=$_GET['key']??'';
$link=null;
if($token!==''){
 if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))endPage('Invalid link.',400);
 $link=q($db,'SELECT * FROM join_links WHERE token=? AND shop=? AND expires>UTC_TIMESTAMP()'.($post?' FOR UPDATE':''),hash('sha256',$token),$id)->fetch();
 if(!$link||$link['location']!==$fixed)endPage('Link expired or already used. Request a fresh link from your shop.',410);
}
$leave=$link?$link['purpose']==='leave':isset($_GET['leave']);
if(!$leave&&(!$p['live']||!$places||($fixed&&!isset($places[$fixed]))||($cfg['writes']??false)!==true))endPage('Signup is currently closed for this shop.',403);
if($post&&!$link){
 $email=strtolower(field('email',254));
 if(!filter_var($email,FILTER_VALIDATE_EMAIL)||field('fax')!=='')endPage('Check your email address.',422);
 foreach(['join_links','join_rates'] as $table)q($db,"DELETE FROM $table WHERE expires<UTC_TIMESTAMP() LIMIT 200");
 foreach([[$email,3],[$_SERVER['REMOTE_ADDR'],20],['shop',100]] as [$name,$limit]){
  $bucket=hash('sha256',$id.'|'.$name.'|'.gmdate('YmdH'));
  q($db,'INSERT INTO join_rates VALUES(?,1,UTC_TIMESTAMP()+INTERVAL 1 HOUR) ON DUPLICATE KEY UPDATE n=n+1',$bucket);
  if(q($db,'SELECT n FROM join_rates WHERE bucket=?',$bucket)->fetchColumn()>$limit)endPage('Please try again later.',429);
 }
 $key=bin2hex(random_bytes(32));
 q($db,'INSERT INTO join_links VALUES(?,?,?,?,?,UTC_TIMESTAMP()+INTERVAL 30 MINUTE)',hash('sha256',$key),$id,$email,$leave?'leave':'join',$fixed);
 $db->commit();
 $verb=$leave?'unsubscribe from shop emails':'finish registration';
 $msg="You requested a link to $verb at ".$p['name'].".\n\n".$base.$path.'&key='.$key."\n\nThis link expires in 30 minutes. If you did not request this, ignore this email.";
 if(!mail($email,'Barnes Pro Shop Systems | Verify your email',$msg,"From: Barnes Pro Shop Systems <gbarnes@barnesproshopsystems.com>\r\nContent-Type: text/plain; charset=UTF-8"))endPage('Email unavailable. Please contact your shop.',503);
 $sent=true;
}
if($post&&$link){
 $email=$link['email'];
 $loc=$fixed;
 $old=q($db,'SELECT * FROM join_people WHERE shop=? AND email=? FOR UPDATE',$id,$email)->fetch();
 if($leave){
  q($db,'UPDATE join_people SET subscribed=0,removed=UTC_TIMESTAMP() WHERE shop=? AND email=?',$id,$email);
  $event='unsubscribe';
 }else{
  $loc=$fixed?:field('location',36);
  if(!isset($places[$loc]))endPage('Choose a location.',422);
  $name=trim(field('first',90).' '.field('last',90));
  $phone=field('phone',48);$birthday=field('birthday',5);$hand=field('hand',5);
  if(!field('first')||!field('last')||!in_array($hand,['','Left','Right'],true)||($birthday&&(!preg_match('~^(\d\d)/(\d\d)$~D',$birthday,$m)||!checkdate((int)$m[1],(int)$m[2],2000))))endPage('Check your name, hand and birthday (MM/DD).',422);
  $opt=field('promo')==='yes';
  $full=$opt&&!($old['subscribed']??false)&&$p['subscriber_limit']>0&&q($db,'SELECT COUNT(*) FROM join_people WHERE shop=? AND subscribed=1',$id)->fetchColumn()>=$p['subscriber_limit'];
  if($full)$opt=false;
  $profile=json_encode(compact('name','phone','birthday','hand'),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
  $c=tenant($p['database_key']);
  $c->beginTransaction();
  if(!q($c,'SELECT singleton FROM sync_lock WHERE singleton=1 FOR UPDATE')->fetchColumn())throw new RuntimeException();
  verifyTenant($c,$p['business']);
  $birthdaySupported=(bool)q($c,"SHOW COLUMNS FROM customers LIKE 'birthday'")->fetch();
  $digits=preg_replace('/\D/','',$phone);
  $src='join:'.hash('sha256',$id.'|'.$email);
  $found=q($c,"SELECT id,source_id,full_name,email,phone,deleted_utc".($birthdaySupported?",birthday":"")." FROM customers WHERE source_id=? OR LOWER(TRIM(email))=? OR LOWER(TRIM(full_name))=LOWER(?) OR (?<>'' AND REGEXP_REPLACE(phone,'[^0-9]','')=?) LIMIT 2",$src,$email,$name,$digits,$digits)->fetchAll();
  $review=0;$customer=null;
  if(!$found&&!$old){
   $customer=bin2hex(random_bytes(16));
   $notes='Online signup · '.$places[$loc].($birthday?' · Birthday '.$birthday:'').($hand?' · '.$hand.' handed':'');
   if($birthdaySupported)q($c,'INSERT INTO customers(id,source_id,full_name,email,phone,notes,birthday) VALUES(?,?,?,?,?,?,?)',$customer,$src,$name,$email,$phone,$notes,$birthday);
   else q($c,'INSERT INTO customers(id,source_id,full_name,email,phone,notes) VALUES(?,?,?,?,?,?)',$customer,$src,$name,$email,$phone,$notes);
   q($c,"INSERT INTO change_log(mutation_id,device_id,staff_id,entity,record_id,revision,operation) VALUES(?,'online-signup','signup','customer',?,1,'upsert')",bin2hex(random_bytes(16)),$customer);
  }elseif(count($found)===1&&$found[0]['deleted_utc']===null&&strtolower(trim($found[0]['email']))===$email&&$found[0]['full_name']===$name&&(!$phone||$phone===$found[0]['phone'])){
   $customer=$found[0]['id'];
   if($birthdaySupported&&$birthday!==''&&$birthday!==$found[0]['birthday']){
    if($found[0]['birthday']===''){
     q($c,'UPDATE customers SET birthday=?,revision=revision+1 WHERE id=?',$birthday,$customer);
     q($c,"INSERT INTO change_log(mutation_id,device_id,staff_id,entity,record_id,revision,operation) SELECT ?,'online-signup','signup','customer',id,revision,'upsert' FROM customers WHERE id=?",bin2hex(random_bytes(16)),$customer);
    }else{$review=1;$customer=null;}
   }
  }else $review=1;
  $c->commit();
  q($db,'INSERT INTO join_people(shop,email,location,customer,review,profile,subscribed,verified,opted) VALUES(?,?,?,?,?,?,?,UTC_TIMESTAMP(),IF(?,UTC_TIMESTAMP(),NULL)) ON DUPLICATE KEY UPDATE location=VALUES(location),customer=VALUES(customer),review=VALUES(review),profile=VALUES(profile),verified=UTC_TIMESTAMP(),subscribed=IF(VALUES(subscribed),1,subscribed),opted=COALESCE(VALUES(opted),opted),removed=IF(VALUES(subscribed),NULL,removed)',$id,$email,$loc,$customer,$review,$profile,(int)$opt,(int)$opt);
  $event=$opt?'email-opt-in-v1':'registered';
 }
 q($db,'INSERT INTO join_events(shop,email,location,event_type,occurred) VALUES(?,?,?,?,UTC_TIMESTAMP())',$id,$email,$loc,$event);
 q($db,'DELETE FROM join_links WHERE shop=? AND email=?', $id,$email);
 $db->commit();
 $done=true;
}
?>
<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=h($p['name'])?> · Customer signup</title>
<style>
*{box-sizing:border-box}body{--accent:<?=$brand['color']?>;margin:0;background:radial-gradient(ellipse at top,#153553,#07101f 72%);min-height:100vh;color:#f6faff;font:17px/1.5 system-ui;padding:6vh 16px}main{max-width:550px;margin:auto;background:#101f34;padding:clamp(20px,5vw,42px);border:1px solid #314965;border-top:5px solid var(--accent);border-radius:20px}small,p{color:#c5d4e8}small{letter-spacing:.1em;font-size:12px}h1{line-height:1.1;margin:.5em 0;font-size:clamp(29px,5vw,43px)}label{display:block;margin:16px 0}input,select,button{display:block;width:100%;background:#081527;border:1px solid #647993;padding:13px;color:white;border-radius:9px;font:inherit}button{background:#68ebd4;color:#05182c;font-weight:700;cursor:pointer;margin:18px 0}input[type=checkbox]{display:inline;width:auto;transform:scale(1.3);margin-right:8px}a{color:#79ebdc}img{max-width:100%;max-height:100px}#qr img{width:320px;max-height:none}aside{padding:14px;border-left:3px solid var(--accent);background:#192f48}footer{margin-top:32px;font-size:14px} @media print{body,main,p,small,aside{color:black;background:white;text-align:center;border:none}button,footer,a{display:none}}
[hidden],input[type=hidden]{display:none!important}
.steps{margin:24px 0 16px;padding-top:20px;border-top:1px solid #314965}
.steps h2{margin:0;font-size:21px}.steps p{margin:8px 0;font-size:15px}
.step{font-weight:700;color:#70ebd9;letter-spacing:.08em;font-size:12px}
</style><main>
<?php if($brand['logo']):?><img src="<?=h($brand['logo'])?>" alt=""><?php endif?>
<small><?=h($places[$fixed]??'CUSTOMER SIGNUP')?></small>
<h1><?=h($p['name'])?></h1>
<?php if(isset($done)):?><p><?=$leave?'You’re unsubscribed from this shop’s marketing emails.':(($full??false)?'Registration received. The shop mailing list is full, so you have not been subscribed.':'Thank you! Your registration has been received.')?></p>
<?php elseif(isset($sent)):?><p>Check your inbox. Open the link within 30 minutes to <?=$leave?'unsubscribe':'finish signing up'?>.</p>
<?php elseif(!$link&&isset($_GET['print'])):?><h2>Scan to join our customer list</h2><p><?=h($brand['offer'])?></p><div id="qr" data-url="<?=h($public)?>"></div><p><?=h($public)?></p><button id="print">Print sign</button><script src="qrcode.js"></script><script src="sign.js"></script>
<?php else:?>
<?php if(!$leave):?><p><?=h($brand['welcome']?:'Save your details with our pro shop for your next visit.')?></p><?php if($brand['offer']):?><aside><?=h($brand['offer'])?></aside><?php endif;endif?>
<?php if(!$leave):?>
<div class="steps">
<?php if(!$link):?>
<div class="step">STEP 1 OF 2</div>
<h2>Verify your email</h2>
<p>We’ll send you a link that works for 30 minutes. Open it to enter your name<?php if(!$fixed&&count($places)>1):?> and choose your preferred location<?php endif?>.</p>
<?php if(!$fixed&&count($places)>1):?><p><strong>Locations</strong><br><?=h(implode(' · ',array_values($places)))?></p><?php endif?>
<p>You can also add your phone number, birthday and bowling hand. You’ll choose whether to receive shop news and special offers.</p>
<?php else:?>
<div class="step">STEP 2 OF 2</div>
<h2>Tell us about yourself</h2>
<p>Registering with <strong><?=h($link['email'])?></strong></p>
<?php endif?>
</div>
<?php else:?><h2>Unsubscribe from shop emails</h2><?php endif?>
<form method="post">
<?php if(!$link):?><label>Email address<input name="email" type="email" autocomplete="email" required maxlength="254"></label><input type="hidden" name="fax" value=""><button><?=$leave?'Email my unsubscribe link':'Send my signup link'?></button>
<?php elseif($leave):?><button>Confirm unsubscribe</button>
<?php else:?><label>First name<input name="first" autocomplete="given-name" required></label><label>Last name<input name="last" autocomplete="family-name" required></label>
<label>Phone (optional)<input type="tel" name="phone" autocomplete="tel"></label>
<?php if(!$fixed):?><label>Preferred location<select name="location" required><?php foreach($places as $k=>$v):?><option value="<?=h($k)?>"><?=h($v)?></option><?php endforeach?></select></label><?php endif?>
<label>Birthday (optional, MM/DD)<input name="birthday" placeholder="MM/DD" maxlength="5" pattern="[0-9]{2}/[0-9]{2}"><small>Month and day only. Used for birthday specials if you opt in to shop emails.</small></label><label>Bowling hand (optional)<select name="hand"><option value="">Prefer not to say</option><option>Right</option><option>Left</option></select></label>
<?php if(!$p['subscriber_limit']||q($db,'SELECT COUNT(*) FROM join_people WHERE shop=? AND subscribed=1',$id)->fetchColumn()<$p['subscriber_limit']):?>
<label><input type="checkbox" name="promo" value="yes"> Send me news and special offers by email from <?=h($p['name'])?>. I can unsubscribe at any time.</label>
<?php endif?><button>Complete registration</button><?php endif?></form>
<?php endif?>
<footer>Your details go to <?=h($p['name'])?> through Barnes Pro Shop Systems.<p><a href="?path=<?=h($p['slug'])?>&amp;leave=1">Unsubscribe</a>
<?php foreach(['website','facebook'] as $k)if($brand[$k]):?> · <a href="<?=h($brand[$k])?>"><?=ucfirst($k)?></a><?php endif?></p></footer></main></html>
