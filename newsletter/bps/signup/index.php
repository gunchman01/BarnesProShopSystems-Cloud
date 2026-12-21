<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
// BEGIN BPS HTTPS
function bpsHttps(array $server, array $trusted): bool {
    if (in_array($server['HTTPS'] ?? '', ['on','1'], true)) return true;
    $peer = $server['REMOTE_ADDR'] ?? '';
    return ($server['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        && filter_var($peer, FILTER_VALIDATE_IP) !== false
        && in_array($peer, $trusted, true);
}
// END BPS HTTPS
$proxyFile = dirname(__DIR__).'/barnes-private/trusted-proxies.php';
$trusted = is_readable($proxyFile) ? require $proxyFile : [];
if(!bpsHttps($_SERVER,$trusted)){http_response_code(403);exit;}
const BASE='https://staging.tulsapickem.com/bps/signup/';
$dir='/home3/tulsapickem/barnes-private';
$owner=defined('OWNER_VIEW');
function h($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function field($k){return is_string($_POST[$k]??null)?trim($_POST[$k]):'';}
function queryDB($sql,...$params){
    global $db;
    $s=$db->prepare($sql);
    $s->execute($params);
    return $s;
}
set_exception_handler(function($e){
    http_response_code(503);
    error_log('BPS signup error '.get_class($e).' at '.$e->getLine());
    exit('Signup unavailable. Check the private folder and PHP SQLite support.');
});
if($owner){
    $config=is_file($dir.'/beta-config.php')?require $dir.'/beta-config.php':[];
    $pass=$config['password']??'';
    session_name('BARNESBETA');
    session_start(['cookie_path'=>'/bps/admin/','cookie_secure'=>true,'cookie_httponly'=>true,'cookie_samesite'=>'Strict','use_strict_mode'=>1,'use_only_cookies'=>1]);
    if(!is_string($pass)||strlen($pass)<20||($_SESSION['until']??0)<=time()||!hash_equals(hash('sha256',$pass),$_SESSION['key']??'')){
        http_response_code(403);exit('<a href="./">Sign in to Beta admin</a> then return to this page.');
    }
}
umask(0077);
$db=new PDO('sqlite:'.$dir.'/xframes-signup.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("PRAGMA busy_timeout=4000;
CREATE TABLE IF NOT EXISTS members(email TEXT PRIMARY KEY, name TEXT, shop TEXT, topics TEXT, source TEXT, active INTEGER, manage TEXT UNIQUE);
CREATE TABLE IF NOT EXISTS pending(token TEXT PRIMARY KEY,email TEXT,name TEXT,shop TEXT,topics TEXT,source TEXT,expires INTEGER);
CREATE TABLE IF NOT EXISTS history(email TEXT,event TEXT,topics TEXT,source TEXT,stamp TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE IF NOT EXISTS limits(k TEXT,t INTEGER);");
$topics=['Newsletters','Sales and specials','New ball releases','Maintenance reminders','Tournaments and events','Birthday offers'];
$shops=['Both locations','Sheridan Lanes','Broken Arrow Lanes'];
$sources=['web','facebook','instagram','qr','kiosk'];
$src=in_array($_GET['src']??'', $sources,true)?$_GET['src']:'web';
$key=is_string($_GET['key']??null)?$_GET['key']:'';
$hash=hash('sha256',$key);
$post=$_SERVER['REQUEST_METHOD']==='POST';
$msg=$error='';
$row=null;
$mode='join';
if(!$owner && isset($_GET['key'])){
    if($post)$db->exec('BEGIN IMMEDIATE');
    $row=queryDB('SELECT * FROM pending WHERE token=? AND expires>?',$hash,time())->fetch();
    $mode='confirm';
    if(!$row){
        $row=queryDB('SELECT * FROM members WHERE manage=? AND active=1',$hash)->fetch();
        $mode='manage';
    }
    if(!$row)$msg='This link has expired or was already used. Request a fresh link from the signup page.';
}
$chosen=array_values(array_filter($topics,fn($v)=>is_array($_POST['topics']??null)&&in_array($v,$_POST['topics'],true)));
$list=implode(', ',$chosen);
if(!$owner && $post && !$msg){
    if($mode==='join'){
        $email=strtolower(field('email'));
        $name=field('name');
        $shop=field('shop');
        if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>254||strlen($name)>90||!in_array($shop,$shops,true)||!$chosen||field('consent')!=='yes'||field('company')!==''){
            $error='Check your email, choose at least one topic and check the consent box.';
        }else{
            $msg='Check your inbox for a confirmation link. Allow a few minutes and check spam before trying again.';
            $db->exec('BEGIN IMMEDIATE');
            queryDB('DELETE FROM limits WHERE t<?',time()-3600);
            queryDB('DELETE FROM pending WHERE expires<=?',time());
            $ip=hash('sha256',$_SERVER['REMOTE_ADDR']??'');
            $addr=hash('sha256',$email);
            $count=fn($k)=>queryDB('SELECT COUNT(*) FROM limits WHERE k=?',$k)->fetchColumn();
            if($count($ip)<12 && $count($addr)<3 && queryDB('SELECT COUNT(*) FROM limits')->fetchColumn()<200){
                queryDB('INSERT INTO limits VALUES (?,?),(?,?)',$ip,time(),$addr,time());
                $token=bin2hex(random_bytes(32));
                $digest=hash('sha256',$token);
                queryDB('INSERT INTO pending VALUES (?,?,?,?,?,?,?)',$digest,$email,$name,$shop,$list,$src,time()+86400);
                $db->exec('COMMIT');
                $url=BASE.'?key='.$token;
                $body="XFrames staging test\nConfirm your email choices within 24 hours:\n$url\n\nKeep this link to manage preferences or unsubscribe after confirming. If you did not request this, ignore it.\n";
                if(!function_exists('mail')||!@mail($email,'Confirm your XFrames email preferences',$body)){
                    queryDB('DELETE FROM pending WHERE token=?',$digest);
                    $msg='Email delivery is unavailable. Please try later.';
                }
            }else $db->exec('COMMIT');
        }
    }else{
        $email=$row['email'];
        $event='';
        if($mode==='confirm' && field('action')==='confirm'){
            queryDB('INSERT OR REPLACE INTO members VALUES (?,?,?,?,?,1,?)',$email,$row['name'],$row['shop'],$row['topics'],$row['source'],$hash);
            $event='confirmed-v1';
            $list=$row['topics'];
            $msg='You’re subscribed. Keep your email link to update preferences or unsubscribe.';
        }elseif($mode==='manage' && field('action')==='stop'){
            queryDB('UPDATE members SET active=0,manage=NULL WHERE email=?',$email);
            $event='unsubscribed';
            $msg='You’re unsubscribed from all XFrames marketing emails.';
        }elseif($mode==='manage' && field('action')==='save' && $chosen){
            queryDB('UPDATE members SET topics=? WHERE email=?',$list,$email);
            $event='updated';
            $msg='Your email preferences have been saved.';
        }else $error='Choose at least one topic or unsubscribe.';
        if($event){
            queryDB('DELETE FROM pending WHERE email=?',$email);
            queryDB('INSERT INTO history(email,event,topics,source) VALUES (?,?,?,?)',$email,$event,$list,$row['source']);
        }
    }
}
if(!$owner && $post && isset($_GET['key']))$db->exec('COMMIT');
?>
<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>XFrames • Email club</title>
<style>
*{box-sizing:border-box}body{background:radial-gradient(ellipse at top left,#18445a,#091628 65%);min-height:100vh;margin:0;color:#f6f9ff;font:16px/1.5 system-ui;padding:5vh 14px}main{max-width:640px;background:#11243b;border:1px solid #31506b;border-radius:22px;margin:auto;padding:clamp(18px,5vw,38px);overflow-wrap:anywhere}header,b,a{color:#6df0d1}header{font-weight:850;letter-spacing:.12em;font-size:13px}h1{font-size:clamp(30px,6vw,44px);line-height:1.08;margin:22px 0 12px;letter-spacing:-.04em}p,small{color:#b8cce1}label{display:block;margin:12px 0}input,select,button{font:inherit;color:inherit;background:#09192e;border:1px solid #405c76;border-radius:9px;padding:12px;width:100%;margin-top:5px}input[type=checkbox]{accent-color:#6df0d1;width:19px;height:19px;vertical-align:middle;margin:0 8px 2px 0}fieldset{margin:20px 0;padding:8px 16px;border:1px solid #38526c;border-radius:12px}button{background:#6df0d1;color:#081a2d;font-weight:bold;cursor:pointer;margin:12px 0}.stop{background:none;color:#ffbab4}article{padding:12px 0;border-bottom:1px solid #405c76}img{width:180px;image-rendering:pixelated}
</style>
<main><header>XFRAMES &nbsp; / &nbsp; STAGING TEST</header>
<?php if($owner): ?>
<h1>Email club</h1>
<p>Active subscribers by signup source. Select a source for its share link.</p>
<?php foreach($sources as $s): ?><article><a href="<?=BASE?>?src=<?=$s?>"><?=$s?></a> · <?=queryDB('SELECT COUNT(*) FROM members WHERE active=1 AND source=?',$s)->fetchColumn()?></article><?php endforeach ?>
<?php $qr='data:image/png;base64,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'; ?>
<p><a href="<?=$qr?>" download="xframes-signup.png">Download signup QR code</a></p><img src="<?=$qr?>" alt="XFrames signup">
<h2>Active subscribers</h2>
<?php foreach(queryDB('SELECT * FROM members WHERE active=1 ORDER BY email') as $m): ?><article><b><?=h($m['email'])?></b><br><?=h($m['name'].' · '.$m['shop'])?><br><?=h($m['topics'])?></article><?php endforeach ?>
<?php elseif($msg): ?><h1>Email club</h1><p><?=h($msg)?></p><a href="./">Back to signup</a>
<?php else: ?>
<h1><?=['join'=>'Stay in the loop.','confirm'=>'Confirm your choices','manage'=>'Email preferences'][$mode]?></h1>
<?php if($error): ?><strong role="alert" style="color:#ffb9b9"><?=h($error)?></strong><?php endif ?>
<form method="post">
<?php if($mode==='confirm'): ?>
<p><?=h($row['shop'].' · '.$row['topics'])?></p>
<button name="action" value="confirm">Confirm my subscription</button>
<?php else: if($mode==='join'): ?>
<p>Get updates from Sheridan Lanes and Broken Arrow Lanes. Pick only the emails you want.</p>
<label>First name (optional)<input name="name" maxlength="90" autocomplete="given-name" value="<?=h(field('name'))?>"></label>
<label>Email address<input type="email" name="email" required maxlength="254" autocomplete="email" value="<?=h(field('email'))?>"></label>
<div hidden><input name="company" tabindex="-1" autocomplete="off"></div>
<label>Preferred shop<select name="shop"><?php foreach($shops as $shop): ?><option <?=field('shop')===$shop?'selected':''?>><?=$shop?></option><?php endforeach ?></select></label>
<?php endif ?>
<fieldset><legend>What interests you?</legend>
<?php foreach($topics as $topic): ?><label><input type="checkbox" name="topics[]" value="<?=$topic?>" <?=in_array($topic,$post?$chosen:explode(', ',$row['topics']??''),true)?'checked':''?>><?=$topic?></label><?php endforeach ?>
</fieldset>
<?php if($mode==='join'): ?>
<label><input type="checkbox" name="consent" value="yes" required>I agree to receive the selected emails from XFrames. I can unsubscribe anytime.</label>
<button>Send my confirmation link</button>
<small>Use a test address you control. We store your preferences and signup source for this staging test. No shop account required.</small>
<?php else: ?><button name="action" value="save">Save preferences</button><button class="stop" name="action" value="stop">Unsubscribe from all</button><?php endif; endif ?>
</form><?php endif ?></main></html>
