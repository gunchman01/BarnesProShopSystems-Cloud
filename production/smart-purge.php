<?php
declare(strict_types=1);
// Run every 15 minutes from AOD scheduler, only in barnes-private.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$settings=require __DIR__.'/production.php';
if(empty($settings['password']))exit(1);
$db=new PDO('mysql:host=localhost;dbname=barnesps_management;charset=utf8mb4','barnesps_management',$settings['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('DELETE FROM smart_scan_upload WHERE expires<=UTC_TIMESTAMP()');
