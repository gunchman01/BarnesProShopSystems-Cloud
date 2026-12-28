<?php
declare(strict_types=1);
require __DIR__.'/../licensing/barnes-private/billing.php';
require __DIR__.'/../licensing/barnes-private/billing-stripe.php';
$db=new PDO('mysql:host=127.0.0.1;dbname=barnesps_management;charset=utf8mb4','billing_test','billing_test',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function query(string $sql,...$args):PDOStatement{global $db;$s=$db->prepare($sql);$s->execute($args);return $s;}
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL: '.$label);echo "PASS: $label\n";}
function rejects(callable $f,string $label):void{global $db;try{$f();}catch(DomainException $e){if($db->inTransaction())$db->rollBack();check(true,$label);return;}throw new RuntimeException('FAIL: '.$label);}
$config=['enabled'=>true,'mode'=>'test','saved_cards_enabled'=>true,'test'=>['secret_key'=>'sk_test_fake','webhook_secret'=>'whsec_fake']];
check(billingCardEnabled($config)&&!billingCardEnabled(array_replace($config,['mode'=>'live']))&&!billingCardEnabled(array_replace($config,['saved_cards_enabled'=>false])),'Sandbox-only opt-in');
query("INSERT INTO pilot_shops(name,enabled,expires) VALUES('Card fixture',1,'2099-01-01')");
$shop=(int)$db->lastInsertId();$email='card@example.com';$today=gmdate('Y-m-d');
query("INSERT INTO bps_billing_profiles(shop,email,next_date,anchor_day,terms_days,enabled,updated_at) VALUES(?,?,?,1,0,1,UTC_TIMESTAMP())",$shop,$email,$today);
query("INSERT INTO bps_billing_custom_rates(shop,cycle,amount_cents,updated_at) VALUES(?,'monthly',5900,UTC_TIMESTAMP())",$shop);
query("INSERT INTO bps_billing_portal_access(shop,email,enabled,updated_at) VALUES(?,?,1,UTC_TIMESTAMP())",$shop,$email);
$quote=billingCardTerms($shop,$email);
$meta=[];$complete=false;$pi=[];$confirms=0;$creates=0;
$api=function($c,$method,$path,$params=[],$key=null)use(&$meta,&$complete,&$pi,&$confirms,&$creates){
    if($path==='customers'){$meta=$params['metadata'];return ['id'=>'cus_mock','livemode'=>false,'metadata'=>$meta];}
    if($path==='checkout/sessions'){
        check($method==='POST'&&($params['allowed_payment_method_types']??null)===['card']&&!array_key_exists('payment_method_types',$params),'Endive Checkout setup uses allowed_payment_method_types, card only');
    }
    if($path==='checkout/sessions'||$path==='checkout/sessions/cs_test_mock')return ['id'=>'cs_test_mock','livemode'=>false,'mode'=>'setup','customer'=>'cus_mock','metadata'=>$meta,'status'=>$complete?'complete':'open','url'=>'https://checkout.stripe.com/c/pay/mock','setup_intent'=>'seti_mock'];
    if($path==='setup_intents/seti_mock')return ['id'=>'seti_mock','livemode'=>false,'customer'=>'cus_mock','status'=>'succeeded','usage'=>'off_session','metadata'=>$meta,'payment_method'=>'pm_mock'];
    if($path==='payment_methods/pm_mock')return ['id'=>'pm_mock','livemode'=>false,'customer'=>'cus_mock','type'=>'card'];
    if($path==='payment_intents'){check(($params['payment_method_types']??null)===['card']&&!array_key_exists('allowed_payment_method_types',$params),'PaymentIntent retains its own card-only parameter');$creates++;$pi=$params+['id'=>'pi_mock','livemode'=>false,'status'=>'requires_confirmation'];return $pi;}
    if($path==='payment_intents/pi_mock/confirm'){$confirms++;check($params['off_session']==='true','Explicit off-session confirm');$pi['status']='succeeded';$pi['amount_received']=$pi['amount'];return $pi;}
    if($path==='payment_intents/pi_mock')return $pi;
    throw new RuntimeException('Unexpected mock path '.$path);
};
rejects(fn()=>billingCardStart(array_replace($quote,['amount_cents'=>1]),$config,$api),'Stale quote refused');
rejects(fn()=>billingCardStart(array_replace($quote,['email'=>'other@example.com']),$config,$api),'Wrong shop email refused');
check(billingCardStart($quote,$config,$api)==='https://checkout.stripe.com/c/pay/mock','Stripe hosted setup created');
check(!billingCardActivate('cs_test_mock',$config,$api,$email),'Incomplete setup not accepted');
$complete=true;
check(!billingCardActivate('cs_test_mock',$config,$api,'other@example.com'),'Cross-shop redirect rejected');
check(billingCardActivate('cs_test_mock',$config,$api,$email),'SetupIntent and attached payment method verified');
$db->beginTransaction();$id=billingGenerate($shop,billingCardPackages(),$today);$db->commit();
$i=query('SELECT * FROM bps_billing_invoices WHERE id=?',$id)->fetch();
check(billingCardEligible($i)['status']==='active','Exact due subscription eligible');
query('UPDATE bps_billing_custom_rates SET amount_cents=6000 WHERE shop=?',$shop);
rejects(fn()=>billingCardCharge($id,$config,$api),'Price change requires new authorization');
query('UPDATE bps_billing_custom_rates SET amount_cents=5900 WHERE shop=?',$shop);
rejects(fn()=>billingCardEligible(array_replace($i,['invoice_kind'=>'adhoc'])),'Ad hoc never eligible');
rejects(fn()=>billingCardEligible(array_replace($i,['due_date'=>'2199-01-01'])),'Future invoice never eligible');
query("UPDATE bps_billing_invoices SET payment_url='https://example.com/test' WHERE id=?",$id);
rejects(fn()=>billingCardCharge($id,$config,$api),'Existing link blocks charge');
query("UPDATE bps_billing_invoices SET payment_url='' WHERE id=?",$id);
billingCardCharge($id,$config,$api);
check($creates===1&&$confirms===1&&billingCardChargeRow($id)['status']==='succeeded','One approved sandbox charge verified');
check(query('SELECT status FROM bps_billing_invoices WHERE id=?',$id)->fetchColumn()==='draft','Sandbox does not mark real invoice paid');
check(query('SELECT expires FROM pilot_shops WHERE id=?',$shop)->fetchColumn()==='2099-01-01','No license renewal');
rejects(fn()=>billingCardCharge($id,$config,$api),'Repeated approval cannot duplicate charge');
rejects(fn()=>stripeBillingCreate($id,'test',[],$api),'Saved-card charge blocks test payment link');
check(billingCardCheck($id,$config,$api)==='succeeded'&&$confirms===1,'Reconciliation only reads Stripe');
billingCardRevoke($shop,$email);
check(billingCardMandate($shop)===null,'Shop revocation removes active authorization');
rejects(fn()=>billingCardEligible($i),'Revoked consent prevents charge');
check(!billingCardActivate('cs_test_mock',$config,$api,$email),'Old setup cannot reactivate revoked authorization');
