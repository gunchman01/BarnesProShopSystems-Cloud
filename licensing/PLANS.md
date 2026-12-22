# Barnes owner portal update

1. Back up barnesps_management and the admin site's public_html/index.php and portal.css. Use the existing licensing installation.
2. In phpMyAdmin select barnesps_management and import plans.sql. This adds two tables. Existing shop access, devices and keys remain intact. The management user needs SELECT, INSERT and UPDATE on the new tables.
3. Upload plans.js and portal.css then index.php from public_html to /sites/admin.barnesproshopsystems.com/public_html/. Keep SQL and instructions outside the web root. Leave all private files and license.php untouched.
4. Sign into the owner portal. Existing shops initially show Custom and Manual. Verify their access before changing anything. Add a test shop, select a package and subscription, then save. New shops start as manual Core. Set the license before issuing a key.
5. Verify saved modules and dates. Signed-in devices update after a successful license check. Cached licenses can retain previous permissions for up to seven days. This update does not repair hosting certificate issues.

## Terms

- Monthly and annual are manual tracking. Enter the last paid day in UTC and change it when payment is received. No automatic charging, renewal or email. Portal alerts cover expiration and the next 30 days.
- A trial ends on its 30th UTC calendar day including the start day. Changing plans or saving again does not reset it.
- Founding is Complete at $39.99 monthly. Confirmation consumes one of 25 permanent slots per enrolled shop. The rate lasts three years from assignment. Record only the current paid period. Returning to founding keeps the original deadline. After the guarantee choose regular pricing.
- Manual with no date grants indefinite access. Custom permits individual module settings.
- Revert by restoring the old portal files. Previously saved changes to modules and expiry remain in effect. The extra tables may stay in place.
