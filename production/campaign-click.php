<?php
declare(strict_types=1);
ini_set('display_errors','0');
$start=hrtime(true);
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('Content-Type: text/plain; charset=utf-8');
function unavailableLink():never{
    http_response_code(404);
    exit('This link is unavailable or has expired.');
}
$token=$_GET['t']??null;
if(!in_array($_SERVER['HTTPS']??'',['1','on'],true)
    ||!in_array($_SERVER['REQUEST_METHOD'],['HEAD','GET'],true)
    ||count($_GET)!==1||!is_string($token)||!preg_match('/^[a-f0-9]{48}$/D',$token))unavailableLink();
try{
    $private=dirname(__DIR__).'/barnes-private/';
    require_once $private.'campaign-email.php';
    $cfg=require $private.'production.php';
    $db=new PDO('mysql:host=localhost;dbname=barnesps_management;charset=utf8mb4','barnesps_management',$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $connected=hrtime(true);
    $hash=hash('sha256',$token,true);
    $s=$db->prepare('SELECT destination FROM campaign_test_links WHERE token_hash=? AND created>UTC_TIMESTAMP()-INTERVAL 30 DAY AND (accepted=1 OR EXISTS(SELECT 1 FROM campaign_outbox o WHERE o.shop=campaign_test_links.shop AND o.message_id=campaign_test_links.message_id) OR EXISTS(SELECT 1 FROM campaign_delivery d WHERE d.shop=campaign_test_links.shop AND d.message_id=campaign_test_links.message_id))');
    $s->execute([$hash]);
    $url=$s->fetchColumn();
    if(!$url||!campaignUrl($url))unavailableLink();
}catch(Throwable $e){unavailableLink();}
$resolved=hrtime(true);
$purpose=($_SERVER['HTTP_SEC_PURPOSE']??'').' '.($_SERVER['HTTP_PURPOSE']??'');
if($_SERVER['REQUEST_METHOD']==='GET'&&!preg_match('/prefetch|prerender/i',$purpose)){
    try{
        // Do not make the reader wait for a long analytics row lock.
        $db->exec('SET SESSION innodb_lock_wait_timeout=1');
        $db->prepare('UPDATE campaign_test_links SET clicks=clicks+1,last_click=UTC_TIMESTAMP() WHERE token_hash=?')->execute([$hash]);
    }catch(Throwable $e){error_log('Campaign test counter unavailable');}
}
$done=hrtime(true);
header(sprintf('Server-Timing: setup;dur=%.2F, lookup;dur=%.2F, counter;dur=%.2F, total;dur=%.2F',
    ($connected-$start)/1e6,($resolved-$connected)/1e6,($done-$resolved)/1e6,($done-$start)/1e6));
if($done-$start>500000000){
    error_log(sprintf('Slow campaign redirect in ms setup=%d lookup=%d counter=%d',
        ($connected-$start)/1e6,($resolved-$connected)/1e6,($done-$resolved)/1e6));
}
header('Location: '.$url,true,302);
exit;
