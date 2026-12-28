<?php
declare(strict_types=1);
// Estimated monthly run rate based on currently active, enabled schedules.
// Annual plans are normalized; one-time charges and unscheduled plans are excluded.
function billingMrr(array $profiles,array $packages,string $today): array {
    $twelfths=0;$count=0;$excluded=0;
    foreach($profiles as $p){
        if(empty($p['enabled'])||empty($p['license_enabled'])||(!empty($p['expires'])&&$p['expires']<$today))continue;
        try{
            $custom=isset($p['custom_amount'])?['cycle'=>$p['custom_cycle'],'amount_cents'=>$p['custom_amount']]:null;
            [$cycle,$cents]=billingScheduleTerms($p,$packages,$p['next_date'],(int)$p['anchor_day'],$custom);
            $twelfths+=$cycle==='annual'?$cents:$cents*12;$count++;
        }catch(DomainException $err){$excluded++;}
    }
    return [(int)round($twelfths/12),$count,$excluded];
}
// PDF 1.4 using a standard PDF font, no remote service or external dependency.
// Encode literal content as hex to avoid interpreting user-controlled text as PDF syntax.
function billingInvoicePdf(array $i): string {
    $lines=['BARNES PRO SHOP SYSTEMS (BPS)','INVOICE '.billingNumber($i),'Status: '.strtoupper($i['status']),'Issued: '.substr($i['created_at'],0,10),'Bill to: '.$i['shop_name'],'Email: '.$i['email'],''];
    if(billingIsAdhoc($i))$lines[]='One-time charge: '.$i['description'];
    else {
        $lines[]='Subscription: '.ucfirst($i['package_name']).' / '.$i['cycle'];
        $lines[]='Service period: '.$i['period_start'].' to '.$i['period_end'];
    }
    $lines[]='Payment due: '.$i['due_date'];$lines[]='Invoice total (USD): '.billingMoney((int)$i['amount_cents']);
    if($i['status']==='paid')$lines[]='Paid: '.$i['paid_at'].' UTC';
    if(in_array($i['status'],['draft','sent','uncertain','sending'],true)&&billingUrl($i['payment_url'])){$lines[]='';$lines[]='Pay online: '.$i['payment_url'];}
    $lines[]='';$lines[]='Thank you for choosing BPS.';
    $wrapped=[];
    foreach($lines as $line){
        $line=preg_replace('/[[:cntrl:]]/',' ',(string)$line)??'';
        $enc=function_exists('iconv')?@iconv('UTF-8','Windows-1252//TRANSLIT',$line):false;
        if($enc===false)$enc=preg_replace('/[^\x20-\x7E]/','?',$line)??'';
        foreach(explode("\n",wordwrap($enc,49,"\n",true)) as $chunk)$wrapped[]=$chunk;
    }
    $pages=array_chunk($wrapped,42);$objects=[1=>'<< /Type /Catalog /Pages 2 0 R >>',3=>'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>'];$kids=[];
    foreach($pages as $k=>$page){
        $pageId=4+$k*2;$streamId=$pageId+1;$kids[]="$pageId 0 R";
        $stream="BT /F1 11 Tf 15 TL 54 738 Td\n";
        foreach($page as $n=>$line){if($n)$stream.="T*\n";$stream.='<'.bin2hex($line)."> Tj\n";}
        $stream.="ET\n";
        $objects[$pageId]="<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R >> >> /Contents $streamId 0 R >>";
        $objects[$streamId]="<< /Length ".strlen($stream)." >>\nstream\n".$stream."endstream";
    }
    $objects[2]='<< /Type /Pages /Kids ['.implode(' ',$kids).'] /Count '.count($kids).' >>';
    ksort($objects);$pdf="%PDF-1.4\n";$offsets=[0];
    foreach($objects as $n=>$obj){$offsets[$n]=strlen($pdf);$pdf.="$n 0 obj\n$obj\nendobj\n";}
    $xref=strlen($pdf);$pdf.="xref\n0 ".count($offsets)."\n0000000000 65535 f \n";
    for($n=1;$n<count($offsets);$n++)$pdf.=sprintf("%010d 00000 n \n",$offsets[$n]);
    return $pdf."trailer\n<< /Size ".count($offsets)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
}
function billingNoticeLive(array $mail,?array $stripe): bool {
    return !isset($mail['test_recipient'])&&($mail['enabled']??false)===true&&($stripe['mode']??null)==='live'&&stripeBillingCredentials($stripe,'live')!==null;
}
function billingAutomationSince(array $mail,string $today): ?string {
    if(($mail['automatic_notices']??false)!==true||!is_string($mail['notices_since']??null))return null;
    try{billingDate($mail['notices_since']);}catch(DomainException $e){return null;}
    return $mail['notices_since']<=$today?$mail['notices_since']:null;
}
// Durable reservation precedes any submission; repeated or uncertain sends never auto-retry.
// The invoice snapshot and eligibility are checked under locks.
function billingSendNotice(int $id,string $kind,string $token,array $mail,?array $stripe,string $today,?callable $api=null,?callable $transport=null): string {
    global $db;
    $api??='stripeBillingApi';
    if(!billingNoticeLive($mail,$stripe))throw new DomainException('Customer notices require live Stripe and a live (non-test) mail configuration.');
    if($transport===null&&($issue=billingMailIssue($mail)))throw new DomainException($issue);
    if(!in_array($kind,['receipt','reminder','resend'],true)||!preg_match('/^[a-f0-9]{64}$/D',$token))throw new DomainException('Invalid notice request.');
    $db->beginTransaction();
    try{
        $shopId=query('SELECT shop FROM bps_billing_invoices WHERE id=?',$id)->fetchColumn();
        if(!$shopId||!query('SELECT id FROM pilot_shops WHERE id=? FOR UPDATE',$shopId)->fetchColumn()||query('SELECT shop FROM pilot_archive WHERE shop=?',$shopId)->fetchColumn())throw new DomainException('Shop unavailable.');
        $i=query('SELECT * FROM bps_billing_invoices WHERE id=? FOR UPDATE',$id)->fetch();
        if(!$i||!billingEmail($i['email']))throw new DomainException('Invoice or recipient unavailable.');
        if(query('SELECT id FROM bps_billing_notices WHERE invoice=? AND kind=? AND request_key=?',$id,$kind,$token)->fetchColumn()){
            $db->commit();return 'Notice already reserved or submitted; no second email attempted.';
        }
        if($kind==='receipt'){
            if($i['status']!=='paid'||!$i['paid_at'])throw new DomainException('Payment has not been confirmed.');
        }else{
            if($i['status']!=='sent'||!billingUrl($i['payment_url'])||str_starts_with($i['payment_url'],'https://buy.stripe.com/test_'))throw new DomainException('Only a sent invoice with a live payment link may be emailed again.');
            if($kind==='reminder'&&$i['due_date']>billingDate($today)->modify('-7 days')->format('Y-m-d'))throw new DomainException('Invoice is not seven days overdue.');
            $r=stripeBillingRow($id,'live',true);
            if($r){
                if($r['link_url']!==$i['payment_url'])throw new DomainException('Stripe link changed. Review invoice.');
                stripeBillingCheckForSend($r,stripeBillingCredentials($stripe,'live'),$api);
            }elseif($kind==='reminder')throw new DomainException('Automatic reminders require a verified live Stripe link.');
        }
        if(query("SELECT id FROM bps_billing_notices WHERE invoice=? AND kind=? AND status IN ('reserved','uncertain') LIMIT 1",$id,$kind)->fetchColumn())throw new DomainException('A prior notice is unresolved. Check the mail log before further submissions.');
        query('INSERT INTO bps_billing_notices(invoice,kind,request_key,attempted_at) VALUES(?,?,?,UTC_TIMESTAMP())',$id,$kind,$token);
        $notice=(int)$db->lastInsertId();$db->commit();
    }catch(Throwable $err){if($db->inTransaction())$db->rollBack();throw $err;}
    // Check the ledger again before submitting; a concurrent webhook may have paid it.
    $db->beginTransaction();
    try{
        $current=query('SELECT * FROM bps_billing_invoices WHERE id=? FOR UPDATE',$id)->fetch();
        if(!$current||$current['status']!==$i['status']||$current['payment_url']!==$i['payment_url']||$current['email']!==$i['email']){
            query("UPDATE bps_billing_notices SET status='uncertain',finished_at=UTC_TIMESTAMP() WHERE id=?",$notice);$db->commit();
            return 'Invoice changed; no notice submitted. Review the ledger.';
        }
        [$ok,$issue]=billingMailSubmit($current,$mail,$transport,$kind);
        query('UPDATE bps_billing_notices SET status=?,finished_at=UTC_TIMESTAMP() WHERE id=?',$ok?'accepted':'uncertain',$notice);
        billingEvent($id,$kind.($ok?'_accepted':'_uncertain'));
        $db->commit();
        return $ok?'Notice accepted by mail transport.':'Notice result uncertain. '.$issue.' No automatic retry.';
    }catch(Throwable $err){if($db->inTransaction())$db->rollBack();throw $err;}
}

// Caller must lock the invoice first (consistent with Stripe and send actions).
function billingHidden(int $id,bool $lock=false): ?string {
    $kind=query('SELECT kind FROM bps_billing_hidden WHERE invoice=?'.($lock?' FOR UPDATE':''),$id)->fetchColumn();
    return $kind===false?null:(string)$kind;
}
function billingCanDeleteDraft(array $i,?array $liveStripe): bool {
    return $i['status']==='draft'&&!$liveStripe&&$i['payment_url']===''&&empty($i['attempted_at'])&&empty($i['sent_at'])&&empty($i['paid_at']);
}
function billingHideInvoice(array $i,?array $liveStripe,string $kind): void {
    $id=(int)$i['id'];
    if(billingHidden($id,true)!==null)throw new DomainException('Invoice is already removed from the current ledger.');
    if($kind==='deleted'){
        if(!billingCanDeleteDraft($i,$liveStripe))throw new DomainException('Only unsent drafts without a live payment link or reservation can be deleted. Resolve the payment link or void the invoice first.');
        // Void while in trash so even a stale request cannot create a live link.
        // Keep the period and audit history; restoration reopens this same draft.
        query("UPDATE bps_billing_invoices SET status='void',voided_at=UTC_TIMESTAMP() WHERE id=?",$id);
    }elseif($kind==='archived'){
        if(!in_array($i['status'],['sent','paid','void'],true))throw new DomainException('Archive sent, paid or void invoices only. Resolve uncertain or sending invoices first.');
    }else throw new DomainException('Unknown removal action.');
    query('INSERT INTO bps_billing_hidden(invoice,kind,hidden_at) VALUES(?,?,UTC_TIMESTAMP())',$id,$kind);
    billingEvent($id,$kind==='deleted'?'draft_deleted':'invoice_archived');
}
function billingRestoreInvoice(array $i,?array $liveStripe): string {
    $id=(int)$i['id'];$kind=billingHidden($id,true);
    if(!$kind)throw new DomainException('Invoice is already in the current ledger.');
    if($kind==='deleted'){
        if($i['status']!=='void'||$liveStripe||$i['payment_url']!==''||$i['attempted_at']||$i['sent_at']||$i['paid_at'])throw new DomainException('This draft changed after deletion. Review its payment history before restoring.');
        query("UPDATE bps_billing_invoices SET status='draft',voided_at=NULL WHERE id=?",$id);
    }
    query('DELETE FROM bps_billing_hidden WHERE invoice=?',$id);
    billingEvent($id,$kind==='deleted'?'draft_restored':'invoice_unarchived');
    return $kind;
}
