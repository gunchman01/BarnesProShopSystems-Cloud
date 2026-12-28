<?php
declare(strict_types=1);
require_once __DIR__.'/support-media.php';
// All writes occur through authenticated owner/shop controllers. No billing or license mutations.
function supportReady(): bool {
    try{query('SELECT id FROM bps_support_tickets LIMIT 1');query('SELECT id FROM bps_support_messages LIMIT 1');return true;}
    catch(PDOException $err){return false;}
}
function supportCategories(): array {return ['support'=>'Support question','bug'=>'Software problem','enhancement'=>'Enhancement request'];}
function supportStatuses(): array {return ['open'=>'Open','in_progress'=>'In progress','waiting_customer'=>'Waiting for shop','resolved'=>'Resolved','closed'=>'Closed'];}
function supportPriorities(): array {return ['low'=>'Low','normal'=>'Normal','high'=>'High','urgent'=>'Urgent'];}
function supportNumber(int $id): string {return 'BPS-S'.str_pad((string)$id,6,'0',STR_PAD_LEFT);}
function supportText(string $v,int $max,bool $single=false): string {
    $v=trim(str_replace(["\r\n","\r"],"\n",$v));
    if($v===''||strlen($v)>$max||!preg_match('//u',$v)||preg_match('/[\x00-\x08\x0b-\x1f\x7f]/',$v)||($single&&strpbrk($v,"\t\n")!==false))
        throw new DomainException($single?'Enter a single-line subject (up to 160 bytes).':'Enter a message up to 8,000 bytes.');
    return $v;
}
function supportKey(string $key): void {
    if(!preg_match('/^[a-f0-9]{64}$/D',$key))throw new DomainException('Refresh the support form and try again.');
}
// Every shop operation verifies the current approved email and non-archived shop.
// Lock the parent before checking grant/profile on writes, consistent with billing.
function supportShop(int $shop,?string $email,bool $lock=false): array {
    $s=query('SELECT id,name FROM pilot_shops WHERE id=?'.($lock?' FOR UPDATE':''),$shop)->fetch();
    if(!$s||query('SELECT shop FROM pilot_archive WHERE shop=?',$shop)->fetchColumn())throw new DomainException('Shop unavailable.');
    if($email!==null){
        $email=strtolower(trim($email));
        $g=query('SELECT email,enabled FROM bps_billing_portal_access WHERE shop=?'.($lock?' FOR UPDATE':''),$shop)->fetch();
        $p=query('SELECT email FROM bps_billing_profiles WHERE shop=?'.($lock?' FOR UPDATE':''),$shop)->fetch();
        if(!$g||!$g['enabled']||!$p||$g['email']!==$email||strtolower($p['email'])!==$email)
            throw new DomainException('Shop unavailable.');
    }
    return $s;
}
function supportCreate(int $shop,?string $email,string $category,string $subject,string $body,string $key,?string $image=null): int {
    global $db;
    $subject=supportText($subject,160,true);$body=supportText($body,8000);supportKey($key);
    if(!isset(supportCategories()[$category]))throw new DomainException('Choose a support category.');
    $actor=$email===null?'admin':'shop';$email=$email===null?null:strtolower(trim($email));
    $db->beginTransaction();
    try{
        $s=supportShop($shop,$email,true);
        $existing=query('SELECT * FROM bps_support_tickets WHERE request_key=? FOR UPDATE',$key)->fetch();
        if($existing){
            $first=query('SELECT body FROM bps_support_messages WHERE ticket=? AND request_key=?',$existing['id'],$key)->fetchColumn();
            if((int)$existing['shop']!==$shop||$existing['created_by']!==$actor||$existing['creator_email']!==$email||$existing['category']!==$category||$existing['subject']!==$subject||$first!==$body)throw new DomainException('This request has already been used. Refresh the form.');
            supportAttachmentReplay((int)query('SELECT id FROM bps_support_messages WHERE request_key=?',$key)->fetchColumn(),$image);
            $db->commit();return (int)$existing['id'];
        }
        if($email!==null&&(int)query("SELECT COUNT(*) FROM bps_support_tickets WHERE shop=? AND created_by='shop' AND created_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR)",$shop)->fetchColumn()>=10)throw new DomainException('Too many new requests. Please add to an existing ticket or try again later.');
        query('INSERT INTO bps_support_tickets(shop,shop_name,subject,category,created_by,creator_email,request_key,created_at,updated_at,last_public_actor) VALUES(?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),?)',$shop,$s['name'],$subject,$category,$actor,$email,$key,$actor);
        $id=(int)$db->lastInsertId();
        query("INSERT INTO bps_support_messages(ticket,actor,kind,body,request_key,created_at) VALUES(?,?,'public',?,?,UTC_TIMESTAMP())",$id,$actor,$body,$key);
        supportAttach((int)$db->lastInsertId(),$image);
        $db->commit();return $id;
    }catch(Throwable $err){if($db->inTransaction())$db->rollBack();throw $err;}
}
function supportRead(int $id,?string $email,?int $shop=null): ?array {
    if($email===null)return query('SELECT * FROM bps_support_tickets WHERE id=?',$id)->fetch()?:null;
    if(!$shop)return null;
    return query("SELECT t.* FROM bps_support_tickets t JOIN pilot_shops s ON s.id=t.shop JOIN bps_billing_portal_access g ON g.shop=s.id AND g.enabled=1 JOIN bps_billing_profiles p ON p.shop=s.id AND LOWER(p.email)=g.email LEFT JOIN pilot_archive a ON a.shop=s.id WHERE t.id=? AND t.shop=? AND g.email=? AND a.shop IS NULL",$id,$shop,strtolower(trim($email)))->fetch()?:null;
}
function supportMessages(int $id,?string $email,?int $shop=null,int $page=1): array {
    $page=max(1,min(2000,$page));$offset=($page-1)*50;
    if($email===null)return query('SELECT m.* FROM bps_support_messages m WHERE m.ticket=? ORDER BY m.id DESC LIMIT 50 OFFSET '.$offset,$id)->fetchAll();
    return query("SELECT m.id,m.actor,m.kind,m.body,m.created_at FROM bps_support_messages m JOIN bps_support_tickets t ON t.id=m.ticket JOIN pilot_shops s ON s.id=t.shop JOIN bps_billing_portal_access g ON g.shop=s.id AND g.enabled=1 JOIN bps_billing_profiles p ON p.shop=s.id AND LOWER(p.email)=g.email LEFT JOIN pilot_archive a ON a.shop=s.id WHERE t.id=? AND t.shop=? AND g.email=? AND a.shop IS NULL AND m.kind<>'internal' ORDER BY m.id DESC LIMIT 50 OFFSET ".$offset,$id,$shop??0,strtolower(trim($email)))->fetchAll();
}
function supportReply(int $id,int $shop,?string $email,string $body,string $key,bool $internal=false,?string $image=null): void {
    global $db;
    $body=supportText($body,8000);supportKey($key);$actor=$email===null?'admin':'shop';
    if($internal&&$actor!=='admin')throw new DomainException('Internal notes are administrator only.');
    if($internal&&$image!==null)throw new DomainException('Screenshots are allowed only in public messages.');
    $kind=$internal?'internal':'public';
    $db->beginTransaction();
    try{
        if($email!==null)supportShop($shop,$email,true);
        $t=query('SELECT * FROM bps_support_tickets WHERE id=? FOR UPDATE',$id)->fetch();
        if(!$t||($email!==null&&(int)$t['shop']!==$shop))throw new DomainException('Ticket unavailable.');
        $prior=query('SELECT id,ticket,actor,kind,body FROM bps_support_messages WHERE request_key=? FOR UPDATE',$key)->fetch();
        if($prior){
            if((int)$prior['ticket']!==$id||$prior['actor']!==$actor||$prior['kind']!==$kind||$prior['body']!==$body)throw new DomainException('This request has already been used. Refresh the form.');
            supportAttachmentReplay((int)$prior['id'],$image);
            $db->commit();return;
        }
        if($t['status']==='closed'&&!$internal)throw new DomainException('This ticket is closed. Open a new request or contact BPS.');
        if($email!==null&&(int)query("SELECT COUNT(*) FROM bps_support_messages m JOIN bps_support_tickets t ON t.id=m.ticket WHERE t.shop=? AND m.actor='shop' AND m.created_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR)",$shop)->fetchColumn()>=40)throw new DomainException('Too many replies. Please try again later.');
        query('INSERT INTO bps_support_messages(ticket,actor,kind,body,request_key,created_at) VALUES(?,?,?,?,?,UTC_TIMESTAMP())',$id,$actor,$kind,$body,$key);
        supportAttach((int)$db->lastInsertId(),$image);
        if($internal)query('UPDATE bps_support_tickets SET updated_at=UTC_TIMESTAMP() WHERE id=?',$id);
        else{
            $status=$actor==='shop'&&in_array($t['status'],['waiting_customer','resolved'],true)?'open':$t['status'];
            query('UPDATE bps_support_tickets SET status=?,last_public_actor=?,updated_at=UTC_TIMESTAMP() WHERE id=?',$status,$actor,$id);
        }
        $db->commit();
    }catch(Throwable $err){if($db->inTransaction())$db->rollBack();throw $err;}
}
function supportUpdate(int $id,string $status,string $priority,string $key): void {
    global $db;supportKey($key);
    if(!isset(supportStatuses()[$status])||!isset(supportPriorities()[$priority]))throw new DomainException('Choose a valid status and priority.');
    $db->beginTransaction();
    try{
        $t=query('SELECT * FROM bps_support_tickets WHERE id=? FOR UPDATE',$id)->fetch();
        if(!$t)throw new DomainException('Ticket unavailable.');
        if(query('SELECT id FROM bps_support_messages WHERE request_key=?',$key)->fetchColumn())throw new DomainException('This update was already submitted. Refresh the ticket.');
        if($status!==$t['status']||$priority!==$t['priority']){
            if($status!==$t['status'])query("INSERT INTO bps_support_messages(ticket,actor,kind,body,request_key,created_at) VALUES(?,'admin','status',?,?,UTC_TIMESTAMP())",$id,'Status changed to '.supportStatuses()[$status].'.',$key);
            else query("INSERT INTO bps_support_messages(ticket,actor,kind,body,request_key,created_at) VALUES(?,'admin','internal',?,?,UTC_TIMESTAMP())",$id,'Priority changed to '.supportPriorities()[$priority].'.',$key);
            query('UPDATE bps_support_tickets SET status=?,priority=?,updated_at=UTC_TIMESTAMP() WHERE id=?',$status,$priority,$id);
        }
        $db->commit();
    }catch(Throwable $err){if($db->inTransaction())$db->rollBack();throw $err;}
}
function supportList(?string $email,?int $shop,string $status,string $category,string $search,int $page): array {
    $args=[];$from=' FROM bps_support_tickets t';$w=[];
    if($email!==null){
        $from.=" JOIN pilot_shops s ON s.id=t.shop JOIN bps_billing_portal_access g ON g.shop=s.id AND g.enabled=1 JOIN bps_billing_profiles p ON p.shop=s.id AND LOWER(p.email)=g.email LEFT JOIN pilot_archive a ON a.shop=s.id";
        $w[]='t.shop=? AND g.email=? AND a.shop IS NULL';$args[]=$shop??0;$args[]=strtolower(trim($email));
    }elseif($shop){$w[]='t.shop=?';$args[]=$shop;}
    if($status==='unresolved')$w[]="t.status IN ('open','in_progress','waiting_customer')";
    elseif(isset(supportStatuses()[$status])){$w[]='t.status=?';$args[]=$status;}
    if(isset(supportCategories()[$category])){$w[]='t.category=?';$args[]=$category;}
    if($search!==''){$search=substr($search,0,160);$w[]='(t.subject LIKE ? OR t.shop_name LIKE ?)';$args[]='%'.$search.'%';$args[]='%'.$search.'%';}
    $where=$w?' WHERE '.implode(' AND ',$w):'';
    $total=(int)query('SELECT COUNT(*)'.$from.$where,...$args)->fetchColumn();
    $page=max(1,min($page,(int)ceil($total/50)?:1,2000));$offset=($page-1)*50;
    $rows=query('SELECT t.id,t.shop,t.shop_name,t.subject,t.category,t.status,t.priority,t.updated_at,t.last_public_actor'.$from.$where." ORDER BY FIELD(t.priority,'urgent','high','normal','low'),t.updated_at DESC,t.id DESC LIMIT 50 OFFSET ".$offset,...$args)->fetchAll();
    return ['rows'=>$rows,'total'=>$total,'page'=>$page];
}
