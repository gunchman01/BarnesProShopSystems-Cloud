<?php
declare(strict_types=1);

function billingDate(string $date): DateTimeImmutable {
    $d=DateTimeImmutable::createFromFormat('!Y-m-d',$date,new DateTimeZone('UTC'));
    if(!$d||$d->format('Y-m-d')!==$date||$date<'2000-01-01'||$date>'2199-12-31')throw new DomainException('Enter a valid billing date.');
    return $d;
}
function billingNext(string $date,string $cycle,int $anchor): string {
    $d=billingDate($date);
    if($anchor<1||$anchor>31||!in_array($cycle,['monthly','annual','founding'],true))throw new DomainException('Invalid billing cycle.');
    $next=$d->modify('first day of this month')->modify($cycle==='annual'?'+12 months':'+1 month');
    return $next->setDate((int)$next->format('Y'),(int)$next->format('m'),min($anchor,(int)$next->format('t')))->format('Y-m-d');
}
function billingMoney(int $cents): string {return '$'.number_format($cents/100,2);}
function billingNumber(array $i): string {return 'BPS-'.str_pad((string)$i['id'],8,'0',STR_PAD_LEFT);}
function billingEmail(string $value): bool {
    return strlen($value)<=254&&!preg_match('/[[:cntrl:]]/',$value)&&filter_var($value,FILTER_VALIDATE_EMAIL)!==false;
}
function billingUrl(string $value): bool {
    return strlen($value)<=2048&&str_starts_with($value,'https://')&&!preg_match('/[[:cntrl:]\\\\]/',$value)
        &&filter_var($value,FILTER_VALIDATE_URL)!==false&&parse_url($value,PHP_URL_USER)===null
        &&parse_url($value,PHP_URL_PASS)===null;
}
function billingRate(array $shop,array $packages,string $end): int {
    $plan=$shop['package_name']??'';$cycle=$shop['cycle']??'';
    if($plan==='custom'||!isset($packages[$plan])||!in_array($cycle,['monthly','annual','founding'],true))throw new DomainException('Set a paid standard subscription on the Shop licenses page first.');
    if($cycle==='founding'){
        if($plan!=='complete'||empty($shop['founder_number'])||empty($shop['founder_end'])||$end>$shop['founder_end'])throw new DomainException('Founding pricing does not cover this full period. Review the shop subscription.');
        return 3999;
    }
    $price=$packages[$plan][$cycle==='annual'?3:2];
    if(!preg_match('/^([0-9]+)\.([0-9]{2})$/D',$price,$m))throw new DomainException('Subscription price unavailable.');
    return (int)$m[1]*100+(int)$m[2];
}
// Custom/manual licenses have no standard charge; require explicit billing terms.
function billingCustomEligible(array $shop): bool {
    $cycle=$shop['cycle']??'manual';
    return !in_array($cycle,['trial','founding'],true)&&(($shop['package_name']??'custom')==='custom'||$cycle==='manual');
}
function billingCustomAmount(string $value): int {
    if(!preg_match('/^([0-9]{1,6})(?:\.([0-9]{1,2}))?$/D',$value,$m))throw new DomainException('Enter a custom USD amount with up to two decimal places.');
    $cents=(int)$m[1]*100+(int)str_pad($m[2]??'',2,'0',STR_PAD_RIGHT);
    if($cents<50||$cents>99999999)throw new DomainException('Custom amount must be between $0.50 and $999,999.99.');
    return $cents;
}
function billingScheduleTerms(array $shop,array $packages,string $start,int $anchor,?array $custom): array {
    if(billingCustomEligible($shop)){
        if(!$custom||!in_array($custom['cycle']??null,['monthly','annual'],true)||(int)$custom['amount_cents']<50||(int)$custom['amount_cents']>99999999)
            throw new DomainException('Choose a custom monthly or yearly billing cycle and enter the amount.');
        $cycle=$custom['cycle'];$amount=(int)$custom['amount_cents'];
        $next=billingNext($start,$cycle,$anchor);
        return [$cycle,$amount,billingDate($next)->modify('-1 day')->format('Y-m-d'),$next];
    }
    $cycle=$shop['cycle']??'';
    if(!in_array($cycle,['monthly','annual','founding'],true))throw new DomainException('Trial subscriptions cannot be billed. Choose a paid or custom/manual subscription first.');
    $next=billingNext($start,$cycle,$anchor);
    $end=billingDate($next)->modify('-1 day')->format('Y-m-d');
    return [$cycle,billingRate($shop,$packages,$end),$end,$next];
}
function billingEvent(int $id,string $event): void {
    query('INSERT INTO bps_billing_events(invoice,event,occurred) VALUES(?,?,UTC_TIMESTAMP())',$id,$event);
}
// The caller locks the shop, profile and relevant plan in one transaction.
function billingGenerate(int $shopId,array $packages,string $today): int {
    global $db;
    $shop=query('SELECT s.*,p.package_name,p.cycle,p.founder_number,p.founder_end FROM pilot_shops s LEFT JOIN pilot_plans p ON p.shop=s.id WHERE s.id=? FOR UPDATE',$shopId)->fetch();
    if(!$shop||query('SELECT shop FROM pilot_archive WHERE shop=?',$shopId)->fetchColumn())throw new DomainException('Shop is archived or unavailable.');
    $p=query('SELECT * FROM bps_billing_profiles WHERE shop=? FOR UPDATE',$shopId)->fetch();
    if(!$p||!$p['enabled']||$p['next_date']>$today)throw new DomainException('No invoice is due for this shop.');
    $start=$p['next_date'];
    $custom=billingCustomEligible($shop)?query('SELECT cycle,amount_cents FROM bps_billing_custom_rates WHERE shop=? FOR UPDATE',$shopId)->fetch():false;
    [$cycle,$amount,$end,$next]=billingScheduleTerms($shop,$packages,$start,(int)$p['anchor_day'],$custom?:null);
    if(query("SELECT id FROM bps_billing_invoices WHERE shop=? AND invoice_kind='subscription' AND period_start<=? AND period_end>=? LIMIT 1",$shopId,$end,$start)->fetchColumn())throw new DomainException('This billing period overlaps an existing invoice. Review the ledger and next billing date.');
    // Due date is based on actual issue preparation date, not a potentially stale schedule.
    $due=billingDate($today)->modify('+'.(int)$p['terms_days'].' days')->format('Y-m-d');
    query("INSERT INTO bps_billing_invoices(shop,shop_name,email,package_name,cycle,period_start,period_end,created_at,due_date,amount_cents) VALUES(?,?,?,?,?,?,?,UTC_TIMESTAMP(),?,?)",
        $shopId,$shop['name'],$p['email'],$shop['package_name']??'custom',$cycle,$start,$end,$due,$amount);
    $id=(int)$db->lastInsertId();
    query('UPDATE bps_billing_profiles SET next_date=?,updated_at=UTC_TIMESTAMP() WHERE shop=?',$next,$shopId);
    billingEvent($id,'created');
    return $id;
}
// One-time charges do not require or advance a subscription schedule.
function billingCreateAdhoc(int $shopId,string $email,string $description,string $amount,string $due,string $today,string $token): int {
    global $db;
    $shop=query('SELECT id,name FROM pilot_shops WHERE id=? FOR UPDATE',$shopId)->fetch();
    if(!$shop||query('SELECT shop FROM pilot_archive WHERE shop=?',$shopId)->fetchColumn())throw new DomainException('Shop is archived or unavailable.');
    $description=trim($description);
    if($description===''||strlen($description)>200||!preg_match('//u',$description)||preg_match('/[[:cntrl:]]/',$description))throw new DomainException('Enter a single-line invoice description (up to 200 bytes).');
    $cents=billingCustomAmount($amount);
    billingDate($today);billingDate($due);
    if($due<$today)throw new DomainException('Due date cannot be before today.');
    if(!preg_match('/^[a-f0-9]{64}$/D',$token))throw new DomainException('Reload the page and try again.');
    if($email==='')$email=(string)query('SELECT email FROM bps_billing_profiles WHERE shop=?',$shopId)->fetchColumn();
    if(!billingEmail($email))throw new DomainException('Enter a valid invoice recipient or save a billing email for this shop.');
    $old=query('SELECT id,shop,email,description,amount_cents,due_date FROM bps_billing_invoices WHERE adhoc_request=? FOR UPDATE',$token)->fetch();
    if($old){
        if((int)$old['shop']!==$shopId||$old['email']!==$email||$old['description']!==$description||(int)$old['amount_cents']!==$cents||$old['due_date']!==$due)throw new DomainException('This invoice request has already been used. Reload the form.');
        return (int)$old['id'];
    }
    query("INSERT INTO bps_billing_invoices(shop,shop_name,email,package_name,cycle,period_start,period_end,created_at,due_date,amount_cents,invoice_kind,description,adhoc_request) VALUES(?,?,?,'custom','adhoc',?,?,UTC_TIMESTAMP(),?,?,'adhoc',?,?)",$shopId,$shop['name'],$email,$today,$today,$due,$cents,$description,$token);
    $id=(int)$db->lastInsertId();
    billingEvent($id,'adhoc_created');
    return $id;
}
function billingIsAdhoc(array $i): bool {return ($i['invoice_kind']??'subscription')==='adhoc';}
function billingMessage(array $i): array {
    $number=billingNumber($i);
    $subject='BPS '.(billingIsAdhoc($i)?'one-time':'subscription').' invoice '.$number;
    $cycle=$i['cycle']==='annual'?'Annual':($i['cycle']==='founding'?'Founding monthly':'Monthly');
    $details=billingIsAdhoc($i)?"\nOne-time charge: ".$i['description']:"\nSubscription: ".ucfirst($i['package_name'])." — ".$cycle."\nService period: ".$i['period_start']." through ".$i['period_end'];
    $body="Barnes Pro Shop Systems (BPS)\nInvoice: ".$number."\n\nBill to: ".$i['shop_name'].$details."\nPayment due: ".$i['due_date']."\nTotal due (USD): ".billingMoney((int)$i['amount_cents'])."\n\nPay online:\n".$i['payment_url']."\n\nThank you for choosing BPS.\nQuestions? Reply to this email.";
    return [$subject,$body];
}
function billingMailConfig(): ?array {
    $file=__DIR__.'/billing-mail.php';
    if(!is_readable($file))return null;
    $m=require $file;
    if(!is_array($m)||($m['enabled']??false)!==true||!is_string($m['from']??null)||!billingEmail($m['from']))return null;
    if(isset($m['test_recipient'])&&(!is_string($m['test_recipient'])||!billingEmail($m['test_recipient'])))return null;
    return $m;
}
function billingNoticeMessage(array $i,string $kind): array {
    if($kind==='portal_link')return ['BPS secure billing sign-in',"Barnes Pro Shop Systems (BPS)\n\nUse this one-time link to sign in to your billing portal. It expires in 15 minutes.\n".$i['portal_url']."\n\nIf you did not request this link, ignore this email."];
    if($kind==='receipt'){
        return ['BPS payment confirmation '.billingNumber($i),"Barnes Pro Shop Systems (BPS)\nPayment received\nInvoice: ".billingNumber($i)."\nBill to: ".$i['shop_name']."\nAmount paid (USD): ".billingMoney((int)$i['amount_cents'])."\nPayment received: ".($i['paid_at']??'')." UTC\n\nThank you for your payment and for choosing BPS."];
    }
    [$subject,$body]=billingMessage($i);
    if($kind==='reminder')return ['BPS overdue invoice reminder '.billingNumber($i),"This invoice is past its due date. If you have already paid, please contact us.\n\n".$body];
    return [$subject,$body];
}
function billingDeliver(array $i,array $config,callable $transport,string $kind='invoice'): bool {
    [$subject,$body]=billingNoticeMessage($i,$kind);
    $to=$i['email'];
    if(isset($config['test_recipient'])){
        $to=$config['test_recipient'];
        $subject='[TEST] '.$subject;
        $body="Test only — original recipient: ".$i['email']."\n\n".$body;
    }
    return $transport($to,$subject,$body,['From'=>$config['from'],'Reply-To'=>$config['from'],'Content-Type'=>'text/plain; charset=UTF-8']);
}

// Both transports use the same invoice renderer, test-recipient override
// and approval flow. SMTP uses the private factory already used in Marketing.
function billingMailTransport(array $config): string {
    return is_string($config['transport']??'mail')?($config['transport']??'mail'):'invalid';
}
function billingMailIssue(array $config,?string $factoryFile=null): ?string {
    $mode=billingMailTransport($config);
    if($mode==='mail')return is_callable('mail')?null:'PHP mail() is unavailable or disabled on this admin site. Set billing-mail.php transport to smtp and install the private SMTP factory.';
    if($mode!=='smtp')return 'Set billing-mail.php transport to smtp or mail.';
    $file=$factoryFile??__DIR__.'/signup-smtp.php';
    if(!is_file($file)||!is_readable($file))return 'SMTP selected, but signup-smtp.php is missing or unreadable in the admin site’s barnes-private folder. Copy the existing private factory and its dependencies from the API site.';
    return null;
}
final class BillingSmtpSetupException extends RuntimeException {}
function billingSmtpFactory(): object {
    $base=ob_get_level();ob_start();
    try{
        require_once __DIR__.'/signup-smtp.php';
        if(!is_callable('signupMailer'))throw new RuntimeException();
        $mail=signupMailer();
        if(!is_object($mail))throw new RuntimeException();
        return $mail;
    }catch(Throwable $err){
        // Never include private file contents, SMTP configuration or raw errors.
        throw new BillingSmtpSetupException('SMTP factory could not initialize. Check signup-smtp.php, its PHPMailer dependencies and private configuration. No message submitted.');
    }finally{while(ob_get_level()>$base)ob_end_clean();}
}
function billingSmtpDeliver(string $to,string $subject,string $body,array $headers,?callable $factory=null): bool {
    $mail=($factory??'billingSmtpFactory')();
    // The existing helper must offer authenticated, encrypted SMTP.
    if(($mail->Mailer??null)!=='smtp'||($mail->SMTPAuth??false)!==true||!in_array($mail->SMTPSecure??null,['tls','ssl'],true))
        throw new BillingSmtpSetupException('The private SMTP factory must use authenticated SMTP with STARTTLS or implicit TLS. No message submitted.');
    $mail->SMTPDebug=0;
    $options=is_array($mail->SMTPOptions??null)?$mail->SMTPOptions:[];
    $options['ssl']=array_merge(is_array($options['ssl']??null)?$options['ssl']:[],['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false]);
    $mail->SMTPOptions=$options;
    $mail->Timeout=15;
    $mail->clearAllRecipients();
    $mail->clearReplyTos();
    $mail->clearAttachments();
    $mail->clearCustomHeaders();
    $mail->CharSet='UTF-8';
    $mail->isHTML(false);
    if(!$mail->setFrom($headers['From'],'Barnes Pro Shop Systems',false)||!$mail->addAddress($to)||!$mail->addReplyTo($headers['Reply-To']))
        throw new BillingSmtpSetupException('SMTP mailer rejected the sender or recipient address. No message submitted.');
    $mail->Subject=$subject;
    $mail->Body=$body;
    $mail->AltBody='';
    return $mail->send();
}
// Fixed diagnostic labels only; raw server messages may contain private data.
function billingMailSubmit(array $i,array $config,?callable $transport=null,string $kind='invoice'): array {
    $mode=billingMailTransport($config);$label=$mode==='smtp'?'SMTP':'PHP mail';
    if($transport===null){
        if($issue=billingMailIssue($config))return [false,$issue.' No email attempted.'];
        $transport=$mode==='smtp'?'billingSmtpDeliver':static function(string $to,string $subject,string $body,array $headers): bool {
            $lines=[];foreach($headers as $name=>$value)$lines[]=$name.': '.$value;
            return mail($to,$subject,$body,implode("\r\n",$lines));
        };
    }
    $warning=false;
    $base=ob_get_level();ob_start();
    set_error_handler(static function(int $severity,string $message)use(&$warning):bool{
        $warning=true;
        return true;
    },E_WARNING|E_NOTICE);
    try{
        $ok=billingDeliver($i,$config,$transport,$kind);
        if($ok)return [true,''];
        return [false,$warning?$label.' reported a transport warning and did not confirm acceptance. Check the AOD mail logs and sender authorization.':$label.' returned false: the mail transport did not confirm acceptance. Check your sender authorization and mail service.'];
    }catch(BillingSmtpSetupException $err){
        return [false,$err->getMessage()];
    }catch(Throwable $err){
        error_log('BPS billing mail transport exception: '.get_class($err));
        return [false,$label.' encountered a transport error. Acceptance is uncertain; check the AOD mail log before retrying.'];
    }finally{restore_error_handler();while(ob_get_level()>$base)ob_end_clean();}
}
