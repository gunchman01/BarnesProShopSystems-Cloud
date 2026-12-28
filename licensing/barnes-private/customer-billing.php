<?php
declare(strict_types=1);
// Private helpers for the customer billing portal. Portal access is independent
// of desktop/shop access and is never granted by an unverified invoice email.
function billingPortalEmail(string $email): string {return strtolower(trim($email));}
function billingPortalShops(string $email): array {
    return query("SELECT s.id,s.name,s.enabled,s.expires,p.package_name,p.cycle FROM bps_billing_portal_access g JOIN pilot_shops s ON s.id=g.shop JOIN bps_billing_profiles b ON b.shop=g.shop AND LOWER(b.email)=g.email LEFT JOIN pilot_plans p ON p.shop=s.id LEFT JOIN pilot_archive a ON a.shop=s.id WHERE a.shop IS NULL AND g.enabled=1 AND g.email=? ORDER BY s.name",billingPortalEmail($email))->fetchAll();
}
function billingPortalGrant(int $shop,bool $enable): void {
    if(!query('SELECT id FROM pilot_shops WHERE id=? FOR UPDATE',$shop)->fetchColumn()||query('SELECT shop FROM pilot_archive WHERE shop=?',$shop)->fetchColumn())throw new DomainException('Shop unavailable.');
    if(!$enable){query('UPDATE bps_billing_portal_access SET enabled=0,updated_at=UTC_TIMESTAMP() WHERE shop=?',$shop);return;}
    $email=billingPortalEmail((string)query('SELECT email FROM bps_billing_profiles WHERE shop=? FOR UPDATE',$shop)->fetchColumn());
    if(!billingEmail($email))throw new DomainException('Save a valid billing email before granting portal access.');
    query('INSERT INTO bps_billing_portal_access(shop,email,enabled,updated_at) VALUES(?,?,1,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE email=VALUES(email),enabled=1,updated_at=UTC_TIMESTAMP()',$shop,$email);
}
// Caller runs inside a transaction. Fixed-bucket throttling stores only HMAC
// keys (not public IP addresses); expired buckets are cleaned incrementally.
function billingPortalRate(string $scope,string $value,string $seed,int $limit,int $window,int $now): bool {
    $bucket=intdiv($now,$window);
    $key=hash_hmac('sha256',$scope.'|'.$value.'|'.$bucket,$seed);
    query('INSERT INTO bps_billing_portal_rate(rate_key,attempts,expires_at) VALUES(?,1,?) ON DUPLICATE KEY UPDATE attempts=LEAST(attempts+1,65535)',$key,gmdate('Y-m-d H:i:s',($bucket+1)*$window));
    return (int)query('SELECT attempts FROM bps_billing_portal_rate WHERE rate_key=? FOR UPDATE',$key)->fetchColumn()<=$limit;
}
function billingPortalIssue(string $email,string $ip,string $seed,array $mail,int $now): ?string {
    global $db;
    $email=billingPortalEmail($email);
    $db->beginTransaction();
    try{
        query('DELETE FROM bps_billing_portal_rate WHERE expires_at<UTC_TIMESTAMP() LIMIT 100');
        query('DELETE FROM bps_billing_portal_tokens WHERE expires_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY) LIMIT 100');
        if(!billingPortalRate('ip',$ip,$seed,20,900,$now)||!billingEmail($email)||!billingPortalShops($email)||
            (isset($mail['test_recipient'])&&billingPortalEmail($mail['test_recipient'])!==$email)||
            !billingPortalRate('email',$email,$seed,1,60,$now)){
            $db->commit();return null;
        }
        $token=bin2hex(random_bytes(32));
        query('INSERT INTO bps_billing_portal_tokens(token_hash,email,expires_at) VALUES(?,?,?)',hash('sha256',$token),$email,gmdate('Y-m-d H:i:s',$now+900));
        $db->commit();return $token;
    }catch(Throwable $err){if($db->inTransaction())$db->rollBack();throw $err;}
}
function billingPortalConsume(string $token,int $now): ?string {
    global $db;
    if(!preg_match('/^[a-f0-9]{64}$/D',$token))return null;
    $db->beginTransaction();
    try{
        $r=query('SELECT * FROM bps_billing_portal_tokens WHERE token_hash=? FOR UPDATE',hash('sha256',$token))->fetch();
        if(!$r||$r['consumed_at']||strtotime($r['expires_at'].' UTC')<=$now||!billingPortalShops($r['email'])){$db->commit();return null;}
        query('UPDATE bps_billing_portal_tokens SET consumed_at=UTC_TIMESTAMP() WHERE token_hash=?',$r['token_hash']);
        $db->commit();return $r['email'];
    }catch(Throwable $err){if($db->inTransaction())$db->rollBack();throw $err;}
}
function billingPortalInvoices(string $email,int $shop,int $limit=50,int $offset=0): array {
    $limit=max(1,min($limit,50));$offset=max(0,min($offset,100000));
    // Scope at query time; include archives but never deleted drafts.
    return query("SELECT i.* FROM bps_billing_invoices i JOIN bps_billing_portal_access g ON g.shop=i.shop AND g.enabled=1 JOIN bps_billing_profiles b ON b.shop=g.shop AND LOWER(b.email)=g.email JOIN pilot_shops s ON s.id=g.shop LEFT JOIN pilot_archive a ON a.shop=s.id LEFT JOIN bps_billing_hidden h ON h.invoice=i.id WHERE g.email=? AND i.shop=? AND a.shop IS NULL AND (h.kind IS NULL OR h.kind='archived') AND i.status IN ('sent','paid','void') ORDER BY i.id DESC LIMIT ".$limit." OFFSET ".$offset,billingPortalEmail($email),$shop)->fetchAll();
}
function billingPortalInvoice(string $email,int $id): ?array {
    $r=query("SELECT i.* FROM bps_billing_invoices i JOIN bps_billing_portal_access g ON g.shop=i.shop AND g.enabled=1 JOIN bps_billing_profiles b ON b.shop=g.shop AND LOWER(b.email)=g.email JOIN pilot_shops s ON s.id=g.shop LEFT JOIN pilot_archive a ON a.shop=s.id LEFT JOIN bps_billing_hidden h ON h.invoice=i.id WHERE i.id=? AND g.email=? AND a.shop IS NULL AND (h.kind IS NULL OR h.kind='archived') AND i.status IN ('sent','paid','void')",$id,billingPortalEmail($email))->fetch();
    return $r?:null;
}
function billingPortalPayUrl(array $i,?array $stripe): string {
    $url=$i['payment_url']??'';
    return ($stripe['mode']??null)==='live'&&$i['status']==='sent'&&stripeLinkUrl($url)&&!str_starts_with($url,'https://buy.stripe.com/test_')?$url:'';
}
// Owner approval is required even though Stripe can mark an invoice paid.
function billingRenewalExpiry(array $i,array $shop,string $today): string {
    if(billingIsAdhoc($i)||$i['status']!=='paid'||empty($i['paid_at']))throw new DomainException('Only a genuinely paid subscription invoice can renew a license.');
    if(empty($shop['enabled']))throw new DomainException('Shop is suspended; review its license separately.');
    if(empty($shop['expires']))throw new DomainException('This shop has no finite license expiry. No renewal applied.');
    if(($shop['package_name']??'custom')!==$i['package_name']||(!billingCustomEligible($shop)&&($shop['cycle']??'')!==$i['cycle']))throw new DomainException('Subscription package or cycle changed; review the shop license manually.');
    $end=billingDate($i['period_end'])->format('Y-m-d');
    if($end<=$shop['expires']||$end<$today)throw new DomainException('The paid period does not extend the current license.');
    return $end;
}
function billingApproveRenewal(array $i,string $today): string {
    $id=(int)$i['id'];$shopId=(int)$i['shop'];
    if(query('SELECT invoice FROM bps_billing_renewals WHERE invoice=?',$id)->fetchColumn())throw new DomainException('License renewal already approved for this invoice.');
    $shop=query('SELECT s.*,p.package_name,p.cycle,p.founder_number,p.founder_end FROM pilot_shops s LEFT JOIN pilot_plans p ON p.shop=s.id WHERE s.id=? FOR UPDATE',$shopId)->fetch();
    if(!$shop||query('SELECT shop FROM pilot_archive WHERE shop=?',$shopId)->fetchColumn())throw new DomainException('Shop unavailable.');
    $end=billingRenewalExpiry($i,$shop,$today);
    query('UPDATE pilot_shops SET expires=? WHERE id=?',$end,$shopId);
    query('INSERT INTO bps_billing_renewals(invoice,shop,previous_expiry,new_expiry,approved_at) VALUES(?,?,?,?,UTC_TIMESTAMP())',$id,$shopId,$shop['expires'],$end);
    billingEvent($id,'license_renewal_approved');
    query('INSERT INTO pilot_audit(shop,event,occurred) VALUES(?,?,UTC_TIMESTAMP())',$shopId,'BPS paid subscription renewal '.billingNumber($i).' through '.$end);
    return $end;
}
function billingUpgradeOptions(string $package): array {
    $order=['core'=>1,'professional'=>2,'complete'=>3];
    $current=$order[$package]??0;
    return array_keys(array_filter($order,static fn($n)=>$n>$current));
}
function billingRequestUpgrade(string $email,int $shopId,string $package,string $cycle): int {
    global $db;
    $db->beginTransaction();
    try{
        if(!query('SELECT id FROM pilot_shops WHERE id=? FOR UPDATE',$shopId)->fetchColumn())throw new DomainException('Shop unavailable.');
        $shop=null;foreach(billingPortalShops($email) as $s)if((int)$s['id']===$shopId){$shop=$s;break;}
        if(!$shop||!in_array($package,billingUpgradeOptions($shop['package_name']??'custom'),true)||!in_array($cycle,['monthly','annual'],true))throw new DomainException('Select a permitted upgrade for your shop.');
        $pending=query("SELECT id FROM bps_billing_upgrade_requests WHERE shop=? AND status='pending' FOR UPDATE",$shopId)->fetchColumn();
        if($pending)throw new DomainException('An upgrade request is already pending for this shop.');
        query('INSERT INTO bps_billing_upgrade_requests(shop,requested_by,from_package,from_cycle,requested_package,requested_cycle,created_at) VALUES(?,?,?,?,?,?,UTC_TIMESTAMP())',$shopId,billingPortalEmail($email),$shop['package_name']??'custom',$shop['cycle']??'manual',$package,$cycle);
        $id=(int)$db->lastInsertId();$db->commit();return $id;
    }catch(Throwable $err){if($db->inTransaction())$db->rollBack();throw $err;}
}
function billingReviewUpgrade(int $id,string $result): void {
    if(!in_array($result,['handled','declined'],true))throw new DomainException('Choose a review outcome.');
    if(query("UPDATE bps_billing_upgrade_requests SET status=?,reviewed_at=UTC_TIMESTAMP() WHERE id=? AND status='pending'",$result,$id)->rowCount()!==1)throw new DomainException('Request unavailable or already reviewed.');
}
