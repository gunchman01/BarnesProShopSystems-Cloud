<?php
declare(strict_types=1);
$version='0.6.0-beta.9';
$builds=[
 'windows'=>['XFrames-Setup.exe',121168285,'Windows','64-bit PC','f5034b751af2864e74b91e38c734a83916a1c2379fa6900ae907ce2076114fde'],
 'apple'=>['XFrames-Setup-arm64.dmg',121790654,'Mac','Apple silicon · v0.6.0-beta.8','c9dd4b79406144bd89dc3f3af91cc330e803cf5f47acd67bff0fb521b6994fae'],
 'intel'=>['XFrames-Setup-x64.dmg',127809655,'Mac','Intel processor','d90703167808c9a3b672042155d0babafb577c13675cf2c212ae762d037e05d8'],
];
// The existing Apple silicon installer stays available for new invitations only.
$priorVersions=['apple'=>'0.6.0-beta.8'];
return ['coverage'=>'Windows and Intel Mac only','version'=>$version,'builds'=>array_diff_key($builds,$priorVersions),'notes'=>'Software updates now use the existing Barnes license. Shop administrators get dashboard alerts and verified downloads for their computer.'];
