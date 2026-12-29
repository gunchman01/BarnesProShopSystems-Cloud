<?php
// Copy as billing-mail.php in the admin site's PRIVATE directory.
// SMTP uses the existing private signup-smtp.php and its dependencies.
// Alternatively select mail if AOD supports PHP mail().
// Use a test recipient while verifying transport. Remove only when ready to send real bills.
return [
    'enabled'=>false,
    'transport'=>'smtp',
    // Opt in only once Stripe and email are live, and install the CLI cron.
    'automatic_notices'=>false,
    'support_notifications'=>false, // enable after testing the support migration
    'support_admin_email'=>'replace-with-your-support-inbox@example.com',
    'notices_since'=>'', // UTC YYYY-MM-DD, no historical backfill before this date
    'from'=>'replace-with-your-authorized-sender@example.com',
    // Test Center only; keep production test_recipient unset when live.
    'billing_test_recipient'=>'replace-with-your-verified-test-email@example.com',
    'test_recipient'=>'replace-with-your-verified-test-email@example.com',
];
