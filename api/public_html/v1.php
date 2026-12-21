<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
function reply(int $status, array $body): never {
    $json=json_encode($body,JSON_THROW_ON_ERROR);
    http_response_code($status);
    exit($json);
}
function rows(PDO $db,string $sql,array $args=[]): array {
    $stmt=$db->prepare($sql);
    $stmt->execute($args);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
set_exception_handler(static function(Throwable $e): void {
    error_log('BPS staging API unavailable at line '.$e->getLine());
    reply(503,['error'=>'unavailable']);
});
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
if(!bpsHttps($_SERVER,$trusted))reply(403,['error'=>'https_required']);
$write=$_SERVER['REQUEST_METHOD']==='POST' && in_array($_GET['resource']??'',['save','stock'],true);
if(!$write && $_SERVER['REQUEST_METHOD']!=='GET'){
    header('Allow: GET');
    reply(405,['error'=>'read_only']);
}
$route=$_GET['resource']??'';
if($route==='health')reply(200,['service'=>'bps','version'=>1,'environment'=>'staging']);
$device=$_SERVER['HTTP_X_BPS_DEVICE']??'';
$staff=$_SERVER['HTTP_X_BPS_STAFF']??'';
foreach([$device,$staff] as $secret){
    if(!preg_match('/^[a-f0-9]{64}$/D',$secret))reply(401,['error'=>'credentials_required']);
}
if(array_diff(array_keys($_GET),['resource','after','id','cursor']))reply(400,['error'=>'unexpected_parameter']);
$password=getenv('BPS_STAGING_PASSWORD');
$writes=getenv('BPS_STAGING_WRITES')==='1';
if($password===false){
    $private=dirname(__DIR__).'/barnes-private/staging.php';
    if(!is_readable($private))reply(503,['error'=>'unconfigured']);
    $settings=require $private;
    $password=$settings['barnesps_staging']??null;
    $writes=($settings['allow_test_writes']??false)===true;
}
if(!is_string($password)||$password===''||$password==='REPLACE_ME')reply(503,['error'=>'unconfigured']);
$db=new PDO('mysql:host=localhost;dbname=barnesps_staging;charset=utf8mb4','barnesps_staging',$password,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$db->exec($write?'START TRANSACTION':'START TRANSACTION READ ONLY');
if($write){
    // One staging tenant. Serialize commits so change sequence order matches commit order.
    if(!rows($db,'SELECT singleton FROM sync_lock WHERE singleton=1 FOR UPDATE'))reply(503,['error'=>'lock_missing']);
}
$context=rows($db,<<<'SQL'
SELECT d.id AS device_id,s.can_write,b.id AS business_id,b.business_name,l.id AS location_id,l.location_name,s.id AS staff_id
FROM devices d
JOIN businesses b ON b.id=d.business_id AND b.enabled=1
JOIN locations l ON l.business_id=b.id AND l.id=d.location_id AND l.enabled=1
JOIN licenses k ON k.business_id=b.id AND k.enabled=1 AND k.expires_utc>UTC_TIMESTAMP()
JOIN api_staff s ON s.business_id=b.id AND s.enabled=1 AND s.expires_utc>UTC_TIMESTAMP()
JOIN business_identity i ON i.business_id=b.id AND i.singleton=1 AND i.schema_version=1
JOIN bps_registry r ON r.singleton=1 AND r.schema_version=1
WHERE d.revoked_utc IS NULL AND d.token_hash=UNHEX(?) AND s.token_hash=UNHEX(?)
AND b.database_key='barnesps_staging' AND b.id='demo'
AND i.environment_name='staging' AND r.environment_name='staging'
SQL,[hash('sha256',$device),hash('sha256',$staff)]);
if(count($context)!==1)reply(403,['error'=>'access_denied']);
if($route==='stock'){
    if(!$write)reply(405,['error'=>'post_required']);
    $user=$context[0];
    if(!$writes||!(int)$user['can_write'])reply(403,['error'=>'write_disabled']);
    $raw=file_get_contents('php://input',false,null,0,1048577);
    if(strlen($raw)>1048576)reply(413,['error'=>'size']);
    $items=json_decode($raw,false,5);
    if(!is_array($items)||count($items)>10000)reply(422,['error'=>'invalid_request']);
    $seen=[];
    foreach($items as $pair){
        if(!is_array($pair)||count($pair)!==2||!is_string($pair[0])||
           !preg_match('/^[A-Z0-9._-]{1,48}$/D',$pair[0])||isset($seen[$pair[0]])||
           !is_int($pair[1])||$pair[1]<0||$pair[1]>2147483647)reply(422,['error'=>'invalid_stock']);
        $seen[$pair[0]]=true;
    }
    $db->prepare('INSERT INTO stock_snapshots(business_id,location_id,reported_utc,quantities) VALUES (?,?,UTC_TIMESTAMP(),?) ON DUPLICATE KEY UPDATE reported_utc=UTC_TIMESTAMP(),quantities=?')
       ->execute([$user['business_id'],$user['location_id'],$raw,$raw]);
    $other=rows($db,"SELECT s.location_id,DATE_FORMAT(s.reported_utc,'%Y-%m-%dT%H:%i:%sZ') AS stamp,s.quantities FROM stock_snapshots s JOIN locations l ON l.business_id=s.business_id AND l.id=s.location_id AND l.enabled=1 WHERE s.business_id=? AND s.location_id<>?",[$user['business_id'],$user['location_id']]);
    $peer=$other[0]??null;
    if($peer)$peer['quantities']=json_decode($peer['quantities'],true,5,JSON_THROW_ON_ERROR);
    $db->commit();
    reply(200,['location'=>$user['location_id'],'peer'=>$peer]);
}
if(in_array($route,['save','snapshot','changes'],true))require __DIR__.'/sync.php';
if($route==='session')reply(200,$context[0]);
function param(string $key): string {
    $v=$_GET[$key]??'';
    if(!is_string($v)||!preg_match('/^[a-zA-Z0-9_-]{1,36}$/D',$v))reply(400,['error'=>'invalid_id']);
    return $v;
}
if($route==='customers'){
    $after=isset($_GET['after'])?param('after'):'';
    $data=rows($db,'SELECT id,full_name,revision FROM customers WHERE deleted_utc IS NULL AND id>? ORDER BY id LIMIT 101',[$after]);
    $next=null;
    if(count($data)>100){array_pop($data);$next=end($data)['id'];}
    reply(200,['customers'=>$data,'next'=>$next]);
}
if($route==='customer'){
    $id=param('id');
    $customer=rows($db,'SELECT id,full_name,phone,email,notes,revision FROM customers WHERE id=? AND deleted_utc IS NULL',[$id]);
    if(!$customer)reply(404,['error'=>'missing']);
    $balls=rows($db,'SELECT id,vendor,model_name,serial_number,weight_label,notes,revision FROM balls WHERE customer_id=? AND deleted_utc IS NULL ORDER BY id',[$id]);
    $layouts=rows($db,'SELECT d.id,d.ball_id,d.hand,d.measurements,d.revision FROM drill_layouts d JOIN balls b ON b.id=d.ball_id WHERE b.customer_id=? AND b.deleted_utc IS NULL AND d.deleted_utc IS NULL ORDER BY d.id',[$id]);
    foreach($layouts as &$layout)$layout['measurements']=json_decode($layout['measurements'],false,512,JSON_THROW_ON_ERROR);
    reply(200,['customer'=>$customer[0],'balls'=>$balls,'layouts'=>$layouts]);
}
reply(404,['error'=>'missing']);
