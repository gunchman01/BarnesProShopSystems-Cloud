# BPS Billing Test Center

Production mode remains unchanged. The owner-only Billing & invoices → Billing Test Center uses the existing test key and signing secret, even when mode is live. It uses an independent synthetic ledger with no relationship to actual shops, invoices, customer cards or licenses. All test amounts are $1.00 USD. No production payments, emails or license renewals are issued by this feature.

## Install on admin.barnesproshopsystems.com
1. Back up present server files and management database.
2. Import `billing-test-center.sql` into `barnesps_management` (safe to re-run).
3. Upload the two new `barnes-private/billing-test-center.php` and `barnes-private/billing-test-panel.php` files first.
4. Upload `barnes-private/billing-panel.php`, `public_html/index.php` and `public_html/stripe-webhook.php`. These preserve existing production functionality, and only the test-center metadata namespace is handled by its separate webhook logic.
5. In the existing PRIVATE `billing-mail.php`, add `'billing_test_recipient'=>'your-verified-test-email@example.com',` using your real test inbox. Do not restore the old `test_recipient` setting for production billing. Keep the working SMTP settings and all secrets. No automatic test email or real invoice mail is enabled by this edit.
6. Preserve both existing Stripe credential sections and `'mode'=>'live'`. The test section requires a test-mode secret or restricted key and the sandbox destination's signing secret. Keep the existing sandbox webhook destination subscribed to checkout.session.completed and checkout.session.async_payment_succeeded; leave the live destination unchanged. If sandbox API uses a restricted key, it needs Write for Products, Prices, Payment Links, Checkout Sessions, Customers, Payment Intents, Setup Intents and Payment Methods (Read is enough for Setup Intents and Payment Methods, unless Stripe requires additional permissions for Checkout setup). Do not change the LIVE key permissions.
7. Sign into BPS admin → Billing & invoices → Billing Test Center. Confirm production stripe still says LIVE on the normal billing page. No desktop update is required.

## Tests
- Create sandbox payment link, open it, and use Stripe's 4242 4242 4242 4242 test card with any future expiry and any 3-digit CVC. Check test ledger for succeeded after webhook delivery. An unpaid or declined checkout leaves the test unpaid. View declines in the Stripe sandbox dashboard.
- Create another test run, use 4000 0000 0000 0002 to simulate a decline. No real card numbers.
- Start sandbox saved-card setup, open hosted setup and use the successful test card. Reopen Test Center from admin if Stripe return requires sign-in. Check sandbox authorization, approve the $1.00 sandbox charge, then review status. For a charge decline after a successful setup use 4000 0000 0000 0341.
- Send test email only after preparing a run, verify recipient and subject. It is a synthetic link email, not a production invoice. A mail acceptance is not proof of delivery.
- Test objects are kept in the sandbox; no live payment is required. Use the Stripe sandbox dashboard to inspect results. Each synthetic run gets a separate ID and idempotent requests. For old or uncertain runs, review status before starting a new one.
- If the test center is unavailable, restore backed-up PHP files. Its additive SQL table can remain; do not delete any production table or config.
