<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: no-store');
// Keep the request origin intact for same-origin POST uploads. The QR secret
// is a URL fragment, removed by the script, and is never a referrer.
header('Referrer-Policy: same-origin');
header('X-Content-Type-Options: nosniff');
header('Permissions-Policy: camera=(self), microphone=()');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data: blob:; media-src 'self' blob:; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
function rows(PDO $db,string $sql,array $args=[]):array {$s=$db->prepare($sql);$s->execute($args);return $s->fetchAll(PDO::FETCH_ASSOC);}
function reply(int $status,array $body):never {header('Content-Type: application/json; charset=utf-8');http_response_code($status);exit(json_encode($body,JSON_THROW_ON_ERROR));}
$stage='setup';
set_exception_handler(static function(Throwable $e)use(&$stage):void {
 // Log only the operation, line, and numeric PDO driver error; never exception
 // messages, SQL parameters, credentials, tokens or image data.
 $driver=$e instanceof PDOException?(int)($e->errorInfo[1]??0):0;
 error_log('BPS smart capture: '.$stage.' failed at line '.$e->getLine().' (DB driver code '.$driver.').');
 reply(503,['error'=>'upload_'.$stage.'_failed']);
});
if(!in_array($_SERVER['HTTPS']??'',['on','1'],true))reply(403,['error'=>'https_required']);
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(($_SERVER['HTTP_ORIGIN']??'')!=='https://api.barnesproshopsystems.com'){error_log('BPS smart capture: upload origin rejected.');reply(403,['error'=>'origin_rejected']);}
 if(!str_starts_with($_SERVER['CONTENT_TYPE']??'','application/json'))reply(415,['error'=>'bad_request']);
 $raw=file_get_contents('php://input',false,null,0,2801000);if(strlen($raw)>=2801000)reply(413,['error'=>'bad_photo']);
 $args=json_decode($raw,true,8);if(!is_array($args))reply(400,['error'=>'bad_request']);$token=$args['token']??null;
 if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))reply(403,['error'=>'invalid_link']);
 $stage='config';$private=dirname(__DIR__).'/barnes-private/';
 require $private.'smart-import.php';$settings=require $private.'production.php';
 if(empty($settings['password'])||($settings['writes']??false)!==true)reply(503,['error'=>'upload_config_failed']);
 $stage='database';$db=new PDO('mysql:host=localhost;dbname=barnesps_management;charset=utf8mb4','barnesps_management',$settings['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
 $hash=hash('sha256',$token,true);
 $stage='lookup';
 // A single capability is scoped to one authorized device and staff assignment.
 $row=rows($db,<<<'SQL'
 SELECT u.id,u.shop,(u.photo IS NOT NULL) received FROM smart_scan_upload u
 JOIN pilot_devices d ON d.id=u.device AND d.shop=u.shop AND d.revoked=0
 JOIN pilot_shops s ON s.id=u.shop AND s.enabled=1 AND (s.expires IS NULL OR s.expires>=UTC_DATE())
 JOIN cloud_shops c ON c.shop=u.shop AND c.online=1 AND CAST(c.business_id AS BINARY)=CAST(u.business_id AS BINARY)
 JOIN businesses b ON b.id=u.business_id AND b.enabled=1
 JOIN cloud_access a ON a.device=u.device AND CAST(a.staff_id AS BINARY)=CAST(u.staff_id AS BINARY) AND CAST(a.business_id AS BINARY)=CAST(u.business_id AS BINARY) AND a.expires>UTC_TIMESTAMP()
 JOIN locations l ON l.business_id=a.business_id AND l.id=a.location_id AND l.enabled=1
 JOIN bps_registry r ON r.singleton=1 AND r.environment_name='production' AND r.schema_version=1
 WHERE u.token_hash=? AND u.expires>UTC_TIMESTAMP()
SQL,[$hash])[0]??null;
 if(!$row){error_log('BPS smart capture: no active authorized link.');reply(403,['error'=>'link_inactive']);}
 $stage='config';
 if(!($cfg=smartConfig($private,(int)$row['shop'],$issue,$db)))reply(403,['error'=>'scan_disabled']);
 if((int)$row['received']===1)reply(409,['error'=>'already_uploaded']);
 try{$photo=smartPhoto($args['photo']??null);}catch(DomainException $e){reply(422,['error'=>'bad_photo']);}
 $stage='encrypt';$sealed=smartSeal($photo,$cfg['captureKey'],$row['id']);
 $stage='store';$st=$db->prepare('UPDATE smart_scan_upload SET photo=? WHERE id=? AND token_hash=? AND expires>UTC_TIMESTAMP() AND photo IS NULL');
 $st->execute([$sealed,$row['id'],$hash]);
 if($st->rowCount()!==1)reply(409,['error'=>'link_changed']);
 reply(200,['uploaded'=>true]);
}
if($_SERVER['REQUEST_METHOD']!=='GET')reply(405,['error'=>'method']);
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>BPS Smart Import</title><link rel="stylesheet" href="/smart-capture.css?v=2"><script defer src="/smart-capture.js?v=4"></script></head><body><main><header><strong>BPS</strong><span>Barnes Pro Shop Systems</span></header><h1>Scan a drill sheet</h1><p>Take a clear, straight-on photo of one sheet. Include all measurements and labels. Only upload records your shop is authorized to process.</p><form id="capture">
<div id="choices">
<button id="take" type="button" disabled>Take photo</button>
<button id="choose" type="button" class="secondary" disabled>Upload existing photo</button>
<input id="camera-file" type="file" accept="image/*" capture="environment" hidden>
<input id="photo" type="file" accept="image/*" hidden>
<button id="native" type="button" class="secondary" hidden>Open phone's camera picker</button>
</div>
<div id="camera-panel" hidden>
<video id="camera" autoplay muted playsinline aria-label="Live camera preview"></video>
<button id="snap" type="button" disabled>Capture photo</button>
<button id="cancel" type="button" class="secondary">Cancel camera</button>
</div>
<img id="preview" alt="Review the selected drill sheet" hidden>
<button id="upload" type="submit" disabled>Send photo to BPS</button>
</form><p id="status" role="status">Opening secure capture session…</p><small>One-time link · expires in 15 minutes. This only sends the photo to the owner's review screen; nothing is added to the customer record.</small></main></body></html>
