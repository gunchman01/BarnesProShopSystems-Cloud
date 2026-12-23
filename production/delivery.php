<?php
declare(strict_types=1);
function pilotStop(PDO $registry,string $reason):never{
    if($registry->inTransaction())$registry->rollBack();
    reply(200,['reason'=>$reason]);
}
function pilotShop(string $private,array $user,string $target):bool{
    $file=$private.'campaign-pilot.php';
    if(!is_readable($file)||!$target||$user['business_name']!=='Barnes Test Shop')return false;
    $config=require $file;
    return ($config['business']??null)===$user['business_id'];
}
function pilotDispatch(PDO $registry,PDO $db,string $private,array $user,string $target,array $draft,array $brand,array $in):never{
    $shop=(int)$user['shop'];$id=$draft['id'];$biz=$user['business_id'];$device=$user['device_id'];
    $send=$in['action']==='deliver';
    $track=($in['track']??false)===true;
    $registry->beginTransaction();
    $license=rows($registry,'SELECT id FROM pilot_shops WHERE id=? AND enabled=1 AND marketing=1 AND (expires IS NULL OR expires>=UTC_DATE()) FOR UPDATE',[$shop]);
    $policy=rows($registry,'SELECT * FROM campaign_policy WHERE shop=? AND customer_allowed=1 FOR UPDATE',[$shop])[0]??null;
    if(!$license||!$policy)pilotStop($registry,'Customer delivery is disabled in Barnes Admin.');
    $page=rows($registry,"SELECT slug,brand FROM join_pages WHERE shop=? AND business=? AND enabled=1 AND slug='barnes-test' FOR UPDATE",[$shop,$biz])[0]??null;
    if(!$page||!$brand['leave']||campaignBrand($page)!==$brand)pilotStop($registry,'Check the Barnes Test Shop signup page and refresh.');
    if(!trim($draft['contact']))pilotStop($registry,'Add the shop postal address under Contact and save.');
    if(!rows($registry,'SELECT id FROM campaign_drafts WHERE shop=? AND id=? AND revision=? FOR UPDATE',[$shop,$id,$draft['revision']]))pilotStop($registry,'Draft changed. Reopen it.');
    if(rows($registry,'SELECT state FROM campaign_delivery WHERE shop=? AND draft=?',[$shop,$id]))pilotStop($registry,'This draft has already been attempted. Check delivery history.');
    $counts=rows($registry,"SELECT COUNT(*) m,COUNT(IF(created>=UTC_DATE(),1,NULL)) d FROM campaign_delivery WHERE shop=? AND created>=DATE_FORMAT(UTC_DATE(),'%Y-%m-01')",[$shop])[0];
    $left=min($policy['customer_day']-$counts['d'],$policy['customer_month']-$counts['m']);
    if($left<=0)pilotStop($registry,'Customer email allowance reached.');
    $p=rows($registry,"SELECT p.email,p.customer,p.location,p.opted,p.verified,l.location_name FROM join_people p JOIN locations l ON l.id=p.location AND l.business_id=? AND l.enabled=1 WHERE p.shop=? AND p.email=? AND p.verified IS NOT NULL AND p.subscribed=1 AND p.opted IS NOT NULL AND p.removed IS NULL AND p.review=0 AND p.customer IS NOT NULL FOR UPDATE",[$biz,$shop,$target])[0]??null;
    if(!$p||strcasecmp($p['email'],$target)!==0||($draft['location_id']!==''&&$p['location']!==$draft['location_id'])||
       !rows($db,'SELECT id FROM customers WHERE id=? AND deleted_utc IS NULL',[$p['customer']]))
        pilotStop($registry,'No eligible signup matches the approved mailbox and selected location.');
    $fingerprint=hash('sha256',serialize([$p,$target,$draft,$brand,$track,$policy['revision'],$user['staff_id']]),true);
    if(!$send){
        $token=bin2hex(random_bytes(24));
        $registry->prepare('REPLACE INTO campaign_reviews VALUES(?,?,?,?,?,UTC_TIMESTAMP()+INTERVAL 5 MINUTE)')->execute([$shop,$id,$device,hash('sha256',$token,true),$fingerprint]);
        $registry->commit();
        reply(200,['email'=>$target,'location'=>$p['location_name'],'left'=>$left,'token'=>$token]);
    }
    if(($in['confirm']??false)!==true||!is_string($in['token']??null)||
        !rows($registry,'SELECT draft FROM campaign_reviews WHERE shop=? AND draft=? AND device=? AND token_hash=? AND fingerprint=? AND expires>UTC_TIMESTAMP() FOR UPDATE',[$shop,$id,$device,hash('sha256',$in['token'],true),$fingerprint]))
        pilotStop($registry,'Confirmation expired or details changed. Review the recipient again.');
    require_once $private.'signup-smtp.php';
    $mail=signupMailer();
    $mail->addAddress($target);
    $message=$track?trackTestLinks($registry,$shop,$draft,$brand):null;
    composeCampaign($mail,$user['business_name'],$draft,$brand,true,$track);
    $registry->prepare("INSERT INTO campaign_delivery VALUES(?,?,?,?,?,UTC_TIMESTAMP(),'reserved',?)")->execute([$shop,$id,$draft['revision'],$target,$draft['subject'],$message]);
    $registry->prepare('DELETE FROM campaign_reviews WHERE shop=? AND draft=?')->execute([$shop,$id]);
    $registry->commit();
    try{$ok=(bool)$mail->send();}catch(Throwable $e){$ok=false;}
    $registry->prepare('UPDATE campaign_delivery SET state=? WHERE shop=? AND draft=?')->execute([$ok?'accepted':'uncertain',$shop,$id]);
    reply(200,['accepted'=>$ok]);
}
