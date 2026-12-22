<?php
declare(strict_types=1);
ini_set('display_errors','0');
header("Cache-Control: private, no-store, max-age=0");
header("X-LiteSpeed-Cache-Control: no-cache");
header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Robots-Tag: noindex, nofollow');
if(!in_array($_SERVER['HTTPS']??'',['on','1'],true)){
 http_response_code(403);
 exit('HTTPS required. Open https://updates.barnesproshopsystems.com/download/');
}
$manifest=require __DIR__.'/release.php';
require __DIR__.'/verify.php';
$directory=dirname(__DIR__,2).'/barnes-private/installers/'.$version;
$available=[];
foreach($builds as $id=>[$name,$size]){
 $folder=isset($priorVersions[$id])?dirname($directory).'/'.$priorVersions[$id]:$directory;
 $file=$folder.'/'.$name;
 if(!is_link($file)&&is_file($file)&&is_readable($file)&&filesize($file)===$size)$available[$id]=$file;
}
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','HEAD','POST'],true)){
 header('Allow: GET, HEAD, POST');http_response_code(405);exit;
}
if($method==='GET'&&isset($_GET['availability'])){
 header('Content-Type: application/json; charset=utf-8');
 header('Access-Control-Allow-Origin: *');
 $platforms=[];
 foreach($builds as $id=>$build){
  $platforms[$id]=['version'=>$priorVersions[$id]??$version,'bytes'=>$build[1],'available'=>isset($available[$id])];
 }
 exit(json_encode(['version'=>$version,'notes'=>$manifest['notes']??'','platforms'=>$platforms],JSON_THROW_ON_ERROR));
}
$error='';
$choice=array_key_first($available);
if($method==='GET'&&isset($_GET['platform'])&&is_string($_GET['platform'])&&isset($builds[$_GET['platform']])){
 $choice=$_GET['platform'];
 if(!isset($available[$choice]))$error='That installer is currently unavailable. Contact Barnes support for your platform.';
}
if($method==='POST'){
 $input=$_POST['key']??null;
 $id=$_POST['platform']??null;
 $code=is_string($input)?strtoupper(trim($input)):'';
 if(isset($_SERVER['HTTP_ORIGIN'])&&$_SERVER['HTTP_ORIGIN']!=='https://updates.barnesproshopsystems.com'){
  http_response_code(403);exit('Open https://updates.barnesproshopsystems.com/download/ directly in your browser, refresh the page and retry.');
 }
 if(!is_string($id)||!isset($available[$id])){
  http_response_code(404);
  $error='That installer is unavailable. Choose an available version or contact Greg.';
 }elseif(!preg_match('/^BPS-[A-F0-9]{32}$/D',$code)){
  $choice=$id;
  http_response_code(400);
  $error='Enter the entire key, including BPS- and all 32 characters after it.';
 }else{
  $choice=$id;
  try{$status=checkInvitation($code,$version);}catch(Throwable){$status=503;}
  if($status===200){
   $stream=@fopen($available[$id],'rb');
   if($stream&&fstat($stream)['size']===$builds[$id][1]){
    if(isset($builds[$id][4])){
     $hash=hash_init('sha256');
     hash_update_stream($hash,$stream);
     if(!hash_equals($builds[$id][4],hash_final($hash))||!rewind($stream)){
      http_response_code(503);exit('Installer verification failed. Contact Barnes support.');
     }
    }
    @set_time_limit(0);
    @ini_set('zlib.output_compression','0');
    while(ob_get_level()>0){if(!@ob_end_clean())break;}
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="'.$builds[$id][0].'"');
    header('Content-Length: '.$builds[$id][1]);
    header('Accept-Ranges: none');
    fpassthru($stream);
    fclose($stream);
    exit;
   }
   $status=503;
  }
  http_response_code($status);
  $error=match($status){
   403=>'Check your invitation. Keys expire after 48 hours and stop working here after activation. Contact Greg for help.',
   409=>'Shop setup is still pending. Ask Greg to check your cloud connection.',
   429=>'Please wait a minute before trying again.',
   default=>'We couldn’t verify your invitation right now. Please try again shortly.'
  };
 }
}
function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
require __DIR__.'/page.php';
