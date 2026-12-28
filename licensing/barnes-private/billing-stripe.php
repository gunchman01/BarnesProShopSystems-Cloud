<?php
declare(strict_types=1);
require_once __DIR__ . "/billing-card.php";

// Report only safe diagnostic labels, never values, paths other than the expected filename,
 // or PHP exception details. Suppress accidental output from a malformed private config.
function stripeBillingConfigStatus(?string $file=null): array {
    $file??=__DIR__.'/billing-stripe-config.php';
    clearstatcache(true,$file);
    if(!is_file($file))return [null,'The private billing-stripe-config.php file was not found or is inaccessible. Confirm the exact filename and directory.'];
    if(!is_readable($file))return [null,'The private Stripe configuration file cannot be read. Check AOD file permissions.'];
    $base=ob_get_level();ob_start();
    try{$c=require $file;$output=ob_get_contents();}
    catch(Throwable $e){return [null,'The Stripe configuration contains a PHP error. Check the opening PHP tag, brackets, commas and quotes.'];}
    finally{while(ob_get_level()>$base)ob_end_clean();}
    if($output!==''||!is_array($c))return [null,'The Stripe configuration must start with <?php and return an array without other output.'];
    if(($c['enabled']??null)!==true)return [null,'Set enabled to the Boolean true (without quotation marks) in the private Stripe configuration.'];
    if(!in_array($c['mode']??null,['test','live'],true))return [null,'Set mode to test or live in the private Stripe configuration.'];
    return [$c,null];
}
function stripeBillingConfig(): ?array {
    return stripeBillingConfigStatus()[0];
}
function stripeBillingCredentialIssue(?array $c,string $mode): ?string {
    if(!in_array($mode,['test','live'],true))return 'Invalid Stripe mode.';
    $v=$c[$mode]??null;
    if(!is_array($v))return 'Missing the '.$mode.' credentials section in the private Stripe configuration.';
    $key=$v['secret_key']??null;$secret=$v['webhook_secret']??null;
    if(!is_string($key)||$key==='')return 'The '.$mode.' secret_key is missing. Enter the Stripe secret or restricted API key.';
    if(!preg_match('/^(sk|rk)_'.$mode.'_[A-Za-z0-9_-]+$/D',$key))return 'The '.$mode.' secret_key must begin with sk_'.$mode.'_ or rk_'.$mode.'_. Use the secret key, not the publishable pk_ key, and remove surrounding spaces or line breaks.';
    if(!is_string($secret)||$secret==='')return 'The '.$mode.' webhook_secret is missing. Enter the destination signing secret.';
    if(!preg_match('/^whsec_[A-Za-z0-9_-]+$/D',$secret))return 'The '.$mode.' webhook_secret must begin with whsec_. Copy the signing secret from the webhook destination, without surrounding spaces or line breaks.';
    return null;
}
function stripeBillingCredentials(?array $c,string $mode): ?array {
    return stripeBillingCredentialIssue($c,$mode)===null?$c[$mode]:null;
}
function stripeBillingReady(): bool {
    try{query('SELECT invoice FROM bps_billing_stripe LIMIT 1');query('SELECT event_id FROM bps_billing_stripe_events LIMIT 1');return true;}
    catch(PDOException $e){return false;}
}
function stripeBillingRow(int $id,string $mode,bool $lock=false): ?array {
    $row=query('SELECT * FROM bps_billing_stripe WHERE invoice=? AND mode=?'.($lock?' FOR UPDATE':''),$id,$mode)->fetch();
    return $row?:null;
}
function stripeId($v,string $prefix,int $max=100): bool {
    return is_string($v)&&strlen($v)<=$max&&preg_match('/^'.preg_quote($prefix,'/').'[A-Za-z0-9_]+$/D',$v);
}
function stripeLinkUrl($v): bool {
    return is_string($v)&&billingUrl($v)&&parse_url($v,PHP_URL_HOST)==='buy.stripe.com';
}
function stripeBillingApi(array $creds,string $method,string $path,array $params=[],?string $key=null): array {
    if(!extension_loaded('curl'))throw new DomainException('Stripe requires PHP cURL on the server.');
    $ch=curl_init('https://api.stripe.com/v1/'.$path.($method==='GET'&&$params?'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986):''));
    $headers=['Stripe-Version: 2026-12-16.endive','Accept: application/json'];
    if($key)$headers[]='Idempotency-Key: '.$key;
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_USERPWD=>$creds['secret_key'].':',CURLOPT_HTTPAUTH=>CURLAUTH_BASIC,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
    if($method==='POST')curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($params,'','&',PHP_QUERY_RFC3986)]);
    $body=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
    if(!is_string($body)||$status<200||$status>=300){
        // Do not log Stripe error bodies, URLs, credentials or customer information.
        error_log('BPS Stripe request failed; HTTP status '.(int)$status);
        throw new DomainException('Stripe request did not complete. Retry the same invoice; check your Stripe configuration and Dashboard if it persists.');
    }
    $data=json_decode($body,true,32,JSON_THROW_ON_ERROR);
    if(!is_array($data))throw new RuntimeException('Stripe response invalid.');
    return $data;
}
function stripeBillingPriceParams(array $i,string $nonce): array {
    return ['currency'=>'usd','unit_amount'=>(int)$i['amount_cents'],'product_data'=>['name'=>billingNumber($i).' — '.(billingIsAdhoc($i)?$i['description']:ucfirst($i['package_name']).' subscription'),'metadata'=>['bps_invoice'=>(string)$i['id'],'bps_nonce'=>$nonce]],'metadata'=>['bps_invoice'=>(string)$i['id'],'bps_nonce'=>$nonce]];
}
function stripeBillingLinkParams(array $i,string $nonce,string $price): array {
    $meta=['bps_invoice'=>(string)$i['id'],'bps_nonce'=>$nonce];
    return ['line_items'=>[['price'=>$price,'quantity'=>1]],'payment_method_types'=>['card'],'restrictions'=>['completed_sessions'=>['limit'=>1]],'allow_promotion_codes'=>'false','automatic_tax'=>['enabled'=>'false'],'metadata'=>$meta,'payment_intent_data'=>['metadata'=>$meta],'after_completion'=>['type'=>'hosted_confirmation','hosted_confirmation'=>['custom_message'=>'Thank you for your BPS payment.']]];
}
// Reservation is committed before any network call. Reuse the same keys across failures.
// The invoice and reservation are locked while requests are in flight.
function stripeBillingCreate(int $id,string $mode,array $creds,callable $api): array {
    global $db;
    $db->beginTransaction();
    $i=query('SELECT * FROM bps_billing_invoices WHERE id=? FOR UPDATE',$id)->fetch();
    if(!$i||$i['status']!=='draft')throw new DomainException('Create Stripe links for draft invoices only.');
    if(billingCardBlocking($id,$mode))throw new DomainException('A sandbox saved-card attempt exists. Check or cancel it before creating a test link.');
    $r=stripeBillingRow($id,$mode,true);
    if($r&&$r['link_id']){
        $db->commit();return $r;
    }
    if($mode==='live'&&$i['payment_url']!=='')throw new DomainException('Clear the manually entered link before creating a Stripe link.');
    if(!$r){
        query('INSERT INTO bps_billing_stripe(invoice,mode,nonce,reserved_at) VALUES(?,?,?,UTC_TIMESTAMP())',$id,$mode,bin2hex(random_bytes(32)));
    }
    $db->commit();

    $db->beginTransaction();
    $i=query('SELECT * FROM bps_billing_invoices WHERE id=? FOR UPDATE',$id)->fetch();
    if(billingCardBlocking($id,$mode))throw new DomainException('A sandbox saved-card attempt exists. Check or cancel it before creating a test link.');
    $r=stripeBillingRow($id,$mode,true);
    if(!$i||$i['status']!=='draft'||!$r)throw new DomainException('Invoice changed; reopen it.');
    if($r['link_id']){$db->commit();return $r;}
    if($mode==='live'&&$i['payment_url']!=='')throw new DomainException('Clear the manually entered link before creating a Stripe link.');
    if(strtotime($r['reserved_at'].' UTC')<time()-20*3600)throw new DomainException('Stripe reservation is older than 20 hours. Review Stripe in the Dashboard before retrying; BPS will not risk creating a second link.');
    $nonce=$r['nonce'];$live=$mode==='live';
    $price=$api($creds,'POST','prices',stripeBillingPriceParams($i,$nonce),'bps-price-'.$nonce);
    if(!stripeId($price['id']??null,'price_')||($price['livemode']??null)!==$live||($price['currency']??null)!=='usd'||($price['unit_amount']??null)!==(int)$i['amount_cents']||($price['type']??null)!=='one_time')throw new DomainException('Stripe returned an unexpected price. Link not saved.');
    $link=$api($creds,'POST','payment_links',stripeBillingLinkParams($i,$nonce,$price['id']),'bps-link-'.$nonce);
    if(!stripeId($link['id']??null,'plink_')||!stripeLinkUrl($link['url']??null)||($link['livemode']??null)!==$live||($link['active']??null)!==true)throw new DomainException('Stripe returned an unexpected link. Link not saved.');
    query('UPDATE bps_billing_stripe SET price_id=?,link_id=?,link_url=? WHERE invoice=? AND mode=?',$price['id'],$link['id'],$link['url'],$id,$mode);
    if($live)query('UPDATE bps_billing_invoices SET payment_url=? WHERE id=?',$link['url'],$id);
    billingEvent($id,$live?'stripe_link_created':'stripe_test_link_created');
    $db->commit();
    return stripeBillingRow($id,$mode);
}
// Confirm the link is still active before sending. Stripe can disable it independently.
function stripeBillingCheckForSend(array $r,array $creds,callable $api): void {
    if(!stripeId($r['link_id']??null,'plink_')||$r['paid_at']||$r['issue'])throw new DomainException('Stripe link is not ready to send.');
    $v=$api($creds,'GET','payment_links/'.$r['link_id']);
    if(($v['id']??null)!==$r['link_id']||($v['active']??null)!==true||($v['livemode']??null)!==true||($v['url']??null)!==$r['link_url'])throw new DomainException('Stripe link is inactive or changed. Review it in Stripe before emailing.');
}
// Deactivate the link and expire unfinished Checkout Sessions before manual closing.
// Refuse closure if Stripe reports a completed session (paid or still processing).
// Caller holds the invoice and Stripe row locks. A failed request never changes the ledger.
function stripeBillingClose(array $r,array $creds,callable $api): void {
    if(!stripeId($r['link_id']??null,'plink_')||$r['paid_at'])throw new DomainException('Stripe link is reserved or already paid. Reconcile it in Stripe first.');
    $link=$r['link_id'];
    $v=$api($creds,'POST','payment_links/'.$link,['active'=>'false'],'bps-close-'.bin2hex(random_bytes(24)));
    if(($v['id']??null)!==$link||($v['active']??null)!==false||($v['livemode']??null)!==true)throw new DomainException('Stripe did not confirm deactivation. Invoice remains open.');
    $get=static function(string $status,int $limit)use($api,$creds,$link):array{
        $list=$api($creds,'GET','checkout/sessions',['payment_link'=>$link,'status'=>$status,'limit'=>$limit]);
        if(!is_array($list['data']??null)||($list['has_more']??null)!==false)throw new DomainException('Review the Checkout Sessions in Stripe before closing this invoice.');
        return $list['data'];
    };
    if($get('complete',1))throw new DomainException('Stripe reports a completed Checkout Session. Review payment and webhook status before closing.');
    foreach($get('open',10) as $session){
        if(!stripeId($session['id']??null,'cs_',180)||($session['payment_link']??null)!==$link||($session['livemode']??null)!==true)throw new DomainException('Stripe session mismatch; invoice remains open.');
        $expired=$api($creds,'POST','checkout/sessions/'.$session['id'].'/expire',[],'bps-expire-'.hash('sha256',$session['id']));
        if(($expired['id']??null)!==$session['id']||($expired['status']??null)!=='expired')throw new DomainException('Stripe did not confirm session expiration.');
    }
    if($get('open',1)||$get('complete',1))throw new DomainException('Checkout Sessions remain open or completed; invoice remains open.');
}
// Verify the raw body and timestamp using Stripe's v1 HMAC scheme. Rotate keys in private config.
function stripeBillingSignature(string $body,string $header,string $secret,int $now): bool {
    if(strlen($header)>4096||!str_starts_with($secret,'whsec_'))return false;
    $timestamp=null;$sigs=[];
    foreach(explode(',',$header) as $part){
        [$k,$v]=array_pad(explode('=',trim($part),2),2,'');
        if($k==='t'){if($timestamp!==null||!preg_match('/^[0-9]{1,12}$/D',$v))return false;$timestamp=$v;}
        elseif($k==='v1'&&preg_match('/^[0-9a-f]{64}$/D',$v))$sigs[]=$v;
    }
    if($timestamp===null||abs($now-(int)$timestamp)>300)return false;
    $expected=hash_hmac('sha256',$timestamp.'.'.$body,$secret);
    foreach($sigs as $sig)if(hash_equals($expected,$sig))return true;
    return false;
}
// Caller has authenticated the event and retrieved the session using the configured Stripe key.
function stripeBillingReconcile(array $event,array $s,string $mode): string {
    global $db;
    $eventId=$event['id']??null;$linkId=$s['payment_link']??null;
    if(!stripeId($eventId,'evt_')||!stripeId($linkId,'plink_'))return 'ignored';
    if(($event['livemode']??null)!==($mode==='live')||($s['livemode']??null)!==($mode==='live'))return 'ignored';
    $match=query('SELECT invoice,mode FROM bps_billing_stripe WHERE link_id=?',$linkId)->fetch();
    if(!$match||$match['mode']!==$mode)return 'ignored';
    $id=(int)$match['invoice'];
    $db->beginTransaction();
    $i=query('SELECT * FROM bps_billing_invoices WHERE id=? FOR UPDATE',$id)->fetch();
    $r=stripeBillingRow($id,$mode,true);
    if(query('SELECT event_id FROM bps_billing_stripe_events WHERE event_id=?',$eventId)->fetchColumn()){
        $db->commit();return 'duplicate';
    }
    $result='review';$issue=null;
    if(!$i||!$r||($s['metadata']['bps_nonce']??null)!==$r['nonce']||($s['metadata']['bps_invoice']??null)!==(string)$id||
       ($s['mode']??null)!=='payment'||($s['currency']??null)!=='usd'||($s['amount_total']??null)!==(int)$i['amount_cents']||
       ($s['status']??null)!=='complete'||($s['payment_status']??null)!=='paid'||!stripeId($s['id']??null,'cs_',180)||!stripeId($s['payment_intent']??null,'pi_')){
        $issue='Stripe session does not match the expected paid USD invoice.';
    }elseif($r['session_id']){
        if($r['session_id']===$s['id']&&$r['payment_intent']===$s['payment_intent'])$result='duplicate';
        else $issue='Another payment was received for this link. Review in Stripe.';
    }elseif($mode==='live'&&!in_array($i['status'],['draft','sending','sent','uncertain'],true)){
        $issue='Payment arrived for an already closed invoice. Review in Stripe.';
    }else{
        query('UPDATE bps_billing_stripe SET session_id=?,payment_intent=?,paid_at=UTC_TIMESTAMP(),issue=NULL WHERE invoice=? AND mode=?',$s['id'],$s['payment_intent'],$id,$mode);
        if($mode==='live'){
            query("UPDATE bps_billing_invoices SET status='paid',paid_at=UTC_TIMESTAMP(),payment_reference=? WHERE id=?",$s['payment_intent'],$id);
            billingEvent($id,'stripe_payment_confirmed');
        }else billingEvent($id,'stripe_test_payment_confirmed');
        $result='paid';
    }
    if($issue){
        query('UPDATE bps_billing_stripe SET issue=? WHERE invoice=? AND mode=?',$issue,$id,$mode);
        billingEvent($id,'stripe_payment_review');
    }
    query('INSERT INTO bps_billing_stripe_events(event_id,invoice,mode,result,received_at) VALUES(?,?,?,?,UTC_TIMESTAMP())',$eventId,$id,$mode,$result);
    $db->commit();
    return $result;
}
