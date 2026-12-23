<?php
$p=query('SELECT * FROM join_pages WHERE shop=? AND business=?',$id,$link['business_id'])->fetch();
$b=branding(json_decode($p['brand']??'{}',true));
?>
<details><summary>Customer signup · <?=!empty($p['enabled'])?'Enabled':'Off'?></summary>
<?php form('joinPage',$id)?>
<label>Shop URL ending (permanent so printed codes stay valid)<input name="slug" pattern="[a-z0-9]+(-[a-z0-9]+)*" maxlength="54" required value="<?=e($p['slug']??'')?>" <?=$p?'readonly':''?>></label>
<label>Email subscriber limit (0 for unlimited)<input name="maxSubscribers" required type="number" min="0" max="1000000" value="<?=(int)($p['subscriber_limit']??0)?>"></label>
<label><input type="checkbox" name="live" <?=!empty($p['enabled'])?'checked':''?>> Enable online signup</label>
<?php foreach($b as $k=>$v):?><label><?=ucfirst($k)?> <?=in_array($k,['logo','website','facebook'])?'HTTPS URL':''?><input name="<?=$k?>" type="<?=$k==='color'?'color':'text'?>" value="<?=e($v)?>"></label><?php endforeach?>
<button>Save signup page</button></form>
<?php if($p):
$url='https://barnesproshopsystems.com/join/'.$p['slug'];
foreach(array_merge([['id'=>'','location_name'=>'All locations']],query('SELECT id,location_name FROM locations WHERE business_id=? AND enabled=1',$link['business_id'])->fetchAll()) as $loc):
$u=$url.($loc['id']?'/'.$loc['id']:'');?>
<p><?=e($loc['location_name'])?> · <a target="_blank" rel="noopener" href="<?=e($u)?>"><?=e($u)?></a> · <a target="_blank" rel="noopener" href="https://api.barnesproshopsystems.com/join/?path=<?=e(substr($u,strlen('https://barnesproshopsystems.com/join/')))?>&amp;print=1">QR &amp; sign</a></p>
<?php endforeach;?>
<p><?=query('SELECT COUNT(*) FROM join_people WHERE shop=? AND subscribed=1',$id)->fetchColumn()?> subscribed · <?=query('SELECT COUNT(*) FROM join_people WHERE shop=? AND removed IS NOT NULL AND subscribed=0',$id)->fetchColumn()?> unsubscribed</p>
<details><summary>Recent activity</summary><?php foreach(query('SELECT * FROM join_events WHERE shop=? ORDER BY id DESC LIMIT 15',$id) as $r):?><p><?=e($r['occurred'].' UTC · '.$r['event_type'].' · '.$r['location'])?></p><?php endforeach?></details>
<?php foreach(query('SELECT * FROM join_people WHERE shop=? AND review=1',$id) as $r):?>
<p>Review possible duplicate · <?=e($r['email'].' · '.$r['profile'].' · '.$r['location'])?></p>
<?php form('joinReviewed',$id)?><input type="hidden" name="email" value="<?=e($r['email'])?>"><button>Reviewed in customer list</button></form>
<?php endforeach;endif?></details>
