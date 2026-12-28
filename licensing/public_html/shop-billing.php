<?php
declare(strict_types=1);
require dirname(__DIR__).'/barnes-private/portal.php';
require_once dirname(__DIR__).'/barnes-private/billing.php';
require_once dirname(__DIR__).'/barnes-private/billing-stripe.php';
require_once dirname(__DIR__).'/barnes-private/billing-extra.php';
require_once dirname(__DIR__).'/barnes-private/customer-billing.php';
header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");
header('X-LiteSpeed-Cache-Control: no-cache');
header('Vary: Cookie');
try{foreach(['bps_billing_portal_access','bps_billing_portal_tokens','bps_billing_portal_rate','bps_billing_hidden','bps_billing_upgrade_requests'] as $table)query('SELECT 1 FROM '.$table.' LIMIT 1');}
catch(Throwable $err){stop(503,'Shop billing portal unavailable.');}
ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');ini_set('session.use_trans_sid','0');
session_name('__Host-BPSShopBilling1');session_cache_limiter('');
$dir=dirname(__DIR__).'/barnes-private/shop-billing-sessions';
if(!is_dir($dir))@mkdir($dir,0700);
if(is_dir($dir)&&!is_link($dir)&&is_writable($dir)){ini_set('session.save_handler','files');session_save_path($dir);}
session_set_cookie_params(['secure'=>true,'httponly'=>true,'samesite'=>'Lax','path'=>'/']);
if(!session_start())stop(503,'Sign-in session unavailable.');
$_SESSION['csrf']??=bin2hex(random_bytes(32));
function h($v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function shopBillingRedirect(string $notice=''): never {
    if($notice!=='')$_SESSION['notice']=$notice;
    session_write_close();header('Location: shop-billing.php',true,303);exit;
}
function shopBillingForm(string $action): void {
    echo '<form method="post" action="shop-billing.php"><input type="hidden" name="csrf" value="'.h($_SESSION['csrf']).'"><input type="hidden" name="action" value="'.h($action).'">';
}
function shopBillingInput(string $key): string {return is_string($_POST[$key]??null)?$_POST[$key]:'';}
$now=time();
if(($_SESSION['until']??0)<=$now)unset($_SESSION['billing_email'],$_SESSION['until']);
$email=is_string($_SESSION['billing_email']??null)?$_SESSION['billing_email']:'';
$shops=$email!==''?billingPortalShops($email):[];
if(!$shops){unset($_SESSION['billing_email'],$_SESSION['until']);$email='';}
if(isset($_GET['support'])){
    if($email===''){shopBillingRedirect('Sign in to access your support requests.');}
    $supportAdmin=false;$supportEmail=$email;$supportShops=$shops;require dirname(__DIR__).'/barnes-private/support-panel.php';exit;
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!hash_equals($_SESSION['csrf'],shopBillingInput('csrf')))stop(403,'Reopen the billing portal and try again.');
    $action=shopBillingInput('action');
    if($action==='logout'){$_SESSION=[];session_destroy();header('Location: shop-billing.php',true,303);exit;}
    if($action==='request'){
        // Same public response whether access exists, mail is unavailable, or rate-limited.
        $target=billingPortalEmail(shopBillingInput('email'));
        try{
            $mail=billingMailConfig();
            if($mail&&!billingMailIssue($mail)){
                $token=billingPortalIssue($target,(string)($_SERVER['REMOTE_ADDR']??''),$cfg['seed'],$mail,$now);
                if($token){
                    $url='https://admin.barnesproshopsystems.com/shop-billing.php?token='.$token;
                    billingMailSubmit(['email'=>$target,'portal_url'=>$url],$mail,null,'portal_link');
                }
            }
        }catch(Throwable $err){if($db->inTransaction())$db->rollBack();error_log('BPS shop billing sign-in submission unavailable.');}
        shopBillingRedirect('If this address has portal access, a one-time sign-in link will arrive shortly. Check spam and wait a minute before requesting another.');
    }
    if(in_array($action,['card_setup','card_revoke','card_refresh'],true)){
        if($email==='')stop(403,'Sign in first.');
        $shopId=(int)shopBillingInput('shop');$allowed=false;
        foreach($shops as $s)if((int)$s['id']===$shopId)$allowed=true;
        if(!$allowed)stop(403,'Shop unavailable.');
        try{
            $config=stripeBillingConfig();
            if($action==='card_revoke'){
                if(!billingCardReady())throw new DomainException('Saved-card sandbox unavailable.');
                billingCardRevoke($shopId,$email);
                shopBillingRedirect('Saved-card authorization revoked. No future BPS test charges are authorized.');
            }
            billingCardRequire($config);
            $mail=billingMailConfig();
            if(isset($mail['test_recipient'])&&strtolower($mail['test_recipient'])!==$email)throw new DomainException('Sandbox is restricted to the configured test email.');
            if($action==='card_refresh'){
                $m=billingCardMandate($shopId);
                $ok=$m&&$m['session_id']&&billingCardActivate($m['session_id'],$config,'stripeBillingApi',$email);
                shopBillingRedirect($ok?'Sandbox card authorization verified.':'Authorization not complete. Complete Stripe setup or revoke and start again.');
            }
            if(shopBillingInput('consent')!=='yes')throw new DomainException('Explicit authorization is required.');
            $quote=['shop'=>$shopId,'email'=>$email,'package_name'=>shopBillingInput('package'),'cycle'=>shopBillingInput('cycle'),'amount_cents'=>shopBillingInput('amount')];
            $url=billingCardStart($quote,$config,'stripeBillingApi');
            $_SESSION['card_checkout_url']=$url;shopBillingRedirect('Continue to Stripe to complete sandbox card authorization.');
        }catch(DomainException $err){if($db->inTransaction())$db->rollBack();shopBillingRedirect($err->getMessage());}
        catch(Throwable $err){if($db->inTransaction())$db->rollBack();error_log('BPS sandbox card setup failed.');shopBillingRedirect('Sandbox saved-card action failed. Review the portal or contact BPS.');}
    }
    if($action==='request_upgrade'){
        if($email==='')stop(403,'Sign in first.');
        $shopId=filter_var(shopBillingInput('shop'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        try{
            billingRequestUpgrade($email,(int)$shopId,shopBillingInput('package'),shopBillingInput('cycle'));
            shopBillingRedirect('Upgrade request submitted to BPS. No plan or charge has changed.');
        }catch(DomainException $err){shopBillingRedirect($err->getMessage());}
        catch(Throwable $err){shopBillingRedirect('Unable to submit the request. Please contact BPS.');}
    }
    if($action==='consume'){
        $signedIn=null;
        try{$signedIn=billingPortalConsume(shopBillingInput('token'),$now);}
        catch(Throwable $err){if($db->inTransaction())$db->rollBack();error_log('BPS shop billing sign-in verification unavailable.');}
        if(!$signedIn)shopBillingRedirect('The sign-in link is invalid, expired or already used. Request a new one.');
        if(!session_regenerate_id(true))stop(503,'Could not start signed-in session. Request a fresh link.');
        $_SESSION=['csrf'=>bin2hex(random_bytes(32)),'billing_email'=>$signedIn,'until'=>$now+1800];
        shopBillingRedirect();
    }
    stop(400,'Unknown action.');
}
if($_SERVER['REQUEST_METHOD']!=='GET')stop(405,'GET or POST required.');
$stripe=stripeBillingConfig();
if(isset($_GET['card_setup'])){
    try{
        $ok=$email!==''&&is_string($_GET['card_setup'])&&billingCardActivate($_GET['card_setup'],$stripe,'stripeBillingApi',$email);
        shopBillingRedirect($ok?'Sandbox card authorization verified.':'Sign in and refresh the saved-card authorization. No charge was made.');
    }catch(Throwable $err){if($db->inTransaction())$db->rollBack();shopBillingRedirect('Card authorization could not be verified. Refresh the status after signing in.');}
}
if(isset($_GET['pdf'])){
    $id=is_string($_GET['pdf'])?filter_var($_GET['pdf'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
    $i=($email!==''&&$id)?billingPortalInvoice($email,(int)$id):null;
    if(!$i)stop(404,'Invoice unavailable.');
    $i['payment_url']=billingPortalPayUrl($i,$stripe);
    header('Content-Type: application/pdf');header('Content-Disposition: attachment; filename="'.billingNumber($i).'.pdf"');
    echo billingInvoicePdf($i);exit;
}
$token=is_string($_GET['token']??null)&&preg_match('/^[a-f0-9]{64}$/D',$_GET['token'])?$_GET['token']:'';
$notice=$_SESSION['notice']??'';unset($_SESSION['notice']);
$cardCheckout=$email!==''?($_SESSION['card_checkout_url']??''):'';unset($_SESSION['card_checkout_url']);
$shopId=0;$invoices=[];$shop=null;$page=1;
if($shops){
    $requested=is_string($_GET['shop']??null)?filter_var($_GET['shop'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
    $shop=$shops[0];foreach($shops as $s)if($requested===(int)$s['id']){$shop=$s;break;}
    $shopId=(int)$shop['id'];
    $page=max(1,min(2000,is_string($_GET['page']??null)?(int)$_GET['page']:1));
    $invoices=billingPortalInvoices($email,$shopId,50,($page-1)*50);
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>BPS • Shop billing</title><link rel="icon" type="image/png" href="/bps-logo.png?v=bps1"><link rel="stylesheet" href="portal.css"></head><body><main>
<header><strong>BPS <span>BARNES PRO SHOP SYSTEMS</span></strong><?php if($email!==''):shopBillingForm('logout')?><button class="quiet">Sign out</button></form><?php endif?></header>
<header><h1>Shop billing</h1><?php if($shop):?><a href="shop-billing.php?support=1&amp;shop=<?=$shopId?>">Support center</a><?php endif?></header>
<?php if($notice):?><aside role="status"><?=h($notice)?></aside><?php endif?>
<?php if($token!==''):?>
<section class="login"><h2>Confirm sign in</h2><p>Continue to use your one-time email link. It expires after 15 minutes.</p><?php shopBillingForm('consume')?><input type="hidden" name="token" value="<?=h($token)?>"><button>Continue to billing</button></form><a href="shop-billing.php">Request a different link</a></section>
<?php elseif(!$shop):?>
<section class="login"><h2>Sign in with email</h2><p>Use the billing email approved by BPS for your pro shop. No password required.</p><?php shopBillingForm('request')?><label>Billing email<input name="email" type="email" autocomplete="email" maxlength="254" required></label><button>Email sign-in link</button></form></section>
<?php else:?>
<section><header><h2><?=h($shop['name'])?></h2><small><?=h($email)?></small></header>
<?php if(count($shops)>1):?><form method="get" action="shop-billing.php"><label>Pro shop<select name="shop"><?php foreach($shops as $s):?><option value="<?=(int)$s['id']?>" <?=(int)$s['id']===$shopId?'selected':''?>><?=h($s['name'])?></option><?php endforeach?></select></label><button class="quiet">View shop</button></form><?php endif?>
<div class="shop-metrics"><div><small>Subscription</small><strong><?=h(ucfirst($shop['package_name']??'custom'))?></strong></div><div><small>Billing cycle</small><strong><?=h(str_replace('_',' ',$shop['cycle']??'manual'))?></strong></div><div><small>License</small><strong><?=!$shop['enabled']?'Suspended':($shop['expires']&&$shop['expires']<gmdate('Y-m-d')?'Expired':'Active')?></strong><small><?=h($shop['expires']?'Expires '.$shop['expires']:'No fixed expiry')?></small></div></div></section>
<?php if(billingCardReady()):$m=billingCardMandate($shopId);$terms=null;$cardEnabled=billingCardEnabled($stripe);try{$terms=billingCardTerms($shopId,$email);}catch(DomainException $err){} ?>
<?php if($cardEnabled||($m&&$m['email']===$email)):?>
<section><h2>Saved card · Stripe sandbox</h2><?php if($cardCheckout&&$cardEnabled):?><p><a href="<?=h($cardCheckout)?>" rel="noreferrer">Continue to secure Stripe card setup</a></p><?php endif?><p>No real charges. A BPS administrator must approve every due subscription invoice. One-time invoices are excluded. Changes to the amount, package, cycle or billing email require matching authorization.</p>
<?php if($m&&$m['email']===$email):?><p>Status: <?=h($terms&&billingCardMatches($m,$terms)?ucfirst($m['status']):'Terms changed — reauthorize')?> · <?=billingMoney((int)$m['amount_cents'])?> / <?=h($m['cycle'])?></p><?php shopBillingForm('card_revoke')?><input type="hidden" name="shop" value="<?=$shopId?>"><button class="quiet">Revoke saved-card authorization</button></form><?php if($cardEnabled&&$m['status']==='pending'&&$m['session_id']):shopBillingForm('card_refresh')?><input type="hidden" name="shop" value="<?=$shopId?>"><button class="quiet">Refresh Stripe setup status</button></form><?php endif?><?php endif?>
<?php if($cardEnabled&&$terms&&(!$m||$m['status']==='pending'||!billingCardMatches($m,$terms))):?>
<p>Authorize <?=billingMoney((int)$terms['amount_cents'])?> per <?=h($terms['cycle']==='annual'?'year':'month')?> for <?=h(ucfirst($terms['package_name']))?>. Revoke at any time to prevent future approvals. A charge already submitted might finish. BPS does not store your card number.</p>
<?php shopBillingForm('card_setup')?><input type="hidden" name="shop" value="<?=$shopId?>"><input type="hidden" name="package" value="<?=h($terms['package_name'])?>"><input type="hidden" name="cycle" value="<?=h($terms['cycle'])?>"><input type="hidden" name="amount" value="<?=(int)$terms['amount_cents']?>"><label><input type="checkbox" name="consent" value="yes" required> I authorize this exact subscription amount for future individually approved sandbox charges, after the invoice is due.</label><button>Authorize test card through Stripe</button></form>
<?php elseif($cardEnabled&&!$terms):?><p>Ask BPS to enable your monthly or annual billing schedule.</p><?php endif?>
</section><?php endif?><?php endif?>
<section><h2>Package upgrades</h2>
<?php $pending=query("SELECT requested_package,requested_cycle,status FROM bps_billing_upgrade_requests WHERE shop=? ORDER BY id DESC LIMIT 1",$shopId)->fetch();$options=billingUpgradeOptions($shop['package_name']??'custom');?>
<?php if($pending&&$pending['status']==='pending'):?><p>Pending request: <?=h(ucfirst($pending['requested_package']))?> · <?=h($pending['requested_cycle'])?>. BPS will review before changing your subscription.</p>
<?php elseif($options):?><p>Request a package upgrade for BPS to review. No automatic charges or plan changes.</p>
<?php shopBillingForm('request_upgrade')?><input type="hidden" name="shop" value="<?=$shopId?>"><label>Requested package<select required name="package"><?php foreach($options as $opt):?><option value="<?=h($opt)?>"><?=h(ucfirst($opt))?></option><?php endforeach?></select></label><label>Billing cycle<select name="cycle"><option value="monthly">Monthly</option><option value="annual">Yearly</option></select></label><button>Request upgrade</button></form>
<?php else:?><p>You already have the highest BPS package.</p><?php endif?></section>
<section><h2>Invoices and payment history</h2><div class="billing-table"><table><thead><tr><th>Invoice</th><th>Period / charge</th><th>Due</th><th>Amount</th><th>Status</th><th>Actions</th></tr></thead><tbody>
<?php foreach($invoices as $i):$url=billingPortalPayUrl($i,$stripe);?><tr><td><?=h(billingNumber($i))?></td><td><?=h(billingIsAdhoc($i)?$i['description']:$i['period_start'].' – '.$i['period_end'])?></td><td><?=h($i['due_date'])?></td><td><?=billingMoney((int)$i['amount_cents'])?></td><td><?=h($i['status']==='sent'&&$i['due_date']<gmdate('Y-m-d')?'Overdue':ucfirst($i['status']))?></td><td><a href="shop-billing.php?pdf=<?=(int)$i['id']?>">PDF</a><?php if($url):?> · <a href="<?=h($url)?>" target="_blank" rel="noopener noreferrer">Pay online</a><?php endif?></td></tr><?php endforeach?>
<?php if(!$invoices):?><tr><td colspan="6">No issued invoices on this page.</td></tr><?php endif?></tbody></table></div>
<?php if($page>1):?><a href="shop-billing.php?shop=<?=$shopId?>&amp;page=<?=$page-1?>">Previous</a><?php endif?> <?php if(count($invoices)===50&&$page<2000):?><a href="shop-billing.php?shop=<?=$shopId?>&amp;page=<?=$page+1?>">Next</a><?php endif?>
<p>Questions about your subscription or invoice? <a href="mailto:gbarnes@barnesproshopsystems.com">Contact BPS</a>.</p>
</section>
<?php endif?></main></body></html>
