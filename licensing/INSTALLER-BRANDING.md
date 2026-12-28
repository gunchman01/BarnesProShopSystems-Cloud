# BPS installer naming transition (beta.15)

The desktop now builds BPS-Setup.exe, BPS-Setup-arm64.dmg and BPS-Setup-x64.dmg. App identity, existing profile location and registration are unchanged. Both installer names are accepted for the matching platform; the actual bytes still come from the server's signed release manifest and matching private file.

## Order of deployment
1. Back up admin's `barnes-private/software.php`, `public_html/license.php` and updates site's `public_html/download/page.php`. Copy these new files together (software.php first), leaving existing manifests and installer files unchanged. Verify existing desktop update checks still succeed.
2. Download all three verified beta.15 private GitHub draft assets. Verify exact SHA-256 and sizes against the release build log. Upload to the new private installer directory `barnes-private/installers/0.7.0-beta.15/` on the updates site with the branded filenames.
3. Only after all files are present and verified, update both manifest copies to identical metadata for beta.15: admin `barnes-private/desktop-release.php` and updates `public_html/download/release.php`. Do not use guessed sizes, digests or version strings. Keep existing installers and previous manifests for rollback.
4. Verify an older desktop can check for updates and download the matching BPS installer; run it over the existing app using the same OS account. Confirm same registered computer, credentials, location, customer data, inventory and settings. On Mac replace BPS in Applications.
5. Verify the new version can check for updates against the same host. No database changes or new activation keys are required. Manual upgrade tickets are release-specific; old links may need to be regenerated after a manifest change.
6. If any mismatch or download issue occurs, restore the old pair of manifests. The compatibility patch itself works with older files. Do not remove private installers, reset profiles or change signing seeds.
