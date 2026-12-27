<?php
declare(strict_types=1);
// Called by shop.php after license, device, employee and tenant checks.
if(!isset($user,$registry,$db,$route))exit;
$shop=$user['shop'];
$birthday_supported=($user['birthday_supported']??false)===true;
$input=$decision??json_decode(file_get_contents('php://input',false,null,0,4096),true);
if(!is_array($input))reply(400,['error'=>'invalid_request']);
$decide=$route==='decide';
$email=$input['email']??'';
if(!is_string($email)||strlen($email)>254||($decide&&!$email))reply(400,['error'=>'invalid_email']);
$count=(int)rows($registry,'SELECT COUNT(*) n FROM join_people WHERE shop=? AND review=1',[$shop])[0]['n'];
if(!$email){
 $page=max(0,min((int)($input['page']??0),max(0,(int)ceil($count/20)-1)));
 $list=rows($registry,'SELECT email,location,profile,verified FROM join_people WHERE shop=? AND review=1 ORDER BY verified,email LIMIT 20 OFFSET '.($page*20),[$shop]);
 foreach($list as &$r){$r['name']=json_decode($r['profile'],true)['name'];unset($r['profile']);}
 reply(200,compact('count','list','page'));
}
$row=rows($registry,'SELECT email,location,profile,verified,subscribed FROM join_people WHERE shop=? AND email=? AND review=1'.($decide?' FOR UPDATE':''),[$shop,$email])[0]??null;
if(!$row)reply(409,['error'=>'changed']);
$email=$row['email'];
$version=hash('sha256',json_encode([$shop,$row],JSON_THROW_ON_ERROR));
$profile=json_decode($row['profile'],true,8,JSON_THROW_ON_ERROR);
$name=$profile['name'];$phone=$profile['phone']??'';
$birthday=$profile['birthday']??'';
if(!is_string($birthday)||($birthday!==''&&(!preg_match('~^(\d\d)/(\d\d)$~D',$birthday,$m)||!checkdate((int)$m[1],(int)$m[2],2000))))$birthday='';
$profile['birthday']=$birthday;
$source='join:'.hash('sha256',$shop.'|'.$email);
if(!$decide){
 $term=$input['term']??'';
 if(!is_string($term)||strlen($term)>200)reply(400,['error'=>'invalid_query']);
 $num=preg_replace('/\D/','',$phone);
 $cols='SELECT id,full_name,email,phone,revision'.($birthday_supported?',birthday':'').' FROM customers WHERE deleted_utc IS NULL AND ';
 $matches=$term!==''?rows($db,$cols."(LOCATE(?,full_name)>0 OR LOCATE(?,email)>0 OR LOCATE(?,phone)>0) ORDER BY full_name,id LIMIT 25",[$term,$term,$term]):
 rows($db,$cols."(source_id=? OR LOWER(TRIM(email))=? OR LOWER(TRIM(full_name))=LOWER(?) OR (?<>'' AND REGEXP_REPLACE(phone,'[^0-9]','')=?)) ORDER BY full_name,id LIMIT 25",[$source,$email,$name,$num,$num]);
 unset($row['profile']);
 reply(200,compact('count','row','version','profile','matches','birthday_supported'));
}
if(($input['version']??null)!==$version)reply(409,['error'=>'changed']);
$action=$input['action']??'';
$changes=$input['fields']??[];
if(!is_array($changes)||!array_is_list($changes)||!in_array($action,['link','create','dismiss'],true)||($action!=='link'&&$changes))reply(400,['error'=>'invalid_action']);
$customer=null;$revision=0;
if($action==='create'){
 if(rows($db,'SELECT id FROM customers WHERE source_id=?',[$source]))reply(409,['error'=>'already_created']);
 $customer=bin2hex(random_bytes(16));$revision=1;
 $notes='Online signup · '.$row['location'].(!empty($profile['birthday'])?' · Birthday '.$profile['birthday']:'').(!empty($profile['hand'])?' · '.$profile['hand'].' handed':'');
 if($birthday_supported){
  $db->prepare('INSERT INTO customers(id,source_id,full_name,email,phone,notes,birthday) VALUES(?,?,?,?,?,?,?)')->execute([$customer,$source,$name,$email,$phone,$notes,$birthday]);
 }else $db->prepare('INSERT INTO customers(id,source_id,full_name,email,phone,notes) VALUES(?,?,?,?,?,?)')->execute([$customer,$source,$name,$email,$phone,$notes]);
}elseif($action==='link'){
 $customer=$input['customer']??null;
 if(!is_string($customer)||!$customer)reply(400,['error'=>'invalid_customer']);
 $current=rows($db,'SELECT revision FROM customers WHERE id=? AND deleted_utc IS NULL FOR UPDATE',[$customer])[0]??null;
 if(!$current||(int)$current['revision']!==($input['revision']??null))reply(409,['error'=>'changed']);
 $available=['full_name'=>$name,'email'=>$email,'phone'=>$phone];
 if($birthday_supported)$available['birthday']=$birthday;
 $set=[];$values=[];
 foreach(array_unique($changes) as $field){
  if(!is_string($field)||empty($available[$field]))reply(400,['error'=>'invalid_field']);
  $set[]=$field.'=?';$values[]=$available[$field];
 }
 if($set){
  $db->prepare('UPDATE customers SET '.implode(',',$set).', revision=revision+1 WHERE id=?')->execute([...$values,$customer]);
  $revision=(int)$current['revision']+1;
 }
}
if($revision)$db->prepare("INSERT INTO change_log(mutation_id,device_id,staff_id,entity,record_id,revision,operation) VALUES(?,?,?,'customer',?,?,'upsert')")->execute([bin2hex(random_bytes(16)),$user['device_id'],$user['staff_id'],$customer,$revision]);
$registry->prepare('UPDATE join_people SET customer=?,review=0 WHERE shop=? AND email=? AND review=1')->execute([$customer,$shop,$email]);
$registry->prepare('INSERT INTO join_events(shop,email,location,event_type,occurred) VALUES(?,?,?,?,UTC_TIMESTAMP())')->execute([$shop,$email,$row['location'],'review-'.$action]);
$db->commit();
$registry->commit();
reply(200,['saved'=>true,'customer'=>$customer]);
