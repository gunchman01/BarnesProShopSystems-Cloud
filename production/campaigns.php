<?php
declare(strict_types=1);
if(!isset($user,$registry,$db)||empty($user['marketing']))reply(403,['error'=>'marketing_disabled']);
$db->commit();
require_once $private.'campaign-email.php';
$shop=(int)$user['shop'];
$biz=$user['business_id'];
$in=json_decode(file_get_contents('php://input',false,null,0,380000),true);
$action=$in['action']??'';
if(!in_array($action,['list','get','report','batchHistory','batchReview','batchQueue','batchCancel','subscription','save','test','write'],true))reply(400,['error'=>'invalid_action']);
if(!$writes&&in_array($action,['save','test','write','batchReview','batchQueue','batchCancel'],true))reply(403,['error'=>'write_disabled']);
require_once $private.'campaign-assistant.php';
require_once $private.'campaign-policy.php';
[$aiKey,$aiLimit]=campaignAllowance($private,$biz);
if($action==='write')writeCampaign($registry,$shop,$user['business_name'],$aiKey,$aiLimit,$in['brief']??null);
$file=$private.'campaign-test.php';
$targets=is_readable($file)?require $file:[];
$target=$targets[$biz]??'';
if(!is_string($target)||!filter_var($target,FILTER_VALIDATE_EMAIL))$target='';
require_once $private.'delivery.php';
$pilot=pilotShop($private,$user,$target);
if(in_array($action,['batchHistory','batchReview','batchQueue','batchCancel'],true)&&!$pilot)reply(403,['error'=>'pilot_disabled']);
require_once $private.'batch.php';
if($action==='batchHistory')history20($registry,$shop);
if($action==='subscription'){
 $customer=$in['customer']??'';
 if(!is_string($customer)||!$customer||strlen($customer)>64)reply(400,['error'=>'invalid_customer']);
 $c=rows($db,'SELECT email FROM customers WHERE id=? AND deleted_utc IS NULL',[$customer])[0]??null;
 $status='No linked consent';
 if($c){
  $entry=rows($registry,'SELECT * FROM join_people WHERE shop=? AND customer=? AND email=?',[$shop,$customer,trim((string)$c['email'])])[0]??null;
  if($entry)$status=$entry['removed']?'Unsubscribed':($entry['review']?'Pending review':($entry['verified']&&$entry['opted']&&$entry['subscribed']?'Subscribed':'Not subscribed'));
 }
 $slug=rows($registry,'SELECT slug FROM join_pages WHERE shop=? AND business=? AND enabled=1',[$shop,$biz])[0]['slug']??'';
 reply(200,compact('status','slug'));
}
$locations=rows($registry,'SELECT id,location_name FROM locations WHERE business_id=? AND enabled=1 ORDER BY location_name',[$biz]);
$id=$in['id']??'';
if(!is_string($id)||($id!==''&&!preg_match('/^[a-f0-9]{32}$/D',$id)))reply(400,['error'=>'invalid_id']);
$brand=campaignBrand(rows($registry,'SELECT brand,slug FROM join_pages WHERE shop=? AND business=? AND enabled=1',[$shop,$biz])[0]??null);
if($action==='batchCancel'){
 $st=$registry->prepare("UPDATE campaign_outbox SET state='canceled' WHERE shop=? AND draft=? AND state='queued'");
 $st->execute([$shop,$id]);reply(200,['canceled'=>$st->rowCount()]);
}
if($action==='list'){
 $budget=shopBudget($registry,$shop,$aiLimit,$aiKey!=='',gmdate('Y-m-d'));
 $aiLimit=$budget['ai']['daily'];
 $aiUsed=(int)(rows($registry,'SELECT attempts FROM campaign_ai_usage WHERE shop=? AND day_utc=UTC_DATE()',[$shop])[0]['attempts']??0);
 $accepted=(int)(rows($registry,'SELECT total FROM campaign_accepted WHERE shop=? AND day_utc=UTC_DATE()',[$shop])[0]['total']??0);
 $drafts=rows($registry,'SELECT id,subject,location_id,changed FROM campaign_drafts WHERE shop=? ORDER BY changed DESC,id LIMIT 100',[$shop]);
 $stats=rows($registry,"SELECT COUNT(CASE WHEN subscribed=1 AND opted IS NOT NULL AND verified IS NOT NULL AND removed IS NULL AND review=0 AND customer IS NOT NULL AND l.enabled=1 THEN 1 END) eligible,COUNT(CASE WHEN subscribed=1 THEN 1 END) subscribed,COUNT(CASE WHEN subscribed=0 AND removed IS NOT NULL THEN 1 END) unsubscribed FROM join_people p LEFT JOIN locations l ON l.id=p.location AND l.business_id=? WHERE shop=?",[$biz,$shop])[0];
 foreach($locations as &$loc)$loc['eligible']=(int)rows($registry,'SELECT COUNT(*) n FROM join_people WHERE shop=? AND location=? AND subscribed=1 AND opted IS NOT NULL AND verified IS NOT NULL AND removed IS NULL AND review=0 AND customer IS NOT NULL',[$shop,$loc['id']])[0]['n'];
 $used=(int)(rows($registry,'SELECT attempts FROM campaign_tests WHERE shop=? AND day_utc=UTC_DATE()',[$shop])[0]['attempts']??0);
 reply(200,['batch'=>$pilot,'pilot'=>$pilot,'tracking'=>true,'budget'=>$budget]+compact('aiLimit','aiUsed','brand','accepted','locations','drafts','stats','used','target')+['shopName'=>$user['business_name']]);
}
$draft=$id!==''?(rows($registry,'SELECT id,subject,body,location_id,revision FROM campaign_drafts WHERE shop=? AND id=?',[$shop,$id])[0]??null):null;
if(!$draft&&($id!==''||$action!=='save'))reply(404,['error'=>'missing_draft']);
require_once $private.'campaign-links.php';
if($action==='report')reply(200,testLinkReport($registry,$shop,$id));
if($draft){
 $draft['photo']=rows($registry,'SELECT jpg FROM campaign_photos WHERE shop=? AND id=?',[$shop,$id])[0]['jpg']??'';
 $stored=rows($registry,'SELECT design FROM campaign_designs WHERE shop=? AND id=?',[$shop,$id])[0]['design']??'{}';
 $draft+=campaignDesign(json_decode($stored,true,8,JSON_THROW_ON_ERROR));
 $draft['revision']=(int)$draft['revision'];
}
if($action==='get')reply(200,$draft);
if($draft&&(int)$draft['revision']!==($in['revision']??null))reply(409,['error'=>'changed']);
if(in_array($action,['batchReview','batchQueue'],true))review20($registry,$db,$private,$user,$target,$draft,$brand,$in);
if($action==='save'){
 $subject=$in['subject']??null;$body=$in['body']??null;$loc=$in['location_id']??null;
 if(!is_string($subject)||!is_string($body)||trim($subject)===''||trim($body)===''||preg_match('/[[:cntrl:]]/',$subject)||!preg_match('/^.{1,140}$/usD',$subject)||!preg_match('/^.{1,5000}$/usD',$body)||($loc!==''&&!in_array($loc,array_column($locations,'id'),true)))reply(422,['error'=>'check_draft']);
 try{$design=campaignDesign($in+($draft?:[]));}catch(InvalidArgumentException $e){reply(422,['error'=>'check_draft']);}
 $photo=$in['photo']??($draft['photo']??'');
 if(!validCampaignPhoto($photo)||($photo!==''&&$design['image']!==''))reply(422,['error'=>'bad_photo']);
 $registry->beginTransaction();
 if($draft){
  $st=$registry->prepare('UPDATE campaign_drafts SET subject=?,body=?,location_id=?,revision=revision+1,changed=UTC_TIMESTAMP() WHERE shop=? AND id=? AND revision=?');
  $st->execute([$subject,$body,$loc,$shop,$id,$in['revision']]);
  if(!$st->rowCount())reply(409,['error'=>'changed']);
 }else{
  $id=bin2hex(random_bytes(16));
  $registry->prepare('INSERT INTO campaign_drafts VALUES(?,?,1,?,?,?,UTC_TIMESTAMP())')->execute([$shop,$id,$subject,$body,$loc]);
 }
 $registry->prepare('INSERT INTO campaign_designs(shop,id,design) VALUES(?,?,?) ON DUPLICATE KEY UPDATE design=?')->execute([$shop,$id,json_encode($design),json_encode($design)]);
 if($photo!==''){
  $registry->prepare('INSERT INTO campaign_photos VALUES(?,?,?) ON DUPLICATE KEY UPDATE jpg=?')->execute([$shop,$id,$photo,$photo]);
 }else{
  $registry->prepare('DELETE FROM campaign_photos WHERE shop=? AND id=?')->execute([$shop,$id]);
 }
 $registry->commit();
 reply(200,['id'=>$id,'revision'=>$draft?(int)$draft['revision']+1:1]);
}
if(!$target||$target!==($in['target']??null))reply(403,['error'=>'test_address']);
require_once $private.'shop-mail.php';
try{$mail=shopMailer($registry,$private,$shop,$biz,$user['business_name']);}catch(Throwable $e){reply(503,['error'=>'mail_not_ready']);}
$mail->addAddress($target);

$day=reserveCampaign($registry,$shop,'test',$aiLimit,$aiKey!=='');
$tracking=($in['track']??false)===true;
if($tracking)$message=trackTestLinks($registry,$shop,$draft,$brand);
composeCampaign($mail,$user['business_name'],$draft,$brand);
if($tracking){
 $note='Button, website and Facebook test links count visits for 30 days.';
 $mail->Body=str_replace('</body>','<p style="text-align:center;font-size:13px">'.$note.'</p></body>',$mail->Body);
 $mail->AltBody.="\n".$note;
}
try{if(!$mail->send())throw new RuntimeException();}catch(Throwable $e){reply(502,['error'=>'test_failed']);}
if($tracking){
 try{$registry->prepare('UPDATE campaign_test_links SET accepted=1 WHERE shop=? AND message_id=?')->execute([$shop,$message]);}
 catch(Throwable $e){reply(200,['accepted'=>true,'trackingFailed'=>true]);}
}
try{
 $registry->prepare('INSERT INTO campaign_accepted VALUES(?,?,1) ON DUPLICATE KEY UPDATE total=total+1')->execute([$shop,$day]);
}catch(Throwable $e){error_log('Campaign test accepted but counter unavailable');}
reply(200,['accepted'=>true]);
