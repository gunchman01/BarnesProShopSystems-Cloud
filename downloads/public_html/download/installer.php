<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: no-store, private');
header('X-LiteSpeed-Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');
header('Content-Type: text/plain; charset=utf-8');
function rejectUpdate(int $status,string $message):never{http_response_code($status);exit($message);}
if(!in_array($_SERVER['HTTPS']??'',['on','1'],true)||$_SERVER['REQUEST_METHOD']!=='POST')rejectUpdate(403,'Use HTTPS and POST.');
if(isset($_SERVER['HTTP_ORIGIN'])&&$_SERVER['HTTP_ORIGIN']!=='https://updates.barnesproshopsystems.com')rejectUpdate(403,'Open the upgrade page directly.');
$json=str_starts_with($_SERVER['CONTENT_TYPE']??'','application/json');
$data=$json?json_decode(file_get_contents('php://input',false,null,0,1025),true,4):$_POST;
$ticket=$data['ticket']??null;
$platform=$data['platform']??'';
if(!is_string($ticket)||strlen($ticket)>200||!is_string($platform)||strlen($platform)>12)rejectUpdate(400,'Check the upgrade link.');
require __DIR__.'/release.php';
$ch=curl_init('https://admin.barnesproshopsystems.com/license.php');
curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode(['action'=>'verifyUpdate','ticket'=>$ticket,'platform'=>$platform]),
 CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>12,
 CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_RETURNTRANSFER=>true]);
$body=curl_exec($ch);
$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
if($status===403)rejectUpdate(403,'This download has expired or access has changed. Request a fresh link or check for updates again.');
$answer=json_decode((string)$body,true,5);
if($status!==200||($answer['version']??null)!==$version||!isset($builds[$answer['platform']??'']))rejectUpdate(503,'Update service unavailable. Retry later.');
$build=$builds[$answer['platform']];
if($answer['build']!==$build||!isset($build[4]))rejectUpdate(503,'Release configuration mismatch.');
[$name,$size]=$build;
$file=dirname(__DIR__,2).'/barnes-private/installers/'.$version.'/'.$name;
$stream=!is_link($file)&&is_file($file)?@fopen($file,'rb'):false;
if(!$stream||fstat($stream)['size']!==$size)rejectUpdate(503,'Installer missing or incomplete. Contact Barnes support.');
$hash=hash_init('sha256');
hash_update_stream($hash,$stream);
if(!hash_equals($build[4],hash_final($hash))||!rewind($stream))rejectUpdate(503,'Installer verification failed. Contact Barnes support.');
@set_time_limit(0);
@ini_set('zlib.output_compression','0');
while(ob_get_level()>0){if(!@ob_end_clean())break;}
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="'.$name.'"');
header('Content-Length: '.$size);
fpassthru($stream);
fclose($stream);
