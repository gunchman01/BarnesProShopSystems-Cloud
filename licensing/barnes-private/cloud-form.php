<?php $link=query('SELECT c.*,b.database_key FROM cloud_shops c JOIN businesses b ON b.id=c.business_id WHERE c.shop=?',$id)->fetch();?>
<details><summary>Shop database · <?=$link?($link['online']?'Online':'Paused'):'Unassigned'?></summary>
<?php if(!$link):form('provision',$id)?>
<label>Dedicated database<select required name="database_key"><option value="">Choose database</option>
<?php foreach(array_keys(shopPool()) as $key):if(query('SELECT shop FROM pilot_archive WHERE database_key=?',$key)->fetchColumn())continue;if(($key==='barnesps_xframes')!==($s['name']==='XFrames'))continue;?>
<option><?=e($key)?></option><?php endforeach?></select></label>
<?php if($s['name']!=='XFrames'):?><label>First location<input name="location" maxlength="140" required></label><?php endif?>
<label><input required type="checkbox" name="confirm_setup"> I verified this database belongs to this shop and backed it up.</label>
<button>Prepare database</button></form>
<?php else:?>
<p><?=e($link['database_key'])?> · <?=e($link['business_id'])?></p>
<?php if($backups && $link['business_id']==='xframes' && $link['database_key']==='barnesps_xframes'):?>
<p><a href="./index.php?xframes_import=1">Import XFrames bowler data</a></p>
<?php endif?>
<?php form($link['online']?'pauseCloud':'enableCloud',$id)?><button><?=$link['online']?'Pause cloud access':'Enable cloud access'?></button></form>
<p>One shared workstation assignment per activated computer. Issuing another token replaces the previous assignment.</p>
<?php form('assignCloud',$id)?>
<label>Computer<select name="computer" required><option value="">Choose computer</option>
<?php foreach(query('SELECT d.id,d.label,a.staff_name,a.expires FROM pilot_devices d LEFT JOIN cloud_access a ON a.device=d.id WHERE d.shop=? AND d.revoked=0 AND d.token_hash IS NOT NULL',$id) as $d):?>
<option value="<?=$d['id']?>"><?=e($d['label'].' #'.$d['id'].' · '.($d['staff_name']??'Unassigned').' '.$d['expires'])?></option><?php endforeach?></select></label>
<label>Location<select name="location_id" required><option value="">Choose location</option><?php foreach(query('SELECT * FROM locations WHERE enabled=1 AND business_id=?',$link['business_id']) as $loc):?>
<option value="<?=e($loc['id'])?>"><?=e($loc['location_name'])?></option><?php endforeach?></select></label>
<label>Staff name<input required name="employee" maxlength="100"></label><button>Issue staff token</button></form>
<?php endif?></details>
