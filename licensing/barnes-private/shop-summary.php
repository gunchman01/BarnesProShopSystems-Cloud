<?php
declare(strict_types=1);
if(!isset($_SESSION['owner'],$db))exit;
header('Content-Type: text/html; charset=utf-8');
$id=filter_var($_POST['shop']??null,FILTER_VALIDATE_INT);
if(!$id||$id<1)stop(400,'Invalid shop.');
session_write_close();
$s=query('SELECT s.enabled,s.expires FROM pilot_shops s LEFT JOIN pilot_archive a ON a.shop=s.id WHERE s.id=? AND a.shop IS NULL',$id)->fetch();
if(!$s)stop(404,'Shop unavailable.');
$link=$onboard?query('SELECT c.business_id,c.online,b.enabled,b.database_key FROM cloud_shops c JOIN businesses b ON b.id=c.business_id WHERE c.shop=?',$id)->fetch():null;
$devices=query('SELECT id,label,version,last_seen FROM pilot_devices WHERE shop=? AND revoked=0 AND token_hash IS NOT NULL ORDER BY last_seen DESC,id',$id)->fetchAll();
$latest=null;
if(is_readable(__DIR__.'/software.php')){
 require_once __DIR__.'/software.php';
 $latest=softwareRelease()['version']??null;
}
$access=!$onboard?'Setup unavailable':(!$link?'Unassigned':(!$link['online']||!$link['enabled']?'Paused':(!active($s)?'License inactive':'Enabled')));
$health='Unassigned';
$backup='Unavailable';
$counts=$stock=$activity=null;
$time=fn($ts)=>$ts?$ts.' UTC':'None recorded';
if($link){
 if($backups){
  $dir=__DIR__.'/backups/'.$id;
  if(!is_link(dirname($dir))&&!is_link($dir)&&(!file_exists($dir)||is_readable($dir))){
   $files=copies($dir);
   $backup=$files?gmdate('Y-m-d H:i:s',filemtime($files[0])).' UTC':'None recorded';
   if(is_file($dir.'/failed'))$backup.=' · Latest attempt failed';
  }
 }
 $health='Check connection';
 try{
  $c=tenant($link['database_key']);
  $c->exec("SET time_zone='+00:00'");
  $c->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
  $c->beginTransaction();
  verifyTenant($c,$link['business_id']);
  $row=$c->query("SELECT
    (SELECT COUNT(*) FROM customers WHERE deleted_utc IS NULL) customers,
    (SELECT COUNT(*) FROM balls b JOIN customers u ON u.id=b.customer_id WHERE b.deleted_utc IS NULL AND u.deleted_utc IS NULL) balls,
    (SELECT COUNT(*) FROM drill_layouts l JOIN balls b ON b.id=l.ball_id JOIN customers u ON u.id=b.customer_id WHERE l.deleted_utc IS NULL AND b.deleted_utc IS NULL AND u.deleted_utc IS NULL) layouts,
    (SELECT MAX(created_at) FROM change_log) latest")->fetch();
  $locations=query('SELECT id FROM locations WHERE enabled=1 AND business_id=?',$link['business_id'])->fetchAll(PDO::FETCH_COLUMN);
  $skus=[];$reports=0;$units=0;$stamp=null;
  foreach($c->query('SELECT location_id,quantities,reported_utc FROM shop_stock') as $r){
   if(!in_array($r['location_id'],$locations,true))continue;
   $reports++;
   $stamp=max($stamp,$r['reported_utc']);
   foreach(json_decode($r['quantities'],true,5,JSON_THROW_ON_ERROR) as [$sku,$n]){
    $skus[$sku]=true;
    $units+=$n;
   }
  }
  $c->commit();
  $health='Verified';
  $counts=$row;
  $activity=max($row['latest'],$stamp);
  $stock=$reports?number_format(count($skus)).(count($skus)===1?' SKU':' SKUs').' · '.number_format($units).($units===1?' unit':' units'):'No reports';
 }catch(Throwable $ex){
  if(isset($c)&&$c->inTransaction())$c->rollBack();
  error_log('Shop summary unavailable for shop '.$id.' at line '.$ex->getLine());
 }
}
?>
<p>Cloud access <b><?=e($access)?></b> · Database <b><?=e($health)?></b></p>
<?php if($counts):?>
<div class="shop-metrics">
<?php foreach(['customers'=>'Customers','balls'=>'Bowling balls','layouts'=>'Drill sheets'] as $field=>$label):?>
<div><small><?=$label?></small><strong><?=number_format((int)$counts[$field])?></strong></div>
<?php endforeach?>
<div><small>Shared inventory</small><strong><?=e($stock)?></strong></div>
</div>
<small>Stock reports from <?=$reports?> of <?=count($locations)?> enabled locations<?= $reports?' · Latest '.e($time($stamp)):''?></small>
<?php elseif($link):?><p>Unable to verify this shop’s database. Check its configuration and permissions.</p><?php endif?>
<dl class="shop-times">
<dt>Last successful backup</dt><dd><?=e($backup)?></dd>
<dt>Last cloud activity</dt><dd><?=$counts?e($time($activity)):'Unavailable'?></dd>
</dl>
<small>Activity includes record changes, imports and stock reports. Desktop sync completion is not tracked.</small>
<h4>Registered computers · <?=count($devices)?></h4>
<?php if($latest):?><small>Latest release · v<?=e($latest)?><?=!empty(softwareRelease()['coverage'])?' · '.e(softwareRelease()['coverage']):''?></small><?php endif?>
<?php foreach($devices as $device):
 $known=$latest&&preg_match('/^\d+\.\d+\.\d+(-beta\.\d+)?$/D',$device['version']??'');
 $behind=$known&&version_compare($device['version'],$latest,'<');?>
<div class="shop-device"><strong><?=e($device['label'])?></strong><span><?=$device['version']?'v'.e($device['version']):'Version unknown'?></span><?php if($known):?><b><?=$behind?(!empty(softwareRelease()['coverage'])?'Behind latest · check platform':'Update available'):($latest===$device['version']?'Current':'Newer build')?></b><?php endif?><small>License check · <?=e($time($device['last_seen']))?></small></div>
<?php if($behind&&active($s)&&version_compare($device['version'],'0.6.0-beta.9','<')):?>
<details><summary>Manual upgrade link · <?=e($device['label'])?></summary>
<p>Copy this private link to the registered user. It allows installer downloads for 24 hours. It cannot activate a new computer.</p>
<input aria-label="Private upgrade link" readonly value="https://updates.barnesproshopsystems.com/download/upgrade.php#<?=e(updateTicket((int)$device['id'],'manual'))?>">
</details><?php endif?>
<?php endforeach?>
<small>Checked <?=gmdate('Y-m-d H:i:s')?> UTC</small>
