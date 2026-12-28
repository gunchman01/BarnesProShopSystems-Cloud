<?php
declare(strict_types=1);
$version='0.7.0-beta.8';
$builds=[
 'windows'=>['XFrames-Setup.exe',121004906,'Windows','64-bit PC','cad1db5bd5bc4da7cb3bcc9a1b0191b1c75d80785b97e3f67a247c2be9659372'],
 'apple'=>['XFrames-Setup-arm64.dmg',121623318,'Mac','Apple silicon','435085e7180c10e9259d121c22bcbdccd1ec9e52f26acb52ea6bb45cc0ee800b'],
 'intel'=>['XFrames-Setup-x64.dmg',127610306,'Mac','Intel processor','83c0a166e8af778480f6ca31e827646e2f5d88fd57e6e300fb99bbbb84f8e990'],
];
$priorVersions=[];
return ['coverage'=>'Windows x64, Apple silicon and Intel Mac','version'=>$version,'builds'=>$builds,'notes'=>'BPS branding, simplified inventory, generated item numbers and shop barcodes, purchasing, item sales history and saved reports.'];
