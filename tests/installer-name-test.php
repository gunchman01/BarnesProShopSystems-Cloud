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
