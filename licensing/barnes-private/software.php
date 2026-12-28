<?php
declare(strict_types=1);
// The desktop verifies the signed license response. Only a time-limited
// download ticket is sent to the separate installer host.
function softwareRelease():array{
 static $manifest;
 if(isset($manifest))return $manifest;
 $file=__DIR__.'/desktop-release.php';
 if(!is_readable($file))return [];
 $data=require $file;
 if(!is_array($data)||!preg_match('/^\d{1,6}\.\d{1,6}\.\d{1,6}(-beta\.\d{1,6})?$/D',$data['version']??''))return [];
 return $manifest=$data;
}
// Both naming conventions are valid for the same platform only. The
// manifest remains the authority for bytes, size and digest; no alias is
// used to construct a filesystem path or issue a cross-platform ticket.
function softwareInstallerPlatform(mixed $file,array $builds):?string{
 if(!is_string($file))return null;
 $names=[
  'windows'=>['BPS-Setup.exe','XFrames-Setup.exe'],
  'apple'=>['BPS-Setup-arm64.dmg','XFrames-Setup-arm64.dmg'],
  'intel'=>['BPS-Setup-x64.dmg','XFrames-Setup-x64.dmg']
 ];
 foreach($names as $platform=>$aliases){
  if(in_array($file,$aliases,true)&&in_array($builds[$platform][0]??null,$aliases,true))return $platform;
 }
 return null;
}
function updateTicket(int $id,string $platform):string{
 global $cfg;
 $ttl=$platform==='manual'?86400:900;
 $data=implode('.',[$id,$platform,time()+$ttl,bin2hex(random_bytes(12))]);
 return $data.'.'.hash_hmac('sha256','bps-update-v1:'.softwareRelease()['version'].':'.$data,hex2bin($cfg['seed']));
}
function checkTicket(string $ticket,string $requested):never{
 global $cfg;
 $release=softwareRelease();
 if(!$release||!preg_match('/^([0-9]+)\.(manual|windows|apple|intel)\.([0-9]+)\.([a-f0-9]{24})\.([a-f0-9]{64})$/D',$ticket,$m))stop(403,'Invalid ticket');
 $mac=hash_hmac('sha256','bps-update-v1:'.$release['version'].':'.substr($ticket,0,-65),hex2bin($cfg['seed']));
 if(!hash_equals($mac,$m[5])||(int)$m[3]<=time())stop(403,'Expired ticket');
 $platform=$m[2]==='manual'?$requested:$m[2];
 if(!isset($release['builds'][$platform])||($requested!==''&&$platform!==$requested))stop(403,'Platform unavailable');
 $s=query('SELECT s.enabled,s.expires FROM pilot_devices d JOIN pilot_shops s ON s.id=d.shop WHERE d.id=? AND d.token_hash IS NOT NULL AND d.revoked=0',$m[1])->fetch();
 if(!$s||!active($s))stop(403,'Check license');
 header('Content-Type: application/json');
 exit(json_encode(['version'=>$release['version'],'platform'=>$platform,'build'=>$release['builds'][$platform]],JSON_THROW_ON_ERROR));
}
