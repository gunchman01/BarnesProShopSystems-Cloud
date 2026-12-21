<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'none'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Referrer-Policy: no-referrer');
$cli=PHP_SAPI==='cli';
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
if(!$cli && !bpsHttps($_SERVER,$trusted)){http_response_code(403);exit('HTTPS required. Check trusted proxy settings with your host.');}
$file=dirname(__DIR__).'/barnes-private/bps-private.php';
$config=is_readable($file)?require $file:[];
if(!$cli){
    $key=$config['check_key']??'';
    if(!is_string($key)||strlen($key)<32){http_response_code(503);exit('Check private path and setup key.');}
    if($_SERVER['REQUEST_METHOD']!=='POST')exit('<title>Barnes setup</title><form method="post">Setup key <input type="password" name="key" required><button>Check databases</button></form>');
    if(!is_string($_POST['key']??null)||!hash_equals($key,$_POST['key'])){http_response_code(403);exit('Access denied');}
    header('Content-Type: text/plain; charset=utf-8');
}
if(!extension_loaded('pdo_mysql'))exit("Enable PDO MySQL.\n");
$names=['barnesps_staging','barnesps_management','barnesps_xframes'];
$bad=false;
foreach($names as $i=>$name){
    echo "$name  ";
    if(empty($config[$name])){echo "SKIPPED - password not configured\n";continue;}
    $step='connection, username or password';
    try{
        $db=new PDO("mysql:host=localhost;dbname=$name;charset=utf8mb4",$name,$config[$name],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>5]);
        $one=fn($sql)=>$db->query($sql)->fetchColumn();
        $step='database or account mismatch';
        if($one('SELECT DATABASE()')!==$name || $one("SELECT SUBSTRING_INDEX(CURRENT_USER(),'@',1)")!==$name)throw new Exception();
        $step='schema or seed data mismatch';
        $env=$i?'production':'staging';
        $id=$i?'xframes':'demo';
        $key=$i?'barnesps_xframes':'barnesps_staging';
        if($i!==2){
            if(!$one("SELECT COUNT(*) FROM bps_registry WHERE singleton=1 AND schema_version=1 AND environment_name='$env'") ||
               !$one("SELECT COUNT(*) FROM businesses WHERE id='$id' AND database_key='$key' AND enabled=0") ||
               (int)$one("SELECT COUNT(*) FROM locations WHERE business_id='$id' AND location_name IN ('Sheridan Lanes','Broken Arrow Lanes')")!==2)throw new Exception();
            foreach(['devices','licenses'] as $table)$one("SELECT 1 FROM $table LIMIT 0");
        }
        if($i!==1){
            if(!$one("SELECT COUNT(*) FROM business_identity WHERE singleton=1 AND schema_version=1 AND environment_name='$env' AND business_id='$id'"))throw new Exception();
            foreach(['customers','balls','drill_layouts','change_log'] as $table)$one("SELECT 1 FROM $table LIMIT 0");
        }
        $step='unexpected access to another database or unable to verify permissions';
        foreach($names as $other){
            if($other===$name)continue;
            $table=$other==='barnesps_management'?'businesses':'customers';
            try{$one("SELECT 1 FROM `$other`.$table LIMIT 0");}
            catch(PDOException $e){if(in_array($e->errorInfo[1]??0,[1044,1142],true))continue;throw $e;}
            throw new Exception();
        }
        echo "PASS\n";
    }catch(Throwable $e){echo "FAIL - $step\n";$bad=true;}
}
if($cli && $bad)exit(1);
