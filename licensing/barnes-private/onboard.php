<?php
declare(strict_types=1);
require_once __DIR__.'/tenant.php';
function onboard(array $s,string $op):void{
 if(!query("SELECT singleton FROM bps_registry WHERE environment_name='production' AND singleton=1 AND schema_version=1")->fetchColumn())problem('Production registry required.');
 $id=$s['id'];
 $link=query('SELECT c.*,b.database_key FROM cloud_shops c JOIN businesses b ON b.id=c.business_id WHERE c.shop=? FOR UPDATE',$id)->fetch();
 if($op==='provision'){
  $key=$_POST['database_key']??'';
  $location=trim($_POST['location']??'');
  $existing=$key==='barnesps_xframes';
  $biz=$existing?'xframes':'shop-'.$id;
  if($link||!isset($_POST['confirm_setup'])||!isset(shopPool()[$key])||($existing!==($s['name']==='XFrames')))problem('Confirm the correct unassigned database.');
  $registered=query('SELECT * FROM businesses WHERE database_key=? OR id=? FOR UPDATE',$key,$biz)->fetchAll();
  if($existing){
   if(count($registered)!==1||$registered[0]['id']!==$biz||$registered[0]['database_key']!==$key)problem('Check XFrames registry.');
  }else{
   if($registered)problem('Database already assigned.');
   if(!$location||strlen($location)>140)problem('Enter a location.');
   query('INSERT INTO businesses(id,business_name,database_key) VALUES(?,?,?)',$biz,$s['name'],$key);
   query("INSERT INTO locations(business_id,id,location_name) VALUES(?,'main',?)",$biz,$location);
  }
  $c=tenant($key);
  foreach(array_unique(array_merge(array_keys(shopPool()),query('SELECT database_key FROM businesses')->fetchAll(PDO::FETCH_COLUMN),['barnesps_management','barnesps_staging'])) as $other){
   if($other===$key)continue;
   if(!preg_match('/^barnesps_[a-z0-9_]+$/D',$other))problem('Invalid database registration.');
   try{$c->query("SELECT 1 FROM `$other`.".($other==='barnesps_management'?'businesses':'customers').' LIMIT 0');}
   catch(PDOException $e){if(in_array($e->errorInfo[1]??0,[1044,1142],true))continue;throw $e;}
   problem('Shop account has cross-database access.');
  }
  $tables=$c->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
  $run=function($file)use($c){foreach(explode(';',file_get_contents(__DIR__.'/'.$file)) as $stmt)if(trim($stmt)!=='')$c->exec($stmt);};
  if(!$tables&&!$existing){
   $run('empty.sql');
   $c->prepare('INSERT INTO business_identity(singleton,business_id) VALUES(1,?)')->execute([$biz]);
  }
  verifyTenant($c,$biz);
  if(!in_array('sync_lock',$tables,true))$run('extras.sql');
  $c->query('SELECT request_digest,staff_id FROM change_log LIMIT 0');
  foreach(['customers','balls','drill_layouts','shop_stock','shop_employees'] as $name)$c->query("SELECT 1 FROM $name LIMIT 0");
  if(!$c->query('SELECT singleton FROM sync_lock WHERE singleton=1')->fetchColumn())problem('Incomplete schema.');
  query('INSERT INTO cloud_shops(shop,business_id) VALUES(?,?)',$id,$biz);
  audit($id,'Cloud provisioned, paused · '.$key);
  return;
 }
 if(!$link)problem('Prepare this shop first.');
 $biz=$link['business_id'];
 if($op==='pauseCloud'){
  query('UPDATE cloud_shops SET online=0 WHERE shop=?',$id);
  query('UPDATE businesses SET enabled=0 WHERE id=?',$biz);
  audit($id,'Paused cloud');
  return;
 }
 if(!active($s))problem('Active license required.');
 $c=tenant($link['database_key']);
 verifyTenant($c,$biz);
 if($op==='enableCloud'){
  query('UPDATE cloud_shops SET online=1 WHERE shop=?',$id);
  query('UPDATE businesses SET enabled=1 WHERE id=?',$biz);
  audit($id,'Enabled cloud');
  return;
 }
 $device=(int)($_POST['computer']??0);
 $loc=$_POST['location_id']??'';
 $name=trim($_POST['employee']??'');
 if(!$name||strlen($name)>100||!query('SELECT id FROM pilot_devices WHERE shop=? AND id=? AND revoked=0 AND token_hash IS NOT NULL FOR UPDATE',$id,$device)->fetchColumn()||!query('SELECT id FROM locations WHERE business_id=? AND id=? AND enabled=1',$biz,$loc)->fetchColumn())problem('Select an activated computer, location and staff member.');
 $old=query('SELECT * FROM cloud_access WHERE device=? FOR UPDATE',$device)->fetch();
 $renew=$old&&$old['staff_name']===$name&&$old['location_id']===$loc&&$old['business_id']===$biz;
 $staff=$renew?$old['staff_id']:bin2hex(random_bytes(16));
 $secret=bin2hex(random_bytes(32));
 if(!$renew)$c->prepare('INSERT INTO shop_employees VALUES(?,?,?,UTC_TIMESTAMP())')->execute([$staff,$name,$device]);
 query('INSERT INTO cloud_access VALUES(?,?,?,?,?,?,UTC_TIMESTAMP()+INTERVAL 30 DAY) ON DUPLICATE KEY UPDATE location_id=?,staff_id=?,staff_name=?,staff_hash=?,expires=UTC_TIMESTAMP()+INTERVAL 30 DAY',$device,$biz,$loc,$staff,$name,hash('sha256',$secret,true),$loc,$staff,$name,hash('sha256',$secret,true));
 audit($id,'Assigned cloud access · computer '.$device.' · '.$loc);
 $_SESSION['cloud_secret']=$secret;
}
