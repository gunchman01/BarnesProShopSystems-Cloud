# Barnes cloud API • staging preview

Development only. No deployment or desktop changes. Use synthetic data only. The API targets the combined demo database created by install/sql/01-barnesps_staging.sql. Do not repeat an existing import. The only additional schema is staff.sql. No production access or automatic activation.

## Test
The GitHub Actions isolation job provisions disposable MySQL fixtures and runs tests/api.sh. Never run fixture scripts on hosting. The loopback test router simulates HTTPS for the PHP handler. Real TLS, host PHP and desktop connectivity still need independent verification.

## Interface
Only public_html/v1.php belongs in the document root. Requires trusted HTTPS, PHP 8.3 with PDO MySQL and server environment variable BPS_STAGING_PASSWORD. Use only the localhost barnesps_staging account with SELECT access to the demo tables. Keep secrets outside web directories and logs. Keep the site private until deployment review.

GET /v1.php?resource=health checks PHP only. Other requests require X-BPS-Device and X-BPS-Staff headers with independent 64-character random lowercase hexadecimal tokens. Store SHA-256 digests of token text as binary. Device assigned to enabled location and staff token must share the active demo business and valid license. Provisioning and staff login are pending. CI generates temporary credentials. No live tokens are included.

- session returns business, staff and location identity.
- customers lists up to 100 active records by ID. Pass next as after until null.
- customer&id=c returns the sample customer's details, balls and layouts in CI. Join layouts by ball_id.

No writes, offline sync, production tenant routing or user interface yet. No role differentiation within the demo. Do not use this list as a sync feed because it excludes deleted records.
