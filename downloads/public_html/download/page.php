<?php if(!isset($builds,$available))exit; ?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Download BPS | Barnes Pro Shop Systems</title><link rel="icon" href="/download/bps-logo.png?v=15" type="image/png"><link rel="stylesheet" href="download.css"></head>
<body><header><div class="wrap"><a href="https://barnesproshopsystems.com/"><img src="/download/bps-logo.png?v=15" alt="BPS logo" width="46" height="46"><span>BPS<small>BARNES PRO SHOP SYSTEMS</small></span></a><b>Private beta</b></div></header>
<main class="wrap"><div class="intro"><div><p class="eyebrow">DESKTOP APP &nbsp; / &nbsp; v<?=e($version)?></p>
<h1>Download BPS<br>Barnes Pro Shop Systems</h1><p>Use the activation key from your invitation to download the app for your shop.</p></div>
<img src="bowling.svg" alt=""></div>
<section><form method="post" action="/download/" autocomplete="off">
<?php if($error):?><p class="alert" role="alert"><?=e($error)?></p><?php endif?>
<fieldset><legend>Choose your computer</legend><div class="platforms">
<?php foreach($builds as $id=>[$file,$size,$name,$info]):?>
<label class="card"><input type="radio" name="platform" value="<?=$id?>" <?=$choice===$id?'checked':''?> <?=isset($available[$id])?'':'disabled'?>>
<span><strong><?=$name?></strong><small><?=$info?></small><small><?=isset($available[$id])?round($size/1000000).' MB · '.strtoupper(pathinfo($file,PATHINFO_EXTENSION)):'Unavailable'?></small></span></label>
<?php endforeach?></div></fieldset>
<?php if($available):?>
<label for="key">Activation key</label>
<div class="entry"><input id="key" name="key" type="password" autocomplete="off" spellcheck="false" placeholder="BPS-…" maxlength="64" required aria-describedby="hint">
<button>Download installer <span aria-hidden="true">↓</span></button></div>
<p id="hint">Downloading leaves your key unused. Enter it again when you open the app. Keys expire 48 hours after issue.</p>
<?php else:?><p class="alert">Installers are being prepared. Please check back soon.</p><?php endif?>
</form>
<aside><h2>After downloading</h2><ol>
<li><strong>Open the installer</strong><p>If Windows flags an unknown publisher, see <a href="#windows">Unblock the Windows installer</a> first. On Mac, drag the app from the DMG to Applications. See security help below before proceeding.</p></li>
<li><strong>Confirm your shop</strong><p>Enter your key and check the shop name and location before activating.</p></li>
<li><strong>Create your sign-in</strong><p>Choose an administrator username and password. Select <em>Activate and sync</em>.</p></li></ol></aside></section>
<div class="security"><h2>Installer security help</h2>
<p>This beta may show an unknown publisher or developer warning. Only proceed with a download from <strong>updates.barnesproshopsystems.com</strong> that you’ve verified with Greg.</p>
<p><strong>Stop if you see a virus, malware, quarantine, damaged file or “will damage your computer” alert.</strong> Leave protections on and contact Greg with the exact warning. If your organization blocks installation, contact IT.</p></div>
<details open id="windows"><summary>Windows · Unblock the installer</summary>
<p>Only follow these steps after verifying the file with Greg and confirming the warning is about an unknown publisher.</p>
<ol><li>Open <strong>File Explorer → Downloads</strong>. Right-click <strong><?=e($builds['windows'][0]??'BPS-Setup.exe')?></strong> and select <strong>Properties</strong>.</li>
<li>On the <strong>General</strong> tab, look near the bottom under <strong>Security</strong> and check <strong>Unblock</strong>.</li>
<li>Click <strong>Apply</strong>, then <strong>OK</strong>. Double-click <strong><?=e($builds['windows'][0]??'BPS-Setup.exe')?></strong> to start setup.</li></ol>
<p>If Unblock is missing and Windows still blocks the file, contact Greg or your IT team. Do not disable antivirus protection.</p>
<p><a href="https://support.microsoft.com/en-us/windows/security/windows-security/protection-history-in-the-windows-security-app">Review Windows Security alerts ↗</a></p></details>
<details><summary>Mac · Developer cannot be verified</summary>
<p>Use these steps only for a verified copy with a developer or notarization warning.</p>
<ol><li>Open the downloaded DMG, drag the app into <strong>Applications</strong> and try opening it there once. Dismiss the developer warning.</li>
<li>Open the Apple menu → <strong>System Settings → Privacy &amp; Security</strong>. Scroll to Security and find the message for the app you just opened.</li>
<li>Select <strong>Open Anyway</strong>, confirm the prompt and authenticate on your Mac if asked. If this option is unavailable, stop and ask for help.</li></ol>
<p><a href="https://support.apple.com/en-us/102445">Read Apple’s guide to safely opening apps ↗</a></p></details>
<details><summary>Which Mac installer do I need?</summary><p>Open the Apple menu and choose About This Mac. Choose Apple silicon for an Apple M-series chip or Intel for an Intel processor.</p></details>
<details><summary>Already activated?</summary><p>For an existing installation, use Admin → Software updates. For a reinstall, contact Greg before proceeding. Never email your key or password.</p></details>
<footer><span>Beta testing · Use fictional customer records only</span><a href="mailto:gbarnes@barnesproshopsystems.com">Contact Greg ↗</a></footer>
</main></body></html>
