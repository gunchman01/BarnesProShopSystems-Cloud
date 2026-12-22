<?php
declare(strict_types=1);
require_once __DIR__.'/tenant.php';
function guardBackup(bool $test):void {
 if(!$test)throw new RuntimeException('Backup verification failed');
}
function vault(int $id):string {
 guardBackup($id>0);
 $v=__DIR__.'/backups/'.$id;
 guardBackup(is_dir($v)||@mkdir($v,0700,true)||is_dir($v));
 guardBackup(!is_link($v)&&!is_link(dirname($v)));
 return $v;
}
function copies(string $dir):array {
 $files=glob($dir.'/*.bps')?:[];
 rsort($files,SORT_STRING);
 return $files;
}
function backupKey(array $link):string {
 $secret=trim((string)file_get_contents(__DIR__.'/backup.key'));
 guardBackup((bool)preg_match('/^[a-f0-9]{64}$/D',$secret));
 return sodium_crypto_generichash(json_encode(array_values($link),JSON_THROW_ON_ERROR),hex2bin($secret),32);
}
function lockVault(string $dir){
 $lock=fopen($dir.'/lock','c');
 guardBackup($lock&&flock($lock,LOCK_EX|LOCK_NB));
 return $lock;
}
function backupTables():array {
 return ['business_identity','customers','balls','drill_layouts','change_log','shop_employees','shop_stock','sync_lock'];
}
function unpackShop(string $file,string $key,?PDO $target=null):void {
 $f=fopen($file,'rb');
 $read=function($n)use($f){
  guardBackup($n>0&&$n<=33554432);
  $bytes=stream_get_contents($f,$n);
  guardBackup(strlen($bytes)===$n);
  return $bytes;
 };
 $state=sodium_crypto_secretstream_xchacha20poly1305_init_pull($read(24),$key);
 $tables=backupTables();
 $insert=null;
 while(true){
  $frame=sodium_crypto_secretstream_xchacha20poly1305_pull($state,$read(unpack('N',$read(4))[1]));
  guardBackup($frame!==false);
  [$line,$tag]=$frame;
  if($tag===SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL){
   guardBackup(!$tables&&$line==='end'&&fgetc($f)===false);
   break;
  }
  $data=json_decode($line,true,8,JSON_THROW_ON_ERROR);
  if(isset($data['table'])){
   $t=array_shift($tables);
   guardBackup($t!==null&&$data['table']===$t);
   if($target){
    guardBackup(str_starts_with($data['ddl'],"CREATE TABLE `$t` "));
    $target->exec($data['ddl']);
   }
   $insert=null;
  }elseif($target){
   $insert??=$target->prepare("INSERT INTO `$t` VALUES (".implode(',',array_fill(0,count($data),'?')).')');
   $insert->execute(array_map(fn($v)=>$v===null?null:base64_decode($v,true),$data));
  }
 }
 fclose($f);
}
function saveShop(array $link):void {
 $dir=vault((int)$link['shop']);
 $lock=lockVault($dir);
 $key=backupKey($link);
 $db=tenant($link['database_key']);
 $db->exec("SET time_zone='+00:00'");
 $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
 $db->beginTransaction();
 verifyTenant($db,$link['business_id']);
 $list=$db->query("SELECT TABLE_NAME FROM information_schema.tables WHERE table_schema=DATABASE() AND ENGINE='InnoDB'")->fetchAll(PDO::FETCH_COLUMN);
 guardBackup(!array_diff(backupTables(),$list)&&!array_diff($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN),backupTables()));
 $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
 $temp=$dir.'/writing.tmp';
 try{
  $out=fopen($temp,'wb');
  [$state,$header]=sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
  guardBackup(fwrite($out,$header)===strlen($header));
  $put=function($line,$tag=0)use(&$state,$out){
   $frame=sodium_crypto_secretstream_xchacha20poly1305_push($state,$line,'',$tag);
   $bytes=pack('N',strlen($frame)).$frame;
   guardBackup(fwrite($out,$bytes)===strlen($bytes));
  };
  foreach(backupTables() as $t){
   $ddl=$db->query("SHOW CREATE TABLE `$t`")->fetchColumn(1);
   $put(json_encode(['table'=>$t,'ddl'=>$ddl],JSON_THROW_ON_ERROR));
   foreach($db->query("SELECT * FROM `$t`",PDO::FETCH_NUM) as $row)
    $put(json_encode(array_map(fn($v)=>$v===null?null:base64_encode((string)$v),$row),JSON_THROW_ON_ERROR));
  }
  $db->commit();
  $put('end',SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
  guardBackup(fflush($out)&&fclose($out));
  unpackShop($temp,$key);
  guardBackup(rename($temp,$dir.'/'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3)).'.bps'));
  foreach(copies($dir) as $old)if(filemtime($old)<time()-30*86400)guardBackup(unlink($old));
  if(is_file($dir.'/failed'))unlink($dir.'/failed');
 }finally{if(is_file($temp))unlink($temp);}
}
function runBackup(array $row):bool {
 try{saveShop($row);return true;}
 catch(Throwable $e){
  $id=(int)$row['shop'];
  error_log("Barnes backup failed for shop $id at line ".$e->getLine());
  @touch(__DIR__."/backups/$id/failed");
  return false;
 }
}
function backupPanel(int $id):void {
 try{
  $dir=vault($id);
  $files=copies($dir);
  $last=$files?filemtime($files[0]):0;
  $status=is_file($dir.'/failed')?'Failed':(!$last?'No backup':(time()-$last>93600?'Overdue':'Current'));
  echo '<p><strong>Cloud backup · '.$status.'</strong> · '.($last?gmdate('M j, Y H:i',$last).' UTC':'Never').' · '.count($files).' copies</p>';
  if(!is_readable(__DIR__.'/backup.key')){echo '<p>Run backup setup first.</p>';return;}
  form('backupNow',$id);
  echo '<button>Backup Now</button></form>';
 }catch(Throwable){echo '<p>Backup storage unavailable</p>';}
}
