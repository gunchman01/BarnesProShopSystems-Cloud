<?php
declare(strict_types=1);

// Called only inside the owner POST transaction, with the pilot_shops row locked.
function changeShop(array $s,string $op):never{
 global $db;
 $id=(int)$s['id'];
 $entry=query('SELECT * FROM pilot_archive WHERE shop=? FOR UPDATE',$id)->fetch();
 $link=query('SELECT c.business_id,c.online,b.database_key,b.enabled FROM cloud_shops c JOIN businesses b ON b.id=c.business_id WHERE c.shop=? FOR UPDATE',$id)->fetch();
 $biz=$link['business_id']??null;
 $key=$link['database_key']??null;
 if($op==='archiveShop'){
  if($entry||($_POST['archive_name']??null)!==$s['name']||!isset($_POST['confirm_archive']))problem('Check the shop and confirm archive.');
  query('INSERT INTO pilot_archive(shop,archived_utc,confirmation,business_id,database_key) VALUES(?,UTC_TIMESTAMP(),?,?,?)',$id,bin2hex(random_bytes(16)),$biz,$key);
  query('UPDATE pilot_shops SET enabled=0 WHERE id=?',$id);
  if($link){
   query('UPDATE cloud_shops SET online=0 WHERE shop=?',$id);
   query('UPDATE businesses SET enabled=0 WHERE id=?',$biz);
  }
  audit($id,'Shop archived. License suspended and cloud paused.');
  $notice='Archived '.$s['name'].'. Open Archived shops to restore or delete.';
 }else{
  if(!$entry||$entry['deleted_utc']||$s['enabled']||!empty($link['online'])||!empty($link['enabled'])||
     $entry['business_id']!==$biz||$entry['database_key']!==$key||
     !is_string($_POST['receipt']??null)||!hash_equals($entry['confirmation'],$_POST['receipt']))
   problem('Archive changed. Refresh and review the shop again.');
  if($op==='restoreShop'){
   query('DELETE FROM pilot_archive WHERE shop=?',$id);
   audit($id,'Restored to shop list. Access remains suspended.');
   $notice='Restored '.$s['name'].'. Review the license and enable cloud access separately.';
  }elseif($op==='deleteShop'){
   if(($_POST['exact_name']??null)!==$s['name']||!isset($_POST['confirm_delete']))
    problem('Type the exact shop name and confirm permanent deletion.');
   query('SELECT id FROM pilot_plan_lock WHERE id=1 FOR UPDATE');
   $slot=query('SELECT founder_number FROM pilot_plans WHERE shop=? FOR UPDATE',$id)->fetchColumn();
   $devices=query('SELECT id FROM pilot_devices WHERE shop=? FOR UPDATE',$id)->fetchAll(PDO::FETCH_COLUMN);
   foreach($devices as $device){
    $assignment=query('SELECT business_id FROM cloud_access WHERE device=? FOR UPDATE',$device)->fetchColumn();
    if($assignment!==false&&$assignment!==$biz)problem('Unexpected device assignment. Review the database mapping.');
    query('DELETE FROM cloud_access WHERE device=?',$device);
   }
   query('DELETE FROM pilot_devices WHERE shop=?',$id);
   query('DELETE FROM pilot_audit WHERE shop=?',$id);
   query('DELETE FROM pilot_plans WHERE shop=?',$id);
   if($link){
    query('DELETE FROM cloud_shops WHERE shop=?',$id);
    query('DELETE FROM locations WHERE business_id=?',$biz);
    query('DELETE FROM businesses WHERE id=?',$biz);
   }
   query('UPDATE pilot_archive SET deleted_utc=UTC_TIMESTAMP(),founder_number=? WHERE shop=?',$slot?:null,$id);
   if(query('DELETE FROM pilot_shops WHERE id=? AND enabled=0',$id)->rowCount()!==1)problem('Shop changed. Deletion cancelled.');
   $notice='Deleted registration for '.$s['name'].'. Existing backups, local files and any dedicated database remain intact.';
  }else problem('Invalid action.');
 }
 $db->commit();
 unset($_SESSION['cloud_secret'],$_SESSION['code']);
 $_SESSION['notice']=$notice;
 redirect();
}

function archiveButton(array $s):void{
 echo '<details><summary>Archive shop</summary><p>Hides this shop, suspends licensing and pauses cloud sync. Computers may retain offline access until their cached license expires. Records and assignments are kept.</p>';
 form('archiveShop',(int)$s['id']);
 echo '<input type="hidden" name="archive_name" value="'.e($s['name']).'"><label><input type="checkbox" name="confirm_archive" required> Archive '.e($s['name']).' and pause access</label><button class="quiet">Archive shop</button></form></details>';
}
function archiveList():void{
 global $backups;
 $list=query('SELECT a.*,s.name FROM pilot_archive a JOIN pilot_shops s ON s.id=a.shop WHERE a.deleted_utc IS NULL ORDER BY a.archived_utc DESC')->fetchAll();
 echo '<details><summary>Archived shops ('.count($list).')</summary>';
 foreach($list as $r){
  $id=(int)$r['shop'];
  $name=e($r['name']);
  $receipt='<input type="hidden" name="receipt" value="'.e($r['confirmation']).'">';
  echo '<section><h2>'.$name.'</h2><p>Archived '.e($r['archived_utc']).' UTC · '.e($r['database_key']??'No dedicated database').' · Shop #'.$id.'</p>';
  if($backups&&$r['database_key'])backupPanel($id);
  form('restoreShop',$id);
  echo $receipt.'<button>Restore shop</button></form><p>Restoring returns the shop to the list with access still paused.</p>';
  echo '<details><summary>Delete shop permanently</summary><p>This removes the registration, license, device keys, staff assignments, feedback and activity history. You cannot undo it here. Scheduled backups for this shop stop. The dedicated database, existing backups and computer files remain. The database name stays reserved.</p>';
  form('deleteShop',$id);
  echo $receipt.'<label>Type <strong>'.$name.'</strong> exactly<input name="exact_name" autocomplete="off" required></label><label><input type="checkbox" required name="confirm_delete"> I have reviewed backups and understand this permanently removes the registration.</label><button class="quiet">Delete shop permanently</button></form></details></section>';
 }
 echo '</details>';
}
