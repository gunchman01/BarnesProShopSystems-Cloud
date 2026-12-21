<?php
$source=null;
foreach (['install/bps-check.php','api/public_html/v1.php','newsletter/bps/signup/index.php'] as $path) {
    passthru('php -l '.escapeshellarg($path),$status);
    if ($status) exit(1);
    if (!preg_match('~// BEGIN BPS HTTPS(.*?)// END BPS HTTPS~s',file_get_contents($path),$m)) exit(2);
    if ($source!==null && $source!==$m[1]) exit(3);
    $source=$m[1];
}
file_put_contents($tmp=tempnam(sys_get_temp_dir(),'bps'),'<?php '.$source);
require $tmp;
unlink($tmp);
$proxy=['192.0.2.1'];
$s=['REMOTE_ADDR'=>$proxy[0],'HTTP_X_FORWARDED_PROTO'=>'https'];
if (!bpsHttps(['HTTPS'=>'on'],[]) || !bpsHttps($s,$proxy) || bpsHttps($s,[])
    || bpsHttps(['REMOTE_ADDR'=>'192.0.2.2']+$s,$proxy)
    || bpsHttps(['HTTPS'=>'off'],$proxy)) exit(4);
foreach (['http','https,http','https, https',''] as $v)
    if (bpsHttps(['HTTP_X_FORWARDED_PROTO'=>$v]+$s,$proxy)) exit(5);
echo "HTTPS checks passed\n";
