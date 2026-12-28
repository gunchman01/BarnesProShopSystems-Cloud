<?php
declare(strict_types=1);
require dirname(__DIR__).'/barnes-private/portal.php';
if($_SERVER['REQUEST_METHOD']!=='POST')stop(405,'POST required');
if(!str_starts_with($_SERVER['CONTENT_TYPE']??'','application/json'))stop(415,'JSON required');
$a=json_decode(file_get_contents('php://input',false,null,0,2049),true,5);
$op=$a['action']??'license';
$software=dirname(__DIR__).'/barnes-private/software.php';
$release=[];
if(is_readable($software)){
 require_once $software;
 $release=softwareRelease();
 if($op==='verifyUpdate')checkTicket(is_string($a['ticket']??null)?$a['ticket']:'',is_string($a['platform']??null)?$a['platform']:'');
}
if(!in_array($op,['updates','license','preview','enroll','feedback'],true))stop(400,'Unknown action');
$wizard=in_array($op,['preview','enroll'],true);
$code=$wizard?($a['setupCode']??''):($a['code']??'');
if($wizard&&$code==='')stop(400,'Key required');
$token=$a['token']??'';
$version=$a['version']??'';
$nonce=$a['nonce']??'';
if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token)||!is_string($code)||($code!==''&&!preg_match('/^BPS-[0-9A-F]{32}$/D',$code))||!is_string($version)||!preg_match('/^[0-9a-zA-Z.-]{1,24}$/D',$version)||!is_string($nonce)||!preg_match('/^[0-9a-f]{32}$/D',$nonce))stop(400,'Invalid request');
$db->beginTransaction();
$hash=hash('sha256',$token,true);
$where=$code!==''?'code_hash':'token_hash';
$d=query("SELECT *,issued>=UTC_TIMESTAMP()-INTERVAL 48 HOUR AS fresh FROM pilot_devices WHERE $where=? FOR UPDATE",$code!==''?hash('sha256',$code,true):$hash)->fetch();
if(!$d||($d['token_hash']!==null&&!hash_equals($d['token_hash'],$hash)))stop(403,'Invalid registration');
$s=query('SELECT * FROM pilot_shops WHERE id=?',$d['shop'])->fetch();
$valid=active($s)&&!$d['revoked'];
$extra=[];
if($op==='license'&&$valid&&$release)$extra['latest']=$release['version'];
if($op==='updates'){
 if(!$valid||!$d['token_hash']||$code!=='')stop(403,'Active computer required');
 if(!$release)stop(503,'No release');
 $file=$a['file']??null;
 $platform=softwareInstallerPlatform($file,$release['builds']);
 if(!$platform)stop(400,'Unknown installer');
 $build=$release['builds'][$platform];
 // Return the requested compatible alias. Old desktop versions validate the exact filename;
 // the signed size/digest and download ticket still refer to the manifest's actual file.
 $extra=['action'=>'updates','release'=>['file'=>$file,'size'=>$build[1],'digest'=>'sha256:'.$build[4],
  'notes'=>$release['notes'],'version'=>$release['version'],'ticket'=>updateTicket((int)$d['id'],$platform)]];
}
if($op==='feedback'){
 if(!$valid||!$d['token_hash']||$code!=='')stop(403,'Active computer required');
 $message=$a['message']??null;
 $kind=$a['kind']??null;
 if(!is_string($message)||!trim($message)||!preg_match('/^.{1,190}$/usD',$message)||!in_array($kind,['Bug','Idea','Other'],true))stop(400,'Invalid feedback');
 $prefix='Feedback #'.$d['id'].' ';
 if(query("SELECT COUNT(*) FROM pilot_audit WHERE shop=? AND event LIKE ? AND occurred>UTC_TIMESTAMP()-INTERVAL 1 MINUTE",$s['id'],$prefix.'%')->fetchColumn()>=5)stop(429,'Please wait');
 audit((int)$s['id'],$prefix.$version.' '.$kind.' · '.trim($message));
 $extra=['action'=>'feedback'];
}
if($wizard){
 if(!$valid||(!$d['token_hash']&&!$d['fresh']))stop(403,'Check registration');
 require_once dirname(__DIR__).'/barnes-private/tenant.php';
 $link=query("SELECT c.business_id,b.database_key FROM cloud_shops c JOIN businesses b ON b.id=c.business_id WHERE c.shop=? AND c.online=1 AND b.enabled=1 FOR UPDATE",$s['id'])->fetch();
 if(!$link)stop(409,'Cloud unavailable');
 $biz=$link['business_id'];
 $locations=query('SELECT id,location_name FROM locations WHERE business_id=? AND enabled=1 ORDER BY id DESC',$biz)->fetchAll();
 $expected=$biz==='xframes'?['sheridan','broken-arrow']:['main'];
 if(array_column($locations,'id')!==$expected)stop(409,'Check assigned locations');
 $extra=['action'=>$op,'business'=>$biz,'locations'=>array_column($locations,'location_name')];
 if($op==='enroll'){
  $site=$a['site']??null;
  $name=$a['person']??null;
  $staff=$a['staff']??null;
  if(!is_int($site)||!isset($expected[$site])||!is_string($name)||!trim($name)||strlen($name)>100||
     !is_string($staff)||!preg_match('/^[a-f0-9]{64}$/D',$staff)||$staff===$token)stop(400,'Invalid assignment');
  if(($a['business']??null)!==$biz||($a['shop']??null)!==$s['name']||($a['locations']??null)!==$extra['locations'])stop(409,'Confirm shop again');
  $loc=$expected[$site];
  $tenant=tenant($link['database_key']);
  verifyTenant($tenant,$biz);
  $old=query('SELECT * FROM cloud_access WHERE device=? FOR UPDATE',$d['id'])->fetch();
  $digest=hash('sha256',$staff,true);
  if($old){
   if($old['business_id']!==$biz||$old['location_id']!==$loc||$old['staff_name']!==$name||!hash_equals($old['staff_hash'],$digest))stop(409,'Existing assignment');
  }else{
   if($d['token_hash']!==null)stop(409,'Already activated');
   $employee=bin2hex(random_bytes(16));
   query('INSERT INTO cloud_access VALUES(?,?,?,?,?,?,UTC_TIMESTAMP()+INTERVAL 30 DAY)',$d['id'],$biz,$loc,$employee,$name,$digest);
   $tenant->prepare('INSERT INTO shop_employees VALUES(?,?,?,UTC_TIMESTAMP())')->execute([$employee,$name,$d['id']]);
   audit((int)$s['id'],'Guided setup · computer '.$d['id'].' · '.$loc);
  }
 }
}
if($op!=='preview'&&$d['token_hash']===null){
 if(!$valid||!$d['fresh']||!$code)stop(403,'Inactive registration');
 query('UPDATE pilot_devices SET token_hash=? WHERE id=?',$hash,$d['id']);
 audit((int)$s['id'],'Activated device '.$d['id']);
}
if($op!=='preview')query('UPDATE pilot_devices SET last_seen=UTC_TIMESTAMP(),version=? WHERE id=?',$version,$d['id']);
$db->commit();
$now=time();
$until=min($now+604800,$s['expires']?strtotime($s['expires'].' 00:00:00 UTC +1 day'):$now+604800);
$payload=json_encode($extra+['nonce'=>$nonce,'device'=>hash('sha256',$token),'shop'=>$s['name'],'issued'=>$now,'until'=>$valid?$until:$now,'state'=>$d['revoked']?'revoked':(!$s['enabled']?'suspended':($valid?'active':'expired')),'modules'=>$valid?array_values(array_filter(['pos','inventory','marketing'],fn($k)=>(bool)$s[$k])):[]],JSON_THROW_ON_ERROR);
$pair=sodium_crypto_sign_seed_keypair(hex2bin($cfg['seed']));
header('Content-Type: application/json');
echo json_encode(['payload'=>$payload,'signature'=>base64_encode(sodium_crypto_sign_detached($payload,sodium_crypto_sign_secretkey($pair))),'key'=>base64_encode(sodium_crypto_sign_publickey($pair))],JSON_THROW_ON_ERROR);
