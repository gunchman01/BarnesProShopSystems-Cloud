# Barnes ProShop Systems Cloud

Staging database foundation for the desktop application. This repository has no live customer data or production connection. Running the tests does not update any shop or deploy a service.

## Database ownership

- [management.sql](management.sql) defines the business registry, locations, license status and device approvals. A device must belong to a location in its own business. Store only a digest of a high-entropy device token. New businesses and licenses start disabled.
- [business.sql](business.sql) defines one independent database per business. Customer, bowling ball and drill layout records belong here. The change log is reserved for a future synchronization service.
- XFrames uses one business database shared by Sheridan Lanes and Broken Arrow Lanes. Another business gets its own database and credentials. Each database must have one business_identity row matching its registry entry before use.

## Test scope

The GitHub Actions workflow starts MySQL on a disposable runner and runs [tests/isolation.sh](tests/isolation.sh). It creates synthetic businesses and database users, reads shared records from both XFrames locations, and checks cross-business permissions and foreign keys. Never run the fixture script against a hosting account.

## Before connecting a desktop

Implement server-side authorization and database routing. Resolve the business from an approved device and authenticated user. Verify the location, active license, business identity and environment before accessing records. Keep all database credentials on the server. A desktop update code does not grant customer data access.

The API, offline reconciliation, website import, backup and restore process, and production provisioning are still pending. Keep the existing beta update and check-in endpoints separate.
