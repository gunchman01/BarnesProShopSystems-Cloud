<?php
declare(strict_types=1);
ini_set('display_errors','0');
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
    $hash=hash('sha256',$token,true);
    $s=$db->prepare('SELECT destination FROM campaign_test_links WHERE token_hash=? AND created>UTC_TIMESTAMP()-INTERVAL 30 DAY AND (accepted=1 OR EXISTS(SELECT 1 FROM campaign_delivery d WHERE d.shop=campaign_test_links.shop AND d.message_id=campaign_test_links.message_id))');
    $s->execute([$hash]);
    $url=$s->fetchColumn();
    if(!$url||!campaignUrl($url))unavailableLink();
}catch(Throwable $e){unavailableLink();}
$purpose=($_SERVER['HTTP_SEC_PURPOSE']??'').' '.($_SERVER['HTTP_PURPOSE']??'');
if($_SERVER['REQUEST_METHOD']==='GET'&&!preg_match('/prefetch|prerender/i',$purpose)){
    try{
        $db->prepare('UPDATE campaign_test_links SET clicks=clicks+1,last_click=UTC_TIMESTAMP() WHERE token_hash=?')->execute([$hash]);
    }catch(Throwable $e){error_log('Campaign test counter unavailable');}
}
header('Location: '.$url,true,302);
exit;
