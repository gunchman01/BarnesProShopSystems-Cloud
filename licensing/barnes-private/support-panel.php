<?php
declare(strict_types=1);
require_once __DIR__.'/support.php';
require_once __DIR__.'/support-notifications.php';
if(!isset($supportAdmin)||($supportAdmin&&!isset($_SESSION['owner']))||(!$supportAdmin&&(!isset($_SESSION['billing_email'])||$supportEmail!==$_SESSION['billing_email'])))stop(403,'Sign in first.');
$supportBase=$supportAdmin?'./?support=1':'shop-billing.php?support=1';
function sh($v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function supportInput(string $key,bool $post=false):string{$v=($post?$_POST:$_GET)[$key]??'';return is_string($v)?$v:'';}
function supportUrl(int $shop=0,int $ticket=0,array $extra=[]):string{
    global $supportBase;return $supportBase.($shop?'&shop='.$shop:'').($ticket?'&ticket='.$ticket:'').($extra?'&'.http_build_query($extra):'');
}
function supportForm(string $op,int $shop,int $ticket=0):void{
    global $supportBase;
    echo '<form class="support-form" method="post" enctype="multipart/form-data" action="'.sh($supportBase).'"><input type="hidden" name="csrf" value="'.sh($_SESSION['csrf']).'"><input type="hidden" name="support_action" value="'.sh($op).'"><input type="hidden" name="shop" value="'.$shop.'"><input type="hidden" name="ticket" value="'.$ticket.'"><input type="hidden" name="request" value="'.bin2hex(random_bytes(32)).'">';
}
function supportScreenshotField():void{
    if(supportScreenshotReady())echo '<label class="support-wide">Optional screenshot (PNG or JPEG, up to 3 MB)<input type="file" name="screenshot" accept="image/png,image/jpeg"><small>Crop or redact customer information, passwords and payment details before attaching.</small></label>';
}
function supportRedirect(int $shop,int $ticket,string $notice):never{
    $_SESSION['support_notice']=$notice;session_write_close();header('Location: '.supportUrl($shop,$ticket),true,303);exit;
}
$ready=supportReady();
$shopList=$supportAdmin?query('SELECT s.id,s.name FROM pilot_shops s LEFT JOIN pilot_archive a ON a.shop=s.id WHERE a.shop IS NULL ORDER BY s.name')->fetchAll():$supportShops;
$selected=(int)supportInput('shop',$_SERVER['REQUEST_METHOD']==='POST');
if(!$supportAdmin){
    if(!$selected)$selected=(int)($shopList[0]['id']??0);
    if(!in_array($selected,array_map(static fn($s)=>(int)$s['id'],$shopList),true))stop(403,'Shop unavailable.');
}
$ticketId=max(0,(int)supportInput('ticket',$_SERVER['REQUEST_METHOD']==='POST'));
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!hash_equals($_SESSION['csrf'],supportInput('csrf',true)))stop(403,'Reopen support and try again.');
    if(!$ready)stop(503,'Support is not installed yet.');
    $op=supportInput('support_action',true);$key=supportInput('request',true);
    try{
        if($op==='create'){
            $target=$supportAdmin?(int)supportInput('target_shop',true):$selected;
            $ticketId=supportCreate($target,$supportEmail,supportInput('category',true),supportInput('subject',true),supportInput('body',true),$key,supportUpload($_FILES['screenshot']??null));
            supportRedirect($target,$ticketId,'Support request created.'.supportNotify($key));
        }
        if($op==='reply'||($supportAdmin&&$op==='note')){
            supportReply($ticketId,$selected,$supportEmail,supportInput('body',true),$key,$op==='note',$op==='reply'?supportUpload($_FILES['screenshot']??null):null);
            supportRedirect($selected,$ticketId,$op==='note'?'Internal note saved.':'Reply saved.'.supportNotify($key));
        }
        if($supportAdmin&&$op==='update'){
            supportUpdate($ticketId,supportInput('status',true),supportInput('priority',true),$key);
            supportRedirect($selected,$ticketId,'Ticket updated.');
        }
        stop(400,'Unknown support action.');
    }catch(DomainException $err){supportRedirect($selected,$ticketId,$err->getMessage());}
    catch(Throwable $err){if($db->inTransaction())$db->rollBack();error_log('BPS support action failed.');supportRedirect($selected,$ticketId,'Support action failed. Review the server log before retrying.');}
}
if($_SERVER['REQUEST_METHOD']!=='GET')stop(405,'GET or POST required.');
if(isset($_GET['attachment'])){
    $image=supportAttachment((int)supportInput('attachment'),$ticketId,$supportEmail,$selected);
    if($image===null)stop(404,'Screenshot unavailable.');
    header('Content-Type: image/jpeg');header('Content-Disposition: attachment; filename="bps-support-screenshot.jpg"');header('X-Content-Type-Options: nosniff');header('Cache-Control: private, no-store');header('Content-Length: '.strlen($image));echo $image;exit;
}
$notice=$_SESSION['support_notice']??'';unset($_SESSION['support_notice']);
$statuses=supportStatuses();$categories=supportCategories();$priorities=supportPriorities();
$status=supportInput('status')?:($supportAdmin?'unresolved':'all');$category=supportInput('category');$search=supportInput('q');
$page=max(1,(int)supportInput('page'));$history=max(1,min(2000,(int)supportInput('history')));
$ticket=$ready&&$ticketId?supportRead($ticketId,$supportEmail,$selected):null;
if($ready&&$ticketId&&!$ticket)stop(404,'Ticket unavailable.');
if($ticket)$selected=(int)$ticket['shop'];
$listing=$ready?supportList($supportEmail,$selected,$status,$category,$search,$page):['rows'=>[],'total'=>0,'page'=>1];
$messages=$ticket?supportMessages($ticketId,$supportEmail,$selected,$history):[];
$attachmentIds=supportAttachmentIds($messages);
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>BPS • Support center</title><link rel="icon" type="image/png" href="/bps-logo.png?v=bps1"><link rel="stylesheet" href="portal.css"><link rel="stylesheet" href="support.css?v=1"></head><body><main class="support-main">
<header><strong>BPS <span>BARNES PRO SHOP SYSTEMS</span></strong><nav aria-label="Support navigation"><?php if($supportAdmin):?><a href="./?overview=1">Overview</a><a href="./">Shop licenses</a><a href="./?billing=1">Billing &amp; invoices</a><?php else:?><a href="shop-billing.php?shop=<?=$selected?>">Shop billing</a><?php endif?><?php if($supportAdmin)form('logout');else shopBillingForm('logout');?><button class="quiet">Sign out</button></form></nav></header>
<header class="support-heading"><div><h1>Support center</h1><p><?=$supportAdmin?'Manage customer requests and enhancement ideas.':'Contact BPS about your software or request an enhancement.'?></p></div><a href="<?=sh(supportUrl($selected,0,['new'=>1]))?>#new-ticket" class="support-action">New ticket</a></header>
<?php if($notice):?><aside role="status"><?=sh($notice)?></aside><?php endif?>
<?php if(!$ready):?><aside role="status">Support is not installed yet. The BPS administrator must import the support database tables.</aside><?php else:?>
<?php if($ticket):?>
<section id="ticket"><header><div><small><?=sh(supportNumber($ticketId))?> · <?=sh($ticket['shop_name'])?></small><h2><?=sh($ticket['subject'])?></h2></div><a href="<?=sh(supportUrl($selected))?>">Back to tickets</a></header>
<div class="support-tags"><span><?=sh($categories[$ticket['category']])?></span><span class="support-status"><?=sh($statuses[$ticket['status']])?></span><?php if($supportAdmin):?><span><?=sh($priorities[$ticket['priority']])?> priority</span><?php endif?><small>Created <?=sh($ticket['created_at'])?> UTC</small></div>
<?php if($supportAdmin):?>
<?php supportForm('update',$selected,$ticketId)?><label>Status<select name="status"><?php foreach($statuses as $v=>$label):?><option value="<?=sh($v)?>" <?=$ticket['status']===$v?'selected':''?>><?=sh($label)?></option><?php endforeach?></select></label><label>Priority<select name="priority"><?php foreach($priorities as $v=>$label):?><option value="<?=sh($v)?>" <?=$ticket['priority']===$v?'selected':''?>><?=sh($label)?></option><?php endforeach?></select></label><button>Save changes</button></form>
<?php if($ticket['category']==='enhancement'):?><p>For custom work, agree on scope and price with the shop first. <a href="./?billing=1#adhoc">Create a separate one-time invoice</a> if required. No automatic charges.</p><?php endif?>
<?php endif?>
<div class="support-conversation"><h3>Conversation</h3><?php if($history>1):?><p><a href="<?=sh(supportUrl($selected,$ticketId,['history'=>$history-1]))?>#ticket">Newer messages</a></p><?php endif?>
<?php foreach(array_reverse($messages) as $m):?><article class="support-message <?=$m['kind']==='internal'?'support-internal':($m['kind']==='status'?'support-event':'')?>"><header><strong><?=sh($m['kind']==='internal'?'Internal BPS note':($m['actor']==='admin'?'BPS support':'Shop owner'))?></strong><small><?=sh($m['created_at'])?> UTC</small></header><div class="support-body"><?=sh($m['body'])?></div><?php if(in_array((int)$m['id'],array_map('intval',$attachmentIds),true)):?><p><a href="<?=sh(supportUrl($selected,$ticketId,['attachment'=>(int)$m['id']]))?>">Download screenshot</a></p><?php endif?></article><?php endforeach?>
<?php if(count($messages)===50&&$history<2000):?><p><a href="<?=sh(supportUrl($selected,$ticketId,['history'=>$history+1]))?>#ticket">Older messages</a></p><?php endif?></div>
<?php if($ticket['status']!=='closed'):supportForm('reply',$selected,$ticketId)?><label>Reply<textarea name="body" rows="5" required maxlength="8000" placeholder="Add a message"></textarea></label><?php supportScreenshotField()?><button>Send reply</button></form><?php else:?><p>This ticket is closed. <?=$supportAdmin?'Change its status to reopen it.':'Create a new request if you still need help.'?></p><?php endif?>
<?php if($supportAdmin):?><details><summary>Add internal note (not visible to shop)</summary><?php supportForm('note',$selected,$ticketId)?><label>Internal note<textarea name="body" rows="4" required maxlength="8000"></textarea></label><button class="quiet">Save internal note</button></form></details><?php endif?>
</section>
<?php endif?>
<section id="ticket-list"><header><h2><?=$supportAdmin?'Ticket queue':'Your support requests'?></h2><small><?=$listing['total']?> ticket(s)</small></header>
<form method="get" action="<?=$supportAdmin?'./':'shop-billing.php'?>"><input type="hidden" name="support" value="1"><label>Pro shop<select name="shop"><?php if($supportAdmin):?><option value="0">All pro shops</option><?php endif?><?php foreach($shopList as $s):?><option value="<?=(int)$s['id']?>" <?=(int)$s['id']===$selected?'selected':''?>><?=sh($s['name'])?></option><?php endforeach?></select></label><label>Status<select name="status"><option value="all" <?=$status==='all'?'selected':''?>>All statuses</option><option value="unresolved" <?=$status==='unresolved'?'selected':''?>>Unresolved</option><?php foreach($statuses as $v=>$label):?><option value="<?=sh($v)?>" <?=$status===$v?'selected':''?>><?=sh($label)?></option><?php endforeach?></select></label><label>Category<select name="category"><option value="">All categories</option><?php foreach($categories as $v=>$label):?><option value="<?=sh($v)?>" <?=$category===$v?'selected':''?>><?=sh($label)?></option><?php endforeach?></select></label><label>Search<input name="q" value="<?=sh($search)?>" maxlength="160" placeholder="Subject or shop"></label><button class="quiet">Filter</button></form>
<div class="billing-table"><table><thead><tr><th>Ticket / subject</th><?php if($supportAdmin):?><th>Pro shop</th><th>Priority</th><?php endif?><th>Category</th><th>Status</th><th>Last update (UTC)</th></tr></thead><tbody><?php foreach($listing['rows'] as $t):?><tr><td><small><?=sh(supportNumber((int)$t['id']))?></small><a href="<?=sh(supportUrl((int)$t['shop'],(int)$t['id']))?>#ticket"><?=sh($t['subject'])?></a></td><?php if($supportAdmin):?><td><?=sh($t['shop_name'])?></td><td class="<?=$t['priority']==='urgent'||$t['priority']==='high'?'support-attention':''?>"><?=sh($priorities[$t['priority']])?></td><?php endif?><td><?=sh($categories[$t['category']])?></td><td><?=sh($statuses[$t['status']])?></td><td><?=sh($t['updated_at'])?><small>Last public message: <?=$t['last_public_actor']==='shop'?'Shop':'BPS'?></small></td></tr><?php endforeach?><?php if(!$listing['rows']):?><tr><td colspan="<?=$supportAdmin?6:4?>">No matching tickets.</td></tr><?php endif?></tbody></table></div>
<p>Page <?=$listing['page']?> of <?=max(1,(int)ceil($listing['total']/50))?> <?php if($listing['page']>1):?><a href="<?=sh(supportUrl($selected,0,['status'=>$status,'category'=>$category,'q'=>$search,'page'=>$listing['page']-1]))?>#ticket-list">Previous</a><?php endif?> <?php if($listing['page']*50<$listing['total']):?><a href="<?=sh(supportUrl($selected,0,['status'=>$status,'category'=>$category,'q'=>$search,'page'=>$listing['page']+1]))?>#ticket-list">Next</a><?php endif?></p></section>
<section id="new-ticket"><h2>New support request</h2><p>Describe the issue or enhancement and include the affected module, software version and steps to reproduce if applicable. Do not include passwords, payment card details or customer personal information.</p>
<?php supportForm('create',$selected)?><?php if($supportAdmin):?><label>Pro shop<select name="target_shop" required><option value="">Choose shop</option><?php foreach($shopList as $s):?><option value="<?=(int)$s['id']?>" <?=(int)$s['id']===$selected?'selected':''?>><?=sh($s['name'])?></option><?php endforeach?></select></label><?php endif?><label>Category<select required name="category"><?php foreach($categories as $v=>$label):?><option value="<?=sh($v)?>"><?=sh($label)?></option><?php endforeach?></select></label><label class="support-wide">Subject<input name="subject" required maxlength="160"></label><label class="support-wide">Details<textarea rows="6" name="body" required maxlength="8000"></textarea></label><?php supportScreenshotField()?><button>Create ticket</button></form></section>
<?php endif?></main></body></html>
