# Barnes cloud sync • development preview

This branch targets only the synthetic demo in barnesps_staging. No production connection, existing desktop integration, customer import or AOD deployment. Do not upload this package or run any SQL on hosting yet.

## Run the tests
Use the Staging database isolation workflow on the feature/staging-sync branch. It creates disposable MySQL databases using the initial installation scripts. tests/api.sh loads api/staff.sql then api/sync.sql once. It enables temporary fixtures only on GitHub-hosted runners. Never run the fixtures on hosting. A loopback PHP router simulates TLS. This does not test certificates or AOD.

## Staging prerequisites for later deployment
PHP 8.3, PDO MySQL, trusted HTTPS, staging-only database user barnesps_staging on localhost, password via BPS_STAGING_PASSWORD. Only public_html contains web scripts. Keep all other files private. The API requires SELECT on its staging tables. Writes also require INSERT and UPDATE on customers, balls and drill_layouts, UPDATE on sync_lock for row locking, INSERT on change_log, BPS_STAGING_WRITES=1 and enabled api_staff.can_write. No production credentials. Each device and staff member needs an independent random 32-byte token encoded as 64 lowercase hex characters. Store only SHA-256 digests of those strings on the server. Do not log headers. Staff login, provisioning, role management and local data protection still need implementation before live use.

## Protocol
GET v1.php?resource=health checks PHP only. Other calls require X-BPS-Device and X-BPS-Staff. Use session for identity, customers with optional after for lists, customer&id=... for a drill sheet. GET snapshot returns up to 1,000 active demo records total with a sequence cursor. GET changes&cursor=... returns current record versions for up to 50 log entries plus cursor and more. Only API writes create log entries. Do not edit the database directly. No deletion support.

POST v1.php?resource=save with application/json. Example

    {"entity":"customer","id":"c1","base":0,"mutation":"unique-id","fields":{"full_name":"Example Bowler"}}

Use a fresh UUID for each mutation. Retry with byte-identical JSON. Base 0 creates, otherwise supply the last revision reviewed. Ball creation needs customer_id and model_name. Layout creation needs ball_id, hand (left or right) and a nonempty measurements object. Send the full measurements object for changes. Measurement values are stored as supplied without drilling-specific validation. Parent links are immutable.

## Local prototype
Node 22.16+ with node:sqlite. Use a separate protected SQLite path per worker and device. Pass replica(path, JSON.stringify([business_id,device_id,staff_id]), transport(httpsEndpoint,deviceToken,staffToken)). First sync() downloads the demo. Call edit(entity,id,fields) offline, parents first. One outstanding edit per record. read(entity,id) separates the local draft from last known server values. Call sync() again to send pending changes and pull updates. No automatic background scheduler. Review queue() errors before resolve(seq,reviewedRevision,mergedFields). Passing null explicitly discards the draft. Review rejected dependents after correcting a parent. Network errors leave pending work intact. Do not use with live data.

## Temporary demo registration
Run node api/provision-staging.mjs sheridan NEW_PRIVATE_FOLDER read on a trusted workstation outside any web root or repository. Choose sheridan or broken-arrow and read or write. Requires the staging demo seed, staff.sql and sync.sql. The generated activate.sql enables the demo business and renews its staging license for seven days, creating a new device and expiring staff credential. Review and import it only into barnesps_staging. Use PRIVATE.txt locally for activation and store credentials securely. Never upload that file or commit the output folder. The generated revoke.sql disables that pair. Each new pair has independent tokens. This is test provisioning for the two demo locations only.
