<?php
declare(strict_types=1);
// No browser session or CSRF token: only a valid Stripe signature authorizes an event.
require dirname(__DIR__).'/barnes-private/portal.php';
require dirname(__DIR__).'/barnes-private/billing.php';
require dirname(__DIR__).'/barnes-private/billing-stripe.php';
if($_SERVER['REQUEST_METHOD']!=='POST')stop(405,'POST required.');
$config=stripeBillingConfig();
if(!$config||!stripeBillingReady())stop(503,'Stripe billing unavailable.');
$body=file_get_contents('php://input',false,null,0,1048577);
$header=$_SERVER['HTTP_STRIPE_SIGNATURE']??'';
if(!is_string($body)||strlen($body)>1048576||!is_string($header))stop(400,'Invalid request.');
$mode=null;$creds=null;
foreach(['test','live'] as $m){
    $v=stripeBillingCredentials($config,$m);
    if($v&&stripeBillingSignature($body,$header,$v['webhook_secret'],time())){$mode=$m;$creds=$v;break;}
}
if(!$mode)stop(400,'Invalid signature.');
try{
    $event=json_decode($body,true,32,JSON_THROW_ON_ERROR);
    if(!is_array($event)||($event['livemode']??null)!==($mode==='live'))stop(400,'Invalid event mode.');
    if(!in_array($event['type']??null,['checkout.session.completed','checkout.session.async_payment_succeeded'],true))stop(200,'Ignored.');
    // Test-center events must never enter the production invoice ledger.
    if(isset($event['data']['object']['metadata']['bps_test_run'])){
        if($mode!=='test')stop(200,'Ignored.');
        require_once dirname(__DIR__).'/barnes-private/billing-test-center.php';
        if(btWebhook($event,$creds,'stripeBillingApi'))stop(200,'Received.');
        stop(200,'Ignored.');
    }
    $obj=$event['data']['object']??[];
    if(!stripeId($obj['id']??null,'cs_',180)||!stripeId($obj['payment_link']??null,'plink_'))stop(200,'Ignored.');
    if(!query('SELECT invoice FROM bps_billing_stripe WHERE link_id=? AND mode=?',$obj['payment_link'],$mode)->fetchColumn())stop(200,'Ignored.');
    // Retrieve separately with the configured Stripe account; never trust a redirect or posted amount.
    $session=stripeBillingApi($creds,'GET','checkout/sessions/'.$obj['id']);
    if(($session['id']??null)!==$obj['id']||($session['payment_link']??null)!==$obj['payment_link'])stop(503,'Session verification failed.');
    stripeBillingReconcile($event,$session,$mode);
    stop(200,'Received.');
}catch(JsonException $e){stop(400,'Invalid JSON.');}
catch(Throwable $e){
    if($db->inTransaction())$db->rollBack();
    error_log('BPS Stripe webhook processing failed.');
    stop(503,'Retry delivery.');
}
