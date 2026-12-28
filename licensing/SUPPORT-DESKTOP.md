# BPS desktop support integration
The existing support center remains protected by the shop owner's one-time email sign-in. BPS v0.7.0-beta.12 opens it in the default web browser. After sign-in, select Support center. Workstation diagnostics are explicitly reviewed/copied, never automatically attached or transmitted.

## Add screenshots and email notifications
1. Back up the management database and existing private PHP files.
2. Import `support-media.sql` in the management DB after the original `support.sql`. It is additive and safe to import more than once.
3. Upload `support-media.php`, `support-notifications.php`, `support.php` and `support-panel.php` to the admin site's private `barnes-private` directory together. Upload new helper files first. No public_html replacement or Stripe changes.
4. Screenshot uploads require PHP GD with PNG/JPEG support, upload_max_filesize >= 3M and post_max_size > 3M. If unavailable, normal text tickets still work. Images are reencoded to JPEG, limited to 1 MB in the database, and downloaded only after authorization; redact sensitive details. Include screenshot data in private backup retention policies.
5. To enable optional support notification emails, edit the existing private `billing-mail.php` (do not overwrite real config). Keep its working SMTP settings and test_recipient. Add:
   ```php
   'support_notifications'=>true,
   'support_admin_email'=>'your-support-email@example.com',
   ```
   Notifications contain the ticket number and secure sign-in link only. Shop messages notify BPS; public BPS messages notify the current authorized shop email. Test mode sends only to test_recipient. Internal notes do not email. Each message reserves a delivery attempt once; failed/unconfirmed delivery is not automatically retried.
6. Test with two fictional shops: create ticket with screenshot, download as shop and admin, verify other shop cannot access; send replies both ways, verify test emails, verify internal notes produce no email. Verify normal support works without GD or notifications enabled. Remove test_recipient only after the entire existing billing email flow is intentionally ready for real recipients.

No public trial launch, charging, license changes, or auto-screenshot capture.
