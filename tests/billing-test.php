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
