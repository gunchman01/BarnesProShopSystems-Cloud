<?php
declare(strict_types=1);
// Deliberately sandbox-only. No background jobs and no live card charges.
function billingCardEnabled(?array $config): bool {
    return ($config['enabled']??false)===true&&($config['mode']??null)==='test'&&
        ($config['saved_cards_enabled']??false)===true&&stripeBillingCredentials($config,'test')!==null;
}
function billingCardReady(): bool {
    try{query('SELECT id FROM bps_billing_card_mandates LIMIT 1');query('SELECT invoice FROM bps_billing_card_charges LIMIT 1');return true;}
    catch(PDOException $err){return false;}
}
function billingCardRequire(?array $config): array {
    if(!billingCardEnabled($config)||!billingCardReady())throw new DomainException('Saved-card sandbox is disabled or not installed.');
    return stripeBillingCredentials($config,'test');
}
function billingCardPackages(): array {
    return ['custom'=>['Custom',[],'',''],'core'=>['Core',[0,0,0],'24.99','249.99'],'professional'=>['Professional',[1,1,0],'44.99','449.99'],'complete'=>['Complete',[1,1,1],'59.99','599.99']];
}
function billingCardTerms(int $shop,string $email,bool $lock=false): array {
    $suffix=$lock?' FOR UPDATE':'';
    $s=query('SELECT s.enabled,p.package_name,p.cycle,p.founder_number,p.founder_end FROM pilot_shops s LEFT JOIN pilot_plans p ON p.shop=s.id WHERE s.id=?'.$suffix,$shop)->fetch();
    $p=query('SELECT * FROM bps_billing_profiles WHERE shop=?'.$suffix,$shop)->fetch();
    $g=query('SELECT * FROM bps_billing_portal_access WHERE shop=?'.$suffix,$shop)->fetch();
    $email=strtolower(trim($email));
    if(!$s||!$s['enabled']||!$p||!$p['enabled']||!$g||!$g['enabled']||!billingEmail($email)||
        strtolower($p['email'])!==$email||$g['email']!==$email||query('SELECT shop FROM pilot_archive WHERE shop=?',$shop)->fetchColumn())
        throw new DomainException('An enabled shop, billing schedule and approved billing email are required.');
    $custom=query('SELECT * FROM bps_billing_custom_rates WHERE shop=?'.$suffix,$shop)->fetch();
    [$cycle,$amount]=billingScheduleTerms($s,billingCardPackages(),$p['next_date'],(int)$p['anchor_day'],$custom?:null);
    if(!in_array($cycle,['monthly','annual'],true))throw new DomainException('Saved cards support monthly and annual terms only.');
    return ['shop'=>$shop,'email'=>$email,'package_name'=>$s['package_name']??'custom','cycle'=>$cycle,'amount_cents'=>$amount];
}
function billingCardMatches(array $a,array $b): bool {
    foreach(['shop','email','package_name','cycle','amount_cents'] as $f)
        if((string)($a[$f]??'')!==(string)($b[$f]??''))return false;
    return true;
}
function billingCardMandate(int $shop,bool $lock=false): ?array {
    return query('SELECT * FROM bps_billing_card_mandates WHERE active_shop=?'.($lock?' FOR UPDATE':''),$shop)->fetch()?:null;
}
function billingCardChargeRow(int $id,bool $lock=false): ?array {
    if(!billingCardReady())return null;
    return query('SELECT * FROM bps_billing_card_charges WHERE invoice=?'.($lock?' FOR UPDATE':''),$id)->fetch()?:null;
}
function billingCardBlocking(int $id,string $mode): bool {
    return $mode==='test'&&($r=billingCardChargeRow($id,true))&&$r['status']!=='canceled';
}
function billingCardMeta(array $m): array {
    return ['bps_card_nonce'=>$m['nonce'],'bps_shop'=>(string)$m['shop']];
}
function billingCardMetaMatches(array $v,array $meta): bool {
    foreach($meta as $k=>$x)if(($v['metadata'][$k]??null)!==$x)return false;
    return true;
}
function billingCardStart(array $quote,?array $config,callable $api): string {
    global $db;
    $creds=billingCardRequire($config);$shop=(int)$quote['shop'];
    $db->beginTransaction();
    $terms=billingCardTerms($shop,$quote['email'],true);
    if(!billingCardMatches($quote,$terms))throw new DomainException('Billing terms changed. Review the new amount before authorizing.');
    $m=billingCardMandate($shop,true);
    if($m&&!billingCardMatches($m,$terms)){
        query("UPDATE bps_billing_card_mandates SET status='revoked',revoked_at=UTC_TIMESTAMP() WHERE id=?",$m['id']);$m=null;
    }
    if($m&&$m['status']==='active')throw new DomainException('An authorization already exists. Revoke it before replacing the card.');
    if($m&&strtotime($m['created_at'].' UTC')<time()-20*3600){
        query("UPDATE bps_billing_card_mandates SET status='revoked',revoked_at=UTC_TIMESTAMP() WHERE id=?",$m['id']);$m=null;
    }
    if(!$m){
        query('INSERT INTO bps_billing_card_mandates(shop,email,package_name,cycle,amount_cents,nonce,created_at) VALUES(?,?,?,?,?,?,UTC_TIMESTAMP())',$shop,$terms['email'],$terms['package_name'],$terms['cycle'],$terms['amount_cents'],bin2hex(random_bytes(32)));
    }
    $db->commit(); // durable setup reservation, reusable Stripe idempotency keys
    $db->beginTransaction();
    $terms=billingCardTerms($shop,$quote['email'],true);$m=billingCardMandate($shop,true);
    if(!$m||$m['status']!=='pending'||!billingCardMatches($m,$terms)||!billingCardMatches($quote,$terms))throw new DomainException('Authorization changed. Reopen the portal.');
    $meta=billingCardMeta($m);$nonce=$m['nonce'];$customer=$m['customer_id'];
    if(!$customer){
        $v=$api($creds,'POST','customers',['email'=>$m['email'],'metadata'=>$meta],'bps-card-customer-'.$nonce);
        if(!stripeId($v['id']??null,'cus_')||($v['livemode']??null)!==false||!billingCardMetaMatches($v,$meta))throw new DomainException('Stripe customer verification failed.');
        $customer=$v['id'];
    }
    $v=$m['session_id']?$api($creds,'GET','checkout/sessions/'.$m['session_id'],[]):
        $api($creds,'POST','checkout/sessions',['mode'=>'setup','currency'=>'usd','allowed_payment_method_types'=>['card'],'customer'=>$customer,'metadata'=>$meta,'setup_intent_data'=>['metadata'=>$meta],'success_url'=>'https://admin.barnesproshopsystems.com/shop-billing.php?card_setup={CHECKOUT_SESSION_ID}','cancel_url'=>'https://admin.barnesproshopsystems.com/shop-billing.php'],'bps-card-setup-'.$nonce);
    if(!stripeId($v['id']??null,'cs_test_',180)||($v['livemode']??null)!==false||($v['mode']??null)!=='setup'||($v['customer']??null)!==$customer||!billingCardMetaMatches($v,$meta)||($m['session_id']&&$m['session_id']!==$v['id']))throw new DomainException('Stripe setup verification failed.');
    $url=$v['url']??'';
    if(($v['status']??null)!=='open'||!is_string($url)||!billingUrl($url)||parse_url($url,PHP_URL_HOST)!=='checkout.stripe.com')throw new DomainException('Setup session is no longer open. Refresh authorization status or revoke and start again.');
    query('UPDATE bps_billing_card_mandates SET customer_id=?,session_id=? WHERE id=?',$customer,$v['id'],$m['id']);
    $db->commit();return $url;
}
function billingCardActivate(string $session,?array $config,callable $api,?string $email=null): bool {
    global $db;
    $creds=billingCardRequire($config);
    if(!stripeId($session,'cs_test_',180))return false;
    $m=query('SELECT * FROM bps_billing_card_mandates WHERE session_id=?',$session)->fetch();
    if(!$m||($email!==null&&$m['email']!==strtolower($email)))return false;
    $db->beginTransaction();
    $terms=billingCardTerms((int)$m['shop'],$m['email'],true);$current=billingCardMandate((int)$m['shop'],true);
    if(!$current||$current['id']!==$m['id']||!billingCardMatches($current,$terms)){$db->commit();return false;}
    if($current['status']==='active'){$db->commit();return true;}
    $v=$api($creds,'GET','checkout/sessions/'.$session,[]);
    $meta=billingCardMeta($current);
    if(($v['id']??null)!==$session||($v['livemode']??null)!==false||($v['mode']??null)!=='setup'||($v['status']??null)!=='complete'||($v['customer']??null)!==$current['customer_id']||!billingCardMetaMatches($v,$meta)||!stripeId($v['setup_intent']??null,'seti_')){$db->commit();return false;}
    $s=$api($creds,'GET','setup_intents/'.$v['setup_intent'],[]);
    if(($s['id']??null)!==$v['setup_intent']||($s['livemode']??null)!==false||($s['customer']??null)!==$current['customer_id']||($s['status']??null)!=='succeeded'||($s['usage']??null)!=='off_session'||!billingCardMetaMatches($s,$meta)||!stripeId($s['payment_method']??null,'pm_'))throw new DomainException('Stripe card verification failed.');
    $pm=$api($creds,'GET','payment_methods/'.$s['payment_method'],[]);
    if(($pm['id']??null)!==$s['payment_method']||($pm['livemode']??null)!==false||($pm['customer']??null)!==$current['customer_id']||($pm['type']??null)!=='card')throw new DomainException('Stripe payment method verification failed.');
    query("UPDATE bps_billing_card_mandates SET status='active',payment_method=?,setup_intent=?,activated_at=UTC_TIMESTAMP() WHERE id=?",$s['payment_method'],$s['id'],$current['id']);
    $db->commit();return true;
}
function billingCardRevoke(int $shop,string $email): void {
    global $db;
    $db->beginTransaction();
    if(!query('SELECT id FROM pilot_shops WHERE id=? FOR UPDATE',$shop)->fetchColumn()||
       !query('SELECT shop FROM bps_billing_portal_access WHERE shop=? AND enabled=1 AND email=? FOR UPDATE',$shop,strtolower($email))->fetchColumn())throw new DomainException('Shop unavailable.');
    $m=billingCardMandate($shop,true);
    if($m&&$m['email']===strtolower($email))query("UPDATE bps_billing_card_mandates SET status='revoked',revoked_at=UTC_TIMESTAMP() WHERE id=?",$m['id']);
    $db->commit();
}
// Caller locks shop/profile and invoice; exact current terms AND invoice snapshot must match.
function billingCardEligible(array $i,bool $lock=false): array {
    $terms=billingCardTerms((int)$i['shop'],$i['email'],$lock);
    $m=billingCardMandate((int)$i['shop'],$lock);
    if(!$m||$m['status']!=='active'||!billingCardMatches($m,$terms)||!billingCardMatches($terms,array_replace($i,['email'=>strtolower($i['email'])]))||
        !stripeId($m['customer_id'],'cus_')||!stripeId($m['payment_method'],'pm_'))
        throw new DomainException('Current subscription terms do not match the saved-card authorization. Ask the shop to authorize again.');
    if(billingIsAdhoc($i)||$i['status']!=='draft'||$i['due_date']>gmdate('Y-m-d')||$i['payment_url']!==''||
        stripeBillingRow((int)$i['id'],'test',$lock)||stripeBillingRow((int)$i['id'],'live',$lock)||
        query('SELECT invoice FROM bps_billing_hidden WHERE invoice=?',(int)$i['id'])->fetchColumn())
        throw new DomainException('Only visible, due subscription drafts without any payment link are eligible.');
    return $m;
}
function billingCardIntentMatches(array $v,array $r,array $m): bool {
    return stripeId($v['id']??null,'pi_')&&(!$r['intent_id']||$r['intent_id']===$v['id'])&&
        ($v['livemode']??null)===false&&($v['currency']??null)==='usd'&&($v['amount']??null)===(int)$r['amount_cents']&&
        ($v['customer']??null)===$m['customer_id']&&
        (($v['payment_method']??null)===$m['payment_method']||(($v['payment_method']??null)===null&&($v['status']??null)==='requires_payment_method'))&&
        billingCardMetaMatches($v,['bps_card_nonce'=>$r['nonce'],'bps_invoice'=>(string)$r['invoice']]);
}
function billingCardCharge(int $id,?array $config,callable $api): void {
    global $db;
    $creds=billingCardRequire($config);
    $shop=(int)query('SELECT shop FROM bps_billing_invoices WHERE id=?',$id)->fetchColumn();
    $db->beginTransaction();
    query('SELECT id FROM pilot_shops WHERE id=? FOR UPDATE',$shop);
    $i=query('SELECT * FROM bps_billing_invoices WHERE id=? FOR UPDATE',$id)->fetch();
    if(!$i)throw new DomainException('Invoice unavailable.');
    $m=billingCardEligible($i,true);
    if(billingCardChargeRow($id,true))throw new DomainException('A saved-card attempt already exists. Check its Stripe status; do not charge again.');
    $nonce=bin2hex(random_bytes(32));
    query('INSERT INTO bps_billing_card_charges(invoice,mandate,nonce,amount_cents,created_at,updated_at) VALUES(?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())',$id,$m['id'],$nonce,$i['amount_cents']);
    billingEvent($id,'stripe_test_card_approved');
    $db->commit();
    // Create an UNCONFIRMED intent first; persistence precedes the only confirm call.
    $r=billingCardChargeRow($id);
    $v=$api($creds,'POST','payment_intents',['amount'=>(int)$r['amount_cents'],'currency'=>'usd','customer'=>$m['customer_id'],'payment_method'=>$m['payment_method'],'payment_method_types'=>['card'],'metadata'=>['bps_card_nonce'=>$nonce,'bps_invoice'=>(string)$id],'description'=>billingNumber($i)],'bps-card-intent-'.$nonce);
    if(!billingCardIntentMatches($v,$r,$m)||($v['status']??null)!=='requires_confirmation')throw new DomainException('Could not verify the unconfirmed Stripe intent. Review Stripe before further action.');
    query("UPDATE bps_billing_card_charges SET intent_id=?,status='ready',updated_at=UTC_TIMESTAMP() WHERE invoice=?",$v['id'],$id);
    // Mark submitted durably; a failed/ambiguous response never triggers a second charge.
    query("UPDATE bps_billing_card_charges SET status='submitted',updated_at=UTC_TIMESTAMP() WHERE invoice=? AND status='ready'",$id);
    $db->beginTransaction();
    query('SELECT id FROM pilot_shops WHERE id=? FOR UPDATE',$shop);
    $i=query('SELECT * FROM bps_billing_invoices WHERE id=? FOR UPDATE',$id)->fetch();
    $current=billingCardEligible($i,true);$r=billingCardChargeRow($id,true);
    if($current['id']!==$m['id']||$r['status']!=='submitted')throw new DomainException('Authorization changed. No charge submitted; check Stripe status.');
    try{$api($creds,'POST','payment_intents/'.$r['intent_id'].'/confirm',['off_session'=>'true'],'bps-card-confirm-'.$nonce);}
    catch(Throwable $err){error_log('BPS sandbox card confirmation requires Stripe status check.');}
    $db->commit();
    billingCardCheck($id,$config,$api);
}
function billingCardCheck(int $id,?array $config,callable $api,bool $cancel=false): string {
    global $db;
    $creds=billingCardRequire($config);
    $db->beginTransaction();
    query('SELECT id FROM bps_billing_invoices WHERE id=? FOR UPDATE',$id);
    $r=billingCardChargeRow($id,true);
    if(!$r||!stripeId($r['intent_id'],'pi_'))throw new DomainException('No recorded Stripe intent. Review the sandbox Dashboard before further payment actions.');
    $m=query('SELECT * FROM bps_billing_card_mandates WHERE id=?',$r['mandate'])->fetch();
    $v=$api($creds,'GET','payment_intents/'.$r['intent_id'],[]);
    if(!$m||!billingCardIntentMatches($v,$r,$m))throw new DomainException('Stripe intent verification failed.');
    if($cancel&&!in_array($v['status']??null,['succeeded','processing','canceled'],true)){
        $v=$api($creds,'POST','payment_intents/'.$r['intent_id'].'/cancel',[],'bps-card-cancel-'.$r['nonce']);
        if(!billingCardIntentMatches($v,$r,$m)||($v['status']??null)!=='canceled')throw new DomainException('Stripe cancellation not confirmed.');
    }
    $status=match($v['status']??''){
        'succeeded'=>($v['amount_received']??null)===(int)$r['amount_cents']?'succeeded':'review',
        'processing'=>'processing','canceled'=>'canceled',default=>'review'
    };
    if($r['status']==='succeeded'&&$status!=='succeeded')throw new DomainException('Stripe returned a conflicting payment status.');
    if($r['status']!==$status){
        query("UPDATE bps_billing_card_charges SET status=?,updated_at=UTC_TIMESTAMP(),paid_at=IF(?='succeeded',UTC_TIMESTAMP(),paid_at) WHERE invoice=?",$status,$status,$id);
        billingEvent($id,'stripe_test_card_'.$status);
    }
    $db->commit();return $status;
}
