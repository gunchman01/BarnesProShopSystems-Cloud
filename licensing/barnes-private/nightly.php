<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
umask(0077);
require __DIR__.'/backups.php';
$op=$argv[1]??'nightly';
if($op==='setup'){
 $f=fopen(__DIR__.'/backup.key','xb');
 guardBackup($f&&fwrite($f,bin2hex(random_bytes(32)))===64);
 exit("Key created. Save a separate private copy.\n");
}
$cfg=require __DIR__.'/license-config.php';
$db=new PDO('mysql:host=localhost;dbname=barnesps_management;charset=utf8mb4','barnesps_management',$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$rows=$db->query('SELECT c.shop,c.business_id,b.database_key FROM cloud_shops c JOIN businesses b ON b.id=c.business_id')->fetchAll(PDO::FETCH_ASSOC);
if($op==='restore'){
 $rows=array_merge($rows,$db->query('SELECT shop,business_id,database_key FROM pilot_archive WHERE deleted_utc IS NOT NULL AND database_key IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC));
 foreach($rows as $r)if((string)$r['shop']===($argv[2]??'')){
  $dir=vault((int)$r['shop']);
  $lock=lockVault($dir);
  $file=$dir.'/'.($argv[3]??'');
  guardBackup(in_array($file,copies($dir),true)&&($argv[4]??'')==='RESTORE-'.$r['business_id']);
  $key=backupKey($r);
  unpackShop($file,$key);
  guardBackup(!isset(shopPool()['barnesps_recovery'])&&!$db->query("SELECT 1 FROM businesses WHERE database_key='barnesps_recovery'")->fetchColumn());
  $target=new PDO('mysql:host=localhost;dbname=barnesps_recovery;charset=utf8mb4','barnesps_recovery',require __DIR__.'/recovery-password.php',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::MYSQL_ATTR_MULTI_STATEMENTS=>false]);
  guardBackup(!$target->query('SHOW TABLES')->fetchColumn());
  $target->exec("SET time_zone='+00:00'");
  unpackShop($file,$key,$target);
  verifyTenant($target,$r['business_id']);
  exit("Recovered to barnesps_recovery only. Verify before using.\n");
 }
 exit(2);
}
guardBackup($op==='nightly');
$bad=false;
foreach($rows as $row){
 $ok=runBackup($row);
 echo 'Shop '.$row['shop'].($ok?' verified':' FAILED').PHP_EOL;
 if(!$ok)$bad=true;
}
exit($bad?1:0);
