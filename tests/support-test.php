<?php
declare(strict_types=1);
require __DIR__.'/../licensing/barnes-private/support.php';
require __DIR__.'/../licensing/barnes-private/support-notifications.php';
$db=new PDO('mysql:host=127.0.0.1;dbname=barnesps_management;charset=utf8mb4','billing_test','billing_test',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function query(string $sql,...$args):PDOStatement{global $db;$s=$db->prepare($sql);$s->execute($args);return $s;}
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL: '.$label);echo "PASS: $label\n";}
function rejects(callable $f,string $label):void{try{$f();}catch(DomainException $err){check(true,$label);return;}throw new RuntimeException('FAIL: '.$label);}
function supportTestKey():string{return bin2hex(random_bytes(32));}
function fixture(string $name,string $email):int{
    global $db;
    query('INSERT INTO pilot_shops(name) VALUES(?)',$name);$id=(int)$db->lastInsertId();
    query("INSERT INTO bps_billing_profiles(shop,email,next_date,anchor_day,terms_days,enabled,updated_at) VALUES(?,?,UTC_DATE(),1,0,1,UTC_TIMESTAMP())",$id,$email);
    query('INSERT INTO bps_billing_portal_access(shop,email,enabled,updated_at) VALUES(?,?,1,UTC_TIMESTAMP())',$id,$email);
    return $id;
}
check(supportReady(),'Support tables are installed');
$a=fixture('Support fixture A','support-a@example.com');$b=fixture('Support fixture B','support-b@example.com');
$ea='support-a@example.com';$eb='support-b@example.com';$key=supportTestKey();
$before=(int)query('SELECT COUNT(*) FROM bps_billing_invoices')->fetchColumn();
$id=supportCreate($a,$ea,'enhancement','Improve drill sheet',"Please add a new field.\nThank you.",$key);
check(supportCreate($a,$ea,'enhancement','Improve drill sheet',"Please add a new field.\nThank you.",$key)===$id,'Duplicate submission returns original ticket');
rejects(fn()=>supportCreate($a,$ea,'enhancement','Different subject','Different body',$key),'Same request key cannot create another ticket');
rejects(fn()=>supportCreate($a,$eb,'support','Wrong shop','Denied',supportTestKey()),'Other shop cannot create ticket for this shop');
rejects(fn()=>supportCreate($a,$ea,'invalid','Bad category','No',supportTestKey()),'Invalid category rejected');
rejects(fn()=>supportCreate($a,$ea,'support',"bad\nsubject",'No',supportTestKey()),'Multiline subject rejected');
rejects(fn()=>supportCreate($a,$ea,'support','Long','x'.str_repeat('a',8000),supportTestKey()),'Oversize message rejected');
check(supportRead($id,$ea,$a)!==null&&supportRead($id,$eb,$a)===null&&supportRead($id,$ea,$b)===null,'Ticket visibility isolated by current grant and shop');
check(supportList($eb,$b,'all','','',1)['total']===0,'Other shop queue empty');
rejects(fn()=>supportReply($id,$b,$eb,'Wrong shop',supportTestKey()),'Cross-shop reply blocked');
rejects(fn()=>supportReply($id,$a,$ea,'Internal',supportTestKey(),true),'Shop cannot send internal note');
$noteKey=supportTestKey();supportReply($id,$a,null,'Internal cost estimate',$noteKey,true);
check(count(supportMessages($id,null))===2&&count(supportMessages($id,$ea,$a))===1,'Internal note visible to BPS only');
check(supportMessages($id,$eb,$a)===[],'Cross-shop history blocked');
$replyKey=supportTestKey();supportReply($id,$a,null,'Can you share the software version?',$replyKey);
supportReply($id,$a,null,'Can you share the software version?',$replyKey);
check(count(supportMessages($id,$ea,$a))===2,'Public reply visible exactly once');
supportUpdate($id,'waiting_customer','high',supportTestKey());
check(supportRead($id,$ea,$a)['status']==='waiting_customer','Status update visible to shop');
supportReply($id,$a,$ea,'Version 0.7.0-beta',supportTestKey());
check(supportRead($id,$ea,$a)['status']==='open','Shop reply reopens waiting ticket');
supportUpdate($id,'resolved','normal',supportTestKey());
supportReply($id,$a,$ea,'Still seeing the problem',supportTestKey());
check(supportRead($id,$ea,$a)['status']==='open','Reply reopens resolved ticket');
supportUpdate($id,'closed','normal',supportTestKey());
rejects(fn()=>supportReply($id,$a,$ea,'Closed reply',supportTestKey()),'Closed ticket blocks shop reply');
supportReply($id,$a,null,'Internal closed note',supportTestKey(),true);
check(supportList(null,null,'closed','enhancement','Improve drill',1)['total']===1,'Admin queue supports filters');
query('UPDATE bps_billing_portal_access SET enabled=0 WHERE shop=?',$a);
check(supportRead($id,$ea,$a)===null&&supportMessages($id,$ea,$a)===[],'Revoked grant prevents further reads');
rejects(fn()=>supportReply($id,$a,$ea,'Revoked',supportTestKey()),'Revoked grant prevents writes');
query('UPDATE bps_billing_portal_access SET enabled=1 WHERE shop=?',$a);
query("UPDATE bps_billing_profiles SET email='changed@example.com' WHERE shop=?",$a);
check(supportRead($id,$ea,$a)===null,'Changed billing email invalidates former grant');
query('UPDATE bps_billing_profiles SET email=? WHERE shop=?',$ea,$a);
query('INSERT INTO pilot_archive(shop,archived_utc,confirmation) VALUES(?,UTC_TIMESTAMP(),?)',$a,bin2hex(random_bytes(16)));
check(supportRead($id,$ea,$a)===null&&supportRead($id,null)!==null,'Archived history admin only');
rejects(fn()=>supportCreate($a,$ea,'support','Archived','Not allowed',supportTestKey()),'Archived shop cannot create tickets');
$id2=supportCreate($b,null,'bug','Phone request','Logged by BPS',supportTestKey());
check(supportRead($id2,$eb,$b)!==null,'Admin can log customer request');
check((int)query('SELECT COUNT(*) FROM bps_billing_invoices')->fetchColumn()===$before,'Tickets never generate invoices');
supportReply($id2,$b,null,'Private staff only',supportTestKey(),true);
supportReply($id2,$b,$eb,'<script>alert(1)</script>',supportTestKey());
check(supportScreenshotReady(),'Screenshot migration and GD installed');
$png=imagecreatetruecolor(10,10);ob_start();imagepng($png);$raw=ob_get_clean();imagedestroy($png);
$image=supportImage($raw);
check(getimagesizefromstring($image)[2]===IMAGETYPE_JPEG,'PNG reencoded as private JPEG');
rejects(fn()=>supportImage('<svg />'),'Reject non-raster content');
rejects(fn()=>supportImage(str_repeat('x',3145729)),'Reject oversized content');
$imageKey=supportTestKey();supportReply($id2,$b,$eb,'Screenshot attached',$imageKey,false,$image);
supportReply($id2,$b,$eb,'Screenshot attached',$imageKey,false,$image);
$mid=(int)query('SELECT id FROM bps_support_messages WHERE request_key=?',$imageKey)->fetchColumn();
check(supportAttachment($mid,$id2,$eb,$b)===$image&&supportAttachment($mid,$id2,null,null)===$image,'Shop and admin can download screenshot');
check(supportAttachment($mid,$id2,$ea,$a)===null&&supportAttachment($mid,$id,$eb,$b)===null,'Cross-shop and cross-ticket screenshot reads denied');
rejects(fn()=>supportReply($id2,$b,$eb,'Screenshot attached',$imageKey,false,$image.'x'),'Changed screenshot on replay rejected');
$cfg=['enabled'=>true,'from'=>'sender@example.com','support_notifications'=>true,'support_admin_email'=>'admin@example.com','test_recipient'=>'test@example.com'];
$sent=[];$transport=function($to,$subject,$body,$headers)use(&$sent){$sent[]=[$to,$subject,$body];return true;};
check(supportNotify($imageKey,$cfg,$transport)===' Notification submitted.'&&supportNotify($imageKey,$cfg,$transport)===''&&count($sent)===1,'Support notification sent once after commit');
check($sent[0][0]==='test@example.com'&&str_starts_with($sent[0][1],'[TEST]')&&!str_contains($sent[0][2],'Screenshot attached'),'Test notification has no private message or original recipient');
$adminKey=supportTestKey();supportReply($id2,$b,null,'Public response',$adminKey);
check(supportNotify($adminKey,$cfg,$transport)===' Notification submitted.'&&str_contains($sent[1][2],'shop-billing.php'),'Public admin reply notifies approved shop');
check(supportNotify($noteKey,$cfg,$transport)===''&&count($sent)===2,'Internal note never notifies');
function shopBillingForm(string $op):void{echo '<form method="post">';}
function stop(int $status,string $text):never{throw new RuntimeException($text);}
$_SESSION=['billing_email'=>$eb,'csrf'=>supportTestKey()];
$_SERVER['REQUEST_METHOD']='GET';$_GET=['shop'=>(string)$b,'ticket'=>(string)$id2];
$supportAdmin=false;$supportEmail=$eb;$supportShops=[['id'=>$b,'name'=>'Support fixture B']];
ob_start();require __DIR__.'/../licensing/barnes-private/support-panel.php';$html=ob_get_clean();
check(str_contains($html,'Support center')&&str_contains($html,'&lt;script&gt;alert(1)&lt;/script&gt;')&&!str_contains($html,'<script>alert(1)</script>'),'Shop portal renders escaped message text');
check(!str_contains($html,'Private staff only')&&!str_contains($html,'Add internal note'),'Shop HTML excludes internal notes and admin actions');
