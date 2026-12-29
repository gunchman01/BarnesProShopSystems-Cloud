<?php
declare(strict_types=1);
// Included only by the authenticated, CSRF-protected owner admin route.
require_once __DIR__.'/billing.php';
require_once __DIR__.'/billing-stripe.php';
require_once __DIR__.'/billing-test-center.php';
$tcReady=btReady();$tcConfig=stripeBillingConfig();$tcMail=billingMailConfig();
$tcCreds=null;try{$tcCreds=btCredentials($tcConfig);}catch(DomainException){}
$tcRecipient=btMailRecipient($tcMail);
function tcForm(string $op,int $id=0):void{
    echo '<form method="post" action="./?billing_test=1"><input type="hidden" name="csrf" value="'.e($_SESSION['csrf']).'"><input type="hidden" name="op" value="'.e($op).'"><input type="hidden" name="id" value="'.$id.'">';
}
function tcRedirect(string $msg):never{
    $_SESSION['billing_test_notice']=$msg;
    header('Location: ./?billing_test=1',true,303);exit;
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!$tcReady)stop(503,'Install billing-test-center.sql first.');
    if(($_POST['approve']??null)!=='yes')tcRedirect('Confirm that this is a sandbox operation.');
    $op=$_POST['op']??'';$id=filter_var($_POST['id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    if($id===false)stop(400,'Invalid test run.');
    try{
        if(!$tcCreds)throw new DomainException('Sandbox credentials unavailable. Production billing remains unchanged.');
        switch($op){
            case 'new_link':case 'new_card':
                $id=btNew($op==='new_link'?'link':'card');
                btPrepare($id,$tcCreds,'stripeBillingApi');tcRedirect('Sandbox test #'.$id.' prepared.');
            case 'prepare':btPrepare($id,$tcCreds,'stripeBillingApi');tcRedirect('Sandbox checkout prepared.');
            case 'check_card':btCheckCard($id,$tcCreds,'stripeBillingApi');tcRedirect('Sandbox card setup verified.');
            case 'charge':$s=btCharge($id,$tcCreds,'stripeBillingApi');tcRedirect('Sandbox charge status: '.$s.'. No real money moved.');
            case 'check_charge':$s=btCheckCharge($id,$tcCreds,'stripeBillingApi');tcRedirect('Sandbox charge status: '.$s.'.');
            case 'email':btSend($id,$tcMail);tcRedirect('Check the test email status below. If acceptance is uncertain, check your inbox before starting a new run.');
            default:stop(400,'Invalid test operation.');
        }
    }catch(DomainException $err){tcRedirect($err->getMessage());}
    catch(Throwable){error_log('BPS Billing Test Center operation failed.');tcRedirect('Sandbox request could not be confirmed. Review status; retry the same run where available.');}
}
if($_SERVER['REQUEST_METHOD']!=='GET')stop(405,'GET or POST required.');
$tcNotice=$_SESSION['billing_test_notice']??'';unset($_SESSION['billing_test_notice']);
$tcRows=$tcReady?query('SELECT * FROM bps_billing_test_runs ORDER BY id DESC LIMIT 40')->fetchAll():[];
function tcApproval():void{echo '<label><input type="checkbox" name="approve" value="yes" required> Confirm sandbox only</label>';}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>BPS · Billing Test Center</title><link rel="icon" type="image/png" href="/bps-logo.png?v=bps1"><link rel="stylesheet" href="portal.css?v=billing1"></head><body><main>
<header><strong>BPS <span>BARNES PRO SHOP SYSTEMS</span></strong><a href="./?billing=1">Production billing</a><a href="./?overview=1">Business overview</a><?php form('logout')?><button class="quiet">Sign out</button></form></header>
<h1>Billing Test Center</h1>
<aside><strong>Stripe SANDBOX ONLY · No real money</strong><p>Production billing is separate and remains in its configured mode. Synthetic tests do not create actual invoices, affect customer accounts, change licenses or send customer emails.</p></aside>
<?php if($tcNotice!==''):?><aside role="status"><?=e($tcNotice)?></aside><?php endif?>
<?php if(!$tcReady):?><aside>Import billing-test-center.sql into barnesps_management to enable the test ledger.</aside><?php elseif(!$tcCreds):?><aside>Sandbox credentials are unavailable. Configure the test section in the private billing-stripe-config.php; do not change production mode.</aside><?php else:?>
<section><h2>Start a test</h2><p>Every synthetic test uses $1.00 USD in Stripe test mode. Use Stripe test card numbers only; never enter a real card.</p>
<?php tcForm('new_link');tcApproval()?><button>Create sandbox payment link</button></form>
<?php tcForm('new_card');tcApproval()?><button>Start sandbox saved-card setup</button></form>
<p>For a successful card test use <code>4242 4242 4242 4242</code>; for a declined checkout use <code>4000 0000 0000 0002</code>. Use a future expiry and any three-digit CVC. For testing a saved-card charge that fails after setup, use <code>4000 0000 0000 0341</code>. See <a href="https://docs.stripe.com/testing" target="_blank" rel="noopener noreferrer">Stripe test cards</a>.</p>
<p>Test email recipient: <?=e($tcRecipient??'Not configured — set billing_test_recipient in private billing-mail.php.')?></p>
</section>
<?php endif?>
<section><h2>Sandbox test history</h2><p>Most recent 40 runs. A declined checkout stays unpaid; inspect the sandbox Stripe dashboard for the failed attempt. A verified paid webhook updates only the test ledger.</p>
<?php foreach($tcRows as $r):$id=(int)$r['id'];?><article><header><h3>Test #<?=$id?> · <?=e($r['kind']==='link'?'Payment link':'Saved card')?></h3><b><?=e(str_replace('_',' ',$r['outcome']))?></b></header>
<p><?=e($r['created_at'])?> UTC · $1.00 test amount · Email: <?=e($r['mail_state'])?><?php if($r['paid_at']):?> · Sandbox payment verified <?=e($r['paid_at'])?> UTC<?php endif?></p>
<?php if($tcCreds):?>
<?php if(!$r['checkout_url']):tcForm('prepare',$id);tcApproval()?><button>Prepare / retry same test</button></form>
<?php elseif(!$r['paid_at']&&!$r['method_id']):?><p><a href="<?=e($r['checkout_url'])?>" target="_blank" rel="noopener noreferrer"><?= $r['kind']==='card'?'Open sandbox card setup':'Open sandbox payment link'?></a></p><?php endif?>
<?php if($r['kind']==='card'&&$r['checkout_id']&&!$r['method_id']):tcForm('check_card',$id);tcApproval()?><button>Check sandbox authorization</button></form><?php endif?>
<?php if($r['kind']==='card'&&$r['method_id']&&!$r['paid_at']&&in_array($r['outcome'],['card_ready','awaiting_confirmation'],true)):tcForm('charge',$id);tcApproval()?><button>Approve $1.00 sandbox charge</button></form><?php endif?>
<?php if($r['intent_id']):tcForm('check_charge',$id);tcApproval()?><button class="quiet">Check sandbox charge status</button></form><?php endif?>
<?php if($tcRecipient&&$r['checkout_url']&&$r['mail_state']==='none'):tcForm('email',$id);tcApproval()?><button class="quiet">Send test email only</button></form><?php endif?>
<?php endif?></article><?php endforeach?>
<?php if(!$tcRows):?><p>No test runs yet.</p><?php endif?></section></main></body></html>
