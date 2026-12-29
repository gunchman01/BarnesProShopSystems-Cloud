<?php
declare(strict_types=1);
$version='0.7.0-beta.15';
$builds=[
 'windows'=>['BPS-Setup.exe',121043535,'Windows','64-bit PC','bb4c9e47d0c8fed963fd2efb4bb213b6f0dd28b078714fdb5c49871c289b04e1'],
 'apple'=>['BPS-Setup-arm64.dmg',121664411,'Mac','Apple silicon','8e8e489fdaa39531c20fc2aeeb10bac2d7535aac53e895c0e3475abfc87b4558'],
 'intel'=>['BPS-Setup-x64.dmg',127654489,'Mac','Intel processor','69e95a79478aa7299c40b5910e7c156b915ea62c31f392e3c5bee2a142d5cbdb'],
];
$priorVersions=[];
return ['coverage'=>'Windows x64, Apple silicon and Intel Mac','version'=>$version,'builds'=>$builds,'notes'=>'BPS-branded installers, compatibility with existing installations, searchable user guide and Core Excel migration.'];
