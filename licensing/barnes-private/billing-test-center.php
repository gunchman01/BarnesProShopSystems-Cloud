<?php
declare(strict_types=1);
// Dedicated sandbox namespace. Never call the real invoice/mandate/renewal functions.
function btReady():bool{
    try{query('SELECT id FROM bps_billing_test_runs LIMIT 1');return true;}catch(PDOException){return false;}
}
function btCredentials(?array $config):array{
    $v=stripeBillingCredentials($config,'test');
    if(!$v||!preg_match('/^(sk|rk)_test_[A-Za-z0-9_-]+$/D',$v['secret_key']))throw new DomainException('Configure sandbox credentials in billing-stripe-config.php. Live credentials are never used here.');
    return $v;
}
function btRequest(array $creds,callable $api,string $method,string $path,array $params=[],?string $key=null):array{
    if(!preg_match('/^(sk|rk)_test_[A-Za-z0-9_-]+$/D',$creds['secret_key']??''))throw new DomainException('Sandbox API key required.');
    $v=$api($creds,$method,$path,$params,$key);
    if(($v['livemode']??null)!==false)throw new DomainException('Stripe did not confirm a sandbox object. Test stopped.');
    return $v;
}
function btMeta(array $r):array{return ['bps_test_run'=>$r['nonce']];}
function btMatches(array $v,array $r):bool{return ($v['livemode']??null)===false&&($v['metadata']['bps_test_run']??null)===$r['nonce'];}
function btRun(int $id,bool $lock=false):array{
    $r=query('SELECT * FROM bps_billing_test_runs WHERE id=?'.($lock?' FOR UPDATE':''),$id)->fetch();
    if(!$r)throw new DomainException('Test run not found.');
    return $r;
}
function btNew(string $kind):int{
    global $db;
    if(!in_array($kind,['link','card'],true))throw new DomainException('Select a test type.');
    query('INSERT INTO bps_billing_test_runs(nonce,kind,amount_cents,created_at) VALUES(?,?,100,UTC_TIMESTAMP())',bin2hex(random_bytes(16)),$kind);
    return (int)$db->lastInsertId();
}
function btFresh(array $r):void{
    if(strtotime($r['created_at'].' UTC')<time()-20*3600)throw new DomainException('Start a new test run for a new Stripe operation.');
}
function btTx(callable $f):mixed{
    global $db;$db->beginTransaction();
    try{$result=$f();$db->commit();return $result;}catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function btPrepare(int $id,array $creds,callable $api):void{
    btTx(function()use($id,$creds,$api){
        $r=btRun($id,true);if($r['checkout_url'])return;btFresh($r);
        $m=btMeta($r);$n=$r['nonce'];
        if($r['kind']==='link'){
            $price=btRequest($creds,$api,'POST','prices',['currency'=>'usd','unit_amount'=>(int)$r['amount_cents'],'product_data'=>['name'=>'BPS SANDBOX TEST • not an invoice','metadata'=>$m],'metadata'=>$m],'bps-tc-price-'.$n);
            if(!btMatches($price,$r)||!stripeId($price['id']??null,'price_')||($price['currency']??null)!=='usd'||($price['unit_amount']??null)!==(int)$r['amount_cents']||($price['type']??null)!=='one_time')throw new DomainException('Sandbox price mismatch.');
            $link=btRequest($creds,$api,'POST','payment_links',['line_items'=>[['price'=>$price['id'],'quantity'=>1]],'payment_method_types'=>['card'],'restrictions'=>['completed_sessions'=>['limit'=>1]],'automatic_tax'=>['enabled'=>'false'],'allow_promotion_codes'=>'false','metadata'=>$m,'payment_intent_data'=>['metadata'=>$m]],'bps-tc-link-'.$n);
            if(!btMatches($link,$r)||!stripeId($link['id']??null,'plink_')||!stripeLinkUrl($link['url']??null)||($link['active']??null)!==true)throw new DomainException('Sandbox link mismatch.');
            query("UPDATE bps_billing_test_runs SET link_id=?,checkout_url=?,outcome='awaiting_payment' WHERE id=?",$link['id'],$link['url'],$id);
        }else{
            // No actual shop email, customer or customer identifier is sent to Stripe.
            $c=btRequest($creds,$api,'POST','customers',['name'=>'BPS sandbox synthetic customer','metadata'=>$m],'bps-tc-customer-'.$n);
            if(!btMatches($c,$r)||!stripeId($c['id']??null,'cus_'))throw new DomainException('Sandbox customer mismatch.');
            $s=btRequest($creds,$api,'POST','checkout/sessions',['mode'=>'setup','currency'=>'usd','allowed_payment_method_types'=>['card'],'customer'=>$c['id'],'metadata'=>$m,'setup_intent_data'=>['metadata'=>$m],'success_url'=>'https://admin.barnesproshopsystems.com/?billing_test=1','cancel_url'=>'https://admin.barnesproshopsystems.com/?billing_test=1'],'bps-tc-setup-'.$n);
            if(!btMatches($s,$r)||!stripeId($s['id']??null,'cs_test_',180)||($s['customer']??null)!==$c['id']||($s['mode']??null)!=='setup'||($s['status']??null)!=='open'||!is_string($s['url']??null)||!billingUrl($s['url'])||parse_url($s['url'],PHP_URL_HOST)!=='checkout.stripe.com')throw new DomainException('Sandbox setup session mismatch.');
            query("UPDATE bps_billing_test_runs SET customer_id=?,checkout_id=?,checkout_url=?,outcome='awaiting_card' WHERE id=?",$c['id'],$s['id'],$s['url'],$id);
        }
    });
}
function btCheckCard(int $id,array $creds,callable $api):void{
    btTx(function()use($id,$creds,$api){
        $r=btRun($id,true);
        if($r['kind']!=='card'||!stripeId($r['checkout_id'],'cs_test_',180))throw new DomainException('Prepare card setup first.');
        if($r['method_id'])return;
        $s=btRequest($creds,$api,'GET','checkout/sessions/'.$r['checkout_id']);
        if(!btMatches($s,$r)||($s['id']??null)!==$r['checkout_id']||($s['mode']??null)!=='setup'||($s['customer']??null)!==$r['customer_id'])throw new DomainException('Sandbox session mismatch.');
        if(($s['status']??null)!=='complete')throw new DomainException('Complete the sandbox card setup before checking.');
        if(!stripeId($s['setup_intent']??null,'seti_'))throw new DomainException('Missing sandbox setup intent.');
        $i=btRequest($creds,$api,'GET','setup_intents/'.$s['setup_intent']);
        if(!btMatches($i,$r)||($i['id']??null)!==$s['setup_intent']||($i['customer']??null)!==$r['customer_id']||($i['status']??null)!=='succeeded'||($i['usage']??null)!=='off_session'||!stripeId($i['payment_method']??null,'pm_'))throw new DomainException('Sandbox card setup not verified.');
        $p=btRequest($creds,$api,'GET','payment_methods/'.$i['payment_method']);
        if(($p['id']??null)!==$i['payment_method']||($p['customer']??null)!==$r['customer_id']||($p['type']??null)!=='card')throw new DomainException('Sandbox payment method mismatch.');
        query("UPDATE bps_billing_test_runs SET method_id=?,outcome='card_ready' WHERE id=?",$p['id'],$id);
    });
}
function btIntentValid(array $v,array $r):bool{
    return btMatches($v,$r)&&stripeId($v['id']??null,'pi_')&&(!$r['intent_id']||$r['intent_id']===$v['id'])&&($v['amount']??null)===(int)$r['amount_cents']&&($v['currency']??null)==='usd'&&($v['customer']??null)===$r['customer_id']&&(($v['payment_method']??null)===$r['method_id']||(($v['status']??null)==='requires_payment_method'&&($v['payment_method']??null)===null));
}
function btCheckCharge(int $id,array $creds,callable $api):string{
    return btTx(function()use($id,$creds,$api){
        $r=btRun($id,true);
        if($r['kind']!=='card'||!stripeId($r['intent_id'],'pi_'))throw new DomainException('No sandbox charge to check.');
        $v=btRequest($creds,$api,'GET','payment_intents/'.$r['intent_id']);
        if(!btIntentValid($v,$r))throw new DomainException('Sandbox charge mismatch.');
        $status=match($v['status']??null){'succeeded'=>'succeeded','requires_payment_method'=>'declined','requires_action'=>'requires_action','processing'=>'processing','canceled'=>'canceled','requires_confirmation'=>'awaiting_confirmation',default=>'unknown'};
        if($status==='succeeded'&&($v['amount_received']??null)!==(int)$r['amount_cents'])throw new DomainException('Sandbox amount mismatch.');
        query('UPDATE bps_billing_test_runs SET outcome=?,paid_at=IF(?=\'succeeded\',COALESCE(paid_at,UTC_TIMESTAMP()),paid_at) WHERE id=?',$status,$status,$id);
        return $status;
    });
}
function btCharge(int $id,array $creds,callable $api):string{
    // Reserve Stripe intent before confirmation. Reconciliation never creates another intent.
    $r=btTx(function()use($id,$creds,$api){
        $r=btRun($id,true);
        if($r['kind']!=='card'||!$r['method_id'])throw new DomainException('Verify sandbox card authorization first.');
        if($r['intent_id'])return $r;btFresh($r);
        $v=btRequest($creds,$api,'POST','payment_intents',['amount'=>(int)$r['amount_cents'],'currency'=>'usd','customer'=>$r['customer_id'],'payment_method'=>$r['method_id'],'payment_method_types'=>['card'],'metadata'=>btMeta($r),'description'=>'BPS SANDBOX TEST'],'bps-tc-intent-'.$r['nonce']);
        if(!btIntentValid($v,$r)||($v['status']??null)!=='requires_confirmation')throw new DomainException('Unexpected sandbox intent.');
        query("UPDATE bps_billing_test_runs SET intent_id=?,outcome='awaiting_confirmation' WHERE id=?",$v['id'],$id);return btRun($id);
    });
    $s=btCheckCharge($id,$creds,$api);if($s!=='awaiting_confirmation')return $s;
    btFresh($r);
    try{btRequest($creds,$api,'POST','payment_intents/'.$r['intent_id'].'/confirm',['off_session'=>'true'],'bps-tc-confirm-'.$r['nonce']);}
    catch(Throwable){/* Read the saved intent, never create another. */}
    return btCheckCharge($id,$creds,$api);
}
function btLinkValid(array $s,array $r):bool{
    return $r['kind']==='link'&&btMatches($s,$r)&&stripeId($s['id']??null,'cs_test_',180)&&($s['payment_link']??null)===$r['link_id']&&($s['mode']??null)==='payment'&&($s['status']??null)==='complete'&&($s['payment_status']??null)==='paid'&&($s['currency']??null)==='usd'&&($s['amount_total']??null)===(int)$r['amount_cents'];
}
function btWebhook(array $event,array $creds,callable $api):bool{
    // Return false only for ordinary sandbox invoice events. Tagged tests always
    // terminate here, never fall through to production billing reconciliation.
    $obj=$event['data']['object']??[];$nonce=$obj['metadata']['bps_test_run']??null;
    if($nonce===null)return false;
    if(($event['livemode']??null)!==false||!is_string($nonce)||!preg_match('/^[a-f0-9]{32}$/D',$nonce)||!stripeId($obj['id']??null,'cs_test_',180)||!stripeId($obj['payment_link']??null,'plink_'))return true;
    if(!btReady())throw new RuntimeException('Install test-center migration.');
    btTx(function()use($nonce,$obj,$creds,$api){
        $r=query("SELECT * FROM bps_billing_test_runs WHERE nonce=? AND link_id=? AND kind='link' FOR UPDATE",$nonce,$obj['payment_link'])->fetch();
        if(!$r||$r['paid_at'])return;
        $s=btRequest($creds,$api,'GET','checkout/sessions/'.$obj['id']);
        if(($s['id']??null)!==$obj['id']||!btLinkValid($s,$r))return;
        query("UPDATE bps_billing_test_runs SET outcome='succeeded',checkout_id=?,paid_at=UTC_TIMESTAMP() WHERE id=?",$s['id'],$r['id']);
    });return true;
}
function btMailRecipient(?array $m):?string{
    $to=$m['billing_test_recipient']??null;
    return is_string($to)&&billingEmail($to)?$to:null;
}
function btSend(int $id,?array $m,?callable $transport=null):void{
    $transport??='billingSmtpDeliver';
    $to=btMailRecipient($m);
    if(!$to||billingMailTransport($m)!=='smtp')throw new DomainException('Configure billing_test_recipient and working SMTP in billing-mail.php.');
    $r=btTx(function()use($id){
        $r=btRun($id,true);
        if($r['mail_state']!=='none'||!$r['checkout_url'])throw new DomainException('Mail already attempted or test not prepared. Start a new test for another email.');
        query("UPDATE bps_billing_test_runs SET mail_state='attempted' WHERE id=?",$id);return $r;
    });
    // The destination is configured privately, never taken from a form or real invoice.
    try{$ok=$transport($to,'[SANDBOX] BPS test run '.$id,"This is a synthetic BPS sandbox test. No real invoice, charge or license change.\nTest amount: $1.00 USD.\nStripe sandbox URL:\n".$r['checkout_url'],['From'=>$m['from'],'Reply-To'=>$m['from'],'Content-Type'=>'text/plain; charset=UTF-8']);}
    catch(Throwable){$ok=false;}
    query('UPDATE bps_billing_test_runs SET mail_state=? WHERE id=?',$ok?'accepted':'uncertain',$id);
}
