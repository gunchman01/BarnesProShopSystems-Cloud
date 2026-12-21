<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");
function stop(int $status,string $text):never{http_response_code($status);exit($text);}
set_exception_handler(function(Throwable $e){
 error_log('BPS licensing '.get_class($e).' at '.basename($e->getFile()).' line '.$e->getLine());
 stop(503,'Licensing unavailable. Check the private configuration, server log and database.');
});
$cfg=require __DIR__.'/license-config.php';
if(!in_array($_SERVER['HTTPS']??'',['on','1'],true)&&!(
 ($_SERVER['HTTP_X_FORWARDED_PROTO']??'')==='https'&&filter_var($_SERVER['REMOTE_ADDR']??'',FILTER_VALIDATE_IP)&&
 in_array($_SERVER['REMOTE_ADDR'],$cfg['proxies']??[],true)))stop(403,'Trusted HTTPS required.');
if(!extension_loaded('sodium')||!preg_match('/^[a-f0-9]{64}$/D',$cfg['seed']??'')||!preg_match('/^[a-f0-9]{64}$/D',$cfg['admin_hash']??''))stop(503,'Check private configuration and PHP sodium.');
$db=new PDO('mysql:host=localhost;dbname=barnesps_management;charset=utf8mb4','barnesps_management',$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function query(string $q,...$args):PDOStatement{global $db;$st=$db->prepare($q);$st->execute($args);return $st;}
function audit(int $shop,string $event):void{query('INSERT INTO pilot_audit(shop,event,occurred) VALUES(?,?,UTC_TIMESTAMP())',$shop,$event);}
function active(array $s):bool{return (bool)$s['enabled']&&(!$s['expires']||$s['expires']>=gmdate('Y-m-d'));}
