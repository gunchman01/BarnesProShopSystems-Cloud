<?php
declare(strict_types=1);
require __DIR__.'/../licensing/barnes-private/billing.php';
require __DIR__.'/../licensing/barnes-private/billing-stripe.php';
require __DIR__.'/../licensing/barnes-private/billing-test-center.php';
$db=new PDO('mysql:host=127.0.0.1;dbname=barnesps_management;charset=utf8mb4','billing_test','billing_test',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function query(string $sql,...$args):PDOStatement{global $db;$s=$db->prepare($sql);$s->execute($args);return $s;}
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL: '.$label);echo "PASS: $label\n";}
function rejects(callable $f,string $label):void{try{$f();}catch(DomainException){check(true,$label);return;}throw new RuntimeException('FAIL: '.$label);}
function snapshot():string{
 $rows=[];foreach(['pilot_shops','bps_billing_invoices','bps_billing_profiles','bps_billing_stripe','bps_billing_card_mandates','bps_billing_card_charges','bps_billing_portal_access'] as $t)$rows[$t]=query("SELECT * FROM $t")->fetchAll();
 return serialize($rows);
}
$before=snapshot();
$config=['enabled'=>true,'mode'=>'live','test'=>['secret_key'=>'rk_test_fake','webhook_secret'=>'whsec_fake'],'live'=>['secret_key'=>'sk_live_fake','webhook_secret'=>'whsec_live_fake']];
$c=btCredentials($config);check($c['secret_key']==='rk_test_fake','Live-configured BPS selects only sandbox credentials');
rejects(fn()=>btRequest($config['live'],fn()=>throw new RuntimeException('Live call occurred'),'POST','prices'),'Live credentials rejected before API call');
rejects(fn()=>btRequest($c,fn()=>['livemode'=>true],'POST','prices'),'Live response rejected');
$id=btNew('link');$meta=btMeta(btRun($id));$calls=0;$paid=false;
$api=function($creds,$method,$path,$p=[],$key=null)use($meta,&$calls,&$paid){
 if($creds['secret_key']!=='rk_test_fake')throw new RuntimeException('Live API attempted');$calls++;
 if($path==='prices')return ['id'=>'price_mock','livemode'=>false,'currency'=>'usd','unit_amount'=>100,'type'=>'one_time','metadata'=>$meta];
 if($path==='payment_links')return ['id'=>'plink_mock','livemode'=>false,'active'=>true,'url'=>'https://buy.stripe.com/test_mock','metadata'=>$meta];
 if($path==='checkout/sessions/cs_test_mock')return ['id'=>'cs_test_mock','livemode'=>false,'payment_link'=>'plink_mock','mode'=>'payment','status'=>'complete','payment_status'=>$paid?'paid':'unpaid','currency'=>'usd','amount_total'=>100,'metadata'=>$meta];
 throw new RuntimeException('Unexpected path');
};
btPrepare($id,$c,$api);btPrepare($id,$c,$api);check($calls===2&&btRun($id)['outcome']==='awaiting_payment','Test link prepared once');
$event=['livemode'=>false,'data'=>['object'=>['metadata'=>$meta,'id'=>'cs_test_mock','payment_link'=>'plink_mock']]];
check(!btWebhook(['livemode'=>false,'data'=>['object'=>[]]],$c,$api),'Ordinary webhook remains separate');
check(btWebhook(array_replace($event,['livemode'=>true]),$c,$api)&&$calls===2,'Live tagged event ignored without API request');
btWebhook($event,$c,$api);check(!btRun($id)['paid_at'],'Unpaid session cannot record payment');
$paid=true;btWebhook($event,$c,$api);$n=$calls;btWebhook($event,$c,$api);check(btRun($id)['outcome']==='succeeded'&&$calls===$n,'Paid sandbox webhook recorded once and replay ignored');
$sent=0;$m=['from'=>'sender@example.com','transport'=>'smtp','billing_test_recipient'=>'owner@example.com','test_recipient'=>'wrong@example.com'];
rejects(fn()=>btSend($id,['from'=>'sender@example.com','transport'=>'smtp'],fn()=>throw new RuntimeException('Sent')),'No configured test recipient fails closed');
btSend($id,$m,function($to,$subject,$body,$headers)use(&$sent){$sent++;check($to==='owner@example.com'&&str_starts_with($subject,'[SANDBOX]')&&str_contains($body,'No real invoice'),'Synthetic email only to private test recipient');return true;});
rejects(fn()=>btSend($id,$m,fn()=>throw new RuntimeException('Duplicate mail')),'Duplicate test email not sent');
check($sent===1&&btRun($id)['mail_state']==='accepted','Mail acceptance recorded');
foreach([false,true] as $decline){
 $id=btNew('card');$meta=btMeta(btRun($id));$complete=false;$pi=[];$created=0;$confirmed=0;
 $api=function($creds,$method,$path,$p=[],$key=null)use($meta,&$complete,&$pi,&$created,&$confirmed,$decline){
  check($creds['secret_key']==='rk_test_fake','Sandbox-only request');
  if($path==='customers')return ['id'=>'cus_mock','livemode'=>false,'metadata'=>$meta];
  if($path==='checkout/sessions'||$path==='checkout/sessions/cs_test_card')return ['id'=>'cs_test_card','livemode'=>false,'mode'=>'setup','customer'=>'cus_mock','metadata'=>$meta,'status'=>$complete?'complete':'open','url'=>'https://checkout.stripe.com/c/pay/mock','setup_intent'=>'seti_mock'];
  if($path==='setup_intents/seti_mock')return ['id'=>'seti_mock','livemode'=>false,'customer'=>'cus_mock','metadata'=>$meta,'status'=>'succeeded','usage'=>'off_session','payment_method'=>'pm_mock'];
  if($path==='payment_methods/pm_mock')return ['id'=>'pm_mock','customer'=>'cus_mock','livemode'=>false,'type'=>'card'];
  if($path==='payment_intents'){$created++;$pi=$p+['id'=>'pi_mock','livemode'=>false,'status'=>'requires_confirmation'];return $pi;}
  if($path==='payment_intents/pi_mock/confirm'){$confirmed++;if($decline){$pi['status']='requires_payment_method';$pi['payment_method']=null;throw new DomainException('Declined');}$pi['status']='succeeded';$pi['amount_received']=100;return $pi;}
  if($path==='payment_intents/pi_mock')return $pi;
  throw new RuntimeException('Unexpected path '.$path);
 };
 btPrepare($id,$c,$api);rejects(fn()=>btCheckCard($id,$c,$api),'Incomplete setup refused');$complete=true;btCheckCard($id,$c,$api);check(btRun($id)['outcome']==='card_ready','Sandbox setup verified');
 $expected=$decline?'declined':'succeeded';
 check(btCharge($id,$c,$api)===$expected&&btCharge($id,$c,$api)===$expected&&$created===1&&$confirmed===1,'Saved card '.$expected.' without duplicate intent or confirm');
 check((bool)btRun($id)['paid_at']===!$decline,'Paid status matches verified outcome');
}
check(snapshot()===$before,'All production invoice, shop, profile, Stripe and card records unchanged');
