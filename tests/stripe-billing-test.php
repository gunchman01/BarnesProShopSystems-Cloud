<?php
declare(strict_types=1);
require __DIR__.'/../licensing/barnes-private/billing.php';
require __DIR__.'/../licensing/barnes-private/billing-stripe.php';
function check(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException('FAIL: '.$label);
    echo "PASS: ".$label.PHP_EOL;
}
function rejects(callable $action,string $label):void{
    global $db;
    try{$action();}catch(DomainException $e){if($db->inTransaction())$db->rollBack();check(true,$label);return;}
    throw new RuntimeException('FAIL: '.$label);
}
$db=new PDO('mysql:host=127.0.0.1;dbname=barnesps_management;charset=utf8mb4','billing_test','billing_test',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function query(string $sql,...$args):PDOStatement{global $db;$s=$db->prepare($sql);$s->execute($args);return $s;}
function fixture():int{
    global $db;
    query("INSERT INTO bps_billing_invoices(shop,shop_name,email,package_name,cycle,period_start,period_end,created_at,due_date,amount_cents) VALUES(999,'Stripe fixture','fixture@example.com','core','monthly','2027-01-01','2027-01-31',UTC_TIMESTAMP(),'2027-01-15',2499)");
    // Distinct service periods for independent invoices.
    return (int)$db->lastInsertId();
}
$id=fixture();
$now=time();$body='{"type":"checkout.session.completed"}';$secret='whsec_mocksecret';
$sig=hash_hmac('sha256',$now.'.'.$body,$secret);
check(stripeBillingSignature($body,'t='.$now.',v1='.$sig,$secret,$now),'Valid signature');
check(!stripeBillingSignature($body.'x','t='.$now.',v1='.$sig,$secret,$now),'Tampered body rejected');
check(!stripeBillingSignature($body,'t='.$now.',v1='.$sig,$secret,$now+301),'Stale signature rejected');
check(!stripeBillingSignature($body,'t='.$now.',t='.$now.',v1='.$sig,$secret,$now),'Duplicate timestamp rejected');
check(stripeBillingSignature($body,'t='.$now.',v1='.str_repeat('0',64).',v1='.$sig,$secret,$now),'Multiple signatures accepted if one matches');
check(stripeBillingCredentials(['test'=>['secret_key'=>'sk_test_fake','webhook_secret'=>'whsec_fake']],'test')!==null&&stripeBillingCredentials(['test'=>['secret_key'=>'sk_live_fake','webhook_secret'=>'whsec_fake']],'test')===null,'Mode-specific credentials');
$file=tempnam(sys_get_temp_dir(),'bpsstripe');
try{
    file_put_contents($file,"<?php return ['enabled'=>'true','mode'=>'test'];");
    [$config,$issue]=stripeBillingConfigStatus($file);
    check($config===null&&str_contains($issue,'Boolean true'),'String enabled diagnostic');
    file_put_contents($file,"<?php return ['enabled'=>true,'mode'=>'test','test'=>['secret_key'=>'pk_test_fake','webhook_secret'=>'whsec_fake']];");
    [$config,$issue]=stripeBillingConfigStatus($file);
    check($issue===null&&str_contains(stripeBillingCredentialIssue($config,'test'),'publishable'),'Publishable key diagnosed');
    check(str_contains(stripeBillingCredentialIssue(['test'=>['secret_key'=>'sk_test_fake','webhook_secret'=>'wrong']],'test'),'whsec_'),'Wrong signing secret diagnosed');
    file_put_contents($file,"<?php return ['enabled'=>true,'mode'=>'test','test'=>['secret_key'=>'rk_test_fake-key_123','webhook_secret'=>'whsec_fake-secret_123']];");
    [$config,$issue]=stripeBillingConfigStatus($file);
    check($issue===null&&stripeBillingCredentials($config,'test')!==null,'Valid restricted key format');
    file_put_contents($file,"NOT PHP SECRET_PLACEHOLDER");
    ob_start();[$config,$issue]=stripeBillingConfigStatus($file);$out=ob_get_clean();
    check($config===null&&$out===''&&!str_contains($issue,'SECRET_PLACEHOLDER'),'Malformed file output suppressed');
    file_put_contents($file,"<?php return [;");
    [$config,$issue]=stripeBillingConfigStatus($file);
    check($config===null&&str_contains($issue,'PHP error'),'Parse error diagnosed without content');
}finally{unlink($file);}
[$config,$issue]=stripeBillingConfigStatus($file);
check($config===null&&str_contains($issue,'not found'),'Missing file diagnosed');
$called=[];$fail=true;
$mock=function($creds,$method,$path,$params,$key=null)use(&$called,&$fail){
    $called[]=[$path,$params,$key];
    $live=$creds['live'];
    if($path==='prices')return ['id'=>$live?'price_live1':'price_test1','livemode'=>$live,'currency'=>'usd','unit_amount'=>2499,'type'=>'one_time'];
    if($fail){$fail=false;throw new DomainException('Simulated lost response');}
    return ['id'=>$live?'plink_live1':'plink_test1','url'=>$live?'https://buy.stripe.com/live_example':'https://buy.stripe.com/test_example','active'=>true,'livemode'=>$live];
};
rejects(fn()=>stripeBillingCreate($id,'test',['live'=>false],$mock),'Simulated lost response retains reservation');
$test=stripeBillingCreate($id,'test',['live'=>false],$mock);
check($called[0][2]===$called[2][2]&&$called[1][2]===$called[3][2],'Retry uses identical Stripe idempotency keys');
check($called[0][1]['unit_amount']===2499&&$called[1][1]['restrictions']['completed_sessions']['limit']===1&&$called[1][1]['payment_method_types']===['card'],'One-time exact invoice amount, single completed session, cards only');
check(query('SELECT payment_url FROM bps_billing_invoices WHERE id=?',$id)->fetchColumn()==='','Test URL never enters real invoice');
$count=count($called);
stripeBillingCreate($id,'test',['live'=>false],$mock);
check(count($called)===$count,'Repeated click reuses existing link without network');
$live=stripeBillingCreate($id,'live',['live'=>true],$mock);
check(query('SELECT payment_url FROM bps_billing_invoices WHERE id=?',$id)->fetchColumn()==='https://buy.stripe.com/live_example','Live link saved to invoice');
function sessionFixture(array $r,string $mode):array {
    return ['id'=>'cs_'.$mode.'_mock1','payment_link'=>$r['link_id'],'livemode'=>$mode==='live','metadata'=>['bps_invoice'=>(string)$r['invoice'],'bps_nonce'=>$r['nonce']],'mode'=>'payment','currency'=>'usd','amount_total'=>2499,'status'=>'complete','payment_status'=>'paid','payment_intent'=>'pi_'.$mode.'_mock1'];
}
stripeBillingCheckForSend($live,['live'=>true],function($c,$m,$p){return ['id'=>'plink_live1','active'=>true,'livemode'=>true,'url'=>'https://buy.stripe.com/live_example'];});
check(true,'Active live link verified before email');
rejects(fn()=>stripeBillingCheckForSend($live,['live'=>true],function($c,$m,$p){return ['id'=>'plink_live1','active'=>false,'livemode'=>true,'url'=>'https://buy.stripe.com/live_example'];}),'Deactivated link cannot be emailed');
$s=sessionFixture($test,'test');
check(stripeBillingReconcile(['id'=>'evt_test1','livemode'=>false],$s,'test')==='paid','Test payment validated');
check(query('SELECT status FROM bps_billing_invoices WHERE id=?',$id)->fetchColumn()==='draft','Test payment leaves real invoice unpaid');
$s=sessionFixture($live,'live');
$bad=$s;$bad['amount_total']=2500;
check(stripeBillingReconcile(['id'=>'evt_wrongamount','livemode'=>true],$bad,'live')==='review','Wrong amount needs review');
check(query('SELECT status FROM bps_billing_invoices WHERE id=?',$id)->fetchColumn()==='draft','Wrong amount cannot mark paid');
$bad=$s;$bad['currency']='eur';
check(stripeBillingReconcile(['id'=>'evt_wrongcurrency','livemode'=>true],$bad,'live')==='review','Wrong currency needs review');
$bad=$s;$bad['payment_status']='unpaid';
check(stripeBillingReconcile(['id'=>'evt_unpaid','livemode'=>true],$bad,'live')==='review','Unpaid session cannot mark paid');
check(stripeBillingReconcile(['id'=>'evt_mode','livemode'=>false],$s,'live')==='ignored','Mode mismatch ignored');
check(stripeBillingReconcile(['id'=>'evt_live1','livemode'=>true],$s,'live')==='paid','Valid live payment marked paid');
$i=query('SELECT * FROM bps_billing_invoices WHERE id=?',$id)->fetch();
check($i['status']==='paid'&&$i['payment_reference']==='pi_live_mock1','Payment reference saved');
check(stripeBillingReconcile(['id'=>'evt_live1','livemode'=>true],$s,'live')==='duplicate','Event replay ignored');
check(stripeBillingReconcile(['id'=>'evt_live2','livemode'=>true],$s,'live')==='duplicate','Second event for same session ignored');
$bad=$s;$bad['id']='cs_live_other';$bad['payment_intent']='pi_live_other';
check(stripeBillingReconcile(['id'=>'evt_extra','livemode'=>true],$bad,'live')==='review','Unexpected second payment flagged');
check(query('SELECT payment_reference FROM bps_billing_invoices WHERE id=?',$id)->fetchColumn()==='pi_live_mock1','Original payment not overwritten');
$closedCalls=[];$closed=false;
$closeApi=function($creds,$method,$path,$params,$key=null)use(&$closedCalls,&$closed){
    $closedCalls[]=$path;
    if($path==='payment_links/plink_live1')return ['id'=>'plink_live1','active'=>false,'livemode'=>true];
    if($path==='checkout/sessions/cs_live_open/expire'){$closed=true;return ['id'=>'cs_live_open','status'=>'expired'];}
    return ['has_more'=>false,'data'=>$params['status']==='open'&&!$closed?[['id'=>'cs_live_open','payment_link'=>'plink_live1','livemode'=>true]]:[]];
};
stripeBillingClose($live,['live'=>true],$closeApi);
check($closed&&in_array('checkout/sessions/cs_live_open/expire',$closedCalls,true),'Close deactivates link and expires open session');
rejects(fn()=>stripeBillingClose($live,['live'=>true],function($c,$m,$p,$a,$k=null){
    return $p==='payment_links/plink_live1'?['id'=>'plink_live1','active'=>false,'livemode'=>true]:['has_more'=>false,'data'=>[['id'=>'cs_complete']]];
}),'Completed session blocks manual closure');
echo "Stripe tests completed using fake requests; no live API calls.\n";
$adhocInvoice=['id'=>100,'invoice_kind'=>'adhoc','description'=>'Custom feature development','amount_cents'=>15025,'package_name'=>'custom'];
$price=stripeBillingPriceParams($adhocInvoice,str_repeat('a',64));
check($price['unit_amount']===15025&&$price['product_data']['name']==='BPS-00000100 — Custom feature development','Stripe checkout identifies one-time enhancement and exact value');
