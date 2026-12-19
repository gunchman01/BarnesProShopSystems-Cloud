# XFrames email club • staging only

1. Extract locally. In the staging site's File Manager, merge the contents of bps into the existing bps directory. Upload bps/signup/index.php and bps/admin/signup.php. Keep both existing admin/index.php and the update files. No password or GitHub token changes.
2. Check PHP 8.1+ with PDO SQLite and mail enabled. PHP must be able to write to /home3/tulsapickem/barnes-private outside the web root. The new private xframes-signup.sqlite file is created automatically. Use only test data. Keep access logs private because emailed links contain bearer tokens.
3. Visit https://staging.tulsapickem.com/bps/signup/?src=facebook with your own test email. Pick a location and topics. A mail handoff does not guarantee delivery. Check spam and hosting mail logs if necessary. Open the link within 24 hours and press Confirm. Merely opening a link does not change membership.
4. Sign into https://staging.tulsapickem.com/bps/admin/ with your existing beta owner password. Open https://staging.tulsapickem.com/bps/admin/signup.php in the same browser. Check the active count and source, download the QR and try scanning it. Counts reflect the most recently confirmed source per active address.
5. Reopen the confirmation email link to change topics or unsubscribe. Check the owner list again. Repeated confirmation for one address replaces its choices and invalidates older links. Requests limited to three per email and twelve per IP per hour.
6. Remove both new PHP files after testing. Once no requests are running, remove the private staging SQLite database and its sidecars if discarding test data.

This test does not send campaigns, sync to desktops or access customer data. Before production, implement authenticated business routing, verified sender delivery, retention and privacy controls, campaign suppression checks and independent unsubscribe links for each outgoing campaign.
