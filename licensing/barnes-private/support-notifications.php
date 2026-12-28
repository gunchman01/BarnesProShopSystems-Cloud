<?php
declare(strict_types=1);
require_once __DIR__.'/billing.php';
// Invoked only after a public message is committed. Never repeat an attempted delivery.
function supportNotify(string $key,?array $config=null,?callable $transport=null):string{
    try{
        $config=$config??billingMailConfig();
        if(!$config||($config['support_notifications']??false)!==true)return '';
        if(($config['enabled']??false)!==true||!billingEmail($config['from']??'')||(isset($config['test_recipient'])&&!billingEmail($config['test_recipient'])))return ' Email configuration is incomplete.';
        $m=query("SELECT m.id,m.actor,m.kind,t.id AS ticket,t.shop FROM bps_support_messages m JOIN bps_support_tickets t ON t.id=m.ticket WHERE m.request_key=?",$key)->fetch();
        if(!$m||$m['kind']!=='public')return '';
        if($m['actor']==='shop'){
            $to=$config['support_admin_email']??'';
            $url='https://admin.barnesproshopsystems.com/?support=1';
        }else{
            $to=query('SELECT g.email FROM bps_billing_portal_access g JOIN pilot_shops s ON s.id=g.shop JOIN bps_billing_profiles p ON p.shop=g.shop AND LOWER(p.email)=g.email LEFT JOIN pilot_archive a ON a.shop=g.shop WHERE g.shop=? AND g.enabled=1 AND a.shop IS NULL',$m['shop'])->fetchColumn();
            $url='https://admin.barnesproshopsystems.com/shop-billing.php?support=1';
        }
        if(!is_string($to)||!billingEmail($to))return ' No approved notification recipient.';
        if($transport===null){
            if(billingMailTransport($config)!=='smtp'||billingMailIssue($config))return ' Support email requires the configured SMTP mailer.';
            $transport='billingSmtpDeliver';
        }
        if(!query("INSERT IGNORE INTO bps_support_notifications(message,status,created_at) VALUES(?,'reserved',UTC_TIMESTAMP())",$m['id'])->rowCount())return '';
        $number=supportNumber((int)$m['ticket']);
        $subject='BPS support update '.$number;
        if(isset($config['test_recipient'])){$to=$config['test_recipient'];$subject='[TEST] '.$subject;}
        $body="There is a new public message on support ticket ".$number.".\n\nOpen the secure support center to review and reply:\n".$url."\n\nBarnes Pro Shop Systems";
        $ok=false;
        try{$ok=$transport($to,$subject,$body,['From'=>$config['from'],'Reply-To'=>$config['from'],'Content-Type'=>'text/plain; charset=UTF-8']);}
        catch(Throwable $e){error_log('BPS support notification delivery not confirmed.');}
        query('UPDATE bps_support_notifications SET status=? WHERE message=?',$ok?'accepted':'uncertain',$m['id']);
        return $ok?' Notification submitted.':' Email delivery not confirmed; ticket saved.';
    }catch(Throwable $e){error_log('BPS support notification unavailable.');return ' Ticket saved; notification unavailable.';}
}
