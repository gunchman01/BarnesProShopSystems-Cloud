<?php
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');
if(!in_array($_SERVER['HTTPS']??'',['on','1'],true)){http_response_code(403);exit('HTTPS required');}
require __DIR__.'/release.php';
?>
<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Upgrade BPS</title><link rel="stylesheet" href="download.css">
<main class="wrap"><p class="eyebrow">REGISTERED COMPUTERS</p><h1>Upgrade BPS</h1>
<section><form method="post" action="installer.php"><p>Version <?=htmlspecialchars($version)?> · Finish syncing and close BPS first. Use your existing computer and operating system account.</p>
<input type="hidden" name="ticket">
<fieldset><legend>Select your computer</legend>
<?php foreach($builds as $id=>$build):if(isset($priorVersions[$id]))continue;?>
<p><button name="platform" value="<?=htmlspecialchars($id)?>" disabled><?=htmlspecialchars($build[2].' · '.$build[3])?></button></p>
<?php endforeach?></fieldset>
<?php if(!empty($priorVersions)):?><p>This release is for Windows and Intel Macs. Apple silicon users should keep their current version.</p><?php endif?>
<p role="status">Open the full private link from BPS to enable downloads.</p></form>
<aside><h2>Keep your existing setup</h2><p>Windows users can run Setup over the current installation. On Mac, drag BPS into Applications and replace an existing BPS copy if prompted. Open BPS before removing the old Barnes app. Keep your existing profile and sign in as usual. Contact Greg if prompted to activate again.</p></aside></section></main>
<script src="upgrade.js"></script></html>
