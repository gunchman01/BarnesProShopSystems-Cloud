<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$private=__DIR__.'/';
foreach(['tenant','delivery','batch','campaign-email','campaign-links','shop-mail'] as $lib)require_once $private.$lib.'.php';
function rows(PDO $db,string $sql,array $args=[]):array{
    $q=$db->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);
}
function process20(PDO $reg,string $private,array $job):void{
    $seq=$job['seq'];$shop=(int)$job['shop'];
    $reg->beginTransaction();
    $license=rows($reg,"SELECT id FROM pilot_shops WHERE id=? AND enabled=1 AND marketing=1 AND (expires IS NULL OR expires>=UTC_DATE()) FOR UPDATE",[$shop]);
    $r=rows($reg,"SELECT * FROM campaign_outbox WHERE seq=? AND state='queued' AND due<=UTC_TIMESTAMP() FOR UPDATE",[$seq])[0]??null;
    if(!$r){$reg->rollBack();return;}
    $skip=function(string $note)use($reg,$seq){
        $reg->prepare("UPDATE campaign_outbox SET state='skipped',note=? WHERE seq=?")->execute([$note,$seq]);$reg->commit();
    };
    $policy=rows($reg,"SELECT * FROM campaign_policy WHERE shop=? AND customer_allowed=1 FOR UPDATE",[$shop])[0]??null;
    $a=rows($reg,"SELECT a.*,b.business_name,b.database_key,j.slug FROM campaign_batches a JOIN cloud_shops c ON c.shop=a.shop AND c.business_id=a.business AND c.online=1 JOIN businesses b ON b.id=c.business_id AND b.enabled=1 JOIN join_pages j ON j.shop=c.shop AND j.business=c.business_id AND j.enabled=1 AND j.slug='barnes-test' JOIN bps_registry x ON x.singleton=1 AND x.environment_name='production' AND x.schema_version=1 WHERE a.shop=? AND a.draft=? FOR UPDATE",[$shop,$r['draft']])[0]??null;
    if(!$a||!$license||!$policy){$skip('Shop, signup or permission inactive');return;}
    $biz=$a['business'];$targets=require $private.'campaign-test.php';$target=$targets[$biz]??'';
    if(!filter_var($target,FILTER_VALIDATE_EMAIL)||!pilotShop($private,['business_id'=>$biz,'business_name'=>$a['business_name']],$target)||!in_array(strtolower($r['recipient']),approved20($private,$target),true)){
        $skip('Outside pilot');return;
    }
    if(strtotime($r['due'].' UTC')<time()-86400){$skip('Over 24 hours late');return;}
    if(left20($reg,$shop,gmdate('Y-m-d H:i:s'),$policy,false)<1){$skip('Allowance reached');return;}
    $tenant=tenant($a['database_key']);verifyTenant($tenant,$biz);
    $p=person20($reg,$tenant,$shop,$biz,$r['recipient'],$r['location']);
    if(!$p||$p['customer']!==$r['customer']||$p['opted']!==$r['consent_at']){$skip('Consent, location or customer changed');return;}
    $data=json_decode($a['content_json'],true,16,JSON_THROW_ON_ERROR);
    $draft=$data['draft'];$brand=$data['brand'];
    $mail=shopMailer($reg,$private,$shop,$biz,$a['business_name']);
    $mail->addAddress($r['recipient']);
    $message=$a['tracked']?trackTestLinks($reg,$shop,$draft,$brand):null;
    composeCampaign($mail,$a['business_name'],$draft,$brand,true,(bool)$a['tracked']);
    $reg->prepare("UPDATE campaign_outbox SET state='reserved',attempted=UTC_TIMESTAMP(),message_id=? WHERE seq=?")->execute([$message,$seq]);
    $reg->commit();
    try{$ok=(bool)$mail->send();}catch(Throwable $e){$ok=false;}
    $reg->prepare('UPDATE campaign_outbox SET state=? WHERE seq=?')->execute([$ok?'accepted':'uncertain',$seq]);
    if(!$ok)throw new RuntimeException();
}
try{
    $cfg=require $private.'production.php';
    if(($cfg['writes']??false)!==true)throw new RuntimeException();
    $reg=new PDO('mysql:host=localhost;dbname=barnesps_management;charset=utf8mb4','barnesps_management',$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    if(($argv[1]??'')==='--check'){
        $count=$reg->query("SELECT COUNT(*) FROM campaign_outbox WHERE state='queued'")->fetchColumn();
        echo "Campaign queue reachable. Queued recipients: ".(int)$count.". Check only. No messages submitted.\n";
        exit;
    }
    if($argc!==1)throw new RuntimeException();
    if(!(int)$reg->query("SELECT GET_LOCK('bps_campaign_worker20',0)")->fetchColumn())exit;
    $bad=false;
    foreach(rows($reg,"SELECT shop,seq FROM campaign_outbox WHERE state='queued' AND due<=UTC_TIMESTAMP() ORDER BY due,seq LIMIT 10") as $job){
        try{process20($reg,$private,$job);}
        catch(Throwable $e){
            if($reg->inTransaction())$reg->rollBack();
            error_log('Check campaign queue entry '.$job['seq'].' at '.basename($e->getFile()).' line '.$e->getLine());$bad=true;
        }
    }
    exit($bad?1:0);
}catch(Throwable $e){error_log('Campaign worker unavailable. Check the API configuration and migration.');exit(1);}
