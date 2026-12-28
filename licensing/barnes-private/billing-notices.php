<?php
declare(strict_types=1);
// AOD cron only. Do not expose as a public HTTP endpoint.
if(PHP_SAPI!=='cli'){http_response_code(404);exit(2);}
ini_set('display_errors','0');
require_once __DIR__.'/billing.php';
require_once __DIR__.'/billing-stripe.php';
require_once __DIR__.'/billing-extra.php';
function query(string $q,...$args): PDOStatement {global $db;$s=$db->prepare($q);$s->execute($args);return $s;}
try{
    $mail=billingMailConfig();$stripe=stripeBillingConfig();$today=gmdate('Y-m-d');
    if(!$mail||!billingNoticeLive($mail,$stripe)||!($since=billingAutomationSince($mail,$today))||billingMailIssue($mail)){echo "Billing notices disabled or not ready.\n";exit(0);}
    $cfg=require __DIR__.'/license-config.php';
    $db=new PDO('mysql:host=localhost;dbname=barnesps_management;charset=utf8mb4','barnesps_management',$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $cutoff=billingDate($today)->modify('-7 days')->format('Y-m-d');
    $receipts=query("SELECT i.id FROM bps_billing_invoices i JOIN pilot_shops s ON s.id=i.shop LEFT JOIN pilot_archive a ON a.shop=s.id WHERE a.shop IS NULL AND i.status='paid' AND i.paid_at>=? AND NOT EXISTS(SELECT 1 FROM bps_billing_notices n WHERE n.invoice=i.id AND n.kind='receipt') ORDER BY i.id LIMIT 25",$since)->fetchAll(PDO::FETCH_COLUMN);
    $reminders=query("SELECT i.id FROM bps_billing_invoices i JOIN pilot_shops s ON s.id=i.shop LEFT JOIN pilot_archive a ON a.shop=s.id JOIN bps_billing_stripe r ON r.invoice=i.id AND r.mode='live' WHERE a.shop IS NULL AND i.status='sent' AND i.sent_at>=? AND i.due_date<=? AND r.paid_at IS NULL AND r.issue IS NULL AND r.link_url=i.payment_url AND NOT EXISTS(SELECT 1 FROM bps_billing_notices n WHERE n.invoice=i.id AND n.kind='reminder') ORDER BY i.id LIMIT 25",$since,$cutoff)->fetchAll(PDO::FETCH_COLUMN);
    $errors=0;
    foreach(['receipt'=>$receipts,'reminder'=>$reminders] as $kind=>$ids)foreach($ids as $id){
        try{$result=billingSendNotice((int)$id,$kind,hash('sha256','BPS automatic '.$kind),$mail,$stripe,$today);echo 'Invoice '.(int)$id.' '.$kind.': '.$result.PHP_EOL;}
        catch(Throwable $e){if($db->inTransaction())$db->rollBack();echo 'Invoice '.(int)$id.' '.$kind.": requires review.\n";$errors++;}
    }
    exit($errors?1:0);
}catch(Throwable $e){error_log('BPS automatic notices failed: '.get_class($e));exit(1);}
