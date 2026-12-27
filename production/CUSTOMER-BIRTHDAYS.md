# BPS Core birthday draft — HOLD, not a deployment package

Cloud source baseline: gunchman01/BarnesProShopSystems-Cloud feature/production-onboarding,
commit 7e0ccbfec2dee254344e3e7b891e982b053e5df9. Reverify the remote baseline before any commit.
Companion desktop build: 0.7.0-beta.7. The migration and test scripts are not a production deployment.

## Behavior
- Optional MM/DD, no year, 02/29 valid; blank is permitted.
- Public registration already collected this in the verified signup profile, but only copied it to notes on new customer creation. New schema stores a dedicated field; missing schema retains the old behavior and desktop hides cloud birthday entry.
- New verified signup saves birthday. Exact-match re-registration fills a missing birthday, but preserves existing data on blank input; conflicting nonblank birthdays require staff review. Explicit link review can replace the birthday.
- Desktop add/edit and demo kiosk store/edit/clear birthday and sync normally. Email consent remains independent.

## Release gates
- Do not deploy any code or migrate any shop until release approval and successful integration testing.
- Install and test the schema in an isolated copy first. For each verified tenant database (not management), back up and verify the business_identity before applying production/customer-birthday.sql, checking the column first. Ensure provisioning of future shop databases includes this column before opening signup. Update the existing deployment workflows/package only after verifying the latest provisioner; fresh-shop migration automation is not yet done.
- Install matching shop.php, private registrations.php/sync.php and join/index.php from the same tested build. The capability check lets older tenant schemas retain current behavior temporarily.
- Existing birthdays remain in signup JSON or notes. A separate, reviewed migration must copy only valid, verified linked signup birthdays into empty structured fields, using change-log revisions so replicas see the updates. Never infer birthdays from arbitrary notes or overwrite a known date. No historical backfill executed.
- Run existing cloud CI on disposable databases with the updated tests/licenses.sh before release. PHP/MySQL not present locally, so no PHP runtime/integration result claimed. Bash and embedded Python syntax checked.
- Marketing: add a birthday-month audience on the server using the structured customer birthday AND existing verified, linked, opted-in, non-unsubscribed, active-location eligibility. Do not send or schedule real birthday mail until that feature and its eligibility tests are complete.
