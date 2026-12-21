<?php
declare(strict_types=1);
require dirname(__DIR__).'/barnes-private/portal.php';
if($_SERVER['REQUEST_METHOD']!=='POST')stop(405,'POST required');
if(!str_starts_with($_SERVER['CONTENT_TYPE']??'','application/json'))stop(415,'JSON required');
$a=json_decode(file_get_contents('php://input',false,null,0,2049),true,5);
$code=$a['code']??'';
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
if($d['token_hash']===null){
 if(!$valid||!$d['fresh']||!$code)stop(403,'Inactive registration');
 query('UPDATE pilot_devices SET token_hash=? WHERE id=?',$hash,$d['id']);
 audit((int)$s['id'],'Activated device '.$d['id']);
}
query('UPDATE pilot_devices SET last_seen=UTC_TIMESTAMP(),version=? WHERE id=?',$version,$d['id']);
$db->commit();
$now=time();
$until=min($now+604800,$s['expires']?strtotime($s['expires'].' 00:00:00 UTC +1 day'):$now+604800);
$payload=json_encode(['nonce'=>$nonce,'device'=>hash('sha256',$token),'shop'=>$s['name'],'issued'=>$now,'until'=>$valid?$until:$now,'state'=>$d['revoked']?'revoked':(!$s['enabled']?'suspended':($valid?'active':'expired')),'modules'=>$valid?array_values(array_filter(['pos','inventory','marketing'],fn($k)=>(bool)$s[$k])):[]],JSON_THROW_ON_ERROR);
$pair=sodium_crypto_sign_seed_keypair(hex2bin($cfg['seed']));
header('Content-Type: application/json');
echo json_encode(['payload'=>$payload,'signature'=>base64_encode(sodium_crypto_sign_detached($payload,sodium_crypto_sign_secretkey($pair))),'key'=>base64_encode(sodium_crypto_sign_publickey($pair))],JSON_THROW_ON_ERROR);
