<?php
declare(strict_types=1);
require_once __DIR__.'/billing.php';
require_once __DIR__.'/billing-stripe.php';
require_once __DIR__.'/billing-extra.php';
require_once __DIR__.'/customer-billing.php';

function billingRedirect(string $notice,int $invoice=0,int $schedule=0): never {
    $_SESSION['billing_notice']=$notice;
    session_write_close();
    header('Location: ./?billing=1'.($invoice?'&invoice='.$invoice:($schedule?'&schedule='.$schedule:'' )).'#billing-notice',true,303);
    exit;
}
function billingForm(string $op,int $id=0): void {
    echo '<form method="post" action="./?billing=1"><input type="hidden" name="csrf" value="'.e($_SESSION['csrf']).'"><input type="hidden" name="op" value="'.e($op).'"><input type="hidden" name="id" value="'.$id.'">';
}
function billingPost(string $field): string {
    $v=$_POST[$field]??'';
    if(!is_string($v))throw new DomainException('Invalid form input.');
    return trim($v);
}
try {
    foreach(['bps_billing_profiles','bps_billing_invoices','bps_billing_events','bps_billing_custom_rates','bps_billing_notices','bps_billing_hidden','bps_billing_portal_access','bps_billing_renewals','bps_billing_upgrade_requests'] as $table)query('SELECT 1 FROM '.$table.' LIMIT 1');
    query('SELECT invoice_kind,description,adhoc_request,subscription_period_start FROM bps_billing_invoices LIMIT 1');
} catch(Throwable $err) {
    http_response_code(503);
    exit('Billing is not installed yet. Import billing.sql, billing-custom.sql, billing-adhoc.sql billing-admin-enhancements.sql billing-visibility.sql and billing-customer-portal.sql into the management database and verify table permissions. Shop licensing is unchanged.');
}
if($_SERVER['REQUEST_METHOD']==='GET'&&isset($_GET['pdf'])){
    $pdfId=filter_var($_GET['pdf'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $invoice=$pdfId?query('SELECT * FROM bps_billing_invoices WHERE id=?',$pdfId)->fetch():false;
    if(!$invoice||billingHidden((int)$invoice['id'])==='deleted')stop(404,'Invoice unavailable. Restore a deleted draft before downloading.');
    $pdf=billingInvoicePdf($invoice);
    header('Content-Type: application/pdf');header('Content-Disposition: attachment; filename="'.billingNumber($invoice).'.pdf"');
    echo $pdf;exit;
}
$mailConfig=billingMailConfig();
$isTest=isset($mailConfig['test_recipient']);
$stripeReady=stripeBillingReady();
if(!$stripeReady){http_response_code(503);exit('Install stripe-billing.sql and verify permissions before using this billing update. Shop licensing is unchanged.');}
[$stripeConfig,$stripeConfigIssue]=stripeBillingConfigStatus();
$stripeMode=$stripeConfig['mode']??'test';
$stripeCreds=stripeBillingCredentials($stripeConfig,$stripeMode);
$stripeIssue=$stripeConfigIssue??stripeBillingCredentialIssue($stripeConfig,$stripeMode);
if(!$stripeIssue&&!extension_loaded('curl')){$stripeIssue='PHP cURL is not enabled on the server. Ask AOD to enable it.';$stripeCreds=null;}
if($_SERVER['REQUEST_METHOD']==='POST'){
    $id=0;
    try {
        $op=billingPost('op');$id=filter_var(billingPost('id'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
        if($op==='adhoc'){
            $shopId=filter_var(billingPost('shop_id'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
            $db->beginTransaction();
            $invoice=billingCreateAdhoc($shopId,billingPost('email'),billingPost('description'),billingPost('amount'),billingPost('due_date'),$today,billingPost('request'));
            $db->commit();billingRedirect('One-time invoice draft ready. Nothing emailed; subscription schedule and license unchanged.',$invoice);
        }
        if($op==='review_upgrade'){
            if(billingPost('approve')!=='yes')throw new DomainException('Confirm the review outcome.');
            $db->beginTransaction();billingReviewUpgrade($id,billingPost('result'));$db->commit();
            billingRedirect('Upgrade request reviewed. License and invoices are unchanged by this action.');
        }
        if($op==='portal_access'){
            if(billingPost('approve')!=='yes')throw new DomainException('Confirm the portal access change.');
            $db->beginTransaction();billingPortalGrant($id,billingPost('portal_enabled')==='yes');$db->commit();
            billingRedirect('Customer billing portal access updated.',0,$id);
        }
        if($op==='profile'){
            $db->beginTransaction();
            $shop=query('SELECT s.*,p.package_name,p.cycle,p.founder_number,p.founder_end FROM pilot_shops s LEFT JOIN pilot_plans p ON p.shop=s.id WHERE s.id=? FOR UPDATE',$id)->fetch();
            if(!$shop||query('SELECT shop FROM pilot_archive WHERE shop=?',$id)->fetchColumn())throw new DomainException('Shop unavailable.');
            $old=query('SELECT * FROM bps_billing_profiles WHERE shop=? FOR UPDATE',$id)->fetch();
            $email=billingPost('email');$date=billingPost('next_date');$terms=filter_var(billingPost('terms'),FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>90]]);
            $enabled=isset($_POST['enabled'])?1:0;
            if(!billingEmail($email)||$terms===false)throw new DomainException('Enter a valid billing email and payment terms (0–90 days).');
            $d=billingDate($date);$anchor=$old&&$old['next_date']===$date?(int)$old['anchor_day']:(int)$d->format('d');
            $custom=null;
            if(billingCustomEligible($shop)){
                $customCycle=billingPost('custom_cycle');$customAmount=billingPost('custom_amount');
                if($enabled||$customAmount!==''){
                    if(!in_array($customCycle,['monthly','annual'],true))throw new DomainException('Choose monthly or yearly custom billing.');
                    $custom=['cycle'=>$customCycle,'amount_cents'=>billingCustomAmount($customAmount)];
                }
            }
            if($enabled){
                [$cycle,$amount,$end,$next]=billingScheduleTerms($shop,$packages,$date,$anchor,$custom);
                if(query("SELECT id FROM bps_billing_invoices WHERE shop=? AND invoice_kind='subscription' AND period_start<=? AND period_end>=? LIMIT 1",$id,$end,$date)->fetchColumn())throw new DomainException('Next billing period overlaps an existing invoice.');
            }
            query('INSERT INTO bps_billing_profiles(shop,email,next_date,anchor_day,terms_days,enabled,updated_at) VALUES(?,?,?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE email=VALUES(email),next_date=VALUES(next_date),anchor_day=VALUES(anchor_day),terms_days=VALUES(terms_days),enabled=VALUES(enabled),updated_at=UTC_TIMESTAMP()',$id,$email,$date,$anchor,$terms,$enabled);
            if($custom)query('INSERT INTO bps_billing_custom_rates(shop,cycle,amount_cents,updated_at) VALUES(?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE cycle=VALUES(cycle),amount_cents=VALUES(amount_cents),updated_at=UTC_TIMESTAMP()',$id,$custom['cycle'],$custom['amount_cents']);
            $message='Billing settings saved for '.$shop['name'].'. '.(!$enabled?'Schedule is disabled.':($date<=$today?'Invoice is due now. Click Generate next invoice to prepare the draft.':'Next invoice becomes due on '.$date.'.'));
            $db->commit();billingRedirect($message,0,$id);
        }
        if($op==='generate'||$op==='generate_all'){
            $ids=$op==='generate'?[$id]:query('SELECT p.shop FROM bps_billing_profiles p JOIN pilot_shops s ON s.id=p.shop LEFT JOIN pilot_archive a ON a.shop=p.shop WHERE a.shop IS NULL AND p.enabled=1 AND p.next_date<=? ORDER BY p.shop LIMIT 100',$today)->fetchAll(PDO::FETCH_COLUMN);
            $created=0;$errors=[];$invoice=0;
            foreach($ids as $shopId){
                try{
                    $db->beginTransaction();$invoice=billingGenerate((int)$shopId,$packages,$today);$db->commit();$created++;
                }catch(DomainException $err){if($db->inTransaction())$db->rollBack();$errors[]='Shop #'.$shopId.': '.$err->getMessage();}
                catch(Throwable $err){if($db->inTransaction())$db->rollBack();error_log('BPS billing generation failed for shop '.$shopId);$errors[]='Shop #'.$shopId.': generation failed.';}
            }
            billingRedirect($created.' draft invoice(s) created. Nothing emailed. '.implode(' ',$errors),$op==='generate'&&$created?$invoice:0,$op==='generate'&&!$created?$id:0);
        }
        if($op==='resend'){
            if(billingHidden($id)!==null)throw new DomainException('Restore the invoice before resending.');
            if(billingPost('approve')!=='yes'||!$mailConfig)throw new DomainException('Review and approve the resend.');
            $msg=billingSendNotice($id,'resend',billingPost('request'),$mailConfig,$stripeConfig,$today);
            billingRedirect($msg,$id);
        }
        if($op==='test_receipt'){
            if(billingHidden($id)!==null)throw new DomainException('Restore the invoice before emailing.');
            if(!$isTest||!$mailConfig||billingPost('approve')!=='yes')throw new DomainException('Test recipient and approval required.');
            $i=query('SELECT * FROM bps_billing_invoices WHERE id=?',$id)->fetch();
            $r=stripeBillingRow($id,'test');
            $c=billingCardChargeRow($id);if($c&&$c['status']==='succeeded')$r=['paid_at'=>$c['paid_at'],'issue'=>null];
            if(!$i||!$r||!$r['paid_at']||$r['issue'])throw new DomainException('No confirmed sandbox payment.');
            $i['paid_at']=$r['paid_at'];
            [$ok,$issue]=billingMailSubmit($i,$mailConfig,null,'receipt');
            billingRedirect($ok?'Test payment confirmation accepted. Actual invoice unchanged.':$issue,$id);
        }
        if(in_array($op,['card_charge','card_check','card_cancel'],true)){
            if(billingPost('approve')!=='yes')throw new DomainException('Explicit approval required for the sandbox card action.');
            if($op==='card_charge'){
                billingCardCharge($id,$stripeConfig,'stripeBillingApi');
                $state=billingCardChargeRow($id)['status'];
            }else $state=billingCardCheck($id,$stripeConfig,'stripeBillingApi',$op==='card_cancel');
            billingRedirect('Sandbox card status: '.$state.'. Actual invoice and license unchanged.',$id);
        }
        if($op==='stripe_create'){
            if(billingHidden($id)!==null)throw new DomainException('Restore the invoice before creating a payment link.');
            if(!$stripeReady||!$stripeCreds)throw new DomainException('Configure Stripe privately before generating a payment link.');
            if(billingPost('approve')!=='yes')throw new DomainException('Confirm creation of this one-time Stripe payment link.');
            $shopId=query('SELECT shop FROM bps_billing_invoices WHERE id=?',$id)->fetchColumn();
            if(!$shopId||!query('SELECT id FROM pilot_shops WHERE id=?',$shopId)->fetchColumn()||query('SELECT shop FROM pilot_archive WHERE shop=?',$shopId)->fetchColumn())throw new DomainException('Shop unavailable.');
            stripeBillingCreate($id,$stripeMode,$stripeCreds,'stripeBillingApi');
            billingRedirect($stripeMode==='test'?'Stripe test link ready. It cannot mark the actual invoice paid.':'Stripe link created for this exact invoice amount. Review and approve the email separately.',$id);
        }
        // Lock parent before invoice where possible, consistent with generation.
        $db->beginTransaction();
        $shopId=query('SELECT shop FROM bps_billing_invoices WHERE id=?',$id)->fetchColumn();
        if(!$shopId)throw new DomainException('Invoice unavailable.');
        $shop=query('SELECT id FROM pilot_shops WHERE id=? FOR UPDATE',$shopId)->fetchColumn();
        $archived=query('SELECT shop FROM pilot_archive WHERE shop=?',$shopId)->fetchColumn();
        $i=query('SELECT * FROM bps_billing_invoices WHERE id=? FOR UPDATE',$id)->fetch();
        if(!$i)throw new DomainException('Invoice unavailable.');
        $liveStripe=stripeBillingRow($id,'live',true);
        $testStripe=stripeBillingRow($id,'test',true);
        if(in_array($op,['delete_draft','archive_invoice','restore_invoice'],true)){
            if(billingPost('approve')!=='yes')throw new DomainException('Confirm the invoice action.');
            if($op==='restore_invoice'){
                billingRestoreInvoice($i,$liveStripe);
                $db->commit();billingRedirect('Invoice restored to the current ledger.',$id);
            }
            $kind=$op==='delete_draft'?'deleted':'archived';
            billingHideInvoice($i,$liveStripe,$kind);
            $db->commit();billingRedirect($kind==='deleted'?'Draft deleted and moved to Trash. Its invoice number and schedule history are retained.':'Invoice archived. Financial records and any outstanding balance are unchanged.');
        }
        if(billingHidden($id,true)!==null)throw new DomainException('Restore the invoice before making changes.');
        if($op==='approve_renewal'){
            if(billingPost('approve')!=='yes')throw new DomainException('Confirm this license renewal.');
            $end=billingApproveRenewal($i,$today);
            $db->commit();billingRedirect('License renewed through '.$end.'.',$id);
        }
        if($op==='edit'){
            if($i['status']!=='draft')throw new DomainException('Only drafts can be edited.');
            $email=billingPost('email');$url=$liveStripe?$i['payment_url']:billingPost('payment_url');
            if($stripeMode==='test'&&$url!==''&&billingCardBlocking($id,'test'))throw new DomainException('A saved-card test attempt exists. Cancel it before entering a payment link.');
            if(!billingEmail($email)||($url!==''&&!billingUrl($url)))throw new DomainException('Enter a valid email and HTTPS payment link.');
            query('UPDATE bps_billing_invoices SET email=?,payment_url=? WHERE id=?',$email,$url,$id);
            billingEvent($id,'draft_updated');
            $db->commit();billingRedirect('Draft updated.',$id);
        }
        if($op==='send'){
            if($i['status']!=='draft'||!$shop||$archived)throw new DomainException('Only an active shop’s draft invoice can be sent.');
            if($liveStripe&&(!$liveStripe['link_id']||$i['payment_url']!==$liveStripe['link_url']||$liveStripe['issue']||$liveStripe['paid_at']))throw new DomainException('Resolve the Stripe link status before emailing.');
            if(!$mailConfig)throw new DomainException('Configure the private billing mail transport before sending.');
            if($mailIssue=billingMailIssue($mailConfig))throw new DomainException($mailIssue.' No email attempted.');
            if($isTest&&$testStripe&&$testStripe['link_url'])$i['payment_url']=$testStripe['link_url'];
            if(!billingUrl($i['payment_url'])||!billingEmail($i['email']))throw new DomainException('Save a valid payment link and recipient before sending.');
            if(!$isTest&&((($testStripe['link_url']??null)===$i['payment_url'])||str_starts_with($i['payment_url'],'https://buy.stripe.com/test_')))throw new DomainException('A Stripe test link cannot be sent to a real customer.');
            if($isTest&&$liveStripe&&(!$testStripe||!$testStripe['link_url']))throw new DomainException('Generate a Stripe test link before sending test mail.');
            if(billingPost('approve')!=='yes')throw new DomainException('Approve the invoice before sending.');
            if($isTest){
                // Never mark a test as a sent customer invoice.
                $db->commit();
                [$ok,$issue]=billingMailSubmit($i,$mailConfig);
                if($ok){
                    try{billingEvent($id,'test_accepted');}
                    catch(Throwable $err){
                        error_log('BPS test mail accepted but invoice event failed: '.get_class($err));
                        billingRedirect('Test message accepted by the mail transport, but invoice history could not be saved. Check your inbox before retrying. Invoice remains a draft.',$id);
                    }
                }
                billingRedirect($ok?'Test message accepted by mail transport. Invoice remains a draft.':$issue.' Invoice remains a draft. Check your inbox before retrying.',$id);
            }
            if($liveStripe){
                $liveCreds=stripeBillingCredentials($stripeConfig,'live');
                if(!$liveCreds)throw new DomainException('Live Stripe configuration is required to verify the link before emailing.');
                stripeBillingCheckForSend($liveStripe,$liveCreds,'stripeBillingApi');
            }
            query("UPDATE bps_billing_invoices SET status='sending',attempted_at=UTC_TIMESTAMP() WHERE id=?",$id);
            billingEvent($id,'send_reserved');
            $db->commit();
            [$ok,$issue]=billingMailSubmit($i,$mailConfig);
            $db->beginTransaction();
            query("UPDATE bps_billing_invoices SET status=?,sent_at=IF(?=1,UTC_TIMESTAMP(),NULL) WHERE id=? AND status='sending'",$ok?'sent':'uncertain',(int)$ok,$id);
            billingEvent($id,$ok?'mail_accepted':'mail_uncertain');
            $db->commit();billingRedirect($ok?'Invoice accepted by the mail transport. Delivery is not guaranteed.':'Mail result uncertain. '.$issue.' Check with your provider before taking further action; no automatic retry.',$id);
        }
        if($op==='paid'){
            if(!in_array($i['status'],['sent','uncertain','draft'],true)||billingPost('approve')!=='yes')throw new DomainException('Confirm payment was actually received.');
            $ref=billingPost('reference');
            if($ref===''||strlen($ref)>160||preg_match('/[[:cntrl:]]/',$ref))throw new DomainException('Enter a payment reference (up to 160 bytes).');
            if($liveStripe){
                $liveCreds=stripeBillingCredentials($stripeConfig,'live');
                if(!$liveCreds)throw new DomainException('Live Stripe credentials are needed to safely deactivate this link.');
                stripeBillingClose($liveStripe,$liveCreds,'stripeBillingApi');
                billingEvent($id,'stripe_link_deactivated');
            }
            query("UPDATE bps_billing_invoices SET status='paid',paid_at=UTC_TIMESTAMP(),payment_reference=? WHERE id=?",$ref,$id);
            billingEvent($id,'payment_recorded');
            $db->commit();billingRedirect('Payment recorded. License access and expiration are unchanged.',$id);
        }
        if($op==='void'){
            if(!in_array($i['status'],['draft','sent','uncertain'],true)||billingPost('approve')!=='yes')throw new DomainException('Confirm voiding an unpaid invoice.');
            if($liveStripe){
                $liveCreds=stripeBillingCredentials($stripeConfig,'live');
                if(!$liveCreds)throw new DomainException('Live Stripe credentials are needed to safely deactivate this link.');
                stripeBillingClose($liveStripe,$liveCreds,'stripeBillingApi');
                billingEvent($id,'stripe_link_deactivated');
            }
            query("UPDATE bps_billing_invoices SET status='void',voided_at=UTC_TIMESTAMP() WHERE id=?",$id);
            billingEvent($id,'voided');
            $db->commit();billingRedirect('Invoice voided and retained in history. No refund or license change was made.',$id);
        }
        if($op==='review'){
            if($i['status']!=='sending'||!$i['attempted_at']||strtotime($i['attempted_at'].' UTC')>time()-900||billingPost('approve')!=='yes')throw new DomainException('Wait 15 minutes and verify the mail result first.');
            query("UPDATE bps_billing_invoices SET status='uncertain' WHERE id=?",$id);billingEvent($id,'submission_review');
            $db->commit();billingRedirect('Marked uncertain for manual review. No additional email sent.',$id);
        }
        throw new DomainException('Unknown billing action.');
    }catch(DomainException $err){
        if($db->inTransaction())$db->rollBack();
        billingRedirect($err->getMessage(),in_array($op??'',['edit','send','paid','void','review','stripe_create','resend','test_receipt','card_charge','card_check','card_cancel','delete_draft','archive_invoice','restore_invoice','approve_renewal'],true)?$id:0,in_array($op??'',['profile','portal_access'],true)?$id:0);
    }catch(Throwable $err){
        if($db->inTransaction())$db->rollBack();
        error_log('BPS billing operation failed at '.basename($err->getFile()).':'.$err->getLine());
        billingRedirect('Billing action failed. Review the invoice and server log before retrying.',in_array($op??'',['edit','send','paid','void','review','stripe_create','resend','test_receipt','card_charge','card_check','card_cancel','delete_draft','archive_invoice','restore_invoice','approve_renewal'],true)?$id:0,in_array($op??'',['profile','portal_access'],true)?$id:0);
    }
}
$notice=$_SESSION['billing_notice']??'';unset($_SESSION['billing_notice']);
$profiles=query('SELECT s.id,s.name,s.enabled AS license_enabled,s.expires,p.package_name,p.cycle,p.founder_number,p.founder_end,b.email,b.next_date,b.anchor_day,b.terms_days,b.enabled,c.cycle AS custom_cycle,c.amount_cents AS custom_amount,g.enabled AS portal_enabled,g.email AS portal_email FROM pilot_shops s LEFT JOIN pilot_plans p ON p.shop=s.id LEFT JOIN bps_billing_profiles b ON b.shop=s.id LEFT JOIN bps_billing_custom_rates c ON c.shop=s.id LEFT JOIN bps_billing_portal_access g ON g.shop=s.id LEFT JOIN pilot_archive a ON a.shop=s.id WHERE a.shop IS NULL ORDER BY s.name')->fetchAll();
[$mrr,$mrrCount,$mrrExcluded]=billingMrr($profiles,$packages,$today);
$totals=query("SELECT COUNT(*) AS total,COALESCE(SUM(IF(status='draft',amount_cents,0)),0) AS drafts,COALESCE(SUM(IF(status IN ('sending','sent','uncertain'),amount_cents,0)),0) AS outstanding,COALESCE(SUM(IF(status='sent' AND due_date<?,amount_cents,0)),0) AS overdue,COALESCE(SUM(IF(status='paid',amount_cents,0)),0) AS paid FROM bps_billing_invoices i LEFT JOIN bps_billing_hidden h ON h.invoice=i.id WHERE h.kind IS NULL OR h.kind='archived'",$today)->fetch();
$status=is_string($_GET['status']??null)?$_GET['status']:'all';
$allowed=['all','draft','sending','sent','uncertain','paid','void','overdue'];if(!in_array($status,$allowed,true))$status='all';
$view=is_string($_GET['view']??null)?$_GET['view']:'current';
$views=['current'=>'Current invoices','archived'=>'Archived invoices','deleted'=>'Deleted drafts / Trash'];
if(!isset($views[$view]))$view='current';
$visibility=$view==='current'?'h.invoice IS NULL':($view==='archived'?"h.kind='archived'":"h.kind='deleted'");
$where=$visibility.' AND '.($status==='all'?'1=1':($status==='overdue'?"i.status='sent' AND i.due_date<UTC_DATE()":"i.status=?"));
$args=in_array($status,['all','overdue'],true)?[]:[$status];
$total=(int)query('SELECT COUNT(*) FROM bps_billing_invoices i LEFT JOIN bps_billing_hidden h ON h.invoice=i.id WHERE '.$where,...$args)->fetchColumn();
$page=max(1,min((int)ceil($total/50)?:1,(int)($_GET['page']??1)));
$offset=($page-1)*50;
$cardLedger=billingCardReady();
$invoices=query('SELECT i.*,'.($cardLedger?'c.status':'NULL').' AS card_test_status,h.kind AS hidden_kind,l.invoice AS live_invoice,t.paid_at AS test_paid_at,t.issue AS test_issue FROM bps_billing_invoices i LEFT JOIN bps_billing_hidden h ON h.invoice=i.id LEFT JOIN bps_billing_stripe t ON t.invoice=i.id AND t.mode=\'test\' LEFT JOIN bps_billing_stripe l ON l.invoice=i.id AND l.mode=\'live\' '.($cardLedger?'LEFT JOIN bps_billing_card_charges c ON c.invoice=i.id':'').' WHERE '.$where.' ORDER BY i.id DESC LIMIT 50 OFFSET '.$offset,...$args)->fetchAll();
$detail=isset($_GET['invoice'])?query('SELECT * FROM bps_billing_invoices WHERE id=?',(int)$_GET['invoice'])->fetch():false;
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>BPS • Billing &amp; invoices</title><link rel="icon" type="image/png" href="/bps-logo.png?v=bps1"><link rel="stylesheet" href="portal.css?v=billing1"></head><body><main>
<header><strong>BPS <span>BARNES PRO SHOP SYSTEMS</span></strong><a href="./?overview=1">Business overview</a><a href="./">Shop licenses</a><a href="#ledger">Invoice ledger</a><a href="./?billing_test=1">Billing Test Center</a><a href="./?support=1">Support center</a><?php form('logout')?><button class="quiet">Sign out</button></form></header>
<h1>Billing &amp; invoices</h1><p>Monthly and annual subscriptions · One-time invoices · USD · Review drafts before emailing. Paid subscription licenses renew only after owner approval.</p>
<div id="billing-notice"><?php if($notice):?><aside role="status"><?=e($notice)?></aside><?php endif?></div>
<?php if(!$stripeCreds):?><aside>Automatic Stripe links are disabled. <?=e($stripeIssue??'Check the private Stripe configuration.')?> Manual payment links remain available.</aside><?php else:?><aside>Stripe <?=e(strtoupper($stripeMode))?> mode. <?= $stripeMode==='test'?'Test links cannot be sent as actual invoices or mark them paid.':'Live links accept a one-time payment; email approval remains separate.'?></aside><?php endif?>
<?php if(!$mailConfig):?><aside>Invoice email is disabled until the private billing mail configuration is enabled. You can still prepare invoices.</aside><?php elseif($isTest):?><aside>Test mode: emails go only to <?=e($mailConfig['test_recipient'])?>; invoices remain drafts.</aside><?php endif?>
<?php if($mailConfig): $mailIssue=billingMailIssue($mailConfig);?><aside role="status"><?php if($mailIssue):?><?=e($mailIssue)?> Drafts and Stripe links remain available.<?php else:?>Email transport: <?=billingMailTransport($mailConfig)==='smtp'?'Authenticated SMTP (test delivery to verify)':'PHP mail'?>.<?php endif?></aside><?php endif?>
<div class="shop-metrics billing-metrics"><div><small>Estimated monthly recurring revenue</small><strong><?=billingMoney($mrr)?></strong><small><?=$mrrCount?> active scheduled shops<?= $mrrExcluded?' · '.$mrrExcluded.' invalid schedule(s) excluded':''?></small></div><?php foreach(['drafts'=>'Drafts','outstanding'=>'Outstanding / review','overdue'=>'Overdue','paid'=>'Recorded payments'] as $k=>$label):?><div><small><?=e($label)?></small><strong><?=billingMoney((int)$totals[$k])?></strong></div><?php endforeach?></div>
<?php if($detail): $i=$detail;$iid=(int)$i['id'];$liveStripe=$stripeReady?stripeBillingRow($iid,'live'):null;$testStripe=$stripeReady?stripeBillingRow($iid,'test'):null;$hidden=billingHidden($iid);$card=billingCardChargeRow($iid);?>
<section id="invoice"><header><h2><?=e(billingNumber($i))?></h2><b><?=e($hidden==='deleted'?'Deleted draft':($hidden==='archived'?'Archived · '.ucfirst($i['status']):ucfirst($i['status'])))?></b><?php if($hidden!=='deleted'):?><a href="./?billing=1&amp;pdf=<?=$iid?>">Download PDF</a><?php endif?><a href="./?billing=1#ledger">Close invoice</a></header>
<p><?=e($i['shop_name'])?> · <?php if(billingIsAdhoc($i)):?>One-time charge · <?=e($i['description'])?><?php else:?><?=e(ucfirst($i['package_name']))?> · <?=e($i['cycle'])?> · <?=e($i['period_start'])?> through <?=e($i['period_end'])?><?php endif?></p>
<h2><?=billingMoney((int)$i['amount_cents'])?> USD</h2><p>Due <?=e($i['due_date'])?> · Recipient <?=e($i['email'])?></p>
<?php if($hidden):?><div id="invoice-actions"><h3>Invoice actions</h3>
<aside><?= $hidden==='deleted'?'This draft is in Trash and cannot be sent or paid. Restore it to use the same invoice number.':'Archived invoices remain part of the financial ledger. Outstanding balances and configured reminders remain active.' ?></aside>
<?php billingForm('restore_invoice',$iid)?><label><input required type="checkbox" name="approve" value="yes"> Restore this invoice to the current ledger</label><button>Restore invoice</button></form></div>
<?php else:?><div id="invoice-actions"><h3>Invoice actions</h3>
<?php if(billingCanDeleteDraft($i,$liveStripe)):?>
<p>This moves the unsent draft to Trash. It does not reset the subscription schedule or delete Stripe test history. You can restore it later. Test payment links may remain available in Stripe sandbox.</p>
<?php billingForm('delete_draft',$iid)?><label><input required type="checkbox" name="approve" value="yes"> Delete this draft from the current ledger</label><button class="quiet">Delete draft</button></form>
<?php elseif(in_array($i['status'],['sent','paid','void'],true)):?>
<p>Hide this invoice from the current list without refunding, cancelling or changing any outstanding balance. Configured reminders still apply.</p>
<?php billingForm('archive_invoice',$iid)?><label><input required type="checkbox" name="approve" value="yes"> Archive this invoice</label><button class="quiet">Archive invoice</button></form>
<?php elseif($i['status']==='draft'):?><p>This draft has a payment link, reservation or submission history. <a href="#invoice-review">Review or void it first</a> before archiving.</p>
<?php else:?><p>This invoice is being sent or requires review. <a href="#invoice-review">Resolve it first</a> before archiving.</p><?php endif?></div>
<?php if($i['status']==='draft'): ?>
<?php billingForm('edit',$iid)?><label>Invoice recipient<input required type="email" name="email" maxlength="254" value="<?=e($i['email'])?>"></label><?php if(!$liveStripe):?><label>Manual Stripe payment link (HTTPS)<input type="url" name="payment_url" maxlength="2048" value="<?=e($i['payment_url'])?>" placeholder="Paste a link or generate one below"></label><?php else:?><p>Payment link is managed by Stripe.</p><?php endif?><button>Save draft</button></form>
<?php endif?>
<?php if($stripeReady):?>
<h3>Stripe payment</h3>
<?php if(!$stripeCreds):?><aside role="status"><?=e($stripeIssue??'Stripe is disabled.')?></aside><?php endif?>
<?php foreach(['live'=>$liveStripe,'test'=>$testStripe] as $mode=>$link):if(!$link)continue;?>
<p><strong><?=e(ucfirst($mode))?>:</strong> <?= $link['paid_at']?'Payment confirmed':($link['link_id']?'Link created':'Request reserved; retry within 20 hours')?><?php if($link['link_url']&&!$link['paid_at']&&($mode==='test'||!in_array($i['status'],['paid','void'],true))):?> · <a href="<?=e($link['link_url'])?>" target="_blank" rel="noopener noreferrer">Open <?=e($mode)?> Stripe checkout</a><?php endif?></p>
<?php if($link['issue']):?><aside><?=e($link['issue'])?></aside><?php endif?>
<?php endforeach?>
<?php $current=$stripeMode==='live'?$liveStripe:$testStripe;
if($i['status']==='draft'&&$stripeCreds&&!($stripeMode==='test'&&$card&&$card['status']!=='canceled')&&!($current['link_id']??null)&&($stripeMode==='test'||$i['payment_url']==='')):
billingForm('stripe_create',$iid)?><label><input required type="checkbox" name="approve" value="yes"> Create a <?=e($stripeMode)?> one-time Stripe link for <?=billingMoney((int)$i['amount_cents'])?></label><button><?= $stripeMode==='test'?'Generate test payment link':'Generate Stripe payment link'?></button></form><?php endif?>
<?php endif?>
<?php if(billingCardEnabled($stripeConfig)&&billingCardReady()):?>
<h3>Saved-card sandbox</h3>
<?php if($card):?><p>Test charge: <strong><?=e(ucfirst($card['status']))?></strong>. Actual invoice and license are unchanged.</p>
<?php if($card['intent_id']): billingForm('card_check',$iid)?><label><input type="checkbox" name="approve" value="yes" required> Verify Stripe test payment status</label><button class="quiet">Check Stripe status</button></form>
<?php if(!in_array($card['status'],['succeeded','canceled','processing'],true)):billingForm('card_cancel',$iid)?><label><input type="checkbox" name="approve" value="yes" required> Cancel the uncompleted test attempt</label><button class="quiet">Cancel test attempt</button></form><?php endif?>
<?php else:?><p>Stripe intent ID not recorded. Review the sandbox Dashboard before taking further action; BPS will not retry this charge.</p><?php endif?>
<?php else: $cardIssue=null;try{billingCardEligible($i);}catch(DomainException $err){$cardIssue=$err->getMessage();}?>
<?php if(!$cardIssue):billingForm('card_charge',$iid)?><label><input type="checkbox" name="approve" value="yes" required> Approve a one-time sandbox charge of <?=billingMoney((int)$i['amount_cents'])?> against the authorized subscription card</label><button>Approve &amp; charge test card</button></form><?php else:?><p><?=e($cardIssue)?></p><?php endif?>
<?php endif?>
<?php endif?>
<?php if($isTest&&(($testStripe&&$testStripe['paid_at']&&!$testStripe['issue'])||($card&&$card['status']==='succeeded'))):billingForm('test_receipt',$iid)?><label><input required type="checkbox" name="approve" value="yes"> Send test payment confirmation only to the configured test recipient</label><button>Send test payment confirmation</button></form><?php endif?>
<?php if($mailConfig&&billingNoticeLive($mailConfig,$stripeConfig)&&$i['status']==='sent'):billingForm('resend',$iid)?><input type="hidden" name="request" value="<?=e(bin2hex(random_bytes(32)))?>"><label><input required type="checkbox" name="approve" value="yes"> I reviewed the recipient, invoice and prior delivery status</label><button>Resend invoice</button></form><?php endif?>
<h3>Email preview</h3><?php $preview=$i;if($isTest&&$testStripe&&$testStripe['link_url'])$preview['payment_url']=$testStripe['link_url'];[$subject,$body]=billingMessage($preview);?><p><strong>Subject:</strong> <?=e($subject)?></p><pre class="billing-preview"><?=e($body)?></pre>
<?php if($i['status']==='draft'&&$mailConfig&&billingUrl($preview['payment_url'])):billingForm('send',$iid)?><label><input required type="checkbox" name="approve" value="yes"> I verified recipient, payment link, amount and invoice details.</label><button><?=$isTest?'Send test email':'Approve &amp; send invoice'?></button></form><?php endif?>
<?php if($liveStripe&&in_array($i['status'],['draft','sent','uncertain'],true)):?><p>Stripe-managed invoice: successful payments update BPS automatically. Manual payment or void will first deactivate the Stripe link and verify that no Checkout Sessions are payable or completed.</p><?php endif?>
<?php if(in_array($i['status'],['draft','sent','uncertain'],true)):?><details id="invoice-review"><summary>Record payment or void invoice</summary><?php billingForm('paid',$iid)?><label>Payment reference<input required name="reference" maxlength="160" placeholder="Stripe payment ID or other payment reference"></label><label><input required type="checkbox" name="approve" value="yes"> Full payment received</label><button>Mark paid</button></form><hr><?php billingForm('void',$iid)?><label><input required type="checkbox" name="approve" value="yes"> Void this unpaid invoice; retain its history</label><button class="quiet">Void invoice</button></form></details><?php endif?>
<?php if($i['status']==='sending'):?><div id="invoice-review"><?php billingForm('review',$iid)?><label><input required type="checkbox" name="approve" value="yes"> I checked the mail transport; mark for manual review (after 15 minutes)</label><button class="quiet">Mark uncertain</button></form></div><?php endif?>
<?php if($i['status']==='paid'):?><p>Payment recorded <?=e($i['paid_at'])?> UTC · <?=e($i['payment_reference'])?></p>
<?php if(!billingIsAdhoc($i)): $renewal=query('SELECT * FROM bps_billing_renewals WHERE invoice=?',$iid)->fetch();?>
<?php if($renewal):?><p>License renewal approved through <?=e($renewal['new_expiry'])?>.</p>
<?php else: $renewShop=query('SELECT s.*,p.package_name,p.cycle FROM pilot_shops s LEFT JOIN pilot_plans p ON p.shop=s.id WHERE s.id=?',$i['shop'])->fetch();?>
<?php if($renewShop&&!query('SELECT shop FROM pilot_archive WHERE shop=?',$i['shop'])->fetchColumn()):?>
<?php try{$newExpiry=billingRenewalExpiry($i,$renewShop,$today);?><?php billingForm('approve_renewal',$iid)?><label><input required type="checkbox" name="approve" value="yes"> Extend the license from <?=e($renewShop['expires'])?> through <?=e($newExpiry)?> based on this paid subscription</label><button>Approve license renewal</button></form><?php }catch(DomainException $err){?><p><?=e($err->getMessage())?></p><?php }?><?php endif?>
<?php endif?><?php endif?><?php endif?>
<?php endif /* not hidden */?>
<details><summary>Notice delivery history</summary><?php foreach(query('SELECT kind,status,attempted_at FROM bps_billing_notices WHERE invoice=? ORDER BY id DESC',$iid)->fetchAll() as $n):?><p><?=e($n['kind'])?> · <?=e($n['status'])?> · <?=e($n['attempted_at'])?> UTC</p><?php endforeach?></details>
<details><summary>Invoice activity</summary><?php foreach(query('SELECT event,occurred FROM bps_billing_events WHERE invoice=? ORDER BY id DESC',$iid)->fetchAll() as $event):?><p><?=e($event['occurred'])?> UTC · <?=e(str_replace('_',' ',$event['event']))?></p><?php endforeach?></details>
</section><?php endif?>
<section id="upgrade-requests"><h2>Package upgrade requests</h2>
<?php $requests=query("SELECT r.*,s.name FROM bps_billing_upgrade_requests r LEFT JOIN pilot_shops s ON s.id=r.shop WHERE r.status='pending' ORDER BY r.created_at LIMIT 100")->fetchAll();?>
<?php if(!$requests):?><p>No pending package upgrades.</p><?php endif?>
<?php foreach($requests as $r):?><details><summary><?=e($r['name']??('Shop #'.$r['shop']))?> · <?=e(ucfirst($r['from_package']))?> → <?=e(ucfirst($r['requested_package']))?> / <?=e($r['requested_cycle'])?> </summary><p>Requested by <?=e($r['requested_by'])?> on <?=e($r['created_at'])?> UTC. Review pricing, change the shop license if agreed, and prepare any invoice separately.</p>
<?php billingForm('review_upgrade',(int)$r['id'])?><label>Outcome<select name="result"><option value="handled">Handled separately</option><option value="declined">Declined</option></select></label><label><input required type="checkbox" name="approve" value="yes"> Confirm review; this does not change the package or charge the shop</label><button class="quiet">Save review</button></form></details><?php endforeach?></section>
<section><h2>Automatic billing notices</h2>
<?php if($mailConfig&&billingNoticeLive($mailConfig,$stripeConfig)&&billingAutomationSince($mailConfig,$today)):?><p>Enabled in private configuration since <?=e(billingAutomationSince($mailConfig,$today))?>. Requires the scheduled billing-notices job on AOD. One payment confirmation per paid invoice and one reminder after seven days overdue. Uncertain emails are never retried automatically.</p><?php else:?><p>Disabled or in test mode. No automatic customer emails. After successful live testing, configure the private notice settings and schedule the AOD job.</p><?php endif?></section>
<section id="adhoc"><h2>New ad hoc invoice</h2><p>Bill a shop for a one-time enhancement, setup, training or other agreed charge. Review the draft before sending.</p>
<?php billingForm('adhoc')?><input type="hidden" name="request" value="<?=e(bin2hex(random_bytes(32)))?>">
<label>Pro shop<select name="shop_id" required><option value="">Select a shop</option><?php foreach($profiles as $s):?><option value="<?=(int)$s['id']?>"><?=e($s['name'])?></option><?php endforeach?></select></label>
<label>Description<input name="description" required maxlength="200" placeholder="Custom development — requested enhancement"></label>
<label>Amount (USD)<input name="amount" type="number" required min="0.50" max="999999.99" step="0.01" placeholder="150.00"></label>
<label>Due date<input name="due_date" type="date" required min="<?=e($today)?>" value="<?=e(billingDate($today)->modify('+30 days')->format('Y-m-d'))?>"></label>
<label>Invoice recipient (optional)<input name="email" type="email" maxlength="254" placeholder="Uses saved billing email if blank"></label><button>Create draft invoice</button></form></section>
<section id="schedules"><header><h2>Subscription billing schedules</h2><?php billingForm('generate_all')?><button>Generate due drafts</button></form></header><p>Each run creates at most one due period per shop (up to 100 shops). It never sends mail. Standard rates come from the license; custom/manual subscriptions require a custom amount and cycle. Saving a schedule does not create or send an invoice.</p>
<?php foreach($profiles as $s):$id=(int)$s['id'];$due=$s['enabled']&&$s['next_date']<=$today;$customEligible=billingCustomEligible($s);?>
<details <?= (int)($_GET['schedule']??0)===$id?'open':''?>><summary><?=e($s['name'])?> · <?=e(ucfirst($s['package_name']??'custom'))?> / <?=e($s['cycle']??'manual')?> · <?=!$s['enabled']?'Not scheduled':($due?'Due: ':'Next: ').e($s['next_date'])?><?php if($customEligible&&$s['custom_amount']!==null):?> · <?=billingMoney((int)$s['custom_amount'])?> / <?=e($s['custom_cycle'])?><?php endif?></summary>
<?php billingForm('profile',$id)?><label>Billing email<input required type="email" name="email" maxlength="254" value="<?=e($s['email']??'')?>"></label><label>Next service period starts<input required type="date" name="next_date" value="<?=e($s['next_date']??$today)?>"></label><label>Payment terms (days)<input type="number" name="terms" required min="0" max="90" value="<?=e($s['terms_days']??0)?>"></label><?php if($customEligible):?><label>Custom billing cycle<select name="custom_cycle"><option value="monthly" <?=$s['custom_cycle']!=='annual'?'selected':''?>>Monthly</option><option value="annual" <?=$s['custom_cycle']==='annual'?'selected':''?>>Yearly</option></select></label><label>Custom amount (USD)<input type="number" name="custom_amount" min="0.50" max="999999.99" step="0.01" value="<?=e($s['custom_amount']!==null?number_format((int)$s['custom_amount']/100,2,'.',''):'')?>" placeholder="e.g. 35.00"></label><?php endif?><label><input type="checkbox" name="enabled" <?=$s['enabled']?'checked':''?>> Include in due billing</label><button>Save schedule</button></form>
<p>Customer portal: <?=!empty($s['portal_enabled'])&&strtolower((string)$s['portal_email'])===strtolower((string)$s['email'])?'Enabled for '.e($s['portal_email']):'Disabled'?> · <a href="shop-billing.php" target="_blank" rel="noopener noreferrer">Open customer portal</a></p>
<?php billingForm('portal_access',$id)?><label>Portal access<select name="portal_enabled"><option value="no" <?=empty($s['portal_enabled'])?'selected':''?>>Disabled</option><option value="yes" <?=!empty($s['portal_enabled'])?'selected':''?>>Allow saved billing email</option></select></label><label><input required type="checkbox" name="approve" value="yes"> Confirm this access setting</label><button class="quiet">Save portal access</button></form>
<?php if($due):billingForm('generate',$id)?><button class="quiet">Generate next invoice</button></form><?php endif?></details><?php endforeach?>
</section>
<section id="ledger"><header><h2>Invoice ledger</h2><form method="get" action="./"><input type="hidden" name="billing" value="1"><label>View<select name="view"><?php foreach($views as $key=>$label):?><option value="<?=e($key)?>" <?=$key===$view?'selected':''?>><?=e($label)?></option><?php endforeach?></select></label><label>Status<select name="status"><?php foreach($allowed as $opt):?><option value="<?=e($opt)?>" <?=$opt===$status?'selected':''?>><?=e(ucfirst($opt))?></option><?php endforeach?></select></label><button class="quiet">Filter</button></form></header>
<p><a href="./?billing=1&amp;view=current#ledger">Current invoices</a> · <a href="./?billing=1&amp;view=archived#ledger">Archived invoices</a> · <a href="./?billing=1&amp;view=deleted#ledger">Trash</a></p>
<div class="billing-table"><table><thead><tr><th>Invoice</th><th>Shop</th><th>Period / charge</th><th>Due</th><th>Total</th><th>Status</th><th>Actions</th></tr></thead><tbody>
<?php foreach($invoices as $i):?><tr><td><a href="./?billing=1&amp;invoice=<?=(int)$i['id']?>#invoice"><?=e(billingNumber($i))?></a></td><td><?=e($i['shop_name'])?></td><td><?php if(billingIsAdhoc($i)):?>One-time · <?=e($i['description'])?><?php else:?><?=e($i['period_start'])?> – <?=e($i['period_end'])?><?php endif?></td><td><?=e($i['due_date'])?></td><td><?=billingMoney((int)$i['amount_cents'])?></td><td><?=e($i['hidden_kind']==='deleted'?'Deleted draft':($i['status']==='sent'&&$i['due_date']<$today?'Overdue':ucfirst($i['status'])))?><?php if($i['test_issue']):?> <small>Test payment review</small><?php elseif($i['test_paid_at']||$i['card_test_status']==='succeeded'):?> <small>Test payment confirmed</small><?php elseif($i['card_test_status']):?> <small>Test card: <?=e($i['card_test_status'])?></small><?php endif?></td><td><?php $action=$i['hidden_kind']?'Restore':(billingCanDeleteDraft($i,$i['live_invoice']?['invoice'=>$i['live_invoice']]:null)?'Delete draft':(in_array($i['status'],['sent','paid','void'],true)?'Archive':'Review'));?><a href="./?billing=1&amp;invoice=<?=(int)$i['id']?>#invoice-actions"><?=e($action)?></a></td></tr><?php endforeach?>
<?php if(!$invoices):?><tr><td colspan="7">No invoices match this filter.</td></tr><?php endif?>
</tbody></table></div>
<p><?= $total ?> invoice(s) · Page <?= $page ?> of <?=max(1,(int)ceil($total/50))?> <?php if($page>1):?><a href="./?billing=1&amp;status=<?=e($status)?>&amp;view=<?=e($view)?>&amp;page=<?=$page-1?>#ledger">Previous</a> <?php endif?><?php if($page*50<$total):?><a href="./?billing=1&amp;status=<?=e($status)?>&amp;view=<?=e($view)?>&amp;page=<?=$page+1?>#ledger">Next</a><?php endif?></p>
</section></main></body></html>
