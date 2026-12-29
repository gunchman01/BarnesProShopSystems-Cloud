<?php
declare(strict_types=1);
require __DIR__.'/../licensing/barnes-private/software.php';
function checkName(bool $ok,string $case):void{if(!$ok)throw new RuntimeException('FAIL: '.$case);echo 'PASS: '.$case.PHP_EOL;}
$legacy=['windows'=>['XFrames-Setup.exe',100],'apple'=>['XFrames-Setup-arm64.dmg',200],'intel'=>['XFrames-Setup-x64.dmg',300]];
$branded=['windows'=>['BPS-Setup.exe',100],'apple'=>['BPS-Setup-arm64.dmg',200],'intel'=>['BPS-Setup-x64.dmg',300]];
foreach([$legacy,$branded] as $manifest){
 foreach($legacy as $platform=>$row){
  checkName(softwareInstallerPlatform($row[0],$manifest)===$platform,'Legacy request '.$row[0].' works with '.$manifest[$platform][0]);
  checkName(softwareInstallerPlatform($branded[$platform][0],$manifest)===$platform,'Branded request '.$branded[$platform][0].' works with '.$manifest[$platform][0]);
 }
}
checkName(softwareInstallerPlatform('BPS-Setup-arm64.dmg',['intel'=>['BPS-Setup-arm64.dmg']])===null,'Wrong platform manifest rejected');
checkName(softwareInstallerPlatform('BPS-Setup.exe',[])===null,'Missing platform rejected');
foreach([null,[],42,'../BPS-Setup.exe','BPS-Setup-x64.exe','bps-setup.exe','XFrames-Setup.exe/extra'] as $bad)
 checkName(softwareInstallerPlatform($bad,$branded)===null,'Invalid request rejected');

// Published download and licensing manifests must never disagree.
$release=require __DIR__.'/../licensing/barnes-private/desktop-release.php';
$download=require __DIR__.'/../downloads/public_html/download/release.php';
checkName($release===$download,'Download and admin manifests match exactly');
checkName(array_keys($release['builds'])===['windows','apple','intel'],'All three platforms present');
foreach($release['builds'] as $platform=>$build){
 checkName(softwareInstallerPlatform($build[0],$release['builds'])===$platform,'Valid published name for '.$platform);
 checkName(is_int($build[1])&&$build[1]>0&&preg_match('/^[a-f0-9]{64}$/D',$build[4])===1,'Valid published size and SHA-256 for '.$platform);
}
checkName(is_file(__DIR__.'/../downloads/public_html/download/bps-logo.png'),'Download logo included');
