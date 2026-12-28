<?php
declare(strict_types=1);
require __DIR__.'/../licensing/barnes-private/billing.php';
function check(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException('FAIL: '.$label);
    echo "PASS: ".$label.PHP_EOL;
}
function rejects(callable $action,string $label):void{
    try{$action();}catch(DomainException $e){check(true,$label);return;}
    throw new RuntimeException('FAIL: '.$label);
}
check(billingNext('2027-01-31','monthly',31)==='2027-02-28','January month-end clamps');
check(billingNext('2027-02-28','monthly',31)==='2027-03-31','March returns to anchor');
check(billingNext('2028-02-29','annual',29)==='2029-02-28','Annual leap day clamps');
check(billingNext('2031-02-28','annual',29)==='2032-02-29','Annual leap day restored');
rejects(fn()=>billingDate('2027-02-30'),'Invalid calendar date rejected');
check(billingEmail('payments@example.com')&&!billingEmail("bad@example.com\r\nBcc: victim@example.com"),'Email header injection rejected');
check(billingUrl('https://buy.stripe.com/test_example')&&!billingUrl('javascript:alert(1)')&&!billingUrl('https://user@example.com/')&&!billingUrl("https://example.com/\r\n")&&!billingUrl('https://example.com\\bad'),'HTTPS link validation');
$packages=['core'=>['Core',[],'24.99','249.99'],'professional'=>['Professional',[],'44.99','449.99'],'complete'=>['Complete',[],'59.99','599.99']];
check(billingRate(['package_name'=>'core','cycle'=>'monthly'],$packages,'2027-02-27')===2499,'Monthly rate in cents');
check(billingRate(['package_name'=>'professional','cycle'=>'annual'],$packages,'2027-12-31')===44999,'Annual rate in cents');
$f=['package_name'=>'complete','cycle'=>'founding','founder_number'=>1,'founder_end'=>'2027-12-31'];
check(billingRate($f,$packages,'2027-12-31')===3999,'Founding rate');
rejects(fn()=>billingRate($f,$packages,'2028-01-01'),'No founding rate beyond protection');
rejects(fn()=>billingRate(['package_name'=>'core','cycle'=>'trial'],$packages,'2027-01-31'),'Trial cannot be billed');
$db=new PDO('mysql:host=127.0.0.1;dbname=barnesps_management;charset=utf8mb4','billing_test','billing_test',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function query(string $sql,...$args):PDOStatement{global $db;$s=$db->prepare($sql);$s->execute($args);return $s;}
query("INSERT INTO pilot_shops(name) VALUES('Fictional Billing Shop')");
$id=(int)$db->lastInsertId();
query("INSERT INTO pilot_plans(shop,package_name,cycle) VALUES(?,'core','monthly')",$id);
query("INSERT INTO bps_billing_profiles(shop,email,next_date,anchor_day,terms_days,enabled,updated_at) VALUES(?,'billing@example.com','2027-01-31',31,15,1,UTC_TIMESTAMP())",$id);
$db->beginTransaction();$invoice=billingGenerate($id,$packages,'2027-01-31');$db->commit();
$i=query('SELECT * FROM bps_billing_invoices WHERE id=?',$invoice)->fetch();
check($i['period_end']==='2027-02-27'&&(int)$i['amount_cents']===2499&&$i['status']==='draft'&&$i['due_date']==='2027-02-15','Generated frozen draft including correct period, amount, due date');
check(query('SELECT next_date FROM bps_billing_profiles WHERE shop=?',$id)->fetchColumn()==='2027-02-28','Schedule advances atomically');
$db->beginTransaction();rejects(fn()=>billingGenerate($id,$packages,'2027-01-31'),'Repeated click creates no duplicate');$db->rollBack();
query("UPDATE bps_billing_profiles SET next_date='2027-02-01' WHERE shop=?",$id);
$db->beginTransaction();rejects(fn()=>billingGenerate($id,$packages,'2027-02-01'),'Overlapping period rejected');$db->rollBack();
query("UPDATE bps_billing_profiles SET next_date='2027-02-28' WHERE shop=?",$id);
$db->beginTransaction();$other=billingGenerate($id,$packages,'2027-02-28');$db->commit();
check($other!==$invoice&&query('SELECT next_date FROM bps_billing_profiles WHERE shop=?',$id)->fetchColumn()==='2027-03-31','Next period and original anchor preserved');
$i['payment_url']='https://buy.stripe.com/test_example';
$sent=[];
$mock=function($to,$subject,$body,$headers)use(&$sent){$sent=[$to,$subject,$body,$headers];return true;};
check(billingDeliver($i,['from'=>'billing@example.com','test_recipient'=>'test@example.com'],$mock),'Mock test mail accepted');
check($sent[0]==='test@example.com'&&str_starts_with($sent[1],'[TEST]')&&str_contains($sent[2],'https://buy.stripe.com/test_example'),'Test recipient override and Stripe link');
check(billingDeliver($i,['from'=>'billing@example.com'],$mock)&&$sent[0]==='billing@example.com'&&str_contains($sent[2],'$24.99'),'Mock approved live recipient and invoice amount');
check(query('SELECT status FROM bps_billing_invoices WHERE id=?',$invoice)->fetchColumn()==='draft','Mock email does not mutate invoice');
query("INSERT INTO pilot_archive(shop,archived_utc,confirmation) VALUES(?,UTC_TIMESTAMP(),REPEAT('a',32))",$id);
$db->beginTransaction();rejects(fn()=>billingGenerate($id,$packages,'2027-03-31'),'Archived shop not billed');$db->rollBack();
query('DELETE FROM pilot_plans WHERE shop=?',$id);query('DELETE FROM pilot_shops WHERE id=?',$id);
check((int)query('SELECT COUNT(*) FROM bps_billing_invoices WHERE shop=?',$id)->fetchColumn()===2,'Ledger survives deleted shop');
echo "Billing tests completed; no real email or payments.\n";
check(billingCustomAmount('35.50')===3550&&billingCustomAmount('5.5')===550,'Custom USD amount exact cents');
rejects(fn()=>billingCustomAmount('1.234'),'Custom amount rejects fractional cents');
rejects(fn()=>billingCustomAmount('0.49'),'Custom amount rejects amounts below minimum');
check(billingCustomEligible(['package_name'=>'custom','cycle'=>'manual']),'Custom/manual eligible');
check(!billingCustomEligible(['package_name'=>'core','cycle'=>'trial']),'Trial remains ineligible');
check(!billingCustomEligible(['package_name'=>'complete','cycle'=>'founding']),'Founding rate protected from custom override');
rejects(fn()=>billingScheduleTerms(['package_name'=>'custom','cycle'=>'manual'],$packages,'2027-01-31',31,null),'Custom billing requires explicit terms');
check(billingScheduleTerms(['package_name'=>'core','cycle'=>'monthly'],$packages,'2027-01-31',31,['cycle'=>'annual','amount_cents'=>9999])===['monthly',2499,'2027-02-27','2027-02-28'],'Standard plan ignores stale custom rate');
query("INSERT INTO pilot_shops(name) VALUES('Fictional Custom Billing Shop')");
$customId=(int)$db->lastInsertId();
query("INSERT INTO pilot_plans(shop,package_name,cycle) VALUES(?,'custom','manual')",$customId);
query("INSERT INTO bps_billing_profiles(shop,email,next_date,anchor_day,terms_days,enabled,updated_at) VALUES(?,'billing@example.com','2027-01-31',31,0,1,UTC_TIMESTAMP())",$customId);
$db->beginTransaction();rejects(fn()=>billingGenerate($customId,$packages,'2027-01-31'),'No invoice without custom amount');$db->rollBack();
query("INSERT INTO bps_billing_custom_rates(shop,cycle,amount_cents,updated_at) VALUES(?,'annual',32500,UTC_TIMESTAMP())",$customId);
$db->beginTransaction();$customInvoice=billingGenerate($customId,$packages,'2027-01-31');$db->commit();
$c=query('SELECT * FROM bps_billing_invoices WHERE id=?',$customInvoice)->fetch();
check($c['package_name']==='custom'&&$c['cycle']==='annual'&&(int)$c['amount_cents']===32500&&$c['period_end']==='2028-01-30','Custom annual invoice uses saved explicit terms');
check(query('SELECT next_date FROM bps_billing_profiles WHERE shop=?',$customId)->fetchColumn()==='2028-01-31','Custom annual schedule advances');
check(query('SELECT cycle FROM pilot_plans WHERE shop=?',$customId)->fetchColumn()==='manual','Custom billing leaves licensing cycle unchanged');
$db->beginTransaction();rejects(fn()=>billingGenerate($customId,$packages,'2027-01-31'),'Repeated custom generation does not duplicate');$db->rollBack();
query("INSERT INTO pilot_shops(name) VALUES('Fictional Enhancement Shop')");
$extraShop=(int)$db->lastInsertId();
$token=str_repeat('a',64);
$db->beginTransaction();
$extra=billingCreateAdhoc($extraShop,'extra@example.com','Custom reporting enhancement','150.25','2027-01-31','2027-01-01',$token);
$db->commit();
$one=query('SELECT * FROM bps_billing_invoices WHERE id=?',$extra)->fetch();
check(billingIsAdhoc($one)&&$one['description']==='Custom reporting enhancement'&&(int)$one['amount_cents']===15025&&$one['status']==='draft','One-time enhancement works without a subscription or billing profile');
check(!query('SELECT shop FROM bps_billing_profiles WHERE shop=?',$extraShop)->fetchColumn()&&!query('SELECT shop FROM pilot_plans WHERE shop=?',$extraShop)->fetchColumn(),'One-time invoice creates neither schedule nor license plan');
$db->beginTransaction();$repeat=billingCreateAdhoc($extraShop,'extra@example.com','Custom reporting enhancement','150.25','2027-01-31','2027-01-01',$token);$db->commit();
check($repeat===$extra,'Repeated submission reuses draft');
$db->beginTransaction();rejects(fn()=>billingCreateAdhoc($extraShop,'extra@example.com','Changed enhancement','150.25','2027-01-31','2027-01-01',$token),'Changed request cannot reuse token');$db->rollBack();
$db->beginTransaction();$extra2=billingCreateAdhoc($extraShop,'extra@example.com','Training','45','2027-01-31','2027-01-01',str_repeat('b',64));$db->commit();
check($extra2!==$extra,'Multiple one-time charges on same day');
query("INSERT INTO pilot_plans(shop,package_name,cycle) VALUES(?,'core','monthly')",$extraShop);
query("INSERT INTO bps_billing_profiles(shop,email,next_date,anchor_day,terms_days,enabled,updated_at) VALUES(?,'saved@example.com','2027-01-01',1,15,1,UTC_TIMESTAMP())",$extraShop);
$db->beginTransaction();$extra3=billingCreateAdhoc($extraShop,'','Setup','75','2027-01-31','2027-01-01',str_repeat('c',64));$db->commit();
check(query('SELECT email FROM bps_billing_invoices WHERE id=?',$extra3)->fetchColumn()==='saved@example.com','Defaults to saved billing recipient');
check(query('SELECT next_date FROM bps_billing_profiles WHERE shop=?',$extraShop)->fetchColumn()==='2027-01-01','One-time draft leaves recurring schedule unchanged');
$db->beginTransaction();$sub=billingGenerate($extraShop,$packages,'2027-01-01');$db->commit();
check($sub!==$extra&&query('SELECT invoice_kind FROM bps_billing_invoices WHERE id=?',$sub)->fetchColumn()==='subscription','Recurring invoice can share the same period start');
try{query("INSERT INTO bps_billing_invoices(shop,shop_name,email,package_name,cycle,period_start,period_end,created_at,due_date,amount_cents) VALUES(?,'Duplicate','saved@example.com','core','monthly','2027-01-01','2027-01-31',UTC_TIMESTAMP(),'2027-01-15',2499)",$extraShop);throw new RuntimeException('Duplicate subscription allowed');}catch(PDOException $e){check($e->getCode()==='23000','Database enforces unique subscription period');}
[$subject,$body]=billingMessage($one);
check(str_contains($subject,'one-time invoice')&&str_contains($body,'Custom reporting enhancement')&&str_contains($body,'$150.25')&&!str_contains($body,'Service period:'),'One-time email includes charge but no subscription period');
$db->beginTransaction();rejects(fn()=>billingCreateAdhoc($extraShop,'saved@example.com','','45','2027-01-31','2027-01-01',str_repeat('d',64)),'Description required');$db->rollBack();
$db->beginTransaction();rejects(fn()=>billingCreateAdhoc($extraShop,'saved@example.com','Test','0.01','2027-01-31','2027-01-01',str_repeat('d',64)),'Invalid amount rejected');$db->rollBack();
$db->beginTransaction();rejects(fn()=>billingCreateAdhoc($extraShop,'saved@example.com','Test','45','2026-12-31','2027-01-01',str_repeat('d',64)),'Past due date rejected');$db->rollBack();
query("INSERT INTO pilot_archive(shop,archived_utc,confirmation) VALUES(?,UTC_TIMESTAMP(),REPEAT('a',32))",$extraShop);
$db->beginTransaction();rejects(fn()=>billingCreateAdhoc($extraShop,'saved@example.com','Test','45','2027-01-31','2027-01-01',str_repeat('d',64)),'Archived shop cannot receive one-time charge');$db->rollBack();
$mailCfg=['from'=>'billing@example.com','test_recipient'=>'test@example.com'];
[$ok,$issue]=billingMailSubmit($one,$mailCfg,function($to,$subject,$body,$headers){return $to==='test@example.com'&&str_starts_with($subject,'[TEST]')&&$headers['From']==='billing@example.com';});
check($ok&&$issue==='','Mail diagnostics preserve test recipient override');
[$ok,$issue]=billingMailSubmit($one,$mailCfg,fn()=>false);
check(!$ok&&str_contains($issue,'returned false'),'Rejected mail submission explained');
[$ok,$issue]=billingMailSubmit($one,$mailCfg,function(){fopen('/nonexistent/private-email-secret','r');return false;});

check(!$ok&&str_contains($issue,'transport warning')&&!str_contains($issue,'private-email-secret'),'Transport warnings diagnosed without leaking details');
[$ok,$issue]=billingMailSubmit($one,$mailCfg,function(){throw new RuntimeException('private@example.com');});
check(!$ok&&str_contains($issue,'uncertain')&&!str_contains($issue,'private@example.com'),'Transport exceptions sanitized; acceptance uncertain');
// Simulate the exact PHPMailer interface used by the marketing factory.
// No SMTP network calls, mail accounts, or real recipients are used.
final class FakeBillingMailer {
    public string $Mailer='smtp',$SMTPSecure='tls',$CharSet='',$Subject='',$Body='',$AltBody='previous';
    public bool $SMTPAuth=true,$html=true;
    public int $SMTPDebug=3,$Timeout=1;
    public array $SMTPOptions=['ssl'=>['verify_peer'=>false]],$recipients=['old@example.com'],$reply=['old@example.com'],$attachments=['old.txt'],$custom=['old-header'];
    public string $from='';
    public function clearAllRecipients():void{$this->recipients=[];}
    public function clearReplyTos():void{$this->reply=[];}
    public function clearAttachments():void{$this->attachments=[];}
    public function clearCustomHeaders():void{$this->custom=[];}
    public function isHTML(bool $html):void{$this->html=$html;}
    public function setFrom(string $from,string $name,bool $auto):bool{$this->from=$from;return true;}
    public function addAddress(string $to):bool{$this->recipients[]=$to;return true;}
    public function addReplyTo(string $to):bool{$this->reply[]=$to;return true;}
    public function send():bool{return true;}
}
$smtpCfg=$mailCfg+['transport'=>'smtp'];
check(billingMailTransport($smtpCfg)==='smtp'&&billingMailTransport($mailCfg)==='mail','SMTP is explicit; previous PHP mail config preserved');
check(str_contains(billingMailIssue($smtpCfg,'/nonexistent/signup-smtp.php'),'missing or unreadable'),'Missing factory detected without loading secrets');
$f=new FakeBillingMailer();
$mockSmtp=fn($to,$subject,$body,$headers)=>billingSmtpDeliver($to,$subject,$body,$headers,fn()=>$f);
[$ok,$issue]=billingMailSubmit($one,$smtpCfg,$mockSmtp);
check($ok&&$issue===''&&$f->recipients===['test@example.com']&&$f->reply===['billing@example.com']&&$f->from==='billing@example.com','SMTP sends only to test recipient with configured sender');
check(str_starts_with($f->Subject,'[TEST]')&&str_contains($f->Body,'Custom reporting enhancement')&&!$f->html&&$f->CharSet==='UTF-8'&&$f->SMTPDebug===0&&$f->SMTPOptions['ssl']['verify_peer']&&$f->attachments===[]&&$f->custom===[],'SMTP preserves content, TLS verification and clears inherited extras');
$f->SMTPSecure='';
[$ok,$issue]=billingMailSubmit($one,$smtpCfg,$mockSmtp);
check(!$ok&&str_contains($issue,'authenticated SMTP'),'Unencrypted SMTP factory fails closed');
[$ok,$issue]=billingMailSubmit($one,$smtpCfg,fn()=>false);
check(!$ok&&str_contains($issue,'SMTP returned false'),'SMTP rejection uses transport-specific diagnosis');
require_once __DIR__.'/../licensing/barnes-private/admin-auth.php';
require_once __DIR__.'/../licensing/barnes-private/billing-extra.php';
require_once __DIR__.'/../licensing/barnes-private/billing-stripe.php';
$legacy=hash('sha256','fictional-old-admin-key');
$auth=adminAuthRow();
check(adminAuthVerify($auth,$legacy,'fictional-old-admin-key')&&!adminAuthVerify($auth,$legacy,'wrong'),'Legacy owner key remains valid until password chosen');
rejects(fn()=>adminAuthPassword('short','short'),'Short password rejected');
rejects(fn()=>adminAuthPassword('fifteen-or-more-characters','mismatch'),'Password confirmation required');
$hash=adminAuthPassword('fictional strong passphrase','fictional strong passphrase');
query('UPDATE bps_admin_auth SET password_hash=? WHERE singleton=1',$hash);
$auth=adminAuthRow();
check(password_verify('fictional strong passphrase',$hash)&&!adminAuthVerify($auth,$legacy,'fictional-old-admin-key'),'Password hash replaces legacy key, no fallback');
check(adminAuthIdentity($auth,$legacy)!==$legacy,'Old owner sessions invalidated');
for($n=0;$n<5;$n++){$db->beginTransaction();check(!adminAuthCheck(adminAuthRow(true),$legacy,'wrong'),'Wrong password rejected');$db->commit();}
$db->beginTransaction();check(!adminAuthCheck(adminAuthRow(true),$legacy,'fictional strong passphrase'),'Five failures temporarily lock login');$db->commit();
query("UPDATE bps_admin_auth SET locked_until=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE) WHERE singleton=1");
$db->beginTransaction();check(adminAuthCheck(adminAuthRow(true),$legacy,'fictional strong passphrase'),'Correct password accepted after lock expires');$db->commit();
check((int)adminAuthRow()['failed_attempts']===0,'Login failure count reset');
$profileBase=['enabled'=>1,'license_enabled'=>1,'expires'=>null,'next_date'=>'2027-01-01','anchor_day'=>1,'package_name'=>'core','cycle'=>'monthly','custom_amount'=>null,'custom_cycle'=>null];
$annual=array_replace($profileBase,['cycle'=>'annual']);
$custom=array_replace($profileBase,['package_name'=>'custom','cycle'=>'manual','custom_amount'=>12000,'custom_cycle'=>'monthly']);
$disabled=array_replace($profileBase,['license_enabled'=>0]);
check(billingMrr([$profileBase,$annual,$custom,$disabled],$packages,'2027-01-01')===[16582,3,0],'MRR normalizes annual rates and excludes disabled shops');
$pdf=billingInvoicePdf($one);
check(str_starts_with($pdf,'%PDF-1.4')&&str_contains($pdf,bin2hex('One-time charge: Custom reporting enhancement'))&&str_contains($pdf,bin2hex('Invoice total (USD): $150.25')),'PDF includes original invoice details');
preg_match('/startxref\n(\d+)\n%%EOF/',$pdf,$match);
check(isset($match[1])&&substr($pdf,(int)$match[1],4)==='xref','PDF xref points to object table');
$liveMail=['enabled'=>true,'from'=>'billing@example.com','transport'=>'smtp'];
$liveStripe=['mode'=>'live','live'=>['secret_key'=>'sk_live_fake','webhook_secret'=>'whsec_fake']];
check(!billingNoticeLive($liveMail+['test_recipient'=>'test@example.com'],$liveStripe)&&!billingNoticeLive($liveMail,array_replace($liveStripe,['mode'=>'test'])),'Customer notices blocked in sandbox and mail test mode');
check(billingAutomationSince($liveMail,'2027-01-10')===null&&billingAutomationSince($liveMail+['automatic_notices'=>true,'notices_since'=>'2027-01-11'],'2027-01-10')===null,'Automatic notices opt-in and not-before date required');
query("INSERT INTO pilot_shops(name) VALUES('Fictional Notice Shop')");
$noticeShop=(int)$db->lastInsertId();
$db->beginTransaction();$noticeInvoice=billingCreateAdhoc($noticeShop,'notice@example.com','Training','150','2027-01-01','2027-01-01',str_repeat('e',64));$db->commit();
query("UPDATE bps_billing_invoices SET status='sent',sent_at=UTC_TIMESTAMP(),payment_url='https://buy.stripe.com/live_mock' WHERE id=?",$noticeInvoice);
query("INSERT INTO bps_billing_stripe(invoice,mode,nonce,reserved_at,link_id,link_url) VALUES(?,'live',REPEAT('f',64),UTC_TIMESTAMP(),'plink_mock','https://buy.stripe.com/live_mock')",$noticeInvoice);
$api=fn($creds,$method,$path,$params=[])=>['id'=>'plink_mock','active'=>true,'livemode'=>true,'url'=>'https://buy.stripe.com/live_mock'];
$messages=[];$transport=function($to,$subject,$body,$headers)use(&$messages){$messages[]=[$to,$subject,$body];return true;};
rejects(fn()=>billingSendNotice($noticeInvoice,'reminder',str_repeat('1',64),$liveMail,$liveStripe,'2027-01-07',$api,$transport),'Reminder not sent early');
check(str_contains(billingSendNotice($noticeInvoice,'reminder',str_repeat('1',64),$liveMail,$liveStripe,'2027-01-08',$api,$transport),'accepted'),'Overdue reminder accepted');
check(count($messages)===1&&str_contains($messages[0][1],'overdue')&&$messages[0][0]==='notice@example.com','Correct reminder recipient and content');
billingSendNotice($noticeInvoice,'reminder',str_repeat('1',64),$liveMail,$liveStripe,'2027-01-08',$api,$transport);
check(count($messages)===1,'Automatic notice duplicate suppressed');
check(str_contains(billingSendNotice($noticeInvoice,'resend',str_repeat('2',64),$liveMail,$liveStripe,'2027-01-08',$api,$transport),'accepted'),'Approved resend accepted');
query("UPDATE bps_billing_invoices SET status='paid',paid_at=UTC_TIMESTAMP() WHERE id=?",$noticeInvoice);
rejects(fn()=>billingSendNotice($noticeInvoice,'resend',str_repeat('3',64),$liveMail,$liveStripe,'2027-01-08',$api,$transport),'Paid invoice cannot be resent with payment link');
check(str_contains(billingSendNotice($noticeInvoice,'receipt',str_repeat('4',64),$liveMail,$liveStripe,'2027-01-08',$api,$transport),'accepted'),'Payment confirmation accepted');
check(str_contains($messages[2][1],'payment confirmation')&&!str_contains($messages[2][2],'Pay online'),'Receipt contains no payment link');
// A draft with a confirmed sandbox payment can be removed without destroying
// the ledger, schedule, or payment history.
$db->beginTransaction();$trash=billingCreateAdhoc($noticeShop,'trash@example.com','Sandbox enhancement','60','2027-01-31','2027-01-01',str_repeat('7',64));$db->commit();
query("INSERT INTO bps_billing_stripe(invoice,mode,nonce,reserved_at,link_id,link_url,paid_at) VALUES(?,'test',REPEAT('3',64),UTC_TIMESTAMP(),'plink_trash_test','https://buy.stripe.com/test_trash',UTC_TIMESTAMP())",$trash);
$db->beginTransaction();$trashRow=query('SELECT * FROM bps_billing_invoices WHERE id=? FOR UPDATE',$trash)->fetch();billingHideInvoice($trashRow,null,'deleted');$db->commit();
check(billingHidden($trash)==='deleted'&&query('SELECT status FROM bps_billing_invoices WHERE id=?',$trash)->fetchColumn()==='void','Deleted draft is moved to trash and cannot generate a link');
check(stripeBillingRow($trash,'test')['paid_at']!==null,'Sandbox payment history retained');
$db->beginTransaction();$trashRow=query('SELECT * FROM bps_billing_invoices WHERE id=? FOR UPDATE',$trash)->fetch();billingRestoreInvoice($trashRow,null);$db->commit();
check(billingHidden($trash)===null&&query('SELECT status FROM bps_billing_invoices WHERE id=?',$trash)->fetchColumn()==='draft','Trash restore reopens same invoice');
$liveDraft=$trashRow;$liveDraft['status']='draft';$liveDraft['payment_url']='https://buy.stripe.com/live_any';
check(!billingCanDeleteDraft($liveDraft,null)&&!billingCanDeleteDraft(array_replace($liveDraft,['payment_url'=>'']),['reserved_at'=>'today']),'Draft with manual or reserved live payment link protected');
$db->beginTransaction();$paidRow=query('SELECT * FROM bps_billing_invoices WHERE id=? FOR UPDATE',$noticeInvoice)->fetch();
rejects(fn()=>billingHideInvoice($paidRow,stripeBillingRow($noticeInvoice,'live',true),'deleted'),'Paid invoice cannot be deleted');$db->rollBack();
$db->beginTransaction();$paidRow=query('SELECT * FROM bps_billing_invoices WHERE id=? FOR UPDATE',$noticeInvoice)->fetch();billingHideInvoice($paidRow,stripeBillingRow($noticeInvoice,'live',true),'archived');$db->commit();
check(billingHidden($noticeInvoice)==='archived'&&query('SELECT status FROM bps_billing_invoices WHERE id=?',$noticeInvoice)->fetchColumn()==='paid','Paid archive preserves financial status');
$db->beginTransaction();$paidRow=query('SELECT * FROM bps_billing_invoices WHERE id=? FOR UPDATE',$noticeInvoice)->fetch();billingRestoreInvoice($paidRow,stripeBillingRow($noticeInvoice,'live',true));$db->commit();
check(billingHidden($noticeInvoice)===null&&query('SELECT status FROM bps_billing_invoices WHERE id=?',$noticeInvoice)->fetchColumn()==='paid','Paid invoice unarchives unchanged');
require_once __DIR__.'/../licensing/barnes-private/customer-billing.php';
// Explicitly grant a fake owner's verified billing-profile email access.
query("INSERT INTO bps_billing_profiles(shop,email,next_date,anchor_day,terms_days,enabled,updated_at) VALUES(?,'portal@example.com','2027-01-01',1,15,1,UTC_TIMESTAMP())",$noticeShop);
$db->beginTransaction();billingPortalGrant($noticeShop,true);$db->commit();
check(count(billingPortalShops('PORTAL@example.com'))===1&&billingPortalShops('other@example.com')===[],'Portal grant is email-scoped');
$now=time();$seed=str_repeat('b',64);
check(billingPortalIssue('other@example.com','127.0.0.1',$seed,$liveMail,$now)===null,'Unapproved email cannot get login token');
check(billingPortalIssue('portal@example.com','127.0.0.1',$seed,$liveMail+['test_recipient'=>'other@example.com'],$now)===null,'Sandbox portal token never emailed to an unrelated test recipient');
$linkToken=billingPortalIssue('portal@example.com','127.0.0.1',$seed,$liveMail,$now);
check(is_string($linkToken)&&strlen($linkToken)===64,'One-time token generated');
check(!query('SELECT token_hash FROM bps_billing_portal_tokens WHERE token_hash=?',$linkToken)->fetchColumn()&&query('SELECT token_hash FROM bps_billing_portal_tokens WHERE token_hash=?',hash('sha256',$linkToken))->fetchColumn()===hash('sha256',$linkToken),'Only token hash stored');
check(billingPortalIssue('portal@example.com','127.0.0.1',$seed,$liveMail,$now)===null,'Email sign-in request rate limited');
check(billingPortalConsume($linkToken,$now)==='portal@example.com'&&billingPortalConsume($linkToken,$now)===null,'Magic link single use');
$expired=billingPortalIssue('portal@example.com','127.0.0.1',$seed,$liveMail,$now+120);
check(is_string($expired)&&billingPortalConsume($expired,$now+1021)===null,'Magic link expiry enforced');
$portalRow=billingPortalInvoice('portal@example.com',$noticeInvoice);
check($portalRow!==null&&$portalRow['status']==='paid','Owner sees their paid invoice');
check(billingPortalInvoice('other@example.com',$noticeInvoice)===null&&billingPortalInvoice('portal@example.com',$extra)===null&&billingPortalInvoice('portal@example.com',$trash)===null,'Different shop and draft invoices not exposed');
$db->beginTransaction();billingHideInvoice(query('SELECT * FROM bps_billing_invoices WHERE id=? FOR UPDATE',$trash)->fetch(),null,'deleted');$db->commit();
check(billingPortalInvoice('portal@example.com',$trash)===null,'Deleted drafts never appear as voided customer invoices');
check(billingPortalPayUrl(array_replace($portalRow,['status'=>'sent','payment_url'=>'https://buy.stripe.com/test_fake']),$liveStripe)===''&&billingPortalPayUrl(array_replace($portalRow,['status'=>'sent','payment_url'=>'https://buy.stripe.com/live_fake']),array_replace($liveStripe,['mode'=>'test']))==='','No customer test payment link exposed');
check(billingPortalPayUrl(array_replace($portalRow,['status'=>'sent','payment_url'=>'https://buy.stripe.com/live_fake']),$liveStripe)==='https://buy.stripe.com/live_fake','Approved live Stripe link exposed only on sent invoice');
query("UPDATE bps_billing_profiles SET email='changed@example.com' WHERE shop=?",$noticeShop);
check(billingPortalShops('portal@example.com')===[]&&billingPortalInvoice('portal@example.com',$noticeInvoice)===null,'Billing email change revokes old access');
$db->beginTransaction();billingPortalGrant($noticeShop,true);$db->commit();
check(billingPortalInvoice('changed@example.com',$noticeInvoice)!==null,'New email only gets access with fresh approval');
$db->beginTransaction();billingPortalGrant($noticeShop,false);$db->commit();
check(billingPortalShops('changed@example.com')===[],'Owner can revoke portal access immediately');
// Use actual paid subscription fixture; not the Stripe test-paid draft.
query("INSERT INTO pilot_shops(name,expires) VALUES('Fictional Renewal Shop','2027-01-01')");
$renewShop=(int)$db->lastInsertId();
query("INSERT INTO pilot_plans(shop,package_name,cycle) VALUES(?,'core','monthly')",$renewShop);
query("INSERT INTO bps_billing_profiles(shop,email,next_date,anchor_day,terms_days,enabled,updated_at) VALUES(?,'renew@example.com','2027-01-02',2,0,1,UTC_TIMESTAMP())",$renewShop);
$db->beginTransaction();$renewInvoice=billingGenerate($renewShop,$packages,'2027-01-02');$db->commit();
$renewRow=query('SELECT * FROM bps_billing_invoices WHERE id=?',$renewInvoice)->fetch();
$renewShopRow=query('SELECT s.*,p.package_name,p.cycle FROM pilot_shops s JOIN pilot_plans p ON p.shop=s.id WHERE s.id=?',$renewShop)->fetch();
rejects(fn()=>billingRenewalExpiry($renewRow,$renewShopRow,'2027-01-02'),'Unpaid subscription cannot renew');
rejects(fn()=>billingRenewalExpiry($portalRow,$renewShopRow,'2027-01-02'),'Ad hoc payments never renew licenses');
query("UPDATE bps_billing_invoices SET status='paid',paid_at=UTC_TIMESTAMP() WHERE id=?",$renewInvoice);
check(query('SELECT expires FROM pilot_shops WHERE id=?',$renewShop)->fetchColumn()==='2027-01-01','Paid invoice never extends license without owner approval');
$db->beginTransaction();query('SELECT id FROM pilot_shops WHERE id=? FOR UPDATE',$renewShop);$renewRow=query('SELECT * FROM bps_billing_invoices WHERE id=? FOR UPDATE',$renewInvoice)->fetch();$newExpiry=billingApproveRenewal($renewRow,'2027-01-02');$db->commit();
check($newExpiry==='2027-02-01'&&query('SELECT expires FROM pilot_shops WHERE id=?',$renewShop)->fetchColumn()===$newExpiry,'Approval extends exact paid service period');
$db->beginTransaction();rejects(fn()=>billingApproveRenewal($renewRow,'2027-01-02'),'Renewal cannot be approved twice');$db->rollBack();
rejects(fn()=>billingRenewalExpiry($renewRow,array_replace($renewShopRow,['enabled'=>0]),'2027-01-02'),'Suspended shop never automatically reactivated');
$db->beginTransaction();billingPortalGrant($renewShop,true);$db->commit();
check(billingUpgradeOptions('core')===['professional','complete']&&billingUpgradeOptions('complete')===[],'Upgrade options follow package tier');
rejects(fn()=>billingRequestUpgrade('other@example.com',$renewShop,'professional','monthly'),'Upgrade cannot reference another shop');
$upgrade=billingRequestUpgrade('renew@example.com',$renewShop,'complete','annual');
check((int)$upgrade>0&&query('SELECT package_name FROM pilot_plans WHERE shop=?',$renewShop)->fetchColumn()==='core','Upgrade request does not change package');
rejects(fn()=>billingRequestUpgrade('renew@example.com',$renewShop,'professional','monthly'),'Only one pending request per shop');
billingReviewUpgrade($upgrade,'handled');
check(query('SELECT status FROM bps_billing_upgrade_requests WHERE id=?',$upgrade)->fetchColumn()==='handled','Admin reviews upgrade request without changing package');
