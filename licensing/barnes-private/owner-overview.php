<?php
declare(strict_types=1);
// Included only by the authenticated owner controller. No public endpoint.
if(!isset($_SESSION['owner']))stop(403,'Sign in to BPS administration first.');
require_once __DIR__.'/owner-overview-data.php';
$d=ownerOverviewLoad($packages,$today);
$c=$d['counts'];$r=$d['revenue'];$l=$d['ledger'];$u=$d['upgrades'];$active=$c['active']+$c['trial'];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>BPS • Business overview</title><link rel="icon" type="image/png" href="/bps-logo.png?v=bps1"><link rel="stylesheet" href="portal.css"><link rel="stylesheet" href="owner-overview.css?v=1"></head><body>
<main class="owner-overview">
<header class="overview-top"><strong>BPS <span>BARNES PRO SHOP SYSTEMS</span></strong><nav aria-label="Owner administration"><a aria-current="page" href="./?overview=1">Overview</a><a href="./">Shop licenses</a><a href="./?billing=1">Billing &amp; invoices</a><a href="./?support=1">Support center</a></nav><?php form('logout')?><button class="quiet">Sign out</button></form></header>
<header class="overview-heading"><div><h1>Business overview</h1><p>Owner dashboard · <?=e(gmdate('F j, Y'))?> UTC</p></div><a class="overview-action" href="./#new-shop">Add pro shop</a></header>
<div class="overview-metrics">
<a class="overview-metric" href="./"><small>Active licenses</small><strong><?=number_format($active)?></strong><span><?=$c['trial']?> trial · <?=$d['total']?> total shops</span></a>
<a class="overview-metric" href="./?billing=1#schedules"><small>Est. monthly recurring revenue</small><strong><?=$r?billingMoney($r['mrr']):'Unavailable'?></strong><span><?=$r?$r['scheduled'].' active schedules':'Billing data unavailable'?></span></a>
<a class="overview-metric" href="./?billing=1#schedules"><small>Est. annual recurring revenue</small><strong><?=$r?billingMoney($r['arr']):'Unavailable'?></strong><span>Annualized recurring rates</span></a>
<a class="overview-metric" href="#overdue"><small>Overdue invoices</small><strong><?=$l?billingMoney((int)$l['overdue']):'Unavailable'?></strong><span><?=$l?(int)$l['overdue_count'].' overdue invoice(s)':'Billing data unavailable'?></span></a>
</div>
<?php if($r&&$r['invalid']):?><aside class="overview-warning"><?= (int)$r['invalid']?> active billing schedule(s) have invalid or missing pricing and are excluded from the recurring revenue estimates. <a href="./?billing=1#schedules">Review billing schedules</a>.</aside><?php endif?>
<?php $core=$d['coreTotals'];$smart=$d['smartUsage'];?>
<section><header><h2>Platform growth</h2></header><div class="overview-ledger">
<div><small>Total customers</small><strong><?=$core&&(!$core['unavailable']||$core['shops'])?number_format($core['customers']):'Unavailable'?></strong></div>
<div><small>Total drill sheets</small><strong><?=$core&&(!$core['unavailable']||$core['shops'])?number_format($core['layouts']):'Unavailable'?></strong></div>
<div><small>Shop databases counted</small><strong><?=$core?number_format($core['shops']):'Unavailable'?></strong></div>
</div><p class="overview-sub">Current synchronized, non-deleted production records across non-archived shops. Local pending records are not counted.<?=$core&&$core['unavailable']?' Partial totals: '.(int)$core['unavailable'].' shop database(s) unavailable.':''?></p>
<?php if($smart):?><div class="overview-ledger"><div><small>Smart Import attempts this month</small><strong><?=number_format((int)$smart['attempts'])?></strong></div><div><small>Measured AI requests</small><strong><?=number_format((int)$smart['measured'])?></strong></div><div><small>AI tokens used</small><strong><?=number_format((int)$smart['input_tokens']+(int)$smart['output_tokens'])?></strong></div></div><?php if($d['smartByShop']):?><div class="billing-table"><table><thead><tr><th>Shop</th><th>Attempts</th><th>Measured</th><th>Input tokens</th><th>Output tokens</th></tr></thead><tbody><?php foreach($d['smartByShop'] as $row):?><tr><td><?=e($row['name'])?></td><td><?=number_format((int)$row['attempts'])?></td><td><?=number_format((int)$row['measured'])?></td><td><?=number_format((int)$row['input_tokens'])?></td><td><?=number_format((int)$row['output_tokens'])?></td></tr><?php endforeach?></tbody></table></div><?php endif?><?php endif?>
</section>
<div class="overview-secondary">
<div><small>Expired licenses</small><strong><?=number_format($c['expired'])?></strong><a href="#renewals">Review renewals</a></div>
<div><small>Suspended licenses</small><strong><?=number_format($c['suspended'])?></strong><a href="./">Manage licenses</a></div>
<div><small>Registered computers</small><strong><?=number_format((int)$d['devices']['total'])?></strong><span><?=(int)$d['devices']['recent']?> checked in during the last 30 days</span></div>
<div><small>Pending upgrades</small><strong><?=$u?number_format($u['count']):'Unavailable'?></strong><a href="#upgrades">Review requests</a></div>
</div>
<?php if(is_readable(__DIR__.'/support.php')):require_once __DIR__.'/support.php';if(supportReady()):$supportCounts=query("SELECT COUNT(*) AS unresolved,COALESCE(SUM(last_public_actor='shop' AND status IN ('open','in_progress')),0) AS needs_reply,COALESCE(SUM(category='enhancement'),0) AS enhancements FROM bps_support_tickets WHERE status IN ('open','in_progress','waiting_customer')")->fetch();?>
<section><header><h2>Support center</h2><a href="./?support=1">Open ticket queue</a></header><div class="overview-ledger"><div><small>Unresolved tickets</small><strong><?=(int)$supportCounts['unresolved']?></strong></div><div><small>Awaiting BPS response</small><strong><?=(int)$supportCounts['needs_reply']?></strong></div><div><small>Open enhancements</small><strong><?=(int)$supportCounts['enhancements']?></strong></div></div></section>
<?php endif;endif?>
<div class="overview-panels">
<section id="renewals"><header><h2>License renewals</h2><a href="./">Shop licenses</a></header><p class="overview-sub">Expired or expiring within 30 days · <?=$d['renewal_count']?> total</p>
<?php if(!$d['renewals']):?><p class="overview-empty">No licenses currently due for renewal.</p><?php else:?><div class="billing-table"><table><thead><tr><th>Pro shop</th><th>Last valid day</th><th>Status</th></tr></thead><tbody>
<?php foreach($d['renewals'] as $s):?><tr><td><a href="./#shop-<?=(int)$s['id']?>"><?=e($s['name'])?></a></td><td><?=e($s['expires'])?></td><td><span class="overview-pill <?=$s['status']==='expired'?'attention':''?>"><?=e($s['status']==='expired'?'Expired':($s['status']==='trial'?'Trial':'Due soon'))?></span></td></tr><?php endforeach?></tbody></table></div><?php endif?>
</section>
<section><header><h2>Subscription packages</h2><a href="./">Manage</a></header><p class="overview-sub">Active licenses, including trials</p>
<?php foreach($d['packages'] as $plan=>$count):?><div class="overview-plan"><div><span><?=e(ucfirst($plan))?></span><strong><?=number_format($count)?></strong></div><meter min="0" max="<?=max(1,$active)?>" value="<?=$count?>" aria-label="<?=e(ucfirst($plan).' active licenses')?>"><?=$count?></meter></div><?php endforeach?>
<p class="overview-sub"><?=$active?> active licenses · <?=$c['trial']?> of these are trials</p></section>
<section id="billing-schedules"><header><h2>Upcoming billing</h2><a href="./?billing=1#schedules">Manage schedules</a></header>
<?php if(!$r):?><p class="overview-empty">Billing schedule data is unavailable.</p><?php else:?><p class="overview-sub"><?=$r['due']?> due now · <?=$r['next_count']?> due now or within 30 days</p>
<?php if(!$r['next']):?><p class="overview-empty">No valid schedules due within 30 days.</p><?php else:?><div class="billing-table"><table><thead><tr><th>Pro shop</th><th>Next period</th><th>Amount</th></tr></thead><tbody><?php foreach($r['next'] as $s):?><tr><td><a href="./?billing=1&amp;schedule=<?=$s['id']?>#schedules"><?=e($s['name'])?></a></td><td><?=e($s['date'])?><?php if($s['date']<=$today):?><small class="overview-attention">Due</small><?php endif?></td><td><?=billingMoney($s['amount'])?><small><?=e(ucfirst($s['cycle']))?></small></td></tr><?php endforeach?></tbody></table></div><?php endif?><?php endif?></section>
<section id="overdue"><header><h2>Invoice activity</h2><a href="./?billing=1#ledger">Invoice ledger</a></header>
<?php if(!$l):?><p class="overview-empty">Invoice data is unavailable.</p><?php else:?><div class="overview-ledger"><div><small>Outstanding / review</small><strong><?=billingMoney((int)$l['outstanding'])?></strong></div><div><small>Recorded paid this month</small><strong><?=billingMoney((int)$l['paid_month'])?></strong></div><div><small>Drafts awaiting review</small><strong><?=number_format((int)$l['drafts'])?></strong></div></div>
<p class="overview-sub">Overdue issued invoices (including archived balances). Sandbox payments are not recorded revenue.</p>
<?php if(!$d['overdue']):?><p class="overview-empty">No overdue issued invoices.</p><?php else:?><div class="billing-table"><table><thead><tr><th>Invoice / shop</th><th>Due</th><th>Amount</th></tr></thead><tbody><?php foreach($d['overdue'] as $i):?><tr><td><a href="./?billing=1&amp;invoice=<?=(int)$i['id']?>#invoice"><?=e(billingNumber($i))?></a><small><?=e($i['shop_name'])?></small></td><td><?=e($i['due_date'])?></td><td><?=billingMoney((int)$i['amount_cents'])?></td></tr><?php endforeach?></tbody></table></div><?php endif?>
<?php endif?></section>
<section id="upgrades"><header><h2>Package upgrade requests</h2><a href="./?billing=1#upgrade-requests">Review requests</a></header>
<?php if(!$u):?><p class="overview-empty">Upgrade request data is unavailable.</p><?php elseif(!$u['rows']):?><p class="overview-empty">No pending upgrade requests.</p><?php else:?><div class="billing-table"><table><thead><tr><th>Pro shop</th><th>Requested plan</th><th>Requested date</th></tr></thead><tbody><?php foreach($u['rows'] as $s):?><tr><td><a href="./#shop-<?=(int)$s['shop']?>"><?=e($s['name'])?></a></td><td><?=e(ucfirst($s['requested_package']))?><small><?=e(ucfirst($s['requested_cycle']))?></small></td><td><?=e(substr($s['created_at'],0,10))?></td></tr><?php endforeach?></tbody></table></div><?php endif?></section>
<section><header><h2>Workstation versions</h2><a href="./">Computers</a></header><p class="overview-sub">Registered, non-revoked computers · last reported versions</p>
<?php if(!$d['versions']):?><p class="overview-empty">No registered computers.</p><?php else:?><div class="billing-table"><table><thead><tr><th>Version</th><th>Computers</th></tr></thead><tbody><?php foreach($d['versions'] as $v):?><tr><td><?=e($v['version'])?></td><td><?=number_format((int)$v['count'])?></td></tr><?php endforeach?></tbody></table></div><?php endif?></section>
<section><header><h2>Recent workstation check-ins</h2><a href="./">Manage shops</a></header>
<?php if(!$d['checkins']):?><p class="overview-empty">No workstation check-ins yet.</p><?php else:?><div class="billing-table"><table><thead><tr><th>Shop / workstation</th><th>Version</th><th>Last seen (UTC)</th></tr></thead><tbody><?php foreach($d['checkins'] as $v):?><tr><td><a href="./#shop-<?=(int)$v['shop']?>"><?=e($v['name'])?></a><small><?=e($v['label'])?></small></td><td><?=e($v['version']?:'Unknown')?></td><td><?=e($v['last_seen'])?></td></tr><?php endforeach?></tbody></table></div><?php endif?></section>
<section><header><h2>Recent shop activity</h2><a href="./#recent-activity">Full activity</a></header>
<?php if(!$d['activity']):?><p class="overview-empty">No shop activity yet.</p><?php else:?><ul class="overview-activity"><?php foreach($d['activity'] as $a):?><li><a href="./#shop-<?=(int)$a['shop']?>"><?=e($a['name'])?></a><p><?=e($a['event'])?></p><small><?=e($a['occurred'])?> UTC</small></li><?php endforeach?></ul><?php endif?></section>
</div>
<footer><p>All amounts in USD. Recurring revenue is an estimate from active, valid billing schedules, not actual receipts. One-time invoices, trials and sandbox charges do not contribute to recurring revenue. Archived invoice balances remain included.</p></footer>
</main></body></html>
