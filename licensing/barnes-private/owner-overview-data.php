<?php
declare(strict_types=1);
require_once __DIR__.'/billing.php';

// Read-only business snapshot. Aggregate counts only, no Stripe calls,
// email, license changes or invoice generation. Data dates use the ledger's UTC convention.
function overviewLicenseStatus(array $s,string $today): string {
    if(empty($s['enabled']))return 'suspended';
    if(!empty($s['expires'])&&$s['expires']<$today)return 'expired';
    return ($s['cycle']??'')==='trial'?'trial':'active';
}
function overviewRevenue(array $profiles,array $packages,string $today): array {
    $annual=0;$scheduled=0;$invalid=0;$next=[];$due=0;
    $horizon=billingDate($today)->modify('+30 days')->format('Y-m-d');
    foreach($profiles as $p){
        if(empty($p['billing_enabled'])||overviewLicenseStatus($p,$today)!=='active')continue;
        try{
            $custom=isset($p['custom_amount'])?['cycle'=>$p['custom_cycle'],'amount_cents'=>$p['custom_amount']]:null;
            [$cycle,$amount]=billingScheduleTerms($p,$packages,(string)$p['next_date'],(int)$p['anchor_day'],$custom);
            // ARR is calculated exactly in cents; MRR is rounded only after annualization.
            $annual+=$cycle==='annual'?$amount:$amount*12;$scheduled++;
            if($p['next_date']<=$today)$due++;
            if($p['next_date']<=$horizon)$next[]=['id'=>(int)$p['id'],'name'=>$p['name'],'date'=>$p['next_date'],'cycle'=>$cycle,'amount'=>$amount];
        }catch(DomainException $err){$invalid++;}
    }
    usort($next,static fn($a,$b)=>[$a['date'],$a['name'],$a['id']]<=>[$b['date'],$b['name'],$b['id']]);
    return ['mrr'=>(int)round($annual/12),'arr'=>$annual,'scheduled'=>$scheduled,'invalid'=>$invalid,'due'=>$due,'next_count'=>count($next),'next'=>array_slice($next,0,12)];
}
function overviewShopSummary(array $shops,string $today): array {
    $counts=['active'=>0,'trial'=>0,'expired'=>0,'suspended'=>0];$packages=['core'=>0,'professional'=>0,'complete'=>0,'custom'=>0];$renewals=[];
    $horizon=billingDate($today)->modify('+30 days')->format('Y-m-d');
    foreach($shops as $s){
        $status=overviewLicenseStatus($s,$today);$counts[$status]++;
        if(in_array($status,['active','trial'],true)){
            $plan=$s['package_name']??'custom';
            $packages[isset($packages[$plan])?$plan:'custom']++;
        }
        if($status!=='suspended'&&!empty($s['expires'])&&$s['expires']<=$horizon)$renewals[]=['id'=>(int)$s['id'],'name'=>$s['name'],'expires'=>$s['expires'],'status'=>$status];
    }
    usort($renewals,static fn($a,$b)=>[$a['expires'],$a['name'],$a['id']]<=>[$b['expires'],$b['name'],$b['id']]);
    return ['counts'=>$counts,'packages'=>$packages,'renewal_count'=>count($renewals),'renewals'=>array_slice($renewals,0,12),'total'=>count($shops)];
}
// Count each registered non-archived production business once. A missing tenant
// cannot silently become a zero. No personal records leave the tenant.
function overviewCoreTotals(array $businesses,callable $counter):array {
    $totals=['customers'=>0,'layouts'=>0,'shops'=>0,'unavailable'=>0];$seen=[];
    foreach($businesses as $b){
        if(isset($seen[$b['business_id']]))continue;
        $seen[$b['business_id']]=true;
        try{$counts=$counter($b);foreach(['customers','layouts'] as $k){
            if(!isset($counts[$k])||!is_int($counts[$k])||$counts[$k]<0)throw new RuntimeException('Invalid aggregate');
        }
        $totals['customers']+=$counts['customers'];$totals['layouts']+=$counts['layouts'];$totals['shops']++;
        }catch(Throwable $err){$totals['unavailable']++;error_log('BPS overview core counts unavailable for a configured shop.');}
    }
    return $totals;
}
function overviewTenantCounts(array $b):array {
    require_once __DIR__.'/tenant.php';
    $db=tenant($b['database_key']);verifyTenant($db,$b['business_id']);
    $row=$db->query("SELECT (SELECT COUNT(*) FROM customers WHERE deleted_utc IS NULL) customers,
        (SELECT COUNT(*) FROM drill_layouts d JOIN balls a ON a.id=d.ball_id AND a.deleted_utc IS NULL JOIN customers c ON c.id=a.customer_id AND c.deleted_utc IS NULL WHERE d.deleted_utc IS NULL) layouts")->fetch();
    return ['customers'=>(int)$row['customers'],'layouts'=>(int)$row['layouts']];
}
function ownerOverviewLoad(array $packages,string $today): array {
    $shops=query('SELECT s.id,s.name,s.enabled,s.expires,p.package_name,p.cycle FROM pilot_shops s LEFT JOIN pilot_plans p ON p.shop=s.id LEFT JOIN pilot_archive a ON a.shop=s.id WHERE a.shop IS NULL ORDER BY s.name')->fetchAll();
    $data=overviewShopSummary($shops,$today);
    $data['coreTotals']=null;$data['smartUsage']=null;$data['smartByShop']=[];
    try{
        $businesses=query("SELECT DISTINCT b.id business_id,b.database_key FROM cloud_shops c JOIN businesses b ON b.id=c.business_id JOIN pilot_shops s ON s.id=c.shop LEFT JOIN pilot_archive a ON a.shop=s.id JOIN bps_registry r ON r.singleton=1 AND r.environment_name='production' AND r.schema_version=1 WHERE a.shop IS NULL")->fetchAll();
        $data['coreTotals']=overviewCoreTotals($businesses,'overviewTenantCounts');
    }catch(Throwable $err){error_log('BPS overview production registry unavailable.');}
    try{
        $data['smartUsage']=query('SELECT COALESCE(SUM(attempts),0) attempts,COALESCE(SUM(measured),0) measured,COALESCE(SUM(input_tokens),0) input_tokens,COALESCE(SUM(output_tokens),0) output_tokens FROM smart_scan_usage WHERE day_utc BETWEEN ? AND ?',substr($today,0,7).'-01',$today)->fetch();
        $data['smartByShop']=query('SELECT s.name,SUM(u.attempts) attempts,SUM(u.measured) measured,SUM(u.input_tokens) input_tokens,SUM(u.output_tokens) output_tokens FROM smart_scan_usage u JOIN pilot_shops s ON s.id=u.shop WHERE u.day_utc BETWEEN ? AND ? GROUP BY s.id,s.name ORDER BY attempts DESC,s.name LIMIT 100',substr($today,0,7).'-01',$today)->fetchAll();
    }catch(PDOException $err){/* Smart Import not installed yet. */}

    $deviceFrom=' FROM pilot_devices d JOIN pilot_shops s ON s.id=d.shop LEFT JOIN pilot_archive a ON a.shop=s.id WHERE a.shop IS NULL AND d.revoked=0 AND d.token_hash IS NOT NULL';
    $since=billingDate($today)->modify('-29 days')->format('Y-m-d').' 00:00:00';
    $data['devices']=query('SELECT COUNT(*) AS total,COALESCE(SUM(d.last_seen>=?),0) AS recent'.$deviceFrom,$since)->fetch();
    $data['versions']=query("SELECT COALESCE(NULLIF(d.version,''),'Unknown') AS version,COUNT(*) AS count".$deviceFrom." GROUP BY COALESCE(NULLIF(d.version,''),'Unknown') ORDER BY count DESC,version LIMIT 12")->fetchAll();
    $data['checkins']=query('SELECT s.id AS shop,s.name,d.label,d.version,d.last_seen'.$deviceFrom.' AND d.last_seen IS NOT NULL ORDER BY d.last_seen DESC,d.id DESC LIMIT 10')->fetchAll();
    $data['activity']=query('SELECT s.id AS shop,s.name,a.occurred,a.event FROM pilot_audit a JOIN pilot_shops s ON s.id=a.shop LEFT JOIN pilot_archive ar ON ar.shop=s.id WHERE ar.shop IS NULL ORDER BY a.id DESC LIMIT 10')->fetchAll();
    // If an older installation lacks billing tables, explicitly mark the metrics
    // unavailable rather than displaying misleading zero revenue or balances.
    $data['revenue']=null;$data['ledger']=null;$data['overdue']=[];$data['upgrades']=null;
    try{
        $profiles=query('SELECT s.id,s.name,s.enabled,s.expires,p.package_name,p.cycle,p.founder_number,p.founder_end,b.enabled AS billing_enabled,b.next_date,b.anchor_day,c.cycle AS custom_cycle,c.amount_cents AS custom_amount FROM pilot_shops s JOIN bps_billing_profiles b ON b.shop=s.id LEFT JOIN pilot_plans p ON p.shop=s.id LEFT JOIN bps_billing_custom_rates c ON c.shop=s.id LEFT JOIN pilot_archive a ON a.shop=s.id WHERE a.shop IS NULL')->fetchAll();
        $data['revenue']=overviewRevenue($profiles,$packages,$today);
    }catch(PDOException $err){error_log('BPS overview billing schedule data unavailable.');}
    try{
        $ledgerFrom=" FROM bps_billing_invoices i LEFT JOIN bps_billing_hidden h ON h.invoice=i.id WHERE (h.kind IS NULL OR h.kind='archived')";
        $data['ledger']=query("SELECT COALESCE(SUM(i.status='draft'),0) AS drafts,COALESCE(SUM(IF(i.status IN ('sending','sent','uncertain'),i.amount_cents,0)),0) AS outstanding,COALESCE(SUM(IF(i.status='sent' AND i.due_date<?,i.amount_cents,0)),0) AS overdue,COALESCE(SUM(i.status='sent' AND i.due_date<?),0) AS overdue_count,COALESCE(SUM(IF(i.status='paid' AND i.paid_at>=? AND i.paid_at<?,i.amount_cents,0)),0) AS paid_month".$ledgerFrom,$today,$today,substr($today,0,7).'-01 00:00:00',billingDate($today)->modify('+1 day')->format('Y-m-d').' 00:00:00')->fetch();
        $data['overdue']=query("SELECT i.id,i.shop_name,i.due_date,i.amount_cents".$ledgerFrom." AND i.status='sent' AND i.due_date<? ORDER BY i.due_date,i.id LIMIT 12",$today)->fetchAll();
    }catch(PDOException $err){$data['ledger']=null;$data['overdue']=[];error_log('BPS overview invoice data unavailable.');}
    try{
        $from=" FROM bps_billing_upgrade_requests r JOIN pilot_shops s ON s.id=r.shop LEFT JOIN pilot_archive a ON a.shop=s.id WHERE a.shop IS NULL AND r.status='pending'";
        $data['upgrades']=['count'=>(int)query('SELECT COUNT(*)'.$from)->fetchColumn(),'rows'=>query('SELECT r.shop,s.name,r.requested_package,r.requested_cycle,r.created_at'.$from.' ORDER BY r.created_at,r.id LIMIT 12')->fetchAll()];
    }catch(PDOException $err){error_log('BPS overview upgrade data unavailable.');}
    return $data;
}
