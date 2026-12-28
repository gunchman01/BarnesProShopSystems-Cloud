# BPS subscription billing — admin setup

This is an owner-only addition to the existing admin site, not the shop POS. There is no desktop installer change and no automatic payment charge, license extension, suspension or live Stripe API integration.

## Deploy
1. Back up the **barnesps_management** database and existing admin `public_html/index.php` and `portal.css`.
2. Verify the existing license, plans and lifecycle migrations are installed. Import `billing.sql` in phpMyAdmin into **barnesps_management**. It creates three independent InnoDB tables; it may be run again safely. The management account needs SELECT, INSERT and UPDATE on those tables.
3. Upload `barnes-private/billing.php` and `barnes-private/billing-panel.php` to the **admin.barnesproshopsystems.com** private folder. Upload `public_html/portal.css` and `public_html/index.php` to the corresponding web root. Never put the SQL, PHP private files or ZIP in public_html. Keep existing configuration and keys.
4. Sign in as the BPS platform owner. Select **Billing & invoices**. Verify existing Shop licenses pages still function.

## Configure email
Billing mail is disabled until configured. Copy `barnes-private/billing-mail.example.php` privately as `billing-mail.php`. Confirm with AOD that PHP mail is supported for your verified BPS sender address (including SPF/DKIM delivery setup); change the sender to the real address and test recipient to your own verified email; enable it. Test messages are redirected exclusively to the test recipient, clearly labeled, and never mark invoices sent.
After checking delivery and the Stripe link and amount, remove the test_recipient entry only when ready to enable actual billing. No payment credentials need to be stored in BPS. A successful mail result means accepted by the mail transport, not guaranteed delivered. Uncertain submissions are not retried automatically; investigate via mail logs first. Drafts can be reviewed without enabling email.

## Use
- Set each shop's existing subscription package and paid cycle on Shop licenses. Existing published subscription pricing is reused (USD). Founding pricing is only used for periods fully covered by the existing protected rate. Trial and manual cycles are not billable.
- In Billing, expand a shop, set the billing email, next service period start, terms (days after draft generation), and enable the billing schedule.
- Generate due drafts. One period per due shop is generated per click (up to 100); monthly/annual date anchors are maintained, including shorter months/leap years. Recheck overdue schedules before generating further periods. Overlapping periods, including voided invoices, are blocked; invoice history is preserved even if a shop is archived/deleted.
- Open the invoice. Create a Stripe-hosted payment link using the exact amount and appropriate currency for this invoice, paste the HTTPS URL into the draft, and save. Check the recipient, payment link, dates and amount against the email preview, then explicitly approve sending. BPS does not create a Stripe charge or verify the link amount; avoid recurring Stripe links if using individual BPS invoices to prevent duplicate charges.
- When Stripe confirms receipt of full payment, enter the payment reference and mark paid. Adjust the shop license expiry manually as before. Void unpaid invoices only; voiding does not refund money or invalidate a Stripe payment link. Disable/cancel that link separately if needed. Correcting a voided period or handling partial payments requires manual administration; no replacement invoices are automatically generated.
- The ledger shows total, draft, outstanding, overdue, paid and void states. Sending and uncertain statuses require manual review. Test mail leaves a draft; actual approved send is reserved before transport submission to guard against duplicates.
- Rollback: restore prior index.php and portal.css. Keep billing tables to preserve history; no data migration or license changes are needed.

## Stripe integration update
For automatic Stripe payment-link generation and confirmed-payment reconciliation, follow STRIPE-BILLING.md. The Stripe-enabled billing panel requires the additive stripe-billing.sql migration before uploading it.

## Custom/manual billing schedules
Import billing-custom.sql after billing.sql and stripe-billing.sql, then upload the updated private billing.php and billing-panel.php. For a Custom or Manual subscription, enter the desired USD amount (minimum $0.50), choose monthly or yearly, set the next service-period date and check Include in due billing. This creates an independent billing schedule without changing the license itself. Trial and founding subscriptions cannot be overridden. Save displays a confirmation or validation error and leaves the shop expanded; generate the due draft explicitly. No invoice is automatically emailed or charged.
