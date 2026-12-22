<?php
declare(strict_types=1);
require dirname(__DIR__).'/barnes-private/portal.php';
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
if(($_SESSION['until']??0)<time()||($_SESSION['owner']??'')!==$cfg['admin_hash'])unset($_SESSION['owner']);
$_SESSION['csrf']??=bin2hex(random_bytes(24));
function e($v){return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function form($op,$id=0){
 echo '<form method="post" action="./index.php"><input type="hidden" name="csrf" value="'.e($_SESSION['csrf']).'"><input type="hidden" name="op" value="'.$op.'"><input type="hidden" name="id" value="'.$id.'">';
}
function redirect($login=false):never{
 if(session_status()===PHP_SESSION_ACTIVE&&!session_write_close())stop(503,'S4 - PHP could not save the session.');
 header('Location: ./?'.($login?'signed':'fresh').'='.bin2hex(random_bytes(10)),true,303);exit;
}
function problem($message):never{global $db;if($db->inTransaction())$db->rollBack();$_SESSION['notice']=$message;redirect();}
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!$restored||!$sentCookie)lostSession();
 if(!is_string($_POST['csrf']??null)||!hash_equals($_SESSION['csrf'],$_POST['csrf']))stop(403,'S5 - Stale or missing form token. Reopen the admin home page and use one tab.');
 $op=$_POST['op']??'';
 if($op==='logout'){$_SESSION=[];session_destroy();redirect();}
 if($op==='login'){
  if(!hash_equals($cfg['admin_hash'],hash('sha256',trim($_POST['key']??''))))problem('Sign-in failed.');
  if(!session_regenerate_id(true))stop(503,'S6 - PHP could not renew the owner session.');
  $_SESSION=['csrf'=>bin2hex(random_bytes(24)),'owner'=>$cfg['admin_hash'],'until'=>time()+1800];
  redirect(true);
 }
 if(!isset($_SESSION['owner']))stop(403,'Sign in again.');
 $id=(int)($_POST['id']??0);
 $db->beginTransaction();
 if($op==='create'){
  $name=trim($_POST['name']??'');
  if(!$name||strlen($name)>120)problem('Enter a shop name up to 120 bytes.');
  if(query('SELECT id FROM pilot_shops WHERE name=?',$name)->fetch())problem('That shop already exists.');
  query('INSERT INTO pilot_shops(name) VALUES(?)',$name);
  $id=(int)$db->lastInsertId();
  audit($id,'Created Core license');
 }else{
  $s=query('SELECT * FROM pilot_shops WHERE id=? FOR UPDATE',$id)->fetch();
  if(!$s)problem('Shop unavailable.');
  $used=(int)query('SELECT COUNT(*) FROM pilot_devices WHERE shop=? AND revoked=0 AND (token_hash IS NOT NULL OR issued>=UTC_TIMESTAMP()-INTERVAL 48 HOUR)',$id)->fetchColumn();
  if($op==='save'){
   $seats=(int)($_POST['seats']??0);
   if($seats<max(1,$used)||$seats>100)problem('Check the device limit. Revoke unused keys first.');
   $date=$_POST['expires']??'';
   if($date!==''&&(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)||gmdate('Y-m-d',strtotime($date.' UTC')?:0)!==$date))problem('Invalid expiry date.');
   $values=array_map(fn($key)=>(int)isset($_POST[$key]),['enabled','pos','inventory','marketing']);
   query('UPDATE pilot_shops SET enabled=?,pos=?,inventory=?,marketing=?,seats=?,expires=? WHERE id=?',...array_merge($values,[$seats,$date?:null,$id]));
   audit($id,'Enabled / POS / Inventory / Marketing = '.implode(' / ',$values).' · seats '.$seats.' · expires '.($date?:'never'));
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
<title>Barnes • License administration</title><link rel="stylesheet" href="portal.css">
<main><header><strong>BARNES <span>PROSHOP SYSTEMS</span></strong><small>PRIVATE BETA</small></header>
<?php if($notice):?><aside><?=e($notice)?><?php if($key&&isset($_SESSION['owner'])):?><input readonly value="<?=e($key)?>"><?php endif?></aside><?php endif?>
<?php if(!isset($_SESSION['owner'])):?>
<section class="login"><h1>Owner sign in</h1><small>Session check 2</small><?php form('login')?><label>Administrator key<input type="password" name="key" autocomplete="current-password" required></label><button>Sign in</button></form></section>
<?php else:
$shops=query('SELECT * FROM pilot_shops ORDER BY name')->fetchAll();
$count=query('SELECT COUNT(*) FROM pilot_devices WHERE revoked=0 AND token_hash IS NOT NULL')->fetchColumn();
?>
<header><h1>Shop licenses</h1><?php form('logout')?><button class="quiet">Sign out</button></form></header>
<p><?=count($shops)?> shops &nbsp; / &nbsp; <?=count(array_filter($shops,'active'))?> active licenses &nbsp; / &nbsp; <?=e($count)?> registered computers</p>
<section><?php form('create')?><label>New pro shop<input required name="name" placeholder="Business name"></label><button>Add Core license</button></form></section>
<?php foreach($shops as $s):$id=(int)$s['id'];?>
<section><header><h2><?=e($s['name'])?></h2><b><?=active($s)?'Active':($s['enabled']?'Expired':'Suspended')?></b></header>
<?php form('save',$id)?>
<div class="options"><b>Core included</b>
<?php foreach(['enabled'=>'License enabled','pos'=>'POS','inventory'=>'Inventory','marketing'=>'Marketing'] as $k=>$label):?>
<label><input type="checkbox" name="<?=$k?>" <?=$s[$k]?'checked':''?>> <?=$label?></label><?php endforeach?></div>
<label>Computer limit<input type="number" min="1" max="100" name="seats" value="<?=$s['seats']?>" required></label>
<label>Last valid day, UTC (blank for lifetime)<input type="date" name="expires" value="<?=e($s['expires'])?>"></label>
<button>Save license</button></form>
<details><summary>Computers &amp; activation keys</summary>
<?php form('issue',$id)?><label>Computer label<input name="label" required placeholder="Front counter"></label><button>Issue one-time key</button></form>
<?php foreach(query('SELECT *,issued>=UTC_TIMESTAMP()-INTERVAL 48 HOUR AS fresh FROM pilot_devices WHERE shop=? ORDER BY id DESC',$id) as $d):?>
<article><div><?=e($d['label'])?> · <?=e($d['revoked']?'Revoked':($d['last_seen']?'v'.$d['version']:($d['fresh']?'Awaiting activation':'Key expired')))?>
<small><?=e($d['last_seen']?'Last check '.$d['last_seen'].' UTC':'Issued '.$d['issued'].' UTC')?></small></div>
<?php if(!$d['revoked']):form('revoke',$id)?><input type="hidden" name="device" value="<?=$d['id']?>"><label><input type="checkbox" required> Confirm</label><button class="quiet">Revoke</button></form><?php endif?></article><?php endforeach?>
</details></section><?php endforeach?>
<details><summary>Recent activity · UTC</summary><?php foreach(query('SELECT a.*,s.name FROM pilot_audit a JOIN pilot_shops s ON s.id=a.shop ORDER BY a.id DESC LIMIT 50') as $a):?><p><?=e($a['occurred'].' · '.$a['name'].' · '.$a['event'])?></p><?php endforeach?></details>
<?php endif?></main></html>
