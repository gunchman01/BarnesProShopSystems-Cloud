<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
function reply(int $status, array $body): never {
    $json=json_encode($body,JSON_THROW_ON_ERROR);
    http_response_code($status);
    exit($json);
}
function rows(PDO $db,string $sql,array $args=[]): array {
    $stmt=$db->prepare($sql);
    $stmt->execute($args);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
set_exception_handler(static function(Throwable $e): void {
    error_log('BPS production API unavailable at line '.$e->getLine());
    reply(503,['error'=>'unavailable']);
});
if(!in_array($_SERVER['HTTPS']??'',['1','on'],true))reply(403,['error'=>'https_required']);
$route=$_GET['resource']??'';
$write=in_array($route,['save','stock','branding','decide','pickup','smart','mailSettings'],true);
if(!in_array($route,['mailSettings','smart','pickup','campaigns','registrations','decide','session','branding','save','stock','snapshot','changes'],true)||array_diff(array_keys($_GET),['resource','cursor','id']))reply(400,['error'=>'bad_request']);
if($_SERVER['REQUEST_METHOD']!==(($write||in_array($route,['registrations','campaigns'],true))?'POST':'GET'))reply(405,['error'=>'method']);
$device=$_SERVER['HTTP_X_BPS_DEVICE']??'';
$staff=$_SERVER['HTTP_X_BPS_STAFF']??'';
foreach([$device,$staff] as $secret)if(!preg_match('/^[a-f0-9]{64}$/D',$secret))reply(401,['error'=>'credentials_required']);
$private=dirname(__DIR__).'/barnes-private/';
require $private.'tenant.php';
$settings=require $private.'production.php';
if(empty($settings['password']))reply(503,['error'=>'unconfigured']);
$writes=($settings['writes']??false)===true;
$registry=new PDO('mysql:host=localhost;dbname=barnesps_management;charset=utf8mb4','barnesps_management',$settings['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$context=rows($registry,<<<'SQL'
SELECT d.shop,d.id device_id,b.id business_id,b.business_name,b.database_key,l.id location_id,l.location_name,a.staff_id,s.inventory,s.marketing
FROM pilot_devices d JOIN pilot_shops s ON s.id=d.shop AND s.enabled=1 AND (s.expires IS NULL OR s.expires>=UTC_DATE())
JOIN cloud_shops c ON c.shop=d.shop AND c.online=1
JOIN businesses b ON b.id=c.business_id AND b.enabled=1
JOIN cloud_access a ON a.device=d.id AND a.business_id=b.id AND a.expires>UTC_TIMESTAMP()
JOIN locations l ON l.id=a.location_id AND l.business_id=b.id AND l.enabled=1
JOIN bps_registry r ON r.singleton=1 AND r.environment_name='production' AND r.schema_version=1
WHERE d.revoked=0 AND d.token_hash=? AND a.staff_hash=?
SQL,[hash('sha256',$device,true),hash('sha256',$staff,true)]);
if(count($context)!==1)reply(403,['error'=>'access_denied']);
$user=&$context[0];
$user["environment"]="production";
$db=tenant($user['database_key']);
unset($user['database_key']);
$user['device_id']=(string)$user['device_id'];
$user['can_write']=(int)$writes;
if($route==='decide'){
 $decision=json_decode(file_get_contents('php://input',false,null,0,4096),true);
 if(!is_string($decision['email']??null)||strlen($decision['email'])>254)reply(400,['error'=>'invalid_email']);
 $registry->beginTransaction();
 if(!rows($registry,'SELECT email FROM join_people WHERE shop=? AND email=? AND review=1 FOR UPDATE',[$user['shop'],$decision['email']]))reply(409,['error'=>'changed']);
}
$db->beginTransaction();
if($write&&!$writes)reply(403,['error'=>'write_disabled']);
if($write&&!rows($db,'SELECT singleton FROM sync_lock WHERE singleton=1 FOR UPDATE'))reply(503,['error'=>'lock_missing']);
verifyTenant($db,$user['business_id']);
if(!rows($db,'SELECT id FROM shop_employees WHERE id=? AND device=?',[$user['staff_id'],$user['device_id']]))reply(403,['error'=>'access_denied']);
$user['birthday_supported']=(bool)rows($db,"SHOW COLUMNS FROM customers LIKE 'birthday'");
if($route==='smart'){
 $db->rollBack();
 require $private.'smart-import.php';
 $raw=file_get_contents('php://input',false,null,0,2801000);
 if(strlen($raw)>=2801000)reply(413,['error'=>'bad_photo']);
 $args=json_decode($raw,true,8);
 if(!is_array($args))reply(400,['error'=>'bad_request']);
 smartRoute($registry,$user,$private,$args);
}
if($route==='mailSettings'){
 $db->rollBack();require_once $private.'shop-mail.php';
 $raw=file_get_contents('php://input',false,null,0,8193);$in=json_decode($raw,true,8);
 if(strlen($raw)>8192||!is_array($in))reply(400,['error'=>'bad_request']);
 shopMailRoute($registry,$private,$user,$in);
}
if($route==='pickup')require $private.'pickup.php';
if($route==='campaigns')require $private.'campaigns.php';
unset($user['marketing']);
if(in_array($route,['registrations','decide'],true))require $private.'registrations.php';
if(in_array($route,['session','branding'],true)){
 $user['registration_count']=(int)rows($registry,'SELECT COUNT(*) n FROM join_people WHERE shop=? AND review=1',[$user['shop']])[0]['n'];
 unset($user['shop']);
 $page=rows($registry,'SELECT j.* FROM join_pages j JOIN cloud_shops c ON c.shop=j.shop AND c.business_id=j.business WHERE j.business=? AND j.enabled=1',[$user['business_id']])[0]??null;
 if($route==='branding'){
  if(!$page)reply(403,['error'=>'disabled']);
  require $private.'join-brand.php';
  try{$brand=branding(json_decode(file_get_contents('php://input',false,null,0,4096),true,8,JSON_THROW_ON_ERROR));}catch(Throwable $e){reply(400,['error'=>'invalid_brand']);}
  $registry->prepare('UPDATE join_pages SET brand=? WHERE shop=? AND enabled=1')->execute([json_encode($brand),$page['shop']]);
  reply(200,['saved'=>true]);
 }
 if($page)$user['signup']=['slug'=>$page['slug'],'brand'=>json_decode($page['brand'],true)];
}
if($route==='session'){
 // Only a successfully authenticated, unexpired pair can refresh its own lease.
 $renew=$registry->prepare("UPDATE cloud_access SET expires=UTC_TIMESTAMP()+INTERVAL 30 DAY WHERE device=? AND staff_id=? AND staff_hash=? AND expires>UTC_TIMESTAMP() AND expires<UTC_TIMESTAMP()+INTERVAL 29 DAY");
 $renew->execute([$user['device_id'],$user['staff_id'],hash('sha256',$staff,true)]);
 $lease=rows($registry,'SELECT TIMESTAMPDIFF(SECOND,MAKEDATE(1970,1),expires) AS valid_until FROM cloud_access WHERE device=? AND staff_id=? AND staff_hash=? AND expires>UTC_TIMESTAMP()',[$user['device_id'],$user['staff_id'],hash('sha256',$staff,true)]);
 if(!$lease)reply(403,['error'=>'access_denied']);
 $user['valid_until']=(int)$lease[0]['valid_until'];
 reply(200,$user);
}
if($route==='stock'){
 if(!$user['inventory'])reply(403,['error'=>'inventory_required']);
 $items=json_decode(file_get_contents('php://input',false,null,0,1048577),false,5);
 if(!is_array($items)||count($items)>10000)reply(422,['error'=>'invalid_stock']);
 $seen=[];
 foreach($items as $pair){
  if(!is_array($pair)||count($pair)!==2||!is_string($pair[0])||!preg_match('/^[A-Z0-9._-]{1,48}$/D',$pair[0])||isset($seen[$pair[0]])||!is_int($pair[1])||$pair[1]<0||$pair[1]>2147483647)reply(422,['error'=>'invalid_stock']);
  $seen[$pair[0]]=true;
 }
 $raw=json_encode($items,JSON_THROW_ON_ERROR);
 $db->prepare('INSERT INTO shop_stock VALUES(?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE quantities=?,reported_utc=UTC_TIMESTAMP()')->execute([$user['location_id'],$raw,$raw]);
 $peer=null;
 foreach(rows($db,"SELECT location_id,quantities,DATE_FORMAT(reported_utc,'%Y-%m-%dT%H:%i:%sZ') stamp FROM shop_stock WHERE location_id<>? ORDER BY location_id",[$user['location_id']]) as $row){
  if(!rows($registry,'SELECT id FROM locations WHERE business_id=? AND id=? AND enabled=1',[$user['business_id'],$row['location_id']]))continue;
  $peer=$row;
  $peer['quantities']=json_decode($row['quantities'],true);
  break;
 }
 $db->commit();
 reply(200,['location'=>$user['location_id'],'peer'=>$peer]);
}
require $private.'sync.php';
