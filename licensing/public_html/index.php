<?php
declare(strict_types=1);
require dirname(__DIR__).'/barnes-private/portal.php';
require_once dirname(__DIR__).'/barnes-private/admin-auth.php';
try{$auth=adminAuthRow();}catch(Throwable $err){stop(503,'Import billing-admin-enhancements.sql into the management database before deploying this admin update.');}
$ownerIdentity=adminAuthIdentity($auth,$cfg['admin_hash']);
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'self'; script-src 'self'; connect-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");
$onboard=is_readable(dirname(__DIR__).'/barnes-private/shops.php');
if($onboard)require dirname(__DIR__).'/barnes-private/onboard.php';
$backups=$onboard&&is_readable(dirname(__DIR__).'/barnes-private/backups.php');
if($backups)require dirname(__DIR__).'/barnes-private/backups.php';
require dirname(__DIR__).'/barnes-private/lifecycle.php';
require dirname(__DIR__).'/barnes-private/join-brand.php';
require_once dirname(__DIR__).'/barnes-private/marketing-panel.php';
require_once dirname(__DIR__).'/barnes-private/smart-policy-panel.php';
$today=gmdate('Y-m-d');
$packages=['custom'=>['Custom',[],'',''],'core'=>['Core',[0,0,0],'24.99','249.99'],'professional'=>['Professional',[1,1,0],'44.99','449.99'],'complete'=>['Complete',[1,1,1],'59.99','599.99']];
$cycles=['manual'=>'Manual / existing','trial'=>'30-day trial','monthly'=>'Monthly','annual'=>'Annual','founding'=>'Founding monthly'];
ini_set('session.use_strict_mode','1');
ini_set('session.use_only_cookies','1');
ini_set('session.use_trans_sid','0');
session_name('__Host-BPSOwner2');
session_cache_limiter('');
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('X-LiteSpeed-Cache-Control: no-cache');
header('Vary: Cookie');
$dir=dirname(__DIR__).'/barnes-private/owner-sessions';
if(!is_dir($dir))@mkdir($dir,0700);
if(is_dir($dir)&&!is_link($dir)&&is_writable($dir)){
 ini_set('session.save_handler','files');
 session_save_path($dir);
}
$sentCookie=isset($_COOKIE[session_name()]);
session_set_cookie_params(['secure'=>true,'httponly'=>true,'samesite'=>'Strict','path'=>'/']);
if(!session_start())stop(503,'S1 - PHP could not start the owner session. Check session storage with AOD.');
$restored=isset($_SESSION['csrf']);
function lostSession():never{
 global $sentCookie;
 if(!$sentCookie)stop(403,'S2 - The owner cookie was missing. Open the HTTPS admin site directly and allow first-party cookies.');
 stop(503,'S3 - PHP could not restore the owner session. Reopen the admin home page. If repeated, ask AOD to check PHP session storage.');
}
if(isset($_GET['signed'])&&(!$restored||!isset($_SESSION['owner'])))lostSession();
if(($_SESSION['until']??0)<time()||($_SESSION['owner']??'')!==$ownerIdentity)unset($_SESSION['owner']);
$_SESSION['csrf']??=bin2hex(random_bytes(24));
function e($v){return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function form($op,$id=0){
 echo '<form method="post" action="./index.php"><input type="hidden" name="csrf" value="'.e($_SESSION['csrf']).'"><input type="hidden" name="op" value="'.$op.'"><input type="hidden" name="id" value="'.$id.'">';
}
function redirect($login=false):never{
 if(session_status()===PHP_SESSION_ACTIVE&&!session_write_close())stop(503,'S4 - PHP could not save the session.');
 header('Location: ./?'.($login?'signed':'fresh').'='.bin2hex(random_bytes(10)).($login&&is_readable(dirname(__DIR__).'/barnes-private/owner-overview.php')?'&overview=1':''),true,303);exit;
}
if(isset($_GET['summary'])){
 if(!isset($_SESSION['owner'])||$_SERVER['REQUEST_METHOD']!=='POST'||!is_string($_POST['csrf']??null)||!hash_equals($_SESSION['csrf'],$_POST['csrf']))stop(403,'Refresh and sign in.');
 require dirname(__DIR__).'/barnes-private/shop-summary.php';
 exit;
}
if(isset($_GET['xframes_import'])){
 if(!isset($_SESSION['owner']))stop(403,'Sign in to BPS administration first.');
 if(!$backups)stop(503,'Install the shop backup tools first.');
 if($_SERVER['REQUEST_METHOD']==='POST'&&(!is_string($_POST['csrf']??null)||!hash_equals($_SESSION['csrf'],$_POST['csrf'])))stop(403,'Reopen the import page.');
 require dirname(__DIR__).'/barnes-private/xframes-import.php';
 exit;
}
if(isset($_GET['support'])){
 if(!isset($_SESSION['owner']))stop(403,'Sign in to BPS administration first.');
 if($_SERVER['REQUEST_METHOD']==='POST'&&(!$restored||!$sentCookie||!is_string($_POST['csrf']??null)||!hash_equals($_SESSION['csrf'],$_POST['csrf'])))stop(403,'Reopen support and sign in again.');
 $supportAdmin=true;$supportEmail=null;require dirname(__DIR__).'/barnes-private/support-panel.php';exit;
}
if(isset($_GET['overview'])){
 if(!isset($_SESSION['owner']))stop(403,'Sign in to BPS administration first.');
 if($_SERVER['REQUEST_METHOD']!=='GET')stop(405,'GET required.');
 require dirname(__DIR__).'/barnes-private/owner-overview.php';
 exit;
}
if(isset($_GET['billing_test'])){
 if(!isset($_SESSION['owner']))stop(403,'Sign in to BPS administration first.');
 if($_SERVER['REQUEST_METHOD']==='POST'&&(!$restored||!$sentCookie||!is_string($_POST['csrf']??null)||!hash_equals($_SESSION['csrf'],$_POST['csrf'])))stop(403,'Reopen the Billing Test Center and sign in again.');
 require dirname(__DIR__).'/barnes-private/billing-test-panel.php';exit;
}
if(isset($_GET['billing'])){
 if(!isset($_SESSION['owner']))stop(403,'Sign in to BPS administration first.');
 if($_SERVER['REQUEST_METHOD']==='POST'&&(!$restored||!$sentCookie||!is_string($_POST['csrf']??null)||!hash_equals($_SESSION['csrf'],$_POST['csrf'])))stop(403,'Reopen the billing page and sign in again.');
 require dirname(__DIR__).'/barnes-private/billing-panel.php';
 exit;
}
function problem($message):never{global $db;if($db->inTransaction())$db->rollBack();$_SESSION['notice']=$message;redirect();}
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!$restored||!$sentCookie)lostSession();
 if(!is_string($_POST['csrf']??null)||!hash_equals($_SESSION['csrf'],$_POST['csrf']))stop(403,'S5 - Stale or missing form token. Reopen the admin home page and use one tab.');
 $op=$_POST['op']??'';
 if($op==='logout'){$_SESSION=[];session_destroy();redirect();}
 if($op==='login'){
  $secret=is_string($_POST['key']??null)?$_POST['key']:'';
  $db->beginTransaction();$auth=adminAuthRow(true);
  $valid=adminAuthCheck($auth,$cfg['admin_hash'],$secret);
  $db->commit();
  if(!$valid)problem('Sign-in failed. After five failed attempts, wait five minutes before trying again.');
  $ownerIdentity=adminAuthIdentity($auth,$cfg['admin_hash']);
  if(!session_regenerate_id(true))stop(503,'S6 - PHP could not renew the owner session.');
  $_SESSION=['csrf'=>bin2hex(random_bytes(24)),'owner'=>$ownerIdentity,'until'=>time()+1800];
  redirect(true);
 }
 if(!isset($_SESSION['owner']))stop(403,'Sign in again.');
 if($op==='change_password'){
  $current=is_string($_POST['current_password']??null)?$_POST['current_password']:'';
  $new=is_string($_POST['new_password']??null)?$_POST['new_password']:'';
  $confirm=is_string($_POST['confirm_password']??null)?$_POST['confirm_password']:'';
  try{$hash=adminAuthPassword($new,$confirm);}catch(DomainException $err){problem($err->getMessage());}
  $db->beginTransaction();$auth=adminAuthRow(true);
  if(!hash_equals(adminAuthIdentity($auth,$cfg['admin_hash']),$_SESSION['owner']))problem('Admin credential changed. Sign in again.');
  if(!adminAuthCheck($auth,$cfg['admin_hash'],$current)){$db->commit();problem('Current credential incorrect or temporarily locked. After five attempts, wait five minutes.');}
  query('UPDATE bps_admin_auth SET password_hash=?,changed_at=UTC_TIMESTAMP(),failed_attempts=0,locked_until=NULL WHERE singleton=1',$hash);
  $db->commit();
  $_SESSION=[];if(!session_regenerate_id(true))stop(503,'Password saved. Reopen and sign in.');
  $_SESSION=['csrf'=>bin2hex(random_bytes(24)),'notice'=>'Administrator password updated. Sign in with your new password. The old key no longer works.'];
  redirect();
 }
 $id=(int)($_POST['id']??0);
 if($backups&&$op==='backupNow'){
  $row=query('SELECT c.shop,c.business_id,b.database_key FROM cloud_shops c JOIN businesses b ON b.id=c.business_id WHERE c.shop=?',$id)->fetch();
  if(!$row)problem('Shop database unavailable.');
  $ok=runBackup($row);
  audit($id,$ok?'Verified cloud backup':'Cloud backup failed');
  problem($ok?'Backup verified.':'Backup failed. Check storage, key and server log.');
 }
 $db->beginTransaction();
 if($op==='create'){
  $name=trim($_POST['name']??'');
  if(!$name||strlen($name)>120)problem('Enter a shop name up to 120 bytes.');
  if(query('SELECT id FROM pilot_shops WHERE name=?',$name)->fetch())problem('That shop already exists.');
  query('INSERT INTO pilot_shops(name) VALUES(?)',$name);
  $id=(int)$db->lastInsertId();
  query("INSERT INTO pilot_plans(shop,package_name,cycle) VALUES(?,'core','manual')",$id);
  audit($id,'Created Core license');
 }else{
  $s=query('SELECT * FROM pilot_shops WHERE id=? FOR UPDATE',$id)->fetch();
  if(!$s)problem('Shop unavailable.');
  try{
   if(in_array($op,['archiveShop','restoreShop','deleteShop'],true))changeShop($s,$op);
   if(query('SELECT shop FROM pilot_archive WHERE shop=? FOR UPDATE',$id)->fetchColumn())problem('Restore this archived shop before editing.');
  }catch(Throwable $error){
   error_log('Shop lifecycle failed for '.$id.' code '.$error->getCode());
   problem('No changes saved. Check the archive migration, management permissions and linked records.');
  }
  $used=(int)query('SELECT COUNT(*) FROM pilot_devices WHERE shop=? AND revoked=0 AND (token_hash IS NOT NULL OR issued>=UTC_TIMESTAMP()-INTERVAL 48 HOUR)',$id)->fetchColumn();
  if($onboard&&in_array($op,['provision','enableCloud','pauseCloud','assignCloud'],true)){
   if($op==='provision'&&query('SELECT shop FROM pilot_archive WHERE database_key=?',$_POST['database_key']??'')->fetchColumn())problem('Database reserved for a prior shop.');
   onboard($s,$op);
  }elseif($op==='marketingPolicy'){
   marketingSave($id);
  }elseif($op==='smartPolicy'){
   smartPolicySave($id);
  }elseif($op==='joinReviewed'){
   query('UPDATE join_people SET review=0 WHERE shop=? AND email=?',$id,$_POST['email']);
   audit($id,'Reviewed signup');
  }elseif($op==='joinPage'){
   $biz=query('SELECT business_id FROM cloud_shops WHERE shop=?',$id)->fetchColumn();
   $slug=trim($_POST['slug']??'');
   if(!$biz||strlen($slug)>54||!preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/D',$slug))problem('Choose a lowercase shop URL with optional hyphens.');
   try{
    $brand=json_encode(branding($_POST),JSON_THROW_ON_ERROR);
    $existing=query('SELECT * FROM join_pages WHERE shop=?',$id)->fetch();
    $live=(int)isset($_POST['live']);
    $limit=filter_var($_POST['maxSubscribers']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>1000000]]);
    if($limit===false)problem('Enter a subscriber limit between 0 and 1000000.');
    if($existing){
     if($existing['slug']!==$slug||$existing['business']!==$biz)problem('Shop URL or business mismatch.');
     query('UPDATE join_pages SET enabled=?,brand=?,subscriber_limit=? WHERE shop=?',$live,$brand,$limit,$id);
     if(!$live)query("DELETE FROM join_links WHERE shop=? AND purpose='join'",$id);
    }else query('INSERT INTO join_pages(shop,business,slug,enabled,brand,subscriber_limit) VALUES(?,?,?,?,?,?)',$id,$biz,$slug,$live,$brand,$limit);
    audit($id,'Updated online signup');
   }catch(Throwable $err){problem('Check unique URL, text lengths and HTTPS links.');}
  }elseif($op==='save'){
   $seats=(int)($_POST['seats']??0);
   if($seats<max(1,$used)||$seats>100)problem('Check the device limit. Revoke unused keys first.');
   $date=$_POST['expires']??'';
   if($date!==''&&(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)||gmdate('Y-m-d',strtotime($date.' UTC')?:0)!==$date))problem('Invalid expiry date.');
   $values=array_map(fn($key)=>(int)isset($_POST[$key]),['enabled','pos','inventory','marketing']);
   $previous=query('SELECT * FROM pilot_plans WHERE shop=? FOR UPDATE',$id)->fetch();
   $plan=$_POST['package_name']??'custom';
   $cycle=$_POST['cycle']??'manual';
   if(!isset($packages[$plan],$cycles[$cycle]))problem('Choose a valid plan and billing period.');
   $trial=$previous['trial_end']??null;
   $number=$previous['founder_number']??null;
   $lock=$previous['founder_end']??null;
   if($plan!=='custom')$values=[(int)isset($_POST['enabled']),...$packages[$plan][1]];
   if($cycle==='trial'){
    $trial??=gmdate('Y-m-d',strtotime($today.' +29 days UTC'));
    if($trial<$today&&$values[0])problem('Trial ended. Choose a paid or manual license.');
    $date=$trial;
   }
   if(in_array($cycle,['monthly','annual','founding'],true)){
    if($plan==='custom'||!$date)problem('Choose a standard package and enter the last paid day.');
    if($cycle==='founding'){
     if($plan!=='complete')problem('Founding pricing requires Complete.');
     if(!$number){
      if(!isset($_POST['confirm_founder']))problem('Confirm the permanent founding slot first.');
      if(!query('SELECT id FROM pilot_plan_lock WHERE id=1 FOR UPDATE')->fetchColumn())problem('Check the plans migration.');
      $number=1+(int)query('SELECT founder_number FROM pilot_plans WHERE founder_number IS NOT NULL ORDER BY founder_number DESC LIMIT 1 FOR UPDATE')->fetchColumn();
      $number=max($number,1+(int)query('SELECT founder_number FROM pilot_archive WHERE founder_number IS NOT NULL ORDER BY founder_number DESC LIMIT 1 FOR UPDATE')->fetchColumn());
      if($number>25)problem('All 25 founding slots have been assigned.');
      $lock=query('SELECT DATE_SUB(DATE_ADD(UTC_DATE(),INTERVAL 3 YEAR),INTERVAL 1 DAY)')->fetchColumn();
     }
     if($date>$lock||($lock<$today&&$values[0]))problem('Founding rate ends '.$lock.'. Use regular pricing after that date.');
    }
   }
   query('INSERT INTO pilot_plans(shop,package_name,cycle,trial_end,founder_number,founder_end) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE package_name=?,cycle=?,trial_end=?,founder_number=?,founder_end=?',$id,$plan,$cycle,$trial,$number,$lock,$plan,$cycle,$trial,$number,$lock);
   query('UPDATE pilot_shops SET enabled=?,pos=?,inventory=?,marketing=?,seats=?,expires=? WHERE id=?',...array_merge($values,[$seats,$date?:null,$id]));
   audit($id,$plan.' · '.$cycle.' · Enabled / POS / Inventory / Marketing = '.implode(' / ',$values).' · seats '.$seats.' · expires '.($date?:'never'));
  }elseif($op==='issue'){
   if(!active($s)||$used>=$s['seats'])problem('Check license status and available computer slots.');
   $label=trim($_POST['label']??'');
   if(!$label||strlen($label)>100)problem('Enter a computer label.');
   $code='BPS-'.strtoupper(bin2hex(random_bytes(16)));
   query('INSERT INTO pilot_devices(shop,label,code_hash,issued) VALUES(?,?,?,UTC_TIMESTAMP())',$id,$label,hash('sha256',$code,true));
   audit($id,'Issued key for '.$label);
  }elseif($op==='revoke'){
   $device=(int)($_POST['device']??0);
   if(!query('UPDATE pilot_devices SET revoked=1 WHERE shop=? AND id=? AND revoked=0',$id,$device)->rowCount())problem('Device already inactive.');
   audit($id,'Revoked device '.$device);
  }else problem('Invalid action.');
 }
 $db->commit();
 $_SESSION['notice']=isset($code)?'Copy this activation key now. It expires in 48 hours.':'Changes saved.';
 if(isset($code))$_SESSION['code']=$code;
 redirect();
}
$notice=$_SESSION['notice']??'';$key=$_SESSION['code']??'';
unset($_SESSION['notice'],$_SESSION['code']);
?>
<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>BPS • License administration</title><link rel="icon" type="image/png" href="/bps-logo.png?v=bps1"><link rel="stylesheet" href="portal.css?v=summary1"><script defer src="plans.js?v=summary1"></script>
<main><header><strong>BPS <span>BARNES PRO SHOP SYSTEMS</span></strong><small>PRIVATE BETA</small></header>
<?php if($notice):?><aside><?=e($notice)?><?php if($key&&isset($_SESSION['owner'])):?><input readonly value="<?=e($key)?>"><?php endif?></aside><?php endif?>
<?php if(!isset($_SESSION['owner'])):?>
<section class="login"><h1>Owner sign in</h1><small>Session check 2</small><?php form('login')?><label><?=$auth['password_hash']?'Administrator password':'Administrator key'?><input type="password" name="key" autocomplete="current-password" required maxlength="1024"></label><button>Sign in</button></form></section>
<?php else:
$shops=query('SELECT s.*,p.package_name,p.cycle,p.trial_end,p.founder_number,p.founder_end FROM pilot_shops s LEFT JOIN pilot_plans p ON p.shop=s.id LEFT JOIN pilot_archive ar ON ar.shop=s.id WHERE ar.shop IS NULL ORDER BY s.name')->fetchAll();
$count=query('SELECT COUNT(*) FROM pilot_devices d LEFT JOIN pilot_archive ar ON ar.shop=d.shop WHERE ar.shop IS NULL AND d.revoked=0 AND token_hash IS NOT NULL')->fetchColumn();
?>
<?php if(isset($_SESSION['cloud_secret'])):?><aside>Copy this private staff token now. Active workstations renew automatically. Inactive tokens expire within 30 days.<input readonly value="<?=e($_SESSION['cloud_secret'])?>"></aside><?php unset($_SESSION['cloud_secret']);endif?>
<header><h1>Shop licenses</h1><a href="./?overview=1">Business overview</a><a href="./?support=1">Support center</a><a href="#admin-password">Administrator password</a><a class="billing-nav" href="./?billing=1">Billing &amp; invoices</a><?php form('logout')?><button class="quiet">Sign out</button></form></header>
<section id="admin-password"><details><summary><?= $auth['password_hash']?'Change administrator password':'Set an administrator password' ?></summary>
<p>Choose a unique passphrase of 15–72 bytes. Setting it replaces the old administrator key and signs out all existing owner sessions. Keep a private recovery backup.</p>
<?php form('change_password')?><label>Current administrator key or password<input name="current_password" type="password" autocomplete="current-password" required maxlength="1024"></label><label>New password<input name="new_password" type="password" autocomplete="new-password" required minlength="15" maxlength="72"></label><label>Confirm new password<input name="confirm_password" type="password" autocomplete="new-password" required minlength="15" maxlength="72"></label><button>Save password and sign out</button></form></details></section>
<p><?=count($shops)?> shops &nbsp; / &nbsp; <?=count(array_filter($shops,'active'))?> active licenses &nbsp; / &nbsp; <?=e($count)?> registered computers</p>
<p><?= (int)query('SELECT (SELECT COUNT(*) FROM pilot_plans WHERE founder_number IS NOT NULL)+(SELECT COUNT(*) FROM pilot_archive WHERE founder_number IS NOT NULL)')->fetchColumn()?> / 25 founding slots assigned · USD · Payments and renewals are recorded manually.</p>
<?php $feedback=query("SELECT a.occurred,s.name,a.event FROM pilot_audit a JOIN pilot_shops s ON s.id=a.shop LEFT JOIN pilot_archive ar ON ar.shop=s.id WHERE ar.shop IS NULL AND a.event LIKE 'Feedback #%' ORDER BY a.id DESC LIMIT 50")->fetchAll();?>
<details><summary>Beta feedback · Latest <?=count($feedback)?></summary>
<?php foreach($feedback as $note):?><article><strong><?=e($note['name'])?></strong> · <?=e($note['occurred'])?> UTC<p><?=e($note['event'])?></p></article><?php endforeach?>
</details>
<?php $alerts=[];
foreach($shops as $row){
 if(!$row['enabled'])continue;
 foreach(['expires'=>'Access','founder_end'=>'Founding price'] as $key=>$label){
  if(!$row[$key]||($key==='founder_end'&&$row['cycle']!=='founding'))continue;
  $days=(int)((strtotime($row[$key].' UTC')-strtotime($today.' UTC'))/86400);
  if($days<=30)$alerts[]=[$row[$key],$row['id'],$row['name'],$label,$days];
 }
}
sort($alerts);
if($alerts):?><aside class="alerts"><strong>Expired or due within 30 days · UTC</strong>
<?php foreach($alerts as [$end,$shop,$name,$label,$days]):?><div><a href="#shop-<?=$shop?>"><?=e($name)?></a> · <?=$label?> <?= $days<0?'expired':($days===0?'ends today':'ends in '.$days.' days')?> · <?=e($end)?></div><?php endforeach?></aside><?php endif?>
<section id="new-shop"><?php form('create')?><label>New pro shop<input required name="name" placeholder="Business name"></label><button>Add Core license</button></form></section>
<?php foreach($shops as $s):$id=(int)$s['id'];?>
<section id="shop-<?=$id?>"><header><h2><?=e($s['name'])?></h2><b><?=active($s)?'Active':($s['enabled']?'Expired':'Suspended')?></b></header>
<div class="shop-summary" data-shop="<?=$id?>">
<header><h3>Shop data summary</h3><button type="button" class="quiet">Refresh summary</button></header>
<div role="status"></div></div>
<?php $plan=$s['package_name']??'custom';$cycle=$s['cycle']??'manual';?>
<?php if($s['founder_number']):?><p>Founding shop #<?=$s['founder_number']?> · Rate protected through <?=e($s['founder_end'])?></p><?php endif?>
<?php form('save',$id)?>
<label>Package<select name="package_name">
<?php foreach($packages as $k=>[$label,$bits,$monthly,$annual]):?>
<option value="<?=$k?>" data-modules="<?=implode('',$bits)?>" data-monthly="<?=$monthly?>" data-annual="<?=$annual?>" <?=$plan===$k?'selected':''?>><?=$label?></option>
<?php endforeach?></select></label>
<label>Subscription<select name="cycle">
<?php foreach($cycles as $k=>$label):?><option value="<?=$k?>" <?=$cycle===$k?'selected':''?>><?=$label?></option><?php endforeach?>
</select></label>
<output aria-live="polite" data-end="<?=e($s['trial_end']??gmdate('Y-m-d',strtotime($today.' +29 days UTC')))?>"></output>
<?php if(!$s['founder_number']):?><label class="founder"><input type="checkbox" name="confirm_founder"> Assign one of 25 permanent founding slots at $39.99/month for three years</label><?php endif?>

<div class="options"><b>Core included</b>
<?php foreach(['enabled'=>'License enabled','pos'=>'POS','inventory'=>'Inventory','marketing'=>'Marketing'] as $k=>$label):?>
<label><input type="checkbox" name="<?=$k?>" <?=$s[$k]?'checked':''?>> <?=$label?></label><?php endforeach?></div>
<label>Computer limit<input type="number" min="1" max="100" name="seats" value="<?=$s['seats']?>" required></label>
<label>Last valid day · UTC<input type="date" name="expires" value="<?=e($s['expires'])?>"></label>
<button>Save license</button></form>
<?php if($onboard)require dirname(__DIR__).'/barnes-private/cloud-form.php';if($onboard&&$link)require dirname(__DIR__).'/barnes-private/join-panel.php';if($backups&&$link)backupPanel($id);?>
<?php marketingPanel($id,active($s)&&!empty($s['marketing'])); smartPolicyPanel($id,active($s)); ?>
<details><summary>Computers &amp; activation keys</summary>
<?php form('issue',$id)?><label>Computer label<input name="label" required placeholder="Front counter"></label><button>Issue one-time key</button></form>
<?php foreach(query('SELECT *,issued>=UTC_TIMESTAMP()-INTERVAL 48 HOUR AS fresh FROM pilot_devices WHERE shop=? ORDER BY id DESC',$id) as $d):?>
<article><div><?=e($d['label'])?> · <?=e($d['revoked']?'Revoked':($d['last_seen']?'v'.$d['version']:($d['fresh']?'Awaiting activation':'Key expired')))?>
<small><?=e($d['last_seen']?'Last check '.$d['last_seen'].' UTC':'Issued '.$d['issued'].' UTC')?></small></div>
<?php if(!$d['revoked']):form('revoke',$id)?><input type="hidden" name="device" value="<?=$d['id']?>"><label><input type="checkbox" required> Confirm</label><button class="quiet">Revoke</button></form><?php endif?></article><?php endforeach?>
</details><?php archiveButton($s);?></section><?php endforeach?>
<?php archiveList();?>
<details id="recent-activity"><summary>Recent activity · UTC</summary><?php foreach(query('SELECT a.*,s.name FROM pilot_audit a JOIN pilot_shops s ON s.id=a.shop LEFT JOIN pilot_archive ar ON ar.shop=s.id WHERE ar.shop IS NULL ORDER BY a.id DESC LIMIT 50') as $a):?><p><?=e($a['occurred'].' · '.$a['name'].' · '.$a['event'])?></p><?php endforeach?></details>
<?php endif?></main></html>

