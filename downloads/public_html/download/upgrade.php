<?php
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');
if(!in_array($_SERVER['HTTPS']??'',['on','1'],true)){http_response_code(403);exit('HTTPS required');}
require __DIR__.'/release.php';
?>
<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Upgrade Barnes ProShop Systems</title><link rel="stylesheet" href="download.css">
<main class="wrap"><p class="eyebrow">REGISTERED COMPUTERS</p><h1>Upgrade Barnes ProShop Systems</h1>
<section><p>Version <?=htmlspecialchars($version)?> · Finish syncing and close Barnes first. Use your existing computer and operating system account.</p>
<form method="post" action="installer.php">
<input type="hidden" name="ticket">
<fieldset><legend>Select your computer</legend>
<?php foreach($builds as $id=>$build):?>
<button name="platform" value="<?=htmlspecialchars($id)?>" disabled><?=htmlspecialchars($build[2].' · '.$build[3])?></button>
<?php endforeach?></fieldset>
<p role="status">Open the full private link from Barnes to enable downloads.</p></form>
<p>Windows users can run Setup over the current installation. On Mac, drag Barnes into Applications and replace the old copy. Keep your existing profile and sign in as usual. Contact Greg if prompted to activate again.</p></section></main>
<script src="upgrade.js"></script></html>
