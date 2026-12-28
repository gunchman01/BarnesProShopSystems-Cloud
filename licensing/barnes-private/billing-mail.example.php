<?php
// Copy as billing-mail.php in the admin site's PRIVATE directory.
// Confirm the sending address and PHP mail transport with AOD first.
// Use a test recipient while verifying transport. Remove only when ready to send real bills.
return [
    'enabled'=>false,
    'from'=>'billing@barnesproshopsystems.com',
    'test_recipient'=>'replace-with-your-verified-test-email@example.com',
];
