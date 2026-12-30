<?php
declare(strict_types=1);
// Called only after the production device, employee and tenant checks.
if(!isset($user,$db,$registry,$private)||empty($writes))exit;
$p=json_decode(file_get_contents('php://input',false,null,0,32769),true,4);
foreach(['customer'=>64,'email'=>254,'subject'=>640,'body'=>20000,'request'=>36,'location'=>100] as $key=>$max){
 if(!is_string($p[$key]??null)||!trim($p[$key])||strlen($p[$key])>$max||str_contains($p[$key],chr(0)))reply(422,['error'=>'pickup_fields']);
}
if(!preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D',$p['request'])||
 preg_match('/[[:cntrl:]]/',$p['subject'])||$p['location']!==$user['location_id'])reply(422,['error'=>'pickup_fields']);
$recipient=trim((string)(rows($db,'SELECT email FROM customers WHERE id=? AND deleted_utc IS NULL',[$p['customer']])[0]['email']??''));
if(!filter_var($recipient,FILTER_VALIDATE_EMAIL)||$recipient!==$p['email'])reply(409,['error'=>'pickup_changed']);
$db->commit();
$shop=(int)$user['shop'];
$page=rows($registry,'SELECT brand FROM join_pages WHERE shop=? AND business=?',[$shop,$user['business_id']])[0]??[];
$brand=json_decode($page['brand']??'{}',true);
$logo=$brand['logo']??'';
$color=preg_match('/^#[0-9a-f]{6}$/iD',$brand['color']??'')?$brand['color']:'#23bda9';
$name=preg_replace('/[[:cntrl:]]/',' ',$user['business_name']);
$esc=static fn($s)=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$img=is_string($logo)&&str_starts_with($logo,'https://')&&filter_var($logo,FILTER_VALIDATE_URL)?'<img width="96" alt="" src="'.$esc($logo).'"><br>':'';
require_once $private.'shop-mail.php';
try{$mail=shopMailer($registry,$private,$shop,$user['business_id'],$name);}catch(Throwable $e){reply(503,['error'=>'mail_not_ready']);}
$mail->addAddress($recipient);
$mail->Subject=$p['subject'];
$mail->isHTML(true);
$mail->AltBody=$name."\n\n".$p['body'];
$mail->Body='<html><body><div style="max-width:580px;margin:auto;font:16px/1.6 Arial;color:#132439;border-top:6px solid '.$color.'"><div style="background:#112037;color:white;padding:20px">'.$img.'<strong>'.$esc($name).'</strong></div><div style="padding:20px">'.nl2br($esc($p['body'])).'</div></div></body></html>';
// Serialize reservations per shop. Never repeat an uncertain SMTP submission.
$registry->beginTransaction();
if(!rows($registry,'SELECT id FROM pilot_shops WHERE id=? AND enabled=1 FOR UPDATE',[$shop]))reply(403,['error'=>'access_denied']);
$args=[$shop,$p['request']];
$prev=rows($registry,'SELECT customer,accepted FROM pickup_receipts WHERE shop=? AND request_id=?',$args)[0]??null;
if($prev){
 if($prev['customer']!==$p['customer']||!$prev['accepted'])reply(409,['error'=>'pickup_uncertain']);
 reply(200,['accepted'=>$prev['accepted'].' UTC']);
}
$usage=rows($registry,'SELECT COUNT(*) total, SUM(customer=?) attempts FROM pickup_receipts WHERE shop=? AND created>=UTC_DATE()',[$p['customer'],$shop])[0];
if($usage['total']>=100||$usage['attempts']>=5)reply(429,['error'=>'pickup_limit']);
$registry->prepare('INSERT INTO pickup_receipts(shop,request_id,customer,created) VALUES(?,?,?,UTC_TIMESTAMP())')->execute([...$args,$p['customer']]);
$registry->commit();
try{
 if(!$mail->send())throw new RuntimeException();
 $time=gmdate('Y-m-d H:i:s');
 $registry->prepare('UPDATE pickup_receipts SET accepted=? WHERE shop=? AND request_id=?')->execute([$time,...$args]);
 reply(200,['accepted'=>$time.' UTC']);
}catch(Throwable $e){reply(502,['error'=>'pickup_uncertain']);}
