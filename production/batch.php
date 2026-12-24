<?php
declare(strict_types=1);

function approved20(string $private,string $target):array{
    $config=require $private.'campaign-pilot.php';
    $addresses=[$target];
    foreach((array)($config['additional']??[]) as $email){
        if(is_string($email)&&filter_var($email,FILTER_VALIDATE_EMAIL))$addresses[]=strtolower($email);
    }
    return array_slice(array_values(array_unique(array_map('strtolower',$addresses))),0,10);
}
function person20(PDO $reg,PDO $db,int $shop,string $biz,string $email,string $location):?array{
    $p=rows($reg,"SELECT p.email,p.customer,p.location,p.opted,l.location_name FROM join_people p JOIN locations l ON l.business_id=? AND l.id=p.location AND l.enabled=1 WHERE p.shop=? AND p.email=? AND p.subscribed=1 AND p.opted IS NOT NULL AND p.removed IS NULL AND p.verified IS NOT NULL AND p.review=0 AND p.customer IS NOT NULL FOR UPDATE",[$biz,$shop,$email])[0]??null;
    if(!$p||strcasecmp($p['email'],$email)!==0||($location!==''&&$p['location']!==$location))return null;
    $customer=rows($db,'SELECT email FROM customers WHERE id=? AND deleted_utc IS NULL',[$p['customer']])[0]??null;
    return $customer&&strcasecmp(trim((string)$customer['email']),$email)===0?$p:null;
}
function left20(PDO $reg,int $shop,string $due,array $policy,bool $queue):int{
    $day=substr($due,0,10);
    $month=substr($day,0,7).'-01';
    $end=gmdate('Y-m-d',strtotime($month.' +1 month UTC'));
    $sql="SELECT COUNT(*) m,COUNT(IF(DATE(t)=?,1,NULL)) d FROM (
      SELECT created t FROM campaign_delivery WHERE shop=? AND created>=? AND created<?
      UNION ALL SELECT attempted FROM campaign_outbox WHERE shop=? AND attempted>=? AND attempted<?";
    $args=[$day,$shop,$month,$end,$shop,$month,$end];
    if($queue){
        $sql.=" UNION ALL SELECT due FROM campaign_outbox WHERE shop=? AND state='queued' AND due>=? AND due<?";
        array_push($args,$shop,$month,$end);
    }
    $n=rows($reg,$sql.') tally',$args)[0];
    return min($policy['customer_day']-$n['d'],$policy['customer_month']-$n['m']);
}
function history20(PDO $reg,int $shop):never{
    $items=rows($reg,"SELECT draft,subject,due,tracked,created,1 batch FROM campaign_batches WHERE shop=?
    UNION ALL SELECT draft,subject,created,message_id IS NOT NULL,created,0 FROM campaign_delivery WHERE shop=?
    ORDER BY created DESC LIMIT 50",[$shop,$shop]);
    foreach($items as &$v){
        $source=$v['batch']?'campaign_outbox':'campaign_delivery';
        $note=$v['batch']?'m.note':"''";
        $records=rows($reg,"SELECT m.recipient,m.state,$note note,(SELECT COALESCE(SUM(l.clicks),0) FROM campaign_test_links l WHERE l.shop=m.shop AND l.message_id=m.message_id AND l.created>UTC_TIMESTAMP()-INTERVAL 30 DAY) clicks FROM $source m WHERE m.shop=? AND m.draft=? ORDER BY m.recipient",[$shop,$v['draft']]);
        $v+=['total'=>count($records),'accepted'=>0,'skipped'=>0,'pending'=>0,'uncertain'=>0,'clicked'=>0,'clicks'=>0,'results'=>$records];
        foreach($records as $r){
            $state=match($r['state']){'queued'=>'pending','accepted'=>'accepted','skipped','canceled'=>'skipped',default=>'uncertain'};
            ++$v[$state];
            if($state==='accepted'&&$r['clicks']>0){++$v['clicked'];$v['clicks']+=(int)$r['clicks'];}
        }
    }
    reply(200,['items'=>$items]);
}
function review20(PDO $reg,PDO $db,string $private,array $user,string $target,array $draft,array $brand,array $in):never{
    $shop=(int)$user['shop'];$biz=$user['business_id'];$id=$draft['id'];$device=$user['device_id'];
    $queue=$in['action']==='batchQueue';$track=($in['track']??false)===true;
    $when=$in['schedule']??'';
    $now=time();
    if($when!==''){
        if(!is_string($when)||!preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:00\.000Z$/D',$when)||strtotime($when)<=$now||strtotime($when)>$now+2592000)
            pilotStop($reg,'Choose a future time within 30 days or clear the send time.');
        $now=strtotime($when);
    }
    $due=gmdate('Y-m-d H:i:s',$now);
    $reg->beginTransaction();
    $license=rows($reg,'SELECT id FROM pilot_shops WHERE id=? AND enabled=1 AND marketing=1 AND (expires IS NULL OR expires>=UTC_DATE()) FOR UPDATE',[$shop]);
    $policy=rows($reg,'SELECT * FROM campaign_policy WHERE shop=? AND customer_allowed=1 FOR UPDATE',[$shop])[0]??null;
    if(!$license||!$policy)pilotStop($reg,'Customer delivery is disabled in Barnes Admin.');
    $page=rows($reg,"SELECT slug,brand FROM join_pages WHERE shop=? AND business=? AND enabled=1 AND slug='barnes-test' FOR UPDATE",[$shop,$biz])[0]??null;
    if(!$page||!$brand['leave']||campaignBrand($page)!==$brand)pilotStop($reg,'Refresh your Barnes Test Shop signup settings.');
    if(!trim($draft['contact']))pilotStop($reg,'Add the shop postal address and save.');
    if(!rows($reg,'SELECT id FROM campaign_drafts WHERE shop=? AND id=? AND revision=? FOR UPDATE',[$shop,$id,$draft['revision']]))pilotStop($reg,'Reopen the updated draft.');
    if(rows($reg,'SELECT draft FROM campaign_delivery WHERE shop=? AND draft=? UNION ALL SELECT draft FROM campaign_batches WHERE shop=? AND draft=?',[$shop,$id,$shop,$id]))pilotStop($reg,'This draft has already been confirmed. Check campaign history.');
    $people=[];
    foreach(approved20($private,$target) as $email){
        $person=person20($reg,$db,$shop,$biz,$email,$draft['location_id']);
        if($person)$people[]=$person;
    }
    if(!$people)pilotStop($reg,'No eligible approved subscribers match this location.');
    $left=left20($reg,$shop,$due,$policy,true);
    if($left<count($people))pilotStop($reg,'Customer allowance too low for this group. Remaining on that date (UTC) · '.max(0,$left));
    $fp=hash('sha256',serialize([$people,$draft,$brand,$when,$track,$policy['revision'],$user['staff_id']]),true);
    if(!$queue){
        $token=bin2hex(random_bytes(24));
        $reg->prepare('REPLACE INTO campaign_reviews VALUES(?,?,?,?,?,UTC_TIMESTAMP()+INTERVAL 5 MINUTE)')->execute([$shop,$id,$device,hash('sha256',$token,true),$fp]);
        $reg->commit();
        reply(200,compact('token','people','due'));
    }
    if(($in['confirm']??false)!==true||!is_string($in['token']??null)||!rows($reg,'SELECT draft FROM campaign_reviews WHERE shop=? AND draft=? AND device=? AND token_hash=? AND fingerprint=? AND expires>UTC_TIMESTAMP() FOR UPDATE',[$shop,$id,$device,hash('sha256',$in['token'],true),$fp]))
        pilotStop($reg,'Review expired or audience changed. Review recipients again.');
    $reg->prepare('INSERT INTO campaign_batches VALUES(?,?,?,?,?,?,UTC_TIMESTAMP(),?)')->execute([$shop,$id,$biz,$draft['subject'],json_encode(compact('draft','brand'),JSON_THROW_ON_ERROR),(int)$track,$due]);
    $add=$reg->prepare('INSERT INTO campaign_outbox(shop,draft,recipient,customer,location,consent_at,due) VALUES(?,?,?,?,?,?,?)');
    foreach($people as $p)$add->execute([$shop,$id,$p['email'],$p['customer'],$p['location'],$p['opted'],$due]);
    $reg->prepare('DELETE FROM campaign_reviews WHERE shop=? AND draft=?')->execute([$shop,$id]);
    $reg->commit();
    reply(200,['queued'=>count($people)]);
}
